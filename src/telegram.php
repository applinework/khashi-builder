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
 * Ensures EVERY inline button has a clean, consistent Telegram Bot API 9.4 color style
 * (never leaving any button with the default colorless style):
 * - danger  (Red)   : delete, cancel, reject, ban, pause/stop
 * - success (Green) : pay, charge, approve, renew, buy, backup, enable, add
 * - primary (Blue)  : navigation, create, manage, links, copy, guides, home/back, all other buttons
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
            if (!is_array($btn) || !empty($btn['style'])) {
                continue;
            }
            $label = (string) ($btn['text'] ?? '');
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

function tg_send(int|string $chatId, string $text, ?array $replyMarkup = null, string $parseMode = 'HTML'): array
{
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
