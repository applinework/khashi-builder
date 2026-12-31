<?php
declare(strict_types=1);

/**
 * Child Bot Provisioner:
 * - Validates Telegram token
 * - Creates isolated MySQL database & user
 * - Copies KashiBot template (symlinking read-only vendor/)
 * - Writes child config.php, builder_bridge.php, and quota-enforced api/sms_webhook.php
 * - Initializes tables & sets Telegram webhook
 * - Supports suspend, resume, token update, template sync, and deletion
 */

function rcopy_template(string $src, string $dst): void
{
    if (!is_dir($dst)) {
        mkdir($dst, 0755, true);
    }

    $skipDirs = ['.git', '.github', 'install'];
    $symlinkDirs = ['vendor'];

    $items = scandir($src);
    if ($items === false) {
        return;
    }

    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $srcPath = $src . '/' . $item;
        $dstPath = $dst . '/' . $item;

        if (is_dir($srcPath)) {
            if (in_array($item, $skipDirs, true)) {
                continue;
            }
            if (in_array($item, $symlinkDirs, true)) {
                if (!file_exists($dstPath) && !is_link($dstPath)) {
                    @symlink($srcPath, $dstPath);
                }
                continue;
            }
            rcopy_template($srcPath, $dstPath);
        } else {
            if ($item === 'install.sh') {
                continue;
            }
            copy($srcPath, $dstPath);
        }
    }
}

function rrmdir_safe(string $dir): void
{
    if (!is_dir($dir) || str_contains($dir, '..')) {
        return;
    }
    $items = scandir($dir);
    if ($items === false) {
        return;
    }
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $dir . '/' . $item;
        if (is_link($path) || is_file($path)) {
            @unlink($path);
        } elseif (is_dir($path)) {
            rrmdir_safe($path);
        }
    }
    @rmdir($dir);
}

function write_child_config_files(array $bot): void
{
    $botDir = BOTS_DIR . '/' . $bot['slug'];
    $domainHost = BUILDER_DOMAIN . '/bots/' . $bot['slug'];

    $configPhp = <<<PHP
<?php
\$request_exec_timeout = null;
\$dbhost = '{$bot['db_host']}';
\$dbname = '{$bot['db_name']}';
\$usernamedb = '{$bot['db_user']}';
\$passworddb = '{$bot['db_pass']}';
\$options = [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
];
\$dsn = "mysql:host=\$dbhost;dbname=\$dbname;charset=utf8mb4";
try {
    \$pdo = new PDO(\$dsn, \$usernamedb, \$passworddb, \$options);
    \$pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci");
} catch (\\PDOException \$e) {
    error_log("Database connection failed: " . \$e->getMessage());
    die("error: database connection failed");
}
\$APIKEY = '{$bot['bot_token']}';
\$adminnumber = '{$bot['owner_id']}';
\$domainhosts = '{$domainHost}';
\$usernamebot = '{$bot['bot_username']}';
PHP;
    file_put_contents($botDir . '/config.php', $configPhp);

    $masterHost  = addslashes(DB_HOST);
    $masterName  = addslashes(DB_NAME);
    $masterUser  = addslashes(DB_USER);
    $masterPass  = addslashes(DB_PASS);
    $masterToken = addslashes(BOT_TOKEN);
    $childId     = (int) $bot['id'];

    $bridgePhp = <<<PHP
<?php
declare(strict_types=1);
define('BUILDER_CHILD_BOT_ID', {$childId});
define('BUILDER_MASTER_DB_HOST', '{$masterHost}');
define('BUILDER_MASTER_DB_NAME', '{$masterName}');
define('BUILDER_MASTER_DB_USER', '{$masterUser}');
define('BUILDER_MASTER_DB_PASS', '{$masterPass}');
define('BUILDER_MASTER_BOT_TOKEN', '{$masterToken}');
PHP;
    file_put_contents($botDir . '/builder_bridge.php', $bridgePhp);

    // Inject quota-enforced SMS webhook
    if (!is_dir($botDir . '/api')) {
        mkdir($botDir . '/api', 0755, true);
    }
    $botType = (string) ($bot['bot_type'] ?? 'vpn');
    if ($botType === 'shop') {
        copy(BUILDER_ROOT . '/template_shop/api/sms_webhook.php', $botDir . '/api/sms_webhook.php');
        return;
    }

    copy(BUILDER_ROOT . '/src/sms_webhook_child.php', $botDir . '/api/sms_webhook.php');

    // Preserve full /bots/{slug} path inside child bot's customization.php SMS view
    $customFile = $botDir . '/customization.php';
    if (is_file($customFile)) {
        $customCode = (string) file_get_contents($customFile);
        $patched = str_replace(
            [
                "\$domainClean = explode('/', \$domainClean)[0];",
                "\$webhookUrl = \"https://{\$domainClean}/api/sms_webhook?secret={\$secret}\";",
            ],
            [
                "// Keep full subpath for KhashiBuilder child bots",
                "\$webhookUrl = \"https://{\$domainClean}/api/sms_webhook.php?secret={\$secret}\";",
            ],
            $customCode
        );
        if ($patched !== $customCode) {
            file_put_contents($customFile, $patched);
        }
    }

    // White-label child bot welcome text with the customer's own bot name (editable later in Studio)
    $botDisplayName = trim((string) ($bot['bot_name'] ?? ''));
    if ($botDisplayName === '') {
        $botDisplayName = (string) ($bot['bot_username'] ?? 'ربات شما');
    }
    $faLangFile = $botDir . '/lang/fa.php';
    if (is_file($faLangFile) && $botDisplayName !== '') {
        $safeName = str_replace(["'", '"', '\\', '$'], '', $botDisplayName);
        $faCode   = (string) file_get_contents($faLangFile);
        $faNew    = str_replace(['به <b>خشی بوت</b> خوش آمدید', 'به خشی بوت خوش آمدید', 'خشی بوت'], ["به <b>{$safeName}</b> خوش آمدید", "به {$safeName} خوش آمدید", $safeName], $faCode);
        if ($faNew !== $faCode) {
            file_put_contents($faLangFile, $faNew);
        }
    }
}

function provision_child_bot(int $ownerId, string $botToken, string $botType = 'vpn', bool $isTrial = false, ?callable $onProgress = null): array
{
    $report = static function (int $pct, string $label) use ($onProgress): void {
        if ($onProgress !== null) {
            try {
                $onProgress($pct, $label);
            } catch (Throwable $e) {
                // ignore progress UI errors
            }
        }
    };
    $report(15, '⚡️ در حال اعتبارسنجی توکن در تلگرام...');
    $botType  = ($botType === 'shop') ? 'shop' : 'vpn';
    $botToken = trim($botToken);
    if (!is_valid_bot_token_format($botToken)) {
        return ['ok' => false, 'error' => 'فرمت توکن ربات معتبر نیست.'];
    }

    if ($isTrial && $ownerId !== SUPER_ADMIN_ID) {
        $uCheck = user_get($ownerId);
        if ($uCheck && (int) ($uCheck['trial_used'] ?? 0) === 1) {
            return ['ok' => false, 'error' => 'شما قبلاً از تست رایگان ۲۴ ساعته خود استفاده کرده‌اید. برای ساخت ربات جدید از بخش «ساخت ربات جدید» اقدام کنید.'];
        }
    }

    $tplDir = ($botType === 'shop') ? (BUILDER_ROOT . '/template_shop') : TEMPLATE_DIR;
    if (!is_dir($tplDir) || !is_file($tplDir . '/index.php')) {
        return ['ok' => false, 'error' => 'قالب ربات روی سرور یافت نشد. با ادمین کل تماس بگیرید.'];
    }

    // 1. Validate token via Telegram getMe
    $me = tg_call_with_token($botToken, 'getMe');
    if (empty($me['ok']) || empty($me['result']['id']) || empty($me['result']['username'])) {
        return ['ok' => false, 'error' => 'توکن نامعتبر است یا تلگرام پاسخ نداد: ' . ($me['description'] ?? 'Unknown')];
    }

    $botTgId     = (int) $me['result']['id'];
    $botUsername = (string) $me['result']['username'];
    $botName     = (string) ($me['result']['first_name'] ?? $botUsername);

    // Prevent registering the Master Bot itself
    if (strtolower($botUsername) === strtolower(BOT_USERNAME)) {
        return ['ok' => false, 'error' => 'امکان ثبت توکن ربات مادر وجود ندارد.'];
    }

    // Check duplicate active bot
    $dup = db()->prepare("SELECT id, status FROM child_bots WHERE bot_tg_id = ? LIMIT 1");
    $dup->execute([$botTgId]);
    $existing = $dup->fetch();
    if ($existing && $existing['status'] !== 'deleted') {
        return ['ok' => false, 'error' => 'این ربات قبلاً در سیستم ثبت شده است.'];
    }

    // Check max bots per user
    $maxBots = max(1, (int) setting_get('max_bots_per_user', '5'));
    $cntStmt = db()->prepare("SELECT COUNT(*) FROM child_bots WHERE owner_id = ? AND status != 'deleted'");
    $cntStmt->execute([$ownerId]);
    if ((int) $cntStmt->fetchColumn() >= $maxBots && $ownerId !== SUPER_ADMIN_ID) {
        return ['ok' => false, 'error' => "حداکثر تعداد ربات مجاز برای هر کاربر ({$maxBots} ربات) تکمیل شده است."];
    }

    $monthlyPrice = $isTrial
        ? 0
        : (($botType === 'shop')
            ? (int) setting_get('shop_monthly_price_toman', '550000')
            : (int) setting_get('monthly_price_toman', '550000'));
    $freeQuota    = $isTrial ? 0 : max(0, (int) setting_get('free_trial_quota_toman', '0'));

    // 2. Pre-check wallet balance BEFORE provisioning (actual debit happens AFTER successful install)
    if ($monthlyPrice > 0) {
        $ownerRow = user_get($ownerId);
        $currentBal = (int) ($ownerRow['balance'] ?? 0);
        if ($currentBal < $monthlyPrice) {
            return [
                'ok'      => false,
                'error'   => 'موجودی کیف پول شما کافی نیست. هزینه راه‌اندازی ماهانه: ' . fmt_toman($monthlyPrice) . ' | موجودی فعلی: ' . fmt_toman($currentBal),
                'no_fund' => true,
            ];
        }
    }

    $slug      = 'bot_' . $botTgId;
    $dbName    = 'kb_' . $botTgId;
    $dbUser    = 'kbu_' . $botTgId;
    $dbPass    = bin2hex(random_bytes(16));
    $smsSecret = bin2hex(random_bytes(16));
    $expiresAt = $isTrial ? date('Y-m-d H:i:s', strtotime('+24 hours')) : date('Y-m-d H:i:s', strtotime('+30 days'));
    $autoRenew = $isTrial ? 0 : 1;
    $isTrialInt = $isTrial ? 1 : 0;
    $botDir    = BOTS_DIR . '/' . $slug;

    $childBotId = 0;

    try {
        $report(35, '🗄 در حال ساخت دیتابیس اختصاصی و کلیدهای امنیتی...');
        // 3. Create isolated MySQL database & user
        $adminPdo = db_admin();
        $adminPdo->exec("CREATE DATABASE IF NOT EXISTS `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $adminPdo->exec("CREATE USER IF NOT EXISTS '{$dbUser}'@'localhost' IDENTIFIED BY '{$dbPass}'");
        $adminPdo->exec("ALTER USER '{$dbUser}'@'localhost' IDENTIFIED BY '{$dbPass}'");
        $adminPdo->exec("GRANT ALL PRIVILEGES ON `{$dbName}`.* TO '{$dbUser}'@'localhost'");
        $adminPdo->exec("FLUSH PRIVILEGES");

        // 4. Insert or re-activate row in child_bots
        if ($existing && $existing['status'] === 'deleted') {
            $upd = db()->prepare(
                "UPDATE child_bots
                 SET owner_id = ?, bot_type = ?, is_trial = ?, bot_username = ?, bot_name = ?, bot_token = ?,
                     slug = ?, db_name = ?, db_user = ?, db_pass = ?, sms_secret = ?,
                     status = 'active', expires_at = ?, auto_renew = ?, expiry_notified_stage = 0,
                     quota_remaining = ?, auto_backup_enabled = 1
                 WHERE id = ?"
            );
            $upd->execute([$ownerId, $botType, $isTrialInt, $botUsername, $botName, $botToken, $slug, $dbName, $dbUser, $dbPass, $smsSecret, $expiresAt, $autoRenew, $freeQuota, (int) $existing['id']]);
            $childBotId = (int) $existing['id'];
        } else {
            $ins = db()->prepare(
                "INSERT INTO child_bots
                 (owner_id, bot_type, is_trial, bot_tg_id, bot_username, bot_name, bot_token, slug, db_name, db_user, db_pass, sms_secret, status, expires_at, auto_renew, quota_remaining)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'active', ?, ?, ?)"
            );
            $ins->execute([$ownerId, $botType, $isTrialInt, $botTgId, $botUsername, $botName, $botToken, $slug, $dbName, $dbUser, $dbPass, $smsSecret, $expiresAt, $autoRenew, $freeQuota]);
            $childBotId = (int) db()->lastInsertId();
        }

        $report(65, '📦 در حال کپی هسته ربات و پیکربندی فایل‌ها...');
        // 5. Copy template & write config + bridge + quota webhook
        if (is_dir($botDir)) {
            rrmdir_safe($botDir);
        }
        rcopy_template($tplDir, $botDir);

        $botData = [
            'id'           => $childBotId,
            'owner_id'     => $ownerId,
            'bot_type'     => $botType,
            'bot_name'     => $botName,
            'bot_username' => $botUsername,
            'bot_token'    => $botToken,
            'slug'         => $slug,
            'db_host'      => DB_HOST,
            'db_name'      => $dbName,
            'db_user'      => $dbUser,
            'db_pass'      => $dbPass,
        ];
        write_child_config_files($botData);

        // Ensure writable storage/cache
        if (!is_dir($botDir . '/storage/cache')) {
            @mkdir($botDir . '/storage/cache', 0775, true);
        }

        // 6. Run child bot's table.php to create tables & set Telegram webhook
        $cmd = sprintf('cd %s && %s table.php 2>&1', escapeshellarg($botDir), escapeshellcmd(PHP_CLI_BIN));
        exec($cmd, $tableOut, $tableCode);

        // 7. Configure initial SMS webhook secret, auto-verify & white-label brand name inside child DB
        $childPdo = new PDO("mysql:host=" . DB_HOST . ";dbname={$dbName};charset=utf8mb4", $dbUser, $dbPass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $wpUser = '';
        $wpPass = '';
        if ($botType === 'shop') {
            $cfgStmt = $childPdo->prepare("INSERT INTO settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)");
            $cfgStmt->execute(['sms_webhook_secret', $smsSecret]);
            $cfgStmt->execute(['sms_autoverify_enabled', '1']);
            $cfgStmt->execute(['shop_name', $botName]);
        } else {
            $wpSecret = bin2hex(random_bytes(12));
            $cfgStmt = $childPdo->prepare("INSERT INTO config (scope, name, value) VALUES ('setting', ?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)");
            $cfgStmt->execute(['sms_webhook_secret', $smsSecret]);
            $cfgStmt->execute(['sms_autoverify_enabled', '1']);
            $cfgStmt->execute(['miniapp_title', $botName]);
            $cfgStmt->execute(['webpanel_secret_key', $wpSecret]);

            // Auto-create/update dedicated Web Panel credentials for the bot owner
            $wpUser = 'admin';
            $wpPass = substr(str_replace(['+', '/', '='], '', base64_encode(random_bytes(10))), 0, 10);
            $wpHash = password_hash($wpPass, PASSWORD_BCRYPT);
            try {
                $admChk = $childPdo->prepare('SELECT id_admin FROM admin WHERE id_admin = ? LIMIT 1');
                $admChk->execute([(string) $ownerId]);
                if ($admChk->fetchColumn()) {
                    $childPdo->prepare('UPDATE admin SET username = ?, password = ?, rule = ? WHERE id_admin = ?')
                        ->execute([$wpUser, $wpHash, 'administrator', (string) $ownerId]);
                } else {
                    $childPdo->prepare('INSERT INTO admin (id_admin, username, password, rule) VALUES (?,?,?,?)')
                        ->execute([(string) $ownerId, $wpUser, $wpHash, 'administrator']);
                }
            } catch (Throwable $e) {
                error_log('Provision webpanel admin error: ' . $e->getMessage());
            }
        }

        $report(90, '🔗 در حال راه‌اندازی جداول و اتصال وب‌هوک...');
        // 8. Deduct monthly fee from wallet ONLY AFTER bot is completely built & installed
        $balanceAfter = (int) (user_get($ownerId)['balance'] ?? 0);
        if ($monthlyPrice > 0) {
            $debit = wallet_debit($ownerId, $monthlyPrice, 'bot_create', "راه‌اندازی ربات @{$botUsername} (اشتراک ۳۰ روزه)", $childBotId);
            if (!$debit['ok']) {
                // Concurrent spend happened during install: clean up and abort
                $failBot = [
                    'id'        => $childBotId,
                    'bot_token' => $botToken,
                    'slug'      => $slug,
                    'db_name'   => $dbName,
                    'db_user'   => $dbUser,
                ];
                delete_child_bot($failBot);
                return [
                    'ok'      => false,
                    'error'   => 'موجودی کیف پول شما کافی نیست. هزینه راه‌اندازی ماهانه: ' . fmt_toman($monthlyPrice) . ' | موجودی فعلی: ' . fmt_toman($debit['balance']),
                    'no_fund' => true,
                ];
            }
            $balanceAfter = (int) $debit['balance'];
        }

        // Log free trial quota if granted
        if ($freeQuota > 0) {
            db()->prepare(
                "INSERT INTO quota_logs (child_bot_id, owner_id, event_type, amount_toman, quota_after, note)
                 VALUES (?, ?, 'admin_grant', ?, ?, 'سهمیه هدیه راه‌اندازی')"
            )->execute([$childBotId, $ownerId, $freeQuota, $freeQuota]);
        }

        if ($isTrial && $ownerId !== SUPER_ADMIN_ID) {
            db()->prepare('UPDATE users SET trial_used = 1 WHERE id = ?')->execute([$ownerId]);
        }

        $report(100, '✅ نصب و راه‌اندازی با موفقیت کامل شد!');
        return [
            'ok'            => true,
            'bot_id'        => $childBotId,
            'bot_username'  => $botUsername,
            'slug'          => $slug,
            'sms_url'       => "https://" . BUILDER_DOMAIN . "/bots/{$slug}/api/sms_webhook.php?secret={$smsSecret}",
            'miniapp_url'   => "https://" . BUILDER_DOMAIN . "/bots/{$slug}/app/",
            'webpanel_url'  => ($botType === 'vpn') ? ("https://" . BUILDER_DOMAIN . "/bots/{$slug}/webpanel/p/{$wpSecret}/") : '',
            'webpanel_user' => $wpUser,
            'webpanel_pass' => $wpPass,
            'expires_at'    => $expiresAt,
            'charged_toman' => $monthlyPrice,
            'balance_after' => $balanceAfter,
            'is_trial'      => $isTrial,
        ];
    } catch (Throwable $e) {
        // Mark failed row as deleted so user can retry cleanly (no wallet was debited!)
        if ($childBotId > 0) {
            @db()->prepare("UPDATE child_bots SET status = 'deleted' WHERE id = ?")->execute([$childBotId]);
        }
        error_log('Provision failed: ' . $e->getMessage());
        return ['ok' => false, 'error' => 'خطا در راه‌اندازی ربات: ' . $e->getMessage()];
    }
}

function suspend_child_bot(array $bot, string $newStatus = 'suspended'): void
{
    tg_call_with_token((string) $bot['bot_token'], 'deleteWebhook');
    db()->prepare('UPDATE child_bots SET status = ? WHERE id = ?')->execute([$newStatus, (int) $bot['id']]);
}

function resume_child_bot(array $bot): array
{
    $botDir = BOTS_DIR . '/' . $bot['slug'];
    if (!is_dir($botDir)) {
        return ['ok' => false, 'error' => 'پوشه ربات یافت نشد.'];
    }
    $cmd = sprintf('cd %s && %s table.php 2>&1', escapeshellarg($botDir), escapeshellcmd(PHP_CLI_BIN));
    exec($cmd, $out, $code);
    db()->prepare("UPDATE child_bots SET status = 'active' WHERE id = ?")->execute([(int) $bot['id']]);
    return ['ok' => true];
}

function update_child_bot_token(array $bot, string $newToken): array
{
    $newToken = trim($newToken);
    if (!is_valid_bot_token_format($newToken)) {
        return ['ok' => false, 'error' => 'فرمت توکن جدید معتبر نیست.'];
    }
    $me = tg_call_with_token($newToken, 'getMe');
    if (empty($me['ok']) || empty($me['result']['id'])) {
        return ['ok' => false, 'error' => 'توکن جدید نامعتبر است.'];
    }
    if ((int) $me['result']['id'] !== (int) $bot['bot_tg_id']) {
        return ['ok' => false, 'error' => 'توکن جدید متعلق به ربات دیگری است. برای ربات جدید از بخش «ساخت ربات جدید» اقدام کنید.'];
    }

    $newUsername = (string) ($me['result']['username'] ?? $bot['bot_username']);
    db()->prepare('UPDATE child_bots SET bot_token = ?, bot_username = ? WHERE id = ?')
        ->execute([$newToken, $newUsername, (int) $bot['id']]);

    $bot['bot_token']    = $newToken;
    $bot['bot_username'] = $newUsername;
    $bot['db_host']      = DB_HOST;
    write_child_config_files($bot);

    if ($bot['status'] === 'active') {
        resume_child_bot($bot);
    }
    return ['ok' => true, 'bot_username' => $newUsername];
}

function delete_child_bot(array $bot): void
{
    if (!empty($bot['bot_token'])) {
        tg_call_with_token((string) $bot['bot_token'], 'deleteWebhook', ['drop_pending_updates' => true]);
    }

    $slug = (string) ($bot['slug'] ?? '');
    if (preg_match('/^bot_\d+$/', $slug)) {
        $botsBaseReal = realpath(BOTS_DIR);
        $botDir       = BOTS_DIR . '/' . $slug;
        $botDirReal   = realpath($botDir);
        if (
            $botsBaseReal !== false
            && $botDirReal !== false
            && str_starts_with($botDirReal, $botsBaseReal . DIRECTORY_SEPARATOR)
            && is_dir($botDirReal)
        ) {
            rrmdir_safe($botDirReal);
        }
    }

    try {
        $adminPdo = db_admin();
        $dbName = (string) ($bot['db_name'] ?? '');
        $dbUser = (string) ($bot['db_user'] ?? '');
        if (
            preg_match('/^kb_[a-zA-Z0-9_]+$/', $dbName)
            && $dbName !== DB_NAME
        ) {
            $adminPdo->exec("DROP DATABASE IF EXISTS `{$dbName}`");
        }
        if (
            preg_match('/^kb_[a-zA-Z0-9_]+$/', $dbUser)
            && $dbUser !== DB_USER
            && $dbUser !== DB_PROV_USER
        ) {
            $adminPdo->exec("DROP USER IF EXISTS '{$dbUser}'@'localhost'");
            $adminPdo->exec("FLUSH PRIVILEGES");
        }
    } catch (Throwable $e) {
        error_log('Drop child DB error: ' . $e->getMessage());
    }

    $bId = (int) ($bot['id'] ?? 0);
    if ($bId > 0) {
        try {
            db()->prepare("UPDATE invoices SET status = 'cancelled' WHERE child_bot_id = ? AND status = 'pending'")->execute([$bId]);
        } catch (Throwable $e) {
            // ignore if column differs
        }
        db()->prepare("DELETE FROM child_bots WHERE id = ?")->execute([$bId]);
    }
}

function delete_user_completely(int $userId): array
{
    if ($userId <= 0 || $userId === SUPER_ADMIN_ID) {
        return ['ok' => false, 'error' => 'امکان حذف ادمین کل وجود ندارد.'];
    }

    $botsStmt = db()->prepare("SELECT * FROM child_bots WHERE owner_id = ?");
    $botsStmt->execute([$userId]);
    $bots = $botsStmt->fetchAll();

    $deletedBots = 0;
    foreach ($bots as $bot) {
        delete_child_bot($bot);
        $deletedBots++;
    }

    try {
        db()->prepare("DELETE FROM invoices WHERE user_id = ? AND status = 'pending'")->execute([$userId]);
    } catch (Throwable $e) {
        // ignore
    }
    db()->prepare("DELETE FROM users WHERE id = ?")->execute([$userId]);

    return ['ok' => true, 'deleted_bots' => $deletedBots];
}

function sync_template_to_child_bot(array $bot): array
{
    $botDir  = BOTS_DIR . '/' . $bot['slug'];
    $botType = (string) ($bot['bot_type'] ?? 'vpn');
    $tplDir  = ($botType === 'shop') ? (BUILDER_ROOT . '/template_shop') : TEMPLATE_DIR;
    if (!is_dir($botDir) || !is_dir($tplDir)) {
        return ['ok' => false, 'error' => 'پوشه ربات یا قالب یافت نشد.'];
    }
    rcopy_template($tplDir, $botDir);
    if (is_dir($botDir . '/install')) {
        rrmdir($botDir . '/install');
    }
    $bot['db_host'] = DB_HOST;
    write_child_config_files($bot);
    if ($bot['status'] === 'active') {
        $cmd = sprintf('cd %s && %s table.php 2>&1', escapeshellarg($botDir), escapeshellcmd(PHP_CLI_BIN));
        exec($cmd);
    }
    return ['ok' => true];
}

function convert_child_bot_type(int $botId): array
{
    $stmt = db()->prepare("SELECT * FROM child_bots WHERE id = ? AND status != 'deleted' LIMIT 1");
    $stmt->execute([$botId]);
    $bot = $stmt->fetch();
    if (!$bot) {
        return ['ok' => false, 'error' => 'ربات مورد نظر یافت نشد.'];
    }

    $oldType = (($bot['bot_type'] ?? 'vpn') === 'shop') ? 'shop' : 'vpn';
    $newType = ($oldType === 'vpn') ? 'shop' : 'vpn';
    $tplDir  = ($newType === 'shop') ? (BUILDER_ROOT . '/template_shop') : TEMPLATE_DIR;
    if (!is_dir($tplDir) || !is_file($tplDir . '/index.php')) {
        return ['ok' => false, 'error' => 'قالب نوع مقصد روی سرور یافت نشد.'];
    }

    $slug = (string) ($bot['slug'] ?? '');
    $botsBaseReal = realpath(BOTS_DIR);
    if (!preg_match('/^bot_\d+$/', $slug) || $botsBaseReal === false) {
        return ['ok' => false, 'error' => 'مسیر پوشه ربات نامعتبر است.'];
    }

    $dbName = (string) ($bot['db_name'] ?? '');
    $dbUser = (string) ($bot['db_user'] ?? '');
    $dbPass = (string) ($bot['db_pass'] ?? '');
    if (!preg_match('/^kb_[a-zA-Z0-9_]+$/', $dbName) || $dbName === DB_NAME) {
        return ['ok' => false, 'error' => 'نام دیتابیس ربات نامعتبر است.'];
    }

    try {
        $childPdo = new PDO("mysql:host=" . DB_HOST . ";dbname={$dbName};charset=utf8mb4", $dbUser, $dbPass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => 'خطا در اتصال به دیتابیس ربات: ' . $e->getMessage()];
    }

    // 1. Drop all existing tables/views inside the child DB
    try {
        $childPdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        $tblStmt = $childPdo->query('SHOW FULL TABLES');
        $tables = $tblStmt ? $tblStmt->fetchAll(PDO::FETCH_NUM) : [];
        foreach ($tables as $tRow) {
            $tName = (string) ($tRow[0] ?? '');
            $tType = strtoupper((string) ($tRow[1] ?? 'BASE TABLE'));
            if ($tName === '') {
                continue;
            }
            $escaped = str_replace('`', '``', $tName);
            if ($tType === 'VIEW') {
                $childPdo->exec("DROP VIEW IF EXISTS `{$escaped}`");
            } else {
                $childPdo->exec("DROP TABLE IF EXISTS `{$escaped}`");
            }
        }
        $childPdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => 'خطا در پاکسازی جداول قبلی: ' . $e->getMessage()];
    }

    // 2. Replace child bot directory with the target template
    $botDir = BOTS_DIR . '/' . $slug;
    if (is_dir($botDir)) {
        $botDirReal = realpath($botDir);
        if ($botDirReal !== false && str_starts_with($botDirReal, $botsBaseReal . DIRECTORY_SEPARATOR)) {
            rrmdir_safe($botDirReal);
        }
    }
    rcopy_template($tplDir, $botDir);
    if (!is_dir($botDir . '/storage/cache')) {
        @mkdir($botDir . '/storage/cache', 0775, true);
    }

    // 3. Update master record & write new config files
    db()->prepare('UPDATE child_bots SET bot_type = ? WHERE id = ?')->execute([$newType, $botId]);
    $bot['bot_type'] = $newType;
    $bot['db_host']  = DB_HOST;
    write_child_config_files($bot);

    // 4. Rebuild new database schema & webhook
    $cmd = sprintf('cd %s && %s table.php 2>&1', escapeshellarg($botDir), escapeshellcmd(PHP_CLI_BIN));
    exec($cmd, $tableOut, $tableCode);

    if (($bot['status'] ?? 'active') !== 'active' && !empty($bot['bot_token'])) {
        tg_call_with_token((string) $bot['bot_token'], 'deleteWebhook');
    }

    // 5. Seed initial settings & credentials for the new bot engine
    $smsSecret = (string) ($bot['sms_secret'] ?? '');
    if ($smsSecret === '') {
        $smsSecret = bin2hex(random_bytes(16));
        db()->prepare('UPDATE child_bots SET sms_secret = ? WHERE id = ?')->execute([$smsSecret, $botId]);
    }
    $botName = (string) ($bot['bot_name'] ?? $bot['bot_username'] ?? 'ربات شما');
    $ownerId = (string) ($bot['owner_id'] ?? '');
    $wpUrl   = '';
    $wpUser  = '';
    $wpPass  = '';

    try {
        if ($newType === 'shop') {
            $cfgStmt = $childPdo->prepare("INSERT INTO settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)");
            $cfgStmt->execute(['sms_webhook_secret', $smsSecret]);
            $cfgStmt->execute(['sms_autoverify_enabled', '1']);
            $cfgStmt->execute(['shop_name', $botName]);
        } else {
            $wpSecret = bin2hex(random_bytes(12));
            $cfgStmt = $childPdo->prepare("INSERT INTO config (scope, name, value) VALUES ('setting', ?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)");
            $cfgStmt->execute(['sms_webhook_secret', $smsSecret]);
            $cfgStmt->execute(['sms_autoverify_enabled', '1']);
            $cfgStmt->execute(['miniapp_title', $botName]);
            $cfgStmt->execute(['webpanel_secret_key', $wpSecret]);

            $wpUser = 'admin';
            $wpPass = substr(str_replace(['+', '/', '='], '', base64_encode(random_bytes(10))), 0, 10);
            $wpHash = password_hash($wpPass, PASSWORD_BCRYPT);
            $admChk = $childPdo->prepare('SELECT id_admin FROM admin WHERE id_admin = ? LIMIT 1');
            $admChk->execute([$ownerId]);
            if ($admChk->fetchColumn()) {
                $childPdo->prepare('UPDATE admin SET username = ?, password = ?, rule = ? WHERE id_admin = ?')
                    ->execute([$wpUser, $wpHash, 'administrator', $ownerId]);
            } else {
                $childPdo->prepare('INSERT INTO admin (id_admin, username, password, rule) VALUES (?,?,?,?)')
                    ->execute([$ownerId, $wpUser, $wpHash, 'administrator']);
            }
            $wpUrl = "https://" . BUILDER_DOMAIN . "/bots/{$slug}/webpanel/p/{$wpSecret}/";
        }
    } catch (Throwable $e) {
        error_log('convert_child_bot_type seed error: ' . $e->getMessage());
    }

    return [
        'ok'            => true,
        'old_type'      => $oldType,
        'new_type'      => $newType,
        'webpanel_url'  => $wpUrl,
        'webpanel_user' => $wpUser,
        'webpanel_pass' => $wpPass,
    ];
}
