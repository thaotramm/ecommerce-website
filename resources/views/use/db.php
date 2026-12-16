<?php
$host = 'localhost';
$dbname = 'ecommerce_db';
$username = 'root'; // Thay bằng user database của bạn
$password = '';     // Thay bằng mật khẩu database của bạn

try {
    $pdo = new PDO("mysql:host=$host;dbname=$dbname;charset=utf8mb4", $username, $password);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    die("Lỗi kết nối cơ sở dữ liệu: " . $e->getMessage());
}

// ---- Tự thêm cột & bảng phục vụ trang quản trị (chỉ chạy khi còn thiếu) ----
if (!function_exists('ensure_market_cols')) {
    function ensure_market_cols(PDO $pdo) {
        $hasBanks = (bool)$pdo->query("SHOW TABLES LIKE 'banks'")->fetch();
        if (!$hasBanks) {
            $pdo->exec("CREATE TABLE IF NOT EXISTS `banks` (
                `id` INT(11) NOT NULL AUTO_INCREMENT PRIMARY KEY,
                `bank_code` VARCHAR(30) NOT NULL UNIQUE,
                `name` VARCHAR(150) NOT NULL,
                `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            $seed = [
                ['VCB', 'Vietcombank - Ngân hàng TMCP Ngoại thương Việt Nam'],
                ['VBA', 'Agribank - Ngân hàng Nông nghiệp và Phát triển Nông thôn'],
                ['ICB', 'VietinBank - Ngân hàng TMCP Công thương Việt Nam'],
                ['BIDV', 'BIDV - Ngân hàng TMCP Đầu tư và Phát triển Việt Nam'],
                ['TCB', 'Techcombank - Ngân hàng TMCP Kỹ thương Việt Nam'],
                ['MB', 'MBBank - Ngân hàng TMCP Quân đội'],
                ['ACB', 'ACB - Ngân hàng TMCP Á Châu'],
                ['VPB', 'VPBank - Ngân hàng TMCP Việt Nam Thịnh Vượng'],
                ['TPB', 'TPBank - Ngân hàng TMCP Tiên Phong'],
                ['STB', 'Sacombank - Ngân hàng TMCP Sài Gòn Thương Tín'],
            ];
            $ins = $pdo->prepare("INSERT IGNORE INTO `banks` (`bank_code`, `name`) VALUES (?, ?)");
            foreach ($seed as $b) $ins->execute($b);
        }

        $need = [
            ['customers', 'status',            "ENUM('active','locked') NOT NULL DEFAULT 'active'"],
            ['users_new', 'status',            "ENUM('active','locked') NOT NULL DEFAULT 'active'"],
            ['users_new', 'shop_status',       "ENUM('pending','approved','rejected') NOT NULL DEFAULT 'approved'"],
            ['users_new', 'reject_reason',     "VARCHAR(255) NULL"],
            ['users_new', 'bank_id',           "INT(11) NULL"],
            ['users_new', 'bank_account_no',   "VARCHAR(50) NULL"],
            ['users_new', 'bank_account_name', "VARCHAR(120) NULL"],
        ];
        foreach ($need as [$t, $c, $ddl]) {
            $st = $pdo->query("SHOW COLUMNS FROM `$t` LIKE " . $pdo->quote($c));
            if (!$st->fetch()) $pdo->exec("ALTER TABLE `$t` ADD COLUMN `$c` $ddl");
        }
    }
}
try { ensure_market_cols($pdo); } catch (PDOException $e) { /* bỏ qua */ }

// ---- Bảng/cột cho mã giảm giá, VNPay, quên mật khẩu ----
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../features_schema.php';
ensure_features_schema($pdo);
