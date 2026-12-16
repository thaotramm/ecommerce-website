<?php
require 'functions.php';
if (current_customer()) shop_redirect('index.php');

$done = null; $error = ''; $email = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $email = strtolower(trim($_POST['email'] ?? ''));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Vui lòng nhập email hợp lệ.';
    } else {
        $done = handle_forgot_request($pdo, 'customer', $email, app_base_url() . '/reset_password.php');
    }
}
$pageTitle = 'Quên mật khẩu';
include 'header.php';
?>
<main class="page narrow">
    <h1>Quên mật khẩu</h1>
    <?php if ($error): ?><div class="alert"><?= e($error) ?></div><?php endif; ?>
    <?php if ($done): ?>
        <div class="box" style="padding:20px;">
            <p style="margin-top:0;"><?= e($done['message']) ?></p>
            <?php if ($done['dev_link']): ?>
                <p><a class="btn-primary" style="display:inline-block; text-decoration:none; color:#fff;" href="<?= e($done['dev_link']) ?>">Đặt lại mật khẩu ngay</a></p>
                <p class="hint" style="word-break:break-all;"><?= e($done['dev_link']) ?></p>
            <?php endif; ?>
            <p class="hint"><a href="login.php">← Quay lại đăng nhập</a></p>
        </div>
    <?php else: ?>
        <form method="post" class="form">
            <?= shop_csrf_field() ?>
            <p class="hint" style="margin-top:0;">Nhập email đã đăng ký, chúng tôi sẽ gửi liên kết để bạn đặt mật khẩu mới.</p>
            <label>Email <input type="email" name="email" value="<?= e($email) ?>" required autofocus></label>
            <button class="btn-primary" type="submit">Gửi liên kết đặt lại mật khẩu</button>
            <p class="hint"><a href="login.php">← Quay lại đăng nhập</a></p>
        </form>
    <?php endif; ?>
</main>
<?php include 'footer.php';
