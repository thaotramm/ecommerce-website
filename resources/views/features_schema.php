<?php
/** Tự thêm bảng/cột cho: mã giảm giá, phí ship, VNPay, quên mật khẩu. Chạy 1 lần mỗi phiên. */
function ensure_features_schema(PDO $pdo): void {
    if (session_status() === PHP_SESSION_NONE) @session_start();
    if (!empty($_SESSION['features_schema_v1'])) return;
    $ex = function (string $sql) use ($pdo) {
        try { $pdo->exec($sql); } catch (Throwable $e) { error_log('features_schema: ' . $e->getMessage()); }
    };
    try {
        $hasCol = function (string $t, string $c) use ($pdo): bool {
            return (bool)$pdo->query("SHOW COLUMNS FROM `$t` LIKE " . $pdo->quote($c))->fetch();
        };

        // --- orders: phí ship, giảm giá, tọa độ giao hàng, thời điểm giao ---
        $cols = [
            ['subtotal',        "DECIMAL(12,0) NOT NULL DEFAULT 0"],
            ['discount_amount', "DECIMAL(12,0) NOT NULL DEFAULT 0"],
            ['coupon_code',     "VARCHAR(30) NULL"],
            ['shipping_fee',    "DECIMAL(12,0) NOT NULL DEFAULT 0"],
            ['distance_km',     "DECIMAL(8,1) NULL"],
            ['ship_lat',        "DECIMAL(10,7) NULL"],
            ['ship_lng',        "DECIMAL(10,7) NULL"],
            ['shipped_at',      "DATETIME NULL"],
        ];
        foreach ($cols as [$c, $ddl]) if (!$hasCol('orders', $c)) $ex("ALTER TABLE orders ADD COLUMN `$c` $ddl");

        $type = (string)($pdo->query("SHOW COLUMNS FROM orders LIKE 'payment_method'")->fetch()['Type'] ?? '');
        if ($type !== '' && stripos($type, 'vnpay') === false) {
            $ex("ALTER TABLE orders MODIFY payment_method ENUM('cod','bank','vnpay') NOT NULL DEFAULT 'cod'");
        }

        // --- mã giảm giá ---
        $ex("CREATE TABLE IF NOT EXISTS coupons (
            id INT(11) NOT NULL AUTO_INCREMENT PRIMARY KEY,
            seller_id INT(11) NOT NULL,
            code VARCHAR(30) NOT NULL,
            title VARCHAR(150) NULL,
            discount_type ENUM('percent','fixed') NOT NULL DEFAULT 'percent',
            discount_value DECIMAL(12,0) NOT NULL,
            max_discount DECIMAL(12,0) NULL,
            min_order DECIMAL(12,0) NOT NULL DEFAULT 0,
            usage_limit INT(11) NULL,
            used_count INT(11) NOT NULL DEFAULT 0,
            start_at DATETIME NULL,
            end_at DATETIME NULL,
            status ENUM('active','paused') NOT NULL DEFAULT 'active',
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_seller_code (seller_id, code),
            KEY idx_seller (seller_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $ex("CREATE TABLE IF NOT EXISTS coupon_products (
            coupon_id INT(11) NOT NULL,
            product_id INT(11) NOT NULL,
            PRIMARY KEY (coupon_id, product_id),
            KEY idx_product (product_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $ex("CREATE TABLE IF NOT EXISTS coupon_usages (
            id INT(11) NOT NULL AUTO_INCREMENT PRIMARY KEY,
            coupon_id INT(11) NOT NULL,
            customer_id INT(11) NOT NULL,
            order_id INT(11) NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_cc (coupon_id, customer_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        // --- VNPay: mỗi lần thanh toán có thể gồm nhiều đơn (nhiều shop) ---
        $ex("CREATE TABLE IF NOT EXISTS payment_groups (
            id INT(11) NOT NULL AUTO_INCREMENT PRIMARY KEY,
            txn_ref VARCHAR(40) NOT NULL UNIQUE,
            customer_id INT(11) NOT NULL,
            order_ids VARCHAR(255) NOT NULL,
            amount DECIMAL(12,0) NOT NULL,
            status ENUM('pending','paid','failed') NOT NULL DEFAULT 'pending',
            vnp_transaction_no VARCHAR(40) NULL,
            vnp_bank_code VARCHAR(30) NULL,
            vnp_response_code VARCHAR(10) NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            paid_at DATETIME NULL,
            KEY idx_cust (customer_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        // --- cache tọa độ ---
        $ex("CREATE TABLE IF NOT EXISTS geo_cache (
            qhash CHAR(40) NOT NULL PRIMARY KEY,
            query_text VARCHAR(300) NOT NULL,
            lat DECIMAL(10,7) NOT NULL,
            lng DECIMAL(10,7) NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        // --- quên mật khẩu ---
        $ex("CREATE TABLE IF NOT EXISTS password_resets (
            id INT(11) NOT NULL AUTO_INCREMENT PRIMARY KEY,
            account_type ENUM('customer','seller') NOT NULL,
            account_id INT(11) NOT NULL,
            token_hash CHAR(64) NOT NULL,
            expires_at DATETIME NOT NULL,
            used_at DATETIME NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_token (token_hash),
            KEY idx_acc (account_type, account_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $_SESSION['features_schema_v1'] = true;
    } catch (Throwable $e) {
        // thiếu quyền ALTER/CREATE -> chạy tay migration_features.sql
    }
}
