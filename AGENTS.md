# ModuVan — Projekt Pokazowy WordPress + WooCommerce + Konfigurator 3D + Python Sync

## 0. Pierwsze zadanie i granice zakresu (ZACZNIJ TUTAJ)
1. **Zacznij od Etapu 0:** sprawdź stan folderu/repozytorium i przygotuj powtarzalne środowisko lokalne w **Docker Compose** (WordPress PHP 8.3, MariaDB, WooCommerce, WP-CLI, Mailpit). Dodaj idempotentny skrypt inicjalizujący motyw, wtyczkę i dane demonstracyjne (możliwy do wielokrotnego uruchomienia bez duplikatów). Na końcu podaj polecenie uruchomienia, adres lokalny i wyniki testów odbioru. Ten etap jest w 100% lokalny — publikacja na VPS to osobne, końcowe zadanie.
2. **Pierwszy działający scenariusz portfolio (Etap 1 — Vertical Slice):** jeden rozmiar vana (`L1`), dwa moduły i jedno wykończenie. Użytkownik wybiera układ, widzi podgląd i cenę, dodaje zestaw do koszyka i składa zamówienie testowe. Sprzedawca widzi wybrane moduły i cenę w panelu WooCommerce. Dopiero po zaliczeniu tego scenariusza dokładaj drugi rozmiar vana (`L2`), trzeci moduł, płatności testowe Stripe, B2B NIP, `m²`, rezerwacje, mapę i moduł Pythona.
3. **Reguły konfiguracji egzekwuje serwer (BEZPIECZEŃSTWO):** przeglądarka wysyła wyłącznie identyfikatory wybranych opcji (nigdy gotowej ceny). Serwer PHP weryfikuje zgodność zestawu (wymiary/kolizje) i oblicza cenę z własnego cennika. Zamówienie zachowuje wybrane parametry i cenę z chwili zakupu. Test odbioru musi sprawdzić próbę podmiany ceny w żądaniu oraz próbę dodania niedozwolonego zestawu.

---

## 1. Cel biznesowy i kontekst
To flagowy **projekt pokazowy / wdrożenie wzorcowe** Kacpra Łamasza (portfolio `https://kacperlamasz.pl/work`, referencje do ofert na **Useme** oraz wpis do CV pod role Python/Fullstack/DevOps).

Funkcje dobrano na podstawie powtarzających się zleceń z Useme tak, aby jeden spójny serwis dawał **3 bezpośrednie linki** pod różne typy ofert:
1. `/konfigurator/` — do ofert na konfiguratory 3D, kalkulatory wymiarów i wyceny B2B.
2. `/sklep/` oraz `/warsztaty/` — do ofert na sklepy WooCommerce, płatności online, dostawy gabarytowe, sprzedaż w paczkach z `m²`, rezerwacje z kalendarzem i vouchery.
3. Moduł Python (`moduvan-catalog-sync`) — dowód do ofert integracyjnych (*Excel → WooCommerce REST API + eksport XML*, bez sugerowania gotowych konektorów do Allegro/Base/Shopera).

**Zasady publicznego demo i uczciwości (KRYTYCZNE):**
- Wyraźny, dyskretny pasek u góry strony: *„Projekt pokazowy — sklep demonstracyjny (płatności testowe Stripe, brak realnej wysyłki)”* oraz `noindex` na wersji publicznej.
- Publiczna ścieżka demo używa danych fikcyjnych i przykładowego rzutu do wyceny B2B (rzeczywisty upload plików, wysyłkę na dowolny e-mail i zapisy do newslettera testujemy w środowisku kontrolowanym; jeśli upload zostanie udostępniony w demie publicznym, musi mieć twardy limit rozmiaru/rozszerzeń, brak publicznego dostępu i automatyczne usuwanie).
- Każda integracja musi być nazwana zgodnie z rzeczywistym źródłem (np. publiczne API MF Biała Lista VAT podpisujemy jako *Biała Lista VAT MF*, nie jako *GUS REGON*).

---

## 2. Koncept branżowy i styl wizualny
- **Marka:** **ModuVan** — polska pracownia modułowych zabudów kamperów/vanów (gotowe moduły DIY, zestawy na wymiar, wyceny dla firm/flot, montaż i warsztaty budowy kampera).
- **Estetyka:** nowoczesne, techniczne rzemiosło (jasne tło, naturalna sklejka/drewno, grafit/antracyt, akcent leśnej zieleni lub bursztynu; zero generycznego „AI slopu”, dopracowane mobile-first).

---

## 3. Twarde ograniczenia techniczne i strategia dev vs produkcja
- **Reguła użytkownika — zakaz Chrome:** NIE uruchamiaj przeglądarki Chrome. Logikę, API, uprawnienia i integracje weryfikuj przez WP-CLI, HTTP/Python, `pytest`/`vitest` oraz API Mailpita; wizualne renderowanie 3D i mobilny checkout weryfikuje ręcznie Kacper (lub po uzgodnieniu Playwright w trybie Firefox).
- **Strategia dev vs produkcja (celowo pod CV i limity RAM):**
  - **Środowisko lokalne (dev, Windows 11 Home):** wyłącznie **Docker Compose** (WordPress PHP 8.3, MariaDB, WP-CLI, Mailpit + testy modułu Pythona), z czystym `docker-compose.yml`, `.env.example` i `README.md` gotowymi na GitHuba (bez żadnych haseł i IP w repo!).
  - **Środowisko produkcyjne (lekki Linux VPS 1 GB RAM, szczegóły dostępu w prywatnych notatkach poza repo):** świadomie **bez demona Dockera** (oszczędność ok. 100 MB RAM obok istniejącego bota) — natywny, lekki stack **Ubuntu + Nginx + FastCGI Cache + PHP 8.3-FPM + MariaDB + Let's Encrypt SSL**. Parametry PHP-FPM (`pm = ondemand`, `max_children = 3`) i MariaDB (`performance_schema = OFF`, `innodb_buffer_pool_size = 32M`) traktuj jako wartości początkowe do weryfikacji pomiarem pod ruchem.
- **ZAKAZ ciężkich wtyczek (1 GB RAM + szybkość mobile):**
  - **ZERO Elementora, Divi, WPBakery, WPML.**
  - Lekki motyw blokowy Gutenberg (**Kadence Free** lub **Blocksy Free** + motyw potomny `moduvan-child`) + **WooCommerce** + **ACF Free** + własna lekka wtyczka **`moduvan-core`** (PHP + JS/Three.js + CSS) + minimalny zestaw darmowych wtyczek.
- **Decyzja techniczna checkoutu:** używamy **klasycznej kasy WooCommerce** (`[woocommerce_checkout]` — nie Checkout Block), aby zachować prostą, stabilną rozbudowę o pole NIP, metadane konfiguratora 3D i pełną kompatybilność wtyczek. W UX kasa jest uproszczona do przejrzystej ścieżki na jednym ekranie z zakupem bez konta.

---

## 4. Mapa podstron i modułów

1. **`/` Strona główna:** wejścia w 3 ścieżki (*Konfigurator 3D*, *Sklep*, *Warsztaty i montaż*), skrót realizacji z CPT, FAQ (`Schema.org FAQPage`), opinie, stopka demo.
2. **`/konfigurator/` (`moduvan-core`, proceduralny Three.js):**
   - Czysta, lekka bryła przestrzeni ładunkowej (podłoga, 2 ścianki, nadkola — NIE cały model auta) w 2 rozmiarach (`L1` / `L2`), 3 moduły (*Łóżko*, *Szafka kuchenna*, *Blat*) i 2 wykończenia (*Sklejka* / *HPL*).
   - Serwerowa walidacja wymiarów/kolizji i wyliczanie ceny; pełna obsługa mobile-first bez konieczności obracania 3D.
   - 2 wyjścia: *„Dodaj konfigurację do koszyka”* (metadane zapisane w zamówieniu Woo) oraz *„Pobierz wycenę PDF / Wyślij do wyceny B2B”*.
3. **`/sklep/` (WooCommerce):**
   - Produkty: 1 zestaw konfigurowalny 3D (klasa: *Paleta* / *Odbiór*), 1 produkt z wariantami + promocja **Omnibus 30 dni**, 1 produkt liczony z `m²` na pełne paczki (*Mata izolacyjna*), 1 małe akcesorium (*Paczkomat/Kurier* — do testu **koszyka mieszanego**), 1 **Voucher na warsztat** (produkt wirtualny bez wysyłki).
   - **Płatności:** oficjalna wtyczka WooCommerce Stripe w trybie Test/Sandbox (karta + testowy BLIK wpisany do portfolio dopiero po osobnym teście; scenariusze: udana płatność, przerwana płatność, ponowiony webhook bez duplikatu, zwrot).
   - **B2B NIP & PDF:** jedno jasno nazwane źródło danych firmowych (walidacja NIP + publiczne API MF Biała Lista VAT); na start jeden konkretny PDF (wycena konfiguracji z linkiem/pobraniem również dla gościa bez konta), a potwierdzenie/proforma zamówienia osobno i spójnie dostarczane w e-mailu zamówienia.
4. **`/wycena-b2b/` + `/kontakt/`:** formularz floty (przekazana konfiguracja z 3D, liczba pojazdów, NIP, przykładowy rzut w demie publicznym lub kontrolowany upload, zgody RODO, newsletter Brevo w trybie testowym, prosty webhook po zamówieniu).
5. **`/warsztaty/` i `/rezerwacja/`:** kalendarz konsultacji/pomiaru z blokadą slotu + zapis na *Warsztaty budowy kampera* z limitem miejsc i możliwością użycia vouchera + potwierdzenia e-mail (Mailpit lokalnie → Brevo na produkcji).
6. **`/realizacje/` (CPT + ACF Free + Galeria Gutenberga + Leaflet):**
   - CPT `realizacja` z polami **ACF Free** (*miasto, model vana, powierzchnia m², czas montażu, współrzędne GPS*) oraz **natywną galerią Gutenberga** (pole `Gallery` w ACF jest tylko w wersji PRO!).
   - Mapa **Leaflet / OpenStreetMap** automatycznie pobierająca pinezki z CPT, z filtrem i linkiem *„Wyznacz trasę”*.
7. **Moduł Python (`python-sync/` / `moduvan-catalog-sync`):**
   - CLI (`openpyxl` + `pydantic` v2 + `google-genai` + `requests` → WooCommerce REST API) z testami `pytest`.
   - **Rozdzielenie trybów:** `--dry-run` (raportuje plan bez zapisu) vs `--pilot` (tworzy szkice w WooCommerce) vs pełna synchronizacja po SKU bez duplikatów + raport CSV odrzuconych wierszy.
   - **Granica AI:** LLM uzupełnia wyłącznie opisy/meta SEO na podstawie danych z arkusza — **SKU, cena, stan i parametry techniczne zawsze pochodzą bezpośrednio z arkusza źródłowego**.
   - Eksport **feedu XML** jako artefaktu w repozytorium (jasno oznaczony jako zwalidowany strukturalnie pod specyfikację Google Merchant Center).

---

## 5. Etapy wdrożenia (z jasnymi testami odbioru)

### Etap 0 — Docker Compose + szkielet + idempotentny seed
- `docker-compose.yml` + `.env.example` (WordPress PHP 8.3, MariaDB, WP-CLI, Mailpit), motyw potomny `moduvan-child`, wtyczka `moduvan-core`, idempotentny skrypt inicjalizujący.
- **Odbiór:** `docker compose up -d` i ponowne uruchomienie skryptu inicjalizującego nie tworzy duplikatów; WP-CLI i Mailpit działają; zero błędów PHP.

### Etap 1 — Vertical Slice (Rdzeń portfolio): 3D (L1, 2 moduły) → Koszyk → Zamówienie
- Klasyczna kasa WooCommerce + konfigurator 3D (`L1`, 2 moduły, 1 wykończenie) z serwerową walidacją i kalkulacją ceny.
- **Odbiór:** przejście całej ścieżki aż do zamówienia widocznego z parametrami u sprzedawcy + test odrzucenia zmanipulowanej ceny w żądaniu i niedozwolonego zestawu.

### Etap 2 — Pełny Konfigurator 3D + Sklep WooCommerce + Stripe Sandbox + B2B NIP + PDF
- Drugi rozmiar (`L2`), 3. moduł, warianty + Omnibus 30 dni, mata `m²` → pełne paczki, koszyk mieszany (paleta + paczka), voucher wirtualny, Stripe Sandbox (udana/przerwana płatność, webhook, zwrot), NIP (Biała Lista VAT MF), wycena PDF + `/wycena-b2b/`.
- **Odbiór:** wszystkie scenariusze koszyka, płatności, NIP i pobrania PDF dla gościa działają bez błędów.

### Etap 3 — Rezerwacje/Warsztaty + CPT/ACF/Galeria Gutenberga + Mapa Leaflet + SEO/GA4
- Kalendarz pomiarów + warsztaty z limitem miejsc + voucher + maile w Mailpicie; CPT `realizacja` + ACF Free + galeria Gutenberga + mapa Leaflet; strona główna `/`, Schema.org (`LocalBusiness`, `Product`, `FAQPage`), obrazy WebP, zdarzenia GA4, cookies/RODO.
- **Odbiór:** rezerwacja blokuje termin i wysyła maila; nowa realizacja w panelu WP od razu pojawia się na mapie Leaflet.

### Etap 4 — Moduł Python (`moduvan-catalog-sync`)
- CLI z `--dry-run`, `--pilot`, idempotentną aktualizacją po SKU, raportem odrzuconych wierszy CSV, eksportem feedu XML i zestawem testów `pytest`.
- **Odbiór:** ponowny import bez duplikatów, poprawne raportowanie błędnych wierszy, zachowanie SKU/ceny/stanu ze źródła, zwalidowana struktura XML.

### Etap 5 — Deploy na lekki Linux VPS (oparty na pomiarach i z planem wycofania)
- Natywny stack (Nginx + FastCGI Cache + PHP-FPM + MariaDB + SSL) z **wyłączeniem z cache dynamicznych ścieżek i sesji WooCommerce** (`/koszyk/`, `/zamowienie/`, `/moje-konto/`, cookies Woo/WP), `noindex`, banerem demo i Brevo SMTP.
- **Odbiór:** zamówienie testowe Stripe Sandbox na produkcji, test w **dwóch niezależnych sesjach** potwierdzający brak mieszania koszyków, pomiar RAM i logów pod ruchem, weryfikacja niezakłóconego działania istniejącego bota na VM oraz udokumentowany krok wycofania zmian (rollback).