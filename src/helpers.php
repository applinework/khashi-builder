<?php
declare(strict_types=1);

/**
 * Shared formatting, validation, and Iranian bank SMS parsing helpers.
 */

function h(string $str): string
{
    return htmlspecialchars($str, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function fmt_toman(int|float $amount): string
{
    return number_format((int) $amount) . ' تومان';
}

function normalize_digits(string $str): string
{
    $persian = ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'];
    $arabic  = ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'];
    $latin   = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'];
    return str_replace($arabic, $latin, str_replace($persian, $latin, $str));
}

function parse_int_input(string $str): int
{
    $clean = preg_replace('/[^0-9]/', '', normalize_digits($str));
    return $clean === '' ? 0 : (int) $clean;
}

function is_valid_bot_token_format(string $token): bool
{
    return (bool) preg_match('/^[0-9]{6,15}:[A-Za-z0-9_-]{30,60}$/', trim($token));
}

function days_left(string $expiresAt): int
{
    $diff = strtotime($expiresAt) - time();
    if ($diff <= 0) {
        return 0;
    }
    return (int) ceil($diff / 86400);
}

/**
 * Generates a unique Toman amount (+101..+999) that doesn't collide with any pending invoice.
 */
function generate_unique_amount(int $baseAmount): int
{
    $pdo = db();
    for ($i = 0; $i < 40; $i++) {
        $suffix = random_int(101, 999);
        $candidate = $baseAmount + $suffix;
        $stmt = $pdo->prepare(
            "SELECT 1 FROM wallet_invoices
             WHERE status IN ('pending', 'waiting_admin')
               AND unique_amount = ?
               AND expires_at > NOW()
             LIMIT 1"
        );
        $stmt->execute([$candidate]);
        if (!$stmt->fetchColumn()) {
            return $candidate;
        }
    }
    return $baseAmount + random_int(1001, 2999);
}

function kb_http_get_json(string $url, int $timeout = 4): ?array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_CONNECTTIMEOUT => 2,
        CURLOPT_HTTPHEADER     => [
            'Accept: application/json',
            'User-Agent: Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 Chrome/126.0 Safari/537.36',
        ],
    ]);
    $raw = @curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if (!is_string($raw) || $raw === '' || $code >= 400) {
        return null;
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : null;
}

/**
 * Fetches live USD/USDT rate in Toman (cached for 3 minutes so bot responses stay instant).
 * Uses a multi-source waterfall (TGJU -> Wallex -> Nobitex -> Tetherland -> Ramzinex)
 * so it works reliably from both Iranian and European/Contabo VPS servers.
 */
function get_live_usd_toman(bool $forceRefresh = false): array
{
    $cacheFile = (defined('STORAGE_DIR') ? STORAGE_DIR : sys_get_temp_dir()) . '/usd_rate_cache.json';
    $cached = is_file($cacheFile) ? json_decode((string) @file_get_contents($cacheFile), true) : null;

    if (!$forceRefresh && is_array($cached) && !empty($cached['toman']) && (time() - (int) ($cached['ts'] ?? 0)) < 180) {
        return $cached;
    }

    $toman  = 0;
    $source = '';

    // 1. TGJU live dollar feed (works reliably from EU/US servers)
    if ($toman <= 0) {
        $j = kb_http_get_json('https://call1.tgju.org/ajax.json');
        $rawP = (string) ($j['current']['price_dollar_rl']['p'] ?? '');
        $rial = (int) preg_replace('/[^0-9]/', '', $rawP);
        if ($rial > 100000) {
            $toman  = (int) round($rial / 10);
            $source = 'TGJU';
        }
    }

    // 2. Wallex USDT/TMN public API
    if ($toman <= 0) {
        $j = kb_http_get_json('https://api.wallex.ir/v1/markets');
        $val = (float) ($j['result']['symbols']['USDTTMN']['stats']['lastPrice'] ?? 0);
        if ($val > 10000) {
            $toman  = (int) round($val);
            $source = 'Wallex';
        }
    }

    // 3. Nobitex USDT/RLS public API
    if ($toman <= 0) {
        $j = kb_http_get_json('https://api.nobitex.ir/market/stats?srcCurrency=usdt&dstCurrency=rls');
        $latestRial = (float) ($j['stats']['usdt-rls']['latest'] ?? 0);
        if ($latestRial > 100000) {
            $toman  = (int) round($latestRial / 10);
            $source = 'Nobitex';
        }
    }

    // 4. Tetherland public API
    if ($toman <= 0) {
        $j = kb_http_get_json('https://api.tetherland.com/currencies');
        $val = (float) ($j['data']['currencies']['USDT']['price'] ?? 0);
        if ($val > 10000) {
            $toman  = (int) round($val);
            $source = 'Tetherland';
        }
    }

    // 5. Ramzinex USDT/IRR public API
    if ($toman <= 0) {
        $j = kb_http_get_json('https://publicapi.ramzinex.com/exchange/api/v1.0/exchange/pairs/11');
        $rial = (float) ($j['data']['buy'] ?? 0);
        if ($rial > 100000) {
            $toman  = (int) round($rial / 10);
            $source = 'Ramzinex';
        }
    }

    if ($toman > 0) {
        $result = [
            'ok'     => true,
            'toman'  => $toman,
            'source' => $source,
            'time'   => date('H:i'),
            'ts'     => time(),
        ];
        @file_put_contents($cacheFile, json_encode($result, JSON_UNESCAPED_UNICODE));
        return $result;
    }

    if (is_array($cached) && !empty($cached['toman'])) {
        return $cached;
    }

    return ['ok' => false, 'toman' => 0, 'source' => '-', 'time' => date('H:i'), 'ts' => time()];
}

function format_live_usd_line(): string
{
    $usd = get_live_usd_toman();
    if (!empty($usd['ok']) && (int) $usd['toman'] > 0) {
        return "💵 نرخ لحظه‌ای دلار: <code>" . number_format((int) $usd['toman']) . "</code> تومان (بروزرسانی <code>{$usd['time']}</code>)";
    }
    return "💵 نرخ لحظه‌ای دلار: <i>در دسترس نیست</i>";
}

/**
 * Parses an Iranian bank SMS and returns candidate deposit amounts (integers)
 * ONLY if the SMS represents an incoming deposit (not a withdrawal/purchase).
 */
function parse_bank_sms_deposits(string $rawSms): array
{
    $text = normalize_digits($rawSms);
    $depositKeywords = ['واریز', 'انتقال به', 'دریافت', 'بستانکار', 'شبا', 'پایا', 'ساتنا', 'افزایش موجودی', 'واریز شد', 'واریزی'];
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
