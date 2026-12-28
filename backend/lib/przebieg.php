<?php
// Przebieg zlecenia (etap C, plan docs/plan-przebieg-zlecenia.html, zgoda Kamila 22.12.2026):
// 10 kroków z terminami liczonymi wstecz od daty montażu (M-21 rozpisane, M-14 materiał, M-7 gotowe do skręcania),
// lista materiałów zlecenia, kolejki stanowisk (oklejarka, lakiernia, CNC) z ekranem przy maszynie, analiza umowy przez AI,
// pytania do podpisującego umowę, poranne listy i alerty. Wymaga config.php i harmonogram.php.

require_once __DIR__ . '/harmonogram.php';
require_once __DIR__ . '/access.php';
require_once __DIR__ . '/api_helpers.php';

const PRZEB_NORMY_DOMYSLNE = ['pomiar' => 28, 'rozpiska' => 21, 'zamowienie' => 20, 'dostawa' => 14, 'ciecie' => 10, 'oklejanie' => 7, 'lakiernia' => 7, 'skrecanie' => 1,
  'schniecie_podkladu_h' => 24, 'schniecie_lakieru_h' => 48, 'oklejarka_mb_dzien' => 0];
const PRZEB_KROKI = [
  'umowa' => ['Umowa', 'podpisujący'], 'pomiar' => ['Pomiar', 'mierzący'], 'rozpiska' => ['Rozpiska', 'technolog'], 'zamowienie' => ['Zamówienie', 'Dominika'],
  'dostawa' => ['Dostawa', 'Dominika'], 'ciecie' => ['Cięcie CNC', 'Bartek'], 'oklejanie' => ['Oklejanie', 'oklejarka'], 'lakiernia' => ['Lakiernia', 'lakiernia'],
  'skrecanie' => ['Skręcanie', 'warsztat'], 'montaz' => ['Montaż', 'ekipa'],
];
const PRZEB_RODZAJE = ['plyta' => 'Płyty', 'obrzeze' => 'Obrzeża', 'front_lak' => 'Fronty lakierowane (MDF)', 'front' => 'Fronty kupowane', 'blat' => 'Blaty', 'okucia' => 'Okucia',
  'uchwyty' => 'Uchwyty', 'agd' => 'AGD', 'oswietlenie' => 'Oświetlenie', 'szklo' => 'Szkło / lustra', 'inne' => 'Inne'];
const PRZEB_STANY = ['do_zamowienia' => 'do zamówienia', 'zamowione' => 'zamówione', 'potwierdzone' => 'potwierdzone', 'dostarczone' => 'dostarczone', 'anulowane' => 'anulowane', 'z_magazynu' => 'z magazynu'];
const PRZEB_STANOWISKA = ['oklejarka' => 'Oklejarka', 'lakiernia' => 'Lakiernia', 'cnc' => 'CNC'];
const PRZEB_ETAPY_LAKIER = ['szlif' => 'Szlif', 'podklad' => 'Podkład', 'schniecie_podkladu' => 'Schnięcie podkładu', 'lakier' => 'Lakier', 'schniecie_lakieru' => 'Schnięcie lakieru',
  'polerowanie' => 'Polerowanie (połysk)', 'kontrola' => 'Kontrola jakości', 'pakowanie' => 'Pakowanie'];

class PrzebBlad extends RuntimeException {}

function przeb_schemat(PDO $pdo): void {
  static $ok = false; if ($ok) return; $ok = true;
  $t = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
  $pdo->exec("CREATE TABLE IF NOT EXISTS przeb_zlecenia (
    order_id INT UNSIGNED PRIMARY KEY, lakier TINYINT NULL, polysk TINYINT NOT NULL DEFAULT 0, rozpiska_gotowa DATETIME NULL, rozpiska_kto VARCHAR(120) NULL,
    ciecie_plan DATE NULL, ciecie_zrodlo VARCHAR(30) NULL, uwagi TEXT NULL, zmieniono DATETIME NULL)$t");
  $pdo->exec("CREATE TABLE IF NOT EXISTS przeb_materialy (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, order_id INT UNSIGNED NOT NULL, nazwa VARCHAR(300) NOT NULL, rodzaj VARCHAR(20) NOT NULL DEFAULT 'inne',
    ilosc VARCHAR(60) NULL, dostawca VARCHAR(120) NULL, stan VARCHAR(20) NOT NULL DEFAULT 'do_zamowienia', termin DATE NULL, dostawa_id INT UNSIGNED NULL,
    szkic TINYINT NOT NULL DEFAULT 0, zrodlo VARCHAR(20) NOT NULL DEFAULT 'recznie', uwagi VARCHAR(500) NULL, kto VARCHAR(120) NULL,
    utworzono DATETIME NOT NULL, zmieniono DATETIME NULL, KEY (order_id), KEY (stan), KEY (dostawa_id))$t");
  $pdo->exec("CREATE TABLE IF NOT EXISTS przeb_kolejka (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, stanowisko VARCHAR(20) NOT NULL, order_id INT UNSIGNED NOT NULL, opis VARCHAR(300) NULL, poz INT NOT NULL DEFAULT 1000,
    stan VARCHAR(12) NOT NULL DEFAULT 'czeka', etap VARCHAR(30) NULL, schnie_do DATETIME NULL, start_at DATETIME NULL, koniec_at DATETIME NULL,
    godz_szac DECIMAL(5,1) NULL, osoby VARCHAR(200) NULL, uwagi VARCHAR(500) NULL, problem VARCHAR(500) NULL, utworzono DATETIME NOT NULL, kto VARCHAR(120) NULL,
    KEY (stanowisko, stan), KEY (order_id))$t");
  $pdo->exec("CREATE TABLE IF NOT EXISTS przeb_stanowiska (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, nazwa VARCHAR(60) NOT NULL, rodzaj VARCHAR(20) NOT NULL, token_hash CHAR(64) NOT NULL UNIQUE, aktywny TINYINT NOT NULL DEFAULT 1,
    osoby VARCHAR(300) NULL, osoby_dzien DATE NULL, ostatnio DATETIME NULL, utworzono DATETIME NOT NULL)$t");
  $pdo->exec("CREATE TABLE IF NOT EXISTS przeb_analizy (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, order_id INT UNSIGNED NOT NULL, rodzaj VARCHAR(20) NOT NULL DEFAULT 'umowa', pliki_json TEXT NULL, wynik_json MEDIUMTEXT NULL,
    stan VARCHAR(12) NOT NULL DEFAULT 'gotowa', blad VARCHAR(500) NULL, usd DECIMAL(8,4) NULL, kto VARCHAR(120) NULL, kiedy DATETIME NOT NULL, KEY (order_id))$t");
  $pdo->exec("CREATE TABLE IF NOT EXISTS przeb_pytania (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, order_id INT UNSIGNED NOT NULL, analiza_id INT UNSIGNED NULL, rodzaj VARCHAR(12) NOT NULL DEFAULT 'pytanie',
    tresc VARCHAR(1000) NOT NULL, do_user_id INT UNSIGNED NULL, stan VARCHAR(12) NOT NULL DEFAULT 'otwarte', odpowiedz TEXT NULL, odp_kto VARCHAR(120) NULL, odp_kiedy DATETIME NULL,
    utworzono DATETIME NOT NULL, KEY (order_id), KEY (stan))$t");
  $pdo->exec("CREATE TABLE IF NOT EXISTS przeb_alerty (klucz VARCHAR(120) PRIMARY KEY, kiedy DATETIME NOT NULL)$t");
  // ekran oklejarki (28.12): planowany dzień i metry obrzeża na pozycji kolejki
  $kol = $pdo->query("SHOW COLUMNS FROM przeb_kolejka")->fetchAll(PDO::FETCH_COLUMN);
  if (!in_array('plan_dzien', $kol, true)) $pdo->exec('ALTER TABLE przeb_kolejka ADD plan_dzien DATE NULL AFTER poz, ADD obrzeze_mb DECIMAL(7,1) NULL AFTER godz_szac');
  // sprawy otwarte wdrożenia (przypominajka dla Kamila/Daniela – codziennie w porannym mailu, zakładka „Do zrobienia”)
  $pdo->exec("CREATE TABLE IF NOT EXISTS przeb_sprawy (id INT AUTO_INCREMENT PRIMARY KEY, tresc VARCHAR(500) NOT NULL, kto VARCHAR(20) NOT NULL DEFAULT 'kamil',
    termin DATE NULL, stan VARCHAR(12) NOT NULL DEFAULT 'otwarta', zrodlo VARCHAR(60) NULL, utworzono DATETIME NOT NULL, zamknieto DATETIME NULL, zamknal VARCHAR(120) NULL, INDEX(stan))$t");
}
const PRZEB_SPRAWY_KTO = ['kamil' => 1, 'daniel' => 2, 'obaj' => 0, 'claude' => -1];
function przeb_sprawa_dodaj(PDO $pdo, string $tresc, string $kto = 'kamil', ?string $termin = null, string $zrodlo = 'claude'): int {
  if (!isset(PRZEB_SPRAWY_KTO[$kto])) $kto = 'kamil';
  $pdo->prepare("INSERT INTO przeb_sprawy(tresc,kto,termin,zrodlo,utworzono) VALUES(?,?,?,?,NOW())")->execute([mb_substr(trim($tresc), 0, 500), $kto, $termin ?: null, $zrodlo]);
  return (int)$pdo->lastInsertId();
}
/** Lista spraw do porannego maila: [user_id => html]. */
function przeb_sprawy_mail(PDO $pdo): array {
  $r = $pdo->query("SELECT * FROM przeb_sprawy WHERE stan='otwarta' ORDER BY termin IS NULL, termin, id")->fetchAll(PDO::FETCH_ASSOC);
  $o = [];
  foreach ([1 => ['kamil', 'obaj', 'claude'], 2 => ['daniel', 'obaj']] as $uid => $kto) {
    $l = array_filter($r, fn($x) => in_array($x['kto'], $kto, true)); if (!$l) continue;
    $o[$uid] = '<p><b>Sprawy otwarte (' . count($l) . ')</b> – <a href="https://panel.smartmeble.pl/frontend/przebieg.html#sprawy">odhacz w panelu</a>:</p><ul>' . implode('', array_map(fn($x) => '<li>'
      . htmlspecialchars($x['tresc']) . ($x['kto'] === 'claude' ? ' <i>(po mojej stronie, czekam na Ciebie)</i>' : ($x['kto'] === 'obaj' ? ' <i>(Kamil i Daniel)</i>' : ''))
      . ($x['termin'] ? ' – <b>do ' . przeb_krotko($x['termin']) . ($x['termin'] < przeb_dzis() ? ' (po terminie)' : '') . '</b>' : '') . '</li>', $l)) . '</ul>';
  }
  return $o;
}

// ───────────────────────── pomocnicze ─────────────────────────
function przeb_normy(PDO $pdo): array {
  $n = json_decode((string)harm_stan($pdo, 'przeb_normy', ''), true);
  return array_merge(PRZEB_NORMY_DOMYSLNE, is_array($n) ? array_intersect_key(array_map('intval', $n), PRZEB_NORMY_DOMYSLNE) : []);
}
function przeb_dzis(): string { return date('Y-m-d'); }
function przeb_minus(string $d, int $dni): string { return date('Y-m-d', strtotime($d . ' -' . $dni . ' day')); }
function przeb_dni(string $od, string $do): int { return (int)round((strtotime($do . ' 12:00') - strtotime($od . ' 12:00')) / 86400); }
function przeb_krotko(?string $d): string { if (!$d) return ''; $t = strtotime($d); return ['nd', 'pn', 'wt', 'śr', 'cz', 'pt', 'sb'][(int)date('w', $t)] . ' ' . date('d.m', $t); }
function przeb_kto(?array $u): string { return $u ? (string)$u['full_name'] : 'AI'; }
function przeb_zlecenie_rek(PDO $pdo, int $oid): array {
  $st = $pdo->prepare('SELECT * FROM przeb_zlecenia WHERE order_id=?'); $st->execute([$oid]);
  return $st->fetch(PDO::FETCH_ASSOC) ?: ['order_id' => $oid, 'lakier' => null, 'polysk' => 0, 'rozpiska_gotowa' => null, 'rozpiska_kto' => null, 'ciecie_plan' => null, 'ciecie_zrodlo' => null, 'uwagi' => null];
}
function przeb_zlecenie_ustaw(PDO $pdo, int $oid, array $pola): void {
  $dozw = ['lakier', 'polysk', 'rozpiska_gotowa', 'rozpiska_kto', 'ciecie_plan', 'ciecie_zrodlo', 'uwagi'];
  $pola = array_intersect_key($pola, array_flip($dozw)); if (!$pola) return;
  $k = array_keys($pola);
  $sql = 'INSERT INTO przeb_zlecenia(order_id,' . implode(',', $k) . ',zmieniono) VALUES(?,' . implode(',', array_fill(0, count($k), '?')) . ',NOW()) ON DUPLICATE KEY UPDATE '
    . implode(',', array_map(fn($x) => "$x=VALUES($x)", $k)) . ',zmieniono=NOW()';
  $pdo->prepare($sql)->execute(array_merge([$oid], array_values($pola)));
}
function przeb_checklista(PDO $pdo, int $oid): array {
  $st = $pdo->prepare('SELECT item_code, is_done, done_by_name, DATE_FORMAT(done_at,"%Y-%m-%d %H:%i") done_at FROM order_checklists WHERE order_id=?'); $st->execute([$oid]);
  $o = []; foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $o[$r['item_code']] = $r; return $o;
}
/** Zaznacza pozycję istniejącej listy kontrolnej zlecenia (ta sama tabela co „Etapy produkcji” na karcie). */
function przeb_checklista_ustaw(PDO $pdo, int $oid, string $kod, bool $zrobione, string $kto, ?int $uid = null): void {
  static $etyk = ['umowa' => 'Podpisana umowa', 'pomiar' => 'Pomiar', 'rozpiska' => 'Rozpiska', 'okucia' => 'Zamówione okucia', 'plyty_zamowione' => 'Zamówione płyty',
    'plyty_ciete' => 'Pocięte płyty', 'plyty_oklejone' => 'Oklejone płyty', 'fronty' => 'Zamówione fronty', 'gotowe_montaz' => 'Gotowe do montażu',
    'zamontowane_warsztat' => 'Zamontowane na warsztacie', 'gotowe_transport' => 'Gotowe do transportu', 'w_trakcie_montazu' => 'W trakcie montażu'];
  if (!isset($etyk[$kod])) return;
  $pdo->prepare("INSERT INTO order_checklists(order_id,item_code,item_label,is_done,note,done_by,done_by_name,done_at) VALUES(?,?,?,?,NULL,?,?,CASE WHEN ?=1 THEN NOW() ELSE NULL END)
    ON DUPLICATE KEY UPDATE is_done=VALUES(is_done), done_by=VALUES(done_by), done_by_name=VALUES(done_by_name), done_at=CASE WHEN VALUES(is_done)=1 THEN COALESCE(done_at,NOW()) ELSE NULL END")
    ->execute([$oid, $kod, $etyk[$kod], $zrobione ? 1 : 0, $uid, mb_substr($kto, 0, 120), $zrobione ? 1 : 0]);
}
function przeb_zamowienie(PDO $pdo, int $oid): array {
  $st = $pdo->prepare("SELECT o.id, TRIM(CONCAT(COALESCE(o.client_first_name,''),' ',COALESCE(o.client_last_name,''))) klient, o.install_city miasto, o.item_description przedmiot,
    COALESCE(o.install_date_new, o.install_date) montaz, o.measure_due_date pomiar_termin, COALESCE(o.measure_done,0) pomiar_zrobiony, o.contract_date, o.contract_signer_id, o.scheduler_id,
    COALESCE(o.is_finished,0) zakonczone, COALESCE(o.is_deleted,0) usuniete, s.name status FROM orders o LEFT JOIN order_statuses s ON s.id=o.status_id WHERE o.id=?");
  $st->execute([$oid]); $z = $st->fetch(PDO::FETCH_ASSOC);
  if (!$z) throw new PrzebBlad('Nie ma zlecenia ' . $oid . '.');
  return $z;
}

// ───────────────────────── materiały ─────────────────────────
/** Stan materiału z uwzględnieniem dostawy z maila (dostawa „dostarczone” = materiał dostarczony). */
function przeb_materialy(PDO $pdo, int $oid): array {
  $st = $pdo->prepare("SELECT m.*, d.status dostawa_status, d.termin_dostawy dostawa_termin, d.dostawca dostawa_dostawca, d.co dostawa_co
    FROM przeb_materialy m LEFT JOIN harm_dostawy d ON d.id=m.dostawa_id WHERE m.order_id=? AND m.stan<>'anulowane' ORDER BY FIELD(m.rodzaj,'plyta','obrzeze','front_lak','front','blat','okucia','uchwyty','agd','oswietlenie','szklo','inne'), m.id");
  $st->execute([$oid]);
  $kol = ['do_zamowienia' => 0, 'zamowione' => 1, 'potwierdzone' => 2, 'dostarczone' => 3, 'z_magazynu' => 3];
  $o = [];
  foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $m) {
    $ef = $m['stan'];
    $zDost = ['zamowione' => 'zamowione', 'potwierdzone' => 'potwierdzone', 'dostarczone' => 'dostarczone'][$m['dostawa_status'] ?? ''] ?? null;
    if ($zDost && ($kol[$zDost] ?? 0) > ($kol[$ef] ?? 0)) $ef = $zDost;
    $m['stan_ef'] = $ef; $m['termin_ef'] = $m['termin'] ?: $m['dostawa_termin'];
    $o[] = $m;
  }
  return $o;
}
function przeb_material_zapisz(PDO $pdo, array $u, array $d): int {
  $id = (int)($d['id'] ?? 0);
  $pola = [];
  foreach (['nazwa' => 300, 'ilosc' => 60, 'dostawca' => 120, 'uwagi' => 500] as $k => $max) if (array_key_exists($k, $d)) $pola[$k] = ($v = trim((string)$d[$k])) === '' ? null : mb_substr($v, 0, $max);
  if (array_key_exists('rodzaj', $d)) $pola['rodzaj'] = isset(PRZEB_RODZAJE[$d['rodzaj']]) ? $d['rodzaj'] : 'inne';
  if (array_key_exists('stan', $d)) { if (!isset(PRZEB_STANY[$d['stan']])) throw new PrzebBlad('Nieznany stan.'); $pola['stan'] = $d['stan']; }
  if (array_key_exists('termin', $d)) $pola['termin'] = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$d['termin']) ? $d['termin'] : null;
  if (array_key_exists('dostawa_id', $d)) $pola['dostawa_id'] = (int)$d['dostawa_id'] ?: null;
  if (array_key_exists('szkic', $d)) $pola['szkic'] = $d['szkic'] ? 1 : 0;
  if ($id) {
    $st = $pdo->prepare('SELECT order_id FROM przeb_materialy WHERE id=?'); $st->execute([$id]); $oid = (int)$st->fetchColumn();
    if (!$oid) throw new PrzebBlad('Nie ma takiej pozycji.');
    if (!$pola) return $id;
    $pola['kto'] = przeb_kto($u);
    $pdo->prepare('UPDATE przeb_materialy SET ' . implode(',', array_map(fn($k) => "$k=?", array_keys($pola))) . ',zmieniono=NOW() WHERE id=?')->execute(array_merge(array_values($pola), [$id]));
    return $id;
  }
  $oid = (int)($d['order_id'] ?? 0); przeb_zamowienie($pdo, $oid);
  if (empty($pola['nazwa'])) throw new PrzebBlad('Podaj nazwę pozycji.');
  $pola += ['rodzaj' => 'inne', 'stan' => 'do_zamowienia']; $pola['order_id'] = $oid; $pola['zrodlo'] = mb_substr((string)($d['zrodlo'] ?? 'recznie'), 0, 20); $pola['kto'] = przeb_kto($u);
  $pdo->prepare('INSERT INTO przeb_materialy(' . implode(',', array_keys($pola)) . ',utworzono) VALUES(' . implode(',', array_fill(0, count($pola), '?')) . ',NOW())')->execute(array_values($pola));
  return (int)$pdo->lastInsertId();
}

// ───────────────────────── 10 kroków ─────────────────────────
/** Stan kroków zlecenia: [kod => [stan ok|w_toku|due|late|todo|nd, termin, opis, kto]] + następny krok. */
function przeb_kroki(PDO $pdo, array $z, ?array $cache = null): array {
  $oid = (int)$z['id']; $N = przeb_normy($pdo); $dzis = przeb_dzis(); $M = $z['montaz'] ?: null;
  $cl = $cache['cl'] ?? przeb_checklista($pdo, $oid);
  $pz = $cache['pz'] ?? przeb_zlecenie_rek($pdo, $oid);
  $mat = $cache['mat'] ?? przeb_materialy($pdo, $oid);
  $kol = $cache['kol'] ?? przeb_kolejka_zlecenia($pdo, $oid);
  $c = fn($k) => (int)($cl[$k]['is_done'] ?? 0) === 1;
  $ilePliki = $cache['umowa_plik'] ?? null;
  if ($ilePliki === null) { $st = $pdo->prepare("SELECT COUNT(*) FROM order_files WHERE order_id=? AND LOWER(filename) LIKE '%umow%'"); $st->execute([$oid]); $ilePliki = (int)$st->fetchColumn(); }
  $matA = array_filter($mat, fn($m) => !$m['szkic']);
  $wszystkie = fn(array $stany) => $matA && !array_filter($matA, fn($m) => !in_array($m['stan_ef'], $stany, true));
  $lakier = $pz['lakier'] !== null ? (int)$pz['lakier'] === 1 : (bool)array_filter($matA, fn($m) => $m['rodzaj'] === 'front_lak');
  $kolSt = function (string $s) use ($kol) { $r = array_values(array_filter($kol, fn($k) => $k['stanowisko'] === $s)); return $r[0] ?? null; };
  $ok = []; $toku = [];
  $ok['umowa'] = $c('umowa') || $ilePliki > 0;
  $ok['pomiar'] = $c('pomiar') || (int)$z['pomiar_zrobiony'] === 1;
  $ok['rozpiska'] = $c('rozpiska') || !empty($pz['rozpiska_gotowa']);
  $dst = $cache['dost'] ?? null;
  if ($dst === null) { $st = $pdo->prepare("SELECT COUNT(*) n, SUM(status='dostarczone') d FROM harm_dostawy WHERE order_id=? AND status<>'anulowane'"); $st->execute([$oid]); $dst = $st->fetch(PDO::FETCH_ASSOC); }
  $dn = (int)$dst['n']; $dd = (int)$dst['d'];
  $ok['zamowienie'] = $matA ? $wszystkie(['zamowione', 'potwierdzone', 'dostarczone', 'z_magazynu']) : ($c('plyty_zamowione') && $c('okucia'));
  $toku['zamowienie'] = !$ok['zamowienie'] && ($matA ? (bool)array_filter($matA, fn($m) => $m['stan_ef'] !== 'do_zamowienia') : ($dn > 0 || $c('plyty_zamowione') || $c('okucia') || $c('fronty')));
  $ok['dostawa'] = $matA ? $wszystkie(['dostarczone', 'z_magazynu']) : false;
  $toku['dostawa'] = !$ok['dostawa'] && ($matA ? (bool)array_filter($matA, fn($m) => in_array($m['stan_ef'], ['dostarczone', 'z_magazynu'], true)) : $dd > 0);
  $ok['ciecie'] = $c('plyty_ciete');
  $ko = $kolSt('cnc'); $toku['ciecie'] = $ko && $ko['stan'] === 'w_toku';
  $ok['oklejanie'] = $c('plyty_oklejone');
  $ko = $kolSt('oklejarka'); $toku['oklejanie'] = $ko && $ko['stan'] === 'w_toku';
  $kl = $kolSt('lakiernia');
  $ok['lakiernia'] = $lakier ? ($kl && $kl['stan'] === 'skonczone') : null;
  $toku['lakiernia'] = $lakier && $kl && in_array($kl['stan'], ['w_toku', 'czeka'], true) && $kl['etap'];
  $ok['skrecanie'] = $c('zamontowane_warsztat') || $c('gotowe_transport') || $c('gotowe_montaz');
  $ok['montaz'] = (int)$z['zakonczone'] === 1;
  $toku['montaz'] = $c('w_trakcie_montazu') || ($M && $M <= $dzis);
  // montaż trwa / już był ⇒ wszystko przed nim musiało się wydarzyć (starsze zlecenia bez odhaczonych etapów)
  $montazRuszyl = $c('w_trakcie_montazu') || ($M && $M < $dzis) || (int)$z['zakonczone'] === 1;
  if (!$montazRuszyl) { $gs = $pdo->prepare("SELECT COUNT(*) FROM work_schedule_entries WHERE order_id=? AND work_mode='install' AND work_date<=CURDATE()"); $gs->execute([$oid]); $montazRuszyl = (int)$gs->fetchColumn() > 0; }
  // status zlecenia z panelu też mówi, gdzie jesteśmy (zlecenia sprzed modułu nie mają odhaczonych etapów)
  $sn = mb_strtolower((string)($z['status'] ?? ''));
  if (str_starts_with($sn, 'montaż w trakcie')) $montazRuszyl = true;
  $przed = function (array $ks) use (&$ok) { foreach ($ks as $k) $ok[$k] = true; };
  if (str_starts_with($sn, 'gotowe')) { $przed(['umowa', 'pomiar', 'rozpiska', 'zamowienie', 'dostawa', 'ciecie', 'oklejanie', 'skrecanie']); if ($lakier) $ok['lakiernia'] = true; }
  elseif (str_starts_with($sn, 'skręcane')) { $przed(['umowa', 'pomiar', 'rozpiska', 'zamowienie', 'dostawa', 'ciecie', 'oklejanie']); $toku['skrecanie'] = true; }
  elseif (str_starts_with($sn, 'rozpisane i zam')) $przed(['umowa', 'pomiar', 'rozpiska', 'zamowienie']);
  elseif (str_starts_with($sn, 'częściowo rozp')) { $przed(['umowa', 'pomiar']); $toku['rozpiska'] = true; }
  elseif (str_starts_with($sn, 'do rozpisania')) $przed(['umowa', 'pomiar']);
  // skręcanie w grafiku warsztatu (dziś albo wcześniej) ⇒ skręcanie w toku, a cięcie i oklejanie musiały być zrobione
  if (!$montazRuszyl && !$ok['skrecanie']) {
    $gs = $pdo->prepare("SELECT COUNT(*) FROM work_schedule_entries WHERE order_id=? AND work_mode='workshop' AND work_date<=CURDATE()"); $gs->execute([$oid]);
    if ((int)$gs->fetchColumn() > 0) { $przed(['umowa', 'pomiar', 'rozpiska', 'zamowienie', 'dostawa', 'ciecie', 'oklejanie']); $toku['skrecanie'] = true; }
  }
  if ($montazRuszyl) { foreach (['umowa', 'pomiar', 'rozpiska', 'zamowienie', 'dostawa', 'ciecie', 'oklejanie', 'skrecanie'] as $k) $ok[$k] = true; if ($lakier) $ok['lakiernia'] = true; $toku['montaz'] = !$ok['montaz']; }
  // kroki wcześniejsze zaliczone, gdy późniejszy zrobiony (np. pocięte ⇒ materiał był)
  $kol10 = array_keys(PRZEB_KROKI);
  $termin = ['umowa' => null, 'pomiar' => $z['pomiar_termin'] ?: ($M ? przeb_minus($M, $N['pomiar']) : null), 'rozpiska' => $M ? przeb_minus($M, $N['rozpiska']) : null,
    'zamowienie' => $M ? przeb_minus($M, $N['zamowienie']) : null, 'dostawa' => $M ? przeb_minus($M, $N['dostawa']) : null, 'ciecie' => $pz['ciecie_plan'] ?: ($M ? przeb_minus($M, $N['ciecie']) : null),
    'oklejanie' => $M ? przeb_minus($M, $N['oklejanie']) : null, 'lakiernia' => $M ? przeb_minus($M, $N['lakiernia']) : null, 'skrecanie' => $M ? przeb_minus($M, $N['skrecanie']) : null, 'montaz' => $M];
  $o = []; $nast = null;
  foreach ($kol10 as $i => $k) {
    if ($ok[$k] === null) { $o[$k] = ['stan' => 'nd', 'termin' => null]; continue; }
    if (!$ok[$k]) foreach (array_slice($kol10, $i + 1) as $p) if (in_array($p, ['ciecie', 'oklejanie', 'skrecanie', 'montaz'], true) && $ok[$p] && in_array($k, ['zamowienie', 'dostawa', 'rozpiska', 'pomiar', 'umowa', 'ciecie'], true)) { $ok[$k] = true; break; }
    $t = $termin[$k];
    if ($ok[$k]) $s = 'ok';
    elseif (!empty($toku[$k]) && ($k === 'montaz' || !$t || $t >= $dzis)) $s = 'w_toku';
    elseif ($t && $t < $dzis && $k !== 'montaz') $s = 'late';
    elseif (!empty($toku[$k])) $s = 'w_toku';
    elseif ($t && przeb_dni($dzis, $t) <= 7) $s = 'due';
    else $s = 'todo';
    $o[$k] = ['stan' => $s, 'termin' => $t];
    if (!$ok[$k] && $nast === null && $k !== 'umowa') $nast = $k;
  }
  if ($ok['montaz']) $nast = null;
  return ['kroki' => $o, 'nastepny' => $nast, 'lakier' => $lakier];
}
function przeb_najgorszy(array $kroki): string {
  $r = ['late' => 3, 'due' => 2, 'w_toku' => 1, 'todo' => 0, 'ok' => 0, 'nd' => 0]; $max = 'ok';
  foreach ($kroki as $k) if ($r[$k['stan']] > $r[$max]) $max = $k['stan'];
  return $max;
}
function przeb_opis_kroku(string $k, array $z, array $info): string {
  $t = $info['kroki'][$k]['termin'] ?? null; $s = $info['kroki'][$k]['stan'] ?? '';
  $kto = PRZEB_KROKI[$k][1];
  if ($k === 'rozpiska' && $z['scheduler_id']) $kto = $z['rozpisuje'] ?? $kto;
  $o = PRZEB_KROKI[$k][0] . ' – ' . $kto;
  if ($t) $o .= ($s === 'late' ? ', było do ' : ', do ') . przeb_krotko($t);
  return $o;
}

// ───────────────────────── tablica nadchodzących ─────────────────────────
function przeb_tablica(PDO $pdo, array $me, int $dni = 60): array {
  $w = "COALESCE(o.is_deleted,0)=0 AND COALESCE(o.is_finished,0)=0 AND COALESCE(o.install_date_new,o.install_date) BETWEEN CURDATE() - INTERVAL 14 DAY AND CURDATE() + INTERVAL " . (int)$dni . " DAY";
  $p = [];
  if (acc_is_external_technologist($pdo, $me)) { $w .= ' AND o.scheduler_id=?'; $p[] = acc_uid($me); }
  $st = $pdo->prepare("SELECT o.id, TRIM(CONCAT(COALESCE(o.client_first_name,''),' ',COALESCE(o.client_last_name,''))) klient, o.install_city miasto, o.item_description przedmiot,
    COALESCE(o.install_date_new,o.install_date) montaz, o.measure_due_date pomiar_termin, COALESCE(o.measure_done,0) pomiar_zrobiony, o.contract_signer_id, o.scheduler_id, u.full_name rozpisuje,
    0 zakonczone, s.name status FROM orders o LEFT JOIN order_statuses s ON s.id=o.status_id LEFT JOIN users u ON u.id=o.scheduler_id WHERE $w ORDER BY montaz, o.id");
  $st->execute($p);
  $o = [];
  foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $z) {
    $info = przeb_kroki($pdo, $z);
    $n = $info['nastepny'];
    $o[] = ['id' => (int)$z['id'], 'klient' => $z['klient'], 'miasto' => $z['miasto'], 'przedmiot' => harm_skrot($z['przedmiot'], 60), 'montaz' => $z['montaz'], 'status' => $z['status'],
      'rozpisuje' => $z['rozpisuje'], 'kroki' => $info['kroki'], 'nastepny' => $n ? przeb_opis_kroku($n, $z, $info) : 'wszystko zrobione', 'nastepny_kod' => $n,
      'stan' => przeb_najgorszy($info['kroki'])];
  }
  return $o;
}

// ───────────────────────── kolejki stanowisk ─────────────────────────
function przeb_kolejka_zlecenia(PDO $pdo, int $oid): array {
  $st = $pdo->prepare("SELECT * FROM przeb_kolejka WHERE order_id=? ORDER BY FIELD(stan,'w_toku','problem','czeka','skonczone'), id DESC"); $st->execute([$oid]);
  return $st->fetchAll(PDO::FETCH_ASSOC);
}
function przeb_kolejka(PDO $pdo, string $stan, bool $zakonczone = false): array {
  if (!isset(PRZEB_STANOWISKA[$stan])) throw new PrzebBlad('Nieznane stanowisko.');
  $N = przeb_normy($pdo); $nk = $stan === 'cnc' ? $N['ciecie'] : ($stan === 'lakiernia' ? $N['lakiernia'] : $N['oklejanie']);
  $st = $pdo->prepare("SELECT k.*, TRIM(CONCAT(COALESCE(o.client_first_name,''),' ',COALESCE(o.client_last_name,''))) klient, o.install_city miasto, o.item_description przedmiot,
    COALESCE(o.install_date_new,o.install_date) montaz, pz.polysk, pz.ciecie_plan FROM przeb_kolejka k JOIN orders o ON o.id=k.order_id LEFT JOIN przeb_zlecenia pz ON pz.order_id=k.order_id
    WHERE k.stanowisko=? AND " . ($zakonczone ? "k.koniec_at >= NOW() - INTERVAL 3 DAY AND k.stan='skonczone'" : "k.stan<>'skonczone'") . "
    ORDER BY FIELD(k.stan,'w_toku','problem','czeka'), k.plan_dzien IS NULL, k.plan_dzien, k.poz, montaz");
  $st->execute([$stan]);
  $o = $st->fetchAll(PDO::FETCH_ASSOC);
  foreach ($o as &$k) {
    $k['termin'] = $k['montaz'] ? przeb_minus($k['montaz'], $nk) : null;
    $k['spozniony'] = $k['termin'] && $k['termin'] < przeb_dzis();
    $k['przedmiot'] = harm_skrot($k['przedmiot'], 70);
    $k['etap_nazwa'] = $k['etap'] ? (PRZEB_ETAPY_LAKIER[$k['etap']] ?? $k['etap']) : null;
    $k['schnie'] = $k['schnie_do'] && strtotime($k['schnie_do']) > time();
    $ch = przeb_checklista($pdo, (int)$k['order_id']);
    $k['pociete'] = (int)($ch['plyty_ciete']['is_done'] ?? 0) === 1;
    $oi = przeb_obrzeze_info($pdo, (int)$k['order_id']);
    $k['obrzeze_rozpiska'] = $oi['mb'];
    $k['obrzeze'] = $k['obrzeze_mb'] !== null ? (float)$k['obrzeze_mb'] : $oi['mb'];
    $k['obrzeze_zrodlo'] = $k['obrzeze_mb'] !== null ? 'wpisane' : ($oi['zrodlo'] ?? 'brak danych');
  }
  return $o;
}
/** Dodaje do kolejek zlecenia, które powinny w nich być (montaż za ≤ 6 tygodni, krok niezrobiony). Zwraca liczbę dodanych. */
function przeb_kolejki_uzupelnij(PDO $pdo): int {
  $n = 0;
  $zl = $pdo->query("SELECT o.id, TRIM(CONCAT(COALESCE(o.client_first_name,''),' ',COALESCE(o.client_last_name,''))) klient, COALESCE(o.install_date_new,o.install_date) montaz,
      o.measure_due_date pomiar_termin, COALESCE(o.measure_done,0) pomiar_zrobiony, o.scheduler_id, o.contract_signer_id, 0 zakonczone, s.name status
    FROM orders o LEFT JOIN order_statuses s ON s.id=o.status_id WHERE COALESCE(o.is_deleted,0)=0 AND COALESCE(o.is_finished,0)=0
    AND COALESCE(o.install_date_new,o.install_date) BETWEEN CURDATE() + INTERVAL 2 DAY AND CURDATE() + INTERVAL 42 DAY")->fetchAll(PDO::FETCH_ASSOC);
  $jest = $pdo->prepare('SELECT COUNT(*) FROM przeb_kolejka WHERE stanowisko=? AND order_id=?');
  $dod = $pdo->prepare("INSERT INTO przeb_kolejka(stanowisko,order_id,poz,stan,etap,utworzono,kto) VALUES(?,?,?,'czeka',?,NOW(),'AI – kolejka')");
  foreach ($zl as $z) {
    $oid = (int)$z['id']; $info = przeb_kroki($pdo, $z); $K = $info['kroki'];
    $poz = (int)date('ymd', strtotime($z['montaz']));   // domyślnie wg daty montażu; Daniel przesuwa
    $chce = [];
    if ($K['ciecie']['stan'] !== 'ok') $chce['cnc'] = null;
    if ($K['oklejanie']['stan'] !== 'ok') $chce['oklejarka'] = null;
    if ($info['lakier'] && $K['lakiernia']['stan'] !== 'ok') $chce['lakiernia'] = 'szlif';
    foreach ($chce as $s => $etap) { $jest->execute([$s, $oid]); if (!(int)$jest->fetchColumn()) { $dod->execute([$s, $oid, $poz, $etap]); $n++; } }
  }
  return $n;
}
function przeb_kolejka_rek(PDO $pdo, int $id): array {
  $st = $pdo->prepare('SELECT * FROM przeb_kolejka WHERE id=?'); $st->execute([$id]); $k = $st->fetch(PDO::FETCH_ASSOC);
  if (!$k) throw new PrzebBlad('Nie ma takiej pozycji kolejki.'); return $k;
}
/** Akcja na stanowisku: zaczynam | skonczone | problem | etap_dalej | cofnij. $kto – nazwa (stanowisko + osoby). */
function przeb_stanowisko_akcja(PDO $pdo, int $id, string $akcja, string $kto, string $tekst = '', ?string $osoby = null): array {
  $k = przeb_kolejka_rek($pdo, $id); $oid = (int)$k['order_id']; $N = przeb_normy($pdo);
  $klient = harm_klient($pdo, $oid); $nazwa = PRZEB_STANOWISKA[$k['stanowisko']] ?? $k['stanowisko'];
  $up = fn(array $p) => $pdo->prepare('UPDATE przeb_kolejka SET ' . implode(',', array_map(fn($x) => "$x=?", array_keys($p))) . ' WHERE id=?')->execute(array_merge(array_values($p), [$id]));
  $opis = '';
  switch ($akcja) {
    case 'zaczynam':
      $up(['stan' => 'w_toku', 'start_at' => $k['start_at'] ?: date('Y-m-d H:i:s'), 'osoby' => $osoby, 'problem' => null]);
      $opis = "$nazwa: zaczęto – $klient"; break;
    case 'skonczone':
      if ($k['stanowisko'] === 'lakiernia') return przeb_stanowisko_akcja($pdo, $id, 'etap_dalej', $kto, $tekst, $osoby);
      $up(['stan' => 'skonczone', 'koniec_at' => date('Y-m-d H:i:s'), 'start_at' => $k['start_at'] ?: date('Y-m-d H:i:s'), 'osoby' => $osoby ?: $k['osoby'], 'uwagi' => $tekst !== '' ? mb_substr($tekst, 0, 500) : $k['uwagi']]);
      przeb_checklista_ustaw($pdo, $oid, $k['stanowisko'] === 'cnc' ? 'plyty_ciete' : 'plyty_oklejone', true, $kto);
      $opis = "$nazwa: skończone – $klient" . ($tekst !== '' ? " ($tekst)" : ''); break;
    case 'problem':
      if (trim($tekst) === '') throw new PrzebBlad('Napisz krótko, jaki jest problem.');
      $up(['stan' => 'problem', 'problem' => mb_substr($tekst, 0, 500)]);
      harm_pytanie_dodaj($pdo, "$nazwa – problem przy zleceniu $klient: $tekst", $oid, ['Rozwiązane', 'Do dorobienia'], 'daniel', 'stanowisko');
      przeb_alert($pdo, 'problem-' . $id . '-' . md5($tekst), [2], "Problem na stanowisku $nazwa – $klient", "<p><b>$nazwa</b> zgłasza problem przy zleceniu <b>" . htmlspecialchars($klient) . "</b>:</p><p>" . htmlspecialchars($tekst) . "</p><p>Zgłosił: " . htmlspecialchars($kto) . "</p>" . przeb_link_karty($oid));
      $opis = "$nazwa: PROBLEM – $klient: $tekst"; break;
    case 'etap_dalej':
      $et = array_keys(PRZEB_ETAPY_LAKIER);
      $pz = przeb_zlecenie_rek($pdo, $oid);
      if (!(int)$pz['polysk']) $et = array_values(array_diff($et, ['polerowanie']));
      if ($k['schnie_do'] && strtotime($k['schnie_do']) > time() + 60 && $tekst !== 'wymus') throw new PrzebBlad('Jeszcze schnie – do ' . date('d.m H:i', strtotime($k['schnie_do'])) . '.');
      $i = array_search($k['etap'] ?: 'szlif', $et, true); $i = $i === false ? 0 : $i;
      if ($k['stan'] === 'czeka' && !$k['start_at']) { $up(['stan' => 'w_toku', 'start_at' => date('Y-m-d H:i:s'), 'etap' => $et[$i], 'osoby' => $osoby]); $opis = "Lakiernia: zaczęto ({$et[$i]}) – $klient"; break; }
      if ($i + 1 >= count($et)) {
        $up(['stan' => 'skonczone', 'koniec_at' => date('Y-m-d H:i:s'), 'etap' => 'gotowe', 'schnie_do' => null]);
        $opis = "Lakiernia: fronty gotowe – $klient"; break;
      }
      $nast = $et[$i + 1];
      $schnie = $nast === 'schniecie_podkladu' ? $N['schniecie_podkladu_h'] : ($nast === 'schniecie_lakieru' ? $N['schniecie_lakieru_h'] : 0);
      $up(['etap' => $nast, 'stan' => 'w_toku', 'schnie_do' => $schnie ? date('Y-m-d H:i:s', time() + $schnie * 3600) : null, 'osoby' => $osoby ?: $k['osoby']]);
      $opis = 'Lakiernia: ' . (PRZEB_ETAPY_LAKIER[$k['etap']] ?? 'start') . ' → ' . PRZEB_ETAPY_LAKIER[$nast] . " – $klient"; break;
    case 'cofnij':
      $up(['stan' => 'czeka', 'koniec_at' => null, 'problem' => null]);
      if ($k['stanowisko'] !== 'lakiernia' && $k['stan'] === 'skonczone') przeb_checklista_ustaw($pdo, $oid, $k['stanowisko'] === 'cnc' ? 'plyty_ciete' : 'plyty_oklejone', false, $kto);
      $opis = "$nazwa: cofnięto stan – $klient"; break;
    default: throw new PrzebBlad('Nieznana akcja.');
  }
  harm_zmiana_zapisz($pdo, null, 'panel', 'produkcja', $opis . ' · ' . $kto, [], null, null, [$oid]);
  return przeb_kolejka_rek($pdo, $id);
}

/** Lakiernia: ustawia wprost etap (np. z WhatsApp „fronty po podkładzie”); „gotowe” kończy pozycję. */
function przeb_lakier_etap(PDO $pdo, int $id, string $etap, string $kto): void {
  $k = przeb_kolejka_rek($pdo, $id); $N = przeb_normy($pdo); $oid = (int)$k['order_id'];
  if ($etap === 'gotowe') $pdo->prepare("UPDATE przeb_kolejka SET stan='skonczone', etap='gotowe', schnie_do=NULL, koniec_at=NOW(), start_at=COALESCE(start_at,NOW()) WHERE id=?")->execute([$id]);
  else {
    if (!isset(PRZEB_ETAPY_LAKIER[$etap])) throw new PrzebBlad('Nieznany etap lakierni.');
    $h = $etap === 'schniecie_podkladu' ? $N['schniecie_podkladu_h'] : ($etap === 'schniecie_lakieru' ? $N['schniecie_lakieru_h'] : 0);
    $pdo->prepare("UPDATE przeb_kolejka SET stan='w_toku', etap=?, schnie_do=?, start_at=COALESCE(start_at,NOW()) WHERE id=?")->execute([$etap, $h ? date('Y-m-d H:i:s', time() + $h * 3600) : null, $id]);
  }
  harm_zmiana_zapisz($pdo, null, 'whatsapp', 'produkcja', 'Lakiernia: ' . ($etap === 'gotowe' ? 'fronty gotowe' : PRZEB_ETAPY_LAKIER[$etap]) . ' – ' . harm_klient($pdo, $oid) . ' · ' . $kto, [], null, null, [$oid]);
}

// ───────────────────────── stanowiska (ekran przy maszynie) ─────────────────────────
function przeb_stanowisko_nowe(PDO $pdo, string $rodzaj, string $nazwa): array {
  if (!isset(PRZEB_STANOWISKA[$rodzaj])) throw new PrzebBlad('Nieznane stanowisko.');
  $token = bin2hex(random_bytes(24));
  $pdo->prepare('INSERT INTO przeb_stanowiska(nazwa,rodzaj,token_hash,utworzono) VALUES(?,?,?,NOW())')->execute([mb_substr(trim($nazwa) ?: PRZEB_STANOWISKA[$rodzaj], 0, 60), $rodzaj, hash('sha256', $token)]);
  return ['id' => (int)$pdo->lastInsertId(), 'token' => $token];
}
function przeb_stanowisko_z_tokenu(PDO $pdo, string $token): ?array {
  if (!preg_match('/^[a-f0-9]{48}$/', $token)) return null;
  $st = $pdo->prepare('SELECT * FROM przeb_stanowiska WHERE token_hash=? AND aktywny=1'); $st->execute([hash('sha256', $token)]);
  $s = $st->fetch(PDO::FETCH_ASSOC) ?: null;
  if ($s) $pdo->prepare('UPDATE przeb_stanowiska SET ostatnio=NOW() WHERE id=?')->execute([$s['id']]);
  return $s;
}

// ───────────────────────── pytania z umów ─────────────────────────
function przeb_pytania(PDO $pdo, ?int $oid = null, bool $tylkoOtwarte = false): array {
  $w = []; $p = [];
  if ($oid) { $w[] = 'p.order_id=?'; $p[] = $oid; }
  if ($tylkoOtwarte) $w[] = "p.stan='otwarte'";
  $st = $pdo->prepare("SELECT p.*, u.full_name do_kogo, TRIM(CONCAT(COALESCE(o.client_first_name,''),' ',COALESCE(o.client_last_name,''))) klient FROM przeb_pytania p
    LEFT JOIN users u ON u.id=p.do_user_id LEFT JOIN orders o ON o.id=p.order_id" . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . " ORDER BY FIELD(p.stan,'otwarte','odpowiedziane','zbedne'), p.id DESC LIMIT 300");
  $st->execute($p); return $st->fetchAll(PDO::FETCH_ASSOC);
}
function przeb_pytanie_odpowiedz(PDO $pdo, array $u, int $id, string $odp, bool $zbedne = false): void {
  $st = $pdo->prepare('SELECT * FROM przeb_pytania WHERE id=?'); $st->execute([$id]); $p = $st->fetch(PDO::FETCH_ASSOC);
  if (!$p) throw new PrzebBlad('Nie ma takiego pytania.');
  $odp = trim($odp); if (!$zbedne && $odp === '') throw new PrzebBlad('Wpisz odpowiedź.');
  $pdo->prepare('UPDATE przeb_pytania SET stan=?, odpowiedz=?, odp_kto=?, odp_kiedy=NOW() WHERE id=?')->execute([$zbedne ? 'zbedne' : 'odpowiedziane', $zbedne ? null : mb_substr($odp, 0, 3000), $u['full_name'], $id]);
  if (!$zbedne) harm_ustalenie_dodaj($pdo, $u, ($p['rodzaj'] === 'klient' ? 'Od klienta: ' : '') . $p['tresc'] . ' → ' . $odp, (int)$p['order_id'], 'panel');
}
/** Użytkownik panelu dla osoby podpisującej umowę (contract_signers → users po imieniu i nazwisku). */
function przeb_podpisujacy_user(PDO $pdo, ?int $signerId): ?int {
  if (!$signerId) return null;
  $st = $pdo->prepare('SELECT u.id FROM contract_signers c JOIN users u ON LOWER(TRIM(u.full_name)) COLLATE utf8mb4_unicode_ci = CONVERT(LOWER(TRIM(c.full_name)) USING utf8mb4) COLLATE utf8mb4_unicode_ci AND COALESCE(u.is_active,1)=1 WHERE c.id=? LIMIT 1');
  $st->execute([$signerId]); return ((int)$st->fetchColumn()) ?: null;
}
function przeb_link_karty(int $oid): string {
  $u = 'https://panel.smartmeble.pl/frontend/order_details.html?id=' . $oid . '#przebieg';
  return '<p><a href="' . $u . '">Otwórz kartę zamówienia</a></p>';
}
/** Mail-alert z zabezpieczeniem przed powtórką (ten sam klucz najwyżej raz). */
function przeb_alert(PDO $pdo, string $klucz, array $userIds, string $temat, string $html): bool {
  $st = $pdo->prepare('INSERT IGNORE INTO przeb_alerty(klucz,kiedy) VALUES(?,NOW())'); $st->execute([mb_substr($klucz, 0, 120)]);
  if (!$st->rowCount()) return false;
  $ok = false;
  foreach ($userIds as $uid) {
    $u = harm_uzytkownik($pdo, (int)$uid); if (!$u || !$u['email'] || !(int)$u['is_active']) continue;
    $ok = (bool)@smtp_send($u['email'], envv('SMTP_FROM', 'powiadomienia@smartmeble.pl'), 'Panel – Przebieg zleceń', $temat, przeb_mail_html($temat, $html)) || $ok;
  }
  return $ok;
}
function przeb_mail_html(string $tytul, string $tresc): string {
  return '<div style="font-family:Arial,sans-serif;font-size:15px;line-height:1.5;color:#15191e;max-width:720px"><h2 style="font-size:19px;margin:0 0 12px">' . htmlspecialchars($tytul) . '</h2>' . $tresc
    . '<p style="color:#777;font-size:12px;margin-top:20px">Panel SMART MEBLE – Przebieg zleceń. <a href="https://panel.smartmeble.pl/frontend/przebieg.html">Tablica zleceń</a></p></div>';
}

// ───────────────────────── AI: umowa i rozpiska ─────────────────────────
const PRZEB_SCHEMAT_MAT = ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['nazwa', 'rodzaj', 'ilosc', 'uwagi'],
  'properties' => ['nazwa' => ['type' => 'string'], 'rodzaj' => ['type' => 'string', 'enum' => ['plyta', 'obrzeze', 'front_lak', 'front', 'blat', 'okucia', 'uchwyty', 'agd', 'oswietlenie', 'szklo', 'inne']],
    'ilosc' => ['type' => 'string'], 'uwagi' => ['type' => 'string']]]];
/** Pliki zlecenia jako bloki dla Claude (PDF → document, JPG/PNG → image, XLSX/CSV/TXT → tekst). */
function przeb_pliki_bloki(PDO $pdo, array $fileIds, int $oid, int $maksBajtow = 24000000): array {
  if (!$fileIds) return [[], []];
  $in = implode(',', array_map('intval', $fileIds));
  $r = $pdo->query("SELECT id, filename, storage_path, mime_type FROM order_files WHERE order_id=" . (int)$oid . " AND id IN ($in) ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
  $bloki = []; $uzyte = []; $suma = 0;
  foreach ($r as $f) {
    $p = api_resolve_storage_path((string)$f['storage_path']); if ($p === '') continue;
    $raw = (string)file_get_contents($p); $suma += strlen($raw); if ($suma > $maksBajtow) break;
    $ext = strtolower(pathinfo($f['filename'], PATHINFO_EXTENSION)); $mime = (string)$f['mime_type'];
    if ($ext === 'pdf' || $mime === 'application/pdf') $bloki[] = ['type' => 'document', 'source' => ['type' => 'base64', 'media_type' => 'application/pdf', 'data' => base64_encode($raw)], 'title' => $f['filename']];
    elseif (in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) $bloki[] = ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $ext === 'png' ? 'image/png' : ($ext === 'webp' ? 'image/webp' : 'image/jpeg'), 'data' => base64_encode($raw)]];
    elseif (in_array($ext, ['xlsx', 'xls', 'xml'], true)) $bloki[] = ['type' => 'text', 'text' => "Plik {$f['filename']} (arkusz):\n" . mb_substr(przeb_xlsx_tekst($p), 0, 120000)];
    elseif (in_array($ext, ['csv', 'txt', 'md'], true)) $bloki[] = ['type' => 'text', 'text' => "Plik {$f['filename']}:\n" . mb_substr($raw, 0, 120000)];
    else continue;
    $uzyte[] = ['id' => (int)$f['id'], 'nazwa' => $f['filename']];
  }
  return [$bloki, $uzyte];
}
/** Arkusz → wiersze [kolumna(0..)] – XLSX oraz „XML Spreadsheet 2003” (tak Corpus zapisuje swoje .xls). Stare binarne .xls → wyjątek z podpowiedzią. */
function przeb_arkusz_wiersze(string $plik): array {
  $poczatek = (string)file_get_contents($plik, false, null, 0, 400);
  $ark = [];
  if (str_starts_with(ltrim($poczatek), '<?xml') && str_contains($poczatek . (string)file_get_contents($plik, false, null, 0, 3000), 'urn:schemas-microsoft-com:office:spreadsheet')) {
    $sx = @simplexml_load_file($plik); if (!$sx) return [];
    $ns = 'urn:schemas-microsoft-com:office:spreadsheet';
    foreach ($sx->children($ns)->Worksheet as $ws) {
      $w = []; $nazwa = (string)$ws->attributes($ns)['Name'];
      foreach ($ws->children($ns)->Table->children($ns)->Row as $row) {
        $kom = []; $k = 0;
        foreach ($row->children($ns)->Cell as $c) { $idx = (int)$c->attributes($ns)['Index']; if ($idx) $k = $idx - 1; $kom[$k] = trim((string)$c->children($ns)->Data); $k++; }
        $w[] = $kom;
      }
      $ark[$nazwa ?: 'arkusz'] = $w;
    }
    return $ark;
  }
  if (str_starts_with($poczatek, "\xD0\xCF\x11\xE0")) throw new PrzebBlad('To stary plik Excel (.xls zapisany w Excelu). Wyślij oryginalny plik z Corpusa albo zapisz go jako .xlsx.');
  $z = new ZipArchive(); if ($z->open($plik) !== true) return [];
  $ss = [];
  if (($x = $z->getFromName('xl/sharedStrings.xml')) !== false) { $sx = @simplexml_load_string($x); if ($sx) foreach ($sx->si as $si) { $t = ''; if (isset($si->t)) $t = (string)$si->t; else foreach ($si->r as $rr) $t .= (string)$rr->t; $ss[] = $t; } }
  for ($i = 1; $i <= 20; $i++) {
    $x = $z->getFromName("xl/worksheets/sheet$i.xml"); if ($x === false) break;
    $sx = @simplexml_load_string($x); if (!$sx) continue;
    $w = [];
    foreach ($sx->sheetData->row as $row) {
      $kom = [];
      foreach ($row->c as $c) {
        $v = (string)$c->v; if ((string)$c['t'] === 's') $v = $ss[(int)$v] ?? ''; elseif ((string)$c['t'] === 'inlineStr') $v = (string)$c->is->t;
        $col = 0; if (preg_match('/^([A-Z]+)/', (string)$c['r'], $m)) foreach (str_split($m[1]) as $ch) $col = $col * 26 + ord($ch) - 64;
        $kom[$col ? $col - 1 : count($kom)] = trim($v);
      }
      $w[] = $kom;
    }
    $ark["arkusz $i"] = $w;
  }
  $z->close(); return $ark;
}
/** Arkusz → tekst dla AI: bez pustych wierszy i „pustych pozycji” szablonów; dla listy formatek dopisuje podsumowanie wg materiału. */
function przeb_xlsx_tekst(string $plik): string {
  $o = '';
  foreach (przeb_arkusz_wiersze($plik) as $nazwa => $w) {
    $o .= "--- $nazwa ---\n"; $nag = null; $sum = [];
    foreach ($w as $kom) {
      if (!$kom) continue; ksort($kom); $pelne = array_filter($kom, fn($v) => $v !== '' && !preg_match('/^(\d+\.?|0|SMART|_?k?\.fmc)$/i', $v));
      if (!$pelne) continue;
      $o .= implode("\t", array_map(fn($v) => preg_match('/^-?\d+\.\d{4,}(E-?\d+)?$/', $v) ? (string)round((float)$v, 3) : $v, $kom)) . "\n";
      // lista formatek (szablon zamówienia / Corpus): Materiał, Długość, Szerokość, Ilość, OKLEJANIE
      $low = array_map(fn($v) => mb_strtolower($v), $kom);
      if (!$nag && in_array('materiał', $low, true) && ($dl = array_search(true, array_map(fn($v) => str_starts_with($v, 'długość'), $low), true)) !== false) {
        $nag = ['mat' => array_search('materiał', $low, true), 'dl' => $dl, 'sz' => array_search('szerokość', $low, true), 'il' => array_search(true, array_map(fn($v) => str_starts_with($v, 'ilość'), $low), true), 'obrz' => array_search('obrzeze', $low, true)];
        $nag['okd'] = $dl + 1; $nag['oks'] = $nag['sz'] !== false ? $nag['sz'] + 1 : null; continue;
      }
      if ($nag && $nag['sz'] !== false && $nag['il'] !== false) {
        $mat = $kom[$nag['mat']] ?? ''; $dl = (float)($kom[$nag['dl']] ?? 0); $sz = (float)($kom[$nag['sz']] ?? 0); $il = (float)($kom[$nag['il']] ?? 0);
        if ($mat === '' || !$dl || !$sz || !$il) continue;
        $sum[$mat]['szt'] = ($sum[$mat]['szt'] ?? 0) + $il; $sum[$mat]['m2'] = ($sum[$mat]['m2'] ?? 0) + $dl * $sz * $il / 1e6;
        $mb = ((float)($kom[$nag['okd']] ?? 0) * $dl + (float)($kom[$nag['oks']] ?? 0) * $sz) * $il / 1000;
        if ($mb) { $ob = ($nag['obrz'] !== false ? ($kom[$nag['obrz']] ?? '') : '') ?: $mat; $sum[$mat]['obrz'][$ob] = ($sum[$mat]['obrz'][$ob] ?? 0) + $mb; }
      }
    }
    if ($sum) {
      $o .= "PODSUMOWANIE (policzone przez panel z listy formatek):\n";
      foreach ($sum as $mat => $x) $o .= "- $mat: {$x['szt']} formatek, " . round($x['m2'], 2) . " m² netto (≈ " . ceil($x['m2'] * 1.15 / 5.796) . " ark. 2800×2070 z zapasem 15%)" . (!empty($x['obrz']) ? '; obrzeże: ' . implode(', ', array_map(fn($k, $v) => "$k " . ceil($v * 1.1) . ' mb (z zapasem 10%)', array_keys($x['obrz']), $x['obrz'])) : '') . "\n";
    }
  }
  return $o;
}
function przeb_pliki_umowy(PDO $pdo, int $oid): array {
  $st = $pdo->prepare("SELECT id FROM order_files WHERE order_id=? AND (LOWER(filename) REGEXP 'umow|specyf|rys|projekt|wizual' ) AND LOWER(filename) REGEXP '\\\\.(pdf|jpe?g|png)$' ORDER BY id DESC LIMIT 8");
  $st->execute([$oid]); return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}
/** Analiza umowy, specyfikacji i rysunków: szkic materiałów, pytania do podpisującego, rzeczy do dosłania przez klienta. */
function przeb_analizuj_umowe(PDO $pdo, int $oid, ?array $u, ?array $fileIds = null): array {
  $z = przeb_zamowienie($pdo, $oid);
  [$bloki, $uzyte] = przeb_pliki_bloki($pdo, $fileIds ?: przeb_pliki_umowy($pdo, $oid), $oid);
  if (!$bloki) throw new PrzebBlad('Brak plików umowy/specyfikacji/rysunków (PDF lub zdjęcia) w tym zleceniu.');
  $schemat = ['type' => 'object', 'additionalProperties' => false, 'required' => ['podsumowanie', 'materialy', 'pytania', 'klient_doslac', 'lakierowane', 'polysk'],
    'properties' => ['podsumowanie' => ['type' => 'string'], 'materialy' => PRZEB_SCHEMAT_MAT,
      'pytania' => ['type' => 'array', 'items' => ['type' => 'string']], 'klient_doslac' => ['type' => 'array', 'items' => ['type' => 'string']],
      'lakierowane' => ['type' => 'boolean'], 'polysk' => ['type' => 'boolean']]];
  $sys = "Jesteś technologiem w stolarni SMART MEBLE (meble na wymiar: kuchnie, szafy, zabudowy). Dostajesz umowę, specyfikację i rysunki jednego zlecenia. Przygotuj po polsku:\n"
    . "1) podsumowanie – 2–4 zdania: co robimy, gdzie, najważniejsze materiały;\n"
    . "2) materialy – WSTĘPNA lista rzeczy do zamówienia dla technologa (szkic, nie rozkrój): płyty wg dekoru i grubości (ilość szacunkowa lub „wg rozpiski”), obrzeża, fronty (front_lak = lakierowane MDF robione u nas; front = kupowane), blaty, okucia (zawiasy, szuflady, podnośniki), uchwyty, AGD jeśli dostarczamy, oświetlenie, szkło. Nie wymyślaj pozycji, których nie ma w dokumentach;\n"
    . "3) pytania – konkretne pytania do osoby, która podpisała umowę: sprzeczności między rysunkiem a specyfikacją, brakujące wymiary, modele, kolory, grubości, rzeczy, które handlowiec mógł ustalić ustnie i nie zapisać. Każde pytanie samodzielne, z kontekstem (np. „Zmywarka: rysunek 60 cm, specyfikacja 45 cm – która?”). Bez pytań oczywistych. Maks. 10;\n"
    . "4) klient_doslac – co klient musi dosłać (modele AGD, link do uchwytów itp.);\n"
    . "5) lakierowane – czy są fronty lakierowane; polysk – czy w połysku.";
  $tresc = array_merge($bloki, [['type' => 'text', 'text' => "Zlecenie #$oid – klient: {$z['klient']}, miejscowość: " . ($z['miasto'] ?: '?') . ", opis w panelu: " . ($z['przedmiot'] ?: '-') . ", montaż: " . ($z['montaz'] ?: 'brak daty') . '.']]);
  $req = ['model' => HARM_MODEL, 'max_tokens' => 8000, 'system' => $sys, 'messages' => [['role' => 'user', 'content' => $tresc]],
    'output_config' => ['effort' => 'medium', 'format' => ['type' => 'json_schema', 'schema' => $schemat]]];
  $przed = (float)$pdo->query('SELECT COALESCE(SUM(usd),0) FROM harm_api_koszty')->fetchColumn();
  try { $r = harm_claude($pdo, 'umowa', $req); }
  catch (Throwable $e) {
    $pdo->prepare("INSERT INTO przeb_analizy(order_id,pliki_json,stan,blad,kto,kiedy) VALUES(?,?,'blad',?,?,NOW())")->execute([$oid, json_encode($uzyte, JSON_UNESCAPED_UNICODE), mb_substr($e->getMessage(), 0, 500), przeb_kto($u)]);
    throw $e;
  }
  $w = json_decode(harm_tekst($r), true);
  if (!is_array($w)) throw new PrzebBlad('AI nie zwróciło poprawnej analizy.');
  $usd = (float)$pdo->query('SELECT COALESCE(SUM(usd),0) FROM harm_api_koszty')->fetchColumn() - $przed;
  $pdo->prepare("INSERT INTO przeb_analizy(order_id,pliki_json,wynik_json,stan,usd,kto,kiedy) VALUES(?,?,?,'gotowa',?,?,NOW())")->execute([$oid, json_encode($uzyte, JSON_UNESCAPED_UNICODE), json_encode($w, JSON_UNESCAPED_UNICODE), round($usd, 4), przeb_kto($u)]);
  $aid = (int)$pdo->lastInsertId();
  // szkic materiałów (tylko gdy technolog jeszcze nic nie wpisał), pytania, lakier
  $ileMat = (int)$pdo->query("SELECT COUNT(*) FROM przeb_materialy WHERE order_id=$oid AND szkic=0")->fetchColumn();
  if (!$ileMat) {
    $pdo->prepare("DELETE FROM przeb_materialy WHERE order_id=? AND szkic=1 AND zrodlo='ai_umowa'")->execute([$oid]);
    foreach ((array)$w['materialy'] as $m) przeb_material_zapisz($pdo, $u ?? ['full_name' => 'AI'], ['order_id' => $oid, 'nazwa' => $m['nazwa'], 'rodzaj' => $m['rodzaj'], 'ilosc' => $m['ilosc'], 'uwagi' => $m['uwagi'], 'szkic' => 1, 'zrodlo' => 'ai_umowa']);
  }
  $doKogo = przeb_podpisujacy_user($pdo, $z['contract_signer_id'] ? (int)$z['contract_signer_id'] : null);
  $pyt = $pdo->prepare("INSERT INTO przeb_pytania(order_id,analiza_id,rodzaj,tresc,do_user_id,utworzono) VALUES(?,?,?,?,?,NOW())");
  foreach ((array)$w['pytania'] as $t) if (trim($t) !== '') $pyt->execute([$oid, $aid, 'pytanie', mb_substr($t, 0, 1000), $doKogo]);
  foreach ((array)$w['klient_doslac'] as $t) if (trim($t) !== '') $pyt->execute([$oid, $aid, 'klient', mb_substr($t, 0, 1000), $doKogo]);
  $pz = przeb_zlecenie_rek($pdo, $oid);
  if ($pz['lakier'] === null) przeb_zlecenie_ustaw($pdo, $oid, ['lakier' => $w['lakierowane'] ? 1 : 0, 'polysk' => $w['polysk'] ? 1 : 0]);
  harm_zmiana_zapisz($pdo, $u, 'panel', 'umowa', 'AI przeanalizowało umowę: ' . count((array)$w['pytania']) . ' pytań do podpisującego, ' . count((array)$w['klient_doslac']) . ' rzeczy do dosłania, ' . count((array)$w['materialy']) . ' pozycji szkicu materiałów', [], null, null, [$oid]);
  if ($doKogo && (count((array)$w['pytania']) || count((array)$w['klient_doslac']))) {
    $li = fn($a) => '<ul>' . implode('', array_map(fn($t) => '<li>' . htmlspecialchars($t) . '</li>', (array)$a)) . '</ul>';
    przeb_alert($pdo, 'umowa-' . $aid, [$doKogo], 'Pytania do umowy – ' . $z['klient'],
      '<p>AI przeczytało umowę, specyfikację i rysunki zlecenia <b>' . htmlspecialchars($z['klient']) . '</b>' . ($z['miasto'] ? ' (' . htmlspecialchars($z['miasto']) . ')' : '') . '. Podpisałeś tę umowę – prosimy o odpowiedzi na karcie zamówienia (sekcja „Przebieg zlecenia”).</p>'
      . (count((array)$w['pytania']) ? '<p><b>Pytania:</b></p>' . $li($w['pytania']) : '') . (count((array)$w['klient_doslac']) ? '<p><b>Klient ma dosłać:</b></p>' . $li($w['klient_doslac']) : '') . przeb_link_karty($oid));
  }
  return ['id' => $aid, 'wynik' => $w, 'usd' => round($usd, 4)];
}
/** Rozpiska technologa (plik z Corpusa / tekst) → lista materiałów zlecenia. */
/** Zapis pliku do plików zlecenia (jak upload_file.php: _private_files/orders_public/<id>/), zwraca id order_files. */
function przeb_plik_zapisz(PDO $pdo, int $oid, string $nazwa, string $dane, int $uid): int {
  $st = $pdo->prepare('SELECT id, storage_path FROM order_files WHERE order_id=? AND size_bytes=?'); $st->execute([$oid, strlen($dane)]);   // ten sam plik drugi raz – bez kopii
  foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $f) { $p = api_resolve_storage_path((string)$f['storage_path']); if ($p !== '' && hash_file('sha256', $p) === hash('sha256', $dane)) return (int)$f['id']; }
  $dir = api_private_files_base() . '/' . api_scope_dir('public') . '/' . $oid;
  if (!is_dir($dir) && !@mkdir($dir, 0775, true)) throw new PrzebBlad('Nie mogę zapisać pliku na serwerze.');
  $f = preg_replace('/[^a-zA-Z0-9._-]+/', '_', basename($nazwa)) ?: 'plik.bin';
  $baza = pathinfo($f, PATHINFO_FILENAME); $ext = pathinfo($f, PATHINFO_EXTENSION); $i = 1;
  while (is_file("$dir/$f")) $f = $baza . '_' . (++$i) . ($ext !== '' ? ".$ext" : '');
  if (file_put_contents("$dir/$f", $dane) === false) throw new PrzebBlad('Nie mogę zapisać pliku na serwerze.');
  $mime = ['xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'xls' => 'application/vnd.ms-excel', 'csv' => 'text/csv', 'pdf' => 'application/pdf', 'txt' => 'text/plain'][strtolower($ext)] ?? 'application/octet-stream';
  $pdo->prepare('INSERT INTO order_files (order_id, filename, storage_path, mime_type, size_bytes, uploaded_by) VALUES (?,?,?,?,?,?)')->execute([$oid, $f, "$dir/$f", $mime, strlen($dane), $uid ?: null]);
  return (int)$pdo->lastInsertId();
}
/** Maile technologów (adresy użytkowników PRZEB_TECHNOLODZY + stolarz@) z listą/arkuszami → pliki zlecenia + pozycje materiałów. */
function przeb_mail_technologa(PDO $pdo, int $oid, array $m): ?array {
  $adr = ['stolarz@smartmeble.pl'];
  $ids = array_filter(array_map('intval', explode(',', (string)envv('PRZEB_TECHNOLODZY', '4,6'))));
  if ($ids) foreach ($pdo->query('SELECT id, LOWER(email) e FROM users WHERE id IN (' . implode(',', $ids) . ')')->fetchAll(PDO::FETCH_ASSOC) as $x) if ($x['e']) $adr[] = $x['e'];
  if (!preg_match('/[\w.+-]+@[\w.-]+/', mb_strtolower($m['od']), $e) || !in_array($e[0], $adr, true)) return null;
  $st = $pdo->prepare('SELECT id, full_name FROM users WHERE LOWER(email)=? LIMIT 1'); $st->execute([$e[0]]); $u = $st->fetch(PDO::FETCH_ASSOC) ?: ['id' => 6, 'full_name' => 'Technolog'];
  $pliki = [];
  foreach ((array)($m['pliki'] ?? []) as $p) $pliki[] = przeb_plik_zapisz($pdo, $oid, $p['nazwa'], $p['dane'], (int)$u['id']);
  $tekst = "Mail technologa do działu zamówień ({$m['data']}), temat: {$m['temat']}\n" . mb_substr((string)$m['tekst'], 0, 20000);
  if (!$pliki && mb_strlen(trim((string)$m['tekst'])) < 40) return null;
  return przeb_wczytaj_rozpiske($pdo, $oid, ['id' => (int)$u['id'], 'full_name' => $u['full_name'] . ' (mail)'], $tekst, $pliki, false, 'mail');
}
function przeb_wczytaj_rozpiske(PDO $pdo, int $oid, array $u, string $tekst, array $fileIds, bool $zastap = false, string $zrodlo = 'rozpiska'): array {
  $z = przeb_zamowienie($pdo, $oid);
  [$bloki, $uzyte] = przeb_pliki_bloki($pdo, $fileIds, $oid);
  if ($zastap) $pdo->prepare("DELETE FROM przeb_materialy WHERE order_id=? AND szkic=0 AND zrodlo IN ('rozpiska','mail') AND stan='do_zamowienia' AND dostawa_id IS NULL")->execute([$oid]);
  $jest = $pdo->prepare("SELECT nazwa, ilosc FROM przeb_materialy WHERE order_id=? AND szkic=0 AND stan<>'anulowane'"); $jest->execute([$oid]); $jest = $jest->fetchAll(PDO::FETCH_ASSOC);
  if ($jest) $bloki[] = ['type' => 'text', 'text' => "NA LIŚCIE ZLECENIA JUŻ SĄ (nie dodawaj ich ponownie – zwróć tylko pozycje, których brakuje; gdy wszystko już jest, zwróć pustą listę):\n" . implode("\n", array_map(fn($x) => '- ' . $x['nazwa'] . ($x['ilosc'] ? ' – ' . $x['ilosc'] : ''), $jest))];
  if (trim($tekst) !== '') $bloki[] = ['type' => 'text', 'text' => "Wklejona rozpiska:\n" . mb_substr($tekst, 0, 120000)];
  if (!$bloki) throw new PrzebBlad('Wklej rozpiskę albo wybierz plik.');
  $sys = "Jesteś technologiem w stolarni. Z rozpiski (eksport z programu Corpus, lista formatek, tabela, notatka) zrób listę rzeczy DO ZAMÓWIENIA dla działu zamówień. "
    . "Formatki zsumuj do materiałów: płyty wg dekoru i grubości (podaj liczbę arkuszy, jeśli da się policzyć z powierzchni przy arkuszu 2800×2070 mm z ok. 15% zapasu, inaczej m²), obrzeża wg koloru i szerokości (mb), fronty lakierowane (front_lak, MDF – liczba szt. i grubość), okucia i akcesoria wg modeli, blaty, uchwyty itd. "
    . "Gdy plik ma PODSUMOWANIE policzone przez panel – bierz liczby z niego. Kilka plików może opisywać to samo (raport Corpusa i formularz zamówienia formatek u dostawcy) – nie dubluj, wybierz dokładniejsze źródło. "
    . "Uwaga: Corpus dla frontów automatycznie podaje obrzeże 2 mm, w rzeczywistości stosujemy 1 mm – pisz obrzeże frontów jako 1 mm. Raport okuć z Corpusa nie zawsze jest kompletny – drobnicy (bolczyki, wkręty) nie wypisuj osobno, a gdy wklejona lista okuć (np. z maila technologa) różni się od Corpusa, ważniejsza jest lista technologa. "
    . "Nie dubluj pozycji. W uwagach krótko, skąd liczba. Po polsku.";
  $req = ['model' => HARM_MODEL, 'max_tokens' => 8000, 'system' => $sys, 'messages' => [['role' => 'user', 'content' => array_merge($bloki, [['type' => 'text', 'text' => "Zlecenie #$oid – {$z['klient']}."]])]],
    'output_config' => ['effort' => 'medium', 'format' => ['type' => 'json_schema', 'schema' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['materialy'], 'properties' => ['materialy' => PRZEB_SCHEMAT_MAT]]]]];
  $r = harm_claude($pdo, 'rozpiska', $req);
  $w = json_decode(harm_tekst($r), true);
  if (!is_array($w)) throw new PrzebBlad('AI nie odczytało rozpiski.');
  $pdo->prepare('DELETE FROM przeb_materialy WHERE order_id=? AND szkic=1')->execute([$oid]);
  $n = 0;
  foreach ((array)$w['materialy'] as $m) { przeb_material_zapisz($pdo, $u, ['order_id' => $oid, 'nazwa' => $m['nazwa'], 'rodzaj' => $m['rodzaj'], 'ilosc' => $m['ilosc'], 'uwagi' => $m['uwagi'], 'zrodlo' => $zrodlo]); $n++; }
  harm_zmiana_zapisz($pdo, $u, $zrodlo === 'mail' ? 'poczta' : 'panel', 'materialy', ($zrodlo === 'mail' ? 'Rozpiska z maila technologa' : 'Wczytano rozpiskę') . ": $n pozycji do zamówienia" . ($uzyte ? ' (z pliku ' . implode(', ', array_column($uzyte, 'nazwa')) . ')' : ''), [], null, null, [$oid]);
  return ['dodano' => $n];
}

// ───────────────────────── dopasowanie maili (dostaw) do pozycji ─────────────────────────
function przeb_slowa(string $t): array {
  $t = mb_strtolower(preg_replace('/[^\p{L}\p{N}]+/u', ' ', $t));
  return array_values(array_filter(array_unique(explode(' ', $t)), fn($w) => mb_strlen($w) >= 3 && !in_array($w, ['oraz', 'dla', 'szt', 'mm', 'zam', 'zamówienie', 'the', 'and', 'sp', 'z', 'o'], true)));
}
/** Łączy dostawy z maili (przypisane do zlecenia) z pozycjami listy materiałów – po dostawcy i słowach z opisu. */
function przeb_dopasuj_dostawy(PDO $pdo): int {
  $d = $pdo->query("SELECT d.id, d.order_id, d.dostawca, d.co FROM harm_dostawy d WHERE d.order_id IS NOT NULL AND d.status<>'anulowane'
    AND NOT EXISTS (SELECT 1 FROM przeb_materialy m WHERE m.dostawa_id=d.id) AND EXISTS (SELECT 1 FROM przeb_materialy m WHERE m.order_id=d.order_id AND m.dostawa_id IS NULL AND m.szkic=0)")->fetchAll(PDO::FETCH_ASSOC);
  $n = 0; $up = $pdo->prepare('UPDATE przeb_materialy SET dostawa_id=?, dostawca=COALESCE(dostawca,?), zmieniono=NOW(), kto=? WHERE id=? AND dostawa_id IS NULL');
  foreach ($d as $x) {
    $mat = $pdo->query('SELECT id, nazwa, dostawca FROM przeb_materialy WHERE order_id=' . (int)$x['order_id'] . " AND dostawa_id IS NULL AND szkic=0 AND stan<>'anulowane'")->fetchAll(PDO::FETCH_ASSOC);
    $sd = przeb_slowa((string)$x['co']); $sdost = przeb_slowa((string)$x['dostawca']);
    $best = null; $bs = 0; $drugi = 0;
    foreach ($mat as $m) {
      $s = count(array_intersect($sd, przeb_slowa($m['nazwa']))) * 2 + ($m['dostawca'] && array_intersect($sdost, przeb_slowa($m['dostawca'])) ? 3 : 0);
      if ($s > $bs) { $drugi = $bs; $bs = $s; $best = $m; } elseif ($s > $drugi) $drugi = $s;
    }
    if ($best && $bs >= 3 && $bs > $drugi) { $up->execute([$x['id'], harm_skrot(preg_replace('/\s*<.*$/u', '', (string)$x['dostawca']), 120), 'AI – mail', $best['id']]); $n++; }
  }
  return $n;
}

// ───────────────────────── poranne listy i alerty ─────────────────────────
/** Teksty „Moje na dziś”: [user_id => [tytuł, html]]. */
function przeb_poranek(PDO $pdo): array {
  $adm = ['id' => 1, 'role_id' => 999];
  $tab = przeb_tablica($pdo, $adm, 42);
  $o = [];
  $li = fn(array $a) => $a ? '<ul>' . implode('', array_map(fn($t) => '<li>' . $t . '</li>', $a)) . '</ul>' : '';
  $lnk = fn($z) => '<a href="https://panel.smartmeble.pl/frontend/order_details.html?id=' . $z['id'] . '#przebieg">' . htmlspecialchars($z['klient'] ?: '#' . $z['id']) . '</a>' . ($z['miasto'] ? ', ' . htmlspecialchars($z['miasto']) : '') . ' · montaż ' . przeb_krotko($z['montaz']);
  // Daniel: zagrożone zlecenia
  $zagr = array_filter($tab, fn($z) => $z['stan'] === 'late' || ($z['montaz'] >= przeb_dzis() && przeb_dni(przeb_dzis(), $z['montaz']) <= 10 && $z['stan'] === 'due'));
  $d = array_map(fn($z) => $lnk($z) . ' – <b>' . htmlspecialchars($z['nastepny']) . '</b>', $zagr);
  $prob = $pdo->query("SELECT k.stanowisko, k.problem, k.order_id FROM przeb_kolejka k WHERE k.stan='problem'")->fetchAll(PDO::FETCH_ASSOC);
  $dp = array_map(fn($k) => (PRZEB_STANOWISKA[$k['stanowisko']] ?? '') . ': ' . htmlspecialchars(harm_klient($pdo, (int)$k['order_id'])) . ' – ' . htmlspecialchars((string)$k['problem']), $prob);
  if ($d || $dp) $o[2] = ['Zagrożone zlecenia – ' . count($d), ($d ? '<p><b>Spóźnione lub z terminem w tym tygodniu:</b></p>' . $li($d) : '') . ($dp ? '<p><b>Zgłoszone problemy na stanowiskach:</b></p>' . $li($dp) : '')];
  // Dominika: do zamówienia + bez potwierdzenia
  $dz = $pdo->query("SELECT m.order_id, m.nazwa, m.ilosc, m.dostawca, COALESCE(o.install_date_new,o.install_date) montaz FROM przeb_materialy m JOIN orders o ON o.id=m.order_id
    WHERE m.szkic=0 AND m.stan='do_zamowienia' AND m.dostawa_id IS NULL AND COALESCE(o.is_deleted,0)=0 AND COALESCE(o.is_finished,0)=0 ORDER BY COALESCE(m.dostawca,'~'), montaz")->fetchAll(PDO::FETCH_ASSOC);
  $grp = []; foreach ($dz as $m) $grp[$m['dostawca'] ?: 'bez dostawcy'][] = htmlspecialchars($m['nazwa'] . ($m['ilosc'] ? ' – ' . $m['ilosc'] : '')) . ' <span style="color:#777">(' . htmlspecialchars(harm_klient($pdo, (int)$m['order_id'])) . ', montaż ' . przeb_krotko($m['montaz']) . ')</span>';
  $dh = ''; foreach ($grp as $dost => $l) $dh .= '<p><b>' . htmlspecialchars($dost) . '</b></p>' . $li($l);
  $dost = array_filter($tab, fn($z) => in_array($z['kroki']['dostawa']['stan'], ['late', 'due'], true));
  if ($dh || $dost) $o[3] = ['Do zamówienia i dostawy', ($dh ? '<p>Pozycje do zamówienia, pogrupowane wg dostawcy:</p>' . $dh : '') . ($dost ? '<p><b>Dostawy z terminem M-14 w tym tygodniu lub spóźnione:</b></p>' . $li(array_map($lnk, $dost)) : '')];
  // technolodzy: do rozpisania (scheduler_id)
  foreach ($tab as $z) {
    if (!in_array($z['kroki']['rozpiska']['stan'], ['late', 'due'], true)) continue;
    $st = $pdo->prepare('SELECT scheduler_id FROM orders WHERE id=?'); $st->execute([$z['id']]); $sid = (int)$st->fetchColumn() ?: 4;
    $o['t' . $sid][] = $lnk($z) . ' – rozpiska do ' . przeb_krotko($z['kroki']['rozpiska']['termin']);
  }
  foreach ($o as $k => $v) if (is_string($k) && $k[0] === 't') { $o[(int)substr($k, 1)] = ['Do rozpisania – ' . count($v), '<p>Zlecenia, których rozpiska powinna być gotowa w ciągu 7 dni (M-21) lub jest spóźniona:</p>' . $li($v)]; unset($o[$k]); }
  // podpisujący: otwarte pytania z umów starsze niż 2 dni
  foreach ($pdo->query("SELECT do_user_id, COUNT(*) n FROM przeb_pytania WHERE stan='otwarte' AND do_user_id IS NOT NULL AND utworzono < NOW() - INTERVAL 2 DAY GROUP BY do_user_id")->fetchAll(PDO::FETCH_ASSOC) as $p) {
    $u = (int)$p['do_user_id']; $t = '<p>Czeka ' . (int)$p['n'] . ' pytań z umów, które podpisałeś (dłużej niż 2 dni). <a href="https://panel.smartmeble.pl/frontend/przebieg.html#pytania">Otwórz pytania</a></p>';
    if (isset($o[$u])) $o[$u][1] .= $t; else $o[$u] = ['Pytania z umów czekają', $t];
  }
  // Bartek (CNC): kolejka cięcia – spóźnione i z terminem w tym tygodniu (M-10)
  $cnc = array_filter(przeb_kolejka($pdo, 'cnc'), fn($k) => $k['termin'] && przeb_dni(przeb_dzis(), $k['termin']) <= 7);
  if ($cnc) { $uidCnc = (int)envv('PRZEB_CNC_USER', '28');
    $o[$uidCnc] = ['Cięcie CNC – ' . count($cnc), '<p>Do pocięcia (kolejność jak na liście; po pocięciu zaznacz „skończone” albo napisz na WhatsApp „pocięte Nowak”):</p>'
      . $li(array_map(fn($k) => htmlspecialchars($k['klient'] . ($k['miasto'] ? ', ' . $k['miasto'] : '')) . ' – ' . ($k['spozniony'] ? '<b>spóźnione, było do ' . przeb_krotko($k['termin']) . '</b>' : 'do ' . przeb_krotko($k['termin'])) . ($k['stan'] === 'w_toku' ? ' (w toku)' : ''), array_values($cnc)))]; }
  foreach (przeb_sprawy_mail($pdo) as $u => $t) { if (isset($o[$u])) $o[$u][1] .= $t; else $o[$u] = ['Sprawy otwarte', $t]; }
  return $o;
}
function przeb_piatek(PDO $pdo): string {
  $adm = ['id' => 1, 'role_id' => 999]; $tab = przeb_tablica($pdo, $adm, 42);
  $sp = count(array_filter($tab, fn($z) => $z['stan'] === 'late'));
  $kroki = []; foreach ($tab as $z) foreach ($z['kroki'] as $k => $s) if ($s['stan'] === 'late') $kroki[$k] = ($kroki[$k] ?? 0) + 1;
  arsort($kroki);
  $okl = $pdo->query("SELECT COUNT(*) n, ROUND(AVG(TIMESTAMPDIFF(MINUTE,start_at,koniec_at))/60,1) h FROM przeb_kolejka WHERE stanowisko='oklejarka' AND stan='skonczone' AND koniec_at >= NOW() - INTERVAL 7 DAY")->fetch(PDO::FETCH_ASSOC);
  $h = '<p>Zlecenia z montażem w ciągu 6 tygodni: <b>' . count($tab) . '</b>, z czego spóźnionych na którymś kroku: <b>' . $sp . '</b>.</p>';
  if ($kroki) $h .= '<p>Najczęściej spóźniony krok: ' . implode(', ', array_map(fn($k, $n) => PRZEB_KROKI[$k][0] . ' (' . $n . ')', array_keys($kroki), $kroki)) . '.</p>';
  $h .= '<p>Oklejarka w tym tygodniu: <b>' . (int)$okl['n'] . '</b> zleceń' . ($okl['h'] ? ', średnio ' . $okl['h'] . ' h na zlecenie' : '') . '.</p>';
  return $h;
}

/** Przypomnienie o pytaniach z umów bez odpowiedzi – mail co 2 dni (decyzja Kamila 28.12: pytania zostają w panelu + mail, bez odpowiedzi → przypomnienie co 2 dni). */
function przeb_pytania_przypomnij(PDO $pdo, bool $proba = false): array {
  $st = $pdo->query("SELECT p.id, p.order_id, p.tresc, p.rodzaj, p.do_user_id, DATE_FORMAT(p.utworzono,'%Y-%m-%d') dodano, TRIM(CONCAT(COALESCE(o.client_first_name,''),' ',COALESCE(o.client_last_name,''))) klient
    FROM przeb_pytania p JOIN orders o ON o.id=p.order_id WHERE p.stan='otwarte' AND p.do_user_id IS NOT NULL AND p.utworzono <= NOW() - INTERVAL 2 DAY AND COALESCE(o.is_deleted,0)=0 ORDER BY p.do_user_id, p.order_id, p.id");
  $wg = []; foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p) $wg[(int)$p['do_user_id']][] = $p;
  $wynik = []; $okres = intdiv((int)(time() / 86400), 2);
  foreach ($wg as $uid => $lista) {
    $u = harm_uzytkownik($pdo, $uid); if (!$u || !$u['email'] || !(int)$u['is_active']) continue;
    $klucz = 'pyt-przyp-' . $uid . '-' . $okres;
    if ($proba) { $wynik[] = $u['full_name'] . ': ' . count($lista); continue; }
    $ins = $pdo->prepare('INSERT IGNORE INTO przeb_alerty(klucz,kiedy) VALUES(?,NOW())'); $ins->execute([$klucz]); if (!$ins->rowCount()) continue;
    $kier = in_array($uid, harm_dozwoleni(), true);
    $h = '<p>Te pytania z umów czekają na odpowiedź dłużej niż 2 dni. Odpowiedz na karcie zlecenia (sekcja Przebieg)' . ($kier ? ' albo po prostu odpisz na tego maila, np. „pytanie 12: …”' : '') . '.</p>';
    $poZl = []; foreach ($lista as $p) $poZl[$p['order_id']][] = $p;
    foreach ($poZl as $oid => $pp) {
      $h .= '<h3 style="font-size:16px;margin:14px 0 4px"><a href="' . htmlspecialchars(przeb_link_karty((int)$oid)) . '">#' . (int)$oid . ' ' . htmlspecialchars($pp[0]['klient']) . '</a></h3><ul style="margin:0 0 8px;padding-left:20px">';
      foreach ($pp as $p) $h .= '<li><b>[pytanie ' . (int)$p['id'] . ']</b> ' . ($p['rodzaj'] === 'klient' ? '<i>(do klienta)</i> ' : '') . htmlspecialchars($p['tresc']) . ' <span style="color:#888">– od ' . date('d.m', strtotime($p['dodano'])) . '</span></li>';
      $h .= '</ul>';
    }
    $temat = 'Przypomnienie – pytania do umów bez odpowiedzi (' . count($lista) . ') – Przebieg zleceń';
    $ok = (bool)@smtp_send($u['email'], envv('SMTP_FROM', 'powiadomienia@smartmeble.pl'), 'Panel – Przebieg zleceń', $temat, przeb_mail_html($temat, $h . ($kier && function_exists('harm_mail_stopka_odpowiedzi') ? harm_mail_stopka_odpowiedzi() : '')), $kier && function_exists('harm_odpowiedzi_adres') ? harm_odpowiedzi_adres() : null);
    $wynik[] = $u['full_name'] . ': ' . count($lista) . ($ok ? ' wysłano' : ' BŁĄD');
  }
  return $wynik;
}

/** Metry bieżące obrzeża zlecenia: najpierw rozpiska / lista materiałów (ilość do oklejenia), potem zamówienia Dominiki z maili (ilość zamówiona).
 *  Ten sam dekor z kilku maili (zamówienie, potwierdzenie, odpowiedź) liczony raz – największa ilość. Zwraca ['mb' => float|null, 'zrodlo' => 'rozpiska'|'zamówienie'|null]. */
function przeb_obrzeze_info(PDO $pdo, int $oid): array {
  static $c = [];
  if (isset($c[$oid])) return $c[$oid];
  $zlicz = function (array $teksty): ?float {
    $dek = [];
    foreach ($teksty as $t) foreach (preg_split('/[;\n]+/u', (string)$t) as $seg) {
      if (!preg_match('/obrze/iu', $seg)) continue;
      if (!preg_match('/(\d+(?:[.,]\d+)?)\s*(mb|m\b|mtr|metr)/iu', $seg, $x)) continue;
      $klucz = mb_strtolower(trim(preg_replace(['/(\d+(?:[.,]\d+)?)\s*(mb|m\b|mtr|metr\w*)/iu', '/obrze\w*|wąsk\w*|szerok\w*|[–\-:,.()]/iu', '/\s+/u'], ['', ' ', ' '], $seg)));
      $dek[$klucz] = max($dek[$klucz] ?? 0, (float)str_replace(',', '.', $x[1]));
    }
    return $dek ? round(array_sum($dek), 1) : null;
  };
  $st = $pdo->prepare("SELECT CONCAT(COALESCE(nazwa,''),' ',COALESCE(ilosc,'')) FROM przeb_materialy WHERE order_id=? AND rodzaj='obrzeze' AND stan<>'anulowane'"); $st->execute([$oid]);
  $mb = $zlicz(array_map(fn($t) => 'obrzeże ' . $t, $st->fetchAll(PDO::FETCH_COLUMN)));
  if ($mb !== null) return $c[$oid] = ['mb' => $mb, 'zrodlo' => 'rozpiska'];
  $st = $pdo->prepare("SELECT co FROM harm_dostawy WHERE order_id=? AND status<>'anulowane' AND co LIKE '%obrze%'"); $st->execute([$oid]);
  $mb = $zlicz($st->fetchAll(PDO::FETCH_COLUMN));
  return $c[$oid] = ['mb' => $mb, 'zrodlo' => $mb !== null ? 'zamówienie' : null];
}
function przeb_obrzeze_mb(PDO $pdo, int $oid): ?float { return przeb_obrzeze_info($pdo, $oid)['mb']; }
/** Zmiana pozycji kolejki stanowiska: kolejność, planowany dzień, mb obrzeża, opis, szac. godziny. Zwraca stan sprzed (do cofnięcia). */
function przeb_kolejka_ustaw(PDO $pdo, int $id, array $p): array {
  $k = przeb_kolejka_rek($pdo, $id);
  $pola = [];
  if (array_key_exists('poz', $p)) $pola['poz'] = (int)$p['poz'];
  if (array_key_exists('plan_dzien', $p)) { $d = (string)$p['plan_dzien']; if ($d !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) throw new PrzebBlad('Dzień w formacie RRRR-MM-DD.'); $pola['plan_dzien'] = $d ?: null; }
  if (array_key_exists('obrzeze_mb', $p)) $pola['obrzeze_mb'] = $p['obrzeze_mb'] === '' || $p['obrzeze_mb'] === null ? null : max(0, min(99999, (float)str_replace(',', '.', (string)$p['obrzeze_mb'])));
  if (array_key_exists('opis', $p)) $pola['opis'] = mb_substr(trim((string)$p['opis']), 0, 300) ?: null;
  if (array_key_exists('godz_szac', $p)) $pola['godz_szac'] = $p['godz_szac'] === '' || $p['godz_szac'] === null ? null : (float)$p['godz_szac'];
  if (!$pola) return [];
  $pdo->prepare('UPDATE przeb_kolejka SET ' . implode(',', array_map(fn($x) => "$x=?", array_keys($pola))) . ' WHERE id=?')->execute(array_merge(array_values($pola), [$id]));
  return array_intersect_key($k, $pola);
}
