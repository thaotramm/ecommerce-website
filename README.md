# KoraBox – Website thương mại điện tử nhiều gian hàng

KoraBox là sàn bán hàng gồm ba vai trò: **khách hàng**, **người bán** và **quản trị viên**. Dự án dùng Laravel 12 làm lớp định tuyến, còn phần nghiệp vụ viết bằng PHP thuần (PDO + MySQL) trong `resources/views/`.

## Tính năng

**Khách hàng**
- Đăng ký, đăng nhập, quên mật khẩu, hồ sơ cá nhân.
- Xem sản phẩm và gian hàng, chọn biến thể (màu, kích cỡ) có giá và tồn kho riêng.
- Giỏ hàng, thêm nhanh, chọn sản phẩm cần thanh toán.
- Mã giảm giá sản phẩm và phí vận chuyển.
- Thanh toán COD, VietQR hoặc VNPay.
- Lịch sử đơn hàng, theo dõi đơn trên bản đồ, thông báo.
- Đánh giá sản phẩm, nhắn tin với người bán, trợ lý trả lời tự động theo từ khóa (giá, tồn kho).

**Người bán** (`/use`)
- Đăng ký gian hàng (chờ quản trị viên duyệt).
- Quản lý sản phẩm, ảnh, biến thể, danh mục.
- Xử lý đơn hàng, thống kê, tin nhắn.
- Tạo mã giảm giá, cập nhật hồ sơ và tài khoản ngân hàng.

**Quản trị viên** (`/use/admin.php`)
- Tổng quan hệ thống.
- Khóa, mở khóa, đặt lại mật khẩu khách hàng.
- Duyệt, từ chối, khóa gian hàng.
- Quản lý danh sách ngân hàng.

## Yêu cầu
- PHP 8.2 trở lên, có `pdo_mysql` và `mbstring`; bật `allow_url_fopen`.
- Composer.
- MariaDB (có sẵn trong XAMPP). Một số file SQL dùng `ADD COLUMN IF NOT EXISTS`, MySQL không hỗ trợ cú pháp này.

Không cần Node.js để chạy các trang của cửa hàng.

## Cài đặt

### 1. Cài thư viện
```bash
composer install
```

### 2. Chuẩn bị cơ sở dữ liệu
Tạo CSDL `ecommerce_db` với bảng mã `utf8mb4`.

> **Lưu ý:** mã nguồn hiện **không có** lệnh tạo các bảng gốc `users_new`, `products`, `product_images`, `categories`, `provinces`, `wards`. Bạn cần nhập bản sao lưu CSDL có sẵn các bảng này (xuất từ phpMyAdmin). `php artisan migrate` không tạo chúng.

Sau khi có bảng gốc, ứng dụng tự bổ sung phần lớn bảng và cột còn thiếu khi truy cập. Nếu tài khoản MySQL không có quyền `ALTER`/`CREATE`, chạy thủ công các file `migration_*.sql` trong `resources/views/`.

File `database.sql` là script cập nhật, không phải bản cài đặt đầy đủ. Hãy đọc và chạy từng phần, không chạy cả file một lần trên CSDL mới.

Thông tin kết nối của các trang PHP được khai báo trực tiếp tại **hai file**, không lấy từ `.env`:
- `resources/views/db.php`
- `resources/views/use/db.php`

Mặc định: host `localhost`, user `root`, mật khẩu rỗng.

### 3. Tạo file `.env`
Tạo file `.env` ở thư mục gốc:

```env
APP_NAME=KoraBox
APP_ENV=local
APP_KEY=
APP_DEBUG=true
APP_URL=http://127.0.0.1:8000
SESSION_DRIVER=file
CACHE_STORE=file

# VNPay sandbox
VNPAY_TMN_CODE=
VNPAY_HASH_SECRET=
VNPAY_PAY_URL=https://sandbox.vnpaytest.vn/paymentv2/vpcpay.html
VNPAY_BANKCODE=
VNPAY_DEBUG=false
APP_PUBLIC_URL=

# VietQR + SePay
VIETQR_ACCOUNT_NO=
VIETQR_ACCOUNT_NAME=
SEPAY_API_KEY=

# Gửi email
MAIL_HOST=smtp.gmail.com
MAIL_PORT=587
MAIL_USERNAME=
MAIL_PASSWORD=
MAIL_FROM_ADDRESS=
MAIL_FROM_NAME=KoraBox
```

Sau đó tạo khóa ứng dụng:
```bash
php artisan key:generate
```

> Hãy điền đủ `VIETQR_ACCOUNT_NO` và `VIETQR_ACCOUNT_NAME`. Nếu thiếu hai dòng này, mã nguồn dùng tài khoản mặc định được ghi sẵn trong code.

### 4. Chạy
```bash
php artisan serve
```

| Trang | Địa chỉ |
|---|---|
| Cửa hàng | http://127.0.0.1:8000 |
| Người bán | http://127.0.0.1:8000/use/login.php |
| Quản trị | http://127.0.0.1:8000/use/admin.php |

### 5. Tạo tài khoản quản trị
Trên máy local, mở `http://127.0.0.1:8000/use/create_admin.php`. Trang này tạo hoặc đặt lại tài khoản `admin` / `Admin@123`.

**Đăng nhập xong hãy xóa `resources/views/use/create_admin.php`** và không dùng mật khẩu mặc định khi triển khai thật.

## Thanh toán

| Phương thức | Cách hoạt động |
|---|---|
| COD | Trả tiền khi nhận hàng. |
| Quét mã QR (VietQR) | **Chuyển khoản thật** đến tài khoản Vietcombank đã cấu hình. SePay gọi webhook để xác nhận. |
| Nhập thẻ (VNPay) | Chuyển sang cổng VNPay. Với URL sandbox thì không trừ tiền thật. |

- Trên trang checkout, chọn thanh toán online qua VNPay, sau đó chọn một trong hai nút QR hoặc thẻ. Người bán cần đăng ký tài khoản ngân hàng thì khách mới thanh toán online được.
- Giỏ hàng nhiều gian hàng được tách thành nhiều đơn và thanh toán một lần.
- Đăng ký sandbox VNPay: https://sandbox.vnpayment.vn/devreg/
- Webhook SePay: `https://<tên-miền>/sepay_webhook.php`, xác thực bằng header `Authorization: Apikey <SEPAY_API_KEY>`.
- IPN VNPay: `https://<tên-miền>/vnpay_ipn.php`.
- Khi thử webhook hoặc IPN trên localhost, cần một đường dẫn công khai (ví dụ ngrok) và đặt `APP_PUBLIC_URL`.

## Phí vận chuyển
Tọa độ lấy từ OpenStreetMap Nominatim, quãng đường lấy từ OSRM (dự phòng: đường chim bay × 1,3).

| Quãng đường | Phí |
|---|---|
| 5 km đầu | 15.000đ |
| Trên 5 đến 50 km | thêm 2.000đ/km |
| Trên 50 km | thêm 700đ/km |
| Tối đa | 150.000đ |
| Không định vị được | 30.000đ |

Chỉnh biểu phí trong `resources/views/config.php`.

## Quên mật khẩu
- Khách hàng: `/forgot_password.php`
- Người bán: `/use/forgot_password.php`

Liên kết đặt lại hết hạn sau 30 phút, chỉ dùng một lần, tối đa 3 yêu cầu mỗi giờ. Với Gmail, `MAIL_PASSWORD` là mật khẩu ứng dụng 16 ký tự.

Route `/mail_test.php` (chỉ chạy trên localhost) dùng để thử SMTP. Hãy xóa route này trong `routes/web.php` sau khi thử xong.

## Cấu trúc thư mục

```
app/Http/Controllers/ShopController.php  Nạp và chạy các file PHP, phục vụ ảnh tải lên
routes/web.php                           Định tuyến
public/                                  CSS, logo, điểm vào index.php
resources/views/                         Trang khách hàng, thư viện, file SQL
resources/views/use/                     Trang người bán và quản trị
resources/views/use/uploads/             Ảnh sản phẩm tải lên
```

Khi thêm trang PHP mới, phải khai báo tên file trong `CUSTOMER_FILES` hoặc `SELLER_FILES` của `ShopController`, nếu không sẽ báo lỗi 404.

## Lưu ý bảo mật trước khi triển khai
- Không đưa `.env`, `_.env` hoặc khóa bí mật lên Git hay file nén chia sẻ.
- Đặt `APP_DEBUG=false` và dùng tài khoản CSDL có mật khẩu.
- CSRF của Laravel đang tắt cho mọi route, nên mỗi form PHP phải tự kiểm tra token CSRF.
- Xóa `create_admin.php` và route `/mail_test.php`.
