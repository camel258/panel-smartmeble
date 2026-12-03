# Konektor Claude (MCP) do panelu SMART MEBLE

Konektor pozwala zlecać Claude (claude.ai, aplikacja Claude na komputerze lub telefonie) zmiany w **grafiku pracy**,
liczenie **przepracowanych dni** i **przypisywanie monterów** do zamówień – zwykłym językiem, np.
„wpisz grafik za grudzień z tego pliku” albo „ile dni przepracował Tomasz w listopadzie?”.

Zasada bezpieczeństwa: **Claude nigdy nie zapisuje od razu.** Najpierw przygotowuje podgląd („dodam 226 wpisów, usunę 3”),
pokazuje go i zapisuje dopiero po Twoim „tak”. Każdą zapisaną paczkę zmian można cofnąć jednym poleceniem.

---

## 1. Instrukcja dla Daniela (i każdego, kto dostanie dostęp)

### Krok 1 – utwórz swój link (raz)
1. Zaloguj się do panelu https://panel.smartmeble.pl.
2. Kliknij swoje **nazwisko w prawym górnym rogu → „Konektor Claude”**.
3. Kliknij **„Utwórz link do konektora”** i **„Kopiuj link”**.
   Link jest pokazywany tylko raz. Traktuj go jak hasło – nie wysyłaj mailem, nikomu nie pokazuj.

### Krok 2 – dodaj konektor w Claude (raz)
1. Wejdź na https://claude.ai (lub otwórz aplikację Claude na komputerze) i zaloguj się.
2. Kliknij swoje inicjały (lewy dolny róg) → **Ustawienia (Settings) → Konektory (Connectors)**.
3. Na dole listy kliknij **„Dodaj niestandardowy konektor” (Add custom connector)**.
4. Wpisz:
   - **Nazwa:** `Panel Smart Meble`
   - **Adres URL:** wklej skopiowany link (zaczyna się od `https://panel.smartmeble.pl/backend/api/mcp.php?klucz=`)
   - pola „OAuth Client ID / Secret” (Ustawienia zaawansowane) **zostaw puste**.
5. Kliknij **Dodaj (Add)**. Konektor pojawi się na liście.

> **Plan Team (SMART MEBLE):** konektor organizacji dodaje właściciel (Kamil). Link dla Daniela Kamil tworzy sam w panelu:
> „Konektor Claude” → lista „Link dla osoby” → **Daniel** → „Utwórz link…”, i wkleja go w Claude: inicjały → **Ustawienia organizacji
> (Admin settings) → Konektory → Dodaj niestandardowy konektor**, uwierzytelnianie **„No sign in”**. Konektor włącza u siebie tylko Daniel –
> każdy, kto go włączy, działa w panelu jako Daniel. Docelowo: logowanie OAuth (każdy swoim loginem do panelu).
>
> Konto Claude musi pozwalać na własne konektory (plan Pro, Max, Team lub Enterprise).
> W planie **Team/Enterprise** konektor dodaje właściciel organizacji w *Ustawienia organizacji → Konektory*,
> a potem każdy użytkownik klika przy nim **„Połącz”**. Wtedy każda osoba wkleja swój własny link – nie jeden wspólny.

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
| `zatwierdz` | zapis | zapisuje paczkę po kodzie z podglądu (kod ważny 30 min, jednorazowy) |
| `historia` | odczyt | ostatnie paczki zmian |
| `cofnij` | zapis | przywraca stan sprzed paczki; wiersze zmienione później w panelu pomija i wypisuje |

**Konektor NIE udostępnia:** statusów zamówień, kasowania zamówień, finansów (kwoty, wpłaty, składniki), danych
kontaktowych klientów, użytkowników i haseł, uprawnień, zakładek sklepów FRONTYPAX/ZBUDUJMEBEL, wycen i plików.

Rodzaje wpisów grafiku: `montaz` (install), `warsztat` (workshop) – wymagają zamówienia; `urlop` (leave), `wolne` (day_off),
`l4` (sick), `inne` (custom) – bez zamówienia, z notatką. Suma procentów osoby w dniu ≤ 100%.
„Dni pracy” w zestawieniu = montaż + warsztat (dzień = suma procentów / 100).

---

## 3. Dla administratora (Kamil / technicznie)

- **Adres:** `https://panel.smartmeble.pl/backend/api/mcp.php?klucz=…` – protokół MCP „Streamable HTTP” (JSON-RPC 2.0, odpowiedzi JSON,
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
