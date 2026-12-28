<?php
// Harmonogram AI – etap 0 planu „Smart Meble – panel, Harmonogram AI, Asystent AI” (zaakceptowany przez Kamila 19.12.2026).
// Wspólny czat Kamila i Daniela z Claude (Claude API, klucz ANTHROPIC_API_KEY w config/.env), widoki harmonogramu z konfiguracji,
// pytania od AI, dostawy z skrzynki zamowienia@, kolejka zleceń zmian i licznik kosztów API.
// Zasady (decyzja Kamila 22.12.2026): polecenia Kamila i Daniela o grafiku, etapach i dostawach panel zapisuje OD RAZU (z możliwością cofnięcia);
// pozostałe zmiany (normy, dane zamówień, zmiany w systemie, sugestie AI) czekają na decyzję Kamila. Liczby liczy kod; wszystko w dzienniku.

require_once __DIR__ . '/mcp_grafik.php';
require_once __DIR__ . '/harm_dziennik.php';   // dziennik zmian, ustalenia, decyzje Kamila   // narzędzia konektora (grafik, zamówienia, podgląd/zatwierdzanie/cofanie)

const HARM_MODEL = 'claude-sonnet-5-5';
const HARM_MODEL_TANI = 'claude-haiku-5-5';   // wstępne przesiewanie poczty (ok. 20× taniej); bez serwerowego modelu zapasowego
const HARM_URL = 'https://api.anthropic.com/v1/messages';
// ceny USD za 1 mln tokenów (cennik z 2026-11): [wejście, wyjście, odczyt cache, zapis cache 5 min]
const HARM_CENY = ['sonnet' => [2.0, 10.0, 0.10, 2.50], 'opus' => [5.0, 25.0, 0.50, 6.25], 'haiku' => [0.10, 0.50, 0.01, 0.125]];
const HARM_ETAPY = ['rozpiska' => 'Rozpiska', 'zamowienie' => 'Zamówienie materiałów', 'dostawa' => 'Dostawa', 'produkcja' => 'Produkcja (stolarnia)', 'montaz' => 'Montaż'];
const HARM_ETAP_STATUSY = ['planowany', 'w_toku', 'zrobiony', 'wstrzymany'];
const HARM_HISTORIA = 40;          // ile ostatnich wiadomości czatu dostaje model
const HARM_MAKS_KROKOW = 14;       // pętla narzędzi w jednej odpowiedzi

class HarmBlad extends Exception {}

// ───────────────────────── baza ─────────────────────────
function harm_schemat(PDO $pdo): void {
  static $ok = false; if ($ok) return; $ok = true;
  mcp_schemat($pdo);
  $t = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
  $pdo->exec("CREATE TABLE IF NOT EXISTS harm_czat (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id INT UNSIGNED NULL, autor VARCHAR(120) NOT NULL, rola ENUM('user','ai','system') NOT NULL,
    tresc MEDIUMTEXT NOT NULL, akcje_json MEDIUMTEXT NULL, utworzono DATETIME NOT NULL, KEY (utworzono))$t");
  $pdo->exec("CREATE TABLE IF NOT EXISTS harm_stan (klucz VARCHAR(60) PRIMARY KEY, wartosc MEDIUMTEXT NULL, zmieniono DATETIME NOT NULL)$t");
  $pdo->exec("CREATE TABLE IF NOT EXISTS harm_api_koszty (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, kiedy DATETIME NOT NULL, zrodlo VARCHAR(20) NOT NULL, model VARCHAR(60) NOT NULL,
    tok_in INT UNSIGNED NOT NULL, tok_out INT UNSIGNED NOT NULL, tok_cache_r INT UNSIGNED NOT NULL, tok_cache_w INT UNSIGNED NOT NULL,
    usd DECIMAL(10,5) NOT NULL, KEY (kiedy))$t");
  $pdo->exec("CREATE TABLE IF NOT EXISTS harm_etapy (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, order_id INT NOT NULL, etap VARCHAR(20) NOT NULL,
    plan_od DATE NULL, plan_do DATE NULL, fakt_od DATE NULL, fakt_do DATE NULL, godziny DECIMAL(7,1) NULL,
    osoby VARCHAR(255) NULL, status VARCHAR(20) NOT NULL DEFAULT 'planowany', notatka VARCHAR(500) NULL,
    zmienil INT UNSIGNED NULL, zmieniono DATETIME NOT NULL, UNIQUE KEY (order_id, etap), KEY (plan_od), KEY (plan_do))$t");
  $pdo->exec("CREATE TABLE IF NOT EXISTS harm_normy (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, rodzaj VARCHAR(120) NOT NULL UNIQUE, opis VARCHAR(500) NULL,
    godz_warsztat DECIMAL(7,1) NULL, godz_montaz DECIMAL(7,1) NULL, jednostka VARCHAR(40) NOT NULL DEFAULT 'szt.',
    zmienil INT UNSIGNED NULL, zmieniono DATETIME NOT NULL)$t");
  $pdo->exec("CREATE TABLE IF NOT EXISTS harm_dostawy (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, order_id INT NULL, dostawca VARCHAR(190) NULL, co TEXT NULL, typ VARCHAR(30) NULL,
    data_zamowienia DATE NULL, termin_dostawy DATE NULL, status VARCHAR(20) NOT NULL DEFAULT 'zamowione',
    przypisanie ENUM('pewne','do_przypisania','reczne','nie_dotyczy') NOT NULL, mail_id INT UNSIGNED NULL,
    utworzono DATETIME NOT NULL, zmieniono DATETIME NULL, KEY (order_id), KEY (termin_dostawy), KEY (przypisanie))$t");
  $pdo->exec("CREATE TABLE IF NOT EXISTS harm_poczta_stan (folder VARCHAR(190) PRIMARY KEY, uidvalidity BIGINT UNSIGNED NOT NULL, ostatni_uid BIGINT UNSIGNED NOT NULL, sprawdzono DATETIME NOT NULL)$t");
  $pdo->exec("CREATE TABLE IF NOT EXISTS harm_poczta_maile (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, message_id VARCHAR(250) NOT NULL UNIQUE, folder VARCHAR(190) NOT NULL, uid BIGINT UNSIGNED NOT NULL,
    od VARCHAR(250) NULL, do_kogo VARCHAR(250) NULL, temat VARCHAR(400) NULL, data DATETIME NULL, zalaczniki VARCHAR(1000) NULL,
    wynik VARCHAR(30) NOT NULL, analiza_json MEDIUMTEXT NULL, utworzono DATETIME NOT NULL, KEY (data))$t");
  $pdo->exec("CREATE TABLE IF NOT EXISTS harm_pytania (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tresc TEXT NOT NULL, order_id INT NULL, opcje_json TEXT NULL, do_kogo VARCHAR(20) NOT NULL DEFAULT 'obaj',
    zrodlo VARCHAR(20) NOT NULL DEFAULT 'czat', ref_dostawa INT UNSIGNED NULL, status ENUM('otwarte','odpowiedziane','anulowane') NOT NULL DEFAULT 'otwarte',
    odpowiedz TEXT NULL, odpowiedzial INT UNSIGNED NULL, utworzono DATETIME NOT NULL, odpowiedziano DATETIME NULL, KEY (status))$t");
  $pdo->exec("CREATE TABLE IF NOT EXISTS harm_widoki (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, config_json MEDIUMTEXT NOT NULL, opis VARCHAR(300) NOT NULL, user_id INT UNSIGNED NULL, utworzono DATETIME NOT NULL)$t");
  $pdo->exec("CREATE TABLE IF NOT EXISTS harm_propozycje (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, kod CHAR(10) NOT NULL UNIQUE, user_id INT UNSIGNED NOT NULL, rodzaj VARCHAR(20) NOT NULL, opis VARCHAR(300) NOT NULL,
    plan_json MEDIUMTEXT NOT NULL, przed_json MEDIUMTEXT NULL, stan ENUM('podglad','zapisana','cofnieta','odrzucona') NOT NULL DEFAULT 'podglad',
    utworzono DATETIME NOT NULL, zapisano DATETIME NULL, zapisal INT UNSIGNED NULL, cofnieto DATETIME NULL)$t");
  $pdo->exec("CREATE TABLE IF NOT EXISTS harm_zlecenia_zmian (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tytul VARCHAR(200) NOT NULL, opis TEXT NOT NULL, uzasadnienie TEXT NULL, przyklad TEXT NULL,
    priorytet VARCHAR(10) NOT NULL DEFAULT 'sredni', status VARCHAR(20) NOT NULL DEFAULT 'nowe', user_id INT UNSIGNED NULL, autor VARCHAR(120) NULL,
    utworzono DATETIME NOT NULL, zmieniono DATETIME NULL)$t");
  harm_schemat_dziennik($pdo);
  $kol = $pdo->query("SHOW COLUMNS FROM harm_zlecenia_zmian LIKE 'rodzaj'")->fetch();
  if (!$kol) $pdo->exec("ALTER TABLE harm_zlecenia_zmian ADD rodzaj VARCHAR(20) NOT NULL DEFAULT 'zmiana' AFTER id, ADD decyzja_komentarz TEXT NULL, ADD decyzja_kto INT UNSIGNED NULL, ADD decyzja_kiedy DATETIME NULL");
  $pdo->exec("CREATE TABLE IF NOT EXISTS harm_dziennik (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id INT UNSIGNED NULL, kto VARCHAR(120) NULL, akcja VARCHAR(40) NOT NULL, opis VARCHAR(1000) NOT NULL,
    dane_json MEDIUMTEXT NULL, utworzono DATETIME NOT NULL, KEY (utworzono))$t");
}

function harm_stan(PDO $pdo, string $k, $dom = null) {
  $st = $pdo->prepare('SELECT wartosc FROM harm_stan WHERE klucz=?'); $st->execute([$k]); $v = $st->fetchColumn();
  return $v === false ? $dom : $v;
}
function harm_stan_zapisz(PDO $pdo, string $k, $v): void {
  $pdo->prepare('INSERT INTO harm_stan(klucz,wartosc,zmieniono) VALUES(?,?,NOW()) ON DUPLICATE KEY UPDATE wartosc=VALUES(wartosc), zmieniono=NOW()')->execute([$k, $v]);
}
function harm_dziennik(PDO $pdo, ?array $user, string $akcja, string $opis, $dane = null): void {
  $pdo->prepare('INSERT INTO harm_dziennik(user_id,kto,akcja,opis,dane_json,utworzono) VALUES(?,?,?,?,?,NOW())')
    ->execute([$user ? (int)$user['id'] : null, $user['full_name'] ?? 'AI', $akcja, mb_substr($opis, 0, 1000), $dane === null ? null : json_encode($dane, JSON_UNESCAPED_UNICODE)]);
}

// ───────────────────────── dostęp ─────────────────────────
/** Lista w .env HARMONOGRAM_UZYTKOWNICY (domyślnie Kamil=1, Daniel=2), tylko Administrator/Super Admin, sprawdzana przy każdym żądaniu. */
function harm_dozwoleni(): array { return array_values(array_filter(array_map('intval', explode(',', (string)envv('HARMONOGRAM_UZYTKOWNICY', '1,2'))))); }
function harm_moze(array $u): bool {
  return in_array((int)$u['id'], harm_dozwoleni(), true) && in_array((int)$u['role_id'], [1, 999], true) && (int)($u['is_active'] ?? 1) === 1;
}
function harm_uzytkownik(PDO $pdo, int $id): ?array {
  $st = $pdo->prepare('SELECT id, full_name, email, role_id, COALESCE(is_active,1) is_active FROM users WHERE id=?'); $st->execute([$id]);
  return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}
/** Zalogowany użytkownik z dostępem do Harmonogramu AI albo błąd 401/403. */
function harm_wymagaj(PDO $pdo): array {
  $me = auth_user();
  if (!$me) json_err('unauthorized', 401);
  $u = harm_uzytkownik($pdo, (int)($me['uid'] ?? ($me['id'] ?? 0)));
  if (!$u || !harm_moze($u)) json_err('forbidden', 403, ['details' => 'Harmonogram AI jest dostępny tylko dla Kamila i Daniela.']);
  return $u;
}
function harm_imie(array $u): string { return trim(explode(' ', trim((string)$u['full_name']))[0]) ?: (string)$u['full_name']; }

// ───────────────────────── koszty API ─────────────────────────
function harm_cena(string $model): array {
  foreach (HARM_CENY as $k => $c) if (str_contains($model, $k)) return $c;
  return HARM_CENY['opus'];   // nieznany model – licz drożej
}
function harm_koszt_zapisz(PDO $pdo, string $zrodlo, string $model, array $u): float {
  [$ci, $co, $cr, $cw] = harm_cena($model);
  $in = (int)($u['input_tokens'] ?? 0); $out = (int)($u['output_tokens'] ?? 0);
  $r = (int)($u['cache_read_input_tokens'] ?? 0); $w = (int)($u['cache_creation_input_tokens'] ?? 0);
  $usd = ($in * $ci + $out * $co + $r * $cr + $w * $cw) / 1e6;
  $pdo->prepare('INSERT INTO harm_api_koszty(kiedy,zrodlo,model,tok_in,tok_out,tok_cache_r,tok_cache_w,usd) VALUES(NOW(),?,?,?,?,?,?,?)')
    ->execute([$zrodlo, $model, $in, $out, $r, $w, round($usd, 5)]);
  harm_koszty_ostrzez($pdo);
  return $usd;
}
function harm_pula(PDO $pdo): float { return (float)harm_stan($pdo, 'pula_usd', envv('HARMONOGRAM_PULA_USD', '120')); }
function harm_koszty(PDO $pdo): array {
  $q = fn($w) => (float)$pdo->query("SELECT COALESCE(SUM(usd),0) FROM harm_api_koszty WHERE $w")->fetchColumn();
  $mies = $q("kiedy >= DATE_FORMAT(CURDATE(),'%Y-%m-01')"); $pula = harm_pula($pdo);
  $dzien = (int)date('j'); $dniMies = (int)date('t');
  return ['dzis' => round($q('kiedy >= CURDATE()'), 2), 'wczoraj' => round($q('kiedy >= CURDATE() - INTERVAL 1 DAY AND kiedy < CURDATE()'), 2),
    'miesiac' => round($mies, 2), 'lacznie' => round($q('1'), 2), 'pula' => $pula, 'procent' => $pula > 0 ? (int)round($mies / $pula * 100) : 0,
    'prognoza_miesiac' => round($mies / max(1, $dzien) * $dniMies, 2)];
}
function harm_koszty_tekst(array $k): string {
  $f = fn($v) => number_format((float)$v, 2, ',', ' ');
  return "API Claude: wczoraj {$f($k['wczoraj'])} USD · " . mb_strtolower(harm_miesiac_nazwa((int)date('n'))) . " {$f($k['miesiac'])} z {$f($k['pula'])} USD ({$k['procent']}%) · łącznie {$f($k['lacznie'])} USD";
}
function harm_miesiac_nazwa(int $m): string { return ['', 'Styczeń', 'Luty', 'Marzec', 'Kwiecień', 'Maj', 'Czerwiec', 'Lipiec', 'Sierpień', 'Wrzesień', 'Październik', 'Listopad', 'Grudzień'][$m]; }
/** Mail do Kamila, gdy wydatki w miesiącu przekroczą 80% puli (raz w miesiącu). */
function harm_koszty_ostrzez(PDO $pdo): void {
  $k = harm_koszty($pdo); $klucz = 'ostrzezenie_' . date('Y-m');
  if ($k['procent'] < 80 || harm_stan($pdo, $klucz)) return;
  harm_stan_zapisz($pdo, $klucz, date('c'));
  foreach (harm_odbiorcy_kosztow($pdo) as $u) if ($u['email'])
    @smtp_send($u['email'], envv('SMTP_FROM', 'powiadomienia@smartmeble.pl'), 'Panel – Harmonogram AI', 'API Claude: wykorzystano ' . $k['procent'] . '% miesięcznej puli',
      '<p>Wydatki na API Claude w tym miesiącu: <b>' . number_format($k['miesiac'], 2, ',', ' ') . ' USD</b> z ' . number_format($k['pula'], 2, ',', ' ') . ' USD (' . $k['procent'] . '%).</p><p>Prognoza na cały miesiąc: ' . number_format($k['prognoza_miesiac'], 2, ',', ' ') . ' USD. Po przekroczeniu 100% czat Harmonogramu AI zatrzyma się do zmiany puli albo następnego miesiąca.</p>');
}
function harm_odbiorcy_kosztow(PDO $pdo): array {
  $ids = array_values(array_filter(array_map('intval', explode(',', (string)envv('HARMONOGRAM_KOSZTY_DLA', '1')))));
  return array_values(array_filter(array_map(fn($i) => harm_uzytkownik($pdo, $i), $ids)));
}

// ───────────────────────── Claude API ─────────────────────────
/** Jedno wywołanie Messages API (surowe HTTP – panel nie ma menedżera pakietów). Zapisuje koszt. */
function harm_claude(PDO $pdo, string $zrodlo, array $req): array {
  $klucz = (string)envv('ANTHROPIC_API_KEY', '');
  if ($klucz === '') throw new HarmBlad('Brak klucza Claude API w ustawieniach panelu.');
  $k = harm_koszty($pdo);
  if ($k['pula'] > 0 && $k['miesiac'] >= $k['pula']) throw new HarmBlad('Wykorzystano miesięczną pulę API (' . $k['pula'] . ' USD). Zmień pulę albo poczekaj do następnego miesiąca.');
  $req = $req + ['model' => HARM_MODEL, 'max_tokens' => 16000];   // ustawienia z wywołania mają pierwszeństwo
  if (!str_contains($req['model'], 'haiku')) $req['fallbacks'] = 'default';   // przy odmowie filtra bezpieczeństwa serwer sam ponowi na modelu zapasowym (Haiku tego nie ma)
  $body = json_encode($req, JSON_UNESCAPED_UNICODE);
  for ($proba = 0; ; $proba++) {
    $ch = curl_init(HARM_URL);
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 240, CURLOPT_CONNECTTIMEOUT => 15,
      CURLOPT_HTTPHEADER => ['x-api-key: ' . $klucz, 'anthropic-version: 2023-06-01', 'anthropic-beta: server-side-fallback-2026-07-01', 'content-type: application/json']]);
    $odp = curl_exec($ch); $kod = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch);
    $r = is_string($odp) ? json_decode($odp, true) : null;
    if ($kod === 200 && is_array($r)) break;
    if ($proba < 2 && ($odp === false || in_array($kod, [408, 429, 500, 502, 503, 504, 529], true))) { sleep($proba ? 6 : 2); continue; }
    $msg = $r['error']['message'] ?? ($err ?: 'HTTP ' . $kod);
    error_log('[panel] harmonogram claude ' . $kod . ': ' . $msg);
    throw new HarmBlad($kod === 429 || $kod === 529 ? 'Claude jest chwilowo przeciążony – spróbuj za minutę.' : 'Błąd połączenia z Claude (' . $kod . ').');
  }
  harm_koszt_zapisz($pdo, $zrodlo, (string)($r['model'] ?? HARM_MODEL), (array)($r['usage'] ?? []));
  return $r;
}
function harm_tekst(array $r): string {
  $t = ''; foreach ((array)($r['content'] ?? []) as $b) if (($b['type'] ?? '') === 'text') $t .= $b['text'];
  return trim($t);
}

// ───────────────────────── widoki (konfiguracja) ─────────────────────────
const HARM_WIDOK_DOMYSLNY = [
  'widoki' => [
    ['id' => 'tydzien', 'typ' => 'tydzien', 'tytul' => 'Tydzień', 'grupuj' => 'zlecenie', 'pokaz_etapy' => true, 'pokaz_dostawy' => true, 'pokaz_weekend' => false],
    ['id' => 'os', 'typ' => 'os', 'tytul' => 'Oś czasu zleceń', 'tygodni' => 8, 'tylko_z_etapami' => false, 'sortuj' => 'montaz', 'ukryj_statusy' => []],
    ['id' => 'obciazenie', 'typ' => 'obciazenie', 'tytul' => 'Obciążenie', 'tygodni' => 4, 'godzin_dzien' => 8],
  ],
  'domyslny' => 'tydzien',
  'kolory_etapow' => ['rozpiska' => '#60a5fa', 'zamowienie' => '#f59e0b', 'dostawa' => '#a78bfa', 'produkcja' => '#34d399', 'montaz' => '#f87171'],
  'liczniki' => ['pytania', 'do_przypisania', 'dostawy_7dni', 'koszt_api'],
];
const HARM_WIDOK_OPCJE = [   // dozwolone opcje każdego typu widoku: [typ, dopuszczalne wartości|null]
  'tydzien' => ['grupuj' => ['zlecenie', 'osoba', 'ekipa', 'tryb'], 'pokaz_etapy' => 'bool', 'pokaz_dostawy' => 'bool', 'pokaz_weekend' => 'bool', 'tylko_tryby' => 'lista'],
  'os' => ['tygodni' => 'int:2:26', 'tylko_z_etapami' => 'bool', 'sortuj' => ['montaz', 'klient', 'numer', 'start'], 'ukryj_statusy' => 'lista', 'grupuj' => ['brak', 'status', 'osoba_rozpisujaca']],
  'obciazenie' => ['tygodni' => 'int:1:12', 'godzin_dzien' => 'int:4:16'],
];
const HARM_LICZNIKI = ['do_zatwierdzenia' => 'Do zatwierdzenia (Kamil)', 'pytania' => 'Otwarte pytania', 'do_przypisania' => 'Maile do przypisania', 'dostawy_7dni' => 'Dostawy w 7 dni', 'koszt_api' => 'Koszt API', 'montaze_7dni' => 'Montaże w 7 dni', 'etapy_dzis' => 'Etapy na dziś'];

function harm_widok(PDO $pdo): array {
  $r = $pdo->query('SELECT id, config_json, opis, utworzono FROM harm_widoki ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
  if (!$r) return ['wersja' => 0, 'config' => HARM_WIDOK_DOMYSLNY, 'opis' => 'domyślny'];
  return ['wersja' => (int)$r['id'], 'config' => json_decode($r['config_json'], true), 'opis' => $r['opis'], 'utworzono' => $r['utworzono']];
}
/** Sprawdza konfigurację od AI – przepuszcza tylko znane typy i opcje (renderer nie wykona niczego spoza listy). */
function harm_widok_sprawdz(array $c): array {
  $o = ['widoki' => [], 'domyslny' => '', 'kolory_etapow' => HARM_WIDOK_DOMYSLNY['kolory_etapow'], 'liczniki' => []];
  foreach ((array)($c['widoki'] ?? []) as $i => $w) {
    $typ = (string)($w['typ'] ?? '');
    if (!isset(HARM_WIDOK_OPCJE[$typ])) throw new HarmBlad("Nieznany typ widoku „{$typ}” (dozwolone: tydzien, os, obciazenie). Nowy typ widoku wymaga zlecenia zmiany.");
    $id = preg_replace('/[^a-z0-9_]/', '', strtolower((string)($w['id'] ?? $typ . $i))) ?: $typ . $i;
    $n = ['id' => $id, 'typ' => $typ, 'tytul' => mb_substr(trim((string)($w['tytul'] ?? $typ)), 0, 40)];
    foreach ($w as $k => $v) {
      if (in_array($k, ['id', 'typ', 'tytul'], true)) continue;
      $def = HARM_WIDOK_OPCJE[$typ][$k] ?? null;
      if ($def === null) throw new HarmBlad("Widok „{$typ}” nie ma opcji „{$k}”. Dostępne: " . implode(', ', array_keys(HARM_WIDOK_OPCJE[$typ])) . '. Inna opcja wymaga zlecenia zmiany.');
      if ($def === 'bool') $n[$k] = (bool)$v;
      elseif ($def === 'lista') $n[$k] = array_values(array_map(fn($x) => mb_substr((string)$x, 0, 60), (array)$v));
      elseif (is_string($def) && str_starts_with($def, 'int:')) { [, $min, $max] = explode(':', $def); $n[$k] = max((int)$min, min((int)$max, (int)$v)); }
      elseif (is_array($def)) { if (!in_array($v, $def, true)) throw new HarmBlad("Opcja „{$k}” widoku „{$typ}” przyjmuje: " . implode(', ', $def) . '.'); $n[$k] = $v; }
    }
    $o['widoki'][] = $n;
  }
  if (!$o['widoki']) throw new HarmBlad('Konfiguracja musi mieć co najmniej jeden widok.');
  if (count($o['widoki']) > 8) throw new HarmBlad('Najwyżej 8 widoków.');
  $ids = array_column($o['widoki'], 'id');
  $o['domyslny'] = in_array($c['domyslny'] ?? '', $ids, true) ? $c['domyslny'] : $ids[0];
  foreach ((array)($c['kolory_etapow'] ?? []) as $e => $kol) if (isset(HARM_ETAPY[$e]) && preg_match('/^#[0-9a-fA-F]{6}$/', (string)$kol)) $o['kolory_etapow'][$e] = $kol;
  foreach ((array)($c['liczniki'] ?? HARM_WIDOK_DOMYSLNY['liczniki']) as $l) if (isset(HARM_LICZNIKI[$l]) && !in_array($l, $o['liczniki'], true)) $o['liczniki'][] = $l;
  return $o;
}
function harm_widok_zapisz(PDO $pdo, ?array $user, array $config, string $opis): int {
  $c = harm_widok_sprawdz($config);
  $pdo->prepare('INSERT INTO harm_widoki(config_json,opis,user_id,utworzono) VALUES(?,?,?,NOW())')->execute([json_encode($c, JSON_UNESCAPED_UNICODE), mb_substr($opis, 0, 300), $user ? (int)$user['id'] : null]);
  $id = (int)$pdo->lastInsertId();
  harm_dziennik($pdo, $user, 'widok', 'Zmiana wyglądu zakładki (wersja ' . $id . '): ' . $opis);
  return $id;
}
/** Cofnięcie = nowa wersja z treścią poprzedniej (historia zostaje). */
function harm_widok_cofnij(PDO $pdo, ?array $user): int {
  $r = $pdo->query('SELECT id, config_json FROM harm_widoki ORDER BY id DESC LIMIT 2')->fetchAll(PDO::FETCH_ASSOC);
  $poprz = count($r) > 1 ? json_decode($r[1]['config_json'], true) : HARM_WIDOK_DOMYSLNY;
  return harm_widok_zapisz($pdo, $user, $poprz, 'cofnięcie do poprzedniego wyglądu' . (count($r) > 1 ? ' (wersja ' . $r[1]['id'] . ')' : ' (domyślny)'));
}

// ───────────────────────── etapy, normy, dostawy ─────────────────────────
function harm_data(?string $v, string $pole): ?string {
  if ($v === null || trim((string)$v) === '') return null;
  $d = DateTime::createFromFormat('Y-m-d', trim($v));
  if (!$d || $d->format('Y-m-d') !== trim($v)) throw new HarmBlad("Pole {$pole}: data w formacie RRRR-MM-DD.");
  return $d->format('Y-m-d');
}
function harm_etapy_lista(PDO $pdo, array $a): array {
  $w = ['1=1']; $p = [];
  if (!empty($a['zamowienie_id'])) { $w[] = 'e.order_id=?'; $p[] = (int)$a['zamowienie_id']; }
  if (!empty($a['od'])) { $w[] = 'COALESCE(e.plan_do,e.plan_od,e.fakt_do) >= ?'; $p[] = harm_data($a['od'], 'od'); }
  if (!empty($a['do'])) { $w[] = 'COALESCE(e.plan_od,e.plan_do,e.fakt_od) <= ?'; $p[] = harm_data($a['do'], 'do'); }
  $st = $pdo->prepare("SELECT e.id, e.order_id zamowienie_id, TRIM(CONCAT(COALESCE(o.client_first_name,''),' ',COALESCE(o.client_last_name,''))) klient, o.install_city miasto,
      e.etap, DATE_FORMAT(e.plan_od,'%Y-%m-%d') plan_od, DATE_FORMAT(e.plan_do,'%Y-%m-%d') plan_do, DATE_FORMAT(e.fakt_od,'%Y-%m-%d') fakt_od, DATE_FORMAT(e.fakt_do,'%Y-%m-%d') fakt_do,
      e.godziny, e.osoby, e.status, e.notatka FROM harm_etapy e JOIN orders o ON o.id=e.order_id WHERE " . implode(' AND ', $w) . ' ORDER BY COALESCE(e.plan_od,e.fakt_od), e.order_id LIMIT 500');
  $st->execute($p);
  return $st->fetchAll(PDO::FETCH_ASSOC);
}

function harm_kod(): string { return substr(str_replace(['+', '/', '='], '', base64_encode(random_bytes(12))), 0, 10); }
function harm_propozycja(PDO $pdo, array $user, string $rodzaj, string $opis, array $plan, array $podglad): array {
  $pdo->exec("UPDATE harm_propozycje SET stan='odrzucona' WHERE stan='podglad' AND utworzono < NOW() - INTERVAL 14 DAY");
  $kod = harm_kod();
  $pdo->prepare("INSERT INTO harm_propozycje(kod,user_id,rodzaj,opis,plan_json,utworzono) VALUES(?,?,?,?,?,NOW())")
    ->execute([$kod, (int)$user['id'], $rodzaj, mb_substr($opis, 0, 300), json_encode($plan, JSON_UNESCAPED_UNICODE)]);
  return ['PODGLAD' => 'Nic jeszcze nie zapisano.', 'kod' => $kod, 'opis' => $opis, 'zmiany' => $podglad];
}

function harm_t_etapy_zmien(PDO $pdo, array $user, array $a): array {
  $plan = []; $podglad = [];
  $pob = $pdo->prepare("SELECT order_id, etap, DATE_FORMAT(plan_od,'%Y-%m-%d') plan_od, DATE_FORMAT(plan_do,'%Y-%m-%d') plan_do, DATE_FORMAT(fakt_od,'%Y-%m-%d') fakt_od, DATE_FORMAT(fakt_do,'%Y-%m-%d') fakt_do, godziny, osoby, status, notatka FROM harm_etapy WHERE order_id=? AND etap=?");
  foreach ((array)($a['zmiany'] ?? []) as $i => $z) {
    $oid = (int)($z['zamowienie_id'] ?? 0); $etap = (string)($z['etap'] ?? '');
    $zam = mcp_zamowienie($pdo, $oid);
    if (!isset(HARM_ETAPY[$etap])) throw new HarmBlad('Zmiana ' . ($i + 1) . ': etap musi być jednym z: ' . implode(', ', array_keys(HARM_ETAPY)) . '.');
    $pob->execute([$oid, $etap]); $przed = $pob->fetch(PDO::FETCH_ASSOC) ?: null;
    if (!empty($z['usun'])) { if (!$przed) throw new HarmBlad("Zamówienie #{$oid} nie ma etapu {$etap}."); $plan[] = ['order_id' => $oid, 'etap' => $etap, 'usun' => true, 'przed' => $przed];
      $podglad[] = "{$zam['klient']} (zlecenie {$oid}): usuń etap " . HARM_ETAPY[$etap]; continue; }
    $po = $przed ?: ['order_id' => $oid, 'etap' => $etap, 'plan_od' => null, 'plan_do' => null, 'fakt_od' => null, 'fakt_do' => null, 'godziny' => null, 'osoby' => null, 'status' => 'planowany', 'notatka' => null];
    foreach (['plan_od', 'plan_do', 'fakt_od', 'fakt_do'] as $k) if (array_key_exists($k, $z)) $po[$k] = harm_data($z[$k], $k);
    if (array_key_exists('godziny', $z)) $po['godziny'] = $z['godziny'] === null || $z['godziny'] === '' ? null : max(0, min(9999, round((float)$z['godziny'], 1)));
    if (array_key_exists('osoby', $z)) $po['osoby'] = mb_substr(is_array($z['osoby']) ? implode(', ', $z['osoby']) : (string)$z['osoby'], 0, 255) ?: null;
    if (array_key_exists('notatka', $z)) $po['notatka'] = mb_substr((string)$z['notatka'], 0, 500) ?: null;
    if (array_key_exists('status', $z)) { if (!in_array($z['status'], HARM_ETAP_STATUSY, true)) throw new HarmBlad('Status etapu: ' . implode(', ', HARM_ETAP_STATUSY) . '.'); $po['status'] = $z['status']; }
    if ($po['plan_od'] && $po['plan_do'] && $po['plan_do'] < $po['plan_od']) throw new HarmBlad("#{$oid} {$etap}: plan_do przed plan_od.");
    $plan[] = ['order_id' => $oid, 'etap' => $etap, 'po' => $po, 'przed' => $przed];
    $nazwyPol = ['plan_od' => 'plan od', 'plan_do' => 'plan do', 'fakt_od' => 'faktycznie od', 'fakt_do' => 'faktycznie do', 'godziny' => 'godziny', 'osoby' => 'osoby', 'status' => 'status', 'notatka' => 'notatka'];
    $opisZm = []; foreach ($nazwyPol as $k => $nk) if ((string)($przed[$k] ?? '') !== (string)($po[$k] ?? '')) { $f = fn($v) => $v === null || $v === '' ? '—' : (preg_match('/^\d{4}-\d\d-\d\d$/', (string)$v) ? harm_dzien_krotki($v) : $v); $opisZm[] = $nk . ': ' . $f($przed[$k] ?? null) . ' → ' . $f($po[$k] ?? null); }
    $podglad[] = "{$zam['klient']} (zlecenie {$oid}) – " . HARM_ETAPY[$etap] . ($przed ? '' : ' (nowy)') . ': ' . ($opisZm ? implode('; ', $opisZm) : 'bez zmian');
  }
  if (!$plan) throw new HarmBlad('Brak zmian.');
  if (count($plan) > 200) throw new HarmBlad('Najwyżej 200 zmian w jednej paczce.');
  return harm_propozycja($pdo, $user, 'etapy', (string)($a['opis'] ?? 'Etapy zleceń'), $plan, $podglad);
}

function harm_t_normy_zmien(PDO $pdo, array $user, array $a): array {
  $plan = []; $podglad = [];
  $pob = $pdo->prepare('SELECT rodzaj, opis, godz_warsztat, godz_montaz, jednostka FROM harm_normy WHERE rodzaj=?');
  foreach ((array)($a['normy'] ?? []) as $n) {
    $rodz = mb_substr(trim((string)($n['rodzaj'] ?? '')), 0, 120); if ($rodz === '') throw new HarmBlad('Norma bez nazwy rodzaju pracy.');
    $pob->execute([$rodz]); $przed = $pob->fetch(PDO::FETCH_ASSOC) ?: null;
    if (!empty($n['usun'])) { $plan[] = ['rodzaj' => $rodz, 'usun' => true, 'przed' => $przed]; $podglad[] = "usuń normę „{$rodz}”"; continue; }
    $po = ['rodzaj' => $rodz, 'opis' => mb_substr((string)($n['opis'] ?? ($przed['opis'] ?? '')), 0, 500) ?: null,
      'godz_warsztat' => isset($n['godz_warsztat']) ? round((float)$n['godz_warsztat'], 1) : ($przed['godz_warsztat'] ?? null),
      'godz_montaz' => isset($n['godz_montaz']) ? round((float)$n['godz_montaz'], 1) : ($przed['godz_montaz'] ?? null),
      'jednostka' => mb_substr((string)($n['jednostka'] ?? ($przed['jednostka'] ?? 'szt.')), 0, 40)];
    $plan[] = ['rodzaj' => $rodz, 'po' => $po, 'przed' => $przed];
    $podglad[] = "„{$rodz}” na {$po['jednostka']}: stolarnia " . ($po['godz_warsztat'] ?? '—') . ' h, montaż ' . ($po['godz_montaz'] ?? '—') . ' h' . ($przed ? ' (było: ' . ($przed['godz_warsztat'] ?? '—') . ' / ' . ($przed['godz_montaz'] ?? '—') . ')' : ' (nowa)');
  }
  if (!$plan) throw new HarmBlad('Brak norm.');
  return harm_propozycja($pdo, $user, 'normy', (string)($a['opis'] ?? 'Normy czasu'), $plan, $podglad);
}

// ── czytelne opisy (zamiast „Dostawa #731 … zlecenie #272”) ──
function harm_dzien_krotki(?string $d): string {
  if (!$d) return '';
  $t = strtotime($d); return ['nd', 'pn', 'wt', 'śr', 'cz', 'pt', 'sb'][(int)date('w', $t)] . ' ' . date('d.m', $t) . (date('Y', $t) !== date('Y') ? '.' . date('Y', $t) : '');
}
function harm_klient(PDO $pdo, ?int $oid): string {
  static $c = [];
  if (!$oid) return '';
  if (!isset($c[$oid])) { $st = $pdo->prepare("SELECT TRIM(CONCAT(COALESCE(client_first_name,''),' ',COALESCE(client_last_name,''))) FROM orders WHERE id=?"); $st->execute([$oid]); $c[$oid] = (string)$st->fetchColumn(); }
  return ($c[$oid] !== '' ? $c[$oid] : 'klient?') . ' (zlecenie ' . $oid . ')';
}
function harm_skrot(?string $t, int $n): string { $t = trim(preg_replace('/\s+/u', ' ', (string)$t)); return mb_strlen($t) > $n ? rtrim(mb_substr($t, 0, $n - 1)) . '…' : $t; }
const HARM_DOSTAWA_STATUS = ['zamowione' => 'zamówione', 'potwierdzone' => 'potwierdzone', 'dostarczone' => 'dostarczone', 'anulowane' => 'anulowane'];
/** „Płyty Woodeco PU1506 od Bomar → Sobkowiak (zlecenie 272) · dostawa pt 15.01 · potwierdzone” ($przed – stan przed zmianą, do pokazania różnic). */
function harm_dostawa_opis(PDO $pdo, array $po, ?array $przed = null): string {
  $o = harm_skrot($po['co'] ?? '', 90) ?: 'materiał (bez opisu)';
  $o .= ' · od ' . (harm_skrot(preg_replace('/\s*\(.*$/u', '', (string)($po['dostawca'] ?? '')), 40) ?: 'dostawca?');
  $zm = $przed !== null && (int)($przed['order_id'] ?? 0) !== (int)($po['order_id'] ?? 0);
  if ($po['order_id'] ?? null) $o .= ($zm ? ' → przypisz do: ' : ' → ') . harm_klient($pdo, (int)$po['order_id']);
  elseif ($zm || ($po['przypisanie'] ?? '') === 'nie_dotyczy') $o .= ' → nie dotyczy żadnego zlecenia';
  else $o .= ' → zlecenie nieznane';
  $t = $po['termin_dostawy'] ?? null; $tp = $przed['termin_dostawy'] ?? null;
  if ($przed !== null && $tp !== $t) $o .= ' · dostawa: ' . ($tp ? harm_dzien_krotki($tp) : 'brak') . ' → ' . ($t ? harm_dzien_krotki($t) : 'brak');
  elseif ($t) $o .= ' · dostawa ' . harm_dzien_krotki($t);
  $s = HARM_DOSTAWA_STATUS[$po['status'] ?? ''] ?? (string)($po['status'] ?? '');
  if ($przed !== null && ($przed['status'] ?? '') !== ($po['status'] ?? '')) $o .= ' · ' . (HARM_DOSTAWA_STATUS[$przed['status']] ?? $przed['status']) . ' → ' . $s; else $o .= ' · ' . $s;
  return $o . ' [nr ' . (int)($po['id'] ?? 0) . ']';
}

function harm_t_dostawa_zmien(PDO $pdo, array $user, array $a): array {
  $plan = []; $podglad = [];
  foreach ((array)($a['zmiany'] ?? []) as $z) {
    $st = $pdo->prepare("SELECT id, order_id, dostawca, co, DATE_FORMAT(termin_dostawy,'%Y-%m-%d') termin_dostawy, status, przypisanie FROM harm_dostawy WHERE id=?");
    $st->execute([(int)($z['dostawa_id'] ?? 0)]); $przed = $st->fetch(PDO::FETCH_ASSOC);
    if (!$przed) throw new HarmBlad('Nie ma dostawy #' . (int)($z['dostawa_id'] ?? 0) . '. Sprawdź narzędziem „dostawy”.');
    $po = $przed;
    if (array_key_exists('zamowienie_id', $z)) { if ($z['zamowienie_id']) { mcp_zamowienie($pdo, (int)$z['zamowienie_id']); $po['order_id'] = (int)$z['zamowienie_id']; $po['przypisanie'] = 'reczne'; } else { $po['order_id'] = null; $po['przypisanie'] = 'nie_dotyczy'; } }
    if (array_key_exists('termin_dostawy', $z)) $po['termin_dostawy'] = harm_data($z['termin_dostawy'], 'termin_dostawy');
    if (array_key_exists('status', $z)) { if (!in_array($z['status'], ['zamowione', 'potwierdzone', 'dostarczone', 'anulowane'], true)) throw new HarmBlad('Status dostawy: zamowione, potwierdzone, dostarczone, anulowane.'); $po['status'] = $z['status']; }
    $plan[] = ['id' => (int)$przed['id'], 'po' => $po, 'przed' => $przed];
    $podglad[] = harm_dostawa_opis($pdo, $po, $przed);
  }
  if (!$plan) throw new HarmBlad('Brak zmian.');
  return harm_propozycja($pdo, $user, 'dostawy', (string)($a['opis'] ?? 'Dostawy materiałów'), $plan, $podglad);
}

/** Zapis propozycji (przycisk „Zatwierdź”). */
function harm_zatwierdz(PDO $pdo, array $user, string $kod): array {
  $st = $pdo->prepare('SELECT * FROM harm_propozycje WHERE kod=?'); $st->execute([$kod]); $p = $st->fetch(PDO::FETCH_ASSOC);
  if (!$p) throw new HarmBlad('Nie ma takiej propozycji.');
  if ($p['stan'] !== 'podglad') throw new HarmBlad('Ta propozycja jest już ' . ['zapisana' => 'zapisana', 'cofnieta' => 'cofnięta', 'odrzucona' => 'odrzucona'][$p['stan']] . '.');
  $plan = json_decode($p['plan_json'], true); $uid = (int)$user['id'];
  $pdo->beginTransaction();
  try {
    if ($p['rodzaj'] === 'etapy') {
      $chk = $pdo->prepare("SELECT DATE_FORMAT(plan_od,'%Y-%m-%d') plan_od, DATE_FORMAT(plan_do,'%Y-%m-%d') plan_do, godziny, status FROM harm_etapy WHERE order_id=? AND etap=? FOR UPDATE");
      $del = $pdo->prepare('DELETE FROM harm_etapy WHERE order_id=? AND etap=?');
      $ups = $pdo->prepare('INSERT INTO harm_etapy(order_id,etap,plan_od,plan_do,fakt_od,fakt_do,godziny,osoby,status,notatka,zmienil,zmieniono) VALUES(?,?,?,?,?,?,?,?,?,?,?,NOW())
        ON DUPLICATE KEY UPDATE plan_od=VALUES(plan_od), plan_do=VALUES(plan_do), fakt_od=VALUES(fakt_od), fakt_do=VALUES(fakt_do), godziny=VALUES(godziny), osoby=VALUES(osoby), status=VALUES(status), notatka=VALUES(notatka), zmienil=VALUES(zmienil), zmieniono=NOW()');
      foreach ($plan as $z) {
        $chk->execute([$z['order_id'], $z['etap']]); $t = $chk->fetch(PDO::FETCH_ASSOC) ?: null;
        if (($t === null) !== ($z['przed'] === null) || ($t && ($t['plan_od'] !== $z['przed']['plan_od'] || $t['plan_do'] !== $z['przed']['plan_do'] || $t['status'] !== $z['przed']['status'])))
          throw new HarmBlad("Etap {$z['etap']} zlecenia #{$z['order_id']} zmienił się po przygotowaniu propozycji. Poproś AI o nową.");
        if (!empty($z['usun'])) { $del->execute([$z['order_id'], $z['etap']]); continue; }
        $n = $z['po']; $ups->execute([$z['order_id'], $z['etap'], $n['plan_od'], $n['plan_do'], $n['fakt_od'], $n['fakt_do'], $n['godziny'], $n['osoby'], $n['status'], $n['notatka'], $uid]);
      }
    } elseif ($p['rodzaj'] === 'normy') {
      $del = $pdo->prepare('DELETE FROM harm_normy WHERE rodzaj=?');
      $ups = $pdo->prepare('INSERT INTO harm_normy(rodzaj,opis,godz_warsztat,godz_montaz,jednostka,zmienil,zmieniono) VALUES(?,?,?,?,?,?,NOW()) ON DUPLICATE KEY UPDATE opis=VALUES(opis), godz_warsztat=VALUES(godz_warsztat), godz_montaz=VALUES(godz_montaz), jednostka=VALUES(jednostka), zmienil=VALUES(zmienil), zmieniono=NOW()');
      foreach ($plan as $z) { if (!empty($z['usun'])) { $del->execute([$z['rodzaj']]); continue; } $n = $z['po']; $ups->execute([$n['rodzaj'], $n['opis'], $n['godz_warsztat'], $n['godz_montaz'], $n['jednostka'], $uid]); }
    } elseif ($p['rodzaj'] === 'dostawy') {
      $upd = $pdo->prepare('UPDATE harm_dostawy SET order_id=?, termin_dostawy=?, status=?, przypisanie=?, zmieniono=NOW() WHERE id=?');
      foreach ($plan as $z) { $n = $z['po']; $upd->execute([$n['order_id'], $n['termin_dostawy'], $n['status'], $n['przypisanie'], $z['id']]); }
      // pytania o przypisanie tych dostaw są już nieaktualne
      $ids = array_map(fn($z) => (int)$z['id'], $plan);
      if ($ids) $pdo->exec("UPDATE harm_pytania SET status='odpowiedziane', odpowiedz='przypisano w czacie', odpowiedzial={$uid}, odpowiedziano=NOW() WHERE status='otwarte' AND ref_dostawa IN (" . implode(',', $ids) . ')');
    } else throw new HarmBlad('Nieznany rodzaj propozycji.');
    $pdo->prepare("UPDATE harm_propozycje SET stan='zapisana', zapisano=NOW(), zapisal=? WHERE id=?")->execute([$uid, (int)$p['id']]);
    $pdo->commit();
  } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
  harm_dziennik($pdo, $user, 'zatwierdz', 'Zapisano propozycję AI (' . $p['rodzaj'] . '): ' . $p['opis'], ['kod' => $kod, 'liczba' => count($plan)]);
  return ['ok' => true, 'opis' => $p['opis'], 'liczba' => count($plan)];
}
/** Cofnięcie zapisanej propozycji – przywraca stan sprzed zapisu. */
function harm_cofnij(PDO $pdo, array $user, string $kod): array {
  $st = $pdo->prepare('SELECT * FROM harm_propozycje WHERE kod=?'); $st->execute([$kod]); $p = $st->fetch(PDO::FETCH_ASSOC);
  if (!$p || $p['stan'] !== 'zapisana') throw new HarmBlad('Można cofnąć tylko zapisaną propozycję.');
  $plan = json_decode($p['plan_json'], true);
  $pdo->beginTransaction();
  try {
    if ($p['rodzaj'] === 'etapy') {
      $del = $pdo->prepare('DELETE FROM harm_etapy WHERE order_id=? AND etap=?');
      $ins = $pdo->prepare('INSERT INTO harm_etapy(order_id,etap,plan_od,plan_do,fakt_od,fakt_do,godziny,osoby,status,notatka,zmienil,zmieniono) VALUES(?,?,?,?,?,?,?,?,?,?,?,NOW())');
      foreach ($plan as $z) { $del->execute([$z['order_id'], $z['etap']]); if ($b = $z['przed']) $ins->execute([$z['order_id'], $z['etap'], $b['plan_od'], $b['plan_do'], $b['fakt_od'], $b['fakt_do'], $b['godziny'], $b['osoby'], $b['status'], $b['notatka'], (int)$user['id']]); }
    } elseif ($p['rodzaj'] === 'normy') {
      $del = $pdo->prepare('DELETE FROM harm_normy WHERE rodzaj=?');
      $ins = $pdo->prepare('INSERT INTO harm_normy(rodzaj,opis,godz_warsztat,godz_montaz,jednostka,zmienil,zmieniono) VALUES(?,?,?,?,?,?,NOW())');
      foreach ($plan as $z) { $del->execute([$z['rodzaj']]); if ($b = $z['przed']) $ins->execute([$b['rodzaj'], $b['opis'], $b['godz_warsztat'], $b['godz_montaz'], $b['jednostka'], (int)$user['id']]); }
    } elseif ($p['rodzaj'] === 'dostawy') {
      $upd = $pdo->prepare('UPDATE harm_dostawy SET order_id=?, termin_dostawy=?, status=?, przypisanie=?, zmieniono=NOW() WHERE id=?');
      foreach ($plan as $z) { $b = $z['przed']; $upd->execute([$b['order_id'], $b['termin_dostawy'], $b['status'], $b['przypisanie'], $z['id']]); }
    }
    $pdo->prepare("UPDATE harm_propozycje SET stan='cofnieta', cofnieto=NOW() WHERE id=?")->execute([(int)$p['id']]);
    $pdo->commit();
  } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
  harm_dziennik($pdo, $user, 'cofnij', 'Cofnięto propozycję AI (' . $p['rodzaj'] . '): ' . $p['opis'], ['kod' => $kod]);
  return ['ok' => true];
}

// ───────────────────────── obciążenie (liczy kod) ─────────────────────────
function harm_dni_robocze(string $od, string $do): array {
  $o = []; for ($d = new DateTime($od), $k = new DateTime($do); $d <= $k; $d->modify('+1 day')) if ((int)$d->format('N') <= 5) $o[] = $d->format('Y-m-d');
  return $o;
}
function harm_obciazenie(PDO $pdo, int $tygodni = 4, int $godzinDzien = 8): array {
  $pon = new DateTime('monday this week'); $tyg = [];
  for ($i = 0; $i < $tygodni; $i++) {
    $od = (clone $pon)->modify("+{$i} week")->format('Y-m-d'); $do = (clone $pon)->modify("+{$i} week +6 day")->format('Y-m-d');
    $tyg[$od] = ['od' => $od, 'do' => $do, 'dostepne' => ['warsztat' => 0.0, 'montaz' => 0.0], 'potrzebne' => ['warsztat' => 0.0, 'montaz' => 0.0], 'etapy_bez_godzin' => 0, 'osoby' => ['warsztat' => [], 'montaz' => []]];
  }
  $koniec = end($tyg)['do']; $start = $pon->format('Y-m-d');
  $st = $pdo->prepare("SELECT DATE_FORMAT(w.work_date,'%Y-%m-%d') d, w.work_mode m, COALESCE(w.work_percent,100) p, w.user_id FROM work_schedule_entries w WHERE w.work_date BETWEEN ? AND ? AND w.work_mode IN ('workshop','install')");
  $st->execute([$start, $koniec]);
  foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $k = (new DateTime($r['d']))->modify('monday this week')->format('Y-m-d'); if (!isset($tyg[$k])) continue;
    $kat = $r['m'] === 'workshop' ? 'warsztat' : 'montaz';
    $tyg[$k]['dostepne'][$kat] += (float)$r['p'] / 100 * $godzinDzien; $tyg[$k]['osoby'][$kat][(int)$r['user_id']] = true;
  }
  foreach (harm_etapy_lista($pdo, ['od' => $start, 'do' => $koniec]) as $e) {
    if (!in_array($e['etap'], ['produkcja', 'montaz'], true)) continue;
    $kat = $e['etap'] === 'produkcja' ? 'warsztat' : 'montaz';
    $od = $e['plan_od'] ?: $e['plan_do']; $do = $e['plan_do'] ?: $e['plan_od']; if (!$od) continue;
    $dni = harm_dni_robocze($od, $do) ?: [$od];
    if ($e['godziny'] === null) { foreach (array_unique(array_map(fn($d) => (new DateTime($d))->modify('monday this week')->format('Y-m-d'), $dni)) as $k) if (isset($tyg[$k])) $tyg[$k]['etapy_bez_godzin']++; continue; }
    $naDzien = (float)$e['godziny'] / count($dni);
    foreach ($dni as $d) { $k = (new DateTime($d))->modify('monday this week')->format('Y-m-d'); if (isset($tyg[$k])) $tyg[$k]['potrzebne'][$kat] += $naDzien; }
  }
  foreach ($tyg as &$t) {
    foreach (['warsztat', 'montaz'] as $kat) { $t['dostepne'][$kat] = round($t['dostepne'][$kat], 1); $t['potrzebne'][$kat] = round($t['potrzebne'][$kat], 1); $t['osoby'][$kat] = count($t['osoby'][$kat]); }
  }
  return ['tygodnie' => array_values($tyg), 'godzin_dzien' => $godzinDzien,
    'uwaga' => 'Dostępne = godziny z grafiku (stolarnia/montaż). Potrzebne = godziny wpisane w etapach „produkcja” i „montaż”, rozłożone na dni robocze etapu. Etapy bez godzin są tylko liczone.'];
}

// ───────────────────────── zlecenia zmian (kolejka dla sesji Claude Code) ─────────────────────────
function harm_katalog_zlecen(): string { return dirname(__DIR__, 2) . '/../_private_files/zlecenia-ai'; }
function harm_t_zlecenie(PDO $pdo, array $user, array $a): array {
  $tytul = mb_substr(trim((string)($a['tytul'] ?? '')), 0, 200); $opis = trim((string)($a['opis'] ?? ''));
  if ($tytul === '' || $opis === '') throw new HarmBlad('Zlecenie musi mieć tytuł i opis.');
  $prio = in_array($a['priorytet'] ?? '', ['niski', 'sredni', 'wysoki'], true) ? $a['priorytet'] : 'sredni';
  $rodzaj = ($a['_rodzaj'] ?? '') === 'sugestia' ? 'sugestia' : 'zmiana';
  $pdo->prepare('INSERT INTO harm_zlecenia_zmian(rodzaj,tytul,opis,uzasadnienie,przyklad,priorytet,user_id,autor,utworzono) VALUES(?,?,?,?,?,?,?,?,NOW())')
    ->execute([$rodzaj, $tytul, $opis, (string)($a['uzasadnienie'] ?? '') ?: null, (string)($a['przyklad'] ?? '') ?: null, $prio, (int)$user['id'], $rodzaj === 'sugestia' ? 'AI' : $user['full_name']]);
  $id = (int)$pdo->lastInsertId(); $nr = sprintf('ZZ-%04d', $id);
  if ($rodzaj === 'sugestia') {   // pomysł AI – bez maila, czeka w pasku „Do zatwierdzenia przez Kamila”
    harm_dziennik($pdo, $user, 'sugestia', "Sugestia AI {$nr}: {$tytul}");
    return ['ZAPISANO' => true, 'numer' => $nr, 'informacja' => 'Sugestia czeka na decyzję Kamila (pasek „Do zatwierdzenia przez Kamila”). Nie wykonuj jej, dopóki Kamil nie zaakceptuje.'];
  }
  $zrodlo = (string)($a['_zrodlo'] ?? 'czat Harmonogram AI');
  $md = "# {$nr}: {$tytul}\n\n- Zlecił: {$user['full_name']} ({$zrodlo}), " . date('Y-m-d H:i') . "\n- Priorytet: {$prio}\n- Status: nowe\n\n## Opis\n{$opis}\n\n## Uzasadnienie\n" . ($a['uzasadnienie'] ?? '—') . "\n\n## Przykład\n" . ($a['przyklad'] ?? '—') . "\n";
  $kat = harm_katalog_zlecen(); if (!is_dir($kat)) @mkdir($kat, 02750, true);
  @file_put_contents($kat . '/' . $nr . '.md', $md);
  harm_dziennik($pdo, $user, 'zlecenie', "Nowe zlecenie zmiany {$nr}: {$tytul} ({$zrodlo})");
  $k = harm_uzytkownik($pdo, 1);
  if ($k && $k['email']) @smtp_send($k['email'], envv('SMTP_FROM', 'powiadomienia@smartmeble.pl'), 'Panel – Harmonogram AI', "Nowe zlecenie zmiany {$nr}: {$tytul}",
    '<div style="font:15px/1.5 Arial,sans-serif"><p>Powstało zlecenie zmiany w panelu (zlecił: ' . htmlspecialchars($user['full_name']) . ', ' . htmlspecialchars($zrodlo) . ').</p><h3>' . $nr . ': ' . htmlspecialchars($tytul) . '</h3><p>' . nl2br(htmlspecialchars($opis)) . '</p><p>Aby je zrealizować, napisz w sesji Claude Code panelu: <b>„zrób zlecenia z kolejki”</b>. Na produkcję trafi dopiero po Twojej akceptacji.</p></div>');
  return ['ZAPISANO' => true, 'numer' => $nr, 'informacja' => 'Zlecenie czeka na decyzję Kamila (pasek „Do zatwierdzenia przez Kamila”); po akceptacji realizuje je sesja Claude Code panelu.'];
}

// ───────────────────────── narzędzia dla modelu ─────────────────────────
// Polecenia Kamila i Daniela z tych narzędzi panel zapisuje od razu (decyzja Kamila 22.12.2026); reszta czeka na Kamila.
const HARM_OD_RAZU = ['grafik_zmien', 'przypisania_zmien', 'uwagi_dodaj', 'etapy_zmien', 'dostawy_zmien'];
const HARM_ZAMOWIENIA_POLA_TERMINY = ['data_montazu', 'nowa_data_montazu', 'termin_pomiaru', 'pomiar_wykonany'];
function harm_od_razu(string $nazwa, array $a): bool {
  if (in_array($nazwa, HARM_OD_RAZU, true)) return true;
  if ($nazwa !== 'zamowienia_zmien') return false;   // zamówienia: od razu tylko terminy montażu/pomiaru
  foreach ((array)($a['zmiany'] ?? []) as $z) foreach (array_keys((array)($z['pola'] ?? [])) as $k) if (!in_array($k, HARM_ZAMOWIENIA_POLA_TERMINY, true)) return false;
  return true;
}
function harm_zatwierdzajacy(): array { return array_values(array_filter(array_map('intval', explode(',', (string)envv('HARMONOGRAM_ZATWIERDZA', '1'))))); }
function harm_moze_zatwierdzac(array $u): bool { return in_array((int)$u['id'], harm_zatwierdzajacy(), true); }
function harm_opis_narzedzia(string $nazwa, string $d): string {
  $d = preg_replace(['/PODGLĄD\s*/u', '/PROPOZYCJA\s*/u', '/\s*[–-]\s*niczego nie zapisuje[;.]?/u', '/\s*Zwraca listę zmian i kod; zapis dopiero narzędziem „zatwierdz” po zgodzie użytkownika\./u',
    '/;?\s*zapis (narzędziem „zatwierdz”|przyciskiem „Zatwierdź”)\.?/u', '/\s*\(zapis (narzędziem „zatwierdz”|przyciskiem „Zatwierdź”)\)/u', '/\s*zapis robi człowiek przyciskiem „Zatwierdź”\.?/u'], '', $d);
  $tryb = in_array($nazwa, HARM_OD_RAZU, true) ? 'ZAPISUJE OD RAZU (polecenie Kamila/Daniela; w czacie jest przycisk Cofnij). '
    : ($nazwa === 'zamowienia_zmien' ? 'Same terminy (data_montazu, nowa_data_montazu, termin_pomiaru, pomiar_wykonany) ZAPISUJE OD RAZU; inne pola czekają na decyzję Kamila. '
    : 'CZEKA NA DECYZJĘ KAMILA (pasek „Do zatwierdzenia przez Kamila”). ');
  $d = preg_replace(['/^zmian\b/u', '/^dodania\b/u', '/\s*\(\s*\)/u', '/(grafiku|zamówień)\s+(Akcje|Zmiany)/u'], ['Zmiany', 'Dodanie', '', '$1. $2'], trim($d));
  return $tryb . $d;
}

const HARM_MCP_DOZWOLONE = ['pracownicy', 'zamowienia_szukaj', 'grafik', 'zestawienie_dni', 'przypisania', 'grafik_zmien', 'przypisania_zmien', 'statusy', 'zamowienie', 'zamowienia_zmien', 'uwagi_dodaj', 'historia', 'harmonogram_whatsapp_napisz'];

function harm_narzedzia(): array {
  $o = [];
  foreach (mcp_narzedzia() as $t) if (in_array($t['name'], HARM_MCP_DOZWOLONE, true))
    $o[] = ['name' => $t['name'], 'description' => str_ends_with($t['name'], '_zmien') || $t['name'] === 'uwagi_dodaj' ? harm_opis_narzedzia($t['name'], $t['description']) : $t['description'],
      'input_schema' => $t['inputSchema']];
  require_once __DIR__ . '/przeb_mcp.php';
  foreach (przeb_mcp_narzedzia() as $t) $o[] = ['name' => $t['name'], 'description' => $t['description'], 'input_schema' => $t['inputSchema']];
  $d = ['type' => 'string', 'description' => 'Data RRRR-MM-DD'];
  $etapy = implode(', ', array_keys(HARM_ETAPY));
  $o[] = ['name' => 'etapy', 'description' => "Etapy zleceń ($etapy) z planowanymi i faktycznymi datami, godzinami, osobami i statusem. Filtr: zlecenie albo zakres dat.",
    'input_schema' => ['type' => 'object', 'properties' => ['zamowienie_id' => ['type' => 'integer'], 'od' => $d, 'do' => $d]]];
  $o[] = ['name' => 'etapy_zmien', 'description' => "ZAPISUJE OD RAZU zmiany etapów zleceń (polecenie Kamila/Daniela; w czacie jest przycisk Cofnij). zmiany: [{zamowienie_id, etap ($etapy), plan_od?, plan_do?, fakt_od?, fakt_do?, godziny? (łączne godziny pracy etapu), osoby? (tekst), status? (" . implode('|', HARM_ETAP_STATUSY) . "), notatka?, usun?: true}]. Podawaj tylko zmieniane pola.",
    'input_schema' => ['type' => 'object', 'properties' => ['opis' => ['type' => 'string'], 'zmiany' => ['type' => 'array', 'items' => ['type' => 'object']]], 'required' => ['zmiany']]];
  $o[] = ['name' => 'normy', 'description' => 'Normy czasu pracy (godziny w stolarni i na montażu na jednostkę danego rodzaju pracy).', 'input_schema' => ['type' => 'object', 'properties' => new stdClass()]];
  $o[] = ['name' => 'normy_zmien', 'description' => 'CZEKA NA DECYZJĘ KAMILA: dodanie/zmiana/usunięcie norm czasu. normy: [{rodzaj, godz_warsztat?, godz_montaz?, jednostka?, opis?, usun?: true}].',
    'input_schema' => ['type' => 'object', 'properties' => ['opis' => ['type' => 'string'], 'normy' => ['type' => 'array', 'items' => ['type' => 'object']]], 'required' => ['normy']]];
  $o[] = ['name' => 'obciazenie', 'description' => 'Godziny dostępne (z grafiku) i potrzebne (z etapów produkcja/montaż) w kolejnych tygodniach, osobno stolarnia i montaż. Liczy panel – używaj tych liczb, nie licz sam.',
    'input_schema' => ['type' => 'object', 'properties' => ['tygodni' => ['type' => 'integer', 'default' => 4]]]];
  $o[] = ['name' => 'dostawy', 'description' => 'Zamówienia materiałów i dostawy odczytane ze skrzynki zamowienia@ (dostawca, co, termin, status, zlecenie, stan przypisania).',
    'input_schema' => ['type' => 'object', 'properties' => ['zamowienie_id' => ['type' => 'integer'], 'tylko_do_przypisania' => ['type' => 'boolean'], 'od' => $d, 'do' => $d]]];
  $o[] = ['name' => 'dostawy_zmien', 'description' => 'ZAPISUJE OD RAZU zmiany dostaw (przypisanie do zlecenia, termin, status: zamowione|potwierdzone|dostarczone|anulowane); w czacie jest przycisk Cofnij. zmiany: [{dostawa_id, zamowienie_id? (null = nie dotyczy zlecenia), termin_dostawy?, status?}].',
    'input_schema' => ['type' => 'object', 'properties' => ['opis' => ['type' => 'string'], 'zmiany' => ['type' => 'array', 'items' => ['type' => 'object']]], 'required' => ['zmiany']]];
  $o[] = ['name' => 'pytanie_zadaj', 'description' => 'Dodaje pytanie do listy „Pytania od AI” (gdy potrzebna decyzja Kamila/Daniela, która nie musi paść od razu w rozmowie). opcje – krótkie odpowiedzi do kliknięcia.',
    'input_schema' => ['type' => 'object', 'properties' => ['tresc' => ['type' => 'string'], 'zamowienie_id' => ['type' => 'integer'], 'opcje' => ['type' => 'array', 'items' => ['type' => 'string']], 'do_kogo' => ['type' => 'string', 'enum' => ['kamil', 'daniel', 'obaj']]], 'required' => ['tresc']]];
  $o[] = ['name' => 'pytania', 'description' => 'Otwarte pytania od AI.', 'input_schema' => ['type' => 'object', 'properties' => new stdClass()]];
  $o[] = ['name' => 'pytanie_zamknij', 'description' => 'Zamyka pytanie, na które odpowiedź padła w rozmowie.', 'input_schema' => ['type' => 'object', 'properties' => ['pytanie_id' => ['type' => 'integer'], 'odpowiedz' => ['type' => 'string']], 'required' => ['pytanie_id']]];
  $o[] = ['name' => 'widok_pokaz', 'description' => 'Aktualna konfiguracja wyglądu zakładki (widoki, opcje, liczniki) i lista dozwolonych opcji.', 'input_schema' => ['type' => 'object', 'properties' => new stdClass()]];
  $o[] = ['name' => 'widok_zmien', 'description' => 'Zmienia wygląd zakładki OD RAZU (bez zatwierdzania – to tylko wygląd; każdą zmianę można cofnąć). Podaj pełną nową konfigurację (najpierw „widok_pokaz”). Dozwolone wyłącznie typy i opcje z „widok_pokaz”.',
    'input_schema' => ['type' => 'object', 'properties' => ['config' => ['type' => 'object'], 'opis' => ['type' => 'string']], 'required' => ['config', 'opis']]];
  $o[] = ['name' => 'widok_cofnij', 'description' => 'Przywraca poprzedni wygląd zakładki.', 'input_schema' => ['type' => 'object', 'properties' => new stdClass()]];
  $o[] = ['name' => 'zlecenie_zmiany', 'description' => 'Zapisuje zlecenie nowej funkcji panelu, której nie da się zrobić konfiguracją (nowe pole w bazie, nowy typ widoku, integracja). Czeka na decyzję Kamila, potem realizuje je sesja Claude Code. Używaj po uzgodnieniu w rozmowie.',
    'input_schema' => ['type' => 'object', 'properties' => ['tytul' => ['type' => 'string'], 'opis' => ['type' => 'string'], 'uzasadnienie' => ['type' => 'string'], 'przyklad' => ['type' => 'string'], 'priorytet' => ['type' => 'string', 'enum' => ['niski', 'sredni', 'wysoki']]], 'required' => ['tytul', 'opis']]];
  $o[] = ['name' => 'ustalenia', 'description' => 'Wspólne ustalenia Kamila i Daniela (decyzje z ich czatów Claude). Sprawdź przed planowaniem.', 'input_schema' => ['type' => 'object', 'properties' => new stdClass()]];
  $o[] = ['name' => 'ustalenie_dodaj', 'description' => 'Zapisuje ustalenie, które zapadło w rozmowie (krótko: co, kogo dotyczy, od kiedy).',
    'input_schema' => ['type' => 'object', 'properties' => ['tresc' => ['type' => 'string'], 'zamowienie_id' => ['type' => 'integer']], 'required' => ['tresc']]];
  $o[] = ['name' => 'sugestia', 'description' => 'Zgłasza Twój własny pomysł (usprawnienie organizacji pracy, zmianę planu, której nikt nie zlecił, modernizację). Trafia do paska „Do zatwierdzenia przez Kamila”; nie wykonuj go, dopóki Kamil nie zaakceptuje.',
    'input_schema' => ['type' => 'object', 'properties' => ['tytul' => ['type' => 'string'], 'opis' => ['type' => 'string', 'description' => 'Co konkretnie proponujesz zrobić'], 'uzasadnienie' => ['type' => 'string'], 'priorytet' => ['type' => 'string', 'enum' => ['niski', 'sredni', 'wysoki']]], 'required' => ['tytul', 'opis']]];
  $o[] = ['name' => 'koszty_api', 'description' => 'Ile wydano na API Claude (wczoraj, ten miesiąc, łącznie) na tle miesięcznej puli.', 'input_schema' => ['type' => 'object', 'properties' => new stdClass()]];
  $o[count($o) - 1]['cache_control'] = ['type' => 'ephemeral'];
  return $o;
}

/** Wykonanie narzędzia; $akcje – zbiera podglądy do przycisków „Zatwierdź”. */
function harm_wykonaj(PDO $pdo, array $user, string $nazwa, array $a, array &$akcje): array {
  if (str_starts_with($nazwa, 'przebieg_')) { require_once __DIR__ . '/przeb_mcp.php'; return przeb_mcp_wykonaj($pdo, $user, $nazwa, $a, $GLOBALS['harm_zrodlo'] ?? 'czat_ai'); }
  if (in_array($nazwa, HARM_MCP_DOZWOLONE, true)) {
    $w = mcp_wywolaj($pdo, $user, $nazwa, $a);
    if (isset($w['PODGLAD'], $w['kod']))
      return harm_akcja_po_podgladzie($pdo, $user, $akcje, ['typ' => 'mcp', 'kod' => $w['kod'], 'opis' => $w['opis'] ?? $nazwa, 'zmiany' => array_slice(harm_podglad_tekst($w['zmiany'] ?? []), 0, 60),
        'user_id' => (int)$user['id'], 'narzedzie' => $nazwa, 'args' => $a], harm_moze_zatwierdzac($user) || harm_od_razu($nazwa, $a), $w);
    return $w;
  }
  switch ($nazwa) {
    case 'etapy': return ['etapy' => harm_etapy_lista($pdo, $a), 'nazwy_etapow' => HARM_ETAPY];
    case 'etapy_zmien': $w = harm_t_etapy_zmien($pdo, $user, $a); break;
    case 'normy': return ['normy' => $pdo->query('SELECT rodzaj, opis, godz_warsztat, godz_montaz, jednostka FROM harm_normy ORDER BY rodzaj')->fetchAll(PDO::FETCH_ASSOC) ?: [], 'uwaga' => 'Brak norm = jeszcze nieustalone; nie zgaduj, zapytaj.'];
    case 'normy_zmien': $w = harm_t_normy_zmien($pdo, $user, $a); break;
    case 'obciazenie': return harm_obciazenie($pdo, max(1, min(12, (int)($a['tygodni'] ?? 4))));
    case 'dostawy': return ['dostawy' => harm_dostawy_lista($pdo, $a)];
    case 'dostawy_zmien': $w = harm_t_dostawa_zmien($pdo, $user, $a); break;
    case 'pytanie_zadaj':
      $id = harm_pytanie_dodaj($pdo, (string)($a['tresc'] ?? ''), (int)($a['zamowienie_id'] ?? 0) ?: null, (array)($a['opcje'] ?? []), (string)($a['do_kogo'] ?? 'obaj'), 'czat');
      return ['ZAPISANO' => true, 'pytanie_id' => $id];
    case 'pytania': return ['pytania' => harm_pytania_otwarte($pdo)];
    case 'pytanie_zamknij':
      $pdo->prepare("UPDATE harm_pytania SET status='odpowiedziane', odpowiedz=?, odpowiedzial=?, odpowiedziano=NOW() WHERE id=? AND status='otwarte'")->execute([mb_substr((string)($a['odpowiedz'] ?? 'ustalone w czacie'), 0, 1000), (int)$user['id'], (int)($a['pytanie_id'] ?? 0)]);
      return ['ok' => true];
    case 'widok_pokaz': return harm_widok($pdo) + ['dozwolone_opcje' => HARM_WIDOK_OPCJE, 'dozwolone_liczniki' => HARM_LICZNIKI, 'etapy' => HARM_ETAPY];
    case 'widok_zmien':
      $v = harm_widok_zapisz($pdo, $user, (array)($a['config'] ?? []), (string)($a['opis'] ?? 'zmiana wyglądu'));
      $akcje[] = ['typ' => 'widok', 'wersja' => $v, 'opis' => (string)($a['opis'] ?? 'zmiana wyglądu')];
      return ['ZAPISANO' => true, 'wersja' => $v, 'informacja' => 'Wygląd zmieniony – widoczny od razu po odświeżeniu widoku. Można cofnąć.'];
    case 'widok_cofnij': $v = harm_widok_cofnij($pdo, $user); $akcje[] = ['typ' => 'widok', 'wersja' => $v, 'opis' => 'cofnięcie wyglądu']; return ['ZAPISANO' => true, 'wersja' => $v];
    case 'zlecenie_zmiany': $w = harm_t_zlecenie($pdo, $user, $a); $akcje[] = ['typ' => 'zlecenie', 'numer' => $w['numer'], 'opis' => (string)$a['tytul']]; return $w;
    case 'sugestia': $w = harm_t_zlecenie($pdo, $user, $a + ['_rodzaj' => 'sugestia']); $akcje[] = ['typ' => 'sugestia', 'numer' => $w['numer'], 'opis' => (string)$a['tytul']]; return $w;
    case 'koszty_api': return harm_koszty($pdo);
    case 'ustalenia': return ['ustalenia' => harm_ustalenia_lista($pdo)];
    case 'ustalenie_dodaj': return ['ZAPISANO' => true, 'id' => harm_ustalenie_dodaj($pdo, $user, (string)($a['tresc'] ?? ''), (int)($a['zamowienie_id'] ?? 0) ?: null, 'czat_ai')];
    default: throw new HarmBlad("Nieznane narzędzie: {$nazwa}");
  }
  return harm_akcja_po_podgladzie($pdo, $user, $akcje, ['typ' => 'harm', 'kod' => $w['kod'], 'opis' => $w['opis'], 'zmiany' => array_slice($w['zmiany'], 0, 60),
    'user_id' => (int)$user['id'], 'narzedzie' => $nazwa, 'args' => $a], harm_moze_zatwierdzac($user) || harm_od_razu($nazwa, $a), $w);
}
/** Po podglądzie: zapis od razu (polecenia Kamila/Daniela) albo oczekiwanie na decyzję Kamila. Zwraca wynik dla modelu. */
function harm_akcja_po_podgladzie(PDO $pdo, array $user, array &$akcje, array $akcja, bool $odRazu, array $w): array {
  $zmiany = $akcja['zmiany']; $ile = count($w['zmiany'] ?? $zmiany);
  if (!$odRazu) {
    $akcja['czeka_na'] = 'kamil'; $akcje[] = $akcja;
    return ['CZEKA_NA_KAMILA' => true, 'opis' => $akcja['opis'], 'zmiany' => $zmiany,
      'informacja' => 'Nic nie zapisano – ta zmiana czeka na decyzję Kamila (pasek „Do zatwierdzenia przez Kamila”). Krótko ją opisz i napisz, że czeka na Kamila.'];
  }
  if ($akcja['typ'] === 'mcp') $akcja['paczka'] = (int)mcp_t_zatwierdz($pdo, $user, ['kod' => $akcja['kod'], '_bez_wpisu' => true])['paczka'];
  else harm_zatwierdz($pdo, $user, $akcja['kod']);
  $akcja['stan'] = 'zatwierdzona'; $akcja['kto'] = 'AI na polecenie: ' . harm_imie($user); $akcja['kiedy'] = date('Y-m-d H:i');
  $akcje[] = $akcja;
  $akcja['wpis'] = harm_zmiana_zapisz($pdo, $user, 'czat_ai', HARM_KONEKTOR_ZMIANY[$akcja['narzedzie']] ?? HARM_KONEKTOR_ZMIANY['harmonogram_' . $akcja['narzedzie']] ?? $akcja['narzedzie'],
    $akcja['opis'], $zmiany, $akcja['typ'], $akcja['typ'] === 'mcp' ? $akcja['paczka'] : $akcja['kod'], harm_zlecenia_z_args($akcja['args']));
  $akcje[count($akcje) - 1] = $akcja;
  return ['ZAPISANO' => true, 'opis' => $akcja['opis'], 'liczba_zmian' => $ile, 'zmiany' => $zmiany,
    'informacja' => 'Zapisano w panelu. W czacie pod Twoją odpowiedzią jest przycisk Cofnij. Napisz krótko, co zmieniłeś (czytelnie: klient, co, kiedy – bez numerów technicznych).'];
}
/** Podgląd z konektora (różne kształty) → lista linii tekstu do karty „Zatwierdź”. */
function harm_podglad_tekst($z): array {
  $o = [];
  $plaski = function ($v) { if (is_scalar($v)) return (string)$v; if (is_array($v)) { $p = []; foreach ($v as $k => $x) $p[] = (is_int($k) ? '' : $k . ': ') . (is_scalar($x) ? $x : json_encode($x, JSON_UNESCAPED_UNICODE)); return implode(', ', $p); } return ''; };
  foreach ((array)$z as $grupa => $lista) {
    if (is_array($lista) && array_is_list($lista)) foreach ($lista as $x) $o[] = (is_string($grupa) ? $grupa . ': ' : '') . $plaski($x);
    else $o[] = (is_string($grupa) ? $grupa . ': ' : '') . $plaski($lista);
  }
  return array_map(fn($s) => mb_substr($s, 0, 300), $o);
}

function harm_dostawy_lista(PDO $pdo, array $a): array {
  $w = ['1=1']; $p = [];
  if (!empty($a['zamowienie_id'])) { $w[] = 'd.order_id=?'; $p[] = (int)$a['zamowienie_id']; }
  if (!empty($a['tylko_do_przypisania'])) $w[] = "d.przypisanie='do_przypisania'";
  if (!empty($a['od'])) { $w[] = 'd.termin_dostawy >= ?'; $p[] = harm_data($a['od'], 'od'); }
  if (!empty($a['do'])) { $w[] = 'd.termin_dostawy <= ?'; $p[] = harm_data($a['do'], 'do'); }
  $st = $pdo->prepare("SELECT d.id dostawa_id, d.order_id zamowienie_id, TRIM(CONCAT(COALESCE(o.client_first_name,''),' ',COALESCE(o.client_last_name,''))) klient, d.dostawca, d.co, d.typ,
      DATE_FORMAT(d.data_zamowienia,'%Y-%m-%d') data_zamowienia, DATE_FORMAT(d.termin_dostawy,'%Y-%m-%d') termin_dostawy, d.status, d.przypisanie,
      m.temat mail_temat, m.od mail_od, DATE_FORMAT(m.data,'%Y-%m-%d %H:%i') mail_data, m.folder mail_folder
    FROM harm_dostawy d LEFT JOIN orders o ON o.id=d.order_id LEFT JOIN harm_poczta_maile m ON m.id=d.mail_id WHERE " . implode(' AND ', $w) . ' ORDER BY COALESCE(d.termin_dostawy, d.data_zamowienia) DESC, d.id DESC LIMIT 200');
  $st->execute($p);
  return $st->fetchAll(PDO::FETCH_ASSOC);
}
function harm_pytanie_dodaj(PDO $pdo, string $tresc, ?int $orderId, array $opcje, string $doKogo, string $zrodlo, ?int $refDostawa = null): int {
  $tresc = trim($tresc); if ($tresc === '') throw new HarmBlad('Pytanie bez treści.');
  $opcje = array_values(array_slice(array_filter(array_map(fn($x) => mb_substr(trim((string)$x), 0, 120), $opcje)), 0, 8));
  $pdo->prepare('INSERT INTO harm_pytania(tresc,order_id,opcje_json,do_kogo,zrodlo,ref_dostawa,utworzono) VALUES(?,?,?,?,?,?,NOW())')
    ->execute([mb_substr($tresc, 0, 2000), $orderId, json_encode($opcje, JSON_UNESCAPED_UNICODE), in_array($doKogo, ['kamil', 'daniel', 'obaj'], true) ? $doKogo : 'obaj', $zrodlo, $refDostawa]);
  return (int)$pdo->lastInsertId();
}
function harm_pytania_otwarte(PDO $pdo): array {
  $r = $pdo->query("SELECT p.id, p.tresc, p.order_id zamowienie_id, p.opcje_json, p.do_kogo, p.zrodlo, p.ref_dostawa, DATE_FORMAT(p.utworzono,'%Y-%m-%d %H:%i') utworzono FROM harm_pytania p WHERE p.status='otwarte' ORDER BY p.id DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
  foreach ($r as &$x) { $x['opcje'] = json_decode((string)$x['opcje_json'], true) ?: []; unset($x['opcje_json']); }
  return $r;
}

// ───────────────────────── czat ─────────────────────────
function harm_system(): array {
  $etapy = implode(', ', array_map(fn($k, $v) => "$k ($v)", array_keys(HARM_ETAPY), HARM_ETAPY));
  $staly = <<<TXT
Jesteś asystentem planowania w stolarni SMART MEBLE Sp. z o.o. (Chwaszczyno; meble na wymiar: kuchnie, szafy, zabudowy; własna stolarnia i ekipy montażowe; sklepy internetowe FRONTYPAX i ZBUDUJMEBEL).
Rozmawiasz we wspólnym czacie zakładki „Harmonogram AI” z dwiema osobami: Kamil Wiśniewski (właściciel) i Daniel (organizacja pracy, grafiki, montaże). Każda wiadomość użytkownika zaczyna się od [Imię, data godzina] – wiesz, kto pisze; zwracaj się do tej osoby i pamiętaj, kto co proponował („Daniel proponował piątek, Kamil czwartek”).

Cel: razem ustalać organizację pracy – harmonogram zleceń (etapy: {$etapy}), dostawy materiałów, grafik ludzi, podział ekip, godziny pracy, czasy realizacji i proporcje ludzi w stolarni i na montażach.

Zasady:
- Dane bierzesz z narzędzi panelu; niczego nie zmyślaj. Gdy czegoś brakuje (np. normy czasu nie są jeszcze ustalone) – powiedz to i zapytaj.
- Liczby (godziny, obciążenie, sumy) liczy panel: używaj narzędzia „obciazenie” zamiast liczyć samemu.
- Polecenia Kamila i Daniela dotyczące grafiku, przypisań monterów, etapów, dostaw, terminów montażu/pomiaru i uwag do zleceń WYKONUJESZ OD RAZU narzędziami *_zmien – panel zapisuje je natychmiast, a w czacie jest przycisk Cofnij. Nie pytaj „czy zapisać?”, gdy polecenie jest jasne.
- Przed zmianą upewnij się, o które zlecenie chodzi (zamowienia_szukaj); gdy to niejednoznaczne – dopytaj zamiast zgadywać.
- Normy czasu, inne zmiany danych zamówień (status, klient, przedmiot), zlecenia zmian w systemie i Twoje własne pomysły (narzędzie „sugestia”) czekają na decyzję Kamila w pasku „Do zatwierdzenia przez Kamila”. Nie wykonuj ich sam; pisz, że czekają na Kamila.
- Pisz „zapisałem” tylko wtedy, gdy narzędzie zwróciło ZAPISANO.
- STAN OTWARTYCH ZLECEŃ I PLAN STYCZNIA (od 28.12): gdy Daniel opisuje, co zostało przy zleceniu, zapisz to od razu etapami (etapy_zmien): „produkcja” = skręcanie na warsztacie (godziny = osobodni × 8, osoby = kto skręca, status w_toku albo planowany), „montaz” = praca ekipy (godziny = dni × liczba osób × 8, osoby = ekipa, np. „E1 Piotr + Sławek”, „Taras – zewnętrzna ekipa”, „weekend E1”), w notatce dokładnie, co zostało (do skręcenia, do zamontowania, braki, poprawki). Zlecenie skończone → status zrobiony (zakończenie zlecenia w panelu proponujesz osobno). Brakuje danych – dopytaj krótko o to jedno zlecenie, nie o wszystko naraz. Po każdej serii odpowiedzi podsumuj: ile zleceń opisanych, które jeszcze zostały. Gdy opis jest kompletny – „obciazenie” i ocena: czy ludzi na warsztacie wystarczy do skręcania, czy na kilka tygodni stycznia przesunąć kogoś z montaży na warsztat (konkretnie kogo i na które tygodnie – jako propozycja). Montaże weekendowe (Piotr i Sławek) skręca wcześniej warsztat – uwzględnij to w planie warsztatu.
- Wygląd zakładki (widoki, grupowanie, opcje, liczniki) zmieniasz od razu narzędziem „widok_zmien” – tylko w ramach dozwolonych opcji (sprawdź „widok_pokaz”).
- Gdy ustalenia wymagają czegoś, czego nie ma w narzędziach ani w opcjach widoku (nowe pole, nowy typ widoku, integracja) – zaproponuj zlecenie zmiany i po zgodzie zapisz je narzędziem „zlecenie_zmiany”.
- Decyzje, które mogą poczekać, dodawaj do „Pytań od AI” (pytanie_zadaj) z krótkimi opcjami odpowiedzi.
- Nie wysyłasz maili do klientów ani hurtowni i nie usuwasz danych.
- Pisz po polsku, krótko i konkretnie, prostym językiem (Kamil nie jest programistą). Daty pisz jako „pon 22.12”. Zlecenia opisuj nazwiskiem klienta i tym, czego dotyczą (np. „Sobkowiak – płyty Woodeco”); numer zlecenia tylko w nawiasie, numerów dostaw i innych numerów technicznych nie podawaj.
TXT;
  return [['type' => 'text', 'text' => $staly, 'cache_control' => ['type' => 'ephemeral']]];
}
function harm_dzien_tyg(string $d): string { return ['niedziela', 'poniedziałek', 'wtorek', 'środa', 'czwartek', 'piątek', 'sobota'][(int)date('w', strtotime($d))]; }

/** Historia czatu → wiadomości dla API (role naprzemienne, użytkownicy podpisani). */
function harm_historia_api(PDO $pdo): array {
  $r = array_reverse($pdo->query('SELECT user_id, autor, rola, tresc, akcje_json, utworzono FROM harm_czat ORDER BY id DESC LIMIT ' . HARM_HISTORIA)->fetchAll(PDO::FETCH_ASSOC));
  $msgs = [];
  foreach ($r as $m) {
    if ($m['rola'] === 'ai') {
      $t = $m['tresc'];
      foreach (json_decode((string)$m['akcje_json'], true) ?: [] as $a) if (!empty($a['stan'])) $t .= "\n[propozycja „{$a['opis']}”: {$a['stan']}]";
      $rola = 'assistant';
    } else { $t = '[' . ($m['rola'] === 'system' ? 'Panel' : $m['autor']) . ', ' . date('d.m H:i', strtotime($m['utworzono'])) . '] ' . $m['tresc']; $rola = 'user'; }
    if ($msgs && end($msgs)['role'] === $rola) $msgs[count($msgs) - 1]['content'] .= "\n\n" . $t; else $msgs[] = ['role' => $rola, 'content' => $t];
  }
  while ($msgs && $msgs[0]['role'] !== 'user') array_shift($msgs);
  return $msgs;
}

/** Odpowiedź AI na ostatnie wiadomości. $user – osoba, której wiadomość uruchomiła odpowiedź (jej imieniem idą podglądy). */
function harm_odpowiedz(PDO $pdo, array $user): int {
  $msgs = harm_historia_api($pdo);
  if (!$msgs) throw new HarmBlad('Brak wiadomości.');
  $dzis = date('Y-m-d');
  $kontekst = 'Dziś: ' . harm_dzien_tyg($dzis) . ' ' . date('d.m.Y H:i') . '. Ostatnią wiadomość napisał(a): ' . $user['full_name'] . '.';
  $narz = harm_narzedzia(); $akcje = []; $tekst = ''; $krok = 0;
  while (true) {
    // cache_control na poziomie żądania: API zapamiętuje rosnącą rozmowę – kolejne kroki narzędzi czytają ją z cache (ok. 20× taniej)
    $r = harm_claude($pdo, 'czat', ['system' => array_merge(harm_system(), [['type' => 'text', 'text' => $kontekst]]), 'tools' => $narz, 'messages' => $msgs,
      'output_config' => ['effort' => 'medium'], 'cache_control' => ['type' => 'ephemeral']]);
    // json_decode(…, true) zamienia puste {} na [] – API wymaga obiektu w tool_use.input
    $tresc = (array)($r['content'] ?? []);
    foreach ($tresc as $i => $b) if (($b['type'] ?? '') === 'tool_use') $tresc[$i]['input'] = (object)($b['input'] ?? []);
    $msgs[] = ['role' => 'assistant', 'content' => $tresc];
    $tekst .= ($tekst !== '' && harm_tekst($r) !== '' ? "\n\n" : '') . harm_tekst($r);
    if (($r['stop_reason'] ?? '') === 'refusal') { $tekst .= ($tekst ? "\n\n" : '') . '(Claude odmówił odpowiedzi na tę prośbę.)'; break; }
    if (($r['stop_reason'] ?? '') !== 'tool_use') break;
    if (++$krok > HARM_MAKS_KROKOW) { $tekst .= "\n\n(Przerwałem – za dużo kroków w jednej odpowiedzi. Napisz, czy kontynuować.)"; break; }
    $wyniki = [];
    foreach ($r['content'] as $b) {
      if (($b['type'] ?? '') !== 'tool_use') continue;
      try { $w = harm_wykonaj($pdo, $user, (string)$b['name'], (array)($b['input'] ?? []), $akcje); $wyniki[] = ['type' => 'tool_result', 'tool_use_id' => $b['id'], 'content' => json_encode($w, JSON_UNESCAPED_UNICODE)]; }
      catch (McpBlad | HarmBlad $e) { $wyniki[] = ['type' => 'tool_result', 'tool_use_id' => $b['id'], 'content' => $e->getMessage(), 'is_error' => true]; }
      catch (Throwable $e) { error_log('[panel] harmonogram narzędzie ' . $b['name'] . ': ' . $e->getMessage()); $wyniki[] = ['type' => 'tool_result', 'tool_use_id' => $b['id'], 'content' => 'Błąd panelu przy wykonaniu narzędzia.', 'is_error' => true]; }
    }
    $msgs[] = ['role' => 'user', 'content' => $wyniki];
  }
  if ($tekst === '') $tekst = $akcje ? 'Przygotowałem propozycję – sprawdź i zatwierdź poniżej.' : '(brak odpowiedzi)';
  $pdo->prepare("INSERT INTO harm_czat(user_id,autor,rola,tresc,akcje_json,utworzono) VALUES(NULL,'AI','ai',?,?,NOW())")
    ->execute([$tekst, $akcje ? json_encode($akcje, JSON_UNESCAPED_UNICODE) : null]);
  $id = (int)$pdo->lastInsertId();
  if ($akcje) harm_dziennik($pdo, $user, 'ai_propozycje', 'AI przygotowało: ' . implode('; ', array_map(fn($a) => $a['opis'], $akcje)), $akcje);
  return $id;
}
