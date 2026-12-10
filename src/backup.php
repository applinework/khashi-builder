<?php
declare(strict_types=1);

/**
 * Automated & On-Demand MySQL Backup Manager for Child Bots.
 */

function backup_child_bot(array $bot, bool $sendToOwner = true): array
{
    // Resolve owner username so backup files are neatly named by owner username
    $ownerRow = user_get((int) $bot['owner_id']);
    $ownerTag = !empty($ownerRow['username'])
        ? preg_replace('/[^a-zA-Z0-9_]/', '', (string) $ownerRow['username'])
        : ('user_' . (int) $bot['owner_id']);

    $backupDir = BACKUPS_DIR . '/' . $ownerTag . '_' . $bot['slug'];
    if (!is_dir($backupDir)) {
        @mkdir($backupDir, 0750, true);
    }

    $timestamp = date('Ymd_His');
    $sqlFile   = "{$backupDir}/kashibot_{$ownerTag}_{$bot['bot_username']}_{$timestamp}.sql";
    $gzFile    = "{$sqlFile}.gz";

    // Write temporary defaults file so password is never exposed in process list
    $cnfFile = tempnam(sys_get_temp_dir(), 'kb_my_');
    if ($cnfFile === false) {
        return ['ok' => false, 'error' => 'خطا در ایجاد فایل موقت بکاپ'];
    }
    chmod($cnfFile, 0600);
    $cnfContent = "[client]\n"
        . "host=" . DB_HOST . "\n"
        . "user=" . $bot['db_user'] . "\n"
        . "password=\"" . str_replace(['\\', '"'], ['\\\\', '\\"'], (string) $bot['db_pass']) . "\"\n";
    file_put_contents($cnfFile, $cnfContent);

    $cmd = sprintf(
        '%s --defaults-extra-file=%s --single-transaction --quick --routines --triggers %s | gzip -9 > %s 2>&1',
        escapeshellcmd(MYSQLDUMP_BIN),
        escapeshellarg($cnfFile),
        escapeshellarg((string) $bot['db_name']),
        escapeshellarg($gzFile)
    );

    exec($cmd, $out, $exitCode);
    @unlink($cnfFile);

    if ($exitCode !== 0 || !is_file($gzFile) || filesize($gzFile) < 30) {
        @unlink($gzFile);
        return ['ok' => false, 'error' => 'خطا در اجرای mysqldump: ' . implode(' ', $out)];
    }

    // Update last_backup_at
    db()->prepare('UPDATE child_bots SET last_backup_at = NOW() WHERE id = ?')->execute([(int) $bot['id']]);

    // Keep only the latest 5 local backups per child bot
    $files = glob("{$backupDir}/*.sql.gz") ?: [];
    usort($files, static fn(string $a, string $b): int => filemtime($b) <=> filemtime($a));
    foreach (array_slice($files, 5) as $oldFile) {
        @unlink($oldFile);
    }

    $sizeKb = round(filesize($gzFile) / 1024, 1);

    if ($sendToOwner) {
        $caption = "🗄 <b>بکاپ دیتابیس ربات @{$bot['bot_username']}</b>\n\n"
            . "👤 مالک: <code>@{$ownerTag}</code> (<code>{$bot['owner_id']}</code>)\n"
            . "📅 تاریخ: <code>" . date('Y-m-d H:i') . "</code>\n"
            . "📦 حجم: <code>{$sizeKb} KB</code>\n"
            . "💡 این فایل کاملاً با بخش «📥 ایمپورت بکاپ» سازگار است.";
        tg_send_document((int) $bot['owner_id'], $gzFile, $caption, basename($gzFile));
    }

    return [
        'ok'       => true,
        'file'     => $gzFile,
        'size_kb'  => $sizeKb,
        'ownerTag' => $ownerTag,
    ];
}

/**
 * Full System Backup for Super Admin:
 * - Dumps Master DB (khashi_builder)
 * - Dumps ALL active/suspended child bot DBs named by each admin's @username
 * - Saves admins_report.json with full admin & bot details
 * - Bundles everything into a single .tar.gz archive and sends it to SUPER_ADMIN_ID
 */
function backup_all_system(int $adminChatId): array
{
    $timestamp = date('Ymd_His');
    $workDir   = BACKUPS_DIR . "/full_snapshot_{$timestamp}";
    if (!is_dir($workDir)) {
        @mkdir($workDir, 0750, true);
    }

    // 1. Dump Master Builder DB
    $masterSql = "{$workDir}/00_master_khashi_builder.sql";
    $cnfFile   = tempnam(sys_get_temp_dir(), 'kb_m_');
    if ($cnfFile === false) {
        return ['ok' => false, 'error' => 'خطا در ایجاد فایل موقت'];
    }
    chmod($cnfFile, 0600);
    file_put_contents(
        $cnfFile,
        "[client]\nhost=" . DB_HOST . "\nuser=" . DB_USER . "\npassword=\"" . str_replace(['\\', '"'], ['\\\\', '\\"'], DB_PASS) . "\"\n"
    );
    $cmd = sprintf(
        '%s --defaults-extra-file=%s --single-transaction --quick %s > %s 2>&1',
        escapeshellcmd(MYSQLDUMP_BIN),
        escapeshellarg($cnfFile),
        escapeshellarg(DB_NAME),
        escapeshellarg($masterSql)
    );
    exec($cmd);
    @unlink($cnfFile);

    // 2. Dump every non-deleted child bot DB named by owner's @username
    $bots = db()->query(
        "SELECT cb.*, u.username AS owner_username, u.first_name AS owner_first_name, u.balance AS owner_balance
         FROM child_bots cb
         LEFT JOIN users u ON u.id = cb.owner_id
         WHERE cb.status != 'deleted'
         ORDER BY cb.id ASC"
    )->fetchAll();

    $adminsReport = [];
    $okBots = 0;
    foreach ($bots as $b) {
        $ownerTag = !empty($b['owner_username'])
            ? preg_replace('/[^a-zA-Z0-9_]/', '', (string) $b['owner_username'])
            : ('user_' . (int) $b['owner_id']);

        $res = backup_child_bot($b, false);
        if (!empty($res['ok']) && is_file((string) $res['file'])) {
            copy((string) $res['file'], "{$workDir}/{$ownerTag}_{$b['bot_username']}.sql.gz");
            $okBots++;
        }

        $adminsReport[] = [
            'owner_id'        => (int) $b['owner_id'],
            'owner_username'  => $b['owner_username'] ? '@' . $b['owner_username'] : null,
            'owner_name'      => $b['owner_first_name'],
            'owner_balance'   => (int) $b['owner_balance'],
            'bot_username'    => '@' . $b['bot_username'],
            'status'          => $b['status'],
            'expires_at'      => $b['expires_at'],
            'quota_remaining' => (int) $b['quota_remaining'],
            'quota_used'      => (int) $b['quota_used_total'],
            'created_at'      => $b['created_at'],
        ];
    }

    file_put_contents(
        "{$workDir}/admins_info.json",
        json_encode($adminsReport, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)
    );

    // 3. Bundle into .tar.gz
    $archivePath = BACKUPS_DIR . "/khashi_builder_full_{$timestamp}.tar.gz";
    $tarCmd = sprintf(
        'tar -czf %s -C %s . 2>&1',
        escapeshellarg($archivePath),
        escapeshellarg($workDir)
    );
    exec($tarCmd, $tarOut, $tarCode);
    rrmdir_safe($workDir);

    if ($tarCode !== 0 || !is_file($archivePath)) {
        return ['ok' => false, 'error' => 'خطا در فشرده‌سازی بکاپ کلی'];
    }

    // Keep latest 5 full backups
    $fullFiles = glob(BACKUPS_DIR . '/khashi_builder_full_*.tar.gz') ?: [];
    usort($fullFiles, static fn(string $a, string $b): int => filemtime($b) <=> filemtime($a));
    foreach (array_slice($fullFiles, 5) as $old) {
        @unlink($old);
    }

    $sizeKb = round(filesize($archivePath) / 1024, 1);
    $caption = "🗄 <b>بکاپ کلی ربات‌ساز و تمام ربات‌ها</b>\n"
        . "━━━━━━━━━━━━━━━━━━━━\n"
        . "📦 تعداد ربات‌های بکاپ‌گیری‌شده: <b>{$okBots}</b> از " . count($bots) . "\n"
        . "📋 شامل: دیتابیس مادر + دیتابیس تک‌تک ربات‌ها (با نام کاربری ادمین‌ها) + فایل <code>admins_info.json</code>\n"
        . "💾 حجم کل: <code>{$sizeKb} KB</code>\n"
        . "📅 تاریخ: <code>" . date('Y-m-d H:i') . "</code>";

    tg_send_document($adminChatId, $archivePath, $caption, basename($archivePath));

    return ['ok' => true, 'bots_backed_up' => $okBots, 'size_kb' => $sizeKb];
}

/**
 * Safely imports a Mirza Pro or KashiBot (.sql or .sql.gz) database backup
 * into an isolated child bot database, runs KashiBot migrations (table.php),
 * ensures the bot owner is registered as admin, and preserves the builder SMS secret.
 */
function import_child_bot_backup(array $bot, string $fileId, string $fileName): array
{
    $lowerName = strtolower($fileName);
    $isGz      = str_ends_with($lowerName, '.sql.gz') || str_ends_with($lowerName, '.gz');
    $isSql     = str_ends_with($lowerName, '.sql');

    if (!$isSql && !$isGz) {
        return ['ok' => false, 'error' => 'فرمت فایل مجاز نیست. فقط فایل‌های .sql یا .sql.gz پشتیبانی می‌شوند.'];
    }

    // 1. Fetch file path from Telegram
    $fileInfo = tg_call('getFile', ['file_id' => $fileId]);
    if (empty($fileInfo['ok']) || empty($fileInfo['result']['file_path'])) {
        return ['ok' => false, 'error' => 'خطا در دریافت اطلاعات فایل از تلگرام.'];
    }
    $fileSize = (int) ($fileInfo['result']['file_size'] ?? 0);
    if ($fileSize > 20 * 1024 * 1024) {
        return ['ok' => false, 'error' => 'حجم فایل بکاپ نباید بیشتر از ۲۰ مگابایت باشد.'];
    }

    $downloadUrl = 'https://api.telegram.org/file/bot' . BOT_TOKEN . '/' . $fileInfo['result']['file_path'];
    $tmpRaw      = tempnam(sys_get_temp_dir(), 'kb_imp_raw_');
    $tmpSql      = tempnam(sys_get_temp_dir(), 'kb_imp_sql_');
    $cnfFile     = tempnam(sys_get_temp_dir(), 'kb_imp_cnf_');

    if ($tmpRaw === false || $tmpSql === false || $cnfFile === false) {
        return ['ok' => false, 'error' => 'خطا در ایجاد فایل موقت روی سرور.'];
    }

    try {
        // 2. Download file
        $ch = curl_init($downloadUrl);
        $fp = fopen($tmpRaw, 'wb');
        curl_setopt_array($ch, [
            CURLOPT_FILE           => $fp,
            CURLOPT_TIMEOUT        => 60,
            CURLOPT_FOLLOWLOCATION => true,
        ]);
        $dlOk = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        fclose($fp);

        if (!$dlOk || $httpCode !== 200 || filesize($tmpRaw) < 20) {
            return ['ok' => false, 'error' => 'دانلود فایل بکاپ از تلگرام ناموفق بود.'];
        }

        // 3. Decompress if .gz
        if ($isGz) {
            $gz = gzopen($tmpRaw, 'rb');
            if ($gz === false) {
                return ['ok' => false, 'error' => 'فایل فشرده .gz معتبر نیست.'];
            }
            $outFp = fopen($tmpSql, 'wb');
            while (!gzeof($gz)) {
                fwrite($outFp, (string) gzread($gz, 65536));
            }
            gzclose($gz);
            fclose($outFp);
        } else {
            copy($tmpRaw, $tmpSql);
        }

        // 4. Sanitize SQL dump: strip CREATE DATABASE / USE / DEFINER clauses so it imports cleanly into child DB
        $sqlContent = (string) file_get_contents($tmpSql);
        if (stripos($sqlContent, 'CREATE TABLE') === false && stripos($sqlContent, 'INSERT INTO') === false) {
            return ['ok' => false, 'error' => 'فایل ارسال‌شده یک بکاپ معتبر SQL نیست.'];
        }
        $sqlContent = preg_replace('/^\s*(CREATE\s+DATABASE|USE\s+).*?;\s*$/im', '', $sqlContent);
        $sqlContent = preg_replace('/DEFINER\s*=\s*`[^`]+`@`[^`]+`/i', '', (string) $sqlContent);
        file_put_contents($tmpSql, "SET FOREIGN_KEY_CHECKS=0;\n" . $sqlContent . "\nSET FOREIGN_KEY_CHECKS=1;\n");

        // 5. Safety backup before overwrite
        backup_child_bot($bot, false);

        // 6. Import into isolated child bot DB using child DB credentials (cannot affect any other DB!)
        chmod($cnfFile, 0600);
        $cnfContent = "[client]\n"
            . "host=" . DB_HOST . "\n"
            . "user=" . $bot['db_user'] . "\n"
            . "password=\"" . str_replace(['\\', '"'], ['\\\\', '\\"'], (string) $bot['db_pass']) . "\"\n";
        file_put_contents($cnfFile, $cnfContent);

        $mysqlBin = trim((string) shell_exec('command -v mysql')) ?: '/usr/bin/mysql';
        $cmd = sprintf(
            '%s --defaults-extra-file=%s --default-character-set=utf8mb4 %s < %s 2>&1',
            escapeshellcmd($mysqlBin),
            escapeshellarg($cnfFile),
            escapeshellarg((string) $bot['db_name']),
            escapeshellarg($tmpSql)
        );
        exec($cmd, $impOut, $impCode);

        if ($impCode !== 0) {
            $errText = mb_substr(implode(' ', $impOut), 0, 250);
            return ['ok' => false, 'error' => "خطا در ایمپورت دیتابیس: {$errText}"];
        }

        // 7. Run KashiBot table.php to migrate Mirza schema to KashiBot & re-sync webhook
        $botDir = BOTS_DIR . '/' . $bot['slug'];
        if (is_dir($botDir)) {
            $migCmd = sprintf('cd %s && %s table.php 2>&1', escapeshellarg($botDir), escapeshellcmd(PHP_CLI_BIN));
            exec($migCmd);
        }

        // 8. Restore builder SMS webhook secret & guarantee owner is in child admin table
        $childPdo = new PDO(
            'mysql:host=' . DB_HOST . ";dbname={$bot['db_name']};charset=utf8mb4",
            (string) $bot['db_user'],
            (string) $bot['db_pass'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        $cfgStmt = $childPdo->prepare("INSERT INTO config (scope, name, value) VALUES ('setting', ?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)");
        $cfgStmt->execute(['sms_webhook_secret', (string) $bot['sms_secret']]);
        $cfgStmt->execute(['sms_autoverify_enabled', '1']);

        $admCheck = $childPdo->prepare('SELECT 1 FROM admin WHERE id_admin = ? LIMIT 1');
        $admCheck->execute([(string) $bot['owner_id']]);
        if (!$admCheck->fetchColumn()) {
            $childPdo->prepare("INSERT INTO admin (id_admin, rule) VALUES (?, 'administrator')")
                ->execute([(string) $bot['owner_id']]);
        }

        return ['ok' => true];
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => 'خطا در بازیابی بکاپ: ' . $e->getMessage()];
    } finally {
        @unlink($tmpRaw);
        @unlink($tmpSql);
        @unlink($cnfFile);
    }
}
