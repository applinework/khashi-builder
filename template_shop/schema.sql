-- KashiShop Digital Store Bot Schema (Isolated per child store)
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `settings` (
    `k` VARCHAR(100) NOT NULL PRIMARY KEY,
    `v` TEXT NULL,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `users` (
    `id` BIGINT NOT NULL PRIMARY KEY,
    `username` VARCHAR(128) NULL,
    `first_name` VARCHAR(255) NULL,
    `balance` BIGINT NOT NULL DEFAULT 0,
    `step` VARCHAR(100) NOT NULL DEFAULT 'none',
    `step_data` TEXT NULL,
    `is_banned` TINYINT(1) NOT NULL DEFAULT 0,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `categories` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `title` VARCHAR(150) NOT NULL,
    `description` TEXT NULL,
    `sort_order` INT NOT NULL DEFAULT 0,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `products` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `category_id` INT NOT NULL,
    `title` VARCHAR(180) NOT NULL,
    `description` TEXT NULL,
    `price_toman` BIGINT NOT NULL,
    `delivery_type` ENUM('stock', 'manual') NOT NULL DEFAULT 'stock',
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `sort_order` INT NOT NULL DEFAULT 0,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_cat` (`category_id`, `is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `stock_items` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `product_id` INT NOT NULL,
    `email` VARCHAR(255) NULL,
    `password` VARCHAR(255) NULL,
    `twofa` VARCHAR(255) NULL,
    `extra_note` TEXT NULL,
    `is_sold` TINYINT(1) NOT NULL DEFAULT 0,
    `sold_to_user_id` BIGINT NULL,
    `sold_order_id` INT NULL,
    `sold_at` DATETIME NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_prod_sold` (`product_id`, `is_sold`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `custom_buttons` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `title` VARCHAR(120) NOT NULL,
    `btn_type` ENUM('text', 'url') NOT NULL DEFAULT 'text',
    `content` TEXT NOT NULL,
    `style` ENUM('primary', 'success', 'danger') NOT NULL DEFAULT 'primary',
    `sort_order` INT NOT NULL DEFAULT 0,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `discount_codes` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `code` VARCHAR(50) NOT NULL UNIQUE,
    `percent` INT NOT NULL DEFAULT 10,
    `max_uses` INT NOT NULL DEFAULT 100,
    `used_count` INT NOT NULL DEFAULT 0,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `invoices` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `order_code` VARCHAR(32) NOT NULL UNIQUE,
    `user_id` BIGINT NOT NULL,
    `product_id` INT NULL COMMENT 'NULL = wallet charge, >0 = direct product purchase',
    `discount_code` VARCHAR(50) NULL,
    `base_amount` BIGINT NOT NULL,
    `unique_amount` BIGINT NOT NULL,
    `status` ENUM('pending', 'waiting_admin', 'paid', 'expired', 'rejected') NOT NULL DEFAULT 'pending',
    `receipt_file_id` VARCHAR(255) NULL,
    `note` VARCHAR(255) NULL,
    `expires_at` DATETIME NOT NULL,
    `paid_at` DATETIME NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_status_amt` (`status`, `unique_amount`),
    INDEX `idx_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `orders` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `order_code` VARCHAR(32) NOT NULL UNIQUE,
    `user_id` BIGINT NOT NULL,
    `product_id` INT NOT NULL,
    `product_title` VARCHAR(180) NOT NULL,
    `amount_toman` BIGINT NOT NULL,
    `stock_item_id` INT NULL,
    `delivered_payload` TEXT NULL,
    `status` ENUM('delivered', 'pending_manual') NOT NULL DEFAULT 'delivered',
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_user_created` (`user_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `settings` (`k`, `v`) VALUES
    ('shop_name', 'فروشگاه اکانت و محصولات دیجیتالی'),
    ('welcome_text', 'خوش آمدید! محصولات دیجیتالی (اکانت پریمیوم، لایسنس، گیفت‌کارت و...) را با تحویل آنی و خودکار تهیه کنید.'),
    ('card_number', ''),
    ('card_holder', ''),
    ('support_username', ''),
    ('sms_autoverify_enabled', '1'),
    ('sms_webhook_secret', ''),
    ('sms_invoice_expire_min', '15'),
    ('show_usd_rate', '1'),
    ('webhook_secret', '');
