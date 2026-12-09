<?php
// Konektor Claude – zamówienia (2026-12-09, decyzja Kamila: konektor może to, co osoba na swoim koncie).
// Podgląd zamówienia, zmiana pól i statusu, uwagi, wpłaty, zakończenie. Zapis jak grafik: podgląd → zatwierdz → (cofnij).
// Uprawnienia jak w panelu (acc_can: pola, finanse). Bez: kasowania zamówień, użytkowników/uprawnień, sklepów (statusy sklepów
// wysyłają maile klientom), wycen i plików.
require_once __DIR__ . '/access.php';
require_once __DIR__ . '/order_audit.php';

// pole konektora → [kolumna, etykieta (jak w historii panelu), kod uprawnienia, rodzaj]
const MCP_POLA_ZAM = [
  'status'              => ['status_id', 'Status', 'status_id', 'status'],
  'przedmiot'           => ['item_description', 'Przedmiot zamówienia', 'item_description', 'tekst'],
  'uwagi_klienta'       => ['client_notes', 'Uwagi', 'notes', 'tekst'],
  'data_umowy'          => ['contract_date', 'Data umowy', 'contract_date', 'data'],
  'data_montazu'        => ['install_date', 'Data montażu', 'install_date', 'data'],
  'nowa_data_montazu'   => ['install_date_new', 'Nowa data montażu', 'install_date_new', 'data'],
  'termin_pomiaru'      => ['measure_due_date', 'Termin pomiaru', 'measure_due_date', 'data'],
  'pomiar_wykonany'     => ['measure_done', 'Pomiar wykonany', 'measure_done', 'bool'],
  'osoba_rozpisujaca_id'=> ['scheduler_id', 'Osoba planująca', 'scheduler_id', 'osoba'],
  'imie'                => ['client_first_name', 'Imię', 'client_first_name', 'tekst'],
  'nazwisko'            => ['client_last_name', 'Nazwisko', 'client_last_name', 'tekst'],
  'telefon'             => ['client_phone', 'Telefon', 'client_phone', 'tekst'],
  'email'               => ['client_email', 'E-mail', 'client_email', 'tekst'],
  'ulica'               => ['install_street', 'Ulica', 'install_address', 'tekst'],
  'nr'                  => ['install_no', 'Nr', 'install_address', 'tekst'],
  'kod_pocztowy'        => ['install_postcode', 'Kod pocztowy', 'install_address', 'tekst'],
  'miasto'              => ['install_city', 'Miasto', 'install_address', 'tekst'],
];

function mcp_me(array $user): array { return ['uid' => (int)$user['id'], 'id' => (int)$user['id'], 'role' => (int)$user['role_id'], 'role_id' => (int)$user['role_id'], 'name' => $user['full_name'], 'full_name' => $user['full_name']]; }
function mcp_statusy(PDO $pdo): array { static $s = null; if ($s === null) { $s = []; foreach ($pdo->query('SELECT id, name FROM order_statuses ORDER BY sort_order, id')->fetchAll(PDO::FETCH_ASSOC) as $r) $s[(int)$r['id']] = $r['name']; } return $s; }
function mcp_status_id(PDO $pdo, $v): int {
  $st = mcp_statusy($pdo);
  if (is_numeric($v) && isset($st[(int)$v])) return (int)$v;
  $n = mb_strtolower(trim((string)$v));
  foreach ($st as $id => $nazwa) if (mb_strtolower($nazwa) === $n) return $id;
  $pasuje = array_filter($st, fn($nazwa) => str_contains(mb_strtolower($nazwa), $n));
  if (count($pasuje) === 1) return (int)array_key_first($pasuje);
  throw new McpBlad("Nieznany status „{$v}”. Dostępne: " . implode(', ', $st) . '.');
}
function mcp_zam_wiersz(PDO $pdo, int $id): array {
  $st = $pdo->prepare('SELECT * FROM orders WHERE id=? AND COALESCE(is_deleted,0)=0'); $st->execute([$id]);
  $o = $st->fetch(PDO::FETCH_ASSOC);
  if (!$o) throw new McpBlad("Nie ma zamówienia o id {$id} (albo jest usunięte).");
  return $o;
}
function mcp_wartosc_opis(PDO $pdo, string $kol, $v): string {
  if ($v === null || $v === '') return '(puste)';
  if ($kol === 'status_id') return mcp_statusy($pdo)[(int)$v] ?? ('#' . $v);
  if ($kol === 'scheduler_id') return mcp_osoby($pdo)[(int)$v]['full_name'] ?? ('#' . $v);
  if ($kol === 'measure_done') return (int)$v ? 'tak' : 'nie';
  $t = (string)$v; return mb_strlen($t) > 120 ? mb_substr($t, 0, 120) . '…' : $t;
}

// ── odczyt ──
function mcp_t_statusy(PDO $pdo): array { $o = []; foreach (mcp_statusy($pdo) as $id => $n) $o[] = ['id' => $id, 'nazwa' => $n]; return ['statusy' => $o]; }
function mcp_t_zamowienie(PDO $pdo, array $user, array $a): array {
  $me = mcp_me($user); $id = (int)($a['zamowienie_id'] ?? 0); $o = mcp_zam_wiersz($pdo, $id);
  $w = ['id' => $id, 'klient' => trim($o['client_first_name'] . ' ' . $o['client_last_name']), 'telefon' => $o['client_phone'], 'email' => $o['client_email'],
    'adres' => trim($o['install_street'] . ' ' . $o['install_no'] . ', ' . $o['install_postcode'] . ' ' . $o['install_city'], ' ,'),
    'przedmiot' => $o['item_description'], 'uwagi_klienta' => $o['client_notes'], 'status' => mcp_statusy($pdo)[(int)$o['status_id']] ?? null,
    'data_umowy' => $o['contract_date'], 'data_montazu' => $o['install_date'], 'nowa_data_montazu' => $o['install_date_new'],
    'termin_pomiaru' => $o['measure_due_date'], 'pomiar_wykonany' => (bool)($o['measure_done'] ?? 0),
    'osoba_rozpisujaca' => mcp_osoby($pdo)[(int)$o['scheduler_id']]['full_name'] ?? null, 'zakonczone' => (bool)$o['is_finished'],
    'monterzy' => mcp_t_przypisania($pdo, ['zamowienie_id' => $id])['monterzy']];
  if (acc_can($pdo, $me, 'finance_summary')) {
    $w['wartosc'] = (float)$o['total_amount'];
    $st = $pdo->prepare('SELECT description opis, amount kwota FROM order_addons WHERE order_id=? ORDER BY id'); $st->execute([$id]); $w['skladniki'] = $st->fetchAll(PDO::FETCH_ASSOC);
  }
  if (acc_can($pdo, $me, 'finance_payments')) {
    $st = $pdo->prepare("SELECT id, DATE_FORMAT(pay_date,'%Y-%m-%d') data, amount kwota, description opis, created_by_name dodal FROM order_payments WHERE order_id=? ORDER BY pay_date, id"); $st->execute([$id]);
    $w['wplaty'] = $st->fetchAll(PDO::FETCH_ASSOC);
    $w['wplacono'] = round(array_sum(array_column($w['wplaty'], 'kwota')), 2);
  }
  $st = $pdo->prepare("SELECT id, author autor, text tekst, DATE_FORMAT(created_at,'%Y-%m-%d %H:%i') kiedy FROM order_comments WHERE order_id=? ORDER BY id DESC LIMIT 20"); $st->execute([$id]);
  $w['uwagi_wewnetrzne'] = $st->fetchAll(PDO::FETCH_ASSOC);
  $st = $pdo->prepare("SELECT message zmiana, user_name kto, DATE_FORMAT(created_at,'%Y-%m-%d %H:%i') kiedy FROM order_audit_log WHERE order_id=? ORDER BY id DESC LIMIT 15"); $st->execute([$id]);
  $w['historia'] = $st->fetchAll(PDO::FETCH_ASSOC);
  return $w;
}

// ── podgląd zmian ──
function mcp_t_zamowienia_zmien(PDO $pdo, array $user, array $a): array {
  $me = mcp_me($user); $zm = $a['zmiany'] ?? null;
  if (!is_array($zm) || !$zm) throw new McpBlad('Podaj listę „zmiany”: [{zamowienie_id, pola:{…}}].');
  if (count($zm) > 200) throw new McpBlad('Najwyżej 200 zamówień w jednej paczce.');
  $plan = []; $podglad = [];
  foreach ($zm as $i => $e) {
    $nr = 'Zmiana nr ' . ($i + 1) . ': ';
    $id = (int)($e['zamowienie_id'] ?? 0); $pola = $e['pola'] ?? null;
    if (!is_array($pola) || !$pola) throw new McpBlad($nr . 'brak „pola”.');
    try { $o = mcp_zam_wiersz($pdo, $id); } catch (McpBlad $x) { throw new McpBlad($nr . $x->getMessage()); }
    acc_require_order($pdo, $me, $id);
    $nowe = [];
    foreach ($pola as $pole => $v) {
      if (!isset(MCP_POLA_ZAM[$pole])) throw new McpBlad($nr . "nieznane pole „{$pole}”. Dozwolone: " . implode(', ', array_keys(MCP_POLA_ZAM)) . '.');
      [$kol, $et, $upr, $typ] = MCP_POLA_ZAM[$pole];
      if (!acc_can($pdo, $me, $upr, 'edit')) throw new McpBlad($nr . "brak uprawnienia do zmiany pola „{$et}”.");
      if ($typ === 'status') $v = mcp_status_id($pdo, $v);
      elseif ($typ === 'data') $v = ($v === null || $v === '') ? null : mcp_data($v, $pole);
      elseif ($typ === 'bool') $v = !empty($v) && $v !== 'nie' ? 1 : 0;
      elseif ($typ === 'osoba') $v = ($v === null || $v === '') ? null : (int)mcp_osoba($pdo, $v)['id'];
      else { $v = trim((string)$v); if (mb_strlen($v) > 5000) throw new McpBlad($nr . "pole „{$et}” jest za długie."); $v = $v === '' ? null : $v; }
      if ((string)($o[$kol] ?? '') === (string)($v ?? '')) continue;
      $nowe[$kol] = ['przed' => $o[$kol], 'po' => $v, 'etykieta' => $et];
    }
    if (!$nowe) continue;
    $plan[] = ['order_id' => $id, 'pola' => $nowe];
    $podglad[] = 'zam. #' . $id . ' ' . trim($o['client_first_name'] . ' ' . $o['client_last_name']) . ': '
      . implode('; ', array_map(fn($k, $z) => $z['etykieta'] . ': ' . mcp_wartosc_opis($pdo, $k, $z['przed']) . ' → ' . mcp_wartosc_opis($pdo, $k, $z['po']), array_keys($nowe), $nowe));
  }
  if (!$plan) return ['wynik' => 'Nic do zmiany – zamówienia już mają takie wartości.'];
  return mcp_zapisz_podglad($pdo, $user, 'zamowienia', mb_substr(trim((string)($a['opis'] ?? '')) ?: 'Zmiany w zamówieniach', 0, 200), $plan, ['zmien' => $podglad]);
}
function mcp_t_uwagi_dodaj(PDO $pdo, array $user, array $a): array {
  $me = mcp_me($user); $zm = $a['uwagi'] ?? null;
  if (!is_array($zm) || !$zm) throw new McpBlad('Podaj listę „uwagi”: [{zamowienie_id, tekst}].');
  if (!acc_can($pdo, $me, 'notes', 'edit')) throw new McpBlad('Brak uprawnienia do dodawania uwag.');
  $plan = []; $podglad = [];
  foreach ($zm as $e) {
    $o = mcp_zam_wiersz($pdo, (int)($e['zamowienie_id'] ?? 0)); acc_require_order($pdo, $me, (int)$o['id']);
    $t = trim((string)($e['tekst'] ?? '')); if ($t === '' || mb_strlen($t) > 5000) throw new McpBlad('Uwaga do zam. #' . $o['id'] . ' jest pusta albo za długa.');
    $plan[] = ['order_id' => (int)$o['id'], 'tekst' => $t];
    $podglad[] = 'zam. #' . $o['id'] . ' ' . trim($o['client_first_name'] . ' ' . $o['client_last_name']) . ': „' . (mb_strlen($t) > 150 ? mb_substr($t, 0, 150) . '…' : $t) . '”';
  }
  return mcp_zapisz_podglad($pdo, $user, 'uwagi', mb_substr(trim((string)($a['opis'] ?? '')) ?: 'Uwagi do zamówień', 0, 200), $plan, ['dodaj' => $podglad]);
}
function mcp_t_wplaty_dodaj(PDO $pdo, array $user, array $a): array {
  $me = mcp_me($user); $zm = $a['wplaty'] ?? null;
  if (!is_array($zm) || !$zm) throw new McpBlad('Podaj listę „wplaty”: [{zamowienie_id, data, kwota, opis}].');
  if (!acc_can($pdo, $me, 'finance_payments', 'edit')) throw new McpBlad('Brak uprawnienia do wpłat.');
  $plan = []; $podglad = [];
  foreach ($zm as $e) {
    $o = mcp_zam_wiersz($pdo, (int)($e['zamowienie_id'] ?? 0)); acc_require_order($pdo, $me, (int)$o['id']);
    $kw = round((float)str_replace([' ', ','], ['', '.'], (string)($e['kwota'] ?? '')), 2);
    if ($kw == 0 || abs($kw) > 10000000) throw new McpBlad('Zła kwota wpłaty do zam. #' . $o['id'] . '.');
    $d = mcp_data($e['data'] ?? date('Y-m-d'), 'data'); $op = mb_substr(trim((string)($e['opis'] ?? '')), 0, 255);
    $plan[] = ['order_id' => (int)$o['id'], 'data' => $d, 'kwota' => $kw, 'opis' => $op];
    $podglad[] = 'zam. #' . $o['id'] . ' ' . trim($o['client_first_name'] . ' ' . $o['client_last_name']) . ': ' . number_format($kw, 2, ',', ' ') . ' zł, ' . $d . ($op !== '' ? ', ' . $op : '');
  }
  return mcp_zapisz_podglad($pdo, $user, 'wplaty', mb_substr(trim((string)($a['opis'] ?? '')) ?: 'Wpłaty', 0, 200), $plan, ['dodaj' => $podglad]);
}
function mcp_t_zamowienia_zakoncz(PDO $pdo, array $user, array $a): array {
  $me = mcp_me($user); $zm = $a['zamowienia'] ?? null;
  if (!in_array((int)$user['role_id'], [1, 999], true)) throw new McpBlad('Kończyć zamówienia może tylko Administrator / Super Admin.');
  if (!is_array($zm) || !$zm) throw new McpBlad('Podaj listę „zamowienia”: [{zamowienie_id, rok?, miesiac?}].');
  $plan = []; $podglad = [];
  foreach ($zm as $e) {
    $o = mcp_zam_wiersz($pdo, (int)($e['zamowienie_id'] ?? 0));
    if ((int)$o['is_finished']) { $podglad[] = 'zam. #' . $o['id'] . ' – już zakończone, pomijam'; continue; }
    $y = (int)($e['rok'] ?? $o['finished_bucket_year'] ?? 0); $m = (int)($e['miesiac'] ?? $o['finished_bucket_month'] ?? 0);
    if ($y < 2000 || $m < 1 || $m > 12) { $y = (int)date('Y'); $m = (int)date('n'); }
    $plan[] = ['order_id' => (int)$o['id'], 'rok' => $y, 'miesiac' => $m, 'przed' => ['is_finished' => $o['is_finished'], 'finished_at' => $o['finished_at'], 'finished_bucket_year' => $o['finished_bucket_year'], 'finished_bucket_month' => $o['finished_bucket_month']]];
    $podglad[] = 'zam. #' . $o['id'] . ' ' . trim($o['client_first_name'] . ' ' . $o['client_last_name']) . ' → zakończone, rozliczenie ' . sprintf('%02d/%d', $m, $y);
  }
  if (!$plan) return ['wynik' => 'Nic do zrobienia.', 'uwagi' => $podglad];
  return mcp_zapisz_podglad($pdo, $user, 'zakonczenie', mb_substr(trim((string)($a['opis'] ?? '')) ?: 'Zakończenie zamówień', 0, 200), $plan, ['zakoncz' => $podglad]);
}

// ── zapis i cofanie (wołane z mcp_t_zatwierdz / mcp_t_cofnij) ──
function mcp_zatwierdz_zam(PDO $pdo, array $user, array $p, array $plan): array {
  $me = mcp_me($user); $przed = []; $po = []; $log = [];
  if ($p['rodzaj'] === 'zamowienia') {
    foreach ($plan as $z) {
      $st = $pdo->prepare('SELECT * FROM orders WHERE id=? FOR UPDATE'); $st->execute([$z['order_id']]); $o = $st->fetch(PDO::FETCH_ASSOC);
      if (!$o) throw new McpBlad('Zamówienie #' . $z['order_id'] . ' zniknęło.');
      $set = []; $par = []; $zmiany = [];
      foreach ($z['pola'] as $kol => $x) {
        if ((string)($o[$kol] ?? '') !== (string)($x['przed'] ?? '')) throw new McpBlad('Zamówienie #' . $z['order_id'] . ' zmieniło się w panelu po podglądzie (pole „' . $x['etykieta'] . '”). Przygotuj podgląd jeszcze raz.');
        $set[] = "`$kol`=?"; $par[] = $x['po'];
        $pole = $kol === 'status_id' ? 'status_name' : ($kol === 'scheduler_id' ? 'scheduler_name' : $kol);
        $zmiany[] = ['field' => $pole, 'label' => $x['etykieta'], 'before' => mcp_wartosc_opis($pdo, $kol, $x['przed']), 'after' => mcp_wartosc_opis($pdo, $kol, $x['po'])];
      }
      $adres = array_intersect(array_keys($z['pola']), ['install_street', 'install_no', 'install_postcode', 'install_city']);
      if ($adres) { $n = array_merge($o, array_map(fn($x) => $x['po'], $z['pola'])); $set[] = 'client_address=?'; $par[] = trim(trim($n['install_street'] . ' ' . $n['install_no']) . ', ' . trim($n['install_postcode'] . ' ' . $n['install_city']), ' ,') ?: null; $przed[$z['order_id']]['client_address'] = $o['client_address']; }
      $par[] = $z['order_id'];
      $pdo->prepare('UPDATE orders SET ' . implode(', ', $set) . ', updated_at=NOW() WHERE id=?')->execute($par);
      $przed[$z['order_id']] = ($przed[$z['order_id']] ?? []) + array_map(fn($x) => $x['przed'], $z['pola']);
      $po[$z['order_id']] = array_map(fn($x) => $x['po'], $z['pola']);
      $log[] = [$z['order_id'], 'order_update', 'Zmieniono dane zamówienia', ['changes' => $zmiany, 'mcp_paczka' => (int)$p['id']]];
    }
  } elseif ($p['rodzaj'] === 'uwagi') {
    $ins = $pdo->prepare('INSERT INTO order_comments(order_id, text, author, created_at) VALUES(?,?,?,NOW())');
    foreach ($plan as $u) { $ins->execute([$u['order_id'], $u['tekst'], $user['full_name']]); $po[] = ['id' => (int)$pdo->lastInsertId(), 'order_id' => $u['order_id']];
      $log[] = [$u['order_id'], 'comment_add', 'Dodano uwagę', ['note' => ['text' => $u['tekst']], 'mcp_paczka' => (int)$p['id']]]; }
  } elseif ($p['rodzaj'] === 'wplaty') {
    $ins = $pdo->prepare('INSERT INTO order_payments(order_id,pay_date,amount,description,created_by,created_by_name) VALUES(?,?,?,?,?,?)');
    foreach ($plan as $w) { $ins->execute([$w['order_id'], $w['data'], $w['kwota'], $w['opis'], (int)$user['id'], $user['full_name']]); $po[] = ['id' => (int)$pdo->lastInsertId(), 'order_id' => $w['order_id']];
      $log[] = [$w['order_id'], 'payment_add', 'Dodano wpłatę ' . number_format($w['kwota'], 2, ',', ' ') . ' zł (' . $w['data'] . ($w['opis'] !== '' ? ', ' . $w['opis'] : '') . ')', ['amount' => $w['kwota'], 'mcp_paczka' => (int)$p['id']]]; }
  } elseif ($p['rodzaj'] === 'zakonczenie') {
    $upd = $pdo->prepare('UPDATE orders SET is_finished=1, finished_at=NOW(), finished_bucket_year=?, finished_bucket_month=? WHERE id=? AND COALESCE(is_finished,0)=0');
    foreach ($plan as $z) { $upd->execute([$z['rok'], $z['miesiac'], $z['order_id']]); if ($upd->rowCount()) { $przed[$z['order_id']] = $z['przed']; $po[$z['order_id']] = ['is_finished' => 1];
      $log[] = [$z['order_id'], 'order_update', 'Zakończono zamówienie (rozliczenie ' . sprintf('%02d/%d', $z['miesiac'], $z['rok']) . ')', ['mcp_paczka' => (int)$p['id']]]; } }
  }
  return [$przed, $po, $log, ['zmienione' => count($po)]];
}
function mcp_cofnij_zam(PDO $pdo, array $user, array $p, array $przed, array $po): array {
  $n = 0; $pom = []; $log = [];
  if ($p['rodzaj'] === 'zamowienia' || $p['rodzaj'] === 'zakonczenie') {
    foreach ($przed as $oid => $stare) {
      $st = $pdo->prepare('SELECT * FROM orders WHERE id=? FOR UPDATE'); $st->execute([(int)$oid]); $o = $st->fetch(PDO::FETCH_ASSOC);
      if (!$o) { $pom[] = "zam. #{$oid} usunięte"; continue; }
      $ok = true; foreach (($po[$oid] ?? []) as $k => $v) if ((string)($o[$k] ?? '') !== (string)($v ?? '')) $ok = false;
      if (!$ok) { $pom[] = "zam. #{$oid} zmienione później w panelu – zostawione"; continue; }
      $set = []; $par = []; foreach ($stare as $k => $v) { $set[] = "`$k`=?"; $par[] = $v; } $par[] = (int)$oid;
      $pdo->prepare('UPDATE orders SET ' . implode(', ', $set) . ', updated_at=NOW() WHERE id=?')->execute($par); $n++;
      $log[] = [(int)$oid, 'order_update', 'Cofnięto zmiany z konektora Claude (paczka ' . $p['id'] . ')', ['mcp_paczka' => (int)$p['id']]];
    }
  } elseif ($p['rodzaj'] === 'uwagi' || $p['rodzaj'] === 'wplaty') {
    $tab = $p['rodzaj'] === 'uwagi' ? 'order_comments' : 'order_payments';
    $del = $pdo->prepare("DELETE FROM $tab WHERE id=? AND order_id=?");
    foreach ($po as $x) { $del->execute([(int)$x['id'], (int)$x['order_id']]); if (!$del->rowCount()) { $pom[] = ($p['rodzaj'] === 'uwagi' ? 'uwaga' : 'wpłata') . ' #' . $x['id'] . ' już usunięta'; continue; } $n++;
      $log[] = [(int)$x['order_id'], 'order_update', ($p['rodzaj'] === 'uwagi' ? 'Usunięto uwagę' : 'Usunięto wpłatę') . ' dodaną przez konektor Claude (cofnięcie paczki ' . $p['id'] . ')', ['mcp_paczka' => (int)$p['id']]]; }
  }
  return [$n, $pom, $log];
}
function mcp_zapisz_log_zam(PDO $pdo, array $user, array $log): void {
  $me = ['id' => (int)$user['id'], 'full_name' => $user['full_name']];
  foreach ($log as [$oid, $kod, $msg, $pay]) { try { order_audit_log($pdo, $oid, $kod, $msg, $pay, $me); } catch (Throwable $e) {} }
}
