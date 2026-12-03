<?php
// Wymiana kodu (PKCE) albo tokenu odświeżania na token dostępu do konektora Claude.
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../lib/mcp_grafik.php';
require_once __DIR__ . '/../lib/mcp_oauth.php';
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') oauth_blad('invalid_request', 'Użyj POST.', 405);
$d = $_POST;
if (!$d) { $j = json_decode((string)file_get_contents('php://input'), true); if (is_array($j)) $d = $j; }
$pdo = db(); $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); oauth_schemat($pdo);

// klient (client_secret_basic albo client_secret_post albo publiczny)
$cid = (string)($d['client_id'] ?? ''); $sek = (string)($d['client_secret'] ?? '');
if (preg_match('/^Basic\s+(\S+)$/i', (string)($_SERVER['HTTP_AUTHORIZATION'] ?? ''), $m)) { [$cid, $sek] = array_map('urldecode', explode(':', (string)base64_decode($m[1]), 2) + [1 => '']); }
$k = $cid !== '' ? oauth_klient($pdo, $cid) : null;
if (!$k) oauth_blad('invalid_client', 'Nieznany klient.', 401);
if ($k['secret_hash'] && !hash_equals($k['secret_hash'], hash('sha256', $sek))) oauth_blad('invalid_client', 'Zły sekret klienta.', 401);

$typ = (string)($d['grant_type'] ?? '');
$pdo->beginTransaction();
try {
  if ($typ === 'authorization_code') {
    $st = $pdo->prepare('SELECT * FROM oauth_kody WHERE kod_hash=? FOR UPDATE'); $st->execute([hash('sha256', (string)($d['code'] ?? ''))]);
    $kod = $st->fetch(PDO::FETCH_ASSOC);
    if ($kod) $pdo->prepare('DELETE FROM oauth_kody WHERE kod_hash=?')->execute([$kod['kod_hash']]);   // kod jednorazowy
    if (!$kod || strtotime($kod['wygasa']) < time() || $kod['client_id'] !== $cid) { $pdo->commit(); oauth_blad('invalid_grant', 'Kod nieważny lub wygasł.'); }
    if (isset($d['redirect_uri']) && (string)$d['redirect_uri'] !== $kod['redirect_uri']) { $pdo->commit(); oauth_blad('invalid_grant', 'Inny adres powrotu.'); }
    if (!hash_equals($kod['challenge'], oauth_b64url(hash('sha256', (string)($d['code_verifier'] ?? ''), true)))) { $pdo->commit(); oauth_blad('invalid_grant', 'Błędny code_verifier (PKCE).'); }
    $uid = (int)$kod['user_id'];
  } elseif ($typ === 'refresh_token') {
    $st = $pdo->prepare("SELECT * FROM oauth_tokeny WHERE token_hash=? AND rodzaj='refresh' FOR UPDATE"); $st->execute([hash('sha256', (string)($d['refresh_token'] ?? ''))]);
    $t = $st->fetch(PDO::FETCH_ASSOC);
    if (!$t || !(int)$t['aktywny'] || strtotime($t['wygasa']) < time() || $t['client_id'] !== $cid) { $pdo->commit(); oauth_blad('invalid_grant', 'Token odświeżania nieważny – połącz konektor ponownie.'); }
    $pdo->prepare('UPDATE oauth_tokeny SET aktywny=0 WHERE id=?')->execute([(int)$t['id']]);   // rotacja
    $uid = (int)$t['user_id'];
  } else { $pdo->commit(); oauth_blad('unsupported_grant_type', 'Obsługiwane: authorization_code, refresh_token.'); }
  // konto musi nadal mieć dostęp
  $st = $pdo->prepare('SELECT id, role_id, is_active FROM users WHERE id=?'); $st->execute([$uid]); $u = $st->fetch(PDO::FETCH_ASSOC);
  if (!$u || !mcp_moze($u)) { $pdo->commit(); oauth_blad('invalid_grant', 'Konto nie ma już dostępu do konektora.'); }
  $wyn = oauth_wydaj($pdo, $cid, $uid);
  $pdo->commit();
} catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); error_log('[panel] oauth_token: ' . $e->getMessage()); oauth_blad('server_error', 'Błąd serwera.', 500); }
oauth_json($wyn);
