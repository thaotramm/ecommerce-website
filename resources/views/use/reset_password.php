<?php
session_start();
require_once 'db.php';
require_once __DIR__ . '/../password_reset_lib.php';

function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

if (empty($_SESSION['fp_csrf'])) $_SESSION['fp_csrf'] = bin2hex(random_bytes(16));
$token = (string)($_GET['token'] ?? $_POST['token'] ?? '');
$reset = reset_lookup_token($pdo, 'seller', $token);
$error = ''; $success = false;

if ($reset && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $p1 = $_POST['password'] ?? ''; $p2 = $_POST['confirm_password'] ?? '';
    if (!hash_equals($_SESSION['fp_csrf'], $_POST['csrf'] ?? '')) $error = 'Phiên làm việc đã hết hạn, hãy tải lại trang.';
    elseif (strlen($p1) < 8) $error = 'Mật khẩu cần có ít nhất 8 ký tự.';
    elseif ($p1 !== $p2) $error = 'Mật khẩu nhập lại chưa khớp.';
    else { reset_apply_password($pdo, $reset, $p1); $success = true; }
}
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Đặt lại mật khẩu người bán</title>
    <link rel="icon" type="image/png" sizes="192x192" href="<?= asset('favicon.png') ?>?v=2">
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
            <h1>Đặt lại mật khẩu</h1>
            <?php if ($success): ?>
                <div class="alert alert-ok" role="status">Đã đặt lại mật khẩu thành công. <a href="login.php">Đăng nhập ngay</a></div>
            <?php elseif (!$reset): ?>
                <div class="alert alert-error" role="alert">Liên kết không hợp lệ hoặc đã hết hạn. <a href="forgot_password.php">Yêu cầu liên kết mới</a></div>
            <?php else: ?>
                <?php if ($error): ?><div class="alert alert-error" role="alert"><?= h($error) ?></div><?php endif; ?>
                <form method="POST" novalidate>
                    <input type="hidden" name="csrf" value="<?= h($_SESSION['fp_csrf']) ?>">
                    <input type="hidden" name="token" value="<?= h($token) ?>">
                    <div class="field">
                        <label for="password">Mật khẩu mới (tối thiểu 8 ký tự)</label>
                        <div class="input"><input type="password" id="password" name="password" autocomplete="new-password" required autofocus></div>
                    </div>
                    <div class="field">
                        <label for="confirm_password">Nhập lại mật khẩu mới</label>
                        <div class="input"><input type="password" id="confirm_password" name="confirm_password" autocomplete="new-password" required></div>
                    </div>
                    <button type="submit" class="btn">Lưu mật khẩu mới</button>
                </form>
            <?php endif; ?>
            <p class="switch"><a href="login.php">← Quay lại đăng nhập</a></p>
        </div>
    </main>
</div>
</body>
</html>
