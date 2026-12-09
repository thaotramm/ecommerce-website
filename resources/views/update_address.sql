-- Chạy trong phpMyAdmin (tab SQL) trên CSDL ecommerce_db
-- Yêu cầu: bảng provinces và wards (dvhc_2025.sql) đã được nhập.
USE ecommerce_db;

ALTER TABLE customers
  ADD COLUMN IF NOT EXISTS province_id INT(11) NULL AFTER phone,
  ADD COLUMN IF NOT EXISTS ward_id INT(11) NULL AFTER province_id;
-- Cột `address` giờ lưu "số nhà, tên đường"
