<?php
/**
 * KhashiBuilder — Master Bot Bank SMS Auto-Verification Webhook
 * Receives bank deposit SMS for the platform owner's bank card and automatically
 * credits user wallets for matching card-to-card invoices.
 */

declare(strict_types=1);

date_default_timezone_set('Asia/Tehran');
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../src/db.php';
require_once __DIR__ . '/../src/telegram.php';
require_once __DIR__ . '/../src/helpers.php';

function masterSmsJson(int $code, array $payload): void
{
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

$enabled        = setting_get('sms_autoverify_enabled', '1') === '1';
$expectedSecret = trim(setting_get('sms_webhook_secret', ''));
$providedSecret = (string) ($_GET['secret'] ?? ($_SERVER['HTTP_X_WEBHOOK_SECRET'] ?? ''));

if ($expectedSecret === '' || $providedSecret === '' || !hash_equals($expectedSecret, $providedSecret)) {
    masterSmsJson(403, ['ok' => false, 'error' => 'Invalid or missing secret']);
}

if (!$enabled) {
    masterSmsJson(200, ['ok' => false, 'status' => 'disabled']);
}

$rawBody  = file_get_contents('php://input') ?: '';
$jsonBody = json_decode($rawBody, true);
$smsText  = '';
$fields   = ['text', 'message', 'msg', 'body', 'content', 'sms', 'key'];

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
    masterSmsJson(400, ['ok' => false, 'error' => 'Empty SMS text']);
}

$parsed = parse_bank_sms_deposits($smsText);
if (!$parsed['is_deposit'] || empty($parsed['amounts'])) {
    masterSmsJson(200, ['ok' => true, 'matched' => false, 'reason' => $parsed['reason']]);
}

$stmt = db()->prepare(
    "SELECT * FROM wallet_invoices
     WHERE status IN ('pending', 'waiting_admin')
       AND expires_at >= DATE_SUB(NOW(), INTERVAL 2 MINUTE)
     ORDER BY id DESC"
);
$stmt->execute();
$openInvoices = $stmt->fetchAll();

$matched = null;
$unit    = '';
foreach ($openInvoices as $inv) {
    $toman = (int) $inv['unique_amount'];
    $rial  = $toman * 10;
    if (in_array($rial, $parsed['amounts'], true)) {
        $matched = $inv;
        $unit    = 'ریال';
        break;
    }
    if (in_array($toman, $parsed['amounts'], true)) {
        $matched = $inv;
        $unit    = 'تومان';
        break;
    }
}

if (!$matched) {
    masterSmsJson(200, ['ok' => true, 'matched' => false, 'amounts' => $parsed['amounts']]);
}

$intentNote = trim((string) ($matched['note'] ?? ''));

$upd = db()->prepare(
    "UPDATE wallet_invoices
     SET status = 'paid', paid_at = NOW(), note = ?
     WHERE id = ? AND status IN ('pending', 'waiting_admin')"
);
$upd->execute(["تایید خودکار با پیامک بانک ({$unit})", (int) $matched['id']]);

if ($upd->rowCount() === 0) {
    masterSmsJson(200, ['ok' => true, 'matched' => false, 'reason' => 'Already processed']);
}

$creditAmount = (int) $matched['base_amount'];
$newBalance   = wallet_credit(
    (int) $matched['user_id'],
    $creditAmount,
    'charge_sms',
    "شارژ خودکار کیف پول — فاکتور {$matched['order_code']}"
);

// Build contextual redirect button based on what the user was trying to buy
$redirectRows = [];
$extraHint    = '';
if ($intentNote === 'intent:create_bot') {
    $extraHint = "\n\n👇 حالا می‌توانید مستقیم به بخش <b>ساخت ربات جدید</b> بروید:";
    $redirectRows[] = [['text' => '🤖 ادامه ساخت ربات جدید (ارسال توکن)', 'callback_data' => 'start_create_bot', 'style' => 'primary']];
} elseif (preg_match('/^intent:quota:(\d+):(\d+)$/', $intentNote, $im)) {
    $bId = (int) $im[1];
    $pId = (int) $im[2];
    $extraHint = "\n\n👇 حالا روی دکمه زیر بزنید تا بسته تایید خودکار فوری فعال شود:";
    $redirectRows[] = [['text' => '✅ فعال‌سازی فوری بسته تایید خودکار', 'callback_data' => "buy_quota_{$bId}_{$pId}", 'style' => 'success']];
    $redirectRows[] = [['text' => '📦 مشاهده همه بسته‌های این ربات', 'callback_data' => "bot_quota_{$bId}", 'style' => 'primary']];
} elseif (preg_match('/^intent:renew:(\d+)$/', $intentNote, $im)) {
    $bId = (int) $im[1];
    $extraHint = "\n\n👇 حالا روی دکمه زیر بزنید تا اشتراک ربات شما فوری تمدید شود:";
    $redirectRows[] = [['text' => '🔄 تمدید فوری اشتراک ربات', 'callback_data' => "bot_renew_{$bId}", 'style' => 'success']];
} else {
    $redirectRows[] = [
        ['text' => '🤖 ساخت ربات جدید', 'callback_data' => 'start_create_bot', 'style' => 'primary'],
        ['text' => '📱 ربات‌های من', 'callback_data' => 'my_bots', 'style' => 'primary'],
    ];
}
$redirectRows[] = [['text' => '🏠 صفحه اصلی', 'callback_data' => 'back_home']];

tg_send(
    (int) $matched['user_id'],
    "✅ <b>پرداخت شما با موفقیت تایید و کیف پول شارژ شد!</b>\n\n"
    . "💰 مبلغ شارژ: <code>" . fmt_toman($creditAmount) . "</code>\n"
    . "💳 موجودی جدید: <code>" . fmt_toman($newBalance) . "</code>\n"
    . "🧾 کد فاکتور: <code>{$matched['order_code']}</code>\n"
    . "🔐 روش تایید: <b>پیامک خودکار بانک</b>"
    . $extraHint,
    ['inline_keyboard' => $redirectRows]
);

if (SUPER_ADMIN_ID > 0) {
    tg_send(
        SUPER_ADMIN_ID,
        "💵 <b>شارژ خودکار کیف پول در ربات‌ساز</b>\n\n"
        . "👤 کاربر: <code>{$matched['user_id']}</code>\n"
        . "💰 مبلغ واریزی: <code>" . fmt_toman((int) $matched['unique_amount']) . "</code> ({$unit})\n"
        . "💳 مبلغ شارژشده: <code>" . fmt_toman($creditAmount) . "</code>\n"
        . "🧾 کد فاکتور: <code>{$matched['order_code']}</code>"
    );
}

masterSmsJson(200, [
    'ok'         => true,
    'matched'    => true,
    'order_code' => $matched['order_code'],
    'credited'   => $creditAmount,
]);
