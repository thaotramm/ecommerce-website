<?php
/**
 * CẤU HÌNH CÁC TÍNH NĂNG MỚI (VNPay, phí ship, email quên mật khẩu)
 * Có thể đặt bằng biến môi trường thay vì sửa trực tiếp file này.
 */
/**
 * Đọc cấu hình: ưu tiên file .env của Laravel, sau đó biến môi trường, cuối cùng là giá trị mặc định.
 * $allowEmpty = true: cho phép đặt rỗng trong .env (ví dụ VNPAY_BANKCODE=) để tắt tùy chọn.
 */
function cfg(string $key, $default = '', bool $allowEmpty = false) {
    $v = null;
    if (function_exists('env')) $v = env($key);              // Laravel (.env)
    if ($v === null || $v === false) { $g = getenv($key); $v = ($g === false) ? null : $g; }
    if ($v === null && isset($_ENV[$key])) $v = $_ENV[$key];
    if ($v === null) { $d = dotenv_values(); if (array_key_exists($key, $d)) $v = $d[$key]; }
    if ($v === null) return $default;
    $v = trim((string)$v);                                   // bỏ khoảng trắng thừa khi dán mã
    if ($v === '' && !$allowEmpty) return $default;
    return $v;
}

/** Thư mục gốc dự án Laravel (nơi có vendor/autoload.php và .env), tìm ngược lên từ thư mục views/. */
function laravel_base_path(): ?string {
    static $base = false;
    if ($base !== false) return $base;
    $dir = __DIR__;
    for ($i = 0; $i < 6; $i++) {
        if (is_file($dir . '/vendor/autoload.php')) return $base = $dir;
        $parent = dirname($dir);
        if ($parent === $dir) break;
        $dir = $parent;
    }
    return $base = null;
}

/** Đọc file .env của Laravel (không cần boot Laravel). */
function dotenv_values(): array {
    static $vals = null;
    if ($vals !== null) return $vals;
    $vals = [];
    $base = laravel_base_path();
    $file = $base ? $base . '/.env' : null;
    if (!$file || !is_file($file)) return $vals;
    foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) continue;
        [$k, $val] = explode('=', $line, 2);
        $k = trim($k); $val = trim($val);
        if ($val !== '' && ($val[0] === '"' || $val[0] === "'")) {
            $q = $val[0]; $end = strrpos($val, $q);
            $val = $end > 0 ? substr($val, 1, $end - 1) : substr($val, 1);
        } else {
            $val = trim(preg_replace('/\s+#.*$/', '', $val));
        }
        $vals[$k] = $val;
    }
    return $vals;
}

// ---- VNPay (đăng ký sandbox miễn phí: https://sandbox.vnpayment.vn/devreg/) ----
define('VNPAY_TMN_CODE',   cfg('VNPAY_TMN_CODE',   'DIEN_TMN_CODE_VAO_DAY'));
define('VNPAY_HASH_SECRET',cfg('VNPAY_HASH_SECRET','DIEN_HASH_SECRET_VAO_DAY'));
define('VNPAY_PAY_URL',    cfg('VNPAY_PAY_URL',    'https://sandbox.vnpaytest.vn/paymentv2/vpcpay.html'));
// Khi chạy thật đổi thành: https://pay.vnpay.vn/vpcpay.html
// Nếu chạy localhost mà muốn VNPay gọi IPN, dùng ngrok rồi đặt APP_PUBLIC_URL, ví dụ https://abc.ngrok-free.app/views
// Mở thẳng mã QR trên trang VNPay (khách quét bằng app ngân hàng). Để trống nếu muốn khách tự chọn thẻ/QR.
define('VNPAY_BANKCODE',   cfg('VNPAY_BANKCODE',   'VNPAYQR', true));
define('VNPAY_DEBUG',     filter_var(cfg('VNPAY_DEBUG', 'false'), FILTER_VALIDATE_BOOLEAN)); // true = hiện URL gửi sang VNPay thay vì chuyển trang
define('VNPAY_SANDBOX',    stripos(VNPAY_PAY_URL, 'sandbox') !== false); // true = đang dùng môi trường TEST của VNPay
define('APP_PUBLIC_URL',   rtrim(cfg('APP_PUBLIC_URL', ''), '/'));

function vnpay_configured(): bool {
    return VNPAY_TMN_CODE !== 'DIEN_TMN_CODE_VAO_DAY' && VNPAY_HASH_SECRET !== 'DIEN_HASH_SECRET_VAO_DAY';
}

// ---- Phí vận chuyển theo khoảng cách bản đồ ----
const SHIP_BASE_FEE      = 15000;  // phí cho SHIP_BASE_KM đầu tiên
const SHIP_BASE_KM       = 5;
const SHIP_MID_KM        = 50;     // từ SHIP_BASE_KM đến mốc này tính SHIP_MID_PER_KM
const SHIP_MID_PER_KM    = 2000;   // đ / km
const SHIP_FAR_PER_KM    = 700;    // đ / km sau mốc SHIP_MID_KM (liên tỉnh)
const SHIP_MAX_FEE       = 150000; // phí tối đa
const SHIP_DEFAULT_FEE   = 30000;  // dùng khi shop chưa có địa chỉ / không định vị được
const SHIP_ROAD_FACTOR   = 1.3;    // hệ số đường đi thực tế so với đường chim bay (khi OSRM không phản hồi)
const SHIP_FREE_OVER     = 0;      // miễn phí ship cho đơn từ mức này (0 = tắt)

// ---- Email (quên mật khẩu) ----
// Dùng đúng biến MAIL_* của Laravel trong .env (ví dụ Gmail SMTP):
//   MAIL_HOST=smtp.gmail.com  MAIL_PORT=587  MAIL_USERNAME=<gmail>  MAIL_PASSWORD=<mật khẩu ứng dụng 16 ký tự>
//   MAIL_FROM_ADDRESS=<cùng gmail đó>  MAIL_FROM_NAME=KoraBox
define('MAIL_HOST',     cfg('MAIL_HOST', ''));
define('MAIL_PORT',     (int)cfg('MAIL_PORT', '587'));
define('MAIL_USERNAME', cfg('MAIL_USERNAME', ''));
define('MAIL_PASSWORD', str_replace(' ', '', cfg('MAIL_PASSWORD', ''))); // mật khẩu ứng dụng Google hay có dấu cách
define('MAIL_FROM',      cfg('MAIL_FROM_ADDRESS', cfg('MAIL_FROM', MAIL_USERNAME !== '' ? MAIL_USERNAME : 'no-reply@korabox.local')));
define('MAIL_FROM_NAME', cfg('MAIL_FROM_NAME', 'KoraBox'));
// Đặt MAIL_VERIFY_PEER=false trong .env nếu localhost báo lỗi chứng chỉ SSL (certificate verify failed). Không dùng khi chạy thật.
define('MAIL_VERIFY_PEER', filter_var(cfg('MAIL_VERIFY_PEER', 'true'), FILTER_VALIDATE_BOOLEAN));
