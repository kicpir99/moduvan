# ModuVan — Projekt Pokazowy (WordPress + WooCommerce + Konfigurator 3D + Python Sync)

> **Tryb demonstracyjny:** Sklep demonstracyjny z płatnościami testowymi Stripe Sandbox i brakiem realnej wysyłki. Repozytorium zawiera wyłącznie bezpieczne pliki konfiguracyjne i dane demonstracyjne — bez haseł, kluczy API i adresów serwerów.

**ModuVan** to wdrożenie pokazowe polskiej pracowni modułowych zabudów kamperów/vanów zaprojektowane pod lekki hosting (1 GB RAM) — bez ciężkich kreatorów stron (zero Elementora, Divi, WPBakery, WPML), w oparciu o **Kadence Free + motyw potomny `moduvan-child` + własną wtyczkę `moduvan-core` + WooCommerce + ACF Free**.

---

## 3 główne ścieżki prezentacyjne

| Ścieżka | Zakres |
|---|---|
| **`/konfigurator/`** | Proceduralny konfigurator 3D (Three.js, `L1`/`L2H2`, 3 moduły, 2 wykończenia, dodatki, plan 2D, obsługa mobile-first). Przeglądarka wysyła wyłącznie ID opcji — serwer PHP waliduje wymiary/kolizje i wylicza cenę. |
| **`/sklep/`**, **`/koszyk/`**, **`/zamowienie/`**, **`/warsztaty/`**, **`/rezerwacja/`**, **`/realizacje/`**, **`/wycena-b2b/`** | Pełny e-commerce WooCommerce (klasyczna kasa, warianty + Omnibus 30 dni, kalkulator `m²` → pełne paczki, koszyk mieszany paleta/kurier, voucher wirtualny wydawany dopiero po płatności, Stripe Sandbox karta + BLIK, NIP przez publiczne API **Biała Lista VAT MF**, PDF wyceny dla gościa), atomowe rezerwacje pomiaru/warsztatów, CPT `realizacja` + ACF Free + galeria Gutenberga + mapa **Leaflet/OpenStreetMap**. |
| **`python-sync/`** (`moduvan-catalog-sync`) | Niezależne CLI Python (`openpyxl` + `pydantic` v2 + `google-genai` + `requests` → WooCommerce REST API v3) z trybami `--dry-run`, `--pilot` (`draft`) i `--sync` po `SKU` bez duplikatów, raportem odrzuconych wierszy CSV i eksportem XML zwalidowanym strukturalnie pod specyfikację Google Merchant Center (bez gotowych konektorów do Allegro/Base/Shopera). |

---

## Architektura i bezpieczeństwo

- **Serwerowe reguły konfiguratora 3D:** manipulacja ceną w żądaniu lub próba dodania kolidującego zestawu zostaje odrzucona po stronie PHP.
- **Stripe Sandbox (Card + BLIK):** oficjalna wtyczka `WooCommerce Stripe Gateway` + bezpieczna rekonsyliacja statusu `PaymentIntent` po stronie serwera (weryfikacja kwoty, waluty i `metadata.order_id` przed `payment_complete()`). Lokalny mostek webhooka aktywuje się wyłącznie gdy `WP_ENVIRONMENT_TYPE === 'local'`.
- **Lekki mailer SMTP bez dodatkowych wtyczek:** klasa `ModuVanCore\Mailpit_Smtp` obsługuje lokalny **Mailpit** (bez auth/TLS) oraz produkcyjny **Brevo SMTP** (`smtp-relay.brevo.com:587`, TLS + auth) przez zmienne środowiskowe lub stałe w `wp-config.php`.
- **Publiczne demo i indeksowanie:** dyskretny pasek górny `.moduvan-demo-banner`, nagłówek `X-Robots-Tag: noindex, nofollow`, zablokowany publiczny dostęp do `/wp-content/uploads/moduvan-private-b2b/` (HTTP 403).
- **Integracje nazywane uczciwie:** dane firmowe z NIP pochodzą z publicznego API **Biała Lista VAT MF**; LLM w `python-sync` generuje wyłącznie opisy/meta SEO (SKU, cena, stan i parametry pochodzą zawsze z arkusza źródłowego).

---

## Szybki start (środowisko lokalne — Docker Compose)

### Wymagania
- Docker Desktop / Docker Compose v2+
- Wolne porty lokalne: `8080` (WordPress), `8025` (Mailpit UI), `1025` (Mailpit SMTP)

### Uruchomienie
```powershell
Copy-Item .env.example .env
powershell -ExecutionPolicy Bypass -File .\scripts\init.ps1
```
Lub ręcznie:
```powershell
docker compose up -d
docker compose run --rm wpcli /bin/sh /scripts/init.sh
```
Skrypt `init.sh` / `scripts/seed.php` jest **idempotentny** — ponowne uruchomienie nie tworzy duplikatów stron, produktów, realizacji ani pozycji menu.

### Adresy lokalne
- **Strona główna:** `http://localhost:8080/`
- **Konfigurator 3D:** `http://localhost:8080/konfigurator/`
- **Sklep WooCommerce:** `http://localhost:8080/sklep/`
- **Warsztaty i montaż:** `http://localhost:8080/warsztaty/`
- **Rezerwacja pomiaru:** `http://localhost:8080/rezerwacja/`
- **Realizacje + mapa Leaflet:** `http://localhost:8080/realizacje/`
- **Wycena B2B (NIP / MF):** `http://localhost:8080/wycena-b2b/`
- **Mailpit (przechwycone maile):** `http://localhost:8025/`
- **Panel WordPress:** `http://localhost:8080/wp-admin/` (dane z `.env`)
- **REST Health:** `http://localhost:8080/wp-json/moduvan/v1/health`

---

## Testy

### Testy jednostkowe PHP (logika konfiguratora, koszyka, Omnibus, NIP, PDF, rezerwacji, realizacji, SMTP)
```powershell
docker compose run --rm wpcli php /tests/php/run.php
```

### Testy modułu Python (`moduvan-catalog-sync`)
```powershell
python-sync\.venv\Scripts\pytest.exe -v python-sync\tests
```
Szczegóły CLI znajdziesz w [python-sync/README.md](python-sync/README.md).

### Test integracyjny środowiska (bez Chrome)
```bash
./deploy/scripts/verify-production.sh http://localhost:8080 --skip-cache-check
```

---

## Konfiguracja zmiennych środowiskowych (`.env`)

Plik `.env` jest ignorowany przez Git — **nigdy go nie commituj**. Najważniejsze zmienne:
- `MODUVAN_SMTP_HOST`, `MODUVAN_SMTP_PORT`, `MODUVAN_SMTP_USER`, `MODUVAN_SMTP_PASS`, `MODUVAN_SMTP_SECURE` — puste `USER`/`PASS` kierują pocztę do lokalnego Mailpita; uzupełnione włączają uwierzytelniony TLS/SSL (np. Brevo SMTP).
- `STRIPE_TEST_PUBLISHABLE_KEY`, `STRIPE_TEST_SECRET_KEY`, `STRIPE_TEST_WEBHOOK_SECRET` — klucze testowe Stripe Sandbox.
- `MODUVAN_STRIPE_LOCAL_WEBHOOK_SECRET` — lokalny sekret do testów podpisanych webhooków (`WP_ENVIRONMENT_TYPE=local`).
- `BREVO_API_KEY`, `MODUVAN_ORDER_WEBHOOK_URL`, `MODUVAN_GA4_ID` — opcjonalne integracje.
- `WOO_BASE_URL`, `WOO_AUTH_USER`, `WOO_AUTH_APP_PASSWORD`, `GEMINI_API_KEY` — konfiguracja modułu `python-sync/`.

---

## Wdrożenie na lekki Linux VPS (1 GB RAM, Etap 5)

Na serwerze produkcyjnym 1 GB RAM świadomie rezygnujemy z demona Dockera (oszczędność ok. 100 MB RAM obok istniejącego bota) na rzecz natywnego stacku **Ubuntu + Nginx + FastCGI Cache + PHP 8.3-FPM + MariaDB + Let's Encrypt SSL**.

Kompletne szablony i instrukcje znajdują się w katalogu `deploy/`:
- [`deploy/VPS-DEPLOY.md`](deploy/VPS-DEPLOY.md) — pełna instrukcja wdrożenia, SSL, webhook Stripe Sandbox, test 2 sesji i rollback.
- [`deploy/nginx/moduvan-fastcgi-cache.conf`](deploy/nginx/moduvan-fastcgi-cache.conf) — strefa FastCGI Cache.
- [`deploy/nginx/moduvan.conf.template`](deploy/nginx/moduvan.conf.template) — vhost z bypass dla dynamicznych ścieżek/cookies WooCommerce oraz blokadą `HTTP 403` na `moduvan-private-b2b`.
- [`deploy/php-fpm/moduvan-pool.conf`](deploy/php-fpm/moduvan-pool.conf) — pula PHP 8.3-FPM (`pm = ondemand`, `max_children = 3`, OPcache 64M).
- [`deploy/mariadb/99-moduvan-low-ram.cnf`](deploy/mariadb/99-moduvan-low-ram.cnf) — konfiguracja MariaDB (`performance_schema = OFF`, `innodb_buffer_pool_size = 32M`).
- [`deploy/scripts/verify-production.sh`](deploy/scripts/verify-production.sh) — automatyczny skrypt odbioru (m.in. izolacja 2 sesji koszyka, `noindex`, cache `HIT`/`BYPASS`, RAM, logi, bot systemd).
- [`deploy/scripts/rollback.sh`](deploy/scripts/rollback.sh) — szybkie wycofanie wydania lub wyłączenie vhosta.
