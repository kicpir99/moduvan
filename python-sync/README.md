# `moduvan-catalog-sync` — Synchronizacja Excel → WooCommerce REST API + eksport XML

Narzędzie CLI w Pythonie do idempotentnej synchronizacji katalogu produktów z arkusza `.xlsx` do WooCommerce REST API v3 oraz eksportu feedu XML.

> **Zakres integracji:** moduł realizuje wyłącznie ścieżkę **Excel (`.xlsx`) → WooCommerce REST API v3 + eksport XML**. Feed XML jest **zwalidowany strukturalnie pod specyfikację Google Merchant Center**. Moduł nie zawiera konektorów do Allegro, BaseLinkera ani Shopera.

## Granica AI (`google-genai`)

Gdy przekażesz `--enrich-ai` oraz klucz `GEMINI_API_KEY`, SDK `google-genai` (Interactions API, model `gemini-3.5-flash-lite`) generuje wyłącznie opisy produktowe (`short_description`, `description`) oraz pola SEO (`meta_title`, `meta_description`).

**SKU, cena (`price_pln`), stan magazynowy (`stock_qty`), masa, wymiary oraz materiał zawsze pochodzą bezpośrednio z arkusza źródłowego i nigdy nie mogą zostać nadpisane przez model.**

## Instalacja lokalna

```powershell
python -m venv python-sync\.venv
python-sync\.venv\Scripts\python.exe -m pip install -e "python-sync[dev]"
```

## Tryby działania CLI

- `--dry-run` (domyślny): waliduje arkusz Pydantic v2, zapisuje raport odrzuconych wierszy CSV i raportuje plan zmian bez zapisu do WooCommerce. Z flagą `--check-remote` odczytuje dodatkowo istniejące SKU z WooCommerce REST API v3 (tryb read-only) i używa rzeczywistych linków oraz obrazów produktów w feedzie XML.
- `--pilot` tworzy szkice i aktualizuje istniejące szkice. Produkty o pozostałych statusach raportuje jako `skipped`.
- `--sync`: pełna, idempotentna synchronizacja po `SKU` (`status="publish"`) bez duplikatów.

### Uwierzytelnianie WooCommerce REST API v3

Dla `--check-remote`, `--pilot` oraz `--sync` ustaw w środowisku jedną z par zmiennych (nigdy nie commituj ich do repozytorium):
- `WOO_AUTH_USER` + `WOO_AUTH_APP_PASSWORD` (hasło aplikacji WordPress), albo
- `WOO_CONSUMER_KEY` + `WOO_CONSUMER_SECRET` (klucz REST API WooCommerce).

Przykłady uruchomienia:

```powershell
# 1. Podgląd + sprawdzenie istniejących SKU + raport odrzuconych wierszy + feed XML
python-sync\.venv\Scripts\moduvan-sync.exe `
  --input python-sync\data\sample_catalog.xlsx `
  --dry-run --check-remote `
  --rejected-csv python-sync\output\rejected_rows.csv `
  --export-xml python-sync\output\google_merchant_feed.xml

# 2. Pilotaż (szkice w WooCommerce)
python-sync\.venv\Scripts\moduvan-sync.exe --input python-sync\data\sample_catalog.xlsx --pilot

# 3. Pełna synchronizacja po SKU
python-sync\.venv\Scripts\moduvan-sync.exe --input python-sync\data\sample_catalog.xlsx --sync
```

Zapisany w repozytorium [przykładowy feed XML](output/google_merchant_feed.xml) ma adresy `localhost` i służy do sprawdzania struktury. Feed do publikacji wygeneruj z `--check-remote` i publicznym adresem sklepu w `--base-url`.

## Testy jednostkowe

```powershell
python-sync\.venv\Scripts\pytest.exe -v python-sync\tests
```
