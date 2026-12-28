<?php
// Przebieg zlecenia – API panelu (tablica, sekcja karty zamówienia, materiały, kolejki stanowisk, pytania z umów).
// Dostęp: administratorzy, Biuro, zewnętrzni technolodzy (tylko swoje zlecenia). Logika: backend/lib/przebieg.php.
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../lib/przebieg.php';
require_once __DIR__ . '/../lib/przeb_cnc.php';

$pdo = db();
harm_schemat($pdo); przeb_schemat($pdo);
$a = auth_user(); if (!$a) json_err('unauthorized', 401);
$me = harm_uzytkownik($pdo, acc_uid($a)); if (!$me || !(int)$me['is_active']) json_err('unauthorized', 401);
$rola = acc_role_name($pdo, $me);
$admin = acc_is_admin($me); $tech = acc_is_external_technologist($pdo, $me); $biuro = str_contains($rola, 'biuro');
if (!$admin && !$tech && !$biuro) json_err('forbidden', 403, ['details' => 'Przebieg zleceń jest dla biura, technologów i kierownictwa.']);
$post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$body = $post ? (str_starts_with(strtolower((string)($_SERVER['CONTENT_TYPE'] ?? '')), 'multipart/form-data') ? $_POST : (json_decode((string)file_get_contents('php://input'), true) ?: [])) : [];   // pliki (wgraj_rozpiske) idą jako multipart
$akcja = (string)($_GET['akcja'] ?? ($body['akcja'] ?? ''));
$zl = function (int $oid) use ($pdo, $me) { if (!acc_can_order($pdo, $me, $oid)) json_err('forbidden', 403, ['details' => 'Brak dostępu do tego zlecenia.']); return $oid; };
$tylkoKierownictwo = function () use ($admin, $biuro) { if (!$admin && !$biuro) json_err('forbidden', 403, ['details' => 'Tylko biuro i kierownictwo.']); };

try {
  if (!$post) {
    if ($akcja === 'plan_ciecia') { $tylkoKierownictwo(); json_ok(przeb_cnc_plan($pdo, max(0, min(60, (int)($_GET['dni'] ?? 7))))); }
    if ($akcja === 'tablica') json_ok(['zlecenia' => przeb_tablica($pdo, $me, max(7, min(120, (int)($_GET['dni'] ?? 60)))), 'kroki' => PRZEB_KROKI, 'normy' => przeb_normy($pdo)]);
    if ($akcja === 'zlecenie') {
      $oid = $zl((int)($_GET['id'] ?? 0));
      $z = przeb_zamowienie($pdo, $oid);
      $st = $pdo->prepare('SELECT full_name FROM users WHERE id=?'); $st->execute([(int)$z['scheduler_id']]); $z['rozpisuje'] = $st->fetchColumn() ?: null;
      $mat = przeb_materialy($pdo, $oid); $kol = przeb_kolejka_zlecenia($pdo, $oid);
      $info = przeb_kroki($pdo, $z, ['mat' => $mat, 'kol' => $kol]);
      $st = $pdo->prepare("SELECT id, dostawca, co, typ, status, termin_dostawy, DATE_FORMAT(utworzono,'%Y-%m-%d') kiedy FROM harm_dostawy WHERE order_id=? AND status<>'anulowane' ORDER BY id DESC LIMIT 60"); $st->execute([$oid]);
      $dost = $st->fetchAll(PDO::FETCH_ASSOC);
      foreach ($dost as &$d) { $d['co'] = harm_skrot($d['co'], 160); $d['dostawca'] = harm_skrot(preg_replace('/\s*<.*$/u', '', (string)$d['dostawca']), 60); } unset($d);
      $st = $pdo->prepare("SELECT w.work_date data, w.work_mode tryb, u.full_name osoba FROM work_schedule_entries w JOIN users u ON u.id=w.user_id WHERE w.order_id=? AND w.work_date >= CURDATE() - INTERVAL 30 DAY ORDER BY w.work_date, u.full_name LIMIT 120"); $st->execute([$oid]);
      $graf = [];
      foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $g) { $k = $g['data'] . '|' . $g['tryb']; $graf[$k] = ['data' => $g['data'], 'tryb' => $g['tryb'], 'osoby' => array_merge($graf[$k]['osoby'] ?? [], [$g['osoba']])]; }
      $st = $pdo->prepare("SELECT id, dzien, autor, podsumowanie, postep, problemy FROM harm_raporty WHERE order_id=? ORDER BY id DESC LIMIT 5"); $st->execute([$oid]); $rap = $st->fetchAll(PDO::FETCH_ASSOC);
      $st = $pdo->prepare("SELECT id, co, ilosc, pilne, stan FROM harm_do_dorobienia WHERE order_id=? AND stan IN ('nowe','w_toku') ORDER BY id DESC"); $st->execute([$oid]); $dor = $st->fetchAll(PDO::FETCH_ASSOC);
      $st = $pdo->prepare("SELECT id, filename nazwa, DATE_FORMAT(uploaded_at,'%Y-%m-%d') kiedy FROM order_files WHERE order_id=? AND correction_item_id IS NULL ORDER BY id DESC LIMIT 60"); $st->execute([$oid]); $pliki = $st->fetchAll(PDO::FETCH_ASSOC);
      $st = $pdo->prepare("SELECT id, stan, blad, usd, kto, DATE_FORMAT(kiedy,'%Y-%m-%d %H:%i') kiedy, wynik_json FROM przeb_analizy WHERE order_id=? ORDER BY id DESC LIMIT 1"); $st->execute([$oid]);
      $an = $st->fetch(PDO::FETCH_ASSOC) ?: null; if ($an) { $w = json_decode((string)$an['wynik_json'], true); $an['podsumowanie'] = $w['podsumowanie'] ?? ''; unset($an['wynik_json']); }
      $pz = przeb_zlecenie_rek($pdo, $oid);
      $st = $pdo->prepare("SELECT id, tresc, autor, zrodlo, DATE_FORMAT(utworzono,'%Y-%m-%d %H:%i') kiedy, nieaktualne IS NOT NULL nieaktualne, nieaktualne_kto FROM harm_ustalenia WHERE order_id=? ORDER BY nieaktualne IS NOT NULL, id DESC LIMIT 60");
      $st->execute([$oid]); $ust = $st->fetchAll(PDO::FETCH_ASSOC);
      json_ok(['zamowienie' => ['id' => $oid, 'klient' => $z['klient'], 'montaz' => $z['montaz'], 'rozpisuje' => $z['rozpisuje'], 'status' => $z['status']],
        'kroki' => $info['kroki'], 'nastepny' => $info['nastepny'] ? przeb_opis_kroku($info['nastepny'], $z, $info) : null, 'lakier' => $info['lakier'], 'polysk' => (int)$pz['polysk'],
        'lakier_ustawiony' => $pz['lakier'] !== null, 'ciecie_plan' => $pz['ciecie_plan'], 'ciecie_zrodlo' => $pz['ciecie_zrodlo'], 'rozpiska_gotowa' => $pz['rozpiska_gotowa'], 'rozpiska_kto' => $pz['rozpiska_kto'] ?? null,
        'materialy' => $mat, 'dostawy' => $dost, 'kolejka' => $kol, 'pytania' => przeb_pytania($pdo, $oid), 'analiza' => $an, 'grafik' => array_values($graf), 'raporty' => $rap,
        'do_dorobienia' => $dor, 'pliki' => $pliki, 'ustalenia' => $ust, 'pliki_umowy' => przeb_pliki_umowy($pdo, $oid),
        'slowniki' => ['kroki' => PRZEB_KROKI, 'rodzaje' => PRZEB_RODZAJE, 'stany' => PRZEB_STANY, 'stanowiska' => PRZEB_STANOWISKA, 'etapy_lakier' => PRZEB_ETAPY_LAKIER], 'edycja' => true]);
    }
    if ($akcja === 'do_zamowienia') {
      $tylkoKierownictwo();
      $r = $pdo->query("SELECT m.id, m.order_id, m.nazwa, m.rodzaj, m.ilosc, m.dostawca, m.stan, m.termin, m.dostawa_id, d.status dostawa_status, d.termin_dostawy dostawa_termin,
        TRIM(CONCAT(COALESCE(o.client_first_name,''),' ',COALESCE(o.client_last_name,''))) klient, COALESCE(o.install_date_new,o.install_date) montaz
        FROM przeb_materialy m JOIN orders o ON o.id=m.order_id LEFT JOIN harm_dostawy d ON d.id=m.dostawa_id
        WHERE m.szkic=0 AND m.stan IN ('do_zamowienia','zamowione','potwierdzone') AND COALESCE(d.status,'')<>'dostarczone' AND COALESCE(o.is_deleted,0)=0 AND COALESCE(o.is_finished,0)=0
        ORDER BY COALESCE(m.dostawca,'~'), montaz, m.order_id")->fetchAll(PDO::FETCH_ASSOC);
      $N = przeb_normy($pdo);
      foreach ($r as &$m) { $m['zamowic_do'] = $m['montaz'] ? przeb_minus($m['montaz'], $N['zamowienie']) : null; $m['dostawa_do'] = $m['montaz'] ? przeb_minus($m['montaz'], $N['dostawa']) : null; }
      json_ok(['pozycje' => $r, 'stany' => PRZEB_STANY, 'rodzaje' => PRZEB_RODZAJE]);
    }
    if ($akcja === 'kolejka') { $s = (string)($_GET['stanowisko'] ?? 'oklejarka'); json_ok(['kolejka' => przeb_kolejka($pdo, $s), 'zrobione' => przeb_kolejka($pdo, $s, true), 'etapy_lakier' => PRZEB_ETAPY_LAKIER]); }
    if ($akcja === 'pytania') json_ok(['pytania' => array_values(array_filter(przeb_pytania($pdo), fn($p) => acc_can_order($pdo, $me, (int)$p['order_id'])))]);
    if ($akcja === 'sprawy') { $tylkoKierownictwo(); json_ok(['sprawy' => $pdo->query("SELECT * FROM przeb_sprawy ORDER BY stan='otwarta' DESC, termin IS NULL, termin, id LIMIT 300")->fetchAll(PDO::FETCH_ASSOC)]); }
    if ($akcja === 'stanowiska') { $tylkoKierownictwo(); json_ok(['stanowiska' => $pdo->query('SELECT id, nazwa, rodzaj, aktywny, osoby, osoby_dzien, ostatnio, utworzono FROM przeb_stanowiska ORDER BY id')->fetchAll(PDO::FETCH_ASSOC), 'rodzaje' => PRZEB_STANOWISKA, 'normy' => przeb_normy($pdo)]); }
    json_err('bad_request', 400, ['details' => 'Nieznana akcja.']);
  }

  // ── zapis ──
  $oidB = (int)($body['order_id'] ?? 0);
  if ($akcja === 'material_zapisz') {
    if (!empty($body['id'])) { $st = $pdo->prepare('SELECT order_id FROM przeb_materialy WHERE id=?'); $st->execute([(int)$body['id']]); $zl((int)$st->fetchColumn()); } else $zl($oidB);
    $id = przeb_material_zapisz($pdo, $me, $body);
    json_ok(['ok' => true, 'id' => $id]);
  }
  if ($akcja === 'material_usun') {
    $st = $pdo->prepare('SELECT order_id, nazwa FROM przeb_materialy WHERE id=?'); $st->execute([(int)($body['id'] ?? 0)]); $m = $st->fetch(PDO::FETCH_ASSOC);
    if (!$m) json_err('not_found', 404); $zl((int)$m['order_id']);
    $pdo->prepare('DELETE FROM przeb_materialy WHERE id=?')->execute([(int)$body['id']]);
    harm_zmiana_zapisz($pdo, $me, 'panel', 'materialy', 'Usunięto pozycję: ' . $m['nazwa'], [], null, null, [(int)$m['order_id']]);
    json_ok(['ok' => true]);
  }
  if ($akcja === 'materialy_stan') {   // np. Dominika: kilka pozycji naraz „zamówione”
    $ids = array_map('intval', (array)($body['ids'] ?? [])); $stan = (string)($body['stan'] ?? '');
    if (!$ids || !isset(PRZEB_STANY[$stan])) json_err('bad_request', 422, ['details' => 'Wybierz pozycje i stan.']);
    $zlec = [];
    foreach ($ids as $id) { $st = $pdo->prepare('SELECT order_id FROM przeb_materialy WHERE id=?'); $st->execute([$id]); $o = (int)$st->fetchColumn(); if (!$o) continue; $zl($o); $zlec[] = $o;
      przeb_material_zapisz($pdo, $me, ['id' => $id, 'stan' => $stan] + (isset($body['termin']) ? ['termin' => $body['termin']] : []) + (isset($body['dostawca']) ? ['dostawca' => $body['dostawca']] : [])); }
    harm_zmiana_zapisz($pdo, $me, 'panel', 'materialy', count($ids) . ' pozycji → ' . PRZEB_STANY[$stan], [], null, null, $zlec);
    json_ok(['ok' => true]);
  }
  if ($akcja === 'szkic_zatwierdz') {
    $oid = $zl($oidB); $n = $pdo->prepare('UPDATE przeb_materialy SET szkic=0, kto=?, zmieniono=NOW() WHERE order_id=? AND szkic=1'); $n->execute([$me['full_name'], $oid]);
    harm_zmiana_zapisz($pdo, $me, 'panel', 'materialy', 'Zatwierdzono szkic materiałów AI (' . $n->rowCount() . ' pozycji)', [], null, null, [$oid]);
    json_ok(['ok' => true]);
  }
  if ($akcja === 'rozpiska_gotowa') {
    $oid = $zl($oidB); $tak = !empty($body['tak']);
    if ($tak) $pdo->prepare('UPDATE przeb_materialy SET szkic=0 WHERE order_id=? AND szkic=1')->execute([$oid]);
    przeb_zlecenie_ustaw($pdo, $oid, ['rozpiska_gotowa' => $tak ? date('Y-m-d H:i:s') : null, 'rozpiska_kto' => $tak ? $me['full_name'] : null]);
    przeb_checklista_ustaw($pdo, $oid, 'rozpiska', $tak, $me['full_name'], (int)$me['id']);
    harm_zmiana_zapisz($pdo, $me, 'panel', 'rozpiska', $tak ? 'Rozpiska gotowa – lista materiałów przekazana do zamówienia' : 'Cofnięto „rozpiska gotowa”', [], null, null, [$oid]);
    json_ok(['ok' => true]);
  }
  if ($akcja === 'zlecenie_ustaw') {
    $oid = $zl($oidB); $p = [];
    if (array_key_exists('lakier', $body)) $p['lakier'] = $body['lakier'] === null ? null : ((int)$body['lakier'] ? 1 : 0);
    if (array_key_exists('polysk', $body)) $p['polysk'] = (int)$body['polysk'] ? 1 : 0;
    if (array_key_exists('ciecie_plan', $body)) { $p['ciecie_plan'] = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$body['ciecie_plan']) ? $body['ciecie_plan'] : null; $p['ciecie_zrodlo'] = 'recznie'; }
    if (array_key_exists('uwagi', $body)) $p['uwagi'] = mb_substr(trim((string)$body['uwagi']), 0, 3000) ?: null;
    przeb_zlecenie_ustaw($pdo, $oid, $p);
    json_ok(['ok' => true]);
  }
  if ($akcja === 'analizuj_umowe') { $oid = $zl($oidB); @set_time_limit(300); json_ok(przeb_analizuj_umowe($pdo, $oid, $me, array_map('intval', (array)($body['pliki'] ?? [])) ?: null)); }
  if ($akcja === 'wgraj_rozpiske') {   // technolog: plik(i) z Corpusa z komputera → pliki zlecenia → lista materiałów
    $oid = $zl((int)($body['order_id'] ?? 0)); @set_time_limit(300);
    $ids = array_map('intval', array_filter(explode(',', (string)($body['pliki'] ?? ''))));
    $F = $_FILES['nowe'] ?? null;
    if ($F && is_array($F['name'])) foreach ($F['name'] as $i => $n) {
      if ((int)$F['error'][$i] !== UPLOAD_ERR_OK) json_err('bad_request', 422, ['details' => "Plik $n nie dotarł – spróbuj jeszcze raz."]);
      if (!preg_match('/\.(xlsx|xls|xml|csv|pdf|txt)$/i', $n)) json_err('bad_request', 422, ['details' => "Plik $n: obsługiwane są pliki Excel (.xls, .xlsx), CSV, PDF i TXT."]);
      if ((int)$F['size'][$i] > 25 * 1024 * 1024) json_err('bad_request', 422, ['details' => "Plik $n jest za duży (maks. 25 MB)."]);
      $ids[] = przeb_plik_zapisz($pdo, $oid, $n, (string)file_get_contents($F['tmp_name'][$i]), (int)$me['id']);
    }
    json_ok(przeb_wczytaj_rozpiske($pdo, $oid, $me, (string)($body['tekst'] ?? ''), $ids, !empty($body['zastap'])));
  }
  if ($akcja === 'wczytaj_rozpiske') { $oid = $zl($oidB); @set_time_limit(300); json_ok(przeb_wczytaj_rozpiske($pdo, $oid, $me, (string)($body['tekst'] ?? ''), array_map('intval', (array)($body['pliki'] ?? [])))); }
  if ($akcja === 'pytanie_odpowiedz') {
    $st = $pdo->prepare('SELECT order_id FROM przeb_pytania WHERE id=?'); $st->execute([(int)($body['id'] ?? 0)]); $zl((int)$st->fetchColumn());
    przeb_pytanie_odpowiedz($pdo, $me, (int)$body['id'], (string)($body['odpowiedz'] ?? ''), !empty($body['zbedne']));
    json_ok(['ok' => true]);
  }
  if ($akcja === 'ustalenie_dodaj') {
    $oid = $zl($oidB); $t = trim((string)($body['tresc'] ?? '')); if ($t === '') json_err('bad_request', 422, ['details' => 'Wpisz ustalenie.']);
    $nr = harm_ustalenie_dodaj($pdo, $me, $t, $oid, 'panel');
    harm_zmiana_zapisz($pdo, $me, 'panel', 'ustalenie', 'Ustalenie do zlecenia #' . $oid . ': ' . mb_substr($t, 0, 150), [], null, null, [$oid]);
    json_ok(['id' => $nr]);
  }
  if ($akcja === 'ustalenie_nieaktualne') {
    $st = $pdo->prepare('SELECT order_id FROM harm_ustalenia WHERE id=?'); $st->execute([(int)($body['id'] ?? 0)]); $oid = $zl((int)$st->fetchColumn());
    harm_ustalenie_nieaktualne($pdo, $me, (int)$body['id']); json_ok(['ok' => true]);
  }
  if ($akcja === 'pytanie_dodaj') {
    $oid = $zl($oidB); $t = trim((string)($body['tresc'] ?? '')); if ($t === '') json_err('bad_request', 422, ['details' => 'Wpisz pytanie.']);
    $z = przeb_zamowienie($pdo, $oid);
    $pdo->prepare('INSERT INTO przeb_pytania(order_id,rodzaj,tresc,do_user_id,utworzono) VALUES(?,?,?,?,NOW())')->execute([$oid, ($body['rodzaj'] ?? '') === 'klient' ? 'klient' : 'pytanie', mb_substr($t, 0, 1000), przeb_podpisujacy_user($pdo, (int)$z['contract_signer_id'] ?: null)]);
    json_ok(['ok' => true]);
  }
  // sprawy otwarte wdrożenia (przypominajka) – kierownictwo
  if ($akcja === 'sprawa_dodaj') { if (!$admin) json_err('forbidden', 403); $t = trim((string)($body['tresc'] ?? '')); if ($t === '') json_err('bad_request', 422, ['details' => 'Wpisz sprawę.']);
    json_ok(['id' => przeb_sprawa_dodaj($pdo, $t, (string)($body['kto'] ?? 'kamil'), preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($body['termin'] ?? '')) ? $body['termin'] : null, 'panel: ' . $me['full_name'])]); }
  if ($akcja === 'sprawa_stan') { if (!$admin) json_err('forbidden', 403); $z = !empty($body['zamknij']);
    $pdo->prepare("UPDATE przeb_sprawy SET stan=?, zamknieto=IF(?,NOW(),NULL), zamknal=IF(?,?,NULL) WHERE id=?")->execute([$z ? 'zrobiona' : 'otwarta', $z, $z, $me['full_name'], (int)($body['id'] ?? 0)]);
    json_ok(['ok' => true]); }
  // kolejki stanowisk – układa Daniel / biuro
  if (in_array($akcja, ['kolejka_akcja', 'kolejka_przesun', 'kolejka_dodaj', 'kolejka_usun', 'kolejka_uzupelnij', 'kolejka_ustaw'], true)) $tylkoKierownictwo();
  if ($akcja === 'kolejka_akcja') json_ok(['ok' => true, 'pozycja' => przeb_stanowisko_akcja($pdo, (int)($body['id'] ?? 0), (string)($body['co'] ?? ''), $me['full_name'] . ' (panel)', (string)($body['tekst'] ?? ''))]);
  if ($akcja === 'kolejka_przesun') {   // pełna nowa kolejność: ids w kolejności
    $poz = 10; $up = $pdo->prepare('UPDATE przeb_kolejka SET poz=? WHERE id=?');
    foreach ((array)($body['ids'] ?? []) as $id) { $up->execute([$poz, (int)$id]); $poz += 10; }
    harm_zmiana_zapisz($pdo, $me, 'panel', 'produkcja', 'Nowa kolejność: ' . (PRZEB_STANOWISKA[$body['stanowisko'] ?? ''] ?? 'kolejka'));
    json_ok(['ok' => true]);
  }
  if ($akcja === 'kolejka_dodaj') {
    $oid = $zl($oidB); $s = (string)($body['stanowisko'] ?? ''); if (!isset(PRZEB_STANOWISKA[$s])) json_err('bad_request', 422, ['details' => 'Nieznane stanowisko.']);
    $pdo->prepare("INSERT INTO przeb_kolejka(stanowisko,order_id,opis,poz,stan,etap,utworzono,kto) VALUES(?,?,?,5,'czeka',?,NOW(),?)")->execute([$s, $oid, mb_substr(trim((string)($body['opis'] ?? '')), 0, 300) ?: null, $s === 'lakiernia' ? 'szlif' : null, $me['full_name']]);
    if ($s === 'lakiernia') przeb_zlecenie_ustaw($pdo, $oid, ['lakier' => 1]);
    json_ok(['ok' => true]);
  }
  if ($akcja === 'cnc_odswiez') { $tylkoKierownictwo(); json_ok(['wynik' => przeb_cnc_odswiez($pdo, true)]); }
  if ($akcja === 'kolejka_ustaw') {   // opis, szacowany czas, planowany dzień, mb obrzeża
    przeb_kolejka_ustaw($pdo, (int)($body['id'] ?? 0), array_intersect_key($body, array_flip(['opis', 'godz_szac', 'plan_dzien', 'obrzeze_mb'])));
    json_ok(['ok' => true]);
  }
  if ($akcja === 'kolejka_usun') { $pdo->prepare('DELETE FROM przeb_kolejka WHERE id=?')->execute([(int)($body['id'] ?? 0)]); json_ok(['ok' => true]); }
  if ($akcja === 'kolejka_uzupelnij') json_ok(['ok' => true, 'dodano' => przeb_kolejki_uzupelnij($pdo)]);
  // stanowiska i normy – administratorzy
  if ($akcja === 'stanowisko_nowe') { acc_require_admin($me); $r = przeb_stanowisko_nowe($pdo, (string)($body['rodzaj'] ?? ''), (string)($body['nazwa'] ?? ''));
    harm_zmiana_zapisz($pdo, $me, 'panel', 'stanowisko', 'Nowy ekran stanowiska: ' . ($body['nazwa'] ?? $body['rodzaj']));
    json_ok(['ok' => true, 'id' => $r['id'], 'adres' => 'https://panel.smartmeble.pl/frontend/stanowisko.html#t=' . $r['token']]); }
  if ($akcja === 'stanowisko_wylacz') { acc_require_admin($me); $pdo->prepare('UPDATE przeb_stanowiska SET aktywny=? WHERE id=?')->execute([empty($body['wlacz']) ? 0 : 1, (int)($body['id'] ?? 0)]); json_ok(['ok' => true]); }
  if ($akcja === 'normy_zapisz') {
    acc_require_admin($me);
    $n = []; foreach (PRZEB_NORMY_DOMYSLNE as $k => $v) if (isset($body['normy'][$k])) $n[$k] = max(0, min(str_ends_with($k, '_dzien') ? 20000 : 120, (int)$body['normy'][$k]));
    harm_stan_zapisz($pdo, 'przeb_normy', json_encode(array_merge(przeb_normy($pdo), $n)));
    harm_zmiana_zapisz($pdo, $me, 'panel', 'normy', 'Normy przebiegu zlecenia: ' . implode(', ', array_map(fn($k, $v) => "$k $v", array_keys($n), $n)));
    json_ok(['ok' => true, 'normy' => przeb_normy($pdo)]);
  }
  json_err('bad_request', 400, ['details' => 'Nieznana akcja.']);
} catch (PrzebBlad | HarmBlad | McpBlad $e) {
  json_err('bad_request', 422, ['details' => $e->getMessage()]);
} catch (Throwable $e) {
  json_err('server_error', 500, ['details' => $e->getMessage()]);
}
