<?php
// File chạy MỘT LẦN để tạo/đặt lại tài khoản admin. XÓA FILE NÀY SAU KHI DÙNG.
require_once 'db.php';
header('Content-Type: text/html; charset=utf-8');

$ip = $_SERVER['REMOTE_ADDR'] ?? '';
if (!in_array($ip, ['127.0.0.1', '::1'], true)) { http_response_code(403); die('Chỉ chạy được trên máy local.'); }

$user = 'admin';
$pass = 'Admin@123';
$out  = [];

try {
    // 1. Cột mật khẩu phải đủ dài cho mã băm bcrypt (60 ký tự)
    $col = $pdo->query("SHOW COLUMNS FROM users_new LIKE 'PASSWORD'")->fetch();
    $out[] = 'Kiểu cột mật khẩu hiện tại: ' . ($col['Type'] ?? '?');
    $pdo->exec("ALTER TABLE users_new MODIFY `PASSWORD` VARCHAR(255) NOT NULL");
    $out[] = 'Đã đặt cột mật khẩu thành VARCHAR(255).';

    // 2. Tạo mới hoặc đặt lại
    $hash = password_hash($pass, PASSWORD_BCRYPT);
    $st = $pdo->prepare("SELECT id FROM users_new WHERE username = ?");
    $st->execute([$user]);
    if ($id = $st->fetchColumn()) {
        $pdo->prepare("UPDATE users_new SET `PASSWORD` = ?, role = 'admin' WHERE id = ?")->execute([$hash, $id]);
        $out[] = "Tài khoản '$user' (id $id) đã có: đã đặt lại mật khẩu và role = admin.";
    } else {
        $pdo->prepare("INSERT INTO users_new (username, email, `PASSWORD`, role, shop_name) VALUES (?, 'admin@example.com', ?, 'admin', 'Quản trị')")
            ->execute([$user, $hash]);
        $out[] = "Đã tạo tài khoản '$user'.";
    }

    // 3. Tự kiểm tra như trang đăng nhập
    $st = $pdo->prepare("SELECT `PASSWORD`, role FROM users_new WHERE username = ?");
    $st->execute([$user]);
    $row = $st->fetch();
    $ok = $row && password_verify($pass, $row['PASSWORD']) && $row['role'] === 'admin';
    $out[] = 'Độ dài mã băm đã lưu: ' . strlen($row['PASSWORD']) . ' (đúng là 60)';
    $out[] = $ok ? 'KIỂM TRA: ĐĂNG NHẬP KHỚP ✔' : 'KIỂM TRA: KHÔNG KHỚP ✘ — hãy chụp màn hình trang này gửi lại.';

    $names = $pdo->query("SELECT id, username, role FROM users_new")->fetchAll();
    $out[] = 'Các tài khoản hiện có: ' . implode('; ', array_map(fn($r) => "#{$r['id']} {$r['username']} ({$r['role']})", $names));
} catch (PDOException $e) {
    $out[] = 'LỖI: ' . $e->getMessage();
}
?>
<!DOCTYPE html><meta charset="utf-8"><title>Tạo admin</title>
<body style="font-family:system-ui;max-width:680px;margin:40px auto;line-height:1.7">
<h2>Kết quả</h2>
<ul><?php foreach ($out as $l) echo '<li>' . htmlspecialchars($l) . '</li>'; ?></ul>
<p>Đăng nhập tại <a href="login.php">login.php</a> bằng <b>admin</b> / <b>Admin@123</b>, rồi <b>xóa file create_admin.php</b>.</p>
</body>
