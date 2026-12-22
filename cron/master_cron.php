<?php
/**
 * KhashiBuilder — Unified Master Cron Runner (Run every minute via crontab)
 *
 * Responsibilities:
 * 1. Expire old unpaid wallet charge invoices
 * 2. Check child bot monthly subscriptions (3d/1d warnings, auto-renew from wallet, or suspend)
 * 3. Run scheduled auto-backups for child bots and send .sql.gz directly to owners
 * 4. Dispatch KashiBot internal cronbot/run.php for all active child bots
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

date_default_timezone_set('Asia/Tehran');

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../src/db.php';
require_once __DIR__ . '/../src/telegram.php';
require_once __DIR__ . '/../src/helpers.php';
require_once __DIR__ . '/../src/provisioner.php';
require_once __DIR__ . '/../src/backup.php';
require_once __DIR__ . '/../src/reseller.php';

if (!is_dir(STORAGE_DIR)) {
    @mkdir(STORAGE_DIR, 0775, true);
}

$lockFh = fopen(STORAGE_DIR . '/master_cron.lock', 'c+');
if (!$lockFh || !flock($lockFh, LOCK_EX | LOCK_NB)) {
    exit(0);
}

try {
    // 1. Expire unpaid wallet invoices
    $expInvs = db()->query("SELECT * FROM wallet_invoices WHERE status = 'pending' AND expires_at < NOW()")->fetchAll();
    foreach ($expInvs as $inv) {
        db()->prepare("UPDATE wallet_invoices SET status = 'expired' WHERE id = ?")->execute([(int) $inv['id']]);
        tg_send(
            (int) $inv['user_id'],
            "⌛ مهلت پرداخت فاکتور شارژ کیف پول <code>{$inv['order_code']}</code> به پایان رسید و باطل شد."
        );
    }

    // 2. Monthly Subscription Lifecycle (Warnings, Auto-Renew, Suspend)
    $defaultVpnMonthly  = (int) setting_get('monthly_price_toman', '550000');
    $defaultShopMonthly = (int) setting_get('shop_monthly_price_toman', '550000');
    $bots = db()->query("SELECT * FROM child_bots WHERE status = 'active'")->fetchAll();

    foreach ($bots as $bot) {
        $botId        = (int) $bot['id'];
        $botType      = (string) ($bot['bot_type'] ?? 'vpn');
        $typeDefault  = ($botType === 'shop') ? $defaultShopMonthly : $defaultVpnMonthly;
        $customPrice  = trim(setting_get("bot_price_{$botId}", ''));
        $monthlyPrice = ($customPrice !== '' && ctype_digit($customPrice)) ? (int) $customPrice : $typeDefault;
        $ownerId = (int) $bot['owner_id'];
        $expTs   = strtotime((string) $bot['expires_at']);
        $remSec  = $expTs - time();
        $stage   = (int) $bot['expiry_notified_stage'];

        // Expired!
        if ($remSec <= 0) {
            // Trial bots that were NOT upgraded to a monthly plan are completely wiped (files + DB + webhook)
            if ((int) ($bot['is_trial'] ?? 0) === 1) {
                $botUsername = (string) $bot['bot_username'];
                delete_child_bot($bot);
                tg_send(
                    $ownerId,
                    "⌛ <b>مهلت تست ۲۴ ساعته ربات @{$botUsername} به پایان رسید!</b>\n\n"
                    . "چون اشتراک ماهانه فعال نشد، ربات تستی و دیتابیس آن به‌صورت خودکار به‌طور کامل حذف شدند.\n"
                    . "هر زمان مایل بودید می‌توانید ربات اصلی خود را با اشتراک ماهانه راه‌اندازی کنید 👇",
                    ['inline_keyboard' => [
                        [['text' => '🤖 ساخت ربات اصلی (اشتراک ماهانه)', 'callback_data' => 'start_create_bot', 'style' => 'success']],
                        [['text' => '🏠 صفحه اصلی', 'callback_data' => 'back_home', 'style' => 'primary']],
                    ]]
                );
                continue;
            }

            if ((int) $bot['auto_renew'] === 1 && $monthlyPrice > 0) {
                $debit = wallet_debit($ownerId, $monthlyPrice, 'bot_renew', "تمدید خودکار ۱ ماهه ربات @{$bot['bot_username']}", $botId);
                if ($debit['ok']) {
                    $newExp = date('Y-m-d H:i:s', time() + (30 * 86400));
                    db()->prepare('UPDATE child_bots SET expires_at = ?, expiry_notified_stage = 0 WHERE id = ?')->execute([$newExp, $botId]);
                    tg_send(
                        $ownerId,
                        "✅ <b>تمدید خودکار موفق!</b>\n\n"
                        . "اشتراک ماهانه ربات <b>@{$bot['bot_username']}</b> به‌صورت خودکار از کیف پول تمدید شد.\n"
                        . "💰 مبلغ کسرشده: <code>" . fmt_toman($monthlyPrice) . "</code>\n"
                        . "💳 موجودی باقی‌مانده: <code>" . fmt_toman($debit['balance']) . "</code>\n"
                        . "⏳ اعتبار جدید تا: <code>{$newExp}</code>"
                    );
                    continue;
                }
            }

            // Suspend expired bot
            suspend_child_bot($bot, 'expired');
            db()->prepare('UPDATE child_bots SET expiry_notified_stage = 3 WHERE id = ?')->execute([$botId]);
            tg_send(
                $ownerId,
                "🔴 <b>اشتراک ماهانه ربات @{$bot['bot_username']} به پایان رسید!</b>\n\n"
                . "ربات شما موقتاً متوقف شد (دیتابیس و اطلاعات شما کاملاً محفوظ است).\n"
                . "برای فعال‌سازی مجدد، کیف پول را شارژ کرده و اشتراک ماهانه (<code>" . fmt_toman($monthlyPrice) . "</code>) را تمدید کنید.",
                [
                    'inline_keyboard' => [
                        [['text' => '🔄 تمدید اشتراک ۱ ماهه', 'callback_data' => "bot_renew_{$botId}"]],
                        [['text' => '💳 شارژ کیف پول', 'callback_data' => 'wallet_charge']],
                    ],
                ]
            );
            continue;
        }

        // 1-day warning
        if ($remSec <= 86400 && $stage < 2) {
            db()->prepare('UPDATE child_bots SET expiry_notified_stage = 2 WHERE id = ?')->execute([$botId]);
            tg_send(
                $ownerId,
                "⚠️ <b>کمتر از ۲۴ ساعت تا پایان اشتراک ربات @{$bot['bot_username']}!</b>\n\n"
                . "لطفاً اطمینان حاصل کنید حداقل <code>" . fmt_toman($monthlyPrice) . "</code> در کیف پول ربات‌ساز موجودی دارید تا ربات متوقف نشود.",
                ['inline_keyboard' => [[['text' => '💳 شارژ کیف پول', 'callback_data' => 'wallet_charge']]]]
            );
        } elseif ($remSec <= (3 * 86400) && $stage < 1) {
            // 3-day warning
            db()->prepare('UPDATE child_bots SET expiry_notified_stage = 1 WHERE id = ?')->execute([$botId]);
            tg_send(
                $ownerId,
                "🔔 <b>یادآوری تمدید اشتراک ربات @{$bot['bot_username']}</b>\n\n"
                . "۳ روز تا پایان اشتراک ماهانه باقی مانده است. هزینه تمدید: <code>" . fmt_toman($monthlyPrice) . "</code>",
                ['inline_keyboard' => [[['text' => '🔄 تمدید همین الان', 'callback_data' => "bot_renew_{$botId}"]]]]
            );
        }

        // 3. Scheduled Auto-Backup
        if ((int) $bot['auto_backup_enabled'] === 1) {
            $intervalSec = max(6, (int) $bot['auto_backup_hours']) * 3600;
            $lastBkTs    = !empty($bot['last_backup_at']) ? strtotime((string) $bot['last_backup_at']) : 0;
            if ((time() - $lastBkTs) >= $intervalSec) {
                backup_child_bot($bot, true);
            }
        }

        // 4. Dispatch KashiBot's own cronbot/run.php in non-blocking background
        $cronScript = BOTS_DIR . '/' . $bot['slug'] . '/cronbot/run.php';
        if (is_file($cronScript)) {
            $cmd = sprintf('%s %s >/dev/null 2>&1 &', escapeshellcmd(PHP_CLI_BIN), escapeshellarg($cronScript));
            exec($cmd);
        }
    }

    // 5. Reseller Panel Subscription Lifecycle (Warnings, Auto-Renew, Auto-Disable)
    $resPanels = db()->query("SELECT * FROM reseller_panels WHERE status = 'active'")->fetchAll();
    foreach ($resPanels as $rp) {
        $rpId    = (int) $rp['id'];
        $ownerId = (int) $rp['owner_id'];
        $expTs   = strtotime((string) $rp['expires_at']);
        $remSec  = $expTs - time();
        $stage   = (int) ($rp['expiry_notified_stage'] ?? 0);

        $plStmt = db()->prepare('SELECT * FROM reseller_plans WHERE id = ? LIMIT 1');
        $plStmt->execute([(int) $rp['plan_id']]);
        $plan  = $plStmt->fetch();
        $price = $plan ? (int) $plan['price_toman'] : 0;
        $days  = $plan ? max(1, (int) $plan['duration_days']) : 30;

        if ($remSec <= 0) {
            if ((int) ($rp['auto_renew'] ?? 1) === 1 && $price > 0) {
                $debit = wallet_debit($ownerId, $price, 'reseller_renew', "تمدید خودکار پنل نمایندگی {$rp['username']}");
                if ($debit['ok']) {
                    $newExp = date('Y-m-d H:i:s', time() + ($days * 86400));
                    db()->prepare('UPDATE reseller_panels SET expires_at = ?, expiry_notified_stage = 0 WHERE id = ?')->execute([$newExp, $rpId]);
                    tg_send(
                        $ownerId,
                        "✅ <b>تمدید خودکار پنل نمایندگی موفق!</b>\n\n"
                        . "🖥 پنل: <code>{$rp['username']}</code>\n"
                        . "💰 مبلغ کسرشده: <code>" . fmt_toman($price) . "</code>\n"
                        . "⏳ اعتبار جدید تا: <code>{$newExp}</code>"
                    );
                    continue;
                }
            }

            // Disable reseller admin + active users on panel
            reseller_disable_panel($rp, 'expired');
            db()->prepare('UPDATE reseller_panels SET expiry_notified_stage = 3 WHERE id = ?')->execute([$rpId]);
            tg_send(
                $ownerId,
                "🔴 <b>اشتراک پنل نمایندگی <code>{$rp['username']}</code> به پایان رسید!</b>\n\n"
                . "پنل شما و کاربران فعال آن به‌صورت خودکار موقتاً غیرفعال شدند.\n"
                . "برای فعال‌سازی مجدد، کیف پول را شارژ کرده و پنل را تمدید کنید:",
                [
                    'inline_keyboard' => [
                        [['text' => '🔄 تمدید و فعال‌سازی مجدد پنل', 'callback_data' => "reseller_renew_{$rpId}", 'style' => 'success']],
                        [['text' => '💳 شارژ کیف پول', 'callback_data' => 'wallet_charge', 'style' => 'primary']],
                    ],
                ]
            );
            continue;
        }

        if ($remSec <= 86400 && $stage < 2) {
            db()->prepare('UPDATE reseller_panels SET expiry_notified_stage = 2 WHERE id = ?')->execute([$rpId]);
            tg_send(
                $ownerId,
                "⚠️ <b>کمتر از ۲۴ ساعت تا پایان اعتبار پنل نمایندگی <code>{$rp['username']}</code>!</b>\n\n"
                . "برای جلوگیری از قطع شدن پنل و کاربران، از کافی بودن موجودی کیف پول (<code>" . fmt_toman($price) . "</code>) مطمئن شوید.",
                ['inline_keyboard' => [[['text' => '🔄 تمدید همین الان', 'callback_data' => "reseller_renew_{$rpId}", 'style' => 'success']]]]
            );
        } elseif ($remSec <= (3 * 86400) && $stage < 1) {
            db()->prepare('UPDATE reseller_panels SET expiry_notified_stage = 1 WHERE id = ?')->execute([$rpId]);
            tg_send(
                $ownerId,
                "🔔 <b>یادآوری تمدید پنل نمایندگی <code>{$rp['username']}</code></b>\n\n"
                . "۳ روز تا پایان اشتراک پنل باقی مانده است.",
                ['inline_keyboard' => [[['text' => '🔄 تمدید اشتراک پنل', 'callback_data' => "reseller_renew_{$rpId}", 'style' => 'success']]]]
            );
        }
    }
} catch (Throwable $e) {
    error_log('master_cron error: ' . $e->getMessage());
} finally {
    flock($lockFh, LOCK_UN);
    fclose($lockFh);
}
