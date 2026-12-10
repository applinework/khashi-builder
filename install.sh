#!/usr/bin/env bash
# ==============================================================================
# KhashiBuilder — Subdomain Installer (Safe Co-existence with Existing KhashiBot)
# Installs KhashiBuilder on a dedicated subdomain on the SAME Ubuntu/Debian
# Apache + PHP 8.4 + MySQL server without modifying your main Khashi Net bot.
# ==============================================================================

set -euo pipefail

if [[ $EUID -ne 0 ]]; then
    echo -e "\033[31m[ERROR]\033[0m Lotfan in script ro ba dastresi root ejra konid (sudo bash install.sh)."
    exit 1
fi

INSTALL_DIR="/var/www/khashi-builder"
TEMPLATE_REPO="https://github.com/applinework/khashi-bot.git"
PHP_BIN="$(command -v php || echo /usr/bin/php)"
MYSQLDUMP_BIN="$(command -v mysqldump || echo /usr/bin/mysqldump)"

echo "============================================================"
echo "  KhashiBuilder — Nasb Robot-Saz rooye Subdomain Ekhtesasi"
echo "  (Bedoone tadakhol ba robot asli Khashi Net)"
echo "============================================================"
echo ""

read -rp "Subdomain ekhtesasi robot-saz (mesal: builder.yourdomain.com): " BUILDER_DOMAIN
BUILDER_DOMAIN="${BUILDER_DOMAIN#https://}"
BUILDER_DOMAIN="${BUILDER_DOMAIN#http://}"
BUILDER_DOMAIN="${BUILDER_DOMAIN%/}"

read -rp "Token robot madar (az @BotFather): " BOT_TOKEN
read -rp "ID adadi Admin Kol (Telegram User ID shoma): " SUPER_ADMIN_ID
read -rp "Hazine mahane har robot be Toman [Default: 550000]: " MONTHLY_PRICE
MONTHLY_PRICE="${MONTHLY_PRICE:-550000}"

if [[ -z "$BUILDER_DOMAIN" || -z "$BOT_TOKEN" || -z "$SUPER_ADMIN_ID" ]]; then
    echo -e "\033[31m[ERROR]\033[0m Subdomain, Bot Token va Admin ID elzami hastand."
    exit 1
fi

# Validate token via Telegram getMe
echo "[1/7] Dar hal barresi token robot madar..."
ME_JSON="$(curl -fsSL "https://api.telegram.org/bot${BOT_TOKEN}/getMe" || true)"
BOT_USERNAME="$(echo "$ME_JSON" | "$PHP_BIN" -r '$d=json_decode(stream_get_contents(STDIN),true); echo $d["result"]["username"] ?? "";')"
if [[ -z "$BOT_USERNAME" ]]; then
    echo -e "\033[31m[ERROR]\033[0m Token robot madar namotabar ast ya ertebat ba Telegram API bargharar nashod."
    exit 1
fi
echo -e "\033[32m[OK]\033[0m Robot madar shenasaei shod: @${BOT_USERNAME}"

# Ensure required tools (only call apt-get if something is missing, and wait for dpkg lock)
echo "[2/7] Barresi pish-niazha (git, curl, unzip, certbot)..."
MISSING_PKGS=()
command -v git >/dev/null 2>&1     || MISSING_PKGS+=(git)
command -v curl >/dev/null 2>&1    || MISSING_PKGS+=(curl)
command -v unzip >/dev/null 2>&1   || MISSING_PKGS+=(unzip)
command -v certbot >/dev/null 2>&1 || MISSING_PKGS+=(certbot python3-certbot-apache)

if [[ ${#MISSING_PKGS[@]} -gt 0 ]]; then
    echo "      Nasb pish-niazhaye kam: ${MISSING_PKGS[*]}..."
    apt-get -o DPkg::Lock::Timeout=180 update -qq
    DEBIAN_FRONTEND=noninteractive apt-get -o DPkg::Lock::Timeout=180 install -y -qq "${MISSING_PKGS[@]}" >/dev/null
else
    echo -e "\033[32m[OK]\033[0m Hame pish-niazha az ghabl nasb hastand."
fi

# Prepare directory
mkdir -p "$INSTALL_DIR"/{bots,backups,storage,template}
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

if [[ "$SCRIPT_DIR" != "$INSTALL_DIR" ]]; then
    cp -a "$SCRIPT_DIR"/. "$INSTALL_DIR"/
fi

# Clone or update KashiBot template
echo "[3/7] Daryaft / Update ghaleb khashi-bot..."
if [[ -d "$INSTALL_DIR/template/khashi-bot/.git" ]]; then
    git -C "$INSTALL_DIR/template/khashi-bot" pull --ff-only
else
    rm -rf "$INSTALL_DIR/template/khashi-bot"
    git clone --depth 1 "$TEMPLATE_REPO" "$INSTALL_DIR/template/khashi-bot"
fi

# Install composer vendor inside template if missing
if [[ ! -d "$INSTALL_DIR/template/khashi-bot/vendor" ]] && command -v composer >/dev/null 2>&1; then
    echo "      Nasb package haye Composer baraye ghaleb..."
    (cd "$INSTALL_DIR/template/khashi-bot" && COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --optimize-autoloader --quiet)
fi

# Generate secrets & passwords
DB_NAME="khashi_builder"
DB_USER="kb_master"
DB_PASS="$(openssl rand -hex 16)"
PROV_USER="kb_provisioner"
PROV_PASS="$(openssl rand -hex 16)"
WEBHOOK_SECRET="$(openssl rand -hex 20)"
SMS_SECRET="$(openssl rand -hex 16)"

echo "[4/7] Sakht database madar (${DB_NAME}) va user Provisioner..."
MYSQL_CMD=()
if mysql -u root -e "SELECT 1" >/dev/null 2>&1; then
    MYSQL_CMD=(mysql -u root)
elif [[ -f /etc/mysql/debian.cnf ]] && mysql --defaults-file=/etc/mysql/debian.cnf -e "SELECT 1" >/dev/null 2>&1; then
    MYSQL_CMD=(mysql --defaults-file=/etc/mysql/debian.cnf)
else
    read -rsp "Password MySQL root ra vared konid: " MYSQL_ROOT_PASS
    echo ""
    export MYSQL_PWD="$MYSQL_ROOT_PASS"
    if ! mysql -u root -e "SELECT 1" >/dev/null 2>&1; then
        echo -e "\033[31m[ERROR]\033[0m Password MySQL root eshtebah ast."
        exit 1
    fi
    MYSQL_CMD=(mysql -u root)
fi

"${MYSQL_CMD[@]}" <<SQL
CREATE DATABASE IF NOT EXISTS \`${DB_NAME}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '${DB_USER}'@'localhost' IDENTIFIED BY '${DB_PASS}';
ALTER USER '${DB_USER}'@'localhost' IDENTIFIED BY '${DB_PASS}';
GRANT ALL PRIVILEGES ON \`${DB_NAME}\`.* TO '${DB_USER}'@'localhost';

CREATE USER IF NOT EXISTS '${PROV_USER}'@'localhost' IDENTIFIED BY '${PROV_PASS}';
ALTER USER '${PROV_USER}'@'localhost' IDENTIFIED BY '${PROV_PASS}';
GRANT ALL PRIVILEGES ON \`kb\_%\`.* TO '${PROV_USER}'@'localhost' WITH GRANT OPTION;
GRANT CREATE USER ON *.* TO '${PROV_USER}'@'localhost';
FLUSH PRIVILEGES;
SQL

"${MYSQL_CMD[@]}" "$DB_NAME" < "$INSTALL_DIR/schema.sql"
"${MYSQL_CMD[@]}" "$DB_NAME" -e "
    UPDATE settings SET v = '${MONTHLY_PRICE}' WHERE k = 'monthly_price_toman';
    UPDATE settings SET v = '${SMS_SECRET}' WHERE k = 'sms_webhook_secret';
"
unset MYSQL_PWD || true

# Write config.php
cat > "$INSTALL_DIR/config.php" <<PHP
<?php
declare(strict_types=1);

date_default_timezone_set('Asia/Tehran');

define('DB_HOST', 'localhost');
define('DB_NAME', '${DB_NAME}');
define('DB_USER', '${DB_USER}');
define('DB_PASS', '${DB_PASS}');

define('MYSQL_ADMIN_HOST', 'localhost');
define('MYSQL_ADMIN_USER', '${PROV_USER}');
define('MYSQL_ADMIN_PASS', '${PROV_PASS}');

define('BOT_TOKEN', '${BOT_TOKEN}');
define('BOT_USERNAME', '${BOT_USERNAME}');
define('WEBHOOK_SECRET', '${WEBHOOK_SECRET}');
define('SUPER_ADMIN_ID', (int) '${SUPER_ADMIN_ID}');

define('BUILDER_DOMAIN', '${BUILDER_DOMAIN}');

define('BUILDER_ROOT', __DIR__);
define('TEMPLATE_DIR', __DIR__ . '/template/khashi-bot');
define('BOTS_DIR', __DIR__ . '/bots');
define('BACKUPS_DIR', __DIR__ . '/backups');
define('STORAGE_DIR', __DIR__ . '/storage');
define('PHP_CLI_BIN', '${PHP_BIN}');
define('MYSQLDUMP_BIN', '${MYSQLDUMP_BIN}');
PHP

# Permissions
chown -R www-data:www-data "$INSTALL_DIR"
chmod 640 "$INSTALL_DIR/config.php"
chmod 755 "$INSTALL_DIR/bots" "$INSTALL_DIR/storage" "$INSTALL_DIR/backups"

# Configure dedicated Apache VirtualHost (does NOT touch existing Khashi Net vhost)
echo "[5/7] Tanzim Apache VirtualHost ekhtesasi baraye ${BUILDER_DOMAIN}..."
VHOST_FILE="/etc/apache2/sites-available/khashi-builder.conf"
cat > "$VHOST_FILE" <<APACHE
<VirtualHost *:80>
    ServerName ${BUILDER_DOMAIN}
    DocumentRoot ${INSTALL_DIR}

    <Directory ${INSTALL_DIR}>
        Options -Indexes +FollowSymLinks
        AllowOverride All
        Require all granted
    </Directory>

    ErrorLog \${APACHE_LOG_DIR}/khashi-builder-error.log
    CustomLog \${APACHE_LOG_DIR}/khashi-builder-access.log combined
</VirtualHost>
APACHE

a2enmod rewrite ssl >/dev/null 2>&1 || true
a2ensite khashi-builder.conf >/dev/null
apache2ctl configtest
systemctl reload apache2

# Obtain SSL certificate for the subdomain
echo "[6/7] Daryaft SSL (Let's Encrypt) baraye ${BUILDER_DOMAIN}..."
certbot --apache -d "$BUILDER_DOMAIN" --non-interactive --agree-tos --register-unsafely-without-email --redirect || {
    echo -e "\033[33m[WARNING]\033[0m Daryaft khodkar SSL namovafagh bood."
    echo "Motmaen shavid DNS A Record baraye ${BUILDER_DOMAIN} be IP in server eshare darad, sepas ejra konid:"
    echo "  certbot --apache -d ${BUILDER_DOMAIN} --redirect"
}

# Set Master Bot Webhook & Cron
echo "[7/7] Tanzim Telegram Webhook va Cron Job..."
curl -fsSL -X POST "https://api.telegram.org/bot${BOT_TOKEN}/setWebhook" \
    -d "url=https://${BUILDER_DOMAIN}/index.php?secret=${WEBHOOK_SECRET}" \
    -d "secret_token=${WEBHOOK_SECRET}" >/dev/null

cat > /etc/cron.d/khashi-builder <<CRON
* * * * * www-data ${PHP_BIN} ${INSTALL_DIR}/cron/master_cron.php >/dev/null 2>&1
CRON
chmod 644 /etc/cron.d/khashi-builder

echo ""
echo "============================================================"
echo "  [OK] Nasb KhashiBuilder ba movafaghiat anjam shod!"
echo "============================================================"
echo "Robot Madar:      @${BOT_USERNAME}"
echo "Subdomain:        https://${BUILDER_DOMAIN}"
echo "SMS Webhook URL:  https://${BUILDER_DOMAIN}/api/sms_webhook.php?secret=${SMS_SECRET}"
echo ""
echo "Marhale badi:"
echo "1. Vared robot @${BOT_USERNAME} shavid va /start bezanid."
echo "2. Az Panel Modiriat Kol -> Tanzim Shomare Kart, kart khodetan ra sabt konid."
echo "3. Link SMS Webhook bala ra dar MacroDroid ezafe konid."
echo "============================================================"
