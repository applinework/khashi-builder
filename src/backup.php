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
