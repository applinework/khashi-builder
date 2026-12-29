<?php
declare(strict_types=1);

/**
 * KashiBuilder — Reseller Panel (kashinet-panel) REST API Client & Provisioner
 *
 * Supported API endpoints (Authorization: Bearer <TOKEN>):
 * - POST /panel/api/admins/add                        (username, password, role_id)
 * - GET  /panel/api/admins/get/:id                    (usage & status)
 * - POST /panel/api/admins/update/:id                 (recharge / change role_id)
 * - POST /panel/api/admins/disable/:id                (disable reseller admin)
 * - POST /panel/api/admins/users/disableActive/:id    (disable reseller's active users)
 * - POST /panel/api/admins/enable/:id                 (enable reseller admin)
 * - POST /panel/api/admins/users/activateDisabled/:id (re-enable reseller's users)
 * - POST /panel/api/admins/users/syncInbounds/:id     (sync inbounds to reseller's users)
 */

function reseller_panel_base_url(): string
{
    return rtrim(trim(setting_get('reseller_panel_url', '')), '/');
}

function reseller_panel_token(): string
{
    return trim(setting_get('reseller_panel_token', ''));
}

function reseller_panel_username(): string
{
    return trim(setting_get('reseller_panel_user', ''));
}

function reseller_panel_password(): string
{
    return trim(setting_get('reseller_panel_pass', ''));
}

function reseller_storage_dir(): string
{
    $dir = defined('STORAGE_DIR') ? (string) STORAGE_DIR : sys_get_temp_dir();
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    return $dir;
}

function reseller_cookie_file(): string
{
    $hash = substr(md5(reseller_panel_base_url()), 0, 10);
    return reseller_storage_dir() . '/kb_reseller_cookie_' . $hash . '.txt';
}

function reseller_is_configured(): bool
{
    if (reseller_panel_base_url() === '') {
        return false;
    }
    return (reseller_panel_username() !== '' && reseller_panel_password() !== '')
        || reseller_panel_token() !== '';
}

function reseller_origin_url(string $base): string
{
    $p = parse_url($base);
    if (!is_array($p) || empty($p['scheme']) || empty($p['host'])) {
        return $base;
    }
    return $p['scheme'] . '://' . $p['host'] . (!empty($p['port']) ? ':' . $p['port'] : '');
}

function reseller_extract_csrf_from_cookie(string $cookieFile): string
{
    if (!is_file($cookieFile)) {
        return '';
    }
    $lines = @file($cookieFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    foreach ($lines as $line) {
        if (str_starts_with($line, '#')) {
            continue;
        }
        $parts = explode("\t", $line);
        if (count($parts) >= 7 && stripos($parts[5], 'csrf') !== false && $parts[6] !== '') {
            return trim($parts[6]);
        }
    }
    return '';
}

function reseller_csrf_file(): string
{
    $hash = substr(md5(reseller_panel_base_url()), 0, 10);
    return reseller_storage_dir() . '/kb_reseller_csrf_' . $hash . '.txt';
}

function reseller_extract_csrf_from_html(string $html): string
{
    if ($html === '') {
        return '';
    }
    $patterns = [
        '/<meta\b[^>]*\bname=["\']csrf[-_]?token["\'][^>]*\bcontent=["\']([^"\']+)["\']/i',
        '/<meta\b[^>]*\bcontent=["\']([^"\']+)["\'][^>]*\bname=["\']csrf[-_]?token["\']/i',
        '/["\']csrf[-_]?token["\']\s*[:=]\s*["\']([^"\']+)["\']/i',
    ];
    foreach ($patterns as $pat) {
        if (preg_match($pat, $html, $m) && !empty($m[1])) {
            return trim($m[1]);
        }
    }
    return '';
}

function reseller_saved_csrf(): string
{
    $f = reseller_csrf_file();
    if (is_file($f)) {
        $v = trim((string) @file_get_contents($f));
        if ($v !== '') {
            return $v;
        }
    }
    return reseller_extract_csrf_from_cookie(reseller_cookie_file());
}

function reseller_browser_headers(string $base, string $csrf = ''): array
{
    $origin = reseller_origin_url($base);
    $headers = [
        'Accept: application/json, text/plain, */*',
        'X-Requested-With: XMLHttpRequest',
        'Origin: ' . $origin,
        'Referer: ' . $base . '/',
        'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
        'Sec-Fetch-Site: same-origin',
        'Sec-Fetch-Mode: cors',
        'Sec-Fetch-Dest: empty',
    ];
    if ($csrf !== '') {
        $headers[] = 'X-CSRF-Token: ' . $csrf;
    }
    return $headers;
}

function reseller_panel_login(bool $force = false): array
{
    $base = reseller_panel_base_url();
    $user = reseller_panel_username();
    $pass = reseller_panel_password();

    if ($base === '' || $user === '' || $pass === '') {
        return ['ok' => false, 'error' => 'آدرس پنل، نام کاربری یا رمز عبور تنظیم نشده است.'];
    }

    $cookieFile = reseller_cookie_file();
    $csrfFile   = reseller_csrf_file();
    if (!$force && is_file($cookieFile) && filesize($cookieFile) > 20 && (time() - (int) filemtime($cookieFile)) < 1200) {
        return ['ok' => true, 'cached' => true];
    }

    if (is_file($cookieFile)) {
        @unlink($cookieFile);
    }
    if (is_file($csrfFile)) {
        @unlink($csrfFile);
    }

    // Preflight GET to collect initial session / CSRF cookies & meta tag like a real browser
    $chPre = curl_init($base . '/');
    curl_setopt_array($chPre, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => [
            'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
            'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
        ],
        CURLOPT_COOKIEJAR      => $cookieFile,
        CURLOPT_COOKIEFILE     => $cookieFile,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => 0,
        CURLOPT_FOLLOWLOCATION => true,
    ]);
    $preHtml = (string) (curl_exec($chPre) ?: '');
    unset($chPre);

    $csrf = reseller_extract_csrf_from_html($preHtml);
    if ($csrf === '') {
        // Fallback to /csrf-token endpoint (used by kashinet-panel frontend)
        $chTok = curl_init($base . '/csrf-token');
        curl_setopt_array($chTok, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => reseller_browser_headers($base),
            CURLOPT_COOKIEJAR      => $cookieFile,
            CURLOPT_COOKIEFILE     => $cookieFile,
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_FOLLOWLOCATION => true,
        ]);
        $tokRaw = (string) (curl_exec($chTok) ?: '');
        unset($chTok);
        $tokDec = json_decode($tokRaw, true);
        if (is_array($tokDec)) {
            $csrf = trim((string) ($tokDec['token'] ?? $tokDec['csrfToken'] ?? $tokDec['obj'] ?? ''));
        }
    }
    if ($csrf === '') {
        $csrf = reseller_extract_csrf_from_cookie($cookieFile);
    }
    if ($csrf !== '') {
        @file_put_contents($csrfFile, $csrf, LOCK_EX);
    }

    $url = $base . '/login';
    $attempt = static function (bool $asJson) use ($url, $user, $pass, $cookieFile, $base, $csrf): array {
        $headers = reseller_browser_headers($base, $csrf);
        $fields = ['username' => $user, 'password' => $pass, 'twoFactorCode' => ''];
        if ($asJson) {
            $headers[] = 'Content-Type: application/json';
            $payload = json_encode($fields, JSON_UNESCAPED_UNICODE);
        } else {
            $headers[] = 'Content-Type: application/x-www-form-urlencoded; charset=UTF-8';
            $payload = http_build_query($fields);
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_COOKIEJAR      => $cookieFile,
            CURLOPT_COOKIEFILE     => $cookieFile,
            CURLOPT_TIMEOUT        => 12,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_FOLLOWLOCATION => true,
        ]);
        $raw  = curl_exec($ch);
        $err  = curl_error($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        unset($ch);

        if ($raw === false) {
            return ['ok' => false, 'status' => 0, 'error' => 'خطای شبکه در لاگین پنل: ' . $err];
        }
        $dec = json_decode($raw, true);
        if (is_array($dec)) {
            $ok = ($code >= 200 && $code < 300) && (!array_key_exists('success', $dec) || (bool) $dec['success']);
            $msg = (string) ($dec['msg'] ?? $dec['message'] ?? $dec['error'] ?? '');
            return ['ok' => $ok, 'status' => $code, 'error' => $ok ? '' : ($msg !== '' ? $msg : "ورود ناموفق (HTTP {$code})")];
        }
        return ['ok' => false, 'status' => $code, 'error' => "پاسخ نامعتبر هنگام ورود به پنل (HTTP {$code})"];
    };

    $res = $attempt(false);
    if (!$res['ok'] && in_array($res['status'], [400, 415], true)) {
        $res = $attempt(true);
    }
    if (!empty($res['ok'])) {
        // Fetch /panel/ to capture any rotated post-login CSRF token
        $chPost = curl_init($base . '/panel/');
        curl_setopt_array($chPost, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => [
                'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
                'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
            ],
            CURLOPT_COOKIEJAR      => $cookieFile,
            CURLOPT_COOKIEFILE     => $cookieFile,
            CURLOPT_TIMEOUT        => 12,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_FOLLOWLOCATION => true,
        ]);
        $postHtml = (string) (curl_exec($chPost) ?: '');
        unset($chPost);
        $postCsrf = reseller_extract_csrf_from_html($postHtml);
        if ($postCsrf !== '') {
            @file_put_contents($csrfFile, $postCsrf, LOCK_EX);
        }
    }
    return $res;
}

function reseller_api_request(string $method, string $endpoint, ?array $body = null, int $timeout = 15, bool $retried = false): array
{
    $base  = reseller_panel_base_url();
    $token = reseller_panel_token();
    $useSession = (reseller_panel_username() !== '' && reseller_panel_password() !== '');

    if ($base === '' || (!$useSession && $token === '')) {
        return ['ok' => false, 'status' => 0, 'error' => 'اتصال پنل نمایندگی هنوز توسط مدیریت تنظیم نشده است.'];
    }

    if ($useSession) {
        $loginRes = reseller_panel_login(false);
        if (empty($loginRes['ok'])) {
            return ['ok' => false, 'status' => (int) ($loginRes['status'] ?? 0), 'error' => 'خطای لاگین سشن پنل: ' . ($loginRes['error'] ?? 'نامشخص')];
        }
    }

    $url = $base . '/' . ltrim($endpoint, '/');
    $csrf = $useSession ? reseller_saved_csrf() : '';
    $headers = reseller_browser_headers($base, $csrf);
    if (!$useSession) {
        $headers[] = 'Authorization: Bearer ' . $token;
    }

    $ch = curl_init($url);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => 0,
        CURLOPT_FOLLOWLOCATION => true,
    ];
    if ($useSession) {
        $cookieFile = reseller_cookie_file();
        $opts[CURLOPT_COOKIEFILE] = $cookieFile;
        $opts[CURLOPT_COOKIEJAR]  = $cookieFile;
    }

    $methodUpper = strtoupper($method);
    if ($methodUpper === 'POST') {
        $opts[CURLOPT_POST] = true;
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            $opts[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE);
        } else {
            $opts[CURLOPT_POSTFIELDS] = '';
        }
    } elseif ($methodUpper !== 'GET') {
        $opts[CURLOPT_CUSTOMREQUEST] = $methodUpper;
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            $opts[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE);
        }
    }

    $opts[CURLOPT_HTTPHEADER] = $headers;
    curl_setopt_array($ch, $opts);

    $raw  = curl_exec($ch);
    $err  = curl_error($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    unset($ch);

    if ($raw === false) {
        return ['ok' => false, 'status' => 0, 'error' => 'خطای شبکه در اتصال به پنل: ' . $err];
    }

    $decoded = json_decode($raw, true);
    $msg = is_array($decoded) ? (string) ($decoded['msg'] ?? $decoded['message'] ?? $decoded['error'] ?? '') : '';

    // Auto re-login once if the session cookie expired
    if ($useSession && !$retried && (
        in_array($code, [401, 403], true)
        || !is_array($decoded)
        || stripos($msg, 'session') !== false
        || stripos($msg, 'login') !== false
    )) {
        $re = reseller_panel_login(true);
        if (!empty($re['ok'])) {
            return reseller_api_request($method, $endpoint, $body, $timeout, true);
        }
    }

    if (!is_array($decoded)) {
        return [
            'ok'     => ($code >= 200 && $code < 300),
            'status' => $code,
            'raw'    => $raw,
            'error'  => ($code >= 200 && $code < 300) ? '' : "پاسخ نامعتبر از پنل (HTTP {$code})",
        ];
    }

    $isOk = ($code >= 200 && $code < 300);
    if (array_key_exists('success', $decoded)) {
        $isOk = $isOk && (bool) $decoded['success'];
    } elseif (array_key_exists('ok', $decoded)) {
        $isOk = $isOk && (bool) $decoded['ok'];
    }

    return [
        'ok'     => $isOk,
        'status' => $code,
        'data'   => $decoded,
        'error'  => $isOk ? '' : ($msg !== '' ? $msg : "خطای پنل (HTTP {$code})"),
    ];
}

function reseller_extract_admin_id(array $data): int
{
    $candidates = [
        $data['obj']['id'] ?? null,
        $data['obj']['admin']['id'] ?? null,
        $data['data']['id'] ?? null,
        $data['admin']['id'] ?? null,
        $data['id'] ?? null,
    ];
    foreach ($candidates as $c) {
        if (is_numeric($c) && (int) $c > 0) {
            return (int) $c;
        }
    }
    return 0;
}

function reseller_random_password(int $len = 12): string
{
    $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz23456789';
    $out = '';
    $max = strlen($chars) - 1;
    for ($i = 0; $i < $len; $i++) {
        $out .= $chars[random_int(0, $max)];
    }
    return $out;
}

function reseller_create_panel(int $ownerId, array $plan): array
{
    if (!reseller_is_configured()) {
        return ['ok' => false, 'error' => 'اتصال پنل نمایندگی توسط مدیریت تنظیم نشده است.'];
    }

    $price    = (int) ($plan['price_toman'] ?? 0);
    $days     = max(1, (int) ($plan['duration_days'] ?? 30));
    $roleId   = (int) ($plan['role_id'] ?? 0);
    $planId   = (int) ($plan['id'] ?? 0);
    $planName = (string) ($plan['title'] ?? 'پنل نمایندگی');

    $uRow = user_ensure($ownerId);
    if ($price > 0 && (int) $uRow['balance'] < $price) {
        return [
            'ok'       => false,
            'need_top' => true,
            'missing'  => $price - (int) $uRow['balance'],
            'error'    => 'موجودی کیف پول کافی نیست.',
        ];
    }

    $username = 'rs_' . substr((string) $ownerId, -4) . '_' . strtolower(bin2hex(random_bytes(2)));
    $password = reseller_random_password(12);

    $trafficGb = (int) ($plan['traffic_gb'] ?? 0);
    $addBody = [
        'username' => $username,
        'password' => $password,
        'roleId'   => $roleId,
    ];
    if ($trafficGb > 0) {
        $addBody['dataLimit'] = $trafficGb * 1073741824;
    }
    $apiRes = reseller_api_request('POST', '/panel/api/admins/add', $addBody);

    if (empty($apiRes['ok'])) {
        return ['ok' => false, 'error' => 'خطا در ساخت پنل در سرور: ' . ($apiRes['error'] ?? 'نامشخص')];
    }

    $remoteId = reseller_extract_admin_id((array) ($apiRes['data'] ?? []));

    try {
        if ($price > 0) {
            $debit = wallet_debit($ownerId, $price, 'reseller_buy', "خرید پنل نمایندگی ({$planName}) — {$username}");
            if (!$debit['ok']) {
                if ($remoteId > 0) {
                    reseller_api_request('POST', "/panel/api/admins/disable/{$remoteId}");
                }
                return ['ok' => false, 'error' => 'موجودی کیف پول کافی نیست.'];
            }
        }

        $loginUrl  = reseller_panel_base_url() . '/';
        $expiresAt = date('Y-m-d H:i:s', time() + ($days * 86400));

        $stmt = db()->prepare(
            "INSERT INTO reseller_panels (owner_id, plan_id, role_id, remote_admin_id, username, password, login_url, status, expires_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, 'active', ?)"
        );
        $stmt->execute([$ownerId, $planId, $roleId, $remoteId, $username, $password, $loginUrl, $expiresAt]);
        $panelId = (int) db()->lastInsertId();

        $pStmt = db()->prepare('SELECT * FROM reseller_panels WHERE id = ? LIMIT 1');
        $pStmt->execute([$panelId]);
        return ['ok' => true, 'panel' => $pStmt->fetch()];
    } catch (Throwable $e) {
        error_log('reseller_create_panel DB/wallet error: ' . $e->getMessage());
        if ($remoteId > 0) {
            try {
                reseller_api_request('POST', "/panel/api/admins/disable/{$remoteId}");
            } catch (Throwable $ignored) {
            }
        }
        return ['ok' => false, 'error' => 'خطا در ثبت داخلی پنل: ' . $e->getMessage()];
    }
}

function reseller_get_remote_info(int $remoteAdminId): array
{
    if ($remoteAdminId <= 0) {
        return ['ok' => false, 'error' => 'شناسه پنل ثبت نشده است.'];
    }
    return reseller_api_request('GET', "/panel/api/admins/get/{$remoteAdminId}");
}

function reseller_disable_panel(array $panel, string $newStatus = 'suspended'): array
{
    $remoteId = (int) ($panel['remote_admin_id'] ?? 0);
    if ($remoteId > 0) {
        reseller_api_request('POST', "/panel/api/admins/disable/{$remoteId}");
        reseller_api_request('POST', "/panel/api/admins/users/disableActive/{$remoteId}");
    }
    db()->prepare('UPDATE reseller_panels SET status = ? WHERE id = ?')->execute([$newStatus, (int) $panel['id']]);
    return ['ok' => true];
}

function reseller_enable_panel(array $panel): array
{
    $remoteId = (int) ($panel['remote_admin_id'] ?? 0);
    if ($remoteId > 0) {
        $r1 = reseller_api_request('POST', "/panel/api/admins/enable/{$remoteId}");
        reseller_api_request('POST', "/panel/api/admins/users/activateDisabled/{$remoteId}");
        if (empty($r1['ok'])) {
            return ['ok' => false, 'error' => $r1['error'] ?? 'خطا در فعال‌سازی پنل'];
        }
    }
    db()->prepare("UPDATE reseller_panels SET status = 'active' WHERE id = ?")->execute([(int) $panel['id']]);
    return ['ok' => true];
}

function reseller_update_role(array $panel, array $newPlan): array
{
    $remoteId = (int) ($panel['remote_admin_id'] ?? 0);
    $newRole  = (int) ($newPlan['role_id'] ?? 0);
    if ($remoteId > 0) {
        $updBody = ['roleId' => $newRole];
        $trafficGb = (int) ($newPlan['traffic_gb'] ?? 0);
        if ($trafficGb > 0) {
            $updBody['dataLimit'] = $trafficGb * 1073741824;
        }
        $res = reseller_api_request('POST', "/panel/api/admins/update/{$remoteId}", $updBody);
        if (empty($res['ok'])) {
            return ['ok' => false, 'error' => $res['error'] ?? 'خطا در بروزرسانی پلن در سرور'];
        }
    }
    db()->prepare('UPDATE reseller_panels SET plan_id = ?, role_id = ? WHERE id = ?')
        ->execute([(int) $newPlan['id'], $newRole, (int) $panel['id']]);
    return ['ok' => true];
}

function reseller_sync_inbounds(array $panel): array
{
    $remoteId = (int) ($panel['remote_admin_id'] ?? 0);
    if ($remoteId <= 0) {
        return ['ok' => false, 'error' => 'شناسه پنل نامعتبر است.'];
    }
    return reseller_api_request('POST', "/panel/api/admins/users/syncInbounds/{$remoteId}");
}

function reseller_delete_panel(array $panel): array
{
    $remoteId = (int) ($panel['remote_admin_id'] ?? 0);
    $delOk    = false;
    if ($remoteId > 0) {
        reseller_api_request('POST', "/panel/api/admins/users/disableActive/{$remoteId}");
        $r = reseller_api_request('POST', "/panel/api/admins/del/{$remoteId}");
        if (!empty($r['ok'])) {
            $delOk = true;
        } elseif (in_array((int) ($r['status'] ?? 0), [404, 405], true)) {
            $r2 = reseller_api_request('DELETE', "/panel/api/admins/{$remoteId}");
            if (!empty($r2['ok'])) {
                $delOk = true;
            } else {
                reseller_api_request('POST', "/panel/api/admins/disable/{$remoteId}");
            }
        } else {
            reseller_api_request('POST', "/panel/api/admins/disable/{$remoteId}");
        }
    }
    db()->prepare("UPDATE reseller_panels SET status = 'deleted' WHERE id = ?")->execute([(int) $panel['id']]);
    return ['ok' => true, 'remote_deleted' => $delOk];
}

function reseller_format_bytes(int|float $bytes): string
{
    if ($bytes <= 0) {
        return '0 MB';
    }
    $gb = $bytes / (1024 * 1024 * 1024);
    if ($gb >= 1) {
        return number_format($gb, 2) . ' GB';
    }
    return number_format($bytes / (1024 * 1024), 1) . ' MB';
}
