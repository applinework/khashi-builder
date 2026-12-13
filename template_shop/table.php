<?php
/**
 * KashiShop — Schema Installer & Telegram Webhook Initializer
 */

declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib.php';

$sql = (string) file_get_contents(__DIR__ . '/schema.sql');
$pdo->exec($sql);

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
