<?php
// Eksport wycen ze strony (formularz www / konfigurator) do folderu wymiany dla asystenta CLAUDE-FIRMA (prośba Kamila 2027-01-01).
//   php backend/cli/wyceny_eksport.php            – cron co 2 min (konto panel): eksport nowych wycen + sprzątanie folderów > 60 dni
//   php backend/cli/wyceny_eksport.php --numer=W-2027-0069   – eksport jednej wyceny (ponownie, jeśli już jest)
// Folder: /srv/agenci/wyceny/<numer>/ { dane.json, pliki klienta (bezpieczne nazwy), GOTOWE (pusty, na końcu) }.
// Uprawnienia: katalog główny panel:agenci-firma 2750 (setgid) → konto SFTP firmaasystent (grupa agenci-firma) ma tylko odczyt.
// Co eksportujemy: wyceny wysłane (submitted_at) o id >= WYCENY_EKSPORT_OD_ID (start: wszystkie „nowe” w dniu wdrożenia),
// z ostatnich 60 dni; wycena z plikami czeka, aż wszystkie zadeklarowane pliki dojdą (najdłużej 60 min od wysłania).
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$_SERVER['REQUEST_METHOD'] = 'GET';
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../lib/api_helpers.php';

const WE_KATALOG = '/srv/agenci/wyceny';
const WE_DNI = 60;
$opcje = []; foreach (array_slice($argv, 1) as $a) if (preg_match('/^--([a-z]+)(?:=(.*))?$/', $a, $m)) $opcje[$m[1]] = $m[2] ?? true;
$lock = fopen(sys_get_temp_dir() . '/panel-wyceny-eksport.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) exit(0);
umask(0027);
$log = fn($t) => print(date('Y-m-d H:i:s') . " [wyceny_eksport] $t\n");
if (!is_dir(WE_KATALOG) || !is_writable(WE_KATALOG)) { $log('brak katalogu ' . WE_KATALOG . ' lub brak zapisu'); exit(1); }

function we_bezpieczna_nazwa(string $n, int $nr): string {
  $n = basename(str_replace('\\', '/', $n));
  $t = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', strtr($n, ['ą'=>'a','ć'=>'c','ę'=>'e','ł'=>'l','ń'=>'n','ó'=>'o','ś'=>'s','ź'=>'z','ż'=>'z','Ą'=>'A','Ć'=>'C','Ę'=>'E','Ł'=>'L','Ń'=>'N','Ó'=>'O','Ś'=>'S','Ź'=>'Z','Ż'=>'Z']));
  $t = preg_replace('/[^A-Za-z0-9._-]+/', '_', (string)$t);
  $t = trim(preg_replace('/[._]{2,}/', '_', $t), '._-');
  $ext = strtolower(pathinfo($t, PATHINFO_EXTENSION));
  $baza = pathinfo($t, PATHINFO_FILENAME);
  if ($baza === '') $baza = 'plik';
  $baza = substr($baza, 0, 80);
  $ext = preg_match('/^[a-z0-9]{1,8}$/', $ext) ? '.' . $ext : '';
  return sprintf('%02d_%s%s', $nr, $baza, $ext);
}

function we_usun_katalog(string $k): void {
  if (!is_dir($k) || is_link($k)) return;
  foreach (scandir($k) as $f) { if ($f === '.' || $f === '..') continue; $p = "$k/$f"; is_dir($p) && !is_link($p) ? we_usun_katalog($p) : @unlink($p); }
  @rmdir($k);
}

function we_eksportuj(PDO $pdo, array $w, callable $log): bool {
  $numer = (string)$w['number'];
  if (!preg_match('/^W-\d{4}-\d{3,6}$/', $numer)) { $log("pomijam – dziwny numer: $numer"); return false; }
  $st = $pdo->prepare('SELECT id, kind, orig_name, stored_name, size, complete FROM www_wyceny_files WHERE request_id=? ORDER BY id');
  $st->execute([(int)$w['id']]);
  $pliki = $st->fetchAll(PDO::FETCH_ASSOC);
  $zrodlo = api_private_files_base() . '/wyceny_www/' . (int)$w['id'];
  $cel = WE_KATALOG . '/' . $numer;
  $tmp = WE_KATALOG . '/.tmp-' . $numer . '-' . getmypid();
  we_usun_katalog($tmp);
  if (!mkdir($tmp, 0750)) { $log("$numer: nie mogę utworzyć $tmp"); return false; }
  $lista = []; $nr = 0; $brak = [];
  foreach ($pliki as $f) {
    $src = $zrodlo . '/' . basename((string)$f['stored_name']);
    if (!(int)$f['complete'] || !is_file($src)) { $brak[] = $f['orig_name']; continue; }
    $nazwa = we_bezpieczna_nazwa((string)$f['orig_name'], ++$nr);
    if (!copy($src, "$tmp/$nazwa")) { $brak[] = $f['orig_name']; $nr--; continue; }
    chmod("$tmp/$nazwa", 0640);
    $lista[] = ['plik' => $nazwa, 'nazwa_oryginalna' => $f['orig_name'], 'rodzaj' => $f['kind'] === 'render' ? 'wizualizacja z konfiguratora' : 'plik od klienta', 'rozmiar' => (int)filesize("$tmp/$nazwa")];
  }
  $dane = [
    'numer' => $numer,
    'data' => $w['submitted_at'] ?: $w['created_at'],
    'imie_nazwisko' => $w['client_name'],
    'telefon' => $w['client_phone'],
    'email' => $w['client_email'],
    'miejscowosc' => $w['client_city'],
    'kod_pocztowy' => $w['client_postcode'],
    'rodzaj' => $w['furniture_type'] !== '' && $w['furniture_type'] !== null ? $w['furniture_type'] : ($w['path'] === 'pliki' ? 'opis + pliki (bez konfiguratora)' : $w['path']),
    'termin' => $w['deadline'],
    'wiadomosc' => (string)$w['message'],
    'zrodlo_zapytania' => $w['path'] === 'konfigurator' ? 'konfigurator 3D na smartmeble.pl' : 'formularz z plikami na smartmeble.pl',
    'skad_wie_o_firmie' => $w['source'],
    'agd' => (bool)$w['agd'],
    'konfiguracja' => $w['summary_json'] ? json_decode($w['summary_json'], true) : null,
    'konfiguracja_dane' => $w['config_json'] ? json_decode($w['config_json'], true) : null,
    'pliki' => $lista,
    'pliki_brakujace' => $brak,
    'wyeksportowano' => date('Y-m-d H:i:s'),
  ];
  file_put_contents("$tmp/dane.json", json_encode($dane, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
  chmod("$tmp/dane.json", 0640);
  we_usun_katalog($cel);
  if (!rename($tmp, $cel)) { we_usun_katalog($tmp); $log("$numer: nie udało się przenieść do $cel"); return false; }
  touch("$cel/GOTOWE"); chmod("$cel/GOTOWE", 0640);   // GOTOWE zawsze na końcu
  $log("$numer: zapisano (" . count($lista) . ' plików' . ($brak ? ', brakuje: ' . count($brak) : '') . ')');
  return true;
}

$pdo = db(); $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$kol = 'id, number, path, furniture_type, client_name, client_phone, client_email, client_city, client_postcode, deadline, source, message, config_json, summary_json, agd, files_declared, created_at, submitted_at';

if (!empty($opcje['numer'])) {
  $st = $pdo->prepare("SELECT $kol FROM www_wyceny WHERE number=?"); $st->execute([(string)$opcje['numer']]);
  $w = $st->fetch(PDO::FETCH_ASSOC);
  if (!$w) { $log('nie ma wyceny ' . $opcje['numer']); exit(1); }
  exit(we_eksportuj($pdo, $w, $log) ? 0 : 1);
}

// 1) nowe wyceny
$odId = (int)envv('WYCENY_EKSPORT_OD_ID', '68');
$st = $pdo->prepare("SELECT $kol,
    (SELECT COUNT(*) FROM www_wyceny_files f WHERE f.request_id=w.id AND f.complete=1) AS pliki_ok,
    (SELECT COUNT(*) FROM www_wyceny_files f WHERE f.request_id=w.id) AS pliki_wszystkie
  FROM www_wyceny w
  WHERE w.submitted_at IS NOT NULL AND w.id >= ? AND w.created_at >= (NOW() - INTERVAL " . WE_DNI . " DAY)
  ORDER BY w.id");
$st->execute([$odId]);
foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $w) {
  if (is_file(WE_KATALOG . '/' . $w['number'] . '/GOTOWE')) continue;
  $komplet = (int)$w['pliki_ok'] >= max((int)$w['files_declared'], (int)$w['pliki_wszystkie']);
  $dawno = strtotime((string)$w['submitted_at']) < time() - 3600;
  if (!$komplet && !$dawno) continue;   // pliki jeszcze się wgrywają
  we_eksportuj($pdo, $w, $log);
}

// 2) sprzątanie: foldery wycen starszych niż 60 dni (to tylko kopie) + porzucone .tmp-*
foreach (scandir(WE_KATALOG) as $f) {
  $p = WE_KATALOG . '/' . $f;
  if (str_starts_with($f, '.tmp-') && filemtime($p) < time() - 3600) { we_usun_katalog($p); continue; }
  if (!preg_match('/^W-\d{4}-\d{3,6}$/', $f) || !is_dir($p)) continue;
  $d = @json_decode((string)@file_get_contents("$p/dane.json"), true);
  $kiedy = is_array($d) && !empty($d['data']) ? strtotime((string)$d['data']) : filemtime($p);
  if ($kiedy && $kiedy < time() - WE_DNI * 86400) { we_usun_katalog($p); $log("$f: usunięto (starsze niż " . WE_DNI . ' dni)'); }
}
