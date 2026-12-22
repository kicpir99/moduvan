#!/usr/bin/env bash
# ModuVan — bezpieczny skrypt wycofania (rollback) na Ubuntu VPS.
#
# Tryby użycia:
#   sudo ./deploy/scripts/rollback.sh --release 20261222-120000
#   sudo ./deploy/scripts/rollback.sh --disable-site
#   sudo ./deploy/scripts/rollback.sh --release 20261222-120000 --restore-db /var/backups/moduvan/db-prev.sql.gz
#
# Opcjonalna zmienna środowiskowa:
#   EXISTING_BOT_SERVICE=moj-bot  (weryfikuje stan istniejącego bota po rollbacku)

set -euo pipefail

APP_ROOT="${MODUVAN_APP_ROOT:-/var/www/moduvan}"
NGINX_ENABLED="/etc/nginx/sites-enabled/moduvan.conf"
CACHE_DIR="/var/cache/nginx/moduvan"

RELEASE=""
DISABLE_SITE=0
RESTORE_DB=""

while [[ $# -gt 0 ]]; do
  case "$1" in
    --release)
      RELEASE="${2:-}"
      shift 2
      ;;
    --disable-site)
      DISABLE_SITE=1
      shift
      ;;
    --restore-db)
      RESTORE_DB="${2:-}"
      shift 2
      ;;
    -h|--help)
      sed -n '2,11p' "$0"
      exit 0
      ;;
    *)
      echo "Nieznana opcja: $1" >&2
      exit 1
      ;;
  esac
done

if [[ "$DISABLE_SITE" -eq 0 && -z "$RELEASE" && -z "$RESTORE_DB" ]]; then
  echo "Podaj --release <id>, --disable-site lub --restore-db <plik.sql.gz>." >&2
  exit 1
fi

if [[ -n "$RELEASE" ]]; then
  TARGET="${APP_ROOT}/releases/${RELEASE}"
  if [[ ! -d "$TARGET" ]]; then
    echo "Błąd: katalog wydania nie istnieje: ${TARGET}" >&2
    exit 1
  fi
  echo "Przełączanie symlinku ${APP_ROOT}/current -> ${TARGET}"
  ln -sfn "$TARGET" "${APP_ROOT}/current"
fi

if [[ -n "$RESTORE_DB" ]]; then
  if [[ ! -f "$RESTORE_DB" ]]; then
    echo "Błąd: plik kopii bazy nie istnieje: ${RESTORE_DB}" >&2
    exit 1
  fi
  DB_NAME="${MODUVAN_DB_NAME:-moduvan}"
  echo "Przywracanie bazy '${DB_NAME}' z ${RESTORE_DB}..."
  gunzip -c "$RESTORE_DB" | mysql "$DB_NAME"
fi

if [[ "$DISABLE_SITE" -eq 1 && -L "$NGINX_ENABLED" ]]; then
  echo "Wyłączanie vhosta Nginx: ${NGINX_ENABLED}"
  rm -f "$NGINX_ENABLED"
fi

if [[ -d "$CACHE_DIR" ]]; then
  echo "Czyszczenie FastCGI Cache: ${CACHE_DIR}"
  find "$CACHE_DIR" -mindepth 1 -delete || true
fi

echo "Test konfiguracji Nginx i przeładowanie usług..."
nginx -t
systemctl reload nginx
systemctl reload php8.3-fpm || true

echo "--- Pamięć RAM po wycofaniu ---"
free -m || true

if [[ -n "${EXISTING_BOT_SERVICE:-}" ]]; then
  if systemctl is-active --quiet "$EXISTING_BOT_SERVICE"; then
    echo "[PASS] Istniejący bot '${EXISTING_BOT_SERVICE}' działa poprawnie."
  else
    echo "[FAIL] UWAGA: bot '${EXISTING_BOT_SERVICE}' nie jest aktywny!" >&2
    exit 1
  fi
fi

echo "Rollback zakończony."
