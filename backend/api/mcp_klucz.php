<?php
// Osobisty link konektora Claude (MCP) – tworzy go zalogowany użytkownik z listy MCP_UZYTKOWNICY (strona konektor.html).
// GET → stan; POST {akcja:'nowy'} → nowy link (stary przestaje działać), pokazywany tylko raz; POST {akcja:'wylacz'}.
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../lib/mcp_grafik.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$me = auth_user(); if (!$me) json_err('unauthorized', 401);
$pdo = db(); $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$uid = (int)($me['uid'] ?? $me['id'] ?? 0);
$st = $pdo->prepare('SELECT id, full_name, role_id, is_active FROM users WHERE id=?'); $st->execute([$uid]);
$user = $st->fetch(PDO::FETCH_ASSOC);
if (!$user || !mcp_moze($user)) json_err('forbidden', 403, ['details' => 'Konektor Claude jest dostępny tylko dla wybranych osób (ustawia administrator).']);
mcp_schemat($pdo);
// Super Admin może utworzyć / wyłączyć link dla innej osoby z listy MCP_UZYTKOWNICY (np. konektor organizacji Claude Team)
$super = (int)$user['role_id'] === 999;
$wybrany = (int)($_GET['dla'] ?? 0);
$b = [];
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') { $b = json_decode((string)file_get_contents('php://input'), true) ?: []; $wybrany = (int)($b['dla'] ?? $wybrany); }
if ($wybrany > 0 && $wybrany !== $uid) {
  if (!$super) json_err('forbidden', 403, ['details' => 'Link dla innej osoby może utworzyć tylko Super Admin.']);
  $st = $pdo->prepare('SELECT id, full_name, role_id, is_active FROM users WHERE id=?'); $st->execute([$wybrany]);
  $cel = $st->fetch(PDO::FETCH_ASSOC);
  if (!$cel || !mcp_moze($cel)) json_err('bad_request', 400, ['details' => 'Ta osoba nie ma dostępu do konektora (lista MCP_UZYTKOWNICY).']);
  $uid = (int)$cel['id'];
}
$osoby = [];
if ($super) { $in = implode(',', array_map('intval', mcp_dozwoleni()) ?: [0]); foreach ($pdo->query("SELECT id, full_name, role_id, is_active FROM users WHERE id IN ($in) ORDER BY full_name")->fetchAll(PDO::FETCH_ASSOC) as $o) if (mcp_moze($o)) $osoby[] = ['id' => (int)$o['id'], 'imie' => $o['full_name']]; }

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
  $akcja = (string)($b['akcja'] ?? '');
  $pdo->prepare('UPDATE mcp_tokeny SET aktywny=0 WHERE user_id=?')->execute([$uid]);
  if ($akcja === 'nowy') {
    $klucz = rtrim(strtr(base64_encode(random_bytes(36)), '+/', '-_'), '=');
    $pdo->prepare('INSERT INTO mcp_tokeny(user_id, token_hash, aktywny, utworzono) VALUES(?,?,1,NOW())')->execute([$uid, hash('sha256', $klucz)]);
    $url = 'https://' . ($_SERVER['HTTP_HOST'] ?? 'panel.smartmeble.pl') . '/backend/api/mcp.php?klucz=' . $klucz;
    json_ok(['ok' => true, 'url' => $url]);
  }
  json_ok(['ok' => true, 'wylaczony' => true]);
}
$st = $pdo->prepare("SELECT DATE_FORMAT(utworzono,'%Y-%m-%d %H:%i') utworzono, DATE_FORMAT(ostatnio,'%Y-%m-%d %H:%i') ostatnio FROM mcp_tokeny WHERE user_id=? AND aktywny=1 ORDER BY id DESC LIMIT 1");
$st->execute([$uid]);
$t = $st->fetch(PDO::FETCH_ASSOC);
$h = $pdo->prepare("SELECT id paczka, rodzaj, opis, stan, DATE_FORMAT(zapisano,'%Y-%m-%d %H:%i') zapisano FROM mcp_paczki WHERE user_id=? AND stan<>'podglad' ORDER BY id DESC LIMIT 15");
$h->execute([$uid]);
json_ok(['ok' => true, 'dla' => $uid, 'osoby' => $osoby, 'aktywny' => (bool)$t, 'klucz' => $t ?: null, 'paczki' => $h->fetchAll(PDO::FETCH_ASSOC)]);
