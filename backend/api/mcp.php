<?php
// Konektor MCP panelu – wejście HTTP dla Claude (protokół MCP „Streamable HTTP”, odpowiedzi JSON).
// Adres: https://panel.smartmeble.pl/backend/api/mcp.php?klucz=<osobisty klucz>  (klucz tworzy użytkownik w panelu:
// menu pod nazwiskiem → „Konektor Claude”). Klucz można też podać nagłówkiem Authorization: Bearer <klucz>.
// Dokumentacja: docs/MCP-KONEKTOR.md
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../lib/mcp_grafik.php';
require_once __DIR__ . '/../lib/mcp_oauth.php';
header('Cache-Control: no-store');

function mcp_json($dane, int $kod = 200): void {
  http_response_code($kod);
  header('Content-Type: application/json; charset=utf-8');
  echo json_encode($dane, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  exit;
}
function mcp_blad_rpc($id, int $kod, string $tekst): array { return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $kod, 'message' => $tekst]]; }

$metodaHttp = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($metodaHttp === 'OPTIONS') { http_response_code(204); exit; }
if ($metodaHttp !== 'POST') { header('Allow: POST'); mcp_json(['error' => 'Konektor MCP panelu Smart Meble – używaj metody POST (JSON-RPC).'], 405); }

// ── dostęp: token z logowania OAuth (Authorization: Bearer) albo osobisty klucz w adresie (?klucz=) ──
function mcp_odmowa(string $tekst): void {
  header('WWW-Authenticate: Bearer resource_metadata="' . oauth_baza() . '/.well-known/oauth-protected-resource"');
  mcp_json(['error' => $tekst], 401);
}
$pdo = db(); $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
mcp_schemat($pdo);
$bearer = preg_match('/^Bearer\s+(\S+)$/i', (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ''), $m) ? $m[1] : '';
$klucz = (string)($_GET['klucz'] ?? '');
$user = null;
if ($bearer !== '') {
  $user = oauth_uzytkownik_z_tokenu($pdo, $bearer);
  if (!$user && $klucz === '') $klucz = $bearer;   // stary sposób: osobisty klucz w nagłówku
  if ($user) $user['token_id'] = 1000000 + (int)$user['oauth_id'];
}
if (!$user && $klucz !== '') {
  if (!preg_match('/^[A-Za-z0-9_-]{40,80}$/', $klucz)) mcp_odmowa('Zły klucz konektora.');
  $st = $pdo->prepare('SELECT t.id token_id, u.id, u.full_name, u.role_id, u.is_active FROM mcp_tokeny t JOIN users u ON u.id=t.user_id WHERE t.token_hash=? AND t.aktywny=1');
  $st->execute([hash('sha256', $klucz)]);
  $user = $st->fetch(PDO::FETCH_ASSOC) ?: null;
  if ($user) $pdo->prepare('UPDATE mcp_tokeny SET ostatnio=NOW() WHERE id=?')->execute([(int)$user['token_id']]);
}
if (!$user) mcp_odmowa('Zaloguj się do konektora (login i hasło do panelu SMART MEBLE).');
if (!mcp_moze($user)) mcp_json(['error' => 'To konto nie ma dostępu do konektora Claude.'], 403);
// limit: 240 wywołań narzędzi na minutę na klucz
$st = $pdo->prepare('SELECT COUNT(*) FROM mcp_log WHERE token_id=? AND czas > NOW() - INTERVAL 1 MINUTE');
$st->execute([(int)$user['token_id']]);
if ((int)$st->fetchColumn() > 240) mcp_json(['error' => 'Za dużo zapytań – odczekaj minutę.'], 429);

// ── JSON-RPC ──
$wej = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($wej)) mcp_json(mcp_blad_rpc(null, -32700, 'Nieprawidłowy JSON'), 400);
$paczka = array_is_list($wej) ? $wej : [$wej];
$wyniki = [];
foreach ($paczka as $msg) {
  if (!is_array($msg) || ($msg['jsonrpc'] ?? '') !== '2.0' || !isset($msg['method'])) { if (isset($msg['id'])) $wyniki[] = mcp_blad_rpc($msg['id'], -32600, 'Nieprawidłowe zapytanie'); continue; }
  $id = $msg['id'] ?? null; $metoda = (string)$msg['method']; $par = is_array($msg['params'] ?? null) ? $msg['params'] : [];
  if (!array_key_exists('id', $msg)) continue;   // powiadomienia (np. notifications/initialized) – bez odpowiedzi
  switch ($metoda) {
    case 'initialize':
      require_once __DIR__ . '/../lib/harmonogram.php';
      $harmKto = harm_moze($user); $harmKamil = $harmKto && harm_moze_zatwierdzac($user);
      $wersje = ['2025-06-18', '2025-03-26', '2024-11-05'];
      $chce = (string)($par['protocolVersion'] ?? '');
      $wyniki[] = ['jsonrpc' => '2.0', 'id' => $id, 'result' => [
        'protocolVersion' => in_array($chce, $wersje, true) ? $chce : $wersje[0],
        'capabilities' => ['tools' => ['listChanged' => false]],
        'serverInfo' => ['name' => 'panel-smartmeble', 'title' => 'Panel SMART MEBLE – grafik', 'version' => '1.0.0'],
        'instructions' => "Panel zamówień SMART MEBLE (stolarnia). Narzędzia: grafik pracy, przepracowane dni, przypisania monterów, karta zamówienia, zmiana pól i statusu zamówień, uwagi, wpłaty, zakończenie zamówień; Harmonogram AI (harmonogram_*: wspólny czat z panelu, etapy zleceń, dostawy z poczty, kolejka zleceń zmian). "
          . "Zalogowany: {$user['full_name']}. Zasady: (1) najpierw ustal id pracowników („pracownicy”) i zamówień („zamowienia_szukaj”) – nie zgaduj; "
          . ($harmKto ? "(2) TY PRACUJESZ BEZPOŚREDNIO W PANELU: zmiany (grafik_zmien, przypisania_zmien, terminy w zamowienia_zmien, uwagi_dodaj, harmonogram_etapy_zmien, harmonogram_dostawy_zmien) ZAPISUJĄ SIĘ OD RAZU – nie pytaj „czy zapisać?”, gdy polecenie jest jasne; po zapisie napisz krótko co zmieniłeś (klient, co, kiedy). "
              . ($harmKamil ? "Kamil zatwierdza wszystko sam; „harmonogram_do_decyzji” pokazuje, co czeka na jego decyzję (zmiany od Daniela, modernizacje, sugestie), a „harmonogram_decyzja” je rozstrzyga. "
                            : "Zmiany wymagające decyzji Kamila (status i dane zamówień, wpłaty, zakończenie zleceń) nie zapisują się – trafiają do Kamila; powiedz to użytkownikowi. ")
              . "Każda zmiana ma ślad w Dzienniku zmian (harmonogram_dziennik), pomyłkę cofa „harmonogram_cofnij”. NA POCZĄTKU rozmowy o planowaniu przeczytaj „harmonogram_ustalenia” (wspólna pamięć Kamila i Daniela – ich czaty są osobne), a każdą decyzję, którą powinna znać druga osoba, zapisz „harmonogram_ustalenie_dodaj”; "
            : "(2) każda zmiana (grafik_zmien, przypisania_zmien, zamowienia_zmien, uwagi_dodaj, wplaty_dodaj, zamowienia_zakoncz) to tylko PODGLĄD; pokaż użytkownikowi podsumowanie i zapisuj narzędziem „zatwierdz” wyłącznie po jego wyraźnej zgodzie; ")
          . "(3) przy niejasnościach (nazwisko pasuje do kilku osób lub zamówień, brak zamówienia w panelu) zapytaj użytkownika zamiast wybierać; "
          . "(4) duże paczki (np. cały miesiąc) dziel najwyżej po 600 zmian; (5) po zapisie podaj numer paczki – „cofnij” przywraca stan sprzed niej.",
      ]];
      break;
    case 'ping':
      $wyniki[] = ['jsonrpc' => '2.0', 'id' => $id, 'result' => new stdClass()];
      break;
    case 'tools/list':
      $wyniki[] = ['jsonrpc' => '2.0', 'id' => $id, 'result' => ['tools' => mcp_narzedzia()]];
      break;
    case 'tools/call':
      $nazwa = (string)($par['name'] ?? ''); $arg = is_array($par['arguments'] ?? null) ? $par['arguments'] : [];
      $ok = true;
      try { $tresc = mcp_wywolaj($pdo, $user, $nazwa, $arg); }
      catch (McpBlad $e) { $ok = false; $tresc = ['BLAD' => $e->getMessage()]; }
      catch (Throwable $e) { $ok = false; error_log('[panel] mcp ' . $nazwa . ': ' . $e->getMessage()); $tresc = ['BLAD' => 'Błąd serwera panelu – spróbuj ponownie albo zgłoś administratorowi.']; }
      try { $pdo->prepare('INSERT INTO mcp_log(token_id,narzedzie,ok,czas) VALUES(?,?,?,NOW())')->execute([(int)$user['token_id'], mb_substr($nazwa, 0, 40), $ok ? 1 : 0]); } catch (Throwable $e) {}
      $wyniki[] = ['jsonrpc' => '2.0', 'id' => $id, 'result' => [
        'content' => [['type' => 'text', 'text' => json_encode($tresc, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)]],
        'isError' => !$ok,
      ]];
      break;
    default:
      $wyniki[] = mcp_blad_rpc($id, -32601, 'Nieznana metoda: ' . $metoda);
  }
}
if (!$wyniki) { http_response_code(202); exit; }
mcp_json(array_is_list($wej) ? $wyniki : $wyniki[0]);
