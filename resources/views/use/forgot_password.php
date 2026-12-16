<?php
session_start();
require_once 'db.php';
require_once __DIR__ . '/../password_reset_lib.php';

function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

if (empty($_SESSION['fp_csrf'])) $_SESSION['fp_csrf'] = bin2hex(random_bytes(16));
$error = ''; $done = null; $ident = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['fp_csrf'], $_POST['csrf'] ?? '')) {
        $error = 'Phiên làm việc đã hết hạn, hãy tải lại trang.';
    } else {
        $ident = trim($_POST['identifier'] ?? '');
        if ($ident === '') {
            $error = 'Nhập email hoặc tên đăng nhập của gian hàng.';
        } else {
            $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
            $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/');
            $url = ($https ? 'https' : 'http') . '://' . $_SERVER['HTTP_HOST'] . $dir . '/reset_password.php';
            $done = handle_forgot_request($pdo, 'seller', $ident, $url);
        }
    }
}
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Quên mật khẩu người bán</title>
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
            <h1>Quên mật khẩu</h1>
            <p class="sub">Nhập email hoặc tên đăng nhập, chúng tôi sẽ gửi liên kết đặt lại mật khẩu về email của gian hàng.</p>

            <?php if ($error): ?><div class="alert alert-error" role="alert"><?= h($error) ?></div><?php endif; ?>
            <?php if ($done): ?>
                <div class="alert alert-ok" role="status"><?= h($done['message']) ?></div>
                <?php if ($done['dev_link']): ?>
                    <p><a class="btn" style="text-decoration:none;" href="<?= h($done['dev_link']) ?>">Đặt lại mật khẩu ngay</a></p>
                    <p style="word-break:break-all; font-size:12px; color:#667;"><?= h($done['dev_link']) ?></p>
                <?php endif; ?>
            <?php else: ?>
                <form method="POST" novalidate>
                    <input type="hidden" name="csrf" value="<?= h($_SESSION['fp_csrf']) ?>">
                    <div class="field">
                        <label for="identifier">Email hoặc tên đăng nhập</label>
                        <div class="input"><input type="text" id="identifier" name="identifier" value="<?= h($ident) ?>" required autofocus></div>
                    </div>
                    <button type="submit" class="btn">Gửi liên kết đặt lại</button>
                </form>
            <?php endif; ?>
            <p class="switch"><a href="login.php">← Quay lại đăng nhập</a></p>
        </div>
    </main>
</div>
</body>
</html>
