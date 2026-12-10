<?php
/**
 * KhashiBuilder — Master Configuration
 * Generated automatically by install.sh
 */

declare(strict_types=1);

date_default_timezone_set('Asia/Tehran');

// Master Database (separate from main Khashi Net bot)
define('DB_HOST', '{DB_HOST}');
define('DB_NAME', '{DB_NAME}');
define('DB_USER', '{DB_USER}');
define('DB_PASS', '{DB_PASS}');

// MySQL Admin credentials used by Provisioner to create/drop isolated child bot databases
define('MYSQL_ADMIN_HOST', '{MYSQL_ADMIN_HOST}');
define('MYSQL_ADMIN_USER', '{MYSQL_ADMIN_USER}');
define('MYSQL_ADMIN_PASS', '{MYSQL_ADMIN_PASS}');

// Master Builder Telegram Bot
define('BOT_TOKEN', '{BOT_TOKEN}');
define('BOT_USERNAME', '{BOT_USERNAME}');
define('WEBHOOK_SECRET', '{WEBHOOK_SECRET}');
define('SUPER_ADMIN_ID', (int) '{SUPER_ADMIN_ID}');

// Subdomain dedicated to KhashiBuilder (e.g. builder.yourdomain.com)
define('BUILDER_DOMAIN', '{BUILDER_DOMAIN}');

// Paths on server
define('BUILDER_ROOT', __DIR__);
define('TEMPLATE_DIR', __DIR__ . '/template/khashi-bot');
define('BOTS_DIR', __DIR__ . '/bots');
define('BACKUPS_DIR', __DIR__ . '/backups');
define('STORAGE_DIR', __DIR__ . '/storage');
define('PHP_CLI_BIN', '{PHP_CLI_BIN}');
define('MYSQLDUMP_BIN', '{MYSQLDUMP_BIN}');
