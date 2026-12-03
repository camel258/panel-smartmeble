<?php
// „Pomiar wykonany” – zapis od razu po kliknięciu pola w karcie zamówienia (2026-12-03, decyzja Kamila).
// Osobne uprawnienie „measure_done” (Uprawnienia grup → Pomiar wykonany), niezależne od zmiany terminu pomiaru.
// Monter – tylko w zamówieniach, do których jest przypisany; zewnętrzny technolog – tylko w swoich (osoba rozpisująca).
// POST {id, done}
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../lib/access.php';
require_once __DIR__ . '/../lib/order_audit.php';
header('Content-Type: application/json; charset=utf-8');

$me = auth_user(); if (!$me) json_err('unauthorized', 401);
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') json_err('bad_request', 405);
$pdo = db(); $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$b = json_decode((string)file_get_contents('php://input'), true) ?: $_POST;
$id = (int)($b['id'] ?? 0); $done = !empty($b['done']) ? 1 : 0;
if ($id <= 0) json_err('bad_request', 400);

acc_require_order($pdo, $me, $id);
if (!acc_can($pdo, $me, 'measure_done', 'edit')) json_err('forbidden', 403, ['details' => 'Brak uprawnienia „Pomiar wykonany”.']);
if (acc_role_id($me) === 3) {
  $st = $pdo->prepare('SELECT 1 FROM order_assignees WHERE order_id=? AND user_id=?');
  $st->execute([$id, acc_uid($me)]);
  if (!$st->fetchColumn()) json_err('forbidden', 403, ['details' => 'To zamówienie nie jest do Ciebie przypisane.']);
}

try {
  $st = $pdo->prepare('SELECT COALESCE(measure_done,0) FROM orders WHERE id=? AND COALESCE(is_deleted,0)=0');
  $st->execute([$id]);
  $przed = $st->fetchColumn();
  if ($przed === false) json_err('not_found', 404);
  if ((int)$przed !== $done) {
    $pdo->prepare('UPDATE orders SET measure_done=?, updated_at=NOW() WHERE id=?')->execute([$done, $id]);
    order_audit_log($pdo, $id, 'order_update', 'Zmieniono dane zamówienia', [
      'changes' => [['field' => 'measure_done', 'label' => 'Pomiar wykonany', 'before' => (string)$przed, 'after' => (string)$done]],
    ], $me);
  }
  json_ok(['ok' => true, 'measure_done' => $done]);
} catch (Throwable $e) {
  json_err('save_failed', 500, ['details' => $e->getMessage()]);
}
