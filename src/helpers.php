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
