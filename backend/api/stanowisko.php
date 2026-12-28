<?php
// Ekran przy maszynie (oklejarka, lakiernia, CNC) – logowanie stałym kluczem stanowiska (nagłówek X-Stanowisko), bez konta pracownika.
// Klucz widzi tylko kolejkę swojej maszyny i może: zaczynam / skończone / problem / następny etap. Klucze zakłada administrator w „Przebieg zleceń → Stanowiska”.
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../lib/przebieg.php';

$pdo = db();
harm_schemat($pdo); przeb_schemat($pdo);
$s = przeb_stanowisko_z_tokenu($pdo, (string)($_SERVER['HTTP_X_STANOWISKO'] ?? ''));
if (!$s) json_err('unauthorized', 401, ['details' => 'Ten ekran nie jest przypisany do stanowiska albo klucz wyłączono.']);
$post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$body = $post ? (json_decode((string)file_get_contents('php://input'), true) ?: []) : [];
$osoby = $s['osoby_dzien'] === date('Y-m-d') ? (string)$s['osoby'] : '';
$kto = $s['nazwa'] . ($osoby !== '' ? ' (' . $osoby . ')' : '');

try {
  if (!$post) {
    $kol = przeb_kolejka($pdo, $s['rodzaj']);
    $zrob = przeb_kolejka($pdo, $s['rodzaj'], true);
    $pole = fn(array $k) => ['id' => (int)$k['id'], 'klient' => $k['klient'], 'miasto' => $k['miasto'], 'przedmiot' => $k['przedmiot'], 'opis' => $k['opis'], 'stan' => $k['stan'],
      'etap' => $k['etap'], 'etap_nazwa' => $k['etap_nazwa'], 'schnie_do' => $k['schnie_do'], 'schnie' => $k['schnie'], 'start_at' => $k['start_at'], 'koniec_at' => $k['koniec_at'],
      'termin' => $k['termin'], 'spozniony' => $k['spozniony'], 'montaz' => $k['montaz'], 'problem' => $k['problem'], 'pociete' => $k['pociete'], 'polysk' => (int)($k['polysk'] ?? 0), 'godz_szac' => $k['godz_szac'], 'plan_dzien' => $k['plan_dzien'], 'obrzeze' => $k['obrzeze'], 'obrzeze_z_rozpiski' => $k['obrzeze_mb'] === null && $k['obrzeze'] !== null, 'ciecie_plan' => $k['ciecie_plan']];
    $prac = $pdo->query("SELECT u.full_name FROM users u JOIN roles r ON r.id=u.role_id WHERE COALESCE(u.is_active,1)=1 AND (LOWER(r.name) LIKE '%pracownik%' OR LOWER(r.name) LIKE '%monter%') AND u.full_name NOT LIKE '%test%' ORDER BY u.full_name")->fetchAll(PDO::FETCH_COLUMN);
    json_ok(['stanowisko' => ['nazwa' => $s['nazwa'], 'rodzaj' => $s['rodzaj']], 'osoby' => $osoby, 'pracownicy' => $prac, 'teraz' => date('Y-m-d H:i:s'),
      'kolejka' => array_map($pole, array_slice($kol, 0, 25)), 'zrobione' => array_map($pole, array_slice($zrob, 0, 10)), 'etapy_lakier' => PRZEB_ETAPY_LAKIER, 'dzis' => date('Y-m-d'), 'mb_dzien' => (int)przeb_normy($pdo)['oklejarka_mb_dzien']]);
  }
  $akcja = (string)($body['akcja'] ?? '');
  if ($akcja === 'osoby') {
    $o = mb_substr(trim(implode(', ', array_filter(array_map(fn($x) => trim((string)$x), (array)($body['osoby'] ?? []))))), 0, 300);
    $pdo->prepare('UPDATE przeb_stanowiska SET osoby=?, osoby_dzien=CURDATE() WHERE id=?')->execute([$o ?: null, $s['id']]);
    json_ok(['ok' => true]);
  }
  $id = (int)($body['id'] ?? 0);
  $k = przeb_kolejka_rek($pdo, $id);
  if ($k['stanowisko'] !== $s['rodzaj']) json_err('forbidden', 403, ['details' => 'To nie jest pozycja tego stanowiska.']);
  if (!in_array($akcja, ['zaczynam', 'skonczone', 'problem', 'etap_dalej', 'cofnij'], true)) json_err('bad_request', 400, ['details' => 'Nieznana akcja.']);
  przeb_stanowisko_akcja($pdo, $id, $akcja, $kto, (string)($body['tekst'] ?? ''), $osoby ?: null);
  json_ok(['ok' => true]);
} catch (PrzebBlad | HarmBlad $e) {
  json_err('bad_request', 422, ['details' => $e->getMessage()]);
} catch (Throwable $e) {
  json_err('server_error', 500, ['details' => $e->getMessage()]);
}
