<?php
declare(strict_types=1);

/**
 * Master Database connection & core data access helpers for KhashiBuilder.
 */

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $dsn = sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', DB_HOST, DB_NAME);
    $pdo = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
    $pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci");
    ensure_builder_schema_upgrades($pdo);
    return $pdo;
}

/**
 * Non-destructive, idempotent schema upgrade for existing live databases.
 * Never drops or alters existing data — only adds new columns/settings if absent.
 */
function ensure_builder_schema_upgrades(PDO $pdo): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;
    try {
        $col = $pdo->query("SHOW COLUMNS FROM `child_bots` LIKE 'bot_type'")->fetch();
        if (!$col) {
            $pdo->exec("ALTER TABLE `child_bots` ADD COLUMN `bot_type` ENUM('vpn','shop') NOT NULL DEFAULT 'vpn' AFTER `owner_id`");
        }
        $pdo->exec("INSERT IGNORE INTO `settings` (`k`, `v`) VALUES ('shop_monthly_price_toman', '550000')");
        $pdo->exec("INSERT IGNORE INTO `settings` (`k`, `v`) VALUES ('reseller_panel_url', '')");
        $pdo->exec("INSERT IGNORE INTO `settings` (`k`, `v`) VALUES ('reseller_panel_token', '')");
        $pdo->exec("INSERT IGNORE INTO `settings` (`k`, `v`) VALUES ('reseller_panel_enabled', '1')");
        $pdo->exec("INSERT IGNORE INTO `settings` (`k`, `v`) VALUES ('premium_bot_price_toman', '0')");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `reseller_plans` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `title` VARCHAR(120) NOT NULL,
                `role_id` INT UNSIGNED NOT NULL,
                `price_toman` BIGINT UNSIGNED NOT NULL DEFAULT 0,
                `duration_days` INT UNSIGNED NOT NULL DEFAULT 30,
                `description` TEXT NULL,
                `is_active` TINYINT(1) NOT NULL DEFAULT 1,
                `sort_order` INT NOT NULL DEFAULT 0,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `reseller_panels` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `owner_id` BIGINT NOT NULL,
                `plan_id` INT UNSIGNED NOT NULL,
                `role_id` INT UNSIGNED NOT NULL,
                `remote_admin_id` BIGINT UNSIGNED NOT NULL DEFAULT 0,
                `username` VARCHAR(100) NOT NULL,
                `password` VARCHAR(120) NOT NULL,
                `login_url` VARCHAR(255) NOT NULL DEFAULT '',
                `status` ENUM('active','expired','suspended','deleted') NOT NULL DEFAULT 'active',
                `expires_at` DATETIME NOT NULL,
                `auto_renew` TINYINT(1) NOT NULL DEFAULT 1,
                `expiry_notified_stage` TINYINT NOT NULL DEFAULT 0,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `idx_rp_owner` (`owner_id`),
                KEY `idx_rp_status_exp` (`status`, `expires_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
        $gbCol = $pdo->query("SHOW COLUMNS FROM `reseller_plans` LIKE 'traffic_gb'")->fetch();
        if (!$gbCol) {
            $pdo->exec("ALTER TABLE `reseller_plans` ADD COLUMN `traffic_gb` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `role_id`");
        }
        $trUserCol = $pdo->query("SHOW COLUMNS FROM `users` LIKE 'trial_used'")->fetch();
        if (!$trUserCol) {
            $pdo->exec("ALTER TABLE `users` ADD COLUMN `trial_used` TINYINT(1) NOT NULL DEFAULT 0 AFTER `is_banned`");
        }
        $trBotCol = $pdo->query("SHOW COLUMNS FROM `child_bots` LIKE 'is_trial'")->fetch();
        if (!$trBotCol) {
            $pdo->exec("ALTER TABLE `child_bots` ADD COLUMN `is_trial` TINYINT(1) NOT NULL DEFAULT 0 AFTER `bot_type`");
        }
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `premium_bot_requests` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `user_id` BIGINT NOT NULL,
                `requested_username` VARCHAR(100) NOT NULL,
                `bot_token` VARCHAR(150) NULL,
                `status` ENUM('pending','completed','disabled','rejected') NOT NULL DEFAULT 'pending',
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `idx_pbr_user` (`user_id`),
                KEY `idx_pbr_status` (`status`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
        $pbrStatusCol = $pdo->query("SHOW COLUMNS FROM `premium_bot_requests` LIKE 'status'")->fetch();
        if ($pbrStatusCol && !str_contains((string) ($pbrStatusCol['Type'] ?? ''), 'disabled')) {
            $pdo->exec("ALTER TABLE `premium_bot_requests` MODIFY COLUMN `status` ENUM('pending','completed','disabled','rejected') NOT NULL DEFAULT 'pending'");
        }
        $pbrPaidCol = $pdo->query("SHOW COLUMNS FROM `premium_bot_requests` LIKE 'paid_amount'")->fetch();
        if (!$pbrPaidCol) {
            $pdo->exec("ALTER TABLE `premium_bot_requests` ADD COLUMN `paid_amount` BIGINT UNSIGNED NOT NULL DEFAULT 0 AFTER `bot_token`");
        }
        $txTypeCol = $pdo->query("SHOW COLUMNS FROM `transactions` LIKE 'type'")->fetch();
        if ($txTypeCol && stripos((string) ($txTypeCol['Type'] ?? ''), 'enum') !== false) {
            $pdo->exec("ALTER TABLE `transactions` MODIFY COLUMN `type` VARCHAR(50) NOT NULL");
        }
    } catch (Throwable $e) {
        error_log('Schema upgrade check warning: ' . $e->getMessage());
    }
}

function db_admin(): PDO
{
    static $adminPdo = null;
    if ($adminPdo instanceof PDO) {
        return $adminPdo;
    }

    $dsn = sprintf('mysql:host=%s;charset=utf8mb4', MYSQL_ADMIN_HOST);
    $adminPdo = new PDO($dsn, MYSQL_ADMIN_USER, MYSQL_ADMIN_PASS, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
    return $adminPdo;
}

function setting_get(string $key, string $default = ''): string
{
    if (!isset($GLOBALS['__kb_settings_cache']) || !is_array($GLOBALS['__kb_settings_cache'])) {
        $GLOBALS['__kb_settings_cache'] = [];
    }
    if (array_key_exists($key, $GLOBALS['__kb_settings_cache'])) {
        return $GLOBALS['__kb_settings_cache'][$key];
    }
    $stmt = db()->prepare('SELECT v FROM settings WHERE k = ? LIMIT 1');
    $stmt->execute([$key]);
    $row = $stmt->fetch();
    $val = ($row && $row['v'] !== null) ? (string) $row['v'] : $default;
    $GLOBALS['__kb_settings_cache'][$key] = $val;
    return $val;
}

function setting_set(string $key, string $value): void
{
    $stmt = db()->prepare('INSERT INTO settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)');
    $stmt->execute([$key, $value]);
    if (!isset($GLOBALS['__kb_settings_cache']) || !is_array($GLOBALS['__kb_settings_cache'])) {
        $GLOBALS['__kb_settings_cache'] = [];
    }
    $GLOBALS['__kb_settings_cache'][$key] = $value;
}

function user_ensure(int $userId, ?string $username = null, ?string $firstName = null): array
{
    $stmt = db()->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
    $stmt->execute([$userId]);
    $user = $stmt->fetch();

    if (!$user) {
        $ins = db()->prepare('INSERT INTO users (id, username, first_name) VALUES (?, ?, ?)');
        $ins->execute([$userId, $username, $firstName]);
        $stmt->execute([$userId]);
        $user = $stmt->fetch();
    } else {
        if ($username !== null || $firstName !== null) {
            $upd = db()->prepare('UPDATE users SET username = COALESCE(?, username), first_name = COALESCE(?, first_name) WHERE id = ?');
            $upd->execute([$username, $firstName, $userId]);
        }
    }

    return $user;
}

function user_get(int $userId): ?array
{
    $stmt = db()->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
    $stmt->execute([$userId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function user_set_step(int $userId, string $step, ?array $data = null): void
{
    $json = $data !== null ? json_encode($data, JSON_UNESCAPED_UNICODE) : null;
    $stmt = db()->prepare('UPDATE users SET step = ?, step_data = ? WHERE id = ?');
    $stmt->execute([$step, $json, $userId]);
}

/**
 * Atomically credits a user's wallet and logs the transaction.
 */
function wallet_credit(int $userId, int $amount, string $type, string $description, ?int $childBotId = null): int
{
    if ($amount <= 0) {
        throw new InvalidArgumentException('Credit amount must be positive.');
    }

    $pdo = db();
    $ownTx = !$pdo->inTransaction();
    if ($ownTx) {
        $pdo->beginTransaction();
    }

    try {
        $upd = $pdo->prepare('UPDATE users SET balance = balance + ? WHERE id = ?');
        $upd->execute([$amount, $userId]);

        $sel = $pdo->prepare('SELECT balance FROM users WHERE id = ?');
        $sel->execute([$userId]);
        $newBalance = (int) $sel->fetchColumn();

        $log = $pdo->prepare(
            'INSERT INTO transactions (user_id, child_bot_id, type, amount, balance_after, description)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $log->execute([$userId, $childBotId, $type, $amount, $newBalance, $description]);

        if ($ownTx) {
            $pdo->commit();
        }
        return $newBalance;
    } catch (Throwable $e) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Atomically debits a user's wallet ONLY if balance >= amount.
 * Returns ['ok' => bool, 'balance' => int].
 */
function wallet_debit(int $userId, int $amount, string $type, string $description, ?int $childBotId = null): array
{
    if ($amount <= 0) {
        throw new InvalidArgumentException('Debit amount must be positive.');
    }

    $pdo = db();
    $ownTx = !$pdo->inTransaction();
    if ($ownTx) {
        $pdo->beginTransaction();
    }

    try {
        $upd = $pdo->prepare('UPDATE users SET balance = balance - ? WHERE id = ? AND balance >= ?');
        $upd->execute([$amount, $userId, $amount]);

        if ($upd->rowCount() === 0) {
            if ($ownTx) {
                $pdo->rollBack();
            }
            $sel = $pdo->prepare('SELECT balance FROM users WHERE id = ?');
            $sel->execute([$userId]);
            return ['ok' => false, 'balance' => (int) $sel->fetchColumn()];
        }

        $sel = $pdo->prepare('SELECT balance FROM users WHERE id = ?');
        $sel->execute([$userId]);
        $newBalance = (int) $sel->fetchColumn();

        $log = $pdo->prepare(
            'INSERT INTO transactions (user_id, child_bot_id, type, amount, balance_after, description)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $log->execute([$userId, $childBotId, $type, -$amount, $newBalance, $description]);

        if ($ownTx) {
            $pdo->commit();
        }
        return ['ok' => true, 'balance' => $newBalance];
    } catch (Throwable $e) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}
