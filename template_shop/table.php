<?php
/**
 * KashiShop — Schema Installer, Idempotent Migrations & Telegram Webhook Initializer
 */

declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib.php';

$sql = (string) file_get_contents(__DIR__ . '/schema.sql');
$pdo->exec($sql);

function shop_ensure_col(PDO $pdo, string $table, string $col, string $definition): void
{
    $st = $pdo->query("SHOW COLUMNS FROM `{$table}` LIKE " . $pdo->quote($col));
    if (!$st || !$st->fetch()) {
        $pdo->exec("ALTER TABLE `{$table}` ADD COLUMN `{$col}` {$definition}");
    }
}

// Idempotent upgrades for existing shop bot databases
shop_ensure_col($pdo, 'users', 'referred_by', 'BIGINT NULL AFTER `balance`');
shop_ensure_col($pdo, 'users', 'referral_count', 'INT NOT NULL DEFAULT 0 AFTER `referred_by`');
shop_ensure_col($pdo, 'users', 'referral_earnings', 'BIGINT NOT NULL DEFAULT 0 AFTER `referral_count`');

shop_ensure_col($pdo, 'products', 'price_usd', 'DECIMAL(10,2) NULL DEFAULT NULL AFTER `price_toman`');
shop_ensure_col($pdo, 'products', 'input_prompt', 'VARCHAR(255) NULL DEFAULT NULL AFTER `delivery_type`');
shop_ensure_col($pdo, 'products', 'photo_file_id', 'VARCHAR(255) NULL DEFAULT NULL AFTER `input_prompt`');
shop_ensure_col($pdo, 'products', 'file_id', 'VARCHAR(255) NULL DEFAULT NULL AFTER `photo_file_id`');
shop_ensure_col($pdo, 'products', 'file_caption', 'TEXT NULL DEFAULT NULL AFTER `file_id`');
try {
    $pdo->exec("ALTER TABLE `products` MODIFY COLUMN `delivery_type` ENUM('stock','manual','custom_input','file') NOT NULL DEFAULT 'stock'");
} catch (Throwable $e) {
    // ignore if already compatible
}

shop_ensure_col($pdo, 'categories', 'section_key', 'VARCHAR(32) NULL DEFAULT NULL AFTER `description`');
shop_ensure_col($pdo, 'products', 'preset_key', 'VARCHAR(64) NULL DEFAULT NULL AFTER `category_id`');
shop_ensure_col($pdo, 'discount_codes', 'amount_toman', 'BIGINT NOT NULL DEFAULT 0 AFTER `percent`');
if (s_get('referral_reward_toman', '') === '') {
    s_set('referral_reward_toman', '20000');
}

shop_ensure_col($pdo, 'invoices', 'quantity', 'INT NOT NULL DEFAULT 1 AFTER `product_id`');
shop_ensure_col($pdo, 'invoices', 'customer_input', 'TEXT NULL AFTER `quantity`');

shop_ensure_col($pdo, 'orders', 'quantity', 'INT NOT NULL DEFAULT 1 AFTER `product_title`');
shop_ensure_col($pdo, 'orders', 'customer_input', 'TEXT NULL AFTER `quantity`');
shop_ensure_col($pdo, 'orders', 'warranty_status', "ENUM('none','pending','replaced','rejected') NOT NULL DEFAULT 'none' AFTER `status`");
shop_ensure_col($pdo, 'orders', 'warranty_reason', 'TEXT NULL AFTER `warranty_status`');

$whSecret = s_get('webhook_secret', '');
if ($whSecret === '') {
    $whSecret = bin2hex(random_bytes(16));
    s_set('webhook_secret', $whSecret);
}

stg('setWebhook', [
    'url'          => "https://{$domainhosts}/index.php?secret={$whSecret}",
    'secret_token' => $whSecret,
]);

echo "KashiShop initialized successfully.\n";
