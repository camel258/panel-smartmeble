<?php
// WhatsApp od monterów (Harmonogram AI, etap B – decyzja Kamila 22.12.2026).
// Monter pisze / nagrywa / wysyła zdjęcia na firmowy numer WhatsApp (+48 531 895 944, WhatsApp Cloud API).
// Webhook (backend/api/whatsapp_webhook.php) tylko zapisuje wiadomości; resztę robi cron (backend/cli/whatsapp.php):
// pobranie zdjęć i nagrań, zamiana nagrań na tekst (Whisper na tym serwerze – nagrania nie wychodzą poza serwer),
// a po chwili ciszy – AI składa wiadomości w raport (zlecenie, co zrobiono, problemy, do dorobienia), odpowiada monterowi
// w jego języku i zapisuje ślad w Dzienniku zmian. 18:00 – przypomnienie dla tych, którzy mieli montaż i nie napisali.
// Numery spoza listy pracowników: zapis bez pobierania plików i bez odpowiedzi (Kamil może je przypisać w panelu).
require_once __DIR__ . '/harmonogram.php';

const WA_API = 'https://graph.facebook.com/v23.0';
const WA_CISZA_MIN = 0.5;        // po ilu minutach ciszy wiadomości montera idą do AI (30 s – Kamil 23.12: odpowiedź ma być szybko)
const WA_MAKS_CZEKANIA_MIN = 3;  // a najpóźniej po tylu od pierwszej
const WA_ZDJEC_DO_AI = 4;
const WA_JEZYKI = ['pl' => 'polski', 'uk' => 'ukraiński', 'en' => 'angielski', 'ru' => 'rosyjski', 'be' => 'białoruski', 'ka' => 'gruziński'];
const WA_DOROBIENIE_STAN = ['nowe' => 'nowe', 'przeniesione' => 'w Poprawkach zlecenia', 'zrobione' => 'zrobione', 'odrzucone' => 'odrzucone'];

class WaBlad extends RuntimeException {}

function wa_telefon_id(): string { return (string)envv('WHATSAPP_PHONE_ID', '1600579663130150'); }
function wa_katalog(): string { return dirname(__DIR__, 2) . '/../_private_files/whatsapp'; }
function wa_tel(string $t): string {   // zapis jak w WhatsApp: same cyfry z kierunkowym (48…)
  $t = preg_replace('/\D/', '', $t);
  if (strlen($t) === 9) $t = '48' . $t;
  if (str_starts_with($t, '0048')) $t = substr($t, 2);
  return $t;
}
function wa_tel_ladnie(string $t): string { return preg_match('/^48(\d{3})(\d{3})(\d{3})$/', $t, $m) ? "+48 {$m[1]} {$m[2]} {$m[3]}" : '+' . $t; }

function wa_schemat(PDO $pdo): void {
  static $ok = false; if ($ok) return; $ok = true;
  $t = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
  $pdo->exec("CREATE TABLE IF NOT EXISTS wa_numery (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, telefon VARCHAR(20) NOT NULL UNIQUE, user_id INT UNSIGNED NULL, nazwa VARCHAR(120) NOT NULL DEFAULT '',
    jezyk VARCHAR(5) NOT NULL DEFAULT 'pl', aktywny TINYINT(1) NOT NULL DEFAULT 1, przypominaj TINYINT(1) NOT NULL DEFAULT 1, utworzono DATETIME NOT NULL, KEY (user_id))$t");
  $pdo->exec("CREATE TABLE IF NOT EXISTS wa_wiadomosci (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, wamid VARCHAR(190) NULL UNIQUE, kierunek ENUM('in','out') NOT NULL, telefon VARCHAR(20) NOT NULL, nazwa_wa VARCHAR(120) NULL,
    typ VARCHAR(20) NOT NULL, tekst TEXT NULL, media_id VARCHAR(64) NULL, mime VARCHAR(80) NULL, plik VARCHAR(300) NULL, transkrypcja TEXT NULL,
    stan ENUM('nowa','gotowa','przetworzona','nieznany','pominieta','blad','wyslana','dostarczona','przeczytana','niewyslana') NOT NULL, blad VARCHAR(500) NULL,
    raport_id INT UNSIGNED NULL, kto VARCHAR(120) NULL, kiedy DATETIME NOT NULL, utworzono DATETIME NOT NULL, KEY (telefon, kiedy), KEY (stan))$t");
  $pdo->exec("CREATE TABLE IF NOT EXISTS harm_raporty (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, telefon VARCHAR(20) NOT NULL, user_id INT UNSIGNED NULL, autor VARCHAR(120) NOT NULL, order_id INT NULL, zlecenie_pewne TINYINT(1) NOT NULL DEFAULT 1,
    dzien DATE NOT NULL, jezyk VARCHAR(5) NOT NULL DEFAULT 'pl', podsumowanie TEXT NOT NULL, zrobione TEXT NULL, postep TINYINT UNSIGNED NULL, problemy TEXT NULL, materialy TEXT NULL,
    pytanie TEXT NULL, sprawdzil VARCHAR(120) NULL, sprawdzono DATETIME NULL, utworzono DATETIME NOT NULL, zmieniono DATETIME NOT NULL, KEY (dzien), KEY (order_id))$t");
  $pdo->exec("CREATE TABLE IF NOT EXISTS harm_do_dorobienia (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, raport_id INT UNSIGNED NULL, order_id INT NULL, co VARCHAR(255) NOT NULL, opis TEXT NULL, ilosc VARCHAR(40) NULL, pilne TINYINT(1) NOT NULL DEFAULT 0,
    stan ENUM('nowe','przeniesione','zrobione','odrzucone') NOT NULL DEFAULT 'nowe', correction_id BIGINT UNSIGNED NULL, kto VARCHAR(120) NULL,
    utworzono DATETIME NOT NULL, zmieniono DATETIME NOT NULL, KEY (stan), KEY (order_id))$t");
}

// ── Graph API ──
function wa_api(string $metoda, string $sciezka, ?array $dane = null, bool $surowe = false) {
  $tok = (string)envv('WHATSAPP_TOKEN', '');
  if ($tok === '') throw new WaBlad('Brak tokenu WhatsApp w ustawieniach panelu.');
  $ch = curl_init(str_starts_with($sciezka, 'https://') ? $sciezka : WA_API . $sciezka);
  $h = ['Authorization: Bearer ' . $tok];
  $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_CUSTOMREQUEST => $metoda];
  if ($dane !== null) { $o[CURLOPT_POSTFIELDS] = json_encode($dane, JSON_UNESCAPED_UNICODE); $h[] = 'Content-Type: application/json'; }
  curl_setopt_array($ch, $o + [CURLOPT_HTTPHEADER => $h]);
  $odp = curl_exec($ch); $kod = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch);
  if ($surowe) { if ($kod !== 200 || !is_string($odp)) throw new WaBlad('Pobieranie pliku z WhatsApp: HTTP ' . $kod . ' ' . $err); return $odp; }
  $j = is_string($odp) ? json_decode($odp, true) : null;
  if ($kod >= 300 || !is_array($j)) {
    $m = $j['error']['message'] ?? ($err ?: 'HTTP ' . $kod);
    error_log('[panel] whatsapp ' . $kod . ': ' . $m);
    throw new WaBlad('WhatsApp: ' . $m, (int)($j['error']['code'] ?? 0));
  }
  return $j;
}
/** Czy monter pisał w ostatnich 24 h (wtedy wolno wysłać zwykły tekst – i jest to bezpłatne). */
function wa_okno_otwarte(PDO $pdo, string $tel): bool {
  $st = $pdo->prepare("SELECT MAX(kiedy) FROM wa_wiadomosci WHERE telefon=? AND kierunek='in'"); $st->execute([$tel]);
  $k = $st->fetchColumn(); return $k && strtotime($k) > time() - 23.5 * 3600;
}
function wa_zapisz_wyslana(PDO $pdo, string $tel, string $typ, string $tekst, ?string $wamid, string $kto, ?int $raport = null, string $stan = 'wyslana', ?string $blad = null): void {
  $pdo->prepare("INSERT INTO wa_wiadomosci(wamid,kierunek,telefon,typ,tekst,stan,blad,raport_id,kto,kiedy,utworzono) VALUES(?,'out',?,?,?,?,?,?,?,NOW(),NOW())")
    ->execute([$wamid, $tel, $typ, $tekst, $stan, $blad, $raport, $kto]);
}
function wa_wyslij_tekst(PDO $pdo, string $tel, string $tekst, string $kto = 'AI', ?int $raport = null): string {
  $tekst = mb_substr(trim($tekst), 0, 4000);
  try {
    $r = wa_api('POST', '/' . wa_telefon_id() . '/messages', ['messaging_product' => 'whatsapp', 'to' => $tel, 'type' => 'text', 'text' => ['body' => $tekst, 'preview_url' => false]]);
  } catch (WaBlad $e) { wa_zapisz_wyslana($pdo, $tel, 'text', $tekst, null, $kto, $raport, 'niewyslana', $e->getMessage()); throw $e; }
  $id = (string)($r['messages'][0]['id'] ?? '');
  wa_zapisz_wyslana($pdo, $tel, 'text', $tekst, $id ?: null, $kto, $raport);
  return $id;
}
function wa_wyslij_szablon(PDO $pdo, string $tel, string $szablon, string $jezyk, array $param, string $kto, string $opis): string {
  $komp = $param ? [['type' => 'body', 'parameters' => array_map(fn($p) => ['type' => 'text', 'text' => (string)$p], $param)]] : [];
  try {
    $r = wa_api('POST', '/' . wa_telefon_id() . '/messages', ['messaging_product' => 'whatsapp', 'to' => $tel, 'type' => 'template',
      'template' => ['name' => $szablon, 'language' => ['code' => $jezyk]] + ($komp ? ['components' => $komp] : [])]);
  } catch (WaBlad $e) { wa_zapisz_wyslana($pdo, $tel, 'template', $opis, null, $kto, null, 'niewyslana', $e->getMessage()); throw $e; }
  $id = (string)($r['messages'][0]['id'] ?? '');
  wa_zapisz_wyslana($pdo, $tel, 'template', $opis, $id ?: null, $kto);
  return $id;
}

// ── odbiór (webhook) ──
function wa_numer(PDO $pdo, string $tel): ?array {
  $st = $pdo->prepare('SELECT n.*, u.full_name FROM wa_numery n LEFT JOIN users u ON u.id=n.user_id WHERE n.telefon=?'); $st->execute([$tel]);
  return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}
function wa_nazwa_numeru(?array $n, string $tel): string { return $n ? (($n['full_name'] ?? '') ?: ($n['nazwa'] ?: wa_tel_ladnie($tel))) : wa_tel_ladnie($tel); }

/** Zapis treści z webhooka Meta. Zwraca liczbę nowych wiadomości. */
/** Od razu po odebraniu: niebieskie ptaszki + „pisze…” u nadawcy (do 25 s albo do naszej odpowiedzi). Najlepiej się da – błąd nie przeszkadza. */
function wa_potwierdz_odbior(array $wamidy): void {
  foreach (array_slice(array_unique($wamidy), -3) as $id) {
    try { wa_api('POST', '/' . wa_telefon_id() . '/messages', ['messaging_product' => 'whatsapp', 'status' => 'read', 'message_id' => $id, 'typing_indicator' => ['type' => 'text']]); }
    catch (Throwable $e) { error_log('[panel] whatsapp potwierdzenie: ' . $e->getMessage()); }
  }
}
$GLOBALS['wa_do_potwierdzenia'] = [];
function wa_odbierz(PDO $pdo, array $j): int {
  $nowe = 0;
  foreach ((array)($j['entry'] ?? []) as $e) foreach ((array)($e['changes'] ?? []) as $c) {
    $v = (array)($c['value'] ?? []);
    if (($v['metadata']['phone_number_id'] ?? wa_telefon_id()) !== wa_telefon_id()) continue;
    $imiona = []; foreach ((array)($v['contacts'] ?? []) as $k) $imiona[(string)($k['wa_id'] ?? '')] = (string)($k['profile']['name'] ?? '');
    foreach ((array)($v['messages'] ?? []) as $m) {
      $tel = wa_tel((string)($m['from'] ?? '')); $typ = (string)($m['type'] ?? 'unknown');
      $tekst = null; $media = null; $mime = null;
      switch ($typ) {
        case 'text': $tekst = (string)($m['text']['body'] ?? ''); break;
        case 'image': case 'video': case 'audio': case 'document': case 'sticker':
          $media = (string)($m[$typ]['id'] ?? ''); $mime = (string)($m[$typ]['mime_type'] ?? '');
          $tekst = trim((string)($m[$typ]['caption'] ?? '') . (isset($m[$typ]['filename']) ? ' [plik: ' . $m[$typ]['filename'] . ']' : '')) ?: null; break;
        case 'location': $l = (array)$m['location']; $tekst = 'Lokalizacja: ' . trim(($l['name'] ?? '') . ' ' . ($l['address'] ?? '')) . " ({$l['latitude']}, {$l['longitude']})"; break;
        case 'button': $tekst = (string)($m['button']['text'] ?? ''); break;
        case 'interactive': $tekst = (string)($m['interactive']['button_reply']['title'] ?? $m['interactive']['list_reply']['title'] ?? ''); break;
        case 'reaction': continue 2;   // reakcje (👍) pomijamy
        default: $tekst = '[nieobsługiwany typ wiadomości: ' . $typ . ']';
      }
      $n = wa_numer($pdo, $tel);
      $stan = !$n || !(int)$n['aktywny'] ? 'nieznany' : ($media && in_array($typ, ['image', 'audio', 'video', 'document'], true) ? 'nowa' : ($typ === 'sticker' ? 'pominieta' : 'gotowa'));
      $st = $pdo->prepare("INSERT IGNORE INTO wa_wiadomosci(wamid,kierunek,telefon,nazwa_wa,typ,tekst,media_id,mime,stan,kiedy,utworzono) VALUES(?,'in',?,?,?,?,?,?,?,FROM_UNIXTIME(?),NOW())");
      $st->execute([(string)$m['id'], $tel, $imiona[(string)($m['from'] ?? '')] ?? null, $typ, $tekst, $media, $mime, $stan, (int)($m['timestamp'] ?? time())]);
      $nowe += $st->rowCount();
      if ($st->rowCount() && $stan !== 'nieznany') $GLOBALS['wa_do_potwierdzenia'][] = (string)$m['id'];
    }
    foreach ((array)($v['statuses'] ?? []) as $s) {   // potwierdzenia: wysłana → dostarczona → przeczytana / błąd
      $map = ['delivered' => 'dostarczona', 'read' => 'przeczytana', 'failed' => 'niewyslana'];
      if (!isset($map[$s['status'] ?? ''])) continue;
      $blad = ($s['status'] === 'failed') ? mb_substr((string)($s['errors'][0]['title'] ?? '') . ' ' . (string)($s['errors'][0]['error_data']['details'] ?? ''), 0, 500) : null;
      $pdo->prepare("UPDATE wa_wiadomosci SET stan=?, blad=COALESCE(?,blad) WHERE wamid=? AND kierunek='out' AND stan<>'przeczytana'")->execute([$map[$s['status']], $blad, (string)$s['id']]);
    }
  }
  return $nowe;
}

// ── pliki i nagrania ──
function wa_pobierz_media(PDO $pdo, array $w): void {
  $info = wa_api('GET', '/' . rawurlencode($w['media_id']));
  $dane = wa_api('GET', (string)$info['url'], null, true);
  $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'audio/ogg' => 'ogg', 'audio/mpeg' => 'mp3', 'audio/mp4' => 'm4a', 'audio/aac' => 'aac', 'audio/amr' => 'amr',
    'video/mp4' => 'mp4', 'video/3gpp' => '3gp', 'application/pdf' => 'pdf'][strtok((string)$w['mime'], ';')] ?? 'bin';
  $wzgl = date('Y-m', strtotime($w['kiedy'])) . '/' . $w['id'] . '_' . substr(hash('sha256', $w['wamid']), 0, 12) . '.' . $ext;
  $sciezka = wa_katalog() . '/' . $wzgl;
  if (!is_dir(dirname($sciezka))) mkdir(dirname($sciezka), 02750, true);
  file_put_contents($sciezka, $dane); chmod($sciezka, 0640);
  $pdo->prepare('UPDATE wa_wiadomosci SET plik=? WHERE id=?')->execute([$wzgl, $w['id']]);
  if ($w['typ'] === 'audio' || ($w['typ'] === 'video' && strlen($dane) < 60 * 1024 * 1024)) {
    $t = wa_transkrybuj($sciezka);
    $pdo->prepare('UPDATE wa_wiadomosci SET transkrypcja=? WHERE id=?')->execute([$t, $w['id']]);
  }
}
/** Zamiana nagrania na tekst – Whisper na tym serwerze (whisper.cpp, model large-v3-turbo; język rozpoznaje sam). */
function wa_transkrybuj(string $plik): string {
  $bin = (string)envv('WHISPER_BIN', '/opt/whisper/src/build/bin/whisper-cli'); $model = (string)envv('WHISPER_MODEL', '/opt/whisper/ggml-large-v3-turbo-q5_0.bin');
  if (!is_executable($bin) || !is_file($model)) throw new WaBlad('Brak programu do zamiany nagrań na tekst (Whisper).');
  $wav = tempnam(sys_get_temp_dir(), 'wa') . '.wav';
  try {
    exec('timeout 120 ffmpeg -nostdin -loglevel error -y -i ' . escapeshellarg($plik) . ' -t 900 -vn -ar 16000 -ac 1 -c:a pcm_s16le ' . escapeshellarg($wav) . ' 2>&1', $o, $k);
    if ($k !== 0 || !is_file($wav)) throw new WaBlad('Nie udało się odczytać nagrania (ffmpeg ' . $k . ').');
    $o = [];
    exec('timeout 900 nice -n 10 ' . escapeshellarg($bin) . ' -m ' . escapeshellarg($model) . ' -l auto -t 3 -nt -np -f ' . escapeshellarg($wav) . ' 2>/dev/null', $o, $k);
    if ($k !== 0) throw new WaBlad('Whisper zakończył się błędem (' . $k . ').');
    return trim(preg_replace('/[ \t]+/', ' ', implode("\n", $o)));
  } finally { @unlink($wav); @unlink(substr($wav, 0, -4)); }
}

// ── AI: raport z wiadomości montera ──
const WA_RAPORT_SCHEMAT = ['type' => 'object', 'additionalProperties' => false,
  'required' => ['rodzaj', 'jezyk', 'raporty', 'produkcja', 'odpowiedz', 'do_biura'],
  'properties' => [
    'rodzaj' => ['type' => 'string', 'enum' => ['raport', 'uzupelnienie', 'produkcja', 'pytanie_montera', 'inne']],
    'produkcja' => ['type' => 'array', 'description' => 'zgłoszenia z warsztatu (CNC, oklejarka, lakiernia, skręcanie); pusta gdy brak', 'items' => ['type' => 'object', 'additionalProperties' => false,
      'required' => ['zlecenie_id', 'stanowisko', 'akcja', 'etap', 'opis'],
      'properties' => [
        'zlecenie_id' => ['type' => ['integer', 'null'], 'description' => 'z listy zleceń w kontekście; null gdy niepewne (wtedy dopytaj)'],
        'stanowisko' => ['type' => 'string', 'enum' => ['cnc', 'oklejarka', 'lakiernia', 'skrecanie']],
        'akcja' => ['type' => 'string', 'enum' => ['zaczynam', 'skonczone', 'czesc', 'problem', 'etap']],
        'etap' => ['type' => 'string', 'enum' => ['brak', 'szlif', 'podklad', 'schniecie_podkladu', 'lakier', 'schniecie_lakieru', 'polerowanie', 'kontrola', 'pakowanie'], 'description' => 'tylko lakiernia przy akcja=etap: etap, który się TERAZ zaczyna; inaczej brak'],
        'opis' => ['type' => 'string', 'description' => 'po polsku: dla czesc – czego brakuje; dla problem – na czym polega; inaczej krótko lub pusty'],
      ]]],
    'jezyk' => ['type' => 'string', 'description' => 'kod języka montera: pl, uk, en, ru…'],
    'raporty' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => false,
      'required' => ['aktualizuj_raport_id', 'zlecenie_id', 'zlecenie_pewne', 'dzien', 'podsumowanie', 'zrobione', 'postep_procent', 'problemy', 'materialy', 'do_dorobienia', 'pytanie_do_montera'],
      'properties' => [
        'aktualizuj_raport_id' => ['type' => ['integer', 'null'], 'description' => 'id dzisiejszego raportu tego montera, który ta wiadomość uzupełnia; null = nowy raport'],
        'zlecenie_id' => ['type' => ['integer', 'null']], 'zlecenie_pewne' => ['type' => 'boolean'],
        'dzien' => ['type' => 'string', 'description' => 'RRRR-MM-DD dnia pracy, którego dotyczy'],
        'podsumowanie' => ['type' => 'string', 'description' => 'po polsku, 1–2 zdania – pełny stan po uzupełnieniu'],
        'zrobione' => ['type' => 'string', 'description' => 'po polsku'], 'postep_procent' => ['type' => ['integer', 'null']],
        'problemy' => ['type' => 'string', 'description' => 'po polsku; pusty gdy brak'], 'materialy' => ['type' => 'string', 'description' => 'brakujące materiały/okucia po polsku; pusty gdy brak'],
        'do_dorobienia' => ['type' => 'array', 'description' => 'TYLKO nowe elementy z tej wiadomości (bez powtórzeń z poprzednich)', 'items' => ['type' => 'object', 'additionalProperties' => false,
          'required' => ['co', 'opis', 'ilosc', 'pilne'], 'properties' => ['co' => ['type' => 'string'], 'opis' => ['type' => 'string'], 'ilosc' => ['type' => 'string'], 'pilne' => ['type' => 'boolean']]]],
        'pytanie_do_montera' => ['type' => ['string', 'null'], 'description' => 'czego brakuje w raporcie – po polsku (do panelu)'],
      ]]],
    'odpowiedz' => ['type' => 'string', 'description' => 'krótka odpowiedź do montera W JEGO JĘZYKU: potwierdzenie co zapisano + ewentualne dopytanie'],
    'do_biura' => ['type' => ['string', 'null'], 'description' => 'po polsku: sprawa wymagająca decyzji Kamila/Daniela (monter o coś pyta, prosi, zgłasza pilny problem); null gdy brak'],
  ]];

function wa_system(): string {
  return "Jesteś asystentem stolarni SMART MEBLE Sp. z o.o. (Chwaszczyno, meble na wymiar). Monterzy piszą na firmowy WhatsApp raporty z montaży u klientów: "
    . "co zrobili, problemy, czego brakuje, co trzeba dorobić lub poprawić w stolarni (np. „2 fronty 600×720 biały mat – porysowane”), często z błędami, skrótami, głosówką zamienioną na tekst (mogą być przekłamania) i zdjęciami. "
    . "Twoje zadanie: zamienić to w uporządkowany raport do panelu i krótko odpowiedzieć monterowi.\n"
    . "Zasady:\n- Zlecenie ustal z grafiku montera (podanego niżej) i z nazwiska/adresu klienta w treści. Gdy monter miał jeden montaż w danym dniu i nie wskazuje innego – to ten (zlecenie_pewne=true). Gdy nie wiadomo – zlecenie_id null i dopytaj.\n"
    . "- Jedna wiadomość może dotyczyć kilku zleceń – wtedy kilka raportów. Gdy to dopowiedzenie do dzisiejszego raportu (lista niżej) – aktualizuj_raport_id i zwróć pełny, scalony stan pól; do_dorobienia tylko nowe pozycje.\n"
    . "- Do dorobienia: konkretnie – co, wymiary, kolor/materiał, ilość, dlaczego. Pilne = blokuje dokończenie montażu.\n"
    . "- RAPORT DZIENNY (zasada Kamila 28.12): po każdym dniu montażu główny monter pisze: co było OK, co było nie tak, czego brakuje, co trzeba poprawić, co dorobić. Wszystko zapisz w polach raportu. "
    . "Gdy coś jest do dorobienia/poprawienia, a z wiadomości NIE wynika jednoznacznie, jak to wykonać (brak wymiarów, koloru, kształtu, miejsca) – poproś o rysunek albo zdjęcie z wymiarami (pytanie_do_montera). Gdy raport nie mówi, czego brakuje albo co było nie tak – dopytaj o to krótko.\n"
    . "- Nie wymyślaj faktów. Gdy raport jest bardzo ogólny („wszystko ok”), zapisz go i dopytaj tylko o rzecz naprawdę potrzebną (np. czy montaż skończony).\n"
    . "- Odpowiedź do montera: w JEGO języku (polski, ukraiński, angielski…), 1–3 krótkie zdania, rzeczowo, bez formułek; potwierdź co zapisałeś (klient, postęp, ile rzeczy do dorobienia) i ewentualnie zadaj JEDNO pytanie. Bez numerów technicznych.\n"
    . "- Gdy monter o coś prosi lub pyta biuro (materiał, decyzja, klient niezadowolony, problem z dojazdem) – wpisz to w do_biura i napisz mu (w jego języku), że przekazałeś do biura. Nie obiecuj terminów. Imiona pisz w języku odpowiedzi albo wcale.\n"
    . "- Prośba o usunięcie danych („usuń moje dane”, „delete my data”) – wpisz do do_biura i potwierdź, że przekazałeś.\n"
    . "- rodzaj=inne (np. powitanie, „ok”, „dzięki”) – raporty puste, krótka uprzejma odpowiedź albo pusta odpowiedź, gdy nic nie trzeba odpisywać.\n"
    . "PRODUKCJA (warsztat): piszą też pracownicy CNC (cięcie), oklejarki, lakierni i skręcania, np. „okleiłem Nowak”, „zaczynamy oklejać Kowalski”, „pocięte Wiwatowski”, „Pałka fronty po podkładzie”, „skręcona kuchnia Małek”, „brak obrzeża do Rybak”. "
    . "Wtedy rodzaj=produkcja, raporty puste, a w produkcja po jednej pozycji na zlecenie: stanowisko (cnc/oklejarka/lakiernia/skrecanie), akcja: zaczynam | skonczone | czesc (skończone częściowo – w opisie czego brak) | problem (w opisie co) | etap (lakiernia: zaczyna się podany etap: szlif, podklad, schniecie_podkladu, lakier, schniecie_lakieru, polerowanie, kontrola, pakowanie; „po podkładzie / pomalowane podkładem” = schniecie_podkladu, „polakierowane” = schniecie_lakieru, „gotowe / spakowane” = akcja skonczone). "
    . "Stanowisko wynikaj z treści albo z tego, kto pisze (lista stanowisk i zleceń niżej). Zlecenie dopasuj po nazwisku klienta do listy zleceń w produkcji; gdy pasuje kilka lub żadne – zlecenie_id null i dopytaj. Problem z produkcji wpisz też do do_biura. "
    . "Odpowiedz krótko w języku pracownika, potwierdzając co odnotowałeś (np. „Zapisane: Nowak – oklejone ✔”).";
}
/** Kontekst dla AI: grafik montera (wczoraj, dziś, jutro), dzisiejsze raporty, ostatnie wiadomości. */
function wa_kontekst(PDO $pdo, array $n, string $tel): string {
  $o = 'Monter: ' . wa_nazwa_numeru($n, $tel) . '. Dziś: ' . harm_dzien_tyg(date('Y-m-d')) . ' ' . date('Y-m-d H:i') . ".\n";
  if ($n['user_id']) {
    $st = $pdo->prepare("SELECT w.work_date, w.work_mode, w.note, w.order_id, TRIM(CONCAT(COALESCE(o.client_first_name,''),' ',COALESCE(o.client_last_name,''))) klient,
        TRIM(CONCAT_WS(', ', NULLIF(o.client_address,''), NULLIF(o.install_city,''))) adres FROM work_schedule_entries w LEFT JOIN orders o ON o.id=w.order_id
      WHERE w.user_id=? AND w.work_date BETWEEN CURDATE() - INTERVAL 3 DAY AND CURDATE() + INTERVAL 1 DAY ORDER BY w.work_date");
    $st->execute([(int)$n['user_id']]); $g = $st->fetchAll(PDO::FETCH_ASSOC);
    $o .= "Grafik montera:\n" . ($g ? implode("\n", array_map(fn($x) => "- {$x['work_date']} (" . harm_dzien_tyg($x['work_date']) . "): {$x['work_mode']}" . ((int)$x['order_id'] > 0 ? " – zlecenie {$x['order_id']}: {$x['klient']}" . (!empty($x['adres']) ? ", {$x['adres']}" : '') : '') . ($x['note'] ? " – {$x['note']}" : ''), $g)) : '(brak wpisów)') . "\n";
  } else $o .= "Numer nie jest przypisany do konta pracownika – grafik nieznany.\n";
  $st = $pdo->prepare("SELECT id, order_id, podsumowanie, zrobione, postep, problemy, materialy FROM harm_raporty WHERE telefon=? AND utworzono > NOW() - INTERVAL 20 HOUR ORDER BY id"); $st->execute([$tel]);
  $r = $st->fetchAll(PDO::FETCH_ASSOC);
  if ($r) $o .= "Dzisiejsze raporty tego montera:\n" . implode("\n", array_map(fn($x) => "- raport {$x['id']} (zlecenie " . ($x['order_id'] ?: '?') . "): {$x['podsumowanie']} | zrobione: {$x['zrobione']} | postęp: " . ($x['postep'] ?? '?') . "% | problemy: {$x['problemy']} | materiały: {$x['materialy']}", $r)) . "\n";
  $o .= wa_kontekst_produkcji($pdo);
  $st = $pdo->prepare("SELECT kierunek, typ, COALESCE(transkrypcja, tekst) t, DATE_FORMAT(kiedy,'%H:%i') g FROM wa_wiadomosci WHERE telefon=? AND stan NOT IN ('gotowa','nowa') AND kiedy > NOW() - INTERVAL 2 DAY ORDER BY id DESC LIMIT 12"); $st->execute([$tel]);
  $h = array_reverse($st->fetchAll(PDO::FETCH_ASSOC));
  if ($h) $o .= "Wcześniejsza rozmowa (kontekst):\n" . implode("\n", array_map(fn($x) => "[{$x['g']}] " . ($x['kierunek'] === 'in' ? 'monter' : 'my') . ": " . harm_skrot($x['t'] ?: "[{$x['typ']}]", 400), $h)) . "\n";
  return $o;
}
/** Zlecenia w produkcji (montaż w ciągu 6 tygodni) ze stanem stanowisk – żeby AI dopasowało „okleiłem Nowak” do zlecenia. */
function wa_kontekst_produkcji(PDO $pdo): string {
  require_once __DIR__ . '/przebieg.php'; przeb_schemat($pdo);
  $zl = $pdo->query("SELECT o.id, TRIM(CONCAT(COALESCE(o.client_first_name,''),' ',COALESCE(o.client_last_name,''))) klient, o.install_city miasto, COALESCE(o.install_date_new,o.install_date) montaz
    FROM orders o WHERE COALESCE(o.is_deleted,0)=0 AND COALESCE(o.is_finished,0)=0 AND COALESCE(o.install_date_new,o.install_date) BETWEEN CURDATE() - INTERVAL 7 DAY AND CURDATE() + INTERVAL 49 DAY ORDER BY montaz LIMIT 80")->fetchAll(PDO::FETCH_ASSOC);
  if (!$zl) return '';
  $kol = []; foreach ($pdo->query("SELECT order_id, stanowisko, stan, etap FROM przeb_kolejka WHERE stan<>'skonczone' OR koniec_at > NOW() - INTERVAL 3 DAY")->fetchAll(PDO::FETCH_ASSOC) as $k) $kol[(int)$k['order_id']][] = $k['stanowisko'] . ':' . $k['stan'] . ($k['etap'] ? '/' . $k['etap'] : '');
  return "Zlecenia w produkcji (id: klient, miasto, montaż; stany stanowisk):\n" . implode("\n", array_map(fn($z) => "- {$z['id']}: {$z['klient']}" . ($z['miasto'] ? ", {$z['miasto']}" : '') . ", montaż {$z['montaz']}" . (isset($kol[(int)$z['id']]) ? ' [' . implode(', ', $kol[(int)$z['id']]) . ']' : ''), $zl)) . "\n";
}
/** Zgłoszenia produkcji z WhatsApp → kolejki stanowisk / lista kontrolna. Zwraca opisy do dziennika (błędy idą do biura). */
function wa_zapisz_produkcje(PDO $pdo, array $prod, string $autor): array {
  require_once __DIR__ . '/przebieg.php'; przeb_schemat($pdo);
  $o = [];
  foreach ($prod as $p) {
    $oid = (int)($p['zlecenie_id'] ?? 0); if (!$oid) continue;
    $st = $pdo->prepare('SELECT id FROM orders WHERE id=? AND COALESCE(is_deleted,0)=0'); $st->execute([$oid]); if (!$st->fetchColumn()) continue;
    $kto = $autor . ' (WhatsApp)'; $s = (string)$p['stanowisko']; $a = (string)$p['akcja']; $opis = trim((string)($p['opis'] ?? ''));
    try {
      if ($s === 'skrecanie') {
        if (in_array($a, ['skonczone', 'czesc'], true)) przeb_checklista_ustaw($pdo, $oid, 'zamontowane_warsztat', true, $kto);
        if ($a === 'problem') harm_pytanie_dodaj($pdo, "Skręcanie – problem przy zleceniu " . harm_klient($pdo, $oid) . ": $opis", $oid, [], 'daniel', 'whatsapp');
        harm_zmiana_zapisz($pdo, null, 'whatsapp', 'produkcja', 'Skręcanie: ' . ['zaczynam' => 'zaczęto', 'skonczone' => 'skręcone', 'czesc' => 'skręcone częściowo', 'problem' => 'PROBLEM', 'etap' => 'w toku'][$a] . ' – ' . harm_klient($pdo, $oid) . ($opis !== '' ? " ($opis)" : '') . ' · ' . $kto, [], null, null, [$oid]);
        $o[] = "skręcanie $oid: $a"; continue;
      }
      if (!isset(PRZEB_STANOWISKA[$s])) continue;
      $st = $pdo->prepare("SELECT id FROM przeb_kolejka WHERE stanowisko=? AND order_id=? ORDER BY stan='skonczone', id DESC LIMIT 1"); $st->execute([$s, $oid]); $kid = (int)$st->fetchColumn();
      if (!$kid) { $pdo->prepare("INSERT INTO przeb_kolejka(stanowisko,order_id,poz,stan,etap,utworzono,kto) VALUES(?,?,5,'czeka',?,NOW(),?)")->execute([$s, $oid, $s === 'lakiernia' ? 'szlif' : null, $kto]); $kid = (int)$pdo->lastInsertId(); }
      if ($s === 'lakiernia' && $a === 'etap' && !empty($p['etap']) && $p['etap'] !== 'brak') { przeb_lakier_etap($pdo, $kid, (string)$p['etap'], $kto); $o[] = "lakiernia $oid: {$p['etap']}"; continue; }
      if ($s === 'lakiernia' && $a === 'skonczone') { przeb_lakier_etap($pdo, $kid, 'gotowe', $kto); $o[] = "lakiernia $oid: gotowe"; continue; }
      $akcja = ['zaczynam' => 'zaczynam', 'skonczone' => 'skonczone', 'czesc' => 'skonczone', 'problem' => 'problem', 'etap' => 'zaczynam'][$a] ?? null; if (!$akcja) continue;
      przeb_stanowisko_akcja($pdo, $kid, $akcja, $kto, $a === 'czesc' ? 'część: ' . $opis : ($a === 'problem' ? ($opis ?: 'zgłoszony problem') : ''));
      $o[] = "$s $oid: $a";
    } catch (Throwable $e) { harm_pytanie_dodaj($pdo, "WhatsApp od $autor – nie udało się zapisać ($s, zlecenie $oid, $a): " . $e->getMessage(), $oid, [], 'daniel', 'whatsapp'); }
  }
  return $o;
}
/** Paczka nowych wiadomości jednego montera → raport(y), odpowiedź, pytanie do biura. */
/** Kamil i Daniel (HARMONOGRAM_UZYTKOWNICY) piszą na WhatsApp jak w czacie Harmonogramu AI – pełny dostęp do zleceń, dostaw z maili i grafiku.
 *  Wiadomość zaczynająca się od „raport” idzie jak od montera (do testów). */
function wa_czy_czat(?array $n, array $wiad): bool {
  if (!$n || !(int)$n['user_id']) return false;
  if (!in_array((int)$n['user_id'], array_map('intval', explode(',', (string)envv('HARMONOGRAM_UZYTKOWNICY', '1,2'))), true)) return false;
  $pierwsza = trim((string)($wiad[0]['transkrypcja'] ?? $wiad[0]['tekst'] ?? ''));
  return !preg_match('/^raport\b/iu', $pierwsza);
}
function wa_przez_czat(PDO $pdo, string $tel, array $n, array $wiad): array {
  $user = harm_uzytkownik($pdo, (int)$n['user_id']);
  $t = implode("\n", array_filter(array_map(fn($w) => match ($w['typ']) { 'audio' => (string)$w['transkrypcja'], 'image' => '[zdjęcie' . ($w['tekst'] ? ': ' . $w['tekst'] : '') . ' – zdjęcia z WhatsApp widać w panelu]', default => (string)$w['tekst'] }, $wiad)));
  $pdo->prepare("INSERT INTO harm_czat(user_id,autor,rola,tresc,utworzono) VALUES(?,?,'user',?,NOW())")->execute([(int)$user['id'], $user['full_name'], "(WhatsApp) " . $t]);
  $id = harm_odpowiedz($pdo, $user);
  $r = $pdo->query('SELECT tresc, akcje_json FROM harm_czat WHERE id=' . $id)->fetch(PDO::FETCH_ASSOC);
  $odp = preg_replace(['/\*\*(.+?)\*\*/u', '/^#+\s*/mu', '/^\|.*\|$/mu'], ['*$1*', '', ''], (string)$r['tresc']);   // WhatsApp: *pogrubienie*, bez tabel
  $odp = trim(preg_replace("/\n{3,}/", "\n\n", $odp));
  if (mb_strlen($odp) > 3500) $odp = mb_substr($odp, 0, 3400) . "…\n\n(dalej w panelu)";
  if (!empty($r['akcje_json'])) $odp .= "\n\n👉 Propozycje do zatwierdzenia: https://panel.smartmeble.pl/frontend/harmonogram_ai.html";
  $pdo->prepare('UPDATE wa_wiadomosci SET stan=? WHERE id IN (' . implode(',', array_map(fn($w) => (int)$w['id'], $wiad)) . ')')->execute(['przetworzona']);
  wa_wyslij_tekst($pdo, $tel, $odp, 'AI');
  return ['raporty' => [], 'odpowiedz' => $odp, 'do_biura' => null];
}
// ── poranne listy na WhatsApp (Kamil 28.12: Daniel, technolodzy, Dominika, Bartek – każdy swoje; podsumowanie do Kamila i Daniela) ──
const WA_LISTA_SZABLON = 'Dzień dobry {{1}}! Na dziś w panelu SMART MEBLE: {{2}}. Odpisz „lista”, a wyślę szczegóły.';
function wa_html_na_tekst(string $h): string {
  $h = preg_replace(['/<li[^>]*>/i', '/<\/(p|h\d|li|ul|div)>/i', '/<br\s*\/?>/i', '/<\/?b>|<\/?strong>/i'], ["\n• ", "\n", "\n", '*'], $h);
  $t = html_entity_decode(strip_tags($h), ENT_QUOTES, 'UTF-8');
  return trim(preg_replace(["/[ \t]+/", "/\n\s*\n+/", '/\*\s*\*/'], [' ', "\n", ''], $t));
}
/** Wysyła poranne listy: okno 24 h otwarte → od razu tekst; inaczej szablon „lista_na_dzis”, a pełna lista czeka na odpowiedź „lista”. Zwraca linie podsumowania. */
function wa_poranne_listy(PDO $pdo, array $listy, bool $proba = false): array {
  $odb = array_map('intval', explode(',', (string)envv('PRZEB_WA_LISTY', '2,3,4,6,28')));
  $wynik = [];
  foreach ($odb as $uid) {
    if (empty($listy[$uid])) continue;
    $st = $pdo->prepare('SELECT telefon, nazwa, jezyk FROM wa_numery WHERE user_id=? AND aktywny=1 ORDER BY id LIMIT 1'); $st->execute([$uid]); $n = $st->fetch(PDO::FETCH_ASSOC);
    $u = harm_uzytkownik($pdo, $uid); $imie = $u ? harm_imie($u) : ('#' . $uid);
    if (!$n) { $wynik[] = "{$imie}: brak numeru WhatsApp (tylko mail)"; continue; }
    [$tytul, $html] = $listy[$uid];
    $tekst = "*Na dziś – {$tytul}*\n" . wa_html_na_tekst($html);
    if (mb_strlen($tekst) > 3300) $tekst = mb_substr($tekst, 0, 3200) . "…\n(reszta w mailu i w panelu)";
    $tekst .= "\n\nPanel: https://panel.smartmeble.pl/frontend/przebieg.html";
    if ($proba) { $wynik[] = "{$imie}: {$tytul} [" . mb_strlen($tekst) . ' zn.]'; continue; }
    harm_stan_zapisz($pdo, 'wa_lista_' . $n['telefon'], json_encode(['dzien' => date('Y-m-d'), 'tekst' => $tekst], JSON_UNESCAPED_UNICODE));
    try {
      if (wa_okno_otwarte($pdo, $n['telefon'])) { wa_wyslij_tekst($pdo, $n['telefon'], $tekst, 'lista na dziś'); harm_stan_zapisz($pdo, 'wa_lista_' . $n['telefon'], ''); $wynik[] = "{$imie}: {$tytul} – wysłana"; }
      else { $sk = mb_substr(preg_replace('/\s+/u', ' ', $tytul), 0, 200); wa_wyslij_szablon($pdo, $n['telefon'], 'lista_na_dzis', 'pl', [$imie, $sk], 'lista na dziś', str_replace(['{{1}}', '{{2}}'], [$imie, $sk], WA_LISTA_SZABLON));
        $wynik[] = "{$imie}: {$tytul} – powiadomienie (szczegóły po odpowiedzi)"; }
    } catch (Throwable $e) { $wynik[] = "{$imie}: BŁĄD WhatsApp – " . mb_substr($e->getMessage(), 0, 120); }
  }
  return $wynik;
}
/** Odpowiedź „lista” na poranne powiadomienie → wysyła czekającą listę. */
function wa_lista_czekajaca(PDO $pdo, string $tel, array $wiad): bool {
  $t = mb_strtolower(trim(implode(' ', array_map(fn($w) => (string)($w['tekst'] ?: $w['transkrypcja']), $wiad))));
  if (!preg_match('/^(lista|list|список|szczegóły|pokaż|tak)\b/u', $t) || mb_strlen($t) > 40) return false;
  $j = json_decode((string)harm_stan($pdo, 'wa_lista_' . $tel, ''), true);
  if (!is_array($j) || ($j['dzien'] ?? '') !== date('Y-m-d')) return false;
  wa_wyslij_tekst($pdo, $tel, (string)$j['tekst'], 'lista na dziś');
  harm_stan_zapisz($pdo, 'wa_lista_' . $tel, '');
  $pdo->prepare('UPDATE wa_wiadomosci SET stan=? WHERE id IN (' . implode(',', array_map(fn($w) => (int)$w['id'], $wiad)) . ')')->execute(['przetworzona']);
  return true;
}
function wa_przetworz_paczke(PDO $pdo, string $tel, array $wiad): array {
  if (wa_lista_czekajaca($pdo, $tel, $wiad)) return ['raporty' => [], 'odpowiedz' => 'lista na dziś', 'do_biura' => null];
  $n = wa_numer($pdo, $tel);
  if (wa_czy_czat($n, $wiad)) return wa_przez_czat($pdo, $tel, $n, $wiad);
  $tresc = [['type' => 'text', 'text' => wa_kontekst($pdo, $n, $tel) . "\nNOWE WIADOMOŚCI MONTERA:"]];
  $zdjec = 0;
  foreach ($wiad as $w) {
    $t = "[{$w['kiedy']}] " . match ($w['typ']) { 'audio' => 'głosówka (zamieniona na tekst): ' . ($w['transkrypcja'] ?: '[nie udało się odczytać]'), 'image' => 'zdjęcie' . ($w['tekst'] ? ' z podpisem: ' . $w['tekst'] : ''),
      'video' => 'film' . ($w['transkrypcja'] ? ' (dźwięk: ' . $w['transkrypcja'] . ')' : '') . ($w['tekst'] ? ' – ' . $w['tekst'] : ''), default => (string)$w['tekst'] };
    $tresc[] = ['type' => 'text', 'text' => $t];
    if ($w['typ'] === 'image' && $w['plik'] && $zdjec < WA_ZDJEC_DO_AI && is_file($p = wa_katalog() . '/' . $w['plik']) && filesize($p) < 4.5 * 1024 * 1024) {
      $tresc[] = ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => strtok((string)$w['mime'], ';') ?: 'image/jpeg', 'data' => base64_encode(file_get_contents($p))]]; $zdjec++;
    }
  }
  $r = harm_claude($pdo, 'whatsapp', ['model' => HARM_MODEL, 'max_tokens' => 4000, 'system' => wa_system(),
    'output_config' => ['effort' => 'low', 'format' => ['type' => 'json_schema', 'schema' => WA_RAPORT_SCHEMAT]], 'messages' => [['role' => 'user', 'content' => $tresc]]]);
  if (($r['stop_reason'] ?? '') === 'refusal') throw new WaBlad('AI odmówiło przetworzenia wiadomości.');
  $j = json_decode(harm_tekst($r), true);
  if (!is_array($j)) throw new WaBlad('AI zwróciło nieczytelny wynik.');
  return wa_zapisz_wynik($pdo, $tel, $n, $wiad, $j);
}
function wa_zapisz_wynik(PDO $pdo, string $tel, ?array $n, array $wiad, array $j): array {
  $autor = wa_nazwa_numeru($n, $tel); $user = $n && $n['user_id'] ? harm_uzytkownik($pdo, (int)$n['user_id']) : null;
  $kto = $user ?: ['id' => 0, 'full_name' => $autor];
  $jez = preg_match('/^[a-z]{2}$/', (string)$j['jezyk']) ? $j['jezyk'] : 'pl';
  if ($n && $jez !== $n['jezyk']) $pdo->prepare('UPDATE wa_numery SET jezyk=? WHERE id=?')->execute([$jez, $n['id']]);
  $ids = [];
  foreach ((array)$j['raporty'] as $rp) {
    $oid = (int)($rp['zlecenie_id'] ?? 0) ?: null;
    if ($oid) { $st = $pdo->prepare('SELECT id FROM orders WHERE id=? AND COALESCE(is_deleted,0)=0'); $st->execute([$oid]); if (!$st->fetchColumn()) $oid = null; }
    $dzien = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$rp['dzien']) && abs(strtotime($rp['dzien']) - time()) < 10 * 86400 ? $rp['dzien'] : date('Y-m-d');
    $pola = [$oid, $oid && !empty($rp['zlecenie_pewne']) ? 1 : 0, $dzien, $jez, mb_substr((string)$rp['podsumowanie'], 0, 2000), (string)$rp['zrobione'],
      isset($rp['postep_procent']) ? max(0, min(100, (int)$rp['postep_procent'])) : null, (string)$rp['problemy'] ?: null, (string)$rp['materialy'] ?: null, $rp['pytanie_do_montera'] ?: null];
    $rid = (int)($rp['aktualizuj_raport_id'] ?? 0);
    if ($rid) { $st = $pdo->prepare('SELECT id FROM harm_raporty WHERE id=? AND telefon=?'); $st->execute([$rid, $tel]); $rid = (int)$st->fetchColumn(); }
    if ($rid) $pdo->prepare('UPDATE harm_raporty SET order_id=?, zlecenie_pewne=?, dzien=?, jezyk=?, podsumowanie=?, zrobione=?, postep=?, problemy=?, materialy=?, pytanie=?, sprawdzil=NULL, sprawdzono=NULL, zmieniono=NOW() WHERE id=?')->execute(array_merge($pola, [$rid]));
    else { $pdo->prepare('INSERT INTO harm_raporty(order_id,zlecenie_pewne,dzien,jezyk,podsumowanie,zrobione,postep,problemy,materialy,pytanie,telefon,user_id,autor,utworzono,zmieniono) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,NOW(),NOW())')
        ->execute(array_merge($pola, [$tel, $user ? (int)$user['id'] : null, $autor])); $rid = (int)$pdo->lastInsertId(); }
    $dd = [];
    foreach ((array)$rp['do_dorobienia'] as $d) if (trim((string)$d['co']) !== '') {
      $pdo->prepare('INSERT INTO harm_do_dorobienia(raport_id,order_id,co,opis,ilosc,pilne,utworzono,zmieniono) VALUES(?,?,?,?,?,?,NOW(),NOW())')
        ->execute([$rid, $oid, mb_substr(trim($d['co']), 0, 255), trim((string)$d['opis']) ?: null, mb_substr(trim((string)$d['ilosc']), 0, 40) ?: null, !empty($d['pilne']) ? 1 : 0]);
      $dd[] = trim($d['co']) . ($d['ilosc'] ? " ({$d['ilosc']})" : '') . (!empty($d['pilne']) ? ' – PILNE' : '');
    }
    $kl = $oid ? harm_klient($pdo, $oid) : 'zlecenie nieustalone';
    harm_zmiana_zapisz($pdo, $kto, 'whatsapp', 'raport', ($j['rodzaj'] === 'uzupelnienie' ? 'Uzupełnienie raportu' : 'Raport z montażu') . " – {$kl}: " . harm_skrot($rp['podsumowanie'], 300),
      array_merge(isset($pola[6]) && $pola[6] !== null ? ["postęp: {$pola[6]}%"] : [], $rp['problemy'] ? ['problemy: ' . $rp['problemy']] : [], $rp['materialy'] ? ['brakuje: ' . $rp['materialy']] : [], array_map(fn($x) => 'do dorobienia: ' . $x, $dd)),
      null, null, $oid ? [$oid] : []);
    $ids[] = $rid;
  }
  if (!empty($j['produkcja'])) wa_zapisz_produkcje($pdo, (array)$j['produkcja'], $autor);
  if (!empty($j['do_biura'])) harm_pytanie_dodaj($pdo, "WhatsApp od {$autor}: " . $j['do_biura'], ($ids && ($o = $pdo->query('SELECT order_id FROM harm_raporty WHERE id=' . (int)$ids[0])->fetchColumn())) ? (int)$o : null, [], 'daniel', 'whatsapp');
  $pdo->prepare('UPDATE wa_wiadomosci SET stan=?, raport_id=? WHERE id IN (' . implode(',', array_map(fn($w) => (int)$w['id'], $wiad)) . ')')->execute(['przetworzona', $ids[0] ?? null]);
  $odp = trim((string)$j['odpowiedz']);
  if ($odp !== '') wa_wyslij_tekst($pdo, $tel, $odp, 'AI', $ids[0] ?? null);
  return ['raporty' => $ids, 'odpowiedz' => $odp, 'do_biura' => $j['do_biura'] ?? null];
}

/** Cron co minutę: pliki, nagrania, a potem paczki wiadomości po chwili ciszy. */
function wa_przebieg(PDO $pdo, callable $log): void {
  wa_schemat($pdo);
  foreach ($pdo->query("SELECT * FROM wa_wiadomosci WHERE kierunek='in' AND stan='nowa' ORDER BY id LIMIT 20")->fetchAll(PDO::FETCH_ASSOC) as $w) {
    try { wa_pobierz_media($pdo, $w); $pdo->prepare("UPDATE wa_wiadomosci SET stan='gotowa' WHERE id=?")->execute([$w['id']]); }
    catch (Throwable $e) {
      $log("plik {$w['id']}: " . $e->getMessage());
      $pdo->prepare("UPDATE wa_wiadomosci SET stan=IF(utworzono < NOW() - INTERVAL 30 MINUTE,'gotowa','nowa'), blad=? WHERE id=?")->execute([mb_substr($e->getMessage(), 0, 500), $w['id']]);
    }
  }
  $tel = $pdo->query("SELECT telefon, MIN(kiedy) od, MAX(kiedy) do FROM wa_wiadomosci WHERE kierunek='in' AND stan IN ('gotowa','nowa') GROUP BY telefon HAVING SUM(stan='nowa')=0")->fetchAll(PDO::FETCH_ASSOC);
  foreach ($tel as $t) {
    if (strtotime($t['do']) > time() - WA_CISZA_MIN * 60 && strtotime($t['od']) > time() - WA_MAKS_CZEKANIA_MIN * 60) continue;   // monter jeszcze pisze
    $st = $pdo->prepare("SELECT * FROM wa_wiadomosci WHERE telefon=? AND kierunek='in' AND stan='gotowa' ORDER BY kiedy, id"); $st->execute([$t['telefon']]);
    $wiad = $st->fetchAll(PDO::FETCH_ASSOC); if (!$wiad) continue;
    try { $w = wa_przetworz_paczke($pdo, $t['telefon'], $wiad); $log(wa_tel_ladnie($t['telefon']) . ': ' . count($wiad) . ' wiad. → raporty ' . implode(',', $w['raporty']) . ($w['do_biura'] ? ' + pytanie do biura' : '')); }
    catch (Throwable $e) {
      $log('BŁĄD ' . wa_tel_ladnie($t['telefon']) . ': ' . $e->getMessage());
      if (str_contains($e->getMessage(), 'pulę')) return;
      if (strtotime($t['od']) < time() - 3600) $pdo->prepare("UPDATE wa_wiadomosci SET stan='blad', blad=? WHERE telefon=? AND kierunek='in' AND stan='gotowa'")->execute([mb_substr($e->getMessage(), 0, 500), $t['telefon']]);
    }
  }
  $pdo->exec("DELETE FROM wa_wiadomosci WHERE stan='nieznany' AND kiedy < NOW() - INTERVAL 30 DAY");   // obce numery – nie trzymamy dłużej
}

/** 18:00 – przypomnienie dla monterów, którzy mieli dziś montaż i nic nie napisali. */
const WA_PRZYPOMNIENIE = [
  'pl' => 'Cześć %s, przypominam o raporcie z dzisiejszego montażu (%s). Napisz albo nagraj krótko: co zrobione, problemy, co trzeba dorobić. Zdjęcia mile widziane.',
  'uk' => 'Привіт, %s! Нагадую про звіт з сьогоднішнього монтажу (%s). Напиши або надиктуй коротко: що зроблено, проблеми, що треба доробити. Фото вітаються.',
  'en' => 'Hi %s, a reminder about today\'s installation report (%s). Write or record briefly: what was done, any problems, what needs to be remade. Photos welcome.',
];
function wa_przypomnij(PDO $pdo, callable $log, bool $naSucho = false): void {
  wa_schemat($pdo);
  $st = $pdo->query("SELECT n.telefon, n.jezyk, u.full_name, GROUP_CONCAT(DISTINCT TRIM(CONCAT(COALESCE(o.client_first_name,''),' ',COALESCE(o.client_last_name,''))) SEPARATOR ', ') klienci
    FROM work_schedule_entries w JOIN wa_numery n ON n.user_id=w.user_id AND n.aktywny=1 AND n.przypominaj=1 JOIN users u ON u.id=w.user_id LEFT JOIN orders o ON o.id=w.order_id
    WHERE w.work_date=CURDATE() AND w.work_mode='install'
      AND NOT EXISTS (SELECT 1 FROM wa_wiadomosci m WHERE m.telefon=n.telefon AND m.kierunek='in' AND m.kiedy >= CURDATE() + INTERVAL 12 HOUR)
    GROUP BY n.telefon, n.jezyk, u.full_name");
  foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $m) {
    $imie = harm_imie($m); $jez = isset(WA_PRZYPOMNIENIE[$m['jezyk']]) ? $m['jezyk'] : ($m['jezyk'] === 'ru' ? 'uk' : 'pl');
    $klienci = harm_skrot($m['klienci'] ?: 'montaż', 60);
    if ($naSucho) { $log("[próba] {$imie} " . wa_tel_ladnie($m['telefon']) . " ({$jez}): {$klienci}"); continue; }
    try {
      if (wa_okno_otwarte($pdo, $m['telefon'])) wa_wyslij_tekst($pdo, $m['telefon'], sprintf(WA_PRZYPOMNIENIE[$jez], $imie, $klienci), 'przypomnienie 18:00');
      else wa_wyslij_szablon($pdo, $m['telefon'], 'przypomnienie_raportu', $jez, [$imie, $klienci], 'przypomnienie 18:00', sprintf(WA_PRZYPOMNIENIE[$jez], $imie, $klienci));
      $log("przypomnienie: {$imie} ({$jez})");
    } catch (Throwable $e) { $log("BŁĄD przypomnienia {$imie}: " . $e->getMessage()); }
  }
}

// ── odczyty dla panelu i konektora ──
function wa_raporty(PDO $pdo, array $f): array {
  wa_schemat($pdo);
  $w = ['1=1']; $p = [];
  if (!empty($f['dzien'])) { $w[] = 'r.dzien=?'; $p[] = harm_data($f['dzien'], 'dzien'); }
  if (!empty($f['od'])) { $w[] = 'r.dzien>=?'; $p[] = harm_data($f['od'], 'od'); }
  if (!empty($f['zlecenie'])) { $w[] = 'r.order_id=?'; $p[] = (int)$f['zlecenie']; }
  if (!empty($f['niesprawdzone'])) $w[] = 'r.sprawdzono IS NULL';
  $lim = max(1, min(300, (int)($f['limit'] ?? 100)));
  $st = $pdo->prepare("SELECT r.*, DATE_FORMAT(r.utworzono,'%Y-%m-%d %H:%i') kiedy FROM harm_raporty r WHERE " . implode(' AND ', $w) . " ORDER BY r.dzien DESC, r.id DESC LIMIT {$lim}");
  $st->execute($p); $r = $st->fetchAll(PDO::FETCH_ASSOC);
  foreach ($r as &$x) {
    $x['klient'] = $x['order_id'] ? harm_klient($pdo, (int)$x['order_id']) : null;
    $s = $pdo->prepare('SELECT id, co, opis, ilosc, pilne, stan FROM harm_do_dorobienia WHERE raport_id=? ORDER BY id'); $s->execute([$x['id']]); $x['do_dorobienia'] = $s->fetchAll(PDO::FETCH_ASSOC);
    $s = $pdo->prepare("SELECT id, kierunek, typ, tekst, transkrypcja, plik, stan, DATE_FORMAT(kiedy,'%H:%i') g FROM wa_wiadomosci WHERE raport_id=? ORDER BY kiedy, id"); $s->execute([$x['id']]); $x['wiadomosci'] = $s->fetchAll(PDO::FETCH_ASSOC);
  }
  return $r;
}
function wa_do_dorobienia(PDO $pdo, array $f): array {
  wa_schemat($pdo);
  $w = []; $p = [];
  $w[] = !empty($f['wszystkie']) ? '1=1' : "d.stan='nowe'";
  if (!empty($f['zlecenie'])) { $w[] = 'd.order_id=?'; $p[] = (int)$f['zlecenie']; }
  $st = $pdo->prepare("SELECT d.*, DATE_FORMAT(d.utworzono,'%Y-%m-%d %H:%i') kiedy, r.autor, r.dzien FROM harm_do_dorobienia d LEFT JOIN harm_raporty r ON r.id=d.raport_id WHERE " . implode(' AND ', $w) . ' ORDER BY d.pilne DESC, d.id DESC LIMIT 300');
  $st->execute($p); $r = $st->fetchAll(PDO::FETCH_ASSOC);
  foreach ($r as &$x) { $x['klient'] = $x['order_id'] ? harm_klient($pdo, (int)$x['order_id']) : null; $x['stan_nazwa'] = WA_DOROBIENIE_STAN[$x['stan']] ?? $x['stan']; }
  return $r;
}
function wa_dorobienie_zmien(PDO $pdo, array $user, int $id, array $a, string $zrodlo): array {
  $st = $pdo->prepare('SELECT * FROM harm_do_dorobienia WHERE id=?'); $st->execute([$id]); $d = $st->fetch(PDO::FETCH_ASSOC);
  if (!$d) throw new HarmBlad('Nie ma takiej pozycji.');
  $zm = [];
  if (isset($a['stan'])) { if (!isset(WA_DOROBIENIE_STAN[$a['stan']])) throw new HarmBlad('Nieznany stan.'); $zm['stan'] = $a['stan']; }
  if (array_key_exists('zamowienie_id', $a)) { $oid = (int)$a['zamowienie_id'] ?: null; if ($oid) mcp_zamowienie($pdo, $oid); $zm['order_id'] = $oid; }
  foreach (['co', 'opis', 'ilosc'] as $k) if (isset($a[$k])) $zm[$k] = trim((string)$a[$k]);
  if (isset($a['pilne'])) $zm['pilne'] = $a['pilne'] ? 1 : 0;
  if (isset($a['correction_id'])) $zm['correction_id'] = (int)$a['correction_id'];
  if (!$zm) return ['ok' => true];
  $pdo->prepare('UPDATE harm_do_dorobienia SET ' . implode(',', array_map(fn($k) => "$k=?", array_keys($zm))) . ', kto=?, zmieniono=NOW() WHERE id=?')->execute(array_merge(array_values($zm), [$user['full_name'], $id]));
  $opis = isset($zm['stan']) ? 'Do dorobienia „' . $d['co'] . '” → ' . WA_DOROBIENIE_STAN[$zm['stan']] : 'Zmieniono pozycję do dorobienia „' . $d['co'] . '”';
  harm_zmiana_zapisz($pdo, $user, $zrodlo, 'dorobienie', $opis . ($d['order_id'] ? ' – ' . harm_klient($pdo, (int)$d['order_id']) : ''), [], null, null, $d['order_id'] ? [(int)$d['order_id']] : []);
  return ['ok' => true, 'ZAPISANO' => true];
}
function wa_numery(PDO $pdo): array {
  wa_schemat($pdo);
  $r = $pdo->query("SELECT n.*, u.full_name, (SELECT DATE_FORMAT(MAX(kiedy),'%Y-%m-%d %H:%i') FROM wa_wiadomosci m WHERE m.telefon=n.telefon AND m.kierunek='in') ostatnio FROM wa_numery n LEFT JOIN users u ON u.id=n.user_id ORDER BY n.aktywny DESC, u.full_name, n.nazwa")->fetchAll(PDO::FETCH_ASSOC);
  $obce = $pdo->query("SELECT telefon, MAX(nazwa_wa) nazwa_wa, COUNT(*) ile, DATE_FORMAT(MAX(kiedy),'%Y-%m-%d %H:%i') ostatnio, SUBSTRING_INDEX(GROUP_CONCAT(COALESCE(tekst,typ) ORDER BY id DESC SEPARATOR '\n'), '\n', 1) ostatnia
    FROM wa_wiadomosci WHERE kierunek='in' AND stan='nieznany' GROUP BY telefon ORDER BY MAX(kiedy) DESC")->fetchAll(PDO::FETCH_ASSOC);
  foreach ($r as &$x) $x['telefon_ladnie'] = wa_tel_ladnie($x['telefon']);
  foreach ($obce as &$x) $x['telefon_ladnie'] = wa_tel_ladnie($x['telefon']);
  return ['numery' => $r, 'obce' => $obce];
}
function wa_numer_zapisz(PDO $pdo, array $user, array $a): void {
  wa_schemat($pdo);
  $tel = wa_tel((string)($a['telefon'] ?? ''));
  if (!preg_match('/^\d{10,15}$/', $tel)) throw new HarmBlad('Podaj numer telefonu, np. 600 100 200 albo +380 …');
  $uid = (int)($a['user_id'] ?? 0) ?: null; $jez = isset(WA_JEZYKI[$a['jezyk'] ?? '']) ? $a['jezyk'] : 'pl';
  $pdo->prepare('INSERT INTO wa_numery(telefon,user_id,nazwa,jezyk,aktywny,przypominaj,utworzono) VALUES(?,?,?,?,?,?,NOW()) ON DUPLICATE KEY UPDATE user_id=VALUES(user_id), nazwa=VALUES(nazwa), jezyk=VALUES(jezyk), aktywny=VALUES(aktywny), przypominaj=VALUES(przypominaj)')
    ->execute([$tel, $uid, trim((string)($a['nazwa'] ?? '')), $jez, isset($a['aktywny']) ? ($a['aktywny'] ? 1 : 0) : 1, isset($a['przypominaj']) ? ($a['przypominaj'] ? 1 : 0) : 1]);
  // wiadomości, które przyszły zanim numer był na liście – do przetworzenia (tylko z ostatnich 2 dni)
  if (!isset($a['aktywny']) || $a['aktywny']) $pdo->prepare("UPDATE wa_wiadomosci SET stan=IF(media_id IS NOT NULL AND typ IN ('image','audio','video','document'),'nowa','gotowa') WHERE telefon=? AND stan='nieznany' AND kiedy > NOW() - INTERVAL 2 DAY")->execute([$tel]);
  $n = wa_numer($pdo, $tel);
  harm_zmiana_zapisz($pdo, $user, 'panel', 'whatsapp', 'Numer WhatsApp ' . wa_tel_ladnie($tel) . ' → ' . wa_nazwa_numeru($n, $tel) . ' (' . WA_JEZYKI[$jez] . ')' . (isset($a['aktywny']) && !$a['aktywny'] ? ' – wyłączony' : ''));
}
function wa_rozmowa(PDO $pdo, string $tel, int $lim = 80): array {
  $st = $pdo->prepare("SELECT id, kierunek, typ, tekst, transkrypcja, plik, mime, stan, blad, raport_id, kto, nazwa_wa, DATE_FORMAT(kiedy,'%Y-%m-%d %H:%i') kiedy FROM wa_wiadomosci WHERE telefon=? ORDER BY kiedy DESC, id DESC LIMIT " . max(1, min(300, $lim)));
  $st->execute([wa_tel($tel)]); return array_reverse($st->fetchAll(PDO::FETCH_ASSOC));
}
/** Wiadomość od Kamila/Daniela do montera (z panelu albo konektora). Poza 24 h od ostatniej wiadomości montera WhatsApp na to nie pozwala. */
function wa_napisz(PDO $pdo, array $user, string $tel, string $tekst, string $zrodlo): array {
  wa_schemat($pdo);
  $tel = wa_tel($tel); $n = wa_numer($pdo, $tel);
  if (!$n) throw new HarmBlad('Tego numeru nie ma na liście pracowników WhatsApp.');
  if (!wa_okno_otwarte($pdo, $tel)) throw new HarmBlad(wa_nazwa_numeru($n, $tel) . ' nie pisał(a) od ponad doby – WhatsApp pozwala wtedy wysłać tylko zatwierdzony szablon (np. przypomnienie o raporcie). Zadzwoń albo poczekaj, aż napisze.');
  $id = wa_wyslij_tekst($pdo, $tel, $tekst, harm_imie($user));
  harm_zmiana_zapisz($pdo, $user, $zrodlo, 'whatsapp', 'WhatsApp do ' . wa_nazwa_numeru($n, $tel) . ': ' . harm_skrot($tekst, 200));
  return ['ok' => true, 'ZAPISANO' => true, 'wyslano_do' => wa_nazwa_numeru($n, $tel)];
}
