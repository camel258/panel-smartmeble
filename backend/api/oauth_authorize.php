<?php
// Strona logowania konektora Claude: login i hasło do panelu → zgoda → powrót do Claude z kodem (PKCE S256).
// Wpuszcza tylko osoby z listy MCP_UZYTKOWNICY (Administrator / Super Admin). Limit: 10 nieudanych prób na 15 min z jednego IP.
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../lib/mcp_grafik.php';
require_once __DIR__ . '/../lib/mcp_oauth.php';
header('Cache-Control: no-store');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: frame-ancestors 'none'");

$pdo = db(); $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
mcp_schemat($pdo); oauth_schemat($pdo);
$z = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : $_GET;
$p = [];
foreach (['response_type', 'client_id', 'redirect_uri', 'state', 'code_challenge', 'code_challenge_method', 'scope', 'resource'] as $k) $p[$k] = is_string($z[$k] ?? null) ? $z[$k] : '';

function oa_strona(string $tresc, int $kod = 200): void {
  http_response_code($kod);
  header('Content-Type: text/html; charset=utf-8');
  echo '<!doctype html><html lang="pl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
    . '<title>Logowanie – konektor Claude – Panel SMART MEBLE</title><style>'
    . ':root{color-scheme:dark}body{margin:0;min-height:100vh;display:grid;place-items:center;background:#2a2a2a;color:#e5e7eb;font:15px/1.5 system-ui,"Segoe UI",Roboto,Arial,sans-serif;padding:16px;box-sizing:border-box}'
    . '.k{width:min(420px,100%);background:#232323;border:1px solid rgba(255,255,255,.1);border-radius:16px;padding:24px;box-shadow:0 24px 60px rgba(0,0,0,.4)}'
    . '.logo{background:#363535;border-radius:10px;padding:8px;text-align:center;margin-bottom:16px}.logo img{height:44px}'
    . 'h1{font-size:18px;margin:0 0 6px}p{color:#9ca3af;margin:0 0 16px;font-size:14px}label{display:block;font-size:12px;color:#9ca3af;margin:12px 0 4px}'
    . 'input{width:100%;box-sizing:border-box;padding:10px 12px;border-radius:9px;border:1px solid rgba(255,255,255,.12);background:rgba(255,255,255,.05);color:#e5e7eb;font:inherit}'
    . 'input:focus{outline:2px solid rgba(183,211,49,.5);border-color:transparent}button{margin-top:18px;width:100%;padding:11px;border:0;border-radius:9px;background:#b7d331;color:#0b0f14;font-family:inherit;font-weight:600;font-size:15px;cursor:pointer}'
    . '.err{background:rgba(239,68,68,.12);border:1px solid rgba(239,68,68,.35);color:#fecaca;padding:8px 10px;border-radius:8px;font-size:13px;margin-bottom:10px}'
    . 'ul{margin:6px 0 0;padding-left:18px;color:#c4c8cf;font-size:13px}</style></head><body><div class="k">'
    . '<div class="logo"><img src="/frontend/assets/img/logo_smartmeble.png" alt="SMART MEBLE"></div>' . $tresc . '</div></body></html>';
  exit;
}
$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

// sprawdzenie zapytania od Claude
$klient = $p['client_id'] !== '' ? oauth_klient($pdo, $p['client_id']) : null;
if (!$klient) oa_strona('<h1>Nieznany klient</h1><p>Usuń konektor w Claude i dodaj go ponownie.</p>', 400);
if (!in_array($p['redirect_uri'], json_decode($klient['redirect_uris'], true) ?: [], true)) oa_strona('<h1>Zły adres powrotu</h1><p>Usuń konektor w Claude i dodaj go ponownie.</p>', 400);
$wroc = function (array $par) use ($p) {
  if ($p['state'] !== '') $par['state'] = $p['state'];
  header('Location: ' . $p['redirect_uri'] . (str_contains($p['redirect_uri'], '?') ? '&' : '?') . http_build_query($par), true, 302); exit;
};
if ($p['response_type'] !== 'code') $wroc(['error' => 'unsupported_response_type']);
if ($p['code_challenge_method'] !== 'S256' || !preg_match('/^[A-Za-z0-9_-]{43,128}$/', $p['code_challenge'])) $wroc(['error' => 'invalid_request', 'error_description' => 'Wymagane PKCE S256']);

$ukryte = ''; foreach ($p as $k => $v) $ukryte .= '<input type="hidden" name="' . $h($k) . '" value="' . $h($v) . '">';
$formularz = function (string $blad = '', string $email = '') use ($h, $ukryte) {
  oa_strona('<h1>Połącz Claude z panelem</h1><p>Zaloguj się swoim kontem panelu SMART MEBLE. Claude będzie mógł w Twoim imieniu:</p>'
    . '<ul><li>czytać grafik, zamówienia i listę pracowników,</li><li>zmieniać grafik i przypisania monterów – zawsze po Twojej zgodzie na podgląd.</li></ul>'
    . ($blad ? '<div class="err" style="margin-top:14px">' . $h($blad) . '</div>' : '')
    . '<form method="post" autocomplete="on">' . $ukryte
    . '<label for="e">E-mail (login do panelu)</label><input id="e" name="email" type="email" autocomplete="username" required value="' . $h($email) . '">'
    . '<label for="h">Hasło</label><input id="h" name="haslo" type="password" autocomplete="current-password" required>'
    . '<button type="submit">Zaloguj i zezwól</button></form>');
};
if ($_SERVER['REQUEST_METHOD'] !== 'POST') $formularz();

// logowanie
$ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
$st = $pdo->prepare('SELECT COUNT(*) FROM oauth_proby WHERE ip=? AND czas > NOW() - INTERVAL 15 MINUTE'); $st->execute([$ip]);
if ((int)$st->fetchColumn() >= 10) $formularz('Za dużo nieudanych prób. Odczekaj 15 minut.');
$email = trim((string)($_POST['email'] ?? '')); $haslo = (string)($_POST['haslo'] ?? '');
$st = $pdo->prepare('SELECT id, full_name, role_id, is_active, password_hash FROM users WHERE email=? LIMIT 1'); $st->execute([$email]);
$u = $st->fetch(PDO::FETCH_ASSOC);
if (!$u || (int)$u['is_active'] !== 1 || !password_verify($haslo, (string)$u['password_hash'])) {
  $pdo->prepare('INSERT INTO oauth_proby(ip,czas) VALUES(?,NOW())')->execute([$ip]);
  $pdo->exec("DELETE FROM oauth_proby WHERE czas < NOW() - INTERVAL 1 DAY");
  usleep(600000);
  $formularz('Nieprawidłowy e-mail lub hasło.', $email);
}
if (!mcp_moze($u)) $formularz('To konto nie ma dostępu do konektora Claude. O dostęp poproś administratora panelu.', $email);

$kod = oauth_losowy();
$pdo->prepare('INSERT INTO oauth_kody(kod_hash,client_id,user_id,redirect_uri,challenge,wygasa) VALUES(?,?,?,?,?,?)')
  ->execute([hash('sha256', $kod), $p['client_id'], (int)$u['id'], $p['redirect_uri'], $p['code_challenge'], date('Y-m-d H:i:s', time() + OAUTH_KOD_S)]);
$pdo->exec("DELETE FROM oauth_kody WHERE wygasa < NOW()");
$wroc(['code' => $kod]);
