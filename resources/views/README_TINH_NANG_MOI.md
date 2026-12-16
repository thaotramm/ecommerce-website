# Tính năng mới cho KoraBox

## 1. Cài đặt nhanh
1. Chép đè toàn bộ thư mục `views/` (xóa `payment_sandbox.php` cũ — đã được thay bằng `payment.php`).
2. Mở trang bất kỳ một lần: ứng dụng **tự tạo** các bảng/cột mới. Nếu MySQL không cho ALTER/CREATE, chạy `migration_features.sql` trong phpMyAdmin.
3. Mở `config.php`, điền `VNPAY_TMN_CODE` và `VNPAY_HASH_SECRET` (đăng ký sandbox miễn phí: https://sandbox.vnpayment.vn/devreg/).
4. Server cần bật `allow_url_fopen` (để gọi OpenStreetMap/OSRM tính khoảng cách).

## 2. Quên mật khẩu
- Khách: `forgot_password.php` → `reset_password.php`. Người bán: `use/forgot_password.php` → `use/reset_password.php`.
- Token ngẫu nhiên 64 ký tự, chỉ lưu bản băm SHA-256, hết hạn sau 30 phút, dùng một lần, tối đa 3 yêu cầu/giờ/tài khoản.
- Gửi bằng `mail()`. Trên localhost (chưa có mail server) liên kết sẽ hiện thẳng trên trang để thử. Chạy thật nên cấu hình SMTP cho PHP (hoặc dùng PHPMailer).

## 3. VNPay (thay VietQR)
- Checkout chọn **VNPay** → `payment.php` (hiện đủ tiền hàng, giảm giá, phí ship) → `vnpay_pay.php` chuyển sang trang VNPay (có mã QR).
- Thanh toán xong VNPay trả về `vnpay_return.php`: kiểm tra chữ ký + số tiền, **tự hiện "Thanh toán thành công"**, đơn chuyển sang *Đã xác nhận* → người bán **tự động nhận đơn** (thấy "Đã thanh toán – chờ giao", bấm *Xác nhận đơn* để bắt đầu giao).
- `vnpay_ipn.php` là URL IPN (VNPay gọi ngầm, phòng khi khách đóng trình duyệt). Khi chạy localhost dùng ngrok và đặt `APP_PUBLIC_URL`.
- Nhiều shop trong một giỏ: tách thành nhiều đơn nhưng thanh toán một lần.

## 4. Phí vận chuyển theo bản đồ
- Gốc: địa chỉ shop (hồ sơ người bán). Đích: địa chỉ nhận. Tọa độ lấy từ OpenStreetMap Nominatim (có cache `geo_cache`, dự phòng tâm tỉnh/thành); quãng đường lái xe từ OSRM (dự phòng: chim bay × 1,3).
- Biểu phí chỉnh trong `config.php`. Trang checkout hiển thị bản đồ + phí từng shop **trước khi đặt hàng**.

## 5. Theo dõi đơn hàng trên bản đồ
- `track_order.php?id=…`: tuyến đường từ tỉnh/thành người bán tới khách, xe 🚚 chạy theo tiến độ (ước tính theo thời gian từ lúc shop bấm giao), timeline trạng thái, tự cập nhật 20 giây.
- Chỉ mở khi đơn đã thanh toán thành công (COD thì sau khi shop nhận đơn).

## 6. Mã giảm giá của người bán
- Người bán: menu **Mã giảm giá** (`use/coupons.php`): % hoặc số tiền, giảm tối đa, đơn tối thiểu, thời gian, số lượt, áp dụng toàn shop hoặc chọn sản phẩm, tạm dừng/xóa.
- Khách: thấy mã ở trang sản phẩm (nút sao chép) và trang shop; ở checkout nhập mã hoặc bấm mã gợi ý. Mỗi khách dùng 1 lần/mã; hủy đơn sẽ hoàn lượt.
