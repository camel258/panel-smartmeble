# Harmonogram AI (etap 0 planu AI) – 2026-12-20

Zakładka `frontend/harmonogram_ai.html` (menu Planowanie → Harmonogram AI), tylko Kamil i Daniel
(`.env` `HARMONOGRAM_UZYTKOWNICY`, domyślnie `1,2`; sprawdzane przy każdym żądaniu w `backend/api/harmonogram.php`).

## Co jest
- **Czat z AI** (Claude API, `claude-sonnet-5-5`, klucz `ANTHROPIC_API_KEY`): wspólny dla Kamila i Daniela, wiadomości podpisane.
  Odpowiedź liczona w tle (`fastcgi_finish_request`), przeglądarka odpytuje `akcja=stan`.
  Narzędzia: konektor MCP (grafik, zamówienia, przypisania, uwagi) + etapy, normy, obciążenie, dostawy, pytania, widok, zlecenia zmian, koszty.
  Przy odmowie filtra bezpieczeństwa – serwerowy fallback (`fallbacks: "default"`, beta `server-side-fallback-2026-07-01`).
- **Zmiany danych tylko po kliknięciu „Zatwierdź”** (kod panelu; model nie ma narzędzia zatwierdzania). Każdą zatwierdzoną zmianę można cofnąć.
- **Widoki z konfiguracji** (`harm_widoki`, wersje + cofanie): `tydzien` (grupuj osoba/ekipa/tryb), `os` (oś czasu zleceń z etapami),
  `obciazenie` (godziny dostępne z grafiku vs potrzebne z etapów). AI zmienia wygląd narzędziem `widok_zmien` w ramach `HARM_WIDOK_OPCJE`.
- **Pytania od AI** (`harm_pytania`) – odpowiedź kliknięciem; odpowiedź o przypisaniu maila zapisuje się od razu.
- **Skrzynka zamowienia@** (`backend/cli/harmonogram.php poczta`, cron co 5 min): TYLKO ODCZYT (EXAMINE + BODY.PEEK) – nic nie przenosi
  ani nie oznacza (skrzynki używa Dominika). Stan UID per folder w `harm_poczta_stan`. Poczta masowa pomijana bez AI.
  Przypisanie do zlecenia tylko gdy pewne (numer zlecenia w treści albo jeden kandydat z nazwiskiem w mailu) – inaczej pytanie.
  Start: `HARMONOGRAM_POCZTA_OD` / `harm_stan.poczta_od` (domyślnie 2026-12-14).
- **Raport poranny** 7:00 pn–pt (`… harmonogram.php raport`, podgląd `--pokaz`) do Kamila i Daniela; koszty API tylko dla `HARMONOGRAM_KOSZTY_DLA` (Kamil).
- **Koszty API**: panel liczy z `usage` każdej odpowiedzi (`harm_api_koszty`), pula miesięczna 120 USD (`harm_stan.pula_usd`),
  mail przy 80%, czat staje przy 100%. Kafelek na dashboardzie (tylko `HARMONOGRAM_KOSZTY_DLA`).
- **Zlecenia zmian** (`harm_zlecenia_zmian` + pliki `/var/www/panel.smartmeble.pl/_private_files/zlecenia-ai/ZZ-NNNN.md`, mail do Kamila).
  Realizacja: w sesji Claude Code panelu polecenie „zrób zlecenia z kolejki” → przenieść plik do `docs/zlecenia-ai/`, zrobić na gałęzi, wdrożyć po OK.
- **Dziennik** `harm_dziennik` (kto, co, kiedy).

## Cron
`/etc/cron.d/panel-smartmeble-harmonogram`, log `/var/log/panel-smartmeble-harmonogram.log`.

## Etap C – Przebieg zleceń (22.12.2026)
Plan: `docs/plan-przebieg-zlecenia.html`. Kod: `backend/lib/przebieg.php`, API `backend/api/przebieg.php` (panel) i `backend/api/stanowisko.php` (ekran przy maszynie, klucz w nagłówku X-Stanowisko), cron `backend/cli/przebieg.php` (`/etc/cron.d/panel-smartmeble-przebieg`, log `/var/log/panel-smartmeble-przebieg.log`).
- 10 kroków (umowa, pomiar, rozpiska, zamówienie, dostawa, cięcie, oklejanie, lakiernia, skręcanie, montaż); terminy wstecz od montażu wg norm (`harm_stan.przeb_normy`, domyślnie M-21/M-20/M-14/M-10/M-7/M-7/M-1). Stan liczony z listy kontrolnej (order_checklists), statusu zlecenia, listy materiałów, dostaw z maili i kolejek; zlecenia z rozpoczętym montażem mają wcześniejsze kroki zaliczone.
- Tabele: przeb_zlecenia, przeb_materialy, przeb_kolejka, przeb_stanowiska (token sha256), przeb_analizy, przeb_pytania, przeb_alerty.
- Strony: `przebieg.html` (tablica, do zamówienia, kolejki oklejarka/lakiernia/CNC, pytania z umów, stanowiska i normy), sekcja na karcie zamówienia (`assets/js/przebieg_karta.js`), `stanowisko.html` (kiosk; adres z #t=KLUCZ zapisuje klucz w przeglądarce).
- AI: analiza umowy/specyfikacji/rysunków (Sonnet, PDF jako document) → szkic materiałów, pytania do podpisującego (mail), rzeczy do dosłania; wczytanie rozpiski (Corpus XLSX/CSV/PDF albo tekst) → lista materiałów. Pilne alerty tylko dla zleceń prowadzonych w nowym systemie.
- Grafik Harmonogramu AI: widok tygodnia domyślnie „według zleceń” (grupuj=zlecenie).
