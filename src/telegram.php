<?php
declare(strict_types=1);

/**
 * Lightweight Telegram Bot API client for KhashiBuilder.
 */

function tg_call_with_token(string $token, string $method, array $params = [], int $timeout = 15): array
{
    $url = "https://api.telegram.org/bot{$token}/{$method}";
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $params,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_CONNECTTIMEOUT => 5,
    ]);
    $raw = curl_exec($ch);
    $err = curl_error($ch);
    curl_close($ch);

    if ($raw === false) {
        return ['ok' => false, 'description' => "cURL error: {$err}"];
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : ['ok' => false, 'description' => 'Invalid JSON response'];
}

/**
 * Built-in verified Telegram Premium animated emoji pack.
 */
function builtin_premium_emoji_map(): array
{
    return [
        '⚡️' => '5386367538735104399',
        '⚡'  => '5386367538735104399',
        '🚀' => '5445284980978621387',
        '📦' => '5433653135799228968',
        '💳' => '5409048419211682843',
        '💎' => '5427009714745517609',
        '👑' => '5373012449597335010',
        '🎁' => '5424972470023104089',
        '📖' => '5334882760735598374',
        '🔗' => '5427168083074628963',
        '✅' => '5206607081334906820',
        '🔥' => '5424818078833715060',
        '⭐️' => '5438496463044752972',
        '⭐'  => '5438496463044752972',
        '🛡' => '5416117059207572332',
        '♻️' => '5375296873982604963',
        '👍' => '5368324170671202286',
        '🤝' => '5372981976804366741',
        '💬' => '5465665476971471368',
        '📝' => '5334544901428229844',
        // Reseller panel / admin screens (mapped to closest verified animated icons)
        '🖥' => '5386367538735104399',
        '🖥️' => '5386367538735104399',
        '🌐' => '5427168083074628963',
        '🧪' => '5386367538735104399',
        '🔑' => '5416117059207572332',
        '📊' => '5427009714745517609',
        '💰' => '5409048419211682843',
        '💵' => '5409048419211682843',
        '🎉' => '5424972470023104089',
        '🛒' => '5445284980978621387',
        '🔔' => '5424818078833715060',
        '🟢' => '5206607081334906820',
    ];
}

/**
 * Returns all imported custom emoji packs stored in Master DB settings.
 */
function get_imported_emoji_packs(): array
{
    if (!function_exists('setting_get')) {
        return [];
    }
    $raw = setting_get('custom_emoji_packs', '');
    $decoded = $raw !== '' ? json_decode($raw, true) : [];
    return is_array($decoded) ? $decoded : [];
}

/**
 * Auto-imports Telegram's public Premium Country Flags emoji pack (200+ flags)
 * via getStickerSet once so any flag emoji (🇩🇪 🇳🇱 🇺🇸 🇬🇧 🇫🇷 🇹🇷 🇮🇷 ...)
 * is automatically converted to an animated Premium flag in messages & buttons.
 */
function auto_import_country_flags_pack(bool $force = false): array
{
    if (!function_exists('setting_get') || !function_exists('setting_set')) {
        return ['ok' => false, 'count' => 0];
    }
    if (!$force && setting_get('flags_pack_auto_loaded', '') === '1') {
        return ['ok' => true, 'cached' => true, 'count' => 0];
    }
    setting_set('flags_pack_auto_loaded', '1');

    $candidates = [
        'FlagsEmoji',
        'CountryFlagsEmoji',
        'AnimatedFlags',
        'Flags_Emoji',
        'WorldFlagsEmoji',
        'Flags',
    ];
    foreach ($candidates as $packName) {
        $res = import_telegram_emoji_pack($packName);
        if (!empty($res['ok']) && (int) ($res['count'] ?? 0) >= 20) {
            return $res;
        }
    }
    return ['ok' => false, 'count' => 0];
}

/**
 * Merges built-in pack + all imported Telegram emoji packs into a single emoji => id map.
 */
function get_merged_premium_emoji_map(): array
{
    static $merged = null;
    if (is_array($merged)) {
        return $merged;
    }
    if (function_exists('setting_get') && setting_get('flags_pack_auto_loaded', '') !== '1') {
        auto_import_country_flags_pack(false);
    }
    $merged = builtin_premium_emoji_map();
    foreach (get_imported_emoji_packs() as $pack) {
        if (!empty($pack['emojis']) && is_array($pack['emojis'])) {
            foreach ($pack['emojis'] as $em => $id) {
                if (!isset($merged[$em])) {
                    $merged[$em] = (string) $id;
                }
            }
        }
    }
    return $merged;
}

/**
 * Imports any public Telegram custom emoji pack via getStickerSet (accepts t.me/addemoji/Name or Name).
 */
function import_telegram_emoji_pack(string $input): array
{
    $name = trim($input);
    if (preg_match('#t\.me/addemoji/([A-Za-z0-9_]+)#i', $name, $m)) {
        $name = $m[1];
    }
    $name = preg_replace('/[^A-Za-z0-9_]/', '', $name);
    if ($name === '') {
        return ['ok' => false, 'error' => 'نام یا لینک پک ایموجی معتبر نیست. مثال: https://t.me/addemoji/NewsEmoji'];
    }

    $res = tg_call('getStickerSet', ['name' => $name]);
    if (empty($res['ok']) || empty($res['result']['stickers'])) {
        return ['ok' => false, 'error' => 'پک ایموجی در تلگرام یافت نشد: ' . ($res['description'] ?? $name)];
    }

    $set = $res['result'];
    $emojis = [];
    foreach ($set['stickers'] as $st) {
        $cid = (string) ($st['custom_emoji_id'] ?? '');
        $em  = (string) ($st['emoji'] ?? '');
        if ($cid !== '' && $em !== '' && !isset($emojis[$em])) {
            $emojis[$em] = $cid;
        }
    }

    if (empty($emojis)) {
        return ['ok' => false, 'error' => 'این پک شامل ایموجی پریمیوم (Custom Emoji) نیست.'];
    }

    $packs = get_imported_emoji_packs();
    $packs[$name] = [
        'name'   => $name,
        'title'  => (string) ($set['title'] ?? $name),
        'count'  => count($emojis),
        'emojis' => $emojis,
    ];
    setting_set('custom_emoji_packs', json_encode($packs, JSON_UNESCAPED_UNICODE));

    return [
        'ok'     => true,
        'name'   => $name,
        'title'  => (string) ($set['title'] ?? $name),
        'count'  => count($emojis),
        'sample' => implode(' ', array_slice(array_keys($emojis), 0, 20)),
    ];
}

/**
 * Upgrades key emojis in HTML message text (outside <code> tags) to animated
 * Telegram Premium <tg-emoji> tags (Bot API 9.4+).
 */
function apply_premium_emojis_html(string $html): string
{
    $map = get_merged_premium_emoji_map();
    if (empty($map)) {
        return $html;
    }

    // Build single-pass replacement table sorted longest-first (handles multi-codepoint flags cleanly)
    static $trTable = null;
    static $trCount = -1;
    if ($trTable === null || $trCount !== count($map)) {
        uksort($map, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));
        $trTable = [];
        foreach ($map as $emoji => $id) {
            $trTable[$emoji] = "<tg-emoji emoji-id=\"{$id}\">{$emoji}</tg-emoji>";
        }
        $trCount = count($map);
    }

    // Split by <code>...</code> and <tg-emoji...>...</tg-emoji> so we never touch code blocks or already-wrapped emojis
    $parts = preg_split('/(<code\b[^>]*>.*?<\/code>|<tg-emoji\b[^>]*>.*?<\/tg-emoji>)/isu', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
    if (!is_array($parts)) {
        return $html;
    }

    foreach ($parts as $i => $segment) {
        if ($i % 2 === 1 || $segment === '') {
            continue;
        }
        $parts[$i] = strtr($segment, $trTable);
    }

    return implode('', $parts);
}

/**
 * Resolves a verified animated Telegram Premium icon_custom_emoji_id for an inline button.
 */
function resolve_button_premium_icon(string $label): string
{
    // First check if label contains any country flag emoji (Regional Indicator pairs) from merged packs
    if (preg_match('/[\x{1F1E6}-\x{1F1FF}]{2}/u', $label, $fm)) {
        $map = get_merged_premium_emoji_map();
        if (!empty($map[$fm[0]])) {
            return (string) $map[$fm[0]];
        }
    }

    $rules = [
        ['5445284980978621387', ['ساخت ربات', 'ربات جدید', '🚀']],
        ['5427009714745517609', ['تعرفه', 'بسته', 'طلایی', '💎']],
        ['5409048419211682843', ['کیف پول', 'شارژ', 'پرداخت', 'شماره کارت', 'تومان', '💳', '💵']],
        ['5375296873982604963', ['تمدید', 'آپدیت', 'تولید لینک', 'تغییر', '🔄', '🔁']],
        ['5373012449597335010', ['مدیریت کل', 'ادمین', '👑']],
        ['5433653135799228968', ['ربات‌های من', 'لیست ربات', 'ایمپورت', 'بکاپ', '📦', '🗄', '📥']],
        ['5427168083074628963', ['لینک', 'کپی', 'وب‌هوک', '🔗', '📋']],
        ['5334882760735598374', ['آموزش', 'راهنما', 'آیفون', 'اندروید', '📖', '🍎']],
        ['5465665476971471368', ['پیام', 'پشتیبانی', 'همگانی', '📢', '📣', '✉️', '🛟']],
        ['5424972470023104089', ['سقف', 'هدیه', '🎁']],
        ['5206607081334906820', ['تایید', 'فعال', '✅', '▶️']],
        ['5416117059207572332', ['بن', 'حذف', 'لغو', 'انصراف', 'رد', 'توقف', 'خاموش', '🚫', '🗑', '❌', '⏸']],
        ['5334544901428229844', ['تراکنش', 'دلخواه', 'فیش', '📊', '✏️', '📸']],
        ['5386367538735104399', ['صفحه اصلی', 'بازگشت', '🏠', '🔙']],
    ];

    foreach ($rules as [$emojiId, $keywords]) {
        foreach ($keywords as $kw) {
            if (mb_stripos($label, $kw) !== false) {
                return $emojiId;
            }
        }
    }
    return '5438496463044752972'; // Animated star fallback
}

/**
 * Ensures EVERY inline button has:
 * 1) A clean, consistent Telegram Bot API 9.4 color style (zero default/gray buttons)
 * 2) An animated Telegram Premium icon_custom_emoji_id (with leading duplicate emoji stripped)
 */
function apply_ordered_button_styles(array $replyMarkup): array
{
    if (empty($replyMarkup['inline_keyboard']) || !is_array($replyMarkup['inline_keyboard'])) {
        return $replyMarkup;
    }

    $dangerKeywords  = ['حذف', 'لغو', 'انصراف', 'رد', 'بن', 'توقف', 'خاموش', '🗑', '❌', '🚫', '⏸'];
    $successKeywords = ['پرداخت', 'شارژ', 'تمدید', 'تایید', 'فعال', 'بکاپ', 'افزودن', 'خرید', 'سقف', 'تعرفه', '✅', '💳', '🗄', '💵', '🎁', '➕', '▶️'];

    foreach ($replyMarkup['inline_keyboard'] as $rIdx => $row) {
        if (!is_array($row)) {
            continue;
        }
        foreach ($row as $bIdx => $btn) {
            if (!is_array($btn)) {
                continue;
            }
            $label = (string) ($btn['text'] ?? '');

            // 1. Color style
            if (empty($btn['style'])) {
                $style = 'primary';
                foreach ($dangerKeywords as $kw) {
                    if (mb_stripos($label, $kw) !== false) {
                        $style = 'danger';
                        break;
                    }
                }
                if ($style === 'primary') {
                    foreach ($successKeywords as $kw) {
                        if (mb_stripos($label, $kw) !== false) {
                            $style = 'success';
                            break;
                        }
                    }
                }
                $replyMarkup['inline_keyboard'][$rIdx][$bIdx]['style'] = $style;
            }

            // 2. Animated Premium icon_custom_emoji_id
            if (empty($btn['icon_custom_emoji_id']) && $label !== '') {
                $replyMarkup['inline_keyboard'][$rIdx][$bIdx]['icon_custom_emoji_id'] = resolve_button_premium_icon($label);
                // Strip leading static Unicode emoji to avoid duplicate icon next to the animated one
                $cleanText = preg_replace('/^[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{FE0F}\x{200D}]+\s*/u', '', $label);
                if (is_string($cleanText) && trim($cleanText) !== '') {
                    $replyMarkup['inline_keyboard'][$rIdx][$bIdx]['text'] = trim($cleanText);
                }
            }
        }
    }

    return $replyMarkup;
}

function tg_call(string $method, array $params = [], int $timeout = 15): array
{
    if (!empty($params['reply_markup']) && is_string($params['reply_markup'])) {
        $decoded = json_decode($params['reply_markup'], true);
        if (is_array($decoded) && !empty($decoded['inline_keyboard'])) {
            $params['reply_markup'] = json_encode(apply_ordered_button_styles($decoded), JSON_UNESCAPED_UNICODE);
        }
    }
    return tg_call_with_token(BOT_TOKEN, $method, $params, $timeout);
}

function tg_default_home_markup_if_needed(string $text, ?array $replyMarkup): ?array
{
    if ($replyMarkup !== null) {
        return $replyMarkup;
    }
    $t = trim($text);
    if (
        $t === ''
        || $t === '✨'
        || str_starts_with($t, '⏳')
        || str_starts_with($t, '🚀 <b>در حال نصب')
    ) {
        return null;
    }
    return [
        'inline_keyboard' => [
            [['text' => '🏠 بازگشت به صفحه اصلی', 'callback_data' => 'back_home', 'style' => 'primary']],
        ],
    ];
}

function tg_send(int|string $chatId, string $text, ?array $replyMarkup = null, string $parseMode = 'HTML'): array
{
    $replyMarkup = tg_default_home_markup_if_needed($text, $replyMarkup);
    if (strtoupper($parseMode) === 'HTML') {
        $text = apply_premium_emojis_html($text);
    }
    $payload = [
        'chat_id'                  => $chatId,
        'text'                     => $text,
        'parse_mode'               => $parseMode,
        'disable_web_page_preview' => true,
    ];
    if ($replyMarkup !== null) {
        $payload['reply_markup'] = json_encode(apply_ordered_button_styles($replyMarkup), JSON_UNESCAPED_UNICODE);
    }
    return tg_call('sendMessage', $payload);
}

function tg_edit(int|string $chatId, int $messageId, string $text, ?array $replyMarkup = null, string $parseMode = 'HTML'): array
{
    $replyMarkup = tg_default_home_markup_if_needed($text, $replyMarkup);
    if (strtoupper($parseMode) === 'HTML') {
        $text = apply_premium_emojis_html($text);
    }
    $payload = [
        'chat_id'                  => $chatId,
        'message_id'               => $messageId,
        'text'                     => $text,
        'parse_mode'               => $parseMode,
        'disable_web_page_preview' => true,
    ];
    if ($replyMarkup !== null) {
        $payload['reply_markup'] = json_encode(apply_ordered_button_styles($replyMarkup), JSON_UNESCAPED_UNICODE);
    }
    return tg_call('editMessageText', $payload);
}

function tg_edit_caption(int|string $chatId, int $messageId, string $caption, ?array $replyMarkup = null, string $parseMode = 'HTML'): array
{
    if (strtoupper($parseMode) === 'HTML') {
        $caption = apply_premium_emojis_html($caption);
    }
    $payload = [
        'chat_id'    => $chatId,
        'message_id' => $messageId,
        'caption'    => $caption,
        'parse_mode' => $parseMode,
    ];
    if ($replyMarkup !== null) {
        $payload['reply_markup'] = json_encode(apply_ordered_button_styles($replyMarkup), JSON_UNESCAPED_UNICODE);
    }
    return tg_call('editMessageCaption', $payload);
}

function tg_answer(string $callbackQueryId, string $text = '', bool $showAlert = false): array
{
    return tg_call('answerCallbackQuery', [
        'callback_query_id' => $callbackQueryId,
        'text'              => $text,
        'show_alert'        => $showAlert ? 'true' : 'false',
    ]);
}

function tg_send_document(int|string $chatId, string $filePath, string $caption = '', ?string $filename = null): array
{
    if (!is_file($filePath)) {
        return ['ok' => false, 'description' => 'File not found'];
    }
    $mime = mime_content_type($filePath) ?: 'application/octet-stream';
    $cfile = new CURLFile($filePath, $mime, $filename ?: basename($filePath));
    return tg_call('sendDocument', [
        'chat_id'    => $chatId,
        'document'   => $cfile,
        'caption'    => $caption,
        'parse_mode' => 'HTML',
    ], 60);
}
