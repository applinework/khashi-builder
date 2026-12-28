<?php
/**
 * KashiShop — Core Library
 * DB, All-Colored Telegram UI, Live USD Pricing, Stock/File/CustomInput Delivery,
 * Warranty Replacement, Stock Alerts, Referrals, Report Channel, SQL Backup & SMS Parser.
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
    $st = sdb()->prepare('SELECT v FROM settings WHERE k = ? LIMIT 1');
    $st->execute([$k]);
    $row = $st->fetch();
    return ($row && $row['v'] !== null) ? (string) $row['v'] : $default;
}

function s_set(string $k, string $v): void
{
    sdb()->prepare('INSERT INTO settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)')->execute([$k, $v]);
}

function s_user_ensure(int $uid, ?string $un = null, ?string $fn = null, ?int $refBy = null): array
{
    $st = sdb()->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
    $st->execute([$uid]);
    $u = $st->fetch();
    if (!$u) {
        $validRef = ($refBy !== null && $refBy > 0 && $refBy !== $uid) ? $refBy : null;
        if ($validRef !== null) {
            $chk = sdb()->prepare('SELECT id FROM users WHERE id = ? LIMIT 1');
            $chk->execute([$validRef]);
            if (!$chk->fetchColumn()) {
                $validRef = null;
            }
        }
        sdb()->prepare('INSERT INTO users (id, username, first_name, referred_by) VALUES (?, ?, ?, ?)')->execute([$uid, $un, $fn, $validRef]);
        if ($validRef !== null) {
            sdb()->prepare('UPDATE users SET referral_count = referral_count + 1 WHERE id = ?')->execute([$validRef]);
            @stg_send($validRef, "🎉 یک کاربر جدید با لینک دعوت شما وارد فروشگاه شد!\nدرصد پورسانت شما از هر خرید او به‌صورت خودکار به کیف پولتان واریز می‌شود.");
        }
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
    $j = s_http_json('https://call1.tgju.org/ajax.json');
    $rial = (int) preg_replace('/[^0-9]/', '', (string) ($j['current']['price_dollar_rl']['p'] ?? ''));
    if ($rial > 100000) {
        $toman = (int) round($rial / 10);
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

function s_product_unit_price(array $p): int
{
    $usd = isset($p['price_usd']) ? (float) $p['price_usd'] : 0.0;
    if ($usd > 0) {
        $rateInfo = s_live_usd();
        $rate = !empty($rateInfo['toman']) ? (int) $rateInfo['toman'] : (int) s_get('fallback_usd_toman', '85000');
        if ($rate <= 0) {
            $rate = 85000;
        }
        return max(1000, (int) (round(($usd * $rate) / 1000) * 1000));
    }
    return max(0, (int) ($p['price_toman'] ?? 0));
}

function s_product_price_str(array $p, int $qty = 1): string
{
    $unit = s_product_unit_price($p);
    $tot  = $unit * max(1, $qty);
    $usd  = isset($p['price_usd']) ? (float) $p['price_usd'] : 0.0;
    if ($usd > 0) {
        $usdTot = rtrim(rtrim(number_format($usd * max(1, $qty), 2, '.', ''), '0'), '.');
        return sfmt($tot) . " (\${$usdTot})";
    }
    return sfmt($tot);
}

function s_style_buttons(array $rm): array
{
    if (empty($rm['inline_keyboard']) || !is_array($rm['inline_keyboard'])) {
        return $rm;
    }
    $danger  = ['حذف', 'لغو', 'انصراف', 'رد', 'بن', 'ناموجود', 'خرابی', 'بستن', 'مسدود', 'خاموش', '🗑', '❌', '🚫', '🚨'];
    $success = ['خرید', 'پرداخت', 'شارژ', 'تایید', 'افزودن', 'تحویل', 'سفارش', 'تعویض', 'موجود شد', 'روشن', 'عضو شدم', 'بکاپ', 'کد هدیه', 'ایمپورت', '✅', '💳', '➕', '🛒', '⚡', '🔔'];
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
        CURLOPT_TIMEOUT        => 20,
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

function stg_photo(int|string $chatId, string $fileId, string $caption, ?array $rm = null): array
{
    $p = ['chat_id' => $chatId, 'photo' => $fileId, 'caption' => $caption, 'parse_mode' => 'HTML'];
    if ($rm !== null) {
        $p['reply_markup'] = json_encode(s_style_buttons($rm), JSON_UNESCAPED_UNICODE);
    }
    return stg('sendPhoto', $p);
}

function stg_doc(int|string $chatId, string $fileId, string $caption, ?array $rm = null): array
{
    $p = ['chat_id' => $chatId, 'document' => $fileId, 'caption' => $caption, 'parse_mode' => 'HTML'];
    if ($rm !== null) {
        $p['reply_markup'] = json_encode(s_style_buttons($rm), JSON_UNESCAPED_UNICODE);
    }
    return stg('sendDocument', $p);
}

function s_report(string $title, string $details): void
{
    $ch = trim(s_get('report_channel', ''));
    if ($ch === '' || $ch === '0') {
        return;
    }
    $shop = sh(s_get('shop_name', 'فروشگاه'));
    $txt = "📊 <b>گزارش {$shop} — {$title}</b>\n"
        . "━━━━━━━━━━━━━━━━━━━━\n"
        . $details . "\n"
        . "━━━━━━━━━━━━━━━━━━━━\n"
        . "🕒 <code>" . date('Y/m/d H:i:s') . "</code>";
    @stg_send($ch, $txt);
}

function s_check_force_join(int $userId): bool
{
    $chan = trim(s_get('force_join_channel', ''));
    if ($chan === '') {
        return true;
    }
    $r = stg('getChatMember', ['chat_id' => $chan, 'user_id' => $userId]);
    if (empty($r['ok']) || empty($r['result']['status'])) {
        return true; // fail open if bot is not admin
    }
    $st = (string) $r['result']['status'];
    if (in_array($st, ['creator', 'administrator', 'member'], true)) {
        return true;
    }
    return $st === 'restricted' && !empty($r['result']['is_member']);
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

function s_credit_referral(int $buyerId, int $paidAmount, string $orderCode): void
{
    $reward = (int) s_get('referral_reward_toman', '20000');
    if ($reward <= 0 || $paidAmount <= 0) {
        return;
    }
    $st = sdb()->prepare('SELECT referred_by FROM users WHERE id = ? LIMIT 1');
    $st->execute([$buyerId]);
    $refId = (int) ($st->fetchColumn() ?: 0);
    if ($refId <= 0 || $refId === $buyerId) {
        return;
    }
    sdb()->prepare('UPDATE users SET balance = balance + ?, referral_earnings = referral_earnings + ? WHERE id = ?')
        ->execute([$reward, $reward, $refId]);
    @stg_send(
        $refId,
        "💰 <b>پاداش دعوت شما واریز شد!</b>\n"
        . "━━━━━━━━━━━━━━━━━━━━\n"
        . "🛍 خرید از زیرمجموعه شما (فاکتور <code>{$orderCode}</code>)\n"
        . "💵 مبلغ پاداش ثابت: <code>" . sfmt($reward) . "</code>\n"
        . "✅ مبلغ به کیف پول شما اضافه شد.",
        ['inline_keyboard' => [[['text' => '🤝 پنل زیرمجموعه‌گیری', 'callback_data' => 's_referral', 'style' => 'success']]]]
    );
    s_report('پاداش زیرمجموعه', "👤 معرف: <code>{$refId}</code>\n🛒 خریدار: <code>{$buyerId}</code>\n💰 پاداش: <code>" . sfmt($reward) . "</code>");
}

function s_ensure_service_hub(string $sectionKey): int
{
    $pdo = sdb();
    $isTg = ($sectionKey === 'telegram');
    $catTitle = $isTg ? '✈️ محصولات و خدمات تلگرام' : '📸 خدمات اینستاگرام و شبکه‌های اجتماعی';

    $st = $pdo->prepare('SELECT id FROM categories WHERE section_key = ? LIMIT 1');
    $st->execute([$sectionKey]);
    $catId = (int) ($st->fetchColumn() ?: 0);
    if ($catId <= 0) {
        $pdo->prepare('INSERT INTO categories (title, section_key, is_active, sort_order) VALUES (?, ?, 1, ?)')->execute([$catTitle, $sectionKey, $isTg ? 1 : 2]);
        $catId = (int) $pdo->lastInsertId();
    }

    $presets = $isTg ? [
        ['tg_prem_1m',    '⭐️ اشتراک تلگرام پریمیوم ۱ ماهه',          'آیدی تلگرام خود را (با @) ارسال کنید:'],
        ['tg_prem_3m',    '⭐️ اشتراک تلگرام پریمیوم ۳ ماهه',          'آیدی تلگرام خود را (با @) ارسال کنید:'],
        ['tg_prem_6m',    '⭐️ اشتراک تلگرام پریمیوم ۶ ماهه',          'آیدی تلگرام خود را (با @) ارسال کنید:'],
        ['tg_prem_12m',   '⭐️ اشتراک تلگرام پریمیوم ۱ ساله',          'آیدی تلگرام خود را (با @) ارسال کنید:'],
        ['tg_stars_100',  '✨ ۱۰۰ استارز تلگرام (Telegram Stars)',    'آیدی تلگرام خود را (با @) ارسال کنید:'],
        ['tg_stars_500',  '✨ ۵۰۰ استارز تلگرام (Telegram Stars)',    'آیدی تلگرام خود را (با @) ارسال کنید:'],
        ['tg_stars_1000', '✨ ۱۰۰۰ استارز تلگرام (Telegram Stars)',   'آیدی تلگرام خود را (با @) ارسال کنید:'],
        ['tg_vnum',       '📱 شماره مجازی تلگرام',                    'کشور مورد نظر یا توضیح سفارش را بنویسید:'],
    ] : [
        ['ig_bluetick',        '☑️ تیک آبی اینستاگرام (Meta Verified)',         'آیدی پیج اینستاگرام خود را ارسال کنید:'],
        ['ig_recovery',        '🔓 بازیابی پیج دیسیبل / هک‌شده اینستاگرام',     'آیدی پیج و علت بسته شدن را بنویسید:'],
        ['ig_security',        '🛡 امنیت پیج و رفع شدوبن اینستاگرام',           'آیدی پیج اینستاگرام خود را ارسال کنید:'],
        ['ig_follow_1k',       '👥 افزایش ۱۰۰۰ فالوور باکیفیت اینستاگرام',     'لینک یا آیدی پیج عمومی را بفرستید:'],
        ['ig_views',           '🚀 پکیج بازدید و لایک ریلز اینستاگرام',        'لینک پست یا ریلز اینستاگرام را ارسال کنید:'],
        ['ig_unban_copyright', '⚖️ رفع ریپورت و کپی‌رایت اینستاگرام',          'آیدی پیج و متن اخطار را بفرستید:'],
    ];

    $chk = $pdo->prepare('SELECT id FROM products WHERE preset_key = ? LIMIT 1');
    $ins = $pdo->prepare("INSERT INTO products (category_id, preset_key, title, price_toman, delivery_type, input_prompt, is_active) VALUES (?, ?, ?, 0, 'custom_input', ?, 0)");
    foreach ($presets as [$pkey, $ptitle, $pprompt]) {
        $chk->execute([$pkey]);
        if (!$chk->fetchColumn()) {
            $ins->execute([$catId, $pkey, $ptitle, $pprompt]);
        }
    }
    return $catId;
}

function s_format_stock_item(array $item): string
{
    $lines = [];
    if (!empty($item['email'])) {
        $lines[] = "📧 <b>ایمیل / یوزرنیم:</b> <code>" . sh((string) $item['email']) . "</code>";
    }
    if (!empty($item['password'])) {
        $lines[] = "🔑 <b>رمز عبور:</b> <code>" . sh((string) $item['password']) . "</code>";
    }
    if (!empty($item['twofa'])) {
        $lines[] = "🔐 <b>کد 2FA / بکاپ:</b> <code>" . sh((string) $item['twofa']) . "</code>";
    }
    if (!empty($item['extra_note'])) {
        $lines[] = "📝 <b>توضیحات / لایسنس:</b> <code>" . sh((string) $item['extra_note']) . "</code>";
    }
    return implode("\n", $lines);
}

/**
 * Delivers a purchased product (stock bulk/single, manual, custom_input, or file).
 */
function s_deliver_product(int $userId, array $product, int $paidAmount, string $orderCode, int $qty = 1, ?string $customerInput = null): array
{
    global $adminnumber;
    $pdo    = sdb();
    $prodId = (int) $product['id'];
    $qty    = max(1, $qty);
    $dType  = (string) ($product['delivery_type'] ?? 'stock');

    // 1. Manual or Custom Input Order
    if ($dType === 'manual' || $dType === 'custom_input') {
        $pdo->prepare(
            "INSERT INTO orders (order_code, user_id, product_id, product_title, quantity, customer_input, amount_toman, status)
             VALUES (?, ?, ?, ?, ?, ?, ?, 'pending_manual')"
        )->execute([$orderCode, $userId, $prodId, $product['title'], $qty, $customerInput, $paidAmount]);
        $orderId = (int) $pdo->lastInsertId();

        s_credit_referral($userId, $paidAmount, $orderCode);

        $inpBlock = ($customerInput !== null && $customerInput !== '')
            ? "\n📝 اطلاعات ارسالی شما: <code>" . sh($customerInput) . "</code>"
            : '';

        stg_send(
            $userId,
            "✅ <b>سفارش شما ثبت شد!</b>\n"
            . "━━━━━━━━━━━━━━━━━━━━\n"
            . "🛍 محصول: <b>" . sh((string) $product['title']) . "</b> (×{$qty})\n"
            . "💰 مبلغ: <code>" . sfmt($paidAmount) . "</code>\n"
            . "🧾 کد سفارش: <code>{$orderCode}</code>{$inpBlock}\n\n"
            . "⏳ سفارش شما در حال انجام توسط مدیریت است و به محض تکمیل برایتان ارسال می‌شود.",
            ['inline_keyboard' => [[['text' => '📦 سفارش‌های من', 'callback_data' => 's_orders', 'style' => 'primary'], ['text' => '🏠 صفحه اصلی', 'callback_data' => 's_home', 'style' => 'primary']]]]
        );

        $admMsg = "🔔 <b>سفارش جدید (تحویل دستی / سفارشی)</b>\n"
            . "━━━━━━━━━━━━━━━━━━━━\n"
            . "👤 مشتری: <code>{$userId}</code>\n"
            . "🛍 محصول: <b>" . sh((string) $product['title']) . "</b> (×{$qty})\n"
            . "💰 مبلغ: <code>" . sfmt($paidAmount) . "</code>\n"
            . "🧾 کد سفارش: <code>{$orderCode}</code>"
            . (($customerInput !== null && $customerInput !== '') ? "\n\n📝 <b>مشخصات ارسالی مشتری:</b>\n<code>" . sh($customerInput) . "</code>" : '');

        stg_send((int) $adminnumber, $admMsg, [
            'inline_keyboard' => [
                [['text' => '✉️ ارسال تحویل به مشتری', 'callback_data' => "sa_fulfill_{$orderId}", 'style' => 'success']],
            ],
        ]);
        s_report('سفارش دستی/سفارشی جدید', "👤 مشتری: <code>{$userId}</code>\n🛍 <b>" . sh((string) $product['title']) . "</b> (×{$qty})\n💰 <code>" . sfmt($paidAmount) . "</code>\n🧾 <code>{$orderCode}</code>");
        return ['ok' => true, 'order_id' => $orderId, 'manual' => true];
    }

    // 2. Direct File Delivery
    if ($dType === 'file') {
        $fileId = trim((string) ($product['file_id'] ?? ''));
        $fCap   = trim((string) ($product['file_caption'] ?? $product['description'] ?? ''));
        $payload = "📎 فایل محصول <b>" . sh((string) $product['title']) . "</b> ارسال شد.";

        $pdo->prepare(
            "INSERT INTO orders (order_code, user_id, product_id, product_title, quantity, amount_toman, delivered_payload, status)
             VALUES (?, ?, ?, ?, ?, ?, ?, 'delivered')"
        )->execute([$orderCode, $userId, $prodId, $product['title'], $qty, $paidAmount, $payload]);
        $orderId = (int) $pdo->lastInsertId();

        s_credit_referral($userId, $paidAmount, $orderCode);

        $cap = "🎉 <b>خرید شما موفق بود!</b>\n🛍 <b>" . sh((string) $product['title']) . "</b>\n🧾 کد: <code>{$orderCode}</code>"
            . ($fCap !== '' ? "\n\n" . sh($fCap) : '');
        $rm = ['inline_keyboard' => [[['text' => '📦 سفارش‌های من', 'callback_data' => 's_orders', 'style' => 'primary'], ['text' => '🏠 صفحه اصلی', 'callback_data' => 's_home', 'style' => 'primary']]]];

        if ($fileId !== '') {
            $r = stg_doc($userId, $fileId, $cap, $rm);
            if (empty($r['ok'])) {
                stg_send($userId, $cap, $rm);
            }
        } else {
            stg_send($userId, $cap . "\n\n⚠️ فایل هنوز آپلود نشده است؛ به پشتیبانی پیام دهید.", $rm);
        }
        s_report('فروش فایل دیجیتالی', "👤 مشتری: <code>{$userId}</code>\n🛍 <b>" . sh((string) $product['title']) . "</b>\n💰 <code>" . sfmt($paidAmount) . "</code>");
        return ['ok' => true, 'order_id' => $orderId];
    }

    // 3. Atomic Stock Delivery (supports single & bulk qty)
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare("SELECT * FROM stock_items WHERE product_id = ? AND is_sold = 0 ORDER BY id ASC LIMIT {$qty} FOR UPDATE");
        $st->execute([$prodId]);
        $items = $st->fetchAll();

        if (count($items) < $qty) {
            $pdo->rollBack();
            $pdo->prepare('UPDATE users SET balance = balance + ? WHERE id = ?')->execute([$paidAmount, $userId]);
            stg_send(
                $userId,
                "⚠️ موجودی انبار محصول <b>" . sh((string) $product['title']) . "</b> برای تعداد <b>{$qty}</b> کافی نبود.\n"
                . "💰 مبلغ <code>" . sfmt($paidAmount) . "</code> به کیف پول شما برگشت داده شد.",
                ['inline_keyboard' => [[['text' => '🔔 موجود شد خبرم کن', 'callback_data' => "s_alert_me_{$prodId}", 'style' => 'success'], ['text' => '🏠 صفحه اصلی', 'callback_data' => 's_home', 'style' => 'primary']]]]
            );
            return ['ok' => false, 'out_of_stock' => true];
        }

        $blocks = [];
        $copyBtns = [];
        foreach ($items as $idx => $item) {
            $numPrefix = $qty > 1 ? "<b>#". ($idx + 1) . "</b>\n" : '';
            $blocks[] = $numPrefix . s_format_stock_item($item);
            if ($qty === 1) {
                if (!empty($item['email'])) {
                    $copyBtns[] = ['text' => '📋 کپی ایمیل', 'copy_text' => ['text' => (string) $item['email']], 'style' => 'primary'];
                }
                if (!empty($item['password'])) {
                    $copyBtns[] = ['text' => '📋 کپی رمز عبور', 'copy_text' => ['text' => (string) $item['password']], 'style' => 'primary'];
                }
                if (!empty($item['twofa'])) {
                    $copyBtns[] = ['text' => '📋 کپی کد 2FA', 'copy_text' => ['text' => (string) $item['twofa']], 'style' => 'success'];
                }
            }
        }
        $deliveredText = implode("\n\n", $blocks);
        $firstItemId = (int) $items[0]['id'];

        $pdo->prepare(
            "INSERT INTO orders (order_code, user_id, product_id, product_title, quantity, amount_toman, stock_item_id, delivered_payload, status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'delivered')"
        )->execute([$orderCode, $userId, $prodId, $product['title'], $qty, $paidAmount, $firstItemId, $deliveredText]);
        $orderId = (int) $pdo->lastInsertId();

        $markStmt = $pdo->prepare("UPDATE stock_items SET is_sold = 1, sold_to_user_id = ?, sold_order_id = ?, sold_at = NOW() WHERE id = ?");
        foreach ($items as $item) {
            $markStmt->execute([$userId, $orderId, (int) $item['id']]);
        }

        $remStmt = $pdo->prepare('SELECT COUNT(*) FROM stock_items WHERE product_id = ? AND is_sold = 0');
        $remStmt->execute([$prodId]);
        $remStock = (int) $remStmt->fetchColumn();

        $pdo->commit();

        s_credit_referral($userId, $paidAmount, $orderCode);

        $kbRows = [];
        foreach (array_chunk($copyBtns, 2) as $chunk) {
            $kbRows[] = $chunk;
        }
        $kbRows[] = [['text' => '🔄 گزارش خرابی / گارانتی تعویض', 'callback_data' => "s_claim_{$orderId}", 'style' => 'danger']];
        $kbRows[] = [['text' => '📦 سفارش‌های من', 'callback_data' => 's_orders', 'style' => 'primary'], ['text' => '🏠 صفحه اصلی', 'callback_data' => 's_home', 'style' => 'primary']];

        stg_send(
            $userId,
            "🎉 <b>خرید شما با موفقیت انجام و تحویل داده شد!</b>\n"
            . "━━━━━━━━━━━━━━━━━━━━\n"
            . "🛍 محصول: <b>" . sh((string) $product['title']) . "</b> (×{$qty})\n"
            . "🧾 کد سفارش: <code>{$orderCode}</code>\n"
            . "━━━━━━━━━━━━━━━━━━━━\n"
            . $deliveredText . "\n\n"
            . "💡 این اطلاعات در بخش «📦 سفارش‌های من» نیز ذخیره شده است.",
            ['inline_keyboard' => $kbRows]
        );

        $lowTh = (int) s_get('low_stock_threshold', '2');
        $lowAlert = $remStock <= $lowTh
            ? "\n\n⚠️ <b>هشدار انبار:</b> " . ($remStock === 0 ? 'موجودی این محصول به اتمام رسید!' : "تنها {$remStock} عدد در انبار باقی مانده است!")
            : '';

        stg_send(
            (int) $adminnumber,
            "💰 <b>فروش جدید (تحویل آنی از انبار)</b>\n"
            . "👤 مشتری: <code>{$userId}</code>\n"
            . "🛍 محصول: <b>" . sh((string) $product['title']) . "</b> (×{$qty})\n"
            . "💵 مبلغ: <code>" . sfmt($paidAmount) . "</code>\n"
            . "📦 موجودی باقی‌مانده: <b>{$remStock}</b>{$lowAlert}",
            $remStock <= $lowTh ? ['inline_keyboard' => [[['text' => '➕ شارژ سریع انبار', 'callback_data' => "sa_stock_add_{$prodId}", 'style' => 'success']]]] : null
        );
        s_report('فروش موفق انبار', "👤 مشتری: <code>{$userId}</code>\n🛍 <b>" . sh((string) $product['title']) . "</b> (×{$qty})\n💰 <code>" . sfmt($paidAmount) . "</code>\n📦 باقی‌مانده: <b>{$remStock}</b>");

        return ['ok' => true, 'order_id' => $orderId];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('KashiShop deliver error: ' . $e->getMessage());
        return ['ok' => false, 'error' => $e->getMessage()];
    }
}

function s_notify_stock_waiters(int $prodId): int
{
    $st = sdb()->prepare('SELECT user_id FROM stock_alerts WHERE product_id = ?');
    $st->execute([$prodId]);
    $uids = $st->fetchAll(PDO::FETCH_COLUMN);
    if (!$uids) {
        return 0;
    }
    $ps = sdb()->prepare('SELECT title FROM products WHERE id = ? LIMIT 1');
    $ps->execute([$prodId]);
    $title = (string) ($ps->fetchColumn() ?: 'محصول');
    $sent = 0;
    foreach ($uids as $uid) {
        $r = stg_send(
            (int) $uid,
            "🔔 <b>مژده! محصول مورد نظر شما دوباره موجود شد!</b>\n\n🛍 <b>" . sh($title) . "</b>\n👇 همین الان می‌توانید آن را سفارش دهید:",
            ['inline_keyboard' => [[['text' => '🛒 مشاهده و خرید محصول', 'callback_data' => "s_prod_{$prodId}", 'style' => 'success']]]]
        );
        if (!empty($r['ok'])) {
            $sent++;
        }
    }
    sdb()->prepare('DELETE FROM stock_alerts WHERE product_id = ?')->execute([$prodId]);
    return $sent;
}

function s_create_and_send_backup(int|string $targetChatId, string $captionPrefix = '🗄 بکاپ دیتابیس فروشگاه'): bool
{
    global $APIKEY;
    $pdo = sdb();
    $tmpSql = sys_get_temp_dir() . '/kashishop_bk_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3)) . '.sql.gz';
    $gz = @gzopen($tmpSql, 'w9');
    if (!$gz) {
        return false;
    }
    gzwrite($gz, "-- KashiShop SQL Backup\n-- Date: " . date('Y-m-d H:i:s') . "\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n\n");

    $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    foreach ($tables as $t) {
        $tEsc = str_replace('`', '``', (string) $t);
        $cr = $pdo->query("SHOW CREATE TABLE `{$tEsc}`")->fetch(PDO::FETCH_NUM);
        if ($cr && !empty($cr[1])) {
            gzwrite($gz, "DROP TABLE IF EXISTS `{$tEsc}`;\n" . $cr[1] . ";\n\n");
        }
        $rows = $pdo->query("SELECT * FROM `{$tEsc}`")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $cols = '`' . implode('`,`', array_map(static fn($c) => str_replace('`', '``', (string) $c), array_keys($row))) . '`';
            $vals = implode(',', array_map(static fn($v) => $v === null ? 'NULL' : $pdo->quote((string) $v), array_values($row)));
            gzwrite($gz, "INSERT INTO `{$tEsc}` ({$cols}) VALUES ({$vals});\n");
        }
        gzwrite($gz, "\n");
    }
    gzwrite($gz, "SET FOREIGN_KEY_CHECKS=1;\n");
    gzclose($gz);

    $shopName = s_get('shop_name', 'فروشگاه');
    $caption = "{$captionPrefix}\n🛍 <b>" . sh($shopName) . "</b>\n🕒 <code>" . date('Y/m/d H:i:s') . "</code>";

    $ch = curl_init("https://api.telegram.org/bot{$APIKEY}/sendDocument");
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_TIMEOUT        => 40,
        CURLOPT_POSTFIELDS     => [
            'chat_id'    => $targetChatId,
            'document'   => new CURLFile($tmpSql, 'application/gzip', basename($tmpSql)),
            'caption'    => $caption,
            'parse_mode' => 'HTML',
        ],
    ]);
    $raw = @curl_exec($ch);
    curl_close($ch);
    @unlink($tmpSql);
    $dec = json_decode((string) $raw, true);
    return !empty($dec['ok']);
}

function s_parse_bank_sms(string $rawSms): array
{
    $text = s_norm_digits($rawSms);
    $depKw = ['واریز', 'انتقال به', 'دریافت', 'بستانکار', 'شبا', 'پایا', 'ساتنا', 'افزایش موجودی', 'واریز شد', 'واریزی', 'نشست', 'به حساب شما', 'پل'];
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
        if (mb_stripos($text, $dk) !== false && mb_stripos($text, 'واریز') === false && mb_stripos($text, 'نشست') === false && mb_stripos($text, 'انتقال به') === false) {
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
