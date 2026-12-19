<?php
// Ambro Express – API SOAP (dokumentacja v1.13: https://ambroexpress.pl/nasze-rozwiazania-i-integracje) – 2026-12-19.
// Bez rozszerzenia php-soap: koperty SOAP 1.1 budowane ręcznie, wysyłane curl-em.
// Połączenie zawsze przez HTTPS z PRZYPIĘTYM kluczem publicznym serwera (Ambro ma certyfikat self-signed; samo http
// przesyłałoby login i hasło otwartym tekstem). Gdy Ambro zmieni certyfikat – połączenie zostanie odrzucone, trzeba
// przypiąć nowy klucz (AMBRO_PIN w config/.env albo stała niżej).
// Konfiguracja (config/.env): AMBRO_TRYB=test|prod, AMBRO_LOGIN, AMBRO_HASLO (prod), AMBRO_NADAWCA_* (dane nadawcy).

const AMBRO_URL = ['test' => 'https://dev.api.ambro.opennet.pl/api.asmx', 'prod' => 'https://api.ambro.opennet.pl/api.asmx'];
const AMBRO_PIN = 'sha256//G+cPuJvy3NpZ9ptK+m4QEXg5ScduvFJMtyGlP/bI38w=';   // klucz z 19.12.2026 (ten sam dla test i prod)
const AMBRO_NS = 'http://tempuri.org/';
const AMBRO_USLUGI = [38 => 'Standard', 200 => 'MEBEL'];   // MEBEL = meble złożone – my nadajemy Standard (decyzja Kamila 19.12)
const AMBRO_TYPY = ['Package' => 'paczka', 'Furniture' => 'meble', 'LongPackage' => 'dłużyca', 'Size20' => 'gabaryt 20', 'Palette' => 'paleta'];

class AmbroBlad extends Exception {}

function ambro_tryb(): string { return envv('AMBRO_TRYB', 'test') === 'prod' ? 'prod' : 'test'; }
function ambro_konto(): array {
  if (ambro_tryb() === 'test') return ['demo', 'demo'];   // konto testowe z dokumentacji Ambro
  $l = (string)envv('AMBRO_LOGIN', ''); $h = (string)envv('AMBRO_HASLO', '');
  if ($l === '' || $h === '') throw new AmbroBlad('Brak loginu/hasła Ambro w ustawieniach panelu (config/.env).');
  return [$l, $h];
}
/** Dane nadawcy (Location) – z .env, domyślnie SMART MEBLE Chwaszczyno. */
function ambro_nadawca(): array {
  return [
    'Name' => envv('AMBRO_NADAWCA_NAZWA', 'SMART MEBLE Sp. z o.o.'),
    'Address' => envv('AMBRO_NADAWCA_ADRES', 'ul. Gdyńska 111'),
    'City' => envv('AMBRO_NADAWCA_MIASTO', 'Chwaszczyno'),
    'PostCode' => envv('AMBRO_NADAWCA_KOD', '80-209'),
    'CountryCode' => 'PL',
    'Person' => envv('AMBRO_NADAWCA_OSOBA', 'SMART MEBLE'),
    'Contact' => envv('AMBRO_NADAWCA_TEL', ''),
    'Email' => envv('AMBRO_NADAWCA_EMAIL', 'info@smartmeble.pl'),
    'IsPrivatePerson' => false,
  ];
}

function ambro_x($v): string { return htmlspecialchars((string)$v, ENT_XML1 | ENT_QUOTES, 'UTF-8'); }
/** Tablica PHP → elementy XML (kolejność jak w WSDL). Listy: ['_lista' => 'Parcel', 'elementy' => [...]]. */
function ambro_xml(array $d): string {
  $o = '';
  foreach ($d as $k => $v) {
    if ($v === null) continue;
    if (is_array($v) && isset($v['_lista'])) { $o .= "<$k>"; foreach ($v['elementy'] as $e) $o .= '<' . $v['_lista'] . '>' . (is_array($e) ? ambro_xml($e) : ambro_x($e)) . '</' . $v['_lista'] . '>'; $o .= "</$k>"; }
    elseif (is_array($v)) $o .= "<$k>" . ambro_xml($v) . "</$k>";
    elseif (is_bool($v)) $o .= "<$k>" . ($v ? 'true' : 'false') . "</$k>";
    else $o .= "<$k>" . ambro_x($v) . "</$k>";
  }
  return $o;
}

/** Wywołanie metody; zwraca DOMXPath z odpowiedzią (bez przestrzeni nazw) albo rzuca AmbroBlad. */
function ambro_wywolaj(string $metoda, string $cialo): DOMXPath {
  [$l, $h] = ambro_konto();
  $koperta = '<?xml version="1.0" encoding="utf-8"?><soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body>'
    . '<' . $metoda . ' xmlns="' . AMBRO_NS . '"><token><UserName>' . ambro_x($l) . '</UserName><Password>' . ambro_x($h) . '</Password></token>'
    . $cialo . '</' . $metoda . '></soap:Body></soap:Envelope>';
  $ch = curl_init(AMBRO_URL[ambro_tryb()]);
  curl_setopt_array($ch, [
    CURLOPT_POST => true, CURLOPT_POSTFIELDS => $koperta, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_HTTPHEADER => ['Content-Type: text/xml; charset=utf-8', 'SOAPAction: "' . AMBRO_NS . $metoda . '"'],
    // self-signed: nie sprawdzamy wystawcy, ale WYMAGAMY dokładnie tego klucza publicznego serwera
    CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0, CURLOPT_PINNEDPUBLICKEY => envv('AMBRO_PIN', AMBRO_PIN),
  ]);
  $odp = curl_exec($ch); $kod = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch); $errno = curl_errno($ch);
  if ($odp === false) {
    if ($errno === 90) throw new AmbroBlad('Ambro zmieniło certyfikat serwera – połączenie zablokowane dla bezpieczeństwa. Trzeba przypiąć nowy klucz (AMBRO_PIN).');
    throw new AmbroBlad('Brak połączenia z Ambro: ' . $err);
  }
  $doc = new DOMDocument();
  if (!@$doc->loadXML(preg_replace('/(<\/?)[a-zA-Z0-9]+:/', '$1', preg_replace('/\sxmlns(:\w+)?="[^"]*"/', '', $odp)))) throw new AmbroBlad('Nieczytelna odpowiedź Ambro (HTTP ' . $kod . ').');
  $xp = new DOMXPath($doc);
  $fault = $xp->evaluate('string(//Fault/faultstring)');
  if ($fault !== '') throw new AmbroBlad('Ambro: ' . $fault);
  $rk = trim($xp->evaluate('string(//responseCode)'));
  if ($rk !== '' && $rk !== '0') throw new AmbroBlad('Ambro (kod ' . $rk . '): ' . ambro_blad_pl($xp->evaluate('string(//responseDescription)')));
  return $xp;
}

/** Tłumaczenie najczęstszych komunikatów Ambro. */
function ambro_blad_pl(string $t): string {
  $pola = ['ShipTo->' => 'odbiorca: ', 'ShipFrom->' => 'nadawca: ', 'Contact' => 'telefon', 'PostCode' => 'kod pocztowy', 'Address' => 'adres', 'City' => 'miasto',
    'Person' => 'osoba kontaktowa', 'Email' => 'e-mail', 'Name' => 'nazwa', 'Weight' => 'waga', ' is required' => ' – pole wymagane', 'Field ' => 'Pole '];
  return strtr($t, $pola);
}

function ambro_uslugi(): array {
  $xp = ambro_wywolaj('GetServices', '');
  $o = []; foreach ($xp->query('//Services/Service') as $s) $o[(int)$xp->evaluate('string(ID)', $s)] = $xp->evaluate('string(Name)', $s);
  return $o;
}

/**
 * Nadanie przesyłki. $odbiorca – Location (Name, Address, City, PostCode, Person, Contact, Email, IsPrivatePerson),
 * $paczki – [['Type','Weight','D','W','S']], $opcje – usluga, sms, email, pobranie, ubezpieczenie, opis, referencja.
 * Zwraca numer przesyłki (PackageNo).
 */
function ambro_nadaj(array $odbiorca, array $paczki, array $opcje): string {
  $dod = [];
  if ($opcje['sms'] ?? true) $dod[] = ['Code' => 'SMS'];   // SMS do odbiorcy – domyślnie zawsze (decyzja Kamila 19.12)
  if (!empty($opcje['email'])) $dod[] = ['Code' => 'EMAIL'];
  $req = [
    'ServiceId' => (int)($opcje['usluga'] ?? 38),
    'ShipFrom' => ambro_nadawca(),
    'ShipTo' => $odbiorca + ['CountryCode' => 'PL'],
    'Parcels' => ['_lista' => 'Parcel', 'elementy' => array_map(fn($p) => ['Type' => $p['Type'], 'Weight' => $p['Weight'], 'D' => $p['D'] ?? null, 'W' => $p['W'] ?? null, 'S' => $p['S'] ?? null, 'ContentDescription' => $opcje['opis'] ?? null], $paczki)],
    'Currency' => ['Code' => 'PLN'],
    'COD' => !empty($opcje['pobranie']) ? ['Amount' => number_format((float)$opcje['pobranie'], 2, '.', '')] : null,
    'InsuranceAmount' => !empty($opcje['ubezpieczenie']) ? number_format((float)$opcje['ubezpieczenie'], 2, '.', '') : null,
    'AdditionalServices' => $dod ? ['_lista' => 'AdditionalService', 'elementy' => $dod] : null,
    'LabelFormat' => $opcje['format'] ?? 'PDF',
    'ContentDescription' => $opcje['opis'] ?? null,
    'ReferenceNumber' => $opcje['referencja'] ?? null,
  ];
  $xp = ambro_wywolaj('CreateShipment', '<ShipmentRequest>' . ambro_xml($req) . '</ShipmentRequest>');
  $nr = trim($xp->evaluate('string(//CreateShipmentResult/PackageNo | //PackageNo)'));
  if ($nr === '') throw new AmbroBlad('Ambro nie zwróciło numeru przesyłki.');
  return $nr;
}

/** Etykiety PDF dla numeru przesyłki – zwraca listę ['parcel' => id, 'pdf' => bajty]. */
function ambro_etykiety(string $numer): array {
  $xp = ambro_wywolaj('GetLabel', '<request><PackageNo><string>' . ambro_x($numer) . '</string></PackageNo></request>');
  $o = [];
  foreach ($xp->query('//LabelData/Label') as $l) {
    $b = base64_decode($xp->evaluate('string(MimeData)', $l), true);
    if ($b) $o[] = ['parcel' => $xp->evaluate('string(ParcelID)', $l), 'pdf' => $b];
  }
  if (!$o) throw new AmbroBlad('Ambro nie zwróciło etykiety (spróbuj za chwilę).');
  return $o;
}

/** Anulowanie przesyłki (przed odbiorem przez kuriera). */
function ambro_anuluj(string $numer): void {
  ambro_wywolaj('CancelShipment', '<cancelShipmentRequest><PackageNo><string>' . ambro_x($numer) . '</string></PackageNo></cancelShipmentRequest>');
}

/** Typ opakowania w usłudze Standard (sprawdzone na API 19.12.2026): do 200 cm – paczka, dłuższe – dłużyca; max 50 kg/szt. */
const AMBRO_MAX_KG = 50;
function ambro_typ(float $dl): string { return $dl > 200 ? 'LongPackage' : 'Package'; }

/** Status przesyłki: ['aktualny' => opis, 'kod' => .., 'kiedy' => .., 'historia' => [...]] */
function ambro_status(string $numer): array {
  $xp = ambro_wywolaj('GetTracking', '<packageNo>' . ambro_x($numer) . '</packageNo>');
  $h = [];
  foreach ($xp->query('//Status/OrderStatus') as $s) $h[] = ['kod' => $xp->evaluate('string(Code)', $s), 'opis' => $xp->evaluate('string(Description)', $s), 'kiedy' => str_replace('T', ' ', substr($xp->evaluate('string(EventTimestamp)', $s), 0, 16))];
  return ['aktualny' => $xp->evaluate('string(//CurrentStatus/Description)'), 'kod' => $xp->evaluate('string(//CurrentStatus/Code)'),
    'kiedy' => str_replace('T', ' ', substr($xp->evaluate('string(//CurrentStatus/EventTimestamp)'), 0, 16)), 'historia' => $h];
}

/** Propozycja paczek dla FRONTYPAX: 2 fronty w kartonie, karton +10 cm szer. i wys., 15 kg/m² MDF (zasady Kamila 19.12.2026). */
function ambro_propozycja_frontypax(array $pozycje): array {
  $fronty = [];
  foreach ($pozycje as $p) {
    $wym = '';
    foreach ((array)($p['meta'] ?? []) as $m) if (stripos((string)($m['k'] ?? ''), 'Wymiar frontu') !== false) $wym = (string)$m['v'];
    if (!preg_match('/(\d+(?:[.,]\d+)?)\s*[×x]\s*(\d+(?:[.,]\d+)?)\s*cm/u', $wym ?: (string)($p['nazwa'] ?? ''), $mm)) continue;
    $a = (float)str_replace(',', '.', $mm[1]); $b = (float)str_replace(',', '.', $mm[2]);
    for ($i = 0; $i < max(1, (int)($p['ilosc'] ?? 1)); $i++) $fronty[] = [min($a, $b), max($a, $b)];
  }
  usort($fronty, fn($x, $y) => [$y[1], $y[0]] <=> [$x[1], $x[0]]);   // największe najpierw – w parach podobne rozmiary
  $kgFrontu = fn($f) => ($f[0] / 100) * ($f[1] / 100) * 15;
  $kartony = []; $i = 0;
  while ($i < count($fronty)) {   // po 2 fronty w kartonie; pojedynczo, gdy para przekroczyłaby 50 kg
    $para = [$fronty[$i]];
    if (isset($fronty[$i + 1]) && $kgFrontu($fronty[$i]) + $kgFrontu($fronty[$i + 1]) <= AMBRO_MAX_KG) $para[] = $fronty[$i + 1];
    $kartony[] = $para; $i += count($para);
  }
  $paczki = [];
  foreach ($kartony as $para) {
    $szer = max(array_column($para, 0)) + 10; $dl = max(array_column($para, 1)) + 10;
    $kg = 0; foreach ($para as $f) $kg += $kgFrontu($f);
    $paczki[] = ['Type' => ambro_typ($dl), 'D' => (int)ceil($dl), 'S' => (int)ceil($szer), 'W' => 10, 'Weight' => max(1, (int)ceil($kg)), 'opis' => count($para) . ' front' . (count($para) > 1 ? 'y' : '')];
  }
  return ['fronty' => count($fronty), 'paczki' => $paczki];
}
