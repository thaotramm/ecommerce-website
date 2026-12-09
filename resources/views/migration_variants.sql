-- Chạy trong phpMyAdmin (tab SQL) trên CSDL ecommerce_db.
-- (Không bắt buộc: website cũng tự chạy các lệnh này khi có người truy cập, nếu tài khoản DB có quyền ALTER.)
USE ecommerce_db;

-- 1) Giỏ hàng: mỗi (sản phẩm + ảnh/màu đã chọn) là 1 dòng riêng
ALTER TABLE cart_items ADD COLUMN IF NOT EXISTS image_id INT(11) NOT NULL DEFAULT 0 AFTER product_id;
ALTER TABLE cart_items ADD UNIQUE KEY uq_cart_variant (customer_id, product_id, image_id);
ALTER TABLE cart_items DROP INDEX uq_cart;

-- 2) Chi tiết đơn hàng: lưu ảnh khách đã chọn để người bán thấy đúng màu cần giao
ALTER TABLE order_items ADD COLUMN IF NOT EXISTS image_path VARCHAR(255) NULL AFTER product_name;
