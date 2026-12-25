<?php
/**
 * KhashiBuilder — Quota-Enforced Bank SMS Auto-Verification Webhook (Injected into Child Bots)
 *
 * Wraps KashiBot's SMS auto-verification with Master Builder quota enforcement:
 * - Verifies child bot subscription is active & not expired
 * - Atomically deducts the matched invoice amount from child_bots.quota_remaining
 * - If quota is insufficient: does NOT auto-confirm (manual receipt approval stays active!)
 *   and immediately notifies the child bot owner via the Master Builder Bot.
 */

declare(strict_types=1);

date_default_timezone_set('Asia/Tehran');
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../panels.php';
require_once __DIR__ . '/../function.php';
require_once __DIR__ . '/../jdf.php';
require_once __DIR__ . '/../builder_bridge.php';

function kbChildSmsJson(int $code, array $payload): void
{
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

function kbMasterPdo(): PDO
{
    static $mpdo = null;
    if ($mpdo instanceof PDO) {
        return $mpdo;
    }
    $dsn = sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', BUILDER_MASTER_DB_HOST, BUILDER_MASTER_DB_NAME);
    $mpdo = new PDO($dsn, BUILDER_MASTER_DB_USER, BUILDER_MASTER_DB_PASS, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
    $mpdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci");
    return $mpdo;
}

function kbMasterNotifyOwner(int $ownerId, string $text, ?array $replyMarkup = null): void
{
    $url = 'https://api.telegram.org/bot' . BUILDER_MASTER_BOT_TOKEN . '/sendMessage';
    $payload = [
        'chat_id'                  => $ownerId,
        'text'                     => $text,
        'parse_mode'               => 'HTML',
        'disable_web_page_preview' => true,
    ];
    if ($replyMarkup !== null) {
        $payload['reply_markup'] = json_encode($replyMarkup, JSON_UNESCAPED_UNICODE);
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_TIMEOUT        => 8,
    ]);
    @curl_exec($ch);
    curl_close($ch);
}

function kbNormalizeDigits(string $str): string
{
    $persian = ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'];
    $arabic  = ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'];
    $latin   = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'];
    return str_replace($arabic, $latin, str_replace($persian, $latin, $str));
}

function kbParseBankSmsDeposits(string $rawSms): array
{
    $text = kbNormalizeDigits($rawSms);
    $depositKeywords = ['واریز', 'انتقال به', 'دریافت', 'بستانکار', 'شبا', 'پایا', 'ساتنا', 'افزایش موجودی', 'واریز شد', 'واریزی', 'نشست', 'به حساب شما', 'پل'];
    $debitKeywords   = ['برداشت', 'خرید', 'کسر', 'بدهکار', 'انتقال از', 'پرداخت قبض', 'کارمزد'];

    $hasDeposit = false;
    foreach ($depositKeywords as $kw) {
        if (mb_stripos($text, $kw) !== false) {
            $hasDeposit = true;
            break;
        }
    }
    if (!$hasDeposit && preg_match('/\+\s*[0-9][0-9,٬\.]{3,}/u', $text)) {
        $hasDeposit = true;
    }
    if (!$hasDeposit) {
        return ['is_deposit' => false, 'amounts' => [], 'reason' => 'کلمه واریز در پیامک یافت نشد'];
    }
    foreach ($debitKeywords as $dk) {
        if (
            mb_stripos($text, $dk) !== false
            && mb_stripos($text, 'واریز') === false
            && mb_stripos($text, 'انتقال به') === false
            && mb_stripos($text, 'بستانکار') === false
        ) {
            return ['is_deposit' => false, 'amounts' => [], 'reason' => 'پیامک برداشت/خرید شناسایی شد'];
        }
    }

    $cleaned = preg_replace('/(مانده|موجودی|موجودي)[^\r\n]{0,40}/iu', ' ', $text);
    preg_match_all('/(?<![0-9])[0-9]{1,3}(?:[,٬][0-9]{3})+(?![0-9])|(?<![0-9])[0-9]{4,12}(?![0-9])/u', $cleaned, $matches);
    $candidates = [];
    foreach (($matches[0] ?? []) as $numStr) {
        $digits = preg_replace('/[^0-9]/', '', $numStr);
        if ($digits === '' || strlen($digits) > 12) {
            continue;
        }
        $val = (int) $digits;
        if ($val >= 1000) {
            $candidates[] = $val;
        }
    }

    return [
        'is_deposit' => true,
        'amounts'    => array_values(array_unique($candidates)),
        'reason'     => 'ok',
    ];
}

// 1. Verify webhook secret & enabled flag in child bot
$enabled = config_get('setting', 'sms_autoverify_enabled') === '1';
$expectedSecret = trim((string) (config_get('setting', 'sms_webhook_secret') ?? ''));

$providedSecret = (string) ($_GET['secret'] ?? '');
if ($providedSecret === '' && !empty($_SERVER['HTTP_X_WEBHOOK_SECRET'])) {
    $providedSecret = (string) $_SERVER['HTTP_X_WEBHOOK_SECRET'];
}

if ($expectedSecret === '' || $providedSecret === '' || !hash_equals($expectedSecret, $providedSecret)) {
    kbChildSmsJson(403, ['ok' => false, 'error' => 'Invalid or missing webhook secret']);
}

if (!$enabled) {
    kbChildSmsJson(200, ['ok' => false, 'status' => 'disabled', 'message' => 'SMS auto-verify is turned off']);
}

// 2. Read SMS payload
$rawBody = file_get_contents('php://input') ?: '';
$jsonBody = json_decode($rawBody, true);
$smsText = '';
$fields = ['text', 'message', 'msg', 'body', 'content', 'sms', 'key'];
if (is_array($jsonBody)) {
    foreach ($fields as $f) {
        if (!empty($jsonBody[$f]) && is_string($jsonBody[$f])) {
            $smsText = $jsonBody[$f];
            break;
        }
    }
}
if ($smsText === '') {
    foreach ($fields as $f) {
        if (!empty($_POST[$f]) && is_string($_POST[$f])) {
            $smsText = $_POST[$f];
            break;
        }
        if (!empty($_GET[$f]) && is_string($_GET[$f])) {
            $smsText = $_GET[$f];
            break;
        }
    }
}
if ($smsText === '' && trim($rawBody) !== '') {
    $smsText = trim($rawBody);
}
$smsText = trim($smsText);
if ($smsText === '') {
    kbChildSmsJson(400, ['ok' => false, 'error' => 'Empty SMS text']);
}

// 3. Parse bank deposit amounts
$parsed = kbParseBankSmsDeposits($smsText);
$nowStr = date('Y-m-d H:i:s');

if (!$parsed['is_deposit'] || empty($parsed['amounts'])) {
    config_set('setting', 'sms_webhook_last_log', json_encode([
        'time'   => $nowStr,
        'status' => 'ignored',
        'detail' => $parsed['reason'] ?: 'مبلغ واریزی یافت نشد',
    ], JSON_UNESCAPED_UNICODE));
    kbChildSmsJson(200, ['ok' => true, 'matched' => false, 'reason' => $parsed['reason']]);
}

// 4. Match against open card-to-card invoices in child bot
$expireMin = max(1, (int) (config_get('setting', 'sms_invoice_expire_min') ?: 15));
$cutoff = date('Y/m/d H:i:s', time() - (($expireMin * 60) + 120));
$stmt = $pdo->prepare(
    "SELECT * FROM payment_report
     WHERE payment_Status IN ('Unpaid', 'waiting')
       AND Payment_Method = 'cart to cart'
       AND bottype IS NULL
       AND time >= ?
     ORDER BY id DESC"
);
$stmt->execute([$cutoff]);
$openInvoices = $stmt->fetchAll(PDO::FETCH_ASSOC);

$matchedInvoice = null;
$matchedUnit = '';
foreach ($openInvoices as $inv) {
    $priceToman = (int) $inv['price'];
    $priceRial  = $priceToman * 10;
    if (in_array($priceRial, $parsed['amounts'], true)) {
        $matchedInvoice = $inv;
        $matchedUnit = 'ریال';
        break;
    }
    if (in_array($priceToman, $parsed['amounts'], true)) {
        $matchedInvoice = $inv;
        $matchedUnit = 'تومان';
        break;
    }
}

if (!$matchedInvoice) {
    config_set('setting', 'sms_webhook_last_log', json_encode([
        'time'   => $nowStr,
        'status' => 'no_match',
        'detail' => 'مبالغ پیامک: ' . implode(', ', array_slice($parsed['amounts'], 0, 3)),
    ], JSON_UNESCAPED_UNICODE));
    kbChildSmsJson(200, ['ok' => true, 'matched' => false, 'amounts' => $parsed['amounts']]);
}

$orderId    = (string) $matchedInvoice['id_order'];
$priceToman = (int) $matchedInvoice['price'];

// 5. Master Builder Quota & Subscription Check (Atomic Deduction)
$masterPdo = kbMasterPdo();
$botRowStmt = $masterPdo->prepare('SELECT * FROM child_bots WHERE id = ? LIMIT 1');
$botRowStmt->execute([BUILDER_CHILD_BOT_ID]);
$botRow = $botRowStmt->fetch();

if (!$botRow || $botRow['status'] !== 'active' || strtotime((string) $botRow['expires_at']) <= time()) {
    if ($botRow) {
        $masterPdo->prepare(
            "INSERT INTO quota_logs (child_bot_id, owner_id, event_type, amount_toman, quota_after, order_id, note)
             VALUES (?, ?, 'blocked_expired', ?, ?, ?, 'اشتراک ماهانه ربات منقضی/معلق است')"
        )->execute([BUILDER_CHILD_BOT_ID, (int) $botRow['owner_id'], $priceToman, (int) $botRow['quota_remaining'], $orderId]);
    }
    kbChildSmsJson(200, ['ok' => false, 'matched' => true, 'blocked' => 'subscription_inactive']);
}

$deductStmt = $masterPdo->prepare(
    "UPDATE child_bots
     SET quota_remaining = quota_remaining - ?,
         quota_used_total = quota_used_total + ?,
         auto_verify_count = auto_verify_count + 1,
         last_auto_verify_at = NOW()
     WHERE id = ?
       AND status = 'active'
       AND expires_at > NOW()
       AND quota_remaining >= ?"
);
$deductStmt->execute([$priceToman, $priceToman, BUILDER_CHILD_BOT_ID, $priceToman]);

if ($deductStmt->rowCount() === 0) {
    // Insufficient quota -> leave invoice open for manual approval & alert owner!
    $remQuota = (int) $botRow['quota_remaining'];
    $masterPdo->prepare(
        "INSERT INTO quota_logs (child_bot_id, owner_id, event_type, amount_toman, quota_after, order_id, note)
         VALUES (?, ?, 'blocked_no_quota', ?, ?, ?, 'سقف تایید خودکار کافی نیست')"
    )->execute([BUILDER_CHILD_BOT_ID, (int) $botRow['owner_id'], $priceToman, $remQuota, $orderId]);

    config_set('setting', 'sms_webhook_last_log', json_encode([
        'time'   => $nowStr,
        'status' => 'quota_exceeded',
        'detail' => "سقف تایید خودکار کافی نیست (فاکتور {$orderId} به مبلغ " . number_format($priceToman) . " تومان)",
    ], JSON_UNESCAPED_UNICODE));

    // Rate-limit owner alert to once every 3 minutes to avoid spam
    $lastAlertTs = !empty($botRow['last_quota_alert_at']) ? strtotime((string) $botRow['last_quota_alert_at']) : 0;
    if ((time() - $lastAlertTs) >= 180) {
        $masterPdo->prepare('UPDATE child_bots SET last_quota_alert_at = NOW() WHERE id = ?')->execute([BUILDER_CHILD_BOT_ID]);
        $fmtInv = number_format($priceToman);
        $fmtRem = number_format($remQuota);
        $botUser = htmlspecialchars((string) $botRow['bot_username'], ENT_QUOTES, 'UTF-8');
        $alertText = "⚠️ <b>تایید خودکار پیامک متوقف شد!</b>\n\n"
            . "موجودی کیف پول/سقف ربات‌ساز برای تایید خودکار ربات <b>@{$botUser}</b> کافی نیست، برای فعال‌سازی مجدد شارژ کنید.\n\n"
            . "🧾 مبلغ فاکتور در انتظار: <code>{$fmtInv}</code> تومان\n"
            . "📊 سقف باقی‌مانده فعلی: <code>{$fmtRem}</code> تومان\n\n"
            . "ℹ️ <i>تایید دستی فیش در ربات شما همچنان فعال است و فروش شما متوقف نشده است.</i>";
        $kb = [
            'inline_keyboard' => [
                [['text' => '📦 خرید بسته سقف تایید خودکار', 'callback_data' => 'bot_quota_' . BUILDER_CHILD_BOT_ID]],
                [['text' => '💳 شارژ کیف پول', 'callback_data' => 'wallet_charge']],
            ],
        ];
        kbMasterNotifyOwner((int) $botRow['owner_id'], $alertText, $kb);
    }

    kbChildSmsJson(200, [
        'ok'              => false,
        'matched'         => true,
        'blocked'         => 'insufficient_quota',
        'quota_remaining' => $remQuota,
        'required_toman'  => $priceToman,
    ]);
}

// 6. Atomically mark child invoice as paid; if already processed, refund quota!
$stmtPaid = $pdo->prepare(
    "UPDATE payment_report
     SET payment_Status = 'paid', dec_not_confirmed = ?
     WHERE id_order = ? AND payment_Status IN ('Unpaid', 'waiting')"
);
$stmtPaid->execute(['تایید خودکار با پیامک بانک (خشی بوت)', $orderId]);
clearSelectCache('payment_report');

if ($stmtPaid->rowCount() === 0) {
    // Race condition: refund quota immediately
    $masterPdo->prepare(
        "UPDATE child_bots
         SET quota_remaining = quota_remaining + ?,
             quota_used_total = GREATEST(0, quota_used_total - ?),
             auto_verify_count = GREATEST(0, auto_verify_count - 1)
         WHERE id = ?"
    )->execute([$priceToman, $priceToman, BUILDER_CHILD_BOT_ID]);

    $masterPdo->prepare(
        "INSERT INTO quota_logs (child_bot_id, owner_id, event_type, amount_toman, quota_after, order_id, note)
         VALUES (?, ?, 'refund', ?, ?, ?, 'بازگشت سهمیه به دلیل تایید قبلی فاکتور')"
    )->execute([BUILDER_CHILD_BOT_ID, (int) $botRow['owner_id'], $priceToman, (int) $botRow['quota_remaining'], $orderId]);

    kbChildSmsJson(200, ['ok' => true, 'matched' => false, 'reason' => 'Already processed']);
}

$newQuotaRem = max(0, (int) $botRow['quota_remaining'] - $priceToman);
$masterPdo->prepare(
    "INSERT INTO quota_logs (child_bot_id, owner_id, event_type, amount_toman, quota_after, order_id, note)
     VALUES (?, ?, 'deduct', ?, ?, ?, 'کسر بابت تایید خودکار پیامک')"
)->execute([BUILDER_CHILD_BOT_ID, (int) $botRow['owner_id'], -$priceToman, $newQuotaRem, $orderId]);

// 7. Deliver service via KashiBot's DirectPayment()
$ManagePanel = new ManagePanel();
$setting = config_all('setting');
$textbotlang = languagechange();

DirectPayment($orderId, __DIR__ . '/../images.jpg');

// Apply cashback if configured
$priceCashback = config_get('pay', 'chashbackcart');
$Balance_id = select("user", "*", "id", $matchedInvoice['id_user'], "select");
if ($Balance_id && intval($priceCashback) > 0) {
    $cashbackAmt = ($matchedInvoice['price'] * intval($priceCashback)) / 100;
    if ($cashbackAmt > 0) {
        addBalance($Balance_id['id'], $cashbackAmt);
        sendmessage(
            $Balance_id['id'],
            sprintf($textbotlang['users']['Balance']['giftDeposit'], number_format($cashbackAmt)),
            null,
            'HTML'
        );
    }
}

// Notify customer
$fmtPrice = number_format($priceToman);
sendmessage(
    $matchedInvoice['id_user'],
    "✅ <b>پرداخت کارت‌به‌کارت شما با موفقیت تایید شد!</b>\n\n"
    . "💰 مبلغ: <code>{$fmtPrice}</code> تومان\n"
    . "🔐 روش تایید: <b>تایید خودکار پیامک بانک (خشی بوت)</b>\n"
    . "🧾 شماره پیگیری: <code>{$orderId}</code>",
    null,
    'HTML'
);

// Notify report group
$paymentTopic = config_get('topic', 'paymentreport');
if (!empty($setting['Channel_Report'])) {
    $reportPayload = [
        'chat_id'    => $setting['Channel_Report'],
        'text'       => "✅ <b>تایید خودکار واریزی با پیامک بانک</b>\n\n"
            . "👤 کاربر: <code>{$matchedInvoice['id_user']}</code>\n"
            . "💰 مبلغ: <code>{$fmtPrice}</code> تومان (تطبیق بر اساس {$matchedUnit})\n"
            . "🧾 کد فاکتور: <code>{$orderId}</code>",
        'parse_mode' => 'HTML',
    ];
    if (!empty($paymentTopic) && intval($paymentTopic) > 0) {
        $reportPayload['message_thread_id'] = intval($paymentTopic);
    }
    telegram('sendmessage', $reportPayload);
}

config_set('setting', 'sms_webhook_last_log', json_encode([
    'time'   => $nowStr,
    'status' => 'confirmed',
    'detail' => "فاکتور {$orderId} به مبلغ {$fmtPrice} تومان تایید شد",
], JSON_UNESCAPED_UNICODE));

// Low-quota warning to owner (if configured)
$lowWarnStmt = $masterPdo->prepare("SELECT v FROM settings WHERE k = 'low_quota_warn_toman' LIMIT 1");
$lowWarnStmt->execute();
$lowWarn = (int) ($lowWarnStmt->fetchColumn() ?: 200000);
if ($lowWarn > 0 && $newQuotaRem <= $lowWarn && ((int) $botRow['quota_remaining'] > $lowWarn)) {
    $botUser = htmlspecialchars((string) $botRow['bot_username'], ENT_QUOTES, 'UTF-8');
    kbMasterNotifyOwner(
        (int) $botRow['owner_id'],
        "🔔 <b>هشدار کاهش سقف تایید خودکار</b>\n\n"
        . "سقف تایید خودکار ربات <b>@{$botUser}</b> به <code>" . number_format($newQuotaRem) . "</code> تومان رسیده است.\n"
        . "برای جلوگیری از توقف تایید خودکار، بسته جدید تهیه کنید.",
        ['inline_keyboard' => [[['text' => '📦 خرید بسته سقف تایید خودکار', 'callback_data' => 'bot_quota_' . BUILDER_CHILD_BOT_ID]]]]
    );
}

kbChildSmsJson(200, [
    'ok'              => true,
    'matched'         => true,
    'order_id'        => $orderId,
    'amount_toman'    => $priceToman,
    'quota_remaining' => $newQuotaRem,
]);
