<?php
// Harmonogram AI – API zakładki (tylko Kamil i Daniel; sprawdzane przy każdym żądaniu). Logika: backend/lib/harmonogram.php.
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../lib/harmonogram.php';
require_once __DIR__ . '/../lib/whatsapp.php';

$pdo = db();
harm_schemat($pdo); wa_schemat($pdo);
$me = harm_wymagaj($pdo);
$post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$body = $post ? (json_decode((string)file_get_contents('php://input'), true) ?: []) : [];
$akcja = (string)($_GET['akcja'] ?? ($body['akcja'] ?? 'stan'));

function harm_wiadomosci(PDO $pdo, int $odId): array {
  $st = $pdo->prepare("SELECT id, user_id, autor, rola, tresc, akcje_json, DATE_FORMAT(utworzono,'%Y-%m-%d %H:%i') kiedy FROM harm_czat WHERE id > ? ORDER BY id DESC LIMIT 150");
  $st->execute([$odId]);
  $r = array_reverse($st->fetchAll(PDO::FETCH_ASSOC));
  foreach ($r as &$m) { $m['akcje'] = json_decode((string)$m['akcje_json'], true) ?: []; unset($m['akcje_json']); }
  return $r;
}
function harm_liczniki(PDO $pdo): array {
  $c = fn($sql) => (int)$pdo->query($sql)->fetchColumn();
  return ['pytania' => $c("SELECT COUNT(*) FROM harm_pytania WHERE status='otwarte' AND ref_dostawa IS NULL"),
    'do_zatwierdzenia' => count(harm_do_zatwierdzenia($pdo)),
    'do_przypisania' => $c("SELECT COUNT(*) FROM harm_dostawy WHERE przypisanie='do_przypisania'"),
    'dostawy_7dni' => $c("SELECT COUNT(*) FROM harm_dostawy WHERE termin_dostawy BETWEEN CURDATE() AND CURDATE() + INTERVAL 7 DAY AND status NOT IN ('dostarczone','anulowane')"),
    'montaze_7dni' => $c("SELECT COUNT(*) FROM orders WHERE COALESCE(is_deleted,0)=0 AND COALESCE(is_finished,0)=0 AND COALESCE(install_date_new, install_date) BETWEEN CURDATE() AND CURDATE() + INTERVAL 7 DAY"),
    'etapy_dzis' => $c("SELECT COUNT(*) FROM harm_etapy WHERE CURDATE() BETWEEN COALESCE(plan_od,plan_do) AND COALESCE(plan_do,plan_od) AND status<>'zrobiony'"),
    'koszt_api' => harm_koszty($pdo),
    'raporty_dzis' => $c("SELECT COUNT(*) FROM harm_raporty WHERE dzien=CURDATE()"),
    'do_dorobienia' => $c("SELECT COUNT(*) FROM harm_do_dorobienia WHERE stan='nowe'")];
}
function harm_pracuje(PDO $pdo): ?array {
  $p = json_decode((string)harm_stan($pdo, 'pracuje', ''), true);
  return ($p && strtotime($p['od']) > time() - 300) ? $p : null;
}
/** Zapis akcji w wiadomości AI (stan karty „Zatwierdź”). */
function harm_akcja(PDO $pdo, int $msgId, int $idx): array {
  $st = $pdo->prepare("SELECT akcje_json FROM harm_czat WHERE id=? AND rola='ai'"); $st->execute([$msgId]);
  $akcje = json_decode((string)$st->fetchColumn(), true) ?: [];
  if (!isset($akcje[$idx])) json_err('not_found', 404, ['details' => 'Nie ma takiej propozycji.']);
  return $akcje;
}
function harm_akcja_zapisz(PDO $pdo, int $msgId, array $akcje): void {
  $pdo->prepare('UPDATE harm_czat SET akcje_json=? WHERE id=?')->execute([json_encode($akcje, JSON_UNESCAPED_UNICODE), $msgId]);
}
/** Maile z zamowienia@ do przypisania – czytelny opis i kandydaci od AI (z pytania o ten mail). */
function harm_maile_do_przypisania(PDO $pdo): array {
  $o = [];
  $kand = []; foreach ($pdo->query("SELECT ref_dostawa, opcje_json FROM harm_pytania WHERE status='otwarte' AND ref_dostawa IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC) as $p) $kand[(int)$p['ref_dostawa']] = json_decode((string)$p['opcje_json'], true) ?: [];
  foreach (harm_dostawy_lista($pdo, ['tylko_do_przypisania' => 1]) as $d) {
    $k = [];
    foreach ($kand[(int)$d['dostawa_id']] ?? [] as $op) if (preg_match('/^#(\d+)\s*(.*)$/u', $op, $m)) $k[] = ['id' => (int)$m[1], 'nazwa' => trim($m[2]) ?: harm_klient($pdo, (int)$m[1])];
    $o[] = ['id' => (int)$d['dostawa_id'], 'co' => harm_skrot($d['co'], 220), 'dostawca' => $d['dostawca'], 'termin' => $d['termin_dostawy'] ? harm_dzien_krotki($d['termin_dostawy']) : '',
      'status' => HARM_DOSTAWA_STATUS[$d['status']] ?? $d['status'], 'mail_temat' => $d['mail_temat'], 'mail_od' => harm_skrot(preg_replace('/\s*<[^>]*>/', '', (string)$d['mail_od']), 60),
      'mail_data' => $d['mail_data'], 'folder' => $d['mail_folder'], 'kandydaci' => $k];
  }
  return $o;
}
function harm_wpis_panelu(PDO $pdo, array $me, string $t): void {   // ślad w dzienniku zmian zamiast wpisu w czacie (decyzja Kamila 22.12)
  harm_zmiana_zapisz($pdo, $me, 'panel', 'panel', $t);
}

/** Odpowiada przeglądarce od razu, a AI pracuje dalej w tle (przeglądarka odpytuje „stan”). */
function harm_ai_w_tle(PDO $pdo, array $me, array $odp): void {
  if (harm_pracuje($pdo)) json_ok($odp + ['w_kolejce' => true]);   // AI już odpowiada – weźmie nowe wiadomości w następnej rundzie
  harm_stan_zapisz($pdo, 'pracuje', json_encode(['od' => date('c'), 'kto' => $me['full_name']], JSON_UNESCAPED_UNICODE));
  ignore_user_abort(true); set_time_limit(290);
  http_response_code(200); header('Content-Type: application/json; charset=utf-8'); echo json_encode($odp);
  if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
  $osoba = $me;
  for ($runda = 0; $runda < 3; $runda++) {
    $ostatniUser = (int)$pdo->query("SELECT COALESCE(MAX(id),0) FROM harm_czat WHERE rola='user'")->fetchColumn();
    try { harm_odpowiedz($pdo, $osoba); }
    catch (Throwable $e) {
      if (!($e instanceof HarmBlad)) error_log('[panel] harmonogram czat: ' . $e->getMessage());
      $pdo->prepare("INSERT INTO harm_czat(user_id,autor,rola,tresc,utworzono) VALUES(NULL,'Panel','system',?,NOW())")
        ->execute(['⚠ AI nie odpowiedziało: ' . ($e instanceof HarmBlad || $e instanceof McpBlad ? $e->getMessage() : 'błąd panelu – spróbuj jeszcze raz.')]);
      break;
    }
    $nowy = $pdo->query("SELECT user_id FROM harm_czat WHERE rola='user' AND id > {$ostatniUser} ORDER BY id DESC LIMIT 1")->fetchColumn();
    if (!$nowy) break;
    $osoba = harm_uzytkownik($pdo, (int)$nowy) ?: $me;   // ktoś dopisał w trakcie – odpowiedz i jemu
  }
  harm_stan_zapisz($pdo, 'pracuje', '');
  exit;
}

try {
  // ── odczyt ──
  if ($akcja === 'stan') {
    $w = harm_widok($pdo);
    json_ok(['ok' => true, 'ja' => ['id' => (int)$me['id'], 'imie' => $me['full_name'], 'zatwierdza' => harm_moze_zatwierdzac($me)], 'wiadomosci' => harm_wiadomosci($pdo, (int)($_GET['od'] ?? 0)),
      'pracuje' => harm_pracuje($pdo), 'pytania' => harm_pytania_otwarte($pdo), 'liczniki' => harm_liczniki($pdo), 'widok' => $w,
      'etapy' => HARM_ETAPY, 'nazwy_licznikow' => HARM_LICZNIKI, 'klucz_api' => envv('ANTHROPIC_API_KEY', '') !== '']);
  }
  if ($akcja === 'dane') {
    $od = harm_data((string)($_GET['od'] ?? date('Y-m-d', strtotime('monday this week'))), 'od');
    $do = harm_data((string)($_GET['do'] ?? date('Y-m-d', strtotime($od . ' +6 day'))), 'do');
    if ((strtotime($do) - strtotime($od)) / 86400 > 190) json_err('bad_request', 422, ['details' => 'Zakres najwyżej pół roku.']);
    $osoby = $pdo->query("SELECT u.id, u.full_name, r.name rola FROM users u LEFT JOIN roles r ON r.id=u.role_id WHERE COALESCE(u.is_active,1)=1 ORDER BY u.full_name")->fetchAll(PDO::FETCH_ASSOC);
    $ekipy = [];
    foreach ($pdo->query("SELECT c.id, c.name, c.color, GROUP_CONCAT(m.user_id) czlonkowie FROM crews c LEFT JOIN crew_members m ON m.crew_id=c.id WHERE COALESCE(c.is_active,1)=1 GROUP BY c.id ORDER BY c.sort_order, c.id")->fetchAll(PDO::FETCH_ASSOC) as $e)
      $ekipy[] = ['id' => (int)$e['id'], 'nazwa' => $e['name'], 'kolor' => $e['color'], 'czlonkowie' => array_map('intval', array_filter(explode(',', (string)$e['czlonkowie'])))];
    $st = $pdo->prepare("SELECT w.id, DATE_FORMAT(w.work_date,'%Y-%m-%d') data, w.user_id, w.order_id, w.work_mode tryb, COALESCE(w.work_percent,100) procent, w.note,
        TRIM(CONCAT(COALESCE(o.client_first_name,''),' ',COALESCE(o.client_last_name,''))) klient, o.install_city miasto
      FROM work_schedule_entries w LEFT JOIN orders o ON o.id=w.order_id WHERE w.work_date BETWEEN ? AND ? ORDER BY w.work_date, w.user_id");
    $st->execute([$od, $do]); $grafik = $st->fetchAll(PDO::FETCH_ASSOC);
    $etapy = harm_etapy_lista($pdo, ['od' => $od, 'do' => $do]);
    $dostawy = harm_dostawy_lista($pdo, ['od' => $od, 'do' => $do]);
    $st = $pdo->prepare("SELECT o.id, TRIM(CONCAT(COALESCE(o.client_first_name,''),' ',COALESCE(o.client_last_name,''))) klient, o.install_city miasto, o.item_description przedmiot,
        s.name status, s.color status_kolor, DATE_FORMAT(COALESCE(o.install_date_new,o.install_date),'%Y-%m-%d') montaz, DATE_FORMAT(o.measure_due_date,'%Y-%m-%d') pomiar,
        u.full_name rozpisuje
      FROM orders o LEFT JOIN order_statuses s ON s.id=o.status_id LEFT JOIN users u ON u.id=o.scheduler_id
      WHERE COALESCE(o.is_deleted,0)=0 AND COALESCE(o.is_finished,0)=0 AND (COALESCE(o.install_date_new,o.install_date) BETWEEN ? AND ? OR o.id IN (SELECT order_id FROM harm_etapy WHERE COALESCE(plan_do,plan_od,fakt_do) >= ? AND COALESCE(plan_od,plan_do,fakt_od) <= ?))
      ORDER BY COALESCE(o.install_date_new,o.install_date), o.id LIMIT 400");
    $st->execute([$od, $do, $od, $do]); $zam = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($zam as &$z) $z['przedmiot'] = mb_substr((string)$z['przedmiot'], 0, 120);
    unset($z);
    $tyg = max(1, min(12, (int)($_GET['tygodni'] ?? 4)));
    json_ok(['ok' => true, 'od' => $od, 'do' => $do, 'osoby' => $osoby, 'ekipy' => $ekipy, 'grafik' => $grafik, 'etapy' => $etapy, 'dostawy' => $dostawy, 'zamowienia' => $zam,
      'obciazenie' => harm_obciazenie($pdo, $tyg, max(4, min(16, (int)($_GET['godzin_dzien'] ?? 8))))]);
  }
  if ($akcja === 'karty') json_ok(['ok' => true, 'ja' => ['id' => (int)$me['id'], 'imie' => $me['full_name'], 'zatwierdza' => harm_moze_zatwierdzac($me)],
    'pytania' => array_values(array_filter(harm_pytania_otwarte($pdo), fn($p) => !$p['ref_dostawa'])), 'maile' => harm_maile_do_przypisania($pdo), 'do_zatwierdzenia' => harm_do_zatwierdzenia($pdo)]);
  if ($akcja === 'dziennik') json_ok(['ok' => true, 'zmiany' => harm_zmiany_lista($pdo, ['kto' => $_GET['kto'] ?? null, 'zlecenie' => $_GET['zlecenie'] ?? null, 'dzien' => $_GET['dzien'] ?? null, 'zrodlo' => $_GET['zrodlo'] ?? null, 'limit' => 300]),
    'osoby' => array_map(fn($i) => ['id' => $i, 'imie' => (harm_uzytkownik($pdo, $i)['full_name'] ?? '#' . $i)], harm_dozwoleni()), 'zrodla' => HARM_ZRODLA]);
  if ($akcja === 'ustalenia') json_ok(['ok' => true, 'ustalenia' => harm_ustalenia_lista($pdo, !empty($_GET['wszystkie']), 300)]);
  // ── WhatsApp od monterów ──
  if ($akcja === 'raporty') json_ok(['ok' => true, 'raporty' => wa_raporty($pdo, ['dzien' => $_GET['dzien'] ?? null, 'zlecenie' => $_GET['zlecenie'] ?? null, 'niesprawdzone' => !empty($_GET['niesprawdzone']), 'od' => $_GET['od'] ?? null, 'limit' => 150])]);
  if ($akcja === 'do_dorobienia') json_ok(['ok' => true, 'pozycje' => wa_do_dorobienia($pdo, ['wszystkie' => !empty($_GET['wszystkie']), 'zlecenie' => $_GET['zlecenie'] ?? null]), 'stany' => WA_DOROBIENIE_STAN]);
  if ($akcja === 'wa_numery') json_ok(['ok' => true] + wa_numery($pdo) + ['jezyki' => WA_JEZYKI, 'skonfigurowany' => envv('WHATSAPP_TOKEN', '') !== '',
    'pracownicy' => $pdo->query("SELECT id, full_name FROM users WHERE is_active=1 ORDER BY full_name")->fetchAll(PDO::FETCH_ASSOC)]);
  if ($akcja === 'wa_rozmowa') json_ok(['ok' => true, 'wiadomosci' => wa_rozmowa($pdo, (string)($_GET['telefon'] ?? '')), 'okno' => wa_okno_otwarte($pdo, wa_tel((string)($_GET['telefon'] ?? '')))]);
  if ($akcja === 'wa_plik') {   // zdjęcie / nagranie z WhatsApp (pliki prywatne, poza stroną)
    $st = $pdo->prepare('SELECT plik, mime FROM wa_wiadomosci WHERE id=?'); $st->execute([(int)($_GET['id'] ?? 0)]); $f = $st->fetch(PDO::FETCH_ASSOC);
    $sc = $f && $f['plik'] ? realpath(wa_katalog() . '/' . $f['plik']) : false;
    if (!$sc || !str_starts_with($sc, realpath(wa_katalog()) . '/')) json_err('not_found', 404);
    header_remove('Content-Type'); header('Content-Type: ' . (preg_match('#^[\w.+-]+/[\w.+-]+$#', strtok((string)$f['mime'], ';')) ? strtok((string)$f['mime'], ';') : 'application/octet-stream'));
    header('Content-Length: ' . filesize($sc)); header('Cache-Control: private, max-age=86400'); header('Content-Disposition: inline; filename="' . basename($sc) . '"');
    readfile($sc); exit;
  }
  if ($akcja === 'zamowienia_szukaj') {
    $q = trim((string)($_GET['q'] ?? '')); if (mb_strlen($q) < 2) json_ok(['ok' => true, 'zamowienia' => []]);
    $r = mcp_t_zamowienia($pdo, ['szukaj' => $q, 'limit' => 12, 'tylko_aktywne' => empty($_GET['wszystkie'])]);
    json_ok(['ok' => true, 'zamowienia' => array_map(fn($z) => ['id' => (int)$z['id'], 'klient' => $z['klient'] ?? '', 'miasto' => $z['miasto'] ?? '', 'przedmiot' => mb_substr((string)($z['przedmiot'] ?? ''), 0, 80), 'status' => $z['status'] ?? ''], $r['zamowienia'] ?? $r)]);
  }
  if ($akcja === 'dostawy') json_ok(['ok' => true, 'dostawy' => harm_dostawy_lista($pdo, ['tylko_do_przypisania' => !empty($_GET['do_przypisania'])])]);
  if ($akcja === 'koszty') json_ok(['ok' => true, 'koszty' => harm_koszty($pdo), 'tekst' => harm_koszty_tekst(harm_koszty($pdo))]);

  if (!$post) json_err('method_not_allowed', 405);

  // ── czat ──
  if ($akcja === 'wyslij') {
    $t = trim((string)($body['tresc'] ?? ''));
    if ($t === '' || mb_strlen($t) > 6000) json_err('bad_request', 422, ['details' => 'Wpisz wiadomość (do 6000 znaków).']);
    if (envv('ANTHROPIC_API_KEY', '') === '') json_err('bad_request', 422, ['details' => 'Brak klucza Claude API.']);
    $pdo->prepare("INSERT INTO harm_czat(user_id,autor,rola,tresc,utworzono) VALUES(?,?,'user',?,NOW())")->execute([(int)$me['id'], $me['full_name'], $t]);
    $id = (int)$pdo->lastInsertId();
    harm_ai_w_tle($pdo, $me, ['ok' => true, 'id' => $id]);
  }

  // ── propozycje: zatwierdź / odrzuć / cofnij ──
  if (in_array($akcja, ['zatwierdz', 'odrzuc', 'cofnij'], true)) {
    $msgId = (int)($body['msg_id'] ?? 0); $idx = (int)($body['idx'] ?? -1);
    $akcje = harm_akcja($pdo, $msgId, $idx); $a = $akcje[$idx]; $kto = harm_imie($me);
    if (in_array($akcja, ['zatwierdz', 'odrzuc'], true) && !empty($a['czeka_na']) && !harm_moze_zatwierdzac($me))
      json_err('forbidden', 403, ['details' => 'Tę zmianę zatwierdza Kamil.']);
    if ($akcja !== 'cofnij' && in_array($a['typ'], ['mcp', 'harm'], true)) {   // decyzje – jedna ścieżka z dziennikiem (tylko Kamil)
      $r = harm_decyzja($pdo, $me, 'propozycja', $msgId . ':' . $idx, $akcja === 'zatwierdz', '', 'panel');
      json_ok(['ok' => true]);
    }
    if ($akcja === 'cofnij' && in_array($a['typ'], ['mcp', 'harm'], true) && ($a['stan'] ?? '') === 'zatwierdzona') {
      $st = $pdo->prepare("SELECT id FROM harm_zmiany WHERE ref_typ=? AND ref=? AND cofnieto IS NULL ORDER BY id DESC LIMIT 1");
      $st->execute([$a['typ'], (string)($a['typ'] === 'mcp' ? ($a['paczka'] ?? '') : $a['kod'])]); $wpis = (int)$st->fetchColumn();
      if ($wpis) { $w = harm_zmiana_cofnij($pdo, $me, $wpis, 'panel'); $akcje[$idx]['stan'] = 'cofnięta'; $akcje[$idx]['kto'] = $kto; harm_akcja_zapisz($pdo, $msgId, $akcje); json_ok(['ok' => true]); }
    }
    if ($akcja === 'zatwierdz') {
      if (!empty($a['stan'])) json_err('bad_request', 422, ['details' => 'Ta propozycja jest już ' . $a['stan'] . '.']);
      if ($a['typ'] === 'mcp') {
        $tworca = harm_uzytkownik($pdo, (int)$a['user_id']);   // podgląd konektora należy do osoby, której wiadomość go wywołała
        if (!empty($a['narzedzie'])) { $pod = mcp_wywolaj($pdo, $tworca, $a['narzedzie'], (array)($a['args'] ?? [])); $a['kod'] = $pod['kod'] ?? $a['kod']; }   // kod konektora ważny 30 min – świeży podgląd
        $w = mcp_t_zatwierdz($pdo, $tworca, ['kod' => $a['kod']]); $akcje[$idx]['paczka'] = (int)$w['paczka']; $akcje[$idx]['kod'] = $a['kod'];
      } elseif ($a['typ'] === 'harm') harm_zatwierdz($pdo, $me, $a['kod']);
      else json_err('bad_request', 422, ['details' => 'Tej pozycji nie zatwierdza się.']);
      $akcje[$idx]['stan'] = 'zatwierdzona'; $akcje[$idx]['kto'] = $kto; $akcje[$idx]['kiedy'] = date('Y-m-d H:i');
      harm_akcja_zapisz($pdo, $msgId, $akcje);
      harm_dziennik($pdo, $me, 'zatwierdz', 'Zatwierdzono: ' . $a['opis'], $a);
      harm_wpis_panelu($pdo, $me, "✔ {$kto} zatwierdził(a): {$a['opis']}");
      json_ok(['ok' => true]);
    }
    if ($akcja === 'odrzuc') {
      if (!empty($a['stan'])) json_err('bad_request', 422, ['details' => 'Ta propozycja jest już ' . $a['stan'] . '.']);
      if ($a['typ'] === 'harm') $pdo->prepare("UPDATE harm_propozycje SET stan='odrzucona' WHERE kod=? AND stan='podglad'")->execute([$a['kod']]);
      $akcje[$idx]['stan'] = 'odrzucona'; $akcje[$idx]['kto'] = $kto; harm_akcja_zapisz($pdo, $msgId, $akcje);
      harm_wpis_panelu($pdo, $me, "✘ {$kto} odrzucił(a): {$a['opis']}");
      json_ok(['ok' => true]);
    }
    // cofnij
    if ($a['typ'] === 'widok') { harm_widok_cofnij($pdo, $me); }
    elseif (($a['stan'] ?? '') !== 'zatwierdzona') json_err('bad_request', 422, ['details' => 'Cofnąć można tylko zatwierdzoną propozycję.']);
    elseif ($a['typ'] === 'mcp') { $w = mcp_t_cofnij($pdo, $me, ['paczka' => (int)$a['paczka']]); }
    elseif ($a['typ'] === 'harm') harm_cofnij($pdo, $me, $a['kod']);
    $akcje[$idx]['stan'] = 'cofnięta'; $akcje[$idx]['kto'] = $kto; harm_akcja_zapisz($pdo, $msgId, $akcje);
    harm_dziennik($pdo, $me, 'cofnij', 'Cofnięto: ' . $a['opis'], $a);
    harm_wpis_panelu($pdo, $me, "↶ {$kto} cofnął/cofnęła: {$a['opis']}" . (!empty($w['pominiete']) ? ' (pominięto: ' . implode('; ', (array)$w['pominiete']) . ')' : ''));
    json_ok(['ok' => true]);
  }

  // ── pytania od AI ──
  if ($akcja === 'pytanie_odpowiedz') {
    $st = $pdo->prepare("SELECT * FROM harm_pytania WHERE id=? AND status='otwarte'"); $st->execute([(int)($body['id'] ?? 0)]); $p = $st->fetch(PDO::FETCH_ASSOC);
    if (!$p) json_err('not_found', 404, ['details' => 'Pytanie jest już zamknięte.']);
    $odp = mb_substr(trim((string)($body['odpowiedz'] ?? '')), 0, 1000); if ($odp === '') json_err('bad_request', 422, ['details' => 'Pusta odpowiedź.']);
    $pdo->beginTransaction();
    $pdo->prepare("UPDATE harm_pytania SET status='odpowiedziane', odpowiedz=?, odpowiedzial=?, odpowiedziano=NOW() WHERE id=?")->execute([$odp, (int)$me['id'], (int)$p['id']]);
    $zrobione = '';
    if ($p['ref_dostawa']) {   // pytanie o przypisanie maila z zamowienia@ – kliknięcie człowieka to decyzja, zapis od razu
      if (preg_match('/^#(\d+)\b/', $odp, $m)) { $zam = mcp_zamowienie($pdo, (int)$m[1]);
        $pdo->prepare("UPDATE harm_dostawy SET order_id=?, przypisanie='reczne', zmieniono=NOW() WHERE id=?")->execute([(int)$m[1], (int)$p['ref_dostawa']]); $zrobione = " → dostawa przypisana do #{$m[1]} {$zam['klient']}"; }
      elseif (mb_stripos($odp, 'nie dotyczy') !== false) { $pdo->prepare("UPDATE harm_dostawy SET order_id=NULL, przypisanie='nie_dotyczy', zmieniono=NOW() WHERE id=?")->execute([(int)$p['ref_dostawa']]); $zrobione = ' → oznaczono: nie dotyczy zlecenia'; }
    }
    $pdo->commit();
    harm_dziennik($pdo, $me, 'pytanie', 'Odpowiedź na pytanie #' . $p['id'] . ': ' . $odp . $zrobione);
    $pdo->prepare("INSERT INTO harm_czat(user_id,autor,rola,tresc,utworzono) VALUES(?,?,'user',?,NOW())")->execute([(int)$me['id'], $me['full_name'], "Odpowiedź na pytanie „" . mb_substr($p['tresc'], 0, 300) . "”: {$odp}{$zrobione}"]);
    if ($zrobione) json_ok(['ok' => true]);
    harm_ai_w_tle($pdo, $me, ['ok' => true]);   // zwykłe pytanie – AI odnosi się do odpowiedzi
  }
  if ($akcja === 'dostawa_przypisz') {   // kliknięcie człowieka w karcie „Maile do przypisania” – zapis od razu, bez AI (bez kosztów)
    $id = (int)($body['id'] ?? 0); $oid = (int)($body['zamowienie_id'] ?? 0);
    $st = $pdo->prepare("SELECT * FROM harm_dostawy WHERE id=?"); $st->execute([$id]); $d = $st->fetch(PDO::FETCH_ASSOC);
    if (!$d) json_err('not_found', 404, ['details' => 'Nie ma takiego maila/dostawy.']);
    if ($oid) mcp_zamowienie($pdo, $oid);
    $pdo->beginTransaction();
    $pdo->prepare("UPDATE harm_dostawy SET order_id=?, przypisanie=?, zmieniono=NOW() WHERE id=?")->execute([$oid ?: null, $oid ? 'reczne' : 'nie_dotyczy', $id]);
    $pdo->prepare("UPDATE harm_pytania SET status='odpowiedziane', odpowiedz=?, odpowiedzial=?, odpowiedziano=NOW() WHERE status='otwarte' AND ref_dostawa=?")
      ->execute([$oid ? harm_klient($pdo, $oid) : 'nie dotyczy zlecenia', (int)$me['id'], $id]);
    $pdo->commit();
    harm_zmiana_zapisz($pdo, $me, 'panel', 'dostawy', 'Przypisanie maila z zamowienia@', [harm_dostawa_opis($pdo, ['order_id' => $oid ?: null, 'przypisanie' => $oid ? 'reczne' : 'nie_dotyczy'] + $d, $d)],
      'dostawa', $id, $oid ? [$oid] : [], ['order_id' => $d['order_id'], 'przypisanie' => $d['przypisanie']]);
    json_ok(['ok' => true]);
  }
  if ($akcja === 'decyzja' || $akcja === 'zlecenie_decyzja') {
    $rodz = (string)($body['rodzaj'] ?? 'zmiana'); $tak = ($body['decyzja'] ?? '') === 'tak'; $kom = trim((string)($body['komentarz'] ?? ''));
    $r = harm_decyzja($pdo, $me, $rodz, (string)($body['id'] ?? ''), $tak, $kom, 'panel');
    if (!empty($r['ai'])) {   // zaakceptowana sugestia – AI panelu ją wykonuje
      $pdo->prepare("INSERT INTO harm_czat(user_id,autor,rola,tresc,utworzono) VALUES(?,?,'user',?,NOW())")->execute([(int)$me['id'], $me['full_name'], "✔ Akceptuję sugestię „{$r['opis']}”" . ($kom ? ". {$kom}" : '.') . ' Wykonaj ją.']);
      harm_ai_w_tle($pdo, $me, ['ok' => true, 'ai' => true]);
    }
    json_ok(['ok' => true]);
  }
  if ($akcja === 'raport_sprawdzony') { $pdo->prepare('UPDATE harm_raporty SET sprawdzil=?, sprawdzono=NOW() WHERE id=?')->execute([$me['full_name'], (int)($body['id'] ?? 0)]); json_ok(['ok' => true]); }
  if ($akcja === 'raport_zlecenie') {   // poprawka zlecenia raportu (gdy AI źle dopasowało)
    $rid = (int)($body['id'] ?? 0); $oid = (int)($body['zamowienie_id'] ?? 0) ?: null; if ($oid) mcp_zamowienie($pdo, $oid);
    $pdo->prepare('UPDATE harm_raporty SET order_id=?, zlecenie_pewne=1, zmieniono=NOW() WHERE id=?')->execute([$oid, $rid]);
    $pdo->prepare("UPDATE harm_do_dorobienia SET order_id=? WHERE raport_id=? AND stan='nowe'")->execute([$oid, $rid]);
    harm_zmiana_zapisz($pdo, $me, 'panel', 'raport', 'Raport z WhatsApp przypisany do: ' . ($oid ? harm_klient($pdo, $oid) : 'brak zlecenia'), [], null, null, $oid ? [$oid] : []);
    json_ok(['ok' => true]);
  }
  if ($akcja === 'dorobienie_zmien') json_ok(wa_dorobienie_zmien($pdo, $me, (int)($body['id'] ?? 0), array_intersect_key($body, array_flip(['stan', 'zamowienie_id', 'co', 'opis', 'ilosc', 'pilne', 'correction_id'])), 'panel'));
  if ($akcja === 'wa_numer_zapisz') { wa_numer_zapisz($pdo, $me, $body); json_ok(['ok' => true]); }
  if ($akcja === 'wa_napisz') json_ok(wa_napisz($pdo, $me, (string)($body['telefon'] ?? ''), (string)($body['tekst'] ?? ''), 'panel'));
  if ($akcja === 'dziennik_cofnij') json_ok(harm_zmiana_cofnij($pdo, $me, (int)($body['id'] ?? 0), 'panel') + ['ok' => true]);
  if ($akcja === 'ustalenie_dodaj') json_ok(['ok' => true, 'id' => harm_ustalenie_dodaj($pdo, $me, (string)($body['tresc'] ?? ''), (int)($body['zamowienie_id'] ?? 0) ?: null, 'panel')]);
  if ($akcja === 'ustalenie_nieaktualne') { harm_ustalenie_nieaktualne($pdo, $me, (int)($body['id'] ?? 0)); json_ok(['ok' => true]); }
  if ($akcja === 'pytanie_anuluj') {
    $pdo->prepare("UPDATE harm_pytania SET status='anulowane', odpowiedzial=?, odpowiedziano=NOW() WHERE id=? AND status='otwarte'")->execute([(int)$me['id'], (int)($body['id'] ?? 0)]);
    json_ok(['ok' => true]);
  }
  if ($akcja === 'widok_cofnij') { $v = harm_widok_cofnij($pdo, $me); harm_wpis_panelu($pdo, $me, '↶ ' . harm_imie($me) . ' przywrócił(a) poprzedni wygląd zakładki.'); json_ok(['ok' => true, 'wersja' => $v]); }
  if ($akcja === 'pula') {
    $usd = round((float)($body['usd'] ?? 0), 2); if ($usd < 1 || $usd > 100000) json_err('bad_request', 422, ['details' => 'Pula w USD (1–100000).']);
    harm_stan_zapisz($pdo, 'pula_usd', (string)$usd); harm_dziennik($pdo, $me, 'pula', 'Miesięczna pula API: ' . $usd . ' USD');
    json_ok(['ok' => true]);
  }
  json_err('bad_request', 400, ['details' => 'Nieznana akcja.']);
} catch (HarmBlad | McpBlad | WaBlad $e) {
  if ($pdo->inTransaction()) $pdo->rollBack();
  json_err('bad_request', 422, ['details' => $e->getMessage()]);
} catch (Throwable $e) {
  if ($pdo->inTransaction()) $pdo->rollBack();
  json_err('server_error', 500, ['details' => $e->getMessage()]);
}
