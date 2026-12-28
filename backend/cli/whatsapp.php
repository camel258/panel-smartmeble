<?php
// WhatsApp od monterów – zadania w tle (konto panel):
//   php backend/cli/whatsapp.php przetworz           – co minutę: pliki, nagrania → tekst (Whisper), raporty AI, odpowiedzi
//   php backend/cli/whatsapp.php przypomnij [--proba] – 18:00: przypomnienie o raporcie (montaż w grafiku, brak wiadomości)
//   php backend/cli/whatsapp.php szablony            – jednorazowo: zgłoszenie szablonów przypomnienia (pl, uk, en) do Meta
//   php backend/cli/whatsapp.php webhook             – jednorazowo: podpięcie adresu webhooka w aplikacji Meta i konta WhatsApp
//   php backend/cli/whatsapp.php stan                – numer, szablony, webhook (do sprawdzenia)
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$_SERVER['REQUEST_METHOD'] = 'GET';
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../lib/whatsapp.php';

$tryb = $argv[1] ?? '';
$opcje = []; foreach (array_slice($argv, 2) as $a) if (preg_match('/^--([a-z]+)(?:=(.*))?$/', $a, $m)) $opcje[$m[1]] = $m[2] ?? true;
$lock = fopen(sys_get_temp_dir() . '/panel-whatsapp-' . preg_replace('/\W/', '', $tryb) . '.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) exit(0);
$pdo = db(); $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
harm_schemat($pdo); wa_schemat($pdo);
$log = fn($t) => print(date('Y-m-d H:i:s') . " [wa $tryb] $t\n");
$waba = (string)envv('WHATSAPP_WABA_ID', '2382278412313388');

try {
  if (envv('WHATSAPP_TOKEN', '') === '') { if ($tryb !== 'przetworz') $log('brak tokenu WhatsApp'); exit(0); }
  if ($tryb === 'przetworz') {   // cron co minutę, a w środku sprawdzanie co 10 s – odpowiedź po ~30–60 s zamiast kilku minut
    $start = time();
    do { wa_przebieg($pdo, $log); if (time() - $start > 48) break; sleep(10); } while (time() - $start < 50);
  }
  elseif ($tryb === 'przypomnij') wa_przypomnij($pdo, $log, !empty($opcje['proba']));
  elseif ($tryb === 'szablony') {
    $istn = array_map(fn($t) => $t['name'] . '/' . $t['language'], wa_api('GET', "/{$waba}/message_templates?fields=name,language,status&limit=100")['data'] ?? []);
    foreach (WA_PRZYPOMNIENIE as $jez => $tekst) {
      $kod = ['pl' => 'pl', 'uk' => 'uk', 'en' => 'en'][$jez];
      if (in_array("przypomnienie_raportu/{$kod}", $istn, true)) { $log("szablon {$kod} już jest"); continue; }
      $r = wa_api('POST', "/{$waba}/message_templates", ['name' => 'przypomnienie_raportu', 'language' => $kod, 'category' => 'UTILITY',
        'components' => [['type' => 'BODY', 'text' => sprintf($tekst, '{{1}}', '{{2}}'), 'example' => ['body_text' => [['Marek', 'Kowalska, Gdynia']]]]]]);
      $log("szablon {$kod}: " . ($r['status'] ?? '?') . ' ' . ($r['category'] ?? ''));
    }
    // poranna lista dla osób odpowiedzialnych (28.12) – poza 24 h WhatsApp wymaga szablonu; szczegóły po odpowiedzi „lista”
    if (in_array('lista_na_dzis/pl', $istn, true)) $log('szablon lista_na_dzis już jest');
    else { $r = wa_api('POST', "/{$waba}/message_templates", ['name' => 'lista_na_dzis', 'language' => 'pl', 'category' => 'UTILITY',
      'components' => [['type' => 'BODY', 'text' => WA_LISTA_SZABLON, 'example' => ['body_text' => [['Dominika', '3 pozycje do zamówienia, 1 dostawa spóźniona']]]]]]);
      $log('szablon lista_na_dzis: ' . ($r['status'] ?? '?') . ' ' . ($r['category'] ?? '')); }
  } elseif ($tryb === 'webhook') {
    $tok = (string)envv('WHATSAPP_TOKEN', ''); $sekret = (string)envv('WHATSAPP_APP_SECRET', ''); $weryf = (string)envv('WHATSAPP_VERIFY_TOKEN', '');
    if ($sekret === '' || $weryf === '') throw new WaBlad('Brak WHATSAPP_APP_SECRET albo WHATSAPP_VERIFY_TOKEN w .env.');
    $dbg = wa_api('GET', '/debug_token?input_token=' . rawurlencode($tok));
    $app = (string)($dbg['data']['app_id'] ?? ''); if ($app === '') throw new WaBlad('Nie znam identyfikatora aplikacji.');
    $ch = curl_init(WA_API . "/{$app}/subscriptions");
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_POSTFIELDS => http_build_query([
      'object' => 'whatsapp_business_account', 'callback_url' => 'https://panel.smartmeble.pl/backend/api/whatsapp_webhook.php', 'verify_token' => $weryf,
      'fields' => 'messages', 'access_token' => $app . '|' . $sekret])]);
    $odp = curl_exec($ch); $log('aplikacja ' . $app . ' – adres webhooka: ' . $odp);
    $r = wa_api('POST', "/{$waba}/subscribed_apps"); $log('konto WhatsApp podpięte do aplikacji: ' . json_encode($r));
  } elseif ($tryb === 'stan') {
    echo json_encode(wa_api('GET', '/' . wa_telefon_id() . '?fields=display_phone_number,verified_name,name_status,quality_rating,messaging_limit_tier,platform_type,status'), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
    foreach (wa_api('GET', "/{$waba}/message_templates?fields=name,language,status,category&limit=100")['data'] ?? [] as $t) echo "szablon {$t['name']}/{$t['language']}: {$t['status']} ({$t['category']})\n";
    echo 'aplikacje konta: ' . json_encode(wa_api('GET', "/{$waba}/subscribed_apps")['data'] ?? [], JSON_UNESCAPED_UNICODE) . "\n";
  } else { fwrite(STDERR, "Użycie: whatsapp.php przetworz|przypomnij|szablony|webhook|stan\n"); exit(2); }
} catch (Throwable $e) { $log('BŁĄD: ' . $e->getMessage()); exit(1); }
