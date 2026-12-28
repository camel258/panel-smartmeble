<?php
// Harmonogram AI – dziennik zmian, ustalenia i decyzje Kamila (decyzja Kamila 22.12.2026):
// Kamil i Daniel pracują głównie we własnych czatach Claude (konektor panelu). Zmiany niewymagające decyzji Kamila
// zapisują się od razu; reszta czeka na Kamila. Ślad każdej zmiany jest w dzienniku (zakładka „Dziennik zmian”) z cofaniem,
// a wspólne ustalenia – na liście „Ustalenia”, którą czyta każdy Claude. Czat API w zakładce jest tylko pomocniczy.
// Plik ładowany przez harmonogram.php.

function harm_schemat_dziennik(PDO $pdo): void {
  $t = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
  $pdo->exec("CREATE TABLE IF NOT EXISTS harm_zmiany (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, kiedy DATETIME NOT NULL, user_id INT UNSIGNED NULL, kto VARCHAR(120) NOT NULL,
    zrodlo VARCHAR(30) NOT NULL, rodzaj VARCHAR(30) NOT NULL, opis VARCHAR(500) NOT NULL, zmiany_json MEDIUMTEXT NULL, zlecenia VARCHAR(500) NULL,
    ref_typ VARCHAR(20) NULL, ref VARCHAR(40) NULL, przed_json MEDIUMTEXT NULL, cofnieto DATETIME NULL, cofnal VARCHAR(120) NULL,
    KEY (kiedy), KEY (user_id))$t");
  $pdo->exec("CREATE TABLE IF NOT EXISTS harm_ustalenia (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tresc TEXT NOT NULL, order_id INT NULL, user_id INT UNSIGNED NULL, autor VARCHAR(120) NOT NULL,
    zrodlo VARCHAR(30) NOT NULL, utworzono DATETIME NOT NULL, nieaktualne DATETIME NULL, nieaktualne_kto VARCHAR(120) NULL, KEY (nieaktualne))$t");
  $pdo->exec("CREATE TABLE IF NOT EXISTS harm_oczekujace (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id INT UNSIGNED NOT NULL, kto VARCHAR(120) NOT NULL, zrodlo VARCHAR(30) NOT NULL,
    narzedzie VARCHAR(40) NOT NULL, args_json MEDIUMTEXT NOT NULL, opis VARCHAR(500) NOT NULL, zmiany_json MEDIUMTEXT NULL,
    stan ENUM('czeka','zatwierdzona','odrzucona') NOT NULL DEFAULT 'czeka', decyzja_komentarz TEXT NULL, decyzja_kiedy DATETIME NULL, utworzono DATETIME NOT NULL, KEY (stan))$t");
}

const HARM_ZRODLA = ['claude' => 'Claude (konektor)', 'czat_ai' => 'czat AI w panelu', 'panel' => 'strona panelu', 'poczta' => 'poczta zamowienia@', 'whatsapp' => 'WhatsApp', 'sesja' => 'sesja Claude Code'];

/** Zlecenia, których dotyczą argumenty narzędzia (do filtra dziennika). */
function harm_zlecenia_z_args($a): array {
  $o = [];
  $idz = function ($x) use (&$idz, &$o) { if (!is_array($x)) return; foreach ($x as $k => $v) { if (in_array($k, ['zamowienie_id', 'order_id'], true) && (int)$v) $o[(int)$v] = 1; elseif (is_array($v)) $idz($v); } };
  $idz($a);
  return array_keys($o);
}
function harm_zmiana_zapisz(PDO $pdo, ?array $user, string $zrodlo, string $rodzaj, string $opis, array $zmiany = [], ?string $refTyp = null, $ref = null, array $zlecenia = [], $przed = null): int {
  $pdo->prepare('INSERT INTO harm_zmiany(kiedy,user_id,kto,zrodlo,rodzaj,opis,zmiany_json,zlecenia,ref_typ,ref,przed_json) VALUES(NOW(),?,?,?,?,?,?,?,?,?,?)')
    ->execute([$user ? (int)$user['id'] : null, $user['full_name'] ?? 'AI', $zrodlo, $rodzaj, mb_substr($opis, 0, 500), $zmiany ? json_encode(array_values($zmiany), JSON_UNESCAPED_UNICODE) : null,
      $zlecenia ? ',' . implode(',', array_unique(array_map('intval', $zlecenia))) . ',' : null, $refTyp, $ref === null ? null : (string)$ref, $przed === null ? null : json_encode($przed, JSON_UNESCAPED_UNICODE)]);
  return (int)$pdo->lastInsertId();
}
function harm_zmiany_lista(PDO $pdo, array $f): array {
  $w = ['1=1']; $p = [];
  if (!empty($f['kto'])) { $w[] = 'z.user_id=?'; $p[] = (int)$f['kto']; }
  if (!empty($f['zlecenie'])) { $w[] = 'z.zlecenia LIKE ?'; $p[] = '%,' . (int)$f['zlecenie'] . ',%'; }
  if (!empty($f['dzien'])) { $w[] = 'DATE(z.kiedy)=?'; $p[] = harm_data($f['dzien'], 'dzien'); }
  if (!empty($f['zrodlo'])) { $w[] = 'z.zrodlo=?'; $p[] = (string)$f['zrodlo']; }
  $lim = max(1, min(500, (int)($f['limit'] ?? 200)));
  $st = $pdo->prepare("SELECT z.id, DATE_FORMAT(z.kiedy,'%Y-%m-%d %H:%i') kiedy, z.user_id, z.kto, z.zrodlo, z.rodzaj, z.opis, z.zmiany_json, z.zlecenia, z.ref_typ, z.ref,
      DATE_FORMAT(z.cofnieto,'%Y-%m-%d %H:%i') cofnieto, z.cofnal FROM harm_zmiany z WHERE " . implode(' AND ', $w) . " ORDER BY z.id DESC LIMIT {$lim}");
  $st->execute($p);
  $r = $st->fetchAll(PDO::FETCH_ASSOC);
  foreach ($r as &$x) { $x['zmiany'] = json_decode((string)$x['zmiany_json'], true) ?: []; unset($x['zmiany_json']); $x['zrodlo_nazwa'] = HARM_ZRODLA[$x['zrodlo']] ?? $x['zrodlo'];
    $x['mozna_cofnac'] = !$x['cofnieto'] && in_array($x['ref_typ'], ['mcp', 'harm', 'dostawa', 'przeb_cl', 'przeb_sprawa', 'przeb_kol'], true); }
  return $r;
}
/** Cofnięcie wpisu dziennika (paczka konektora, propozycja Harmonogramu albo ręczne przypisanie maila). */
function harm_zmiana_cofnij(PDO $pdo, array $user, int $id, string $zrodlo): array {
  $st = $pdo->prepare('SELECT * FROM harm_zmiany WHERE id=?'); $st->execute([$id]); $z = $st->fetch(PDO::FETCH_ASSOC);
  if (!$z) throw new HarmBlad('Nie ma takiego wpisu w dzienniku.');
  if ($z['cofnieto']) throw new HarmBlad('Ta zmiana jest już cofnięta.');
  $info = [];
  if ($z['ref_typ'] === 'mcp') { $w = mcp_t_cofnij($pdo, $user, ['paczka' => (int)$z['ref']]); if (!empty($w['pominiete'])) $info = (array)$w['pominiete']; }
  elseif ($z['ref_typ'] === 'harm') harm_cofnij($pdo, $user, (string)$z['ref']);
  elseif ($z['ref_typ'] === 'dostawa') {
    $b = json_decode((string)$z['przed_json'], true);
    $pdo->prepare('UPDATE harm_dostawy SET order_id=?, przypisanie=?, zmieniono=NOW() WHERE id=?')->execute([$b['order_id'], $b['przypisanie'], (int)$z['ref']]);
  } elseif (in_array($z['ref_typ'], ['przeb_cl', 'przeb_sprawa', 'przeb_kol'], true)) { require_once __DIR__ . '/przeb_mcp.php'; przeb_mcp_cofnij($pdo, $user, $z);
  } else throw new HarmBlad('Tej zmiany nie da się cofnąć automatycznie.');
  $pdo->prepare('UPDATE harm_zmiany SET cofnieto=NOW(), cofnal=? WHERE id=?')->execute([$user['full_name'], $id]);
  harm_zmiana_zapisz($pdo, $user, $zrodlo, 'cofniecie', 'Cofnięto: ' . $z['opis'] . ' (wpis ' . $id . ')', $info ? array_map(fn($x) => 'pominięto: ' . (is_scalar($x) ? $x : json_encode($x, JSON_UNESCAPED_UNICODE)), $info) : [], null, null, array_filter(explode(',', (string)$z['zlecenia'])));
  return ['ZAPISANO' => true, 'cofnieto' => $z['opis'], 'pominiete' => $info];
}

// ── ustalenia (wspólna pamięć czatów Kamila i Daniela) ──
function harm_ustalenia_lista(PDO $pdo, bool $teKtoreNieaktualne = false, int $lim = 150): array {
  $r = $pdo->query("SELECT u.id, u.tresc, u.order_id zamowienie_id, TRIM(CONCAT(COALESCE(o.client_first_name,''),' ',COALESCE(o.client_last_name,''))) klient, u.autor, u.zrodlo,
      DATE_FORMAT(u.utworzono,'%Y-%m-%d %H:%i') kiedy, DATE_FORMAT(u.nieaktualne,'%Y-%m-%d %H:%i') nieaktualne, u.nieaktualne_kto
    FROM harm_ustalenia u LEFT JOIN orders o ON o.id=u.order_id WHERE " . ($teKtoreNieaktualne ? '1=1' : 'u.nieaktualne IS NULL') . ' ORDER BY u.id DESC LIMIT ' . max(1, min(500, $lim)))->fetchAll(PDO::FETCH_ASSOC);
  return $r;
}
function harm_ustalenie_dodaj(PDO $pdo, array $user, string $tresc, ?int $orderId, string $zrodlo): int {
  $tresc = trim($tresc); if ($tresc === '') throw new HarmBlad('Puste ustalenie.');
  if ($orderId) mcp_zamowienie($pdo, $orderId);
  $pdo->prepare('INSERT INTO harm_ustalenia(tresc,order_id,user_id,autor,zrodlo,utworzono) VALUES(?,?,?,?,?,NOW())')->execute([mb_substr($tresc, 0, 3000), $orderId ?: null, (int)$user['id'], $user['full_name'], $zrodlo]);
  return (int)$pdo->lastInsertId();
}
function harm_ustalenie_nieaktualne(PDO $pdo, array $user, int $id): void {
  $pdo->prepare('UPDATE harm_ustalenia SET nieaktualne=NOW(), nieaktualne_kto=? WHERE id=? AND nieaktualne IS NULL')->execute([$user['full_name'], $id]);
}

// ── zmiany z konektora: od razu albo do decyzji Kamila ──
const HARM_KONEKTOR_ZMIANY = ['grafik_zmien' => 'grafik', 'przypisania_zmien' => 'przypisania', 'zamowienia_zmien' => 'zamowienia', 'uwagi_dodaj' => 'uwagi', 'wplaty_dodaj' => 'wplaty',
  'zamowienia_zakoncz' => 'zakonczenie', 'harmonogram_etapy_zmien' => 'etapy', 'harmonogram_dostawy_zmien' => 'dostawy'];

/** Podgląd zmiany (bez zapisu) – wspólny dla konektora i zatwierdzania kolejki. Zwraca [typ 'mcp'|'harm', wynik podglądu]. */
function harm_podglad_zmiany(PDO $pdo, array $user, string $narzedzie, array $a): array {
  if ($narzedzie === 'harmonogram_etapy_zmien') return ['harm', harm_t_etapy_zmien($pdo, $user, $a)];
  if ($narzedzie === 'harmonogram_dostawy_zmien') return ['harm', harm_t_dostawa_zmien($pdo, $user, $a)];
  return ['mcp', mcp_wywolaj_wew($pdo, $user, $narzedzie, $a)];
}
/** Zapis podglądu + wpis w dzienniku. */
function harm_zapisz_podglad(PDO $pdo, array $user, string $typ, array $w, string $narzedzie, array $a, string $zrodlo, string $dopisek = ''): array {
  $zmiany = $typ === 'mcp' ? harm_podglad_tekst($w['zmiany'] ?? []) : (array)($w['zmiany'] ?? []);
  if ($typ === 'mcp') { $z = mcp_t_zatwierdz($pdo, $user, ['kod' => $w['kod'], '_bez_wpisu' => true]); $ref = (int)$z['paczka']; }
  else { harm_zatwierdz($pdo, $user, $w['kod']); $ref = $w['kod']; }
  $wpis = harm_zmiana_zapisz($pdo, $user, $zrodlo, HARM_KONEKTOR_ZMIANY[$narzedzie] ?? $narzedzie, ($w['opis'] ?? $narzedzie) . $dopisek, array_slice($zmiany, 0, 300), $typ, $ref, harm_zlecenia_z_args($a));
  return ['wpis' => $wpis, 'zmiany' => $zmiany];
}
/** Konektor (Kamil/Daniel): zapis od razu albo kolejka do decyzji Kamila. */
function harm_konektor_zmiana(PDO $pdo, array $user, string $narzedzie, array $a): array {
  harm_schemat($pdo);
  [$typ, $w] = harm_podglad_zmiany($pdo, $user, $narzedzie, $a);
  if (!isset($w['kod'])) return $w;
  $bazowa = preg_replace('/^harmonogram_/', '', $narzedzie);
  if (harm_moze_zatwierdzac($user) || harm_od_razu($bazowa, $a)) {
    $z = harm_zapisz_podglad($pdo, $user, $typ, $w, $narzedzie, $a, 'claude');
    return ['ZAPISANO' => true, 'opis' => $w['opis'] ?? '', 'zmiany' => array_slice($z['zmiany'], 0, 80), 'wpis_dziennika' => $z['wpis'],
      'informacja' => 'Zapisano w panelu (ślad: zakładka Harmonogram AI → Dziennik zmian). Pomyłkę cofa „harmonogram_cofnij” z numerem wpisu ' . $z['wpis'] . '. Napisz krótko, co zmieniłeś: klient, co, kiedy.'];
  }
  $zmiany = $typ === 'mcp' ? harm_podglad_tekst($w['zmiany'] ?? []) : (array)($w['zmiany'] ?? []);
  $pdo->prepare('INSERT INTO harm_oczekujace(user_id,kto,zrodlo,narzedzie,args_json,opis,zmiany_json,utworzono) VALUES(?,?,?,?,?,?,?,NOW())')
    ->execute([(int)$user['id'], $user['full_name'], 'claude', $narzedzie, json_encode($a, JSON_UNESCAPED_UNICODE), mb_substr((string)($w['opis'] ?? $narzedzie), 0, 500), json_encode(array_slice($zmiany, 0, 300), JSON_UNESCAPED_UNICODE)]);
  $nr = (int)$pdo->lastInsertId();
  harm_dziennik($pdo, $user, 'do_decyzji', 'Czeka na decyzję Kamila: ' . ($w['opis'] ?? $narzedzie), ['oczekujaca' => $nr]);
  return ['CZEKA_NA_KAMILA' => true, 'numer' => $nr, 'opis' => $w['opis'] ?? '', 'zmiany' => array_slice($zmiany, 0, 80),
    'informacja' => 'Nic nie zapisano – ta zmiana wymaga decyzji Kamila i czeka w panelu (pasek „Do zatwierdzenia przez Kamila”). Powiedz to użytkownikowi.'];
}

// ── decyzje Kamila (strona panelu i konektor) ──
/** Wszystko, co czeka na decyzję Kamila. */
function harm_do_zatwierdzenia(PDO $pdo): array {
  $o = [];
  foreach ($pdo->query("SELECT id, kto, opis, zmiany_json, DATE_FORMAT(utworzono,'%Y-%m-%d %H:%i') kiedy FROM harm_oczekujace WHERE stan='czeka' ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC) as $q)
    $o[] = ['rodzaj' => 'oczekujaca', 'id' => (int)$q['id'], 'tytul' => $q['opis'], 'zmiany' => json_decode((string)$q['zmiany_json'], true) ?: [], 'kiedy' => $q['kiedy'], 'kto' => harm_imie(['full_name' => $q['kto']]) . ' (Claude)'];
  $r = $pdo->query("SELECT id, akcje_json, DATE_FORMAT(utworzono,'%Y-%m-%d %H:%i') kiedy FROM harm_czat WHERE rola='ai' AND akcje_json IS NOT NULL AND utworzono > NOW() - INTERVAL 14 DAY ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
  foreach ($r as $m) foreach (json_decode((string)$m['akcje_json'], true) ?: [] as $i => $a)
    if (in_array($a['typ'] ?? '', ['mcp', 'harm'], true) && empty($a['stan']))
      $o[] = ['rodzaj' => 'propozycja', 'id' => $m['id'] . ':' . $i, 'msg_id' => (int)$m['id'], 'idx' => $i, 'tytul' => $a['opis'], 'zmiany' => $a['zmiany'] ?? [], 'kiedy' => $m['kiedy'],
        'kto' => (($u = harm_uzytkownik($pdo, (int)($a['user_id'] ?? 0))) ? harm_imie($u) . ' ' : '') . '(czat AI)'];
  foreach ($pdo->query("SELECT id, rodzaj, tytul, opis, uzasadnienie, przyklad, priorytet, autor, DATE_FORMAT(utworzono,'%Y-%m-%d %H:%i') kiedy FROM harm_zlecenia_zmian WHERE status='nowe' ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC) as $z)
    $o[] = ['rodzaj' => $z['rodzaj'] === 'sugestia' ? 'sugestia' : 'zmiana', 'id' => (int)$z['id'], 'numer' => sprintf('ZZ-%04d', $z['id']), 'tytul' => $z['tytul'], 'opis' => $z['opis'],
      'uzasadnienie' => $z['uzasadnienie'], 'przyklad' => $z['przyklad'], 'priorytet' => $z['priorytet'], 'kto' => $z['autor'], 'kiedy' => $z['kiedy']];
  usort($o, fn($a, $b) => strcmp($b['kiedy'], $a['kiedy']));
  return $o;
}
/** Decyzja Kamila. $rodzaj: oczekujaca | propozycja (id „msg:idx”) | zmiana | sugestia. Zwraca ['ok', 'opis', 'ai' => czy AI panelu ma zareagować]. */
function harm_decyzja(PDO $pdo, array $kamil, string $rodzaj, string $id, bool $tak, string $kom, string $zrodlo): array {
  if (!harm_moze_zatwierdzac($kamil)) throw new HarmBlad('Decyzję podejmuje Kamil.');
  $kom = mb_substr(trim($kom), 0, 2000);
  if ($rodzaj === 'oczekujaca') {
    $st = $pdo->prepare("SELECT * FROM harm_oczekujace WHERE id=? AND stan='czeka'"); $st->execute([(int)$id]); $q = $st->fetch(PDO::FETCH_ASSOC);
    if (!$q) throw new HarmBlad('Ta zmiana ma już decyzję.');
    if ($tak) {
      $tworca = harm_uzytkownik($pdo, (int)$q['user_id']) ?: $kamil; $args = json_decode($q['args_json'], true) ?: [];
      [$typ, $w] = harm_podglad_zmiany($pdo, $tworca, $q['narzedzie'], $args);   // świeży podgląd na aktualnych danych
      if (!isset($w['kod'])) throw new HarmBlad('Nie udało się przygotować zmiany – poproś o nią jeszcze raz.');
      harm_zapisz_podglad($pdo, $tworca, $typ, $w, $q['narzedzie'], $args, $q['zrodlo'], ' – zatwierdził ' . harm_imie($kamil) . ($kom ? " ({$kom})" : ''));
    }
    $pdo->prepare("UPDATE harm_oczekujace SET stan=?, decyzja_komentarz=?, decyzja_kiedy=NOW() WHERE id=?")->execute([$tak ? 'zatwierdzona' : 'odrzucona', $kom ?: null, (int)$q['id']]);
    if (!$tak) harm_zmiana_zapisz($pdo, $kamil, $zrodlo, 'decyzja', 'Odrzucono zmianę od ' . harm_imie(['full_name' => $q['kto']]) . ': ' . $q['opis'] . ($kom ? " – {$kom}" : ''));
    return ['ok' => true, 'opis' => $q['opis'], 'ai' => false];
  }
  if ($rodzaj === 'propozycja') {   // stare propozycje z czatu AI
    [$msgId, $idx] = array_map('intval', explode(':', $id . ':'));
    $st = $pdo->prepare("SELECT akcje_json FROM harm_czat WHERE id=? AND rola='ai'"); $st->execute([$msgId]); $akcje = json_decode((string)$st->fetchColumn(), true) ?: [];
    $a = $akcje[$idx] ?? null; if (!$a || !empty($a['stan'])) throw new HarmBlad('Ta propozycja ma już decyzję.');
    if ($tak) {
      $tworca = harm_uzytkownik($pdo, (int)($a['user_id'] ?? 0)) ?: $kamil;
      if ($a['typ'] === 'mcp') {
        $kod = $a['kod']; if (!empty($a['narzedzie'])) { $pod = mcp_wywolaj_wew($pdo, $tworca, $a['narzedzie'], (array)($a['args'] ?? [])); $kod = $pod['kod'] ?? $kod; }
        $akcje[$idx]['paczka'] = (int)mcp_t_zatwierdz($pdo, $tworca, ['kod' => $kod, '_bez_wpisu' => true])['paczka']; $akcje[$idx]['kod'] = $kod;
        harm_zmiana_zapisz($pdo, $tworca, 'czat_ai', $a['narzedzie'] ?? 'zmiana', $a['opis'] . ' – zatwierdził ' . harm_imie($kamil), $a['zmiany'] ?? [], 'mcp', $akcje[$idx]['paczka'], harm_zlecenia_z_args($a['args'] ?? []));
      } else {
        harm_zatwierdz($pdo, $kamil, $a['kod']);
        harm_zmiana_zapisz($pdo, $kamil, 'czat_ai', $a['narzedzie'] ?? 'zmiana', $a['opis'] . ' – zatwierdził ' . harm_imie($kamil), $a['zmiany'] ?? [], 'harm', $a['kod'], harm_zlecenia_z_args($a['args'] ?? []));
      }
    } elseif ($a['typ'] === 'harm') $pdo->prepare("UPDATE harm_propozycje SET stan='odrzucona' WHERE kod=? AND stan='podglad'")->execute([$a['kod']]);
    $akcje[$idx]['stan'] = $tak ? 'zatwierdzona' : 'odrzucona'; $akcje[$idx]['kto'] = harm_imie($kamil); $akcje[$idx]['kiedy'] = date('Y-m-d H:i');
    $pdo->prepare('UPDATE harm_czat SET akcje_json=? WHERE id=?')->execute([json_encode($akcje, JSON_UNESCAPED_UNICODE), $msgId]);
    return ['ok' => true, 'opis' => $a['opis'], 'ai' => false];
  }
  // zlecenie zmiany w systemie / sugestia AI
  $st = $pdo->prepare("SELECT * FROM harm_zlecenia_zmian WHERE id=? AND status='nowe'"); $st->execute([(int)$id]); $z = $st->fetch(PDO::FETCH_ASSOC);
  if (!$z) throw new HarmBlad('Ta pozycja ma już decyzję.');
  $pdo->prepare("UPDATE harm_zlecenia_zmian SET status=?, decyzja_komentarz=?, decyzja_kto=?, decyzja_kiedy=NOW(), zmieniono=NOW() WHERE id=?")
    ->execute([$tak ? 'zaakceptowane' : 'odrzucone', $kom ?: null, (int)$kamil['id'], (int)$z['id']]);
  $nr = sprintf('ZZ-%04d', $z['id']); $co = $z['rodzaj'] === 'sugestia' ? 'sugestię AI' : 'zmianę w systemie';
  harm_zmiana_zapisz($pdo, $kamil, $zrodlo, 'decyzja', ($tak ? 'Zaakceptowano ' : 'Odrzucono ') . "{$co} {$nr}: {$z['tytul']}" . ($kom ? " – {$kom}" : '') . ($tak && $z['rodzaj'] !== 'sugestia' ? ' (do realizacji w sesji Claude Code)' : ''));
  return ['ok' => true, 'opis' => $z['tytul'], 'ai' => $tak && $z['rodzaj'] === 'sugestia', 'sugestia' => $z];
}
