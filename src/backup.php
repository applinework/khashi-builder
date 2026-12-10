<?php
declare(strict_types=1);

/**
 * Automated & On-Demand MySQL Backup Manager for Child Bots.
 */

function backup_child_bot(array $bot, bool $sendToOwner = true): array
{
    $backupDir = BACKUPS_DIR . '/' . $bot['slug'];
    if (!is_dir($backupDir)) {
        @mkdir($backupDir, 0750, true);
    }

    $timestamp = date('Ymd_His');
    $sqlFile   = "{$backupDir}/kashibot_backup_{$bot['bot_username']}_{$timestamp}.sql";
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
            . "📅 تاریخ: <code>" . date('Y-m-d H:i') . "</code>\n"
            . "📦 حجم: <code>{$sizeKb} KB</code>\n"
            . "💡 این فایل کاملاً با <code>kashibot import</code> سازگار است.";
        tg_send_document((int) $bot['owner_id'], $gzFile, $caption, basename($gzFile));
    }

    return [
        'ok'      => true,
        'file'    => $gzFile,
        'size_kb' => $sizeKb,
    ];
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
