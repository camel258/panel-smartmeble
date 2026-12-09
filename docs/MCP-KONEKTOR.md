# Konektor Claude (MCP) do panelu SMART MEBLE

Konektor pozwala zlecać Claude (claude.ai, aplikacja Claude na komputerze lub telefonie) zmiany w **grafiku pracy**,
liczenie **przepracowanych dni** i **przypisywanie monterów** do zamówień – zwykłym językiem, np.
„wpisz grafik za grudzień z tego pliku” albo „ile dni przepracował Tomasz w listopadzie?”.

Zasada bezpieczeństwa: **Claude nigdy nie zapisuje od razu.** Najpierw przygotowuje podgląd („dodam 226 wpisów, usunę 3”),
pokazuje go i zapisuje dopiero po Twoim „tak”. Każdą zapisaną paczkę zmian można cofnąć jednym poleceniem.

---

## 1. Instrukcja – plan Claude Team (SMART MEBLE, od 2026-12-03: logowanie OAuth)

### Krok 1 – Kamil (właściciel organizacji Claude) dodaje konektor (raz)
1. Claude → inicjały (lewy dolny róg) → **Ustawienia organizacji (Admin settings) → Konektory (Connectors) → „+ Add” → „Add custom connector”**.
2. **Server URL:** `https://panel.smartmeble.pl/backend/api/mcp.php` – **bez żadnego klucza**.
3. **Continue**. Jeśli Claude pyta o logowanie – zostaw logowanie włączone (OAuth / „Sign in”), pól Client ID / Secret nie wypełniaj
   (Claude zarejestruje się sam). Nazwa: **Panel Smart Meble**. Zapisz.

### Krok 2 – każda osoba z dostępem (Daniel, Kamil) łączy się swoim kontem (raz)
1. Claude → Ustawienia → **Konektory** → przy „Panel Smart Meble” kliknij **„Połącz” (Connect)**.
2. Otworzy się strona logowania panelu SMART MEBLE – wpisz **swój e-mail i hasło do panelu** → „Zaloguj i zezwól”.
3. Gotowe – Claude działa w panelu jako Ty. Inne osoby z organizacji też mogą kliknąć „Połącz”, ale bez dostępu
   (lista MCP_UZYTKOWNICY w panelu) logowanie ich nie wpuści.
4. Połączenie odnawia się samo; po 30 dniach bez używania albo po zmianie dostępu trzeba kliknąć „Połącz” jeszcze raz.

> Zapasowo (np. konto Claude Pro poza organizacją): osobisty link z panelu – menu pod nazwiskiem → „Konektor Claude” →
> „Utwórz link do konektora”, w Claude jako adres konektora z logowaniem „No sign in”. Link = hasło, nikomu go nie pokazuj.

### Krok 3 – podłącz konektor do projektu „Grafik” (zalecane)
1. W Claude kliknij **Projekty → Nowy projekt**, nazwa np. **„Grafik SMART MEBLE”**.
2. W polu **Instrukcje projektu** wklej (można dopisać własne zasady):

   ```
   Pracujesz na panelu zamówień SMART MEBLE przez konektor „Panel Smart Meble”.
   – Zanim coś zmienisz: znajdź id pracowników (narzędzie „pracownicy”) i zamówień („zamowienia_szukaj”). Nie zgaduj.
   – Gdy nazwisko pasuje do kilku osób lub zamówień albo czegoś brakuje w panelu – zapytaj mnie.
   – Zmiany zawsze najpierw jako podgląd; pokaż mi krótkie podsumowanie (ile dodanych/zmienionych/usuniętych, wątpliwości) i zapisz dopiero po moim „tak”.
   – Rodzaje wpisów: montaż, warsztat, urlop, wolne, L4, inne. Dzień pracy = 100%; pół dnia = 50%.
   – Po zapisie podaj numer paczki.
   ```
3. Do projektu możesz dodawać pliki (np. xlsx z grafikiem) w sekcji **Wiedza projektu** albo wrzucać je bezpośrednio do rozmowy.
4. W **każdej nowej rozmowie** w projekcie kliknij ikonę narzędzi (suwaki / „+” pod polem wiadomości)
   i upewnij się, że **„Panel Smart Meble”** jest włączony.

### Krok 4 – używaj
Przykłady poleceń:
- „Pokaż grafik wszystkich na przyszły tydzień.”
- „Ile dni przepracował każdy monter w listopadzie 2026? Rozbij na montaż i warsztat.”
- „Którzy pracownicy mają w listopadzie dni robocze bez żadnego wpisu?”
- „Wpisz grafik za grudzień z załączonego pliku.” (Claude pokaże podgląd i pytania o niejasne pozycje)
- „Przesuń wpisy Sławka z 10.12 na 11.12.”
- „Dopisz Janka do zamówienia Nowak, Gdynia.”
- „Cofnij ostatnią paczkę zmian.”

Za pierwszym razem Claude zapyta o zgodę na użycie narzędzia – możesz wybrać „Zawsze zezwalaj” dla narzędzi odczytu.
Narzędzia zapisu („zatwierdz”, „cofnij”) zostaw z pytaniem.

### Gdy coś nie działa
- „Klucz nieważny” → w panelu (Konektor Claude) utwórz nowy link i podmień go w ustawieniach konektora w Claude.
- Link wyciekł / zgubiony telefon → w panelu kliknij „Utwórz link…” (stary przestaje działać) albo „Wyłącz konektor”.
- Historia zmian z konektora jest na stronie „Konektor Claude” w panelu oraz w narzędziu „historia”.

---

## 2. Co konektor potrafi (narzędzia)

| Narzędzie | Rodzaj | Co robi |
|---|---|---|
| `pracownicy` | odczyt | lista osób (id, imię i nazwisko, rola) |
| `zamowienia_szukaj` | odczyt | szuka zamówień po nazwisku, mieście, opisie lub numerze; bez kwot |
| `grafik` | odczyt | wpisy grafiku w zakresie dat (do 62 dni), opcjonalnie jednej osoby |
| `zestawienie_dni` | odczyt | przepracowane dni na osobę (razem, montaż, warsztat, urlop, wolne, L4, inne), podział na zamówienia, dni robocze bez wpisu (do 366 dni) |
| `przypisania` | odczyt | monterzy przypisani do zamówienia |
| `grafik_zmien` | podgląd | dodaj / ustaw cały dzień / zmień / usuń wpisy grafiku (do 600 w paczce) – zwraca kod |
| `przypisania_zmien` | podgląd | dodaj / usuń montera w zamówieniu – zwraca kod |
| `statusy` | odczyt | lista statusów zamówień |
| `zamowienie` | odczyt | pełna karta zamówienia (kontakt, adres, daty, status, monterzy, wartość i wpłaty – wg uprawnień, uwagi, historia) |
| `zamowienia_zmien` | podgląd | zmiana pól i statusu zamówień (status, przedmiot, uwagi, daty, pomiar wykonany, osoba rozpisująca, dane klienta, adres) |
| `uwagi_dodaj` | podgląd | uwagi wewnętrzne do zamówień (autor = zalogowana osoba) |
| `wplaty_dodaj` | podgląd | wpłaty do zamówień (data, kwota, opis; „Dodał” = zalogowana osoba) |
| `zamowienia_zakoncz` | podgląd | przeniesienie do zakończonych z miesiącem rozliczenia |
| `zatwierdz` | zapis | zapisuje paczkę po kodzie z podglądu (kod ważny 30 min, jednorazowy) |
| `historia` | odczyt | ostatnie paczki zmian |
| `cofnij` | zapis | przywraca stan sprzed paczki; wiersze zmienione później w panelu pomija i wypisuje |

**Od 2026-12-09** konektor może przy zamówieniach to, co osoba na swoim koncie (uprawnienia z panelu), z podglądem i cofaniem.
**Konektor NIE udostępnia:** kasowania zamówień, zmiany wartości/składników zamówienia, użytkowników i haseł, uprawnień,
zakładek sklepów FRONTYPAX/ZBUDUJMEBEL (ich statusy wysyłają maile klientom), wycen i plików.

Rodzaje wpisów grafiku: `montaz` (install), `warsztat` (workshop) – wymagają zamówienia; `urlop` (leave), `wolne` (day_off),
`l4` (sick), `inne` (custom) – bez zamówienia, z notatką. Suma procentów osoby w dniu ≤ 100%.
„Dni pracy” w zestawieniu = montaż + warsztat (dzień = suma procentów / 100).

---

## 3. Dla administratora (Kamil / technicznie)

- **Logowanie OAuth 2.1** (od 2026-12-03): `/.well-known/oauth-protected-resource` i `/.well-known/oauth-authorization-server`
  (vhost nginx panelu → `backend/api/oauth_meta.php`, kopia vhosta `/root/panel.smartmeble.pl.nginx_2026-12-03_1046`),
  rejestracja klienta `oauth_register.php` (tylko adresy powrotu claude.ai / claude.com / localhost), logowanie `oauth_authorize.php`
  (login i hasło panelu, PKCE S256, 10 błędnych prób / 15 min z IP), tokeny `oauth_token.php` (dostęp 1 h, odświeżanie 30 dni z rotacją).
  Tabele `oauth_klienci`, `oauth_kody`, `oauth_tokeny`, `oauth_proby`. Odcięcie osoby: usuń jej id z `MCP_UZYTKOWNICY` – kolejne odświeżenie tokenu zostanie odrzucone.
- **Adres (zapasowo z kluczem):** `https://panel.smartmeble.pl/backend/api/mcp.php?klucz=…` – protokół MCP „Streamable HTTP” (JSON-RPC 2.0, odpowiedzi JSON,
  wersje 2025-06-18 / 2025-03-26 / 2024-11-05). Klucz w adresie albo nagłówek `Authorization: Bearer`.
  Bez nowej subdomeny, usługi i zmian nginx – zwykły plik PHP panelu (pula PHP-FPM `panel`).
- **Kto ma dostęp:** `.env` → `MCP_UZYTKOWNICY=1,2` (id użytkowników; domyślnie Kamil=1, Daniel=2) i tylko role Administrator/Super Admin.
  Usunięcie id z listy natychmiast odcina dostęp. Klucze: tabela `mcp_tokeny` (tylko skrót SHA-256, jeden aktywny na osobę).
- **Dziennik:** `mcp_paczki` (plan, stan przed i po każdej paczki, kto, kiedy, stan: podglad/zapisana/cofnieta),
  `mcp_log` (każde wywołanie narzędzia). Wpisy grafiku mają `created_by/updated_by` = osoba z konektora;
  zmiany przypisań trafiają też do historii zamówienia.
- **Limity:** 240 wywołań/min na klucz, 600 zmian w paczce, daty ±15 miesięcy, zakres odczytu 62 dni (grafik) / 366 dni (zestawienie).
- **Bezpieczeństwo zapisu:** zatwierdzenie sprawdza, czy wiersze nie zmieniły się od podglądu, i sumę procentów; całość w jednej transakcji.
- **Pliki:** `backend/api/mcp.php` (wejście), `backend/lib/mcp_grafik.php` (narzędzia), `backend/api/mcp_klucz.php` + `frontend/konektor.html`
  (tworzenie linku), `backend/api/session_check.php` (flaga `caps.mcp`), `frontend/assets/js/topbar.js` (pozycja w menu).
- **Baza (2026-12):** `work_schedule_entries.work_mode` rozszerzone o `custom, leave, day_off, sick` (wcześniej tylko install/workshop –
  wpisy specjalne zapisywały się bez rodzaju albo wcale; 345 starych wpisów ma pusty rodzaj, w zestawieniu jako „nieznany_rodzaj”).
- **Test ręczny:** `curl -s -X POST '<adres z kluczem>' -H 'Content-Type: application/json' -d '{"jsonrpc":"2.0","id":1,"method":"tools/list"}'`
