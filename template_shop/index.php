<?php
/**
 * KashiShop — Full-Featured Digital Goods & Accounts Store Bot (v2)
 * Features:
 * 1. Live Auto-Pay Mini App (Mint-Pay 3D POS) + Manual Receipt Checkout
 * 2. Custom Input Products (Telegram ID / UID / Email collected before payment)
 * 3. Auto USD-pegged Product Pricing (synced with live USD/Toman rate)
 * 4. Product Photos, Direct File Delivery, & Bulk Quantity Selector
 * 5. Warranty / Broken Account Claim with 1-Click Admin Stock Replacement + 2-Way Tickets
 * 6. Low-Stock Admin Alerts & Customer "Notify Me When Back in Stock"
 * 7. Bulk Stock Import (paste 100+ lines OR upload .txt file)
 * 8. Referral Program with Auto Purchase Commission + Wallet Gift Codes
 * 9. Force-Join Channel Lock + Live Report Channel + Hourly Auto-Backup
 * 100% Colored Inline Buttons everywhere.
 */

declare(strict_types=1);

date_default_timezone_set('Asia/Tehran');
ini_set('default_charset', 'UTF-8');
ini_set('error_log', __DIR__ . '/error_log');

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib.php';

$expectedSecret = s_get('webhook_secret', '');
$providedSecret = (string) ($_GET['secret'] ?? ($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? ''));
if ($expectedSecret !== '' && !hash_equals($expectedSecret, $providedSecret)) {
    http_response_code(403);
    exit('Forbidden');
}

$update = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($update)) {
    exit('OK');
}

$message = $update['message'] ?? null;
$cb      = $update['callback_query'] ?? null;

$fromId = 0; $chatId = 0; $username = null; $firstName = null;
$text = ''; $cbData = ''; $cbId = ''; $msgId = 0;

if ($message) {
    if (($message['chat']['type'] ?? '') !== 'private') {
        exit('OK');
    }
    $fromId    = (int) ($message['from']['id'] ?? 0);
    $chatId    = (int) ($message['chat']['id'] ?? $fromId);
    $username  = $message['from']['username'] ?? null;
    $firstName = $message['from']['first_name'] ?? null;
    $text      = trim((string) ($message['text'] ?? ''));
    $msgId     = (int) ($message['message_id'] ?? 0);
} elseif ($cb) {
    $fromId    = (int) ($cb['from']['id'] ?? 0);
    $chatId    = (int) ($cb['message']['chat']['id'] ?? $fromId);
    $username  = $cb['from']['username'] ?? null;
    $firstName = $cb['from']['first_name'] ?? null;
    $cbData    = (string) ($cb['data'] ?? '');
    $cbId      = (string) ($cb['id'] ?? '');
    $msgId     = (int) ($cb['message']['message_id'] ?? 0);
} else {
    exit('OK');
}

if ($fromId <= 0) {
    exit('OK');
}

$refBy = null;
if ($text !== '' && preg_match('/^\/start\s+ref_(\d+)$/i', $text, $rm)) {
    $refBy = (int) $rm[1];
}

$user    = s_user_ensure($fromId, $username, $firstName, $refBy);
$isAdmin = ((string) $fromId === (string) $adminnumber);

if ((int) $user['is_banned'] === 1 && !$isAdmin) {
    stg_send($chatId, '⛔️ حساب شما در این فروشگاه مسدود شده است.');
    exit('OK');
}

// ─────────────────────────────────────────────────────────────
// Force Join Gate Helper
// ─────────────────────────────────────────────────────────────
function shop_force_join_prompt(int $chatId, ?int $msgId = null): void
{
    $chan = trim(s_get('force_join_channel', ''));
    $link = trim(s_get('force_join_link', ''));
    if ($link === '' && str_starts_with($chan, '@')) {
        $link = 'https://t.me/' . ltrim($chan, '@');
    }
    $rows = [];
    if ($link !== '') {
        $rows[] = [['text' => '📢 عضویت در کانال فروشگاه', 'url' => $link, 'style' => 'primary']];
    }
    $rows[] = [['text' => '✅ عضو شدم (بررسی مجدد)', 'callback_data' => 's_check_join', 'style' => 'success']];
    $txt = "🔒 <b>عضویت اجباری در کانال</b>\n━━━━━━━━━━━━━━━━━━━━\nبرای استفاده از امکانات فروشگاه، لطفاً ابتدا در کانال رسمی ما عضو شوید و سپس روی دکمه زیر بزنید 👇";
    if ($msgId) {
        stg_edit($chatId, $msgId, $txt, ['inline_keyboard' => $rows]);
    } else {
        stg_send($chatId, $txt, ['inline_keyboard' => $rows]);
    }
}

// ─────────────────────────────────────────────────────────────
// View Builders
// ─────────────────────────────────────────────────────────────
function shop_home_view(array $user, bool $isAdmin): array
{
    $shopName = s_get('shop_name', 'فروشگاه دیجیتالی');
    $welcome  = s_get('welcome_text', 'خوش آمدید!');
    $usdLine  = s_usd_line();

    $txt = "🛒 <b>" . sh($shopName) . "</b>\n"
        . "━━━━━━━━━━━━━━━━━━━━\n\n"
        . "<blockquote>" . sh($welcome) . "</blockquote>\n\n"
        . "💳 موجودی کیف پول شما: <code>" . sfmt((int) $user['balance']) . "</code>"
        . $usdLine . "\n\n"
        . "از منوی زیر انتخاب کنید 👇";

    $rows = [
        [['text' => '🛒 مشاهده محصولات و خرید', 'callback_data' => 's_cats', 'style' => 'success']],
    ];

    // Quick VIP buttons for Telegram & Instagram hubs if they have active priced items
    $hubRow = [];
    $tgCat = sdb()->query("SELECT c.id FROM categories c INNER JOIN products p ON p.category_id = c.id WHERE c.section_key = 'telegram' AND p.is_active = 1 AND p.price_toman > 0 LIMIT 1")->fetchColumn();
    if ($tgCat) {
        $hubRow[] = ['text' => '✈️ محصولات تلگرام', 'callback_data' => 's_cat_' . $tgCat, 'style' => 'primary'];
    }
    $igCat = sdb()->query("SELECT c.id FROM categories c INNER JOIN products p ON p.category_id = c.id WHERE c.section_key = 'instagram' AND p.is_active = 1 AND p.price_toman > 0 LIMIT 1")->fetchColumn();
    if ($igCat) {
        $hubRow[] = ['text' => '📸 خدمات اینستاگرام', 'callback_data' => 's_cat_' . $igCat, 'style' => 'success'];
    }
    if (!empty($hubRow)) {
        $rows[] = $hubRow;
    }

    $rows[] = [
        ['text' => '📦 سفارش‌های من', 'callback_data' => 's_orders', 'style' => 'primary'],
        ['text' => '💳 کیف پول و کد هدیه', 'callback_data' => 's_wallet', 'style' => 'success'],
    ];
    $rows[] = [
        ['text' => '🤝 زیرمجموعه‌گیری', 'callback_data' => 's_referral', 'style' => 'primary'],
        ['text' => '🎫 تیکت پشتیبانی', 'callback_data' => 's_tickets', 'style' => 'primary'],
    ];

    $customBtns = sdb()->query("SELECT * FROM custom_buttons WHERE is_active = 1 ORDER BY sort_order ASC, id ASC")->fetchAll();
    $chunk = [];
    foreach ($customBtns as $b) {
        if ($b['btn_type'] === 'url') {
            $chunk[] = ['text' => (string) $b['title'], 'url' => (string) $b['content'], 'style' => (string) ($b['style'] ?: 'primary')];
        } else {
            $chunk[] = ['text' => (string) $b['title'], 'callback_data' => 's_cbtn_' . $b['id'], 'style' => (string) ($b['style'] ?: 'primary')];
        }
        if (count($chunk) === 2) {
            $rows[] = $chunk;
            $chunk  = [];
        }
    }
    if (!empty($chunk)) {
        $rows[] = $chunk;
    }

    $sup = trim(s_get('support_username', ''));
    if ($sup !== '') {
        $rows[] = [['text' => '🛟 پشتیبانی مستقیم', 'url' => 'https://t.me/' . ltrim($sup, '@'), 'style' => 'primary']];
    }

    if ($isAdmin) {
        $rows[] = [['text' => '👑 پنل مدیریت فروشگاه', 'callback_data' => 'sa_panel', 'style' => 'danger']];
    }

    return ['text' => $txt, 'kb' => ['inline_keyboard' => $rows]];
}

function shop_admin_panel(?string $notice = null): array
{
    $uCnt   = (int) sdb()->query('SELECT COUNT(*) FROM users')->fetchColumn();
    $pCnt   = (int) sdb()->query('SELECT COUNT(*) FROM products WHERE is_active = 1')->fetchColumn();
    $sCnt   = (int) sdb()->query('SELECT COUNT(*) FROM stock_items WHERE is_sold = 0')->fetchColumn();
    $oCnt   = (int) sdb()->query('SELECT COUNT(*) FROM orders')->fetchColumn();
    $tktCnt = (int) sdb()->query("SELECT COUNT(*) FROM tickets WHERE status = 'open'")->fetchColumn();
    $clmCnt = (int) sdb()->query("SELECT COUNT(*) FROM orders WHERE warranty_status = 'pending'")->fetchColumn();
    $rev    = (int) sdb()->query('SELECT COALESCE(SUM(amount_toman), 0) FROM orders')->fetchColumn();
    $smsOn  = s_get('sms_autoverify_enabled', '1') === '1';
    $bkOn   = s_get('hourly_backup_enabled', '1') === '1';
    $usd    = s_usd_line();

    $pre = $notice ? "{$notice}\n━━━━━━━━━━━━━━━━━━━━\n\n" : '';
    $txt = $pre
        . "👑 <b>پنل مدیریت فروشگاه</b>\n"
        . "━━━━━━━━━━━━━━━━━━━━\n"
        . "👥 مشتریان: <b>{$uCnt}</b> | 🛍 محصولات: <b>{$pCnt}</b> | 🔐 انبار: <b>{$sCnt}</b>\n"
        . "📦 سفارش‌ها: <b>{$oCnt}</b> | 💰 کل فروش: <code>" . sfmt($rev) . "</code>\n"
        . "🎫 تیکت باز: <b>{$tktCnt}</b> | 🔄 گارانتی منتظر: <b>{$clmCnt}</b>"
        . $usd;

    $kb = [
        'inline_keyboard' => [
            [
                ['text' => '✈️ محصولات تلگرام', 'callback_data' => 'sa_hub_telegram', 'style' => 'primary'],
                ['text' => '📸 خدمات اینستاگرام', 'callback_data' => 'sa_hub_instagram', 'style' => 'success'],
            ],
            [
                ['text' => '📁 دسته‌بندی‌ها', 'callback_data' => 'sa_cats', 'style' => 'primary'],
                ['text' => '🛍 محصولات و انبار', 'callback_data' => 'sa_prods', 'style' => 'success'],
            ],
            [
                ['text' => '🎫 تیکت‌ها (' . $tktCnt . ')', 'callback_data' => 'sa_tickets', 'style' => $tktCnt > 0 ? 'danger' : 'primary'],
                ['text' => '🎨 دکمه‌های دلخواه', 'callback_data' => 'sa_cbtns', 'style' => 'primary'],
            ],
            [
                ['text' => '🏷 کدهای تخفیف (تومانی)', 'callback_data' => 'sa_discounts', 'style' => 'primary'],
                ['text' => '🎁 کدهای هدیه', 'callback_data' => 'sa_gifts', 'style' => 'success'],
            ],
            [
                ['text' => '💳 شماره کارت', 'callback_data' => 'sa_card', 'style' => 'success'],
                ['text' => '📲 پیامک خودکار: ' . ($smsOn ? 'روشن' : 'خاموش'), 'callback_data' => 'sa_toggle_sms', 'style' => $smsOn ? 'success' : 'danger'],
            ],
            [
                ['text' => '📢 کانال اجباری', 'callback_data' => 'sa_fjoin', 'style' => 'primary'],
                ['text' => '📊 گپ گزارشات', 'callback_data' => 'sa_report_ch', 'style' => 'primary'],
            ],
            [
                ['text' => '🤝 پاداش دعوت: ' . number_format((int) s_get('referral_reward_toman', '20000')) . ' ت', 'callback_data' => 'sa_ref_amt', 'style' => 'primary'],
                ['text' => '💵 دلار: ' . (s_get('show_usd_rate', '1') === '1' ? 'روشن' : 'خاموش'), 'callback_data' => 'sa_toggle_usd', 'style' => 'primary'],
            ],
            [
                ['text' => '🗄 بکاپ فوری', 'callback_data' => 'sa_backup_now', 'style' => 'success'],
                ['text' => '⏰ بکاپ ساعتی: ' . ($bkOn ? 'روشن' : 'خاموش'), 'callback_data' => 'sa_toggle_bk', 'style' => $bkOn ? 'success' : 'danger'],
            ],
            [
                ['text' => '✏️ نام و خوش‌آمد', 'callback_data' => 'sa_welcome', 'style' => 'primary'],
                ['text' => '🛟 آیدی پشتیبانی', 'callback_data' => 'sa_support', 'style' => 'primary'],
            ],
            [
                ['text' => '📢 پیام همگانی', 'callback_data' => 'sa_broadcast', 'style' => 'primary'],
                ['text' => '💵 کیف پول مشتری', 'callback_data' => 'sa_wallet', 'style' => 'success'],
            ],
            [['text' => '🏠 بازگشت به فروشگاه', 'callback_data' => 's_home', 'style' => 'primary']],
        ],
    ];
    return ['text' => $txt, 'kb' => $kb];
}

function shop_show_manual_invoice(int $chatId, int $invId): void
{
    $st = sdb()->prepare('SELECT * FROM invoices WHERE id = ? LIMIT 1');
    $st->execute([$invId]);
    $inv = $st->fetch();
    if (!$inv) {
        return;
    }
    $card = trim(s_get('card_number', ''));
    $hold = trim(s_get('card_holder', ''));
    $uniq = (int) $inv['unique_amount'];
    $rial = $uniq * 10;

    $txt = "📸 <b>پرداخت کارت‌به‌کارت (ارسال فیش دستی)</b>\n"
        . "━━━━━━━━━━━━━━━━━━━━\n"
        . "🧾 کد فاکتور: <code>{$inv['order_code']}</code>\n"
        . "💵 مبلغ: <code>" . number_format($uniq) . "</code> تومان (<code>" . number_format($rial) . "</code> ریال)\n\n"
        . "💳 شماره کارت:\n<code>{$card}</code>\n"
        . ($hold !== '' ? "👤 به نام: <b>" . sh($hold) . "</b>\n" : '')
        . "\n👇 پس از واریز، عکس فیش را ارسال کنید:";

    $kb = [
        'inline_keyboard' => [
            [['text' => '📋 کپی شماره کارت', 'copy_text' => ['text' => $card], 'style' => 'primary']],
            [['text' => '📸 ارسال عکس فیش (تایید دستی)', 'callback_data' => "s_rcpt_{$invId}", 'style' => 'success']],
            [['text' => '🏠 بازگشت به صفحه اصلی', 'callback_data' => 's_home', 'style' => 'primary']],
        ],
    ];
    stg_send($chatId, $txt, $kb);
}

function shop_create_invoice(int $chatId, int $userId, int $baseAmount, ?int $productId = null, ?string $discountCode = null, int $qty = 1, ?string $customerInput = null): void
{
    global $domainhosts, $APIKEY;
    $card = trim(s_get('card_number', ''));
    if ($card === '') {
        stg_send($chatId, '⚠️ شماره کارت فروشگاه هنوز توسط مدیر تنظیم نشده است.', ['inline_keyboard' => [[['text' => '🏠 صفحه اصلی', 'callback_data' => 's_home', 'style' => 'primary']]]]);
        return;
    }

    $smsOn  = s_get('sms_autoverify_enabled', '1') === '1';
    $expMin = max(5, (int) s_get('sms_invoice_expire_min', '15'));
    $uniq   = s_gen_unique_amount($baseAmount);
    $code   = 'KS' . date('ymd') . strtoupper(bin2hex(random_bytes(3)));
    $expAt  = date('Y-m-d H:i:s', time() + ($expMin * 60));

    sdb()->prepare(
        "INSERT INTO invoices (order_code, user_id, product_id, quantity, customer_input, discount_code, base_amount, unique_amount, status, expires_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'pending', ?)"
    )->execute([$code, $userId, $productId, max(1, $qty), $customerInput, $discountCode, $baseAmount, $uniq, $expAt]);
    $invId = (int) sdb()->lastInsertId();

    if (!$smsOn) {
        shop_show_manual_invoice($chatId, $invId);
        return;
    }

    $sig = hash_hmac('sha256', 'shop_ap:' . $invId, md5((string) $APIKEY));
    $cleanDom = preg_replace('#^https?://#i', '', rtrim((string) $domainhosts, '/'));
    $posUrl = "https://{$cleanDom}/app/autopay.php?inv={$invId}&sig={$sig}";

    $txt = "💳 <b>انتخاب روش پرداخت فاکتور</b>\n"
        . "━━━━━━━━━━━━━━━━━━━━\n"
        . "🧾 کد فاکتور: <code>{$code}</code>\n"
        . "💰 مبلغ دقیق: <code>" . number_format($uniq) . "</code> تومان\n"
        . "⏳ مهلت پرداخت: <b>{$expMin} دقیقه</b>\n\n"
        . "⚡️ برای <b>تایید آنی و خودکار</b>، روی «تایید خودکار (مینی‌اپ)» بزنید.\n"
        . "یا می‌توانید عکس فیش را برای تایید دستی ارسال کنید 👇";

    $kb = [
        'inline_keyboard' => [
            [['text' => '⚡️ تایید خودکار آنی (مینی‌اپ POS)', 'web_app' => ['url' => $posUrl], 'style' => 'success']],
            [['text' => '📸 ارسال فیش (تایید دستی)', 'callback_data' => "s_manual_pay_{$invId}", 'style' => 'primary']],
            [['text' => '🏠 بازگشت به صفحه اصلی', 'callback_data' => 's_home', 'style' => 'danger']],
        ],
    ];
    stg_send($chatId, $txt, $kb);
}

function shop_show_product_detail(int $chatId, int $msgId, array $user, int $pid, int $qty = 1, bool $fromPhoto = false): void
{
    $st = sdb()->prepare(
        "SELECT p.*,
                (SELECT COUNT(*) FROM stock_items s WHERE s.product_id = p.id AND s.is_sold = 0) AS stock_cnt
         FROM products p WHERE p.id = ? AND p.is_active = 1 LIMIT 1"
    );
    $st->execute([$pid]);
    $p = $st->fetch();
    if (!$p) {
        return;
    }

    $dType   = (string) ($p['delivery_type'] ?? 'stock');
    $stockN  = (int) ($p['stock_cnt'] ?? 0);
    $inStock = ($dType !== 'stock') || ($stockN > 0);
    $maxQty  = $dType === 'stock' ? max(1, min(20, $stockN)) : ($dType === 'file' ? 1 : 20);
    $qty     = max(1, min($maxQty, $qty));

    $typeLabel = match ($dType) {
        'manual'       => '✋ تحویل دستی توسط ادمین',
        'custom_input' => '📝 سفارشی (دریافت اطلاعات از شما)',
        'file'         => '📎 تحویل فوری فایل',
        default        => "📦 موجودی آماده تحویل آنی: <b>{$stockN} عدد</b>",
    };

    $priceLine = s_product_price_str($p, $qty);
    $txt = "🛍 <b>" . sh((string) $p['title']) . "</b>\n"
        . "━━━━━━━━━━━━━━━━━━━━\n"
        . (!empty($p['description']) ? "📝 " . sh((string) $p['description']) . "\n\n" : '')
        . "💰 قیمت" . ($qty > 1 ? " ({$qty} عدد)" : '') . ": <code>{$priceLine}</code>\n"
        . $typeLabel . "\n"
        . "💳 موجودی کیف پول شما: <code>" . sfmt((int) $user['balance']) . "</code>";

    $rows = [];
    if ($inStock) {
        if ($dType !== 'file' && $maxQty > 1) {
            $minusQ = max(1, $qty - 1);
            $plusQ  = min($maxQty, $qty + 1);
            $rows[] = [
                ['text' => '➖', 'callback_data' => "s_prod_{$pid}_{$minusQ}", 'style' => 'danger'],
                ['text' => "🔢 تعداد: {$qty} عدد", 'callback_data' => 's_noop_info', 'style' => 'primary'],
                ['text' => '➕', 'callback_data' => "s_prod_{$pid}_{$plusQ}", 'style' => 'success'],
            ];
        }
        $rows[] = [['text' => '💳 خرید مستقیم (تایید خودکار / فیش)', 'callback_data' => "s_buy_card_{$pid}_{$qty}", 'style' => 'success']];
        $rows[] = [['text' => '👛 خرید از کیف پول', 'callback_data' => "s_buy_wal_{$pid}_{$qty}", 'style' => 'primary']];
        $rows[] = [['text' => '🏷 اعمال کد تخفیف', 'callback_data' => "s_apply_disc_{$pid}_{$qty}", 'style' => 'primary']];
    } else {
        $rows[] = [['text' => '❌ فعلاً ناموجود است', 'callback_data' => 's_cats', 'style' => 'danger']];
        $rows[] = [['text' => '🔔 موجود شد به من خبر بده', 'callback_data' => "s_alert_me_{$pid}", 'style' => 'success']];
    }
    $rows[] = [
        ['text' => '🔙 بازگشت', 'callback_data' => 's_cat_' . $p['category_id'], 'style' => 'primary'],
        ['text' => '🏠 صفحه اصلی', 'callback_data' => 's_home', 'style' => 'primary'],
    ];

    $rm = ['inline_keyboard' => $rows];
    if (!empty($p['photo_file_id'])) {
        if ($fromPhoto) {
            stg_edit_caption($chatId, $msgId, $txt, $rm);
        } else {
            stg('deleteMessage', ['chat_id' => $chatId, 'message_id' => $msgId]);
            stg_photo($chatId, (string) $p['photo_file_id'], $txt, $rm);
        }
    } else {
        stg_edit($chatId, $msgId, $txt, $rm);
    }
}

function shop_import_stock_text(int $pid, string $rawText): int
{
    $lines = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $rawText))));
    $added = 0;
    $ins   = sdb()->prepare('INSERT INTO stock_items (product_id, email, password, twofa, extra_note) VALUES (?, ?, ?, ?, ?)');
    foreach ($lines as $ln) {
        if (str_contains($ln, '|')) {
            $parts = array_map('trim', explode('|', $ln));
            $ins->execute([$pid, $parts[0] ?? null, $parts[1] ?? null, $parts[2] ?? null, $parts[3] ?? null]);
            $added++;
        } elseif (substr_count($ln, ':') >= 1 && !preg_match('#^https?://#i', $ln)) {
            $parts = array_map('trim', explode(':', $ln));
            $ins->execute([$pid, $parts[0] ?? null, $parts[1] ?? null, $parts[2] ?? null, $parts[3] ?? null]);
            $added++;
        } else {
            $ins->execute([$pid, null, null, null, $ln]);
            $added++;
        }
    }
    return $added;
}

// ─────────────────────────────────────────────────────────────
// Callback Query Router
// ─────────────────────────────────────────────────────────────
if ($cb) {
    if ($cbData === 's_noop_paid') {
        stg('answerCallbackQuery', ['callback_query_id' => $cbId, 'text' => '✅ این مورد قبلاً پردازش شده است.', 'show_alert' => 'true']);
        exit('OK');
    }
    if ($cbData === 's_noop_info') {
        stg('answerCallbackQuery', ['callback_query_id' => $cbId]);
        exit('OK');
    }
    stg('answerCallbackQuery', ['callback_query_id' => $cbId]);

    if ($cbData === 's_check_join') {
        if (s_check_force_join($fromId)) {
            $v = shop_home_view($user, $isAdmin);
            stg_edit($chatId, $msgId, $v['text'], $v['kb']);
        } else {
            shop_force_join_prompt($chatId, $msgId);
        }
        exit('OK');
    }

    if (!$isAdmin && !s_check_force_join($fromId)) {
        shop_force_join_prompt($chatId, $msgId);
        exit('OK');
    }

    if ($cbData === 's_home') {
        s_set_step($fromId, 'none');
        $v = shop_home_view($user, $isAdmin);
        $r = stg_edit($chatId, $msgId, $v['text'], $v['kb']);
        if (empty($r['ok'])) {
            stg_send($chatId, $v['text'], $v['kb']);
        }
        exit('OK');
    }

    if (preg_match('/^s_cbtn_(\d+)$/', $cbData, $m)) {
        $st = sdb()->prepare('SELECT * FROM custom_buttons WHERE id = ? AND is_active = 1 LIMIT 1');
        $st->execute([(int) $m[1]]);
        $b = $st->fetch();
        if ($b) {
            stg_edit($chatId, $msgId, "📌 <b>" . sh((string) $b['title']) . "</b>\n━━━━━━━━━━━━━━━━━━━━\n\n" . sh((string) $b['content']), ['inline_keyboard' => [[['text' => '🏠 بازگشت به صفحه اصلی', 'callback_data' => 's_home', 'style' => 'primary']]]]);
        }
        exit('OK');
    }

    if ($cbData === 's_cats') {
        $cats = sdb()->query('SELECT * FROM categories WHERE is_active = 1 ORDER BY sort_order ASC, id ASC')->fetchAll();
        $rows = [];
        foreach ($cats as $c) {
            $rows[] = [['text' => '📁 ' . $c['title'], 'callback_data' => 's_cat_' . $c['id'], 'style' => 'primary']];
        }
        $rows[] = [['text' => '🏠 بازگشت به صفحه اصلی', 'callback_data' => 's_home', 'style' => 'primary']];
        $txt = !empty($cats) ? "🛒 <b>دسته‌بندی محصولات فروشگاه</b>\n━━━━━━━━━━━━━━━━━━━━\nدسته‌بندی مورد نظر را انتخاب کنید 👇" : "🛒 هنوز دسته‌بندی ثبت نشده است.";
        $r = stg_edit($chatId, $msgId, $txt, ['inline_keyboard' => $rows]);
        if (empty($r['ok'])) stg_send($chatId, $txt, ['inline_keyboard' => $rows]);
        exit('OK');
    }

    if (preg_match('/^s_cat_(\d+)$/', $cbData, $m)) {
        $catId = (int) $m[1];
        $prods = sdb()->prepare("SELECT p.*, (SELECT COUNT(*) FROM stock_items s WHERE s.product_id = p.id AND s.is_sold = 0) AS stock_cnt FROM products p WHERE p.category_id = ? AND p.is_active = 1 ORDER BY p.sort_order ASC, p.id ASC");
        $prods->execute([$catId]);
        $list = $prods->fetchAll();
        $rows = [];
        foreach ($list as $p) {
            $dType = (string) ($p['delivery_type'] ?? 'stock');
            $avail = match ($dType) {
                'manual'       => 'دستی',
                'custom_input' => 'سفارشی',
                'file'         => 'فایل',
                default        => "موجودی: {$p['stock_cnt']}",
            };
            $style = ($dType === 'stock' && (int) $p['stock_cnt'] === 0) ? 'danger' : 'success';
            $rows[] = [[
                'text'          => "{$p['title']} • " . s_product_price_str($p) . " ({$avail})",
                'callback_data' => 's_prod_' . $p['id'],
                'style'         => $style,
            ]];
        }
        $rows[] = [['text' => '🔙 دسته‌بندی‌ها', 'callback_data' => 's_cats', 'style' => 'primary'], ['text' => '🏠 صفحه اصلی', 'callback_data' => 's_home', 'style' => 'primary']];
        $txt = !empty($list) ? "🛍 <b>محصولات این دسته‌بندی</b>\nروی محصول مورد نظر بزنید 👇" : "🛍 در این دسته‌بندی محصولی وجود ندارد.";
        $r = stg_edit($chatId, $msgId, $txt, ['inline_keyboard' => $rows]);
        if (empty($r['ok'])) stg_send($chatId, $txt, ['inline_keyboard' => $rows]);
        exit('OK');
    }

    if (preg_match('/^s_prod_(\d+)(?:_(\d+))?$/', $cbData, $m)) {
        $isPhotoMsg = !empty($cb['message']['photo']);
        shop_show_product_detail($chatId, $msgId, $user, (int) $m[1], isset($m[2]) ? (int) $m[2] : 1, $isPhotoMsg);
        exit('OK');
    }

    if (preg_match('/^s_alert_me_(\d+)$/', $cbData, $m)) {
        $pid = (int) $m[1];
        sdb()->prepare('INSERT IGNORE INTO stock_alerts (product_id, user_id) VALUES (?, ?)')->execute([$pid, $fromId]);
        stg_send($chatId, "🔔 ثبت شد! به محض شارژ شدن انبار این محصول، ربات فوراً به شما پیام می‌دهد.", ['inline_keyboard' => [[['text' => '🏠 صفحه اصلی', 'callback_data' => 's_home', 'style' => 'primary']]]]);
        exit('OK');
    }

    if (preg_match('/^s_buy_(wal|card)_(\d+)(?:_(\d+))?$/', $cbData, $m)) {
        $method = $m[1];
        $pid    = (int) $m[2];
        $qty    = max(1, isset($m[3]) ? (int) $m[3] : 1);
        $st = sdb()->prepare('SELECT * FROM products WHERE id = ? AND is_active = 1 LIMIT 1');
        $st->execute([$pid]);
        $p = $st->fetch();
        if (!$p) exit('OK');

        if (($p['delivery_type'] ?? 'stock') === 'custom_input') {
            $prompt = trim((string) ($p['input_prompt'] ?: 'لطفاً آیدی تلگرام، ایمیل یا UID مورد نظر را ارسال کنید:'));
            s_set_step($fromId, 's_await_cust_input', ['pid' => $pid, 'qty' => $qty, 'method' => $method]);
            stg_send($chatId, "📝 <b>ثبت اطلاعات سفارش</b>\n━━━━━━━━━━━━━━━━━━━━\n" . sh($prompt), ['inline_keyboard' => [[['text' => '❌ انصراف', 'callback_data' => "s_prod_{$pid}", 'style' => 'danger']]]]);
            exit('OK');
        }

        $total = s_product_unit_price($p) * $qty;
        if ($method === 'wal') {
            $upd = sdb()->prepare('UPDATE users SET balance = balance - ? WHERE id = ? AND balance >= ?');
            $upd->execute([$total, $fromId, $total]);
            if ($upd->rowCount() === 0) {
                stg_send($chatId, "❌ موجودی کیف پول شما کافی نیست.\n💰 مبلغ: <code>" . sfmt($total) . "</code>\n💳 موجودی: <code>" . sfmt((int) $user['balance']) . "</code>", [
                    'inline_keyboard' => [
                        [['text' => '💳 پرداخت مستقیم (تایید خودکار / فیش)', 'callback_data' => "s_buy_card_{$pid}_{$qty}", 'style' => 'success']],
                        [['text' => '🏠 صفحه اصلی', 'callback_data' => 's_home', 'style' => 'primary']],
                    ],
                ]);
                exit('OK');
            }
            $orderCode = 'KSW' . date('ymd') . strtoupper(bin2hex(random_bytes(3)));
            s_deliver_product($fromId, $p, $total, $orderCode, $qty, null);
        } else {
            shop_create_invoice($chatId, $fromId, $total, $pid, null, $qty, null);
        }
        exit('OK');
    }

    if (preg_match('/^s_apply_disc_(\d+)(?:_(\d+))?$/', $cbData, $m)) {
        $pid = (int) $m[1];
        $qty = max(1, isset($m[2]) ? (int) $m[2] : 1);
        s_set_step($fromId, 's_await_disc', ['pid' => $pid, 'qty' => $qty]);
        stg_send($chatId, '🏷 کد تخفیف خود را ارسال کنید:', ['inline_keyboard' => [[['text' => '❌ انصراف', 'callback_data' => "s_prod_{$pid}_{$qty}", 'style' => 'danger']]]]);
        exit('OK');
    }

    if (preg_match('/^s_manual_pay_(\d+)$/', $cbData, $m)) {
        shop_show_manual_invoice($chatId, (int) $m[1]);
        exit('OK');
    }

    // Orders & Warranty Claim
    if ($cbData === 's_orders') {
        $st = sdb()->prepare('SELECT * FROM orders WHERE user_id = ? ORDER BY id DESC LIMIT 10');
        $st->execute([$fromId]);
        $ords = $st->fetchAll();
        $rows = [];
        if (!$ords) {
            $txt = "📦 <b>سفارش‌های من</b>\n━━━━━━━━━━━━━━━━━━━━\nشما هنوز سفارشی ثبت نکرده‌اید.";
        } else {
            $txt = "📦 <b>۱۰ سفارش اخیر شما:</b>\nبرای مشاهده جزئیات یا گزارش خرابی روی سفارش بزنید 👇";
            foreach ($ords as $o) {
                $ic = $o['status'] === 'delivered' ? '✅' : '⏳';
                $rows[] = [['text' => "{$ic} {$o['product_title']} (×{$o['quantity']}) — {$o['order_code']}", 'callback_data' => 's_ord_' . $o['id'], 'style' => $o['status'] === 'delivered' ? 'success' : 'primary']];
            }
        }
        $rows[] = [['text' => '🏠 بازگشت به صفحه اصلی', 'callback_data' => 's_home', 'style' => 'primary']];
        stg_edit($chatId, $msgId, $txt, ['inline_keyboard' => $rows]);
        exit('OK');
    }

    if (preg_match('/^s_ord_(\d+)$/', $cbData, $m)) {
        $oid = (int) $m[1];
        $st = sdb()->prepare('SELECT * FROM orders WHERE id = ? AND user_id = ? LIMIT 1');
        $st->execute([$oid, $fromId]);
        $o = $st->fetch();
        if ($o) {
            $wTxt = match ($o['warranty_status'] ?? 'none') {
                'pending'  => "\n🔄 وضعیت گارانتی: <b>در حال بررسی ادمین</b>",
                'replaced' => "\n✅ وضعیت گارانتی: <b>تعویض شد</b>",
                'rejected' => "\n❌ وضعیت گارانتی: <b>رد شد</b>",
                default    => '',
            };
            $txt = "🧾 <b>جزئیات سفارش <code>{$o['order_code']}</code></b>\n"
                . "━━━━━━━━━━━━━━━━━━━━\n"
                . "🛍 محصول: <b>" . sh((string) $o['product_title']) . "</b> (×{$o['quantity']})\n"
                . "💰 مبلغ: <code>" . sfmt((int) $o['amount_toman']) . "</code>\n"
                . "🕒 تاریخ: <code>{$o['created_at']}</code>{$wTxt}\n"
                . (!empty($o['customer_input']) ? "\n📝 اطلاعات ارسالی: <code>" . sh((string) $o['customer_input']) . "</code>" : '')
                . (!empty($o['delivered_payload']) ? "\n\n" . $o['delivered_payload'] : '');
            $rows = [];
            if ($o['status'] === 'delivered' && ($o['warranty_status'] ?? 'none') === 'none' && !empty($o['stock_item_id'])) {
                $rows[] = [['text' => '🔄 گزارش خرابی / گارانتی تعویض', 'callback_data' => "s_claim_{$oid}", 'style' => 'danger']];
            }
            $rows[] = [['text' => '🔙 سفارش‌های من', 'callback_data' => 's_orders', 'style' => 'primary'], ['text' => '🏠 صفحه اصلی', 'callback_data' => 's_home', 'style' => 'primary']];
            stg_edit($chatId, $msgId, $txt, ['inline_keyboard' => $rows]);
        }
        exit('OK');
    }

    if (preg_match('/^s_claim_(\d+)$/', $cbData, $m)) {
        $oid = (int) $m[1];
        s_set_step($fromId, 's_await_claim', ['oid' => $oid]);
        stg_send($chatId, "🔄 <b>گزارش خرابی / درخواست گارانتی تعویض</b>\nلطفاً مشکل اکانت یا کد را توضیح دهید:", ['inline_keyboard' => [[['text' => '❌ انصراف', 'callback_data' => "s_ord_{$oid}", 'style' => 'danger']]]]);
        exit('OK');
    }

    // Wallet & Gift Codes
    if ($cbData === 's_wallet') {
        $txt = "💳 <b>کیف پول شما</b>\n━━━━━━━━━━━━━━━━━━━━\nموجودی فعلی: <code>" . sfmt((int) $user['balance']) . "</code>\n\nمبلغ شارژ را انتخاب کنید یا کد هدیه بزنید:";
        $kb = [
            'inline_keyboard' => [
                [
                    ['text' => '۱۰۰,۰۰۰ تومان', 'callback_data' => 's_chg_100000', 'style' => 'success'],
                    ['text' => '۲۵۰,۰۰۰ تومان', 'callback_data' => 's_chg_250000', 'style' => 'success'],
                ],
                [
                    ['text' => '۵۰۰,۰۰۰ تومان', 'callback_data' => 's_chg_500000', 'style' => 'success'],
                    ['text' => '۱,۰۰۰,۰۰۰ تومان', 'callback_data' => 's_chg_1000000', 'style' => 'success'],
                ],
                [
                    ['text' => '✏️ مبلغ دلخواه', 'callback_data' => 's_chg_custom', 'style' => 'primary'],
                    ['text' => '🎁 استفاده از کد هدیه', 'callback_data' => 's_redeem_gift', 'style' => 'success'],
                ],
                [['text' => '🏠 بازگشت به صفحه اصلی', 'callback_data' => 's_home', 'style' => 'primary']],
            ],
        ];
        stg_edit($chatId, $msgId, $txt, $kb);
        exit('OK');
    }

    if ($cbData === 's_redeem_gift') {
        s_set_step($fromId, 's_await_gift');
        stg_edit($chatId, $msgId, '🎁 کد هدیه خود را ارسال کنید:', ['inline_keyboard' => [[['text' => '❌ انصراف', 'callback_data' => 's_wallet', 'style' => 'danger']]]]);
        exit('OK');
    }

    if (preg_match('/^s_chg_(\d+)$/', $cbData, $m)) {
        shop_create_invoice($chatId, $fromId, (int) $m[1], null, null);
        exit('OK');
    }

    if ($cbData === 's_chg_custom') {
        s_set_step($fromId, 's_await_chg_amt');
        stg_edit($chatId, $msgId, '✏️ مبلغ شارژ را به تومان ارسال کنید:', ['inline_keyboard' => [[['text' => '🏠 بازگشت', 'callback_data' => 's_home', 'style' => 'primary']]]]);
        exit('OK');
    }

    if (preg_match('/^s_rcpt_(\d+)$/', $cbData, $m)) {
        s_set_step($fromId, 's_await_rcpt', ['inv_id' => (int) $m[1]]);
        stg_send($chatId, '📸 تصویر فیش واریزی خود را ارسال کنید:', ['inline_keyboard' => [[['text' => '❌ انصراف', 'callback_data' => 's_home', 'style' => 'danger']]]]);
        exit('OK');
    }

    // Referral Program
    if ($cbData === 's_referral') {
        global $usernamebot;
        $bUname = $usernamebot ?: '';
        if ($bUname === '') {
            $me = stg('getMe');
            $bUname = (string) ($me['result']['username'] ?? '');
        }
        $reward = (int) s_get('referral_reward_toman', '20000');
        $link = "https://t.me/{$bUname}?start=ref_{$fromId}";
        $txt = "🤝 <b>سیستم زیرمجموعه‌گیری و کسب درآمد</b>\n"
            . "━━━━━━━━━━━━━━━━━━━━\n"
            . "💰 پاداش ثابت از هر خرید زیرمجموعه: <code>" . sfmt($reward) . "</code>\n"
            . "👥 تعداد زیرمجموعه‌های شما: <b>{$user['referral_count']} نفر</b>\n"
            . "💵 کل درآمد شما: <code>" . sfmt((int) $user['referral_earnings']) . "</code>\n\n"
            . "🔗 <b>لینک دعوت اختصاصی شما:</b>\n<code>{$link}</code>";
        $kb = [
            'inline_keyboard' => [
                [['text' => '📋 کپی لینک دعوت', 'copy_text' => ['text' => $link], 'style' => 'success']],
                [['text' => '🏠 بازگشت به صفحه اصلی', 'callback_data' => 's_home', 'style' => 'primary']],
            ],
        ];
        stg_edit($chatId, $msgId, $txt, $kb);
        exit('OK');
    }

    // 2-Way Support Tickets (Customer)
    if ($cbData === 's_tickets') {
        $st = sdb()->prepare('SELECT * FROM tickets WHERE user_id = ? ORDER BY id DESC LIMIT 10');
        $st->execute([$fromId]);
        $tkts = $st->fetchAll();
        $rows = [[['text' => '➕ ارسال تیکت جدید', 'callback_data' => 's_tkt_new', 'style' => 'success']]];
        foreach ($tkts as $t) {
            $stIcon = $t['status'] === 'closed' ? '🔒' : ($t['status'] === 'answered' ? '✅' : '🟡');
            $rows[] = [['text' => "{$stIcon} #{$t['id']} — {$t['subject']}", 'callback_data' => 's_tkt_view_' . $t['id'], 'style' => 'primary']];
        }
        $rows[] = [['text' => '🏠 بازگشت به صفحه اصلی', 'callback_data' => 's_home', 'style' => 'primary']];
        stg_edit($chatId, $msgId, "🎫 <b>تیکت‌های پشتیبانی شما</b>", ['inline_keyboard' => $rows]);
        exit('OK');
    }

    if ($cbData === 's_tkt_new') {
        s_set_step($fromId, 's_await_tkt_new');
        stg_edit($chatId, $msgId, "🎫 <b>ارسال تیکت جدید</b>\nخط اول <b>موضوع</b> و از خط دوم <b>متن پیام</b> خود را ارسال کنید:", ['inline_keyboard' => [[['text' => '❌ انصراف', 'callback_data' => 's_tickets', 'style' => 'danger']]]]);
        exit('OK');
    }

    if (preg_match('/^s_tkt_view_(\d+)$/', $cbData, $m)) {
        $tid = (int) $m[1];
        $st = sdb()->prepare('SELECT * FROM tickets WHERE id = ? AND user_id = ? LIMIT 1');
        $st->execute([$tid, $fromId]);
        $t = $st->fetch();
        if ($t) {
            $ms = sdb()->prepare('SELECT * FROM ticket_messages WHERE ticket_id = ? ORDER BY id ASC LIMIT 20');
            $ms->execute([$tid]);
            $lines = ["🎫 <b>تیکت #{$tid} — " . sh((string) $t['subject']) . "</b>\n━━━━━━━━━━━━━━━━━━━━"];
            foreach ($ms->fetchAll() as $msg) {
                $who = $msg['sender_role'] === 'admin' ? '👑 پشتیبانی' : '👤 شما';
                $lines[] = "<b>{$who}:</b>\n" . sh((string) $msg['message']);
            }
            $rows = [];
            if ($t['status'] !== 'closed') {
                $rows[] = [['text' => '✏️ ارسال پاسخ', 'callback_data' => "s_tkt_reply_{$tid}", 'style' => 'success']];
            }
            $rows[] = [['text' => '🔙 تیکت‌ها', 'callback_data' => 's_tickets', 'style' => 'primary']];
            stg_edit($chatId, $msgId, implode("\n\n", $lines), ['inline_keyboard' => $rows]);
        }
        exit('OK');
    }

    if (preg_match('/^s_tkt_reply_(\d+)$/', $cbData, $m)) {
        $tid = (int) $m[1];
        s_set_step($fromId, 's_await_tkt_reply', ['tid' => $tid]);
        stg_edit($chatId, $msgId, "✏️ پاسخ خود را برای تیکت #{$tid} ارسال کنید:", ['inline_keyboard' => [[['text' => '❌ انصراف', 'callback_data' => "s_tkt_view_{$tid}", 'style' => 'danger']]]]);
        exit('OK');
    }

    // ── Store Admin Callbacks ──
    if ($isAdmin) {
        if ($cbData === 'sa_panel') {
            s_set_step($fromId, 'none');
            $p = shop_admin_panel();
            stg_edit($chatId, $msgId, $p['text'], $p['kb']);
            exit('OK');
        }
        if ($cbData === 'sa_toggle_usd') {
            $next = s_get('show_usd_rate', '1') === '1' ? '0' : '1';
            s_set('show_usd_rate', $next);
            $p = shop_admin_panel($next === '1' ? '✅ نمایش نرخ دلار روشن شد.' : '❌ نمایش نرخ دلار خاموش شد.');
            stg_edit($chatId, $msgId, $p['text'], $p['kb']);
            exit('OK');
        }
        if ($cbData === 'sa_toggle_sms') {
            $next = s_get('sms_autoverify_enabled', '1') === '1' ? '0' : '1';
            s_set('sms_autoverify_enabled', $next);
            $p = shop_admin_panel($next === '1' ? '✅ تایید خودکار پیامک و مینی‌اپ POS روشن شد.' : '❌ تایید خودکار خاموش شد (فقط فیش دستی).');
            stg_edit($chatId, $msgId, $p['text'], $p['kb']);
            exit('OK');
        }
        if ($cbData === 'sa_toggle_bk') {
            $next = s_get('hourly_backup_enabled', '1') === '1' ? '0' : '1';
            s_set('hourly_backup_enabled', $next);
            $p = shop_admin_panel($next === '1' ? '✅ بکاپ خودکار ساعتی روشن شد.' : '❌ بکاپ خودکار ساعتی خاموش شد.');
            stg_edit($chatId, $msgId, $p['text'], $p['kb']);
            exit('OK');
        }
        if ($cbData === 'sa_backup_now') {
            $ok = s_create_and_send_backup($chatId, '🗄 بکاپ فوری دیتابیس فروشگاه');
            $p = shop_admin_panel($ok ? '✅ بکاپ فوری با موفقیت ارسال شد!' : '❌ خطا در ساخت بکاپ.');
            stg_send($chatId, $p['text'], $p['kb']);
            exit('OK');
        }
        if ($cbData === 'sa_fjoin') {
            s_set_step($fromId, 'sa_await_fjoin');
            $cur = s_get('force_join_channel', 'تنظیم نشده');
            stg_edit($chatId, $msgId, "📢 <b>تنظیم کانال عضویت اجباری</b>\nفعلی: <code>" . sh($cur) . "</code>\n\nآیدی کانال (مثلاً <code>@mychannel</code>) و در خط دوم لینک دعوت را بفرستید.\nبرای خاموش کردن عبارت <code>off</code> را بفرستید.", ['inline_keyboard' => [[['text' => '🔙 پنل مدیریت', 'callback_data' => 'sa_panel', 'style' => 'primary']]]]);
            exit('OK');
        }
        if ($cbData === 'sa_report_ch') {
            s_set_step($fromId, 'sa_await_report_ch');
            $cur = s_get('report_channel', 'تنظیم نشده');
            stg_edit($chatId, $msgId, "📊 <b>تنظیم گپ/کانال گزارشات و بکاپ</b>\nفعلی: <code>" . sh($cur) . "</code>\n\nشناسه عددی گپ/کانال (مثل <code>-100123456789</code>) را بفرستید.\nبرای خاموش کردن <code>off</code> بفرستید.", ['inline_keyboard' => [[['text' => '🔙 پنل مدیریت', 'callback_data' => 'sa_panel', 'style' => 'primary']]]]);
            exit('OK');
        }
        if ($cbData === 'sa_ref_amt' || $cbData === 'sa_ref_pct') {
            s_set_step($fromId, 'sa_await_ref_amt');
            stg_edit($chatId, $msgId, "🤝 <b>تنظیم پاداش ثابت زیرمجموعه‌گیری (به تومان)</b>\n\nمبلغ دقیق را به تومان ارسال کنید (مثلاً <code>20000</code> یا برای خاموش کردن <code>0</code>):", ['inline_keyboard' => [[['text' => '🔙 پنل مدیریت', 'callback_data' => 'sa_panel', 'style' => 'primary']]]]);
            exit('OK');
        }

        // Dedicated Telegram & Instagram Service Hubs
        if ($cbData === 'sa_hub_telegram' || $cbData === 'sa_hub_instagram') {
            $sec = $cbData === 'sa_hub_telegram' ? 'telegram' : 'instagram';
            $catId = s_ensure_service_hub($sec);
            $st = sdb()->prepare('SELECT * FROM products WHERE category_id = ? ORDER BY id ASC');
            $st->execute([$catId]);
            $items = $st->fetchAll();
            $rows = [];
            foreach ($items as $it) {
                $active = (int) $it['is_active'] === 1 && (int) $it['price_toman'] > 0;
                $ic = $active ? '🟢' : '⚪️';
                $pTxt = (int) $it['price_toman'] > 0 ? sfmt((int) $it['price_toman']) : '[تعیین قیمت]';
                $rows[] = [[
                    'text'          => "{$ic} {$it['title']} — {$pTxt}",
                    'callback_data' => 'sa_hitem_' . $it['id'],
                    'style'         => $active ? 'success' : 'primary',
                ]];
            }
            $rows[] = [['text' => '➕ افزودن مورد جدید به این بخش', 'callback_data' => "sa_prod_add_cat_{$catId}", 'style' => 'success']];
            $rows[] = [['text' => '🔙 پنل مدیریت', 'callback_data' => 'sa_panel', 'style' => 'primary']];
            $hTitle = $sec === 'telegram' ? '✈️ مدیریت محصولات و اشتراک‌های تلگرام' : '📸 مدیریت خدمات اینستاگرام (تیک آبی، بازیابی و...)';
            stg_edit($chatId, $msgId, "<b>{$hTitle}</b>\n━━━━━━━━━━━━━━━━━━━━\nروی هر مورد بزنید تا قیمت دقیق آن را به تومان ثبت کنید 👇", ['inline_keyboard' => $rows]);
            exit('OK');
        }

        if (preg_match('/^sa_hitem_(\d+)$/', $cbData, $m)) {
            $pid = (int) $m[1];
            $it = sdb()->query("SELECT * FROM products WHERE id = {$pid} LIMIT 1")->fetch();
            if ($it) {
                $catSec = sdb()->query("SELECT section_key FROM categories WHERE id = " . (int) $it['category_id'] . " LIMIT 1")->fetchColumn();
                $backCb = $catSec === 'instagram' ? 'sa_hub_instagram' : ($catSec === 'telegram' ? 'sa_hub_telegram' : 'sa_prods');
                $active = (int) $it['is_active'] === 1;
                $txt = "🛍 <b>" . sh((string) $it['title']) . "</b>\n━━━━━━━━━━━━━━━━━━━━\n"
                    . "💰 قیمت فعلی: <code>" . ((int) $it['price_toman'] > 0 ? sfmt((int) $it['price_toman']) : 'تعیین نشده') . "</code>\n"
                    . "📌 وضعیت نمایش: " . ($active ? '🟢 <b>فعال در فروشگاه</b>' : '🔴 <b>غیرفعال (مخفی)</b>') . "\n"
                    . "📝 سوال دریافتی از مشتری:\n<code>" . sh((string) ($it['input_prompt'] ?: 'آیدی یا مشخصات خود را بفرستید:')) . "</code>";
                $kb = ['inline_keyboard' => [
                    [['text' => '💰 ثبت / تغییر قیمت دقیق (تومان)', 'callback_data' => "sa_hprice_{$pid}", 'style' => 'success']],
                    [['text' => '✏️ ویرایش سوال دریافتی از مشتری', 'callback_data' => "sa_hprompt_{$pid}", 'style' => 'primary']],
                    [['text' => '🖼 تنظیم عکس', 'callback_data' => "sa_prod_photo_{$pid}", 'style' => 'primary'], ['text' => $active ? '🔴 غیرفعال کردن' : '🟢 فعال کردن', 'callback_data' => "sa_htoggle_{$pid}", 'style' => $active ? 'danger' : 'success']],
                    [['text' => '🗑 حذف این مورد', 'callback_data' => "sa_prod_del_{$pid}", 'style' => 'danger']],
                    [['text' => '🔙 بازگشت به لیست بخش', 'callback_data' => $backCb, 'style' => 'primary']],
                ]];
                stg_edit($chatId, $msgId, $txt, $kb);
            }
            exit('OK');
        }
        if (preg_match('/^sa_hprice_(\d+)$/', $cbData, $m)) {
            $pid = (int) $m[1];
            s_set_step($fromId, 'sa_await_hprice', ['pid' => $pid]);
            stg_edit($chatId, $msgId, "💰 قیمت دقیق را به <b>تومان</b> ارسال کنید (مثال: <code>490000</code>):\n\n✅ پس از ثبت قیمت، این مورد به‌صورت خودکار در فروشگاه فعال می‌شود.", ['inline_keyboard' => [[['text' => '❌ انصراف', 'callback_data' => "sa_hitem_{$pid}", 'style' => 'danger']]]]);
            exit('OK');
        }
        if (preg_match('/^sa_hprompt_(\d+)$/', $cbData, $m)) {
            $pid = (int) $m[1];
            s_set_step($fromId, 'sa_await_hprompt', ['pid' => $pid]);
            stg_edit($chatId, $msgId, "✏️ متنی که موقع خرید از مشتری پرسیده می‌شود را ارسال کنید:\nمثال: <code>آیدی پیج اینستاگرام خود را با @ بفرستید</code>", ['inline_keyboard' => [[['text' => '❌ انصراف', 'callback_data' => "sa_hitem_{$pid}", 'style' => 'danger']]]]);
            exit('OK');
        }
        if (preg_match('/^sa_htoggle_(\d+)$/', $cbData, $m)) {
            $pid = (int) $m[1];
            $cur = (int) sdb()->query("SELECT is_active FROM products WHERE id = {$pid} LIMIT 1")->fetchColumn();
            sdb()->prepare('UPDATE products SET is_active = ? WHERE id = ?')->execute([$cur ? 0 : 1, $pid]);
            $p = shop_admin_panel($cur ? '🔴 خدمت غیرفعال شد.' : '🟢 خدمت فعال شد.');
            stg_edit($chatId, $msgId, $p['text'], $p['kb']);
            exit('OK');
        }
        if ($cbData === 'sa_card') {
            s_set_step($fromId, 'sa_await_card');
            stg_edit($chatId, $msgId, "💳 شماره کارت و نام صاحب کارت را در دو خط ارسال کنید:\n<code>6037997512345678\nنام و نام خانوادگی</code>", ['inline_keyboard' => [[['text' => '🔙 پنل مدیریت', 'callback_data' => 'sa_panel', 'style' => 'primary']]]]);
            exit('OK');
        }
        if ($cbData === 'sa_welcome') {
            s_set_step($fromId, 'sa_await_welcome');
            stg_edit($chatId, $msgId, "✏️ خط اول <b>نام فروشگاه</b> و از خط دوم <b>متن خوش‌آمدگویی</b> را بفرستید:", ['inline_keyboard' => [[['text' => '🔙 پنل مدیریت', 'callback_data' => 'sa_panel', 'style' => 'primary']]]]);
            exit('OK');
        }
        if ($cbData === 'sa_support') {
            s_set_step($fromId, 'sa_await_support');
            stg_edit($chatId, $msgId, '🛟 آیدی تلگرام پشتیبانی (مثال: <code>@MySupport</code>) را ارسال کنید:', ['inline_keyboard' => [[['text' => '🔙 پنل مدیریت', 'callback_data' => 'sa_panel', 'style' => 'primary']]]]);
            exit('OK');
        }
        if ($cbData === 'sa_broadcast') {
            s_set_step($fromId, 'sa_await_bc');
            stg_edit($chatId, $msgId, '📢 متن پیام همگانی برای تمام مشتریان فروشگاه را ارسال کنید:', ['inline_keyboard' => [[['text' => '🔙 پنل مدیریت', 'callback_data' => 'sa_panel', 'style' => 'primary']]]]);
            exit('OK');
        }
        if ($cbData === 'sa_wallet') {
            s_set_step($fromId, 'sa_await_wallet');
            stg_edit($chatId, $msgId, "💵 آیدی عددی مشتری و مبلغ (مثبت/منفی) را با فاصله بفرستید:\nمثال: <code>123456789 200000</code>", ['inline_keyboard' => [[['text' => '🔙 پنل مدیریت', 'callback_data' => 'sa_panel', 'style' => 'primary']]]]);
            exit('OK');
        }

        // Manual / Custom Order Fulfillment
        if (preg_match('/^sa_fulfill_(\d+)$/', $cbData, $m)) {
            $oid = (int) $m[1];
            s_set_step($fromId, 'sa_await_fulfill', ['oid' => $oid]);
            stg_send($chatId, "✉️ متن/اطلاعات تحویل سفارش #{$oid} را ارسال کنید تا برای مشتری فرستاده شود:", ['inline_keyboard' => [[['text' => '❌ انصراف', 'callback_data' => 'sa_panel', 'style' => 'danger']]]]);
            exit('OK');
        }

        // Warranty Replace / Reject
        if (preg_match('/^sa_rep_(ok|no)_(\d+)$/', $cbData, $m)) {
            $act = $m[1];
            $oid = (int) $m[2];
            $st = sdb()->prepare('SELECT * FROM orders WHERE id = ? LIMIT 1');
            $st->execute([$oid]);
            $ord = $st->fetch();
            if (!$ord) exit('OK');
            if ($act === 'no') {
                sdb()->prepare("UPDATE orders SET warranty_status = 'rejected' WHERE id = ?")->execute([$oid]);
                stg_send((int) $ord['user_id'], "❌ درخواست تعویض گارانتی سفارش <code>{$ord['order_code']}</code> تایید نشد.", ['inline_keyboard' => [[['text' => '🎫 ارسال تیکت پشتیبانی', 'callback_data' => 's_tkt_new', 'style' => 'primary']]]]);
                stg_edit($chatId, $msgId, "❌ درخواست گارانتی <code>{$ord['order_code']}</code> رد شد.", ['inline_keyboard' => [[['text' => '❌ رد شده', 'callback_data' => 's_noop_paid', 'style' => 'danger']]]]);
                exit('OK');
            }
            $newItemSt = sdb()->prepare("SELECT * FROM stock_items WHERE product_id = ? AND is_sold = 0 ORDER BY id ASC LIMIT 1");
            $newItemSt->execute([(int) $ord['product_id']]);
            $newItem = $newItemSt->fetch();
            if (!$newItem) {
                stg_send($chatId, '⚠️ موجودی انبار برای تعویض این محصول خالی است! ابتدا انبار را شارژ کنید.', ['inline_keyboard' => [[['text' => '➕ شارژ انبار', 'callback_data' => 'sa_stock_add_' . $ord['product_id'], 'style' => 'success']]]]);
                exit('OK');
            }
            $newPayload = s_format_stock_item($newItem);
            sdb()->prepare("UPDATE stock_items SET is_sold = 1, sold_to_user_id = ?, sold_order_id = ?, sold_at = NOW() WHERE id = ?")->execute([(int) $ord['user_id'], $oid, (int) $newItem['id']]);
            sdb()->prepare("UPDATE orders SET warranty_status = 'replaced', delivered_payload = ? WHERE id = ?")->execute([$newPayload, $oid]);
            stg_send((int) $ord['user_id'], "✅ <b>گارانتی شما تایید و اکانت جدید جایگزین شد!</b>\n🧾 کد سفارش: <code>{$ord['order_code']}</code>\n━━━━━━━━━━━━━━━━━━━━\n{$newPayload}", ['inline_keyboard' => [[['text' => '📦 سفارش‌های من', 'callback_data' => 's_orders', 'style' => 'primary']]]]);
            stg_edit($chatId, $msgId, "✅ سفارش <code>{$ord['order_code']}</code> با موفقیت از انبار تعویض و برای مشتری ارسال شد.", ['inline_keyboard' => [[['text' => '✅ تعویض شد', 'callback_data' => 's_noop_paid', 'style' => 'success']]]]);
            exit('OK');
        }

        // Admin Tickets
        if ($cbData === 'sa_tickets') {
            $tkts = sdb()->query("SELECT * FROM tickets WHERE status != 'closed' ORDER BY id DESC LIMIT 20")->fetchAll();
            $rows = [];
            foreach ($tkts as $t) {
                $ic = $t['status'] === 'open' ? '🟡' : '✅';
                $rows[] = [['text' => "{$ic} #{$t['id']} ({$t['user_id']}) — {$t['subject']}", 'callback_data' => 'sa_tkt_view_' . $t['id'], 'style' => $t['status'] === 'open' ? 'danger' : 'primary']];
            }
            $rows[] = [['text' => '🔙 پنل مدیریت', 'callback_data' => 'sa_panel', 'style' => 'primary']];
            stg_edit($chatId, $msgId, $tkts ? '🎫 <b>تیکت‌های باز مشتریان:</b>' : '🎫 هیچ تیکت بازی وجود ندارد.', ['inline_keyboard' => $rows]);
            exit('OK');
        }
        if (preg_match('/^sa_tkt_view_(\d+)$/', $cbData, $m)) {
            $tid = (int) $m[1];
            $t = sdb()->query("SELECT * FROM tickets WHERE id = {$tid} LIMIT 1")->fetch();
            if ($t) {
                $ms = sdb()->prepare('SELECT * FROM ticket_messages WHERE ticket_id = ? ORDER BY id ASC LIMIT 20');
                $ms->execute([$tid]);
                $lines = ["🎫 <b>تیکت #{$tid} — " . sh((string) $t['subject']) . "</b>\n👤 کاربر: <code>{$t['user_id']}</code>\n━━━━━━━━━━━━━━━━━━━━"];
                foreach ($ms->fetchAll() as $msg) {
                    $who = $msg['sender_role'] === 'admin' ? '👑 شما' : '👤 مشتری';
                    $lines[] = "<b>{$who}:</b>\n" . sh((string) $msg['message']);
                }
                stg_edit($chatId, $msgId, implode("\n\n", $lines), ['inline_keyboard' => [
                    [['text' => '✏️ پاسخ به مشتری', 'callback_data' => "sa_tkt_reply_{$tid}", 'style' => 'success'], ['text' => '🔒 بستن تیکت', 'callback_data' => "sa_tkt_close_{$tid}", 'style' => 'danger']],
                    [['text' => '🔙 لیست تیکت‌ها', 'callback_data' => 'sa_tickets', 'style' => 'primary']],
                ]]);
            }
            exit('OK');
        }
        if (preg_match('/^sa_tkt_reply_(\d+)$/', $cbData, $m)) {
            $tid = (int) $m[1];
            s_set_step($fromId, 'sa_await_tkt_reply', ['tid' => $tid]);
            stg_edit($chatId, $msgId, "✏️ پاسخ خود را برای تیکت #{$tid} بفرستید:", ['inline_keyboard' => [[['text' => '❌ انصراف', 'callback_data' => "sa_tkt_view_{$tid}", 'style' => 'danger']]]]);
            exit('OK');
        }
        if (preg_match('/^sa_tkt_close_(\d+)$/', $cbData, $m)) {
            sdb()->prepare("UPDATE tickets SET status = 'closed' WHERE id = ?")->execute([(int) $m[1]]);
            $p = shop_admin_panel('🔒 تیکت بسته شد.');
            stg_edit($chatId, $msgId, $p['text'], $p['kb']);
            exit('OK');
        }

        // Categories CRUD
        if ($cbData === 'sa_cats') {
            $cats = sdb()->query('SELECT * FROM categories ORDER BY id DESC')->fetchAll();
            $rows = [[['text' => '➕ افزودن دسته‌بندی جدید', 'callback_data' => 'sa_cat_add', 'style' => 'success']]];
            foreach ($cats as $c) {
                $rows[] = [['text' => "🗑 حذف «{$c['title']}»", 'callback_data' => 'sa_cat_del_' . $c['id'], 'style' => 'danger']];
            }
            $rows[] = [['text' => '🔙 پنل مدیریت', 'callback_data' => 'sa_panel', 'style' => 'primary']];
            stg_edit($chatId, $msgId, '📁 <b>مدیریت دسته‌بندی‌های فروشگاه</b>', ['inline_keyboard' => $rows]);
            exit('OK');
        }
        if ($cbData === 'sa_cat_add') {
            s_set_step($fromId, 'sa_await_cat');
            stg_edit($chatId, $msgId, '📁 نام دسته‌بندی جدید را ارسال کنید:', ['inline_keyboard' => [[['text' => '🔙 انصراف', 'callback_data' => 'sa_cats', 'style' => 'danger']]]]);
            exit('OK');
        }
        if (preg_match('/^sa_cat_del_(\d+)$/', $cbData, $m)) {
            sdb()->prepare('DELETE FROM categories WHERE id = ?')->execute([(int) $m[1]]);
            $p = shop_admin_panel('🗑 دسته‌بندی حذف شد.');
            stg_edit($chatId, $msgId, $p['text'], $p['kb']);
            exit('OK');
        }

        // Products & Stock Management
        if ($cbData === 'sa_prods') {
            $prods = sdb()->query("SELECT p.*, (SELECT COUNT(*) FROM stock_items s WHERE s.product_id = p.id AND s.is_sold = 0) AS stock_cnt FROM products p ORDER BY p.id DESC LIMIT 25")->fetchAll();
            $rows = [[['text' => '➕ افزودن محصول جدید', 'callback_data' => 'sa_prod_add_pickcat', 'style' => 'success']]];
            foreach ($prods as $pr) {
                $rows[] = [['text' => "📦 {$pr['title']} | " . s_product_price_str($pr) . " | انبار: {$pr['stock_cnt']}", 'callback_data' => 'sa_prod_view_' . $pr['id'], 'style' => 'primary']];
            }
            $rows[] = [['text' => '🔙 پنل مدیریت', 'callback_data' => 'sa_panel', 'style' => 'primary']];
            stg_edit($chatId, $msgId, '🛍 <b>مدیریت محصولات، عکس، فایل و انبار</b>', ['inline_keyboard' => $rows]);
            exit('OK');
        }
        if ($cbData === 'sa_prod_add_pickcat') {
            $cats = sdb()->query('SELECT * FROM categories WHERE is_active = 1 ORDER BY id ASC')->fetchAll();
            if (!$cats) {
                stg_edit($chatId, $msgId, '⚠️ ابتدا حداقل یک دسته‌بندی بسازید.', ['inline_keyboard' => [[['text' => '➕ ساخت دسته‌بندی', 'callback_data' => 'sa_cat_add', 'style' => 'success']]]]);
                exit('OK');
            }
            $rows = [];
            foreach ($cats as $c) {
                $rows[] = [['text' => '📁 ' . $c['title'], 'callback_data' => 'sa_prod_add_cat_' . $c['id'], 'style' => 'primary']];
            }
            $rows[] = [['text' => '🔙 انصراف', 'callback_data' => 'sa_prods', 'style' => 'danger']];
            stg_edit($chatId, $msgId, '🛍 محصول جدید در کدام دسته‌بندی قرار بگیرد؟', ['inline_keyboard' => $rows]);
            exit('OK');
        }
        if (preg_match('/^sa_prod_add_cat_(\d+)$/', $cbData, $m)) {
            $catId = (int) $m[1];
            stg_edit($chatId, $msgId, '⚙️ <b>نوع تحویل این محصول را انتخاب کنید:</b>', [
                'inline_keyboard' => [
                    [['text' => '📦 انبار اکانت/کد (تحویل آنی)', 'callback_data' => "sa_ptype_{$catId}_stock", 'style' => 'success']],
                    [['text' => '📝 سفارشی (دریافت آیدی/UID از مشتری)', 'callback_data' => "sa_ptype_{$catId}_custom_input", 'style' => 'primary']],
                    [['text' => '📎 تحویل فوری فایل (ZIP/PDF/...)', 'callback_data' => "sa_ptype_{$catId}_file", 'style' => 'primary']],
                    [['text' => '✋ تحویل دستی توسط ادمین', 'callback_data' => "sa_ptype_{$catId}_manual", 'style' => 'primary']],
                    [['text' => '❌ انصراف', 'callback_data' => 'sa_prods', 'style' => 'danger']],
                ],
            ]);
            exit('OK');
        }
        if (preg_match('/^sa_ptype_(\d+)_(stock|custom_input|file|manual)$/', $cbData, $m)) {
            s_set_step($fromId, 'sa_w_title', ['cat_id' => (int) $m[1], 'dtype' => $m[2]]);
            stg_edit($chatId, $msgId, "1️⃣ <b>نام محصول را ارسال کنید:</b>\nمثال: <code>اکانت یک ماهه تلگرام پریمیوم</code>", ['inline_keyboard' => [[['text' => '❌ انصراف', 'callback_data' => 'sa_prods', 'style' => 'danger']]]]);
            exit('OK');
        }
        if ($cbData === 'sa_w_skip_desc' && ($user['step'] ?? '') === 'sa_w_desc') {
            $sd = $user['step_data'] ? (json_decode((string) $user['step_data'], true) ?: []) : [];
            $sd['desc'] = '';
            $dtype = (string) ($sd['dtype'] ?? 'stock');
            if ($dtype === 'custom_input') {
                s_set_step($fromId, 'sa_w_prompt', $sd);
                stg_edit($chatId, $msgId, "4️⃣ <b>موقع خرید چه سوالی از مشتری پرسیده شود؟</b>\nمثال: <code>آیدی تلگرام خود را با @ ارسال کنید</code>", ['inline_keyboard' => [[['text' => '✅ استفاده از متن پیش‌فرض', 'callback_data' => 'sa_w_def_prompt', 'style' => 'success']], [['text' => '❌ انصراف', 'callback_data' => 'sa_prods', 'style' => 'danger']]]]);
            } else {
                sdb()->prepare('INSERT INTO products (category_id, title, price_toman, description, delivery_type, is_active) VALUES (?, ?, ?, ?, ?, 1)')
                    ->execute([(int) $sd['cat_id'], (string) $sd['title'], (int) $sd['price'], '', $dtype]);
                $newPid = (int) sdb()->lastInsertId();
                if ($dtype === 'stock') {
                    s_set_step($fromId, 'sa_await_stock', ['pid' => $newPid]);
                    stg_edit($chatId, $msgId, "✅ محصول <b>" . sh((string) $sd['title']) . "</b> ثبت شد!\n\n4️⃣ <b>موجودی انبار را ارسال کنید</b> (هر خط یک اکانت یا آپلود فایل <code>.txt</code>):", ['inline_keyboard' => [[['text' => '⏭ فعلاً موجودی ندارم (اتمام)', 'callback_data' => "sa_prod_view_{$newPid}", 'style' => 'primary']]]]);
                } elseif ($dtype === 'file') {
                    s_set_step($fromId, 'sa_await_prod_file', ['pid' => $newPid]);
                    stg_edit($chatId, $msgId, "✅ محصول <b>" . sh((string) $sd['title']) . "</b> ثبت شد!\n\n4️⃣ <b>فایل محصول را ارسال کنید:</b>", ['inline_keyboard' => [[['text' => '⏭ بعداً آپلود می‌کنم', 'callback_data' => "sa_prod_view_{$newPid}", 'style' => 'primary']]]]);
                } else {
                    s_set_step($fromId, 'none');
                    stg_edit($chatId, $msgId, "✅ محصول <b>" . sh((string) $sd['title']) . "</b> با قیمت <code>" . sfmt((int) $sd['price']) . "</code> با موفقیت ساخته شد!", ['inline_keyboard' => [[['text' => '🛍 مشاهده محصول', 'callback_data' => "sa_prod_view_{$newPid}", 'style' => 'success'], ['text' => '👑 پنل مدیریت', 'callback_data' => 'sa_panel', 'style' => 'primary']]]]);
                }
            }
            exit('OK');
        }
        if ($cbData === 'sa_w_def_prompt' && ($user['step'] ?? '') === 'sa_w_prompt') {
            $sd = $user['step_data'] ? (json_decode((string) $user['step_data'], true) ?: []) : [];
            sdb()->prepare('INSERT INTO products (category_id, title, price_toman, description, delivery_type, input_prompt, is_active) VALUES (?, ?, ?, ?, ?, ?, 1)')
                ->execute([(int) $sd['cat_id'], (string) $sd['title'], (int) $sd['price'], (string) ($sd['desc'] ?? ''), 'custom_input', 'لطفاً آیدی یا مشخصات مورد نظر خود را ارسال کنید:']);
            $newPid = (int) sdb()->lastInsertId();
            s_set_step($fromId, 'none');
            stg_edit($chatId, $msgId, "✅ محصول <b>" . sh((string) $sd['title']) . "</b> با قیمت <code>" . sfmt((int) $sd['price']) . "</code> ساخته شد!", ['inline_keyboard' => [[['text' => '🛍 مدیریت محصول', 'callback_data' => "sa_prod_view_{$newPid}", 'style' => 'success'], ['text' => '👑 پنل مدیریت', 'callback_data' => 'sa_panel', 'style' => 'primary']]]]);
            exit('OK');
        }
        if (preg_match('/^sa_prod_view_(\d+)$/', $cbData, $m)) {
            $pid = (int) $m[1];
            $st = sdb()->prepare("SELECT p.*, (SELECT COUNT(*) FROM stock_items s WHERE s.product_id = p.id AND s.is_sold = 0) AS stock_cnt FROM products p WHERE p.id = ? LIMIT 1");
            $st->execute([$pid]);
            $pr = $st->fetch();
            if ($pr) {
                $txt = "🛍 <b>" . sh((string) $pr['title']) . "</b>\n💰 قیمت: <code>" . s_product_price_str($pr) . "</code>\n⚙️ نوع: <code>{$pr['delivery_type']}</code> | 🔐 انبار: <b>{$pr['stock_cnt']}</b>";
                $kb = [
                    'inline_keyboard' => [
                        [['text' => '➕ شارژ/ایمپورت گروهی انبار (متن یا .txt)', 'callback_data' => "sa_stock_add_{$pid}", 'style' => 'success']],
                        [
                            ['text' => '🖼 تنظیم عکس محصول', 'callback_data' => "sa_prod_photo_{$pid}", 'style' => 'primary'],
                            ['text' => '📎 آپلود فایل تحویل', 'callback_data' => "sa_prod_file_{$pid}", 'style' => 'primary'],
                        ],
                        [['text' => '💰 تغییر قیمت (تومانی یا دلاری $)', 'callback_data' => "sa_prod_price_{$pid}", 'style' => 'primary']],
                        [['text' => '🗑 حذف محصول', 'callback_data' => "sa_prod_del_{$pid}", 'style' => 'danger']],
                        [['text' => '🔙 لیست محصولات', 'callback_data' => 'sa_prods', 'style' => 'primary']],
                    ],
                ];
                stg_edit($chatId, $msgId, $txt, $kb);
            }
            exit('OK');
        }
        if (preg_match('/^sa_stock_add_(\d+)$/', $cbData, $m)) {
            $pid = (int) $m[1];
            s_set_step($fromId, 'sa_await_stock', ['pid' => $pid]);
            stg_edit($chatId, $msgId, "📥 <b>شارژ / ایمپورت گروهی انبار</b>\n\nلیست اکانت‌ها را (هر خط یک اکانت با فرمت <code>email:pass:2fa</code> یا <code>email|pass|2fa</code>) بفرستید\n<b>یا یک فایل <code>.txt</code> آپلود کنید!</b>\n\n🔔 اگر کاربری منتظر موجود شدن این محصول باشد، خودکار به او اطلاع داده می‌شود.", ['inline_keyboard' => [[['text' => '❌ انصراف', 'callback_data' => "sa_prod_view_{$pid}", 'style' => 'danger']]]]);
            exit('OK');
        }
        if (preg_match('/^sa_prod_photo_(\d+)$/', $cbData, $m)) {
            s_set_step($fromId, 'sa_await_prod_photo', ['pid' => (int) $m[1]]);
            stg_edit($chatId, $msgId, '🖼 عکس محصول را ارسال کنید:', ['inline_keyboard' => [[['text' => '❌ انصراف', 'callback_data' => 'sa_prod_view_' . $m[1], 'style' => 'danger']]]]);
            exit('OK');
        }
        if (preg_match('/^sa_prod_file_(\d+)$/', $cbData, $m)) {
            s_set_step($fromId, 'sa_await_prod_file', ['pid' => (int) $m[1]]);
            stg_edit($chatId, $msgId, '📎 فایل تحویل محصول (ZIP / PDF / برنامه / ...) را ارسال کنید:', ['inline_keyboard' => [[['text' => '❌ انصراف', 'callback_data' => 'sa_prod_view_' . $m[1], 'style' => 'danger']]]]);
            exit('OK');
        }
        if (preg_match('/^sa_prod_price_(\d+)$/', $cbData, $m)) {
            s_set_step($fromId, 'sa_await_prod_price', ['pid' => (int) $m[1]]);
            stg_edit($chatId, $msgId, '💰 قیمت جدید را به تومان (مثلاً <code>450000</code>) یا دلار (مثلاً <code>2.5$</code>) ارسال کنید:', ['inline_keyboard' => [[['text' => '❌ انصراف', 'callback_data' => 'sa_prod_view_' . $m[1], 'style' => 'danger']]]]);
            exit('OK');
        }
        if (preg_match('/^sa_prod_del_(\d+)$/', $cbData, $m)) {
            sdb()->prepare('DELETE FROM products WHERE id = ?')->execute([(int) $m[1]]);
            $p = shop_admin_panel('🗑 محصول حذف شد.');
            stg_edit($chatId, $msgId, $p['text'], $p['kb']);
            exit('OK');
        }

        // Custom Buttons Studio
        if ($cbData === 'sa_cbtns') {
            $btns = sdb()->query('SELECT * FROM custom_buttons ORDER BY id ASC')->fetchAll();
            $rows = [[['text' => '➕ افزودن دکمه متنی', 'callback_data' => 'sa_cbtn_add_text', 'style' => 'success'], ['text' => '🔗 افزودن دکمه لینکی', 'callback_data' => 'sa_cbtn_add_url', 'style' => 'primary']]];
            foreach ($btns as $b) {
                $rows[] = [['text' => "🗑 حذف دکمه «{$b['title']}»", 'callback_data' => 'sa_cbtn_del_' . $b['id'], 'style' => 'danger']];
            }
            $rows[] = [['text' => '🔙 پنل مدیریت', 'callback_data' => 'sa_panel', 'style' => 'primary']];
            stg_edit($chatId, $msgId, "🎨 <b>استودیو دکمه‌های دلخواه فروشگاه</b>", ['inline_keyboard' => $rows]);
            exit('OK');
        }
        if ($cbData === 'sa_cbtn_add_text' || $cbData === 'sa_cbtn_add_url') {
            $type = $cbData === 'sa_cbtn_add_url' ? 'url' : 'text';
            s_set_step($fromId, 'sa_await_cbtn', ['type' => $type]);
            $guide = $type === 'url' ? "🔗 خط اول <b>عنوان دکمه</b> و خط دوم <b>لینک (https://...)</b> را بفرستید:" : "📝 خط اول <b>عنوان دکمه</b> و از خط دوم به بعد <b>متن پاسخ</b> را بفرستید:";
            stg_edit($chatId, $msgId, $guide, ['inline_keyboard' => [[['text' => '❌ انصراف', 'callback_data' => 'sa_cbtns', 'style' => 'danger']]]]);
            exit('OK');
        }
        if (preg_match('/^sa_cbtn_del_(\d+)$/', $cbData, $m)) {
            sdb()->prepare('DELETE FROM custom_buttons WHERE id = ?')->execute([(int) $m[1]]);
            $p = shop_admin_panel('🗑 دکمه سفارشی حذف شد.');
            stg_edit($chatId, $msgId, $p['text'], $p['kb']);
            exit('OK');
        }

        // Discount codes
        if ($cbData === 'sa_discounts') {
            $codes = sdb()->query('SELECT * FROM discount_codes ORDER BY id DESC LIMIT 15')->fetchAll();
            $rows  = [[['text' => '➕ ساخت کد تخفیف (مبلغ دقیق تومان)', 'callback_data' => 'sa_disc_add', 'style' => 'success']]];
            foreach ($codes as $d) {
                $valTxt = (int) ($d['amount_toman'] ?? 0) > 0 ? sfmt((int) $d['amount_toman']) : "{$d['percent']}%";
                $rows[] = [['text' => "🗑 {$d['code']} ({$valTxt} | {$d['used_count']}/{$d['max_uses']})", 'callback_data' => 'sa_disc_del_' . $d['id'], 'style' => 'danger']];
            }
            $rows[] = [['text' => '🔙 پنل مدیریت', 'callback_data' => 'sa_panel', 'style' => 'primary']];
            stg_edit($chatId, $msgId, '🏷 <b>مدیریت کدهای تخفیف (مبلغ ثابت تومانی)</b>', ['inline_keyboard' => $rows]);
            exit('OK');
        }
        if ($cbData === 'sa_disc_add') {
            s_set_step($fromId, 'sa_d_code');
            stg_edit($chatId, $msgId, "1️⃣ <b>نام کد تخفیف را ارسال کنید:</b>\nمثال: <code>OFF50</code>", ['inline_keyboard' => [[['text' => '❌ انصراف', 'callback_data' => 'sa_discounts', 'style' => 'danger']]]]);
            exit('OK');
        }
        if (preg_match('/^sa_disc_del_(\d+)$/', $cbData, $m)) {
            sdb()->prepare('DELETE FROM discount_codes WHERE id = ?')->execute([(int) $m[1]]);
            $p = shop_admin_panel('🗑 کد تخفیف حذف شد.');
            stg_edit($chatId, $msgId, $p['text'], $p['kb']);
            exit('OK');
        }

        // Gift codes
        if ($cbData === 'sa_gifts') {
            $gifts = sdb()->query('SELECT * FROM gift_codes ORDER BY id DESC LIMIT 15')->fetchAll();
            $rows  = [[['text' => '➕ ساخت کد هدیه جدید', 'callback_data' => 'sa_gift_add', 'style' => 'success']]];
            foreach ($gifts as $g) {
                $rows[] = [['text' => "🗑 {$g['code']} — " . sfmt((int) $g['amount_toman']) . " ({$g['used_count']}/{$g['max_uses']})", 'callback_data' => 'sa_gift_del_' . $g['id'], 'style' => 'danger']];
            }
            $rows[] = [['text' => '🔙 پنل مدیریت', 'callback_data' => 'sa_panel', 'style' => 'primary']];
            stg_edit($chatId, $msgId, '🎁 <b>مدیریت کدهای هدیه شارژ کیف پول</b>', ['inline_keyboard' => $rows]);
            exit('OK');
        }
        if ($cbData === 'sa_gift_add') {
            s_set_step($fromId, 'sa_await_gift');
            stg_edit($chatId, $msgId, "🎁 کد، مبلغ (تومان) و سقف تعداد استفاده را با فاصله بفرستید:\nمثال: <code>GIFT50 50000 10</code>", ['inline_keyboard' => [[['text' => '❌ انصراف', 'callback_data' => 'sa_gifts', 'style' => 'danger']]]]);
            exit('OK');
        }
        if (preg_match('/^sa_gift_del_(\d+)$/', $cbData, $m)) {
            sdb()->prepare('DELETE FROM gift_codes WHERE id = ?')->execute([(int) $m[1]]);
            $p = shop_admin_panel('🗑 کد هدیه حذف شد.');
            stg_edit($chatId, $msgId, $p['text'], $p['kb']);
            exit('OK');
        }

        // Manual receipt approve/reject
        if (preg_match('/^sa_inv_(ok|no)_(\d+)$/', $cbData, $m)) {
            $action = $m[1];
            $invId  = (int) $m[2];
            $st = sdb()->prepare('SELECT * FROM invoices WHERE id = ? LIMIT 1');
            $st->execute([$invId]);
            $inv = $st->fetch();
            if (!$inv || !in_array($inv['status'], ['pending', 'waiting_admin'], true)) {
                stg_edit_caption($chatId, $msgId, '✅ این رسید قبلاً پردازش شده است.', ['inline_keyboard' => [[['text' => '✅ قبلاً پردازش شده', 'callback_data' => 's_noop_paid', 'style' => 'success']]]]);
                exit('OK');
            }
            if ($action === 'no') {
                sdb()->prepare("UPDATE invoices SET status = 'rejected' WHERE id = ?")->execute([$invId]);
                stg_send((int) $inv['user_id'], "❌ فیش فاکتور <code>{$inv['order_code']}</code> رد شد.", ['inline_keyboard' => [[['text' => '🏠 صفحه اصلی', 'callback_data' => 's_home', 'style' => 'primary']]]]);
                stg_edit_caption($chatId, $msgId, "❌ فیش <code>{$inv['order_code']}</code> رد شد.", ['inline_keyboard' => [[['text' => '❌ رد شده', 'callback_data' => 's_noop_paid', 'style' => 'danger']]]]);
                exit('OK');
            }
            $upd = sdb()->prepare("UPDATE invoices SET status = 'paid', paid_at = NOW(), note = 'تایید دستی ادمین' WHERE id = ? AND status IN ('pending','waiting_admin')");
            $upd->execute([$invId]);
            if ($upd->rowCount() === 0) exit('OK');
            $custId = (int) $inv['user_id'];
            $amt    = (int) $inv['base_amount'];
            if (!empty($inv['product_id'])) {
                $ps = sdb()->prepare('SELECT * FROM products WHERE id = ? LIMIT 1');
                $ps->execute([(int) $inv['product_id']]);
                $prod = $ps->fetch();
                if ($prod) {
                    s_deliver_product($custId, $prod, $amt, (string) $inv['order_code'], max(1, (int) ($inv['quantity'] ?? 1)), $inv['customer_input'] ?? null);
                }
            } else {
                sdb()->prepare('UPDATE users SET balance = balance + ? WHERE id = ?')->execute([$amt, $custId]);
                s_report('شارژ دستی کیف پول', "👤 مشتری: <code>{$custId}</code>\n💰 مبلغ: <code>" . sfmt($amt) . "</code>");
                stg_send($custId, "✅ کیف پول شما به مبلغ <code>" . sfmt($amt) . "</code> شارژ شد!", ['inline_keyboard' => [[['text' => '🏠 صفحه اصلی', 'callback_data' => 's_home', 'style' => 'primary']]]]);
            }
            stg_edit_caption($chatId, $msgId, "✅ رسید <code>{$inv['order_code']}</code> تایید و تحویل/شارژ انجام شد.", ['inline_keyboard' => [[['text' => '✅ تایید شده', 'callback_data' => 's_noop_paid', 'style' => 'success']]]]);
            exit('OK');
        }
    }

    exit('OK');
}

// ─────────────────────────────────────────────────────────────
// Message / Step Router
// ─────────────────────────────────────────────────────────────
if (str_starts_with($text, '/start') || $text === '/cancel') {
    s_set_step($fromId, 'none');
    if (!$isAdmin && !s_check_force_join($fromId)) {
        shop_force_join_prompt($chatId, null);
        exit('OK');
    }
    $v = shop_home_view($user, $isAdmin);
    stg_send($chatId, $v['text'], $v['kb']);
    exit('OK');
}

$step     = (string) ($user['step'] ?? 'none');
$stepData = $user['step_data'] ? (json_decode((string) $user['step_data'], true) ?: []) : [];

if ($step === 's_await_cust_input') {
    $pid    = (int) ($stepData['pid'] ?? 0);
    $qty    = max(1, (int) ($stepData['qty'] ?? 1));
    $method = (string) ($stepData['method'] ?? 'card');
    s_set_step($fromId, 'none');
    $p = sdb()->query("SELECT * FROM products WHERE id = {$pid} LIMIT 1")->fetch();
    if (!$p || $text === '') {
        stg_send($chatId, '❌ اطلاعات نامعتبر است.', ['inline_keyboard' => [[['text' => '🏠 صفحه اصلی', 'callback_data' => 's_home', 'style' => 'primary']]]]);
        exit('OK');
    }
    $total = s_product_unit_price($p) * $qty;
    if ($method === 'wal') {
        $upd = sdb()->prepare('UPDATE users SET balance = balance - ? WHERE id = ? AND balance >= ?');
        $upd->execute([$total, $fromId, $total]);
        if ($upd->rowCount() === 0) {
            stg_send($chatId, "❌ موجودی کیف پول کافی نیست. مبلغ: <code>" . sfmt($total) . "</code>", ['inline_keyboard' => [[['text' => '💳 شارژ کیف پول', 'callback_data' => 's_wallet', 'style' => 'success']]]]);
            exit('OK');
        }
        $orderCode = 'KSW' . date('ymd') . strtoupper(bin2hex(random_bytes(3)));
        s_deliver_product($fromId, $p, $total, $orderCode, $qty, $text);
    } else {
        shop_create_invoice($chatId, $fromId, $total, $pid, null, $qty, $text);
    }
    exit('OK');
}

if ($step === 's_await_claim') {
    $oid = (int) ($stepData['oid'] ?? 0);
    s_set_step($fromId, 'none');
    $st = sdb()->prepare('SELECT * FROM orders WHERE id = ? AND user_id = ? LIMIT 1');
    $st->execute([$oid, $fromId]);
    $ord = $st->fetch();
    if ($ord) {
        sdb()->prepare("UPDATE orders SET warranty_status = 'pending', warranty_reason = ? WHERE id = ?")->execute([$text, $oid]);
        stg_send($chatId, '✅ گزارش خرابی شما ثبت و برای مدیریت ارسال شد. نتیجه از طریق ربات به شما اطلاع داده می‌شود.', ['inline_keyboard' => [[['text' => '🏠 صفحه اصلی', 'callback_data' => 's_home', 'style' => 'primary']]]]);
        stg_send((int) $adminnumber, "🔄 <b>درخواست گارانتی تعویض</b>\n👤 مشتری: <code>{$fromId}</code>\n🛍 محصول: <b>" . sh((string) $ord['product_title']) . "</b>\n🧾 کد: <code>{$ord['order_code']}</code>\n📝 توضیح مشتری:\n<code>" . sh($text) . "</code>", [
            'inline_keyboard' => [[
                ['text' => '⚡️ تعویض آنی از انبار', 'callback_data' => "sa_rep_ok_{$oid}", 'style' => 'success'],
                ['text' => '❌ رد درخواست', 'callback_data' => "sa_rep_no_{$oid}", 'style' => 'danger'],
            ]],
        ]);
    }
    exit('OK');
}

if ($step === 's_await_gift') {
    s_set_step($fromId, 'none');
    $code = strtoupper(trim($text));
    $gs = sdb()->prepare('SELECT * FROM gift_codes WHERE code = ? AND is_active = 1 AND used_count < max_uses LIMIT 1');
    $gs->execute([$code]);
    $gift = $gs->fetch();
    if (!$gift) {
        stg_send($chatId, '❌ کد هدیه نامعتبر یا تمام شده است.', ['inline_keyboard' => [[['text' => '🔙 کیف پول', 'callback_data' => 's_wallet', 'style' => 'primary']]]]);
        exit('OK');
    }
    $chk = sdb()->prepare('SELECT 1 FROM gift_code_uses WHERE gift_id = ? AND user_id = ?');
    $chk->execute([(int) $gift['id'], $fromId]);
    if ($chk->fetchColumn()) {
        stg_send($chatId, '⚠️ شما قبلاً از این کد هدیه استفاده کرده‌اید.', ['inline_keyboard' => [[['text' => '🔙 کیف پول', 'callback_data' => 's_wallet', 'style' => 'primary']]]]);
        exit('OK');
    }
    sdb()->prepare('INSERT INTO gift_code_uses (gift_id, user_id) VALUES (?, ?)')->execute([(int) $gift['id'], $fromId]);
    sdb()->prepare('UPDATE gift_codes SET used_count = used_count + 1 WHERE id = ?')->execute([(int) $gift['id']]);
    sdb()->prepare('UPDATE users SET balance = balance + ? WHERE id = ?')->execute([(int) $gift['amount_toman'], $fromId]);
    stg_send($chatId, "🎁 <b>کد هدیه اعمال شد!</b>\n💰 مبلغ <code>" . sfmt((int) $gift['amount_toman']) . "</code> به کیف پول شما اضافه شد.", ['inline_keyboard' => [[['text' => '🛒 خرید از فروشگاه', 'callback_data' => 's_cats', 'style' => 'success']]]]);
    exit('OK');
}

if ($step === 's_await_tkt_new') {
    s_set_step($fromId, 'none');
    $lines = explode("\n", $text, 2);
    $subj  = trim($lines[0] ?? 'پشتیبانی');
    $body  = trim($lines[1] ?? $subj);
    sdb()->prepare('INSERT INTO tickets (user_id, subject) VALUES (?, ?)')->execute([$fromId, $subj]);
    $tid = (int) sdb()->lastInsertId();
    sdb()->prepare("INSERT INTO ticket_messages (ticket_id, sender_role, message) VALUES (?, 'user', ?)")->execute([$tid, $body]);
    stg_send($chatId, "✅ تیکت شما (#{$tid}) ثبت شد و برای پشتیبانی ارسال گردید.", ['inline_keyboard' => [[['text' => '🎫 مشاهده تیکت', 'callback_data' => "s_tkt_view_{$tid}", 'style' => 'primary']]]]);
    stg_send((int) $adminnumber, "🎫 <b>تیکت جدید #{$tid}</b>\n👤 مشتری: <code>{$fromId}</code>\n📌 موضوع: <b>" . sh($subj) . "</b>\n\n" . sh($body), ['inline_keyboard' => [[['text' => '✏️ پاسخ به مشتری', 'callback_data' => "sa_tkt_reply_{$tid}", 'style' => 'success']]]]);
    exit('OK');
}

if ($step === 's_await_tkt_reply') {
    $tid = (int) ($stepData['tid'] ?? 0);
    s_set_step($fromId, 'none');
    sdb()->prepare("INSERT INTO ticket_messages (ticket_id, sender_role, message) VALUES (?, 'user', ?)")->execute([$tid, $text]);
    sdb()->prepare("UPDATE tickets SET status = 'open' WHERE id = ?")->execute([$tid]);
    stg_send($chatId, "✅ پیام شما در تیکت #{$tid} ثبت شد.", ['inline_keyboard' => [[['text' => '🎫 مشاهده تیکت', 'callback_data' => "s_tkt_view_{$tid}", 'style' => 'primary']]]]);
    stg_send((int) $adminnumber, "💬 <b>پاسخ جدید مشتری در تیکت #{$tid}</b>\n👤 مشتری: <code>{$fromId}</code>\n\n" . sh($text), ['inline_keyboard' => [[['text' => '✏️ پاسخ', 'callback_data' => "sa_tkt_reply_{$tid}", 'style' => 'success']]]]);
    exit('OK');
}

if ($step === 's_await_chg_amt') {
    s_set_step($fromId, 'none');
    $amt = s_parse_int($text);
    if ($amt < 10000) {
        stg_send($chatId, '❌ حداقل مبلغ شارژ ۱۰,۰۰۰ تومان است.', ['inline_keyboard' => [[['text' => '🏠 صفحه اصلی', 'callback_data' => 's_home', 'style' => 'primary']]]]);
    } else {
        shop_create_invoice($chatId, $fromId, $amt, null, null);
    }
    exit('OK');
}

if ($step === 's_await_disc') {
    $pid = (int) ($stepData['pid'] ?? 0);
    $qty = max(1, (int) ($stepData['qty'] ?? 1));
    s_set_step($fromId, 'none');
    $code = strtoupper(trim($text));
    $ds = sdb()->prepare('SELECT * FROM discount_codes WHERE code = ? AND is_active = 1 AND used_count < max_uses LIMIT 1');
    $ds->execute([$code]);
    $disc = $ds->fetch();
    $prod = sdb()->query("SELECT * FROM products WHERE id = {$pid} LIMIT 1")->fetch();
    if (!$disc || !$prod) {
        stg_send($chatId, '❌ کد تخفیف نامعتبر یا منقضی شده است.', ['inline_keyboard' => [[['text' => '🔙 بازگشت به محصول', 'callback_data' => "s_prod_{$pid}_{$qty}", 'style' => 'primary']]]]);
        exit('OK');
    }
    $baseTot = s_product_unit_price($prod) * $qty;
    $dAmt = (int) ($disc['amount_toman'] ?? 0);
    if ($dAmt > 0) {
        $final = max(1000, $baseTot - $dAmt);
        stg_send($chatId, "✅ کد تخفیف <b>" . sfmt($dAmt) . "</b> اعمال شد! مبلغ نهایی: <code>" . sfmt($final) . "</code>");
    } else {
        $final = max(1000, (int) round($baseTot * (100 - (int) $disc['percent']) / 100));
        stg_send($chatId, "✅ کد تخفیف <b>{$disc['percent']}%</b> اعمال شد! مبلغ نهایی: <code>" . sfmt($final) . "</code>");
    }
    shop_create_invoice($chatId, $fromId, $final, $pid, $code, $qty, null);
    exit('OK');
}

if ($step === 's_await_rcpt') {
    $invId = (int) ($stepData['inv_id'] ?? 0);
    $photo = $message['photo'] ?? null;
    if (!$photo || $invId <= 0) {
        stg_send($chatId, '📸 لطفاً تصویر فیش را به صورت عکس بفرستید.');
        exit('OK');
    }
    $fid = (string) end($photo)['file_id'];
    sdb()->prepare("UPDATE invoices SET status = 'waiting_admin', receipt_file_id = ? WHERE id = ? AND user_id = ?")->execute([$fid, $invId, $fromId]);
    s_set_step($fromId, 'none');
    $inv = sdb()->query("SELECT * FROM invoices WHERE id = {$invId} LIMIT 1")->fetch();
    stg_send($chatId, '✅ فیش شما برای مدیر فروشگاه ارسال شد. پس از تایید، سفارش تحویل داده می‌شود.', ['inline_keyboard' => [[['text' => '🏠 صفحه اصلی', 'callback_data' => 's_home', 'style' => 'primary']]]]);
    if ($inv) {
        stg_photo((int) $adminnumber, $fid, "📸 <b>فیش جدید فروشگاه</b>\n👤 مشتری: <code>{$fromId}</code>\n💰 مبلغ: <code>" . sfmt((int) $inv['base_amount']) . "</code>\n🧾 کد: <code>{$inv['order_code']}</code>", [
            'inline_keyboard' => [[
                ['text' => '✅ تایید و تحویل', 'callback_data' => "sa_inv_ok_{$invId}", 'style' => 'success'],
                ['text' => '❌ رد فیش', 'callback_data' => "sa_inv_no_{$invId}", 'style' => 'danger'],
            ]],
        ]);
    }
    exit('OK');
}

// Store Admin Steps
if ($isAdmin) {
    if ($step === 'sa_await_fjoin') {
        s_set_step($fromId, 'none');
        if (strtolower($text) === 'off') {
            s_set('force_join_channel', '');
            s_set('force_join_link', '');
            $p = shop_admin_panel('❌ عضویت اجباری خاموش شد.');
        } else {
            $lines = array_values(array_filter(array_map('trim', explode("\n", $text))));
            s_set('force_join_channel', $lines[0] ?? '');
            s_set('force_join_link', $lines[1] ?? '');
            $p = shop_admin_panel('✅ کانال عضویت اجباری ذخیره شد.');
        }
        stg_send($chatId, $p['text'], $p['kb']);
        exit('OK');
    }
    if ($step === 'sa_await_report_ch') {
        s_set_step($fromId, 'none');
        s_set('report_channel', strtolower($text) === 'off' ? '' : trim($text));
        $p = shop_admin_panel(strtolower($text) === 'off' ? '❌ گپ گزارشات غیرفعال شد.' : '✅ گپ گزارشات و بکاپ خودکار ذخیره شد.');
        stg_send($chatId, $p['text'], $p['kb']);
        exit('OK');
    }
    if ($step === 'sa_await_ref_amt' || $step === 'sa_await_ref_pct') {
        s_set_step($fromId, 'none');
        $amt = max(0, s_parse_int($text));
        s_set('referral_reward_toman', (string) $amt);
        $p = shop_admin_panel($amt > 0 ? "✅ پاداش ثابت دعوت روی <code>" . sfmt($amt) . "</code> تنظیم شد." : '❌ پاداش دعوت خاموش شد.');
        stg_send($chatId, $p['text'], $p['kb']);
        exit('OK');
    }
    if ($step === 'sa_await_hprice') {
        $pid = (int) ($stepData['pid'] ?? 0);
        s_set_step($fromId, 'none');
        $pr = s_parse_int($text);
        if ($pr > 0) {
            sdb()->prepare('UPDATE products SET price_toman = ?, price_usd = NULL, is_active = 1 WHERE id = ?')->execute([$pr, $pid]);
            $p = shop_admin_panel('✅ قیمت دقیق روی <code>' . sfmt($pr) . '</code> ثبت و در فروشگاه فعال شد!');
        } else {
            $p = shop_admin_panel('❌ مبلغ نامعتبر است.');
        }
        stg_send($chatId, $p['text'], $p['kb']);
        exit('OK');
    }
    if ($step === 'sa_await_hprompt') {
        $pid = (int) ($stepData['pid'] ?? 0);
        s_set_step($fromId, 'none');
        sdb()->prepare('UPDATE products SET input_prompt = ? WHERE id = ?')->execute([trim($text), $pid]);
        $p = shop_admin_panel('✅ سوال دریافتی از مشتری بروزرسانی شد.');
        stg_send($chatId, $p['text'], $p['kb']);
        exit('OK');
    }
    if ($step === 'sa_await_fulfill') {
        $oid = (int) ($stepData['oid'] ?? 0);
        s_set_step($fromId, 'none');
        $ord = sdb()->query("SELECT * FROM orders WHERE id = {$oid} LIMIT 1")->fetch();
        if ($ord) {
            sdb()->prepare("UPDATE orders SET status = 'delivered', delivered_payload = ? WHERE id = ?")->execute([sh($text), $oid]);
            stg_send((int) $ord['user_id'], "✅ <b>سفارش شما تکمیل و تحویل داده شد!</b>\n🧾 کد: <code>{$ord['order_code']}</code>\n🛍 <b>" . sh((string) $ord['product_title']) . "</b>\n━━━━━━━━━━━━━━━━━━━━\n" . sh($text), ['inline_keyboard' => [[['text' => '📦 سفارش‌های من', 'callback_data' => 's_orders', 'style' => 'primary']]]]);
            $p = shop_admin_panel("✅ تحویل سفارش <code>{$ord['order_code']}</code> برای مشتری ارسال شد.");
        } else {
            $p = shop_admin_panel('❌ سفارش یافت نشد.');
        }
        stg_send($chatId, $p['text'], $p['kb']);
        exit('OK');
    }
    if ($step === 'sa_await_tkt_reply') {
        $tid = (int) ($stepData['tid'] ?? 0);
        s_set_step($fromId, 'none');
        $t = sdb()->query("SELECT * FROM tickets WHERE id = {$tid} LIMIT 1")->fetch();
        if ($t) {
            sdb()->prepare("INSERT INTO ticket_messages (ticket_id, sender_role, message) VALUES (?, 'admin', ?)")->execute([$tid, $text]);
            sdb()->prepare("UPDATE tickets SET status = 'answered' WHERE id = ?")->execute([$tid]);
            stg_send((int) $t['user_id'], "💬 <b>پاسخ پشتیبانی به تیکت #{$tid}:</b>\n\n" . sh($text), ['inline_keyboard' => [[['text' => '✏️ پاسخ مجدد', 'callback_data' => "s_tkt_reply_{$tid}", 'style' => 'success']]]]);
            $p = shop_admin_panel("✅ پاسخ شما به تیکت #{$tid} ارسال شد.");
        } else {
            $p = shop_admin_panel('❌ تیکت یافت نشد.');
        }
        stg_send($chatId, $p['text'], $p['kb']);
        exit('OK');
    }
    if ($step === 'sa_await_card') {
        s_set_step($fromId, 'none');
        $lines = array_values(array_filter(array_map('trim', explode("\n", $text))));
        if (!empty($lines[0])) {
            s_set('card_number', s_norm_digits($lines[0]));
            s_set('card_holder', $lines[1] ?? '');
            $p = shop_admin_panel('✅ شماره کارت فروشگاه ثبت شد.');
        } else $p = shop_admin_panel('❌ فرمت نامعتبر است.');
        stg_send($chatId, $p['text'], $p['kb']);
        exit('OK');
    }
    if ($step === 'sa_await_welcome') {
        s_set_step($fromId, 'none');
        $lines = explode("\n", $text, 2);
        s_set('shop_name', trim($lines[0]));
        if (!empty($lines[1])) s_set('welcome_text', trim($lines[1]));
        $p = shop_admin_panel('✅ نام فروشگاه و متن خوش‌آمدگویی ذخیره شد.');
        stg_send($chatId, $p['text'], $p['kb']);
        exit('OK');
    }
    if ($step === 'sa_await_support') {
        s_set_step($fromId, 'none');
        s_set('support_username', ltrim(trim($text), '@'));
        $p = shop_admin_panel('✅ آیدی پشتیبانی ذخیره شد.');
        stg_send($chatId, $p['text'], $p['kb']);
        exit('OK');
    }
    if ($step === 'sa_await_cat') {
        s_set_step($fromId, 'none');
        sdb()->prepare('INSERT INTO categories (title) VALUES (?)')->execute([trim($text)]);
        $p = shop_admin_panel('✅ دسته‌بندی «' . sh(trim($text)) . '» ساخته شد.');
        stg_send($chatId, $p['text'], $p['kb']);
        exit('OK');
    }
    // Step-by-step Product Creation Wizard
    if ($step === 'sa_w_title') {
        $title = trim($text);
        if ($title === '') {
            stg_send($chatId, '❌ لطفاً نام محصول را ارسال کنید:');
            exit('OK');
        }
        $stepData['title'] = $title;
        s_set_step($fromId, 'sa_w_price', $stepData);
        stg_send($chatId, "2️⃣ <b>قیمت دقیق «" . sh($title) . "» را به تومان ارسال کنید:</b>\nمثال: <code>450000</code>", ['inline_keyboard' => [[['text' => '❌ انصراف', 'callback_data' => 'sa_prods', 'style' => 'danger']]]]);
        exit('OK');
    }
    if ($step === 'sa_w_price') {
        $pr = s_parse_int($text);
        if ($pr <= 0) {
            stg_send($chatId, '❌ قیمت نامعتبر است. عدد را به تومان ارسال کنید (مثال: <code>450000</code>):');
            exit('OK');
        }
        $stepData['price'] = $pr;
        s_set_step($fromId, 'sa_w_desc', $stepData);
        stg_send($chatId, "3️⃣ <b>توضیحات کوتاه محصول را ارسال کنید:</b>\nیا روی دکمه رد شدن بزنید 👇", ['inline_keyboard' => [[['text' => '⏭ بدون توضیحات (مرحله بعد)', 'callback_data' => 'sa_w_skip_desc', 'style' => 'primary']], [['text' => '❌ انصراف', 'callback_data' => 'sa_prods', 'style' => 'danger']]]]);
        exit('OK');
    }
    if ($step === 'sa_w_desc') {
        $stepData['desc'] = trim($text);
        $dtype = (string) ($stepData['dtype'] ?? 'stock');
        if ($dtype === 'custom_input') {
            s_set_step($fromId, 'sa_w_prompt', $stepData);
            stg_send($chatId, "4️⃣ <b>موقع خرید چه سوالی از مشتری پرسیده شود؟</b>\nمثال: <code>آیدی تلگرام خود را با @ ارسال کنید</code>", ['inline_keyboard' => [[['text' => '✅ استفاده از متن پیش‌فرض', 'callback_data' => 'sa_w_def_prompt', 'style' => 'success']], [['text' => '❌ انصراف', 'callback_data' => 'sa_prods', 'style' => 'danger']]]]);
        } else {
            sdb()->prepare('INSERT INTO products (category_id, title, price_toman, description, delivery_type, is_active) VALUES (?, ?, ?, ?, ?, 1)')
                ->execute([(int) $stepData['cat_id'], (string) $stepData['title'], (int) $stepData['price'], (string) $stepData['desc'], $dtype]);
            $newPid = (int) sdb()->lastInsertId();
            if ($dtype === 'stock') {
                s_set_step($fromId, 'sa_await_stock', ['pid' => $newPid]);
                stg_send($chatId, "✅ محصول <b>" . sh((string) $stepData['title']) . "</b> ثبت شد!\n\n4️⃣ <b>موجودی انبار را ارسال کنید</b> (هر خط یک اکانت یا آپلود فایل <code>.txt</code>):", ['inline_keyboard' => [[['text' => '⏭ فعلاً موجودی ندارم (اتمام)', 'callback_data' => "sa_prod_view_{$newPid}", 'style' => 'primary']]]]);
            } elseif ($dtype === 'file') {
                s_set_step($fromId, 'sa_await_prod_file', ['pid' => $newPid]);
                stg_send($chatId, "✅ محصول <b>" . sh((string) $stepData['title']) . "</b> ثبت شد!\n\n4️⃣ <b>فایل محصول را ارسال کنید:</b>", ['inline_keyboard' => [[['text' => '⏭ بعداً آپلود می‌کنم', 'callback_data' => "sa_prod_view_{$newPid}", 'style' => 'primary']]]]);
            } else {
                s_set_step($fromId, 'none');
                stg_send($chatId, "✅ محصول <b>" . sh((string) $stepData['title']) . "</b> با قیمت <code>" . sfmt((int) $stepData['price']) . "</code> با موفقیت ساخته شد!", ['inline_keyboard' => [[['text' => '🛍 مشاهده محصول', 'callback_data' => "sa_prod_view_{$newPid}", 'style' => 'success'], ['text' => '👑 پنل مدیریت', 'callback_data' => 'sa_panel', 'style' => 'primary']]]]);
            }
        }
        exit('OK');
    }
    if ($step === 'sa_w_prompt') {
        $prompt = trim($text) ?: 'لطفاً آیدی یا مشخصات مورد نظر خود را ارسال کنید:';
        sdb()->prepare('INSERT INTO products (category_id, title, price_toman, description, delivery_type, input_prompt, is_active) VALUES (?, ?, ?, ?, ?, ?, 1)')
            ->execute([(int) $stepData['cat_id'], (string) $stepData['title'], (int) $stepData['price'], (string) ($stepData['desc'] ?? ''), 'custom_input', $prompt]);
        $newPid = (int) sdb()->lastInsertId();
        s_set_step($fromId, 'none');
        stg_send($chatId, "✅ محصول <b>" . sh((string) $stepData['title']) . "</b> با قیمت <code>" . sfmt((int) $stepData['price']) . "</code> ساخته شد!", ['inline_keyboard' => [[['text' => '🛍 مدیریت محصول', 'callback_data' => "sa_prod_view_{$newPid}", 'style' => 'success'], ['text' => '👑 پنل مدیریت', 'callback_data' => 'sa_panel', 'style' => 'primary']]]]);
        exit('OK');
    }
    if ($step === 'sa_await_stock') {
        $pid = (int) ($stepData['pid'] ?? 0);
        s_set_step($fromId, 'none');
        $rawContent = $text;
        if (!empty($message['document']['file_id'])) {
            $gf = stg('getFile', ['file_id' => $message['document']['file_id']]);
            if (!empty($gf['ok']) && !empty($gf['result']['file_path'])) {
                global $APIKEY;
                $rawContent = (string) @file_get_contents("https://api.telegram.org/file/bot{$APIKEY}/" . $gf['result']['file_path']);
            }
        }
        $added = shop_import_stock_text($pid, $rawContent);
        $notified = $added > 0 ? s_notify_stock_waiters($pid) : 0;
        $p = shop_admin_panel("✅ تعداد <b>{$added} اکانت/آیتم</b> به انبار اضافه شد!" . ($notified > 0 ? "\n🔔 به <b>{$notified}</b> مشتری منتظر پیام موجودی ارسال شد." : ''));
        stg_send($chatId, $p['text'], $p['kb']);
        exit('OK');
    }
    if ($step === 'sa_await_prod_photo') {
        $pid = (int) ($stepData['pid'] ?? 0);
        if (!empty($message['photo'])) {
            $fid = (string) end($message['photo'])['file_id'];
            sdb()->prepare('UPDATE products SET photo_file_id = ? WHERE id = ?')->execute([$fid, $pid]);
            s_set_step($fromId, 'none');
            $p = shop_admin_panel('✅ عکس محصول ذخیره شد.');
            stg_send($chatId, $p['text'], $p['kb']);
        } else {
            stg_send($chatId, '🖼 لطفاً به صورت عکس ارسال کنید.');
        }
        exit('OK');
    }
    if ($step === 'sa_await_prod_file') {
        $pid = (int) ($stepData['pid'] ?? 0);
        if (!empty($message['document']['file_id'])) {
            $fid = (string) $message['document']['file_id'];
            sdb()->prepare("UPDATE products SET file_id = ?, delivery_type = 'file' WHERE id = ?")->execute([$fid, $pid]);
            s_set_step($fromId, 'none');
            $p = shop_admin_panel('✅ فایل محصول ذخیره شد.');
            stg_send($chatId, $p['text'], $p['kb']);
        } else {
            stg_send($chatId, '📎 لطفاً فایل را به صورت Document ارسال کنید.');
        }
        exit('OK');
    }
    if ($step === 'sa_await_prod_price') {
        $pid = (int) ($stepData['pid'] ?? 0);
        s_set_step($fromId, 'none');
        $pRaw = s_norm_digits($text);
        if (str_contains($pRaw, '$')) {
            $usd = (float) preg_replace('/[^0-9.]/', '', $pRaw);
            sdb()->prepare('UPDATE products SET price_usd = ?, price_toman = 0 WHERE id = ?')->execute([$usd, $pid]);
            $p = shop_admin_panel("✅ قیمت دلاری محصول روی <b>\${$usd}</b> تنظیم شد (خودکار با نرخ دلار بروزرسانی می‌شود).");
        } else {
            $pr = s_parse_int($pRaw);
            if ($pr > 0) {
                sdb()->prepare('UPDATE products SET price_toman = ?, price_usd = NULL WHERE id = ?')->execute([$pr, $pid]);
                $p = shop_admin_panel('✅ قیمت محصول به <code>' . sfmt($pr) . '</code> تغییر یافت.');
            } else $p = shop_admin_panel('❌ قیمت نامعتبر است.');
        }
        stg_send($chatId, $p['text'], $p['kb']);
        exit('OK');
    }
    if ($step === 'sa_await_cbtn') {
        $type = (string) ($stepData['type'] ?? 'text');
        s_set_step($fromId, 'none');
        $lines = explode("\n", $text, 2);
        $title = trim($lines[0] ?? '');
        $body  = trim($lines[1] ?? '');
        if ($title !== '' && $body !== '') {
            if ($type === 'url' && !preg_match('#^https?://#i', $body)) $body = 'https://' . ltrim($body, '/');
            sdb()->prepare('INSERT INTO custom_buttons (title, btn_type, content, style) VALUES (?, ?, ?, ?)')->execute([$title, $type, $body, 'primary']);
            $p = shop_admin_panel('✅ دکمه سفارشی اضافه شد!');
        } else $p = shop_admin_panel('❌ خط اول عنوان و خط دوم محتوا/لینک را بفرستید.');
        stg_send($chatId, $p['text'], $p['kb']);
        exit('OK');
    }
    // Step-by-step Exact Toman Discount Code Wizard
    if ($step === 'sa_d_code') {
        $code = strtoupper(trim($text));
        if ($code === '') {
            stg_send($chatId, '❌ کد تخفیف معتبر نیست:');
            exit('OK');
        }
        s_set_step($fromId, 'sa_d_amt', ['code' => $code]);
        stg_send($chatId, "2️⃣ <b>مبلغ دقیق تخفیف به تومان را ارسال کنید:</b>\nمثال: <code>50000</code>", ['inline_keyboard' => [[['text' => '❌ انصراف', 'callback_data' => 'sa_discounts', 'style' => 'danger']]]]);
        exit('OK');
    }
    if ($step === 'sa_d_amt') {
        $amt = s_parse_int($text);
        if ($amt < 1000) {
            stg_send($chatId, '❌ مبلغ تخفیف باید حداقل ۱,۰۰۰ تومان باشد:');
            exit('OK');
        }
        $stepData['amt'] = $amt;
        s_set_step($fromId, 'sa_d_max', $stepData);
        stg_send($chatId, "3️⃣ <b>سقف تعداد استفاده را ارسال کنید:</b>\nمثال: <code>20</code>", ['inline_keyboard' => [[['text' => '❌ انصراف', 'callback_data' => 'sa_discounts', 'style' => 'danger']]]]);
        exit('OK');
    }
    if ($step === 'sa_d_max') {
        $max = max(1, s_parse_int($text));
        $code = (string) ($stepData['code'] ?? '');
        $amt  = (int) ($stepData['amt'] ?? 0);
        s_set_step($fromId, 'none');
        sdb()->prepare('INSERT INTO discount_codes (code, percent, amount_toman, max_uses) VALUES (?, 0, ?, ?) ON DUPLICATE KEY UPDATE percent = 0, amount_toman = VALUES(amount_toman), max_uses = VALUES(max_uses)')->execute([$code, $amt, $max]);
        $p = shop_admin_panel("✅ کد تخفیف <code>{$code}</code> به مبلغ ثابت <code>" . sfmt($amt) . "</code> (سقف {$max}) ساخته شد.");
        stg_send($chatId, $p['text'], $p['kb']);
        exit('OK');
    }
    if ($step === 'sa_await_gift') {
        s_set_step($fromId, 'none');
        $parts = preg_split('/\s+/', trim(s_norm_digits($text)));
        if (count($parts) >= 2) {
            $code = strtoupper((string) $parts[0]);
            $amt  = max(1000, (int) $parts[1]);
            $max  = max(1, (int) ($parts[2] ?? 1));
            sdb()->prepare('INSERT INTO gift_codes (code, amount_toman, max_uses) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE amount_toman = VALUES(amount_toman), max_uses = VALUES(max_uses)')->execute([$code, $amt, $max]);
            $p = shop_admin_panel("✅ کد هدیه <code>{$code}</code> به مبلغ <code>" . sfmt($amt) . "</code> ساخته شد.");
        } else $p = shop_admin_panel('❌ فرمت نامعتبر است.');
        stg_send($chatId, $p['text'], $p['kb']);
        exit('OK');
    }
    if ($step === 'sa_await_bc') {
        s_set_step($fromId, 'none');
        $uids = sdb()->query('SELECT id FROM users WHERE is_banned = 0')->fetchAll(PDO::FETCH_COLUMN);
        $ok = 0;
        foreach ($uids as $uid) {
            $r = stg_send((int) $uid, "📢 <b>اطلاعیه فروشگاه:</b>\n\n" . sh($text));
            if (!empty($r['ok'])) $ok++;
        }
        $p = shop_admin_panel("✅ پیام همگانی برای <b>{$ok}</b> مشتری ارسال شد.");
        stg_send($chatId, $p['text'], $p['kb']);
        exit('OK');
    }
    if ($step === 'sa_await_wallet') {
        s_set_step($fromId, 'none');
        $parts = preg_split('/\s+/', trim(s_norm_digits($text)));
        if (count($parts) >= 2) {
            $tid = (int) $parts[0];
            $amt = (int) $parts[1];
            sdb()->prepare('UPDATE users SET balance = balance + ? WHERE id = ?')->execute([$amt, $tid]);
            @stg_send($tid, $amt >= 0 ? "✅ کیف پول شما به مبلغ <code>" . sfmt($amt) . "</code> توسط مدیریت شارژ شد." : "⚠️ مبلغ <code>" . sfmt(abs($amt)) . "</code> از کیف پول شما کسر شد.");
            $p = shop_admin_panel("✅ موجودی کاربر <code>{$tid}</code> به اندازه <code>" . sfmt($amt) . "</code> تغییر یافت.");
        } else $p = shop_admin_panel('❌ فرمت نامعتبر است.');
        stg_send($chatId, $p['text'], $p['kb']);
        exit('OK');
    }
}

$v = shop_home_view($user, $isAdmin);
stg_send($chatId, $v['text'], $v['kb']);
