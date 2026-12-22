# ModuVan

*[Polish version below](#moduvan--wersja-polska)*

> **Modular Campervan Conversion Showcase — WordPress + WooCommerce + Server-Validated 3D Configurator + Python Catalog Sync CLI**  
> *Demo store running Stripe Sandbox test payments (no real shipping, `noindex, nofollow`). Repository contains zero passwords, API keys, or server IPs.*

[![PHP 8.3](https://img.shields.io/badge/PHP-8.3-777BB4?logo=php&logoColor=white)](https://www.php.net/)
[![WordPress + WooCommerce](https://img.shields.io/badge/WordPress-WooCommerce-21759B?logo=wordpress&logoColor=white)](https://woocommerce.com/)
[![Three.js](https://img.shields.io/badge/3D-Three.js-000000?logo=threedotjs&logoColor=white)](https://threejs.org/)
[![Python](https://img.shields.io/badge/Python-Pydantic%20v2-3776AB?logo=python&logoColor=white)](python-sync/README.md)
[![Stripe Sandbox](https://img.shields.io/badge/Payments-Stripe%20Sandbox-635BFF?logo=stripe&logoColor=white)](https://stripe.com/docs/testing)
[![Nginx FastCGI](https://img.shields.io/badge/Nginx-FastCGI%20Cache-009639?logo=nginx&logoColor=white)](deploy/VPS-DEPLOY.md)
[![Docker Compose](https://img.shields.io/badge/Dev-Docker%20Compose-2496ED?logo=docker&logoColor=white)](docker-compose.yml)

---

## Live Demo

- **Home:** https://moduvan.kacperlamasz.pl/
- **3D Configurator:** https://moduvan.kacperlamasz.pl/konfigurator/
- **WooCommerce Store:** https://moduvan.kacperlamasz.pl/sklep/
- **Workshops & Bookings:** https://moduvan.kacperlamasz.pl/warsztaty/
- **Projects Map (Leaflet):** https://moduvan.kacperlamasz.pl/realizacje/
- **B2B Fleet Quote (NIP / MF):** https://moduvan.kacperlamasz.pl/wycena-b2b/

> *Note: This is a portfolio showcase in demonstration mode (Stripe Sandbox test mode, `X-Robots-Tag: noindex, nofollow`, no real fulfillment or shipping).*

---

## Overview

**ModuVan** is a full-stack showcase for a Polish modular campervan conversion workshop, deliberately engineered for **low-memory hosting (1 GB RAM)** without heavy page builders (zero Elementor, Divi, WPBakery, or WPML). It runs on **Kadence Free + `moduvan-child` theme + custom `moduvan-core` plugin + WooCommerce + ACF Free** alongside an independent **Python catalog sync CLI (`python-sync/`)**.

| Track | Path | Capabilities |
|---|---|---|
| **3D Configurator & B2B** | `/konfigurator/`, `/wycena-b2b/` | Procedural Three.js configurator (`L1`/`L2H2`, 3 modules, 2 finishes, add-ons, 2D plan, mobile-first). Server-side collision checks, pricing, guest PDF quote export, and fleet quotes with Polish NIP verification via **Biała Lista VAT MF**. |
| **E-Commerce & Bookings** | `/sklep/`, `/warsztaty/`, `/rezerwacja/`, `/realizacje/` | Classic WooCommerce checkout, variants + **Omnibus 30-day lowest price**, `m²` → full-pack calculator, mixed-cart shipping (pallet/courier), post-payment virtual vouchers, **Stripe Sandbox (Card + BLIK)**, atomic workshop/measurement bookings, and `realizacja` CPT + ACF Free + Gutenberg gallery + **Leaflet / OpenStreetMap**. |
| **Python Integration CLI** | [`python-sync/`](python-sync/README.md) | Standalone `openpyxl` + `pydantic` v2 + `google-genai` + `requests` CLI syncing Excel catalogs into **WooCommerce REST API v3** (`--dry-run`, `--pilot` drafts, idempotent `--sync` by `SKU`), CSV rejected-row reports, and XML feed structurally validated against Google Merchant Center specs (no Allegro/Base/Shoper connectors). |

---

## System Architecture

```mermaid
flowchart TD
    U[Browser / Mobile] --> N[Nginx + Let's Encrypt SSL<br/>FastCGI Cache + Woo Bypass]
    N -->|Static & cached GET| C[(FastCGI Cache)]
    N -->|Dynamic / Cart / Checkout / REST| WP[PHP 8.3-FPM ondemand<br/>WordPress + WooCommerce + moduvan-core]
    WP --> DB[(MariaDB 10.11 Low-RAM)]
    WP -->|Card / BLIK / Webhook| ST[Stripe Sandbox API]
    WP -->|NIP Lookup| MF[Biala Lista VAT MF API]
    WP -->|TLS SMTP 587| BR[Brevo SMTP / Local Mailpit]
    PY[python-sync CLI<br/>Excel + Pydantic v2 + Gemini SEO] -->|REST API v3 by SKU| WP
    PY --> XML[Google Merchant XML<br/>& Rejected Rows CSV]
```

---

## Key Engineering Highlights

1. **Server-Enforced 3D Configurator Rules:** The browser submits only option IDs — never a calculated price. PHP validates dimensions, prevents colliding layouts, computes authoritative pricing, and persists exact configuration snapshots on the WooCommerce order.
2. **Hardened WooCommerce + Stripe Sandbox (Card & BLIK):** Uses the classic checkout for clean extensibility (`NIP`, configurator metadata, virtual-only checkout simplification, `COD` restricted to local pickup). Server-side `PaymentIntent` reconciliation verifies amount, currency, and `metadata.order_id` before marking orders paid; the local webhook bridge disables itself automatically outside `WP_ENVIRONMENT_TYPE === 'local'`.
3. **Lightweight Built-in SMTP Routing:** `ModuVanCore\Mailpit_Smtp` handles both unauthenticated local **Mailpit** and authenticated production **Brevo SMTP** (TLS/SSL, port 587/465) via env vars or `wp-config.php` constants — zero extra WordPress SMTP plugins needed.
4. **Strict Security & Cache Isolation:** Nginx enforces `403` on `/wp-config.php`, `/wp-content/uploads/moduvan-private-b2b/`, `xmlrpc.php`, hidden dotfiles (`.env`, `.git`), and PHP execution in `uploads/`. FastCGI Cache explicitly bypasses `POST`, any query string (`?wc-api=`, `?add-to-cart=`), dynamic WooCommerce/form routes, and WP/Woo session cookies.
5. **AI Guardrails in `python-sync/`:** Google Gemini (`google-genai`) enriches only SEO descriptions/meta fields — `SKU`, price, stock quantity, and technical specifications always come deterministically from the source spreadsheet.
6. **1 GB RAM Native VPS Strategy:** Local dev uses **Docker Compose** (`wordpress:php8.3-apache`, `mariadb:11.4`, `mailpit`), while production runs a native **Ubuntu + Nginx + PHP 8.3-FPM (`pm = ondemand`, `max_children = 3`) + MariaDB (`performance_schema = OFF`, `innodb_buffer_pool_size = 32M`)** stack without the Docker daemon overhead.

---

## Quick Start (Local Docker Compose)

**Requirements:** Docker Desktop / Docker Compose v2+, free local ports `8080`, `8025`, `1025`.

```powershell
Copy-Item .env.example .env
powershell -ExecutionPolicy Bypass -File .\scripts\init.ps1
```

Or manually:

```powershell
docker compose up -d
docker compose run --rm wpcli /bin/sh /scripts/init.sh
```

The initialization script (`scripts/init.sh` + `scripts/seed.php`) is **idempotent** — re-running it does not create duplicate pages, products, projects, or menu items.

- **Site:** `http://localhost:8080/`
- **Mailpit UI:** `http://localhost:8025/`
- **REST Health:** `http://localhost:8080/wp-json/moduvan/v1/health`

---

## Automated Tests

```powershell
# PHP unit tests (30 tests: configurator, cart, Omnibus, NIP, PDF, bookings, projects, contact, SMTP)
docker compose run --rm wpcli php /tests/php/run.php

# Python CLI tests (11 pytest tests: validation, AI boundary, idempotent sync, GMC XML)
python-sync\.venv\Scripts\pytest.exe -v python-sync\tests
```

```bash
# HTTP acceptance suite (no Chrome: HTTP 200, noindex, demo banner, 403 private B2B, 2-session cart isolation)
./deploy/scripts/verify-production.sh https://moduvan.kacperlamasz.pl
```

---

## VPS Deployment & Rollback

Full runbook, low-RAM configs, verification, and rollback scripts live in [`deploy/`](deploy/):
- [`deploy/VPS-DEPLOY.md`](deploy/VPS-DEPLOY.md) — step-by-step native Ubuntu setup, SSL, Stripe webhook, Brevo SMTP, verification & rollback
- [`deploy/nginx/moduvan-fastcgi-cache.conf`](deploy/nginx/moduvan-fastcgi-cache.conf) & [`deploy/nginx/moduvan.conf.template`](deploy/nginx/moduvan.conf.template)
- [`deploy/php-fpm/moduvan-pool.conf`](deploy/php-fpm/moduvan-pool.conf) & [`deploy/mariadb/99-moduvan-low-ram.cnf`](deploy/mariadb/99-moduvan-low-ram.cnf)
- [`deploy/scripts/verify-production.sh`](deploy/scripts/verify-production.sh) & [`deploy/scripts/rollback.sh`](deploy/scripts/rollback.sh)

---

## Environment Variables (`.env`)

Never commit `.env` to Git (ignored via `.gitignore`):
- `MODUVAN_SMTP_HOST`, `MODUVAN_SMTP_PORT`, `MODUVAN_SMTP_USER`, `MODUVAN_SMTP_PASS`, `MODUVAN_SMTP_SECURE` — empty `USER`/`PASS` route mail to local Mailpit; populated values enable authenticated TLS/SSL (e.g. Brevo SMTP).
- `STRIPE_TEST_PUBLISHABLE_KEY`, `STRIPE_TEST_SECRET_KEY`, `STRIPE_TEST_WEBHOOK_SECRET` — Stripe Sandbox keys.
- `MODUVAN_STRIPE_LOCAL_WEBHOOK_SECRET` — local signed webhook secret (`WP_ENVIRONMENT_TYPE=local`).
- `BREVO_API_KEY`, `MODUVAN_ORDER_WEBHOOK_URL`, `MODUVAN_GA4_ID` — optional integrations.
- `WOO_BASE_URL`, `WOO_AUTH_USER`, `WOO_AUTH_APP_PASSWORD`, `GEMINI_API_KEY` — `python-sync/` CLI configuration.

---

# ModuVan — Wersja polska

> **Sklep demonstracyjny (projekt pokazowy):** płatności testowe Stripe Sandbox, brak realnej wysyłki, nagłówek `X-Robots-Tag: noindex, nofollow`. Repozytorium nie zawiera haseł, kluczy API ani adresów IP serwera.

**ModuVan** to wdrożenie pokazowe polskiej pracowni modułowych zabudów kamperów/vanów zaprojektowane pod lekki hosting (**1 GB RAM**) — bez ciężkich kreatorów stron (zero Elementora, Divi, WPBakery, WPML), w oparciu o **Kadence Free + motyw potomny `moduvan-child` + własną wtyczkę `moduvan-core` + WooCommerce + ACF Free** oraz niezależny moduł **Python (`python-sync/`)**.

## 3 główne ścieżki prezentacyjne (wersja live)

- **Konfigurator 3D:** https://moduvan.kacperlamasz.pl/konfigurator/ — proceduralny Three.js (`L1`/`L2H2`, 3 moduły, 2 wykończenia, dodatki, plan 2D, mobile-first), serwerowa walidacja kolizji/cen, wycena PDF dla gościa.
- **Sklep, warsztaty, realizacje i B2B:** https://moduvan.kacperlamasz.pl/sklep/ · https://moduvan.kacperlamasz.pl/warsztaty/ · https://moduvan.kacperlamasz.pl/rezerwacja/ · https://moduvan.kacperlamasz.pl/realizacje/ · https://moduvan.kacperlamasz.pl/wycena-b2b/ — klasyczna kasa WooCommerce, Omnibus 30 dni, kalkulator `m²` → pełne paczki, koszyk mieszany (paleta/kurier), voucher wirtualny wydawany po płatności, **Stripe Sandbox (karta + BLIK)**, **Biała Lista VAT MF**, atomowe rezerwacje, CPT `realizacja` + ACF Free + galeria Gutenberga + mapa **Leaflet/OpenStreetMap**.
- **Moduł Python (`moduvan-catalog-sync`):** [`python-sync/README.md`](python-sync/README.md) — CLI (`openpyxl` + `pydantic` v2 + `google-genai` + `requests` → WooCommerce REST API v3) z trybami `--dry-run`, `--pilot` (`draft`) i idempotentnym `--sync` po `SKU`, raportem CSV odrzuconych wierszy i eksportem XML zwalidowanym strukturalnie pod specyfikację Google Merchant Center *(bez gotowych konektorów do Allegro/Base/Shopera)*.

## Bezpieczeństwo i decyzje techniczne

- **Serwerowe reguły konfiguratora 3D:** przeglądarka wysyła wyłącznie ID opcji (nigdy ceny); PHP weryfikuje układ i liczy cenę po swojej stronie.
- **Stripe Sandbox (Card + BLIK):** oficjalna wtyczka `WooCommerce Stripe Gateway` + bezpieczna rekonsyliacja `PaymentIntent` po stronie serwera (weryfikacja kwoty, waluty i `metadata.order_id`).
- **Lekki mailer SMTP bez dodatkowych wtyczek:** `ModuVanCore\Mailpit_Smtp` obsługuje lokalny **Mailpit** oraz produkcyjny **Brevo SMTP** (TLS, port `587`) przez zmienne środowiskowe lub stałe w `wp-config.php`.
- **Ochrona i izolacja cache na Nginx:** twarde `403` na `/wp-config.php`, `/wp-content/uploads/moduvan-private-b2b/`, `xmlrpc.php`, pliki ukryte (`.env`, `.git`) oraz PHP w `uploads/`. FastCGI Cache wyłącza `POST`, query stringi, dynamiczne ścieżki WooCommerce/formularzy i cookies sesji.
- **Granica AI w `python-sync/`:** LLM uzupełnia wyłącznie opisy i meta SEO — `SKU`, cena, stan magazynowy i parametry zawsze pochodzą z arkusza źródłowego.
- **Dev vs Produkcja (1 GB RAM):** lokalnie Docker Compose (`scripts/init.ps1`), na VPS natywny stack Ubuntu + Nginx + FastCGI Cache + PHP 8.3-FPM (`pm = ondemand`, `max_children = 3`) + MariaDB (`performance_schema = OFF`, `innodb_buffer_pool_size = 32M`) bez narzutu demona Dockera.

## Szybki start, testy i wdrożenie

```powershell
# Start lokalny (Docker Compose + idempotentny seed)
Copy-Item .env.example .env
powershell -ExecutionPolicy Bypass -File .\scripts\init.ps1

# Testy PHP (30 testów) i Python (11 testów pytest)
docker compose run --rm wpcli php /tests/php/run.php
python-sync\.venv\Scripts\pytest.exe -v python-sync\tests
```

Kompletny opis wdrożenia, skrypt testu odbioru (`verify-production.sh`, w tym izolacja 2 sesji koszyka) i procedura wycofania (`rollback.sh`) znajdują się w [`deploy/VPS-DEPLOY.md`](deploy/VPS-DEPLOY.md).
