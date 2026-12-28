<?php
// Przebieg zleceń i lista „Do zrobienia” w konektorze Claude (MCP) i w czacie Harmonogramu AI – 2026-12-28, zgoda Kamila.
// Te same narzędzia dla: Claude Kamila i Daniela (konektor), czatu AI w panelu, odpowiedzi mailowych i WhatsAppa.
// Każdy zapis → dziennik harm_zmiany (kto, skąd, co, stan sprzed) i da się go cofnąć (harm_zmiana_cofnij).

require_once __DIR__ . '/przebieg.php';

const PRZEB_MCP_POZYCJE = ['umowa', 'pomiar', 'rozpiska', 'okucia', 'plyty_zamowione', 'plyty_ciete', 'plyty_oklejone', 'fronty', 'gotowe_montaz',
  'zamontowane_warsztat', 'gotowe_transport', 'w_trakcie_montazu'];

function przeb_mcp_narzedzia(): array {
  $ro = ['readOnlyHint' => true];
  return [
    ['name' => 'przebieg_tablica', 'description' => 'PRZEBIEG ZLECEŃ: zlecenia z montażem od 14 dni wstecz do N dni naprzód (domyślnie 60) – 10 kroków (umowa, pomiar, rozpiska, zamówienie, dostawa, cięcie CNC, oklejanie, lakiernia, skręcanie, montaż) ze stanem (ok, w_toku, due = termin w 7 dni, late = po terminie, todo, nd) i terminem liczonym wstecz od montażu, następny krok i najgorszy stan. Liczy panel – używaj tych stanów.',
      'inputSchema' => ['type' => 'object', 'properties' => ['dni' => ['type' => 'integer', 'default' => 60], 'tylko_problemy' => ['type' => 'boolean', 'description' => 'tylko zlecenia z krokiem late/due']]], 'annotations' => $ro],
    ['name' => 'przebieg_zlecenie', 'description' => 'Przebieg jednego zlecenia: kroki ze stanem i terminem, następny krok, lista materiałów (stan zamówienia/dostawy), kolejki stanowisk (oklejarka, lakiernia z etapem, CNC), pytania z analizy umowy, odhaczone pozycje listy kontrolnej.',
      'inputSchema' => ['type' => 'object', 'properties' => ['zamowienie_id' => ['type' => 'integer']], 'required' => ['zamowienie_id']], 'annotations' => $ro],
    ['name' => 'przebieg_odhacz', 'description' => 'Odhacza (albo odznacza) pozycję listy kontrolnej zlecenia – od tego zależą kroki przebiegu: umowa, pomiar, rozpiska, okucia (zamówione), plyty_zamowione, plyty_ciete, plyty_oklejone, fronty (zamówione), gotowe_montaz, zamontowane_warsztat (skręcone), gotowe_transport, w_trakcie_montazu. Zapis od razu, ślad w dzienniku, da się cofnąć.',
      'inputSchema' => ['type' => 'object', 'properties' => ['zamowienie_id' => ['type' => 'integer'], 'pozycja' => ['type' => 'string', 'enum' => PRZEB_MCP_POZYCJE], 'zrobione' => ['type' => 'boolean', 'default' => true]], 'required' => ['zamowienie_id', 'pozycja']]],
    ['name' => 'przebieg_kolejka', 'description' => 'Kolejka stanowiska (oklejarka, lakiernia, cnc): zlecenia w kolejności, stan (czeka, w_toku, problem), etap lakierni, termin i spóźnienie, oraz zrobione w ostatnich 3 dniach.',
      'inputSchema' => ['type' => 'object', 'properties' => ['stanowisko' => ['type' => 'string', 'enum' => array_keys(PRZEB_STANOWISKA)]], 'required' => ['stanowisko']], 'annotations' => $ro],
    ['name' => 'przebieg_plan_ciecia', 'description' => 'PLAN CIĘCIA CNC z pliku Bartka (arkusz Google, panel czyta go co ~15 min): płyty po dniach, klient/zlecenie, stan BIURO / CNC / OKLEINIARKA (oczekujące, w trakcie, zakończone), uwagi. Używaj do planu oklejarki (oklejamy to, co pocięte) i do pytań „co jest wycięte, co w planie”.',
      'inputSchema' => ['type' => 'object', 'properties' => ['dni_wstecz' => ['type' => 'integer', 'description' => 'ile dni wstecz (domyślnie 7)'], 'tylko_niepociete' => ['type' => 'boolean'], 'zamowienie_id' => ['type' => 'integer']]], 'annotations' => ['readOnlyHint' => true]],
    ['name' => 'przebieg_kolejka_ustaw', 'description' => 'GRAFIK STANOWISKA (np. oklejarki): ustawia planowany dzień, kolejność (poz – mniejsza = wcześniej), metry obrzeża i opis pozycji kolejki. Zasady planu oklejarki: oklejamy tylko to, co jest już pocięte (pociete=true) albo ma cięcie zaplanowane wcześniej (ciecie_plan z pliku CNC Bartka); kolejność wg terminu (montaż − norma oklejania); suma mb obrzeża na dzień ≤ wydajność oklejarki (norma oklejarka_mb_dzien; 0 = nieustalona – zapytaj Daniela). NAJPIERW pokaż propozycję w rozmowie (dzień → zlecenia, mb), zapisuj po zgodzie Daniela albo Kamila. Ekran przy maszynie od razu pokazuje nowy plan. Zapis w dzienniku, da się cofnąć.',
      'inputSchema' => ['type' => 'object', 'properties' => ['zmiany' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['kolejka_id' => ['type' => 'integer'], 'plan_dzien' => ['type' => 'string', 'description' => 'RRRR-MM-DD, pusty = bez dnia'], 'poz' => ['type' => 'integer'], 'obrzeze_mb' => ['type' => 'number'], 'opis' => ['type' => 'string']], 'required' => ['kolejka_id']]]], 'required' => ['zmiany']]],
    ['name' => 'przebieg_normy', 'description' => 'Normy przebiegu: ile dni przed montażem ma być zrobiony każdy krok (pomiar, rozpiska, zamowienie, dostawa, ciecie, oklejanie, lakiernia, skrecanie), schnięcie podkładu/lakieru w godzinach, wydajność oklejarki w mb obrzeża na dzień (0 = nieustalona).',
      'inputSchema' => ['type' => 'object', 'properties' => new stdClass()], 'annotations' => $ro],
    ['name' => 'przebieg_normy_zmien', 'description' => 'Zmienia normy przebiegu (Kamil albo Daniel; zapis od razu, ślad w dzienniku). normy: {klucz: liczba} – klucze jak w „przebieg_normy”.',
      'inputSchema' => ['type' => 'object', 'properties' => ['normy' => ['type' => 'object']], 'required' => ['normy']]],
    ['name' => 'przebieg_whatsapp_numer', 'description' => 'Dopisuje (albo poprawia) numer WhatsApp osoby, z którą panel ma pisać: telefon (z kierunkowym, np. 48600100200), pracownik_id z „pracownicy” (jeśli jest w panelu), nazwa z rolą (np. „Piotr Tułaza – kierownik E1”), język (pl, uk, ru, en), przypominaj=true dla głównych monterów – kierowników ekip (przypomnienie o raporcie dziennym 18:00). Tylko na polecenie Kamila albo Daniela.',
      'inputSchema' => ['type' => 'object', 'properties' => ['telefon' => ['type' => 'string'], 'pracownik_id' => ['type' => 'integer'], 'nazwa' => ['type' => 'string'], 'jezyk' => ['type' => 'string'], 'przypominaj' => ['type' => 'boolean'], 'wylacz' => ['type' => 'boolean']], 'required' => ['telefon', 'nazwa']]],
    ['name' => 'przebieg_sprawy', 'description' => 'LISTA „DO ZROBIENIA” wdrożenia i firmy (sprawy otwarte: zadania, decyzje czekające na Kamila/Daniela, etapy budowy panelu). kto: kamil | daniel | obaj | claude. Czytaj na początku rozmowy o planowaniu i przypominaj o sprawach po terminie.',
      'inputSchema' => ['type' => 'object', 'properties' => ['z_zamknietymi' => ['type' => 'boolean', 'description' => 'także zrobione w ostatnich 14 dniach']]], 'annotations' => $ro],
    ['name' => 'przebieg_sprawa_dodaj', 'description' => 'Dopisuje sprawę do listy „Do zrobienia” (krótko: co, ewentualnie termin). Używaj, gdy w rozmowie pojawia się zadanie albo decyzja do podjęcia później.',
      'inputSchema' => ['type' => 'object', 'properties' => ['tresc' => ['type' => 'string'], 'kto' => ['type' => 'string', 'enum' => array_keys(PRZEB_SPRAWY_KTO)], 'termin' => ['type' => 'string', 'description' => 'RRRR-MM-DD']], 'required' => ['tresc']]],
    ['name' => 'przebieg_sprawa_zamknij', 'description' => 'Oznacza sprawę z listy „Do zrobienia” jako zrobioną (albo otwiera ją ponownie: otworz=true). Numer sprawy z „przebieg_sprawy”.',
      'inputSchema' => ['type' => 'object', 'properties' => ['sprawa_id' => ['type' => 'integer'], 'otworz' => ['type' => 'boolean'], 'komentarz' => ['type' => 'string']], 'required' => ['sprawa_id']]],
    ['name' => 'przebieg_pytania', 'description' => 'Otwarte pytania z analizy umów (do podpisującego / do klienta) – numer, zlecenie, treść, do kogo.',
      'inputSchema' => ['type' => 'object', 'properties' => ['zamowienie_id' => ['type' => 'integer']]], 'annotations' => $ro],
    ['name' => 'przebieg_pytanie_odpowiedz', 'description' => 'Zapisuje odpowiedź na pytanie z analizy umowy (odpowiedź trafia też do wspólnych ustaleń) albo oznacza je jako zbędne.',
      'inputSchema' => ['type' => 'object', 'properties' => ['pytanie_id' => ['type' => 'integer'], 'odpowiedz' => ['type' => 'string'], 'zbedne' => ['type' => 'boolean']], 'required' => ['pytanie_id']]],
  ];
}

function przeb_mcp_wykonaj(PDO $pdo, array $user, string $nazwa, array $a, string $zrodlo): array {
  if (!harm_moze($user)) throw new HarmBlad('Przebieg zleceń w konektorze jest dostępny tylko dla Kamila i Daniela.');
  przeb_schemat($pdo);
  $oidZ = function () use ($pdo, $a): int {
    $oid = (int)($a['zamowienie_id'] ?? 0);
    $st = $pdo->prepare('SELECT id FROM orders WHERE id=? AND COALESCE(is_deleted,0)=0'); $st->execute([$oid]);
    if (!$st->fetchColumn()) throw new HarmBlad('Nie ma takiego zlecenia: ' . $oid);
    return $oid;
  };
  try {
    switch ($nazwa) {
      case 'przebieg_tablica':
        $t = przeb_tablica($pdo, $user, max(7, min(120, (int)($a['dni'] ?? 60))));
        if (!empty($a['tylko_problemy'])) $t = array_values(array_filter($t, fn($z) => in_array($z['stan'], ['late', 'due'], true)));
        foreach ($t as &$z) $z['kroki'] = implode(', ', array_map(fn($k, $v) => $k . ':' . $v['stan'] . ($v['termin'] && !in_array($v['stan'], ['ok', 'nd'], true) ? '(' . date('d.m', strtotime($v['termin'])) . ')' : ''), array_keys($z['kroki']), $z['kroki']));
        unset($z);
        return ['zlecenia' => $t, 'liczba' => count($t), 'normy_dni_przed_montazem' => przeb_normy($pdo)];
      case 'przebieg_zlecenie':
        $oid = $oidZ(); $z = przeb_zamowienie($pdo, $oid);
        $mat = przeb_materialy($pdo, $oid); $kol = przeb_kolejka_zlecenia($pdo, $oid);
        $info = przeb_kroki($pdo, $z, ['mat' => $mat, 'kol' => $kol]);
        return ['zlecenie' => ['id' => $oid, 'klient' => $z['klient'], 'montaz' => $z['montaz'], 'status' => $z['status']],
          'kroki' => $info['kroki'], 'nastepny' => $info['nastepny'] ? przeb_opis_kroku($info['nastepny'], $z, $info) : 'wszystko zrobione', 'lakier' => $info['lakier'],
          'materialy' => array_map(fn($m) => ['id' => (int)$m['id'], 'nazwa' => $m['nazwa'], 'rodzaj' => $m['rodzaj'], 'ilosc' => $m['ilosc'], 'stan' => $m['stan_ef'], 'termin' => $m['termin_ef'], 'szkic' => (int)$m['szkic']], $mat),
          'kolejki' => array_map(fn($k) => ['stanowisko' => $k['stanowisko'], 'stan' => $k['stan'], 'etap' => $k['etap'], 'opis' => $k['opis'] ?? null], $kol),
          'lista_kontrolna' => przeb_checklista($pdo, $oid),
          'pytania_umowy' => array_map(fn($p) => ['id' => (int)$p['id'], 'stan' => $p['stan'], 'tresc' => $p['tresc'], 'odpowiedz' => $p['odpowiedz']], przeb_pytania($pdo, $oid))];
      case 'przebieg_odhacz':
        $oid = $oidZ(); $kod = (string)($a['pozycja'] ?? '');
        if (!in_array($kod, PRZEB_MCP_POZYCJE, true)) throw new HarmBlad('Nieznana pozycja listy kontrolnej: ' . $kod);
        $tak = !array_key_exists('zrobione', $a) || !empty($a['zrobione']);
        $przed = przeb_checklista($pdo, $oid)[$kod] ?? null;
        przeb_checklista_ustaw($pdo, $oid, $kod, $tak, $user['full_name'], (int)$user['id']);
        $kl = mcp_zamowienie_bez_bledu($pdo, $oid);
        $wpis = harm_zmiana_zapisz($pdo, $user, $zrodlo, 'przebieg', ($tak ? 'Odhaczono' : 'Odznaczono') . " „{$kod}” – #{$oid} {$kl}", [], 'przeb_cl', $oid . ':' . $kod, [$oid],
          ['is_done' => $przed ? (int)$przed['is_done'] : null]);
        return ['ZAPISANO' => true, 'wpis_dziennika' => $wpis];
      case 'przebieg_plan_ciecia':
        require_once __DIR__ . '/przeb_cnc.php';
        $r = przeb_cnc_plan($pdo, max(0, min(60, (int)($a['dni_wstecz'] ?? 7))));
        $oid = (int)($a['zamowienie_id'] ?? 0);
        $r['pozycje'] = array_values(array_filter($r['pozycje'], fn($p) => (!$oid || (int)$p['order_id'] === $oid) && (empty($a['tylko_niepociete']) || $p['cnc'] !== 'zakonczone')));
        if ($oid) $r['zlecenia'] = array_intersect_key($r['zlecenia'], [$oid => 1]); else unset($r['zlecenia']);
        return $r;
      case 'przebieg_kolejka':
        $s = (string)($a['stanowisko'] ?? '');
        $f = fn($k) => ['kolejka_id' => (int)$k['id'], 'zlecenie' => '#' . $k['order_id'] . ' ' . $k['klient'], 'montaz' => $k['montaz'], 'stan' => $k['stan'], 'etap' => $k['etap_nazwa'], 'termin' => $k['termin'], 'spozniony' => $k['spozniony'], 'przedmiot' => $k['przedmiot'],
          'poz' => (int)$k['poz'], 'plan_dzien' => $k['plan_dzien'], 'obrzeze_mb' => $k['obrzeze'], 'obrzeze_zrodlo' => $k['obrzeze_zrodlo'], 'pociete' => $k['pociete'], 'ciecie_plan' => $k['ciecie_plan'],
          'start' => $k['start_at'], 'koniec' => $k['koniec_at'], 'osoby' => $k['osoby']];
        return ['kolejka' => array_map($f, przeb_kolejka($pdo, $s)), 'zrobione_3_dni' => array_map($f, przeb_kolejka($pdo, $s, true)), 'dzis' => date('Y-m-d'), 'normy' => przeb_normy($pdo),
          'uwaga' => 'Plan cięcia i „pocięte” panel bierze co ~15 min z pliku CNC Bartka (Google): ciecie_plan = dzień, pod którym Bartek wpisał płyty; „pocięte” = wszystkie płyty zlecenia mają na CNC „zakończone”. Szczegóły płyt: przebieg_plan_ciecia.'];
      case 'przebieg_kolejka_ustaw':
        $przed = []; $opisy = []; $zl = [];
        foreach (array_slice((array)($a['zmiany'] ?? []), 0, 200) as $z) {
          $id = (int)($z['kolejka_id'] ?? 0);
          $p = przeb_kolejka_ustaw($pdo, $id, array_intersect_key($z, array_flip(['plan_dzien', 'poz', 'obrzeze_mb', 'opis'])));
          if (!$p) continue;
          $k = przeb_kolejka_rek($pdo, $id); $przed[$id] = $p; $zl[] = (int)$k['order_id'];
          $opisy[] = harm_klient($pdo, (int)$k['order_id']) . ': ' . implode(', ', array_map(fn($x) => $x . ' ' . ($k[$x] ?? '–'), array_keys($p)));
        }
        if (!$przed) return ['ZAPISANO' => false, 'informacja' => 'Brak zmian.'];
        $wpis = harm_zmiana_zapisz($pdo, $user, $zrodlo, 'kolejka', 'Plan stanowiska: ' . count($przed) . ' poz.', $opisy, 'przeb_kol', null, $zl, $przed);
        return ['ZAPISANO' => true, 'zmiany' => $opisy, 'wpis_dziennika' => $wpis];
      case 'przebieg_normy':
        return ['normy' => przeb_normy($pdo), 'opis' => 'Liczby kroków = dni przed montażem; *_h = godziny; oklejarka_mb_dzien = mb obrzeża dziennie (0 = nieustalona).'];
      case 'przebieg_normy_zmien':
        $n = [];
        foreach ((array)($a['normy'] ?? []) as $k => $v) if (array_key_exists($k, PRZEB_NORMY_DOMYSLNE)) $n[$k] = max(0, min(str_ends_with($k, '_dzien') ? 20000 : 120, (int)round((float)$v)));
        if (!$n) throw new HarmBlad('Podaj normy z listy: ' . implode(', ', array_keys(PRZEB_NORMY_DOMYSLNE)));
        $stare = przeb_normy($pdo);
        harm_stan_zapisz($pdo, 'przeb_normy', json_encode(array_merge($stare, $n)));
        $wpis = harm_zmiana_zapisz($pdo, $user, $zrodlo, 'normy', 'Normy przebiegu: ' . implode(', ', array_map(fn($k, $v) => "$k {$stare[$k]} → $v", array_keys($n), $n)), [], null, null, [], $stare);
        return ['ZAPISANO' => true, 'normy' => przeb_normy($pdo), 'wpis_dziennika' => $wpis];
      case 'przebieg_whatsapp_numer':
        $tel = preg_replace('/\D/', '', (string)($a['telefon'] ?? ''));
        if (strlen($tel) === 9) $tel = '48' . $tel;
        if (strlen($tel) < 11 || strlen($tel) > 15) throw new HarmBlad('Numer w formacie z kierunkowym, np. 48600100200.');
        $uidP = (int)($a['pracownik_id'] ?? 0) ?: null;
        if ($uidP) { $st = $pdo->prepare('SELECT id FROM users WHERE id=?'); $st->execute([$uidP]); if (!$st->fetchColumn()) throw new HarmBlad('Nie ma pracownika ' . $uidP); }
        $jez = preg_match('/^[a-z]{2}$/', (string)($a['jezyk'] ?? '')) ? $a['jezyk'] : 'pl';
        $pdo->prepare('INSERT INTO wa_numery(telefon,user_id,nazwa,jezyk,aktywny,przypominaj,utworzono) VALUES(?,?,?,?,?,?,NOW()) ON DUPLICATE KEY UPDATE user_id=VALUES(user_id), nazwa=VALUES(nazwa), jezyk=VALUES(jezyk), aktywny=VALUES(aktywny), przypominaj=VALUES(przypominaj)')
          ->execute([$tel, $uidP, mb_substr(trim((string)$a['nazwa']), 0, 120), $jez, empty($a['wylacz']) ? 1 : 0, !empty($a['przypominaj']) ? 1 : 0]);
        $wpis = harm_zmiana_zapisz($pdo, $user, $zrodlo, 'whatsapp', 'Numer WhatsApp: ' . mb_substr(trim((string)$a['nazwa']), 0, 120) . (!empty($a['wylacz']) ? ' (wyłączony)' : ''));
        return ['ZAPISANO' => true, 'wpis_dziennika' => $wpis];
      case 'przebieg_sprawy':
        $w = !empty($a['z_zamknietymi']) ? "stan='otwarta' OR zamknieto >= NOW() - INTERVAL 14 DAY" : "stan='otwarta'";
        return ['sprawy' => $pdo->query("SELECT id, tresc, kto, termin, stan, zrodlo, DATE_FORMAT(utworzono,'%Y-%m-%d') dodano, DATE_FORMAT(zamknieto,'%Y-%m-%d') zamknieto, zamknal FROM przeb_sprawy WHERE $w ORDER BY stan='otwarta' DESC, termin IS NULL, termin, id")->fetchAll(PDO::FETCH_ASSOC),
          'dzis' => date('Y-m-d')];
      case 'przebieg_sprawa_dodaj':
        $t = trim((string)($a['tresc'] ?? '')); if ($t === '') throw new HarmBlad('Wpisz treść sprawy.');
        $kto = isset(PRZEB_SPRAWY_KTO[$a['kto'] ?? '']) ? $a['kto'] : 'obaj';
        $id = przeb_sprawa_dodaj($pdo, $t, $kto, preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($a['termin'] ?? '')) ? $a['termin'] : null, HARM_ZRODLA[$zrodlo] ?? $zrodlo . ': ' . $user['full_name']);
        $wpis = harm_zmiana_zapisz($pdo, $user, $zrodlo, 'sprawa', 'Nowa sprawa „Do zrobienia”: ' . mb_substr($t, 0, 200), [], 'przeb_sprawa', $id, [], ['nowa' => true]);
        return ['ZAPISANO' => true, 'sprawa_id' => $id, 'wpis_dziennika' => $wpis];
      case 'przebieg_sprawa_zamknij':
        $id = (int)($a['sprawa_id'] ?? 0);
        $st = $pdo->prepare('SELECT * FROM przeb_sprawy WHERE id=?'); $st->execute([$id]); $s = $st->fetch(PDO::FETCH_ASSOC);
        if (!$s) throw new HarmBlad('Nie ma sprawy nr ' . $id);
        $zam = empty($a['otworz']); $kom = trim((string)($a['komentarz'] ?? ''));
        $pdo->prepare("UPDATE przeb_sprawy SET stan=?, zamknieto=IF(?,NOW(),NULL), zamknal=IF(?,?,NULL) WHERE id=?")
          ->execute([$zam ? 'zrobiona' : 'otwarta', $zam, $zam, mb_substr($user['full_name'] . ($kom ? ' – ' . $kom : ''), 0, 250), $id]);
        $wpis = harm_zmiana_zapisz($pdo, $user, $zrodlo, 'sprawa', ($zam ? 'Zrobione: ' : 'Ponownie otwarta: ') . mb_substr($s['tresc'], 0, 200) . ($kom ? ' (' . $kom . ')' : ''), [], 'przeb_sprawa', $id, [],
          ['stan' => $s['stan'], 'zamknieto' => $s['zamknieto'], 'zamknal' => $s['zamknal']]);
        return ['ZAPISANO' => true, 'wpis_dziennika' => $wpis];
      case 'przebieg_pytania':
        $p = przeb_pytania($pdo, (int)($a['zamowienie_id'] ?? 0) ?: null, true);
        return ['pytania' => array_map(fn($x) => ['id' => (int)$x['id'], 'zlecenie' => '#' . $x['order_id'] . ' ' . $x['klient'], 'rodzaj' => $x['rodzaj'], 'do_kogo' => $x['do_kogo'], 'tresc' => $x['tresc']], $p)];
      case 'przebieg_pytanie_odpowiedz':
        $id = (int)($a['pytanie_id'] ?? 0);
        przeb_pytanie_odpowiedz($pdo, $user, $id, (string)($a['odpowiedz'] ?? ''), !empty($a['zbedne']));
        $st = $pdo->prepare('SELECT order_id, tresc FROM przeb_pytania WHERE id=?'); $st->execute([$id]); $p = $st->fetch(PDO::FETCH_ASSOC);
        $wpis = harm_zmiana_zapisz($pdo, $user, $zrodlo, 'pytanie', (!empty($a['zbedne']) ? 'Pytanie zbędne: ' : 'Odpowiedź na pytanie z umowy: ') . mb_substr($p['tresc'], 0, 150) . (!empty($a['zbedne']) ? '' : ' → ' . mb_substr((string)$a['odpowiedz'], 0, 150)), [], null, null, [(int)$p['order_id']]);
        return ['ZAPISANO' => true, 'wpis_dziennika' => $wpis];
    }
  } catch (PrzebBlad $e) { throw new HarmBlad($e->getMessage()); }
  throw new HarmBlad('Nieznane narzędzie: ' . $nazwa);
}

/** Cofnięcie wpisu dziennika z tego modułu (wywołuje harm_zmiana_cofnij). */
function przeb_mcp_cofnij(PDO $pdo, array $user, array $z): void {
  $b = json_decode((string)$z['przed_json'], true) ?: [];
  if ($z['ref_typ'] === 'przeb_cl') {
    [$oid, $kod] = explode(':', (string)$z['ref'], 2);
    if ($b['is_done'] === null) $pdo->prepare('DELETE FROM order_checklists WHERE order_id=? AND item_code=?')->execute([(int)$oid, $kod]);
    else przeb_checklista_ustaw($pdo, (int)$oid, $kod, (bool)$b['is_done'], $user['full_name'] . ' (cofnięcie)', (int)$user['id']);
  } elseif ($z['ref_typ'] === 'przeb_kol') {
    foreach ($b as $id => $p) if ($p) przeb_kolejka_ustaw($pdo, (int)$id, $p);
  } elseif ($z['ref_typ'] === 'przeb_sprawa') {
    if (!empty($b['nowa'])) $pdo->prepare('DELETE FROM przeb_sprawy WHERE id=?')->execute([(int)$z['ref']]);
    else $pdo->prepare('UPDATE przeb_sprawy SET stan=?, zamknieto=?, zamknal=? WHERE id=?')->execute([$b['stan'], $b['zamknieto'], $b['zamknal'], (int)$z['ref']]);
  }
}
