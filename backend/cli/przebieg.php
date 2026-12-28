<?php
// Przebieg zleceń – zadania w tle (cron, konto panel):
//   biezace  – co 10 min: analiza nowo wgranych umów (AI), łączenie maili-dostaw z pozycjami materiałów, uzupełnianie kolejek stanowisk, pilne alerty
//   poranek  – 7:00 pn–sb: „Moje na dziś” mailem (Daniel, Dominika, technolodzy, podpisujący); w piątek dodatkowo podsumowanie tygodnia dla Kamila i Daniela
//   [--proba] – tylko pokazuje, co by wysłał / zrobił
if (PHP_SAPI !== 'cli') exit;
$_SERVER['REQUEST_METHOD'] = 'CLI';
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../lib/przebieg.php';
require_once __DIR__ . '/../lib/harm_poczta.php';
require_once __DIR__ . '/../lib/przeb_cnc.php';

$tryb = $argv[1] ?? 'biezace'; $proba = in_array('--proba', $argv, true);
$pdo = db(); harm_schemat($pdo); przeb_schemat($pdo);
$log = fn($t) => print(date('Y-m-d H:i:s') . " przebieg $tryb: $t\n");

if ($tryb === 'biezace') {
  // 0) plan cięcia z pliku CNC Bartka (co ~15 min): planowany dzień cięcia, „pocięte”, kolejka CNC
  if (!$proba) { try { $s = przeb_cnc_odswiez($pdo); if (empty($s['pominieto'])) $log('CNC: ' . json_encode($s)); } catch (Throwable $e) { $log('CNC: ' . $e->getMessage()); } }
  // 1) nowe umowy → analiza AI (tylko pliki wgrane po włączeniu modułu; najwyżej 2 na przebieg)
  $od = harm_stan($pdo, 'przeb_umowy_od', '');
  if ($od === '') { harm_stan_zapisz($pdo, 'przeb_umowy_od', date('Y-m-d H:i:s')); $od = date('Y-m-d H:i:s'); }
  $st = $pdo->prepare("SELECT f.order_id, MAX(f.uploaded_at) ost FROM order_files f JOIN orders o ON o.id=f.order_id
    WHERE f.uploaded_at > ? AND f.uploaded_at < NOW() - INTERVAL 3 MINUTE AND LOWER(f.filename) REGEXP 'umow' AND LOWER(f.filename) REGEXP '\\\\.(pdf|jpe?g|png)$'
      AND COALESCE(o.is_deleted,0)=0 GROUP BY f.order_id");
  $st->execute([$od]);
  $n = 0;
  foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $a = $pdo->prepare('SELECT COUNT(*) FROM przeb_analizy WHERE order_id=? AND kiedy >= ?'); $a->execute([$r['order_id'], $r['ost']]);
    if ((int)$a->fetchColumn() || $n >= 2) continue;
    if ($proba) { $log('analiza umowy – zlecenie ' . $r['order_id']); $n++; continue; }
    try { $w = przeb_analizuj_umowe($pdo, (int)$r['order_id'], null); $log('umowa zlecenia ' . $r['order_id'] . ': ' . count($w['wynik']['pytania']) . ' pytań, ' . $w['usd'] . ' USD'); }
    catch (Throwable $e) { $log('umowa zlecenia ' . $r['order_id'] . ' – błąd: ' . $e->getMessage()); }
    $n++;
  }
  // 2) maile-dostawy → pozycje materiałów
  if (!$proba) { $d = przeb_dopasuj_dostawy($pdo); if ($d) $log("połączono $d dostaw z pozycjami materiałów"); }
  // 3) kolejki stanowisk
  if (!$proba) { $k = przeb_kolejki_uzupelnij($pdo); if ($k) $log("dodano $k pozycji do kolejek stanowisk"); }
  // 4) pilne alerty (każdy najwyżej raz)
  $adm = ['id' => 1, 'role_id' => 999];
  foreach (przeb_tablica($pdo, $adm, 10) as $z) {
    if (!$z['montaz'] || $z['montaz'] < przeb_dzis()) continue;
    // pilne alerty tylko dla zleceń prowadzonych w nowym systemie (lista materiałów albo kolejka stanowiska) – starsze bez odhaczeń dałyby fałszywe alarmy
    $nowy = (int)$pdo->query('SELECT (SELECT COUNT(*) FROM przeb_materialy WHERE szkic=0 AND order_id=' . (int)$z['id'] . ') + (SELECT COUNT(*) FROM przeb_kolejka WHERE start_at IS NOT NULL AND order_id=' . (int)$z['id'] . ')')->fetchColumn();
    if (!$nowy) continue;
    $dni = przeb_dni(przeb_dzis(), $z['montaz']);
    $lnk = przeb_link_karty($z['id']); $kl = htmlspecialchars($z['klient'] . ($z['miasto'] ? ', ' . $z['miasto'] : ''));
    if ($dni <= 7 && in_array($z['kroki']['dostawa']['stan'], ['late', 'due', 'w_toku'], true) && $z['kroki']['ciecie']['stan'] !== 'ok') {
      $t = "Montaż za $dni dni, a materiał nie dotarł – " . $z['klient'];
      if ($proba) $log($t); else przeb_alert($pdo, 'dostawa7-' . $z['id'] . '-' . $z['montaz'], [2, 3], $t, "<p>Zlecenie <b>$kl</b>, montaż " . przeb_krotko($z['montaz']) . ". Nie wszystkie pozycje materiałów są dostarczone, a płyty nie są pocięte.</p>$lnk");
    }
    foreach (['oklejanie', 'lakiernia'] as $k) {
      $s = $z['kroki'][$k]; if (!$s['termin'] || in_array($s['stan'], ['ok', 'nd', 'w_toku'], true)) continue;
      if (przeb_dni(przeb_dzis(), $s['termin']) <= 2) {
        $t = PRZEB_KROKI[$k][0] . ' nie ruszyło, termin ' . przeb_krotko($s['termin']) . ' – ' . $z['klient'];
        if ($proba) $log($t); else przeb_alert($pdo, $k . '2-' . $z['id'] . '-' . $s['termin'], [2], $t, "<p>Zlecenie <b>$kl</b>, montaż " . przeb_krotko($z['montaz']) . '. ' . PRZEB_KROKI[$k][0] . ' powinno być skończone do ' . przeb_krotko($s['termin']) . " (M-7), a jeszcze się nie zaczęło.</p>$lnk");
      }
    }
  }
  exit;
}

if ($tryb === 'poranek') {
  foreach (przeb_pytania_przypomnij($pdo, $proba) as $w) $log('pytania z umów – przypomnienie → ' . $w);
  $listy = przeb_poranek($pdo);
  if ((int)date('N') === 5) {
    $p = przeb_piatek($pdo);
    foreach ([1, 2] as $u) $listy[$u] = isset($listy[$u]) ? [$listy[$u][0] . ' + podsumowanie tygodnia', '<h3>Tydzień w liczbach</h3>' . $p . $listy[$u][1]] : ['Tydzień w liczbach', $p];
  }
  // WhatsApp do osób odpowiedzialnych (każdy swoje), podsumowanie w mailu Kamila i Daniela
  require_once __DIR__ . '/../lib/whatsapp.php';
  try { $wa = wa_poranne_listy($pdo, $listy, $proba); } catch (Throwable $e) { $wa = ['BŁĄD: ' . $e->getMessage()]; }
  foreach ($wa as $w) $log('WhatsApp lista → ' . $w);
  if ($wa) { $pods = '<h3>Poranne listy na WhatsApp</h3><ul>' . implode('', array_map(fn($w) => '<li>' . htmlspecialchars($w) . '</li>', $wa)) . '</ul>';
    foreach ([1, 2] as $u) $listy[$u] = isset($listy[$u]) ? [$listy[$u][0], $listy[$u][1] . $pods] : ['Podsumowanie list na WhatsApp', $pods]; }
  $odb = json_decode((string)harm_stan($pdo, 'przeb_odbiorcy', ''), true);   // opcjonalnie: lista user_id, którzy dostają poranne maile
  foreach ($listy as $uid => [$tytul, $html]) {
    if (is_array($odb) && !in_array($uid, $odb, true)) continue;
    $u = harm_uzytkownik($pdo, (int)$uid); if (!$u || !$u['email'] || !(int)$u['is_active']) continue;
    $temat = 'Na dziś (' . przeb_krotko(przeb_dzis()) . '): ' . $tytul;
    $kierownik = in_array((int)$uid, harm_dozwoleni(), true);
    if ($proba) { $log('→ ' . $u['full_name'] . ': ' . $temat . ' [' . mb_strlen(strip_tags($html)) . ' zn.]'); continue; }
    $ok = @smtp_send($u['email'], envv('SMTP_FROM', 'powiadomienia@smartmeble.pl'), 'Panel – Przebieg zleceń', $temat, przeb_mail_html($temat, '<p>Dzień dobry, ' . htmlspecialchars(harm_imie($u)) . '!</p>' . $html . ($kierownik ? harm_mail_stopka_odpowiedzi() : '')), $kierownik ? harm_odpowiedzi_adres() : null);
    $log('→ ' . $u['full_name'] . ': ' . ($ok ? 'wysłano' : 'BŁĄD wysyłki'));
  }
  exit;
}
fwrite(STDERR, "Użycie: przebieg.php biezace|poranek [--proba]\n"); exit(1);
