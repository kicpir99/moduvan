#!/bin/sh
set -eu

echo "[moduvan-init] Waiting for WordPress files and MariaDB connection..."
retries=0
max_retries=30
until [ -f /var/www/html/wp-config.php ] && wp db check >/dev/null 2>&1; do
  retries=$((retries + 1))
  if [ "$retries" -ge "$max_retries" ]; then
    echo "[moduvan-init] ERROR: Database or wp-config.php not ready after ${max_retries} attempts." >&2
    exit 1
  fi
  sleep 2
done

if ! wp core is-installed >/dev/null 2>&1; then
  echo "[moduvan-init] Installing WordPress core..."
  wp core install \
    --url="${WP_SITE_URL:-http://localhost:8080}" \
    --title="${WP_SITE_TITLE:-ModuVan — Modułowe zabudowy kamperów}" \
    --admin_user="${WP_ADMIN_USER:-admin}" \
    --admin_password="${WP_ADMIN_PASSWORD:-moduvan_dev_admin_pass}" \
    --admin_email="${WP_ADMIN_EMAIL:-admin@moduvan.local}" \
    --skip-email
else
  echo "[moduvan-init] WordPress core already installed."
fi

echo "[moduvan-init] Ensuring Polish locale (pl_PL) and core options..."
if ! wp language core is-installed pl_PL >/dev/null 2>&1; then
  wp language core install pl_PL --activate
else
  wp site switch-language pl_PL >/dev/null 2>&1 || wp language core activate pl_PL >/dev/null 2>&1 || true
fi

wp option update timezone_string "Europe/Warsaw"
wp option update date_format "d.m.Y"
wp option update time_format "H:i"
wp option update blog_public 0
wp option update blogdescription "Polska pracownia modułowych zabudów kamperów i vanów"

for plugin_slug in hello akismet; do
  if wp plugin is-installed "$plugin_slug" >/dev/null 2>&1; then
    echo "[moduvan-init] Removing unused default plugin: $plugin_slug"
    wp plugin delete "$plugin_slug"
  fi
done

echo "[moduvan-init] Ensuring Kadence parent theme and ModuVan Child theme..."
if ! wp theme is-installed kadence >/dev/null 2>&1; then
  wp theme install kadence
fi
wp theme activate moduvan-child
wp language theme install kadence pl_PL >/dev/null 2>&1 || true

echo "[moduvan-init] Ensuring WooCommerce, Stripe Gateway, ACF Free and ModuVan Core plugins..."
if ! wp plugin is-installed woocommerce >/dev/null 2>&1; then
  wp plugin install woocommerce
fi
if ! wp plugin is-installed woocommerce-gateway-stripe >/dev/null 2>&1; then
  wp plugin install woocommerce-gateway-stripe
fi
if ! wp plugin is-installed advanced-custom-fields >/dev/null 2>&1; then
  wp plugin install advanced-custom-fields
fi
wp plugin activate woocommerce woocommerce-gateway-stripe advanced-custom-fields moduvan-core
wp language plugin install woocommerce pl_PL >/dev/null 2>&1 || true
wp language plugin install woocommerce-gateway-stripe pl_PL >/dev/null 2>&1 || true
wp language plugin install advanced-custom-fields pl_PL >/dev/null 2>&1 || true

echo "[moduvan-init] Running idempotent PHP seed script..."
wp eval-file /scripts/seed.php

echo "[moduvan-init] Configuring pretty permalinks..."
wp rewrite structure '/%postname%/' --hard
wp rewrite flush --hard

if [ ! -f /var/www/html/.htaccess ] || ! grep -q "RewriteRule" /var/www/html/.htaccess; then
  echo "[moduvan-init] ERROR: /var/www/html/.htaccess was not generated with RewriteRule." >&2
  exit 1
fi

echo "[moduvan-init] Initialization completed successfully."
