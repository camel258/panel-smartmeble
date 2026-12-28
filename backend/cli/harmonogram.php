<?php
// Harmonogram AI – zadania w tle (cron /etc/cron.d/panel-smartmeble-harmonogram, konto panel):
//   php backend/cli/harmonogram.php poczta [--limit=40]   – co 5 min: nowe maile z zamowienia@ (tylko odczyt) → dostawy, pytania
//   php backend/cli/harmonogram.php raport [--pokaz]      – 7:00 w dni robocze: mail do Kamila i Daniela (dostawy, montaże, etapy, pytania, koszt API)
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$_SERVER['REQUEST_METHOD'] = 'GET';
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../lib/harm_poczta.php';

$tryb = $argv[1] ?? '';
$opcje = []; foreach (array_slice($argv, 2) as $a) if (preg_match('/^--([a-z]+)(?:=(.*))?$/', $a, $m)) $opcje[$m[1]] = $m[2] ?? true;
$lock = fopen(sys_get_temp_dir() . '/panel-harmonogram-' . preg_replace('/\W/', '', $tryb) . '.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) exit(0);
$pdo = db(); $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
harm_schemat($pdo);
$log = fn($t) => print(date('Y-m-d H:i:s') . " [$tryb] $t\n");

try {
  if ($tryb === 'poczta') {
    if (envv('IMAP_ZAMOWIENIA_HASLO', '') === '') { $log('brak hasła zamowienia@ – pomijam'); exit(0); }
    $s = harm_poczta_przebieg($pdo, max(1, min(200, (int)($opcje['limit'] ?? 40))));
    if ($s['nowe'] || $s['bledy']) $log(json_encode($s, JSON_UNESCAPED_UNICODE));
  } elseif ($tryb === 'raport') {
    $r = harm_raport_html($pdo);
    $do = array_values(array_filter(array_map(fn($i) => harm_uzytkownik($pdo, $i), harm_dozwoleni()), fn($u) => $u && $u['email'] && (int)$u['is_active'] === 1));
    $kosztyDla = array_map('intval', explode(',', (string)envv('HARMONOGRAM_KOSZTY_DLA', '1')));
    foreach ($do as $u) {
      $html = $r['html'] . (in_array((int)$u['id'], $kosztyDla, true) ? $r['koszty_html'] : '');
      if (!empty($opcje['pokaz'])) { echo "DO: {$u['email']}\nTEMAT: {$r['temat']}\n" . strip_tags(str_replace(['</li>', '</h3>', '</p>'], "\n", $html)) . "\n\n"; continue; }
      $ok = smtp_send($u['email'], envv('SMTP_FROM', 'powiadomienia@smartmeble.pl'), 'Panel – Harmonogram AI', $r['temat'], $html, harm_odpowiedzi_adres());
      $log(($ok ? 'wysłano' : 'BŁĄD wysyłki') . ' do ' . $u['email']);
    }
  } else { fwrite(STDERR, "Użycie: harmonogram.php poczta|raport\n"); exit(2); }
} catch (Throwable $e) { $log('BŁĄD: ' . $e->getMessage()); exit(1); }
