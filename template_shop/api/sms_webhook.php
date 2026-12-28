<?php
/**
 * KashiShop — Quota-Enforced Bank SMS Auto-Verification Webhook
 * Checks Master Builder DB quota_remaining atomically before confirming
 * a store customer's invoice (wallet charge or direct product purchase).
 */

declare(strict_types=1);

date_default_timezone_set('Asia/Tehran');
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib.php';
require_once __DIR__ . '/../builder_bridge.php';

function shopSmsJson(int $code, array $payload): void
{
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

function shopMasterPdo(): PDO
{
    static $mp = null;
    if ($mp instanceof PDO) {
        return $mp;
    }
    $dsn = sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', BUILDER_MASTER_DB_HOST, BUILDER_MASTER_DB_NAME);
    $mp = new PDO($dsn, BUILDER_MASTER_DB_USER, BUILDER_MASTER_DB_PASS, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
    $mp->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci");
    return $mp;
}

function shopNotifyMasterOwner(int $ownerId, string $text, ?array $rm = null): void
{
    $p = ['chat_id' => $ownerId, 'text' => $text, 'parse_mode' => 'HTML', 'disable_web_page_preview' => true];
    if ($rm !== null) {
        $p['reply_markup'] = json_encode($rm, JSON_UNESCAPED_UNICODE);
    }
    $ch = curl_init('https://api.telegram.org/bot' . BUILDER_MASTER_BOT_TOKEN . '/sendMessage');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => $p, CURLOPT_TIMEOUT => 8]);
    @curl_exec($ch);
    curl_close($ch);
}

$enabled        = s_get('sms_autoverify_enabled', '1') === '1';
$expectedSecret = trim(s_get('sms_webhook_secret', ''));
$providedSecret = (string) ($_GET['secret'] ?? ($_SERVER['HTTP_X_WEBHOOK_SECRET'] ?? ''));

if ($expectedSecret === '' || $providedSecret === '' || !hash_equals($expectedSecret, $providedSecret)) {
    shopSmsJson(403, ['ok' => false, 'error' => 'Invalid secret']);
}
if (!$enabled) {
    shopSmsJson(200, ['ok' => false, 'status' => 'disabled']);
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
    shopSmsJson(400, ['ok' => false, 'error' => 'Empty SMS']);
}

$parsed = s_parse_bank_sms($smsText);
if (!$parsed['is_deposit'] || empty($parsed['amounts'])) {
    shopSmsJson(200, ['ok' => true, 'matched' => false, 'reason' => $parsed['reason']]);
}

$openInvs = sdb()->query(
    "SELECT * FROM invoices
     WHERE status IN ('pending', 'waiting_admin')
       AND expires_at >= DATE_SUB(NOW(), INTERVAL 2 MINUTE)
     ORDER BY id DESC"
)->fetchAll();

$matched = null;
foreach ($openInvs as $inv) {
    $toman = (int) $inv['unique_amount'];
    $rial  = $toman * 10;
    if (in_array($rial, $parsed['amounts'], true) || in_array($toman, $parsed['amounts'], true)) {
        $matched = $inv;
        break;
    }
}
if (!$matched) {
    shopSmsJson(200, ['ok' => true, 'matched' => false]);
}

$priceToman = (int) $matched['base_amount'];
$orderCode  = (string) $matched['order_code'];

// Master Builder Quota Check & Atomic Deduction
$masterPdo = shopMasterPdo();
$botStmt = $masterPdo->prepare('SELECT * FROM child_bots WHERE id = ? LIMIT 1');
$botStmt->execute([BUILDER_CHILD_BOT_ID]);
$botRow = $botStmt->fetch();

if (!$botRow || $botRow['status'] !== 'active' || strtotime((string) $botRow['expires_at']) <= time()) {
    shopSmsJson(200, ['ok' => false, 'matched' => true, 'blocked' => 'subscription_inactive']);
}

$deduct = $masterPdo->prepare(
    "UPDATE child_bots
     SET quota_remaining = quota_remaining - ?,
         quota_used_total = quota_used_total + ?,
         auto_verify_count = auto_verify_count + 1,
         last_auto_verify_at = NOW()
     WHERE id = ? AND status = 'active' AND expires_at > NOW() AND quota_remaining >= ?"
);
$deduct->execute([$priceToman, $priceToman, BUILDER_CHILD_BOT_ID, $priceToman]);

if ($deduct->rowCount() === 0) {
    $remQuota = (int) $botRow['quota_remaining'];
    $masterPdo->prepare(
        "INSERT INTO quota_logs (child_bot_id, owner_id, event_type, amount_toman, quota_after, order_id, note)
         VALUES (?, ?, 'blocked_no_quota', ?, ?, ?, 'سقف تایید خودکار فروشگاه کافی نیست')"
    )->execute([BUILDER_CHILD_BOT_ID, (int) $botRow['owner_id'], $priceToman, $remQuota, $orderCode]);

    $lastAlert = !empty($botRow['last_quota_alert_at']) ? strtotime((string) $botRow['last_quota_alert_at']) : 0;
    if ((time() - $lastAlert) >= 180) {
        $masterPdo->prepare('UPDATE child_bots SET last_quota_alert_at = NOW() WHERE id = ?')->execute([BUILDER_CHILD_BOT_ID]);
        shopNotifyMasterOwner(
            (int) $botRow['owner_id'],
            "⚠️ <b>تایید خودکار پیامک فروشگاه @{$botRow['bot_username']} متوقف شد!</b>\n\n"
            . "موجودی کیف پول/سقف ربات‌ساز برای تایید خودکار کافی نیست، برای فعال‌سازی مجدد شارژ کنید.\n"
            . "🧾 مبلغ فاکتور: <code>" . number_format($priceToman) . "</code> تومان\n"
            . "📊 سقف باقی‌مانده: <code>" . number_format($remQuota) . "</code> تومان\n"
            . "ℹ️ <i>تایید دستی فیش در فروشگاه شما همچنان فعال است.</i>",
            ['inline_keyboard' => [[['text' => '📦 خرید بسته سقف تایید خودکار', 'callback_data' => 'bot_quota_' . BUILDER_CHILD_BOT_ID, 'style' => 'success']]]]
        );
    }
    shopSmsJson(200, ['ok' => false, 'matched' => true, 'blocked' => 'insufficient_quota']);
}

// Atomically mark store invoice as paid
$upd = sdb()->prepare("UPDATE invoices SET status = 'paid', paid_at = NOW(), note = 'تایید خودکار با پیامک بانک' WHERE id = ? AND status IN ('pending', 'waiting_admin')");
$upd->execute([(int) $matched['id']]);
if ($upd->rowCount() === 0) {
    $masterPdo->prepare("UPDATE child_bots SET quota_remaining = quota_remaining + ?, quota_used_total = GREATEST(0, quota_used_total - ?) WHERE id = ?")
        ->execute([$priceToman, $priceToman, BUILDER_CHILD_BOT_ID]);
    shopSmsJson(200, ['ok' => true, 'matched' => false, 'reason' => 'Already processed']);
}

$newQuota = max(0, (int) $botRow['quota_remaining'] - $priceToman);
$masterPdo->prepare(
    "INSERT INTO quota_logs (child_bot_id, owner_id, event_type, amount_toman, quota_after, order_id, note)
     VALUES (?, ?, 'deduct', ?, ?, ?, 'کسر بابت تایید خودکار فروشگاه')"
)->execute([BUILDER_CHILD_BOT_ID, (int) $botRow['owner_id'], -$priceToman, $newQuota, $orderCode]);

// Fulfill invoice: either direct product delivery or wallet charge
$custId = (int) $matched['user_id'];
if (!empty($matched['product_id'])) {
    $pStmt = sdb()->prepare('SELECT * FROM products WHERE id = ? LIMIT 1');
    $pStmt->execute([(int) $matched['product_id']]);
    $prod = $pStmt->fetch();
    if ($prod) {
        if (!empty($matched['discount_code'])) {
            sdb()->prepare('UPDATE discount_codes SET used_count = used_count + 1 WHERE code = ?')->execute([$matched['discount_code']]);
        }
        s_deliver_product(
            $custId,
            $prod,
            $priceToman,
            $orderCode,
            max(1, (int) ($matched['quantity'] ?? 1)),
            $matched['customer_input'] ?? null
        );
    }
} else {
    sdb()->prepare('UPDATE users SET balance = balance + ? WHERE id = ?')->execute([$priceToman, $custId]);
    s_report('شارژ خودکار کیف پول', "👤 مشتری: <code>{$custId}</code>\n💰 مبلغ: <code>" . sfmt($priceToman) . "</code>\n🧾 فاکتور: <code>{$orderCode}</code>");
    stg_send(
        $custId,
        "✅ <b>کیف پول شما به‌صورت خودکار شارژ شد!</b>\n💰 مبلغ: <code>" . sfmt($priceToman) . "</code>\n🧾 کد فاکتور: <code>{$orderCode}</code>",
        ['inline_keyboard' => [[['text' => '🛒 مشاهده محصولات فروشگاه', 'callback_data' => 's_cats', 'style' => 'success'], ['text' => '🏠 صفحه اصلی', 'callback_data' => 's_home', 'style' => 'primary']]]]
    );
}

shopSmsJson(200, ['ok' => true, 'matched' => true, 'order_code' => $orderCode]);
