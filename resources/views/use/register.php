<?php
session_start();
require_once 'db.php';

function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

$error = '';
$success = '';
$shop_name = $username = $email = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $shop_name = trim($_POST['shop_name'] ?? '');
    $username  = trim($_POST['username'] ?? '');
    $email     = trim($_POST['email'] ?? '');
    $password  = $_POST['password'] ?? '';
    $confirm   = $_POST['confirm_password'] ?? '';
    $agree     = isset($_POST['agree']);

    if ($shop_name === '' || $username === '' || $email === '' || $password === '' || $confirm === '') {
        $error = 'Điền đầy đủ các ô bên dưới để tạo gian hàng.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Email chưa đúng định dạng. Ví dụ: tenban@email.com';
    } elseif (!preg_match('/^[A-Za-z0-9_.]{4,30}$/', $username)) {
        $error = 'Tên đăng nhập dài 4–30 ký tự, chỉ gồm chữ không dấu, số, dấu chấm và gạch dưới.';
    } elseif (strlen($password) < 8) {
        $error = 'Mật khẩu cần có ít nhất 8 ký tự.';
    } elseif ($password !== $confirm) {
        $error = 'Mật khẩu nhập lại chưa khớp.';
    } elseif (!$agree) {
        $error = 'Bạn cần đồng ý với điều khoản bán hàng để tiếp tục.';
    } else {
        $stmt = $pdo->prepare("SELECT id FROM users_new WHERE username = ? OR email = ?");
        $stmt->execute([$username, $email]);

        if ($stmt->rowCount() > 0) {
            $error = 'Tên đăng nhập hoặc email đã được dùng. Hãy chọn thông tin khác hoặc đăng nhập.';
        } else {
            $hashed = password_hash($password, PASSWORD_BCRYPT);
            $stmt = $pdo->prepare(
                "INSERT INTO users_new (username, email, PASSWORD, role, shop_name, shop_status) VALUES (?, ?, ?, 'seller', ?, 'pending')"
            );
            if ($stmt->execute([$username, $email, $hashed, $shop_name])) {
                $success = 'Đã gửi đăng ký gian hàng <strong>' . h($shop_name) . '</strong>. Quản trị viên sẽ duyệt trước khi sản phẩm hiển thị trên sàn. <a href="login.php">Đăng nhập</a>';
                $shop_name = $username = $email = '';
            } else {
                $error = 'Chưa tạo được tài khoản. Hãy thử lại sau ít phút.';
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Đăng ký người bán</title>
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
            <h1>Tạo gian hàng của bạn</h1>
            <p class="sub">Đăng ký miễn phí, chỉ mất khoảng một phút.</p>

            <?php if ($error): ?>
                <div class="alert alert-error" role="alert"><?= h($error) ?></div>
            <?php endif; ?>
            <?php if ($success): ?>
                <div class="alert alert-ok" role="status"><?= $success ?></div>
            <?php endif; ?>

            <form method="POST" novalidate>
                <div class="field">
                    <label for="shop_name">Tên gian hàng</label>
                    <div class="input">
                        <input type="text" id="shop_name" name="shop_name" value="<?= h($shop_name) ?>" maxlength="100" required autofocus>
                    </div>
                    <div class="hint">Khách hàng sẽ thấy tên này trên trang sản phẩm.</div>
                </div>

                <div class="field">
                    <label for="username">Tên đăng nhập</label>
                    <div class="input">
                        <input type="text" id="username" name="username" value="<?= h($username) ?>" autocomplete="username" required>
                    </div>
                </div>

                <div class="field">
                    <label for="email">Email</label>
                    <div class="input">
                        <input type="email" id="email" name="email" value="<?= h($email) ?>" autocomplete="email" required>
                    </div>
                </div>

                <div class="field">
                    <label for="password">Mật khẩu</label>
                    <div class="input has-toggle">
                        <input type="password" id="password" name="password" autocomplete="new-password" minlength="8" required>
                        <button type="button" class="toggle" data-target="password" aria-label="Hiện mật khẩu">Hiện</button>
                    </div>
                    <div class="hint">Ít nhất 8 ký tự.</div>
                </div>

                <div class="field">
                    <label for="confirm_password">Nhập lại mật khẩu</label>
                    <div class="input has-toggle">
                        <input type="password" id="confirm_password" name="confirm_password" autocomplete="new-password" required>
                        <button type="button" class="toggle" data-target="confirm_password" aria-label="Hiện mật khẩu">Hiện</button>
                    </div>
                </div>

                <label class="check">
                    <input type="checkbox" name="agree" <?= isset($_POST['agree']) ? 'checked' : '' ?>>
                    <span>Tôi đồng ý với <a href="#">điều khoản bán hàng</a> và <a href="#">chính sách bảo mật</a>.</span>
                </label>

                <button type="submit" class="btn">Tạo gian hàng</button>
            </form>

            <p class="switch">Đã có gian hàng? <a href="login.php">Đăng nhập</a></p>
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
