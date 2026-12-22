# Wdrożenie ModuVan na lekki Linux VPS (1 GB RAM, bez Dockera)

Ten przewodnik opisuje powtarzalne wdrożenie projektu **ModuVan** na serwerze Ubuntu z **1 GB RAM** przy użyciu natywnego stacku:

`Nginx + FastCGI Cache + PHP 8.3-FPM + MariaDB + Let's Encrypt SSL`

> **Dlaczego bez Dockera na VPS?** Na maszynie 1 GB RAM działającej obok istniejącego bota daemon Dockera zajmuje ok. 100 MB RAM. Natywny stack utrzymuje stabilny zapas pamięci pod WooCommerce i konfigurator 3D.

> **Bezpieczeństwo:** W tym katalogu nie ma żadnych prawdziwych adresów IP, haseł ani kluczy API. Wszystkie dane dostępowe trzymaj wyłącznie poza repozytorium.

---

## 1. Snapshot przed zmianami

Zanim zainstalujesz nowe pakiety, zapisz stan bazowy serwera i istniejącego bota:

```bash
free -m
df -h
ss -tlnp
systemctl status <nazwa-uslugi-bota>
```

---

## 2. Instalacja natywnego stacku (Ubuntu)

```bash
sudo apt update
sudo apt install -y \
  nginx mariadb-server certbot python3-certbot-nginx curl unzip \
  php8.3-fpm php8.3-mysql php8.3-xml php8.3-mbstring php8.3-curl \
  php8.3-zip php8.3-gd php8.3-intl php8.3-opcache

# WP-CLI
curl -fsSL https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar -o /tmp/wp-cli.phar
chmod +x /tmp/wp-cli.phar
sudo mv /tmp/wp-cli.phar /usr/local/bin/wp
wp --info
```

---

## 3. Strojenie pod 1 GB RAM (wartości początkowe)

Parametry w plikach poniżej są **wartościami początkowymi** do weryfikacji pomiarem (`free -m`, logi) pod ruchem:

```bash
# MariaDB (performance_schema = OFF, innodb_buffer_pool_size = 32M)
sudo cp deploy/mariadb/99-moduvan-low-ram.cnf /etc/mysql/mariadb.conf.d/99-moduvan-low-ram.cnf
sudo systemctl restart mariadb

# PHP 8.3-FPM (pm = ondemand, max_children = 3, memory_limit = 128M, OPcache 64M)
sudo cp deploy/php-fpm/moduvan-pool.conf /etc/php/8.3/fpm/pool.d/moduvan.conf
sudo systemctl restart php8.3-fpm

# Nginx FastCGI Cache
sudo mkdir -p /var/cache/nginx/moduvan
sudo chown www-data:www-data /var/cache/nginx/moduvan
sudo cp deploy/nginx/moduvan-fastcgi-cache.conf /etc/nginx/conf.d/moduvan-fastcgi-cache.conf
```

Utwórz bazę i użytkownika MariaDB (podmień hasło na silne, wygenerowane lokalnie):

```bash
sudo mariadb -e "
CREATE DATABASE moduvan CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'moduvan'@'localhost' IDENTIFIED BY '<SILNE_HASLO>';
GRANT ALL PRIVILEGES ON moduvan.* TO 'moduvan'@'localhost';
FLUSH PRIVILEGES;
"
```

---

## 4. Struktura wydań i inicjalizacja WordPress

Układ katalogów pozwala na błyskawiczny rollback przez zmianę symlinku:

```text
/var/www/moduvan/
  releases/<TIMESTAMP>/   # WordPress + moduvan-child + moduvan-core
  shared/uploads/         # Współdzielone media + prywatny katalog B2B
  shared/wp-config.php    # Konfiguracja produkcyjna (poza repo!)
  current -> releases/<TIMESTAMP>
```

Kroki dla pierwszego wydania:

```bash
TS="$(date +%Y%m%d-%H%M%S)"
sudo mkdir -p "/var/www/moduvan/releases/${TS}" /var/www/moduvan/shared/uploads
sudo ln -sfn "/var/www/moduvan/releases/${TS}" /var/www/moduvan/current

# Pobierz WordPress core
sudo -u www-data wp core download --path=/var/www/moduvan/current --locale=pl_PL

# Zsynchronizuj własny motyw potomny i wtyczkę z repozytorium
sudo cp -r wp-content/themes/moduvan-child /var/www/moduvan/current/wp-content/themes/
sudo cp -r wp-content/plugins/moduvan-core /var/www/moduvan/current/wp-content/plugins/

# Podłącz współdzielone uploads
sudo rm -rf /var/www/moduvan/current/wp-content/uploads
sudo ln -s /var/www/moduvan/shared/uploads /var/www/moduvan/current/wp-content/uploads
sudo chown -R www-data:www-data /var/www/moduvan
```

Utwórz `/var/www/moduvan/shared/wp-config.php` (symlinkuj do `current/wp-config.php`) i ustaw w nim:

```php
define( 'WP_ENVIRONMENT_TYPE', 'production' );
define( 'MODUVAN_DEMO_MODE', true );
define( 'MODUVAN_ALLOW_PUBLIC_UPLOAD', false ); // na publicznym demo używamy przykładowego rzutu

define( 'WP_DEBUG', false );
define( 'WP_DEBUG_DISPLAY', false );
define( 'WP_DEBUG_LOG', true );

// Brevo SMTP (obsługiwane bezpośrednio przez ModuVan Core — bez ciężkich wtyczek SMTP!)
define( 'MODUVAN_SMTP_HOST', 'smtp-relay.brevo.com' );
define( 'MODUVAN_SMTP_PORT', '587' );
define( 'MODUVAN_SMTP_SECURE', 'tls' );
define( 'MODUVAN_SMTP_USER', '<LOGIN_SMTP_BREVO>' );
define( 'MODUVAN_SMTP_PASS', '<KLUCZ_SMTP_BREVO>' );
define( 'MODUVAN_SMTP_FROM', '<ZWERYFIKOWANY_NADAWCA>' );
define( 'MODUVAN_SMTP_FROM_NAME', 'ModuVan' );
```

Uruchom idempotentny skrypt inicjalizujący (`scripts/init.sh` lub zainstaluj wtyczki `woocommerce`, `advanced-custom-fields`, `woocommerce-gateway-stripe`, motyw `kadence`, a następnie `wp eval-file scripts/seed.php`).

> **Ważne:** Nie wgrywaj `wp-config.php`, `.env`, ani kopii bazy `*.sql` do repozytorium Git.

---

## 5. Vhost Nginx i certyfikat Let's Encrypt SSL

```bash
sed 's/MODUVAN_DOMAIN/twoja-domena.pl/g' deploy/nginx/moduvan.conf.template \
  | sudo tee /etc/nginx/sites-available/moduvan.conf > /dev/null

sudo ln -sf /etc/nginx/sites-available/moduvan.conf /etc/nginx/sites-enabled/moduvan.conf
sudo nginx -t
sudo systemctl reload nginx

# Certyfikat SSL + automatyczne przekierowanie HTTP -> HTTPS
sudo certbot --nginx -d twoja-domena.pl
```

Sprawdź, że:
- dynamiczne ścieżki (`/koszyk/`, `/zamowienie/`, `/moje-konto/`, `/wp-json/`, `/wycena-b2b/`, `/rezerwacja/`, `/warsztaty/`) oraz cookies WooCommerce/WP mają `set $skip_cache 1;`,
- katalog `/wp-content/uploads/moduvan-private-b2b/` zwraca `HTTP 403`.

---

## 6. Podpięcie webhooka Stripe Sandbox (Test Mode)

Na produkcji z publicznym HTTPS oficjalna bramka `WooCommerce Stripe Gateway` może odbierać prawdziwe webhooki z panelu Stripe (bez lokalnego mostka `Stripe_Sandbox_Bridge`, który aktywuje się wyłącznie gdy `WP_ENVIRONMENT_TYPE === 'local'`):

1. W panelu Stripe przejdź do **Developers → Webhooks** (upewnij się, że jesteś w trybie **Test mode**).
2. Kliknij **Add destination / Add endpoint** i podaj URL:
   `https://twoja-domena.pl/?wc-api=wc_stripe`
3. Zaznacz zdarzenia:
   - `payment_intent.succeeded`
   - `payment_intent.payment_failed`
   - `charge.refunded`
   - `charge.dispute.created`
4. Skopiuj **Signing secret (`whsec_...`)** i wklej go w panelu WordPress: **WooCommerce → Ustawienia → Płatności → Stripe → Webhook secret (Test)**.
5. Wykonaj testowe zamówienie kartą testową i testowym BLIK oraz sprawdź w panelu Stripe, że webhook zwraca `200 OK`.

---

## 7. Test odbioru na produkcji

Uruchom skrypt bezpośrednio na VPS (lub zdalnie bez `CHECK_LOCAL_SYSTEM=1`):

```bash
chmod +x deploy/scripts/verify-production.sh deploy/scripts/rollback.sh
CHECK_LOCAL_SYSTEM=1 EXISTING_BOT_SERVICE=<nazwa-uslugi-bota> \
  ./deploy/scripts/verify-production.sh https://twoja-domena.pl
```

Skrypt weryfikuje:
1. `HTTP 200`, `X-Robots-Tag: noindex`, pasek `moduvan-demo-banner`.
2. `X-FastCGI-Cache: HIT` na drugim anonimowym żądaniu `/`.
3. `HTTP 200` na wszystkich kluczowych podstronach i `/wp-json/moduvan/v1/health`.
4. `HTTP 403` na `/wp-content/uploads/moduvan-private-b2b/`.
5. **Dwie niezależne sesje koszyka** (sesja A dodaje zestaw L1 i widzi go z `BYPASS`; świeża sesja B ma pusty koszyk z `BYPASS`).
6. Zużycie RAM (`free -m`), RSS procesów, logi Nginx/PHP-FPM oraz stan istniejącego bota systemd.

Po zakończeniu testu usuń ewentualną testową sesję koszyka i upewnij się, że logi nie zawierają błędów krytycznych.

---

## 8. Procedura wycofania (Rollback)

Przed każdym kolejnym wdrożeniem wykonaj kopię bazy:

```bash
mkdir -p /var/backups/moduvan
mysqldump moduvan | gzip > /var/backups/moduvan/db-$(date +%Y%m%d-%H%M%S).sql.gz
```

Wycofanie do poprzedniego wydania (i opcjonalnie bazy):

```bash
EXISTING_BOT_SERVICE=<nazwa-uslugi-bota> \
  sudo -E ./deploy/scripts/rollback.sh --release <POPRZEDNI_TIMESTAMP>
```

Natychmiastowe odłączenie witryny (np. gdy VPS wymaga uwolnienia zasobów dla bota):

```bash
EXISTING_BOT_SERVICE=<nazwa-uslugi-bota> \
  sudo -E ./deploy/scripts/rollback.sh --disable-site
```
