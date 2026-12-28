<?php
// Konektor MCP panelu (grafik, przepracowane dni, przypisania monterów) – 2026-12-03, zlecenie Kamila.
// Narzędzia dla Claude: odczyt + zmiany zawsze dwuetapowo (podgląd → zatwierdź kod), dziennik paczek i cofanie.
// Dokumentacja: docs/MCP-KONEKTOR.md. Wejście HTTP: backend/api/mcp.php. Linki dostępu: backend/api/mcp_klucz.php.

const MCP_TRYBY = ['montaz' => 'install', 'warsztat' => 'workshop', 'urlop' => 'leave', 'wolne' => 'day_off', 'l4' => 'sick', 'inne' => 'custom'];
const MCP_TRYBY_SPECJALNE = ['leave', 'day_off', 'sick', 'custom'];
const MCP_PODGLAD_MIN = 30;          // ważność kodu podglądu
const MCP_MAKS_ZMIAN = 600;          // jedna paczka
const MCP_DNI_TYG = ['niedziela', 'poniedziałek', 'wtorek', 'środa', 'czwartek', 'piątek', 'sobota'];

class McpBlad extends Exception {}

function mcp_schemat(PDO $pdo): void {
  static $ok = false; if ($ok) return; $ok = true;
  $pdo->exec("CREATE TABLE IF NOT EXISTS mcp_tokeny (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id INT UNSIGNED NOT NULL, token_hash CHAR(64) NOT NULL UNIQUE,
    aktywny TINYINT(1) NOT NULL DEFAULT 1, utworzono DATETIME NOT NULL, ostatnio DATETIME NULL, KEY (user_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  $pdo->exec("CREATE TABLE IF NOT EXISTS mcp_paczki (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id INT UNSIGNED NOT NULL, kod CHAR(10) NOT NULL UNIQUE,
    rodzaj VARCHAR(20) NOT NULL, opis VARCHAR(255) NOT NULL, plan_json LONGTEXT NOT NULL,
    przed_json LONGTEXT NULL, po_json LONGTEXT NULL, stan ENUM('podglad','zapisana','cofnieta') NOT NULL DEFAULT 'podglad',
    utworzono DATETIME NOT NULL, zapisano DATETIME NULL, cofnieto DATETIME NULL, KEY (user_id), KEY (stan)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  $pdo->exec("CREATE TABLE IF NOT EXISTS mcp_log (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, token_id INT UNSIGNED NOT NULL, narzedzie VARCHAR(40) NOT NULL,
    ok TINYINT(1) NOT NULL, czas DATETIME NOT NULL, KEY (token_id, czas)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/** Kto może używać konektora: lista id w .env MCP_UZYTKOWNICY (domyślnie Daniel=2 i Kamil=1), tylko Administrator/Super Admin. */
function mcp_dozwoleni(): array {
  return array_values(array_filter(array_map('intval', explode(',', (string)envv('MCP_UZYTKOWNICY', '1,2')))));
}
function mcp_moze(array $user): bool {
  return in_array((int)$user['id'], mcp_dozwoleni(), true) && in_array((int)$user['role_id'], [1, 999], true) && (int)($user['is_active'] ?? 1) === 1;
}

// ── pomocnicze ──
function mcp_data($v, string $pole): string {
  $v = trim((string)$v);
  if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) || !checkdate((int)substr($v, 5, 2), (int)substr($v, 8, 2), (int)substr($v, 0, 4))) throw new McpBlad("Pole „{$pole}” musi być datą RRRR-MM-DD (podano: {$v}).");
  $t = strtotime($v);
  if ($t < strtotime('-15 months') || $t > strtotime('+15 months')) throw new McpBlad("Data {$v} jest poza dozwolonym zakresem (±15 miesięcy od dziś).");
  return $v;
}
function mcp_zakres(array $a, int $maksDni): array {
  $od = mcp_data($a['od'] ?? '', 'od'); $do = mcp_data($a['do'] ?? $od, 'do');
  if ($do < $od) throw new McpBlad('„do” jest wcześniej niż „od”.');
  if ((strtotime($do) - strtotime($od)) / 86400 > $maksDni) throw new McpBlad("Zakres może mieć najwyżej {$maksDni} dni.");
  return [$od, $do];
}
function mcp_tryb_nazwa(string $mode): string { $m = array_flip(MCP_TRYBY); return $m[$mode] ?? ($mode === '' ? 'nieznany (stary wpis)' : $mode); }
function mcp_procent($v): float {
  $p = round((float)str_replace(',', '.', (string)($v ?? 100)), 2);
  if ($p <= 0 || $p > 200) throw new McpBlad("Procent dnia musi być od 1 do 200 (100% = 8 h, 200% = 16 h; podano: {$v}).");
  return $p;
}
function mcp_osoby(PDO $pdo): array {
  static $o = null; if ($o !== null) return $o;
  $o = [];
  foreach ($pdo->query('SELECT u.id, u.full_name, u.is_active, r.name rola FROM users u LEFT JOIN roles r ON r.id=u.role_id')->fetchAll(PDO::FETCH_ASSOC) as $r) $o[(int)$r['id']] = $r;
  return $o;
}
function mcp_osoba(PDO $pdo, $id): array {
  $o = mcp_osoby($pdo)[(int)$id] ?? null;
  if (!$o) throw new McpBlad("Nie ma pracownika o id {$id}. Użyj narzędzia „pracownicy”.");
  return $o;
}
function mcp_zamowienie(PDO $pdo, $id): array {
  static $c = [];
  $id = (int)$id;
  if (!isset($c[$id])) {
    $st = $pdo->prepare("SELECT id, TRIM(CONCAT(COALESCE(client_first_name,''),' ',COALESCE(client_last_name,''))) klient, install_city miasto, COALESCE(is_deleted,0) usuniete FROM orders WHERE id=?");
    $st->execute([$id]); $c[$id] = $st->fetch(PDO::FETCH_ASSOC) ?: null;
  }
  if (!$c[$id] || $c[$id]['usuniete']) throw new McpBlad("Nie ma zamówienia o id {$id} (albo jest usunięte). Użyj „zamowienia_szukaj”.");
  return $c[$id];
}
function mcp_wpis_opis(PDO $pdo, array $w): string {
  $o = mcp_osoby($pdo)[(int)$w['user_id']]['full_name'] ?? ('#' . $w['user_id']);
  $z = (int)$w['order_id'] > 0 ? ' – zam. #' . $w['order_id'] . ' ' . (mcp_zamowienie_bez_bledu($pdo, (int)$w['order_id'])) : '';
  $n = trim((string)($w['note'] ?? '')) !== '' ? ' („' . trim($w['note']) . '”)' : '';
  return $w['work_date'] . ' ' . $o . ': ' . mcp_tryb_nazwa((string)$w['work_mode']) . ' ' . rtrim(rtrim(number_format((float)$w['work_percent'], 2, '.', ''), '0'), '.') . '%' . $z . $n;
}
function mcp_zamowienie_bez_bledu(PDO $pdo, int $id): string { try { return mcp_zamowienie($pdo, $id)['klient']; } catch (McpBlad $e) { return '(brak)'; } }
function mcp_kod(): string { return substr(str_replace(['+', '/', '='], '', base64_encode(random_bytes(12))), 0, 10); }

// ── definicje narzędzi (MCP tools/list) ──
function mcp_narzedzia(): array {
  $data = ['type' => 'string', 'description' => 'Data RRRR-MM-DD'];
  return array_merge([
    ['name' => 'pracownicy', 'description' => 'Lista pracowników panelu (id, imię i nazwisko, rola). Id są potrzebne do grafiku i przypisań.',
      'inputSchema' => ['type' => 'object', 'properties' => ['tylko_aktywni' => ['type' => 'boolean', 'default' => true], 'szukaj' => ['type' => 'string', 'description' => 'Fragment nazwiska/imienia']]],
      'annotations' => ['readOnlyHint' => true]],
    ['name' => 'zamowienia_szukaj', 'description' => 'Szuka zamówień (klient, miasto, przedmiot, numer). Zwraca id, klienta, status, daty montażu, osobę rozpisującą i monterów. Bez kwot.',
      'inputSchema' => ['type' => 'object', 'properties' => ['szukaj' => ['type' => 'string', 'description' => 'Nazwisko, miasto, fragment opisu albo numer zamówienia'], 'tylko_aktywne' => ['type' => 'boolean', 'default' => true, 'description' => 'false = także zakończone'], 'limit' => ['type' => 'integer', 'default' => 30, 'maximum' => 100]]],
      'annotations' => ['readOnlyHint' => true]],
    ['name' => 'grafik', 'description' => 'Wpisy grafiku pracy w zakresie dat (najwyżej 62 dni), opcjonalnie jednego pracownika. Każdy wpis ma id (potrzebne do zmiany/usunięcia), datę, pracownika, rodzaj (montaz, warsztat, urlop, wolne, l4, inne), procent dnia, zamówienie i notatkę.',
      'inputSchema' => ['type' => 'object', 'properties' => ['od' => $data, 'do' => $data, 'pracownik_id' => ['type' => 'integer']], 'required' => ['od', 'do']],
      'annotations' => ['readOnlyHint' => true]],
    ['name' => 'zestawienie_dni', 'description' => 'Ile dni przepracował każdy pracownik w zakresie dat (najwyżej 366 dni): razem, montaż, warsztat, urlop, wolne, L4, inne; z podziałem na zamówienia oraz listą dni roboczych (pon–pt) bez żadnego wpisu. Dzień = suma procentów / 100 (100% = 8 h, więc nadgodziny zwiększają liczbę dni, np. 12 h = 1,5 dnia); godziny = dni × 8.',
      'inputSchema' => ['type' => 'object', 'properties' => ['od' => $data, 'do' => $data, 'pracownik_id' => ['type' => 'integer']], 'required' => ['od', 'do']],
      'annotations' => ['readOnlyHint' => true]],
    ['name' => 'przypisania', 'description' => 'Monterzy przypisani do zamówienia.',
      'inputSchema' => ['type' => 'object', 'properties' => ['zamowienie_id' => ['type' => 'integer']], 'required' => ['zamowienie_id']],
      'annotations' => ['readOnlyHint' => true]],
    ['name' => 'grafik_zmien', 'description' => "PODGLĄD zmian w grafiku – niczego nie zapisuje. Zwraca listę zmian i kod; zapis dopiero narzędziem „zatwierdz” po zgodzie użytkownika. Akcje:\n- dodaj: {akcja:'dodaj', data, pracownik_id, rodzaj, procent?, zamowienie_id?, notatka?} – dopisuje wpis (inne wpisy tego dnia zostają);\n- ustaw_dzien: {akcja:'ustaw_dzien', data, pracownik_id, wpisy:[{rodzaj, procent?, zamowienie_id?, notatka?}]} – zastępuje cały dzień pracownika (pusta lista = wyczyść dzień);\n- zmien: {akcja:'zmien', id, ...pola do zmiany};\n- usun: {akcja:'usun', id}.\nRodzaj: montaz | warsztat (wymagają zamowienie_id) | urlop | wolne | l4 | inne. Czas pracy jako procent: 100 = 8 h (domyślnie), np. 125 = 10 h, 150 = 12 h; suma pracownika w dniu ≤ 200 (16 h). Nadgodziny wpisuj procentem ponad 100 zamiast notatki. Najwyżej 600 zmian w paczce.",
      'inputSchema' => ['type' => 'object', 'properties' => ['opis' => ['type' => 'string', 'description' => 'Krótki opis paczki, np. „grafik grudzień 2026 z pliku Daniela”'], 'zmiany' => ['type' => 'array', 'items' => ['type' => 'object']]], 'required' => ['zmiany']]],
    ['name' => 'przypisania_zmien', 'description' => "PODGLĄD zmian przypisań monterów do zamówień – niczego nie zapisuje; zapis narzędziem „zatwierdz”. Zmiany: [{akcja:'dodaj'|'usun', zamowienie_id, pracownik_id}].",
      'inputSchema' => ['type' => 'object', 'properties' => ['opis' => ['type' => 'string'], 'zmiany' => ['type' => 'array', 'items' => ['type' => 'object']]], 'required' => ['zmiany']]],
    ['name' => 'statusy', 'description' => 'Lista statusów zamówień w panelu (id i nazwa).', 'inputSchema' => ['type' => 'object', 'properties' => new stdClass()], 'annotations' => ['readOnlyHint' => true]],
    ['name' => 'zamowienie', 'description' => 'Pełna karta zamówienia: klient i kontakt, adres, przedmiot, uwagi, status, daty, osoba rozpisująca, monterzy, wartość i wpłaty (jeśli konto ma dostęp do finansów), uwagi wewnętrzne i ostatnie zmiany.',
      'inputSchema' => ['type' => 'object', 'properties' => ['zamowienie_id' => ['type' => 'integer']], 'required' => ['zamowienie_id']], 'annotations' => ['readOnlyHint' => true]],
    ['name' => 'zamowienia_zmien', 'description' => "PODGLĄD zmian w zamówieniach (zapis narzędziem „zatwierdz”). zmiany: [{zamowienie_id, pola:{...}}]. Pola: status (nazwa lub id z „statusy”), przedmiot, uwagi_klienta, data_umowy, data_montazu, nowa_data_montazu, termin_pomiaru (RRRR-MM-DD, null = wyczyść), pomiar_wykonany (true/false), osoba_rozpisujaca_id, imie, nazwisko, telefon, email, ulica, nr, kod_pocztowy, miasto. Statusy panelu nie wysyłają maili do klientów (osoba rozpisująca dostaje powiadomienie).",
      'inputSchema' => ['type' => 'object', 'properties' => ['opis' => ['type' => 'string'], 'zmiany' => ['type' => 'array', 'items' => ['type' => 'object']]], 'required' => ['zmiany']]],
    ['name' => 'uwagi_dodaj', 'description' => 'PODGLĄD dodania uwag (komentarzy wewnętrznych) do zamówień; zapis narzędziem „zatwierdz”. uwagi: [{zamowienie_id, tekst}]. Autorem będzie zalogowana osoba.',
      'inputSchema' => ['type' => 'object', 'properties' => ['opis' => ['type' => 'string'], 'uwagi' => ['type' => 'array', 'items' => ['type' => 'object']]], 'required' => ['uwagi']]],
    ['name' => 'wplaty_dodaj', 'description' => 'PODGLĄD dodania wpłat do zamówień; zapis narzędziem „zatwierdz”. wplaty: [{zamowienie_id, data (RRRR-MM-DD), kwota (zł), opis}].',
      'inputSchema' => ['type' => 'object', 'properties' => ['opis' => ['type' => 'string'], 'wplaty' => ['type' => 'array', 'items' => ['type' => 'object']]], 'required' => ['wplaty']]],
    ['name' => 'zamowienia_zakoncz', 'description' => 'PODGLĄD zakończenia zamówień (przeniesienie do „zakończonych” z miesiącem rozliczenia); zapis narzędziem „zatwierdz”. zamowienia: [{zamowienie_id, rok?, miesiac?}] – bez roku/miesiąca: bieżący.',
      'inputSchema' => ['type' => 'object', 'properties' => ['opis' => ['type' => 'string'], 'zamowienia' => ['type' => 'array', 'items' => ['type' => 'object']]], 'required' => ['zamowienia']]],
    ['name' => 'zatwierdz', 'description' => 'Zapisuje w panelu paczkę zmian przygotowaną przez grafik_zmien albo przypisania_zmien. Używaj po zgodzie użytkownika na pokazany podgląd – stała zgoda (np. „zmiany grafiku zapisuj od razu”) też się liczy. Kod jest ważny 30 minut i działa raz.',
      'inputSchema' => ['type' => 'object', 'properties' => ['kod' => ['type' => 'string']], 'required' => ['kod']],
      'annotations' => ['destructiveHint' => true]],
    ['name' => 'historia', 'description' => 'Ostatnie zapisane paczki zmian z konektora (numer, kiedy, kto, opis, stan) – do sprawdzenia i ewentualnego cofnięcia.',
      'inputSchema' => ['type' => 'object', 'properties' => ['limit' => ['type' => 'integer', 'default' => 20]]],
      'annotations' => ['readOnlyHint' => true]],
    ['name' => 'cofnij', 'description' => 'Cofa zapisaną paczkę zmian (numer z „historia”). Przywraca stan sprzed paczki; wiersze zmienione później w panelu pomija i je wypisuje. Używaj tylko na wyraźną prośbę użytkownika.',
      'inputSchema' => ['type' => 'object', 'properties' => ['paczka' => ['type' => 'integer']], 'required' => ['paczka']],
      'annotations' => ['destructiveHint' => true]],
    // ── Harmonogram AI (tylko HARMONOGRAM_UZYTKOWNICY) – te same dane co zakładka harmonogram_ai.html ──
    ['name' => 'harmonogram_czat', 'description' => 'Wspólny czat zakładki Harmonogram AI w panelu (Kamil, Daniel i AI panelu): ostatnie wiadomości z autorem i datą oraz propozycje zmian z ich stanem. Czytaj na początku rozmowy o planowaniu, żeby kontynuować ustalenia.',
      'inputSchema' => ['type' => 'object', 'properties' => ['limit' => ['type' => 'integer', 'default' => 30, 'description' => 'Ile ostatnich wiadomości (max 200)'], 'od_id' => ['type' => 'integer', 'description' => 'Tylko wiadomości o id większym niż to']]],
      'annotations' => ['readOnlyHint' => true]],
    ['name' => 'harmonogram_napisz', 'description' => 'Dopisuje wiadomość do czatu w zakładce Harmonogram AI (używanego sporadycznie). Decyzje zapisuj raczej jako „harmonogram_ustalenie_dodaj”. AI panelu nie odpowiada automatycznie na takie wpisy.',
      'inputSchema' => ['type' => 'object', 'properties' => ['tresc' => ['type' => 'string']], 'required' => ['tresc']]],
    ['name' => 'harmonogram_przeglad', 'description' => 'Przegląd Harmonogramu AI: etapy zleceń w zakresie dat (rozpiska, zamówienie materiałów, dostawa, produkcja, montaż – plan/fakt, godziny, osoby, status), otwarte pytania od AI, dostawy z poczty zamowienia@ (przypisane i do przypisania), obciążenie (godziny potrzebne vs dostępne z grafiku) i koszty API.',
      'inputSchema' => ['type' => 'object', 'properties' => ['od' => ['type' => 'string', 'description' => 'RRRR-MM-DD, domyślnie dziś'], 'do' => ['type' => 'string', 'description' => 'RRRR-MM-DD, domyślnie +8 tygodni'], 'zamowienie_id' => ['type' => 'integer']]],
      'annotations' => ['readOnlyHint' => true]],
    ['name' => 'harmonogram_etapy_zmien', 'description' => "Zmiany etapów zleceń w Harmonogramie AI (Kamil i Daniel: zapis od razu, ślad w dzienniku). zmiany: [{zamowienie_id, etap (rozpiska|zamowienie|dostawa|produkcja|montaz), plan_od?, plan_do?, fakt_od?, fakt_do?, godziny?, osoby?, status? (planowany|w_toku|zrobiony|przesuniety), notatka?, usun?: true}]. Podawaj tylko zmieniane pola.",
      'inputSchema' => ['type' => 'object', 'properties' => ['opis' => ['type' => 'string'], 'zmiany' => ['type' => 'array', 'items' => ['type' => 'object']]], 'required' => ['zmiany']]],
    ['name' => 'harmonogram_dostawy_zmien', 'description' => "Zmiany dostaw z poczty zamowienia@ (przypisanie maila/dostawy do zlecenia, termin, status); Kamil i Daniel: zapis od razu, ślad w dzienniku. Numery dostaw (dostawa_id) bierz z „harmonogram_przeglad” (pola dostawy i do_przypisania). zmiany: [{dostawa_id, zamowienie_id? (null = nie dotyczy żadnego zlecenia), termin_dostawy? (RRRR-MM-DD), status? (zamowione|potwierdzone|dostarczone|anulowane)}].",
      'inputSchema' => ['type' => 'object', 'properties' => ['opis' => ['type' => 'string'], 'zmiany' => ['type' => 'array', 'items' => ['type' => 'object']]], 'required' => ['zmiany']]],
    ['name' => 'harmonogram_zatwierdz', 'description' => 'Zapisuje propozycję z „harmonogram_etapy_zmien” albo „harmonogram_dostawy_zmien” (kod). Po zgodzie użytkownika – stała zgoda (np. „zmiany grafiku i dostaw zapisuj od razu”) też się liczy. Informacja o zapisie pojawia się we wspólnym czacie w panelu i da się ją tam cofnąć.',
      'inputSchema' => ['type' => 'object', 'properties' => ['kod' => ['type' => 'string']], 'required' => ['kod']],
      'annotations' => ['destructiveHint' => true]],
    ['name' => 'harmonogram_instrukcja', 'description' => 'INSTRUKCJA PRACY dla Claude Kamila i Daniela (zasady, jak wpisywać dane do panelu, ludzie i ekipy, bieżące ustalenia i plan). Wywołaj NA POCZĄTKU KAŻDEJ rozmowy i stosuj się do niej. Aktualizuje ją Claude na serwerze.',
      'inputSchema' => ['type' => 'object', 'properties' => new stdClass()], 'annotations' => ['readOnlyHint' => true]],
    ['name' => 'harmonogram_ustalenia', 'description' => 'WSPÓLNE USTALENIA Kamila i Daniela (ich czaty Claude są osobne – to jest ich wspólna pamięć): decyzje o grafiku, ekipach, terminach, zasadach. Czytaj NA POCZĄTKU każdej rozmowy o planowaniu.',
      'inputSchema' => ['type' => 'object', 'properties' => ['z_nieaktualnymi' => ['type' => 'boolean', 'default' => false], 'limit' => ['type' => 'integer', 'default' => 150]]], 'annotations' => ['readOnlyHint' => true]],
    ['name' => 'harmonogram_ustalenie_dodaj', 'description' => 'Zapisuje nowe ustalenie (krótko: co ustalono, kogo/czego dotyczy, od kiedy), np. „Od 04.01 Genek tylko stolarnia – Kamil”. Używaj, gdy w rozmowie zapada decyzja, którą powinna znać druga osoba. Gdy dotyczy KONKRETNEGO ZLECENIA (braki, gdzie co jest, kto i kiedy coś dowiezie/zamontuje/poprawi) – ZAWSZE podaj zamowienie_id: ustalenie pokazuje się wtedy na karcie zamówienia w „Ustaleniach zlecenia”. Jedno zlecenie = jedno ustalenie; konkretnie: co, kto, kiedy, np. „Brak cokołów – znalazły się na lakierni; Wojtek zamontuje je 29.12 – Daniel”.',
      'inputSchema' => ['type' => 'object', 'properties' => ['tresc' => ['type' => 'string'], 'zamowienie_id' => ['type' => 'integer', 'description' => 'Numer zlecenia – podawaj zawsze, gdy ustalenie dotyczy zlecenia']], 'required' => ['tresc']]],
    ['name' => 'harmonogram_ustalenie_nieaktualne', 'description' => 'Oznacza ustalenie jako nieaktualne (zastąpione nowym albo odwołane).',
      'inputSchema' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']], 'required' => ['id']]],
    ['name' => 'harmonogram_dziennik', 'description' => 'Dziennik zmian w panelu: kto, kiedy, skąd (Claude Kamila/Daniela, strona, czat AI, poczta, WhatsApp) i co zmienił; numer wpisu służy do cofnięcia. Filtry: zlecenie, dzień, osoba.',
      'inputSchema' => ['type' => 'object', 'properties' => ['zamowienie_id' => ['type' => 'integer'], 'dzien' => ['type' => 'string', 'description' => 'RRRR-MM-DD'], 'pracownik_id' => ['type' => 'integer', 'description' => 'id osoby, która zmieniała'], 'limit' => ['type' => 'integer', 'default' => 50]]],
      'annotations' => ['readOnlyHint' => true]],
    ['name' => 'harmonogram_cofnij', 'description' => 'Cofa zmianę z dziennika (numer wpisu). Przywraca stan sprzed niej; wiersze zmienione później pomija i je wypisuje. Tylko na wyraźną prośbę.',
      'inputSchema' => ['type' => 'object', 'properties' => ['wpis' => ['type' => 'integer']], 'required' => ['wpis']], 'annotations' => ['destructiveHint' => true]],
    ['name' => 'harmonogram_do_decyzji', 'description' => 'TYLKO KAMIL: co czeka na jego decyzję – zmiany od Daniela wymagające zatwierdzenia, modernizacje panelu, sugestie AI.',
      'inputSchema' => ['type' => 'object', 'properties' => new stdClass()], 'annotations' => ['readOnlyHint' => true]],
    ['name' => 'harmonogram_decyzja', 'description' => 'TYLKO KAMIL: decyzja w sprawie pozycji z „harmonogram_do_decyzji”. rodzaj i id dokładnie jak na liście; decyzja: tak|nie; komentarz opcjonalny. Zatwierdzona zmiana zapisuje się od razu.',
      'inputSchema' => ['type' => 'object', 'properties' => ['rodzaj' => ['type' => 'string', 'enum' => ['oczekujaca', 'propozycja', 'zmiana', 'sugestia']], 'id' => ['type' => 'string'], 'decyzja' => ['type' => 'string', 'enum' => ['tak', 'nie']], 'komentarz' => ['type' => 'string']], 'required' => ['rodzaj', 'id', 'decyzja']]],
    ['name' => 'harmonogram_raporty', 'description' => 'Raporty z montaży od monterów (WhatsApp – tekst, głosówki, zdjęcia, złożone przez AI): zlecenie, co zrobiono, postęp %, problemy, brakujące materiały, do dorobienia, oryginalne wiadomości. Filtry: dzień, od dnia, zlecenie, tylko niesprawdzone.',
      'inputSchema' => ['type' => 'object', 'properties' => ['dzien' => ['type' => 'string', 'description' => 'RRRR-MM-DD'], 'od' => ['type' => 'string', 'description' => 'RRRR-MM-DD'], 'zamowienie_id' => ['type' => 'integer'],
        'tylko_niesprawdzone' => ['type' => 'boolean'], 'limit' => ['type' => 'integer', 'default' => 40]]], 'annotations' => ['readOnlyHint' => true]],
    ['name' => 'harmonogram_do_dorobienia', 'description' => 'Lista rzeczy do dorobienia/poprawienia w stolarni zgłoszonych przez monterów (domyślnie tylko nowe). Np. „co jest do dorobienia na jutro?”.',
      'inputSchema' => ['type' => 'object', 'properties' => ['zamowienie_id' => ['type' => 'integer'], 'wszystkie' => ['type' => 'boolean', 'description' => 'także przeniesione/zrobione/odrzucone']]], 'annotations' => ['readOnlyHint' => true]],
    ['name' => 'harmonogram_dorobienie_zmien', 'description' => 'Zmiana pozycji do dorobienia (zapis od razu, ślad w dzienniku): stan nowe|zrobione|odrzucone, poprawka opisu, ilości, pilności lub zlecenia. Przeniesienie do modułu Poprawek zlecenia robi człowiek w panelu (zmienia status zlecenia).',
      'inputSchema' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer'], 'stan' => ['type' => 'string', 'enum' => ['nowe', 'zrobione', 'odrzucone']], 'zamowienie_id' => ['type' => 'integer'],
        'co' => ['type' => 'string'], 'opis' => ['type' => 'string'], 'ilosc' => ['type' => 'string'], 'pilne' => ['type' => 'boolean']], 'required' => ['id']]],
    ['name' => 'harmonogram_whatsapp_napisz', 'description' => 'WYSYŁA WIADOMOŚĆ WHATSAPP od panelu do osoby z listy numerów WhatsApp (pracownik_id z „pracownicy”: Daniel, monterzy, Wadim, Bartek i inni) – np. gdy Kamil każe „napisz Danielowi…”, „przypomnij Bartkowi…”. Działa, gdy ta osoba pisała do panelu w ostatnich 24 h (zasada WhatsApp); inaczej narzędzie zwróci błąd – wtedy zaproponuj sprawę w „Do zrobienia”. Pisz krótko, w języku odbiorcy, podpis: od kogo (np. „– Kamil przez panel”). Tylko na wyraźne polecenie użytkownika.',
      'inputSchema' => ['type' => 'object', 'properties' => ['pracownik_id' => ['type' => 'integer'], 'tresc' => ['type' => 'string']], 'required' => ['pracownik_id', 'tresc']]],
    ['name' => 'harmonogram_zlecenia', 'description' => 'Kolejka zleceń zmian w panelu (nowe funkcje, widoki, poprawki) – numer ZZ-NNNN, tytuł, kto zlecił, priorytet, status (nowe, w_realizacji, zrobione, odrzucone) i opis.',
      'inputSchema' => ['type' => 'object', 'properties' => ['status' => ['type' => 'string', 'description' => 'Filtr statusu; puste = wszystkie']]],
      'annotations' => ['readOnlyHint' => true]],
    ['name' => 'harmonogram_zlecenie_dodaj', 'description' => 'Dodaje zlecenie zmiany w panelu (nowa funkcja, pole, widok, raport, poprawka), gdy czegoś nie da się zrobić dostępnymi narzędziami. Realizuje je programista (sesja Claude Code panelu) po akceptacji Kamila; Kamil dostaje maila. Opisz konkretnie: co, gdzie w panelu, dla kogo, przykład.',
      'inputSchema' => ['type' => 'object', 'properties' => ['tytul' => ['type' => 'string'], 'opis' => ['type' => 'string'], 'uzasadnienie' => ['type' => 'string'], 'przyklad' => ['type' => 'string'], 'priorytet' => ['type' => 'string', 'enum' => ['niski', 'sredni', 'wysoki']]], 'required' => ['tytul', 'opis']]],
  ], mcp_przeb_narzedzia());
}
function mcp_przeb_narzedzia(): array { require_once __DIR__ . '/przeb_mcp.php'; return przeb_mcp_narzedzia(); }

// ── Harmonogram AI w konektorze ──
function mcp_harm(PDO $pdo, array $user, string $nazwa, array $a): array {
  require_once __DIR__ . '/harmonogram.php';
  if (!harm_moze($user)) throw new McpBlad('Harmonogram AI jest dostępny tylko dla Kamila i Daniela.');
  harm_schemat($pdo);
  try {
    switch ($nazwa) {
      case 'harmonogram_czat':
        $lim = max(1, min(200, (int)($a['limit'] ?? 30)));
        $st = $pdo->prepare("SELECT id, autor, rola, tresc, akcje_json, DATE_FORMAT(utworzono,'%Y-%m-%d %H:%i') kiedy FROM harm_czat WHERE id > ? ORDER BY id DESC LIMIT {$lim}");
        $st->execute([(int)($a['od_id'] ?? 0)]);
        $w = array_reverse($st->fetchAll(PDO::FETCH_ASSOC));
        foreach ($w as &$m) { $ak = json_decode((string)$m['akcje_json'], true) ?: []; unset($m['akcje_json']);
          if ($ak) $m['propozycje'] = array_map(fn($x) => trim(($x['opis'] ?? '') . ' [' . ($x['stan'] ?? 'czeka na zatwierdzenie') . ']'), $ak); }
        return ['wiadomosci' => $w, 'uwaga' => 'Propozycje „czeka na zatwierdzenie” zatwierdza się przyciskiem w zakładce Harmonogram AI w panelu.'];
      case 'harmonogram_napisz':
        $t = trim((string)($a['tresc'] ?? '')); if ($t === '') throw new McpBlad('Pusta wiadomość.');
        $pdo->prepare("INSERT INTO harm_czat(user_id,autor,rola,tresc,utworzono) VALUES(?,?,'user',?,NOW())")->execute([(int)$user['id'], $user['full_name'] . ' (przez Claude)', mb_substr($t, 0, 8000)]);
        harm_dziennik($pdo, $user, 'konektor_czat', 'Wiadomość z konektora do czatu');
        return ['ZAPISANO' => true, 'id' => (int)$pdo->lastInsertId()];
      case 'harmonogram_przeglad':
        $od = !empty($a['od']) ? harm_data($a['od'], 'od') : date('Y-m-d'); $do = !empty($a['do']) ? harm_data($a['do'], 'do') : date('Y-m-d', strtotime('+8 weeks'));
        $f = ['od' => $od, 'do' => $do]; if (!empty($a['zamowienie_id'])) $f = ['zamowienie_id' => (int)$a['zamowienie_id']];
        return ['etapy' => harm_etapy_lista($pdo, $f), 'pytania_otwarte' => harm_pytania_otwarte($pdo),
          'dostawy' => harm_dostawy_lista($pdo, ['od' => $od, 'do' => $do]), 'do_przypisania' => harm_dostawy_lista($pdo, ['tylko_do_przypisania' => 1]),
          'obciazenie' => harm_obciazenie($pdo, 4), 'koszty_api' => harm_koszty_tekst(harm_koszty($pdo))];
      case 'harmonogram_etapy_zmien':
        $w = harm_t_etapy_zmien($pdo, $user, $a);
        $w['PODGLAD'] = 'Nic jeszcze nie zapisano. Pokaż zmiany użytkownikowi; po jego zgodzie wywołaj „harmonogram_zatwierdz” z tym kodem.';
        return $w;
      case 'harmonogram_dostawy_zmien':
        $w = harm_t_dostawa_zmien($pdo, $user, $a);
        $w['PODGLAD'] = 'Nic jeszcze nie zapisano. Zapis: „harmonogram_zatwierdz” z tym kodem (po zgodzie użytkownika albo od razu, jeśli dał stałą zgodę).';
        return $w;
      case 'harmonogram_zatwierdz':
        $kod = (string)($a['kod'] ?? ''); $w = harm_zatwierdz($pdo, $user, $kod);
        $wpis = harm_zmiana_zapisz($pdo, $user, 'claude', 'zmiana', $w['opis'], [], 'harm', $kod);
        return $w + ['ZAPISANO' => true, 'wpis_dziennika' => $wpis];
      case 'harmonogram_zlecenia':
        $s = trim((string)($a['status'] ?? ''));
        $st = $pdo->prepare("SELECT CONCAT('ZZ-',LPAD(id,4,'0')) numer, tytul, autor, priorytet, status, DATE_FORMAT(utworzono,'%Y-%m-%d %H:%i') utworzono, DATE_FORMAT(zmieniono,'%Y-%m-%d %H:%i') zmieniono, opis FROM harm_zlecenia_zmian" . ($s !== '' ? ' WHERE status=?' : '') . ' ORDER BY id DESC LIMIT 100');
        $st->execute($s !== '' ? [$s] : []);
        return ['zlecenia' => $st->fetchAll(PDO::FETCH_ASSOC)];
      case 'harmonogram_zlecenie_dodaj':
        return harm_t_zlecenie($pdo, $user, $a + ['_zrodlo' => 'konektor Claude']);
      case 'harmonogram_instrukcja':
        $t = (string)harm_stan($pdo, 'instrukcja_sesji', '');
        return ['instrukcja' => $t !== '' ? $t : 'Brak instrukcji – czytaj harmonogram_ustalenia i przebieg_sprawy.', 'dzis' => date('Y-m-d')];
      case 'harmonogram_ustalenia':
        return ['ustalenia' => harm_ustalenia_lista($pdo, !empty($a['z_nieaktualnymi']), (int)($a['limit'] ?? 150)),
          'uwaga' => 'Wspólne ustalenia Kamila i Daniela (ich czaty Claude są osobne). Nowsze ustalenie ma pierwszeństwo przed starszym.'];
      case 'harmonogram_ustalenie_dodaj':
        $nr = harm_ustalenie_dodaj($pdo, $user, (string)($a['tresc'] ?? ''), (int)($a['zamowienie_id'] ?? 0) ?: null, 'claude');
        return ['ZAPISANO' => true, 'id' => $nr];
      case 'harmonogram_ustalenie_nieaktualne':
        harm_ustalenie_nieaktualne($pdo, $user, (int)($a['id'] ?? 0)); return ['ZAPISANO' => true];
      case 'harmonogram_dziennik':
        return ['zmiany' => harm_zmiany_lista($pdo, ['zlecenie' => $a['zamowienie_id'] ?? null, 'dzien' => $a['dzien'] ?? null, 'kto' => $a['pracownik_id'] ?? null, 'limit' => $a['limit'] ?? 50])];
      case 'harmonogram_cofnij':
        return harm_zmiana_cofnij($pdo, $user, (int)($a['wpis'] ?? 0), 'claude');
      case 'harmonogram_do_decyzji':
        if (!harm_moze_zatwierdzac($user)) throw new McpBlad('Lista decyzji jest dla Kamila.');
        return ['do_decyzji' => harm_do_zatwierdzenia($pdo)];
      case 'harmonogram_decyzja':
        $r = harm_decyzja($pdo, $user, (string)($a['rodzaj'] ?? ''), (string)($a['id'] ?? ''), ($a['decyzja'] ?? '') === 'tak', (string)($a['komentarz'] ?? ''), 'claude');
        return ['ZAPISANO' => true, 'opis' => $r['opis'], 'informacja' => !empty($r['sugestia']) ? 'Sugestia zaakceptowana – wykonaj ją teraz dostępnymi narzędziami, jeśli to zmiana danych.' : ''];
      case 'harmonogram_raporty':
        require_once __DIR__ . '/whatsapp.php';
        $r = wa_raporty($pdo, ['dzien' => $a['dzien'] ?? null, 'od' => $a['od'] ?? null, 'zlecenie' => $a['zamowienie_id'] ?? null, 'niesprawdzone' => !empty($a['tylko_niesprawdzone']), 'limit' => $a['limit'] ?? 40]);
        foreach ($r as &$x) { $x['wiadomosci'] = array_map(fn($w) => ($w['kierunek'] === 'in' ? 'monter' : 'my') . " {$w['g']}: " . ($w['transkrypcja'] ? 'głosówka: ' . $w['transkrypcja'] : ($w['tekst'] ?: '[' . $w['typ'] . ']')), $x['wiadomosci']); unset($x['telefon']); }
        return ['raporty' => $r, 'uwaga' => 'Raporty monterów z WhatsApp (AI złożyło je z wiadomości, zdjęć i głosówek). Zdjęcia są w panelu: Harmonogram AI → Raporty z montaży.'];
      case 'harmonogram_do_dorobienia':
        require_once __DIR__ . '/whatsapp.php';
        return ['pozycje' => wa_do_dorobienia($pdo, ['wszystkie' => !empty($a['wszystkie']), 'zlecenie' => $a['zamowienie_id'] ?? null]), 'stany' => WA_DOROBIENIE_STAN];
      case 'harmonogram_dorobienie_zmien':
        require_once __DIR__ . '/whatsapp.php';
        return wa_dorobienie_zmien($pdo, $user, (int)($a['id'] ?? 0), array_intersect_key($a, array_flip(['stan', 'zamowienie_id', 'co', 'opis', 'ilosc', 'pilne'])), 'claude');
      case 'harmonogram_whatsapp_napisz':
        require_once __DIR__ . '/whatsapp.php';
        $n = null;
        if (!empty($a['pracownik_id'])) { $st = $pdo->prepare('SELECT telefon FROM wa_numery WHERE user_id=? AND aktywny=1 LIMIT 1'); $st->execute([(int)$a['pracownik_id']]); $n = $st->fetchColumn() ?: null; }
        if (!$n) throw new McpBlad('Ten pracownik nie ma numeru WhatsApp w panelu (Harmonogram AI → WhatsApp – numery).');
        try { return wa_napisz($pdo, $user, $n, (string)($a['tresc'] ?? ''), $GLOBALS['harm_zrodlo'] ?? 'claude'); } catch (WaBlad $e) { throw new McpBlad($e->getMessage()); }
    }
  } catch (HarmBlad $e) { throw new McpBlad($e->getMessage()); }
  throw new McpBlad('Nieznane narzędzie.');
}

/** Wejście konektora. Kamil i Daniel: zmiany zapisują się od razu albo czekają na decyzję Kamila (harm_konektor_zmiana); ślad w dzienniku zmian. */
function mcp_wywolaj(PDO $pdo, array $user, string $nazwa, array $a): array {
  if (in_array($nazwa, ['grafik_zmien', 'przypisania_zmien', 'zamowienia_zmien', 'uwagi_dodaj', 'wplaty_dodaj', 'zamowienia_zakoncz', 'harmonogram_etapy_zmien', 'harmonogram_dostawy_zmien'], true)) {
    require_once __DIR__ . '/harmonogram.php';
    if (harm_moze($user)) { try { return harm_konektor_zmiana($pdo, $user, $nazwa, $a); } catch (HarmBlad $e) { throw new McpBlad($e->getMessage()); } }
  }
  return mcp_wywolaj_wew($pdo, $user, $nazwa, $a);
}
function mcp_wywolaj_wew(PDO $pdo, array $user, string $nazwa, array $a): array {
  switch ($nazwa) {
    case 'pracownicy': return mcp_t_pracownicy($pdo, $a);
    case 'zamowienia_szukaj': return mcp_t_zamowienia($pdo, $a);
    case 'grafik': return mcp_t_grafik($pdo, $a);
    case 'zestawienie_dni': return mcp_t_zestawienie($pdo, $a);
    case 'przypisania': return mcp_t_przypisania($pdo, $a);
    case 'grafik_zmien': return mcp_t_grafik_zmien($pdo, $user, $a);
    case 'przypisania_zmien': return mcp_t_przypisania_zmien($pdo, $user, $a);
    case 'statusy': return mcp_t_statusy($pdo);
    case 'zamowienie': return mcp_t_zamowienie($pdo, $user, $a);
    case 'zamowienia_zmien': return mcp_t_zamowienia_zmien($pdo, $user, $a);
    case 'uwagi_dodaj': return mcp_t_uwagi_dodaj($pdo, $user, $a);
    case 'wplaty_dodaj': return mcp_t_wplaty_dodaj($pdo, $user, $a);
    case 'zamowienia_zakoncz': return mcp_t_zamowienia_zakoncz($pdo, $user, $a);
    case 'zatwierdz': return mcp_t_zatwierdz($pdo, $user, $a);
    case 'historia': return mcp_t_historia($pdo, $a);
    case 'cofnij': return mcp_t_cofnij($pdo, $user, $a);
    case 'harmonogram_czat': case 'harmonogram_napisz': case 'harmonogram_przeglad': case 'harmonogram_etapy_zmien': case 'harmonogram_dostawy_zmien':
    case 'harmonogram_zatwierdz': case 'harmonogram_zlecenia': case 'harmonogram_zlecenie_dodaj':
    case 'harmonogram_instrukcja': case 'harmonogram_ustalenia': case 'harmonogram_ustalenie_dodaj': case 'harmonogram_ustalenie_nieaktualne': case 'harmonogram_dziennik': case 'harmonogram_cofnij':
    case 'harmonogram_do_decyzji': case 'harmonogram_decyzja':
    case 'harmonogram_raporty': case 'harmonogram_do_dorobienia': case 'harmonogram_dorobienie_zmien': case 'harmonogram_whatsapp_napisz': return mcp_harm($pdo, $user, $nazwa, $a);
  }
  if (str_starts_with($nazwa, 'przebieg_')) {
    require_once __DIR__ . '/przeb_mcp.php';
    try { return przeb_mcp_wykonaj($pdo, $user, $nazwa, $a, 'claude'); } catch (HarmBlad $e) { throw new McpBlad($e->getMessage()); }
  }
  throw new McpBlad("Nieznane narzędzie: {$nazwa}");
}

// ── odczyt ──
function mcp_t_pracownicy(PDO $pdo, array $a): array {
  $w = []; $p = [];
  if (($a['tylko_aktywni'] ?? true) !== false) $w[] = 'COALESCE(u.is_active,1)=1';
  if (trim((string)($a['szukaj'] ?? '')) !== '') { $w[] = 'u.full_name LIKE ?'; $p[] = '%' . trim($a['szukaj']) . '%'; }
  $st = $pdo->prepare('SELECT u.id, u.full_name imie_nazwisko, r.name rola, COALESCE(u.is_active,1) aktywny FROM users u LEFT JOIN roles r ON r.id=u.role_id' . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . ' ORDER BY r.name, u.full_name');
  $st->execute($p);
  return ['pracownicy' => $st->fetchAll(PDO::FETCH_ASSOC)];
}
function mcp_t_zamowienia(PDO $pdo, array $a): array {
  $w = ['COALESCE(o.is_deleted,0)=0']; $p = [];
  if (($a['tylko_aktywne'] ?? true) !== false) { $w[] = 'COALESCE(o.is_finished,0)=0'; $w[] = "NOT EXISTS (SELECT 1 FROM order_statuses sx WHERE sx.id=o.status_id AND LOWER(sx.name) LIKE '%zakończ%')"; }
  $q = trim((string)($a['szukaj'] ?? ''));
  if ($q !== '') {
    if (ctype_digit($q)) { $w[] = 'o.id=?'; $p[] = (int)$q; }
    else { $w[] = "(CONCAT(COALESCE(o.client_first_name,''),' ',COALESCE(o.client_last_name,'')) LIKE ? OR o.install_city LIKE ? OR o.item_description LIKE ?)"; array_push($p, "%$q%", "%$q%", "%$q%"); }
  }
  $lim = max(1, min(100, (int)($a['limit'] ?? 30)));
  $st = $pdo->prepare("SELECT o.id, TRIM(CONCAT(COALESCE(o.client_first_name,''),' ',COALESCE(o.client_last_name,''))) klient, o.install_city miasto,
      LEFT(o.item_description,160) przedmiot, s.name status, DATE_FORMAT(o.install_date,'%Y-%m-%d') data_montazu, DATE_FORMAT(o.install_date_new,'%Y-%m-%d') nowa_data_montazu,
      DATE_FORMAT(o.measure_due_date,'%Y-%m-%d') termin_pomiaru, u.full_name rozpisujacy, COALESCE(o.is_finished,0) zakonczone,
      (SELECT GROUP_CONCAT(CONCAT(mu.full_name,' (id ',mu.id,')') ORDER BY mu.full_name SEPARATOR ', ') FROM order_assignees oa JOIN users mu ON mu.id=oa.user_id WHERE oa.order_id=o.id) monterzy
    FROM orders o LEFT JOIN order_statuses s ON s.id=o.status_id LEFT JOIN users u ON u.id=o.scheduler_id
    WHERE " . implode(' AND ', $w) . " ORDER BY COALESCE(o.install_date_new,o.install_date,o.contract_date) DESC, o.id DESC LIMIT $lim");
  $st->execute($p);
  return ['zamowienia' => $st->fetchAll(PDO::FETCH_ASSOC)];
}
function mcp_t_grafik(PDO $pdo, array $a): array {
  [$od, $do] = mcp_zakres($a, 62);
  $w = 'w.work_date BETWEEN ? AND ?'; $p = [$od, $do];
  if (!empty($a['pracownik_id'])) { mcp_osoba($pdo, $a['pracownik_id']); $w .= ' AND w.user_id=?'; $p[] = (int)$a['pracownik_id']; }
  $st = $pdo->prepare("SELECT w.id, DATE_FORMAT(w.work_date,'%Y-%m-%d') data, w.user_id pracownik_id, u.full_name pracownik, w.work_mode, w.work_percent procent,
      NULLIF(w.order_id,0) zamowienie_id, TRIM(CONCAT(COALESCE(o.client_first_name,''),' ',COALESCE(o.client_last_name,''))) klient, w.note notatka
    FROM work_schedule_entries w LEFT JOIN users u ON u.id=w.user_id LEFT JOIN orders o ON o.id=w.order_id WHERE $w ORDER BY w.work_date, u.full_name, w.id");
  $st->execute($p);
  $wpisy = [];
  foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $r['dzien'] = MCP_DNI_TYG[(int)date('w', strtotime($r['data']))];
    $r['rodzaj'] = mcp_tryb_nazwa((string)$r['work_mode']); unset($r['work_mode']);
    $r['procent'] = (float)$r['procent'];
    if (!$r['zamowienie_id']) unset($r['klient']);
    $wpisy[] = $r;
  }
  return ['od' => $od, 'do' => $do, 'liczba_wpisow' => count($wpisy), 'wpisy' => $wpisy];
}
function mcp_t_zestawienie(PDO $pdo, array $a): array {
  [$od, $do] = mcp_zakres($a, 366);
  $w = 'w.work_date BETWEEN ? AND ?'; $p = [$od, $do];
  if (!empty($a['pracownik_id'])) { mcp_osoba($pdo, $a['pracownik_id']); $w .= ' AND w.user_id=?'; $p[] = (int)$a['pracownik_id']; }
  $st = $pdo->prepare("SELECT w.user_id, DATE_FORMAT(w.work_date,'%Y-%m-%d') d, w.work_mode, w.work_percent, w.order_id,
      TRIM(CONCAT(COALESCE(o.client_first_name,''),' ',COALESCE(o.client_last_name,''))) klient
    FROM work_schedule_entries w LEFT JOIN orders o ON o.id=w.order_id WHERE $w");
  $st->execute($p);
  $osoby = mcp_osoby($pdo); $wyn = []; $dni = [];
  foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $u = (int)$r['user_id']; $czesc = (float)$r['work_percent'] / 100; $rodzaj = mcp_tryb_nazwa((string)$r['work_mode']);
    if (!isset($wyn[$u])) $wyn[$u] = ['pracownik_id' => $u, 'pracownik' => $osoby[$u]['full_name'] ?? "#$u", 'dni_pracy' => 0, 'montaz' => 0, 'warsztat' => 0, 'urlop' => 0, 'wolne' => 0, 'l4' => 0, 'inne' => 0, 'nieznany_rodzaj' => 0, 'zamowienia' => []];
    $klucz = isset($wyn[$u][$rodzaj]) ? $rodzaj : 'nieznany_rodzaj';
    $wyn[$u][$klucz] += $czesc;
    if (in_array($rodzaj, ['montaz', 'warsztat'], true)) {
      $wyn[$u]['dni_pracy'] += $czesc;
      $z = (int)$r['order_id'];
      if (!isset($wyn[$u]['zamowienia'][$z])) $wyn[$u]['zamowienia'][$z] = ['zamowienie_id' => $z, 'klient' => $r['klient'], 'montaz' => 0, 'warsztat' => 0];
      $wyn[$u]['zamowienia'][$z][$rodzaj] += $czesc;
    }
    $dni[$u][$r['d']] = true;
  }
  $robocze = []; for ($t = strtotime($od); $t <= strtotime($do); $t += 86400) if ((int)date('N', $t) <= 5) $robocze[] = date('Y-m-d', $t);
  foreach ($wyn as $u => &$x) {
    foreach (['dni_pracy', 'montaz', 'warsztat', 'urlop', 'wolne', 'l4', 'inne', 'nieznany_rodzaj'] as $k) $x[$k] = round($x[$k], 2);
    $x['godziny_pracy'] = round($x['dni_pracy'] * 8, 1);
    $x['zamowienia'] = array_values(array_map(function ($z) { $z['montaz'] = round($z['montaz'], 2); $z['warsztat'] = round($z['warsztat'], 2); return $z; }, $x['zamowienia']));
    $x['dni_robocze_bez_wpisu'] = array_values(array_filter($robocze, fn($d) => empty($dni[$u][$d])));
  }
  unset($x);
  usort($wyn, fn($a1, $b1) => strcmp($a1['pracownik'], $b1['pracownik']));
  return ['od' => $od, 'do' => $do, 'dni_robocze_w_zakresie' => count($robocze), 'uwaga' => 'dni_pracy = montaż + warsztat; urlop/wolne/L4/inne osobno; „nieznany_rodzaj” to stare wpisy specjalne zapisane bez rodzaju', 'pracownicy' => array_values($wyn)];
}
function mcp_t_przypisania(PDO $pdo, array $a): array {
  $z = mcp_zamowienie($pdo, $a['zamowienie_id'] ?? 0);
  $st = $pdo->prepare('SELECT u.id pracownik_id, u.full_name pracownik FROM order_assignees a JOIN users u ON u.id=a.user_id WHERE a.order_id=? ORDER BY u.full_name');
  $st->execute([$z['id']]);
  return ['zamowienie_id' => (int)$z['id'], 'klient' => $z['klient'], 'monterzy' => $st->fetchAll(PDO::FETCH_ASSOC)];
}

// ── zmiany: grafik ──
function mcp_wpis_z_arg(PDO $pdo, array $e, string $data, int $userId): array {
  $rodzaj = strtolower(trim((string)($e['rodzaj'] ?? 'montaz')));
  $rodzaj = strtr($rodzaj, ['ż' => 'z', 'ą' => 'a']);
  if (!isset(MCP_TRYBY[$rodzaj])) throw new McpBlad("Nieznany rodzaj „{$rodzaj}”. Dozwolone: montaz, warsztat, urlop, wolne, l4, inne.");
  $mode = MCP_TRYBY[$rodzaj];
  $order = (int)($e['zamowienie_id'] ?? 0);
  if (in_array($mode, ['install', 'workshop'], true)) { if ($order <= 0) throw new McpBlad("Wpis {$data} ({$rodzaj}) wymaga zamowienie_id."); mcp_zamowienie($pdo, $order); }
  elseif ($order > 0) mcp_zamowienie($pdo, $order);
  $note = mb_substr(trim((string)($e['notatka'] ?? '')), 0, 255);
  return ['work_date' => $data, 'user_id' => $userId, 'order_id' => $order, 'work_mode' => $mode, 'work_percent' => mcp_procent($e['procent'] ?? 100), 'note' => $note];
}
function mcp_t_grafik_zmien(PDO $pdo, array $user, array $a): array {
  $zm = $a['zmiany'] ?? null;
  if (!is_array($zm) || !$zm) throw new McpBlad('Podaj listę „zmiany”.');
  if (count($zm) > MCP_MAKS_ZMIAN) throw new McpBlad('Za dużo zmian w jednej paczce (najwyżej ' . MCP_MAKS_ZMIAN . '). Podziel na mniejsze.');
  $plan = ['dodaj' => [], 'usun' => [], 'zmien' => []];   // usun/zmien: id → stary wiersz
  $dotkniete = [];   // user|data → true (do sprawdzenia sumy procentów)
  $pobierz = $pdo->prepare('SELECT id, DATE_FORMAT(work_date,"%Y-%m-%d") work_date, user_id, order_id, work_mode, work_percent, note FROM work_schedule_entries WHERE id=?');
  $dnia = $pdo->prepare('SELECT id, DATE_FORMAT(work_date,"%Y-%m-%d") work_date, user_id, order_id, work_mode, work_percent, note FROM work_schedule_entries WHERE user_id=? AND work_date=?');
  foreach ($zm as $i => $e) {
    if (!is_array($e)) throw new McpBlad("Zmiana nr " . ($i + 1) . " nie jest obiektem.");
    $akcja = (string)($e['akcja'] ?? '');
    $nr = 'Zmiana nr ' . ($i + 1) . ': ';
    try {
      if ($akcja === 'dodaj' || $akcja === 'ustaw_dzien') {
        $data = mcp_data($e['data'] ?? '', 'data'); $u = (int)($e['pracownik_id'] ?? 0); mcp_osoba($pdo, $u);
        if ($akcja === 'ustaw_dzien') {
          $dnia->execute([$u, $data]);
          foreach ($dnia->fetchAll(PDO::FETCH_ASSOC) as $s) $plan['usun'][(int)$s['id']] = $s;
          $wp = $e['wpisy'] ?? [];
          if (!is_array($wp)) throw new McpBlad('„wpisy” musi być listą.');
          foreach ($wp as $x) $plan['dodaj'][] = mcp_wpis_z_arg($pdo, (array)$x, $data, $u);
        } else {
          $plan['dodaj'][] = mcp_wpis_z_arg($pdo, $e, $data, $u);
        }
        $dotkniete["$u|$data"] = true;
      } elseif ($akcja === 'usun' || $akcja === 'zmien') {
        $id = (int)($e['id'] ?? 0);
        $pobierz->execute([$id]); $s = $pobierz->fetch(PDO::FETCH_ASSOC);
        if (!$s) throw new McpBlad("nie ma wpisu grafiku o id {$id}.");
        if ($akcja === 'usun') { $plan['usun'][$id] = $s; unset($plan['zmien'][$id]); }
        else {
          $nowy = ['work_date' => isset($e['data']) ? mcp_data($e['data'], 'data') : $s['work_date'], 'user_id' => isset($e['pracownik_id']) ? (int)mcp_osoba($pdo, $e['pracownik_id'])['id'] : (int)$s['user_id']];
          $baza = ['rodzaj' => $e['rodzaj'] ?? mcp_tryb_nazwa((string)$s['work_mode']), 'procent' => $e['procent'] ?? $s['work_percent'],
            'zamowienie_id' => array_key_exists('zamowienie_id', $e) ? $e['zamowienie_id'] : $s['order_id'], 'notatka' => array_key_exists('notatka', $e) ? $e['notatka'] : $s['note']];
          if ($baza['rodzaj'] === 'nieznany (stary wpis)') throw new McpBlad("wpis {$id} ma nieznany rodzaj – podaj „rodzaj”.");
          $plan['zmien'][$id] = ['przed' => $s, 'po' => mcp_wpis_z_arg($pdo, $baza, $nowy['work_date'], $nowy['user_id'])];
          $dotkniete[$s['user_id'] . '|' . $s['work_date']] = true; $dotkniete[$nowy['user_id'] . '|' . $nowy['work_date']] = true;
        }
        $dotkniete[$s['user_id'] . '|' . $s['work_date']] = true;
      } else throw new McpBlad("nieznana akcja „{$akcja}” (dozwolone: dodaj, ustaw_dzien, zmien, usun).");
    } catch (McpBlad $ex) { throw new McpBlad($nr . $ex->getMessage()); }
  }
  // suma procentów w każdym dotkniętym dniu po zmianach ≤ 100
  foreach (array_keys($dotkniete) as $k) {
    [$u, $d] = explode('|', $k); $suma = 0.0;
    $dnia->execute([(int)$u, $d]);
    foreach ($dnia->fetchAll(PDO::FETCH_ASSOC) as $s) { $id = (int)$s['id']; if (isset($plan['usun'][$id])) continue; $suma += isset($plan['zmien'][$id]) ? 0 : (float)$s['work_percent']; }
    foreach ($plan['zmien'] as $z) if ((int)$z['po']['user_id'] === (int)$u && $z['po']['work_date'] === $d) $suma += $z['po']['work_percent'];
    foreach ($plan['dodaj'] as $z) if ((int)$z['user_id'] === (int)$u && $z['work_date'] === $d) $suma += $z['work_percent'];
    if ($suma > 200.01) throw new McpBlad('Po zmianach ' . (mcp_osoby($pdo)[(int)$u]['full_name'] ?? "#$u") . " miałby {$d} łącznie " . round($suma, 2) . '% dnia (ponad 16 h). Popraw czas pracy.');
  }
  foreach (array_keys($plan['zmien']) as $id) if (isset($plan['usun'][$id])) unset($plan['zmien'][$id]);
  $n = count($plan['dodaj']) + count($plan['usun']) + count($plan['zmien']);
  if (!$n) throw new McpBlad('Brak zmian do zapisania.');
  $opis = mb_substr(trim((string)($a['opis'] ?? '')) ?: 'Zmiany w grafiku', 0, 200);
  $podglad = ['dodaj' => array_map(fn($w) => mcp_wpis_opis($pdo, $w), $plan['dodaj']),
    'usun' => array_map(fn($w) => '#' . $w['id'] . ' ' . mcp_wpis_opis($pdo, $w), array_values($plan['usun'])),
    'zmien' => array_map(fn($z) => '#' . $z['przed']['id'] . ' ' . mcp_wpis_opis($pdo, $z['przed']) . '  →  ' . mcp_wpis_opis($pdo, $z['po']), array_values($plan['zmien']))];
  return mcp_zapisz_podglad($pdo, $user, 'grafik', $opis, ['dodaj' => $plan['dodaj'], 'usun' => array_values($plan['usun']), 'zmien' => array_values($plan['zmien'])], $podglad);
}
function mcp_t_przypisania_zmien(PDO $pdo, array $user, array $a): array {
  $zm = $a['zmiany'] ?? null;
  if (!is_array($zm) || !$zm) throw new McpBlad('Podaj listę „zmiany”.');
  if (count($zm) > MCP_MAKS_ZMIAN) throw new McpBlad('Za dużo zmian w jednej paczce.');
  $jest = $pdo->prepare('SELECT 1 FROM order_assignees WHERE order_id=? AND user_id=?');
  $plan = ['dodaj' => [], 'usun' => []]; $podglad = ['dodaj' => [], 'usun' => [], 'bez_zmian' => []];
  foreach ($zm as $i => $e) {
    $akcja = (string)($e['akcja'] ?? ''); $z = mcp_zamowienie($pdo, $e['zamowienie_id'] ?? 0); $o = mcp_osoba($pdo, $e['pracownik_id'] ?? 0);
    if (!in_array($akcja, ['dodaj', 'usun'], true)) throw new McpBlad('Zmiana nr ' . ($i + 1) . ": nieznana akcja „{$akcja}” (dodaj albo usun).");
    $jest->execute([$z['id'], $o['id']]); $ma = (bool)$jest->fetchColumn();
    $opis = 'zam. #' . $z['id'] . ' ' . $z['klient'] . ' ← ' . $o['full_name'];
    if (($akcja === 'dodaj') === $ma) { $podglad['bez_zmian'][] = $opis . ($ma ? ' (już przypisany)' : ' (nie był przypisany)'); continue; }
    $plan[$akcja][$z['id'] . '|' . $o['id']] = ['order_id' => (int)$z['id'], 'user_id' => (int)$o['id']];
    $podglad[$akcja][] = $opis;
  }
  if (!$plan['dodaj'] && !$plan['usun']) return ['wynik' => 'Nic do zmiany – wszystko jest już tak, jak w prośbie.', 'bez_zmian' => $podglad['bez_zmian']];
  $plan = ['dodaj' => array_values($plan['dodaj']), 'usun' => array_values($plan['usun'])];
  return mcp_zapisz_podglad($pdo, $user, 'przypisania', mb_substr(trim((string)($a['opis'] ?? '')) ?: 'Przypisania monterów', 0, 200), $plan, $podglad);
}
function mcp_zapisz_podglad(PDO $pdo, array $user, string $rodzaj, string $opis, array $plan, array $podglad): array {
  $pdo->exec("DELETE FROM mcp_paczki WHERE stan='podglad' AND utworzono < NOW() - INTERVAL 1 DAY");
  $kod = mcp_kod();
  $pdo->prepare("INSERT INTO mcp_paczki(user_id,kod,rodzaj,opis,plan_json,stan,utworzono) VALUES(?,?,?,?,?,'podglad',NOW())")
    ->execute([(int)$user['id'], $kod, $rodzaj, $opis, json_encode($plan, JSON_UNESCAPED_UNICODE)]);
  $licz = array_map('count', array_filter($podglad, 'is_array'));
  return ['PODGLAD' => 'Nic jeszcze nie zapisano. Pokaż użytkownikowi podsumowanie i zapytaj o zgodę; po „tak” wywołaj „zatwierdz” z tym kodem.',
    'kod' => $kod, 'wazny_minut' => MCP_PODGLAD_MIN, 'opis' => $opis, 'liczba' => $licz, 'zmiany' => $podglad];
}

// ── zatwierdzenie, historia, cofanie ──
function mcp_t_zatwierdz(PDO $pdo, array $user, array $a): array {
  $kod = trim((string)($a['kod'] ?? ''));
  $st = $pdo->prepare("SELECT * FROM mcp_paczki WHERE kod=? AND user_id=?");
  $st->execute([$kod, (int)$user['id']]); $p = $st->fetch(PDO::FETCH_ASSOC);
  if (!$p) throw new McpBlad('Nie ma takiego kodu podglądu.');
  if ($p['stan'] !== 'podglad') throw new McpBlad('Ta paczka jest już zapisana (nr ' . $p['id'] . ').');
  if (strtotime($p['utworzono']) < time() - MCP_PODGLAD_MIN * 60) throw new McpBlad('Kod wygasł (ważny 30 minut). Przygotuj podgląd jeszcze raz.');
  $plan = json_decode($p['plan_json'], true); $uid = (int)$user['id'];
  $pdo->beginTransaction();
  try {
    $przed = []; $po = [];
    if ($p['rodzaj'] === 'grafik') {
      $pob = $pdo->prepare('SELECT id, DATE_FORMAT(work_date,"%Y-%m-%d") work_date, user_id, order_id, work_mode, work_percent, note, created_by, created_at FROM work_schedule_entries WHERE id=? FOR UPDATE');
      $sprawdz = function (array $stary) use ($pob) {   // czy wiersz nie zmienił się od podglądu
        $pob->execute([(int)$stary['id']]); $t = $pob->fetch(PDO::FETCH_ASSOC);
        if (!$t) throw new McpBlad('Wpis #' . $stary['id'] . ' został w międzyczasie usunięty w panelu. Przygotuj podgląd jeszcze raz.');
        foreach (['work_date', 'user_id', 'order_id', 'work_mode', 'note'] as $k) if ((string)$t[$k] !== (string)$stary[$k]) throw new McpBlad('Wpis #' . $stary['id'] . ' zmienił się w panelu po podglądzie. Przygotuj podgląd jeszcze raz.');
        if (abs((float)$t['work_percent'] - (float)$stary['work_percent']) > 0.001) throw new McpBlad('Wpis #' . $stary['id'] . ' zmienił się w panelu po podglądzie.');
        return $t;
      };
      $del = $pdo->prepare('DELETE FROM work_schedule_entries WHERE id=?');
      foreach ($plan['usun'] as $s) { $przed['usun'][] = $sprawdz($s); $del->execute([(int)$s['id']]); }
      $upd = $pdo->prepare('UPDATE work_schedule_entries SET work_date=?, user_id=?, order_id=?, work_mode=?, work_percent=?, note=?, updated_by=?, updated_at=NOW() WHERE id=?');
      foreach ($plan['zmien'] as $z) { $przed['zmien'][] = $sprawdz($z['przed']); $n = $z['po'];
        $upd->execute([$n['work_date'], $n['user_id'], $n['order_id'], $n['work_mode'], $n['work_percent'], $n['note'], $uid, (int)$z['przed']['id']]); $po['zmien'][] = ['id' => (int)$z['przed']['id']] + $n; }
      $ins = $pdo->prepare('INSERT INTO work_schedule_entries(work_date,user_id,order_id,work_mode,note,work_percent,created_by,updated_by,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,NOW(),NOW())');
      foreach ($plan['dodaj'] as $n) { $ins->execute([$n['work_date'], $n['user_id'], $n['order_id'], $n['work_mode'], $n['note'], $n['work_percent'], $uid, $uid]); $po['dodaj'][] = ['id' => (int)$pdo->lastInsertId()] + $n; }
      // suma procentów po zapisie (ktoś mógł w międzyczasie dopisać coś w panelu)
      $dni = []; foreach (array_merge($plan['dodaj'], array_column($plan['zmien'], 'po')) as $n) $dni[$n['user_id'] . '|' . $n['work_date']] = [$n['user_id'], $n['work_date']];
      $sum = $pdo->prepare('SELECT COALESCE(SUM(work_percent),0) FROM work_schedule_entries WHERE user_id=? AND work_date=?');
      foreach ($dni as [$u, $d]) { $sum->execute([$u, $d]); if ((float)$sum->fetchColumn() > 200.01) throw new McpBlad("Po zapisie pracownik #{$u} miałby {$d} ponad 16 h (ktoś zmienił grafik po podglądzie). Nic nie zapisano – przygotuj podgląd jeszcze raz."); }
    } elseif ($p['rodzaj'] !== 'przypisania') {
      [$przed, $po, $logZam, $liczZam] = mcp_zatwierdz_zam($pdo, $user, $p, $plan);
    } else {
      $ins = $pdo->prepare('INSERT IGNORE INTO order_assignees(order_id,user_id) VALUES(?,?)');
      $del = $pdo->prepare('DELETE FROM order_assignees WHERE order_id=? AND user_id=?');
      foreach ($plan['dodaj'] as $x) { $ins->execute([$x['order_id'], $x['user_id']]); if ($ins->rowCount()) $po['dodaj'][] = $x; }
      foreach ($plan['usun'] as $x) { $del->execute([$x['order_id'], $x['user_id']]); if ($del->rowCount()) $przed['usun'][] = $x; }
    }
    $pdo->prepare("UPDATE mcp_paczki SET stan='zapisana', zapisano=NOW(), przed_json=?, po_json=? WHERE id=?")
      ->execute([json_encode($przed, JSON_UNESCAPED_UNICODE), json_encode($po, JSON_UNESCAPED_UNICODE), (int)$p['id']]);
    $pdo->commit();
  } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
  if ($p['rodzaj'] === 'przypisania') mcp_historia_zamowien($pdo, $user, $po['dodaj'] ?? [], $przed['usun'] ?? [], (int)$p['id']);
  if (isset($logZam)) { mcp_zapisz_log_zam($pdo, $user, $logZam);
    return ['ZAPISANO' => true, 'paczka' => (int)$p['id'], 'opis' => $p['opis'], 'liczba' => $liczZam, 'cofanie' => 'W razie pomyłki: narzędzie „cofnij” z numerem paczki ' . $p['id'] . '.']; }
  return ['ZAPISANO' => true, 'paczka' => (int)$p['id'], 'opis' => $p['opis'],
    'liczba' => ['dodane' => count($po['dodaj'] ?? []), 'zmienione' => count($po['zmien'] ?? []), 'usuniete' => count($przed['usun'] ?? [])],
    'cofanie' => 'W razie pomyłki: narzędzie „cofnij” z numerem paczki ' . $p['id'] . '.'];
}
function mcp_historia_zamowien(PDO $pdo, array $user, array $dodane, array $usuniete, int $paczka): void {
  if (!function_exists('order_audit_log')) require_once __DIR__ . '/order_audit.php';
  $me = ['id' => (int)$user['id'], 'full_name' => $user['full_name']];
  foreach ($dodane as $x) order_audit_log($pdo, (int)$x['order_id'], 'order_update', 'Przypisano montera: ' . (mcp_osoby($pdo)[(int)$x['user_id']]['full_name'] ?? '') . ' (konektor Claude, paczka ' . $paczka . ')', ['mcp_paczka' => $paczka], $me);
  foreach ($usuniete as $x) order_audit_log($pdo, (int)$x['order_id'], 'order_update', 'Usunięto montera: ' . (mcp_osoby($pdo)[(int)$x['user_id']]['full_name'] ?? '') . ' (konektor Claude, paczka ' . $paczka . ')', ['mcp_paczka' => $paczka], $me);
}
function mcp_t_historia(PDO $pdo, array $a): array {
  $lim = max(1, min(100, (int)($a['limit'] ?? 20)));
  $r = $pdo->query("SELECT p.id paczka, p.rodzaj, p.opis, p.stan, DATE_FORMAT(p.zapisano,'%Y-%m-%d %H:%i') zapisano, DATE_FORMAT(p.cofnieto,'%Y-%m-%d %H:%i') cofnieto, u.full_name kto
    FROM mcp_paczki p LEFT JOIN users u ON u.id=p.user_id WHERE p.stan<>'podglad' ORDER BY p.id DESC LIMIT $lim")->fetchAll(PDO::FETCH_ASSOC);
  return ['paczki' => $r];
}
function mcp_t_cofnij(PDO $pdo, array $user, array $a): array {
  $st = $pdo->prepare("SELECT * FROM mcp_paczki WHERE id=?"); $st->execute([(int)($a['paczka'] ?? 0)]); $p = $st->fetch(PDO::FETCH_ASSOC);
  if (!$p || $p['stan'] === 'podglad') throw new McpBlad('Nie ma zapisanej paczki o tym numerze.');
  if ($p['stan'] === 'cofnieta') throw new McpBlad('Ta paczka jest już cofnięta.');
  $przed = json_decode((string)$p['przed_json'], true) ?: []; $po = json_decode((string)$p['po_json'], true) ?: [];
  $pominiete = []; $n = 0; $uid = (int)$user['id'];
  $pdo->beginTransaction();
  try {
    if ($p['rodzaj'] === 'grafik') {
      $pob = $pdo->prepare('SELECT id, DATE_FORMAT(work_date,"%Y-%m-%d") work_date, user_id, order_id, work_mode, work_percent, note FROM work_schedule_entries WHERE id=? FOR UPDATE');
      $taki = function ($id, $wzor) use ($pob) { $pob->execute([(int)$id]); $t = $pob->fetch(PDO::FETCH_ASSOC); if (!$t) return null;
        foreach (['work_date', 'user_id', 'order_id', 'work_mode', 'note'] as $k) if ((string)$t[$k] !== (string)$wzor[$k]) return false;
        return abs((float)$t['work_percent'] - (float)$wzor['work_percent']) < 0.001 ? $t : false; };
      $del = $pdo->prepare('DELETE FROM work_schedule_entries WHERE id=?');
      foreach ($po['dodaj'] ?? [] as $w) { $t = $taki($w['id'], $w); if ($t) { $del->execute([(int)$w['id']]); $n++; } else $pominiete[] = 'dodany wpis #' . $w['id'] . ($t === null ? ' już usunięty' : ' zmieniony później w panelu – zostawiony'); }
      $upd = $pdo->prepare('UPDATE work_schedule_entries SET work_date=?, user_id=?, order_id=?, work_mode=?, work_percent=?, note=?, updated_by=?, updated_at=NOW() WHERE id=?');
      $stare = []; foreach ($przed['zmien'] ?? [] as $s) $stare[(int)$s['id']] = $s;
      foreach ($po['zmien'] ?? [] as $w) { $s = $stare[(int)$w['id']] ?? null; if (!$s) continue; $t = $taki($w['id'], $w);
        if ($t) { $upd->execute([$s['work_date'], $s['user_id'], $s['order_id'], $s['work_mode'], $s['work_percent'], $s['note'], $uid, (int)$w['id']]); $n++; }
        else $pominiete[] = 'zmieniony wpis #' . $w['id'] . ' zmieniony później w panelu – zostawiony'; }
      $ins = $pdo->prepare('INSERT INTO work_schedule_entries(id,work_date,user_id,order_id,work_mode,note,work_percent,created_by,updated_by,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,NOW())');
      foreach ($przed['usun'] ?? [] as $s) { try { $ins->execute([(int)$s['id'], $s['work_date'], $s['user_id'], $s['order_id'], $s['work_mode'], $s['note'], $s['work_percent'], $s['created_by'] ?? $uid, $uid, $s['created_at'] ?? date('Y-m-d H:i:s')]); $n++; }
        catch (PDOException $e) { $pominiete[] = 'usunięty wpis #' . $s['id'] . ' – nie da się przywrócić (' . $e->getMessage() . ')'; } }
    } elseif ($p['rodzaj'] !== 'przypisania') {
      [$n, $pominiete, $logZam] = mcp_cofnij_zam($pdo, $user, $p, $przed, $po);
    } else {
      $del = $pdo->prepare('DELETE FROM order_assignees WHERE order_id=? AND user_id=?');
      $ins = $pdo->prepare('INSERT IGNORE INTO order_assignees(order_id,user_id) VALUES(?,?)');
      foreach ($po['dodaj'] ?? [] as $x) { $del->execute([$x['order_id'], $x['user_id']]); $n += $del->rowCount(); }
      foreach ($przed['usun'] ?? [] as $x) { $ins->execute([$x['order_id'], $x['user_id']]); $n += $ins->rowCount(); }
    }
    $pdo->prepare("UPDATE mcp_paczki SET stan='cofnieta', cofnieto=NOW() WHERE id=?")->execute([(int)$p['id']]);
    $pdo->commit();
  } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
  if ($p['rodzaj'] === 'przypisania') mcp_historia_zamowien($pdo, $user, $przed['usun'] ?? [], $po['dodaj'] ?? [], (int)$p['id']);
  if (isset($logZam)) mcp_zapisz_log_zam($pdo, $user, $logZam);
  return ['COFNIETO' => true, 'paczka' => (int)$p['id'], 'przywroconych_zmian' => $n, 'pominiete' => $pominiete];
}

require_once __DIR__ . '/mcp_zamowienia.php';
