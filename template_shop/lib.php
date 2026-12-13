<?php
/**
 * KashiShop — Core Library (DB, Telegram Colored+Premium UI, Live USD, Stock Delivery, SMS Parser)
 */

declare(strict_types=1);

function sdb(): PDO
{
    global $pdo;
    return $pdo;
}

function sh(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function sfmt(int|float $n): string
{
    return number_format((int) $n) . ' تومان';
}

function s_norm_digits(string $s): string
{
    $fa = ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'];
    $ar = ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'];
    $en = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'];
    return str_replace($ar, $en, str_replace($fa, $en, $s));
}

function s_parse_int(string $s): int
{
    $c = preg_replace('/[^0-9]/', '', s_norm_digits($s));
    return $c === '' ? 0 : (int) $c;
}

function s_get(string $k, string $default = ''): string
{
    static $cache = [];
    if (array_key_exists($k, $cache)) {
        return $cache[$k];
    }
    $st = sdb()->prepare('SELECT v FROM settings WHERE k = ? LIMIT 1');
    $st->execute([$k]);
    $row = $st->fetch();
    $val = ($row && $row['v'] !== null) ? (string) $row['v'] : $default;
    $cache[$k] = $val;
    return $val;
}

function s_set(string $k, string $v): void
{
    sdb()->prepare('INSERT INTO settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)')->execute([$k, $v]);
}

function s_user_ensure(int $uid, ?string $un = null, ?string $fn = null): array
{
    $st = sdb()->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
    $st->execute([$uid]);
    $u = $st->fetch();
    if (!$u) {
        sdb()->prepare('INSERT INTO users (id, username, first_name) VALUES (?, ?, ?)')->execute([$uid, $un, $fn]);
        $st->execute([$uid]);
        $u = $st->fetch();
    } elseif ($un !== null || $fn !== null) {
        sdb()->prepare('UPDATE users SET username = COALESCE(?, username), first_name = COALESCE(?, first_name) WHERE id = ?')->execute([$un, $fn, $uid]);
    }
    return $u;
}

function s_set_step(int $uid, string $step, ?array $data = null): void
{
    $json = $data !== null ? json_encode($data, JSON_UNESCAPED_UNICODE) : null;
    sdb()->prepare('UPDATE users SET step = ?, step_data = ? WHERE id = ?')->execute([$step, $json, $uid]);
}

function s_http_json(string $url): ?array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT        => 4,
        CURLOPT_CONNECTTIMEOUT => 2,
        CURLOPT_HTTPHEADER     => [
            'Accept: application/json',
            'User-Agent: Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 Chrome/126.0 Safari/537.36',
        ],
    ]);
    $raw  = @curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if (!is_string($raw) || $raw === '' || $code >= 400) {
        return null;
    }
    $d = json_decode($raw, true);
    return is_array($d) ? $d : null;
}

function s_live_usd(): array
{
    $cacheFile = __DIR__ . '/storage/usd_cache.json';
    $cached = is_file($cacheFile) ? json_decode((string) @file_get_contents($cacheFile), true) : null;
    if (is_array($cached) && !empty($cached['toman']) && (time() - (int) ($cached['ts'] ?? 0)) < 180) {
        return $cached;
    }

    $toman = 0;
    if ($toman <= 0) {
        $j = s_http_json('https://call1.tgju.org/ajax.json');
        $rial = (int) preg_replace('/[^0-9]/', '', (string) ($j['current']['price_dollar_rl']['p'] ?? ''));
        if ($rial > 100000) {
            $toman = (int) round($rial / 10);
        }
    }
    if ($toman <= 0) {
        $j = s_http_json('https://api.wallex.ir/v1/markets');
        $v = (float) ($j['result']['symbols']['USDTTMN']['stats']['lastPrice'] ?? 0);
        if ($v > 10000) {
            $toman = (int) round($v);
        }
    }
    if ($toman <= 0) {
        $j = s_http_json('https://api.nobitex.ir/market/stats?srcCurrency=usdt&dstCurrency=rls');
        $r = (float) ($j['stats']['usdt-rls']['latest'] ?? 0);
        if ($r > 100000) {
            $toman = (int) round($r / 10);
        }
    }
    if ($toman <= 0) {
        $j = s_http_json('https://api.tetherland.com/currencies');
        $v = (float) ($j['data']['currencies']['USDT']['price'] ?? 0);
        if ($v > 10000) {
            $toman = (int) round($v);
        }
    }
    if ($toman > 0) {
        $res = ['ok' => true, 'toman' => $toman, 'time' => date('H:i'), 'ts' => time()];
        if (!is_dir(__DIR__ . '/storage')) {
            @mkdir(__DIR__ . '/storage', 0775, true);
        }
        @file_put_contents($cacheFile, json_encode($res, JSON_UNESCAPED_UNICODE));
        return $res;
    }
    return is_array($cached) ? $cached : ['ok' => false, 'toman' => 0, 'time' => date('H:i')];
}

function s_usd_line(): string
{
    if (s_get('show_usd_rate', '1') !== '1') {
        return '';
    }
    $u = s_live_usd();
    if (!empty($u['ok']) && (int) $u['toman'] > 0) {
        return "\n💵 نرخ لحظه‌ای دلار: <code>" . number_format((int) $u['toman']) . "</code> تومان (<code>{$u['time']}</code>)";
    }
    return '';
}

function s_style_buttons(array $rm): array
{
    if (empty($rm['inline_keyboard']) || !is_array($rm['inline_keyboard'])) {
        return $rm;
    }
    $danger  = ['حذف', 'لغو', 'انصراف', 'رد', 'بن', 'ناموجود', '🗑', '❌', '🚫'];
    $success = ['خرید', 'پرداخت', 'شارژ', 'تایید', 'افزودن', 'تحویل', 'سفارش', '✅', '💳', '➕', '🛒'];
    foreach ($rm['inline_keyboard'] as $ri => $row) {
        foreach ($row as $bi => $btn) {
            if (!is_array($btn) || !empty($btn['style'])) {
                continue;
            }
            $lbl = (string) ($btn['text'] ?? '');
            $st  = 'primary';
            foreach ($danger as $kw) {
                if (mb_stripos($lbl, $kw) !== false) {
                    $st = 'danger';
                    break;
                }
            }
            if ($st === 'primary') {
                foreach ($success as $kw) {
                    if (mb_stripos($lbl, $kw) !== false) {
                        $st = 'success';
                        break;
                    }
                }
            }
            $rm['inline_keyboard'][$ri][$bi]['style'] = $st;
        }
    }
    return $rm;
}

function stg(string $method, array $params = []): array
{
    global $APIKEY;
    if (!empty($params['reply_markup']) && is_string($params['reply_markup'])) {
        $d = json_decode($params['reply_markup'], true);
        if (is_array($d) && !empty($d['inline_keyboard'])) {
            $params['reply_markup'] = json_encode(s_style_buttons($d), JSON_UNESCAPED_UNICODE);
        }
    }
    $ch = curl_init("https://api.telegram.org/bot{$APIKEY}/{$method}");
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $params,
        CURLOPT_TIMEOUT        => 15,
    ]);
    $raw = @curl_exec($ch);
    curl_close($ch);
    $dec = json_decode((string) $raw, true);
    return is_array($dec) ? $dec : ['ok' => false];
}

function stg_send(int|string $chatId, string $text, ?array $rm = null): array
{
    $p = ['chat_id' => $chatId, 'text' => $text, 'parse_mode' => 'HTML', 'disable_web_page_preview' => true];
    if ($rm !== null) {
        $p['reply_markup'] = json_encode(s_style_buttons($rm), JSON_UNESCAPED_UNICODE);
    }
    return stg('sendMessage', $p);
}

function stg_edit(int|string $chatId, int $msgId, string $text, ?array $rm = null): array
{
    $p = ['chat_id' => $chatId, 'message_id' => $msgId, 'text' => $text, 'parse_mode' => 'HTML', 'disable_web_page_preview' => true];
    if ($rm !== null) {
        $p['reply_markup'] = json_encode(s_style_buttons($rm), JSON_UNESCAPED_UNICODE);
    }
    return stg('editMessageText', $p);
}

function stg_edit_caption(int|string $chatId, int $msgId, string $caption, ?array $rm = null): array
{
    $p = ['chat_id' => $chatId, 'message_id' => $msgId, 'caption' => $caption, 'parse_mode' => 'HTML'];
    if ($rm !== null) {
        $p['reply_markup'] = json_encode(s_style_buttons($rm), JSON_UNESCAPED_UNICODE);
    }
    return stg('editMessageCaption', $p);
}

function s_gen_unique_amount(int $base): int
{
    for ($i = 0; $i < 40; $i++) {
        $cand = $base + random_int(101, 999);
        $st = sdb()->prepare("SELECT 1 FROM invoices WHERE status IN ('pending','waiting_admin') AND unique_amount = ? AND expires_at > NOW() LIMIT 1");
        $st->execute([$cand]);
        if (!$st->fetchColumn()) {
            return $cand;
        }
    }
    return $base + random_int(1001, 2999);
}

/**
 * Atomically claims 1 unsold stock item (Email / Password / 2FA / Extra) for a product,
 * creates an order, and delivers it cleanly with one-tap copy buttons!
 */
function s_deliver_product(int $userId, array $product, int $paidAmount, string $orderCode): array
{
    global $adminnumber;
    $pdo = sdb();
    $prodId = (int) $product['id'];

    if ($product['delivery_type'] === 'manual') {
        $pdo->prepare(
            "INSERT INTO orders (order_code, user_id, product_id, product_title, amount_toman, status)
             VALUES (?, ?, ?, ?, ?, 'pending_manual')"
        )->execute([$orderCode, $userId, $prodId, $product['title'], $paidAmount]);

        stg_send(
            $userId,
            "✅ <b>سفارش شما ثبت شد!</b>\n"
            . "━━━━━━━━━━━━━━━━━━━━\n"
            . "🛍 محصول: <b>" . sh((string) $product['title']) . "</b>\n"
            . "💰 مبلغ: <code>" . sfmt($paidAmount) . "</code>\n"
            . "🧾 کد سفارش: <code>{$orderCode}</code>\n\n"
            . "⏳ این محصول به‌صورت دستی توسط ادمین تحویل داده می‌شود؛ به‌زودی اطلاعات برایتان ارسال خواهد شد.",
            ['inline_keyboard' => [[['text' => '🏠 صفحه اصلی', 'callback_data' => 's_home']]]]
        );

        stg_send(
            (int) $adminnumber,
            "🔔 <b>سفارش جدید (نیاز به تحویل دستی)</b>\n"
            . "👤 مشتری: <code>{$userId}</code>\n"
            . "🛍 محصول: <b>" . sh((string) $product['title']) . "</b>\n"
            . "💰 مبلغ: <code>" . sfmt($paidAmount) . "</code>\n"
            . "🧾 کد سفارش: <code>{$orderCode}</code>"
        );
        return ['ok' => true, 'manual' => true];
    }

    // Atomic stock claim
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare("SELECT * FROM stock_items WHERE product_id = ? AND is_sold = 0 ORDER BY id ASC LIMIT 1 FOR UPDATE");
        $st->execute([$prodId]);
        $item = $st->fetch();

        if (!$item) {
            $pdo->rollBack();
            // Refund to customer wallet if out of stock during payment
            $pdo->prepare('UPDATE users SET balance = balance + ? WHERE id = ?')->execute([$paidAmount, $userId]);
            stg_send(
                $userId,
                "⚠️ موجودی انبار محصول <b>" . sh((string) $product['title']) . "</b> به اتمام رسید.\n"
                . "💰 مبلغ <code>" . sfmt($paidAmount) . "</code> به کیف پول شما برگشت داده شد.",
                ['inline_keyboard' => [[['text' => '🏠 صفحه اصلی', 'callback_data' => 's_home']]]]
            );
            return ['ok' => false, 'out_of_stock' => true];
        }

        $payloadLines = [];
        $copyBtns = [];
        if (!empty($item['email'])) {
            $payloadLines[] = "📧 <b>ایمیل / نام کاربری:</b> <code>" . sh((string) $item['email']) . "</code>";
            $copyBtns[] = ['text' => '📋 کپی ایمیل', 'copy_text' => ['text' => (string) $item['email']], 'style' => 'primary'];
        }
        if (!empty($item['password'])) {
            $payloadLines[] = "🔑 <b>رمز عبور:</b> <code>" . sh((string) $item['password']) . "</code>";
            $copyBtns[] = ['text' => '📋 کپی رمز عبور', 'copy_text' => ['text' => (string) $item['password']], 'style' => 'primary'];
        }
        if (!empty($item['twofa'])) {
            $payloadLines[] = "🔐 <b>کد 2FA / بکاپ:</b> <code>" . sh((string) $item['twofa']) . "</code>";
            $copyBtns[] = ['text' => '📋 کپی کد 2FA', 'copy_text' => ['text' => (string) $item['twofa']], 'style' => 'success'];
        }
        if (!empty($item['extra_note'])) {
            $payloadLines[] = "📝 <b>توضیحات / لایسنس:</b>\n<code>" . sh((string) $item['extra_note']) . "</code>";
        }
        $deliveredText = implode("\n", $payloadLines);

        $pdo->prepare(
            "INSERT INTO orders (order_code, user_id, product_id, product_title, amount_toman, stock_item_id, delivered_payload, status)
             VALUES (?, ?, ?, ?, ?, ?, ?, 'delivered')"
        )->execute([$orderCode, $userId, $prodId, $product['title'], $paidAmount, (int) $item['id'], $deliveredText]);
        $orderId = (int) $pdo->lastInsertId();

        $pdo->prepare("UPDATE stock_items SET is_sold = 1, sold_to_user_id = ?, sold_order_id = ?, sold_at = NOW() WHERE id = ?")
            ->execute([$userId, $orderId, (int) $item['id']]);

        $remStmt = $pdo->prepare('SELECT COUNT(*) FROM stock_items WHERE product_id = ? AND is_sold = 0');
        $remStmt->execute([$prodId]);
        $remStock = (int) $remStmt->fetchColumn();

        $pdo->commit();

        $kbRows = [];
        foreach (array_chunk($copyBtns, 2) as $chunk) {
            $kbRows[] = $chunk;
        }
        $kbRows[] = [['text' => '📦 سفارش‌های من', 'callback_data' => 's_orders'], ['text' => '🏠 صفحه اصلی', 'callback_data' => 's_home']];

        stg_send(
            $userId,
            "🎉 <b>خرید شما با موفقیت انجام و تحویل داده شد!</b>\n"
            . "━━━━━━━━━━━━━━━━━━━━\n"
            . "🛍 محصول: <b>" . sh((string) $product['title']) . "</b>\n"
            . "🧾 کد سفارش: <code>{$orderCode}</code>\n"
            . "━━━━━━━━━━━━━━━━━━━━\n"
            . $deliveredText . "\n\n"
            . "💡 این اطلاعات در بخش «📦 سفارش‌های من» نیز ذخیره شده است.",
            ['inline_keyboard' => $kbRows]
        );

        stg_send(
            (int) $adminnumber,
            "💰 <b>فروش جدید (تحویل آنی از انبار)</b>\n"
            . "👤 مشتری: <code>{$userId}</code>\n"
            . "🛍 محصول: <b>" . sh((string) $product['title']) . "</b>\n"
            . "💵 مبلغ: <code>" . sfmt($paidAmount) . "</code>\n"
            . "📦 موجودی باقی‌مانده انبار: <b>{$remStock}</b>"
            . ($remStock === 0 ? "\n\n⚠️ <b>هشدار: موجودی این محصول به اتمام رسید!</b>" : '')
        );

        return ['ok' => true, 'order_id' => $orderId];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('KashiShop deliver error: ' . $e->getMessage());
        return ['ok' => false, 'error' => $e->getMessage()];
    }
}

function s_parse_bank_sms(string $rawSms): array
{
    $text = s_norm_digits($rawSms);
    $depKw = ['واریز', 'انتقال به', 'دریافت', 'بستانکار', 'شبا', 'پایا', 'ساتنا', 'افزایش موجودی', 'واریز شد', 'واریزی'];
    $debKw = ['برداشت', 'خرید', 'کسر', 'بدهکار', 'انتقال از', 'پرداخت قبض', 'کارمزد'];

    $hasDep = false;
    foreach ($depKw as $kw) {
        if (mb_stripos($text, $kw) !== false) {
            $hasDep = true;
            break;
        }
    }
    if (!$hasDep && preg_match('/\+\s*[0-9][0-9,٬\.]{3,}/u', $text)) {
        $hasDep = true;
    }
    if (!$hasDep) {
        return ['is_deposit' => false, 'amounts' => [], 'reason' => 'کلمه واریز یافت نشد'];
    }
    foreach ($debKw as $dk) {
        if (mb_stripos($text, $dk) !== false && mb_stripos($text, 'واریز') === false && mb_stripos($text, 'انتقال به') === false) {
            return ['is_deposit' => false, 'amounts' => [], 'reason' => 'پیامک برداشت شناسایی شد'];
        }
    }

    $cleaned = preg_replace('/(مانده|موجودی|موجودي)[^\r\n]{0,40}/iu', ' ', $text);
    preg_match_all('/(?<![0-9])[0-9]{1,3}(?:[,٬][0-9]{3})+(?![0-9])|(?<![0-9])[0-9]{4,12}(?![0-9])/u', $cleaned, $m);
    $cands = [];
    foreach (($m[0] ?? []) as $n) {
        $d = preg_replace('/[^0-9]/', '', $n);
        if ($d !== '' && strlen($d) <= 12 && (int) $d >= 1000) {
            $cands[] = (int) $d;
        }
    }
    return ['is_deposit' => true, 'amounts' => array_values(array_unique($cands)), 'reason' => 'ok'];
}
