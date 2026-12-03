<?php
// Rejestracja klienta OAuth (RFC 7591) – Claude rejestruje się sam przy dodawaniu konektora.
// Przyjmujemy tylko adresy powrotu Claude (claude.ai / claude.com) i localhost.
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../lib/mcp_oauth.php';
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') oauth_blad('invalid_request', 'Użyj POST.', 405);
$d = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($d)) oauth_blad('invalid_client_metadata', 'Oczekiwano JSON.');
$uris = $d['redirect_uris'] ?? [];
if (!is_array($uris) || !$uris || count($uris) > 10) oauth_blad('invalid_redirect_uri', 'Brak redirect_uris.');
foreach ($uris as $u) if (!is_string($u) || !oauth_redirect_ok($u)) oauth_blad('invalid_redirect_uri', 'Niedozwolony adres powrotu: ' . (is_string($u) ? $u : '?'));
$metoda = (string)($d['token_endpoint_auth_method'] ?? 'none');
if (!in_array($metoda, ['none', 'client_secret_post', 'client_secret_basic'], true)) $metoda = 'none';
$pdo = db(); $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); oauth_schemat($pdo);
$n = (int)$pdo->query("SELECT COUNT(*) FROM oauth_klienci WHERE utworzono > NOW() - INTERVAL 1 HOUR")->fetchColumn();
if ($n > 30) oauth_blad('temporarily_unavailable', 'Za dużo rejestracji – spróbuj później.', 429);
$id = 'smk_' . oauth_losowy(18); $sekret = $metoda === 'none' ? null : oauth_losowy();
$pdo->prepare('INSERT INTO oauth_klienci(client_id,secret_hash,nazwa,redirect_uris,utworzono) VALUES(?,?,?,?,NOW())')
  ->execute([$id, $sekret ? hash('sha256', $sekret) : null, mb_substr((string)($d['client_name'] ?? 'Claude'), 0, 190), json_encode(array_values($uris))]);
$wyn = ['client_id' => $id, 'client_id_issued_at' => time(), 'redirect_uris' => array_values($uris), 'token_endpoint_auth_method' => $metoda,
  'grant_types' => ['authorization_code', 'refresh_token'], 'response_types' => ['code'], 'client_name' => (string)($d['client_name'] ?? 'Claude')];
if ($sekret) { $wyn['client_secret'] = $sekret; $wyn['client_secret_expires_at'] = 0; }
oauth_json($wyn, 201);
