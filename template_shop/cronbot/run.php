<?php
/**
 * KashiShop — Background Cron Runner (called every minute by KashiBuilder master_cron.php)
 * 1. Expires unpaid invoices and notifies customers
 * 2. Sends hourly gzipped SQL database backup to report_channel (or admin)
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

date_default_timezone_set('Asia/Tehran');

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib.php';

$storageDir = dirname(__DIR__) . '/storage';
if (!is_dir($storageDir)) {
    @mkdir($storageDir, 0775, true);
}

$lockFh = @fopen($storageDir . '/shop_cron.lock', 'c+');
if (!$lockFh || !flock($lockFh, LOCK_EX | LOCK_NB)) {
    exit(0);
}

try {
    // 1. Expire unpaid invoices
    $exp = sdb()->query("SELECT id, user_id, order_code FROM invoices WHERE status = 'pending' AND expires_at < NOW() LIMIT 50")->fetchAll();
    foreach ($exp as $inv) {
        $u = sdb()->prepare("UPDATE invoices SET status = 'expired' WHERE id = ? AND status = 'pending'");
        $u->execute([(int) $inv['id']]);
        if ($u->rowCount() > 0) {
            stg_send(
                (int) $inv['user_id'],
                "⌛ مهلت پرداخت فاکتور <code>{$inv['order_code']}</code> به پایان رسید و باطل شد.",
                ['inline_keyboard' => [[['text' => '🏠 صفحه اصلی فروشگاه', 'callback_data' => 's_home', 'style' => 'primary']]]]
            );
        }
    }

    // 2. Hourly Auto-Backup
    if (s_get('hourly_backup_enabled', '1') === '1') {
        $lastTs = (int) s_get('last_hourly_backup_ts', '0');
        if ((time() - $lastTs) >= 3600) {
            $target = trim(s_get('report_channel', ''));
            if ($target === '' || $target === '0') {
                $target = (string) $adminnumber;
            }
            if ($target !== '' && $target !== '0') {
                s_set('last_hourly_backup_ts', (string) time());
                s_create_and_send_backup($target, '⏰ بکاپ خودکار ساعتی فروشگاه');
            }
        }
    }
} catch (Throwable $e) {
    error_log('KashiShop cron error: ' . $e->getMessage());
} finally {
    flock($lockFh, LOCK_UN);
    fclose($lockFh);
}
