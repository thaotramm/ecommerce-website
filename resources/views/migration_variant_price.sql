-- Chạy trong phpMyAdmin (tab SQL) trên CSDL ecommerce_db.
-- (Không bắt buộc: website tự chạy các lệnh này khi có người truy cập, nếu tài khoản DB có quyền ALTER/CREATE.)
USE ecommerce_db;

-- Phân loại màu / kích cỡ của sản phẩm. price = NULL -> dùng giá bán của sản phẩm.
CREATE TABLE IF NOT EXISTS product_variants (
    id INT(11) NOT NULL AUTO_INCREMENT PRIMARY KEY,
    product_id INT(11) NOT NULL,
    color VARCHAR(50) NOT NULL DEFAULT '',
    size VARCHAR(30) NOT NULL DEFAULT '',
    price DECIMAL(12,0) NULL DEFAULT NULL,
    stock INT(11) NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_variant (product_id, color, size),
    KEY idx_product (product_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Nếu bảng product_variants đã có từ trước (chưa có cột giá riêng):
ALTER TABLE product_variants ADD COLUMN IF NOT EXISTS price DECIMAL(12,0) NULL DEFAULT NULL AFTER size;
