<?php
// Logowanie OAuth 2.1 do konektora Claude (MCP) – 2026-12-03, zgoda Kamila.
// Każda osoba łączy konektor organizacji Claude swoim loginem i hasłem do panelu; dostęp tylko dla listy MCP_UZYTKOWNICY.
// Przepływ: Claude → /.well-known/oauth-* (oauth_meta.php) → rejestracja klienta (oauth_register.php) →
// strona logowania (oauth_authorize.php, PKCE S256) → wymiana kodu na token (oauth_token.php) → mcp.php z „Authorization: Bearer”.

const OAUTH_ACCESS_S = 3600;            // token dostępu: 1 h
const OAUTH_REFRESH_S = 30 * 86400;     // token odświeżania: 30 dni (przy każdym użyciu nowy)
const OAUTH_KOD_S = 300;                // kod autoryzacji: 5 min

function oauth_baza(): string {
  $h = (string)($_SERVER['HTTP_HOST'] ?? 'panel.smartmeble.pl');
  if (!preg_match('/^[a-z0-9.-]+$/i', $h)) $h = 'panel.smartmeble.pl';
  return 'https://' . $h;
}
function oauth_zasob(): string { return oauth_baza() . '/backend/api/mcp.php'; }

function oauth_schemat(PDO $pdo): void {
  static $ok = false; if ($ok) return; $ok = true;
  $pdo->exec("CREATE TABLE IF NOT EXISTS oauth_klienci (
    client_id VARCHAR(64) PRIMARY KEY, secret_hash CHAR(64) NULL, nazwa VARCHAR(190) NULL, redirect_uris TEXT NOT NULL,
    utworzono DATETIME NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  $pdo->exec("CREATE TABLE IF NOT EXISTS oauth_kody (
    kod_hash CHAR(64) PRIMARY KEY, client_id VARCHAR(64) NOT NULL, user_id INT UNSIGNED NOT NULL, redirect_uri TEXT NOT NULL,
    challenge VARCHAR(128) NOT NULL, wygasa DATETIME NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  $pdo->exec("CREATE TABLE IF NOT EXISTS oauth_tokeny (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, token_hash CHAR(64) NOT NULL UNIQUE, rodzaj ENUM('access','refresh') NOT NULL,
    client_id VARCHAR(64) NOT NULL, user_id INT UNSIGNED NOT NULL, wygasa DATETIME NOT NULL, aktywny TINYINT(1) NOT NULL DEFAULT 1,
    utworzono DATETIME NOT NULL, ostatnio DATETIME NULL, KEY (user_id), KEY (wygasa)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  $pdo->exec("CREATE TABLE IF NOT EXISTS oauth_proby (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, ip VARCHAR(45) NOT NULL, czas DATETIME NOT NULL, KEY (ip, czas)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}
function oauth_losowy(int $bajty = 32): string { return rtrim(strtr(base64_encode(random_bytes($bajty)), '+/', '-_'), '='); }
function oauth_b64url(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }

/** Dozwolone adresy powrotu: Claude (claude.ai / claude.com) i lokalne aplikacje (localhost). */
function oauth_redirect_ok(string $u): bool {
  $p = parse_url($u);
  if (!$p || empty($p['scheme']) || empty($p['host'])) return false;
  $h = strtolower($p['host']);
  if ($p['scheme'] === 'https' && preg_match('/(^|\.)claude\.(ai|com)$/', $h)) return true;
  if ($p['scheme'] === 'http' && in_array($h, ['localhost', '127.0.0.1'], true)) return true;
  return false;
}
function oauth_klient(PDO $pdo, string $id): ?array {
  $st = $pdo->prepare('SELECT * FROM oauth_klienci WHERE client_id=?'); $st->execute([$id]);
  $k = $st->fetch(PDO::FETCH_ASSOC); return $k ?: null;
}
function oauth_json($d, int $kod = 200): void {
  http_response_code($kod);
  header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store'); header('Pragma: no-cache');
  echo json_encode($d, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); exit;
}
function oauth_blad(string $kod, string $opis, int $http = 400): void { oauth_json(['error' => $kod, 'error_description' => $opis], $http); }

/** Wydaje parę tokenów (access + refresh). */
function oauth_wydaj(PDO $pdo, string $clientId, int $userId): array {
  $a = oauth_losowy(); $r = oauth_losowy();
  $ins = $pdo->prepare('INSERT INTO oauth_tokeny(token_hash,rodzaj,client_id,user_id,wygasa,aktywny,utworzono) VALUES(?,?,?,?,?,1,NOW())');
  $ins->execute([hash('sha256', $a), 'access', $clientId, $userId, date('Y-m-d H:i:s', time() + OAUTH_ACCESS_S)]);
  $ins->execute([hash('sha256', $r), 'refresh', $clientId, $userId, date('Y-m-d H:i:s', time() + OAUTH_REFRESH_S)]);
  $pdo->exec("DELETE FROM oauth_tokeny WHERE wygasa < NOW() - INTERVAL 7 DAY");
  return ['access_token' => $a, 'token_type' => 'Bearer', 'expires_in' => OAUTH_ACCESS_S, 'refresh_token' => $r, 'scope' => 'panel'];
}

/** Użytkownik dla tokenu dostępu z nagłówka (null, gdy brak / nieważny). */
function oauth_uzytkownik_z_tokenu(PDO $pdo, string $token): ?array {
  oauth_schemat($pdo);
  $st = $pdo->prepare("SELECT t.id oauth_id, u.id, u.full_name, u.role_id, u.is_active FROM oauth_tokeny t JOIN users u ON u.id=t.user_id
    WHERE t.token_hash=? AND t.rodzaj='access' AND t.aktywny=1 AND t.wygasa > NOW()");
  $st->execute([hash('sha256', $token)]);
  $u = $st->fetch(PDO::FETCH_ASSOC);
  if (!$u) return null;
  $pdo->prepare('UPDATE oauth_tokeny SET ostatnio=NOW() WHERE id=?')->execute([(int)$u['oauth_id']]);
  return $u;
}
