-- Chạy trong phpMyAdmin (tab SQL) trên CSDL ecommerce_db.
-- (Không bắt buộc: website tự chạy các lệnh này khi có người truy cập, nếu tài khoản DB có quyền ALTER.)
USE ecommerce_db;

-- 1) Ảnh sản phẩm gắn với 1 màu -> khách chọn màu nào thì ảnh màu đó hiện ra (trang sản phẩm, giỏ hàng, thanh toán)
ALTER TABLE product_images ADD COLUMN IF NOT EXISTS color VARCHAR(50) NULL DEFAULT NULL;

-- 2) Giỏ hàng lưu biến thể (màu + kích cỡ) khách đã chọn
ALTER TABLE cart_items ADD COLUMN IF NOT EXISTS variant_id INT(11) NOT NULL DEFAULT 0 AFTER image_id;
ALTER TABLE cart_items ADD UNIQUE KEY uq_cart_v2 (customer_id, product_id, image_id, variant_id);
ALTER TABLE cart_items DROP INDEX uq_cart_variant;
