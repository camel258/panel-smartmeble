<?php
// Plan cięcia CNC z pliku Bartka (Google Drive, arkusz „PRODUKCJA CNC”) – 2026-12-28, polecenie Kamila.
// Układ arkusza: wiersz z datą w kolumnie K otwiera dzień; pod nim pozycje: D = rodzaj płyty, F = klient / nr zamówienia,
// G = BIURO, H = CNC, I = OKLEINIARKA (oczekujące / w trakcie / zakończone), J = uwagi.
// Panel czyta plik co ~15 min (cron „biezace”), dopasowuje pozycje do zleceń po nazwisku klienta, ustawia planowany dzień cięcia,
// odhacza „pocięte”, gdy wszystkie płyty zlecenia są zakończone na CNC, i pokazuje widok „Plan cięcia”.

require_once __DIR__ . '/przebieg.php';

const PRZEB_CNC_PLIK_DOMYSLNY = '1Ml0k8mvi8mUqfzIVntJ5l_1cT_xKU621';
const PRZEB_CNC_DNI_WSTECZ = 45;

function przeb_cnc_schemat(PDO $pdo): void {
  $pdo->exec("CREATE TABLE IF NOT EXISTS przeb_cnc (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, dzien DATE NOT NULL, wiersz INT NOT NULL, plyta VARCHAR(120) NULL,
    klient VARCHAR(160) NULL, order_id INT UNSIGNED NULL, biuro VARCHAR(20) NULL, cnc VARCHAR(20) NULL, oklejarka VARCHAR(20) NULL, uwagi VARCHAR(300) NULL,
    KEY (dzien), KEY (order_id)) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}
function przeb_cnc_norm(string $s): string {
  $s = strtr(mb_strtoupper($s), ['Ą' => 'A', 'Ć' => 'C', 'Ę' => 'E', 'Ł' => 'L', 'Ń' => 'N', 'Ó' => 'O', 'Ś' => 'S', 'Ź' => 'Z', 'Ż' => 'Z']);
  return trim(preg_replace('/[^A-Z0-9]+/', ' ', $s));
}
function przeb_cnc_stan(?string $s): ?string {
  $s = mb_strtolower(trim((string)$s));
  if ($s === '') return null;
  if (str_starts_with($s, 'zako')) return 'zakonczone';
  if (str_contains($s, 'trak')) return 'w_toku';
  if (str_starts_with($s, 'ocz')) return 'oczekujace';
  return mb_substr($s, 0, 20);
}
function przeb_cnc_data(string $v, ?string $poprz): ?string {
  $v = trim($v); $d = null;
  if (preg_match('/^(\d{1,2})\.(\d{1,2})\.(\d{4})$/', $v, $m)) $d = sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
  elseif (is_numeric($v) && (float)$v > 40000 && (float)$v < 60000) $d = date('Y-m-d', (int)round(((float)$v - 25569) * 86400));
  if (!$d || !strtotime($d)) return null;
  // literówki w roku (np. 06.01.2026 po 05.01.2027)
  if ($poprz && $d < $poprz) { $d1 = date('Y-m-d', strtotime($d . ' +1 year')); if ($d1 >= $poprz && strtotime($d1) <= strtotime($poprz) + 60 * 86400) $d = $d1; }
  return $d;
}
/** Dopasowanie tekstu z kolumny „klient” do zlecenia: nazwisko klienta (bez polskich znaków, dopuszczalna 1 literówka). */
function przeb_cnc_dopasuj(array $zlec, string $klient, string $plyta): ?int {
  $t = przeb_cnc_norm($klient); if ($t === '' || preg_match('/^\d+$/', str_replace(' ', '', $t))) return null;
  $slowa = explode(' ', $t); $kand = [];
  foreach ($zlec as $z) {
    $n = $z['n']; if (strlen($n) < 3) continue;
    foreach ($slowa as $s) if ($s === $n || (strlen($n) >= 6 && strlen($s) === strlen($n) && $s[0] === $n[0] && levenshtein($s, $n) <= 1)) { $kand[$z['id']] = $z; break; }
  }
  if (count($kand) > 1) {   // kilka zleceń klienta: zlecenie „sam blat kamienny” tylko dla kamienia
    $kamien = (bool)preg_match('/kamie|konglomerat|spiek|kwarc/iu', $plyta);
    $f = array_filter($kand, fn($z) => (bool)preg_match('/blat kamie|konglomerat|spiek|kwarc/iu', (string)$z['p']) === $kamien);
    if ($f) $kand = $f;
  }
  if (count($kand) > 1) { uasort($kand, fn($a, $b) => abs(strtotime((string)$a['m'] ?: '2099-01-01') - time()) <=> abs(strtotime((string)$b['m'] ?: '2099-01-01') - time())); }
  return $kand ? (int)array_key_first($kand) : null;
}
/** Pobiera plik, zapisuje plan cięcia i aktualizuje zlecenia. Zwraca statystykę. */
function przeb_cnc_odswiez(PDO $pdo, bool $wymus = false, bool $proba = false): array {
  if (!$proba) { przeb_schemat($pdo); przeb_cnc_schemat($pdo); }
  $ost = (string)harm_stan($pdo, 'cnc_odczyt', '');
  if (!$wymus && $ost !== '' && strtotime($ost) > time() - 14 * 60) return ['pominieto' => true];
  $id = (string)harm_stan($pdo, 'cnc_plik_id', PRZEB_CNC_PLIK_DOMYSLNY);
  $tmp = tempnam(sys_get_temp_dir(), 'cnc');
  $ch = curl_init('https://docs.google.com/spreadsheets/d/' . rawurlencode($id) . '/export?format=xlsx');
  $fp = fopen($tmp, 'wb');
  curl_setopt_array($ch, [CURLOPT_FILE => $fp, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 60, CURLOPT_USERAGENT => 'panel-smartmeble']);
  curl_exec($ch); $kod = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $typ = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE); curl_close($ch); fclose($fp);
  if ($kod !== 200 || !str_contains($typ, 'spreadsheetml')) { @unlink($tmp); harm_stan_zapisz($pdo, 'cnc_blad', date('Y-m-d H:i') . " – plik niedostępny (HTTP $kod)"); throw new PrzebBlad("Plik CNC niedostępny (HTTP $kod) – sprawdź udostępnianie „każdy z linkiem”."); }
  try { $ark = przeb_arkusz_wiersze($tmp); } finally { @unlink($tmp); }
  $w = reset($ark) ?: [];
  $od = date('Y-m-d', strtotime('-' . PRZEB_CNC_DNI_WSTECZ . ' days'));
  $zlec = []; $otwarte = [];
  foreach ($pdo->query("SELECT id, client_last_name, item_description p, COALESCE(install_date_new,install_date) m, COALESCE(is_finished,0) f FROM orders WHERE COALESCE(is_deleted,0)=0
      AND (COALESCE(is_finished,0)=0 OR COALESCE(install_date_new,install_date) >= CURDATE() - INTERVAL 60 DAY)")->fetchAll(PDO::FETCH_ASSOC) as $z)
    foreach (explode(' ', przeb_cnc_norm((string)$z['client_last_name'])) as $czesc) if (strlen($czesc) >= 3) { $zlec[] = ['id' => (int)$z['id'], 'n' => $czesc, 'p' => $z['p'], 'm' => $z['m']]; $otwarte[(int)$z['id']] = !(int)$z['f']; }
  $dzien = null; $wiersze = [];
  foreach ($w as $i => $r) {
    if ($i < 2) continue;   // nagłówek (K1 = data wydruku)
    $k = (string)($r[10] ?? '');
    if ($k !== '' && ($d = przeb_cnc_data($k, $dzien))) { $dzien = $d; continue; }
    if (!$dzien || $dzien < $od) continue;
    $plyta = trim((string)($r[3] ?? '')); $kl = trim((string)($r[5] ?? ''));
    if ($plyta === '' && $kl === '') continue;
    $wiersze[] = [$dzien, $i + 1, mb_substr($plyta, 0, 120), mb_substr($kl, 0, 160), przeb_cnc_dopasuj($zlec, $kl, $plyta),
      przeb_cnc_stan($r[6] ?? null), przeb_cnc_stan($r[7] ?? null), przeb_cnc_stan($r[8] ?? null), mb_substr(trim((string)($r[9] ?? '')), 0, 300) ?: null];
  }
  if ($proba) return $wiersze;
  if (!$wiersze) throw new PrzebBlad('W pliku CNC nie znalazłem pozycji z ostatnich ' . PRZEB_CNC_DNI_WSTECZ . ' dni – zmienił się układ arkusza?');
  $pdo->beginTransaction();
  $pdo->exec('DELETE FROM przeb_cnc');
  $ins = $pdo->prepare('INSERT INTO przeb_cnc(dzien,wiersz,plyta,klient,order_id,biuro,cnc,oklejarka,uwagi) VALUES(?,?,?,?,?,?,?,?,?)');
  foreach ($wiersze as $x) $ins->execute($x);
  $pdo->commit();
  // zlecenia: planowany dzień cięcia, „pocięte”, kolejka CNC
  $stat = ['pozycji' => count($wiersze), 'dopasowanych' => count(array_filter($wiersze, fn($x) => $x[4])), 'pociete' => 0, 'plan' => 0];
  $grp = []; foreach ($wiersze as $x) if ($x[4]) $grp[$x[4]][] = $x;
  foreach ($grp as $oid => $poz) {
    $niez = array_filter($poz, fn($x) => $x[6] !== 'zakonczone');
    $plan = $niez ? min(array_map(fn($x) => $x[0], $niez)) : max(array_map(fn($x) => $x[0], $poz));
    $pz = przeb_zlecenie_rek($pdo, $oid);
    if (($pz['ciecie_zrodlo'] ?? '') !== 'recznie' && $pz['ciecie_plan'] !== $plan) { przeb_zlecenie_ustaw($pdo, $oid, ['ciecie_plan' => $plan, 'ciecie_zrodlo' => 'plik Bartka']); $stat['plan']++; }
    $kol = $pdo->prepare("SELECT id, stan FROM przeb_kolejka WHERE order_id=? AND stanowisko='cnc' AND stan<>'skonczone'"); $kol->execute([$oid]); $kp = $kol->fetch(PDO::FETCH_ASSOC);
    if (!$niez) {
      $przed = przeb_checklista($pdo, $oid)['plyty_ciete'] ?? null;
      if (!empty($otwarte[$oid]) && (int)($przed['is_done'] ?? 0) !== 1) {
        przeb_checklista_ustaw($pdo, $oid, 'plyty_ciete', true, 'plik CNC Bartka'); $stat['pociete']++;
        harm_zmiana_zapisz($pdo, null, 'panel', 'przebieg', 'Odhaczono „plyty_ciete” wg pliku CNC Bartka – #' . $oid . ' ' . harm_klient($pdo, $oid), [], 'przeb_cl', $oid . ':plyty_ciete', [$oid],
          ['is_done' => $przed ? (int)$przed['is_done'] : null]);
      }
      if ($kp && !empty($otwarte[$oid])) $pdo->prepare("UPDATE przeb_kolejka SET stan='skonczone', koniec_at=COALESCE(koniec_at,NOW()), start_at=COALESCE(start_at,NOW()), kto='plik CNC Bartka' WHERE id=?")->execute([$kp['id']]);
    } elseif ($kp && !empty($otwarte[$oid]) && $kp['stan'] === 'czeka' && array_filter($poz, fn($x) => in_array($x[6], ['w_toku', 'zakonczone'], true)))
      $pdo->prepare("UPDATE przeb_kolejka SET stan='w_toku', start_at=COALESCE(start_at,NOW()), kto='plik CNC Bartka' WHERE id=?")->execute([$kp['id']]);
  }
  harm_stan_zapisz($pdo, 'cnc_odczyt', date('Y-m-d H:i:s')); harm_stan_zapisz($pdo, 'cnc_blad', '');
  return $stat;
}
/** Dane do widoku „Plan cięcia”. */
function przeb_cnc_plan(PDO $pdo, int $dniWstecz = 10): array {
  przeb_cnc_schemat($pdo);
  $st = $pdo->prepare("SELECT c.*, TRIM(CONCAT(COALESCE(o.client_first_name,''),' ',COALESCE(o.client_last_name,''))) zlecenie, COALESCE(o.install_date_new,o.install_date) montaz
    FROM przeb_cnc c LEFT JOIN orders o ON o.id=c.order_id WHERE c.dzien >= CURDATE() - INTERVAL ? DAY ORDER BY c.dzien, c.wiersz");
  $st->execute([$dniWstecz]);
  $poz = $st->fetchAll(PDO::FETCH_ASSOC);
  $zl = [];
  foreach ($pdo->query("SELECT order_id, COUNT(*) n, SUM(cnc='zakonczone') z, SUM(cnc='w_toku') t, MIN(CASE WHEN cnc<>'zakonczone' OR cnc IS NULL THEN dzien END) nast FROM przeb_cnc WHERE order_id IS NOT NULL GROUP BY order_id")->fetchAll(PDO::FETCH_ASSOC) as $r)
    $zl[(int)$r['order_id']] = $r;
  return ['pozycje' => $poz, 'zlecenia' => $zl, 'odczyt' => harm_stan($pdo, 'cnc_odczyt', ''), 'blad' => harm_stan($pdo, 'cnc_blad', ''), 'dzis' => date('Y-m-d')];
}
