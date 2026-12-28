<?php
/**
 * KashiShop — Live Auto-Pay Telegram Mini App Checkout (Mint-Pay 3D POS)
 */
date_default_timezone_set('Asia/Tehran');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib.php';

$appBasePath = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/app/autopay.php')), '/');
$appBaseEsc  = htmlspecialchars($appBasePath, ENT_QUOTES, 'UTF-8');

function ap_format_card(string $card): string {
    $digits = preg_replace('/\D+/', '', $card);
    return strlen($digits) === 16 ? trim(chunk_split($digits, 4, ' ')) : $card;
}
function ap_detect_bank_name(string $digits): string {
    $bin = substr(preg_replace('/\D+/', '', $digits), 0, 6);
    $map = ['621986'=>'بلوبانک / سامان','610433'=>'بانک ملت','991975'=>'بانک ملت','603799'=>'بانک ملی ایران','502229'=>'بانک پاسارگاد','639347'=>'بانک پاسارگاد','622106'=>'بانک پارسیان','639194'=>'بانک پارسیان','603769'=>'بانک صادرات','589210'=>'بانک سپه','627353'=>'بانک تجارت','585983'=>'بانک تجارت','589463'=>'بانک رفاه','628023'=>'بانک مسکن','603770'=>'بانک کشاورزی','639217'=>'بانک کشاورزی','606373'=>'مهر ایران','636214'=>'بانک آینده','502908'=>'توسعه تعاون','502938'=>'بانک دی','504706'=>'بانک شهر','505785'=>'ایران زمین','505416'=>'گردشگری','627412'=>'اقتصاد نوین','627488'=>'کارآفرین','639607'=>'سرمایه','627760'=>'پست بانک'];
    return $map[$bin] ?? 'شبکه بانکی شتاب';
}
function ap_render_notice(string $title, string $message, string $icon = '⚠️', int $httpCode = 200): void {
    global $appBaseEsc;
    http_response_code($httpCode);
    $t = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
    $m = htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
    echo "<!DOCTYPE html><html lang=\"fa\" dir=\"rtl\"><head><meta charset=\"utf-8\"><meta name=\"viewport\" content=\"width=device-width,initial-scale=1\"><title>{$t}</title><script src=\"https://telegram.org/js/telegram-web-app.js\"></script><style>@font-face{font-family:'Vazir';src:url('{$appBaseEsc}/fonts/Vazir-Bold.woff2') format('woff2');font-weight:700}body{font-family:'Vazir',Tahoma,sans-serif;background:#050709;color:#f1f5f9;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:20px;margin:0}.c{max-width:380px;width:100%;background:#0d1117;border:1px solid rgba(148,163,184,.18);border-radius:24px;padding:26px;text-align:center}button{margin-top:16px;width:100%;padding:12px;border:none;border-radius:14px;background:linear-gradient(90deg,#2dd4bf,#34d399);color:#052e26;font-weight:700;cursor:pointer}</style></head><body><div class=\"c\"><div style=\"font-size:40px\">{$icon}</div><h2>{$t}</h2><p style=\"color:#cbd5e1;font-size:13.5px\">{$m}</p><button onclick=\"try{Telegram.WebApp.close();}catch(e){window.close();}\">بستن صفحه</button></div><script>try{Telegram.WebApp.ready();Telegram.WebApp.expand();}catch(e){}</script></body></html>";
    exit;
}

$invId = (int) ($_GET['inv'] ?? 0);
$sig   = trim((string) ($_GET['sig'] ?? ''));
$expectedSig = ($invId > 0 && !empty($APIKEY)) ? hash_hmac('sha256', 'shop_ap:' . $invId, md5((string) $APIKEY)) : '';

if ($expectedSig === '' || $sig === '' || !hash_equals($expectedSig, $sig)) {
    if (($_GET['action'] ?? '') === 'poll') {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'forbidden']);
        exit;
    }
    ap_render_notice('دسترسی نامعتبر', 'لینک پرداخت معتبر نیست. لطفاً مجدداً از داخل ربات اقدام کنید.', '🔒', 403);
}

$st = sdb()->prepare('SELECT * FROM invoices WHERE id = ? LIMIT 1');
$st->execute([$invId]);
$inv = $st->fetch();
if (!$inv) {
    if (($_GET['action'] ?? '') === 'poll') {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => 'not_found']);
        exit;
    }
    ap_render_notice('فاکتور یافت نشد', 'این فاکتور وجود ندارد یا منقضی شده است.', '❌');
}

$alreadyPaid = ($inv['status'] === 'paid');
$expTs = strtotime((string) $inv['expires_at']);
$remainingSec = $alreadyPaid ? 0 : max(0, $expTs - time());

if (($_GET['action'] ?? '') === 'poll') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    echo json_encode(['ok' => true, 'status' => (string) $inv['status'], 'paid' => $alreadyPaid, 'remaining' => $remainingSec], JSON_UNESCAPED_UNICODE);
    exit;
}

if (s_get('sms_autoverify_enabled', '1') !== '1') {
    ap_render_notice('تایید خودکار غیرفعال است', 'لطفاً از گزینه ارسال فیش دستی استفاده کنید.', '⏸');
}

$cardNumber = trim(s_get('card_number', ''));
$cardHolder = trim(s_get('card_holder', ''));
if ($cardNumber === '') {
    ap_render_notice('شماره کارت ثبت نشده', 'شماره کارتی برای پرداخت در فروشگاه ثبت نشده است.', '💳');
}

$orderLabel = 'شارژ کیف پول';
if (!empty($inv['product_id'])) {
    $ps = sdb()->prepare('SELECT title FROM products WHERE id = ? LIMIT 1');
    $ps->execute([(int) $inv['product_id']]);
    $pTitle = $ps->fetchColumn();
    if ($pTitle) { $orderLabel = (string) $pTitle; }
}

$orderId       = (string) $inv['order_code'];
$finalAmount   = (int) $inv['unique_amount'];
$rawCardDigits = preg_replace('/\D+/', '', $cardNumber) ?: $cardNumber;
$formattedCard = ap_format_card($cardNumber);
$cardLast4     = substr($rawCardDigits, -4) ?: '----';
$bankNameEsc   = htmlspecialchars(ap_detect_bank_name($rawCardDigits), ENT_QUOTES, 'UTF-8');
$cardHolderEsc = htmlspecialchars($cardHolder, ENT_QUOTES, 'UTF-8');
$orderLabelEsc = htmlspecialchars($orderLabel, ENT_QUOTES, 'UTF-8');
$orderIdEsc    = htmlspecialchars($orderId, ENT_QUOTES, 'UTF-8');
$botBrandEsc   = htmlspecialchars(s_get('shop_name', 'فروشگاه دیجیتالی'), ENT_QUOTES, 'UTF-8');
$tomanFmt      = number_format($finalAmount);
$tomanHead     = substr($tomanFmt, 0, -3);
$tomanTail     = substr($tomanFmt, -3);
$rialAmount    = $finalAmount * 10;
$rialFmt       = number_format($rialAmount);
$pollBase      = 'autopay.php?action=poll&inv=' . $invId . '&sig=' . rawurlencode($sig);
$pollBaseJs    = json_encode($pollBase);
$alreadyPaidJs = $alreadyPaid ? 'true' : 'false';
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,maximum-scale=1,user-scalable=no">
<title>{$t}</title>
<script src="https://telegram.org/js/telegram-web-app.js"></script>
<style>
  @font-face { font-family: 'Vazir'; src: url('{$appBaseEsc}/fonts/Vazir-Light.woff2') format('woff2'), url('{$appBaseEsc}/fonts/Vazir-Light.woff') format('woff'); font-weight: 300; font-display: swap; }
  @font-face { font-family: 'Vazir'; src: url('{$appBaseEsc}/fonts/Vazir-Medium.woff2') format('woff2'), url('{$appBaseEsc}/fonts/Vazir-Medium.woff') format('woff'); font-weight: 500; font-display: swap; }
  @font-face { font-family: 'Vazir'; src: url('{$appBaseEsc}/fonts/Vazir-Bold.woff2') format('woff2'), url('{$appBaseEsc}/fonts/Vazir-Bold.woff') format('woff'); font-weight: 700; font-display: swap; }
  * { box-sizing: border-box; margin: 0; padding: 0; }
  body {
    font-family: 'Vazir', Tahoma, sans-serif;
    background: radial-gradient(circle at 50% 0%, rgba(45, 212, 191, 0.14), transparent 50%), #050709;
    color: #f1f5f9;
    min-height: 100vh;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 20px;
  }
  .card {
    width: 100%;
    max-width: 390px;
    background: #0d1117;
    border: 1px solid rgba(148, 163, 184, 0.16);
    border-radius: 26px;
    padding: 28px 22px;
    text-align: center;
    box-shadow: 0 24px 60px rgba(0, 0, 0, 0.65);
  }
  .icon { font-size: 44px; margin-bottom: 14px; }
  h1 { font-size: 17px; font-weight: 700; margin-bottom: 10px; color: #f8fafc; }
  p { font-size: 13.5px; line-height: 1.85; color: #cbd5e1; margin-bottom: 22px; font-weight: 300; }
  button {
    width: 100%;
    padding: 13px 18px;
    border: none;
    border-radius: 16px;
    background: linear-gradient(90deg, #2dd4bf, #34d399);
    color: #052e26;
    font-family: 'Vazir', Tahoma, sans-serif;
    font-size: 14.5px;
    font-weight: 700;
    cursor: pointer;
  }
</style>
</head>
<body>
  <div class="card">
    <div class="icon">{$icon}</div>
    <h1>{$t}</h1>
    <p>{$m}</p>
    <button onclick="try{Telegram.WebApp.close();}catch(e){window.close();}">بستن صفحه</button>
  </div>
<script>try{Telegram.WebApp.ready();Telegram.WebApp.expand();}catch(e){}</script>
</body>
</html>
HTML;
    exit;
}

// 1. Verify HMAC signature
$uid = trim((string) ($_GET['uid'] ?? ''));
$sig = trim((string) ($_GET['sig'] ?? ''));
$expectedSig = ($uid !== '' && ctype_digit($uid) && !empty($APIKEY))
    ? hash_hmac('sha256', 'autopay:' . $uid, md5((string) $APIKEY))
    : '';

if ($expectedSig === '' || $sig === '' || !hash_equals($expectedSig, $sig)) {
    if (($_GET['action'] ?? '') === 'poll') {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'forbidden']);
        exit;
    }
    ap_render_notice('دسترسی نامعتبر', 'لینک پرداخت معتبر نیست. لطفاً دوباره از داخل ربات روی دکمه «تایید خودکار» بزنید.', '🔒', 403);
}

// 2. Polling endpoint
if (($_GET['action'] ?? '') === 'poll') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

    $orderId = trim((string) ($_GET['order'] ?? ''));
    if ($orderId === '') {
        echo json_encode(['ok' => false, 'error' => 'missing_order']);
        exit;
    }

    $st = $pdo->prepare('SELECT id_order, id_user, price, payment_Status, dec_not_confirmed FROM payment_report WHERE id_order = ? AND id_user = ? LIMIT 1');
    $st->execute([$orderId, $uid]);
    $row = $st->fetch(PDO::FETCH_ASSOC);

    if (!$row) {
        echo json_encode(['ok' => false, 'error' => 'not_found']);
        exit;
    }

    $isPaid = ($row['payment_Status'] === 'paid');
    $createdTs = ap_parse_created_ts((string) ($row['dec_not_confirmed'] ?? ''));
    $remaining = $isPaid ? 0 : max(0, 300 - (time() - ($createdTs ?: time())));

    echo json_encode([
        'ok'        => true,
        'status'    => (string) $row['payment_Status'],
        'paid'      => $isPaid,
        'remaining' => $remaining,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// 3. Ensure SMS Auto-Verify is enabled
if (config_get('setting', 'sms_autoverify_enabled') !== '1') {
    ap_render_notice(
        'تایید خودکار غیرفعال است',
        'در حال حاضر سیستم تایید خودکار پیامک بانکی غیرفعال شده است. لطفاً این صفحه را ببندید و از گزینه «ارسال فیش (تایید دستی)» استفاده کنید.',
        '⏸'
    );
}

$user = select('user', '*', 'id', $uid, 'select');
if (!is_array($user)) {
    ap_render_notice('کاربر یافت نشد', 'اطلاعات کاربری شما در ربات یافت نشد. لطفاً یک‌بار /start بزنید.', '❌');
}

// Random active bank card fallback
$cardStmt = $pdo->query('SELECT cardnumber, namecard FROM card_number ORDER BY RAND() LIMIT 1');
$cardRow = $cardStmt ? $cardStmt->fetch(PDO::FETCH_ASSOC) : null;
if (!$cardRow || empty($cardRow['cardnumber'])) {
    ap_render_notice('شماره کارت ثبت نشده', 'شماره کارتی برای پرداخت در سیستم ثبت نشده است. با پشتیبانی تماس بگیرید.', '💳');
}

$cardNumber = (string) $cardRow['cardnumber'];
$cardHolder = (string) ($cardRow['namecard'] ?? '');

// 4. Resolve active pending purchase or reuse existing AUTOPAY order
$step = (string) ($user['step'] ?? '');
$existingRow = null;
$baseAmount = 0;
$tagPrefix = '';
$linkTable = '';
$linkKeyCol = '';
$linkKeyVal = '';
$orderLabel = 'شارژ کیف پول';

if ($step === 'get_step_payment_buy') {
    $invId = (string) ($user['Processing_value_one'] ?? '');
    $inv = select('invoice', '*', 'id_invoice', $invId, 'select');
    if (is_array($inv) && ($inv['Status'] ?? '') === 'unpaid') {
        $baseAmount = (int) ($inv['payable_amount'] ?? 0);
        $tagPrefix = "BUY:{$invId}";
        $linkTable = 'invoice';
        $linkKeyCol = 'id_invoice';
        $linkKeyVal = $invId;
        $orderLabel = 'خرید اشتراک';
        if (!empty($inv['id_payment'])) {
            $st = $pdo->prepare('SELECT * FROM payment_report WHERE id_order = ? AND id_user = ? LIMIT 1');
            $st->execute([$inv['id_payment'], $uid]);
            $cand = $st->fetch(PDO::FETCH_ASSOC);
            if ($cand) {
                $cts = ap_parse_created_ts((string) ($cand['dec_not_confirmed'] ?? ''));
                if ($cand['payment_Status'] === 'paid' || ($cand['payment_Status'] === 'Unpaid' && $cts > 0 && (time() - $cts) < 300)) {
                    $existingRow = $cand;
                }
            }
        }
    }
} elseif ($step === 'get_step_payment_service') {
    $srvId = (string) ($user['Processing_value_one'] ?? '');
    $srv = select('service_other', '*', 'id', $srvId, 'select');
    if (is_array($srv) && ($srv['status'] ?? '') === 'unpaid') {
        $baseAmount = (int) ($srv['payable_amount'] ?? 0);
        $tagPrefix = "SRV:{$srvId}";
        $linkTable = 'service_other';
        $linkKeyCol = 'id';
        $linkKeyVal = $srvId;
        $orderLabel = 'تمدید / حجم اضافه';
        if (!empty($srv['id_payment'])) {
            $st = $pdo->prepare('SELECT * FROM payment_report WHERE id_order = ? AND id_user = ? LIMIT 1');
            $st->execute([$srv['id_payment'], $uid]);
            $cand = $st->fetch(PDO::FETCH_ASSOC);
            if ($cand) {
                $cts = ap_parse_created_ts((string) ($cand['dec_not_confirmed'] ?? ''));
                if ($cand['payment_Status'] === 'paid' || ($cand['payment_Status'] === 'Unpaid' && $cts > 0 && (time() - $cts) < 300)) {
                    $existingRow = $cand;
                }
            }
        }
    }
} elseif ($step === 'get_step_payment') {
    $baseAmount = (int) ($user['Processing_value'] ?? 0);
    $tagPrefix = "TOPUP:{$baseAmount}";
    $orderLabel = 'شارژ کیف پول';
    if ($baseAmount > 0) {
        $like = "AUTOPAY:%:TOPUP:{$baseAmount}|%";
        $cutoff = date('Y/m/d H:i:s', time() - 300);
        $st = $pdo->prepare("SELECT * FROM payment_report WHERE id_user = ? AND Payment_Method = 'cart to cart' AND payment_Status IN ('Unpaid','paid') AND dec_not_confirmed LIKE ? AND time >= ? ORDER BY id DESC LIMIT 1");
        $st->execute([$uid, $like, $cutoff]);
        $cand = $st->fetch(PDO::FETCH_ASSOC);
        if ($cand) {
            $existingRow = $cand;
        }
    }
} else {
    // Fallback if payment already succeeded moments ago and step changed to 'home'
    $cutoff = date('Y/m/d H:i:s', time() - 600);
    $st = $pdo->prepare("SELECT * FROM payment_report WHERE id_user = ? AND Payment_Method = 'cart to cart' AND time >= ? AND (dec_not_confirmed LIKE 'AUTOPAY:%' OR payment_Status = 'paid') ORDER BY id DESC LIMIT 1");
    $st->execute([$uid, $cutoff]);
    $cand = $st->fetch(PDO::FETCH_ASSOC);
    if ($cand) {
        $cts = ap_parse_created_ts((string) ($cand['dec_not_confirmed'] ?? ''));
        if ($cand['payment_Status'] === 'paid' || ($cand['payment_Status'] === 'Unpaid' && $cts > 0 && (time() - $cts) < 300)) {
            $existingRow = $cand;
        }
    }
}

$orderId = '';
$finalAmount = 0;
$createdTs = time();
$alreadyPaid = false;

if ($existingRow) {
    $orderId = (string) $existingRow['id_order'];
    $finalAmount = (int) $existingRow['price'];
    $alreadyPaid = ($existingRow['payment_Status'] === 'paid');
    $dec = (string) ($existingRow['dec_not_confirmed'] ?? '');
    $createdTs = ap_parse_created_ts($dec) ?: time();
    if (str_contains($dec, '|')) {
        $parts = explode('|', $dec);
        if (!empty($parts[1])) {
            $cardNumber = $parts[1];
        }
        if (isset($parts[2]) && $parts[2] !== '') {
            $cardHolder = $parts[2];
        }
    }
} else {
    if ($baseAmount <= 0 || $tagPrefix === '') {
        ap_render_notice('سفارش فعالی یافت نشد', 'لطفاً این صفحه را ببندید و از داخل ربات مجدداً اشتراک یا مبلغ شارژ خود را انتخاب کنید.', 'ℹ️');
    }

    $minCart = (int) (config_get('pay', 'minbalancecart') ?: 0);
    $maxCart = (int) (config_get('pay', 'maxbalancecart') ?: 0);
    if (($minCart > 0 && $baseAmount < $minCart) || ($maxCart > 0 && $baseAmount > $maxCart)) {
        ap_render_notice(
            'مبلغ خارج از بازه مجاز',
            'مبلغ مجاز کارت‌به‌کارت بین ' . number_format($minCart) . ' تا ' . number_format($maxCart) . ' تومان است.',
            '⚠️'
        );
    }

    // Generate unique amount with 3 random digits (avoiding active invoices in last 90 mins)
    $cutoffUsed = date('Y/m/d H:i:s', time() - 5400);
    $usedStmt = $pdo->prepare("SELECT price FROM payment_report WHERE payment_Status IN ('Unpaid', 'waiting') AND Payment_Method = 'cart to cart' AND time >= ?");
    $usedStmt->execute([$cutoffUsed]);
    $usedAmounts = array_flip(array_map('intval', $usedStmt->fetchAll(PDO::FETCH_COLUMN)));

    $finalAmount = $baseAmount + random_int(101, 999);
    for ($i = 0; $i < 40; $i++) {
        $candAmt = $baseAmount + random_int(101, 999);
        if (!isset($usedAmounts[$candAmt])) {
            $finalAmount = $candAmt;
            break;
        }
    }

    $orderId = 'AP' . date('ymd') . strtoupper(bin2hex(random_bytes(3)));
    $createdTs = time();
    $nowStr = date('Y/m/d H:i:s', $createdTs);
    $meta = "AUTOPAY:{$createdTs}:{$tagPrefix}|{$cardNumber}|{$cardHolder}";

    $ins = $pdo->prepare("INSERT INTO payment_report (id_user, id_order, time, price, payment_Status, Payment_Method, dec_not_confirmed) VALUES (?, ?, ?, ?, 'Unpaid', 'cart to cart', ?)");
    $ins->execute([$uid, $orderId, $nowStr, $finalAmount, $meta]);
    clearSelectCache('payment_report');

    // Link payment_report to invoice / service_other WITHOUT resetting user.step so manual fallback still works
    if ($linkTable === 'invoice' && $linkKeyVal !== '') {
        update('invoice', 'id_payment', $orderId, $linkKeyCol, $linkKeyVal);
    } elseif ($linkTable === 'service_other' && $linkKeyVal !== '') {
        update('service_other', 'id_payment', $orderId, $linkKeyCol, $linkKeyVal);
    }
}

$remainingSec  = $alreadyPaid ? 0 : max(0, 300 - (time() - $createdTs));
$rawCardDigits = preg_replace('/\D+/', '', $cardNumber) ?: $cardNumber;
$formattedCard = ap_format_card($cardNumber);
$cardLast4     = substr($rawCardDigits, -4) ?: '----';
$bankNameEsc   = htmlspecialchars(ap_detect_bank_name($rawCardDigits), ENT_QUOTES, 'UTF-8');
$cardHolderEsc = htmlspecialchars($cardHolder, ENT_QUOTES, 'UTF-8');
$orderLabelEsc = htmlspecialchars($orderLabel, ENT_QUOTES, 'UTF-8');
$orderIdEsc    = htmlspecialchars($orderId, ENT_QUOTES, 'UTF-8');
$botBrandEsc   = htmlspecialchars(function_exists('khashiAutoBotDisplayName') ? khashiAutoBotDisplayName() : 'خشی بوت', ENT_QUOTES, 'UTF-8');
$tomanFmt      = number_format($finalAmount);
$tomanHead     = substr($tomanFmt, 0, -3);
$tomanTail     = substr($tomanFmt, -3);
$rialAmount    = $finalAmount * 10;
$rialFmt       = number_format($rialAmount);
$pollBase      = 'autopay.php?action=poll&uid=' . rawurlencode($uid) . '&sig=' . rawurlencode($sig) . '&order=' . rawurlencode($orderId);
$pollBaseJs    = json_encode($pollBase);
$alreadyPaidJs = $alreadyPaid ? 'true' : 'false';
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,maximum-scale=1,user-scalable=no">
<title>پرداخت هوشمند آنی — <?= $botBrandEsc ?></title>
<script src="https://telegram.org/js/telegram-web-app.js"></script>
<style>
  @font-face { font-family: 'Vazir'; src: url('<?= $appBaseEsc ?>/fonts/Vazir-Light.woff2') format('woff2'), url('<?= $appBaseEsc ?>/fonts/Vazir-Light.woff') format('woff'); font-weight: 300; font-display: swap; }
  @font-face { font-family: 'Vazir'; src: url('<?= $appBaseEsc ?>/fonts/Vazir-Medium.woff2') format('woff2'), url('<?= $appBaseEsc ?>/fonts/Vazir-Medium.woff') format('woff'); font-weight: 500; font-display: swap; }
  @font-face { font-family: 'Vazir'; src: url('<?= $appBaseEsc ?>/fonts/Vazir-Bold.woff2') format('woff2'), url('<?= $appBaseEsc ?>/fonts/Vazir-Bold.woff') format('woff'); font-weight: 700; font-display: swap; }

  :root {
    --bg: #050709;
    --stage: #0d1117;
    --stage-border: rgba(255, 255, 255, 0.08);
    --mint: #5eead4;
    --mint-strong: #34d399;
    --teal: #14b8a6;
    --text: #f8fafc;
    --muted: #8b95a5;
    --amber: #fbbf24;
    --red: #f87171;
  }

  * { box-sizing: border-box; margin: 0; padding: 0; -webkit-tap-highlight-color: transparent; }

  body {
    font-family: 'Vazir', Tahoma, sans-serif;
    background:
      radial-gradient(circle at 50% -10%, rgba(45, 212, 191, 0.14), transparent 46%),
      var(--bg);
    color: var(--text);
    min-height: 100vh;
    display: flex;
    flex-direction: column;
    align-items: center;
    padding: 14px 12px 24px;
    overflow-x: hidden;
  }

  .app {
    width: 100%;
    max-width: 400px;
  }

  /* Header */
  .hero {
    text-align: center;
    margin-bottom: 12px;
  }
  .hero h1 {
    font-size: 20px;
    font-weight: 700;
    letter-spacing: -0.3px;
    color: #fff;
  }
  .hero h1 span {
    color: var(--mint);
    text-shadow: 0 0 22px rgba(94, 234, 212, 0.45);
  }
  .hero .sub {
    font-size: 11.5px;
    color: var(--muted);
    margin-top: 2px;
    font-weight: 300;
  }

  /* Main Obsidian Container */
  .pay-stage {
    position: relative;
    background:
      radial-gradient(circle at 50% 42%, rgba(45, 212, 191, 0.16), transparent 62%),
      linear-gradient(180deg, #10151c 0%, #090c10 100%);
    border: 1px solid var(--stage-border);
    border-radius: 26px;
    padding: 14px 14px 16px;
    box-shadow:
      0 26px 65px rgba(0, 0, 0, 0.72),
      inset 0 1px 0 rgba(255, 255, 255, 0.08);
    overflow: hidden;
  }

  /* Pro Segmented Countdown Timer Bar */
  .timer-bar {
    background: rgba(255, 255, 255, 0.035);
    border: 1px solid rgba(255, 255, 255, 0.07);
    border-radius: 16px;
    padding: 9px 12px 10px;
    margin-bottom: 10px;
  }
  .timer-top {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    margin-bottom: 8px;
  }
  .live-pill {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    font-size: 11.5px;
    font-weight: 500;
    color: #99f6e4;
  }
  .live-pill.warn { color: #fde68a; }
  .live-pill.err  { color: #fca5a5; }
  .live-dot {
    width: 7px; height: 7px; border-radius: 50%;
    background: var(--mint-strong);
    box-shadow: 0 0 10px var(--mint-strong);
    animation: dotPulse 1.3s ease-in-out infinite;
  }
  .live-pill.warn .live-dot { background: var(--amber); box-shadow: 0 0 10px var(--amber); }
  .live-pill.err  .live-dot { background: var(--red); box-shadow: 0 0 10px var(--red); animation: none; }
  @keyframes dotPulse {
    0%, 100% { transform: scale(0.9); opacity: 1; }
    50% { transform: scale(1.45); opacity: 0.45; }
  }

  .seg-timer {
    direction: ltr;
    display: inline-flex;
    align-items: center;
    gap: 3px;
    font-variant-numeric: tabular-nums;
  }
  .seg-tile {
    min-width: 24px;
    height: 26px;
    padding: 0 4px;
    border-radius: 7px;
    background: rgba(5, 8, 12, 0.85);
    border: 1px solid rgba(94, 234, 212, 0.28);
    color: var(--mint);
    font-size: 14px;
    font-weight: 700;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.06);
  }
  .seg-sep {
    color: rgba(94, 234, 212, 0.7);
    font-weight: 700;
    font-size: 14px;
    animation: blinkSep 1s step-end infinite;
  }
  @keyframes blinkSep { 50% { opacity: 0.25; } }
  .seg-timer.warn .seg-tile { border-color: rgba(251, 191, 36, 0.45); color: #fcd34d; }
  .seg-timer.err  .seg-tile { border-color: rgba(248, 113, 113, 0.45); color: #fca5a5; }

  .progress-track {
    width: 100%;
    height: 5px;
    border-radius: 999px;
    background: rgba(255, 255, 255, 0.07);
    overflow: hidden;
  }
  .progress-fill {
    height: 100%;
    width: 100%;
    border-radius: 999px;
    background: linear-gradient(90deg, #14b8a6, #5eead4, #34d399);
    box-shadow: 0 0 12px rgba(94, 234, 212, 0.55);
    transform-origin: right center;
    transition: transform 0.9s linear, background 0.3s ease;
  }
  .progress-fill.warn { background: linear-gradient(90deg, #d97706, #fbbf24); box-shadow: 0 0 10px rgba(251, 191, 36, 0.45); }
  .progress-fill.err  { background: var(--red); box-shadow: none; }

  /* Compact Warning Strip */
  .warn-strip {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 6px;
    font-size: 11px;
    line-height: 1.5;
    color: #fde68a;
    background: rgba(245, 158, 11, 0.09);
    border: 1px solid rgba(245, 158, 11, 0.24);
    border-radius: 12px;
    padding: 7px 10px;
    margin-bottom: 10px;
    text-align: center;
  }

  /* Upper Interactive Slot Stage (card + radar + receipt) */
  .slot-stage {
    position: relative;
    height: 212px;
    display: flex;
    align-items: flex-end;
    justify-content: center;
    overflow: hidden;
    z-index: 2;
  }

  /* 3D Frosted Mint-to-Teal Bank Card */
  .mint-card {
    position: relative;
    width: 100%;
    max-width: 312px;
    height: 184px;
    margin-bottom: 14px;
    border-radius: 18px;
    padding: 15px 17px;
    cursor: pointer;
    overflow: hidden;
    color: #062825;
    background:
      linear-gradient(135deg, #c9fbf2 0%, #6ee7d2 36%, #2dd4bf 72%, #0d9488 100%);
    box-shadow:
      0 18px 34px rgba(0, 0, 0, 0.55),
      inset 0 1.5px 0 rgba(255, 255, 255, 0.72),
      inset 0 -1px 0 rgba(6, 78, 59, 0.25);
    display: flex;
    flex-direction: column;
    justify-content: space-between;
    transition: transform 0.65s cubic-bezier(0.22, 1, 0.36, 1), opacity 0.35s ease;
    z-index: 3;
  }
  .mint-card:active { transform: scale(0.985); }
  .mint-card.inserted {
    transform: translateY(196px) scale(0.94);
    opacity: 0;
    pointer-events: none;
  }
  .card-waves {
    position: absolute;
    inset: 0;
    width: 100%;
    height: 100%;
    pointer-events: none;
    opacity: 0.48;
  }
  .card-sheen {
    position: absolute;
    top: -40%;
    left: -60%;
    width: 60%;
    height: 180%;
    background: linear-gradient(90deg, transparent, rgba(255,255,255,0.42), transparent);
    transform: rotate(22deg);
    animation: sheen 5s ease-in-out infinite;
    pointer-events: none;
  }
  @keyframes sheen {
    0%, 60% { left: -65%; }
    100% { left: 135%; }
  }
  .card-row-top {
    position: relative;
    z-index: 2;
    display: flex;
    align-items: center;
    justify-content: space-between;
  }
  .bank-name {
    font-size: 14.5px;
    font-weight: 700;
    color: #042f2e;
    letter-spacing: -0.2px;
  }
  .shetab-tag {
    font-size: 10px;
    font-weight: 700;
    letter-spacing: 1.4px;
    color: rgba(4, 47, 46, 0.72);
    direction: ltr;
  }
  .card-chip-row {
    position: relative;
    z-index: 2;
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-top: 2px;
  }
  .chip-group { display: flex; align-items: center; gap: 7px; }
  .copy-hint {
    font-size: 10px;
    font-weight: 500;
    color: #064e3b;
    background: rgba(255, 255, 255, 0.46);
    padding: 3px 8px;
    border-radius: 999px;
  }
  .card-digits {
    position: relative;
    z-index: 2;
    direction: ltr;
    text-align: center;
    font-size: 20px;
    font-weight: 700;
    letter-spacing: 1.8px;
    font-variant-numeric: tabular-nums;
    color: #042f2e;
    text-shadow: 0 1px 0 rgba(255, 255, 255, 0.45);
    margin: 4px 0 2px;
  }
  .card-row-bot {
    position: relative;
    z-index: 2;
    display: flex;
    align-items: flex-end;
    justify-content: space-between;
  }
  .card-holder {
    font-size: 12px;
    font-weight: 700;
    color: #063b36;
  }
  .card-holder small {
    display: block;
    font-size: 9.5px;
    font-weight: 500;
    color: rgba(4, 47, 46, 0.65);
  }
  .triple-stripe {
    display: flex;
    gap: 3px;
    align-items: center;
    direction: ltr;
  }
  .triple-stripe span {
    display: block;
    width: 4px;
    height: 18px;
    border-radius: 2px;
    background: rgba(4, 47, 46, 0.72);
    transform: skewX(-20deg);
  }
  .triple-stripe span:nth-child(2) { opacity: 0.52; }
  .triple-stripe span:nth-child(3) { opacity: 0.3; }

  /* Concentric Radar / Ripple Verification Indicator */
  .radar-stage {
    position: absolute;
    inset: 0;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    opacity: 0;
    pointer-events: none;
    transition: opacity 0.35s ease;
    z-index: 4;
  }
  .radar-stage.active { opacity: 1; pointer-events: auto; }
  .radar-ring {
    position: absolute;
    width: 84px; height: 84px;
    border-radius: 50%;
    border: 1.5px solid rgba(94, 234, 212, 0.45);
    animation: radarWave 2.2s ease-out infinite;
  }
  .radar-ring:nth-child(2) { animation-delay: 0.73s; }
  .radar-ring:nth-child(3) { animation-delay: 1.46s; }
  @keyframes radarWave {
    0%   { transform: scale(0.8); opacity: 0.85; }
    100% { transform: scale(2.45); opacity: 0; }
  }
  .radar-core {
    position: relative;
    width: 66px; height: 66px;
    border-radius: 50%;
    background: rgba(16, 185, 129, 0.14);
    border: 2px solid var(--mint);
    box-shadow: 0 0 28px rgba(94, 234, 212, 0.35);
    display: flex;
    align-items: center;
    justify-content: center;
    color: var(--mint);
  }
  .radar-spinner {
    width: 26px; height: 26px;
    border-radius: 50%;
    border: 3px solid rgba(94, 234, 212, 0.25);
    border-top-color: var(--mint);
    animation: spin 0.9s linear infinite;
  }
  @keyframes spin { to { transform: rotate(360deg); } }
  .radar-label {
    position: relative;
    margin-top: 14px;
    font-size: 12.5px;
    font-weight: 500;
    color: #ccfbf1;
  }
  .reopen-link {
    position: relative;
    margin-top: 10px;
    background: rgba(255,255,255,0.06);
    border: 1px solid rgba(255,255,255,0.12);
    color: #cbd5e1;
    font-family: 'Vazir', Tahoma, sans-serif;
    font-size: 11px;
    padding: 5px 12px;
    border-radius: 999px;
    cursor: pointer;
  }

  /* 3D Curled Thermal Paper Receipt (emerges from POS slot) */
  .paper-receipt {
    position: absolute;
    bottom: -4px;
    left: 50%;
    width: 256px;
    transform: translate(-50%, 108%);
    background:
      linear-gradient(180deg, #e7ebe4 0%, #f8faf7 12%, #f5f7f3 86%, #dcdfd9 100%);
    color: #0f172a;
    border-radius: 8px 8px 2px 2px;
    padding: 13px 15px 14px;
    box-shadow:
      0 -8px 24px rgba(0, 0, 0, 0.38),
      inset 0 2px 0 rgba(255, 255, 255, 0.95);
    z-index: 5;
    pointer-events: none;
  }
  .paper-receipt.printing {
    animation: printReceipt 1.35s cubic-bezier(0.22, 1, 0.36, 1) forwards;
    pointer-events: auto;
  }
  @keyframes printReceipt {
    0%   { transform: translate(-50%, 105%) rotateX(10deg); }
    42%  { transform: translate(-50%, 42%) rotateX(4deg); }
    56%  { transform: translate(-50%, 46%) rotateX(5deg); }
    100% { transform: translate(-50%, -2px) rotateX(0deg); }
  }
  .rcp-brand {
    text-align: center;
    font-size: 13px;
    font-weight: 700;
    color: #0f172a;
  }
  .rcp-sub {
    text-align: center;
    font-size: 10px;
    color: #475569;
    letter-spacing: 0.5px;
    margin-bottom: 8px;
    padding-bottom: 7px;
    border-bottom: 1px dashed #94a3b8;
  }
  .rcp-row {
    display: flex;
    justify-content: space-between;
    align-items: center;
    font-size: 11.5px;
    color: #334155;
    margin-bottom: 5px;
  }
  .rcp-row.total {
    margin-top: 6px;
    padding-top: 6px;
    border-top: 1px dashed #94a3b8;
    font-size: 13px;
    font-weight: 700;
    color: #020617;
  }
  .rcp-meta {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-top: 7px;
    margin-bottom: 8px;
  }
  .rcp-mask {
    direction: ltr;
    font-size: 11px;
    font-weight: 700;
    color: #475569;
    font-variant-numeric: tabular-nums;
  }
  .rcp-paid-badge {
    font-size: 10px;
    font-weight: 700;
    padding: 2px 9px;
    border-radius: 999px;
    background: #34d399;
    color: #042f2e;
    letter-spacing: 0.4px;
  }
  .rcp-barcode {
    display: block;
    width: 100%;
    height: 24px;
    margin-top: 2px;
  }
  .rcp-id {
    text-align: center;
    direction: ltr;
    font-size: 9.5px;
    color: #64748b;
    letter-spacing: 1px;
    margin-top: 3px;
    font-variant-numeric: tabular-nums;
  }

  /* Skeuomorphic Matte-Black Metallic POS Terminal */
  .pos-terminal {
    position: relative;
    z-index: 6;
    background: linear-gradient(180deg, #252b36 0%, #151920 35%, #0c0f14 100%);
    border: 1px solid rgba(255, 255, 255, 0.14);
    border-radius: 20px;
    padding: 12px 14px 14px;
    box-shadow:
      0 18px 34px rgba(0, 0, 0, 0.72),
      inset 0 1px 0 rgba(255, 255, 255, 0.22),
      inset 0 -3px 8px rgba(0, 0, 0, 0.65);
  }
  .rivet {
    position: absolute;
    width: 5px; height: 5px;
    border-radius: 50%;
    background: radial-gradient(circle at 35% 35%, #64748b, #1e293b);
    box-shadow: inset 0 1px 1px rgba(0,0,0,0.8);
  }
  .rivet.tl { top: 8px; left: 9px; }
  .rivet.tr { top: 8px; right: 9px; }
  .rivet.bl { bottom: 8px; left: 9px; }
  .rivet.br { bottom: 8px; right: 9px; }

  .pos-slot {
    height: 9px;
    margin: 0 14px 11px;
    border-radius: 999px;
    background: #020305;
    box-shadow:
      inset 0 3px 6px rgba(0, 0, 0, 0.95),
      0 1px 0 rgba(255, 255, 255, 0.1);
  }

  /* Recessed Interactive Slider / Status Pill Track */
  .pos-track {
    position: relative;
    height: 52px;
    border-radius: 999px;
    background: linear-gradient(180deg, #06080b 0%, #11161d 100%);
    border: 1px solid rgba(255, 255, 255, 0.1);
    box-shadow: inset 0 4px 10px rgba(0, 0, 0, 0.85);
    overflow: hidden;
    display: flex;
    align-items: center;
    justify-content: center;
    user-select: none;
    touch-action: none;
  }
  .pos-fill {
    position: absolute;
    top: 0; bottom: 0; left: 0;
    width: 0%;
    background: linear-gradient(90deg, #2dd4bf, #5eead4, #34d399);
    border-radius: 999px;
    transition: width 0.35s ease;
    box-shadow: 0 0 24px rgba(94, 234, 212, 0.55);
  }
  .pos-track.paid .pos-fill,
  .pos-track.processing .pos-fill {
    width: 100% !important;
  }
  .pos-label {
    position: relative;
    z-index: 2;
    font-size: 13.5px;
    font-weight: 700;
    color: #d1fae5;
    padding: 0 54px 0 18px;
    text-align: center;
    transition: color 0.25s ease;
  }
  .pos-track.paid .pos-label,
  .pos-track.processing .pos-label {
    color: #042f2e;
    padding: 0 16px 0 54px;
  }
  .pos-knob {
    position: absolute;
    top: 4px;
    left: 4px;
    width: 44px;
    height: 44px;
    border-radius: 50%;
    background: radial-gradient(circle at 30% 25%, #ccfbf1, #34d399 68%, #0d9488 100%);
    box-shadow:
      0 4px 14px rgba(52, 211, 153, 0.45),
      inset 0 1.5px 0 rgba(255, 255, 255, 0.75);
    display: flex;
    align-items: center;
    justify-content: center;
    color: #042f2e;
    z-index: 3;
    cursor: grab;
    transition: left 0.35s cubic-bezier(0.22, 1, 0.36, 1);
  }
  .pos-knob:active { cursor: grabbing; }
  .pos-track.processing .pos-knob,
  .pos-track.paid .pos-knob {
    left: calc(100% - 48px) !important;
  }

  /* Exact Amount & Quick-Copy Strip */
  .amt-strip {
    margin-top: 12px;
    background: rgba(255, 255, 255, 0.035);
    border: 1px solid rgba(255, 255, 255, 0.08);
    border-radius: 18px;
    padding: 12px 13px;
  }
  .amt-top {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 10px;
  }
  .amt-title { font-size: 11.5px; color: var(--muted); }
  .amt-val {
    direction: ltr;
    font-size: 18px;
    font-weight: 700;
    color: #f8fafc;
    font-variant-numeric: tabular-nums;
  }
  .amt-val .tail {
    color: var(--mint);
    text-decoration: underline;
    text-underline-offset: 4px;
  }
  .amt-unit {
    font-size: 11.5px;
    font-weight: 500;
    color: var(--muted);
    margin-left: 5px;
  }
  .copy-grid {
    display: grid;
    grid-template-columns: 1fr 1fr 1fr;
    gap: 7px;
  }
  .cbtn {
    border: 1px solid rgba(94, 234, 212, 0.24);
    background: rgba(20, 184, 166, 0.11);
    color: #ccfbf1;
    border-radius: 12px;
    padding: 9px 6px;
    font-family: 'Vazir', Tahoma, sans-serif;
    font-size: 11.5px;
    font-weight: 700;
    cursor: pointer;
    transition: transform 0.12s ease, background 0.15s ease;
    text-align: center;
  }
  .cbtn:active { transform: scale(0.95); background: rgba(45, 212, 191, 0.24); }
  .cbtn.card-btn {
    border-color: rgba(56, 189, 248, 0.28);
    background: rgba(14, 165, 233, 0.12);
    color: #bae6fd;
  }

  /* Timeout & Done Footer */
  .footer-action {
    display: none;
    margin-top: 12px;
    text-align: center;
  }
  .footer-action.active { display: block; }
  .footer-note {
    font-size: 12px;
    line-height: 1.7;
    color: #fca5a5;
    margin-bottom: 10px;
  }
  .footer-note.ok { color: #99f6e4; }
  .close-btn {
    width: 100%;
    border: none;
    border-radius: 14px;
    padding: 12px;
    font-family: 'Vazir', Tahoma, sans-serif;
    font-size: 14px;
    font-weight: 700;
    cursor: pointer;
    background: linear-gradient(90deg, #2dd4bf, #34d399);
    color: #042f2e;
  }

  /* Toast */
  .toast {
    position: fixed;
    left: 50%;
    bottom: 20px;
    transform: translate(-50%, 16px);
    background: #064e3b;
    border: 1px solid #34d399;
    color: #ecfdf5;
    padding: 9px 18px;
    border-radius: 999px;
    font-size: 12.5px;
    font-weight: 700;
    opacity: 0;
    pointer-events: none;
    transition: all 0.24s ease;
    z-index: 99;
    white-space: nowrap;
    box-shadow: 0 12px 28px rgba(0, 0, 0, 0.5);
  }
  .toast.show { opacity: 1; transform: translate(-50%, 0); }
</style>
</head>
<body>
  <div class="app">
    <div class="hero">
      <h1>پرداخت هوشمند <span>آنی</span></h1>
      <div class="sub"><?= $orderLabelEsc ?> • <?= $botBrandEsc ?></div>
    </div>

    <div class="pay-stage">
      <!-- Segmented 5-Minute Countdown Timer -->
      <div class="timer-bar">
        <div class="timer-top">
          <div class="live-pill" id="livePill">
            <span class="live-dot"></span>
            <span id="liveText">منتظر پیامک واریز از بانک</span>
          </div>
          <div class="seg-timer" id="segTimer">
            <span class="seg-tile" id="tM1">0</span>
            <span class="seg-tile" id="tM2">5</span>
            <span class="seg-sep">:</span>
            <span class="seg-tile" id="tS1">0</span>
            <span class="seg-tile" id="tS2">0</span>
          </div>
        </div>
        <div class="progress-track">
          <div class="progress-fill" id="progressFill"></div>
        </div>
      </div>

      <!-- Compact Warning -->
      <div class="warn-strip" id="warnStrip">
        <span>⚠️</span>
        <span>تا تایید خودکار صفحه را نبندید و مبلغ را <b>دقیقاً با ۳ رقم آخر</b> واریز کنید.</span>
      </div>

      <!-- Card / Radar / Receipt Stage directly above Terminal Slot -->
      <div class="slot-stage">
        <!-- 3D Frosted Mint Bank Card -->
        <div class="mint-card" id="mintCard" onclick="copyText('<?= htmlspecialchars($rawCardDigits, ENT_QUOTES, 'UTF-8') ?>', '✅ شماره کارت کپی شد!')">
          <div class="card-sheen"></div>
          <svg class="card-waves" viewBox="0 0 320 190" preserveAspectRatio="none">
            <path d="M-20,120 C70,40 160,185 340,70" fill="none" stroke="rgba(255,255,255,0.55)" stroke-width="22"/>
            <path d="M-20,155 C90,75 190,195 340,115" fill="none" stroke="rgba(4,47,46,0.12)" stroke-width="14"/>
            <path d="M-10,55 C110,15 210,110 340,20" fill="none" stroke="rgba(255,255,255,0.35)" stroke-width="8"/>
          </svg>

          <div class="card-row-top">
            <span class="bank-name"><?= $bankNameEsc ?></span>
            <span class="shetab-tag">SHETAB</span>
          </div>

          <div class="card-chip-row">
            <div class="chip-group">
              <!-- Gold EMV Chip -->
              <svg width="36" height="26" viewBox="0 0 36 26">
                <defs>
                  <linearGradient id="chipGold" x1="0" y1="0" x2="1" y2="1">
                    <stop offset="0%" stop-color="#fef3c7"/>
                    <stop offset="50%" stop-color="#f59e0b"/>
                    <stop offset="100%" stop-color="#b45309"/>
                  </linearGradient>
                </defs>
                <rect x="1" y="1" width="34" height="24" rx="5" fill="url(#chipGold)" stroke="#78350f" stroke-width="0.9"/>
                <path d="M12 1v24M24 1v24M1 9h11M24 9h11M1 17h11M24 17h11M12 13h12" stroke="#78350f" stroke-width="0.8" fill="none" opacity="0.7"/>
              </svg>
              <!-- Contactless NFC -->
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="rgba(4,47,46,0.68)" stroke-width="2" stroke-linecap="round">
                <path d="M8.5 16.5a5 5 0 0 1 0-9"/>
                <path d="M12 19a8.5 8.5 0 0 1 0-14"/>
                <path d="M15.5 21a11.5 11.5 0 0 1 0-18"/>
              </svg>
            </div>
            <span class="copy-hint">لمس برای کپی</span>
          </div>

          <div class="card-digits"><?= htmlspecialchars($formattedCard, ENT_QUOTES, 'UTF-8') ?></div>

          <div class="card-row-bot">
            <div class="card-holder">
              <small>صاحب حساب</small>
              <?= $cardHolderEsc !== '' ? $cardHolderEsc : 'پرداخت خودکار' ?>
            </div>
            <div class="triple-stripe"><span></span><span></span><span></span></div>
          </div>
        </div>

        <!-- Radar / Ripple Checking Animation -->
        <div class="radar-stage" id="radarStage">
          <div class="radar-ring"></div>
          <div class="radar-ring"></div>
          <div class="radar-ring"></div>
          <div class="radar-core" id="radarCore">
            <div class="radar-spinner"></div>
          </div>
          <div class="radar-label" id="radarLabel">در حال بررسی خودکار پیامک بانک...</div>
          <button type="button" class="reopen-link" id="reopenBtn" onclick="ejectCard()">مشاهده مجدد کارت</button>
        </div>

        <!-- Curled Thermal Paper Receipt (prints upward out of POS slot) -->
        <div class="paper-receipt" id="paperReceipt">
          <div class="rcp-brand"><?= $botBrandEsc ?></div>
          <div class="rcp-sub">رسید پرداخت خودکار • <?= $orderLabelEsc ?></div>
          <div class="rcp-row"><span>وضعیت</span><span style="color:#059669;font-weight:700">موفق</span></div>
          <div class="rcp-row"><span>تاریخ</span><span style="direction:ltr;font-variant-numeric:tabular-nums"><?= date('Y/m/d H:i') ?></span></div>
          <div class="rcp-row total"><span>مبلغ کل</span><span><?= $tomanFmt ?> تومان</span></div>
          <div class="rcp-meta">
            <span class="rcp-mask">•••• <?= htmlspecialchars($cardLast4, ENT_QUOTES, 'UTF-8') ?></span>
            <span class="rcp-paid-badge">PAID • تایید شد</span>
          </div>
          <svg class="rcp-barcode" viewBox="0 0 220 26" preserveAspectRatio="none">
            <rect x="0" y="0" width="220" height="26" fill="transparent"/>
            <g fill="#0f172a">
              <rect x="6" y="0" width="3" height="26"/><rect x="12" y="0" width="1.5" height="26"/>
              <rect x="17" y="0" width="4" height="26"/><rect x="25" y="0" width="2" height="26"/>
              <rect x="30" y="0" width="1.5" height="26"/><rect x="35" y="0" width="3.5" height="26"/>
              <rect x="42" y="0" width="2" height="26"/><rect x="48" y="0" width="4.5" height="26"/>
              <rect x="56" y="0" width="1.5" height="26"/><rect x="61" y="0" width="2.5" height="26"/>
              <rect x="67" y="0" width="4" height="26"/><rect x="75" y="0" width="2" height="26"/>
              <rect x="81" y="0" width="3" height="26"/><rect x="88" y="0" width="1.5" height="26"/>
              <rect x="93" y="0" width="4" height="26"/><rect x="101" y="0" width="2" height="26"/>
              <rect x="107" y="0" width="3.5" height="26"/><rect x="114" y="0" width="1.5" height="26"/>
              <rect x="119" y="0" width="4.5" height="26"/><rect x="127" y="0" width="2" height="26"/>
              <rect x="133" y="0" width="3" height="26"/><rect x="140" y="0" width="1.5" height="26"/>
              <rect x="145" y="0" width="2.5" height="26"/><rect x="151" y="0" width="4" height="26"/>
              <rect x="159" y="0" width="2" height="26"/><rect x="165" y="0" width="3.5" height="26"/>
              <rect x="172" y="0" width="1.5" height="26"/><rect x="177" y="0" width="4" height="26"/>
              <rect x="185" y="0" width="2" height="26"/><rect x="191" y="0" width="3" height="26"/>
              <rect x="198" y="0" width="1.5" height="26"/><rect x="203" y="0" width="4" height="26"/>
              <rect x="211" y="0" width="3" height="26"/>
            </g>
          </svg>
          <div class="rcp-id">#<?= $orderIdEsc ?></div>
        </div>
      </div>

      <!-- Matte-Black Metallic POS Terminal -->
      <div class="pos-terminal">
        <span class="rivet tl"></span><span class="rivet tr"></span>
        <span class="rivet bl"></span><span class="rivet br"></span>
        <div class="pos-slot"></div>

        <div class="pos-track" id="posTrack">
          <div class="pos-fill" id="posFill"></div>
          <span class="pos-label" id="posLabel">پس از واریز بکشید • استعلام آنی</span>
          <div class="pos-knob" id="posKnob">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" id="knobIcon">
              <path d="M5 12h14M13 6l6 6-6 6"/>
            </svg>
          </div>
        </div>
      </div>

      <!-- Exact Amount & 1-Tap Copy Strip -->
      <div class="amt-strip" id="amtStrip">
        <div class="amt-top">
          <span class="amt-title">مبلغ دقیق قابل واریز</span>
          <div class="amt-val"><?= $tomanHead ?><span class="tail"><?= $tomanTail ?></span><span class="amt-unit">تومان</span></div>
        </div>
        <div class="copy-grid">
          <button type="button" class="cbtn card-btn" onclick="copyText('<?= htmlspecialchars($rawCardDigits, ENT_QUOTES, 'UTF-8') ?>', '✅ شماره کارت کپی شد!')">کپی کارت</button>
          <button type="button" class="cbtn" onclick="copyText('<?= $finalAmount ?>', '✅ مبلغ (تومان) کپی شد!')">کپی تومان</button>
          <button type="button" class="cbtn" onclick="copyText('<?= $rialAmount ?>', '✅ مبلغ (ریال) کپی شد!')">کپی ریال</button>
        </div>
      </div>

      <!-- Timeout / Success Footer -->
      <div class="footer-action" id="footerAction">
        <div class="footer-note" id="footerNote"></div>
        <button type="button" class="close-btn" id="closeBtn" onclick="closeApp()">بستن صفحه</button>
      </div>
    </div>
  </div>

  <div class="toast" id="toast">کپی شد!</div>

<script>
const tg = (window.Telegram && window.Telegram.WebApp) ? window.Telegram.WebApp : null;
if (tg) {
  try { tg.ready(); tg.expand(); tg.enableClosingConfirmation(); } catch (e) {}
}

const TOTAL_SEC = 300;
const pollUrl   = <?= $pollBaseJs ?>;
const paidLabel = 'پرداخت تایید شد • <?= $tomanFmt ?> تومان';

const tM1 = document.getElementById('tM1');
const tM2 = document.getElementById('tM2');
const tS1 = document.getElementById('tS1');
const tS2 = document.getElementById('tS2');
const segTimer = document.getElementById('segTimer');
const progressFill = document.getElementById('progressFill');
const livePill = document.getElementById('livePill');
const liveText = document.getElementById('liveText');
const warnStrip = document.getElementById('warnStrip');

const mintCard = document.getElementById('mintCard');
const radarStage = document.getElementById('radarStage');
const radarCore = document.getElementById('radarCore');
const radarLabel = document.getElementById('radarLabel');
const reopenBtn = document.getElementById('reopenBtn');
const paperReceipt = document.getElementById('paperReceipt');

const posTrack = document.getElementById('posTrack');
const posFill  = document.getElementById('posFill');
const posKnob  = document.getElementById('posKnob');
const posLabel = document.getElementById('posLabel');
const knobIcon = document.getElementById('knobIcon');

const amtStrip = document.getElementById('amtStrip');
const footerAction = document.getElementById('footerAction');
const footerNote = document.getElementById('footerNote');
const closeBtn = document.getElementById('closeBtn');

let remaining = <?= (int) $remainingSec ?>;
let isPaid = <?= $alreadyPaidJs ?>;
let cardInserted = false;
let timerInterval = null;
let pollInterval = null;

function renderTimer() {
  const sec = Math.max(0, Math.floor(remaining));
  const mm = String(Math.floor(sec / 60)).padStart(2, '0');
  const ss = String(sec % 60).padStart(2, '0');
  tM1.textContent = mm[0];
  tM2.textContent = mm[1];
  tS1.textContent = ss[0];
  tS2.textContent = ss[1];

  const pct = Math.max(0, Math.min(1, sec / TOTAL_SEC));
  progressFill.style.transform = 'scaleX(' + pct + ')';

  if (isPaid) return;

  if (sec <= 0) {
    segTimer.className = 'seg-timer err';
    progressFill.className = 'progress-fill err';
    livePill.className = 'live-pill err';
    liveText.textContent = 'زمان تایمر به پایان رسید';
    footerNote.className = 'footer-note';
    footerNote.innerHTML = 'اگر مبلغ را واریز کرده‌اید، این صفحه را ببندید و از گزینه <b>«ارسال فیش (تایید دستی)»</b> در ربات استفاده کنید.';
    closeBtn.textContent = 'بستن صفحه';
    footerAction.classList.add('active');
    if (tg) { try { tg.disableClosingConfirmation(); } catch (e) {} }
  } else if (sec <= 60) {
    segTimer.className = 'seg-timer warn';
    progressFill.className = 'progress-fill warn';
    livePill.className = 'live-pill warn';
    liveText.textContent = 'کمتر از ۱ دقیقه باقی مانده';
  } else {
    segTimer.className = 'seg-timer';
    progressFill.className = 'progress-fill';
    livePill.className = 'live-pill';
    liveText.textContent = cardInserted ? 'در حال بررسی پیامک بانک...' : 'منتظر پیامک واریز از بانک';
  }
}

function insertCard() {
  if (isPaid || cardInserted) return;
  cardInserted = true;
  if (tg) { try { tg.HapticFeedback.impactOccurred('medium'); } catch (e) {} }
  mintCard.classList.add('inserted');
  radarStage.classList.add('active');
  posTrack.classList.add('processing');
  posLabel.textContent = 'در حال بررسی پیامک بانک...';
  knobIcon.innerHTML = '<path d="M12 2a10 10 0 1 0 10 10" />';
  liveText.textContent = 'در حال بررسی پیامک بانک...';
  pollStatus();
}

function ejectCard() {
  if (isPaid) return;
  cardInserted = false;
  mintCard.classList.remove('inserted');
  radarStage.classList.remove('active');
  posTrack.classList.remove('processing');
  posFill.style.width = '0%';
  posKnob.style.left = '4px';
  posLabel.textContent = 'پس از واریز بکشید • استعلام آنی';
  knobIcon.innerHTML = '<path d="M5 12h14M13 6l6 6-6 6"/>';
  renderTimer();
}

function showSuccess() {
  if (paperReceipt.classList.contains('printing')) return;
  isPaid = true;
  clearInterval(timerInterval);
  clearInterval(pollInterval);

  if (tg) {
    try { tg.disableClosingConfirmation(); } catch (e) {}
    try { tg.HapticFeedback.notificationOccurred('success'); } catch (e) {}
  }

  livePill.className = 'live-pill';
  liveText.textContent = 'پرداخت تایید شد!';
  progressFill.className = 'progress-fill';
  progressFill.style.transform = 'scaleX(1)';
  warnStrip.style.display = 'none';
  amtStrip.style.display = 'none';

  mintCard.classList.add('inserted');
  reopenBtn.style.display = 'none';
  radarStage.classList.add('active');
  radarCore.innerHTML = '<svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d="M5 13l4 4L19 7"/></svg>';
  radarLabel.textContent = 'پرداخت تایید شد! در حال چاپ رسید...';

  posTrack.classList.remove('processing');
  posTrack.classList.add('paid');
  posLabel.textContent = paidLabel;
  knobIcon.innerHTML = '<path d="M5 13l4 4L19 7"/>';

  setTimeout(() => {
    radarStage.classList.remove('active');
    paperReceipt.classList.add('printing');
    footerNote.className = 'footer-note ok';
    footerNote.textContent = '✅ اشتراک شما ساخته شد و در چت ربات ارسال گردید.';
    closeBtn.textContent = 'بستن و مشاهده اشتراک';
    footerAction.classList.add('active');
  }, 650);

  setTimeout(closeApp, 3800);
}

function closeApp() {
  if (tg) {
    try { tg.disableClosingConfirmation(); tg.close(); return; } catch (e) {}
  }
  window.close();
}

function showToast(msg) {
  const t = document.getElementById('toast');
  t.textContent = msg;
  t.classList.add('show');
  setTimeout(() => t.classList.remove('show'), 1800);
}

function copyText(val, msg) {
  if (tg) { try { tg.HapticFeedback.impactOccurred('light'); } catch (e) {} }
  if (navigator.clipboard && navigator.clipboard.writeText) {
    navigator.clipboard.writeText(val).then(() => showToast(msg)).catch(() => fallbackCopy(val, msg));
  } else {
    fallbackCopy(val, msg);
  }
}

function fallbackCopy(val, msg) {
  const ta = document.createElement('textarea');
  ta.value = val;
  ta.style.position = 'fixed';
  ta.style.opacity = '0';
  document.body.appendChild(ta);
  ta.focus();
  ta.select();
  try { document.execCommand('copy'); showToast(msg); } catch (e) {}
  document.body.removeChild(ta);
}

// Draggable & clickable POS slider knob
(function setupSlider() {
  let dragging = false;
  let startX = 0;
  let moved = 0;

  function maxSlide() {
    return Math.max(0, posTrack.clientWidth - 52);
  }

  function onStart(clientX) {
    if (isPaid || cardInserted) return;
    dragging = true;
    startX = clientX;
    moved = 0;
    posKnob.style.transition = 'none';
    posFill.style.transition = 'none';
  }

  function onMove(clientX) {
    if (!dragging) return;
    const max = maxSlide();
    const dx = Math.max(0, Math.min(max, clientX - startX));
    moved = Math.max(moved, dx);
    posKnob.style.left = (4 + dx) + 'px';
    posFill.style.width = ((dx + 26) / posTrack.clientWidth * 100) + '%';
  }

  function onEnd(clientX) {
    if (!dragging) return;
    dragging = false;
    posKnob.style.transition = '';
    posFill.style.transition = '';
    const max = maxSlide();
    const dx = Math.max(0, Math.min(max, clientX - startX));
    if (dx >= max * 0.55 || moved < 8) {
      insertCard();
    } else {
      posKnob.style.left = '4px';
      posFill.style.width = '0%';
    }
  }

  posKnob.addEventListener('touchstart', e => onStart(e.touches[0].clientX), { passive: true });
  window.addEventListener('touchmove', e => { if (dragging) onMove(e.touches[0].clientX); }, { passive: true });
  window.addEventListener('touchend', e => { if (dragging) onEnd(e.changedTouches[0].clientX); });

  posKnob.addEventListener('mousedown', e => onStart(e.clientX));
  window.addEventListener('mousemove', e => { if (dragging) onMove(e.clientX); });
  window.addEventListener('mouseup', e => { if (dragging) onEnd(e.clientX); });

  posTrack.addEventListener('click', () => {
    if (!isPaid && !cardInserted && moved < 8) insertCard();
  });
})();

function pollStatus() {
  if (isPaid) return;
  fetch(pollUrl + '&_t=' + Date.now(), { cache: 'no-store' })
    .then(r => r.json())
    .then(d => {
      if (!d || !d.ok) return;
      if (typeof d.remaining === 'number') {
        remaining = d.remaining;
        renderTimer();
      }
      if (d.paid === true) {
        showSuccess();
      }
    })
    .catch(() => {});
}

if (isPaid) {
  renderTimer();
  showSuccess();
} else {
  renderTimer();
  timerInterval = setInterval(() => {
    if (remaining > 0) {
      remaining--;
      renderTimer();
    }
  }, 1000);
  pollInterval = setInterval(pollStatus, 2500);
  document.addEventListener('visibilitychange', () => {
    if (!document.hidden) pollStatus();
  });
}
</script>
</body>
</html>
