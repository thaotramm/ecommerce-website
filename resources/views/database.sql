-- Chạy file này trong phpMyAdmin (tab SQL) trên CSDL ecommerce_db
USE ecommerce_db;

-- Thêm cột ảnh cho sản phẩm (đường dẫn hoặc URL ảnh, ví dụ: uploads/ao-thun.jpg)
ALTER TABLE products ADD COLUMN IF NOT EXISTS image VARCHAR(255) NULL AFTER description;

-- Khách hàng (tách riêng với users_new để không ảnh hưởng tài khoản quản trị)
CREATE TABLE IF NOT EXISTS customers (
  id INT(11) NOT NULL AUTO_INCREMENT PRIMARY KEY,
  full_name VARCHAR(100) NOT NULL,
  email VARCHAR(150) NOT NULL UNIQUE,
  password VARCHAR(255) NOT NULL,
  phone VARCHAR(20) NULL,
  address VARCHAR(255) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS cart_items (
  id INT(11) NOT NULL AUTO_INCREMENT PRIMARY KEY,
  customer_id INT(11) NOT NULL,
  product_id INT(11) NOT NULL,
  quantity INT(11) NOT NULL DEFAULT 1,
  UNIQUE KEY uq_cart (customer_id, product_id),
  FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS orders (
  id INT(11) NOT NULL AUTO_INCREMENT PRIMARY KEY,
  customer_id INT(11) NOT NULL,
  receiver_name VARCHAR(100) NOT NULL,
  phone VARCHAR(20) NOT NULL,
  address VARCHAR(255) NOT NULL,
  note VARCHAR(255) NULL,
  payment_method ENUM('cod','bank') NOT NULL DEFAULT 'cod',
  total DECIMAL(12,0) NOT NULL DEFAULT 0,
  status ENUM('pending','confirmed','shipping','completed','cancelled') NOT NULL DEFAULT 'pending',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS order_items (
  id INT(11) NOT NULL AUTO_INCREMENT PRIMARY KEY,
  order_id INT(11) NOT NULL,
  product_id INT(11) NOT NULL,
  product_name VARCHAR(200) NOT NULL,
  price DECIMAL(12,0) NOT NULL,
  quantity INT(11) NOT NULL,
  KEY idx_product (product_id),
  FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS reviews (
  id INT(11) NOT NULL AUTO_INCREMENT PRIMARY KEY,
  product_id INT(11) NOT NULL,
  customer_id INT(11) NOT NULL,
  rating TINYINT NOT NULL,
  comment TEXT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_review (product_id, customer_id),
  FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS notifications (
  id INT(11) NOT NULL AUTO_INCREMENT PRIMARY KEY,
  customer_id INT(11) NOT NULL,
  message VARCHAR(255) NOT NULL,
  link VARCHAR(255) NULL,
  is_read TINYINT(1) NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_cust (customer_id, is_read),
  FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Địa chỉ theo tỉnh/thành - xã/phường (cần nhập dvhc_2025.sql trước)
ALTER TABLE customers
  ADD COLUMN IF NOT EXISTS province_id INT(11) NULL AFTER phone,
  ADD COLUMN IF NOT EXISTS ward_id INT(11) NULL AFTER province_id;

-- Ảnh đại diện (avatar) cho khách hàng và người bán
ALTER TABLE customers
  ADD COLUMN IF NOT EXISTS avatar VARCHAR(255) NULL AFTER full_name;

ALTER TABLE users_new
  ADD COLUMN IF NOT EXISTS avatar VARCHAR(255) NULL AFTER shop_name;

ALTER TABLE orders 
ADD COLUMN IF NOT EXISTS seller_id INT(11) NOT NULL DEFAULT 0 AFTER customer_id,
ADD INDEX idx_seller (seller_id);

-- Cập nhật seller_id cho các đơn hàng cũ (nếu có) dựa trên sản phẩm đầu tiên trong đơn
UPDATE orders o
JOIN (
    SELECT oi.order_id, MIN(p.user_id) AS uid
    FROM order_items oi
    JOIN products p ON p.id = oi.product_id
    GROUP BY oi.order_id
) t ON t.order_id = o.id
SET o.seller_id = t.uid
WHERE o.seller_id = 0;

ALTER TABLE orders 
ADD COLUMN IF NOT EXISTS payment_status ENUM('unpaid', 'paid', 'failed') NOT NULL DEFAULT 'unpaid' AFTER payment_method,
ADD COLUMN IF NOT EXISTS transaction_code VARCHAR(50) NULL AFTER payment_status,
ADD COLUMN IF NOT EXISTS paid_at DATETIME NULL AFTER transaction_code;
ALTER TABLE customers ADD COLUMN status ENUM('active','locked') NOT NULL DEFAULT 'active';
ALTER TABLE users_new
  ADD COLUMN status ENUM('active','locked') NOT NULL DEFAULT 'active',
  ADD COLUMN shop_status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'approved',
  ADD COLUMN reject_reason VARCHAR(255) NULL;
INSERT INTO users_new (username, email, PASSWORD, role, shop_name)
VALUES ('admin', 'admin@example.com',
        '$2y$10$ZxhcjhhhLaY3Ox1LvAfelOpTrvrOVN227/IDimGGR/NEPdAhoizyW',
        'admin', 'Quản trị');
        UPDATE users_new
SET PASSWORD = '$2y$10$ZxhcjhhhLaY3Ox1LvAfelOpTrvrOVN227/IDimGGR/NEPdAhoizyW', role = 'admin'
WHERE username = 'admin';
ALTER TABLE users_new MODIFY PASSWORD VARCHAR(255) NOT NULL;
UPDATE users_new
SET PASSWORD = '$2y$10$ZxhcjhhhLaY3Ox1LvAfelOpTrvrOVN227/IDimGGR/NEPdAhoizyW', role = 'admin'
WHERE username = 'admin';

-- CSDL ngân hàng (VietQR) & thông tin tài khoản ngân hàng của người bán
CREATE TABLE IF NOT EXISTS banks (
  id INT(11) NOT NULL AUTO_INCREMENT PRIMARY KEY,
  bank_code VARCHAR(30) NOT NULL UNIQUE,
  name VARCHAR(150) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO banks (bank_code, name) VALUES
('VCB', 'Vietcombank - Ngân hàng TMCP Ngoại thương Việt Nam'),
('VBA', 'Agribank - Ngân hàng Nông nghiệp và Phát triển Nông thôn'),
('ICB', 'VietinBank - Ngân hàng TMCP Công thương Việt Nam'),
('BIDV', 'BIDV - Ngân hàng TMCP Đầu tư và Phát triển Việt Nam'),
('TCB', 'Techcombank - Ngân hàng TMCP Kỹ thương Việt Nam'),
('MB', 'MBBank - Ngân hàng TMCP Quân đội'),
('ACB', 'ACB - Ngân hàng TMCP Á Châu'),
('VPB', 'VPBank - Ngân hàng TMCP Việt Nam Thịnh Vượng'),
('TPB', 'TPBank - Ngân hàng TMCP Tiên Phong'),
('STB', 'Sacombank - Ngân hàng TMCP Sài Gòn Thương Tín');

ALTER TABLE users_new
  ADD COLUMN IF NOT EXISTS bank_id INT(11) NULL AFTER shop_name,
  ADD COLUMN IF NOT EXISTS bank_account_no VARCHAR(50) NULL AFTER bank_id,
  ADD COLUMN IF NOT EXISTS bank_account_name VARCHAR(120) NULL AFTER bank_account_no;

SELECT id, full_name, email FROM customers WHERE email = 'doanthuythaotram@gmail.com';
UPDATE customers SET email = LOWER(TRIM(email));




ALTER TABLE products 
ADD COLUMN sale_price DECIMAL(15,2) NULL DEFAULT NULL AFTER price;

ALTER TABLE coupons 
MODIFY COLUMN discount_type ENUM('percent', 'fixed', 'shipping') NOT NULL DEFAULT 'percent';

CREATE TABLE IF NOT EXISTS chat_messages (
    id INT AUTO_INCREMENT PRIMARY KEY,
    product_id INT NOT NULL,
    customer_id INT NOT NULL,
    seller_id INT NOT NULL,
    sender_role ENUM('customer', 'seller') NOT NULL,
    message TEXT NOT NULL,
    is_read TINYINT(1) DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_chat_thread (product_id, customer_id, seller_id),
    INDEX idx_seller_unread (seller_id, is_read)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
