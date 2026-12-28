<?php
// Harmonogram AI – odczyt skrzynki zamowienia@smartmeble.pl (IMAP home.pl) TYLKO DO ODCZYTU:
// EXAMINE (folder w trybie read-only) + BODY.PEEK (nie zmienia „nieprzeczytane”), niczego nie przenosi ani nie usuwa –
// skrzynki używa Dominika (decyzja 19.12.2026). Stan przetworzenia (UID per folder) trzymamy w bazie panelu.
// PHP na serwerze nie ma rozszerzenia imap – mały klient IMAP po TLS.

require_once __DIR__ . '/harmonogram.php';

class HarmImap {
  private $s; private int $tag = 0;
  public function __construct(string $host, string $login, string $haslo) {
    $this->s = @stream_socket_client('ssl://' . $host . ':993', $en, $es, 20, STREAM_CLIENT_CONNECT, stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]));
    if (!$this->s) throw new HarmBlad('IMAP: brak połączenia (' . $es . ')');
    stream_set_timeout($this->s, 60);
    $this->linia();
    $this->cmd('LOGIN ' . $this->q($login) . ' ' . $this->q($haslo));
  }
  public function q(string $s): string { return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $s) . '"'; }
  private function linia(): string { $l = fgets($this->s); if ($l === false) throw new HarmBlad('IMAP: zerwane połączenie.'); return $l; }
  /** Wysyła polecenie, zwraca listę odpowiedzi; literały {n} dołączane jako ['lit' => bajty] do poprzedniej linii. */
  public function cmd(string $c): array {
    $t = 'H' . (++$this->tag); fwrite($this->s, "$t $c\r\n"); $o = [];
    while (true) {
      $l = $this->linia();
      if (str_starts_with($l, "$t ")) { if (!preg_match("/^$t OK/i", $l)) throw new HarmBlad('IMAP: ' . trim(substr($l, strlen($t) + 1))); return $o; }
      $wpis = ['linia' => $l, 'lit' => []];
      while (preg_match('/\{(\d+)\}\r\n$/', $wpis['linia'], $m)) {
        $n = (int)$m[1]; $buf = ''; while (strlen($buf) < $n) { $c2 = fread($this->s, min(65536, $n - strlen($buf))); if ($c2 === false || $c2 === '') throw new HarmBlad('IMAP: przerwany odczyt.'); $buf .= $c2; }
        $wpis['lit'][] = $buf; $wpis['linia'] .= $this->linia();
      }
      $o[] = $wpis;
    }
  }
  public function foldery(): array {
    $o = [];
    foreach ($this->cmd('LIST "" "*"') as $w) {
      if (!preg_match('/^\* LIST \(([^)]*)\) (?:"[^"]*"|NIL) (.+)\r\n$/', $w['linia'], $m)) continue;
      if (stripos($m[1], '\Noselect') !== false) continue;
      $n = trim($m[2]); if ($n !== '' && $n[0] === '"') $n = stripcslashes(substr($n, 1, -1)); elseif ($w['lit']) $n = $w['lit'][0];
      $o[] = $n;
    }
    return $o;
  }
  /** Otwiera folder TYLKO DO ODCZYTU; zwraca UIDVALIDITY. */
  public function examine(string $f): int {
    $v = 0; foreach ($this->cmd('EXAMINE ' . $this->q($f)) as $w) if (preg_match('/UIDVALIDITY (\d+)/', $w['linia'], $m)) $v = (int)$m[1];
    return $v;
  }
  public function szukaj(string $kryt): array {
    $o = []; foreach ($this->cmd('UID SEARCH ' . $kryt) as $w) if (preg_match('/^\* SEARCH(.*)$/', trim($w['linia']), $m)) foreach (preg_split('/\s+/', trim($m[1])) as $u) if ($u !== '') $o[] = (int)$u;
    sort($o); return $o;
  }
  /** Surowa wiadomość (pierwsze 400 kB), bez oznaczania jako przeczytana. */
  public function pobierz(int $uid): string {
    foreach ($this->cmd("UID FETCH $uid (BODY.PEEK[]<0.400000>)") as $w) if ($w['lit']) return $w['lit'][0];
    return '';
  }
  public function zamknij(): void { try { $this->cmd('LOGOUT'); } catch (Throwable $e) {} @fclose($this->s); }
}

// ── prosty parser MIME ──
function harm_mime_naglowki(string $h): array {
  $h = preg_replace("/\r\n[ \t]+/", ' ', $h); $o = [];
  foreach (explode("\r\n", $h) as $l) if (preg_match('/^([A-Za-z0-9-]+):\s*(.*)$/', $l, $m)) { $k = strtolower($m[1]); if (!isset($o[$k])) $o[$k] = $m[2]; }
  return $o;
}
function harm_mime_dekoduj_nagl(string $v): string {
  $v = preg_replace('/"(=\?[^"]+\?=)"/', '$1', $v);   // zakodowane słowa w cudzysłowie (częste w polu „Od”)
  $d = @iconv_mime_decode($v, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');
  return $d !== false ? $d : mb_decode_mimeheader($v);
}
// konwersja do UTF-8 odporna na nieznane nazwy kodowań (PHP 8 rzuca ValueError, np. „windows-1250” w mbstring)
function harm_utf8(string $t, string $cs): string {
  $cs = trim($cs, " \t\"'"); if ($cs === '' || strcasecmp($cs, 'UTF-8') === 0 || strcasecmp($cs, 'utf8') === 0) return $t;
  $alias = ['windows-1250' => 'CP1250', 'win-1250' => 'CP1250', 'cp-1250' => 'CP1250', 'windows-1252' => 'CP1252', 'iso8859-2' => 'ISO-8859-2', 'latin2' => 'ISO-8859-2'];
  $cs2 = $alias[strtolower($cs)] ?? $cs;
  try { $r = mb_convert_encoding($t, 'UTF-8', $cs2); if ($r !== false) return $r; } catch (Throwable $e) {}
  $r = @iconv($cs, 'UTF-8//IGNORE', $t); if ($r !== false && $r !== '') return $r;
  return mb_convert_encoding($t, 'UTF-8', 'UTF-8');   // ostatecznie: usuń błędne bajty
}
function harm_mime_param(string $v, string $p): string {
  if (preg_match('/' . $p . '\*?=(?:"([^"]*)"|([^;\s]+))/i', $v, $m)) { $r = $m[1] !== '' ? $m[1] : $m[2]; if (preg_match("/^([\w-]+)''(.*)$/", $r, $x)) $r = harm_utf8(rawurldecode($x[2]), $x[1]); return harm_mime_dekoduj_nagl($r); }
  return '';
}
/** Zwraca ['tekst' => …, 'html' => …, 'zalaczniki' => [nazwy]]. */
function harm_mime_czesci(string $raw, int $glebokosc = 0): array {
  $o = ['tekst' => '', 'html' => '', 'zalaczniki' => [], 'pliki' => []];   // pliki: arkusze (rozpiski technologów) z treścią
  $poz = strpos($raw, "\r\n\r\n"); if ($poz === false) { $raw = str_replace("\n", "\r\n", str_replace("\r\n", "\n", $raw)); $poz = strpos($raw, "\r\n\r\n"); }
  if ($poz === false) return $o;
  $h = harm_mime_naglowki(substr($raw, 0, $poz)); $cialo = substr($raw, $poz + 4);
  $ct = strtolower($h['content-type'] ?? 'text/plain'); $cte = strtolower(trim($h['content-transfer-encoding'] ?? ''));
  $nazwa = harm_mime_param($h['content-disposition'] ?? '', 'filename') ?: harm_mime_param($h['content-type'] ?? '', 'name');
  if (str_starts_with($ct, 'multipart/') && $glebokosc < 6) {
    $b = harm_mime_param($h['content-type'], 'boundary'); if ($b === '') return $o;
    foreach (array_slice(explode('--' . $b, $cialo), 1) as $cz) {
      if (str_starts_with($cz, '--')) break;
      $r = harm_mime_czesci(preg_replace('/^[^\n]*\n/', '', $cz, 1), $glebokosc + 1);   // reszta linii granicy
      $o['tekst'] .= $r['tekst']; $o['html'] .= $r['html']; $o['zalaczniki'] = array_merge($o['zalaczniki'], $r['zalaczniki']); $o['pliki'] = array_merge($o['pliki'], $r['pliki']);
    }
    return $o;
  }
  if (str_starts_with($ct, 'message/rfc822') && $glebokosc < 6) { $r = harm_mime_czesci($cialo, $glebokosc + 1); $o['tekst'] = "\n--- przekazana wiadomość ---\n" . $r['tekst']; $o['html'] = $r['html']; $o['zalaczniki'] = $r['zalaczniki']; $o['pliki'] = $r['pliki']; return $o; }
  if ($nazwa !== '' || (!str_starts_with($ct, 'text/plain') && !str_starts_with($ct, 'text/html'))) {
    if ($nazwa !== '') $o['zalaczniki'][] = $nazwa;
    if (preg_match('/\.(xlsx|xls|csv)$/i', $nazwa) && strlen($cialo) < 14 * 1024 * 1024) { $d = $cte === 'base64' ? (base64_decode(preg_replace('/\s+/', '', $cialo)) ?: '') : $cialo; if ($d !== '') $o['pliki'][] = ['nazwa' => $nazwa, 'dane' => $d]; }
    return $o;
  }
  if ($cte === 'base64') $cialo = base64_decode(preg_replace('/\s+/', '', $cialo)) ?: '';
  elseif ($cte === 'quoted-printable') $cialo = quoted_printable_decode($cialo);
  $cs = harm_mime_param($h['content-type'] ?? '', 'charset') ?: 'UTF-8';
  $cialo = harm_utf8($cialo, $cs);
  if (str_starts_with($ct, 'text/html')) $o['html'] = $cialo; else $o['tekst'] = $cialo;
  return $o;
}
function harm_html_na_tekst(string $h): string {
  $h = preg_replace('#<(script|style)[^>]*>.*?</\1>#is', '', $h);
  $h = preg_replace('#<(br|/p|/div|/tr|/li|/h\d)[^>]*>#i', "\n", $h);
  $h = preg_replace('#</t[dh]>#i', "\t", $h);
  return html_entity_decode(strip_tags($h), ENT_QUOTES | ENT_HTML5, 'UTF-8');
}
function harm_mail_parsuj(string $raw): array {
  $poz = strpos($raw, "\r\n\r\n"); $h = harm_mime_naglowki($poz === false ? $raw : substr($raw, 0, $poz));
  $cz = harm_mime_czesci($raw);
  $tekst = trim($cz['tekst']) !== '' ? $cz['tekst'] : harm_html_na_tekst($cz['html']);
  $tekst = preg_replace("/[ \t]+/", ' ', preg_replace("/\n{3,}/", "\n\n", str_replace("\r", '', $tekst)));
  $data = strtotime((string)($h['date'] ?? '')) ?: time();
  return ['message_id' => trim((string)($h['message-id'] ?? ''), " <>\t"), 'od' => harm_mime_dekoduj_nagl((string)($h['from'] ?? '')), 'do' => harm_mime_dekoduj_nagl((string)($h['to'] ?? '')),
    'temat' => harm_mime_dekoduj_nagl((string)($h['subject'] ?? '')), 'data' => date('Y-m-d H:i:s', $data), 'tekst' => trim($tekst), 'zalaczniki' => array_values(array_unique($cz['zalaczniki'])), 'pliki' => $cz['pliki'],
    // poczta masowa (newslettery, prośby o opinię) – pomijana bez wysyłania do AI (oszczędność)
    'masowy' => isset($h['list-unsubscribe']) || preg_match('/^(bulk|list|junk)$/i', trim((string)($h['precedence'] ?? ''))) || preg_match('/(no-?reply|newsletter|mailing)@/i', (string)($h['from'] ?? ''))];
}

// ── analiza maila przez Claude (model tylko czyta i wyciąga dane; przypisanie sprawdza kod) ──
function harm_poczta_system(PDO $pdo): array {
  $zam = $pdo->query("SELECT o.id, TRIM(CONCAT(COALESCE(o.client_first_name,''),' ',COALESCE(o.client_last_name,''))) k, COALESCE(o.install_city,'') m, LEFT(COALESCE(o.item_description,''),90) p
    FROM orders o WHERE COALESCE(o.is_deleted,0)=0 AND COALESCE(o.is_finished,0)=0 ORDER BY o.id")->fetchAll(PDO::FETCH_ASSOC);
  $lista = implode("\n", array_map(fn($z) => '#' . $z['id'] . ' | ' . $z['k'] . ' | ' . $z['m'] . ' | ' . str_replace(["\n", "\r"], ' ', $z['p']), $zam));
  $txt = "Analizujesz maile ze skrzynki zamowienia@smartmeble.pl stolarni SMART MEBLE (meble na wymiar). Skrzynki używa Dominika – zamawia materiały w hurtowniach (płyty, okucia, fronty, blaty, szkło, lakier) do konkretnych zleceń klientów, a dostawcy odpisują z potwierdzeniami i terminami.\n"
    . "Z każdego maila wyciągnij dane o zamówieniu materiałów. Nie zgaduj: jeśli z treści nie wynika, do którego zlecenia należy mail, podaj kandydatów z uzasadnieniem i pewnosc „niepewne” albo „brak”. Pewne jest tylko wtedy, gdy w mailu jest numer zlecenia z listy albo jednoznaczne nazwisko/adres klienta z listy.\n"
    . "Gdy ten sam klient ma KILKA zleceń, wybierz po PRZEDMIOCIE (zasada Kamila 28.12): zlecenie, którego przedmiot to sam blat kamienny/konglomerat/spiek, dotyczy tylko kamienia, konglomeratu, spieku i ich obróbki; płyty, obrzeża, okucia, fronty, blaty laminowane/HPL/drewniane, szkło, AGD → zlecenie meblowe (zabudowy, kuchnia, szafy). Jeśli przedmiot rozstrzyga jednoznacznie, a nazwisko klienta jest w mailu – pewnosc „pewne” i JEDEN kandydat.\n"
    . "Daty w formacie RRRR-MM-DD. Jeśli termin jest podany słownie (np. „w czwartek”), przelicz go względem daty maila.\n\nAktywne zlecenia (numer | klient | miasto | przedmiot):\n" . $lista;
  return [['type' => 'text', 'text' => $txt, 'cache_control' => ['type' => 'ephemeral']]];
}
const HARM_POCZTA_SCHEMAT = ['type' => 'object', 'additionalProperties' => false,
  'required' => ['dotyczy_materialow', 'typ', 'dostawca', 'pozycje', 'data_zamowienia', 'termin_dostawy', 'numer_zlecenia_w_tresci', 'kandydaci', 'pewnosc', 'streszczenie'],
  'properties' => [
    'dotyczy_materialow' => ['type' => 'boolean', 'description' => 'Czy mail dotyczy zamówienia/dostawy materiałów (nie: reklama, faktura bez zamówienia, sprawy prywatne).'],
    'typ' => ['type' => 'string', 'enum' => ['zamowienie_wyslane', 'potwierdzenie', 'termin_dostawy', 'zmiana_terminu', 'dostarczono', 'brak_towaru', 'faktura', 'inne']],
    'dostawca' => ['type' => 'string'], 'pozycje' => ['type' => 'array', 'items' => ['type' => 'string']],
    'data_zamowienia' => ['type' => ['string', 'null']], 'termin_dostawy' => ['type' => ['string', 'null']],
    'numer_zlecenia_w_tresci' => ['type' => ['integer', 'null'], 'description' => 'Numer zlecenia panelu wprost w temacie/treści (np. 245 z „zlecenie 245”, „#245”, „Zam. 245”).'],
    'kandydaci' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['zamowienie_id', 'powod'], 'properties' => ['zamowienie_id' => ['type' => 'integer'], 'powod' => ['type' => 'string']]]],
    'pewnosc' => ['type' => 'string', 'enum' => ['pewne', 'niepewne', 'brak']],
    'streszczenie' => ['type' => 'string', 'description' => 'Jedno zdanie po polsku.'],
  ]];

/** Dwa kroki (oszczędność, decyzja Kamila 22.12): tani Haiku przesiewa; dokładny Sonnet czyta tylko maile o materiałach.
 *  Maile wysłane przez Dominikę (folder Wysłane) od razu do Sonneta – to prawie zawsze zamówienia. */
function harm_poczta_analizuj(PDO $pdo, array $m, string $folder): ?array {
  $tekst = mb_substr($m['tekst'], 0, 7000);
  $tresc = "Folder: {$folder}\nOd: {$m['od']}\nDo: {$m['do']}\nData: {$m['data']}\nTemat: {$m['temat']}\nZałączniki: " . (implode(', ', $m['zalaczniki']) ?: 'brak') . "\n\n{$tekst}";
  $zapytaj = function (string $model, string $effort) use ($pdo, $tresc): ?array {
    $r = harm_claude($pdo, $model === HARM_MODEL ? 'poczta' : 'poczta_sito', ['model' => $model, 'max_tokens' => 2000, 'system' => harm_poczta_system($pdo),
      'output_config' => ['effort' => $effort, 'format' => ['type' => 'json_schema', 'schema' => HARM_POCZTA_SCHEMAT]], 'messages' => [['role' => 'user', 'content' => $tresc]]]);
    if (($r['stop_reason'] ?? '') === 'refusal') return null;
    $j = json_decode(harm_tekst($r), true);
    return is_array($j) ? $j : null;
  };
  if (!preg_match('/(sent|wys[lł]an)/iu', $folder)) {
    try { $s = $zapytaj(HARM_MODEL_TANI, 'low'); } catch (HarmBlad $e) { $s = null; if (str_contains($e->getMessage(), 'pulę')) throw $e; }
    if ($s && empty($s['dotyczy_materialow'])) return $s + ['_model' => 'haiku'];   // nie o materiałach – Sonnet niepotrzebny
  }
  return $zapytaj(HARM_MODEL, 'low');
}

/** Przypisanie sprawdzane przez kod: numer zlecenia z treści albo jeden kandydat „pewne”, którego nazwisko jest w mailu. */
function harm_poczta_przypisz(PDO $pdo, array $a, array $m): array {
  $aktywne = function (int $id) use ($pdo) { $st = $pdo->prepare("SELECT id, client_last_name, TRIM(CONCAT(COALESCE(client_first_name,''),' ',COALESCE(client_last_name,''))) klient FROM orders WHERE id=? AND COALESCE(is_deleted,0)=0"); $st->execute([$id]); return $st->fetch(PDO::FETCH_ASSOC) ?: null; };
  $calosc = mb_strtolower($m['temat'] . "\n" . $m['tekst']);
  $nr = (int)($a['numer_zlecenia_w_tresci'] ?? 0);
  if ($nr && ($z = $aktywne($nr)) && preg_match('/(?<!\d)' . $nr . '(?!\d)/', $m['temat'] . ' ' . $m['tekst'])) return ['pewne', $nr];
  $kand = array_values(array_filter(array_map(fn($k) => (int)($k['zamowienie_id'] ?? 0), (array)($a['kandydaci'] ?? []))));
  if (($a['pewnosc'] ?? '') === 'pewne' && count($kand) === 1 && ($z = $aktywne($kand[0])) && mb_strlen((string)$z['client_last_name']) >= 3 && mb_strpos($calosc, mb_strtolower(trim((string)$z['client_last_name']))) !== false)
    return ['pewne', $kand[0]];
  return ['do_przypisania', null];
}

/** Główna pętla (cron co 5 min). Zwraca statystykę. */
function harm_poczta_przebieg(PDO $pdo, int $limit = 40): array {
  $host = (string)envv('IMAP_ZAMOWIENIA_HOST', ''); $login = (string)envv('IMAP_ZAMOWIENIA_LOGIN', ''); $haslo = (string)envv('IMAP_ZAMOWIENIA_HASLO', '');
  if ($host === '' || $login === '' || $haslo === '') throw new HarmBlad('Brak danych skrzynki zamowienia@ w .env.');
  $odDaty = (string)harm_stan($pdo, 'poczta_od', envv('HARMONOGRAM_POCZTA_OD', '2026-12-14'));   // od kiedy czytać przy pierwszym przebiegu
  $im = new HarmImap($host, $login, $haslo);
  $stat = ['foldery' => 0, 'nowe' => 0, 'pominiete' => 0, 'dostawy' => 0, 'do_przypisania' => 0, 'bledy' => 0];
  try {
    $kolejka = [];
    foreach ($im->foldery() as $f) {
      if (preg_match('/(spam|trash|kosz|junk|draft|szkic|deleted|usuni|confirmed-ham|confirmed-spam)/i', $f)) continue;
      $stat['foldery']++;
      $uv = $im->examine($f);
      $st = $pdo->prepare('SELECT uidvalidity, ostatni_uid FROM harm_poczta_stan WHERE folder=?'); $st->execute([$f]); $s = $st->fetch(PDO::FETCH_ASSOC);
      if ($s && (int)$s['uidvalidity'] === $uv) $uids = array_values(array_filter($im->szukaj('UID ' . ((int)$s['ostatni_uid'] + 1) . ':*'), fn($u) => $u > (int)$s['ostatni_uid']));
      else $uids = $im->szukaj('SINCE ' . date('d-M-Y', strtotime($odDaty)));
      foreach ($uids as $u) $kolejka[] = [$f, $uv, $u];
      if (!$uids) $pdo->prepare('INSERT INTO harm_poczta_stan(folder,uidvalidity,ostatni_uid,sprawdzono) VALUES(?,?,?,NOW()) ON DUPLICATE KEY UPDATE uidvalidity=VALUES(uidvalidity), sprawdzono=NOW()')->execute([$f, $uv, (int)($s['ostatni_uid'] ?? 0) * ((int)($s['uidvalidity'] ?? 0) === $uv ? 1 : 0)]);
    }
    $kolejka = array_slice($kolejka, 0, $limit);   // reszta w kolejnych przebiegach (stan zapisywany po każdym mailu)
    $biezacy = null;
    foreach ($kolejka as [$f, $uv, $u]) {
      if ($biezacy !== $f) { $im->examine($f); $biezacy = $f; }
      try { harm_poczta_mail($pdo, $im, $f, $u, $stat); }
      catch (HarmBlad $e) { $stat['bledy']++; error_log('[panel] harmonogram poczta ' . $f . '/' . $u . ': ' . $e->getMessage()); if (str_contains($e->getMessage(), 'pulę')) break; if (str_contains($e->getMessage(), 'Claude')) break; }
      $pdo->prepare('INSERT INTO harm_poczta_stan(folder,uidvalidity,ostatni_uid,sprawdzono) VALUES(?,?,?,NOW()) ON DUPLICATE KEY UPDATE uidvalidity=VALUES(uidvalidity), ostatni_uid=GREATEST(IF(uidvalidity=VALUES(uidvalidity),ostatni_uid,0),VALUES(ostatni_uid)), sprawdzono=NOW()')->execute([$f, $uv, $u]);
    }
  } finally { $im->zamknij(); }
  return $stat;
}
function harm_poczta_mail(PDO $pdo, HarmImap $im, string $folder, int $uid, array &$stat): void {
  $m = harm_mail_parsuj($im->pobierz($uid));
  $mid = mb_substr($m['message_id'] ?: ('brak-id-' . md5($folder . $uid . $m['temat'] . $m['data'])), 0, 250);
  $st = $pdo->prepare('SELECT 1 FROM harm_poczta_maile WHERE message_id=?'); $st->execute([$mid]);
  if ($st->fetchColumn()) return;   // ta sama wiadomość w innym folderze (np. Wysłane + folder dostawcy)
  $stat['nowe']++;
  $folder = mb_convert_encoding($folder, 'UTF-8', 'UTF7-IMAP');
  if ($kier = harm_mail_od_kierownictwa($pdo, $m)) { harm_mail_odpowiedz_obsluz($pdo, $kier, $m, $mid, $folder, $uid, $stat); return; }   // Kamil/Daniel odpowiada na mail panelu
  // stare maile przełożone przez Dominikę do folderu dostają nową datę na serwerze (SINCE) – liczy się data z nagłówka
  $odDaty = (string)harm_stan($pdo, 'poczta_od', envv('HARMONOGRAM_POCZTA_OD', '2026-12-14'));
  if (strtotime($m['data']) < strtotime($odDaty) - 2 * 86400) {
    $pdo->prepare("INSERT INTO harm_poczta_maile(message_id,folder,uid,od,do_kogo,temat,data,zalaczniki,wynik,utworzono) VALUES(?,?,?,?,?,?,?,'','stary',NOW())")
      ->execute([$mid, $folder, $uid, mb_substr($m['od'], 0, 250), mb_substr($m['do'], 0, 250), mb_substr($m['temat'], 0, 400), $m['data']]);
    $stat['pominiete']++; return;
  }   // nazwa do wyświetlania (np. „Rafał technolog”)
  $a = $m['masowy'] ? null : harm_poczta_analizuj($pdo, $m, $folder);
  $wynik = $m['masowy'] ? 'masowy' : (!$a ? 'blad_analizy' : (!$a['dotyczy_materialow'] ? 'nie_dotyczy' : 'dostawa'));
  $pdo->prepare('INSERT INTO harm_poczta_maile(message_id,folder,uid,od,do_kogo,temat,data,zalaczniki,wynik,analiza_json,utworzono) VALUES(?,?,?,?,?,?,?,?,?,?,NOW())')
    ->execute([$mid, $folder, $uid, mb_substr($m['od'], 0, 250), mb_substr($m['do'], 0, 250), mb_substr($m['temat'], 0, 400), $m['data'], mb_substr(implode(', ', $m['zalaczniki']), 0, 1000), $wynik, $a ? json_encode($a, JSON_UNESCAPED_UNICODE) : null]);
  $mailId = (int)$pdo->lastInsertId();
  if ($wynik !== 'dostawa') { $stat['pominiete']++; return; }
  [$przyp, $oid] = harm_poczta_przypisz($pdo, $a, $m);
  $termin = $a['termin_dostawy'] && preg_match('/^\d{4}-\d{2}-\d{2}$/', $a['termin_dostawy']) ? $a['termin_dostawy'] : null;
  $dataZam = $a['data_zamowienia'] && preg_match('/^\d{4}-\d{2}-\d{2}$/', $a['data_zamowienia']) ? $a['data_zamowienia'] : null;
  $status = ['dostarczono' => 'dostarczone', 'potwierdzenie' => 'potwierdzone', 'termin_dostawy' => 'potwierdzone', 'zmiana_terminu' => 'potwierdzone'][$a['typ']] ?? 'zamowione';
  $pdo->prepare('INSERT INTO harm_dostawy(order_id,dostawca,co,typ,data_zamowienia,termin_dostawy,status,przypisanie,mail_id,utworzono) VALUES(?,?,?,?,?,?,?,?,?,NOW())')
    ->execute([$oid, mb_substr((string)$a['dostawca'], 0, 190) ?: null, mb_substr(implode('; ', (array)$a['pozycje']) ?: $a['streszczenie'], 0, 4000), $a['typ'], $dataZam, $termin, $status, $przyp, $mailId]);
  $dId = (int)$pdo->lastInsertId(); $stat['dostawy']++;
  // mail technologa (Gienek/Rafał) do zamowienia@ przypisany do zlecenia → arkusze do plików zlecenia, lista do materiałów (Przebieg zleceń)
  if ($oid && $przyp === 'pewne') {
    try { require_once __DIR__ . '/przebieg.php'; $wcz = przeb_mail_technologa($pdo, (int)$oid, $m); if ($wcz) $stat['rozpiski'] = ($stat['rozpiski'] ?? 0) + 1; }
    catch (Throwable $e) { error_log('[panel] rozpiska z maila ' . $mailId . ': ' . $e->getMessage()); }
  }
  $opisMaila = '„' . mb_substr($m['temat'], 0, 120) . '” od ' . mb_substr($m['od'], 0, 80) . ' (' . date('d.m', strtotime($m['data'])) . ', folder ' . $folder . ')';
  if ($przyp === 'do_przypisania') {
    $stat['do_przypisania']++;
    $opcje = [];
    foreach (array_slice((array)$a['kandydaci'], 0, 4) as $k) { try { $z = mcp_zamowienie($pdo, (int)$k['zamowienie_id']); $opcje[] = '#' . (int)$k['zamowienie_id'] . ' ' . $z['klient']; } catch (Throwable $e) {} }
    // pytanie tylko gdy AI ma kandydatów – reszta zostaje na liście „do przypisania” (bez zasypywania pytaniami)
    if ($opcje) { $opcje[] = 'Nie dotyczy zlecenia';
    harm_pytanie_dodaj($pdo, 'Do którego zlecenia należy mail ' . $opisMaila . '? ' . $a['streszczenie'], null, $opcje, 'obaj', 'poczta', $dId); }
  } elseif (in_array($a['typ'], ['potwierdzenie', 'termin_dostawy', 'zmiana_terminu'], true) && $termin) {
    $z = mcp_zamowienie($pdo, (int)$oid);
    harm_pytanie_dodaj($pdo, 'Dostawa do #' . $oid . ' ' . $z['klient'] . ' (' . ($a['dostawca'] ?: 'dostawca') . ') potwierdzona na ' . date('d.m', strtotime($termin)) . '. Co dalej – zaplanować rozkrój/produkcję?', (int)$oid,
      ['Tak – zaproponuj termin produkcji', 'Tak – i termin montażu', 'Jeszcze nie'], 'obaj', 'poczta', null);
  }
}

// ── raport poranny (7:00 w dni robocze) ──
function harm_raport_html(PDO $pdo): array {
  $e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
  $dzis = date('Y-m-d'); $jutro = date('Y-m-d', strtotime('+1 day'));
  $dost = harm_dostawy_lista($pdo, ['od' => $dzis, 'do' => $jutro]);
  $czeka = $pdo->query("SELECT d.order_id, TRIM(CONCAT(COALESCE(o.client_first_name,''),' ',COALESCE(o.client_last_name,''))) klient, d.dostawca, DATE_FORMAT(d.termin_dostawy,'%d.%m') termin
     FROM harm_dostawy d JOIN orders o ON o.id=d.order_id WHERE d.status IN ('zamowione','potwierdzone') AND (d.termin_dostawy IS NULL OR d.termin_dostawy >= CURDATE()) AND COALESCE(o.is_finished,0)=0 ORDER BY d.termin_dostawy IS NULL, d.termin_dostawy LIMIT 40")->fetchAll(PDO::FETCH_ASSOC);
  $pyt = harm_pytania_otwarte($pdo);
  $etapy = harm_etapy_lista($pdo, ['od' => $dzis, 'do' => $jutro]);
  $mont = $pdo->query("SELECT o.id, TRIM(CONCAT(COALESCE(o.client_first_name,''),' ',COALESCE(o.client_last_name,''))) klient, o.install_city miasto, DATE_FORMAT(COALESCE(o.install_date_new,o.install_date),'%d.%m') d
     FROM orders o WHERE COALESCE(o.is_deleted,0)=0 AND COALESCE(o.is_finished,0)=0 AND COALESCE(o.install_date_new,o.install_date) BETWEEN CURDATE() AND CURDATE() + INTERVAL 1 DAY ORDER BY 4")->fetchAll(PDO::FETCH_ASSOC);
  $k = harm_koszty($pdo);
  $lista = fn(array $w) => $w ? '<ul style="margin:4px 0 14px;padding-left:20px">' . implode('', array_map(fn($x) => '<li>' . $x . '</li>', $w)) . '</ul>' : '<p style="color:#6b7280;margin:4px 0 14px">brak</p>';
  $h = '<div style="font:15px/1.5 Arial,sans-serif;color:#1f2937;max-width:700px"><h2 style="margin:0 0 4px">Harmonogram – ' . harm_dzien_tyg($dzis) . ' ' . date('d.m.Y') . '</h2>';
  $h .= '<h3 style="margin:14px 0 2px">🚚 Dostawy dziś i jutro</h3>' . $lista(array_map(fn($d) => '<b>' . date('d.m', strtotime($d['termin_dostawy'])) . '</b> ' . $e($d['dostawca'] ?: 'dostawca?') . ' – ' . $e(mb_substr((string)$d['co'], 0, 120)) . ($d['zamowienie_id'] ? ' → #' . (int)$d['zamowienie_id'] . ' ' . $e($d['klient']) : ' → <i>nieprzypisane</i>'), $dost));
  $h .= '<h3 style="margin:14px 0 2px">🔧 Montaże dziś i jutro</h3>' . $lista(array_map(fn($m) => '<b>' . $m['d'] . '</b> #' . (int)$m['id'] . ' ' . $e($m['klient']) . ($m['miasto'] ? ', ' . $e($m['miasto']) : ''), $mont));
  $h .= '<h3 style="margin:14px 0 2px">📋 Etapy na dziś i jutro</h3>' . $lista(array_map(fn($x) => '#' . (int)$x['zamowienie_id'] . ' ' . $e($x['klient']) . ' – ' . $e(HARM_ETAPY[$x['etap']] ?? $x['etap']) . ' (' . $e($x['plan_od'] ? date('d.m', strtotime($x['plan_od'])) : '?') . '–' . $e($x['plan_do'] ? date('d.m', strtotime($x['plan_do'])) : '?') . ')', $etapy));
  $h .= '<h3 style="margin:14px 0 2px">⏳ Zlecenia czekające na materiały</h3>' . $lista(array_map(fn($c) => '#' . (int)$c['order_id'] . ' ' . $e($c['klient']) . ' – ' . $e($c['dostawca'] ?: 'dostawca?') . ($c['termin'] ? ', termin ' . $c['termin'] : ', termin nieznany'), $czeka));
  $h .= '<h3 style="margin:14px 0 2px">❓ Otwarte pytania od AI (' . count($pyt) . ')</h3>' . $lista(array_map(fn($p) => '<b>[pytanie ' . (int)$p['id'] . ']</b> ' . $e(mb_substr($p['tresc'], 0, 220)) . ($p['opcje'] ? ' <span style="color:#6b7280">(' . $e(implode(' / ', $p['opcje'])) . ')</span>' : ''), array_slice($pyt, 0, 15)));
  $h .= '<p style="margin:16px 0 4px"><a href="' . $e(rtrim((string)envv('BASE_URL', 'https://panel.smartmeble.pl'), '/')) . '/frontend/harmonogram_ai.html" style="color:#4d7c0f;font-weight:bold">Otwórz Harmonogram AI →</a></p>' . harm_mail_stopka_odpowiedzi() . '</div>';
  return ['html' => $h, 'koszty_html' => '<p style="font:13px Arial,sans-serif;color:#6b7280;border-top:1px solid #e5e7eb;padding-top:8px;margin-top:16px">' . $e(harm_koszty_tekst($k)) . '</p>',
    'temat' => 'Harmonogram ' . date('d.m') . ': dostawy ' . count($dost) . ', montaże ' . count($mont) . ', pytania ' . count($pyt)];
}

// ── odpowiedzi Kamila i Daniela na maile panelu (raport 7:00, „Na dziś”) – 2026-12-28 ──
// Maile panelu do kierownictwa mają Reply-To = skrzynka czytana przez panel (zamowienia@). Odpowiedź z adresu Kamila/Daniela
// z tematem „Re: …” trafia do czatu Harmonogramu AI (te same narzędzia co w panelu i konektorze), a wynik wraca mailem.
function harm_odpowiedzi_adres(): string { return (string)envv('HARMONOGRAM_ODPOWIEDZI', 'zamowienia@smartmeble.pl'); }
function harm_mail_stopka_odpowiedzi(): string {
  return '<p style="font:13px/1.5 Arial,sans-serif;color:#374151;background:#f3f4f6;border-radius:8px;padding:8px 12px;margin:14px 0 4px">✉️ <b>Możesz po prostu odpowiedzieć na tego maila</b>, np. „pytanie 12: tak”, „sprawa 5 zrobiona”, „przesuń montaż Nowaka na 14.01”, „co z dostawą do Rączki?”. AI panelu zapisze to w panelu (ślad w dzienniku, da się cofnąć) i odpisze, co zrobiło.</p>';
}
function harm_mail_od_kierownictwa(PDO $pdo, array $m): ?array {
  if (!preg_match('/^\s*(re|odp|odp\.|aw|fwd?)\s*:/iu', $m['temat'])) return null;
  if (!preg_match('/harmonogram|na dziś|przebieg|panel/iu', $m['temat'])) return null;
  if (!preg_match('/[\w.+-]+@[\w.-]+/u', mb_strtolower($m['od']), $x)) return null;
  foreach (harm_dozwoleni() as $id) { $u = harm_uzytkownik($pdo, $id); if ($u && (int)$u['is_active'] === 1 && mb_strtolower(trim((string)$u['email'])) === $x[0]) return $u; }
  return null;
}
/** Tekst odpowiedzi bez cytatu + cytowany mail (kontekst: do czego się odnosi). */
function harm_mail_bez_cytatu(string $t): array {
  $t = str_replace("\r", '', $t);
  $wz = '/^(>|W dniu .*(napisał|pisze)|On .*wrote|Dnia .*napisał|-{2,}\s*(Original|Oryginalna|Wiadomość|Forwarded)|Od:\s|From:\s|Wysłano z |Sent from )/mu';
  if (preg_match($wz, $t, $mm, PREG_OFFSET_CAPTURE)) return [trim(substr($t, 0, $mm[0][1])), trim(preg_replace('/^>\s?/mu', '', substr($t, $mm[0][1])))];
  return [trim($t), ''];
}
function harm_mail_markdown_html(string $t): string {
  $h = htmlspecialchars($t, ENT_QUOTES, 'UTF-8');
  $h = preg_replace(['/\*\*(.+?)\*\*/u', '/^#{1,4}\s*(.+)$/mu', '/^\s*[-*•]\s+(.+)$/mu'], ['<b>$1</b>', '<b>$1</b>', '• $1'], $h);
  return '<div style="font:15px/1.55 Arial,sans-serif;color:#1f2937;max-width:700px">' . nl2br($h) . '</div>';
}
function harm_mail_odpowiedz_obsluz(PDO $pdo, array $u, array $m, string $mid, string $folder, int $uid, array &$stat): void {
  [$tresc, $cytat] = harm_mail_bez_cytatu((string)$m['tekst']);
  $pdo->prepare("INSERT INTO harm_poczta_maile(message_id,folder,uid,od,do_kogo,temat,data,zalaczniki,wynik,utworzono) VALUES(?,?,?,?,?,?,?,'','odpowiedz',NOW())")
    ->execute([$mid, $folder, $uid, mb_substr($m['od'], 0, 250), mb_substr($m['do'], 0, 250), mb_substr($m['temat'], 0, 400), $m['data']]);
  $stat['odpowiedzi'] = ($stat['odpowiedzi'] ?? 0) + 1;
  if ($tresc === '') return;
  $st = $pdo->prepare("SELECT COUNT(*) FROM harm_czat WHERE user_id=? AND tresc LIKE '(e-mail)%' AND utworzono >= CURDATE()"); $st->execute([(int)$u['id']]);
  if ((int)$st->fetchColumn() >= 30) { error_log('[panel] odpowiedzi mailowe: limit dzienny ' . $u['full_name']); return; }
  $pdo->prepare("INSERT INTO harm_czat(user_id,autor,rola,tresc,utworzono) VALUES(?,?,'user',?,NOW())")->execute([(int)$u['id'], $u['full_name'],
    '(e-mail) ' . mb_substr($tresc, 0, 6000) . ($cytat !== '' ? "\n\n[Odpowiedź na mail panelu „" . preg_replace('/^\s*((re|odp|aw)\s*:\s*)+/iu', '', $m['temat']) . "” – jego treść, do której się odnosi:]\n" . mb_substr($cytat, 0, 5000) : '')]);
  $GLOBALS['harm_zrodlo'] = 'poczta';
  try { $id = harm_odpowiedz($pdo, $u); } finally { unset($GLOBALS['harm_zrodlo']); }
  $r = $pdo->query('SELECT tresc, akcje_json FROM harm_czat WHERE id=' . (int)$id)->fetch(PDO::FETCH_ASSOC);
  $html = harm_mail_markdown_html((string)$r['tresc']);
  if (!empty($r['akcje_json'])) $html .= '<p style="font:14px Arial,sans-serif"><a href="' . htmlspecialchars(rtrim((string)envv('BASE_URL', 'https://panel.smartmeble.pl'), '/')) . '/frontend/harmonogram_ai.html" style="color:#4d7c0f;font-weight:bold">Propozycje do zatwierdzenia / Cofnij →</a></p>';
  $html .= harm_mail_stopka_odpowiedzi();
  $temat = preg_match('/^\s*(re|odp)\s*:/iu', $m['temat']) ? $m['temat'] : 'Re: ' . $m['temat'];
  smtp_send($u['email'], envv('SMTP_FROM', 'powiadomienia@smartmeble.pl'), 'Panel – Harmonogram AI', $temat, $html, harm_odpowiedzi_adres());
}
