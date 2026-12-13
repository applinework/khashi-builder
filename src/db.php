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
    static $cache = [];
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }
    $stmt = db()->prepare('SELECT v FROM settings WHERE k = ? LIMIT 1');
    $stmt->execute([$key]);
    $row = $stmt->fetch();
    $val = ($row && $row['v'] !== null) ? (string) $row['v'] : $default;
    $cache[$key] = $val;
    return $val;
}

function setting_set(string $key, string $value): void
{
    $stmt = db()->prepare('INSERT INTO settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)');
    $stmt->execute([$key, $value]);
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
