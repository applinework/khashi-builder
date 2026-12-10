#!/usr/bin/env bash
# ==============================================================================
# KhashiBuilder — Subdomain Installer (Safe Co-existence with Existing KhashiBot)
# Installs KhashiBuilder on a dedicated subdomain on the SAME Ubuntu/Debian
# Apache + PHP 8.4 + MySQL server without modifying your main Khashi Net bot.
# ==============================================================================

set -euo pipefail

if [[ $EUID -ne 0 ]]; then
    echo -e "\033[31m[ERROR]\033[0m لطفاً این اسکریپت را با دسترسی root اجرا کنید."
    exit 1
fi

INSTALL_DIR="/var/www/khashi-builder"
TEMPLATE_REPO="https://github.com/applinework/khashi-bot.git"
PHP_BIN="$(command -v php || echo /usr/bin/php)"
MYSQLDUMP_BIN="$(command -v mysqldump || echo /usr/bin/mysqldump)"

echo "============================================================"
echo "  ⚡ KhashiBuilder — نصب ربات‌ساز روی ساب‌دامین اختصاصی"
echo "  (بدون تداخل با ربات اصلی خشی نت)"
echo "============================================================"
echo ""

read -rp "🌐 ساب‌دامین اختصاصی ربات‌ساز (مثال: builder.yourdomain.com): " BUILDER_DOMAIN
BUILDER_DOMAIN="${BUILDER_DOMAIN#https://}"
BUILDER_DOMAIN="${BUILDER_DOMAIN#http://}"
BUILDER_DOMAIN="${BUILDER_DOMAIN%/}"

read -rp "🤖 توکن ربات مادر (از @BotFather): " BOT_TOKEN
read -rp "👑 آیدی عددی ادمین کل (تلگرام شما): " SUPER_ADMIN_ID
read -rp "💰 هزینه ماهانه هر ربات به تومان [پیش‌فرض: 550000]: " MONTHLY_PRICE
MONTHLY_PRICE="${MONTHLY_PRICE:-550000}"

if [[ -z "$BUILDER_DOMAIN" || -z "$BOT_TOKEN" || -z "$SUPER_ADMIN_ID" ]]; then
    echo -e "\033[31m[ERROR]\033[0m دامنه، توکن و آیدی ادمین کل الزامی هستند."
    exit 1
fi

# Validate token via Telegram getMe
echo "🔎 در حال بررسی توکن ربات مادر..."
ME_JSON="$(curl -fsSL "https://api.telegram.org/bot${BOT_TOKEN}/getMe" || true)"
BOT_USERNAME="$(echo "$ME_JSON" | "$PHP_BIN" -r '$d=json_decode(stream_get_contents(STDIN),true); echo $d["result"]["username"] ?? "";')"
if [[ -z "$BOT_USERNAME" ]]; then
    echo -e "\033[31m[ERROR]\033[0m توکن ربات مادر معتبر نیست یا دسترسی به API تلگرام برقرار نشد."
    exit 1
fi
echo "✅ ربات مادر شناسایی شد: @${BOT_USERNAME}"

# Ensure required tools
apt-get update -qq
apt-get install -y -qq git curl unzip certbot python3-certbot-apache >/dev/null

# Prepare directory
mkdir -p "$INSTALL_DIR"/{bots,backups,storage,template}
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

if [[ "$SCRIPT_DIR" != "$INSTALL_DIR" ]]; then
    cp -a "$SCRIPT_DIR"/. "$INSTALL_DIR"/
fi

# Clone or update KashiBot template
if [[ -d "$INSTALL_DIR/template/khashi-bot/.git" ]]; then
    echo "🔄 در حال آپدیت قالب khashi-bot..."
    git -C "$INSTALL_DIR/template/khashi-bot" pull --ff-only
else
    echo "📥 در حال کلون قالب khashi-bot..."
    rm -rf "$INSTALL_DIR/template/khashi-bot"
    git clone --depth 1 "$TEMPLATE_REPO" "$INSTALL_DIR/template/khashi-bot"
fi

# Install composer vendor inside template if missing
if [[ ! -d "$INSTALL_DIR/template/khashi-bot/vendor" ]] && command -v composer >/dev/null 2>&1; then
    echo "📦 در حال نصب وابستگی‌های Composer برای قالب..."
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

echo "🗄 در حال ساخت دیتابیس مادر (${DB_NAME}) و کاربر Provisioner..."
mysql -u root <<SQL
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

mysql -u root "$DB_NAME" < "$INSTALL_DIR/schema.sql"
mysql -u root "$DB_NAME" -e "
    UPDATE settings SET v = '${MONTHLY_PRICE}' WHERE k = 'monthly_price_toman';
    UPDATE settings SET v = '${SMS_SECRET}' WHERE k = 'sms_webhook_secret';
"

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
echo "🔐 در حال دریافت گواهی SSL (Let's Encrypt) برای ${BUILDER_DOMAIN}..."
certbot --apache -d "$BUILDER_DOMAIN" --non-interactive --agree-tos --register-unsafely-without-email --redirect || {
    echo -e "\033[33m[WARNING]\033[0m دریافت خودکار SSL ناموفق بود. مطمئن شوید رکورد DNS A برای ${BUILDER_DOMAIN} به IP این سرور اشاره دارد، سپس دستور زیر را اجرا کنید:"
    echo "certbot --apache -d ${BUILDER_DOMAIN} --redirect"
}

# Set Master Bot Webhook
echo "🔗 در حال تنظیم وب‌هوک تلگرام ربات مادر..."
curl -fsSL -X POST "https://api.telegram.org/bot${BOT_TOKEN}/setWebhook" \
    -d "url=https://${BUILDER_DOMAIN}/index.php?secret=${WEBHOOK_SECRET}" \
    -d "secret_token=${WEBHOOK_SECRET}" >/dev/null

# Install unified cron job
cat > /etc/cron.d/khashi-builder <<CRON
* * * * * www-data ${PHP_BIN} ${INSTALL_DIR}/cron/master_cron.php >/dev/null 2>&1
CRON
chmod 644 /etc/cron.d/khashi-builder

echo ""
echo "============================================================"
echo "  ✅ نصب KhashiBuilder با موفقیت کامل شد!"
echo "============================================================"
echo "🤖 ربات مادر:        @${BOT_USERNAME}"
echo "🌐 ساب‌دامین:        https://${BUILDER_DOMAIN}"
echo "📲 وب‌هوک SMS شما:   https://${BUILDER_DOMAIN}/api/sms_webhook.php?secret=${SMS_SECRET}"
echo ""
echo "📌 قدم بعدی:"
echo "1. وارد ربات @${BOT_USERNAME} شوید و /start بزنید."
echo "2. از «👑 پنل مدیریت کل → 💳 تنظیم شماره کارت» شماره کارت خودتان را ثبت کنید."
echo "3. لینک وب‌هوک SMS بالا را در اپ SMS Forwarder گوشی خودتان قرار دهید."
echo "============================================================"
