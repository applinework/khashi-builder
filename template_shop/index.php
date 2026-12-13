<?php
/**
 * KashiShop — Full-Featured Digital Goods & Accounts Store Bot
 * - Categories & Products with Instant Stock Delivery (Email + Password + 2FA / Key)
 * - Custom Buttons Studio (Admin can add any text/URL colored buttons to Home)
 * - Live Online USD/Toman Exchange Rate on Home Dashboard
 * - Smart Card-to-Card SMS Auto-Verify (Quota-enforced) + Manual Receipt Guard
 * - Customer Wallet, Discount Codes, Orders History, Broadcast & Store Admin Panel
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
    $chatId    = (int) ($message['chat']['id'] ?? 0);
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

$user    = s_user_ensure($fromId, $username, $firstName);
$isAdmin = ((string) $fromId === (string) $adminnumber);

if ((int) $user['is_banned'] === 1 && !$isAdmin) {
    stg_send($chatId, '⛔️ حساب شما در این فروشگاه مسدود شده است.');
    exit('OK');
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
        [
            ['text' => '🛒 مشاهده محصولات و خرید', 'callback_data' => 's_cats', 'style' => 'success'],
        ],
        [
            ['text' => '📦 سفارش‌های من', 'callback_data' => 's_orders', 'style' => 'primary'],
            ['text' => '💳 کیف پول و شارژ', 'callback_data' => 's_wallet', 'style' => 'success'],
        ],
    ];

    // Append custom buttons created by the store owner!
    $customBtns = sdb()->query("SELECT * FROM custom_buttons WHERE is_active = 1 ORDER BY sort_order ASC, id ASC")->fetchAll();
    $chunk = [];
    foreach ($customBtns as $b) {
        if ($b['btn_type'] === 'url') {
            $chunk[] = ['text' => (string) $b['title'], 'url' => (string) $b['content'], 'style' => (string) $b['style']];
        } else {
            $chunk[] = ['text' => (string) $b['title'], 'callback_data' => 's_cbtn_' . $b['id'], 'style' => (string) $b['style']];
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
        $rows[] = [['text' => '🛟 پشتیبانی فروشگاه', 'url' => 'https://t.me/' . ltrim($sup, '@'), 'style' => 'primary']];
    }

    if ($isAdmin) {
        $rows[] = [['text' => '👑 پنل مدیریت فروشگاه', 'callback_data' => 'sa_panel', 'style' => 'danger']];
    }

    return ['text' => $txt, 'kb' => ['inline_keyboard' => $rows]];
}

function shop_admin_panel(?string $notice = null): array
{
    $uCnt = (int) sdb()->query('SELECT COUNT(*) FROM users')->fetchColumn();
    $pCnt = (int) sdb()->query('SELECT COUNT(*) FROM products WHERE is_active = 1')->fetchColumn();
    $sCnt = (int) sdb()->query('SELECT COUNT(*) FROM stock_items WHERE is_sold = 0')->fetchColumn();
    $oCnt = (int) sdb()->query('SELECT COUNT(*) FROM orders')->fetchColumn();
    $rev  = (int) sdb()->query('SELECT COALESCE(SUM(amount_toman), 0) FROM orders')->fetchColumn();
    $usd  = s_usd_line();

    $pre = $notice ? "{$notice}\n━━━━━━━━━━━━━━━━━━━━\n\n" : '';
    $txt = $pre
        . "👑 <b>پنل مدیریت فروشگاه</b>\n"
        . "━━━━━━━━━━━━━━━━━━━━\n"
        . "👥 کل مشتریان: <b>{$uCnt}</b> | 🛍 محصولات فعال: <b>{$pCnt}</b>\n"
        . "🔐 موجودی کل انبار (اکانت آماده): <b>{$sCnt} عدد</b>\n"
        . "📦 کل سفارش‌ها: <b>{$oCnt}</b> | 💰 کل فروش: <code>" . sfmt($rev) . "</code>"
        . $usd;

    $kb = [
        'inline_keyboard' => [
            [
                ['text' => '📁 مدیریت دسته‌بندی‌ها', 'callback_data' => 'sa_cats', 'style' => 'primary'],
                ['text' => '🛍 مدیریت محصولات و انبار', 'callback_data' => 'sa_prods', 'style' => 'success'],
            ],
            [
                ['text' => '🎨 استودیو دکمه‌های دلخواه', 'callback_data' => 'sa_cbtns', 'style' => 'primary'],
                ['text' => '🏷 کدهای تخفیف', 'callback_data' => 'sa_discounts', 'style' => 'primary'],
            ],
            [
                ['text' => '💳 تنظیم شماره کارت', 'callback_data' => 'sa_card', 'style' => 'success'],
                ['text' => '✏️ ویرایش نام و متن خوش‌آمد', 'callback_data' => 'sa_welcome', 'style' => 'primary'],
            ],
            [
                ['text' => '📢 پیام همگانی به مشتریان', 'callback_data' => 'sa_broadcast', 'style' => 'primary'],
                ['text' => '💵 شارژ/کسر کیف پول مشتری', 'callback_data' => 'sa_wallet', 'style' => 'success'],
            ],
            [
                ['text' => '💵 نمایش نرخ دلار: ' . (s_get('show_usd_rate', '1') === '1' ? 'روشن' : 'خاموش'), 'callback_data' => 'sa_toggle_usd', 'style' => 'primary'],
                ['text' => '🛟 تنظیم آیدی پشتیبانی', 'callback_data' => 'sa_support', 'style' => 'primary'],
            ],
            [
                ['text' => '🏠 بازگشت به فروشگاه', 'callback_data' => 's_home', 'style' => 'primary'],
            ],
        ],
    ];
    return ['text' => $txt, 'kb' => $kb];
}

function shop_create_invoice(int $chatId, int $userId, int $baseAmount, ?int $productId = null, ?string $discountCode = null): void
{
    $card = trim(s_get('card_number', ''));
    $hold = trim(s_get('card_holder', ''));
    if ($card === '') {
        stg_send($chatId, '⚠️ شماره کارت فروشگاه هنوز توسط مدیر تنظیم نشده است.', ['inline_keyboard' => [[['text' => '🏠 صفحه اصلی', 'callback_data' => 's_home']]]]);
        return;
    }

    $expMin = max(5, (int) s_get('sms_invoice_expire_min', '15'));
    $uniq   = s_gen_unique_amount($baseAmount);
    $code   = 'KS' . date('ymd') . strtoupper(bin2hex(random_bytes(3)));
    $expAt  = date('Y-m-d H:i:s', time() + ($expMin * 60));

    sdb()->prepare(
        "INSERT INTO invoices (order_code, user_id, product_id, discount_code, base_amount, unique_amount, status, expires_at)
         VALUES (?, ?, ?, ?, ?, ?, 'pending', ?)"
    )->execute([$code, $userId, $productId, $discountCode, $baseAmount, $uniq, $expAt]);
    $invId = (int) sdb()->lastInsertId();

    $rial = $uniq * 10;
    $txt = "💳 <b>فاکتور پرداخت کارت‌به‌کارت (تایید خودکار)</b>\n"
        . "━━━━━━━━━━━━━━━━━━━━\n"
        . "🧾 کد فاکتور: <code>{$code}</code>\n"
        . "💰 مبلغ قابل پرداخت دقیق (برای تایید خودکار):\n"
        . "💵 به تومان: <code>" . number_format($uniq) . "</code> تومان\n"
        . "💵 به ریال: <code>" . number_format($rial) . "</code> ریال\n\n"
        . "💳 شماره کارت:\n<code>{$card}</code>\n"
        . ($hold !== '' ? "👤 به نام: <b>" . sh($hold) . "</b>\n" : '')
        . "⏳ مهلت پرداخت: <b>{$expMin} دقیقه</b>\n\n"
        . "✅ پس از واریز دقیق مبلغ بالا، سفارش شما به‌صورت <b>خودکار و آنی</b> تحویل داده می‌شود.\n"
        . "همچنین می‌توانید عکس فیش را برای تایید دستی ارسال کنید:";

    $kb = [
        'inline_keyboard' => [
            [['text' => '📋 کپی شماره کارت', 'copy_text' => ['text' => $card], 'style' => 'primary']],
            [['text' => '📸 ارسال عکس فیش (تایید دستی)', 'callback_data' => "s_rcpt_{$invId}", 'style' => 'success']],
            [['text' => '🏠 بازگشت به صفحه اصلی', 'callback_data' => 's_home']],
        ],
    ];
    stg_send($chatId, $txt, $kb);
}

// ─────────────────────────────────────────────────────────────
// Callback Query Router
// ─────────────────────────────────────────────────────────────
if ($cb) {
    if ($cbData === 's_noop_paid') {
        stg('answerCallbackQuery', ['callback_query_id' => $cbId, 'text' => '✅ این رسید قبلاً تایید شده است.', 'show_alert' => 'true']);
        exit('OK');
    }
    stg('answerCallbackQuery', ['callback_query_id' => $cbId]);

    if ($cbData === 's_home') {
        s_set_step($fromId, 'none');
        $v = shop_home_view($user, $isAdmin);
        stg_edit($chatId, $msgId, $v['text'], $v['kb']);
        exit('OK');
    }

    // Custom button text display
    if (preg_match('/^s_cbtn_(\d+)$/', $cbData, $m)) {
        $st = sdb()->prepare('SELECT * FROM custom_buttons WHERE id = ? AND is_active = 1 LIMIT 1');
        $st->execute([(int) $m[1]]);
        $b = $st->fetch();
        if ($b) {
            stg_edit(
                $chatId,
                $msgId,
                "📌 <b>" . sh((string) $b['title']) . "</b>\n━━━━━━━━━━━━━━━━━━━━\n\n" . sh((string) $b['content']),
                ['inline_keyboard' => [[['text' => '🏠 بازگشت به صفحه اصلی', 'callback_data' => 's_home']]]]
            );
        }
        exit('OK');
    }

    // Categories list
    if ($cbData === 's_cats') {
        $cats = sdb()->query('SELECT * FROM categories WHERE is_active = 1 ORDER BY sort_order ASC, id ASC')->fetchAll();
        $rows = [];
        foreach ($cats as $c) {
            $rows[] = [['text' => '📁 ' . $c['title'], 'callback_data' => 's_cat_' . $c['id'], 'style' => 'primary']];
        }
        $rows[] = [['text' => '🏠 بازگشت به صفحه اصلی', 'callback_data' => 's_home']];
        $txt = !empty($cats)
            ? "🛒 <b>دسته‌بندی محصولات فروشگاه</b>\n━━━━━━━━━━━━━━━━━━━━\nدسته‌بندی مورد نظر را انتخاب کنید 👇"
            : "🛒 هنوز هیچ دسته‌بندی یا محصولی در فروشگاه ثبت نشده است.";
        stg_edit($chatId, $msgId, $txt, ['inline_keyboard' => $rows]);
        exit('OK');
    }

    // Products in category
    if (preg_match('/^s_cat_(\d+)$/', $cbData, $m)) {
        $catId = (int) $m[1];
        $prods = sdb()->prepare(
            "SELECT p.*,
                    (SELECT COUNT(*) FROM stock_items s WHERE s.product_id = p.id AND s.is_sold = 0) AS stock_cnt
             FROM products p
             WHERE p.category_id = ? AND p.is_active = 1
             ORDER BY p.sort_order ASC, p.id ASC"
        );
        $prods->execute([$catId]);
        $list = $prods->fetchAll();
        $rows = [];
        foreach ($list as $p) {
            $avail = $p['delivery_type'] === 'manual' ? 'تحویل دستی' : ("موجودی: {$p['stock_cnt']}");
            $style = ($p['delivery_type'] === 'stock' && (int) $p['stock_cnt'] === 0) ? 'danger' : 'success';
            $rows[] = [[
                'text'          => "{$p['title']} • " . sfmt((int) $p['price_toman']) . " ({$avail})",
                'callback_data' => 's_prod_' . $p['id'],
                'style'         => $style,
            ]];
        }
        $rows[] = [['text' => '🔙 دسته‌بندی‌ها', 'callback_data' => 's_cats'], ['text' => '🏠 صفحه اصلی', 'callback_data' => 's_home']];
        $txt = !empty($list) ? "🛍 <b>محصولات این دسته‌بندی</b>\nروی محصول مورد نظر بزنید 👇" : "🛍 در این دسته‌بندی محصولی وجود ندارد.";
        stg_edit($chatId, $msgId, $txt, ['inline_keyboard' => $rows]);
        exit('OK');
    }

    // Product detail
    if (preg_match('/^s_prod_(\d+)$/', $cbData, $m)) {
        $pid = (int) $m[1];
        $st = sdb()->prepare(
            "SELECT p.*,
                    (SELECT COUNT(*) FROM stock_items s WHERE s.product_id = p.id AND s.is_sold = 0) AS stock_cnt
             FROM products p WHERE p.id = ? AND p.is_active = 1 LIMIT 1"
        );
        $st->execute([$pid]);
        $p = $st->fetch();
        if (!$p) {
            exit('OK');
        }
        $inStock = ($p['delivery_type'] === 'manual') || ((int) $p['stock_cnt'] > 0);
        $stockTxt = $p['delivery_type'] === 'manual' ? '⚡ تحویل توسط ادمین' : ("📦 موجودی آماده تحویل آنی: <b>{$p['stock_cnt']} عدد</b>");
        $txt = "🛍 <b>" . sh((string) $p['title']) . "</b>\n"
            . "━━━━━━━━━━━━━━━━━━━━\n"
            . (!empty($p['description']) ? "📝 " . sh((string) $p['description']) . "\n\n" : '')
            . "💰 قیمت: <code>" . sfmt((int) $p['price_toman']) . "</code>\n"
            . $stockTxt . "\n"
            . "💳 موجودی کیف پول شما: <code>" . sfmt((int) $user['balance']) . "</code>";

        $rows = [];
        if ($inStock) {
            $rows[] = [['text' => '💳 خرید مستقیم (کارت‌به‌کارت هوشمند)', 'callback_data' => "s_buy_card_{$pid}", 'style' => 'success']];
            $rows[] = [['text' => '👛 خرید از کیف پول', 'callback_data' => "s_buy_wal_{$pid}", 'style' => 'primary']];
            $rows[] = [['text' => '🏷 اعمال کد تخفیف', 'callback_data' => "s_apply_disc_{$pid}", 'style' => 'primary']];
        } else {
            $rows[] = [['text' => '❌ فعلاً ناموجود است', 'callback_data' => 's_cats', 'style' => 'danger']];
        }
        $rows[] = [['text' => '🔙 بازگشت', 'callback_data' => 's_cat_' . $p['category_id']], ['text' => '🏠 صفحه اصلی', 'callback_data' => 's_home']];
        stg_edit($chatId, $msgId, $txt, ['inline_keyboard' => $rows]);
        exit('OK');
    }

    // Buy product with wallet
    if (preg_match('/^s_buy_wal_(\d+)$/', $cbData, $m)) {
        $pid = (int) $m[1];
        $st = sdb()->prepare('SELECT * FROM products WHERE id = ? AND is_active = 1 LIMIT 1');
        $st->execute([$pid]);
        $p = $st->fetch();
        if (!$p) {
            exit('OK');
        }
        $price = (int) $p['price_toman'];
        $upd = sdb()->prepare('UPDATE users SET balance = balance - ? WHERE id = ? AND balance >= ?');
        $upd->execute([$price, $fromId, $price]);
        if ($upd->rowCount() === 0) {
            stg_edit(
                $chatId,
                $msgId,
                "❌ موجودی کیف پول شما کافی نیست.\n💰 قیمت محصول: <code>" . sfmt($price) . "</code>\n💳 موجودی شما: <code>" . sfmt((int) $user['balance']) . "</code>",
                [
                    'inline_keyboard' => [
                        [['text' => '💳 پرداخت مستقیم کارت‌به‌کارت', 'callback_data' => "s_buy_card_{$pid}", 'style' => 'success']],
                        [['text' => '🏠 صفحه اصلی', 'callback_data' => 's_home']],
                    ],
                ]
            );
            exit('OK');
        }
        $orderCode = 'KSW' . date('ymd') . strtoupper(bin2hex(random_bytes(3)));
        s_deliver_product($fromId, $p, $price, $orderCode);
        exit('OK');
    }

    // Buy product with card-to-card SMS auto-verify
    if (preg_match('/^s_buy_card_(\d+)$/', $cbData, $m)) {
        $pid = (int) $m[1];
        $st = sdb()->prepare('SELECT * FROM products WHERE id = ? AND is_active = 1 LIMIT 1');
        $st->execute([$pid]);
        $p = $st->fetch();
        if ($p) {
            shop_create_invoice($chatId, $fromId, (int) $p['price_toman'], $pid, null);
        }
        exit('OK');
    }

    // Apply discount code
    if (preg_match('/^s_apply_disc_(\d+)$/', $cbData, $m)) {
        s_set_step($fromId, 's_await_disc', ['pid' => (int) $m[1]]);
        stg_edit($chatId, $msgId, '🏷 کد تخفیف خود را ارسال کنید:', ['inline_keyboard' => [[['text' => '❌ انصراف', 'callback_data' => 's_prod_' . $m[1], 'style' => 'danger']]]]);
        exit('OK');
    }

    // Customer Orders
    if ($cbData === 's_orders') {
        $st = sdb()->prepare('SELECT * FROM orders WHERE user_id = ? ORDER BY id DESC LIMIT 10');
        $st->execute([$fromId]);
        $ords = $st->fetchAll();
        if (!$ords) {
            $txt = "📦 <b>سفارش‌های من</b>\n━━━━━━━━━━━━━━━━━━━━\nشما هنوز سفارشی ثبت نکرده‌اید.";
        } else {
            $lines = ["📦 <b>۱۰ سفارش اخیر شما:</b>\n━━━━━━━━━━━━━━━━━━━━\n"];
            foreach ($ords as $o) {
                $lines[] = "🛍 <b>" . sh((string) $o['product_title']) . "</b> — <code>" . sfmt((int) $o['amount_toman']) . "</code>\n"
                    . "🧾 کد: <code>{$o['order_code']}</code> | 🕒 <code>{$o['created_at']}</code>"
                    . (!empty($o['delivered_payload']) ? "\n" . $o['delivered_payload'] : '');
            }
            $txt = implode("\n\n", $lines);
        }
        stg_edit($chatId, $msgId, $txt, ['inline_keyboard' => [[['text' => '🏠 بازگشت به صفحه اصلی', 'callback_data' => 's_home']]]]);
        exit('OK');
    }

    // Customer Wallet
    if ($cbData === 's_wallet') {
        $txt = "💳 <b>کیف پول شما</b>\n━━━━━━━━━━━━━━━━━━━━\nموجودی فعلی: <code>" . sfmt((int) $user['balance']) . "</code>\n\nمبلغ شارژ را انتخاب کنید:";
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
                [['text' => '✏️ مبلغ دلخواه', 'callback_data' => 's_chg_custom', 'style' => 'primary']],
                [['text' => '🏠 بازگشت به صفحه اصلی', 'callback_data' => 's_home']],
            ],
        ];
        stg_edit($chatId, $msgId, $txt, $kb);
        exit('OK');
    }

    if (preg_match('/^s_chg_(\d+)$/', $cbData, $m)) {
        shop_create_invoice($chatId, $fromId, (int) $m[1], null, null);
        exit('OK');
    }

    if ($cbData === 's_chg_custom') {
        s_set_step($fromId, 's_await_chg_amt');
        stg_edit($chatId, $msgId, '✏️ مبلغ شارژ را به تومان ارسال کنید:', ['inline_keyboard' => [[['text' => '🏠 بازگشت', 'callback_data' => 's_home']]]]);
        exit('OK');
    }

    if (preg_match('/^s_rcpt_(\d+)$/', $cbData, $m)) {
        s_set_step($fromId, 's_await_rcpt', ['inv_id' => (int) $m[1]]);
        stg_send($chatId, '📸 تصویر فیش واریزی خود را ارسال کنید:', ['inline_keyboard' => [[['text' => '❌ انصراف', 'callback_data' => 's_home', 'style' => 'danger']]]]);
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
            $p = shop_admin_panel($next === '1' ? '✅ نمایش نرخ لحظه‌ای دلار روشن شد.' : '❌ نمایش نرخ دلار خاموش شد.');
            stg_edit($chatId, $msgId, $p['text'], $p['kb']);
            exit('OK');
        }

        if ($cbData === 'sa_card') {
            s_set_step($fromId, 'sa_await_card');
            stg_edit($chatId, $msgId, "💳 شماره کارت و نام صاحب کارت را در دو خط ارسال کنید:\n<code>6037997512345678\nنام و نام خانوادگی</code>", ['inline_keyboard' => [[['text' => '🔙 پنل مدیریت', 'callback_data' => 'sa_panel']]]]);
            exit('OK');
        }

        if ($cbData === 'sa_welcome') {
            s_set_step($fromId, 'sa_await_welcome');
            stg_edit($chatId, $msgId, "✏️ خط اول <b>نام فروشگاه</b> و از خط دوم به بعد <b>متن خوش‌آمدگویی</b> را ارسال کنید:", ['inline_keyboard' => [[['text' => '🔙 پنل مدیریت', 'callback_data' => 'sa_panel']]]]);
            exit('OK');
        }

        if ($cbData === 'sa_support') {
            s_set_step($fromId, 'sa_await_support');
            stg_edit($chatId, $msgId, '🛟 آیدی تلگرام پشتیبانی (مثال: <code>@MySupport</code>) را ارسال کنید:', ['inline_keyboard' => [[['text' => '🔙 پنل مدیریت', 'callback_data' => 'sa_panel']]]]);
            exit('OK');
        }

        if ($cbData === 'sa_broadcast') {
            s_set_step($fromId, 'sa_await_bc');
            stg_edit($chatId, $msgId, '📢 متن پیام همگانی برای تمام مشتریان فروشگاه را ارسال کنید:', ['inline_keyboard' => [[['text' => '🔙 پنل مدیریت', 'callback_data' => 'sa_panel']]]]);
            exit('OK');
        }

        if ($cbData === 'sa_wallet') {
            s_set_step($fromId, 'sa_await_wallet');
            stg_edit($chatId, $msgId, "💵 آیدی عددی مشتری و مبلغ (مثبت/منفی) را با فاصله ارسال کنید:\nمثال: <code>123456789 200000</code>", ['inline_keyboard' => [[['text' => '🔙 پنل مدیریت', 'callback_data' => 'sa_panel']]]]);
            exit('OK');
        }

        // Categories CRUD
        if ($cbData === 'sa_cats') {
            $cats = sdb()->query('SELECT * FROM categories ORDER BY id DESC')->fetchAll();
            $rows = [[['text' => '➕ افزودن دسته‌بندی جدید', 'callback_data' => 'sa_cat_add', 'style' => 'success']]];
            foreach ($cats as $c) {
                $rows[] = [['text' => "🗑 حذف «{$c['title']}»", 'callback_data' => 'sa_cat_del_' . $c['id'], 'style' => 'danger']];
            }
            $rows[] = [['text' => '🔙 پنل مدیریت', 'callback_data' => 'sa_panel']];
            stg_edit($chatId, $msgId, '📁 <b>مدیریت دسته‌بندی‌های فروشگاه</b>', ['inline_keyboard' => $rows]);
            exit('OK');
        }

        if ($cbData === 'sa_cat_add') {
            s_set_step($fromId, 'sa_await_cat');
            stg_edit($chatId, $msgId, '📁 نام دسته‌بندی جدید را ارسال کنید (مثال: <code>اکانت ChatGPT و هوش مصنوعی</code>):', ['inline_keyboard' => [[['text' => '🔙 انصراف', 'callback_data' => 'sa_cats', 'style' => 'danger']]]]);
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
            $prods = sdb()->query(
                "SELECT p.*, (SELECT COUNT(*) FROM stock_items s WHERE s.product_id = p.id AND s.is_sold = 0) AS stock_cnt
                 FROM products p ORDER BY p.id DESC LIMIT 25"
            )->fetchAll();
            $rows = [[['text' => '➕ افزودن محصول جدید', 'callback_data' => 'sa_prod_add_pickcat', 'style' => 'success']]];
            foreach ($prods as $pr) {
                $rows[] = [[
                    'text'          => "📦 {$pr['title']} | " . sfmt((int) $pr['price_toman']) . " | انبار: {$pr['stock_cnt']}",
                    'callback_data' => 'sa_prod_view_' . $pr['id'],
                    'style'         => 'primary',
                ]];
            }
            $rows[] = [['text' => '🔙 پنل مدیریت', 'callback_data' => 'sa_panel']];
            stg_edit($chatId, $msgId, '🛍 <b>مدیریت محصولات و شارژ انبار اکانت (ایمیل / پسورد / 2FA)</b>', ['inline_keyboard' => $rows]);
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
            s_set_step($fromId, 'sa_await_prod', ['cat_id' => (int) $m[1]]);
            stg_edit(
                $chatId,
                $msgId,
                "🛍 <b>افزودن محصول جدید</b>\n\nمشخصات محصول را در ۳ خط ارسال کنید:\n<code>نام محصول (مثلا اکانت ChatGPT Plus)\nقیمت به تومان (مثلا 450000)\nتوضیحات کوتاه محصول</code>",
                ['inline_keyboard' => [[['text' => '❌ انصراف', 'callback_data' => 'sa_prods', 'style' => 'danger']]]]
            );
            exit('OK');
        }

        if (preg_match('/^sa_prod_view_(\d+)$/', $cbData, $m)) {
            $pid = (int) $m[1];
            $st = sdb()->prepare("SELECT p.*, (SELECT COUNT(*) FROM stock_items s WHERE s.product_id = p.id AND s.is_sold = 0) AS stock_cnt FROM products p WHERE p.id = ? LIMIT 1");
            $st->execute([$pid]);
            $pr = $st->fetch();
            if ($pr) {
                $txt = "🛍 <b>{$pr['title']}</b>\n💰 قیمت: <code>" . sfmt((int) $pr['price_toman']) . "</code>\n🔐 موجودی آماده در انبار: <b>{$pr['stock_cnt']} عدد</b>";
                $kb = [
                    'inline_keyboard' => [
                        [['text' => '➕ شارژ انبار اکانت (ایمیل / پسورد / 2FA)', 'callback_data' => "sa_stock_add_{$pid}", 'style' => 'success']],
                        [['text' => '💰 تغییر قیمت محصول', 'callback_data' => "sa_prod_price_{$pid}", 'style' => 'primary']],
                        [['text' => '🗑 حذف محصول', 'callback_data' => "sa_prod_del_{$pid}", 'style' => 'danger']],
                        [['text' => '🔙 لیست محصولات', 'callback_data' => 'sa_prods']],
                    ],
                ];
                stg_edit($chatId, $msgId, $txt, $kb);
            }
            exit('OK');
        }

        if (preg_match('/^sa_stock_add_(\d+)$/', $cbData, $m)) {
            $pid = (int) $m[1];
            s_set_step($fromId, 'sa_await_stock', ['pid' => $pid]);
            stg_edit(
                $chatId,
                $msgId,
                "🔐 <b>شارژ انبار اکانت (تکی یا دسته‌ای)</b>\n\n"
                . "هر اکانت را در <b>یک خط</b> با فرمت زیر ارسال کنید (می‌توانید ۵۰ اکانت را همزمان بفرستید):\n\n"
                . "<code>email@gmail.com | password123 | 2FA_CODE</code>\n"
                . "یا با دو نقطه:\n"
                . "<code>email@gmail.com:password123:2FA_CODE</code>\n\n"
                . "💡 اگر محصول کد لایسنس یا گیفت‌کارت تک‌خطی است، کافی است هر کد را در یک خط بفرستید.",
                ['inline_keyboard' => [[['text' => '❌ انصراف', 'callback_data' => "sa_prod_view_{$pid}", 'style' => 'danger']]]]
            );
            exit('OK');
        }

        if (preg_match('/^sa_prod_price_(\d+)$/', $cbData, $m)) {
            s_set_step($fromId, 'sa_await_prod_price', ['pid' => (int) $m[1]]);
            stg_edit($chatId, $msgId, '💰 قیمت جدید محصول را به تومان ارسال کنید:', ['inline_keyboard' => [[['text' => '❌ انصراف', 'callback_data' => 'sa_prod_view_' . $m[1], 'style' => 'danger']]]]);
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
            $rows = [
                [
                    ['text' => '➕ افزودن دکمه متنی', 'callback_data' => 'sa_cbtn_add_text', 'style' => 'success'],
                    ['text' => '🔗 افزودن دکمه لینکی', 'callback_data' => 'sa_cbtn_add_url', 'style' => 'primary'],
                ],
            ];
            foreach ($btns as $b) {
                $rows[] = [['text' => "🗑 حذف دکمه «{$b['title']}»", 'callback_data' => 'sa_cbtn_del_' . $b['id'], 'style' => 'danger']];
            }
            $rows[] = [['text' => '🔙 پنل مدیریت', 'callback_data' => 'sa_panel']];
            stg_edit($chatId, $msgId, "🎨 <b>استودیو دکمه‌های دلخواه فروشگاه</b>\nهر دکمه‌ای اضافه کنید مستقیماً در صفحه اصلی ربات شما ظاهر می‌شود:", ['inline_keyboard' => $rows]);
            exit('OK');
        }

        if ($cbData === 'sa_cbtn_add_text' || $cbData === 'sa_cbtn_add_url') {
            $type = $cbData === 'sa_cbtn_add_url' ? 'url' : 'text';
            s_set_step($fromId, 'sa_await_cbtn', ['type' => $type]);
            $guide = $type === 'url'
                ? "🔗 خط اول <b>عنوان دکمه</b> و خط دوم <b>لینک (https://...)</b> را بفرستید:"
                : "📝 خط اول <b>عنوان دکمه</b> و از خط دوم به بعد <b>متن پاسخ دکمه</b> را بفرستید:";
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
            $rows  = [[['text' => '➕ ساخت کد تخفیف جدید', 'callback_data' => 'sa_disc_add', 'style' => 'success']]];
            foreach ($codes as $d) {
                $rows[] = [['text' => "🗑 {$d['code']} ({$d['percent']}% | {$d['used_count']}/{$d['max_uses']})", 'callback_data' => 'sa_disc_del_' . $d['id'], 'style' => 'danger']];
            }
            $rows[] = [['text' => '🔙 پنل مدیریت', 'callback_data' => 'sa_panel']];
            stg_edit($chatId, $msgId, '🏷 <b>مدیریت کدهای تخفیف</b>', ['inline_keyboard' => $rows]);
            exit('OK');
        }

        if ($cbData === 'sa_disc_add') {
            s_set_step($fromId, 'sa_await_disc');
            stg_edit($chatId, $msgId, "🏷 کد تخفیف، درصد تخفیف و سقف تعداد استفاده را با فاصله بفرستید:\nمثال: <code>OFF20 20 50</code>", ['inline_keyboard' => [[['text' => '❌ انصراف', 'callback_data' => 'sa_discounts', 'style' => 'danger']]]]);
            exit('OK');
        }

        if (preg_match('/^sa_disc_del_(\d+)$/', $cbData, $m)) {
            sdb()->prepare('DELETE FROM discount_codes WHERE id = ?')->execute([(int) $m[1]]);
            $p = shop_admin_panel('🗑 کد تخفیف حذف شد.');
            stg_edit($chatId, $msgId, $p['text'], $p['kb']);
            exit('OK');
        }

        // Manual receipt approve/reject with atomic double-approval guard
        if (preg_match('/^sa_inv_(ok|no)_(\d+)$/', $cbData, $m)) {
            $action = $m[1];
            $invId  = (int) $m[2];
            $st = sdb()->prepare('SELECT * FROM invoices WHERE id = ? LIMIT 1');
            $st->execute([$invId]);
            $inv = $st->fetch();
            if (!$inv || !in_array($inv['status'], ['pending', 'waiting_admin'], true)) {
                stg_edit_caption($chatId, $msgId, '✅ این رسید قبلاً پردازش شده است.', ['inline_keyboard' => [[['text' => '✅ قبلاً تایید/پردازش شده', 'callback_data' => 's_noop_paid', 'style' => 'success']]]]);
                exit('OK');
            }
            if ($action === 'no') {
                sdb()->prepare("UPDATE invoices SET status = 'rejected' WHERE id = ?")->execute([$invId]);
                stg_send((int) $inv['user_id'], "❌ فیش فاکتور <code>{$inv['order_code']}</code> رد شد.", ['inline_keyboard' => [[['text' => '🏠 صفحه اصلی', 'callback_data' => 's_home']]]]);
                stg_edit_caption($chatId, $msgId, "❌ فیش <code>{$inv['order_code']}</code> رد شد.", ['inline_keyboard' => [[['text' => '❌ رد شده', 'callback_data' => 's_noop_paid', 'style' => 'danger']]]]);
                exit('OK');
            }

            $upd = sdb()->prepare("UPDATE invoices SET status = 'paid', paid_at = NOW(), note = 'تایید دستی ادمین' WHERE id = ? AND status IN ('pending','waiting_admin')");
            $upd->execute([$invId]);
            if ($upd->rowCount() === 0) {
                exit('OK');
            }
            $custId = (int) $inv['user_id'];
            $amt    = (int) $inv['base_amount'];
            if (!empty($inv['product_id'])) {
                $ps = sdb()->prepare('SELECT * FROM products WHERE id = ? LIMIT 1');
                $ps->execute([(int) $inv['product_id']]);
                $prod = $ps->fetch();
                if ($prod) {
                    s_deliver_product($custId, $prod, $amt, (string) $inv['order_code']);
                }
            } else {
                sdb()->prepare('UPDATE users SET balance = balance + ? WHERE id = ?')->execute([$amt, $custId]);
                stg_send($custId, "✅ کیف پول شما به مبلغ <code>" . sfmt($amt) . "</code> شارژ شد!", ['inline_keyboard' => [[['text' => '🏠 صفحه اصلی', 'callback_data' => 's_home']]]]);
            }
            stg_edit_caption($chatId, $msgId, "✅ رسید <code>{$inv['order_code']}</code> تایید و تحویل/شارژ انجام شد.", ['inline_keyboard' => [[['text' => '✅ این رسید تایید شده است', 'callback_data' => 's_noop_paid', 'style' => 'success']]]]);
            exit('OK');
        }
    }

    exit('OK');
}

// ─────────────────────────────────────────────────────────────
// Message / Step Router
// ─────────────────────────────────────────────────────────────
if ($text === '/start' || $text === '/cancel') {
    s_set_step($fromId, 'none');
    $v = shop_home_view($user, $isAdmin);
    stg_send($chatId, $v['text'], $v['kb']);
    exit('OK');
}

$step     = (string) ($user['step'] ?? 'none');
$stepData = $user['step_data'] ? (json_decode((string) $user['step_data'], true) ?: []) : [];

if ($step === 's_await_chg_amt') {
    s_set_step($fromId, 'none');
    $amt = s_parse_int($text);
    if ($amt < 10000) {
        stg_send($chatId, '❌ حداقل مبلغ شارژ ۱۰,۰۰۰ تومان است.', ['inline_keyboard' => [[['text' => '🏠 صفحه اصلی', 'callback_data' => 's_home']]]]);
    } else {
        shop_create_invoice($chatId, $fromId, $amt, null, null);
    }
    exit('OK');
}

if ($step === 's_await_disc') {
    $pid = (int) ($stepData['pid'] ?? 0);
    s_set_step($fromId, 'none');
    $code = strtoupper(trim($text));
    $ds = sdb()->prepare('SELECT * FROM discount_codes WHERE code = ? AND is_active = 1 AND used_count < max_uses LIMIT 1');
    $ds->execute([$code]);
    $disc = $ds->fetch();
    $ps = sdb()->prepare('SELECT * FROM products WHERE id = ? LIMIT 1');
    $ps->execute([$pid]);
    $prod = $ps->fetch();
    if (!$disc || !$prod) {
        stg_send($chatId, '❌ کد تخفیف نامعتبر یا منقضی شده است.', ['inline_keyboard' => [[['text' => '🔙 بازگشت به محصول', 'callback_data' => "s_prod_{$pid}"]]]]);
        exit('OK');
    }
    $final = max(1000, (int) round(((int) $prod['price_toman']) * (100 - (int) $disc['percent']) / 100));
    stg_send($chatId, "✅ کد تخفیف <b>{$disc['percent']}%</b> اعمال شد! مبلغ نهایی: <code>" . sfmt($final) . "</code>");
    shop_create_invoice($chatId, $fromId, $final, $pid, $code);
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
    stg_send($chatId, '✅ فیش شما برای مدیر فروشگاه ارسال شد. پس از تایید، سفارش تحویل داده می‌شود.', ['inline_keyboard' => [[['text' => '🏠 صفحه اصلی', 'callback_data' => 's_home']]]]);
    if ($inv) {
        stg('sendPhoto', [
            'chat_id'      => (int) $adminnumber,
            'photo'        => $fid,
            'caption'      => "📸 <b>فیش جدید فروشگاه</b>\n👤 مشتری: <code>{$fromId}</code>\n💰 مبلغ: <code>" . sfmt((int) $inv['base_amount']) . "</code>\n🧾 کد: <code>{$inv['order_code']}</code>",
            'parse_mode'   => 'HTML',
            'reply_markup' => json_encode([
                'inline_keyboard' => [[
                    ['text' => '✅ تایید و تحویل', 'callback_data' => "sa_inv_ok_{$invId}", 'style' => 'success'],
                    ['text' => '❌ رد فیش', 'callback_data' => "sa_inv_no_{$invId}", 'style' => 'danger'],
                ]],
            ], JSON_UNESCAPED_UNICODE),
        ]);
    }
    exit('OK');
}

// Store Admin Steps
if ($isAdmin) {
    if ($step === 'sa_await_card') {
        s_set_step($fromId, 'none');
        $lines = array_values(array_filter(array_map('trim', explode("\n", $text))));
        if (!empty($lines[0])) {
            s_set('card_number', s_norm_digits($lines[0]));
            s_set('card_holder', $lines[1] ?? '');
            $p = shop_admin_panel('✅ شماره کارت فروشگاه ثبت شد.');
        } else {
            $p = shop_admin_panel('❌ فرمت نامعتبر است.');
        }
        stg_send($chatId, $p['text'], $p['kb']);
        exit('OK');
    }

    if ($step === 'sa_await_welcome') {
        s_set_step($fromId, 'none');
        $lines = explode("\n", $text, 2);
        s_set('shop_name', trim($lines[0]));
        if (!empty($lines[1])) {
            s_set('welcome_text', trim($lines[1]));
        }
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

    if ($step === 'sa_await_prod') {
        $catId = (int) ($stepData['cat_id'] ?? 0);
        s_set_step($fromId, 'none');
        $lines = array_values(array_filter(array_map('trim', explode("\n", $text))));
        if (count($lines) < 2) {
            $p = shop_admin_panel('❌ حداقل ۲ خط (نام محصول و قیمت به تومان) ارسال کنید.');
        } else {
            $title = $lines[0];
            $price = s_parse_int($lines[1]);
            $desc  = implode("\n", array_slice($lines, 2));
            sdb()->prepare('INSERT INTO products (category_id, title, price_toman, description) VALUES (?, ?, ?, ?)')
                ->execute([$catId, $title, $price, $desc]);
            $newPid = (int) sdb()->lastInsertId();
            stg_send(
                $chatId,
                "✅ محصول <b>" . sh($title) . "</b> به قیمت <code>" . sfmt($price) . "</code> اضافه شد!\nحالا اکانت‌های انبار (ایمیل / پسورد / 2FA) را شارژ کنید 👇",
                [
                    'inline_keyboard' => [
                        [['text' => '➕ شارژ انبار اکانت این محصول', 'callback_data' => "sa_stock_add_{$newPid}", 'style' => 'success']],
                        [['text' => '👑 پنل مدیریت فروشگاه', 'callback_data' => 'sa_panel']],
                    ],
                ]
            );
            exit('OK');
        }
        stg_send($chatId, $p['text'], $p['kb']);
        exit('OK');
    }

    if ($step === 'sa_await_stock') {
        $pid = (int) ($stepData['pid'] ?? 0);
        s_set_step($fromId, 'none');
        $lines = array_values(array_filter(array_map('trim', explode("\n", $text))));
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
        $p = shop_admin_panel("✅ تعداد <b>{$added} اکانت/آیتم</b> با موفقیت به انبار محصول اضافه شد!");
        stg_send($chatId, $p['text'], $p['kb']);
        exit('OK');
    }

    if ($step === 'sa_await_prod_price') {
        $pid = (int) ($stepData['pid'] ?? 0);
        s_set_step($fromId, 'none');
        $pr = s_parse_int($text);
        if ($pr > 0) {
            sdb()->prepare('UPDATE products SET price_toman = ? WHERE id = ?')->execute([$pr, $pid]);
            $p = shop_admin_panel('✅ قیمت محصول به <code>' . sfmt($pr) . '</code> تغییر یافت.');
        } else {
            $p = shop_admin_panel('❌ قیمت نامعتبر است.');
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
            if ($type === 'url' && !preg_match('#^https?://#i', $body)) {
                $body = 'https://' . ltrim($body, '/');
            }
            sdb()->prepare('INSERT INTO custom_buttons (title, btn_type, content, style) VALUES (?, ?, ?, ?)')
                ->execute([$title, $type, $body, 'primary']);
            $p = shop_admin_panel('✅ دکمه سفارشی «' . sh($title) . '» به صفحه اصلی فروشگاه اضافه شد!');
        } else {
            $p = shop_admin_panel('❌ خط اول عنوان و خط دوم محتوا/لینک را بفرستید.');
        }
        stg_send($chatId, $p['text'], $p['kb']);
        exit('OK');
    }

    if ($step === 'sa_await_disc') {
        s_set_step($fromId, 'none');
        $parts = preg_split('/\s+/', trim(s_norm_digits($text)));
        if (count($parts) >= 2) {
            $code = strtoupper((string) $parts[0]);
            $pct  = min(99, max(1, (int) $parts[1]));
            $max  = max(1, (int) ($parts[2] ?? 100));
            sdb()->prepare('INSERT INTO discount_codes (code, percent, max_uses) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE percent = VALUES(percent), max_uses = VALUES(max_uses)')
                ->execute([$code, $pct, $max]);
            $p = shop_admin_panel("✅ کد تخفیف <code>{$code}</code> ({$pct}%) ساخته شد.");
        } else {
            $p = shop_admin_panel('❌ فرمت نامعتبر است.');
        }
        stg_send($chatId, $p['text'], $p['kb']);
        exit('OK');
    }

    if ($step === 'sa_await_bc') {
        s_set_step($fromId, 'none');
        $uids = sdb()->query('SELECT id FROM users WHERE is_banned = 0')->fetchAll(PDO::FETCH_COLUMN);
        $ok = 0;
        foreach ($uids as $uid) {
            $r = stg_send((int) $uid, "📢 <b>اطلاعیه فروشگاه:</b>\n\n" . sh($text));
            if (!empty($r['ok'])) {
                $ok++;
            }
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
            s_user_ensure($tid);
            sdb()->prepare('UPDATE users SET balance = GREATEST(0, balance + ?) WHERE id = ?')->execute([$amt, $tid]);
            $p = shop_admin_panel("✅ کیف پول کاربر <code>{$tid}</code> به مبلغ <code>" . sfmt($amt) . "</code> تغییر یافت.");
        } else {
            $p = shop_admin_panel('❌ فرمت صحیح: <code>USER_ID AMOUNT</code>');
        }
        stg_send($chatId, $p['text'], $p['kb']);
        exit('OK');
    }
}

$v = shop_home_view($user, $isAdmin);
stg_send($chatId, $v['text'], $v['kb']);
