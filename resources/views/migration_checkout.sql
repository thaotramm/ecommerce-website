-- Chạy trong phpMyAdmin (tab SQL) trên CSDL ecommerce_db nếu tài khoản MySQL không có quyền tự ALTER/CREATE.
-- (Mặc định ứng dụng tự chạy các lệnh này khi có người truy cập: xem ensure_checkout_schema() trong functions.php)
USE ecommerce_db;

-- 1) Biến thể màu / kích cỡ: mỗi dòng = 1 cặp (màu, cỡ) của 1 sản phẩm, có tồn kho riêng
CREATE TABLE IF NOT EXISTS product_variants (
  id INT(11) NOT NULL AUTO_INCREMENT PRIMARY KEY,
  product_id INT(11) NOT NULL,
  color VARCHAR(50) NOT NULL DEFAULT '',
  size VARCHAR(30) NOT NULL DEFAULT '',
  stock INT(11) NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_variant (product_id, color, size),
  KEY idx_product (product_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2) Chi tiết đơn hàng lưu biến thể khách đã chọn (người bán thấy đúng màu/cỡ cần giao)
ALTER TABLE order_items
  ADD COLUMN variant_id    INT(11)     NULL,
  ADD COLUMN variant_color VARCHAR(50) NULL,
  ADD COLUMN variant_size  VARCHAR(30) NULL;

-- 3) Đơn hàng: tách riêng mã giảm phí vận chuyển
ALTER TABLE orders
  ADD COLUMN ship_discount    DECIMAL(12,0) NOT NULL DEFAULT 0,
  ADD COLUMN ship_coupon_code VARCHAR(30)   NULL;

-- 4) Mã giảm giá có loại "shipping" (giảm phí vận chuyển)
ALTER TABLE coupons MODIFY COLUMN discount_type ENUM('percent','fixed','shipping') NOT NULL DEFAULT 'percent';

-- ===== DỮ LIỆU MẪU để thử (bỏ comment và sửa product_id cho đúng sản phẩm của bạn) =====
-- Áo: 2 màu x 2 cỡ
-- INSERT INTO product_variants (product_id, color, size, stock) VALUES
--   (1, 'Đen',   'M', 5), (1, 'Đen',   'L', 3),
--   (1, 'Trắng', 'M', 4), (1, 'Trắng', 'L', 0);
-- Điện thoại: chỉ có màu (size để trống)
-- INSERT INTO product_variants (product_id, color, size, stock) VALUES
--   (2, 'Xanh', '', 2), (2, 'Đen', '', 5);
