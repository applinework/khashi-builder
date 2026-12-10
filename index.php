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

// ─────────────────────────────────────────────────────────────
// Keyboards & View Renderers (100% Inline Keyboards)
// ─────────────────────────────────────────────────────────────

function render_home_inline(array $user, bool $isAdmin): array
{
    $monthly = (int) setting_get('monthly_price_toman', '550000');
    $msg = "⚡️ <b>به ربات‌ساز اختصاصی KashiBot خوش آمدید!</b>\n"
        . "━━━━━━━━━━━━━━━━━━━━\n\n"
        . "<blockquote>🚀 ربات فروش VPN اختصاصی خودتان را با تمام امکانات KashiBot (تایید خودکار پیامک بانک، مینی‌اپ شیشه‌ای، ایمپورت بکاپ میرزا و بکاپ خودکار) در چند ثانیه بسازید.</blockquote>\n\n"
        . "💳 موجودی کیف پول: <code>" . fmt_toman((int) $user['balance']) . "</code>\n"
        . "📅 میزبانی ماهانه هر ربات: <code>" . fmt_toman($monthly) . "</code>\n\n"
        . "از دکمه‌های زیر انتخاب کنید 👇";

    $rows = [
        [
            ['text' => '🤖 ساخت ربات جدید', 'callback_data' => 'start_create_bot', 'style' => 'primary'],
            ['text' => '📱 ربات‌های من', 'callback_data' => 'my_bots', 'style' => 'primary'],
        ],
        [
            ['text' => '📦 تعرفه بسته‌های تایید خودکار', 'callback_data' => 'show_tariffs', 'style' => 'success'],
        ],
        [
            ['text' => '💳 کیف پول و شارژ', 'callback_data' => 'wallet_charge', 'style' => 'success'],
            ['text' => '📊 تراکنش‌ها', 'callback_data' => 'tx_history'],
        ],
        [
            ['text' => '🛟 راهنما و پشتیبانی', 'callback_data' => 'help_support'],
        ],
    ];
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
    $monthly       = (int) setting_get('monthly_price_toman', '550000');

    $prefix = $notice ? "{$notice}\n━━━━━━━━━━━━━━━━━━━━\n\n" : '';
    $txt = $prefix
        . "👑 <b>پنل مدیریت کل KhashiBuilder</b>\n"
        . "━━━━━━━━━━━━━━━━━━━━\n"
        . "👥 کل کاربران: <b>{$totalUsers}</b>\n"
        . "🟢 ربات‌های فعال: <b>{$activeBots}</b> | 🔴 منقضی/متوقف: <b>{$expiredBots}</b>\n"
        . "💵 کل واریزی شارژ کیف پول: <code>" . fmt_toman($totalCharged) . "</code>\n"
        . "⚡ کل حجم تایید خودکار ربات‌ها: <code>" . fmt_toman($totalVerified) . "</code>\n"
        . "📅 تعرفه ماهانه فعلی: <code>" . fmt_toman($monthly) . "</code>";

    $kb = [
        'inline_keyboard' => [
            [
                ['text' => '👥 لیست ادمین‌ها و ربات‌ها', 'callback_data' => 'adm_admins_list', 'style' => 'primary'],
                ['text' => '🗄 بکاپ کلی از همه ربات‌ها', 'callback_data' => 'adm_full_backup', 'style' => 'success'],
            ],
            [
                ['text' => '📢 پیام همگانی به ادمین‌ها', 'callback_data' => 'adm_bc_owners', 'style' => 'primary'],
                ['text' => '📣 پیام همگانی به همه کاربران', 'callback_data' => 'adm_bc_all', 'style' => 'primary'],
            ],
            [
                ['text' => '✉️ ارسال پیام به کاربر', 'callback_data' => 'adm_dm_user', 'style' => 'primary'],
                ['text' => '🚫 بن / آنبن کردن کاربر', 'callback_data' => 'adm_ban_toggle', 'style' => 'danger'],
            ],
            [
                ['text' => '💰 افزایش/کاهش تعرفه ماهانه', 'callback_data' => 'adm_set_price', 'style' => 'primary'],
                ['text' => '💵 افزایش/کاهش موجودی کاربر', 'callback_data' => 'adm_adj_wallet', 'style' => 'success'],
            ],
            [
                ['text' => '🎁 افزایش/کاهش سقف ربات', 'callback_data' => 'adm_adj_quota', 'style' => 'success'],
                ['text' => '📦 مدیریت بسته‌های تعرفه', 'callback_data' => 'adm_manage_pkgs', 'style' => 'primary'],
            ],
            [
                ['text' => '💳 تنظیم شماره کارت', 'callback_data' => 'adm_set_card', 'style' => 'success'],
                ['text' => '📲 لینک وب‌هوک SMS من', 'callback_data' => 'adm_sms_link', 'style' => 'primary'],
            ],
            [
                ['text' => '🔄 آپدیت هسته همه ربات‌ها', 'callback_data' => 'adm_sync_all', 'style' => 'primary'],
            ],
            [
                ['text' => '🏠 بازگشت به صفحه اصلی', 'callback_data' => 'back_home', 'style' => 'primary'],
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
    $monthly   = (int) setting_get('monthly_price_toman', '550000');

    $text = "🤖 <b>مدیریت ربات @{$bot['bot_username']}</b>\n"
        . "━━━━━━━━━━━━━━━━━━━━\n"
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

function create_wallet_charge_invoice(int $chatId, int $userId, int $baseAmount, string $intentTag = ''): void
{
    $minCharge = (int) setting_get('min_charge_toman', '50000');
    if ($baseAmount < $minCharge) {
        $baseAmount = $minCharge;
    }

    $cardNumber = trim(setting_get('card_number', ''));
    $cardHolder = trim(setting_get('card_holder', ''));
    if ($cardNumber === '') {
        tg_send($chatId, '⚠️ شماره کارت پرداخت هنوز توسط ادمین کل تنظیم نشده است.');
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
    tg_send($chatId, $txt, $kb);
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

    if ($cbData === 'start_create_bot') {
        $monthly = (int) setting_get('monthly_price_toman', '550000');
        if ((int) $user['balance'] < $monthly) {
            $deficit = $monthly - (int) $user['balance'];
            tg_edit(
                $chatId,
                $msgId,
                "⚠️ <b>موجودی کیف پول برای ساخت ربات جدید کافی نیست!</b>\n"
                . "━━━━━━━━━━━━━━━━━━━━\n"
                . "💰 هزینه راه‌اندازی (اشتراک ۱ ماهه): <code>" . fmt_toman($monthly) . "</code>\n"
                . "💳 موجودی فعلی شما: <code>" . fmt_toman((int) $user['balance']) . "</code>\n"
                . "📉 مبلغ مورد نیاز: <code>" . fmt_toman($deficit) . "</code>\n\n"
                . "روی دکمه زیر بزنید تا فاکتور پرداخت خودکار صادر شود و بلافاصله بعد از واریز به بخش ساخت ربات هدایت شوید 👇",
                [
                    'inline_keyboard' => [
                        [['text' => '💳 پرداخت فوری (' . fmt_toman($deficit) . ') و ساخت ربات', 'callback_data' => 'pay_intent_create', 'style' => 'success']],
                        [['text' => '🏠 بازگشت به صفحه اصلی', 'callback_data' => 'back_home']],
                    ],
                ]
            );
            exit('OK');
        }
        user_set_step($fromId, 'await_new_bot_token');
        tg_edit(
            $chatId,
            $msgId,
            "🤖 <b>ساخت ربات اختصاصی جدید</b>\n"
            . "━━━━━━━━━━━━━━━━━━━━\n"
            . "1️⃣ وارد ربات @BotFather شوید و با دستور <code>/newbot</code> یک ربات جدید بسازید.\n"
            . "2️⃣ <b>توکن (API Token)</b> دریافتی را همینجا ارسال کنید.\n\n"
            . "💰 هزینه راه‌اندازی (اشتراک ۱ ماهه): <code>" . fmt_toman($monthly) . "</code> (از کیف پول کسر می‌شود)",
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
        $monthly = (int) setting_get('monthly_price_toman', '550000');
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
        db()->prepare("UPDATE child_bots SET expires_at = ?, expiry_notified_stage = 0 WHERE id = ?")->execute([$newExp, $botId]);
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
        tg_send($chatId, "⏳ در حال گرفتن بکاپ از دیتابیس ربات @{$bot['bot_username']}...");
        $res = backup_child_bot($bot, true);
        if (!$res['ok']) {
            tg_send($chatId, '❌ خطا در بکاپ‌گیری: ' . h((string) $res['error']));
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
            $childPdo->prepare("INSERT INTO config (scope, name, value) VALUES ('setting', 'sms_webhook_secret', ?) ON DUPLICATE KEY UPDATE value = VALUES(value)")
                ->execute([$newSecret]);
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

    // ── Super Admin Callbacks ──
    if ($isAdmin) {
        if ($cbData === 'adm_admins_list') {
            $rows = db()->query(
                "SELECT cb.*, u.username AS owner_username, u.first_name AS owner_name, u.balance AS owner_balance
                 FROM child_bots cb
                 LEFT JOIN users u ON u.id = cb.owner_id
                 WHERE cb.status != 'deleted'
                 ORDER BY cb.id DESC
                 LIMIT 25"
            )->fetchAll();

            if (!$rows) {
                $txt = "👥 <b>لیست ادمین‌ها و ربات‌ها</b>\n━━━━━━━━━━━━━━━━━━━━\n\nهنوز هیچ رباتی ثبت نشده است.";
            } else {
                $lines = ["👥 <b>لیست ادمین‌های سازنده ربات (" . count($rows) . " مورد)</b>\n━━━━━━━━━━━━━━━━━━━━\n"];
                foreach ($rows as $r) {
                    $dot   = $r['status'] === 'active' ? '🟢' : ($r['status'] === 'expired' ? '🔴' : '🟡');
                    $uTag  = !empty($r['owner_username']) ? '@' . h((string) $r['owner_username']) : h((string) ($r['owner_name'] ?: 'بدون نام'));
                    $dLeft = days_left((string) $r['expires_at']);
                    $lines[] = "{$dot} <b>@{$r['bot_username']}</b>\n"
                        . "   👤 ادمین: {$uTag} (<code>{$r['owner_id']}</code>)\n"
                        . "   💳 کیف پول: <code>" . fmt_toman((int) $r['owner_balance']) . "</code> | ⏳ {$dLeft} روز\n"
                        . "   ⚡ سقف: <code>" . fmt_toman((int) $r['quota_remaining']) . "</code>";
                }
                $txt = implode("\n\n", $lines);
            }
            $kb = [
                'inline_keyboard' => [
                    [['text' => '🗄 بکاپ کلی از همه ربات‌ها', 'callback_data' => 'adm_full_backup', 'style' => 'success']],
                    [
                        ['text' => '🔙 پنل مدیریت کل', 'callback_data' => 'admin_panel'],
                        ['text' => '🏠 صفحه اصلی', 'callback_data' => 'back_home'],
                    ],
                ],
            ];
            tg_edit($chatId, $msgId, $txt, $kb);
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
                '💰 مبلغ جدید اشتراک ماهانه ربات را به تومان ارسال کنید (فعلی: ' . fmt_toman((int) setting_get('monthly_price_toman', '550000')) . '):',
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

if ($step === 'await_new_bot_token') {
    user_set_step($fromId, 'none');
    tg_send($chatId, '⏳ در حال بررسی توکن، ساخت دیتابیس اختصاصی و نصب KashiBot... لطفاً چند ثانیه صبر کنید.');
    $res = provision_child_bot($fromId, $text);
    if (!$res['ok']) {
        $kb = !empty($res['no_fund']) ? ['inline_keyboard' => [[['text' => '💳 شارژ کیف پول', 'callback_data' => 'wallet_charge']]]] : null;
        tg_send($chatId, '❌ ' . h((string) $res['error']), $kb);
        exit('OK');
    }

    $msg = "🎉 <b>ربات اختصاصی شما با موفقیت ساخته و راه‌اندازی شد!</b>\n"
        . "━━━━━━━━━━━━━━━━━━━━\n"
        . "🤖 ربات شما: <b>@{$res['bot_username']}</b>\n"
        . "👑 ادمین اصلی: <code>{$fromId}</code> (وارد ربات شوید و <code>/start</code> بزنید)\n"
        . "⏳ اعتبار اشتراک: تا <code>{$res['expires_at']}</code> (۳۰ روز)\n"
        . "💰 هزینه کسرشده: <code>" . fmt_toman((int) ($res['charged_toman'] ?? 0)) . "</code>\n"
        . "💳 موجودی باقی‌مانده کیف پول: <code>" . fmt_toman((int) ($res['balance_after'] ?? 0)) . "</code>\n"
        . "━━━━━━━━━━━━━━━━━━━━\n"
        . "📲 <b>لینک وب‌هوک پیامک بانک (اختصاصی شما):</b>\n<code>{$res['sms_url']}</code>\n\n"
        . "📱 <b>لینک مینی‌اپ اختصاصی شما:</b>\n<code>{$res['miniapp_url']}</code>\n\n"
        . "💡 برای فعال شدن تایید خودکار پیامک بانک، یک بسته «سقف تایید خودکار» از دکمه زیر تهیه کنید.";
    $kb = [
        'inline_keyboard' => [
            [['text' => '📋 کپی لینک وب‌هوک SMS', 'copy_text' => ['text' => $res['sms_url']], 'style' => 'primary']],
            [
                ['text' => '🤖 آموزش اندروید (MacroDroid)', 'callback_data' => 'bot_sms_guide_' . $res['bot_id'], 'style' => 'success'],
                ['text' => '🍎 آموزش آیفون (Shortcuts)', 'callback_data' => 'bot_ios_guide_' . $res['bot_id'], 'style' => 'primary'],
            ],
            [['text' => '📦 خرید بسته سقف تایید خودکار', 'callback_data' => 'bot_quota_' . $res['bot_id'], 'style' => 'success']],
            [['text' => '⚙️ مدیریت این ربات', 'callback_data' => 'bot_view_' . $res['bot_id']]],
        ],
    ];
    tg_send($chatId, $msg, $kb);

    if (SUPER_ADMIN_ID > 0 && $fromId !== SUPER_ADMIN_ID) {
        tg_send(SUPER_ADMIN_ID, "🆕 <b>ربات جدید در ربات‌ساز ساخته شد!</b>\n🤖 @{$res['bot_username']}\n👤 مالک: <code>{$fromId}</code>");
    }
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
            $notice = '✅ هزینه ماهانه ربات به <code>' . fmt_toman($val) . '</code> تغییر یافت.';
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
