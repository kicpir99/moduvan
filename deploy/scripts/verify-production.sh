#!/usr/bin/env bash
# ModuVan — automatyczny test odbioru środowiska produkcyjnego (bez Chrome).
# Sprawdza: HTTP 200, X-Robots-Tag noindex, pasek demo, FastCGI Cache HIT/BYPASS,
# izolację dwóch niezależnych sesji koszyka, blokadę 403 dla prywatnych plików B2B,
# a lokalnie na VPS (CHECK_LOCAL_SYSTEM=1) także RAM, logi i status istniejącego bota.
#
# Użycie:
#   ./deploy/scripts/verify-production.sh https://MODUVAN_DOMAIN
#   CHECK_LOCAL_SYSTEM=1 EXISTING_BOT_SERVICE=moj-bot ./deploy/scripts/verify-production.sh https://MODUVAN_DOMAIN
#   ./deploy/scripts/verify-production.sh http://localhost:8080 --skip-cache-check

set -euo pipefail

SITE_URL="${1:-}"
SKIP_CACHE_CHECK=0
for arg in "$@"; do
  if [[ "$arg" == "--skip-cache-check" ]]; then
    SKIP_CACHE_CHECK=1
  fi
done

if [[ -z "$SITE_URL" ]]; then
  echo "Użycie: $0 <SITE_URL> [--skip-cache-check]" >&2
  exit 1
fi

SITE_URL="${SITE_URL%/}"
FAILURES=0

COOKIE_A="$(mktemp)"
COOKIE_B="$(mktemp)"
HDR_FILE="$(mktemp)"
BODY_FILE="$(mktemp)"

cleanup() {
  rm -f "$COOKIE_A" "$COOKIE_B" "$HDR_FILE" "$BODY_FILE"
}
trap cleanup EXIT

pass() { printf '[PASS] %s\n' "$1"; }
fail() { printf '[FAIL] %s\n' "$1" >&2; FAILURES=$((FAILURES + 1)); }
info() { printf '[INFO] %s\n' "$1"; }

http_code() {
  local url="$1"
  local cookie_jar="${2:-}"
  if [[ -n "$cookie_jar" ]]; then
    curl -sS -o "$BODY_FILE" -D "$HDR_FILE" -b "$cookie_jar" -c "$cookie_jar" -w '%{http_code}' "$url"
  else
    curl -sS -o "$BODY_FILE" -D "$HDR_FILE" -w '%{http_code}' "$url"
  fi
}

echo "=== ModuVan verify-production: ${SITE_URL} ==="

# 1. Strona główna: HTTP 200, noindex, pasek demo
CODE="$(http_code "${SITE_URL}/")"
if [[ "$CODE" == "200" ]]; then
  pass "GET / -> HTTP 200"
else
  fail "GET / -> oczekiwano HTTP 200, otrzymano ${CODE}"
fi

if grep -qi '^x-robots-tag:.*noindex' "$HDR_FILE"; then
  pass "Nagłówek X-Robots-Tag zawiera noindex"
else
  fail "Brak nagłówka X-Robots-Tag: noindex na /"
fi

if grep -q 'moduvan-demo-banner' "$BODY_FILE"; then
  pass "Strona główna zawiera pasek demo (moduvan-demo-banner)"
else
  fail "Brak elementu moduvan-demo-banner na stronie głównej"
fi

# 2. FastCGI Cache HIT na drugim anonimowym żądaniu GET /
CACHE_1="$(awk -F': *' 'tolower($1)=="x-fastcgi-cache"{gsub("\r",""); print toupper($2)}' "$HDR_FILE" | tail -n1 || true)"
CODE="$(http_code "${SITE_URL}/")"
CACHE_2="$(awk -F': *' 'tolower($1)=="x-fastcgi-cache"{gsub("\r",""); print toupper($2)}' "$HDR_FILE" | tail -n1 || true)"

if [[ "$SKIP_CACHE_CHECK" -eq 1 ]]; then
  info "FastCGI Cache check pominięty (--skip-cache-check). Nagłówki: '${CACHE_1:-N/A}' -> '${CACHE_2:-N/A}'"
elif [[ "$CACHE_2" == "HIT" ]]; then
  pass "FastCGI Cache GET / -> ${CACHE_1:-N/A} -> ${CACHE_2}"
else
  fail "FastCGI Cache GET / nie zwrócił HIT na drugim żądaniu (otrzymano: '${CACHE_1:-N/A}' -> '${CACHE_2:-N/A}')"
fi

# 3. Kluczowe podstrony i REST health
for path in "/wp-json/moduvan/v1/health" "/konfigurator/" "/sklep/" "/warsztaty/" "/rezerwacja/" "/realizacje/" "/wycena-b2b/" "/kontakt/"; do
  CODE="$(http_code "${SITE_URL}${path}")"
  if [[ "$CODE" == "200" ]]; then
    pass "GET ${path} -> HTTP 200"
  else
    fail "GET ${path} -> oczekiwano HTTP 200, otrzymano ${CODE}"
  fi
done

# 4. Blokada dostępu do prywatnych plików B2B
for priv in "/wp-content/uploads/moduvan-private-b2b/" "/wp-content/uploads/moduvan-private-b2b/test.txt"; do
  CODE="$(http_code "${SITE_URL}${priv}")"
  if [[ "$CODE" == "403" ]]; then
    pass "GET ${priv} -> HTTP 403 (zablokowane)"
  elif [[ "$CODE" == "404" && "$priv" == *test.txt ]]; then
    pass "GET ${priv} -> HTTP 404 (plik nie istnieje, brak dostępu)"
  else
    fail "GET ${priv} -> oczekiwano HTTP 403, otrzymano ${CODE}"
  fi
done

# 5. Izolacja dwóch niezależnych sesji koszyka (krytyczne przy FastCGI Cache)
ADD_PAYLOAD='{"van_size":"L1","modules":["bed_longitudinal","kitchen_compact"],"finish":"birch_plywood","addons":[]}'
ADD_CODE="$(curl -sS -o "$BODY_FILE" -D "$HDR_FILE" -b "$COOKIE_A" -c "$COOKIE_A" \
  -H 'Content-Type: application/json' \
  -d "$ADD_PAYLOAD" \
  -w '%{http_code}' \
  "${SITE_URL}/wp-json/moduvan/v1/configurator/add-to-cart")"

if [[ "$ADD_CODE" == "200" ]]; then
  pass "Sesja A dodała zestaw L1 przez REST API (HTTP 200)"
else
  fail "Sesja A nie mogła dodać zestawu L1 (HTTP ${ADD_CODE})"
fi

CART_A_CODE="$(http_code "${SITE_URL}/koszyk/" "$COOKIE_A")"
CART_A_CACHE="$(awk -F': *' 'tolower($1)=="x-fastcgi-cache"{gsub("\r",""); print toupper($2)}' "$HDR_FILE" | tail -n1 || true)"
if [[ "$CART_A_CODE" == "200" ]] && grep -q 'Zestaw zabudowy ModuVan' "$BODY_FILE"; then
  pass "Sesja A widzi swój zestaw w /koszyk/ (cache: ${CART_A_CACHE:-N/A})"
else
  fail "Sesja A nie widzi dodanego zestawu w /koszyk/ (HTTP ${CART_A_CODE})"
fi

if [[ "$SKIP_CACHE_CHECK" -eq 0 && -n "$CART_A_CACHE" && "$CART_A_CACHE" != "BYPASS" ]]; then
  fail "Oczekiwano X-FastCGI-Cache: BYPASS dla /koszyk/ sesji A, otrzymano ${CART_A_CACHE}"
fi

CART_B_CODE="$(http_code "${SITE_URL}/koszyk/" "$COOKIE_B")"
CART_B_CACHE="$(awk -F': *' 'tolower($1)=="x-fastcgi-cache"{gsub("\r",""); print toupper($2)}' "$HDR_FILE" | tail -n1 || true)"
if [[ "$CART_B_CODE" == "200" ]] && ! grep -q 'Zestaw zabudowy ModuVan' "$BODY_FILE"; then
  pass "Sesja B ma niezależny, pusty /koszyk/ (cache: ${CART_B_CACHE:-N/A})"
else
  fail "WYCIEK KOSZYKA! Sesja B otrzymała pozycję z sesji A lub błąd /koszyk/ (HTTP ${CART_B_CODE})"
fi

if [[ "$SKIP_CACHE_CHECK" -eq 0 && -n "$CART_B_CACHE" && "$CART_B_CACHE" != "BYPASS" ]]; then
  fail "Oczekiwano X-FastCGI-Cache: BYPASS dla /koszyk/ sesji B, otrzymano ${CART_B_CACHE}"
fi

# 6. Opcjonalna diagnostyka lokalna na VPS (RAM, logi, istniejący bot)
if [[ "${CHECK_LOCAL_SYSTEM:-0}" == "1" ]]; then
  echo "--- Pamięć RAM (free -m) ---"
  free -m || true

  echo "--- Zużycie RSS (nginx / php-fpm / mariadbd) ---"
  ps -eo pid,comm,rss,pmem --sort=-rss | grep -E 'PID|nginx|php-fpm|mariadb|mysqld' | head -n 15 || true

  for log_file in "/var/log/php8.3-fpm-moduvan.log" "/var/log/nginx/moduvan-error.log"; do
    if [[ -f "$log_file" ]]; then
      echo "--- Ostatnie 20 linii: ${log_file} ---"
      tail -n 20 "$log_file" || true
    fi
  done

  if [[ -n "${EXISTING_BOT_SERVICE:-}" ]]; then
    if systemctl is-active --quiet "$EXISTING_BOT_SERVICE"; then
      pass "Istniejący bot systemd '${EXISTING_BOT_SERVICE}' działa (active)"
    else
      fail "Istniejący bot systemd '${EXISTING_BOT_SERVICE}' NIE jest aktywny!"
    fi
  fi
fi

echo "=== Wynik: ${FAILURES} błędów ==="
exit $((FAILURES > 0 ? 1 : 0))
