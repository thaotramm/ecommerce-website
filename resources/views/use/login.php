<?php
session_start();
require_once 'db.php';
 
function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
 
$error = '';
$username = '';
 
// Đã đăng nhập thì chuyển hướng luôn
if (isset($_SESSION['user_id'])) {
    header('Location: ' . ($_SESSION['role'] === 'admin' ? 'admin.php' : 'index.php'));
    exit;
}
 
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';
 
    if ($username === '' || $password === '') {
        $error = 'Nhập tên đăng nhập và mật khẩu để tiếp tục.';
    } else {
        $stmt = $pdo->prepare("SELECT * FROM users_new WHERE username = ?");
        $stmt->execute([$username]);
        $user = $stmt->fetch();
 
        if ($user && password_verify($password, $user['PASSWORD'])) {
            if (($user['status'] ?? 'active') === 'locked') {
                $error = 'Tài khoản đã bị khóa. Vui lòng liên hệ quản trị viên.';
            } elseif (($user['shop_status'] ?? 'approved') === 'rejected') {
                $error = 'Cửa hàng chưa được duyệt. Lý do: ' . ($user['reject_reason'] ?: 'không có ghi chú') . '.';
            } elseif (!in_array($user['role'], ['seller', 'admin'], true)) {
                $error = 'Tài khoản này chưa đăng ký bán hàng. Hãy tạo tài khoản người bán mới.';
            } else {
                session_regenerate_id(true); // chống session fixation
                $_SESSION['user_id']  = $user['id'];
                $_SESSION['username'] = $user['username'];
                $_SESSION['role']     = $user['role'];
 
                header('Location: ' . ($user['role'] === 'admin' ? 'admin.php' : 'index.php'));
                exit;
            }
        } else {
            $error = 'Tên đăng nhập hoặc mật khẩu chưa đúng. Kiểm tra lại và thử lần nữa.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Đăng nhập người bán</title>
    <link rel="icon" type="image/png" sizes="192x192" href="<?= asset('favicon.png') ?>?v=2">
    <link rel="shortcut icon" href="<?= asset('favicon.ico') ?>?v=2">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Be+Vietnam+Pro:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="seller-auth.css">
</head>
<body>
<div class="auth">
    <?php include '_aside.php'; ?>
 
    <main class="main">
        <div class="card">
            <h1>Đăng nhập người bán</h1>
            <p class="sub">Vào kênh người bán để quản lý sản phẩm và đơn hàng.</p>
 
            <?php if ($error): ?>
                <div class="alert alert-error" role="alert"><?= h($error) ?></div>
            <?php endif; ?>
 
            <form method="POST" novalidate>
                <div class="field">
                    <label for="username">Tên đăng nhập</label>
                    <div class="input">
                        <input type="text" id="username" name="username" value="<?= h($username) ?>" autocomplete="username" required autofocus>
                    </div>
                </div>
 
                <div class="field">
                    <label for="password">Mật khẩu</label>
                    <div class="input has-toggle">
                        <input type="password" id="password" name="password" autocomplete="current-password" required>
                        <button type="button" class="toggle" data-target="password" aria-label="Hiện mật khẩu">Hiện</button>
                    </div>
                </div>
 
                <p style="margin:-6px 0 14px; text-align:right; font-size:14px;"><a href="forgot_password.php">Quên mật khẩu?</a></p>
                <button type="submit" class="btn">Đăng nhập</button>
            </form>
 
            <p class="switch">Chưa có gian hàng? <a href="register.php">Đăng ký bán hàng</a></p>
            <p class="buyer-link">Bạn muốn mua sắm? <a href="index.php">Về trang chủ</a></p>
        </div>
    </main>
</div>
 
<script>
document.querySelectorAll('.toggle').forEach(function (btn) {
    btn.addEventListener('click', function () {
        var input = document.getElementById(btn.dataset.target);
        var show = input.type === 'password';
        input.type = show ? 'text' : 'password';
        btn.textContent = show ? 'Ẩn' : 'Hiện';
        btn.setAttribute('aria-label', show ? 'Ẩn mật khẩu' : 'Hiện mật khẩu');
    });
});
</script>
</body>
</html>