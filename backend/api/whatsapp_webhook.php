<?php
// Webhook WhatsApp Cloud API (Meta) – wiadomości od monterów na firmowy numer. Bez logowania:
//  GET  – potwierdzenie adresu przy konfiguracji (hub.verify_token = WHATSAPP_VERIFY_TOKEN z config/.env),
//  POST – wiadomości i statusy; podpis X-Hub-Signature-256 = HMAC-SHA256 treści kluczem WHATSAPP_APP_SECRET.
// Tu tylko zapis do bazy; pliki, nagrania, AI i odpowiedzi robi cron (backend/cli/whatsapp.php) co minutę.
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../lib/whatsapp.php';

$metoda = $_SERVER['REQUEST_METHOD'] ?? '';
if ($metoda === 'GET') {
  $weryf = (string)envv('WHATSAPP_VERIFY_TOKEN', '');
  if ($weryf !== '' && ($_GET['hub_mode'] ?? '') === 'subscribe' && hash_equals($weryf, (string)($_GET['hub_verify_token'] ?? ''))) {
    header('Content-Type: text/plain'); echo preg_replace('/[^\w.-]/', '', (string)($_GET['hub_challenge'] ?? '')); exit;
  }
  http_response_code(403); exit;
}
if ($metoda !== 'POST') { http_response_code(405); exit; }

$raw = (string)file_get_contents('php://input');
$sekret = (string)envv('WHATSAPP_APP_SECRET', '');
$podpis = (string)($_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? '');
if ($sekret === '' || strlen($raw) > 3 * 1024 * 1024 || !hash_equals('sha256=' . hash_hmac('sha256', $raw, $sekret), $podpis)) { http_response_code(403); exit; }

$j = json_decode($raw, true);
if (!is_array($j) || ($j['object'] ?? '') !== 'whatsapp_business_account') { http_response_code(200); exit; }
try {
  $pdo = db(); $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
  wa_schemat($pdo);
  wa_odbierz($pdo, $j);
  http_response_code(200); echo 'ok';
  // odpowiedź dla Meta już poszła – teraz „przeczytane” i „pisze…” u nadawcy
  if (!empty($GLOBALS['wa_do_potwierdzenia'])) { if (function_exists('fastcgi_finish_request')) fastcgi_finish_request(); wa_potwierdz_odbior($GLOBALS['wa_do_potwierdzenia']); }
} catch (Throwable $e) {
  error_log('[panel] whatsapp webhook: ' . $e->getMessage());
  http_response_code(500);   // Meta ponowi wysyłkę
}
