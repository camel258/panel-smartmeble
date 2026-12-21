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
