-- KhashiBuilder Master Database Schema (MySQL 8+ / MariaDB 10.6+)
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `settings` (
    `k` VARCHAR(100) NOT NULL PRIMARY KEY,
    `v` TEXT NULL,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `users` (
    `id` BIGINT NOT NULL PRIMARY KEY COMMENT 'Telegram User ID',
    `username` VARCHAR(128) NULL,
    `first_name` VARCHAR(255) NULL,
    `balance` BIGINT NOT NULL DEFAULT 0 COMMENT 'Wallet balance in Toman',
    `step` VARCHAR(100) NOT NULL DEFAULT 'none',
    `step_data` TEXT NULL,
    `is_banned` TINYINT(1) NOT NULL DEFAULT 0,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `quota_packages` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `title` VARCHAR(120) NOT NULL,
    `price_toman` BIGINT NOT NULL COMMENT 'Price paid from wallet (Toman)',
    `quota_toman` BIGINT NOT NULL COMMENT 'Auto-verify volume granted (Toman)',
    `sort_order` INT NOT NULL DEFAULT 0,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `child_bots` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `owner_id` BIGINT NOT NULL,
    `bot_type` ENUM('vpn', 'shop') NOT NULL DEFAULT 'vpn',
    `bot_tg_id` BIGINT NOT NULL,
    `bot_username` VARCHAR(128) NOT NULL,
    `bot_name` VARCHAR(255) NULL,
    `bot_token` VARCHAR(255) NOT NULL,
    `slug` VARCHAR(64) NOT NULL UNIQUE COMMENT 'Directory name under bots/',
    `db_name` VARCHAR(64) NOT NULL UNIQUE,
    `db_user` VARCHAR(64) NOT NULL,
    `db_pass` VARCHAR(128) NOT NULL,
    `sms_secret` VARCHAR(64) NOT NULL,
    `status` ENUM('active', 'suspended', 'expired', 'deleted') NOT NULL DEFAULT 'active',
    `expires_at` DATETIME NOT NULL,
    `auto_renew` TINYINT(1) NOT NULL DEFAULT 1,
    `expiry_notified_stage` TINYINT NOT NULL DEFAULT 0 COMMENT '0=none, 1=3d, 2=1d, 3=expired',
    `quota_remaining` BIGINT NOT NULL DEFAULT 0 COMMENT 'Remaining auto-verify quota in Toman',
    `quota_used_total` BIGINT NOT NULL DEFAULT 0 COMMENT 'Total auto-verified amount in Toman',
    `auto_verify_count` INT NOT NULL DEFAULT 0,
    `last_auto_verify_at` DATETIME NULL,
    `last_quota_alert_at` DATETIME NULL,
    `auto_backup_enabled` TINYINT(1) NOT NULL DEFAULT 1,
    `auto_backup_hours` INT NOT NULL DEFAULT 24 COMMENT '6, 12, 24',
    `last_backup_at` DATETIME NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_owner` (`owner_id`),
    INDEX `idx_status_expires` (`status`, `expires_at`),
    UNIQUE KEY `uniq_bot_tg_id` (`bot_tg_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `wallet_invoices` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `order_code` VARCHAR(32) NOT NULL UNIQUE,
    `user_id` BIGINT NOT NULL,
    `base_amount` BIGINT NOT NULL COMMENT 'Requested charge amount in Toman',
    `unique_amount` BIGINT NOT NULL COMMENT 'Unique amount with random suffix in Toman',
    `method` ENUM('card_sms', 'card_manual') NOT NULL DEFAULT 'card_sms',
    `status` ENUM('pending', 'waiting_admin', 'paid', 'expired', 'rejected') NOT NULL DEFAULT 'pending',
    `receipt_file_id` VARCHAR(255) NULL,
    `note` VARCHAR(255) NULL,
    `expires_at` DATETIME NOT NULL,
    `paid_at` DATETIME NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_status_amount` (`status`, `unique_amount`),
    INDEX `idx_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `transactions` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `user_id` BIGINT NOT NULL,
    `child_bot_id` INT NULL,
    `type` ENUM('charge_sms', 'charge_manual', 'admin_adjust', 'bot_create', 'bot_renew', 'quota_buy') NOT NULL,
    `amount` BIGINT NOT NULL COMMENT 'Positive for credit, negative for debit (Toman)',
    `balance_after` BIGINT NOT NULL,
    `description` VARCHAR(255) NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_user_created` (`user_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `quota_logs` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `child_bot_id` INT NOT NULL,
    `owner_id` BIGINT NOT NULL,
    `event_type` ENUM('purchase', 'deduct', 'refund', 'blocked_no_quota', 'blocked_expired', 'admin_grant') NOT NULL,
    `amount_toman` BIGINT NOT NULL,
    `quota_after` BIGINT NOT NULL,
    `order_id` VARCHAR(64) NULL,
    `note` VARCHAR(255) NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_bot_created` (`child_bot_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Default Settings
INSERT IGNORE INTO `settings` (`k`, `v`) VALUES
    ('monthly_price_toman', '550000'),
    ('shop_monthly_price_toman', '550000'),
    ('free_trial_quota_toman', '0'),
    ('low_quota_warn_toman', '200000'),
    ('card_number', ''),
    ('card_holder', ''),
    ('support_username', ''),
    ('sms_autoverify_enabled', '1'),
    ('sms_webhook_secret', ''),
    ('sms_invoice_expire_min', '15'),
    ('min_charge_toman', '50000'),
    ('max_bots_per_user', '5');

-- Default Quota Packages (Model 2: 100k Toman -> 2M Toman auto-verify ceiling, scaling up)
INSERT INTO `quota_packages` (`title`, `price_toman`, `quota_toman`, `sort_order`, `is_active`)
SELECT * FROM (
    SELECT '🥉 بسته پایه (سقف ۱ میلیون)' AS title, 50000 AS price_toman, 1000000 AS quota_toman, 1 AS sort_order, 1 AS is_active
    UNION ALL SELECT '🥈 بسته استاندارد (سقف ۲ میلیون)', 100000, 2000000, 2, 1
    UNION ALL SELECT '🥇 بسته نقره‌ای (سقف ۵ میلیون)', 225000, 5000000, 3, 1
    UNION ALL SELECT '💎 بسته طلایی (سقف ۱۰ میلیون)', 420000, 10000000, 4, 1
    UNION ALL SELECT '👑 بسته سازمانی (سقف ۲۰ میلیون)', 780000, 20000000, 5, 1
) AS defaults
WHERE NOT EXISTS (SELECT 1 FROM `quota_packages` LIMIT 1);
