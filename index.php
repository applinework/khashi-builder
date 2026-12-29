<?php
/**
 * KhashiBuilder — Master Telegram Bot Webhook Entrypoint
 */

declare(strict_types=1);

date_default_timezone_set('Asia/Tehran');
ini_set('default_charset', 'UTF-8');
ini_set('error_log', __DIR__ . '/error_log');

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/src/db.php';
require_once __DIR__ . '/src/telegram.php';
require_once __DIR__ . '/src/helpers.php';
require_once __DIR__ . '/src/provisioner.php';
require_once __DIR__ . '/src/backup.php';
require_once __DIR__ . '/src/reseller.php';

// Verify Telegram webhook secret
$providedSecret = (string) ($_GET['secret'] ?? ($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? ''));
if (WEBHOOK_SECRET !== '' && !hash_equals(WEBHOOK_SECRET, $providedSecret)) {
    http_response_code(403);
    exit('Forbidden');
}

$raw = file_get_contents('php://input');
$update = json_decode((string) $raw, true);
if (!is_array($update)) {
    exit('OK');
}

$message       = $update['message'] ?? null;
$callbackQuery = $update['callback_query'] ?? null;

$fromId   = 0;
$chatId   = 0;
$username = null;
$firstName = null;
$text     = '';
$cbData   = '';
$cbId     = '';
$msgId    = 0;

if ($message) {
    $fromId    = (int) ($message['from']['id'] ?? 0);
    $chatId    = (int) ($message['chat']['id'] ?? 0);
    $username  = $message['from']['username'] ?? null;
    $firstName = $message['from']['first_name'] ?? null;
    $text      = trim((string) ($message['text'] ?? ''));
    $msgId     = (int) ($message['message_id'] ?? 0);
    if (($message['chat']['type'] ?? '') !== 'private') {
        exit('OK');
    }
} elseif ($callbackQuery) {
    $fromId    = (int) ($callbackQuery['from']['id'] ?? 0);
    $chatId    = (int) ($callbackQuery['message']['chat']['id'] ?? $fromId);
    $username  = $callbackQuery['from']['username'] ?? null;
    $firstName = $callbackQuery['from']['first_name'] ?? null;
    $cbData    = (string) ($callbackQuery['data'] ?? '');
    $cbId      = (string) ($callbackQuery['id'] ?? '');
    $msgId     = (int) ($callbackQuery['message']['message_id'] ?? 0);
} else {
    exit('OK');
}

if ($fromId <= 0) {
    exit('OK');
}

$user = user_ensure($fromId, $username, $firstName);
if ((int) $user['is_banned'] === 1 && $fromId !== SUPER_ADMIN_ID) {
    tg_send($chatId, '⛔️ حساب شما در ربات‌ساز مسدود شده است.');
    exit('OK');
}

$isAdmin = ($fromId === SUPER_ADMIN_ID);

// ── Force Join Channel Check (for non-admin users) ──
function check_user_force_join(int $userId): array
{
    $enabled = setting_get('force_join_enabled', '0') === '1';
    $channel = trim(setting_get('force_join_channel', ''));
    if (!$enabled || $channel === '') {
        return ['ok' => true];
    }
    $res = tg_call('getChatMember', ['chat_id' => $channel, 'user_id' => $userId]);
    if (empty($res['ok'])) {
        // If bot is not admin in channel or channel invalid, don't lock out users
        return ['ok' => true];
    }
    $status = (string) ($res['result']['status'] ?? '');
    if (in_array($status, ['creator', 'administrator', 'member', 'restricted'], true)) {
        return ['ok' => true];
    }
    $link = trim(setting_get('force_join_link', ''));
    if ($link === '' && str_starts_with($channel, '@')) {
        $link = 'https://t.me/' . ltrim($channel, '@');
    }
    return ['ok' => false, 'channel' => $channel, 'link' => $link];
}

function get_bot_monthly_price(int $botId, string $botType = 'vpn'): int
{
    $custom = trim(setting_get("bot_price_{$botId}", ''));
    if ($custom !== '' && ctype_digit($custom)) {
        return (int) $custom;
    }
    if ($botType === 'shop') {
        return (int) setting_get('shop_monthly_price_toman', '550000');
    }
    return (int) setting_get('monthly_price_toman', '550000');
}

if (!$isAdmin) {
    $fj = check_user_force_join($fromId);
    if (!$fj['ok']) {
        if ($callbackQuery) {
            tg_answer($cbId, '⚠️ ابتدا در کانال ما عضو شوید سپس روی «عضو شدم» بزنید.', true);
        }
        $fjRows = [];
        if (!empty($fj['link'])) {
            $fjRows[] = [['text' => '📢 عضویت در کانال', 'url' => $fj['link'], 'style' => 'primary']];
        }
        $fjRows[] = [['text' => '✅ عضو شدم (بررسی مجدد)', 'callback_data' => 'check_force_join', 'style' => 'success']];
        $fjText = "🔒 <b>عضویت اجباری در کانال</b>\n"
            . "━━━━━━━━━━━━━━━━━━━━\n\n"
            . "برای استفاده از امکانات ربات‌ساز KashiBot، ابتدا در کانال زیر عضو شوید و سپس روی دکمه <b>«عضو شدم»</b> بزنید 👇";
        if ($callbackQuery && $cbData === 'check_force_join') {
            tg_edit($chatId, $msgId, $fjText, ['inline_keyboard' => $fjRows]);
        } else {
            tg_send($chatId, $fjText, ['inline_keyboard' => $fjRows]);
        }
        exit('OK');
    } elseif ($callbackQuery && $cbData === 'check_force_join') {
        tg_answer($cbId, '✅ عضویت شما تایید شد!', false);
        $home = render_home_inline($user, false);
        tg_edit($chatId, $msgId, $home['text'], $home['kb']);
        exit('OK');
    }
}

// ─────────────────────────────────────────────────────────────
// Keyboards & View Renderers (100% Inline Keyboards)
// ─────────────────────────────────────────────────────────────

function render_home_inline(array $user, bool $isAdmin): array
{
    $vpnMonthly  = (int) setting_get('monthly_price_toman', '550000');
    $shopMonthly = (int) setting_get('shop_monthly_price_toman', '550000');
    $usdLine     = format_live_usd_line();

    $msg = "⚡️ <b>به ربات‌ساز اختصاصی KashiBuilder خوش آمدید!</b>\n"
        . "━━━━━━━━━━━━━━━━━━━━\n\n"
        . "<blockquote>🚀 در چند ثانیه ربات اختصاصی خود را بسازید:\n"
        . "🛡 <b>ربات فروش VPN (KashiBot)</b>\n"
        . "🛒 <b>ربات فروشگاه دیجیتالی (اکانت ایمیل/پسورد/2FA + دکمه‌های دلخواه)</b></blockquote>\n\n"
        . "💳 موجودی کیف پول: <code>" . fmt_toman((int) $user['balance']) . "</code>\n"
        . "🛡 میزبانی ماهانه VPN: <code>" . fmt_toman($vpnMonthly) . "</code>\n"
        . "🛒 میزبانی ماهانه فروشگاه: <code>" . fmt_toman($shopMonthly) . "</code>\n"
        . $usdLine . "\n\n"
        . "از دکمه‌های زیر انتخاب کنید 👇";

    $rows = [
        [
            ['text' => '🤖 ساخت ربات جدید', 'callback_data' => 'start_create_bot', 'style' => 'primary'],
            ['text' => '📱 ربات‌های من', 'callback_data' => 'my_bots', 'style' => 'primary'],
        ],
        [
            ['text' => '🧪 ساخت ربات تست ۲۴ ساعته (رایگان)', 'callback_data' => 'start_trial_bot', 'style' => 'success'],
            ['text' => '👑 سفارش ربات پریمیوم', 'callback_data' => 'req_premium_bot', 'style' => 'primary'],
        ],
    ];
    $rpEnabled = setting_get('reseller_panel_enabled', '1') === '1';
    if ($rpEnabled) {
        $rows[] = [
            ['text' => '🖥 خرید و مدیریت پنل نمایندگی', 'callback_data' => 'reseller_hub', 'style' => 'success'],
        ];
    } else {
        $rpOwnStmt = db()->prepare("SELECT COUNT(*) FROM reseller_panels WHERE owner_id = ? AND status != 'deleted'");
        $rpOwnStmt->execute([(int) $user['id']]);
        if ((int) $rpOwnStmt->fetchColumn() > 0) {
            $rows[] = [
                ['text' => '🖥 پنل‌های نمایندگی من', 'callback_data' => 'reseller_hub', 'style' => 'primary'],
            ];
        }
    }
    $rows = array_merge($rows, [
        [
            ['text' => '📦 تعرفه بسته‌های تایید خودکار', 'callback_data' => 'show_tariffs', 'style' => 'success'],
            ['text' => '✨ امکانات و قابلیت‌ها', 'callback_data' => 'features_hub', 'style' => 'primary'],
        ],
        [
            ['text' => '💳 کیف پول و شارژ', 'callback_data' => 'wallet_charge', 'style' => 'success'],
            ['text' => '📊 تراکنش‌ها', 'callback_data' => 'tx_history'],
        ],
        [
            ['text' => '🔄 بروزرسانی نرخ لحظه‌ای دلار', 'callback_data' => 'refresh_usd', 'style' => 'primary'],
            ['text' => '🛟 راهنما و پشتیبانی', 'callback_data' => 'help_support'],
        ],
    ]);
    if ($isAdmin) {
        $rows[] = [['text' => '👑 پنل مدیریت کل', 'callback_data' => 'admin_panel', 'style' => 'danger']];
    }
    return ['text' => $msg, 'kb' => ['inline_keyboard' => $rows]];
}

function render_admin_panel(?string $notice = null): array
{
    $totalUsers    = (int) db()->query('SELECT COUNT(*) FROM users')->fetchColumn();
    $activeBots    = (int) db()->query("SELECT COUNT(*) FROM child_bots WHERE status = 'active'")->fetchColumn();
    $expiredBots   = (int) db()->query("SELECT COUNT(*) FROM child_bots WHERE status IN ('expired', 'suspended')")->fetchColumn();
    $totalCharged  = (int) db()->query("SELECT COALESCE(SUM(amount), 0) FROM transactions WHERE type IN ('charge_sms', 'charge_manual')")->fetchColumn();
    $totalVerified = (int) db()->query("SELECT COALESCE(SUM(quota_used_total), 0) FROM child_bots")->fetchColumn();
    $vpnMonthly    = (int) setting_get('monthly_price_toman', '550000');
    $shopMonthly   = (int) setting_get('shop_monthly_price_toman', '550000');
    $usdLine       = format_live_usd_line();

    $prefix = $notice ? "{$notice}\n━━━━━━━━━━━━━━━━━━━━\n\n" : '';
    $txt = $prefix
        . "👑 <b>پنل مدیریت کل KhashiBuilder</b>\n"
        . "━━━━━━━━━━━━━━━━━━━━\n"
        . "👥 کل کاربران: <b>{$totalUsers}</b>\n"
        . "🟢 ربات‌های فعال: <b>{$activeBots}</b> | 🔴 منقضی/متوقف: <b>{$expiredBots}</b>\n"
        . "💵 کل واریزی شارژ کیف پول: <code>" . fmt_toman($totalCharged) . "</code>\n"
        . "⚡ کل حجم تایید خودکار ربات‌ها: <code>" . fmt_toman($totalVerified) . "</code>\n"
        . "🛡 تعرفه ماهانه VPN: <code>" . fmt_toman($vpnMonthly) . "</code>\n"
        . "🛒 تعرفه ماهانه فروشگاه: <code>" . fmt_toman($shopMonthly) . "</code>\n"
        . $usdLine;

    $kb = [
        'inline_keyboard' => [
            [
                ['text' => '👤 مدیریت همه کاربران عضو', 'callback_data' => 'adm_users_page_0', 'style' => 'primary'],
                ['text' => '🤖 مدیریت ربات‌های مشتریان', 'callback_data' => 'adm_admins_list', 'style' => 'primary'],
            ],
            [
                ['text' => '🖥 مدیریت فروش پنل نمایندگی', 'callback_data' => 'adm_reseller_hub', 'style' => 'success'],
                ['text' => '👑 مدیریت توکن‌های پریمیوم', 'callback_data' => 'adm_prem_list', 'style' => 'primary'],
            ],
            [
                ['text' => '🗄 بکاپ کلی از همه ربات‌ها', 'callback_data' => 'adm_full_backup', 'style' => 'success'],
                ['text' => '✨ ارسال پست پریمیوم به کانال', 'callback_data' => 'adm_channel_post', 'style' => 'success'],
            ],
            [
                ['text' => '🔒 تنظیم عضویت اجباری', 'callback_data' => 'adm_force_join', 'style' => 'primary'],
                ['text' => '✉️ ارسال پیام به کاربر', 'callback_data' => 'adm_dm_user', 'style' => 'primary'],
            ],
            [
                ['text' => '📢 پیام همگانی به ادمین‌ها', 'callback_data' => 'adm_bc_owners', 'style' => 'primary'],
                ['text' => '📣 پیام همگانی به همه کاربران', 'callback_data' => 'adm_bc_all', 'style' => 'primary'],
            ],
            [
                ['text' => '🛡 تغییر تعرفه ماهانه VPN', 'callback_data' => 'adm_set_price', 'style' => 'primary'],
                ['text' => '🛒 تغییر تعرفه ماهانه فروشگاه', 'callback_data' => 'adm_set_shop_price', 'style' => 'success'],
            ],
            [
                ['text' => '💵 افزایش/کاهش موجودی کاربر', 'callback_data' => 'adm_adj_wallet', 'style' => 'success'],
                ['text' => '🎁 افزایش/کاهش سقف ربات', 'callback_data' => 'adm_adj_quota', 'style' => 'success'],
            ],
            [
                ['text' => '📦 مدیریت بسته‌های تعرفه', 'callback_data' => 'adm_manage_pkgs', 'style' => 'primary'],
                ['text' => '💳 تنظیم شماره کارت', 'callback_data' => 'adm_set_card', 'style' => 'success'],
            ],
            [
                ['text' => '📲 لینک وب‌هوک SMS من', 'callback_data' => 'adm_sms_link', 'style' => 'primary'],
                ['text' => '🔄 آپدیت هسته همه ربات‌ها', 'callback_data' => 'adm_sync_all', 'style' => 'primary'],
            ],
            [
                ['text' => '🚫 بن / آنبن سریع با آیدی', 'callback_data' => 'adm_ban_toggle', 'style' => 'danger'],
                ['text' => '🏠 بازگشت به صفحه اصلی', 'callback_data' => 'back_home', 'style' => 'primary'],
            ],
        ],
    ];
    return ['text' => $txt, 'kb' => $kb];
}

function render_admin_bot_control(array $bot, ?string $notice = null): array
{
    $owner   = user_get((int) $bot['owner_id']);
    $uTag    = ($owner && !empty($owner['username'])) ? '@' . h((string) $owner['username']) : 'بدون یوزرنیم';
    $oBal    = (int) ($owner['balance'] ?? 0);
    $isBan   = (int) ($owner['is_banned'] ?? 0) === 1;
    $bId     = (int) $bot['id'];
    $bPrice  = get_bot_monthly_price($bId, (string) ($bot['bot_type'] ?? 'vpn'));
    $dLeft   = days_left((string) $bot['expires_at']);
    $stLabel = $bot['status'] === 'active' ? '🟢 فعال' : ($bot['status'] === 'expired' ? '🔴 منقضی' : '🟡 متوقف');
    $isShop  = (($bot['bot_type'] ?? 'vpn') === 'shop');
    $tpLabel = $isShop ? '🛒 فروشگاهی (Shop)' : '🛡 فروش VPN (KashiBot)';
    $trUsed  = (int) ($owner['trial_used'] ?? 0) === 1;

    $prefix = $notice ? "{$notice}\n━━━━━━━━━━━━━━━━━━━━\n\n" : '';
    $txt = $prefix
        . "🎛 <b>مدیریت ربات مشتری: @{$bot['bot_username']}</b>\n"
        . "━━━━━━━━━━━━━━━━━━━━\n"
        . "👤 مالک: {$uTag} (<code>{$bot['owner_id']}</code>)" . ($isBan ? ' 🚫 [بن‌شده]' : '') . "\n"
        . "📦 نوع ربات: <b>{$tpLabel}</b>\n"
        . "🧪 تست ۲۴ ساعته مالک: " . ($trUsed ? '🔴 استفاده‌شده' : '🟢 آزاد') . "\n"
        . "💳 کیف پول مالک: <code>" . fmt_toman($oBal) . "</code>\n"
        . "📌 وضعیت ربات: <b>{$stLabel}</b>\n"
        . "⏳ اعتبار اشتراک: <b>{$dLeft} روز</b> (تا <code>{$bot['expires_at']}</code>)\n"
        . "💰 هزینه ماهانه اختصاصی: <code>" . fmt_toman($bPrice) . "</code>\n"
        . "⚡ سقف باقی‌مانده تایید خودکار: <code>" . fmt_toman((int) $bot['quota_remaining']) . "</code>\n"
        . "📈 کل حجم تاییدشده: <code>" . fmt_toman((int) $bot['quota_used_total']) . "</code>";

    $toggleBtn = $bot['status'] === 'active'
        ? ['text' => '⏸ توقف ربات', 'callback_data' => "adm_bot_toggle_{$bId}", 'style' => 'danger']
        : ['text' => '▶️ فعال‌سازی ربات', 'callback_data' => "adm_bot_toggle_{$bId}", 'style' => 'success'];

    $switchRow = [
        ['text' => $isShop ? '🔀 تبدیل به ربات فروش VPN 🛡' : '🔀 تبدیل به ربات فروشگاهی 🛒', 'callback_data' => "adm_bot_switch_ask_{$bId}", 'style' => 'primary'],
    ];
    if ($trUsed) {
        $switchRow[] = ['text' => '🔄 صفر کردن تست مالک', 'callback_data' => "adm_bot_trial_reset_{$bId}", 'style' => 'success'];
    }

    $kb = [
        'inline_keyboard' => [
            [
                ['text' => '💰 تغییر هزینه ماهانه این ربات', 'callback_data' => "adm_bot_price_{$bId}", 'style' => 'primary'],
            ],
            $switchRow,
            [
                ['text' => '➕ ۳۰ روز اشتراک', 'callback_data' => "adm_bot_days_{$bId}_30", 'style' => 'success'],
                ['text' => '➖ ۷ روز اشتراک', 'callback_data' => "adm_bot_days_{$bId}_-7", 'style' => 'danger'],
            ],
            [
                ['text' => '🎁 تغییر سقف تایید خودکار', 'callback_data' => "adm_bot_quota_{$bId}", 'style' => 'success'],
                ['text' => '💵 تغییر کیف پول مالک', 'callback_data' => "adm_bot_wallet_{$bId}", 'style' => 'success'],
            ],
            [
                ['text' => '✉️ پیام به مالک', 'callback_data' => "adm_dm_pick_{$bot['owner_id']}", 'style' => 'primary'],
                ['text' => '🗄 بکاپ فوری ربات', 'callback_data' => "adm_bot_backup_{$bId}", 'style' => 'success'],
            ],
            [
                $toggleBtn,
                ['text' => $isBan ? '✅ آنبن کردن مالک' : '🚫 بن کردن مالک', 'callback_data' => "adm_bot_ban_{$bId}", 'style' => $isBan ? 'success' : 'danger'],
            ],
            [
                ['text' => '👤 پرونده کامل مالک', 'callback_data' => "adm_user_manage_{$bot['owner_id']}", 'style' => 'primary'],
                ['text' => '🗑 حذف کامل این ربات', 'callback_data' => "adm_bot_del_ask_{$bId}", 'style' => 'danger'],
            ],
            [
                ['text' => '🔙 لیست ربات‌ها', 'callback_data' => 'adm_admins_list', 'style' => 'primary'],
                ['text' => '👑 پنل مدیریت کل', 'callback_data' => 'admin_panel', 'style' => 'primary'],
            ],
        ],
    ];
    return ['text' => $txt, 'kb' => $kb];
}

function render_dm_users_page(int $page = 0): array
{
    $perPage = 10;
    $page    = max(0, $page);
    $offset  = $page * $perPage;
    $total   = (int) db()->query('SELECT COUNT(*) FROM users')->fetchColumn();

    $stmt = db()->prepare("SELECT id, username, first_name, is_banned FROM users ORDER BY updated_at DESC LIMIT ? OFFSET ?");
    $stmt->bindValue(1, $perPage, PDO::PARAM_INT);
    $stmt->bindValue(2, $offset, PDO::PARAM_INT);
    $stmt->execute();
    $users = $stmt->fetchAll();

    $rows = [];
    foreach ($users as $u) {
        $banIcon = (int) $u['is_banned'] === 1 ? '🚫 ' : '👤 ';
        $label   = !empty($u['username'])
            ? '@' . $u['username']
            : ($u['first_name'] ?: 'کاربر');
        $rows[] = [[
            'text'          => "{$banIcon}{$label}  •  {$u['id']}",
            'callback_data' => 'adm_dm_pick_' . $u['id'],
            'style'         => (int) $u['is_banned'] === 1 ? 'danger' : 'primary',
        ]];
    }

    $nav = [];
    if ($page > 0) {
        $nav[] = ['text' => '➡️ صفحه قبل', 'callback_data' => 'adm_dm_page_' . ($page - 1), 'style' => 'primary'];
    }
    if (($offset + $perPage) < $total) {
        $nav[] = ['text' => 'صفحه بعد ⬅️', 'callback_data' => 'adm_dm_page_' . ($page + 1), 'style' => 'primary'];
    }
    if ($nav) {
        $rows[] = $nav;
    }

    $rows[] = [['text' => '🔎 وارد کردن آیدی دستی', 'callback_data' => 'adm_dm_manual', 'style' => 'success']];
    $rows[] = [
        ['text' => '🔙 پنل مدیریت کل', 'callback_data' => 'admin_panel', 'style' => 'primary'],
        ['text' => '🏠 صفحه اصلی', 'callback_data' => 'back_home', 'style' => 'primary'],
    ];

    $txt = "✉️ <b>ارسال پیام به کاربر</b> (کل کاربران: <b>{$total}</b>)\n"
        . "━━━━━━━━━━━━━━━━━━━━\n"
        . "روی کاربر مورد نظر بزنید تا مستقیم برایش پیام ارسال کنید 👇";
    return ['text' => $txt, 'kb' => ['inline_keyboard' => $rows]];
}

function render_admin_users_page(int $page = 0, ?string $notice = null): array
{
    $perPage = 10;
    $page    = max(0, $page);
    $offset  = $page * $perPage;
    $total   = (int) db()->query('SELECT COUNT(*) FROM users')->fetchColumn();
    $banned  = (int) db()->query('SELECT COUNT(*) FROM users WHERE is_banned = 1')->fetchColumn();
    $pages   = max(1, (int) ceil($total / $perPage));

    $stmt = db()->prepare(
        "SELECT u.id, u.username, u.first_name, u.balance, u.is_banned,
                (SELECT COUNT(*) FROM child_bots cb WHERE cb.owner_id = u.id AND cb.status != 'deleted') AS bot_count
         FROM users u
         ORDER BY u.created_at DESC
         LIMIT ? OFFSET ?"
    );
    $stmt->bindValue(1, $perPage, PDO::PARAM_INT);
    $stmt->bindValue(2, $offset, PDO::PARAM_INT);
    $stmt->execute();
    $users = $stmt->fetchAll();

    $rows = [];
    foreach ($users as $u) {
        $isBan   = (int) $u['is_banned'] === 1;
        $bCount  = (int) $u['bot_count'];
        $icon    = $isBan ? '🚫 ' : ($bCount > 0 ? '👑 ' : '👤 ');
        $name    = !empty($u['username'])
            ? '@' . $u['username']
            : (trim((string) ($u['first_name'] ?? '')) !== '' ? trim((string) $u['first_name']) : 'کاربر');
        $botTag  = $bCount > 0 ? " • 🤖{$bCount}" : '';
        $rows[] = [[
            'text'          => "{$icon}{$name}{$botTag} • {$u['id']}",
            'callback_data' => 'adm_user_manage_' . $u['id'],
            'style'         => $isBan ? 'danger' : ($bCount > 0 ? 'success' : 'primary'),
        ]];
    }

    $nav = [];
    if ($page > 0) {
        $nav[] = ['text' => '➡️ صفحه قبل', 'callback_data' => 'adm_users_page_' . ($page - 1), 'style' => 'primary'];
    }
    if (($offset + $perPage) < $total) {
        $nav[] = ['text' => 'صفحه بعد ⬅️', 'callback_data' => 'adm_users_page_' . ($page + 1), 'style' => 'primary'];
    }
    if ($nav) {
        $rows[] = $nav;
    }

    $rows[] = [['text' => '🔎 جستجوی کاربر (آیدی یا یوزرنیم)', 'callback_data' => 'adm_user_search', 'style' => 'success']];
    $rows[] = [
        ['text' => '🔙 پنل مدیریت کل', 'callback_data' => 'admin_panel', 'style' => 'primary'],
        ['text' => '🏠 صفحه اصلی', 'callback_data' => 'back_home', 'style' => 'primary'],
    ];

    $prefix = $notice ? "{$notice}\n━━━━━━━━━━━━━━━━━━━━\n\n" : '';
    $txt = $prefix
        . "👥 <b>مدیریت همه کاربران عضو</b>\n"
        . "━━━━━━━━━━━━━━━━━━━━\n"
        . "📊 کل کاربران: <b>{$total}</b> | 🚫 بن‌شده: <b>{$banned}</b>\n"
        . "📄 صفحه <b>" . ($page + 1) . "</b> از <b>{$pages}</b>\n\n"
        . "روی هر کاربر بزنید تا پرونده کامل، کیف پول، ربات‌ها و گزینه‌های مدیریتی باز شود 👇";

    return ['text' => $txt, 'kb' => ['inline_keyboard' => $rows]];
}

function render_admin_user_control(int $targetUserId, ?string $notice = null): array
{
    $u = user_get($targetUserId);
    if (!$u) {
        return render_admin_users_page(0, '❌ کاربر مورد نظر یافت نشد.');
    }

    $isBan    = (int) ($u['is_banned'] ?? 0) === 1;
    $uName    = !empty($u['username']) ? '@' . h((string) $u['username']) : 'ندارد';
    $fName    = trim((string) ($u['first_name'] ?? '')) !== '' ? h((string) $u['first_name']) : 'نامشخص';
    $balance  = (int) ($u['balance'] ?? 0);
    $joinedAt = (string) ($u['created_at'] ?? '—');
    $trUsed   = (int) ($u['trial_used'] ?? 0) === 1;

    $bStmt = db()->prepare("SELECT * FROM child_bots WHERE owner_id = ? AND status != 'deleted' ORDER BY id DESC");
    $bStmt->execute([$targetUserId]);
    $bots = $bStmt->fetchAll();

    $txStmt = db()->prepare("SELECT COALESCE(SUM(amount), 0) FROM transactions WHERE user_id = ? AND type IN ('charge_sms', 'charge_manual')");
    $txStmt->execute([$targetUserId]);
    $totalPaid = (int) $txStmt->fetchColumn();

    $prefix = $notice ? "{$notice}\n━━━━━━━━━━━━━━━━━━━━\n\n" : '';
    $txt = $prefix
        . "👤 <b>پرونده کامل کاربر</b>\n"
        . "━━━━━━━━━━━━━━━━━━━━\n"
        . "📛 نام: <b>{$fName}</b>\n"
        . "🔗 یوزرنیم: {$uName}\n"
        . "🆔 شناسه عددی: <code>{$targetUserId}</code>\n"
        . "📌 وضعیت: " . ($isBan ? '🚫 <b>بن‌شده</b>' : '🟢 <b>فعال</b>') . "\n"
        . "🧪 تست رایگان ۲۴ ساعته: " . ($trUsed ? '🔴 <b>استفاده‌شده</b>' : '🟢 <b>آزاد (استفاده‌نشده)</b>') . "\n"
        . "💳 موجودی کیف پول: <code>" . fmt_toman($balance) . "</code>\n"
        . "💵 کل واریزی‌ها: <code>" . fmt_toman($totalPaid) . "</code>\n"
        . "🤖 تعداد ربات‌های ساخته شده: <b>" . count($bots) . "</b>\n"
        . "📅 تاریخ عضویت: <code>{$joinedAt}</code>";

    $rows = [];
    foreach ($bots as $b) {
        $stIcon = $b['status'] === 'active' ? '🟢' : ($b['status'] === 'expired' ? '🔴' : '🟡');
        $tpIcon = (($b['bot_type'] ?? 'vpn') === 'shop') ? '🛒' : '🛡';
        $rows[] = [[
            'text'          => "{$stIcon} {$tpIcon} مدیریت @{$b['bot_username']}",
            'callback_data' => 'adm_bot_manage_' . $b['id'],
            'style'         => $b['status'] === 'active' ? 'success' : 'primary',
        ]];
    }

    $rows[] = [
        $trUsed
            ? ['text' => '🔄 صفر کردن (ریست) تست ۲۴ ساعته', 'callback_data' => "adm_user_trial_reset_{$targetUserId}", 'style' => 'success']
            : ['text' => '🔒 بستن تست رایگان کاربر', 'callback_data' => "adm_user_trial_lock_{$targetUserId}", 'style' => 'primary'],
    ];

    $rows[] = [
        ['text' => '💵 تغییر کیف پول', 'callback_data' => "adm_user_wallet_{$targetUserId}", 'style' => 'success'],
        ['text' => '✉️ ارسال پیام مستقیم', 'callback_data' => "adm_dm_pick_{$targetUserId}", 'style' => 'primary'],
    ];

    if ($targetUserId !== SUPER_ADMIN_ID) {
        $rows[] = [
            ['text' => $isBan ? '✅ آنبن کردن کاربر' : '🚫 بن کردن کاربر', 'callback_data' => "adm_user_ban_{$targetUserId}", 'style' => $isBan ? 'success' : 'danger'],
            ['text' => '🗑 حذف کامل کاربر', 'callback_data' => "adm_user_del_ask_{$targetUserId}", 'style' => 'danger'],
        ];
    }

    $rows[] = [
        ['text' => '🔙 لیست کاربران', 'callback_data' => 'adm_users_page_0', 'style' => 'primary'],
        ['text' => '👑 پنل مدیریت کل', 'callback_data' => 'admin_panel', 'style' => 'primary'],
    ];

    return ['text' => $txt, 'kb' => ['inline_keyboard' => $rows]];
}

function render_admin_premium_tokens_list(?string $notice = null): array
{
    $reqs = db()->query(
        "SELECT p.*, u.username AS owner_uname
         FROM premium_bot_requests p
         LEFT JOIN users u ON u.id = p.user_id
         ORDER BY p.id DESC LIMIT 30"
    )->fetchAll();

    $premPrice = (int) setting_get('premium_bot_price_toman', '0');
    $prefix = $notice ? "{$notice}\n━━━━━━━━━━━━━━━━━━━━\n\n" : '';
    $txt = $prefix
        . "👑 <b>مدیریت توکن‌های پریمیوم ساخته‌شده</b> (" . count($reqs) . " مورد)\n"
        . "💰 تعرفه فعلی سفارش ربات پریمیوم: <code>" . ($premPrice > 0 ? fmt_toman($premPrice) : 'رایگان (۰ تومان)') . "</code>\n"
        . "━━━━━━━━━━━━━━━━━━━━\n";
    if (empty($reqs)) {
        $txt .= "هنوز هیچ درخواست یا توکن پریمیومی ثبت نشده است.";
    } else {
        $txt .= "روی هر مورد بزنید تا مشاهده، غیرفعال یا حذف کنید 👇";
    }

    $rows = [];
    $rows[] = [['text' => '💰 تغییر تعرفه ربات پریمیوم', 'callback_data' => 'adm_prem_set_price', 'style' => 'success']];
    foreach ($reqs as $r) {
        $st = match ((string) $r['status']) {
            'completed' => '🟢',
            'pending'   => '🟡',
            'disabled'  => '⏸',
            default     => '❌',
        };
        $oTag = !empty($r['owner_uname']) ? '@' . $r['owner_uname'] : $r['user_id'];
        $rows[] = [[
            'text'          => "{$st} @{$r['requested_username']} • {$oTag}",
            'callback_data' => 'adm_prem_view_' . $r['id'],
            'style'         => $r['status'] === 'completed' ? 'success' : ($r['status'] === 'pending' ? 'primary' : 'danger'),
        ]];
    }
    $rows[] = [
        ['text' => '🔙 پنل مدیریت کل', 'callback_data' => 'admin_panel', 'style' => 'primary'],
        ['text' => '🏠 صفحه اصلی', 'callback_data' => 'back_home', 'style' => 'primary'],
    ];
    return ['text' => $txt, 'kb' => ['inline_keyboard' => $rows]];
}

function render_admin_premium_token_detail(int $reqId, ?string $notice = null): array
{
    $stmt = db()->prepare(
        "SELECT p.*, u.username AS owner_uname, u.first_name AS owner_fname
         FROM premium_bot_requests p
         LEFT JOIN users u ON u.id = p.user_id
         WHERE p.id = ? LIMIT 1"
    );
    $stmt->execute([$reqId]);
    $r = $stmt->fetch();
    if (!$r) {
        return render_admin_premium_tokens_list('❌ موردی یافت نشد.');
    }

    $stLabel = match ((string) $r['status']) {
        'completed' => '🟢 فعال (ارسال‌شده)',
        'pending'   => '🟡 در انتظار توکن',
        'disabled'  => '⏸ غیرفعال‌شده',
        default     => '❌ ردشده',
    };
    $oTag = !empty($r['owner_uname']) ? '@' . h((string) $r['owner_uname']) : h((string) ($r['owner_fname'] ?: 'کاربر'));
    $tokShow = !empty($r['bot_token']) ? '<code>' . h((string) $r['bot_token']) . '</code>' : '<i>ثبت نشده</i>';

    $prefix = $notice ? "{$notice}\n━━━━━━━━━━━━━━━━━━━━\n\n" : '';
    $txt = $prefix
        . "👑 <b>مدیریت توکن پریمیوم #{$reqId}</b>\n"
        . "━━━━━━━━━━━━━━━━━━━━\n"
        . "🤖 آیدی ربات: <b>@" . h((string) $r['requested_username']) . "</b>\n"
        . "👤 کاربر: {$oTag} (<code>{$r['user_id']}</code>)\n"
        . "📌 وضعیت: <b>{$stLabel}</b>\n"
        . "🔑 توکن: {$tokShow}\n"
        . "📅 تاریخ: <code>{$r['created_at']}</code>";

    $rows = [];
    if (!empty($r['bot_token'])) {
        $rows[] = [['text' => '📋 کپی توکن', 'copy_text' => ['text' => (string) $r['bot_token']], 'style' => 'primary']];
        $isDis = $r['status'] === 'disabled';
        $rows[] = [
            ['text' => $isDis ? '▶️ فعال‌سازی مجدد توکن' : '⏸ غیرفعال کردن توکن', 'callback_data' => "adm_prem_toggle_{$reqId}", 'style' => $isDis ? 'success' : 'danger'],
            ['text' => '🔑 تغییر توکن', 'callback_data' => "adm_prem_send_{$reqId}", 'style' => 'primary'],
        ];
    } else {
        $rows[] = [
            ['text' => '🔑 ثبت و ارسال توکن', 'callback_data' => "adm_prem_send_{$reqId}", 'style' => 'success'],
            ['text' => '❌ رد درخواست', 'callback_data' => "adm_prem_reject_{$reqId}", 'style' => 'danger'],
        ];
    }
    $rows[] = [['text' => '🗑 حذف کامل توکن و رکورد', 'callback_data' => "adm_prem_del_{$reqId}", 'style' => 'danger']];
    $rows[] = [
        ['text' => '🔙 لیست توکن‌ها', 'callback_data' => 'adm_prem_list', 'style' => 'primary'],
        ['text' => '👑 پنل مدیریت کل', 'callback_data' => 'admin_panel', 'style' => 'primary'],
    ];
    return ['text' => $txt, 'kb' => ['inline_keyboard' => $rows]];
}

// ─────────────────────────────────────────────────────────────
// Reseller Panel (kashinet-panel) Renderers
// ─────────────────────────────────────────────────────────────

function render_reseller_hub(array $user, ?string $notice = null): array
{
    $uid   = (int) $user['id'];
    $plans = db()->query('SELECT * FROM reseller_plans WHERE is_active = 1 ORDER BY sort_order ASC, price_toman ASC')->fetchAll();

    $myStmt = db()->prepare("SELECT rp.*, p.title AS plan_title FROM reseller_panels rp LEFT JOIN reseller_plans p ON p.id = rp.plan_id WHERE rp.owner_id = ? AND rp.status != 'deleted' ORDER BY rp.id DESC");
    $myStmt->execute([$uid]);
    $myPanels = $myStmt->fetchAll();

    $prefix = $notice ? "{$notice}\n━━━━━━━━━━━━━━━━━━━━\n\n" : '';
    $txt = $prefix
        . "🖥 <b>فروش و مدیریت پنل نمایندگی اختصاصی</b>\n"
        . "━━━━━━━━━━━━━━━━━━━━\n\n"
        . "<blockquote>🚀 <b>پنل اختصاصی نمایندگی با تحویل آنی!</b>\n"
        . "• دریافت فوری <b>لینک ورود + نام کاربری + رمز عبور</b>\n"
        . "• مدیریت مستقل کاربران و مشاهده مصرف لحظه‌ای\n"
        . "• امکان تمدید خودکار، ارتقای پلن و همگام‌سازی اینباندها</blockquote>\n\n"
        . "💳 موجودی کیف پول شما: <code>" . fmt_toman((int) $user['balance']) . "</code>\n"
        . "🖥 پنل‌های فعال شما: <b>" . count($myPanels) . " عدد</b>\n\n";

    $rows = [];
    if (!empty($myPanels)) {
        $txt .= "👇 <b>پنل‌های من</b> (برای مشاهده مشخصات ورود و مدیریت کلیک کنید):\n";
        foreach ($myPanels as $mp) {
            $stIcon = $mp['status'] === 'active' ? '🟢' : ($mp['status'] === 'expired' ? '🔴' : '🟡');
            $pTitle = $mp['plan_title'] ?: 'پنل نمایندگی';
            $rows[] = [[
                'text'          => "{$stIcon} {$mp['username']} ({$pTitle})",
                'callback_data' => 'reseller_my_' . $mp['id'],
                'style'         => $mp['status'] === 'active' ? 'primary' : 'danger',
            ]];
        }
        $txt .= "\n";
    }

    $rpEnabled = setting_get('reseller_panel_enabled', '1') === '1';
    if (!$rpEnabled) {
        $txt .= "🔴 <i>فروش پنل نمایندگی جدید موقتاً توسط مدیریت غیرفعال است.</i>";
    } elseif (!reseller_is_configured() || empty($plans)) {
        $txt .= "ℹ️ <i>در حال حاضر پلن فعالی برای خرید پنل نمایندگی ثبت نشده است.</i>";
    } else {
        $txt .= "🛒 <b>پلن‌های خرید پنل جدید:</b>";
        foreach ($plans as $pl) {
            $rows[] = [[
                'text'          => "💎 {$pl['title']} • " . ((int) ($pl['traffic_gb'] ?? 0) > 0 ? $pl['traffic_gb'] . ' گیگ' : 'نامحدود') . " • " . fmt_toman((int) $pl['price_toman']) . " ({$pl['duration_days']} روز)",
                'callback_data' => 'reseller_plan_' . $pl['id'],
                'style'         => 'success',
            ]];
        }
    }

    $rows[] = [
        ['text' => '💳 شارژ کیف پول', 'callback_data' => 'wallet_charge', 'style' => 'success'],
        ['text' => '🏠 صفحه اصلی', 'callback_data' => 'back_home', 'style' => 'primary'],
    ];

    return ['text' => $txt, 'kb' => ['inline_keyboard' => $rows]];
}

function render_reseller_panel_detail(array $panel, ?string $notice = null, bool $isAdminView = false, bool $fetchRemote = true): array
{
    $pId      = (int) $panel['id'];
    $remoteId = (int) ($panel['remote_admin_id'] ?? 0);
    $stLabel  = $panel['status'] === 'active' ? '🟢 فعال' : ($panel['status'] === 'expired' ? '🔴 منقضی' : '🟡 متوقف');
    $dLeft    = days_left((string) $panel['expires_at']);

    $plStmt = db()->prepare('SELECT * FROM reseller_plans WHERE id = ? LIMIT 1');
    $plStmt->execute([(int) $panel['plan_id']]);
    $plan = $plStmt->fetch();
    $planTitle = $plan ? (string) $plan['title'] : 'پنل نمایندگی';

    $usageLine = '';
    if ($fetchRemote && $remoteId > 0 && reseller_is_configured()) {
        $info = reseller_get_remote_info($remoteId);
        if (!empty($info['ok']) && is_array($info['data'] ?? null)) {
            $obj = $info['data']['obj'] ?? $info['data']['data'] ?? $info['data']['admin'] ?? $info['data'];
            if (is_array($obj)) {
                $usedBytes  = (float) ($obj['usedBytes'] ?? $obj['used_traffic'] ?? $obj['total_used'] ?? $obj['usage'] ?? (($obj['up'] ?? 0) + ($obj['down'] ?? 0)));
                $limitBytes = (float) ($obj['dataLimit'] ?? $obj['traffic_limit'] ?? $obj['max_traffic'] ?? $obj['total'] ?? 0);
                $userCount  = $obj['totalUsers'] ?? $obj['users_count'] ?? $obj['user_count'] ?? $obj['active_users'] ?? null;
                $maxUsers   = $obj['max_users'] ?? $obj['user_limit'] ?? null;

                $usageLine .= "📊 مصرف کل: <code>" . reseller_format_bytes($usedBytes) . "</code>";
                if ($limitBytes > 0) {
                    $usageLine .= " از <code>" . reseller_format_bytes($limitBytes) . "</code>";
                }
                $usageLine .= "\n";
                if ($userCount !== null) {
                    $usageLine .= "👥 تعداد کاربران ساخته‌شده: <b>{$userCount}</b>" . ($maxUsers ? " / {$maxUsers}" : '') . "\n";
                }
            }
        }
    }

    $prefix = $notice ? "{$notice}\n━━━━━━━━━━━━━━━━━━━━\n\n" : '';
    $txt = $prefix
        . "🖥 <b>مدیریت پنل نمایندگی: <code>" . h((string) $panel['username']) . "</code></b>\n"
        . "━━━━━━━━━━━━━━━━━━━━\n"
        . "📦 پلن فعلی: <b>" . h($planTitle) . "</b>\n"
        . "📌 وضعیت: <b>{$stLabel}</b>\n"
        . "⏳ اعتبار: <b>{$dLeft} روز</b> (تا <code>{$panel['expires_at']}</code>)\n"
        . $usageLine . "\n"
        . "🔗 <b>لینک ورود به پنل:</b>\n<code>" . h((string) $panel['login_url']) . "</code>\n"
        . "👤 <b>نام کاربری:</b> <code>" . h((string) $panel['username']) . "</code>\n"
        . "🔑 <b>رمز عبور:</b> <code>" . h((string) $panel['password']) . "</code>";

    $rows = [
        [
            ['text' => '📋 کپی نام کاربری', 'copy_text' => ['text' => (string) $panel['username']], 'style' => 'primary'],
            ['text' => '🔑 کپی رمز عبور', 'copy_text' => ['text' => (string) $panel['password']], 'style' => 'primary'],
        ],
    ];

    if (!empty($panel['login_url']) && str_starts_with((string) $panel['login_url'], 'http')) {
        $rows[] = [['text' => '🌐 ورود مستقیم به پنل', 'url' => (string) $panel['login_url'], 'style' => 'success']];
    }

    if ($isAdminView) {
        $isAct = $panel['status'] === 'active';
        $rows[] = [
            ['text' => '➕ ۳۰ روز اعتبار', 'callback_data' => "adm_rp_days_{$pId}_30", 'style' => 'success'],
            ['text' => '➖ ۷ روز اعتبار', 'callback_data' => "adm_rp_days_{$pId}_-7", 'style' => 'danger'],
        ];
        $rows[] = [
            ['text' => $isAct ? '⏸ قطع پنل و کاربران' : '▶️ وصل پنل و کاربران', 'callback_data' => "adm_rp_toggle_{$pId}", 'style' => $isAct ? 'danger' : 'success'],
            ['text' => '✉️ پیام به مالک', 'callback_data' => "adm_dm_pick_{$panel['owner_id']}", 'style' => 'primary'],
        ];
        $rows[] = [
            ['text' => '⚡ همگام‌سازی اینباندها', 'callback_data' => "adm_rp_sync_{$pId}", 'style' => 'primary'],
            ['text' => '🗑 حذف پنل', 'callback_data' => "adm_rp_del_ask_{$pId}", 'style' => 'danger'],
        ];
        $rows[] = [
            ['text' => '🔙 پنل‌های فروخته‌شده', 'callback_data' => 'adm_rp_sold', 'style' => 'primary'],
            ['text' => '👑 پنل مدیریت کل', 'callback_data' => 'admin_panel', 'style' => 'primary'],
        ];
    } else {
        $rows[] = [
            ['text' => '🔄 تمدید اشتراک پنل', 'callback_data' => "reseller_renew_{$pId}", 'style' => 'success'],
            ['text' => '⬆️ تغییر / ارتقای پلن', 'callback_data' => "reseller_upg_{$pId}", 'style' => 'primary'],
        ];
        $rows[] = [
            ['text' => '⚡ همگام‌سازی اینباندها', 'callback_data' => "reseller_sync_{$pId}", 'style' => 'primary'],
            ['text' => '🔄 بروزرسانی آمار مصرف', 'callback_data' => "reseller_my_{$pId}", 'style' => 'primary'],
        ];
        $rows[] = [
            ['text' => '🗑 حذف پنل', 'callback_data' => "reseller_del_ask_{$pId}", 'style' => 'danger'],
        ];
        $rows[] = [
            ['text' => '🔙 پنل‌های من', 'callback_data' => 'reseller_hub', 'style' => 'primary'],
            ['text' => '🏠 صفحه اصلی', 'callback_data' => 'back_home', 'style' => 'primary'],
        ];
    }

    return ['text' => $txt, 'kb' => ['inline_keyboard' => $rows]];
}

function render_admin_reseller_hub(?string $notice = null): array
{
    $rpEnabled = setting_get('reseller_panel_enabled', '1') === '1';
    $url       = reseller_panel_base_url();
    $usr       = reseller_panel_username();
    $pwdSet    = reseller_panel_password() !== '';
    $pCnt      = (int) db()->query('SELECT COUNT(*) FROM reseller_plans WHERE is_active = 1')->fetchColumn();
    $sAct      = (int) db()->query("SELECT COUNT(*) FROM reseller_panels WHERE status = 'active'")->fetchColumn();
    $sTot      = (int) db()->query("SELECT COUNT(*) FROM reseller_panels WHERE status != 'deleted'")->fetchColumn();

    $prefix = $notice ? "{$notice}\n━━━━━━━━━━━━━━━━━━━━\n\n" : '';
    $txt = $prefix
        . "🖥 <b>مدیریت فروش پنل نمایندگی (kashinet-panel)</b>\n"
        . "━━━━━━━━━━━━━━━━━━━━\n"
        . "⚡ وضعیت فروش پنل در ربات: " . ($rpEnabled ? '<b>🟢 فعال</b>' : '<b>🔴 غیرفعال</b>') . "\n"
        . "🌐 آدرس پنل: <code>" . ($url !== '' ? h($url) : 'تنظیم نشده') . "</code>\n"
        . "👤 نام کاربری پنل: <code>" . ($usr !== '' ? h($usr) : 'تنظیم نشده') . "</code>\n"
        . "🔑 رمز عبور: <b>" . ($pwdSet ? 'تنظیم شده ✅' : 'تنظیم نشده ❌') . "</b>\n"
        . "📦 پلن‌های فعال: <b>{$pCnt}</b>\n"
        . "🖥 پنل‌های فروخته‌شده: <b>{$sTot}</b> (🟢 فعال: <b>{$sAct}</b>)";

    $kb = [
        'inline_keyboard' => [
            [
                $rpEnabled
                    ? ['text' => '🔴 غیرفعال کردن بخش فروش پنل', 'callback_data' => 'adm_rp_toggle_feature', 'style' => 'danger']
                    : ['text' => '🟢 فعال کردن بخش فروش پنل', 'callback_data' => 'adm_rp_toggle_feature', 'style' => 'success'],
            ],
            [
                ['text' => '🌐 تنظیم آدرس پنل (URL)', 'callback_data' => 'adm_rp_set_url', 'style' => 'primary'],
                ['text' => '👤 تنظیم یوزر و رمز پنل', 'callback_data' => 'adm_rp_set_creds', 'style' => 'primary'],
            ],
            [
                ['text' => '🧪 تست اتصال و لاگین پنل', 'callback_data' => 'adm_rp_test', 'style' => 'success'],
            ],
            [
                ['text' => '📦 مدیریت پلن‌ها (Admin Roles)', 'callback_data' => 'adm_rp_plans', 'style' => 'success'],
                ['text' => '📋 پنل‌های فروخته‌شده', 'callback_data' => 'adm_rp_sold', 'style' => 'primary'],
            ],
            [
                ['text' => '🔙 پنل مدیریت کل', 'callback_data' => 'admin_panel', 'style' => 'primary'],
                ['text' => '🏠 صفحه اصلی', 'callback_data' => 'back_home', 'style' => 'primary'],
            ],
        ],
    ];
    return ['text' => $txt, 'kb' => $kb];
}

function render_admin_reseller_plans(?string $notice = null): array
{
    $plans = db()->query('SELECT * FROM reseller_plans ORDER BY sort_order ASC, id ASC')->fetchAll();
    $prefix = $notice ? "{$notice}\n━━━━━━━━━━━━━━━━━━━━\n\n" : '';
    $txt = $prefix
        . "📦 <b>مدیریت پلن‌های پنل نمایندگی (Admin Roles)</b>\n"
        . "━━━━━━━━━━━━━━━━━━━━\n";

    $rows = [];
    if (empty($plans)) {
        $txt .= "هنوز هیچ پلنی تعریف نشده است. روی «➕ افزودن پلن جدید» بزنید.";
    } else {
        foreach ($plans as $pl) {
            $st = (int) $pl['is_active'] === 1 ? '🟢' : '🔴';
            $txt .= "{$st} <b>" . h((string) $pl['title']) . "</b> — " . ((int) ($pl['traffic_gb'] ?? 0) > 0 ? $pl['traffic_gb'] . ' گیگ' : 'نامحدود') . " | Role <code>{$pl['role_id']}</code> | <code>" . fmt_toman((int) $pl['price_toman']) . "</code> | {$pl['duration_days']} روز\n";
            $rows[] = [
                ['text' => "✏️ {$st} {$pl['title']} (Role #{$pl['role_id']})", 'callback_data' => 'adm_rp_plan_view_' . $pl['id'], 'style' => (int) $pl['is_active'] === 1 ? 'success' : 'primary'],
                ['text' => '🗑 حذف', 'callback_data' => 'adm_rp_plan_del_' . $pl['id'], 'style' => 'danger'],
            ];
        }
    }

    $rows[] = [['text' => '➕ افزودن پلن جدید', 'callback_data' => 'adm_rp_plan_add', 'style' => 'success']];
    $rows[] = [
        ['text' => '🔙 تنظیمات فروش پنل', 'callback_data' => 'adm_reseller_hub', 'style' => 'primary'],
        ['text' => '👑 پنل مدیریت کل', 'callback_data' => 'admin_panel', 'style' => 'primary'],
    ];
    return ['text' => $txt, 'kb' => ['inline_keyboard' => $rows]];
}

function render_admin_reseller_plan_detail(int $planId, ?string $notice = null): array
{
    $st = db()->prepare('SELECT * FROM reseller_plans WHERE id = ? LIMIT 1');
    $st->execute([$planId]);
    $pl = $st->fetch();
    if (!$pl) {
        return render_admin_reseller_plans('❌ پلن مورد نظر یافت نشد.');
    }

    $active = (int) $pl['is_active'] === 1;
    $gbTxt  = (int) ($pl['traffic_gb'] ?? 0) > 0 ? $pl['traffic_gb'] . ' گیگ' : 'نامحدود';
    $desc   = trim((string) ($pl['description'] ?? ''));
    $prefix = $notice ? "{$notice}\n━━━━━━━━━━━━━━━━━━━━\n\n" : '';

    $txt = $prefix
        . "✏️ <b>ویرایش پلن نمایندگی</b>\n"
        . "━━━━━━━━━━━━━━━━━━━━\n"
        . "🏷 نام پلن: <b>" . h((string) $pl['title']) . "</b>\n"
        . "📊 حجم: <b>{$gbTxt}</b>\n"
        . "💰 قیمت: <code>" . fmt_toman((int) $pl['price_toman']) . "</code>\n"
        . "⏳ مدت اعتبار: <b>{$pl['duration_days']} روز</b>\n"
        . "🛡 Role ID پنل: <code>{$pl['role_id']}</code>\n"
        . "📌 وضعیت: " . ($active ? '🟢 <b>فعال</b>' : '🔴 <b>غیرفعال</b>') . "\n"
        . "📝 توضیحات: " . ($desc !== '' ? h($desc) : '<i>ثبت نشده</i>') . "\n\n"
        . "👇 بخشی را که می‌خواهید تغییر دهید انتخاب کنید:";

    $kb = [
        'inline_keyboard' => [
            [
                ['text' => '🏷 ویرایش نام', 'callback_data' => "adm_rp_pe_title_{$planId}", 'style' => 'primary'],
                ['text' => '📊 ویرایش حجم (گیگ)', 'callback_data' => "adm_rp_pe_gb_{$planId}", 'style' => 'primary'],
            ],
            [
                ['text' => '💰 ویرایش قیمت', 'callback_data' => "adm_rp_pe_price_{$planId}", 'style' => 'success'],
                ['text' => '⏳ ویرایش مدت (روز)', 'callback_data' => "adm_rp_pe_days_{$planId}", 'style' => 'primary'],
            ],
            [
                ['text' => '🛡 ویرایش Role ID', 'callback_data' => "adm_rp_pe_role_{$planId}", 'style' => 'primary'],
                ['text' => '📝 ویرایش توضیحات', 'callback_data' => "adm_rp_pe_desc_{$planId}", 'style' => 'primary'],
            ],
            [
                ['text' => $active ? '🔴 غیرفعال کردن' : '🟢 فعال کردن', 'callback_data' => "adm_rp_plan_toggle_{$planId}", 'style' => $active ? 'danger' : 'success'],
                ['text' => '🗑 حذف پلن', 'callback_data' => "adm_rp_plan_del_{$planId}", 'style' => 'danger'],
            ],
            [
                ['text' => '🔙 لیست پلن‌ها', 'callback_data' => 'adm_rp_plans', 'style' => 'primary'],
            ],
        ],
    ];
    return ['text' => $txt, 'kb' => $kb];
}

function render_admin_reseller_sold(?string $notice = null): array
{
    $panels = db()->query(
        "SELECT rp.*, u.username AS owner_uname
         FROM reseller_panels rp
         LEFT JOIN users u ON u.id = rp.owner_id
         WHERE rp.status != 'deleted'
         ORDER BY rp.id DESC LIMIT 30"
    )->fetchAll();

    $prefix = $notice ? "{$notice}\n━━━━━━━━━━━━━━━━━━━━\n\n" : '';
    $txt = $prefix . "📋 <b>لیست پنل‌های نمایندگی فروخته‌شده</b> (" . count($panels) . " مورد)\n━━━━━━━━━━━━━━━━━━━━\nروی هر پنل بزنید تا مدیریت کنید 👇";

    $rows = [];
    foreach ($panels as $p) {
        $st = $p['status'] === 'active' ? '🟢' : ($p['status'] === 'expired' ? '🔴' : '🟡');
        $oTag = !empty($p['owner_uname']) ? '@' . $p['owner_uname'] : $p['owner_id'];
        $rows[] = [
            [
                'text'          => "{$st} {$p['username']} • {$oTag}",
                'callback_data' => 'adm_rp_panel_' . $p['id'],
                'style'         => $p['status'] === 'active' ? 'success' : 'danger',
            ],
            $p['status'] === 'active'
                ? ['text' => '⏸ قطع', 'callback_data' => 'adm_rp_qtoggle_' . $p['id'], 'style' => 'danger']
                : ['text' => '▶️ وصل', 'callback_data' => 'adm_rp_qtoggle_' . $p['id'], 'style' => 'success'],
            ['text' => '🗑 حذف', 'callback_data' => 'adm_rp_del_ask_' . $p['id'], 'style' => 'danger'],
        ];
    }

    $rows[] = [
        ['text' => '🔙 تنظیمات فروش پنل', 'callback_data' => 'adm_reseller_hub', 'style' => 'primary'],
        ['text' => '👑 پنل مدیریت کل', 'callback_data' => 'admin_panel', 'style' => 'primary'],
    ];
    return ['text' => $txt, 'kb' => ['inline_keyboard' => $rows]];
}

function send_main_menu(int $chatId, array $user, bool $isAdmin, bool $clearReplyKb = false): void
{
    user_set_step((int) $user['id'], 'none');
    if ($clearReplyKb) {
        $rm = tg_send($chatId, '✨', ['remove_keyboard' => true]);
        if (!empty($rm['result']['message_id'])) {
            tg_call('deleteMessage', ['chat_id' => $chatId, 'message_id' => (int) $rm['result']['message_id']]);
        }
    }
    $home = render_home_inline($user, $isAdmin);
    tg_send($chatId, $home['text'], $home['kb']);
}

function render_bot_detail(array $bot): array
{
    $statusMap = [
        'active'    => '🟢 فعال',
        'suspended' => '🟡 متوقف‌شده',
        'expired'   => '🔴 منقضی‌شده (نیاز به تمدید)',
    ];
    $stLabel   = $statusMap[$bot['status']] ?? $bot['status'];
    $daysLeft  = days_left((string) $bot['expires_at']);
    $autoRenew = (int) $bot['auto_renew'] === 1 ? '✅ روشن' : '❌ خاموش';
    $autoBk    = (int) $bot['auto_backup_enabled'] === 1 ? "✅ هر {$bot['auto_backup_hours']} ساعت" : '❌ خاموش';
    $lastBk    = $bot['last_backup_at'] ? date('Y-m-d H:i', strtotime((string) $bot['last_backup_at'])) : 'هنوز گرفته نشده';
    $monthly   = get_bot_monthly_price((int) $bot['id'], (string) ($bot['bot_type'] ?? 'vpn'));
    $tpLabel   = (($bot['bot_type'] ?? 'vpn') === 'shop') ? '🛒 فروشگاهی' : '🛡 فروش VPN';

    $text = "🤖 <b>مدیریت ربات @{$bot['bot_username']}</b>\n"
        . "━━━━━━━━━━━━━━━━━━━━\n"
        . "📦 نوع ربات: <b>{$tpLabel}</b>\n"
        . "📌 وضعیت: <b>{$stLabel}</b>\n"
        . "⏳ اعتبار اشتراک: <b>{$daysLeft} روز</b> (تا <code>{$bot['expires_at']}</code>)\n"
        . "🔁 تمدید خودکار از کیف پول: <b>{$autoRenew}</b>\n"
        . "━━━━━━━━━━━━━━━━━━━━\n"
        . "⚡ <b>سیستم تایید خودکار پیامک بانک:</b>\n"
        . "📊 سقف باقی‌مانده: <code>" . fmt_toman((int) $bot['quota_remaining']) . "</code>\n"
        . "📈 کل حجم تاییدشده: <code>" . fmt_toman((int) $bot['quota_used_total']) . "</code> ({$bot['auto_verify_count']} فاکتور)\n"
        . "━━━━━━━━━━━━━━━━━━━━\n"
        . "🗄 بکاپ خودکار: <b>{$autoBk}</b>\n"
        . "🕒 آخرین بکاپ: <code>{$lastBk}</code>";

    $id = (int) $bot['id'];
    $togglePower = $bot['status'] === 'active'
        ? ['text' => '⏸ توقف موقت', 'callback_data' => "bot_pause_{$id}"]
        : ['text' => '▶️ فعال‌سازی مجدد', 'callback_data' => "bot_resume_{$id}"];

    $kb = [
        'inline_keyboard' => [
            [['text' => '📦 خرید بسته سقف تایید خودکار', 'callback_data' => "bot_quota_{$id}", 'style' => 'primary']],
            [['text' => '🔄 تمدید اشتراک ۱ ماهه (' . fmt_toman($monthly) . ')', 'callback_data' => "bot_renew_{$id}", 'style' => 'success']],
            [
                ['text' => '🗄 بکاپ فوری الان', 'callback_data' => "bot_backup_now_{$id}"],
                ['text' => '📥 ایمپورت بکاپ (میرزا/خشی)', 'callback_data' => "bot_import_{$id}", 'style' => 'primary'],
            ],
            [
                ['text' => '⏰ تنظیمات بکاپ خودکار', 'callback_data' => "bot_backup_cfg_{$id}"],
                ['text' => '🔁 تمدید خودکار: ' . ((int) $bot['auto_renew'] === 1 ? 'روشن' : 'خاموش'), 'callback_data' => "bot_autorenew_{$id}"],
            ],
            [
                ['text' => '🔗 لینک وب‌هوک SMS و مینی‌اپ', 'callback_data' => "bot_links_{$id}", 'style' => 'primary'],
            ],
            ...(($bot['bot_type'] ?? 'vpn') === 'vpn' ? [[
                ['text' => '🌐 پنل وب مدیریت / تغییر رمز', 'callback_data' => "bot_webpanel_{$id}", 'style' => 'success'],
            ]] : []),
            [
                ['text' => '🔑 تغییر توکن', 'callback_data' => "bot_chtoken_{$id}"],
                $togglePower,
            ],
            [
                ['text' => '🗑 حذف کامل ربات', 'callback_data' => "bot_del_ask_{$id}", 'style' => 'danger'],
                ['text' => '🔙 لیست ربات‌ها', 'callback_data' => 'my_bots'],
            ],
            [
                ['text' => '🏠 بازگشت به صفحه اصلی', 'callback_data' => 'back_home'],
            ],
        ],
    ];

    return ['text' => $text, 'kb' => $kb];
}

function render_macrodroid_guide(string $smsUrl, string $botLabel, bool $includeMultiWebhookNote = false): string
{
    $jsonBody = '{"text": "[sms_message]"}';

    $guide = "📖 <b>آموزش کامل و مرحله‌به‌مرحله اتصال وب‌هوک با MacroDroid</b>\n"
        . "🤖 ربات: <b>{$botLabel}</b>\n"
        . "━━━━━━━━━━━━━━━━━━━━\n\n"
        . "1️⃣ <b>نصب برنامه:</b>\n"
        . "اپلیکیشن <b>MacroDroid</b> را روی گوشی اندرویدی متصل به سیم‌کارت بانکی خود نصب و باز کنید.\n\n"
        . "2️⃣ <b>ساخت ماکروی جدید:</b>\n"
        . "روی دکمه <b>Add Macro (افزودن ماکرو)</b> بزنید.\n\n"
        . "3️⃣ <b>تنظیم بخش Triggers (قرمز — دریافت پیامک):</b>\n"
        . "▫️ روی <b>+</b> بزنید و مسیر زیر را انتخاب کنید:\n"
        . "<code>Call/SMS</code> ⬅️ <code>SMS Received</code>\n"
        . "▫️ گزینه <b>Select Contact / Any Number</b> را بزنید (پیشنهاد: <code>Any Number</code> و در بخش Text Content کلمه <code>واریز</code> یا <code>Any</code> را بگذارید).\n\n"
        . "4️⃣ <b>تنظیم بخش Actions (آبی — ارسال به وب‌هوک):</b>\n"
        . "▫️ روی <b>+</b> بزنید و مسیر زیر را انتخاب کنید:\n"
        . "<code>Web Interactions</code> ⬅️ <code>HTTP Request</code>\n"
        . "▫️ متد (Request Method) را روی <b>POST</b> بگذارید.\n"
        . "▫️ در کادر <b>URL</b> لینک اختصاصی زیر را قرار دهید:\n"
        . "<code>{$smsUrl}</code>\n\n"
        . "5️⃣ <b>تنظیم بدنه پیام (Content Body):</b>\n"
        . "▫️ تب <b>Content Body</b> را باز کنید.\n"
        . "▫️ گزینه <b>Content Type</b> را روی <code>application/json</code> بگذارید.\n"
        . "▫️ در کادر <b>Text</b> دقیقاً عبارت زیر را وارد کنید:\n"
        . "<code>{$jsonBody}</code>\n\n"
        . "6️⃣ <b>ذخیره و فعال‌سازی:</b>\n"
        . "یک نام دلخواه (مثلاً <code>KashiBot SMS</code>) برای ماکرو بگذارید و آن را ذخیره کنید.\n\n"
        . "<blockquote>💡 <b>نکات مهم برای عملکرد ۲۴ ساعته:</b>\n"
        . "• اینترنت گوشی باید همیشه روشن باشد.\n"
        . "• در تنظیمات گوشی، گزینه <b>Battery Optimization</b> را برای MacroDroid روی <b>Unrestricted (بدون محدودیت)</b> بگذارید تا در پس‌زمینه بسته نشود.\n"
        . "• از دکمه‌های زیر می‌توانید لینک وب‌هوک و کد JSON را با یک لمس کپی کنید.</blockquote>";

    if ($includeMultiWebhookNote) {
        $guide .= "\n\n<blockquote>🔀 <b>استفاده همزمان کنار ربات اصلی خشی نت:</b>\n"
            . "اگر الان یک ماکرو برای ربات اصلی خشی نت دارید، کافی است داخل <b>همان ماکرو</b> یک Action دوم (<code>HTTP Request</code>) با لینک بالا اضافه کنید و تیک <b>Block next actions until complete</b> را بردارید تا هر دو وب‌هوک همزمان و بدون تداخل کار کنند.</blockquote>";
    }

    return $guide;
}

function render_iphone_shortcuts_guide(string $smsUrl, string $botLabel, bool $includeMultiWebhookNote = false): string
{
    $guide = "🍎 <b>آموزش کامل و مرحله‌به‌مرحله اتصال وب‌هوک با آیفون (Shortcuts)</b>\n"
        . "🤖 ربات: <b>{$botLabel}</b>\n"
        . "━━━━━━━━━━━━━━━━━━━━\n\n"
        . "1️⃣ <b>باز کردن برنامه Shortcuts:</b>\n"
        . "اپلیکیشن پیش‌فرض <b>Shortcuts</b> آیفون را باز کنید و به تب پایین <b>Automation (اتوماسیون)</b> بروید.\n\n"
        . "2️⃣ <b>ساخت اتوماسیون پیامک:</b>\n"
        . "▫️ روی <b>+</b> (گوشه بالا) بزنید و گزینه <b>Message</b> را انتخاب کنید.\n"
        . "▫️ در کادر <b>Message Contains</b> کلمه <code>واریز</code> را بنویسید (یا در بخش <b>Sender</b> شماره سرشماره بانک خود را انتخاب کنید).\n"
        . "▫️ گزینه <b>Run Immediately</b> را فعال کنید (و <b>Notify When Run</b> را خاموش کنید).\n"
        . "▫️ روی <b>Next</b> و سپس <b>New Blank Automation</b> بزنید.\n\n"
        . "3️⃣ <b>افزودن اکشن ارسال به وب‌هوک:</b>\n"
        . "▫️ روی <b>Add Action</b> بزنید و عبارت <code>Get Contents of URL</code> را جستجو و انتخاب کنید.\n\n"
        . "4️⃣ <b>تنظیم لینک وب‌هوک اختصاصی:</b>\n"
        . "▫️ روی کلمه <b>URL</b> بزنید و لینک اختصاصی زیر را جای‌گذاری کنید:\n"
        . "<code>{$smsUrl}</code>\n\n"
        . "5️⃣ <b>تنظیم متد و بدنه JSON:</b>\n"
        . "▫️ روی فلش کوچک کنار URL بزنید تا گزینه‌ها باز شود:\n"
        . "▫️ گزینه <b>Method</b> را روی <b>POST</b> بگذارید.\n"
        . "▫️ گزینه <b>Request Body</b> را روی <b>JSON</b> بگذارید.\n"
        . "▫️ روی <b>Add new field</b> ⬅️ <b>Text</b> بزنید:\n"
        . "   • در قسمت <b>Key</b> بنویسید: <code>text</code>\n"
        . "   • در قسمت <b>Text</b> (مقدار) از نوار بالای کیبورد متغیر <b>Shortcut Input</b> را انتخاب کنید.\n\n"
        . "6️⃣ <b>ذخیره و اتمام:</b>\n"
        . "روی <b>Done</b> بزنید. از این لحظه هر پیامک واریزی که به آیفون شما برسد، به‌صورت کاملاً خودکار فاکتور را تایید می‌کند.\n\n"
        . "<blockquote>💡 <b>نکات مهم آیفون:</b>\n"
        . "• اجرای کاملاً خودکار (<code>Run Immediately</code>) روی <b>iOS 17 و بالاتر</b> فعال است.\n"
        . "• اگر پیامک بانک شما به جای کلمه «واریز» از علامت <code>+</code> استفاده می‌کند، یک اتوماسیون مشابه با کلمه <code>+</code> یا با انتخاب سرشماره بانک در <b>Sender</b> بسازید.\n"
        . "• از دکمه زیر می‌توانید لینک وب‌هوک را با یک لمس کپی کنید.</blockquote>";

    if ($includeMultiWebhookNote) {
        $guide .= "\n\n<blockquote>🔀 <b>استفاده همزمان کنار ربات اصلی خشی نت:</b>\n"
            . "کافی است داخل <b>همان اتوماسیون</b> یک اکشن <code>Get Contents of URL</code> دوم با لینک بالا و همان تنظیمات (POST / JSON / text = Shortcut Input) اضافه کنید تا هر دو ربات همزمان کار کنند.</blockquote>";
    }

    return $guide;
}

function get_owned_bot(int $botId, int $userId, bool $isAdmin): ?array
{
    $stmt = db()->prepare("SELECT * FROM child_bots WHERE id = ? AND status != 'deleted' LIMIT 1");
    $stmt->execute([$botId]);
    $bot = $stmt->fetch();
    if (!$bot) {
        return null;
    }
    if ((int) $bot['owner_id'] !== $userId && !$isAdmin) {
        return null;
    }
    return $bot;
}

function send_my_bots_list(int $chatId, int $userId, ?int $editMsgId = null): void
{
    $stmt = db()->prepare("SELECT * FROM child_bots WHERE owner_id = ? AND status != 'deleted' ORDER BY id DESC");
    $stmt->execute([$userId]);
    $bots = $stmt->fetchAll();

    if (!$bots) {
        $txt = "📱 شما هنوز هیچ رباتی نساخته‌اید.\n\nبرای راه‌اندازی ربات اختصاصی خود، از دکمه «🤖 ساخت ربات جدید» استفاده کنید.";
        $kb  = [
            'inline_keyboard' => [
                [['text' => '🤖 ساخت ربات جدید', 'callback_data' => 'start_create_bot', 'style' => 'primary']],
                [['text' => '🏠 بازگشت به صفحه اصلی', 'callback_data' => 'back_home']],
            ],
        ];
        if ($editMsgId) {
            tg_edit($chatId, $editMsgId, $txt, $kb);
        } else {
            tg_send($chatId, $txt, $kb);
        }
        return;
    }

    $rows = [];
    foreach ($bots as $b) {
        $dot = $b['status'] === 'active' ? '🟢' : ($b['status'] === 'expired' ? '🔴' : '🟡');
        $remDays = days_left((string) $b['expires_at']);
        $rows[] = [[
            'text'          => "{$dot} @{$b['bot_username']} | {$remDays} روز | سقف: " . number_format((int) $b['quota_remaining']),
            'callback_data' => 'bot_view_' . $b['id'],
        ]];
    }
    $rows[] = [['text' => '➕ ساخت ربات جدید', 'callback_data' => 'start_create_bot', 'style' => 'primary']];
    $rows[] = [['text' => '🏠 بازگشت به صفحه اصلی', 'callback_data' => 'back_home']];

    $txt = "📱 <b>ربات‌های شما (" . count($bots) . " عدد)</b>\n\nبرای مدیریت، شارژ سقف تایید خودکار، تمدید یا بکاپ روی ربات مورد نظر بزنید:";
    $kb  = ['inline_keyboard' => $rows];
    if ($editMsgId) {
        tg_edit($chatId, $editMsgId, $txt, $kb);
    } else {
        tg_send($chatId, $txt, $kb);
    }
}

function create_wallet_charge_invoice(int $chatId, int $userId, int $baseAmount, string $intentTag = '', ?int $editMsgId = null): void
{
    $minCharge = (int) setting_get('min_charge_toman', '50000');
    if ($baseAmount < $minCharge) {
        $baseAmount = $minCharge;
    }

    $cardNumber = trim(setting_get('card_number', ''));
    $cardHolder = trim(setting_get('card_holder', ''));
    if ($cardNumber === '') {
        if ($editMsgId) {
            tg_edit($chatId, $editMsgId, '⚠️ شماره کارت پرداخت هنوز توسط ادمین کل تنظیم نشده است.');
        } else {
            tg_send($chatId, '⚠️ شماره کارت پرداخت هنوز توسط ادمین کل تنظیم نشده است.');
        }
        return;
    }

    $expireMin    = max(5, (int) setting_get('sms_invoice_expire_min', '15'));
    $uniqueAmount = generate_unique_amount($baseAmount);
    $orderCode    = 'KB' . date('ymd') . strtoupper(bin2hex(random_bytes(3)));
    $expiresAt    = date('Y-m-d H:i:s', time() + ($expireMin * 60));

    $ins = db()->prepare(
        "INSERT INTO wallet_invoices (order_code, user_id, base_amount, unique_amount, method, status, note, expires_at)
         VALUES (?, ?, ?, ?, 'card_sms', 'pending', ?, ?)"
    );
    $ins->execute([$orderCode, $userId, $baseAmount, $uniqueAmount, $intentTag !== '' ? $intentTag : null, $expiresAt]);
    $invId = (int) db()->lastInsertId();

    user_set_step($userId, 'none');

    $rial = $uniqueAmount * 10;
    $txt = "💳 <b>فاکتور پرداخت و شارژ کیف پول (تایید خودکار)</b>\n"
        . "━━━━━━━━━━━━━━━━━━━━\n"
        . "🧾 کد فاکتور: <code>{$orderCode}</code>\n"
        . "💰 مبلغ شارژ کیف پول: <code>" . fmt_toman($baseAmount) . "</code>\n\n"
        . "⚠️ <b>مبلغ دقیق جهت واریز (برای تایید خودکار):</b>\n"
        . "💵 به تومان: <code>" . number_format($uniqueAmount) . "</code> تومان\n"
        . "💵 به ریال: <code>" . number_format($rial) . "</code> ریال\n\n"
        . "💳 شماره کارت:\n<code>{$cardNumber}</code>\n"
        . ($cardHolder !== '' ? "👤 به نام: <b>" . h($cardHolder) . "</b>\n" : '')
        . "⏳ مهلت پرداخت: <b>{$expireMin} دقیقه</b>\n\n"
        . "✅ پس از واریز دقیق مبلغ بالا، پرداخت شما ظرف چند ثانیه <b>به‌صورت خودکار</b> تایید شده و به بخش مورد نظر هدایت می‌شوید.\n"
        . "اگر مایل به تایید دستی هستید، روی دکمه ارسال فیش بزنید.";

    $kb = [
        'inline_keyboard' => [
            [['text' => '📋 کپی شماره کارت', 'copy_text' => ['text' => $cardNumber], 'style' => 'primary']],
            [['text' => '📸 ارسال عکس فیش (تایید دستی)', 'callback_data' => "inv_receipt_{$invId}", 'style' => 'success']],
            [
                ['text' => '❌ لغو فاکتور', 'callback_data' => "inv_cancel_{$invId}", 'style' => 'danger'],
                ['text' => '🏠 صفحه اصلی', 'callback_data' => 'back_home'],
            ],
        ],
    ];
    if ($editMsgId) {
        tg_edit($chatId, $editMsgId, $txt, $kb);
    } else {
        tg_send($chatId, $txt, $kb);
    }
}

// ─────────────────────────────────────────────────────────────
// Callback Query Router
// ─────────────────────────────────────────────────────────────
if ($callbackQuery) {
    if ($cbData === 'noop_paid') {
        tg_answer($cbId, '✅ این رسید قبلاً تایید شده و کیف پول کاربر شارژ شده است.', true);
        exit('OK');
    }
    if ($cbData === 'noop_rejected') {
        tg_answer($cbId, '❌ این رسید قبلاً رد شده است.', true);
        exit('OK');
    }
    tg_answer($cbId);

    if ($cbData === 'back_home') {
        user_set_step($fromId, 'none');
        $home = render_home_inline($user, $isAdmin);
        tg_edit($chatId, $msgId, $home['text'], $home['kb']);
        exit('OK');
    }

    if ($cbData === 'refresh_usd') {
        get_live_usd_toman(true);
        $home = render_home_inline($user, $isAdmin);
        tg_edit($chatId, $msgId, $home['text'], $home['kb']);
        exit('OK');
    }

    if ($cbData === 'features_hub') {
        $txt = "✨ <b>امکانات و قابلیت‌های ربات‌ساز KashiBuilder</b>\n"
            . "━━━━━━━━━━━━━━━━━━━━\n\n"
            . "برای مشاهده توضیحات کامل هر قابلیت، روی دکمه آن بزنید 👇";
        $kb = [
            'inline_keyboard' => [
                [
                    ['text' => '🛡 ربات فروش VPN (KashiBot)', 'callback_data' => 'feat_vpn', 'style' => 'primary'],
                    ['text' => '🛒 فروشگاه دیجیتالی (KashiShop)', 'callback_data' => 'feat_shop', 'style' => 'success'],
                ],
                [
                    ['text' => '📲 تایید خودکار پیامک بانک', 'callback_data' => 'feat_sms', 'style' => 'success'],
                    ['text' => '📱 مینی‌اپ اختصاصی شیشه‌ای', 'callback_data' => 'feat_miniapp', 'style' => 'primary'],
                ],
                [
                    ['text' => '🎨 استودیو شخصی‌سازی و ایموجی', 'callback_data' => 'feat_studio', 'style' => 'primary'],
                    ['text' => '🗄 بکاپ خودکار و ایمپورت میرزا', 'callback_data' => 'feat_backup', 'style' => 'success'],
                ],
                [
                    ['text' => '📲 اتصال تک‌کلیکی و QR Code', 'callback_data' => 'feat_onelink', 'style' => 'success'],
                    ['text' => '💳 پرداخت مستقیم و کیف پول', 'callback_data' => 'feat_wallet', 'style' => 'primary'],
                ],
                [
                    ['text' => '⚡ میزبانی اختصاصی، امنیت و آپدیت', 'callback_data' => 'feat_hosting', 'style' => 'primary'],
                ],
                [
                    ['text' => '🚀 ساخت ربات جدید', 'callback_data' => 'start_create_bot', 'style' => 'success'],
                    ['text' => '🏠 صفحه اصلی', 'callback_data' => 'back_home', 'style' => 'primary'],
                ],
            ],
        ];
        tg_edit($chatId, $msgId, $txt, $kb);
        exit('OK');
    }

    if (preg_match('/^feat_(vpn|shop|sms|miniapp|studio|backup|onelink|wallet|hosting)$/', $cbData, $fm)) {
        $details = [
            'vpn' => "🛡 <b>ربات فروش VPN اختصاصی (KashiBot)</b>\n"
                . "━━━━━━━━━━━━━━━━━━━━\n\n"
                . "• اتصال کامل به پنل‌های <b>مرزبان، ثنایی (X-UI)، هیدیفای، مرزنشین، وایرگارد و میکروتیک</b>.\n"
                . "• تحویل سرویس با <b>QR Code تمیز</b> + لینک سابسکریپشن + استخراج کانفیگ‌ها.\n"
                . "• <b>اتصال خودکار تک‌کلیکی</b> (تفکیک اندروید و آیفون) مستقیم در اپ‌های <b>Happ، Hiddify، V2Box، Streisand، v2rayNG و Shadowrocket</b>.\n"
                . "• ثبت خودکار <b>نام برند اختصاصی ربات شما</b> در پیام خوش‌آمد و مینی‌اپ.\n"
                . "• اکانت تست رایگان، تمدید هوشمند، خرید حجم اضافه، سیستم زیرمجموعه‌گیری و پنل نمایندگی.",

            'shop' => "🛒 <b>ربات فروشگاه دیجیتالی (KashiShop)</b>\n"
                . "━━━━━━━━━━━━━━━━━━━━\n\n"
                . "• فروش انواع محصولات دیجیتالی: <b>اکانت‌های پریمیوم (ایمیل + پسورد + کد 2FA)، لایسنس، گیفت‌کارت و اکانت بازی</b>.\n"
                . "• <b>انبار هوشمند و شارژ دسته‌ای:</b> ۵۰ اکانت را یک‌جا وارد کنید؛ پس از پرداخت مشتری، سیستم به‌صورت خودکار یک اکانت را با دکمه‌های کپی تک‌کلیکی تحویل می‌دهد.\n"
                . "• <b>استودیو دکمه‌های دلخواه:</b> هر دکمه متنی یا لینکی که بخواهید به صفحه اول فروشگاه اضافه کنید.\n"
                . "• کد تخفیف درصدی، کیف پول مشتریان، نمایش نرخ لحظه‌ای دلار و پیام همگانی به مشتریان.",

            'sms' => "📲 <b>تایید خودکار کارت‌به‌کارت با پیامک بانک</b>\n"
                . "━━━━━━━━━━━━━━━━━━━━\n\n"
                . "• دیگر نیازی به درگاه پرداخت یا تایید دستی تک‌تک فیش‌ها نیست!\n"
                . "• برای هر فاکتور یک <b>مبلغ یکتای تصادفی</b> تولید می‌شود و به محض رسیدن پیامک واریز بانک، فاکتور ظرف چند ثانیه <b>به‌صورت خودکار تایید و سرویس تحویل داده می‌شود</b>.\n"
                . "• سازگار کامل با <b>اندروید (MacroDroid)</b> و <b>آیفون (iPhone Shortcuts — iOS 17+)</b> به‌همراه آموزش مرحله‌به‌مرحله.\n"
                . "• لینک وب‌هوک کاملاً اختصاصی و یکتا برای هر ربات + سیستم بسته‌های سهمیه‌ای منعطف (در صورت اتمام سقف، تایید دستی فیش همچنان فعال می‌ماند).",

            'miniapp' => "📱 <b>مینی‌اپ اختصاصی شیشه‌ای (Telegram Mini App)</b>\n"
                . "━━━━━━━━━━━━━━━━━━━━\n\n"
                . "• طراحی مدرن دارک شیشه‌ای (Glassmorphism) با <b>ایموجی‌های متحرک</b> (حتی بدون نیاز به اکانت پرمیوم!).\n"
                . "• امکان <b>پرداخت مستقیم کارت‌به‌کارت و شارژ خودکار</b> درست داخل مینی‌اپ با بررسی زنده پیامک بانک.\n"
                . "• نمایش نمودار حجم مصرفی، <b>QR Code و دکمه‌های اتصال تک‌کلیکی</b>، <b>تمدید فوری</b> و <b>دریافت اکانت تست رایگان</b> در مینی‌اپ.\n"
                . "• تغییر نام برند، شعار و رنگ تم مینی‌اپ مستقیم از داخل ربات.",

            'studio' => "🎨 <b>استودیو شخصی‌سازی کامل و ایموجی پریمیوم</b>\n"
                . "━━━━━━━━━━━━━━━━━━━━\n\n"
                . "• ویرایش کامل تمام متن‌های ربات، چیدمان و ترتیب دکمه‌ها، مخفی/نمایش کردن بخش‌ها و رنگ‌بندی دکمه‌ها بدون نیاز به کدنویسی.\n"
                . "• افزودن دکمه‌های سفارشی (متنی یا لینکی) در منوی اصلی.\n"
                . "• پشتیبانی کامل از <b>ایموجی‌های متحرک پریمیوم</b> و ایمپورت خودکار پک‌ها از تلگرام (<code>t.me/addemoji/...</code>).",

            'backup' => "🗄 <b>بکاپ خودکار و ایمپورت بکاپ میرزا</b>\n"
                . "━━━━━━━━━━━━━━━━━━━━\n\n"
                . "• <b>بکاپ زمان‌بندی‌شده خودکار</b> (هر ۶، ۱۲ یا ۲۴ ساعت) و ارسال مستقیم فایل فشرده <code>.sql.gz</code> به پیوی شما + دکمه بکاپ فوری.\n"
                . "• <b>انتقال بی‌دردسر از ربات قبلی:</b> اگر قبلاً ربات <b>Mirza Pro</b> یا <b>KashiBot</b> داشتید، کافی است فایل <code>.sql</code> یا <code>.sql.gz</code> آن را ارسال کنید تا تمام کاربران و سرویس‌ها با همگام‌سازی خودکار جداول منتقل شوند.",

            'onelink' => "📲 <b>وارد کردن کانفیگ با یک کلیک (Deep-Link) و QR Code</b>\n"
                . "━━━━━━━━━━━━━━━━━━━━\n\n"
                . "• هنگام تحویل سرویس (خرید یا اکانت تست) و در بخش «سرویس‌های من»، یک <b>QR Code تمیز با پس‌زمینه سفید</b> از لینک سابسکریپشن ارسال می‌شود.\n"
                . "• با زدن دکمه <b>«📲 اتصال خودکار تک‌کلیکی»</b>، ربات ابتدا سیستم‌عامل کاربر (اندروید یا آیفون) را می‌پرسد و دکمه‌های افزودن مستقیم را نمایش می‌دهد:\n"
                . "   🤖 <b>اندروید:</b> Happ، Hiddify، v2rayNG، V2Box\n"
                . "   🍎 <b>آیفون:</b> Happ، Streisand، V2Box، Hiddify، Shadowrocket\n"
                . "• کاربر بدون نیاز به کپی کردن دستی، با یک کلیک کل اشتراک را وارد برنامه می‌کند + دکمه <b>کپی تک‌کلیکی</b> و <b>استخراج کانفیگ‌های تکی</b>.",

            'wallet' => "💳 <b>پرداخت مستقیم، کیف پول هوشمند و تخفیف</b>\n"
                . "━━━━━━━━━━━━━━━━━━━━\n\n"
                . "• مشتری هم می‌تواند از <b>کیف پول داخلی</b> خرید کند و هم مستقیم با <b>کارت‌به‌کارت هوشمند (مبلغ یکتا)</b> داخل ربات یا مینی‌اپ پرداخت کند.\n"
                . "• در مینی‌اپ، پس از صدور فاکتور، وضعیت پرداخت <b>هر ۵ ثانیه به‌صورت خودکار بررسی</b> می‌شود و به محض واریز، سرویس خودکار ساخته و تحویل داده می‌شود.\n"
                . "• دکمه‌های کپی تک‌کلیکی برای شماره کارت، مبلغ به تومان و مبلغ به ریال + کد تخفیف و سیستم زیرمجموعه‌گیری.",

            'hosting' => "⚡ <b>میزبانی اختصاصی، امنیت و آپدیت دائمی</b>\n"
                . "━━━━━━━━━━━━━━━━━━━━\n\n"
                . "• هر ربات دارای <b>دیتابیس MySQL کاملاً اختصاصی و ایزوله</b>، پوشه جداگانه و کلید امنیتی یکتاست.\n"
                . "• بدون نیاز به خرید سرور جداگانه، نصب لینوکس یا درگیری با SSL و Apache.\n"
                . "• آپدیت‌های جدید، کرون‌جاب‌های خودکار و تمدید اشتراک از کیف پول همگی به‌صورت یکپارچه مدیریت می‌شوند.",
        ];

        $kb = [
            'inline_keyboard' => [
                [['text' => '🚀 ساخت ربات جدید', 'callback_data' => 'start_create_bot', 'style' => 'success']],
                [
                    ['text' => '🔙 لیست قابلیت‌ها', 'callback_data' => 'features_hub', 'style' => 'primary'],
                    ['text' => '🏠 صفحه اصلی', 'callback_data' => 'back_home', 'style' => 'primary'],
                ],
            ],
        ];
        tg_edit($chatId, $msgId, $details[$fm[1]], $kb);
        exit('OK');
    }

    if ($cbData === 'tx_history') {
        $stmt = db()->prepare("SELECT * FROM transactions WHERE user_id = ? ORDER BY id DESC LIMIT 10");
        $stmt->execute([$fromId]);
        $txs = $stmt->fetchAll();
        if (!$txs) {
            $txt = "📊 <b>تراکنش‌های شما</b>\n━━━━━━━━━━━━━━━━━━━━\n\nهنوز هیچ تراکنشی ثبت نشده است.";
        } else {
            $lines = ["📊 <b>۱۰ تراکنش اخیر شما</b>\n━━━━━━━━━━━━━━━━━━━━\n"];
            foreach ($txs as $t) {
                $sign = (int) $t['amount'] >= 0 ? '🟢 +' : '🔴 ';
                $lines[] = "{$sign}" . fmt_toman((int) $t['amount']) . " | " . h((string) $t['description']) . "\n   🕒 <code>{$t['created_at']}</code>";
            }
            $txt = implode("\n", $lines);
        }
        $kb = [
            'inline_keyboard' => [
                [['text' => '💳 شارژ کیف پول', 'callback_data' => 'wallet_charge', 'style' => 'success']],
                [['text' => '🏠 بازگشت به صفحه اصلی', 'callback_data' => 'back_home']],
            ],
        ];
        tg_edit($chatId, $msgId, $txt, $kb);
        exit('OK');
    }

    if ($cbData === 'help_support') {
        $sup = setting_get('support_username', '');
        $monthly = (int) setting_get('monthly_price_toman', '550000');
        $msg = "🛟 <b>راهنما و پشتیبانی ربات‌ساز KashiBot</b>\n"
            . "━━━━━━━━━━━━━━━━━━━━\n\n"
            . "1️⃣ کیف پول خود را به مبلغ <code>" . fmt_toman($monthly) . "</code> شارژ کنید.\n"
            . "2️⃣ از بخش «🤖 ساخت ربات جدید» توکن BotFather خود را وارد کنید تا ربات در چند ثانیه آماده شود.\n"
            . "3️⃣ اگر قبلاً ربات <b>Mirza Pro</b> یا <b>KashiBot</b> داشتید، از دکمه «📥 ایمپورت بکاپ» داخل مدیریت ربات، فایل <code>.sql</code> یا <code>.sql.gz</code> آن را مستقیماً وارد کنید.\n"
            . "4️⃣ برای تایید خودکار کارت‌به‌کارت با پیامک بانک، بسته سقف تایید خودکار تهیه کنید و لینک وب‌هوک را در <b>MacroDroid</b> قرار دهید.\n"
            . ($sup !== '' ? "\n📩 پشتیبانی: @" . ltrim($sup, '@') : '');
        $kb = [
            'inline_keyboard' => [
                [['text' => '📦 مشاهده تعرفه بسته‌ها', 'callback_data' => 'show_tariffs', 'style' => 'primary']],
                [['text' => '🏠 بازگشت به صفحه اصلی', 'callback_data' => 'back_home']],
            ],
        ];
        tg_edit($chatId, $msgId, $msg, $kb);
        exit('OK');
    }

    if ($cbData === 'admin_panel' && $isAdmin) {
        user_set_step($fromId, 'none');
        $panel = render_admin_panel();
        tg_edit($chatId, $msgId, $panel['text'], $panel['kb']);
        exit('OK');
    }

    if ($cbData === 'my_bots') {
        send_my_bots_list($chatId, $fromId, $msgId);
        exit('OK');
    }

    if ($cbData === 'wallet_charge') {
        $monthly = (int) setting_get('monthly_price_toman', '550000');
        $txt = "💳 <b>شارژ کیف پول ربات‌ساز</b>\n\n"
            . "موجودی فعلی: <code>" . fmt_toman((int) $user['balance']) . "</code>\n"
            . "مبلغ مورد نظر برای شارژ را انتخاب کنید یا مبلغ دلخواه وارد کنید:";
        $kb = [
            'inline_keyboard' => [
                [
                    ['text' => '۱۰۰,۰۰۰ تومان', 'callback_data' => 'charge_amt_100000', 'style' => 'primary'],
                    ['text' => '۲۵۰,۰۰۰ تومان', 'callback_data' => 'charge_amt_250000', 'style' => 'primary'],
                ],
                [
                    ['text' => fmt_toman($monthly) . ' (۱ ماه ربات)', 'callback_data' => "charge_amt_{$monthly}", 'style' => 'success'],
                    ['text' => '۱,۰۰۰,۰۰۰ تومان', 'callback_data' => 'charge_amt_1000000', 'style' => 'success'],
                ],
                [['text' => '✏️ وارد کردن مبلغ دلخواه', 'callback_data' => 'charge_custom']],
                [['text' => '🏠 بازگشت به صفحه اصلی', 'callback_data' => 'back_home']],
            ],
        ];
        tg_edit($chatId, $msgId, $txt, $kb);
        exit('OK');
    }

    if (preg_match('/^charge_amt_(\d+)$/', $cbData, $m)) {
        create_wallet_charge_invoice($chatId, $fromId, (int) $m[1]);
        exit('OK');
    }

    if ($cbData === 'charge_custom') {
        user_set_step($fromId, 'await_charge_amount');
        tg_edit(
            $chatId,
            $msgId,
            "✏️ مبلغ مورد نظر برای شارژ کیف پول را به <b>تومان</b> (فقط عدد) ارسال کنید:\nمثال: <code>650000</code>",
            ['inline_keyboard' => [[['text' => '🏠 بازگشت به صفحه اصلی', 'callback_data' => 'back_home']]]]
        );
        exit('OK');
    }

    if (preg_match('/^inv_receipt_(\d+)$/', $cbData, $m)) {
        $invId = (int) $m[1];
        user_set_step($fromId, 'await_receipt_photo', ['inv_id' => $invId]);
        tg_send(
            $chatId,
            '📸 لطفاً عکس یا اسکرین‌شات فیش واریزی خود را ارسال کنید:',
            ['inline_keyboard' => [[['text' => '❌ انصراف و بازگشت به صفحه اصلی', 'callback_data' => 'back_home', 'style' => 'danger']]]]
        );
        exit('OK');
    }

    if (preg_match('/^inv_cancel_(\d+)$/', $cbData, $m)) {
        db()->prepare("UPDATE wallet_invoices SET status = 'expired' WHERE id = ? AND user_id = ? AND status = 'pending'")
            ->execute([(int) $m[1], $fromId]);
        tg_edit($chatId, $msgId, '❌ فاکتور لغو شد.');
        exit('OK');
    }

    if ($cbData === 'pay_intent_create') {
        $monthly = (int) setting_get('monthly_price_toman', '550000');
        $deficit = max(0, $monthly - (int) $user['balance']);
        create_wallet_charge_invoice($chatId, $fromId, $deficit > 0 ? $deficit : $monthly, 'intent:create_bot');
        exit('OK');
    }

    if (preg_match('/^pay_intent_quota_(\d+)_(\d+)$/', $cbData, $m)) {
        $bId = (int) $m[1];
        $pId = (int) $m[2];
        $pkgStmt = db()->prepare("SELECT price_toman FROM quota_packages WHERE id = ? LIMIT 1");
        $pkgStmt->execute([$pId]);
        $price = (int) ($pkgStmt->fetchColumn() ?: 100000);
        $deficit = max(0, $price - (int) $user['balance']);
        create_wallet_charge_invoice($chatId, $fromId, $deficit > 0 ? $deficit : $price, "intent:quota:{$bId}:{$pId}");
        exit('OK');
    }

    if (preg_match('/^pay_intent_renew_(\d+)$/', $cbData, $m)) {
        $bId = (int) $m[1];
        $monthly = (int) setting_get('monthly_price_toman', '550000');
        $deficit = max(0, $monthly - (int) $user['balance']);
        create_wallet_charge_invoice($chatId, $fromId, $deficit > 0 ? $deficit : $monthly, "intent:renew:{$bId}");
        exit('OK');
    }

    if ($cbData === 'create_db_fresh' || $cbData === 'create_db_backup') {
        $sd = !empty($user['step_data']) ? (json_decode((string) $user['step_data'], true) ?: []) : [];
        $pendingTok = (string) ($sd['pending_token'] ?? '');
        $botType    = (string) ($sd['bot_type'] ?? 'vpn');
        $isTrial    = !empty($sd['is_trial']);
        if ($pendingTok === '') {
            tg_edit($chatId, $msgId, '❌ توکن منقضی شده است. لطفاً دوباره از منوی اصلی اقدام کنید.', ['inline_keyboard' => [[['text' => '🏠 صفحه اصلی', 'callback_data' => 'back_home', 'style' => 'primary']]]]);
            exit('OK');
        }
        $typeLbl = ($botType === 'shop') ? '🛒 ربات فروشگاه دیجیتالی (KashiShop)' : '🛡 ربات فروش VPN (KashiBot)';
        user_set_step($fromId, 'none');

        $renderProgress = static function (int $pct, string $stageLabel) use ($chatId, $msgId, $typeLbl): void {
            $filled = (int) round(max(0, min(100, $pct)) / 10);
            $empty  = 10 - $filled;
            $bar    = str_repeat('🟩', $filled) . str_repeat('⬜', $empty);
            $txt    = "🚀 <b>در حال نصب و راه‌اندازی {$typeLbl}</b>\n"
                . "━━━━━━━━━━━━━━━━━━━━\n\n"
                . "<code>{$bar}</code>  <b>{$pct}%</b>\n\n"
                . "<blockquote>{$stageLabel}</blockquote>";
            tg_edit($chatId, $msgId, $txt);
        };

        $renderProgress(5, '⚡️ آماده‌سازی سرور و شروع فرآیند نصب...');
        $res = provision_child_bot($fromId, $pendingTok, $botType, $isTrial, $renderProgress);
        if (!$res['ok']) {
            $kb = !empty($res['no_fund'])
                ? ['inline_keyboard' => [[['text' => '💳 شارژ کیف پول', 'callback_data' => 'wallet_charge', 'style' => 'success']]]]
                : ['inline_keyboard' => [[['text' => '🏠 صفحه اصلی', 'callback_data' => 'back_home', 'style' => 'primary']]]];
            tg_edit($chatId, $msgId, '❌ ' . h((string) $res['error']), $kb);
            exit('OK');
        }

        if (SUPER_ADMIN_ID > 0 && $fromId !== SUPER_ADMIN_ID) {
            $tag = $isTrial ? '🧪 ربات تست ۲۴ ساعته جدید' : '🆕 ربات جدید در ربات‌ساز';
            tg_send(SUPER_ADMIN_ID, "<b>{$tag} ساخته شد!</b>\n🤖 @{$res['bot_username']}\n👤 مالک: <code>{$fromId}</code>");
        }

        if ($cbData === 'create_db_backup') {
            user_set_step($fromId, 'await_import_sql', ['bot_id' => (int) $res['bot_id']]);
            tg_edit(
                $chatId,
                $msgId,
                "✅ <b>ربات @{$res['bot_username']} با موفقیت روی سرور آماده شد!</b>\n"
                . "━━━━━━━━━━━━━━━━━━━━\n\n"
                . "📥 <b>حالا فایل بکاپ دیتابیس خود را ارسال کنید:</b>\n"
                . "• فرمت‌های مجاز: <code>.sql</code> یا <code>.sql.gz</code> (بکاپ میرزا پرو / خشی‌بات)\n"
                . "• پس از ارسال، دیتابیس شما به‌صورت خودکار وارد شده و ساختار جداول هماهنگ می‌شود.\n\n"
                . "<i>اگر فعلاً فایل بکاپ ندارید، می‌توانید با دکمه زیر با دیتابیس خام ادامه دهید 👇</i>",
                ['inline_keyboard' => [
                    [['text' => '⏭ رد کردن (ادامه با دیتابیس خام)', 'callback_data' => 'bot_view_' . $res['bot_id'], 'style' => 'primary']],
                    [['text' => '🏠 صفحه اصلی', 'callback_data' => 'back_home', 'style' => 'primary']],
                ]]
            );
            exit('OK');
        }

        $wpBlock = '';
        if (!empty($res['webpanel_url'])) {
            $wpBlock = "\n\n🌐 <b>پنل وب مدیریت اختصاصی شما:</b>\n<code>{$res['webpanel_url']}</code>\n"
                . "👤 یوزرنیم: <code>{$res['webpanel_user']}</code> | 🔑 رمز: <code>{$res['webpanel_pass']}</code>";
        }
        if ($isTrial) {
            $msg = "🧪 <b>ربات تست رایگان ۲۴ ساعته شما با موفقیت ساخته شد!</b>\n"
                . "━━━━━━━━━━━━━━━━━━━━\n"
                . "🤖 ربات شما: <b>@{$res['bot_username']}</b>\n"
                . "👑 ادمین اصلی: <code>{$fromId}</code> (وارد ربات شوید و <code>/start</code> بزنید)\n"
                . "⏳ اعتبار تست: <b>۲۴ ساعت رایگان</b> (تا <code>{$res['expires_at']}</code>)\n"
                . "💰 هزینه کسرشده: <code>۰ تومان (رایگان)</code>{$wpBlock}\n"
                . "━━━━━━━━━━━━━━━━━━━━\n"
                . "💡 اگر از ربات راضی بودید می‌توانید با دکمه زیر آن را به <b>اشتراک ۱ ماهه</b> ارتقا دهید، و اگر نخواستید هر زمان مایل بودید با یک کلیک <b>کاملاً حذفش کنید</b>.";
            $kb = [
                'inline_keyboard' => [
                    ...(!empty($res['webpanel_url']) ? [[['text' => '🌐 ورود به پنل وب مدیریت', 'url' => $res['webpanel_url'], 'style' => 'success']]] : []),
                    [['text' => '🔄 ارتقا به اشتراک ۱ ماهه', 'callback_data' => 'bot_renew_' . $res['bot_id'], 'style' => 'success']],
                    [
                        ['text' => '⚙️ مدیریت این ربات', 'callback_data' => 'bot_view_' . $res['bot_id'], 'style' => 'primary'],
                        ['text' => '🗑 حذف کامل ربات تستی', 'callback_data' => 'bot_del_ask_' . $res['bot_id'], 'style' => 'danger'],
                    ],
                    [['text' => '🏠 بازگشت به صفحه اصلی', 'callback_data' => 'back_home', 'style' => 'primary']],
                ],
            ];
        } else {
            $msg = "🎉 <b>ربات اختصاصی شما با موفقیت ساخته و راه‌اندازی شد!</b>\n"
                . "━━━━━━━━━━━━━━━━━━━━\n"
                . "🤖 ربات شما: <b>@{$res['bot_username']}</b>\n"
                . "👑 ادمین اصلی: <code>{$fromId}</code> (وارد ربات شوید و <code>/start</code> بزنید)\n"
                . "⏳ اعتبار اشتراک: تا <code>{$res['expires_at']}</code> (۳۰ روز)\n"
                . "💰 هزینه کسرشده: <code>" . fmt_toman((int) ($res['charged_toman'] ?? 0)) . "</code>\n"
                . "💳 موجودی باقی‌مانده کیف پول: <code>" . fmt_toman((int) ($res['balance_after'] ?? 0)) . "</code>{$wpBlock}\n"
                . "━━━━━━━━━━━━━━━━━━━━\n"
                . "📲 <b>لینک وب‌هوک پیامک بانک (اختصاصی شما):</b>\n<code>{$res['sms_url']}</code>\n\n"
                . "📱 <b>لینک مینی‌اپ اختصاصی شما:</b>\n<code>{$res['miniapp_url']}</code>\n\n"
                . "💡 برای فعال شدن تایید خودکار پیامک بانک، یک بسته «سقف تایید خودکار» از دکمه زیر تهیه کنید.";
            $kb = [
                'inline_keyboard' => [
                    ...(!empty($res['webpanel_url']) ? [[['text' => '🌐 ورود به پنل وب مدیریت', 'url' => $res['webpanel_url'], 'style' => 'success']]] : []),
                    [['text' => '📋 کپی لینک وب‌هوک SMS', 'copy_text' => ['text' => $res['sms_url']], 'style' => 'primary']],
                    [
                        ['text' => '🤖 آموزش اندروید (MacroDroid)', 'callback_data' => 'bot_sms_guide_' . $res['bot_id'], 'style' => 'success'],
                        ['text' => '🍎 آموزش آیفون (Shortcuts)', 'callback_data' => 'bot_ios_guide_' . $res['bot_id'], 'style' => 'primary'],
                    ],
                    [['text' => '📦 خرید بسته سقف تایید خودکار', 'callback_data' => 'bot_quota_' . $res['bot_id'], 'style' => 'success']],
                    [['text' => '⚙️ مدیریت این ربات', 'callback_data' => 'bot_view_' . $res['bot_id']]],
                ],
            ];
        }
        tg_edit($chatId, $msgId, $msg, $kb);
        exit('OK');
    }

    if ($cbData === 'req_premium_bot') {
        $premPrice = (int) setting_get('premium_bot_price_toman', '0');
        $priceLine = $premPrice > 0
            ? "💰 هزینه ساخت ربات پریمیوم: <code>" . fmt_toman($premPrice) . "</code>\n💳 موجودی فعلی شما: <code>" . fmt_toman((int) $user['balance']) . "</code>\n\n"
            : "💰 هزینه ساخت: <b>رایگان</b>\n\n";
        user_set_step($fromId, 'await_prem_bot_username');
        $txt = "👑 <b>سفارش ساخت ربات پریمیوم (با ایموجی‌های متحرک)</b>\n"
            . "━━━━━━━━━━━━━━━━━━━━\n\n"
            . $priceLine
            . "<blockquote>⚠️ <b>نکته بسیار مهم قبل از ارسال:</b>\n"
            . "• ابتدا در تلگرام مطمئن شوید <b>آیدی (Username)</b> که برای ربات انتخاب می‌کنید قبلاً به نام کس دیگری ثبت نشده باشد.\n"
            . "• آیدی ربات حتماً باید به <code>bot</code> ختم شود (مثلاً: <code>MyShopBot</code> یا <code>my_vpn_bot</code>).</blockquote>\n\n"
            . "✨ پس از ثبت درخواست، مدیریت ربات پریمیوم را برایتان ساخته و <b>توکن آن را همینجا ارسال می‌کند</b> (می‌توانید توکن را هم در ربات‌ساز ما و هم هر جای دیگری استفاده کنید).\n\n"
            . "👇 لطفاً آیدی دلخواه ربات خود را ارسال کنید:";
        tg_edit(
            $chatId,
            $msgId,
            $txt,
            ['inline_keyboard' => [[['text' => '❌ انصراف و بازگشت', 'callback_data' => 'back_home', 'style' => 'danger']]]]
        );
        exit('OK');
    }

    if ($cbData === 'start_trial_bot') {
        if (!$isAdmin && (int) ($user['trial_used'] ?? 0) === 1) {
            tg_edit(
                $chatId,
                $msgId,
                "⚠️ <b>شما قبلاً از تست رایگان ۲۴ ساعته خود استفاده کرده‌اید!</b>\n\n"
                . "هر کاربر یک بار مجاز به دریافت ربات تست رایگان است.\n"
                . "برای راه‌اندازی ربات اصلی خود می‌توانید از دکمه زیر اقدام کنید 👇",
                ['inline_keyboard' => [
                    [['text' => '🤖 ساخت ربات جدید (اشتراک ماهانه)', 'callback_data' => 'start_create_bot', 'style' => 'success']],
                    [['text' => '🏠 بازگشت به صفحه اصلی', 'callback_data' => 'back_home', 'style' => 'primary']],
                ]]
            );
            exit('OK');
        }
        $txt = "🧪 <b>ساخت ربات تست ۲۴ ساعته (کاملاً رایگان)</b>\n"
            . "━━━━━━━━━━━━━━━━━━━━\n\n"
            . "<blockquote>✨ قبل از خرید، ربات خود را <b>۲۴ ساعت رایگان</b> تست کنید!\n"
            . "• نصب کامل با دیتابیس اختصاصی روی سرور\n"
            . "• بدون نیاز به شارژ کیف پول (۰ تومان)\n"
            . "• هر زمان خواستید می‌توانید ربات را <b>ارتقا به ماهانه</b> دهید یا <b>کاملاً حذف کنید</b>.</blockquote>\n\n"
            . "کدام نوع ربات را می‌خواهید ۲۴ ساعته تست کنید؟ 👇";
        $kb = [
            'inline_keyboard' => [
                [['text' => '🛡 تست ۲۴ ساعته ربات فروش VPN (رایگان)', 'callback_data' => 'trial_type_vpn', 'style' => 'success']],
                [['text' => '🛒 تست ۲۴ ساعته فروشگاه دیجیتالی (رایگان)', 'callback_data' => 'trial_type_shop', 'style' => 'primary']],
                [['text' => '🏠 بازگشت به صفحه اصلی', 'callback_data' => 'back_home', 'style' => 'primary']],
            ],
        ];
        tg_edit($chatId, $msgId, $txt, $kb);
        exit('OK');
    }

    if ($cbData === 'trial_type_vpn' || $cbData === 'trial_type_shop') {
        if (!$isAdmin && (int) ($user['trial_used'] ?? 0) === 1) {
            tg_answer($cbId, 'شما قبلاً از تست ۲۴ ساعته استفاده کرده‌اید.', true);
            exit('OK');
        }
        $bType  = ($cbData === 'trial_type_shop') ? 'shop' : 'vpn';
        $bLabel = ($bType === 'shop') ? '🛒 فروشگاه دیجیتالی (KashiShop)' : '🛡 فروش VPN (KashiBot)';
        user_set_step($fromId, 'await_new_bot_token', ['bot_type' => $bType, 'is_trial' => true]);
        tg_edit(
            $chatId,
            $msgId,
            "🧪 <b>راه‌اندازی تست رایگان ۲۴ ساعته — {$bLabel}</b>\n"
            . "━━━━━━━━━━━━━━━━━━━━\n"
            . "۱) وارد @BotFather شوید و یک ربات بسازید (<code>/newbot</code>).\n"
            . "۲) توکن ربات را دقیقاً همینجا ارسال کنید:\n\n"
            . "<i>مثال:</i> <code>1234567890:AAFxxxxxxxxxxxxxxxxxxxxxxxxx</code>",
            ['inline_keyboard' => [[['text' => '❌ انصراف و بازگشت', 'callback_data' => 'back_home', 'style' => 'danger']]]]
        );
        exit('OK');
    }

    if ($cbData === 'start_create_bot') {
        $vpnPrice  = (int) setting_get('monthly_price_toman', '550000');
        $shopPrice = (int) setting_get('shop_monthly_price_toman', '550000');
        $txt = "🤖 <b>انتخاب نوع ربات برای ساخت</b>\n"
            . "━━━━━━━━━━━━━━━━━━━━\n\n"
            . "🛡 <b>۱) ربات فروش VPN (KashiBot):</b>\n"
            . "   • اتصال به پنل‌های مرزبان، ثنایی، هیدیفای و...\n"
            . "   • تایید خودکار پیامک بانک + مینی‌اپ + ایمپورت بکاپ میرزا\n"
            . "   • هزینه ماهانه: <code>" . fmt_toman($vpnPrice) . "</code>\n\n"
            . "🛒 <b>۲) ربات فروشگاه دیجیتالی (KashiShop):</b>\n"
            . "   • فروش اکانت (ایمیل / پسورد / 2FA)، لایسنس و گیفت‌کارت با تحویل آنی از انبار\n"
            . "   • استودیو ساخت دکمه‌های دلخواه + نرخ لحظه‌ای دلار + تایید خودکار پیامک بانک\n"
            . "   • هزینه ماهانه: <code>" . fmt_toman($shopPrice) . "</code>\n\n"
            . "کدام نوع ربات را می‌خواهید بسازید؟ 👇";
        $kb = [
            'inline_keyboard' => [
                [['text' => '🛡 ساخت ربات فروش VPN (' . fmt_toman($vpnPrice) . ')', 'callback_data' => 'create_type_vpn', 'style' => 'primary']],
                [['text' => '🛒 ساخت ربات فروشگاه دیجیتالی (' . fmt_toman($shopPrice) . ')', 'callback_data' => 'create_type_shop', 'style' => 'success']],
                [['text' => '🏠 بازگشت به صفحه اصلی', 'callback_data' => 'back_home']],
            ],
        ];
        tg_edit($chatId, $msgId, $txt, $kb);
        exit('OK');
    }

    if ($cbData === 'create_type_vpn' || $cbData === 'create_type_shop') {
        $bType   = ($cbData === 'create_type_shop') ? 'shop' : 'vpn';
        $bLabel  = ($bType === 'shop') ? '🛒 ربات فروشگاه دیجیتالی (KashiShop)' : '🛡 ربات فروش VPN (KashiBot)';
        $monthly = ($bType === 'shop')
            ? (int) setting_get('shop_monthly_price_toman', '550000')
            : (int) setting_get('monthly_price_toman', '550000');

        if ((int) $user['balance'] < $monthly) {
            $deficit = $monthly - (int) $user['balance'];
            tg_edit(
                $chatId,
                $msgId,
                "⚠️ <b>موجودی کیف پول برای ساخت {$bLabel} کافی نیست!</b>\n"
                . "━━━━━━━━━━━━━━━━━━━━\n"
                . "💰 هزینه راه‌اندازی (اشتراک ۱ ماهه): <code>" . fmt_toman($monthly) . "</code>\n"
                . "💳 موجودی فعلی شما: <code>" . fmt_toman((int) $user['balance']) . "</code>\n"
                . "📉 مبلغ مورد نیاز: <code>" . fmt_toman($deficit) . "</code>\n\n"
                . "روی دکمه زیر بزنید تا فاکتور پرداخت خودکار صادر شود 👇",
                [
                    'inline_keyboard' => [
                        [['text' => '💳 پرداخت فوری (' . fmt_toman($deficit) . ') و ساخت ربات', 'callback_data' => 'pay_intent_create', 'style' => 'success']],
                        [['text' => '🏠 بازگشت به صفحه اصلی', 'callback_data' => 'back_home']],
                    ],
                ]
            );
            exit('OK');
        }
        user_set_step($fromId, 'await_new_bot_token', ['bot_type' => $bType]);
        tg_edit(
            $chatId,
            $msgId,
            "🤖 <b>ساخت {$bLabel}</b>\n"
            . "━━━━━━━━━━━━━━━━━━━━\n"
            . "1️⃣ وارد ربات @BotFather شوید و با دستور <code>/newbot</code> یک ربات جدید بسازید.\n"
            . "2️⃣ <b>توکن (API Token)</b> دریافتی را همینجا ارسال کنید.\n\n"
            . "💰 هزینه راه‌اندازی (اشتراک ۱ ماهه): <code>" . fmt_toman($monthly) . "</code> (فقط پس از نصب موفق از کیف پول کسر می‌شود)",
            ['inline_keyboard' => [[['text' => '❌ انصراف و بازگشت', 'callback_data' => 'back_home', 'style' => 'danger']]]]
        );
        exit('OK');
    }

    // View specific child bot
    if (preg_match('/^bot_view_(\d+)$/', $cbData, $m)) {
        $bot = get_owned_bot((int) $m[1], $fromId, $isAdmin);
        if (!$bot) {
            tg_edit($chatId, $msgId, '❌ ربات یافت نشد.');
            exit('OK');
        }
        $view = render_bot_detail($bot);
        tg_edit($chatId, $msgId, $view['text'], $view['kb']);
        exit('OK');
    }

    // Quota packages for a child bot
    if (preg_match('/^bot_quota_(\d+)$/', $cbData, $m)) {
        $bot = get_owned_bot((int) $m[1], $fromId, $isAdmin);
        if (!$bot) {
            exit('OK');
        }
        $pkgs = db()->query("SELECT * FROM quota_packages WHERE is_active = 1 ORDER BY sort_order ASC, price_toman ASC")->fetchAll();
        $rows = [];
        foreach ($pkgs as $idx => $p) {
            $style = ($idx % 2 === 1) ? 'success' : 'primary';
            $rows[] = [[
                'text'          => "{$p['title']}  •  " . fmt_toman((int) $p['price_toman']),
                'callback_data' => "buy_quota_{$bot['id']}_{$p['id']}",
                'style'         => $style,
            ]];
        }
        $rows[] = [['text' => '💳 شارژ کیف پول', 'callback_data' => 'wallet_charge', 'style' => 'success']];
        $rows[] = [['text' => '🔙 بازگشت به ربات', 'callback_data' => "bot_view_{$bot['id']}"]];

        $txt = "📦 <b>خرید بسته سقف تایید خودکار پیامک</b>\n"
            . "━━━━━━━━━━━━━━━━━━━━\n"
            . "🤖 ربات: <b>@{$bot['bot_username']}</b>\n"
            . "📊 سقف باقی‌مانده فعلی: <code>" . fmt_toman((int) $bot['quota_remaining']) . "</code>\n"
            . "💳 موجودی کیف پول شما: <code>" . fmt_toman((int) $user['balance']) . "</code>\n\n"
            . "<blockquote>💡 با خرید هر بسته، مبلغ سقف آن به سهمیه تایید خودکار ربات شما اضافه می‌شود و با هر واریزی خودکار، از آن کسر می‌گردد.</blockquote>\n\n"
            . "بسته مورد نظر خود را انتخاب کنید 👇";
        tg_edit($chatId, $msgId, $txt, ['inline_keyboard' => $rows]);
        exit('OK');
    }

    // Pick a bot when user clicks a package directly from the Tariff menu
    if (preg_match('/^tariff_pkg_(\d+)$/', $cbData, $m)) {
        $pkgId = (int) $m[1];
        $pkgStmt = db()->prepare("SELECT * FROM quota_packages WHERE id = ? AND is_active = 1 LIMIT 1");
        $pkgStmt->execute([$pkgId]);
        $pkg = $pkgStmt->fetch();
        if (!$pkg) {
            tg_send($chatId, '❌ بسته مورد نظر یافت نشد.');
            exit('OK');
        }

        $botsStmt = db()->prepare("SELECT * FROM child_bots WHERE owner_id = ? AND status != 'deleted' ORDER BY id DESC");
        $botsStmt->execute([$fromId]);
        $myBots = $botsStmt->fetchAll();

        $priceFmt = fmt_toman((int) $pkg['price_toman']);
        $quotaFmt = fmt_toman((int) $pkg['quota_toman']);
        $ratio    = (int) $pkg['quota_toman'] > 0 ? round(((int) $pkg['price_toman'] / (int) $pkg['quota_toman']) * 100, 1) : 0;

        if (!$myBots) {
            $txt = "📦 <b>" . h((string) $pkg['title']) . "</b>\n"
                . "━━━━━━━━━━━━━━━━━━━━\n"
                . "💰 قیمت بسته: <code>{$priceFmt}</code>\n"
                . "⚡ سقف تایید خودکار: <code>{$quotaFmt}</code>\n"
                . "📉 نرخ کارمزد موثر: <b>{$ratio}%</b>\n\n"
                . "⚠️ شما هنوز رباتی نساخته‌اید. ابتدا ربات اختصاصی خود را بسازید:";
            $kb = [
                'inline_keyboard' => [
                    [['text' => '🤖 ساخت ربات جدید', 'callback_data' => 'start_create_bot', 'style' => 'primary']],
                    [['text' => '💳 شارژ کیف پول', 'callback_data' => 'wallet_charge', 'style' => 'success']],
                    [['text' => '🔙 بازگشت به تعرفه‌ها', 'callback_data' => 'show_tariffs']],
                ],
            ];
            tg_edit($chatId, $msgId, $txt, $kb);
            exit('OK');
        }

        $rows = [];
        foreach ($myBots as $b) {
            $dot = $b['status'] === 'active' ? '🟢' : '🟡';
            $rows[] = [[
                'text'          => "✅ فعال‌سازی برای {$dot} @{$b['bot_username']}",
                'callback_data' => "buy_quota_{$b['id']}_{$pkg['id']}",
                'style'         => 'success',
            ]];
        }
        $rows[] = [['text' => '💳 شارژ کیف پول', 'callback_data' => 'wallet_charge', 'style' => 'primary']];
        $rows[] = [['text' => '🔙 بازگشت به تعرفه‌ها', 'callback_data' => 'show_tariffs']];

        $txt = "📦 <b>" . h((string) $pkg['title']) . "</b>\n"
            . "━━━━━━━━━━━━━━━━━━━━\n"
            . "💰 قیمت بسته: <code>{$priceFmt}</code>\n"
            . "⚡ سقف تایید خودکار: <code>{$quotaFmt}</code>\n"
            . "📉 نرخ کارمزد موثر: <b>{$ratio}%</b>\n"
            . "💳 موجودی کیف پول شما: <code>" . fmt_toman((int) $user['balance']) . "</code>\n\n"
            . "انتخاب کنید این بسته برای کدام ربات فعال شود 👇";
        tg_edit($chatId, $msgId, $txt, ['inline_keyboard' => $rows]);
        exit('OK');
    }

    if ($cbData === 'show_tariffs') {
        $pkgs = db()->query("SELECT * FROM quota_packages WHERE is_active = 1 ORDER BY sort_order ASC, price_toman ASC")->fetchAll();
        $rows = [];
        foreach ($pkgs as $idx => $p) {
            $style = ($idx % 2 === 1) ? 'success' : 'primary';
            $rows[] = [[
                'text'          => "{$p['title']}  •  " . fmt_toman((int) $p['price_toman']),
                'callback_data' => "tariff_pkg_{$p['id']}",
                'style'         => $style,
            ]];
        }
        $rows[] = [
            ['text' => '💳 شارژ کیف پول', 'callback_data' => 'wallet_charge', 'style' => 'success'],
            ['text' => '📱 ربات‌های من', 'callback_data' => 'my_bots', 'style' => 'primary'],
        ];
        $rows[] = [['text' => '🏠 بازگشت به صفحه اصلی', 'callback_data' => 'back_home']];
        $monthly = (int) setting_get('monthly_price_toman', '550000');
        $txt = "✨ <b>تعرفه بسته‌های تایید خودکار پیامک بانک</b>\n"
            . "━━━━━━━━━━━━━━━━━━━━\n\n"
            . "<blockquote>⚡ با خرید هر بسته، سقف تایید خودکار پیامک برای ربات شما فعال می‌شود.\n"
            . "با هر واریزی خودکار، مبلغ فاکتور از سقف کم می‌شود و در صورت اتمام سقف، تایید دستی فیش همچنان فعال می‌ماند.</blockquote>\n\n"
            . "📅 میزبانی ماهانه هر ربات: <code>" . fmt_toman($monthly) . "</code>\n"
            . "💳 موجودی کیف پول شما: <code>" . fmt_toman((int) $user['balance']) . "</code>\n\n"
            . "برای مشاهده جزئیات و خرید، روی بسته مورد نظر بزنید 👇";
        tg_edit($chatId, $msgId, $txt, ['inline_keyboard' => $rows]);
        exit('OK');
    }

    // Execute quota package purchase
    if (preg_match('/^buy_quota_(\d+)_(\d+)$/', $cbData, $m)) {
        $botId = (int) $m[1];
        $pkgId = (int) $m[2];
        $bot = get_owned_bot($botId, $fromId, $isAdmin);
        $pkgStmt = db()->prepare("SELECT * FROM quota_packages WHERE id = ? AND is_active = 1 LIMIT 1");
        $pkgStmt->execute([$pkgId]);
        $pkg = $pkgStmt->fetch();

        if (!$bot || !$pkg) {
            tg_send($chatId, '❌ ربات یا بسته یافت نشد.');
            exit('OK');
        }

        $price = (int) $pkg['price_toman'];
        $quota = (int) $pkg['quota_toman'];

        $debit = wallet_debit($fromId, $price, 'quota_buy', "خرید {$pkg['title']} برای @{$bot['bot_username']}", $botId);
        if (!$debit['ok']) {
            $deficit = $price - (int) $debit['balance'];
            tg_edit(
                $chatId,
                $msgId,
                "❌ <b>موجودی کیف پول برای خرید این بسته کافی نیست!</b>\n"
                . "━━━━━━━━━━━━━━━━━━━━\n"
                . "📦 بسته: <b>" . h((string) $pkg['title']) . "</b>\n"
                . "💰 قیمت بسته: <code>" . fmt_toman($price) . "</code>\n"
                . "💳 موجودی فعلی: <code>" . fmt_toman($debit['balance']) . "</code>\n"
                . "📉 مبلغ مورد نیاز: <code>" . fmt_toman($deficit) . "</code>\n\n"
                . "روی دکمه زیر بزنید تا فاکتور پرداخت خودکار صادر شود و پس از تایید، مستقیم به فعال‌سازی همین بسته هدایت شوید 👇",
                [
                    'inline_keyboard' => [
                        [['text' => '💳 پرداخت فوری (' . fmt_toman($deficit) . ') و فعال‌سازی بسته', 'callback_data' => "pay_intent_quota_{$botId}_{$pkgId}", 'style' => 'success']],
                        [['text' => '🔙 بازگشت به بسته‌ها', 'callback_data' => "bot_quota_{$botId}"]],
                    ],
                ]
            );
            exit('OK');
        }

        db()->prepare('UPDATE child_bots SET quota_remaining = quota_remaining + ? WHERE id = ?')->execute([$quota, $botId]);
        $newQuota = (int) $bot['quota_remaining'] + $quota;
        db()->prepare(
            "INSERT INTO quota_logs (child_bot_id, owner_id, event_type, amount_toman, quota_after, note)
             VALUES (?, ?, 'purchase', ?, ?, ?)"
        )->execute([$botId, $fromId, $quota, $newQuota, "خرید {$pkg['title']}"]);

        tg_edit(
            $chatId,
            $msgId,
            "✅ <b>بسته با موفقیت فعال شد!</b>\n\n"
            . "🤖 ربات: <b>@{$bot['bot_username']}</b>\n"
            . "📦 بسته: <b>" . h((string) $pkg['title']) . "</b>\n"
            . "➕ سقف اضافه‌شده: <code>" . fmt_toman($quota) . "</code>\n"
            . "📊 سقف کل باقی‌مانده: <code>" . fmt_toman($newQuota) . "</code>\n"
            . "💳 موجودی باقی‌مانده کیف پول: <code>" . fmt_toman($debit['balance']) . "</code>",
            ['inline_keyboard' => [[['text' => '🔙 بازگشت به مدیریت ربات', 'callback_data' => "bot_view_{$botId}"]]]]
        );
        exit('OK');
    }

    // Renew monthly subscription
    if (preg_match('/^bot_renew_(\d+)$/', $cbData, $m)) {
        $botId = (int) $m[1];
        $bot = get_owned_bot($botId, $fromId, $isAdmin);
        if (!$bot) {
            exit('OK');
        }
        $monthly = get_bot_monthly_price($botId);
        $debit = wallet_debit($fromId, $monthly, 'bot_renew', "تمدید ۱ ماهه ربات @{$bot['bot_username']}", $botId);
        if (!$debit['ok']) {
            $deficit = $monthly - (int) $debit['balance'];
            tg_edit(
                $chatId,
                $msgId,
                "❌ <b>موجودی کیف پول برای تمدید اشتراک کافی نیست!</b>\n"
                . "━━━━━━━━━━━━━━━━━━━━\n"
                . "💰 هزینه تمدید ماهانه: <code>" . fmt_toman($monthly) . "</code>\n"
                . "💳 موجودی فعلی: <code>" . fmt_toman($debit['balance']) . "</code>\n"
                . "📉 مبلغ مورد نیاز: <code>" . fmt_toman($deficit) . "</code>\n\n"
                . "روی دکمه زیر بزنید تا فاکتور پرداخت خودکار صادر شود و پس از تایید، مستقیم به تمدید ربات هدایت شوید 👇",
                [
                    'inline_keyboard' => [
                        [['text' => '💳 پرداخت فوری (' . fmt_toman($deficit) . ') و تمدید ربات', 'callback_data' => "pay_intent_renew_{$botId}", 'style' => 'success']],
                        [['text' => '🔙 بازگشت به ربات', 'callback_data' => "bot_view_{$botId}"]],
                    ],
                ]
            );
            exit('OK');
        }

        $baseTs = max(time(), strtotime((string) $bot['expires_at']));
        $newExp = date('Y-m-d H:i:s', $baseTs + (30 * 86400));
        db()->prepare("UPDATE child_bots SET expires_at = ?, is_trial = 0, auto_renew = 1, expiry_notified_stage = 0 WHERE id = ?")->execute([$newExp, $botId]);
        if ($bot['status'] !== 'active') {
            resume_child_bot($bot);
        }

        $bot = get_owned_bot($botId, $fromId, $isAdmin);
        $view = render_bot_detail($bot);
        tg_edit($chatId, $msgId, "✅ <b>اشتراک ربات ۳۰ روز تمدید شد!</b>\n\n" . $view['text'], $view['kb']);
        exit('OK');
    }

    // Toggle auto-renew
    if (preg_match('/^bot_autorenew_(\d+)$/', $cbData, $m)) {
        $bot = get_owned_bot((int) $m[1], $fromId, $isAdmin);
        if (!$bot) {
            exit('OK');
        }
        $next = (int) $bot['auto_renew'] === 1 ? 0 : 1;
        db()->prepare('UPDATE child_bots SET auto_renew = ? WHERE id = ?')->execute([$next, (int) $bot['id']]);
        $bot['auto_renew'] = $next;
        $view = render_bot_detail($bot);
        tg_edit($chatId, $msgId, $view['text'], $view['kb']);
        exit('OK');
    }

    // Instant backup
    if (preg_match('/^bot_backup_now_(\d+)$/', $cbData, $m)) {
        $bot = get_owned_bot((int) $m[1], $fromId, $isAdmin);
        if (!$bot) {
            exit('OK');
        }
        tg_edit($chatId, $msgId, "⏳ در حال گرفتن بکاپ از دیتابیس ربات @{$bot['bot_username']}...");
        $res = backup_child_bot($bot, true);
        if (!$res['ok']) {
            tg_edit($chatId, $msgId, '❌ خطا در بکاپ‌گیری: ' . h((string) $res['error']));
        } else {
            $view = render_bot_detail($bot);
            tg_edit($chatId, $msgId, "✅ بکاپ ربات @{$bot['bot_username']} ارسال شد.\n\n" . $view['text'], $view['kb']);
        }
        exit('OK');
    }

    // Import Mirza / KashiBot backup (.sql / .sql.gz)
    if (preg_match('/^bot_import_(\d+)$/', $cbData, $m)) {
        $bot = get_owned_bot((int) $m[1], $fromId, $isAdmin);
        if (!$bot) {
            exit('OK');
        }
        user_set_step($fromId, 'await_import_backup', ['bot_id' => (int) $bot['id']]);
        $txt = "📥 <b>ایمپورت / بازیابی بکاپ برای ربات @{$bot['bot_username']}</b>\n"
            . "━━━━━━━━━━━━━━━━━━━━\n\n"
            . "فایل بکاپ دیتابیس ربات قبلی خود (سازگار با <b>Mirza Pro</b> و <b>KashiBot</b>) را با فرمت <code>.sql</code> یا <code>.sql.gz</code> (حداکثر ۲۰ مگابایت) همینجا ارسال کنید.\n\n"
            . "<blockquote>🔒 <b>امنیت و همگام‌سازی خودکار:</b>\n"
            . "• قبل از جایگزینی، یک بکاپ اضطراری از دیتابیس فعلی گرفته می‌شود.\n"
            . "• پس از ایمپورت، ساختار جداول (<code>table.php</code>)، دسترسی ادمین شما و کلید وب‌هوک SMS به‌صورت خودکار با KashiBot هماهنگ می‌شوند.</blockquote>";
        $kb = [
            'inline_keyboard' => [
                [['text' => '❌ انصراف و بازگشت به ربات', 'callback_data' => "bot_view_{$bot['id']}", 'style' => 'danger']],
            ],
        ];
        tg_edit($chatId, $msgId, $txt, $kb);
        exit('OK');
    }

    // Auto-backup settings menu
    if (preg_match('/^bot_backup_cfg_(\d+)$/', $cbData, $m)) {
        $bot = get_owned_bot((int) $m[1], $fromId, $isAdmin);
        if (!$bot) {
            exit('OK');
        }
        $id = (int) $bot['id'];
        $en = (int) $bot['auto_backup_enabled'] === 1;
        $hr = (int) $bot['auto_backup_hours'];
        $txt = "⏰ <b>تنظیمات بکاپ خودکار ربات @{$bot['bot_username']}</b>\n\n"
            . "وضعیت فعلی: " . ($en ? "✅ فعال (هر {$hr} ساعت)" : '❌ غیرفعال') . "\n"
            . "بکاپ دیتابیس به‌صورت فشرده (<code>.sql.gz</code>) مستقیماً به پیوی شما ارسال می‌شود:";
        $kb = [
            'inline_keyboard' => [
                [['text' => $en ? '❌ خاموش کردن بکاپ خودکار' : '✅ روشن کردن بکاپ خودکار', 'callback_data' => "bot_bk_toggle_{$id}"]],
                [
                    ['text' => ($hr === 6 ? '✅ ' : '') . 'هر ۶ ساعت', 'callback_data' => "bot_bk_hr_{$id}_6"],
                    ['text' => ($hr === 12 ? '✅ ' : '') . 'هر ۱۲ ساعت', 'callback_data' => "bot_bk_hr_{$id}_12"],
                    ['text' => ($hr === 24 ? '✅ ' : '') . 'هر ۲۴ ساعت', 'callback_data' => "bot_bk_hr_{$id}_24"],
                ],
                [['text' => '🔙 بازگشت', 'callback_data' => "bot_view_{$id}"]],
            ],
        ];
        tg_edit($chatId, $msgId, $txt, $kb);
        exit('OK');
    }

    if (preg_match('/^bot_bk_toggle_(\d+)$/', $cbData, $m)) {
        $bot = get_owned_bot((int) $m[1], $fromId, $isAdmin);
        if ($bot) {
            $next = (int) $bot['auto_backup_enabled'] === 1 ? 0 : 1;
            db()->prepare('UPDATE child_bots SET auto_backup_enabled = ? WHERE id = ?')->execute([$next, (int) $bot['id']]);
            $bot['auto_backup_enabled'] = $next;
            $view = render_bot_detail($bot);
            tg_edit($chatId, $msgId, $view['text'], $view['kb']);
        }
        exit('OK');
    }

    if (preg_match('/^bot_bk_hr_(\d+)_(6|12|24)$/', $cbData, $m)) {
        $bot = get_owned_bot((int) $m[1], $fromId, $isAdmin);
        if ($bot) {
            db()->prepare('UPDATE child_bots SET auto_backup_enabled = 1, auto_backup_hours = ? WHERE id = ?')
                ->execute([(int) $m[2], (int) $bot['id']]);
            $bot['auto_backup_enabled'] = 1;
            $bot['auto_backup_hours']   = (int) $m[2];
            $view = render_bot_detail($bot);
            tg_edit($chatId, $msgId, $view['text'], $view['kb']);
        }
        exit('OK');
    }

    // Links (SMS Webhook & MiniApp)
    if (!function_exists('child_wp_secret')) {
        function child_wp_secret(PDO $cPdo, bool $regen = false): string
        {
            $st = $cPdo->prepare("SELECT value FROM config WHERE scope='setting' AND name='webpanel_secret_key' LIMIT 1");
            $st->execute();
            $key = trim((string) ($st->fetchColumn() ?: ''));
            if ($regen || strlen($key) < 16) {
                $key = bin2hex(random_bytes(12));
                $cPdo->prepare("INSERT INTO config (scope, name, value) VALUES ('setting','webpanel_secret_key',?) ON DUPLICATE KEY UPDATE value=VALUES(value)")->execute([$key]);
            }
            return $key;
        }
    }

    if (preg_match('/^bot_wp_regen_(\d+)$/', $cbData, $m)) {
        $botId = (int) $m[1];
        $bot = get_owned_bot($botId, $fromId, $isAdmin);
        if (!$bot || ($bot['bot_type'] ?? 'vpn') !== 'vpn') {
            exit('OK');
        }
        try {
            $cPdo = new PDO("mysql:host=" . DB_HOST . ";dbname={$bot['db_name']};charset=utf8mb4", $bot['db_user'], $bot['db_pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $wpSecret = child_wp_secret($cPdo, true);
            $wpUrl = "https://" . BUILDER_DOMAIN . "/bots/{$bot['slug']}/webpanel/p/{$wpSecret}/";
        } catch (Throwable $e) {
            tg_edit($chatId, $msgId, '❌ خطا در تولید لینک جدید: ' . h($e->getMessage()));
            exit('OK');
        }
        $txt = "✅ <b>لینک مخفی جدید پنل وب @{$bot['bot_username']} ساخته شد!</b>\n━━━━━━━━━━━━━━━━━━━━\n\n"
            . "🔗 <code>{$wpUrl}</code>\n\n"
            . "🔒 لینک قبلی باطل شد و آدرس مستقیم <code>/webpanel/</code> برای همه خطای 404 نمایش می‌دهد.";
        $kb = [
            'inline_keyboard' => [
                [['text' => '🌐 ورود به پنل وب مدیریت', 'url' => $wpUrl, 'style' => 'success']],
                [['text' => '📋 کپی لینک مخفی جدید', 'copy_text' => ['text' => $wpUrl], 'style' => 'primary']],
                [['text' => '🔙 بازگشت به پنل وب', 'callback_data' => "bot_webpanel_{$botId}", 'style' => 'danger']],
            ],
        ];
        tg_edit($chatId, $msgId, $txt, $kb);
        exit('OK');
    }

    if (preg_match('/^bot_webpanel_(\d+)$/', $cbData, $m)) {
        $botId = (int) $m[1];
        $bot = get_owned_bot($botId, $fromId, $isAdmin);
        if (!$bot || ($bot['bot_type'] ?? 'vpn') !== 'vpn') {
            exit('OK');
        }
        $wpUser = 'admin';
        $wpSecret = '';
        try {
            $cPdo = new PDO("mysql:host=" . DB_HOST . ";dbname={$bot['db_name']};charset=utf8mb4", $bot['db_user'], $bot['db_pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $st = $cPdo->prepare('SELECT username FROM admin WHERE id_admin = ? LIMIT 1');
            $st->execute([(string) $bot['owner_id']]);
            $uRow = $st->fetchColumn();
            if (is_string($uRow) && $uRow !== '') $wpUser = $uRow;
            $wpSecret = child_wp_secret($cPdo, false);
        } catch (Throwable $e) {}
        $wpUrl = $wpSecret !== '' ? ("https://" . BUILDER_DOMAIN . "/bots/{$bot['slug']}/webpanel/p/{$wpSecret}/") : ("https://" . BUILDER_DOMAIN . "/bots/{$bot['slug']}/webpanel/");
        $txt = "🌐 <b>پنل وب مدیریت اختصاصی ربات @{$bot['bot_username']}</b>\n"
            . "━━━━━━━━━━━━━━━━━━━━\n\n"
            . "🔗 <b>لینک مخفی ورود (فقط با این لینک باز می‌شود):</b>\n<code>{$wpUrl}</code>\n\n"
            . "👤 نام کاربری فعلی: <code>{$wpUser}</code>\n"
            . "🔑 رمز عبور: <i>(برای ساخت یا تغییر روی دکمه‌های زیر بزنید)</i>\n"
            . "🔒 آدرس مستقیم <code>/webpanel/</code> برای افراد متفرقه خطای 404 برمی‌گرداند.";
        $kb = [
            'inline_keyboard' => [
                [['text' => '🌐 ورود به پنل وب مدیریت', 'url' => $wpUrl, 'style' => 'success']],
                [['text' => '📋 کپی لینک مخفی', 'copy_text' => ['text' => $wpUrl], 'style' => 'primary']],
                [
                    ['text' => '🔄 ساخت رمز جدید', 'callback_data' => "bot_wp_reset_{$botId}", 'style' => 'success'],
                    ['text' => '✏️ تغییر یوزرنیم/رمز', 'callback_data' => "bot_wp_set_{$botId}", 'style' => 'primary'],
                ],
                [['text' => '🔐 تغییر لینک مخفی (سوزاندن قبلی)', 'callback_data' => "bot_wp_regen_{$botId}", 'style' => 'danger']],
                [['text' => '🔙 بازگشت به مدیریت ربات', 'callback_data' => "bot_view_{$botId}", 'style' => 'danger']],
            ],
        ];
        tg_edit($chatId, $msgId, $txt, $kb);
        exit('OK');
    }

    if (preg_match('/^bot_wp_reset_(\d+)$/', $cbData, $m)) {
        $botId = (int) $m[1];
        $bot = get_owned_bot($botId, $fromId, $isAdmin);
        if (!$bot || ($bot['bot_type'] ?? 'vpn') !== 'vpn') {
            exit('OK');
        }
        $newPass = substr(str_replace(['+', '/', '='], '', base64_encode(random_bytes(10))), 0, 10);
        $hash = password_hash($newPass, PASSWORD_BCRYPT);
        $wpUser = 'admin';
        try {
            $cPdo = new PDO("mysql:host=" . DB_HOST . ";dbname={$bot['db_name']};charset=utf8mb4", $bot['db_user'], $bot['db_pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $chk = $cPdo->prepare('SELECT username FROM admin WHERE id_admin = ? LIMIT 1');
            $chk->execute([(string) $bot['owner_id']]);
            $uRow = $chk->fetchColumn();
            if ($uRow !== false) {
                $wpUser = (string) $uRow ?: 'admin';
                $cPdo->prepare('UPDATE admin SET password = ? WHERE id_admin = ?')->execute([$hash, (string) $bot['owner_id']]);
            } else {
                $cPdo->prepare('INSERT INTO admin (id_admin, username, password, rule) VALUES (?,?,?,?)')->execute([(string) $bot['owner_id'], $wpUser, $hash, 'administrator']);
            }
            $wpSecret = child_wp_secret($cPdo, false);
        } catch (Throwable $e) {
            tg_edit($chatId, $msgId, '❌ خطا در تغییر رمز عبور: ' . h($e->getMessage()));
            exit('OK');
        }
        $wpUrl = "https://" . BUILDER_DOMAIN . "/bots/{$bot['slug']}/webpanel/p/{$wpSecret}/";
        $txt = "✅ <b>رمز جدید پنل وب ساخته شد!</b>\n━━━━━━━━━━━━━━━━━━━━\n\n"
            . "🔗 <code>{$wpUrl}</code>\n"
            . "👤 نام کاربری: <code>{$wpUser}</code>\n"
            . "🔑 رمز عبور جدید: <code>{$newPass}</code>";
        $kb = [
            'inline_keyboard' => [
                [['text' => '🌐 ورود به پنل وب مدیریت', 'url' => $wpUrl, 'style' => 'success']],
                [['text' => '📋 کپی رمز عبور', 'copy_text' => ['text' => $newPass], 'style' => 'primary']],
                [['text' => '🔙 بازگشت به مدیریت ربات', 'callback_data' => "bot_view_{$botId}", 'style' => 'danger']],
            ],
        ];
        tg_edit($chatId, $msgId, $txt, $kb);
        exit('OK');
    }

    if (preg_match('/^bot_wp_set_(\d+)$/', $cbData, $m)) {
        $botId = (int) $m[1];
        $bot = get_owned_bot($botId, $fromId, $isAdmin);
        if (!$bot || ($bot['bot_type'] ?? 'vpn') !== 'vpn') {
            exit('OK');
        }
        user_set_step($fromId, 'await_bot_wp_cred', ['bot_id' => $botId]);
        tg_edit(
            $chatId,
            $msgId,
            "✏️ <b>تغییر نام کاربری و رمز پنل وب @{$bot['bot_username']}</b>\n\nبه فرمت <code>username:password</code> ارسال کنید (مثال: <code>admin:MyPass123</code>)\nیا فقط رمز جدید (حداقل ۶ کاراکتر) را بفرستید:",
            ['inline_keyboard' => [[['text' => '❌ انصراف', 'callback_data' => "bot_webpanel_{$botId}", 'style' => 'danger']]]]
        );
        exit('OK');
    }

    if (preg_match('/^bot_links_(\d+)$/', $cbData, $m)) {
        $bot = get_owned_bot((int) $m[1], $fromId, $isAdmin);
        if (!$bot) {
            exit('OK');
        }
        $smsUrl = 'https://' . BUILDER_DOMAIN . "/bots/{$bot['slug']}/api/sms_webhook.php?secret={$bot['sms_secret']}";
        $appUrl = 'https://' . BUILDER_DOMAIN . "/bots/{$bot['slug']}/app/";
        $txt = "🔗 <b>لینک‌های اختصاصی ربات @{$bot['bot_username']}</b>\n"
            . "━━━━━━━━━━━━━━━━━━━━\n\n"
            . "📲 <b>لینک وب‌هوک تایید خودکار پیامک بانک (MacroDroid):</b>\n"
            . "<code>{$smsUrl}</code>\n\n"
            . "📱 <b>لینک مینی‌اپ اختصاصی:</b>\n"
            . "<code>{$appUrl}</code>\n\n"
            . "<blockquote>💡 برای مشاهده راهنمای تصویری و مرحله‌به‌مرحله اتصال وب‌هوک در اپلیکیشن <b>MacroDroid</b>، روی دکمه آموزش زیر بزنید.</blockquote>";
        $kb = [
            'inline_keyboard' => [
                [['text' => '📋 کپی لینک وب‌هوک SMS', 'copy_text' => ['text' => $smsUrl], 'style' => 'primary']],
                [
                    ['text' => '🤖 آموزش اندروید (MacroDroid)', 'callback_data' => "bot_sms_guide_{$bot['id']}", 'style' => 'success'],
                    ['text' => '🍎 آموزش آیفون (Shortcuts)', 'callback_data' => "bot_ios_guide_{$bot['id']}", 'style' => 'primary'],
                ],
                [['text' => '🔄 تولید لینک جدید (تغییر کلید امنیتی)', 'callback_data' => "bot_regen_sms_{$bot['id']}"]],
                [
                    ['text' => '🔙 بازگشت به ربات', 'callback_data' => "bot_view_{$bot['id']}"],
                    ['text' => '🏠 صفحه اصلی', 'callback_data' => 'back_home'],
                ],
            ],
        ];
        tg_edit($chatId, $msgId, $txt, $kb);
        exit('OK');
    }

    // Step-by-step iPhone Shortcuts Guide for Child Bot
    if (preg_match('/^bot_ios_guide_(\d+)$/', $cbData, $m)) {
        $bot = get_owned_bot((int) $m[1], $fromId, $isAdmin);
        if (!$bot) {
            exit('OK');
        }
        $smsUrl   = 'https://' . BUILDER_DOMAIN . "/bots/{$bot['slug']}/api/sms_webhook.php?secret={$bot['sms_secret']}";
        $guideTxt = render_iphone_shortcuts_guide($smsUrl, '@' . (string) $bot['bot_username'], false);
        $kb = [
            'inline_keyboard' => [
                [['text' => '📋 کپی لینک وب‌هوک اختصاصی', 'copy_text' => ['text' => $smsUrl], 'style' => 'primary']],
                [['text' => '🤖 آموزش اندروید (MacroDroid)', 'callback_data' => "bot_sms_guide_{$bot['id']}"]],
                [['text' => '📦 خرید بسته سقف تایید خودکار', 'callback_data' => "bot_quota_{$bot['id']}", 'style' => 'success']],
                [
                    ['text' => '🔙 بازگشت به ربات', 'callback_data' => "bot_view_{$bot['id']}"],
                    ['text' => '🏠 صفحه اصلی', 'callback_data' => 'back_home'],
                ],
            ],
        ];
        tg_edit($chatId, $msgId, $guideTxt, $kb);
        exit('OK');
    }

    // Regenerate unique SMS webhook secret for a child bot
    if (preg_match('/^bot_regen_sms_(\d+)$/', $cbData, $m)) {
        $bot = get_owned_bot((int) $m[1], $fromId, $isAdmin);
        if (!$bot) {
            exit('OK');
        }
        $newSecret = bin2hex(random_bytes(16));
        db()->prepare('UPDATE child_bots SET sms_secret = ? WHERE id = ?')->execute([$newSecret, (int) $bot['id']]);
        try {
            $childPdo = new PDO(
                'mysql:host=' . DB_HOST . ";dbname={$bot['db_name']};charset=utf8mb4",
                (string) $bot['db_user'],
                (string) $bot['db_pass'],
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            );
            if (($bot['bot_type'] ?? 'vpn') === 'shop') {
                $childPdo->prepare("INSERT INTO settings (k, v) VALUES ('sms_webhook_secret', ?) ON DUPLICATE KEY UPDATE v = VALUES(v)")
                    ->execute([$newSecret]);
            } else {
                $childPdo->prepare("INSERT INTO config (scope, name, value) VALUES ('setting', 'sms_webhook_secret', ?) ON DUPLICATE KEY UPDATE value = VALUES(value)")
                    ->execute([$newSecret]);
            }
        } catch (Throwable $e) {
            error_log('Regen child sms_secret DB error: ' . $e->getMessage());
        }

        $smsUrl = 'https://' . BUILDER_DOMAIN . "/bots/{$bot['slug']}/api/sms_webhook.php?secret={$newSecret}";
        $appUrl = 'https://' . BUILDER_DOMAIN . "/bots/{$bot['slug']}/app/";
        $txt = "✅ <b>لینک وب‌هوک جدید و یکتا برای ربات @{$bot['bot_username']} ساخته شد!</b>\n"
            . "━━━━━━━━━━━━━━━━━━━━\n\n"
            . "📲 <b>لینک وب‌هوک جدید (اختصاصی شما):</b>\n"
            . "<code>{$smsUrl}</code>\n\n"
            . "📱 <b>لینک مینی‌اپ اختصاصی:</b>\n"
            . "<code>{$appUrl}</code>\n\n"
            . "⚠️ لینک قبلی باطل شد؛ لینک جدید را در MacroDroid جایگزین کنید.";
        $kb = [
            'inline_keyboard' => [
                [['text' => '📋 کپی لینک وب‌هوک جدید', 'copy_text' => ['text' => $smsUrl], 'style' => 'primary']],
                [['text' => '📖 آموزش اتصال با MacroDroid', 'callback_data' => "bot_sms_guide_{$bot['id']}", 'style' => 'success']],
                [
                    ['text' => '🔙 بازگشت به ربات', 'callback_data' => "bot_view_{$bot['id']}"],
                    ['text' => '🏠 صفحه اصلی', 'callback_data' => 'back_home'],
                ],
            ],
        ];
        tg_edit($chatId, $msgId, $txt, $kb);
        exit('OK');
    }

    // Step-by-step MacroDroid Guide for Child Bot
    if (preg_match('/^bot_sms_guide_(\d+)$/', $cbData, $m)) {
        $bot = get_owned_bot((int) $m[1], $fromId, $isAdmin);
        if (!$bot) {
            exit('OK');
        }
        $smsUrl   = 'https://' . BUILDER_DOMAIN . "/bots/{$bot['slug']}/api/sms_webhook.php?secret={$bot['sms_secret']}";
        $jsonBody = '{"text": "[sms_message]"}';
        $guideTxt = render_macrodroid_guide($smsUrl, '@' . (string) $bot['bot_username'], false);
        $kb = [
            'inline_keyboard' => [
                [['text' => '📋 کپی لینک وب‌هوک اختصاصی', 'copy_text' => ['text' => $smsUrl]]],
                [['text' => '📋 کپی بدنه JSON (برای MacroDroid)', 'copy_text' => ['text' => $jsonBody]]],
                [['text' => '📦 خرید بسته سقف تایید خودکار', 'callback_data' => "bot_quota_{$bot['id']}"]],
                [['text' => '🔙 بازگشت به مدیریت ربات', 'callback_data' => "bot_view_{$bot['id']}"]],
            ],
        ];
        tg_edit($chatId, $msgId, $guideTxt, $kb);
        exit('OK');
    }

    // Pause / Resume
    if (preg_match('/^bot_pause_(\d+)$/', $cbData, $m)) {
        $bot = get_owned_bot((int) $m[1], $fromId, $isAdmin);
        if ($bot) {
            suspend_child_bot($bot, 'suspended');
            $bot['status'] = 'suspended';
            $view = render_bot_detail($bot);
            tg_edit($chatId, $msgId, $view['text'], $view['kb']);
        }
        exit('OK');
    }

    if (preg_match('/^bot_resume_(\d+)$/', $cbData, $m)) {
        $bot = get_owned_bot((int) $m[1], $fromId, $isAdmin);
        if ($bot) {
            if (strtotime((string) $bot['expires_at']) <= time()) {
                tg_send($chatId, '⚠️ اشتراک ماهانه این ربات منقضی شده است. لطفاً ابتدا از دکمه «تمدید اشتراک ۱ ماهه» آن را تمدید کنید.');
                exit('OK');
            }
            resume_child_bot($bot);
            $bot['status'] = 'active';
            $view = render_bot_detail($bot);
            tg_edit($chatId, $msgId, $view['text'], $view['kb']);
        }
        exit('OK');
    }

    // Change token
    if (preg_match('/^bot_chtoken_(\d+)$/', $cbData, $m)) {
        $bot = get_owned_bot((int) $m[1], $fromId, $isAdmin);
        if ($bot) {
            user_set_step($fromId, 'await_update_token', ['bot_id' => (int) $bot['id']]);
            tg_send($chatId, "🔑 توکن جدید ربات @{$bot['bot_username']} را ارسال کنید (یا <code>/cancel</code>):");
        }
        exit('OK');
    }

    // Delete confirmation
    if (preg_match('/^bot_del_ask_(\d+)$/', $cbData, $m)) {
        $bot = get_owned_bot((int) $m[1], $fromId, $isAdmin);
        if ($bot) {
            tg_edit(
                $chatId,
                $msgId,
                "⚠️ <b>هشدار حذف کامل ربات @{$bot['bot_username']}</b>\n\nبا تایید حذف، تمام فایل‌ها و دیتابیس این ربات برای همیشه پاک می‌شوند و قابل بازگشت نیستند. پیشنهاد می‌شود ابتدا بکاپ بگیرید.\n\nآیا مطمئن هستید؟",
                [
                    'inline_keyboard' => [
                        [
                            ['text' => '🗑 بله، حذف شود', 'callback_data' => "bot_del_confirm_{$bot['id']}"],
                            ['text' => '🔙 انصراف', 'callback_data' => "bot_view_{$bot['id']}"],
                        ],
                    ],
                ]
            );
        }
        exit('OK');
    }

    if (preg_match('/^bot_del_confirm_(\d+)$/', $cbData, $m)) {
        $bot = get_owned_bot((int) $m[1], $fromId, $isAdmin);
        if ($bot) {
            delete_child_bot($bot);
            tg_edit($chatId, $msgId, "✅ ربات @{$bot['bot_username']} به‌طور کامل حذف شد.");
        }
        exit('OK');
    }

    // ── Reseller Panel (User) Callbacks ──
    if ($cbData === 'reseller_hub') {
        $v = render_reseller_hub($user);
        tg_edit($chatId, $msgId, $v['text'], $v['kb']);
        exit('OK');
    }

    if (preg_match('/^reseller_plan_(\d+)$/', $cbData, $m)) {
        $plStmt = db()->prepare('SELECT * FROM reseller_plans WHERE id = ? AND is_active = 1 LIMIT 1');
        $plStmt->execute([(int) $m[1]]);
        $plan = $plStmt->fetch();
        if (!$plan) {
            tg_answer($cbId, 'این پلن در دسترس نیست.', true);
            exit('OK');
        }
        $price = (int) $plan['price_toman'];
        $bal   = (int) $user['balance'];
        $desc  = trim((string) ($plan['description'] ?? ''));
        $txt = "💎 <b>جزئیات پلن پنل نمایندگی</b>\n"
            . "━━━━━━━━━━━━━━━━━━━━\n"
            . "📦 نام پلن: <b>" . h((string) $plan['title']) . "</b>\n"
            . "🗂 حجم: <b>" . ((int) ($plan['traffic_gb'] ?? 0) > 0 ? $plan['traffic_gb'] . ' گیگابایت' : 'نامحدود') . "</b>\n"
            . "⏳ مدت اعتبار: <b>{$plan['duration_days']} روز</b>\n"
            . "💰 قیمت: <code>" . fmt_toman($price) . "</code>\n"
            . ($desc !== '' ? "\n<blockquote>📝 " . h($desc) . "</blockquote>\n" : '')
            . "\n💳 موجودی کیف پول شما: <code>" . fmt_toman($bal) . "</code>\n";

        $rows = [];
        if ($bal >= $price) {
            $txt .= "\n✅ موجودی شما کافی است! با کلیک روی دکمه زیر پنل بلافاصله ساخته و تحویل داده می‌شود 👇";
            $rows[] = [['text' => '🚀 تایید و ساخت آنی پنل', 'callback_data' => 'reseller_buy_' . $plan['id'], 'style' => 'success']];
        } else {
            $need = $price - $bal;
            $txt .= "\n⚠️ برای خرید این پلن نیاز به <code>" . fmt_toman($need) . "</code> شارژ بیشتر دارید.";
            $rows[] = [['text' => '💳 شارژ کیف پول', 'callback_data' => 'wallet_charge', 'style' => 'success']];
        }
        $rows[] = [
            ['text' => '🔙 بازگشت به لیست پلن‌ها', 'callback_data' => 'reseller_hub', 'style' => 'primary'],
            ['text' => '🏠 صفحه اصلی', 'callback_data' => 'back_home', 'style' => 'primary'],
        ];
        tg_edit($chatId, $msgId, $txt, ['inline_keyboard' => $rows]);
        exit('OK');
    }

    if (preg_match('/^reseller_buy_(\d+)$/', $cbData, $m)) {
        if (setting_get('reseller_panel_enabled', '1') !== '1') {
            tg_answer($cbId, '🔴 فروش پنل نمایندگی در حال حاضر غیرفعال است.', true);
            $v = render_reseller_hub(user_ensure($fromId), '🔴 فروش پنل نمایندگی در حال حاضر توسط مدیریت غیرفعال است.');
            tg_edit($chatId, $msgId, $v['text'], $v['kb']);
            exit('OK');
        }
        $plStmt = db()->prepare('SELECT * FROM reseller_plans WHERE id = ? AND is_active = 1 LIMIT 1');
        $plStmt->execute([(int) $m[1]]);
        $plan = $plStmt->fetch();
        if (!$plan) {
            tg_answer($cbId, 'پلن یافت نشد.', true);
            exit('OK');
        }
        tg_edit($chatId, $msgId, "⏳ <b>در حال ساخت پنل اختصاصی شما در سرور...</b>\nلطفاً چند ثانیه صبر کنید.");
        try {
            $res = reseller_create_panel($fromId, $plan);
            if (empty($res['ok']) || empty($res['panel'])) {
                $err = (string) ($res['error'] ?? 'خطا در ساخت پنل');
                $v   = render_reseller_hub(user_ensure($fromId), '❌ ' . h($err));
                $ed  = tg_edit($chatId, $msgId, $v['text'], $v['kb']);
                if (empty($ed['ok'])) {
                    tg_send($chatId, $v['text'], $v['kb']);
                }
                exit('OK');
            }
            $panel = $res['panel'];
            $v = render_reseller_panel_detail($panel, '🎉 <b>پنل نمایندگی شما با موفقیت ساخته شد!</b>', false, false);
            $ed = tg_edit($chatId, $msgId, $v['text'], $v['kb']);
            if (empty($ed['ok'])) {
                tg_send($chatId, $v['text'], $v['kb']);
            }
        } catch (Throwable $e) {
            error_log('reseller_buy error: ' . $e->getMessage());
            $v  = render_reseller_hub(user_ensure($fromId), '❌ خطا در ساخت پنل: ' . h($e->getMessage()));
            $ed = tg_edit($chatId, $msgId, $v['text'], $v['kb']);
            if (empty($ed['ok'])) {
                tg_send($chatId, $v['text'], $v['kb']);
            }
            exit('OK');
        }

        if (SUPER_ADMIN_ID > 0 && $fromId !== SUPER_ADMIN_ID) {
            $uTag = !empty($user['username']) ? '@' . $user['username'] : (string) $fromId;
            @tg_send(
                SUPER_ADMIN_ID,
                "🖥 <b>فروش جدید پنل نمایندگی!</b>\n"
                . "👤 خریدار: {$uTag} (<code>{$fromId}</code>)\n"
                . "📦 پلن: <b>" . h((string) $plan['title']) . "</b> (<code>" . fmt_toman((int) $plan['price_toman']) . "</code>)\n"
                . "👤 یوزرنیم پنل: <code>{$panel['username']}</code>"
            );
        }
        exit('OK');
    }

    if (preg_match('/^reseller_my_(\d+)$/', $cbData, $m)) {
        $pStmt = db()->prepare("SELECT * FROM reseller_panels WHERE id = ? AND owner_id = ? AND status != 'deleted' LIMIT 1");
        $pStmt->execute([(int) $m[1], $fromId]);
        $panel = $pStmt->fetch();
        if ($panel) {
            $v = render_reseller_panel_detail($panel);
            tg_edit($chatId, $msgId, $v['text'], $v['kb']);
        }
        exit('OK');
    }

    if (preg_match('/^reseller_del_ask_(\d+)$/', $cbData, $m)) {
        $pId = (int) $m[1];
        $pStmt = db()->prepare("SELECT * FROM reseller_panels WHERE id = ? AND owner_id = ? AND status != 'deleted' LIMIT 1");
        $pStmt->execute([$pId, $fromId]);
        $panel = $pStmt->fetch();
        if ($panel) {
            $txt = "⚠️ <b>تایید حذف پنل نمایندگی</b>\n━━━━━━━━━━━━━━━━━━━━\n"
                . "👤 نام کاربری: <code>" . h((string) $panel['username']) . "</code>\n\n"
                . "❗️ آیا مطمئن هستید که می‌خواهید این پنل و کاربران فعال آن را حذف کنید؟\nاین عملیات قابل بازگشت نیست.";
            $kb = ['inline_keyboard' => [
                [['text' => '✅ بله، پنل من را حذف کن', 'callback_data' => "reseller_del_confirm_{$pId}", 'style' => 'danger']],
                [['text' => '❌ انصراف', 'callback_data' => "reseller_my_{$pId}", 'style' => 'primary']],
            ]];
            tg_edit($chatId, $msgId, $txt, $kb);
        }
        exit('OK');
    }

    if (preg_match('/^reseller_del_confirm_(\d+)$/', $cbData, $m)) {
        $pId = (int) $m[1];
        $pStmt = db()->prepare("SELECT * FROM reseller_panels WHERE id = ? AND owner_id = ? AND status != 'deleted' LIMIT 1");
        $pStmt->execute([$pId, $fromId]);
        $panel = $pStmt->fetch();
        if ($panel) {
            reseller_delete_panel($panel);
            $v = render_reseller_hub(user_ensure($fromId), "🗑 پنل <code>" . h((string) $panel['username']) . "</code> با موفقیت حذف شد.");
            tg_edit($chatId, $msgId, $v['text'], $v['kb']);
        }
        exit('OK');
    }

    if (preg_match('/^reseller_sync_(\d+)$/', $cbData, $m)) {
        $pStmt = db()->prepare("SELECT * FROM reseller_panels WHERE id = ? AND owner_id = ? AND status != 'deleted' LIMIT 1");
        $pStmt->execute([(int) $m[1], $fromId]);
        $panel = $pStmt->fetch();
        if ($panel) {
            $r = reseller_sync_inbounds($panel);
            $note = !empty($r['ok']) ? '✅ اینباندهای جدید روی تمام کاربران پنل شما اعمال شد!' : ('❌ خطا در همگام‌سازی: ' . h((string) ($r['error'] ?? '')));
            $v = render_reseller_panel_detail($panel, $note);
            tg_edit($chatId, $msgId, $v['text'], $v['kb']);
        }
        exit('OK');
    }

    if (preg_match('/^reseller_renew_(\d+)$/', $cbData, $m)) {
        $pStmt = db()->prepare("SELECT * FROM reseller_panels WHERE id = ? AND owner_id = ? AND status != 'deleted' LIMIT 1");
        $pStmt->execute([(int) $m[1], $fromId]);
        $panel = $pStmt->fetch();
        if (!$panel) {
            exit('OK');
        }
        $plStmt = db()->prepare('SELECT * FROM reseller_plans WHERE id = ? LIMIT 1');
        $plStmt->execute([(int) $panel['plan_id']]);
        $plan = $plStmt->fetch();
        if (!$plan) {
            $v = render_reseller_panel_detail($panel, '❌ پلن این پنل یافت نشد.');
            tg_edit($chatId, $msgId, $v['text'], $v['kb']);
            exit('OK');
        }
        $price = (int) $plan['price_toman'];
        $days  = max(1, (int) $plan['duration_days']);
        $debit = $price > 0
            ? wallet_debit($fromId, $price, 'reseller_renew', "تمدید پنل نمایندگی {$panel['username']}")
            : ['ok' => true, 'balance' => (int) $user['balance']];
        if (!$debit['ok']) {
            $v = render_reseller_panel_detail($panel, '⚠️ موجودی کیف پول برای تمدید (<code>' . fmt_toman($price) . '</code>) کافی نیست. لطفاً ابتدا کیف پول را شارژ کنید.');
            tg_edit($chatId, $msgId, $v['text'], $v['kb']);
            exit('OK');
        }
        $baseTs = max(time(), strtotime((string) $panel['expires_at']));
        $newExp = date('Y-m-d H:i:s', $baseTs + ($days * 86400));
        db()->prepare("UPDATE reseller_panels SET expires_at = ?, expiry_notified_stage = 0 WHERE id = ?")->execute([$newExp, (int) $panel['id']]);
        if ($panel['status'] !== 'active') {
            reseller_enable_panel($panel);
        }
        $pStmt->execute([(int) $panel['id'], $fromId]);
        $panel = $pStmt->fetch();
        $v = render_reseller_panel_detail($panel, "✅ <b>پنل با موفقیت برای {$days} روز تمدید و فعال شد!</b>");
        tg_edit($chatId, $msgId, $v['text'], $v['kb']);
        exit('OK');
    }

    if (preg_match('/^reseller_upg_(\d+)$/', $cbData, $m)) {
        $pStmt = db()->prepare("SELECT * FROM reseller_panels WHERE id = ? AND owner_id = ? AND status != 'deleted' LIMIT 1");
        $pStmt->execute([(int) $m[1], $fromId]);
        $panel = $pStmt->fetch();
        if ($panel) {
            $plans = db()->query('SELECT * FROM reseller_plans WHERE is_active = 1 ORDER BY sort_order ASC, price_toman ASC')->fetchAll();
            $rows = [];
            foreach ($plans as $pl) {
                if ((int) $pl['id'] === (int) $panel['plan_id']) {
                    continue;
                }
                $rows[] = [[
                    'text'          => "⬆️ {$pl['title']} — " . fmt_toman((int) $pl['price_toman']),
                    'callback_data' => "reseller_upg_do_{$panel['id']}_{$pl['id']}",
                    'style'         => 'success',
                ]];
            }
            $rows[] = [['text' => '🔙 بازگشت به پنل', 'callback_data' => 'reseller_my_' . $panel['id'], 'style' => 'primary']];
            tg_edit($chatId, $msgId, "⬆️ <b>تغییر / ارتقای پلن پنل <code>{$panel['username']}</code></b>\n\nپلن جدید مورد نظر را انتخاب کنید:", ['inline_keyboard' => $rows]);
        }
        exit('OK');
    }

    if (preg_match('/^reseller_upg_do_(\d+)_(\d+)$/', $cbData, $m)) {
        $pId  = (int) $m[1];
        $plId = (int) $m[2];
        $pStmt = db()->prepare("SELECT * FROM reseller_panels WHERE id = ? AND owner_id = ? AND status != 'deleted' LIMIT 1");
        $pStmt->execute([$pId, $fromId]);
        $panel = $pStmt->fetch();
        $plStmt = db()->prepare('SELECT * FROM reseller_plans WHERE id = ? AND is_active = 1 LIMIT 1');
        $plStmt->execute([$plId]);
        $newPlan = $plStmt->fetch();
        if ($panel && $newPlan) {
            $price = (int) $newPlan['price_toman'];
            $debit = $price > 0
                ? wallet_debit($fromId, $price, 'reseller_upgrade', "ارتقای پنل {$panel['username']} به {$newPlan['title']}")
                : ['ok' => true];
            if (!$debit['ok']) {
                $v = render_reseller_panel_detail($panel, '⚠️ موجودی کیف پول برای تغییر پلن (<code>' . fmt_toman($price) . '</code>) کافی نیست.');
                tg_edit($chatId, $msgId, $v['text'], $v['kb']);
                exit('OK');
            }
            $r = reseller_update_role($panel, $newPlan);
            if (empty($r['ok'])) {
                if ($price > 0) {
                    wallet_credit($fromId, $price, 'reseller_refund', "برگشت وجه خطای تغییر پلن {$panel['username']}");
                }
                $v = render_reseller_panel_detail($panel, '❌ خطا در تغییر پلن: ' . h((string) ($r['error'] ?? '')));
            } else {
                $pStmt->execute([$pId, $fromId]);
                $panel = $pStmt->fetch();
                $v = render_reseller_panel_detail($panel, '✅ پلن پنل شما با موفقیت به <b>' . h((string) $newPlan['title']) . '</b> تغییر یافت!');
            }
            tg_edit($chatId, $msgId, $v['text'], $v['kb']);
        }
        exit('OK');
    }

    // ── Super Admin Callbacks ──
    if ($isAdmin) {
        if ($cbData === 'adm_prem_set_price') {
            user_set_step($fromId, 'adm_await_prem_price');
            $cur = (int) setting_get('premium_bot_price_toman', '0');
            tg_edit(
                $chatId,
                $msgId,
                "💰 <b>تنظیم تعرفه سفارش ربات پریمیوم</b>\n\nتعرفه فعلی: <code>" . fmt_toman($cur) . "</code>\nمبلغ جدید به <b>تومان</b> را ارسال کنید (برای رایگان <code>0</code> بفرستید):",
                ['inline_keyboard' => [[['text' => '❌ انصراف', 'callback_data' => 'adm_prem_list', 'style' => 'danger']]]]
            );
            exit('OK');
        }

        if ($cbData === 'adm_prem_list') {
            $v = render_admin_premium_tokens_list();
            tg_edit($chatId, $msgId, $v['text'], $v['kb']);
            exit('OK');
        }

        if (preg_match('/^adm_prem_view_(\d+)$/', $cbData, $m)) {
            $v = render_admin_premium_token_detail((int) $m[1]);
            tg_edit($chatId, $msgId, $v['text'], $v['kb']);
            exit('OK');
        }

        if (preg_match('/^adm_prem_toggle_(\d+)$/', $cbData, $m)) {
            $reqId = (int) $m[1];
            $rStmt = db()->prepare('SELECT * FROM premium_bot_requests WHERE id = ? LIMIT 1');
            $rStmt->execute([$reqId]);
            $req = $rStmt->fetch();
            if ($req && !empty($req['bot_token'])) {
                $tok = (string) $req['bot_token'];
                if ($req['status'] !== 'disabled') {
                    tg_call_with_token($tok, 'deleteWebhook', ['drop_pending_updates' => true]);
                    $cbStmt = db()->prepare("SELECT * FROM child_bots WHERE bot_token = ? AND status = 'active' LIMIT 1");
                    $cbStmt->execute([$tok]);
                    if ($cb = $cbStmt->fetch()) {
                        suspend_child_bot($cb, 'suspended');
                    }
                    db()->prepare("UPDATE premium_bot_requests SET status = 'disabled' WHERE id = ?")->execute([$reqId]);
                    @tg_send((int) $req['user_id'], "⏸ ربات پریمیوم <b>@{$req['requested_username']}</b> توسط مدیریت موقتاً غیرفعال شد.");
                    $note = '⏸ توکن غیرفعال و وب‌هوک آن قطع شد.';
                } else {
                    $cbStmt = db()->prepare("SELECT * FROM child_bots WHERE bot_token = ? AND status = 'suspended' LIMIT 1");
                    $cbStmt->execute([$tok]);
                    if ($cb = $cbStmt->fetch()) {
                        resume_child_bot($cb);
                    }
                    db()->prepare("UPDATE premium_bot_requests SET status = 'completed' WHERE id = ?")->execute([$reqId]);
                    @tg_send((int) $req['user_id'], "▶️ ربات پریمیوم <b>@{$req['requested_username']}</b> توسط مدیریت مجدداً فعال شد.");
                    $note = '▶️ توکن مجدداً فعال شد.';
                }
                $v = render_admin_premium_token_detail($reqId, $note);
                tg_edit($chatId, $msgId, $v['text'], $v['kb']);
            }
            exit('OK');
        }

        if (preg_match('/^adm_prem_del_(\d+)$/', $cbData, $m)) {
            $reqId = (int) $m[1];
            $rStmt = db()->prepare('SELECT * FROM premium_bot_requests WHERE id = ? LIMIT 1');
            $rStmt->execute([$reqId]);
            $req = $rStmt->fetch();
            if ($req) {
                if (!empty($req['bot_token'])) {
                    tg_call_with_token((string) $req['bot_token'], 'deleteWebhook', ['drop_pending_updates' => true]);
                }
                db()->prepare('DELETE FROM premium_bot_requests WHERE id = ?')->execute([$reqId]);
                $v = render_admin_premium_tokens_list("🗑 توکن و رکورد <b>@{$req['requested_username']}</b> به‌طور کامل حذف شد.");
                tg_edit($chatId, $msgId, $v['text'], $v['kb']);
            }
            exit('OK');
        }

        if (preg_match('/^adm_prem_send_(\d+)$/', $cbData, $m)) {
            $reqId = (int) $m[1];
            $rStmt = db()->prepare('SELECT * FROM premium_bot_requests WHERE id = ? LIMIT 1');
            $rStmt->execute([$reqId]);
            $req = $rStmt->fetch();
            if (!$req) {
                tg_answer($cbId, 'درخواست یافت نشد.', true);
                exit('OK');
            }
            user_set_step($fromId, 'adm_await_prem_token', ['req_id' => $reqId]);
            tg_edit(
                $chatId,
                $msgId,
                "🔑 <b>ارسال توکن ربات پریمیوم (درخواست #{$reqId})</b>\n"
                . "━━━━━━━━━━━━━━━━━━━━\n"
                . "🤖 آیدی درخواستی: <code>@{$req['requested_username']}</code>\n"
                . "👤 کاربر: <code>{$req['user_id']}</code>\n\n"
                . "توکن ربات ساخته‌شده در @BotFather را همینجا ارسال کنید تا بلافاصله برای کاربر فرستاده شود:",
                ['inline_keyboard' => [[['text' => '❌ انصراف', 'callback_data' => 'admin_panel', 'style' => 'danger']]]]
            );
            exit('OK');
        }

        if (preg_match('/^adm_prem_reject_(\d+)$/', $cbData, $m)) {
            $reqId = (int) $m[1];
            $rStmt = db()->prepare('SELECT * FROM premium_bot_requests WHERE id = ? LIMIT 1');
            $rStmt->execute([$reqId]);
            $req = $rStmt->fetch();
            if ($req) {
                $wasPending = $req['status'] === 'pending';
                $paidAmt    = (int) ($req['paid_amount'] ?? 0);
                db()->prepare("UPDATE premium_bot_requests SET status = 'rejected' WHERE id = ?")->execute([$reqId]);
                $refundNote = '';
                if ($wasPending && $paidAmt > 0) {
                    wallet_credit((int) $req['user_id'], $paidAmt, 'premium_bot_refund', "برگشت وجه رد درخواست ربات پریمیوم @{$req['requested_username']}");
                    $refundNote = "\n💰 مبلغ <code>" . fmt_toman($paidAmt) . "</code> به کیف پول شما برگشت داده شد.";
                }
                @tg_send(
                    (int) $req['user_id'],
                    "❌ <b>درخواست ساخت ربات پریمیوم <code>@{$req['requested_username']}</code> تایید نشد.</b>{$refundNote}\n\n"
                    . "احتمالاً این آیدی قبلاً در تلگرام ثبت شده یا امکان ساخت آن وجود نداشت.\n"
                    . "می‌توانید با آیدی دیگری دوباره درخواست ثبت کنید 👇",
                    ['inline_keyboard' => [[['text' => '👑 ثبت مجدد درخواست با آیدی دیگر', 'callback_data' => 'req_premium_bot', 'style' => 'primary']]]]
                );
                tg_edit($chatId, $msgId, "❌ درخواست #{$reqId} (<code>@{$req['requested_username']}</code>) رد شد و به کاربر اطلاع داده شد.");
            }
            exit('OK');
        }

        if ($cbData === 'adm_reseller_hub') {
            $v = render_admin_reseller_hub();
            tg_edit($chatId, $msgId, $v['text'], $v['kb']);
            exit('OK');
        }

        if ($cbData === 'adm_rp_toggle_feature') {
            $cur = setting_get('reseller_panel_enabled', '1') === '1';
            setting_set('reseller_panel_enabled', $cur ? '0' : '1');
            $note = $cur
                ? '🔴 بخش فروش پنل نمایندگی در ربات غیرفعال شد.'
                : '🟢 بخش فروش پنل نمایندگی در ربات فعال شد.';
            $v = render_admin_reseller_hub($note);
            tg_edit($chatId, $msgId, $v['text'], $v['kb']);
            exit('OK');
        }

        if ($cbData === 'adm_rp_set_url') {
            user_set_step($fromId, 'adm_await_rp_url');
            tg_edit(
                $chatId,
                $msgId,
                "🌐 <b>تنظیم آدرس پنل (Base URL)</b>\n\nلینک کامل پنل <code>kashinet-panel</code> را بدون اسلش انتهایی ارسال کنید:\nمثال:\n<code>https://panel.yourdomain.com:2053/basepath</code>",
                ['inline_keyboard' => [[['text' => '❌ انصراف', 'callback_data' => 'adm_reseller_hub', 'style' => 'danger']]]]
            );
            exit('OK');
        }

        if ($cbData === 'adm_rp_set_creds' || $cbData === 'adm_rp_set_token') {
            user_set_step($fromId, 'adm_await_rp_creds');
            tg_edit(
                $chatId,
                $msgId,
                "👤 <b>تنظیم نام کاربری و رمز عبور ادمین کل پنل</b>\n\nبه فرمت <code>username:password</code> ارسال کنید (یا نام کاربری در خط اول و رمز عبور در خط دوم):\n\nمثال:\n<code>admin:MyStrongPass</code>\n\n💡 ربات‌ساز با این مشخصات به <code>/login</code> متصل شده و کوکی سشن مرورگر را دریافت می‌کند.",
                ['inline_keyboard' => [[['text' => '❌ انصراف', 'callback_data' => 'adm_reseller_hub', 'style' => 'danger']]]]
            );
            exit('OK');
        }

        if ($cbData === 'adm_rp_test') {
            if (reseller_panel_username() !== '' && reseller_panel_password() !== '') {
                $lg = reseller_panel_login(true);
                if (empty($lg['ok'])) {
                    $v = render_admin_reseller_hub("❌ <b>خطا در لاگین به پنل:</b> " . h((string) ($lg['error'] ?? 'نامشخص')));
                    tg_edit($chatId, $msgId, $v['text'], $v['kb']);
                    exit('OK');
                }
            }
            $r = reseller_api_request('GET', '/panel/api/admins/get/1');
            if ($r['status'] > 0 && $r['status'] !== 401 && $r['status'] !== 403 && !str_contains(strtolower((string) $r['error']), 'browser session')) {
                $note = "✅ <b>اتصال سشن مرورگر به پنل برقرار است!</b> (HTTP <code>{$r['status']}</code>)";
            } else {
                $note = "❌ <b>خطا در اتصال به پنل:</b> " . h((string) ($r['error'] ?: "HTTP {$r['status']}"));
            }
            $v = render_admin_reseller_hub($note);
            tg_edit($chatId, $msgId, $v['text'], $v['kb']);
            exit('OK');
        }

        if ($cbData === 'adm_rp_plans') {
            $v = render_admin_reseller_plans();
            tg_edit($chatId, $msgId, $v['text'], $v['kb']);
            exit('OK');
        }

        if ($cbData === 'adm_rp_plan_add') {
            user_set_step($fromId, 'adm_await_rpw_title', []);
            tg_edit(
                $chatId,
                $msgId,
                "➕ <b>افزودن پلن جدید نمایندگی</b> — مرحله ۱ از ۶\n━━━━━━━━━━━━━━━━━━━━\n🏷 <b>اسم پلن</b> را بفرستید:\n<i>مثال: نمایندگی ۱۰۰ گیگ</i>",
                ['inline_keyboard' => [[['text' => '❌ انصراف', 'callback_data' => 'adm_rp_plans', 'style' => 'danger']]]]
            );
            exit('OK');
        }

        if ($cbData === 'adm_rpw_skipdesc') {
            $d = !empty($user['step_data']) ? (json_decode((string) $user['step_data'], true) ?: []) : [];
            if (($user['step'] ?? '') === 'adm_await_rpw_desc' && !empty($d['title'])) {
                db()->prepare('INSERT INTO reseller_plans (title, role_id, traffic_gb, price_toman, duration_days, description) VALUES (?, ?, ?, ?, ?, ?)')
                    ->execute([$d['title'], (int) $d['role_id'], (int) $d['gb'], (int) $d['price'], (int) $d['days'], '']);
                user_set_step($fromId, 'none');
                $v = render_admin_reseller_plans('✅ پلن <b>' . h((string) $d['title']) . '</b> با موفقیت اضافه شد.');
            } else {
                $v = render_admin_reseller_plans('❌ جلسه افزودن پلن منقضی شده است.');
            }
            tg_edit($chatId, $msgId, $v['text'], $v['kb']);
            exit('OK');
        }

        if (preg_match('/^adm_rp_plan_view_(\d+)$/', $cbData, $m)) {
            $v = render_admin_reseller_plan_detail((int) $m[1]);
            tg_edit($chatId, $msgId, $v['text'], $v['kb']);
            exit('OK');
        }

        if (preg_match('/^adm_rp_pe_(title|gb|price|days|role|desc)_(\d+)$/', $cbData, $m)) {
            $field = $m[1];
            $pid   = (int) $m[2];
            $prompts = [
                'title' => '🏷 <b>نام جدید پلن</b> را ارسال کنید:',
                'gb'    => '📊 <b>حجم جدید پلن (به گیگابایت)</b> را ارسال کنید (<code>0</code> = نامحدود):',
                'price' => '💰 <b>قیمت جدید پلن (به تومان)</b> را ارسال کنید:',
                'days'  => '⏳ <b>مدت اعتبار جدید (به روز)</b> را ارسال کنید (مثلاً <code>30</code>):',
                'role'  => '🛡 <b>Role ID جدید</b> در پنل <code>kashinet-panel</code> را ارسال کنید:',
                'desc'  => '📝 <b>توضیحات جدید پلن</b> را ارسال کنید (برای پاک کردن <code>-</code> بفرستید):',
            ];
            user_set_step($fromId, 'adm_await_rpe_field', ['plan_id' => $pid, 'field' => $field]);
            tg_edit($chatId, $msgId, $prompts[$field], ['inline_keyboard' => [[['text' => '❌ انصراف', 'callback_data' => "adm_rp_plan_view_{$pid}", 'style' => 'danger']]]]);
            exit('OK');
        }

        if (preg_match('/^adm_rp_plan_toggle_(\d+)$/', $cbData, $m)) {
            $pid = (int) $m[1];
            db()->prepare('UPDATE reseller_plans SET is_active = IF(is_active = 1, 0, 1) WHERE id = ?')->execute([$pid]);
            $v = render_admin_reseller_plan_detail($pid, '✅ وضعیت پلن تغییر کرد.');
            tg_edit($chatId, $msgId, $v['text'], $v['kb']);
            exit('OK');
        }

        if (preg_match('/^adm_rp_plan_del_(\d+)$/', $cbData, $m)) {
            db()->prepare('DELETE FROM reseller_plans WHERE id = ?')->execute([(int) $m[1]]);
            $v = render_admin_reseller_plans('🗑 پلن حذف شد.');
            tg_edit($chatId, $msgId, $v['text'], $v['kb']);
            exit('OK');
        }

        if ($cbData === 'adm_rp_sold') {
            $v = render_admin_reseller_sold();
            tg_edit($chatId, $msgId, $v['text'], $v['kb']);
            exit('OK');
        }

        if (preg_match('/^adm_rp_panel_(\d+)$/', $cbData, $m)) {
            $pStmt = db()->prepare("SELECT * FROM reseller_panels WHERE id = ? AND status != 'deleted' LIMIT 1");
            $pStmt->execute([(int) $m[1]]);
            $panel = $pStmt->fetch();
            if ($panel) {
                $v = render_reseller_panel_detail($panel, null, true);
                tg_edit($chatId, $msgId, $v['text'], $v['kb']);
            }
            exit('OK');
        }

        if (preg_match('/^adm_rp_qtoggle_(\d+)$/', $cbData, $m)) {
            $pId = (int) $m[1];
            $pStmt = db()->prepare("SELECT * FROM reseller_panels WHERE id = ? AND status != 'deleted' LIMIT 1");
            $pStmt->execute([$pId]);
            $panel = $pStmt->fetch();
            if ($panel) {
                if ($panel['status'] === 'active') {
                    reseller_disable_panel($panel, 'suspended');
                    $note = "⏸ پنل <code>{$panel['username']}</code> و کاربران فعالش غیرفعال شدند.";
                    @tg_send((int) $panel['owner_id'], "⏸ پنل نمایندگی شما (<code>{$panel['username']}</code>) توسط مدیریت موقتاً غیرفعال شد.");
                } else {
                    reseller_enable_panel($panel);
                    $note = "▶️ پنل <code>{$panel['username']}</code> و کاربرانش مجدداً فعال شدند.";
                    @tg_send((int) $panel['owner_id'], "▶️ پنل نمایندگی شما (<code>{$panel['username']}</code>) توسط مدیریت مجدداً فعال شد.");
                }
                $v = render_admin_reseller_sold($note);
                tg_edit($chatId, $msgId, $v['text'], $v['kb']);
            }
            exit('OK');
        }

        if (preg_match('/^adm_rp_toggle_(\d+)$/', $cbData, $m)) {
            $pId = (int) $m[1];
            $pStmt = db()->prepare("SELECT * FROM reseller_panels WHERE id = ? AND status != 'deleted' LIMIT 1");
            $pStmt->execute([$pId]);
            $panel = $pStmt->fetch();
            if ($panel) {
                if ($panel['status'] === 'active') {
                    reseller_disable_panel($panel, 'suspended');
                    $note = '⏸ پنل نماینده و کاربران فعالش غیرفعال شدند.';
                    @tg_send((int) $panel['owner_id'], "⏸ پنل نمایندگی شما (<code>{$panel['username']}</code>) توسط مدیریت موقتاً غیرفعال شد.");
                } else {
                    reseller_enable_panel($panel);
                    $note = '▶️ پنل نماینده و کاربرانش مجدداً فعال شدند.';
                    @tg_send((int) $panel['owner_id'], "▶️ پنل نمایندگی شما (<code>{$panel['username']}</code>) توسط مدیریت مجدداً فعال شد.");
                }
                $pStmt->execute([$pId]);
                $panel = $pStmt->fetch();
                $v = render_reseller_panel_detail($panel, $note, true, false);
                tg_edit($chatId, $msgId, $v['text'], $v['kb']);
            }
            exit('OK');
        }

        if (preg_match('/^adm_rp_days_(\d+)_(-?\d+)$/', $cbData, $m)) {
            $pId  = (int) $m[1];
            $days = (int) $m[2];
            $pStmt = db()->prepare("SELECT * FROM reseller_panels WHERE id = ? AND status != 'deleted' LIMIT 1");
            $pStmt->execute([$pId]);
            $panel = $pStmt->fetch();
            if ($panel) {
                $base   = max(time(), strtotime((string) $panel['expires_at']));
                $newExp = date('Y-m-d H:i:s', $base + ($days * 86400));
                db()->prepare('UPDATE reseller_panels SET expires_at = ?, expiry_notified_stage = 0 WHERE id = ?')->execute([$newExp, $pId]);
                if ($days > 0 && $panel['status'] !== 'active') {
                    reseller_enable_panel($panel);
                }
                $pStmt->execute([$pId]);
                $panel = $pStmt->fetch();
                $v = render_reseller_panel_detail($panel, "✅ اعتبار پنل ({$days} روز) بروزرسانی شد.", true);
                tg_edit($chatId, $msgId, $v['text'], $v['kb']);
            }
            exit('OK');
        }

        if (preg_match('/^adm_rp_sync_(\d+)$/', $cbData, $m)) {
            $pStmt = db()->prepare("SELECT * FROM reseller_panels WHERE id = ? AND status != 'deleted' LIMIT 1");
            $pStmt->execute([(int) $m[1]]);
            $panel = $pStmt->fetch();
            if ($panel) {
                $r = reseller_sync_inbounds($panel);
                $note = !empty($r['ok']) ? '✅ اینباندها روی همه کاربران این نماینده همگام‌سازی شدند.' : ('❌ خطا: ' . h((string) ($r['error'] ?? '')));
                $v = render_reseller_panel_detail($panel, $note, true);
                tg_edit($chatId, $msgId, $v['text'], $v['kb']);
            }
            exit('OK');
        }

        if (preg_match('/^adm_rp_del_ask_(\d+)$/', $cbData, $m)) {
            $pId = (int) $m[1];
            $pStmt = db()->prepare("SELECT * FROM reseller_panels WHERE id = ? AND status != 'deleted' LIMIT 1");
            $pStmt->execute([$pId]);
            $panel = $pStmt->fetch();
            if ($panel) {
                $txt = "⚠️ <b>تایید حذف کامل پنل نمایندگی</b>\n━━━━━━━━━━━━━━━━━━━━\n"
                    . "👤 نام کاربری پنل: <code>" . h((string) $panel['username']) . "</code>\n"
                    . "🆔 مالک: <code>{$panel['owner_id']}</code>\n\n"
                    . "❗️ با تایید، این پنل و کاربران فعالش در سرور غیرفعال/حذف شده و از لیست حذف می‌شود.\nاین عملیات قابل بازگشت نیست.";
                $kb = ['inline_keyboard' => [
                    [['text' => '✅ بله، پنل را کامل حذف کن', 'callback_data' => "adm_rp_del_confirm_{$pId}", 'style' => 'danger']],
                    [['text' => '❌ انصراف', 'callback_data' => "adm_rp_panel_{$pId}", 'style' => 'primary']],
                ]];
                tg_edit($chatId, $msgId, $txt, $kb);
            }
            exit('OK');
        }

        if (preg_match('/^adm_rp_del(?:_confirm)?_(\d+)$/', $cbData, $m)) {
            $pId = (int) $m[1];
            $pStmt = db()->prepare("SELECT * FROM reseller_panels WHERE id = ? AND status != 'deleted' LIMIT 1");
            $pStmt->execute([$pId]);
            $panel = $pStmt->fetch();
            if ($panel) {
                reseller_delete_panel($panel);
                @tg_send((int) $panel['owner_id'], "🗑 پنل نمایندگی شما (<code>" . h((string) $panel['username']) . "</code>) توسط مدیریت حذف شد.");
                $v = render_admin_reseller_sold("🗑 پنل <code>" . h((string) $panel['username']) . "</code> با موفقیت از سرور و لیست حذف شد.");
                tg_edit($chatId, $msgId, $v['text'], $v['kb']);
            }
            exit('OK');
        }

        if ($cbData === 'adm_admins_list') {
            $rows = db()->query(
                "SELECT cb.*, u.username AS owner_username, u.first_name AS owner_name
                 FROM child_bots cb
                 LEFT JOIN users u ON u.id = cb.owner_id
                 WHERE cb.status != 'deleted'
                 ORDER BY cb.id DESC
                 LIMIT 30"
            )->fetchAll();

            $btns = [];
            if (!$rows) {
                $txt = "👥 <b>مدیریت ادمین‌ها و ربات‌ها</b>\n━━━━━━━━━━━━━━━━━━━━\n\nهنوز هیچ رباتی ثبت نشده است.";
            } else {
                $txt = "👥 <b>مدیریت ادمین‌ها و ربات‌ها (" . count($rows) . " ربات)</b>\n"
                    . "━━━━━━━━━━━━━━━━━━━━\n"
                    . "روی هر ربات بزنید تا هزینه ماهانه اختصاصی، اشتراک، سقف، کیف پول مالک یا وضعیت آن را مدیریت کنید 👇";
                foreach ($rows as $r) {
                    $uTag   = !empty($r['owner_username']) ? '@' . $r['owner_username'] : (string) $r['owner_id'];
                    $dLeft  = days_left((string) $r['expires_at']);
                    $style  = $r['status'] === 'active' ? 'success' : 'danger';
                    $btns[] = [[
                        'text'          => "@{$r['bot_username']} • {$uTag} • {$dLeft} روز",
                        'callback_data' => 'adm_bot_manage_' . $r['id'],
                        'style'         => $style,
                    ]];
                }
            }
            $btns[] = [['text' => '🗄 بکاپ کلی از همه ربات‌ها', 'callback_data' => 'adm_full_backup', 'style' => 'success']];
            $btns[] = [
                ['text' => '🔙 پنل مدیریت کل', 'callback_data' => 'admin_panel', 'style' => 'primary'],
                ['text' => '🏠 صفحه اصلی', 'callback_data' => 'back_home', 'style' => 'primary'],
            ];
            tg_edit($chatId, $msgId, $txt, ['inline_keyboard' => $btns]);
            exit('OK');
        }

        // Per-Bot Super Admin Management
        if (preg_match('/^adm_bot_manage_(\d+)$/', $cbData, $m)) {
            $bStmt = db()->prepare("SELECT * FROM child_bots WHERE id = ? AND status != 'deleted' LIMIT 1");
            $bStmt->execute([(int) $m[1]]);
            $bot = $bStmt->fetch();
            if ($bot) {
                $v = render_admin_bot_control($bot);
                tg_edit($chatId, $msgId, $v['text'], $v['kb']);
            }
            exit('OK');
        }

        if (preg_match('/^adm_bot_price_(\d+)$/', $cbData, $m)) {
            $bId = (int) $m[1];
            user_set_step($fromId, 'adm_await_bot_price', ['bot_id' => $bId]);
            $cur = get_bot_monthly_price($bId);
            tg_edit(
                $chatId,
                $msgId,
                "💰 <b>تنظیم هزینه ماهانه اختصاصی این ربات</b>\n\nتعرفه فعلی این ربات: <code>" . fmt_toman($cur) . "</code>\nمبلغ جدید را به تومان ارسال کنید (یا <code>0</code> برای بازگشت به تعرفه پیش‌فرض کل):",
                ['inline_keyboard' => [[['text' => '❌ انصراف و بازگشت', 'callback_data' => "adm_bot_manage_{$bId}", 'style' => 'danger']]]]
            );
            exit('OK');
        }

        if (preg_match('/^adm_bot_days_(\d+)_(-?\d+)$/', $cbData, $m)) {
            $bId  = (int) $m[1];
            $days = (int) $m[2];
            $bStmt = db()->prepare("SELECT * FROM child_bots WHERE id = ? AND status != 'deleted' LIMIT 1");
            $bStmt->execute([$bId]);
            $bot = $bStmt->fetch();
            if ($bot) {
                $baseTs = max(time(), strtotime((string) $bot['expires_at']));
                $newTs  = max(time() - 60, $baseTs + ($days * 86400));
                $newExp = date('Y-m-d H:i:s', $newTs);
                db()->prepare('UPDATE child_bots SET expires_at = ?, expiry_notified_stage = 0 WHERE id = ?')->execute([$newExp, $bId]);
                if ($days > 0 && $bot['status'] !== 'active') {
                    resume_child_bot($bot);
                }
                $bStmt->execute([$bId]);
                $bot = $bStmt->fetch();
                $v = render_admin_bot_control($bot, ($days > 0 ? "✅ {$days} روز به اشتراک اضافه شد." : "⚠️ " . abs($days) . " روز از اشتراک کسر شد."));
                tg_edit($chatId, $msgId, $v['text'], $v['kb']);
            }
            exit('OK');
        }

        if (preg_match('/^adm_bot_quota_(\d+)$/', $cbData, $m)) {
            $bId = (int) $m[1];
            user_set_step($fromId, 'adm_await_single_bot_quota', ['bot_id' => $bId]);
            tg_edit(
                $chatId,
                $msgId,
                "🎁 <b>افزایش/کاهش سقف تایید خودکار این ربات</b>\n\nمبلغ به تومان را ارسال کنید (مثبت برای افزایش مثل <code>2000000</code>، منفی برای کاهش مثل <code>-500000</code>):",
                ['inline_keyboard' => [[['text' => '❌ انصراف و بازگشت', 'callback_data' => "adm_bot_manage_{$bId}", 'style' => 'danger']]]]
            );
            exit('OK');
        }

        if (preg_match('/^adm_bot_wallet_(\d+)$/', $cbData, $m)) {
            $bId = (int) $m[1];
            user_set_step($fromId, 'adm_await_single_bot_wallet', ['bot_id' => $bId]);
            tg_edit(
                $chatId,
                $msgId,
                "💵 <b>افزایش/کاهش موجودی کیف پول مالک این ربات</b>\n\nمبلغ به تومان را ارسال کنید (مثبت برای شارژ، منفی برای کسر):",
                ['inline_keyboard' => [[['text' => '❌ انصراف و بازگشت', 'callback_data' => "adm_bot_manage_{$bId}", 'style' => 'danger']]]]
            );
            exit('OK');
        }

        if (preg_match('/^adm_bot_toggle_(\d+)$/', $cbData, $m)) {
            $bId = (int) $m[1];
            $bStmt = db()->prepare("SELECT * FROM child_bots WHERE id = ? AND status != 'deleted' LIMIT 1");
            $bStmt->execute([$bId]);
            $bot = $bStmt->fetch();
            if ($bot) {
                if ($bot['status'] === 'active') {
                    suspend_child_bot($bot, 'suspended');
                    $note = '⏸ ربات متوقف شد.';
                } else {
                    resume_child_bot($bot);
                    $note = '▶️ ربات فعال شد.';
                }
                $bStmt->execute([$bId]);
                $bot = $bStmt->fetch();
                $v = render_admin_bot_control($bot, $note);
                tg_edit($chatId, $msgId, $v['text'], $v['kb']);
            }
            exit('OK');
        }

        if (preg_match('/^adm_bot_backup_(\d+)$/', $cbData, $m)) {
            $bId = (int) $m[1];
            $bStmt = db()->prepare("SELECT * FROM child_bots WHERE id = ? AND status != 'deleted' LIMIT 1");
            $bStmt->execute([$bId]);
            $bot = $bStmt->fetch();
            if ($bot) {
                $res = backup_child_bot($bot, false);
                if (!empty($res['ok']) && is_file((string) $res['file'])) {
                    tg_send_document($chatId, (string) $res['file'], "🗄 بکاپ ربات @{$bot['bot_username']}", basename((string) $res['file']));
                }
            }
            exit('OK');
        }

        if (preg_match('/^adm_bot_ban_(\d+)$/', $cbData, $m)) {
            $bId = (int) $m[1];
            $bStmt = db()->prepare("SELECT * FROM child_bots WHERE id = ? AND status != 'deleted' LIMIT 1");
            $bStmt->execute([$bId]);
            $bot = $bStmt->fetch();
            if ($bot && (int) $bot['owner_id'] !== SUPER_ADMIN_ID) {
                $oRow = user_ensure((int) $bot['owner_id']);
                $newBan = (int) $oRow['is_banned'] === 1 ? 0 : 1;
                db()->prepare('UPDATE users SET is_banned = ? WHERE id = ?')->execute([$newBan, (int) $bot['owner_id']]);
                $v = render_admin_bot_control($bot, $newBan === 1 ? '🚫 مالک ربات بن شد.' : '✅ مالک ربات آنبن شد.');
                tg_edit($chatId, $msgId, $v['text'], $v['kb']);
            }
            exit('OK');
        }

        if (preg_match('/^adm_bot_trial_reset_(\d+)$/', $cbData, $m)) {
            $bId = (int) $m[1];
            $bStmt = db()->prepare("SELECT * FROM child_bots WHERE id = ? AND status != 'deleted' LIMIT 1");
            $bStmt->execute([$bId]);
            $bot = $bStmt->fetch();
            if ($bot) {
                $oId = (int) $bot['owner_id'];
                db()->prepare('UPDATE users SET trial_used = 0 WHERE id = ?')->execute([$oId]);
                if ($oId > 0 && $oId !== SUPER_ADMIN_ID) {
                    @tg_send($oId, "🎁 امکان دریافت <b>تست رایگان ۲۴ ساعته ربات</b> برای حساب شما توسط مدیریت مجدداً فعال شد!");
                }
                $v = render_admin_bot_control($bot, '✅ تست رایگان ۲۴ ساعته مالک ربات صفر (فعال) شد.');
                tg_edit($chatId, $msgId, $v['text'], $v['kb']);
            }
            exit('OK');
        }

        // Convert Child Bot Type (VPN <-> Shop) with 2-Step Confirmation
        if (preg_match('/^adm_bot_switch_ask_(\d+)$/', $cbData, $m)) {
            $bId = (int) $m[1];
            $bStmt = db()->prepare("SELECT * FROM child_bots WHERE id = ? AND status != 'deleted' LIMIT 1");
            $bStmt->execute([$bId]);
            $bot = $bStmt->fetch();
            if ($bot) {
                $isShop = (($bot['bot_type'] ?? 'vpn') === 'shop');
                $fromLabel = $isShop ? '🛒 فروشگاهی (Shop)' : '🛡 فروش VPN (KashiBot)';
                $toLabel   = $isShop ? '🛡 فروش VPN (KashiBot)' : '🛒 فروشگاهی (Shop)';
                $txt = "🔀 <b>تایید تغییر نوع ربات @{$bot['bot_username']}</b>\n"
                    . "━━━━━━━━━━━━━━━━━━━━\n"
                    . "📌 نوع فعلی: <b>{$fromLabel}</b>\n"
                    . "🎯 نوع جدید: <b>{$toLabel}</b>\n\n"
                    . "✅ <b>حفظ می‌شود:</b> توکن، آیدی ربات، مالک، اعتبار اشتراک و سقف تایید خودکار پیامک.\n"
                    . "⚠️ <b>بازسازی می‌شود:</b> فایل‌ها و جداول داخلی دیتابیس با هسته جدید جایگزین می‌شوند.\n\n"
                    . "💡 <i>در صورت نیاز، ابتدا دکمه «بکاپ فوری» را بزنید.</i>";
                $kb = [
                    'inline_keyboard' => [
                        [['text' => '🗄 ابتدا بکاپ فوری بگیر', 'callback_data' => "adm_bot_backup_{$bId}", 'style' => 'primary']],
                        [['text' => '🔀 بله، تبدیل نوع ربات انجام شود', 'callback_data' => "adm_bot_switch_confirm_{$bId}", 'style' => 'danger']],
                        [['text' => '↩️ انصراف و بازگشت', 'callback_data' => "adm_bot_manage_{$bId}", 'style' => 'success']],
                    ],
                ];
                tg_edit($chatId, $msgId, $txt, $kb);
            }
            exit('OK');
        }

        if (preg_match('/^adm_bot_switch_confirm_(\d+)$/', $cbData, $m)) {
            $bId = (int) $m[1];
            tg_edit($chatId, $msgId, "⏳ <b>در حال تبدیل هسته و بازسازی جداول ربات...</b>\nلطفاً چند ثانیه صبر کنید.");
            $res = convert_child_bot_type($bId);
            $bStmt = db()->prepare("SELECT * FROM child_bots WHERE id = ? AND status != 'deleted' LIMIT 1");
            $bStmt->execute([$bId]);
            $bot = $bStmt->fetch();
            if (!empty($res['ok']) && $bot) {
                $newLabel = $res['new_type'] === 'shop' ? '🛒 فروشگاهی (Shop)' : '🛡 فروش VPN (KashiBot)';
                $oId = (int) $bot['owner_id'];
                if ($oId > 0 && $oId !== SUPER_ADMIN_ID) {
                    $wpNote = '';
                    if (!empty($res['webpanel_url'])) {
                        $wpNote = "\n\n🌐 <b>پنل وب مدیریت اختصاصی شما:</b>\n<code>{$res['webpanel_url']}</code>\n👤 یوزرنیم: <code>{$res['webpanel_user']}</code> | 🔑 رمز: <code>{$res['webpanel_pass']}</code>";
                    }
                    @tg_send($oId, "🔀 نوع ربات <b>@{$bot['bot_username']}</b> توسط مدیریت به <b>{$newLabel}</b> تبدیل و راه‌اندازی شد.{$wpNote}");
                }
                $notice = "✅ نوع ربات با موفقیت به <b>{$newLabel}</b> تبدیل شد!";
                if (!empty($res['webpanel_url'])) {
                    $notice .= "\n🌐 پنل وب: <code>{$res['webpanel_url']}</code>\n👤 <code>{$res['webpanel_user']}</code> | 🔑 <code>{$res['webpanel_pass']}</code>";
                }
                $v = render_admin_bot_control($bot, $notice);
                tg_edit($chatId, $msgId, $v['text'], $v['kb']);
            } else {
                $errMsg = '❌ خطا در تبدیل ربات: ' . h((string) ($res['error'] ?? 'نامشخص'));
                if ($bot) {
                    $v = render_admin_bot_control($bot, $errMsg);
                    tg_edit($chatId, $msgId, $v['text'], $v['kb']);
                } else {
                    tg_edit($chatId, $msgId, $errMsg);
                }
            }
            exit('OK');
        }

        // Full Child Bot Deletion (2-Step Confirmation)
        if (preg_match('/^adm_bot_del_ask_(\d+)$/', $cbData, $m)) {
            $bId = (int) $m[1];
            $bStmt = db()->prepare("SELECT * FROM child_bots WHERE id = ? AND status != 'deleted' LIMIT 1");
            $bStmt->execute([$bId]);
            $bot = $bStmt->fetch();
            if ($bot) {
                $txt = "⚠️ <b>تایید حذف کامل ربات مشتری</b>\n"
                    . "━━━━━━━━━━━━━━━━━━━━\n"
                    . "🤖 ربات: <b>@{$bot['bot_username']}</b>\n"
                    . "👤 مالک: <code>{$bot['owner_id']}</code>\n"
                    . "🗄 دیتابیس: <code>{$bot['db_name']}</code>\n\n"
                    . "<blockquote>❗ با تایید این گزینه، وب‌هوک ربات قطع شده، تمام فایل‌ها، دیتابیس اختصاصی و رکورد این ربات <b>برای همیشه حذف می‌شوند</b> و قابل بازگشت نیستند.</blockquote>";
                $kb = [
                    'inline_keyboard' => [
                        [['text' => '🗑 بله، برای همیشه حذف شود', 'callback_data' => "adm_bot_del_confirm_{$bId}", 'style' => 'danger']],
                        [['text' => '↩️ انصراف و بازگشت', 'callback_data' => "adm_bot_manage_{$bId}", 'style' => 'primary']],
                    ],
                ];
                tg_edit($chatId, $msgId, $txt, $kb);
            }
            exit('OK');
        }

        if (preg_match('/^adm_bot_del_confirm_(\d+)$/', $cbData, $m)) {
            $bId = (int) $m[1];
            $bStmt = db()->prepare("SELECT * FROM child_bots WHERE id = ? AND status != 'deleted' LIMIT 1");
            $bStmt->execute([$bId]);
            $bot = $bStmt->fetch();
            if ($bot) {
                $botUsername = (string) $bot['bot_username'];
                $ownerId     = (int) $bot['owner_id'];
                delete_child_bot($bot);
                if ($ownerId > 0 && $ownerId !== SUPER_ADMIN_ID) {
                    @tg_send($ownerId, "⚠️ ربات <b>@{$botUsername}</b> توسط مدیریت سیستم به‌طور کامل حذف شد.");
                }
                $panel = render_admin_panel("🗑 ربات <b>@{$botUsername}</b> (فایل‌ها + دیتابیس + وب‌هوک) به‌طور کامل حذف شد.");
                tg_edit($chatId, $msgId, $panel['text'], $panel['kb']);
            } else {
                $panel = render_admin_panel('❌ ربات مورد نظر یافت نشد یا قبلاً حذف شده است.');
                tg_edit($chatId, $msgId, $panel['text'], $panel['kb']);
            }
            exit('OK');
        }

        // Full Member Users Management
        if (preg_match('/^adm_users_page_(\d+)$/', $cbData, $m)) {
            $v = render_admin_users_page((int) $m[1]);
            tg_edit($chatId, $msgId, $v['text'], $v['kb']);
            exit('OK');
        }

        if ($cbData === 'adm_user_search') {
            user_set_step($fromId, 'adm_await_user_search');
            tg_edit(
                $chatId,
                $msgId,
                "🔎 <b>جستجوی کاربر عضو</b>\n\nآیدی عددی کاربر (مثلاً <code>273009289</code>) یا یوزرنیم تلگرام (مثلاً <code>@username</code>) یا قسمتی از نام او را ارسال کنید:",
                ['inline_keyboard' => [[['text' => '❌ انصراف و بازگشت', 'callback_data' => 'adm_users_page_0', 'style' => 'danger']]]]
            );
            exit('OK');
        }

        if (preg_match('/^adm_user_manage_(\d+)$/', $cbData, $m)) {
            $v = render_admin_user_control((int) $m[1]);
            tg_edit($chatId, $msgId, $v['text'], $v['kb']);
            exit('OK');
        }

        if (preg_match('/^adm_user_wallet_(\d+)$/', $cbData, $m)) {
            $tId = (int) $m[1];
            user_set_step($fromId, 'adm_await_user_wallet', ['target_id' => $tId]);
            tg_edit(
                $chatId,
                $msgId,
                "💵 <b>تغییر موجودی کیف پول کاربر <code>{$tId}</code></b>\n\nمبلغ به تومان را ارسال کنید (مثبت برای شارژ مثل <code>500000</code>، منفی برای کسر مثل <code>-100000</code>):",
                ['inline_keyboard' => [[['text' => '❌ انصراف و بازگشت', 'callback_data' => "adm_user_manage_{$tId}", 'style' => 'danger']]]]
            );
            exit('OK');
        }

        if (preg_match('/^adm_user_ban_(\d+)$/', $cbData, $m)) {
            $tId = (int) $m[1];
            if ($tId !== SUPER_ADMIN_ID) {
                $uRow = user_get($tId);
                if ($uRow) {
                    $newBan = (int) $uRow['is_banned'] === 1 ? 0 : 1;
                    db()->prepare('UPDATE users SET is_banned = ? WHERE id = ?')->execute([$newBan, $tId]);
                    $v = render_admin_user_control($tId, $newBan === 1 ? '🚫 کاربر با موفقیت بن شد.' : '✅ کاربر با موفقیت آنبن شد.');
                    tg_edit($chatId, $msgId, $v['text'], $v['kb']);
                }
            }
            exit('OK');
        }

        if (preg_match('/^adm_user_trial_reset_(\d+)$/', $cbData, $m)) {
            $tId = (int) $m[1];
            db()->prepare('UPDATE users SET trial_used = 0 WHERE id = ?')->execute([$tId]);
            if ($tId !== SUPER_ADMIN_ID) {
                @tg_send($tId, "🎁 امکان دریافت <b>تست رایگان ۲۴ ساعته ربات</b> برای حساب شما توسط مدیریت مجدداً فعال شد!");
            }
            $v = render_admin_user_control($tId, '✅ تست رایگان ۲۴ ساعته کاربر با موفقیت صفر (فعال) شد.');
            tg_edit($chatId, $msgId, $v['text'], $v['kb']);
            exit('OK');
        }

        if (preg_match('/^adm_user_trial_lock_(\d+)$/', $cbData, $m)) {
            $tId = (int) $m[1];
            db()->prepare('UPDATE users SET trial_used = 1 WHERE id = ?')->execute([$tId]);
            $v = render_admin_user_control($tId, '🔒 تست رایگان کاربر به وضعیت مصرف‌شده تغییر یافت.');
            tg_edit($chatId, $msgId, $v['text'], $v['kb']);
            exit('OK');
        }

        if (preg_match('/^adm_user_del_ask_(\d+)$/', $cbData, $m)) {
            $tId = (int) $m[1];
            if ($tId === SUPER_ADMIN_ID) {
                tg_answer($cbId, 'امکان حذف ادمین کل وجود ندارد.', true);
                exit('OK');
            }
            $uRow = user_get($tId);
            if ($uRow) {
                $bCntStmt = db()->prepare("SELECT COUNT(*) FROM child_bots WHERE owner_id = ? AND status != 'deleted'");
                $bCntStmt->execute([$tId]);
                $bCnt = (int) $bCntStmt->fetchColumn();
                $uTag = !empty($uRow['username']) ? '@' . h((string) $uRow['username']) : h((string) ($uRow['first_name'] ?: 'کاربر'));
                $txt = "⚠️ <b>تایید حذف کامل کاربر از ربات‌ساز</b>\n"
                    . "━━━━━━━━━━━━━━━━━━━━\n"
                    . "👤 کاربر: <b>{$uTag}</b> (<code>{$tId}</code>)\n"
                    . "🤖 ربات‌های متصل که حذف می‌شوند: <b>{$bCnt} عدد</b>\n\n"
                    . "<blockquote>❗ با تایید این گزینه، تمام ربات‌های این کاربر (فایل‌ها + دیتابیس + وب‌هوک) و همچنین حساب کاربری او <b>برای همیشه حذف می‌شوند</b>.</blockquote>";
                $kb = [
                    'inline_keyboard' => [
                        [['text' => '🗑 بله، کاربر و ربات‌هایش حذف شوند', 'callback_data' => "adm_user_del_confirm_{$tId}", 'style' => 'danger']],
                        [['text' => '↩️ انصراف و بازگشت', 'callback_data' => "adm_user_manage_{$tId}", 'style' => 'primary']],
                    ],
                ];
                tg_edit($chatId, $msgId, $txt, $kb);
            }
            exit('OK');
        }

        if (preg_match('/^adm_user_del_confirm_(\d+)$/', $cbData, $m)) {
            $tId = (int) $m[1];
            $res = delete_user_completely($tId);
            if (!empty($res['ok'])) {
                $v = render_admin_users_page(0, "🗑 کاربر <code>{$tId}</code> و <b>{$res['deleted_bots']}</b> ربات متصل به او به‌طور کامل حذف شدند.");
            } else {
                $v = render_admin_users_page(0, '❌ ' . ($res['error'] ?? 'خطا در حذف کاربر.'));
            }
            tg_edit($chatId, $msgId, $v['text'], $v['kb']);
            exit('OK');
        }

        // Force Join Settings
        if ($cbData === 'adm_force_join') {
            $en   = setting_get('force_join_enabled', '0') === '1';
            $chan = setting_get('force_join_channel', 'تنظیم نشده');
            $link = setting_get('force_join_link', 'خودکار');
            $txt = "🔒 <b>تنظیمات عضویت اجباری در کانال</b>\n"
                . "━━━━━━━━━━━━━━━━━━━━\n"
                . "📌 وضعیت: " . ($en ? '✅ روشن' : '❌ خاموش') . "\n"
                . "📢 کانال: <code>" . h($chan) . "</code>\n"
                . "🔗 لینک دعوت: <code>" . h($link) . "</code>\n\n"
                . "⚠️ <i>ربات مادر باید در کانال مورد نظر ادمین باشد.</i>";
            $kb = [
                'inline_keyboard' => [
                    [['text' => $en ? '❌ خاموش کردن عضویت اجباری' : '✅ روشن کردن عضویت اجباری', 'callback_data' => 'adm_fj_toggle', 'style' => $en ? 'danger' : 'success']],
                    [['text' => '📢 تنظیم کانال عضویت اجباری', 'callback_data' => 'adm_fj_set', 'style' => 'primary']],
                    [['text' => '🔙 پنل مدیریت کل', 'callback_data' => 'admin_panel', 'style' => 'primary']],
                ],
            ];
            tg_edit($chatId, $msgId, $txt, $kb);
            exit('OK');
        }

        if ($cbData === 'adm_fj_toggle') {
            $next = setting_get('force_join_enabled', '0') === '1' ? '0' : '1';
            setting_set('force_join_enabled', $next);
            $panel = render_admin_panel($next === '1' ? '✅ عضویت اجباری روشن شد.' : '❌ عضویت اجباری خاموش شد.');
            tg_edit($chatId, $msgId, $panel['text'], $panel['kb']);
            exit('OK');
        }

        if ($cbData === 'adm_fj_set') {
            user_set_step($fromId, 'adm_await_fj_channel');
            tg_edit(
                $chatId,
                $msgId,
                "📢 <b>تنظیم کانال عضویت اجباری</b>\n\nآیدی کانال (مثلاً <code>@MyChannel</code> یا آیدی عددی <code>-1001234567890</code>) را ارسال کنید.\nاگر کانال خصوصی است، در خط دوم لینک دعوت را بفرستید:\n\n<code>@MyChannel</code>\nیا:\n<code>-1001234567890\nhttps://t.me/+abcdef</code>",
                ['inline_keyboard' => [[['text' => '❌ انصراف', 'callback_data' => 'adm_force_join', 'style' => 'danger']]]]
            );
            exit('OK');
        }

        // Premium Channel Post Builder (with animated emojis + colored inline buttons)
        if ($cbData === 'adm_channel_post') {
            $ch    = trim(setting_get('post_channel', ''));
            $packs = get_imported_emoji_packs();
            $totalEmojis = count(get_merged_premium_emoji_map());
            $txt = "✨ <b>ارسال پست با ایموجی پریمیوم و دکمه شیشه‌ای به کانال</b>\n"
                . "━━━━━━━━━━━━━━━━━━━━\n"
                . "📢 کانال مقصد فعلی: <code>" . h($ch !== '' ? $ch : 'تنظیم نشده') . "</code>\n"
                . "🎨 پک‌های ایموجی فعال: <b>" . (count($packs) + 1) . " پک</b> (<b>{$totalEmojis}</b> ایموجی متحرک)\n\n"
                . "<blockquote>🔥 هر ایموجی از پک‌های فعال را در متن پست بگذارید، به‌صورت خودکار به <b>ایموجی متحرک پریمیوم</b> تبدیل می‌شود!</blockquote>";
            $rows = [];
            if ($ch !== '') {
                $rows[] = [['text' => '📝 ساخت و ارسال پست جدید', 'callback_data' => 'adm_post_compose', 'style' => 'success']];
            }
            $rows[] = [
                ['text' => '🎨 پک‌های ایموجی پریمیوم (' . (count($packs) + 1) . ')', 'callback_data' => 'adm_emoji_packs', 'style' => 'primary'],
                ['text' => '📢 تنظیم کانال مقصد', 'callback_data' => 'adm_post_set_ch', 'style' => 'primary'],
            ];
            $rows[] = [['text' => '🔙 پنل مدیریت کل', 'callback_data' => 'admin_panel', 'style' => 'primary']];
            tg_edit($chatId, $msgId, $txt, ['inline_keyboard' => $rows]);
            exit('OK');
        }

        // Premium Emoji Packs Manager (Built-in + 1-click official packs + custom t.me/addemoji/ import)
        if ($cbData === 'adm_emoji_packs') {
            $packs = get_imported_emoji_packs();
            $total = count(get_merged_premium_emoji_map());
            $txt = "🎨 <b>مدیریت پکیج‌های ایموجی پریمیوم</b>\n"
                . "━━━━━━━━━━━━━━━━━━━━\n"
                . "📊 کل ایموجی‌های متحرک فعال: <b>{$total} ایموجی</b>\n\n"
                . "از دکمه‌های زیر می‌توانید پک‌های معروف تلگرام را با <b>یک کلیک</b> اضافه کنید یا لینک هر پک دلخواه (<code>t.me/addemoji/...</code>) را ایمپورت نمایید 👇";

            $rows = [
                [['text' => '➕ ایمپورت پک دلخواه (لینک t.me/addemoji/...)', 'callback_data' => 'adm_emoji_import', 'style' => 'success']],
                [
                    ['text' => '📥 نصب پک TgAndroidIcons', 'callback_data' => 'adm_emoji_quick_TgAndroidIcons', 'style' => 'primary'],
                    ['text' => '📥 نصب پک tgmacicons', 'callback_data' => 'adm_emoji_quick_tgmacicons', 'style' => 'primary'],
                ],
                [
                    ['text' => '📥 نصب پک NewsEmoji', 'callback_data' => 'adm_emoji_quick_NewsEmoji', 'style' => 'primary'],
                    ['text' => '📥 نصب پک RoboEmoji', 'callback_data' => 'adm_emoji_quick_RoboEmoji', 'style' => 'primary'],
                ],
                [
                    ['text' => '📥 نصب پک FinanceEmoji', 'callback_data' => 'adm_emoji_quick_FinanceEmoji', 'style' => 'primary'],
                    ['text' => '📥 نصب پک RestrictedEmoji', 'callback_data' => 'adm_emoji_quick_RestrictedEmoji', 'style' => 'primary'],
                ],
                [['text' => '📋 کپی همه ایموجی‌های فعال (' . $total . ')', 'copy_text' => ['text' => implode(' ', array_slice(array_keys(get_merged_premium_emoji_map()), 0, 80))], 'style' => 'success']],
            ];

            foreach ($packs as $pName => $pInfo) {
                $rows[] = [[
                    'text'          => "🗑 حذف پک {$pInfo['title']} ({$pInfo['count']} ایموجی)",
                    'callback_data' => 'adm_emoji_del_' . $pName,
                    'style'         => 'danger',
                ]];
            }
            $rows[] = [
                ['text' => '📝 ساخت پست جدید', 'callback_data' => 'adm_post_compose', 'style' => 'success'],
                ['text' => '🔙 بازگشت', 'callback_data' => 'adm_channel_post', 'style' => 'primary'],
            ];
            tg_edit($chatId, $msgId, $txt, ['inline_keyboard' => $rows]);
            exit('OK');
        }

        if (preg_match('/^adm_emoji_quick_([A-Za-z0-9_]+)$/', $cbData, $m)) {
            $res = import_telegram_emoji_pack($m[1]);
            $note = !empty($res['ok'])
                ? "✅ پک <b>" . h((string) $res['title']) . "</b> با <b>{$res['count']} ایموجی متحرک</b> اضافه شد!\n\nنمونه: {$res['sample']}"
                : '❌ ' . h((string) ($res['error'] ?? 'خطا در ایمپورت پک'));
            tg_edit(
                $chatId,
                $msgId,
                $note,
                [
                    'inline_keyboard' => [
                        [['text' => '🎨 بازگشت به پک‌های ایموجی', 'callback_data' => 'adm_emoji_packs', 'style' => 'primary']],
                        [['text' => '📝 ساخت پست با این ایموجی‌ها', 'callback_data' => 'adm_post_compose', 'style' => 'success']],
                    ],
                ]
            );
            exit('OK');
        }

        if ($cbData === 'adm_emoji_import') {
            user_set_step($fromId, 'adm_await_emoji_pack');
            tg_edit(
                $chatId,
                $msgId,
                "📥 <b>ایمپورت پک ایموجی پریمیوم دلخواه</b>\n\nلینک پک ایموجی تلگرام (مثل <code>https://t.me/addemoji/NewsEmoji</code>) یا نام کوتاه پک را ارسال کنید تا تمام ایموجی‌های آن خودکار به ربات اضافه شوند:",
                ['inline_keyboard' => [[['text' => '❌ انصراف', 'callback_data' => 'adm_emoji_packs', 'style' => 'danger']]]]
            );
            exit('OK');
        }

        if (preg_match('/^adm_emoji_del_([A-Za-z0-9_]+)$/', $cbData, $m)) {
            $packs = get_imported_emoji_packs();
            unset($packs[$m[1]]);
            setting_set('custom_emoji_packs', json_encode($packs, JSON_UNESCAPED_UNICODE));
            tg_edit(
                $chatId,
                $msgId,
                "🗑 پک <code>" . h($m[1]) . "</code> حذف شد.",
                [['inline_keyboard' => [[['text' => '🎨 بازگشت به پک‌های ایموجی', 'callback_data' => 'adm_emoji_packs', 'style' => 'primary']]]]][0]
            );
            exit('OK');
        }

        if ($cbData === 'adm_post_set_ch') {
            user_set_step($fromId, 'adm_await_post_ch');
            tg_edit(
                $chatId,
                $msgId,
                "📢 آیدی کانال مقصد را ارسال کنید (مثلاً <code>@MyChannel</code> یا <code>-1001234567890</code>).\n⚠️ مطمئن شوید ربات در کانال ادمین با دسترسی ارسال پست است:",
                ['inline_keyboard' => [[['text' => '❌ انصراف', 'callback_data' => 'adm_channel_post', 'style' => 'danger']]]]
            );
            exit('OK');
        }

        if ($cbData === 'adm_post_compose') {
            user_set_step($fromId, 'adm_await_post_body');
            tg_edit(
                $chatId,
                $msgId,
                "📝 <b>مرحله ۱ — محتوای پست:</b>\n\n"
                . "متن پست (یا عکس همراه با کپشن) را ارسال کنید.\n\n"
                . "<blockquote>✨ <b>لیست ایموجی‌های پریمیوم (جایگزینی خودکار):</b>\n"
                . "⚡️ سرعت | 🚀 راه‌اندازی | 💎 الماس | 🔥 ویژه | ✅ تایید\n"
                . "📦 بسته | 💳 پرداخت | 👑 مدیریت | 🎁 هدیه | 📖 آموزش\n"
                . "🔗 لینک | ⭐️ ستاره | 🛡 امنیت | ♻️ تمدید\n\n"
                . "کپی سریع همه: <code>⚡️ 🚀 💎 🔥 ✅ 📦 💳 👑 🎁 📖 🔗 ⭐️ 🛡 ♻️</code></blockquote>",
                [
                    'inline_keyboard' => [
                        [['text' => '📋 کپی لیست ایموجی‌های پریمیوم', 'copy_text' => ['text' => '⚡️ 🚀 💎 🔥 ✅ 📦 💳 👑 🎁 📖 🔗 ⭐️ 🛡 ♻️'], 'style' => 'primary']],
                        [['text' => '❌ انصراف', 'callback_data' => 'adm_channel_post', 'style' => 'danger']],
                    ],
                ]
            );
            exit('OK');
        }

        if ($cbData === 'adm_post_add_btn') {
            $draft = $user['step_data'] ? (json_decode((string) $user['step_data'], true) ?: []) : [];
            user_set_step($fromId, 'adm_await_post_btn_url', $draft);
            tg_edit(
                $chatId,
                $msgId,
                "🔗 <b>افزودن دکمه رنگی (مرحله ۱ از ۳):</b>\n\nابتدا <b>لینک دکمه</b> را ارسال کنید:\nمثال: <code>https://t.me/" . BOT_USERNAME . "</code>",
                ['inline_keyboard' => [[['text' => '❌ انصراف', 'callback_data' => 'adm_post_draft_view', 'style' => 'danger']]]]
            );
            exit('OK');
        }

        if ($cbData === 'adm_post_draft_view') {
            $draft = $user['step_data'] ? (json_decode((string) $user['step_data'], true) ?: []) : [];
            user_set_step($fromId, 'adm_post_draft', $draft);
            $btns = $draft['buttons'] ?? [];
            $list = [];
            foreach ($btns as $i => $b) {
                $dot = ($b['style'] ?? '') === 'success' ? '🟢' : (($b['style'] ?? '') === 'danger' ? '🔴' : '🔵');
                $list[] = ($i + 1) . ". {$dot} <b>" . h((string) $b['text']) . "</b> ⬅️ <code>" . h((string) $b['url']) . "</code>";
            }
            $txt = "📋 <b>آماده‌سازی پست کانال</b>\n"
                . "━━━━━━━━━━━━━━━━━━━━\n"
                . "🔘 دکمه‌های اضافه‌شده (" . count($btns) . " عدد):\n"
                . (!empty($list) ? implode("\n", $list) : '<i>هنوز دکمه‌ای اضافه نشده است</i>');
            $rows = [
                [['text' => '➕ افزودن دکمه رنگی زیر پست', 'callback_data' => 'adm_post_add_btn', 'style' => 'primary']],
                [['text' => '👁 پیش‌نمایش پست (تست در پیوی)', 'callback_data' => 'adm_post_preview', 'style' => 'primary']],
                [['text' => '🚀 انتشار نهایی در کانال', 'callback_data' => 'adm_post_publish', 'style' => 'success']],
            ];
            if (!empty($btns)) {
                $rows[] = [['text' => '🗑 حذف آخرین دکمه', 'callback_data' => 'adm_post_pop_btn', 'style' => 'danger']];
            }
            $rows[] = [['text' => '❌ انصراف و بازگشت', 'callback_data' => 'admin_panel', 'style' => 'danger']];
            tg_edit($chatId, $msgId, $txt, ['inline_keyboard' => $rows]);
            exit('OK');
        }

        if (preg_match('/^adm_post_btn_color_(primary|success|danger)$/', $cbData, $m)) {
            $color = $m[1];
            $draft = $user['step_data'] ? (json_decode((string) $user['step_data'], true) ?: []) : [];
            if (!empty($draft['pending_url']) && !empty($draft['pending_text'])) {
                $draft['buttons']   = $draft['buttons'] ?? [];
                $draft['buttons'][] = [
                    'text'  => (string) $draft['pending_text'],
                    'url'   => (string) $draft['pending_url'],
                    'style' => $color,
                ];
                unset($draft['pending_url'], $draft['pending_text']);
            }
            user_set_step($fromId, 'adm_post_draft', $draft);

            $btns = $draft['buttons'] ?? [];
            $list = [];
            foreach ($btns as $i => $b) {
                $dot = ($b['style'] ?? '') === 'success' ? '🟢' : (($b['style'] ?? '') === 'danger' ? '🔴' : '🔵');
                $list[] = ($i + 1) . ". {$dot} <b>" . h((string) $b['text']) . "</b> ⬅️ <code>" . h((string) $b['url']) . "</code>";
            }
            $txt = "✅ <b>دکمه رنگی اضافه شد!</b>\n"
                . "━━━━━━━━━━━━━━━━━━━━\n"
                . "🔘 دکمه‌های فعلی (" . count($btns) . " عدد):\n" . implode("\n", $list);
            $rows = [
                [['text' => '➕ افزودن دکمه رنگی بعدی', 'callback_data' => 'adm_post_add_btn', 'style' => 'primary']],
                [['text' => '👁 پیش‌نمایش پست (تست در پیوی)', 'callback_data' => 'adm_post_preview', 'style' => 'primary']],
                [['text' => '🚀 انتشار نهایی در کانال', 'callback_data' => 'adm_post_publish', 'style' => 'success']],
                [['text' => '🗑 حذف آخرین دکمه', 'callback_data' => 'adm_post_pop_btn', 'style' => 'danger']],
                [['text' => '❌ انصراف و بازگشت', 'callback_data' => 'admin_panel', 'style' => 'danger']],
            ];
            tg_edit($chatId, $msgId, $txt, ['inline_keyboard' => $rows]);
            exit('OK');
        }

        if ($cbData === 'adm_post_pop_btn') {
            $draft = $user['step_data'] ? (json_decode((string) $user['step_data'], true) ?: []) : [];
            if (!empty($draft['buttons'])) {
                array_pop($draft['buttons']);
            }
            user_set_step($fromId, 'adm_post_draft', $draft);
            $btns = $draft['buttons'] ?? [];
            $rows = [
                [['text' => '➕ افزودن دکمه رنگی زیر پست', 'callback_data' => 'adm_post_add_btn', 'style' => 'primary']],
                [['text' => '👁 پیش‌نمایش پست (تست در پیوی)', 'callback_data' => 'adm_post_preview', 'style' => 'primary']],
                [['text' => '🚀 انتشار نهایی در کانال', 'callback_data' => 'adm_post_publish', 'style' => 'success']],
                [['text' => '❌ انصراف و بازگشت', 'callback_data' => 'admin_panel', 'style' => 'danger']],
            ];
            tg_edit($chatId, $msgId, "🗑 آخرین دکمه حذف شد. تعداد دکمه‌های باقی‌مانده: <b>" . count($btns) . "</b>", ['inline_keyboard' => $rows]);
            exit('OK');
        }

        if ($cbData === 'adm_post_preview' || $cbData === 'adm_post_publish' || $cbData === 'adm_post_send_nobtn') {
            $draft = $user['step_data'] ? (json_decode((string) $user['step_data'], true) ?: []) : [];
            $isPreview = ($cbData === 'adm_post_preview');
            $targetCh  = $isPreview ? $chatId : trim(setting_get('post_channel', ''));

            if ($targetCh === '' || empty($draft)) {
                $panel = render_admin_panel('❌ اطلاعات پست یا کانال یافت نشد.');
                tg_edit($chatId, $msgId, $panel['text'], $panel['kb']);
                exit('OK');
            }

            $kbRows = [];
            if ($cbData !== 'adm_post_send_nobtn' && !empty($draft['buttons'])) {
                foreach ($draft['buttons'] as $b) {
                    $kbRows[] = [[
                        'text'  => (string) $b['text'],
                        'url'   => (string) $b['url'],
                        'style' => (string) ($b['style'] ?? 'primary'),
                    ]];
                }
            }
            $markup = !empty($kbRows) ? ['inline_keyboard' => $kbRows] : null;

            if (!empty($draft['photo'])) {
                $payload = [
                    'chat_id'    => $targetCh,
                    'photo'      => $draft['photo'],
                    'caption'    => apply_premium_emojis_html((string) ($draft['text'] ?? '')),
                    'parse_mode' => 'HTML',
                ];
                if ($markup !== null) {
                    $payload['reply_markup'] = json_encode(apply_ordered_button_styles($markup), JSON_UNESCAPED_UNICODE);
                }
                $r = tg_call('sendPhoto', $payload);
            } else {
                $r = tg_send($targetCh, (string) ($draft['text'] ?? ''), $markup);
            }

            if ($isPreview) {
                tg_send(
                    $chatId,
                    '👆 <b>پیش‌نمایش پست شما در بالا ارسال شد.</b> اگر تایید است روی انتشار بزنید:',
                    [
                        'inline_keyboard' => [
                            [['text' => '🚀 انتشار نهایی در کانال', 'callback_data' => 'adm_post_publish', 'style' => 'success']],
                            [['text' => '➕ افزودن دکمه رنگی دیگر', 'callback_data' => 'adm_post_add_btn', 'style' => 'primary']],
                            [['text' => '❌ انصراف', 'callback_data' => 'admin_panel', 'style' => 'danger']],
                        ],
                    ]
                );
                exit('OK');
            }

            user_set_step($fromId, 'none');
            $notice = !empty($r['ok'])
                ? "✅ پست با ایموجی پریمیوم و " . count($kbRows) . " دکمه رنگی با موفقیت در کانال <code>" . h((string) $targetCh) . "</code> منتشر شد!"
                : '❌ خطا در ارسال به کانال: ' . h((string) ($r['description'] ?? 'ربات ادمین کانال نیست'));
            $panel = render_admin_panel($notice);
            tg_edit($chatId, $msgId, $panel['text'], $panel['kb']);
            exit('OK');
        }

        if ($cbData === 'adm_full_backup') {
            tg_send($chatId, '⏳ در حال گرفتن بکاپ کلی از دیتابیس مادر و تمام ربات‌های زیرمجموعه (با نام کاربری ادمین‌ها)...');
            $res = backup_all_system($chatId);
            if (empty($res['ok'])) {
                tg_send($chatId, '❌ خطا در بکاپ کلی: ' . h((string) ($res['error'] ?? 'نامشخص')), ['inline_keyboard' => [[['text' => '🏠 صفحه اصلی', 'callback_data' => 'back_home']]]]);
            }
            exit('OK');
        }

        if (preg_match('/^adm_inv_ok_(\d+)$/', $cbData, $m)) {
            $invId = (int) $m[1];
            $stmt = db()->prepare("SELECT * FROM wallet_invoices WHERE id = ? LIMIT 1");
            $stmt->execute([$invId]);
            $inv = $stmt->fetch();

            if (!$inv || !in_array($inv['status'], ['pending', 'waiting_admin'], true)) {
                $statusMsg = ($inv && $inv['status'] === 'paid')
                    ? '✅ این رسید قبلاً تایید شده و کیف پول کاربر شارژ شده است.'
                    : '⚠️ این رسید قبلاً پردازش شده است.';
                tg_edit_caption(
                    $chatId,
                    $msgId,
                    $statusMsg . ($inv ? "\n🧾 کد فاکتور: <code>{$inv['order_code']}</code>" : ''),
                    ['inline_keyboard' => [[['text' => '✅ این رسید قبلاً تایید شده است', 'callback_data' => 'noop_paid', 'style' => 'success']]]]
                );
                exit('OK');
            }

            $intentNote = trim((string) ($inv['note'] ?? ''));
            $upd = db()->prepare(
                "UPDATE wallet_invoices SET status = 'paid', paid_at = NOW(), note = 'تایید دستی ادمین کل'
                 WHERE id = ? AND status IN ('pending', 'waiting_admin')"
            );
            $upd->execute([$invId]);
            if ($upd->rowCount() === 0) {
                tg_edit_caption(
                    $chatId,
                    $msgId,
                    "✅ این رسید قبلاً تایید شده است.\n🧾 کد فاکتور: <code>{$inv['order_code']}</code>",
                    ['inline_keyboard' => [[['text' => '✅ این رسید قبلاً تایید شده است', 'callback_data' => 'noop_paid', 'style' => 'success']]]]
                );
                exit('OK');
            }

            $newBal = wallet_credit((int) $inv['user_id'], (int) $inv['base_amount'], 'charge_manual', "شارژ دستی تاییدشده — فاکتور {$inv['order_code']}");

            $redirRows = [];
            if ($intentNote === 'intent:create_bot') {
                $redirRows[] = [['text' => '🤖 ادامه ساخت ربات جدید (ارسال توکن)', 'callback_data' => 'start_create_bot', 'style' => 'primary']];
            } elseif (preg_match('/^intent:quota:(\d+):(\d+)$/', $intentNote, $im)) {
                $redirRows[] = [['text' => '✅ فعال‌سازی فوری بسته تایید خودکار', 'callback_data' => "buy_quota_{$im[1]}_{$im[2]}", 'style' => 'success']];
            } elseif (preg_match('/^intent:renew:(\d+)$/', $intentNote, $im)) {
                $redirRows[] = [['text' => '🔄 تمدید فوری اشتراک ربات', 'callback_data' => "bot_renew_{$im[1]}", 'style' => 'success']];
            } else {
                $redirRows[] = [['text' => '🤖 ساخت ربات جدید', 'callback_data' => 'start_create_bot', 'style' => 'primary']];
            }
            $redirRows[] = [['text' => '🏠 صفحه اصلی', 'callback_data' => 'back_home']];

            tg_send(
                (int) $inv['user_id'],
                "✅ <b>فیش واریزی شما تایید شد!</b>\n💰 مبلغ: <code>" . fmt_toman((int) $inv['base_amount']) . "</code>\n💳 موجودی جدید: <code>" . fmt_toman($newBal) . "</code>",
                ['inline_keyboard' => $redirRows]
            );

            $doneCaption = "✅ <b>رسید تایید شد و کیف پول کاربر شارژ گردید!</b>\n\n"
                . "👤 کاربر: <code>{$inv['user_id']}</code>\n"
                . "💰 مبلغ: <code>" . fmt_toman((int) $inv['base_amount']) . "</code>\n"
                . "🧾 کد فاکتور: <code>{$inv['order_code']}</code>\n"
                . "🕒 زمان تایید: <code>" . date('Y-m-d H:i') . "</code>";
            tg_edit_caption(
                $chatId,
                $msgId,
                $doneCaption,
                ['inline_keyboard' => [[['text' => '✅ این رسید تایید شده است', 'callback_data' => 'noop_paid', 'style' => 'success']]]]
            );
            exit('OK');
        }

        if (preg_match('/^adm_inv_no_(\d+)$/', $cbData, $m)) {
            $invId = (int) $m[1];
            $stmt = db()->prepare("SELECT * FROM wallet_invoices WHERE id = ? LIMIT 1");
            $stmt->execute([$invId]);
            $inv = $stmt->fetch();
            if ($inv && in_array($inv['status'], ['pending', 'waiting_admin'], true)) {
                db()->prepare("UPDATE wallet_invoices SET status = 'rejected', note = 'رد توسط ادمین کل' WHERE id = ?")->execute([$invId]);
                tg_send(
                    (int) $inv['user_id'],
                    "❌ فیش واریزی فاکتور <code>{$inv['order_code']}</code> توسط مدیریت رد شد.",
                    ['inline_keyboard' => [[['text' => '🏠 صفحه اصلی', 'callback_data' => 'back_home']]]]
                );
                tg_edit_caption(
                    $chatId,
                    $msgId,
                    "❌ <b>رسید رد شد.</b>\n🧾 کد فاکتور: <code>{$inv['order_code']}</code>",
                    ['inline_keyboard' => [[['text' => '❌ این رسید رد شده است', 'callback_data' => 'noop_rejected', 'style' => 'danger']]]]
                );
            } else {
                tg_edit_caption(
                    $chatId,
                    $msgId,
                    "⚠️ این رسید قبلاً پردازش شده است.",
                    ['inline_keyboard' => [[['text' => '⚠️ قبلاً پردازش شده', 'callback_data' => 'noop_paid']]]]
                );
            }
            exit('OK');
        }

        if ($cbData === 'adm_bc_owners') {
            user_set_step($fromId, 'adm_await_bc_owners');
            tg_edit(
                $chatId,
                $msgId,
                "📢 <b>ارسال پیام همگانی به ادمین‌های سازنده ربات</b>\n\nمتن پیام (یا عکس همراه با کپشن) را ارسال کنید تا برای تمام ادمین‌هایی که ربات ساخته‌اند فرستاده شود:",
                ['inline_keyboard' => [[['text' => '❌ انصراف و بازگشت', 'callback_data' => 'admin_panel', 'style' => 'danger']]]]
            );
            exit('OK');
        }

        if ($cbData === 'adm_bc_all') {
            user_set_step($fromId, 'adm_await_bc_all');
            tg_edit(
                $chatId,
                $msgId,
                "📣 <b>ارسال پیام همگانی به تمام کاربران ربات‌ساز</b>\n\nمتن پیام (یا عکس همراه با کپشن) را ارسال کنید:",
                ['inline_keyboard' => [[['text' => '❌ انصراف و بازگشت', 'callback_data' => 'admin_panel', 'style' => 'danger']]]]
            );
            exit('OK');
        }

        if ($cbData === 'adm_dm_user') {
            $view = render_dm_users_page(0);
            tg_edit($chatId, $msgId, $view['text'], $view['kb']);
            exit('OK');
        }

        if (preg_match('/^adm_dm_page_(\d+)$/', $cbData, $m)) {
            $view = render_dm_users_page((int) $m[1]);
            tg_edit($chatId, $msgId, $view['text'], $view['kb']);
            exit('OK');
        }

        if (preg_match('/^adm_dm_pick_(\d+)$/', $cbData, $m)) {
            $targetId = (int) $m[1];
            $tUser    = user_get($targetId);
            $tLabel   = $tUser && !empty($tUser['username']) ? '@' . h((string) $tUser['username']) : "<code>{$targetId}</code>";
            user_set_step($fromId, 'adm_await_dm_text', ['target_id' => $targetId]);
            tg_edit(
                $chatId,
                $msgId,
                "✉️ <b>ارسال پیام به کاربر {$tLabel}</b> (<code>{$targetId}</code>)\n\nمتن پیام (یا عکس همراه با کپشن) را ارسال کنید:",
                ['inline_keyboard' => [[['text' => '❌ انصراف و بازگشت', 'callback_data' => 'adm_dm_user', 'style' => 'danger']]]]
            );
            exit('OK');
        }

        if ($cbData === 'adm_dm_manual') {
            user_set_step($fromId, 'adm_await_dm_user');
            tg_edit(
                $chatId,
                $msgId,
                "✉️ <b>ارسال پیام با آیدی دستی</b>\n\nآیدی عددی کاربر را در خط اول و متن پیام را از خط دوم به بعد ارسال کنید:\n\n<code>123456789\nسلام، پیام شما اینجاست...</code>",
                ['inline_keyboard' => [[['text' => '❌ انصراف و بازگشت', 'callback_data' => 'adm_dm_user', 'style' => 'danger']]]]
            );
            exit('OK');
        }

        if ($cbData === 'adm_ban_toggle') {
            user_set_step($fromId, 'adm_await_ban_user');
            tg_edit(
                $chatId,
                $msgId,
                "🚫 <b>بن / آنبن کردن کاربر</b>\n\nآیدی عددی کاربر مورد نظر را ارسال کنید (اگر آزاد باشد بن می‌شود و اگر بن باشد آزاد/آنبن می‌شود):",
                ['inline_keyboard' => [[['text' => '❌ انصراف و بازگشت', 'callback_data' => 'admin_panel', 'style' => 'danger']]]]
            );
            exit('OK');
        }

        if ($cbData === 'adm_adj_quota') {
            user_set_step($fromId, 'adm_await_adj_quota');
            tg_edit(
                $chatId,
                $msgId,
                "🎁 <b>افزایش یا کاهش سقف تایید خودکار یک ربات</b>\n\nیوزرنیم ربات (یا آیدی ردیف ربات) و مبلغ به تومان (مثبت برای افزایش، منفی برای کاهش) را با فاصله ارسال کنید:\nمثال: <code>@MyVpnBot 2000000</code>\nمثال کاهش: <code>@MyVpnBot -500000</code>",
                ['inline_keyboard' => [[['text' => '❌ انصراف و بازگشت', 'callback_data' => 'admin_panel', 'style' => 'danger']]]]
            );
            exit('OK');
        }

        if ($cbData === 'adm_manage_pkgs') {
            $pkgs = db()->query("SELECT * FROM quota_packages ORDER BY sort_order ASC, price_toman ASC")->fetchAll();
            $rows = [];
            foreach ($pkgs as $p) {
                $st = (int) $p['is_active'] === 1 ? '✅' : '❌';
                $rows[] = [[
                    'text'          => "{$st} {$p['title']} | " . fmt_toman((int) $p['price_toman']),
                    'callback_data' => 'adm_pkg_toggle_' . $p['id'],
                ]];
            }
            $rows[] = [['text' => '➕ افزودن بسته جدید', 'callback_data' => 'adm_add_pkg', 'style' => 'success']];
            $rows[] = [
                ['text' => '🔙 پنل مدیریت کل', 'callback_data' => 'admin_panel'],
                ['text' => '🏠 صفحه اصلی', 'callback_data' => 'back_home'],
            ];
            tg_edit($chatId, $msgId, "📦 <b>مدیریت بسته‌های سقف تایید خودکار</b>\n\nبرای فعال یا غیرفعال کردن هر بسته روی آن بزنید:", ['inline_keyboard' => $rows]);
            exit('OK');
        }

        if (preg_match('/^adm_pkg_toggle_(\d+)$/', $cbData, $m)) {
            $pId = (int) $m[1];
            db()->prepare('UPDATE quota_packages SET is_active = IF(is_active = 1, 0, 1) WHERE id = ?')->execute([$pId]);
            $pkgs = db()->query("SELECT * FROM quota_packages ORDER BY sort_order ASC, price_toman ASC")->fetchAll();
            $rows = [];
            foreach ($pkgs as $p) {
                $st = (int) $p['is_active'] === 1 ? '✅' : '❌';
                $rows[] = [[
                    'text'          => "{$st} {$p['title']} | " . fmt_toman((int) $p['price_toman']),
                    'callback_data' => 'adm_pkg_toggle_' . $p['id'],
                ]];
            }
            $rows[] = [['text' => '➕ افزودن بسته جدید', 'callback_data' => 'adm_add_pkg', 'style' => 'success']];
            $rows[] = [
                ['text' => '🔙 پنل مدیریت کل', 'callback_data' => 'admin_panel'],
                ['text' => '🏠 صفحه اصلی', 'callback_data' => 'back_home'],
            ];
            tg_edit($chatId, $msgId, "📦 <b>مدیریت بسته‌های سقف تایید خودکار</b>\n\n✅ وضعیت بسته تغییر کرد:", ['inline_keyboard' => $rows]);
            exit('OK');
        }

        if ($cbData === 'adm_sync_all') {
            tg_send($chatId, '⏳ در حال دریافت آخرین نسخه khashi-bot و همگام‌سازی ربات‌های فعال...');
            exec('git -C ' . escapeshellarg(TEMPLATE_DIR) . ' pull 2>&1', $gitOut, $gitCode);
            $activeBots = db()->query("SELECT * FROM child_bots WHERE status != 'deleted'")->fetchAll();
            $okCount = 0;
            foreach ($activeBots as $ab) {
                $r = sync_template_to_child_bot($ab);
                if (!empty($r['ok'])) {
                    $okCount++;
                }
            }
            tg_send($chatId, "✅ همگام‌سازی کامل شد!\n📦 تعداد ربات‌های آپدیت‌شده: <b>{$okCount}</b> از " . count($activeBots));
            exit('OK');
        }

        if ($cbData === 'adm_set_price') {
            user_set_step($fromId, 'adm_await_monthly_price');
            tg_edit(
                $chatId,
                $msgId,
                '🛡 مبلغ جدید اشتراک ماهانه <b>ربات VPN</b> را به تومان ارسال کنید (فعلی: ' . fmt_toman((int) setting_get('monthly_price_toman', '550000')) . '):',
                ['inline_keyboard' => [[['text' => '🏠 بازگشت به صفحه اصلی', 'callback_data' => 'back_home']]]]
            );
            exit('OK');
        }

        if ($cbData === 'adm_set_shop_price') {
            user_set_step($fromId, 'adm_await_shop_price');
            tg_edit(
                $chatId,
                $msgId,
                '🛒 مبلغ جدید اشتراک ماهانه <b>ربات فروشگاه دیجیتالی</b> را به تومان ارسال کنید (فعلی: ' . fmt_toman((int) setting_get('shop_monthly_price_toman', '550000')) . '):',
                ['inline_keyboard' => [[['text' => '🏠 بازگشت به صفحه اصلی', 'callback_data' => 'back_home']]]]
            );
            exit('OK');
        }

        if ($cbData === 'adm_set_card') {
            user_set_step($fromId, 'adm_await_card');
            tg_edit(
                $chatId,
                $msgId,
                "💳 شماره کارت و نام صاحب کارت را در دو خط ارسال کنید:\n<code>6037997512345678\nنام و نام خانوادگی</code>",
                ['inline_keyboard' => [[['text' => '🏠 بازگشت به صفحه اصلی', 'callback_data' => 'back_home']]]]
            );
            exit('OK');
        }

        if ($cbData === 'adm_add_pkg') {
            user_set_step($fromId, 'adm_await_new_pkg');
            tg_edit(
                $chatId,
                $msgId,
                "📦 مشخصات بسته جدید را در ۳ خط ارسال کنید:\n<code>نام بسته\nقیمت به تومان (مثلا 100000)\nسقف تایید خودکار به تومان (مثلا 2000000)</code>",
                ['inline_keyboard' => [[['text' => '🏠 بازگشت به صفحه اصلی', 'callback_data' => 'back_home']]]]
            );
            exit('OK');
        }

        if ($cbData === 'adm_adj_wallet') {
            user_set_step($fromId, 'adm_await_adj_wallet');
            tg_edit(
                $chatId,
                $msgId,
                "💳 آیدی عددی کاربر و مبلغ (مثبت برای افزایش، منفی برای کاهش) را با فاصله ارسال کنید:\nمثال: <code>123456789 550000</code>",
                ['inline_keyboard' => [[['text' => '🏠 بازگشت به صفحه اصلی', 'callback_data' => 'back_home']]]]
            );
            exit('OK');
        }

        if ($cbData === 'adm_sms_link') {
            $sec      = setting_get('sms_webhook_secret', '');
            $url      = 'https://' . BUILDER_DOMAIN . '/api/sms_webhook.php?secret=' . $sec;
            $jsonBody = '{"text": "[sms_message]"}';
            $txt      = render_macrodroid_guide($url, '@' . BOT_USERNAME . ' (ربات مادر)', true);
            $kb       = [
                'inline_keyboard' => [
                    [['text' => '📋 کپی لینک وب‌هوک ربات مادر', 'copy_text' => ['text' => $url], 'style' => 'primary']],
                    [['text' => '📋 کپی بدنه JSON (برای MacroDroid)', 'copy_text' => ['text' => $jsonBody]]],
                    [['text' => '🍎 آموزش اتصال با آیفون (Shortcuts)', 'callback_data' => 'adm_sms_ios', 'style' => 'success']],
                    [['text' => '🔙 پنل مدیریت کل', 'callback_data' => 'admin_panel']],
                ],
            ];
            tg_edit($chatId, $msgId, $txt, $kb);
            exit('OK');
        }

        if ($cbData === 'adm_sms_ios') {
            $sec = setting_get('sms_webhook_secret', '');
            $url = 'https://' . BUILDER_DOMAIN . '/api/sms_webhook.php?secret=' . $sec;
            $txt = render_iphone_shortcuts_guide($url, '@' . BOT_USERNAME . ' (ربات مادر)', true);
            $kb  = [
                'inline_keyboard' => [
                    [['text' => '📋 کپی لینک وب‌هوک ربات مادر', 'copy_text' => ['text' => $url], 'style' => 'primary']],
                    [['text' => '🤖 آموزش اندروید (MacroDroid)', 'callback_data' => 'adm_sms_link']],
                    [['text' => '🔙 پنل مدیریت کل', 'callback_data' => 'admin_panel']],
                ],
            ];
            tg_edit($chatId, $msgId, $txt, $kb);
            exit('OK');
        }
    }

    exit('OK');
}

// ─────────────────────────────────────────────────────────────
// Message / Step Router
// ─────────────────────────────────────────────────────────────
if ($text === '/start' || $text === '/cancel' || $text === '🔙 منوی اصلی') {
    send_main_menu($chatId, $user, $isAdmin, $text === '/start');
    exit('OK');
}

$step     = (string) ($user['step'] ?? 'none');
$stepData = $user['step_data'] ? (json_decode((string) $user['step_data'], true) ?: []) : [];

if ($step === 'await_import_backup') {
    $botId = (int) ($stepData['bot_id'] ?? 0);
    $doc   = $message['document'] ?? null;
    if (!$doc || $botId <= 0) {
        tg_send(
            $chatId,
            '📥 لطفاً فایل بکاپ را به صورت <b>Document (فایل)</b> با پسوند <code>.sql</code> یا <code>.sql.gz</code> ارسال کنید.',
            ['inline_keyboard' => [[['text' => '❌ انصراف', 'callback_data' => 'back_home', 'style' => 'danger']]]]
        );
        exit('OK');
    }

    $bot = get_owned_bot($botId, $fromId, $isAdmin);
    user_set_step($fromId, 'none');
    if (!$bot) {
        tg_send($chatId, '❌ ربات یافت نشد.');
        exit('OK');
    }

    tg_send($chatId, "⏳ در حال دانلود، ایمپورت بکاپ و همگام‌سازی جداول ربات <b>@{$bot['bot_username']}</b>... لطفاً صبر کنید.");
    $res = import_child_bot_backup($bot, (string) $doc['file_id'], (string) ($doc['file_name'] ?? 'backup.sql'));
    if ($res['ok']) {
        tg_send(
            $chatId,
            "✅ <b>بکاپ با موفقیت روی ربات @{$bot['bot_username']} بازیابی و همگام‌سازی شد!</b>\n\n"
            . "▫️ تمام کاربران، سرویس‌ها و تنظیمات منتقل شدند.\n"
            . "▫️ جداول KashiBot و وب‌هوک SMS اختصاصی شما به‌روزرسانی شدند.",
            [
                'inline_keyboard' => [
                    [['text' => '⚙️ مدیریت این ربات', 'callback_data' => "bot_view_{$botId}", 'style' => 'primary']],
                    [['text' => '🏠 بازگشت به صفحه اصلی', 'callback_data' => 'back_home']],
                ],
            ]
        );
    } else {
        tg_send(
            $chatId,
            '❌ ' . h((string) $res['error']),
            [
                'inline_keyboard' => [
                    [['text' => '🔄 تلاش مجدد ایمپورت', 'callback_data' => "bot_import_{$botId}", 'style' => 'primary']],
                    [['text' => '🏠 بازگشت به صفحه اصلی', 'callback_data' => 'back_home']],
                ],
            ]
        );
    }
    exit('OK');
}

// Handle active conversational steps
if ($step === 'await_charge_amount') {
    $amt = parse_int_input($text);
    create_wallet_charge_invoice($chatId, $fromId, $amt);
    exit('OK');
}

if ($step === 'await_receipt_photo') {
    $invId = (int) ($stepData['inv_id'] ?? 0);
    $photo = $message['photo'] ?? null;
    if (!$photo || $invId <= 0) {
        tg_send($chatId, '📸 لطفاً تصویر فیش واریزی را به صورت عکس ارسال کنید (یا <code>/cancel</code>).');
        exit('OK');
    }
    $fileId = (string) end($photo)['file_id'];
    db()->prepare("UPDATE wallet_invoices SET status = 'waiting_admin', method = 'card_manual', receipt_file_id = ? WHERE id = ? AND user_id = ?")
        ->execute([$fileId, $invId, $fromId]);
    user_set_step($fromId, 'none');

    $invStmt = db()->prepare('SELECT * FROM wallet_invoices WHERE id = ? LIMIT 1');
    $invStmt->execute([$invId]);
    $inv = $invStmt->fetch();

    tg_send($chatId, "✅ فیش واریزی شما برای مدیریت ارسال شد. پس از بررسی، کیف پول شما شارژ خواهد شد.");

    if ($inv && SUPER_ADMIN_ID > 0) {
        $caption = "📸 <b>فیش شارژ دستی کیف پول</b>\n\n"
            . "👤 کاربر: <code>{$fromId}</code> (@" . h((string) ($username ?? '-')) . ")\n"
            . "💰 مبلغ درخواستی: <code>" . fmt_toman((int) $inv['base_amount']) . "</code>\n"
            . "🧾 کد فاکتور: <code>{$inv['order_code']}</code>";
        tg_call('sendPhoto', [
            'chat_id'      => SUPER_ADMIN_ID,
            'photo'        => $fileId,
            'caption'      => $caption,
            'parse_mode'   => 'HTML',
            'reply_markup' => json_encode([
                'inline_keyboard' => [[
                    ['text' => '✅ تایید و شارژ', 'callback_data' => "adm_inv_ok_{$invId}"],
                    ['text' => '❌ رد فیش', 'callback_data' => "adm_inv_no_{$invId}"],
                ]],
            ], JSON_UNESCAPED_UNICODE),
        ]);
    }
    exit('OK');
}

if ($step === 'await_prem_bot_username') {
    $rawUname = ltrim(trim($text), '@');
    if (!preg_match('/^[A-Za-z][A-Za-z0-9_]{3,30}bot$/i', $rawUname)) {
        tg_send(
            $chatId,
            "❌ <b>فرمت آیدی ربات معتبر نیست!</b>\n\n"
            . "• باید با حروف انگلیسی شروع شود، فقط شامل حروف انگلیسی، عدد و <code>_</code> باشد و حتماً به <code>bot</code> ختم شود.\n"
            . "مثال: <code>KhashiVpnBot</code>\n\n"
            . "لطفاً دوباره ارسال کنید:",
            ['inline_keyboard' => [[['text' => '❌ انصراف', 'callback_data' => 'back_home', 'style' => 'danger']]]]
        );
        exit('OK');
    }

    $premPrice = (int) setting_get('premium_bot_price_toman', '0');
    $paidAmt   = 0;
    if ($premPrice > 0 && !$isAdmin) {
        $debit = wallet_debit($fromId, $premPrice, 'premium_bot_order', "سفارش ساخت ربات پریمیوم @{$rawUname}");
        if (!$debit['ok']) {
            $deficit = $premPrice - (int) $debit['balance'];
            user_set_step($fromId, 'none');
            tg_send(
                $chatId,
                "⚠️ <b>موجودی کیف پول شما برای سفارش ربات پریمیوم کافی نیست!</b>\n"
                . "━━━━━━━━━━━━━━━━━━━━\n"
                . "💰 هزینه ساخت ربات پریمیوم: <code>" . fmt_toman($premPrice) . "</code>\n"
                . "💳 موجودی فعلی شما: <code>" . fmt_toman($debit['balance']) . "</code>\n"
                . "📉 مبلغ مورد نیاز: <code>" . fmt_toman($deficit) . "</code>\n\n"
                . "لطفاً ابتدا حساب خود را شارژ کرده و سپس دوباره اقدام کنید 👇",
                ['inline_keyboard' => [
                    [['text' => '💳 شارژ کیف پول', 'callback_data' => 'wallet_charge', 'style' => 'success']],
                    [['text' => '🏠 صفحه اصلی', 'callback_data' => 'back_home', 'style' => 'primary']],
                ]]
            );
            exit('OK');
        }
        $paidAmt = $premPrice;
    }

    user_set_step($fromId, 'none');
    $ins = db()->prepare("INSERT INTO premium_bot_requests (user_id, requested_username, paid_amount, status) VALUES (?, ?, ?, 'pending')");
    $ins->execute([$fromId, $rawUname, $paidAmt]);
    $reqId = (int) db()->lastInsertId();

    $paidLine = $paidAmt > 0 ? "💰 مبلغ کسرشده از کیف پول: <code>" . fmt_toman($paidAmt) . "</code>\n" : '';
    tg_send(
        $chatId,
        "✅ <b>درخواست ساخت ربات پریمیوم شما با موفقیت ثبت شد!</b>\n"
        . "━━━━━━━━━━━━━━━━━━━━\n"
        . "🤖 آیدی درخواستی: <code>@{$rawUname}</code>\n"
        . $paidLine
        . "🔖 شماره پیگیری: <code>#{$reqId}</code>\n\n"
        . "⏳ درخواست شما برای مدیریت ارسال شد. به محض ساخته شدن ربات، <b>توکن اختصاصی آن همینجا برای شما ارسال می‌شود</b>.",
        ['inline_keyboard' => [[['text' => '🏠 بازگشت به صفحه اصلی', 'callback_data' => 'back_home', 'style' => 'primary']]]]
    );

    if (SUPER_ADMIN_ID > 0) {
        $uTag = !empty($user['username']) ? '@' . h((string) $user['username']) : 'بدون یوزرنیم';
        $uName = h((string) ($user['first_name'] ?: 'کاربر'));
        tg_send(
            SUPER_ADMIN_ID,
            "👑 <b>درخواست جدید ساخت ربات پریمیوم (#{$reqId})</b>\n"
            . "━━━━━━━━━━━━━━━━━━━━\n"
            . "👤 کاربر: <b>{$uName}</b> ({$uTag} • <code>{$fromId}</code>)\n"
            . "🤖 آیدی درخواستی ربات: <code>@{$rawUname}</code>\n\n"
            . "پس از ساخت ربات در @BotFather، روی دکمه زیر بزنید و توکن را ارسال کنید 👇",
            ['inline_keyboard' => [
                [['text' => '🔑 ثبت و ارسال توکن برای کاربر', 'callback_data' => "adm_prem_send_{$reqId}", 'style' => 'success']],
                [['text' => '❌ رد درخواست', 'callback_data' => "adm_prem_reject_{$reqId}", 'style' => 'danger']],
            ]]
        );
    }
    exit('OK');
}

if ($step === 'await_bot_wp_cred') {
    $botId = (int) ($stepData['bot_id'] ?? 0);
    $bot = get_owned_bot($botId, $fromId, $isAdmin);
    user_set_step($fromId, 'none');
    if (!$bot || ($bot['bot_type'] ?? 'vpn') !== 'vpn') {
        tg_send($chatId, '❌ ربات یافت نشد.');
        exit('OK');
    }
    $raw = trim($text);
    $wpUser = '';
    $wpPass = '';
    if (str_contains($raw, ':')) {
        [$wpUser, $wpPass] = array_map('trim', explode(':', $raw, 2));
        if (!preg_match('/^[A-Za-z0-9_.-]{3,40}$/', $wpUser) || strlen($wpPass) < 6) {
            tg_send($chatId, '❌ نام کاربری باید ۳-۴۰ کاراکتر انگلیسی و رمز حداقل ۶ کاراکتر باشد.');
            exit('OK');
        }
    } else {
        if (strlen($raw) < 6) {
            tg_send($chatId, '❌ رمز عبور باید حداقل ۶ کاراکتر باشد.');
            exit('OK');
        }
        $wpPass = $raw;
    }
    try {
        $cPdo = new PDO("mysql:host=" . DB_HOST . ";dbname={$bot['db_name']};charset=utf8mb4", $bot['db_user'], $bot['db_pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $hash = password_hash($wpPass, PASSWORD_BCRYPT);
        if ($wpUser !== '') {
            $cPdo->prepare('UPDATE admin SET username = ?, password = ? WHERE id_admin = ?')->execute([$wpUser, $hash, (string) $bot['owner_id']]);
        } else {
            $chk = $cPdo->prepare('SELECT username FROM admin WHERE id_admin = ? LIMIT 1');
            $chk->execute([(string) $bot['owner_id']]);
            $wpUser = (string) ($chk->fetchColumn() ?: 'admin');
            $cPdo->prepare('UPDATE admin SET password = ? WHERE id_admin = ?')->execute([$hash, (string) $bot['owner_id']]);
        }
            $wpSecret = child_wp_secret($cPdo, false);
    } catch (Throwable $e) {
        tg_send($chatId, '❌ خطا در ذخیره اطلاعات ورود: ' . h($e->getMessage()));
        exit('OK');
    }
    $wpUrl = "https://" . BUILDER_DOMAIN . "/bots/{$bot['slug']}/webpanel/p/{$wpSecret}/";
    tg_send(
        $chatId,
        "✅ <b>اطلاعات پنل وب @{$bot['bot_username']} بروزرسانی شد!</b>\n\n🔗 <code>{$wpUrl}</code>\n👤 نام کاربری: <code>{$wpUser}</code>\n🔑 رمز عبور: <code>{$wpPass}</code>",
        ['inline_keyboard' => [
            [['text' => '🌐 ورود به پنل وب', 'url' => $wpUrl, 'style' => 'success']],
            [['text' => '🔙 مدیریت ربات', 'callback_data' => "bot_view_{$botId}", 'style' => 'primary']],
        ]]
    );
    exit('OK');
}

if ($step === 'await_new_bot_token') {
    $botType  = (string) ($stepData['bot_type'] ?? 'vpn');
    $isTrial  = !empty($stepData['is_trial']);
    $rawToken = trim($text);
    if (!is_valid_bot_token_format($rawToken)) {
        tg_send($chatId, '❌ فرمت توکن ربات معتبر نیست. لطفاً توکن صحیح را از @BotFather ارسال کنید:', ['inline_keyboard' => [[['text' => '❌ انصراف', 'callback_data' => 'back_home', 'style' => 'danger']]]]);
        exit('OK');
    }
    $me = tg_call_with_token($rawToken, 'getMe');
    if (empty($me['ok']) || empty($me['result']['username'])) {
        tg_send($chatId, '❌ توکن نامعتبر است یا تلگرام پاسخ نداد. لطفاً توکن درست را ارسال کنید:', ['inline_keyboard' => [[['text' => '❌ انصراف', 'callback_data' => 'back_home', 'style' => 'danger']]]]);
        exit('OK');
    }
    $botUname = (string) $me['result']['username'];
    user_set_step($fromId, 'await_db_mode', [
        'bot_type'      => $botType,
        'is_trial'      => $isTrial,
        'pending_token' => $rawToken,
    ]);
    $modeTitle = $isTrial ? '🧪 تست ۲۴ ساعته رایگان' : '🚀 راه‌اندازی اشتراک ماهانه';
    $msg = "✅ <b>توکن ربات تایید شد: @{$botUname}</b> ({$modeTitle})\n"
        . "━━━━━━━━━━━━━━━━━━━━\n\n"
        . "🗄 <b>حالت دیتابیس ربات خود را انتخاب کنید:</b>\n\n"
        . "<blockquote>💡 <b>نکته:</b> اگر از قبل فایل بکاپ دیتابیس ندارید، روی گزینه <b>«✨ ساخت دیتابیس خام»</b> بزنید تا ربات بلافاصله آماده شود.</blockquote>";
    $kb = [
        'inline_keyboard' => [
            [['text' => '✨ ساخت دیتابیس خام (شروع از صفر)', 'callback_data' => 'create_db_fresh', 'style' => 'success']],
            [['text' => '📥 وارد کردن بکاپ ربات خودتون (میرزا / خشی)', 'callback_data' => 'create_db_backup', 'style' => 'primary']],
            [['text' => '❌ انصراف و بازگشت', 'callback_data' => 'back_home', 'style' => 'danger']],
        ],
    ];
    tg_send($chatId, $msg, $kb);
    exit('OK');
}

if ($step === 'await_update_token') {
    $botId = (int) ($stepData['bot_id'] ?? 0);
    user_set_step($fromId, 'none');
    $bot = get_owned_bot($botId, $fromId, $isAdmin);
    if (!$bot) {
        tg_send($chatId, '❌ ربات یافت نشد.');
        exit('OK');
    }
    $res = update_child_bot_token($bot, $text);
    if ($res['ok']) {
        tg_send($chatId, "✅ توکن ربات @{$res['bot_username']} با موفقیت به‌روزرسانی و وب‌هوک مجدداً تنظیم شد.");
    } else {
        tg_send($chatId, '❌ ' . h((string) $res['error']));
    }
    exit('OK');
}

// Super Admin steps
if ($isAdmin) {
    if ($step === 'adm_await_bot_price') {
        $bId = (int) ($stepData['bot_id'] ?? 0);
        user_set_step($fromId, 'none');
        $val = parse_int_input($text);
        if ($val === 0) {
            setting_set("bot_price_{$bId}", '');
            $note = '✅ هزینه ماهانه این ربات به تعرفه پیش‌فرض کل بازگشت.';
        } else {
            setting_set("bot_price_{$bId}", (string) $val);
            $note = '✅ هزینه ماهانه اختصاصی این ربات به <code>' . fmt_toman($val) . '</code> تغییر یافت.';
        }
        $bStmt = db()->prepare("SELECT * FROM child_bots WHERE id = ? LIMIT 1");
        $bStmt->execute([$bId]);
        $bot = $bStmt->fetch();
        $v = $bot ? render_admin_bot_control($bot, $note) : render_admin_panel($note);
        tg_send($chatId, $v['text'], $v['kb']);
        exit('OK');
    }

    if ($step === 'adm_await_single_bot_quota') {
        $bId   = (int) ($stepData['bot_id'] ?? 0);
        $delta = (int) preg_replace('/[^0-9\-]/', '', normalize_digits($text));
        user_set_step($fromId, 'none');
        $bStmt = db()->prepare("SELECT * FROM child_bots WHERE id = ? LIMIT 1");
        $bStmt->execute([$bId]);
        $bot = $bStmt->fetch();
        if ($bot && $delta !== 0) {
            $newQ = max(0, (int) $bot['quota_remaining'] + $delta);
            db()->prepare('UPDATE child_bots SET quota_remaining = ? WHERE id = ?')->execute([$newQ, $bId]);
            db()->prepare(
                "INSERT INTO quota_logs (child_bot_id, owner_id, event_type, amount_toman, quota_after, note)
                 VALUES (?, ?, 'admin_grant', ?, ?, 'تغییر دستی سقف توسط ادمین کل')"
            )->execute([$bId, (int) $bot['owner_id'], $delta, $newQ]);
            $bot['quota_remaining'] = $newQ;
            $v = render_admin_bot_control($bot, '✅ سقف تایید خودکار به‌روزرسانی شد: <code>' . fmt_toman($newQ) . '</code>');
            tg_send($chatId, $v['text'], $v['kb']);
        } else {
            $panel = render_admin_panel('❌ مبلغ نامعتبر است.');
            tg_send($chatId, $panel['text'], $panel['kb']);
        }
        exit('OK');
    }

    if ($step === 'adm_await_single_bot_wallet') {
        $bId   = (int) ($stepData['bot_id'] ?? 0);
        $delta = (int) preg_replace('/[^0-9\-]/', '', normalize_digits($text));
        user_set_step($fromId, 'none');
        $bStmt = db()->prepare("SELECT * FROM child_bots WHERE id = ? LIMIT 1");
        $bStmt->execute([$bId]);
        $bot = $bStmt->fetch();
        if ($bot && $delta !== 0) {
            $oId = (int) $bot['owner_id'];
            if ($delta > 0) {
                $bal = wallet_credit($oId, $delta, 'admin_adjust', 'افزایش موجودی توسط مدیریت', $bId);
                $note = '✅ کیف پول مالک شارژ شد. موجودی جدید: <code>' . fmt_toman($bal) . '</code>';
            } else {
                $r = wallet_debit($oId, abs($delta), 'admin_adjust', 'کسر موجودی توسط مدیریت', $bId);
                $note = $r['ok'] ? '✅ کسر شد. موجودی جدید: <code>' . fmt_toman($r['balance']) . '</code>' : '❌ موجودی مالک کافی نیست.';
            }
            $v = render_admin_bot_control($bot, $note);
            tg_send($chatId, $v['text'], $v['kb']);
        } else {
            $panel = render_admin_panel('❌ مبلغ نامعتبر است.');
            tg_send($chatId, $panel['text'], $panel['kb']);
        }
        exit('OK');
    }

    if ($step === 'adm_await_user_wallet') {
        $tId   = (int) ($stepData['target_id'] ?? 0);
        $delta = (int) preg_replace('/[^0-9\-]/', '', normalize_digits($text));
        user_set_step($fromId, 'none');
        if ($tId > 0 && $delta !== 0 && user_get($tId)) {
            if ($delta > 0) {
                $bal  = wallet_credit($tId, $delta, 'admin_adjust', 'افزایش موجودی توسط مدیریت');
                $note = '✅ کیف پول کاربر شارژ شد. موجودی جدید: <code>' . fmt_toman($bal) . '</code>';
            } else {
                $r    = wallet_debit($tId, abs($delta), 'admin_adjust', 'کسر موجودی توسط مدیریت');
                $note = $r['ok'] ? '✅ کسر شد. موجودی جدید: <code>' . fmt_toman($r['balance']) . '</code>' : '❌ موجودی کاربر کافی نیست.';
            }
            $v = render_admin_user_control($tId, $note);
            tg_send($chatId, $v['text'], $v['kb']);
        } else {
            $v = render_admin_user_control($tId, '❌ مبلغ نامعتبر است.');
            tg_send($chatId, $v['text'], $v['kb']);
        }
        exit('OK');
    }

    if ($step === 'adm_await_user_search') {
        user_set_step($fromId, 'none');
        $q = trim(ltrim(normalize_digits($text), '@'));
        if ($q === '') {
            $v = render_admin_users_page(0, '❌ عبارت جستجو خالی است.');
            tg_send($chatId, $v['text'], $v['kb']);
            exit('OK');
        }
        if (ctype_digit($q)) {
            $found = user_get((int) $q);
            if ($found) {
                $v = render_admin_user_control((int) $found['id'], '🔎 نتیجه جستجو:');
                tg_send($chatId, $v['text'], $v['kb']);
                exit('OK');
            }
        }
        $like = '%' . $q . '%';
        $sStmt = db()->prepare("SELECT id, username, first_name, is_banned FROM users WHERE username LIKE ? OR first_name LIKE ? OR CAST(id AS CHAR) LIKE ? ORDER BY updated_at DESC LIMIT 15");
        $sStmt->execute([$like, $like, $like]);
        $matches = $sStmt->fetchAll();
        if (count($matches) === 1) {
            $v = render_admin_user_control((int) $matches[0]['id'], '🔎 کاربر یافت شد:');
            tg_send($chatId, $v['text'], $v['kb']);
            exit('OK');
        }
        if (empty($matches)) {
            $v = render_admin_users_page(0, '❌ هیچ کاربری با عبارت <code>' . h($q) . '</code> یافت نشد.');
            tg_send($chatId, $v['text'], $v['kb']);
            exit('OK');
        }
        $rows = [];
        foreach ($matches as $mu) {
            $icon  = (int) $mu['is_banned'] === 1 ? '🚫 ' : '👤 ';
            $label = !empty($mu['username']) ? '@' . $mu['username'] : ($mu['first_name'] ?: 'کاربر');
            $rows[] = [[
                'text'          => "{$icon}{$label} • {$mu['id']}",
                'callback_data' => 'adm_user_manage_' . $mu['id'],
                'style'         => (int) $mu['is_banned'] === 1 ? 'danger' : 'primary',
            ]];
        }
        $rows[] = [
            ['text' => '🔎 جستجوی مجدد', 'callback_data' => 'adm_user_search', 'style' => 'success'],
            ['text' => '🔙 لیست کاربران', 'callback_data' => 'adm_users_page_0', 'style' => 'primary'],
        ];
        tg_send($chatId, "🔎 <b>نتایج جستجو برای:</b> <code>" . h($q) . "</code> (" . count($matches) . " مورد)", ['inline_keyboard' => $rows]);
        exit('OK');
    }

    if ($step === 'adm_await_prem_price') {
        $p = (int) preg_replace('/[^0-9]/', '', normalize_digits($text));
        user_set_step($fromId, 'none');
        setting_set('premium_bot_price_toman', (string) max(0, $p));
        $v = render_admin_premium_tokens_list('✅ تعرفه سفارش ربات پریمیوم به <code>' . ($p > 0 ? fmt_toman($p) : 'رایگان (۰ تومان)') . '</code> تغییر یافت.');
        tg_send($chatId, $v['text'], $v['kb']);
        exit('OK');
    }

    if ($step === 'adm_await_prem_token') {
        $reqId = (int) ($stepData['req_id'] ?? 0);
        $tok   = trim($text);
        if (!is_valid_bot_token_format($tok)) {
            tg_send($chatId, '❌ فرمت توکن معتبر نیست. لطفاً توکن صحیح را ارسال کنید:', ['inline_keyboard' => [[['text' => '❌ انصراف', 'callback_data' => 'admin_panel', 'style' => 'danger']]]]);
            exit('OK');
        }
        $me = tg_call_with_token($tok, 'getMe');
        if (empty($me['ok']) || empty($me['result']['username'])) {
            tg_send($chatId, '❌ توکن توسط تلگرام تایید نشد (getMe ناموفق). دوباره بررسی و ارسال کنید:', ['inline_keyboard' => [[['text' => '❌ انصراف', 'callback_data' => 'admin_panel', 'style' => 'danger']]]]);
            exit('OK');
        }
        $actualUname = (string) $me['result']['username'];
        user_set_step($fromId, 'none');

        $rStmt = db()->prepare('SELECT * FROM premium_bot_requests WHERE id = ? LIMIT 1');
        $rStmt->execute([$reqId]);
        $req = $rStmt->fetch();
        if ($req) {
            db()->prepare("UPDATE premium_bot_requests SET bot_token = ?, status = 'completed' WHERE id = ?")->execute([$tok, $reqId]);
            $targetUid = (int) $req['user_id'];
            tg_send(
                $targetUid,
                "🎉 <b>ربات پریمیوم شما با موفقیت ساخته شد!</b>\n"
                . "━━━━━━━━━━━━━━━━━━━━\n"
                . "🤖 آیدی ربات: <b>@{$actualUname}</b>\n"
                . "🔑 <b>توکن اختصاصی ربات شما:</b>\n<code>{$tok}</code>\n\n"
                . "<blockquote>💡 می‌توانید همین الان این توکن را در <b>ربات‌ساز ما</b> ثبت کنید یا در هر سرویس و جای دیگری که مایل هستید استفاده نمایید!</blockquote>",
                ['inline_keyboard' => [
                    [['text' => '📋 کپی توکن ربات', 'copy_text' => ['text' => $tok], 'style' => 'primary']],
                    [['text' => '🤖 ثبت ربات در ربات‌ساز (اشتراک ماهانه)', 'callback_data' => 'start_create_bot', 'style' => 'success']],
                    [['text' => '🧪 تست ۲۴ ساعته رایگان با همین توکن', 'callback_data' => 'start_trial_bot', 'style' => 'success']],
                    [['text' => '🏠 صفحه اصلی', 'callback_data' => 'back_home', 'style' => 'primary']],
                ]]
            );
            $panel = render_admin_panel("✅ توکن ربات پریمیوم <b>@{$actualUname}</b> با موفقیت برای کاربر <code>{$targetUid}</code> ارسال شد!");
            tg_send($chatId, $panel['text'], $panel['kb']);
        } else {
            $panel = render_admin_panel('❌ درخواست مورد نظر یافت نشد.');
            tg_send($chatId, $panel['text'], $panel['kb']);
        }
        exit('OK');
    }

    if ($step === 'adm_await_rp_url') {
        user_set_step($fromId, 'none');
        $u = rtrim(trim($text), '/');
        if (str_starts_with($u, 'http://') || str_starts_with($u, 'https://')) {
            setting_set('reseller_panel_url', $u);
            $v = render_admin_reseller_hub('✅ آدرس پنل ذخیره شد: <code>' . h($u) . '</code>');
        } else {
            $v = render_admin_reseller_hub('❌ آدرس باید با <code>https://</code> یا <code>http://</code> شروع شود.');
        }
        tg_send($chatId, $v['text'], $v['kb']);
        exit('OK');
    }

    if ($step === 'adm_await_rp_creds' || $step === 'adm_await_rp_token') {
        user_set_step($fromId, 'none');
        $raw = trim($text);
        $u = '';
        $p = '';
        if (str_contains($raw, "\n")) {
            $parts = array_values(array_filter(array_map('trim', explode("\n", $raw)), static fn($v) => $v !== ''));
            $u = $parts[0] ?? '';
            $p = $parts[1] ?? '';
        } elseif (str_contains($raw, ':')) {
            [$u, $p] = array_map('trim', explode(':', $raw, 2));
        }
        if ($u === '' || $p === '') {
            $v = render_admin_reseller_hub('❌ فرمت نامعتبر است. به شکل <code>username:password</code> ارسال کنید.');
        } else {
            setting_set('reseller_panel_user', $u);
            setting_set('reseller_panel_pass', $p);
            $cf = reseller_cookie_file();
            if (is_file($cf)) {
                @unlink($cf);
            }
            if (reseller_panel_base_url() !== '') {
                $lg = reseller_panel_login(true);
                $note = !empty($lg['ok'])
                    ? '✅ نام کاربری و رمز ذخیره شد و <b>لاگین سشن با موفقیت انجام شد!</b>'
                    : '⚠️ مشخصات ذخیره شد، اما لاگین ناموفق بود: ' . h((string) ($lg['error'] ?? ''));
            } else {
                $note = '✅ نام کاربری و رمز ذخیره شد. حالا آدرس پنل را هم تنظیم کنید.';
            }
            $v = render_admin_reseller_hub($note);
        }
        tg_send($chatId, $v['text'], $v['kb']);
        exit('OK');
    }

    $cancelKb = ['inline_keyboard' => [[['text' => '❌ انصراف', 'callback_data' => 'adm_rp_plans', 'style' => 'danger']]]];

    if ($step === 'adm_await_rpe_field') {
        $pid   = (int) ($stepData['plan_id'] ?? 0);
        $field = (string) ($stepData['field'] ?? '');
        user_set_step($fromId, 'none');
        $raw = trim($text);
        $num = (int) preg_replace('/[^0-9]/', '', normalize_digits($raw));
        if ($pid > 0) {
            if ($field === 'title' && $raw !== '') {
                db()->prepare('UPDATE reseller_plans SET title = ? WHERE id = ?')->execute([$raw, $pid]);
                $v = render_admin_reseller_plan_detail($pid, '✅ نام پلن بروزرسانی شد.');
            } elseif ($field === 'gb') {
                db()->prepare('UPDATE reseller_plans SET traffic_gb = ? WHERE id = ?')->execute([max(0, $num), $pid]);
                $v = render_admin_reseller_plan_detail($pid, '✅ حجم پلن بروزرسانی شد.');
            } elseif ($field === 'price' && $num >= 0) {
                db()->prepare('UPDATE reseller_plans SET price_toman = ? WHERE id = ?')->execute([$num, $pid]);
                $v = render_admin_reseller_plan_detail($pid, '✅ قیمت پلن بروزرسانی شد.');
            } elseif ($field === 'days' && $num > 0) {
                db()->prepare('UPDATE reseller_plans SET duration_days = ? WHERE id = ?')->execute([$num, $pid]);
                $v = render_admin_reseller_plan_detail($pid, '✅ مدت اعتبار پلن بروزرسانی شد.');
            } elseif ($field === 'role' && $num > 0) {
                db()->prepare('UPDATE reseller_plans SET role_id = ? WHERE id = ?')->execute([$num, $pid]);
                $v = render_admin_reseller_plan_detail($pid, '✅ Role ID پلن بروزرسانی شد.');
            } elseif ($field === 'desc') {
                db()->prepare('UPDATE reseller_plans SET description = ? WHERE id = ?')->execute([$raw === '-' ? '' : $raw, $pid]);
                $v = render_admin_reseller_plan_detail($pid, '✅ توضیحات پلن بروزرسانی شد.');
            } else {
                $v = render_admin_reseller_plan_detail($pid, '❌ مقدار واردشده نامعتبر است.');
            }
        } else {
            $v = render_admin_reseller_plans('❌ پلن یافت نشد.');
        }
        tg_send($chatId, $v['text'], $v['kb']);
        exit('OK');
    }

    if ($step === 'adm_await_rpw_title') {
        $title = trim($text);
        if ($title === '' || mb_strlen($title) > 100) {
            tg_send($chatId, "❌ اسم پلن نامعتبر است. دوباره بفرستید:", $cancelKb);
            exit('OK');
        }
        user_set_step($fromId, 'adm_await_rpw_gb', ['title' => $title]);
        tg_send($chatId, "✅ اسم: <b>" . h($title) . "</b>\n\n➕ مرحله ۲ از ۶\n📦 <b>حجم پلن</b> را به <b>گیگابایت</b> بفرستید (برای نامحدود <code>0</code>):\n<i>مثال: 100</i>", $cancelKb);
        exit('OK');
    }

    if ($step === 'adm_await_rpw_gb') {
        $raw = trim(normalize_digits($text));
        if (!preg_match('/^\d+$/', $raw)) {
            tg_send($chatId, "❌ فقط عدد (گیگابایت) بفرستید. مثال: <code>100</code>", $cancelKb);
            exit('OK');
        }
        $stepData['gb'] = (int) $raw;
        user_set_step($fromId, 'adm_await_rpw_price', $stepData);
        $gbLbl = $stepData['gb'] > 0 ? $stepData['gb'] . ' گیگ' : 'نامحدود';
        tg_send($chatId, "✅ حجم: <b>{$gbLbl}</b>\n\n➕ مرحله ۳ از ۶\n💰 <b>قیمت پلن</b> را به <b>تومان</b> بفرستید:\n<i>مثال: 450000</i>", $cancelKb);
        exit('OK');
    }

    if ($step === 'adm_await_rpw_price') {
        $raw = preg_replace('/[^0-9]/', '', normalize_digits($text));
        if ($raw === '' || $raw === null) {
            tg_send($chatId, "❌ قیمت را فقط به صورت عدد (تومان) بفرستید. مثال: <code>450000</code>", $cancelKb);
            exit('OK');
        }
        $stepData['price'] = (int) $raw;
        user_set_step($fromId, 'adm_await_rpw_days', $stepData);
        tg_send($chatId, "✅ قیمت: <code>" . fmt_toman($stepData['price']) . "</code>\n\n➕ مرحله ۴ از ۶\n⏳ <b>مدت اعتبار</b> را به <b>روز</b> بفرستید:\n<i>مثال: 30</i>", $cancelKb);
        exit('OK');
    }

    if ($step === 'adm_await_rpw_days') {
        $raw = preg_replace('/[^0-9]/', '', normalize_digits($text));
        $days = (int) $raw;
        if ($days < 1) {
            tg_send($chatId, "❌ تعداد روز باید حداقل ۱ باشد. مثال: <code>30</code>", $cancelKb);
            exit('OK');
        }
        $stepData['days'] = $days;
        user_set_step($fromId, 'adm_await_rpw_role', $stepData);
        tg_send($chatId, "✅ مدت: <b>{$days} روز</b>\n\n➕ مرحله ۵ از ۶\n🔑 <b>Role ID</b> این پلن را در پنل بفرستید (شماره رول ساخته‌شده در Admin Roles پنل):\n<i>مثال: 2</i>", $cancelKb);
        exit('OK');
    }

    if ($step === 'adm_await_rpw_role') {
        $raw = preg_replace('/[^0-9]/', '', normalize_digits($text));
        $role = (int) $raw;
        if ($role < 1) {
            tg_send($chatId, "❌ Role ID باید یک عدد بزرگ‌تر از صفر باشد. مثال: <code>2</code>", $cancelKb);
            exit('OK');
        }
        $stepData['role_id'] = $role;
        user_set_step($fromId, 'adm_await_rpw_desc', $stepData);
        tg_send(
            $chatId,
            "✅ Role ID: <code>{$role}</code>\n\n➕ مرحله ۶ از ۶\n📝 <b>توضیحات پلن</b> را بفرستید (اختیاری):\n<i>مثال: سقف ۵۰ کاربر + همه لوکیشن‌ها</i>",
            ['inline_keyboard' => [
                [['text' => '⏭ بدون توضیحات و ذخیره', 'callback_data' => 'adm_rpw_skipdesc', 'style' => 'success']],
                [['text' => '❌ انصراف', 'callback_data' => 'adm_rp_plans', 'style' => 'danger']],
            ]]
        );
        exit('OK');
    }

    if ($step === 'adm_await_rpw_desc') {
        $desc = trim($text);
        if (!empty($stepData['title'])) {
            db()->prepare('INSERT INTO reseller_plans (title, role_id, traffic_gb, price_toman, duration_days, description) VALUES (?, ?, ?, ?, ?, ?)')
                ->execute([$stepData['title'], (int) $stepData['role_id'], (int) $stepData['gb'], (int) $stepData['price'], (int) $stepData['days'], $desc]);
            user_set_step($fromId, 'none');
            $v = render_admin_reseller_plans('✅ پلن <b>' . h((string) $stepData['title']) . '</b> با موفقیت اضافه شد.');
        } else {
            user_set_step($fromId, 'none');
            $v = render_admin_reseller_plans('❌ جلسه افزودن پلن منقضی شده است.');
        }
        tg_send($chatId, $v['text'], $v['kb']);
        exit('OK');
    }

    if ($step === 'adm_await_fj_channel') {
        user_set_step($fromId, 'none');
        $lines = array_values(array_filter(array_map('trim', explode("\n", $text))));
        if (count($lines) >= 1) {
            setting_set('force_join_channel', $lines[0]);
            setting_set('force_join_link', $lines[1] ?? '');
            setting_set('force_join_enabled', '1');
            $notice = '✅ کانال عضویت اجباری ثبت و فعال شد: <code>' . h($lines[0]) . '</code>';
        } else {
            $notice = '❌ فرمت نامعتبر است.';
        }
        $panel = render_admin_panel($notice);
        tg_send($chatId, $panel['text'], $panel['kb']);
        exit('OK');
    }

    if ($step === 'adm_await_emoji_pack') {
        user_set_step($fromId, 'none');
        $res = import_telegram_emoji_pack($text);
        if (!empty($res['ok'])) {
            $msg = "✅ پک <b>" . h((string) $res['title']) . "</b> با موفقیت اضافه شد!\n"
                . "🎨 تعداد ایموجی‌های اضافه‌شده: <b>{$res['count']}</b>\n\n"
                . "نمونه: {$res['sample']}";
        } else {
            $msg = '❌ ' . h((string) ($res['error'] ?? 'خطا در ایمپورت پک'));
        }
        tg_send($chatId, $msg, [
            'inline_keyboard' => [
                [['text' => '🎨 مدیریت پک‌های ایموجی', 'callback_data' => 'adm_emoji_packs', 'style' => 'primary']],
                [['text' => '📝 ساخت پست جدید', 'callback_data' => 'adm_post_compose', 'style' => 'success']],
                [['text' => '👑 پنل مدیریت کل', 'callback_data' => 'admin_panel', 'style' => 'primary']],
            ],
        ]);
        exit('OK');
    }

    if ($step === 'adm_await_post_ch') {
        user_set_step($fromId, 'none');
        $ch = trim($text);
        if ($ch !== '') {
            setting_set('post_channel', $ch);
            $notice = '✅ کانال مقصد پست‌ها ثبت شد: <code>' . h($ch) . '</code>';
        } else {
            $notice = '❌ آیدی کانال نامعتبر است.';
        }
        $panel = render_admin_panel($notice);
        tg_send($chatId, $panel['text'], $panel['kb']);
        exit('OK');
    }

    if ($step === 'adm_await_post_body') {
        $photo = $message['photo'] ?? null;
        $body  = $photo ? trim((string) ($message['caption'] ?? '')) : $text;
        $pId   = $photo ? (string) end($photo)['file_id'] : '';
        if ($body === '' && $pId === '') {
            tg_send($chatId, '❌ لطفاً متن یا عکس پست را ارسال کنید.');
            exit('OK');
        }
        $draft = ['text' => $body, 'photo' => $pId, 'buttons' => []];
        user_set_step($fromId, 'adm_post_draft', $draft);
        tg_send(
            $chatId,
            "✅ <b>محتوای پست ذخیره شد!</b> (ایموجی‌ها خودکار به ایموجی پریمیوم متحرک تبدیل می‌شوند)\n\n"
            . "حالا می‌توانید دکمه‌های شیشه‌ای رنگی زیر پست اضافه کنید، پیش‌نمایش ببینید یا مستقیم در کانال منتشر کنید 👇",
            [
                'inline_keyboard' => [
                    [['text' => '➕ افزودن دکمه رنگی زیر پست', 'callback_data' => 'adm_post_add_btn', 'style' => 'primary']],
                    [['text' => '👁 پیش‌نمایش پست (تست در پیوی)', 'callback_data' => 'adm_post_preview', 'style' => 'primary']],
                    [['text' => '🚀 انتشار مستقیم بدون دکمه', 'callback_data' => 'adm_post_publish', 'style' => 'success']],
                    [['text' => '❌ انصراف', 'callback_data' => 'admin_panel', 'style' => 'danger']],
                ],
            ]
        );
        exit('OK');
    }

    if ($step === 'adm_await_post_btn_url') {
        $url = trim($text);
        if (!preg_match('#^https?://#i', $url)) {
            $url = 'https://' . ltrim($url, '/');
        }
        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            tg_send(
                $chatId,
                '❌ لینک واردشده معتبر نیست. لطفاً یک لینک صحیح ارسال کنید (مثال: <code>https://t.me/' . BOT_USERNAME . '</code>):',
                ['inline_keyboard' => [[['text' => '❌ انصراف', 'callback_data' => 'adm_post_draft_view', 'style' => 'danger']]]]
            );
            exit('OK');
        }
        $stepData['pending_url'] = $url;
        user_set_step($fromId, 'adm_await_post_btn_text', $stepData);
        tg_send(
            $chatId,
            "✏️ <b>مرحله ۲ از ۳ — متن نمایشی دکمه:</b>\n\nلینک ثبت شد: <code>" . h($url) . "</code>\nحالا <b>متن نمایشی روی دکمه</b> را بنویسید (مثال: <code>🚀 ورود به ربات</code>):",
            ['inline_keyboard' => [[['text' => '❌ انصراف', 'callback_data' => 'adm_post_draft_view', 'style' => 'danger']]]]
        );
        exit('OK');
    }

    if ($step === 'adm_await_post_btn_text') {
        $btnText = trim($text);
        if ($btnText === '') {
            tg_send($chatId, '❌ متن دکمه نمی‌تواند خالی باشد.');
            exit('OK');
        }
        $stepData['pending_text'] = $btnText;
        user_set_step($fromId, 'adm_post_draft', $stepData);
        tg_send(
            $chatId,
            "🎨 <b>مرحله ۳ از ۳ — انتخاب رنگ دکمه:</b>\n\nمتن دکمه: <b>" . h($btnText) . "</b>\nرنگ دکمه را انتخاب کنید 👇",
            [
                'inline_keyboard' => [
                    [
                        ['text' => 'آبی (Primary)', 'callback_data' => 'adm_post_btn_color_primary', 'style' => 'primary'],
                        ['text' => 'سبز (Success)', 'callback_data' => 'adm_post_btn_color_success', 'style' => 'success'],
                        ['text' => 'قرمز (Danger)', 'callback_data' => 'adm_post_btn_color_danger', 'style' => 'danger'],
                    ],
                    [['text' => '❌ انصراف', 'callback_data' => 'adm_post_draft_view', 'style' => 'danger']],
                ],
            ]
        );
        exit('OK');
    }

    if ($step === 'adm_await_bc_owners' || $step === 'adm_await_bc_all') {
        user_set_step($fromId, 'none');
        $onlyOwners = ($step === 'adm_await_bc_owners');
        $targets = $onlyOwners
            ? db()->query("SELECT DISTINCT owner_id FROM child_bots WHERE status != 'deleted'")->fetchAll(PDO::FETCH_COLUMN)
            : db()->query("SELECT id FROM users WHERE is_banned = 0")->fetchAll(PDO::FETCH_COLUMN);

        $photo = $message['photo'] ?? null;
        $caption = trim((string) ($message['caption'] ?? ''));
        $sent = 0;
        $failed = 0;

        foreach ($targets as $tid) {
            $tid = (int) $tid;
            if ($tid <= 0) {
                continue;
            }
            if ($photo) {
                $fileId = (string) end($photo)['file_id'];
                $r = tg_call('sendPhoto', [
                    'chat_id'    => $tid,
                    'photo'      => $fileId,
                    'caption'    => "📢 <b>پیام از مدیریت ربات‌ساز:</b>\n\n" . $caption,
                    'parse_mode' => 'HTML',
                ]);
            } else {
                $r = tg_send($tid, "📢 <b>پیام از مدیریت ربات‌ساز:</b>\n\n" . $text);
            }
            if (!empty($r['ok'])) {
                $sent++;
            } else {
                $failed++;
            }
        }

        $label = $onlyOwners ? 'ادمین‌های سازنده ربات' : 'تمام کاربران';
        tg_send(
            $chatId,
            "✅ <b>ارسال همگانی به {$label} انجام شد!</b>\n\n🟢 ارسال موفق: <b>{$sent}</b>\n🔴 ناموفق: <b>{$failed}</b>",
            ['inline_keyboard' => [[['text' => '🔙 پنل مدیریت کل', 'callback_data' => 'admin_panel'], ['text' => '🏠 صفحه اصلی', 'callback_data' => 'back_home']]]]
        );
        exit('OK');
    }

    if ($step === 'adm_await_dm_text') {
        $targetId = (int) ($stepData['target_id'] ?? 0);
        user_set_step($fromId, 'none');
        if ($targetId <= 0) {
            $panel = render_admin_panel('❌ کاربر مقصد یافت نشد.');
            tg_send($chatId, $panel['text'], $panel['kb']);
            exit('OK');
        }
        $photo   = $message['photo'] ?? null;
        $caption = trim((string) ($message['caption'] ?? ''));
        if ($photo) {
            $fileId = (string) end($photo)['file_id'];
            $r = tg_call('sendPhoto', [
                'chat_id'      => $targetId,
                'photo'        => $fileId,
                'caption'      => "📩 <b>پیام از مدیریت ربات‌ساز:</b>\n\n" . $caption,
                'parse_mode'   => 'HTML',
                'reply_markup' => json_encode(['inline_keyboard' => [[['text' => '🏠 صفحه اصلی', 'callback_data' => 'back_home', 'style' => 'primary']]]], JSON_UNESCAPED_UNICODE),
            ]);
        } else {
            $r = tg_send($targetId, "📩 <b>پیام از مدیریت ربات‌ساز:</b>\n\n" . h($text), ['inline_keyboard' => [[['text' => '🏠 صفحه اصلی', 'callback_data' => 'back_home', 'style' => 'primary']]]]);
        }
        $notice = !empty($r['ok'])
            ? "✅ پیام با موفقیت برای کاربر <code>{$targetId}</code> ارسال شد."
            : '❌ خطا در ارسال پیام: ' . h((string) ($r['description'] ?? 'کاربر ربات را بلاک کرده است'));
        $panel = render_admin_panel($notice);
        tg_send($chatId, $panel['text'], $panel['kb']);
        exit('OK');
    }

    if ($step === 'adm_await_dm_user') {
        user_set_step($fromId, 'none');
        $lines = explode("\n", $text, 2);
        $targetId = parse_int_input($lines[0] ?? '');
        $dmBody   = trim((string) ($lines[1] ?? ''));
        if ($targetId <= 0 || $dmBody === '') {
            $panel = render_admin_panel('❌ فرمت نامعتبر است. خط اول آیدی عددی و خط دوم متن پیام را بفرستید.');
            tg_send($chatId, $panel['text'], $panel['kb']);
            exit('OK');
        }
        $r = tg_send($targetId, "📩 <b>پیام از مدیریت ربات‌ساز:</b>\n\n" . h($dmBody), ['inline_keyboard' => [[['text' => '🏠 صفحه اصلی', 'callback_data' => 'back_home']]]]);
        $resMsg = !empty($r['ok'])
            ? "✅ پیام با موفقیت برای کاربر <code>{$targetId}</code> ارسال شد."
            : '❌ خطا در ارسال پیام: ' . h((string) ($r['description'] ?? 'کاربر ربات را بلاک کرده است'));
        $panel = render_admin_panel($resMsg);
        tg_send($chatId, $panel['text'], $panel['kb']);
        exit('OK');
    }

    if ($step === 'adm_await_ban_user') {
        user_set_step($fromId, 'none');
        $targetId = parse_int_input($text);
        if ($targetId <= 0 || $targetId === SUPER_ADMIN_ID) {
            tg_send($chatId, '❌ آیدی عددی نامعتبر است.', ['inline_keyboard' => [[['text' => '🔙 پنل مدیریت کل', 'callback_data' => 'admin_panel']]]]);
            exit('OK');
        }
        $uRow = user_ensure($targetId);
        $newBan = (int) $uRow['is_banned'] === 1 ? 0 : 1;
        db()->prepare('UPDATE users SET is_banned = ? WHERE id = ?')->execute([$newBan, $targetId]);
        $statusTxt = $newBan === 1 ? '🚫 کاربر بن (مسدود) شد.' : '✅ کاربر آنبن (رفع مسدودیت) شد.';
        tg_send(
            $chatId,
            "{$statusTxt}\n👤 آیدی: <code>{$targetId}</code>",
            ['inline_keyboard' => [[['text' => '🔙 پنل مدیریت کل', 'callback_data' => 'admin_panel'], ['text' => '🏠 صفحه اصلی', 'callback_data' => 'back_home']]]]
        );
        tg_send($targetId, $newBan === 1 ? '⛔️ حساب کاربری شما توسط مدیریت مسدود شد.' : '✅ مسدودیت حساب شما توسط مدیریت برداشته شد.');
        exit('OK');
    }

    if ($step === 'adm_await_adj_quota') {
        user_set_step($fromId, 'none');
        $parts = preg_split('/\s+/', trim(normalize_digits($text)));
        if (count($parts) < 2) {
            tg_send($chatId, '❌ فرمت صحیح: <code>@BotUsername 2000000</code>', ['inline_keyboard' => [[['text' => '🔙 پنل مدیریت کل', 'callback_data' => 'admin_panel']]]]);
            exit('OK');
        }
        $botKey = ltrim((string) $parts[0], '@');
        $delta  = (int) $parts[1];
        if (ctype_digit($botKey)) {
            $bStmt = db()->prepare("SELECT * FROM child_bots WHERE id = ? AND status != 'deleted' LIMIT 1");
            $bStmt->execute([(int) $botKey]);
        } else {
            $bStmt = db()->prepare("SELECT * FROM child_bots WHERE LOWER(bot_username) = LOWER(?) AND status != 'deleted' LIMIT 1");
            $bStmt->execute([$botKey]);
        }
        $targetBot = $bStmt->fetch();
        if (!$targetBot) {
            tg_send($chatId, '❌ ربات مورد نظر یافت نشد.', ['inline_keyboard' => [[['text' => '🔙 پنل مدیریت کل', 'callback_data' => 'admin_panel']]]]);
            exit('OK');
        }
        $newQ = max(0, (int) $targetBot['quota_remaining'] + $delta);
        db()->prepare('UPDATE child_bots SET quota_remaining = ? WHERE id = ?')->execute([$newQ, (int) $targetBot['id']]);
        db()->prepare(
            "INSERT INTO quota_logs (child_bot_id, owner_id, event_type, amount_toman, quota_after, note)
             VALUES (?, ?, 'admin_grant', ?, ?, 'تغییر دستی سقف توسط ادمین کل')"
        )->execute([(int) $targetBot['id'], (int) $targetBot['owner_id'], $delta, $newQ]);
        tg_send(
            $chatId,
            "✅ سقف تایید خودکار ربات <b>@{$targetBot['bot_username']}</b> به‌روزرسانی شد!\n📊 سقف جدید: <code>" . fmt_toman($newQ) . "</code>",
            ['inline_keyboard' => [[['text' => '🔙 پنل مدیریت کل', 'callback_data' => 'admin_panel'], ['text' => '🏠 صفحه اصلی', 'callback_data' => 'back_home']]]]
        );
        tg_send((int) $targetBot['owner_id'], "🎁 سقف تایید خودکار ربات <b>@{$targetBot['bot_username']}</b> توسط مدیریت تغییر یافت.\n📊 سقف فعلی: <code>" . fmt_toman($newQ) . "</code>");
        exit('OK');
    }

    if ($step === 'adm_await_monthly_price') {
        $val = parse_int_input($text);
        user_set_step($fromId, 'none');
        if ($val < 1000) {
            $notice = '❌ مبلغ نامعتبر است.';
        } else {
            setting_set('monthly_price_toman', (string) $val);
            $notice = '✅ هزینه ماهانه ربات VPN به <code>' . fmt_toman($val) . '</code> تغییر یافت.';
        }
        $panel = render_admin_panel($notice);
        tg_send($chatId, $panel['text'], $panel['kb']);
        exit('OK');
    }

    if ($step === 'adm_await_shop_price') {
        $val = parse_int_input($text);
        user_set_step($fromId, 'none');
        if ($val < 1000) {
            $notice = '❌ مبلغ نامعتبر است.';
        } else {
            setting_set('shop_monthly_price_toman', (string) $val);
            $notice = '✅ هزینه ماهانه ربات فروشگاه دیجیتالی به <code>' . fmt_toman($val) . '</code> تغییر یافت.';
        }
        $panel = render_admin_panel($notice);
        tg_send($chatId, $panel['text'], $panel['kb']);
        exit('OK');
    }

    if ($step === 'adm_await_card') {
        user_set_step($fromId, 'none');
        $lines = array_values(array_filter(array_map('trim', explode("\n", $text))));
        if (count($lines) < 1) {
            $notice = '❌ فرمت نامعتبر است.';
        } else {
            setting_set('card_number', normalize_digits($lines[0]));
            setting_set('card_holder', $lines[1] ?? '');
            $notice = "✅ شماره کارت ثبت شد:\n<code>" . h(normalize_digits($lines[0])) . "</code>\n" . h($lines[1] ?? '');
        }
        $panel = render_admin_panel($notice);
        tg_send($chatId, $panel['text'], $panel['kb']);
        exit('OK');
    }

    if ($step === 'adm_await_new_pkg') {
        user_set_step($fromId, 'none');
        $lines = array_values(array_filter(array_map('trim', explode("\n", $text))));
        if (count($lines) < 3) {
            $notice = '❌ لطفاً دقیقاً ۳ خط (عنوان، قیمت، سقف تایید خودکار) ارسال کنید.';
        } else {
            $title = $lines[0];
            $price = parse_int_input($lines[1]);
            $quota = parse_int_input($lines[2]);
            if ($price <= 0 || $quota <= 0) {
                $notice = '❌ قیمت و سقف باید عدد مثبت باشند.';
            } else {
                db()->prepare('INSERT INTO quota_packages (title, price_toman, quota_toman, sort_order, is_active) VALUES (?, ?, ?, 50, 1)')
                    ->execute([$title, $price, $quota]);
                $notice = "✅ بسته جدید اضافه شد:\n📦 <b>" . h($title) . "</b>\n💰 قیمت: " . fmt_toman($price) . "\n📊 سقف: " . fmt_toman($quota);
            }
        }
        $panel = render_admin_panel($notice);
        tg_send($chatId, $panel['text'], $panel['kb']);
        exit('OK');
    }

    if ($step === 'adm_await_adj_wallet') {
        user_set_step($fromId, 'none');
        $parts = preg_split('/\s+/', trim(normalize_digits($text)));
        $notice = '❌ فرمت صحیح: <code>USER_ID AMOUNT</code>';
        if (count($parts) >= 2) {
            $targetId = (int) $parts[0];
            $amount   = (int) $parts[1];
            user_ensure($targetId);
            if ($amount > 0) {
                $bal = wallet_credit($targetId, $amount, 'admin_adjust', 'افزایش موجودی توسط مدیریت');
                $notice = "✅ مبلغ " . fmt_toman($amount) . " به کیف پول <code>{$targetId}</code> اضافه شد. موجودی جدید: " . fmt_toman($bal);
                tg_send($targetId, "💳 کیف پول شما توسط مدیریت به مبلغ <code>" . fmt_toman($amount) . "</code> شارژ شد.", ['inline_keyboard' => [[['text' => '🏠 صفحه اصلی', 'callback_data' => 'back_home']]]]);
            } elseif ($amount < 0) {
                $res = wallet_debit($targetId, abs($amount), 'admin_adjust', 'کسر موجودی توسط مدیریت');
                $notice = $res['ok'] ? "✅ کسر شد. موجودی جدید: " . fmt_toman($res['balance']) : '❌ موجودی کاربر کافی نیست.';
            }
        }
        $panel = render_admin_panel($notice);
        tg_send($chatId, $panel['text'], $panel['kb']);
        exit('OK');
    }
}

// ─────────────────────────────────────────────────────────────
// Main Menu Button Handlers
// ─────────────────────────────────────────────────────────────

if ($text === '🤖 ساخت ربات جدید') {
    $monthly = (int) setting_get('monthly_price_toman', '550000');
    if ((int) $user['balance'] < $monthly && !$isAdmin) {
        tg_send(
            $chatId,
            "⚠️ برای راه‌اندازی ربات جدید، ابتدا کیف پول خود را حداقل به مبلغ <code>" . fmt_toman($monthly) . "</code> شارژ کنید.\n\n"
            . "💳 موجودی فعلی شما: <code>" . fmt_toman((int) $user['balance']) . "</code>",
            ['inline_keyboard' => [[['text' => '💳 شارژ کیف پول', 'callback_data' => 'wallet_charge']]]]
        );
        exit('OK');
    }
    user_set_step($fromId, 'await_new_bot_token');
    tg_send(
        $chatId,
        "🤖 <b>ساخت ربات اختصاصی KashiBot</b>\n\n"
        . "1️⃣ از @BotFather یک ربات جدید بسازید.\n"
        . "2️⃣ <b>توکن (API Token)</b> ربات را همینجا ارسال کنید.\n\n"
        . "💰 هزینه اشتراک ماه اول: <code>" . fmt_toman($monthly) . "</code> (از کیف پول کسر می‌شود)\n"
        . "برای لغو <code>/cancel</code> بفرستید."
    );
    exit('OK');
}

if ($text === '📱 ربات‌های من') {
    send_my_bots_list($chatId, $fromId);
    exit('OK');
}

if ($text === '💳 کیف پول و شارژ') {
    $monthly = (int) setting_get('monthly_price_toman', '550000');
    $txt = "💳 <b>کیف پول شما</b>\n\n"
        . "💰 موجودی فعلی: <code>" . fmt_toman((int) $user['balance']) . "</code>\n"
        . "📅 هزینه ماهانه هر ربات: <code>" . fmt_toman($monthly) . "</code>\n\n"
        . "برای شارژ آنی (با تایید خودکار پیامک بانک) یکی از مبالغ زیر را انتخاب کنید:";
    $kb = [
        'inline_keyboard' => [
            [
                ['text' => '۱۰۰,۰۰۰ تومان', 'callback_data' => 'charge_amt_100000', 'style' => 'primary'],
                ['text' => '۲۵۰,۰۰۰ تومان', 'callback_data' => 'charge_amt_250000', 'style' => 'primary'],
            ],
            [
                ['text' => fmt_toman($monthly) . ' (۱ ماه ربات)', 'callback_data' => "charge_amt_{$monthly}", 'style' => 'success'],
                ['text' => '۱,۰۰۰,۰۰۰ تومان', 'callback_data' => 'charge_amt_1000000', 'style' => 'success'],
            ],
            [['text' => '✏️ مبلغ دلخواه', 'callback_data' => 'charge_custom']],
            [['text' => '🏠 بازگشت به صفحه اصلی', 'callback_data' => 'back_home']],
        ],
    ];
    tg_send($chatId, $txt, $kb);
    exit('OK');
}

if ($text === '📦 تعرفه بسته‌های تایید خودکار') {
    $pkgs = db()->query("SELECT * FROM quota_packages WHERE is_active = 1 ORDER BY sort_order ASC, price_toman ASC")->fetchAll();
    $rows = [];
    foreach ($pkgs as $idx => $p) {
        $style = ($idx % 2 === 1) ? 'success' : 'primary';
        $rows[] = [[
            'text'          => "{$p['title']}  •  " . fmt_toman((int) $p['price_toman']),
            'callback_data' => "tariff_pkg_{$p['id']}",
            'style'         => $style,
        ]];
    }
    $rows[] = [
        ['text' => '💳 شارژ کیف پول', 'callback_data' => 'wallet_charge', 'style' => 'success'],
        ['text' => '📱 ربات‌های من', 'callback_data' => 'my_bots', 'style' => 'primary'],
    ];
    $rows[] = [['text' => '🏠 بازگشت به صفحه اصلی', 'callback_data' => 'back_home']];

    $monthly = (int) setting_get('monthly_price_toman', '550000');
    $txt = "✨ <b>تعرفه بسته‌های تایید خودکار پیامک بانک</b>\n"
        . "━━━━━━━━━━━━━━━━━━━━\n\n"
        . "<blockquote>⚡ با خرید هر بسته، سقف تایید خودکار پیامک برای ربات شما فعال می‌شود.\n"
        . "با هر واریزی خودکار، مبلغ فاکتور از سقف کم می‌شود و در صورت اتمام سقف، تایید دستی فیش همچنان فعال می‌ماند.</blockquote>\n\n"
        . "📅 میزبانی ماهانه هر ربات: <code>" . fmt_toman($monthly) . "</code>\n"
        . "💳 موجودی کیف پول شما: <code>" . fmt_toman((int) $user['balance']) . "</code>\n\n"
        . "برای مشاهده جزئیات و خرید، روی بسته مورد نظر بزنید 👇";
    tg_send($chatId, $txt, ['inline_keyboard' => $rows]);
    exit('OK');
}

if ($text === '📊 تراکنش‌ها') {
    $stmt = db()->prepare("SELECT * FROM transactions WHERE user_id = ? ORDER BY id DESC LIMIT 10");
    $stmt->execute([$fromId]);
    $txs = $stmt->fetchAll();
    if (!$txs) {
        tg_send($chatId, '📊 هنوز هیچ تراکنشی ثبت نشده است.');
        exit('OK');
    }
    $lines = ["📊 <b>۱۰ تراکنش اخیر شما:</b>\n"];
    foreach ($txs as $t) {
        $sign = (int) $t['amount'] >= 0 ? '🟢 +' : '🔴 ';
        $lines[] = "{$sign}" . fmt_toman((int) $t['amount']) . " | " . h((string) $t['description']) . "\n   🕒 <code>{$t['created_at']}</code>";
    }
    tg_send($chatId, implode("\n", $lines));
    exit('OK');
}

if ($text === '🛟 راهنما و پشتیبانی') {
    $sup = setting_get('support_username', '');
    $monthly = (int) setting_get('monthly_price_toman', '550000');
    $msg = "🛟 <b>راهنمای ربات‌ساز KashiBot</b>\n\n"
        . "1️⃣ کیف پول خود را به مبلغ <code>" . fmt_toman($monthly) . "</code> شارژ کنید.\n"
        . "2️⃣ از بخش «🤖 ساخت ربات جدید» توکن BotFather خود را وارد کنید تا ربات در چند ثانیه آماده شود.\n"
        . "3️⃣ برای استفاده از <b>تایید خودکار کارت‌به‌کارت با پیامک بانک</b>، یک بسته سقف تایید خودکار تهیه کنید و لینک وب‌هوک اختصاصی رباتتان را در اپ SMS Forwarder قرار دهید.\n"
        . "4️⃣ از بخش «تنظیمات بکاپ خودکار» می‌توانید بکاپ زمان‌بندی‌شده دیتابیس رباتتان را فعال کنید.\n"
        . ($sup !== '' ? "\n📩 پشتیبانی: @" . ltrim($sup, '@') : '');
    tg_send($chatId, $msg);
    exit('OK');
}

if ($text === '👑 پنل مدیریت کل' && $isAdmin) {
    $totalUsers   = (int) db()->query('SELECT COUNT(*) FROM users')->fetchColumn();
    $activeBots   = (int) db()->query("SELECT COUNT(*) FROM child_bots WHERE status = 'active'")->fetchColumn();
    $expiredBots  = (int) db()->query("SELECT COUNT(*) FROM child_bots WHERE status IN ('expired', 'suspended')")->fetchColumn();
    $totalCharged = (int) db()->query("SELECT COALESCE(SUM(amount), 0) FROM transactions WHERE type IN ('charge_sms', 'charge_manual')")->fetchColumn();
    $totalVerified = (int) db()->query("SELECT COALESCE(SUM(quota_used_total), 0) FROM child_bots")->fetchColumn();
    $monthly      = (int) setting_get('monthly_price_toman', '550000');

    $txt = "👑 <b>پنل مدیریت کل KhashiBuilder</b>\n"
        . "━━━━━━━━━━━━━━━━━━━━\n"
        . "👥 کل کاربران: <b>{$totalUsers}</b>\n"
        . "🟢 ربات‌های فعال: <b>{$activeBots}</b> | 🔴 منقضی/متوقف: <b>{$expiredBots}</b>\n"
        . "💵 کل واریزی شارژ کیف پول: <code>" . fmt_toman($totalCharged) . "</code>\n"
        . "⚡ کل حجم تایید خودکار ربات‌ها: <code>" . fmt_toman($totalVerified) . "</code>\n"
        . "📅 تعرفه ماهانه فعلی: <code>" . fmt_toman($monthly) . "</code>";

    $kb = [
        'inline_keyboard' => [
            [
                ['text' => '💰 تغییر تعرفه ماهانه', 'callback_data' => 'adm_set_price'],
                ['text' => '💳 تنظیم شماره کارت', 'callback_data' => 'adm_set_card'],
            ],
            [
                ['text' => '📦 افزودن بسته تایید خودکار', 'callback_data' => 'adm_add_pkg'],
                ['text' => '💵 شارژ/کسر دستی کاربر', 'callback_data' => 'adm_adj_wallet'],
            ],
            [
                ['text' => '📲 لینک وب‌هوک SMS من', 'callback_data' => 'adm_sms_link'],
                ['text' => '🔄 آپدیت هسته همه ربات‌ها', 'callback_data' => 'adm_sync_all'],
            ],
        ],
    ];
    tg_send($chatId, $txt, $kb);
    exit('OK');
}

send_main_menu($chatId, $user, $isAdmin);
