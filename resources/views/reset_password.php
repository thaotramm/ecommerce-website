<?php
require 'functions.php';
if (current_customer()) shop_redirect('index.php');

$token = (string)($_GET['token'] ?? $_POST['token'] ?? '');
$reset = reset_lookup_token($pdo, 'customer', $token);
$errors = [];
if ($reset && $_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $p1 = $_POST['password'] ?? ''; $p2 = $_POST['password2'] ?? '';
    if (strlen($p1) < 8) $errors[] = 'Mật khẩu phải có ít nhất 8 ký tự.';
    if ($p1 !== $p2) $errors[] = 'Mật khẩu nhập lại không khớp.';
    if (!$errors) {
        reset_apply_password($pdo, $reset, $p1);
        flash('success', 'Đặt lại mật khẩu thành công. Hãy đăng nhập bằng mật khẩu mới.');
        shop_redirect('login.php');
    }
}
$pageTitle = 'Đặt lại mật khẩu';
include 'header.php';
?>
<main class="page narrow">
    <h1>Đặt lại mật khẩu</h1>
    <?php if (!$reset): ?>
        <div class="alert">Liên kết không hợp lệ hoặc đã hết hạn.</div>
        <p class="hint"><a href="forgot_password.php">Yêu cầu liên kết mới</a></p>
    <?php else: ?>
        <?php foreach ($errors as $er): ?><div class="alert"><?= e($er) ?></div><?php endforeach; ?>
        <form method="post" class="form">
            <?= shop_csrf_field() ?>
            <input type="hidden" name="token" value="<?= e($token) ?>">
            <label>Mật khẩu mới (tối thiểu 8 ký tự) <input type="password" name="password" required autofocus autocomplete="new-password"></label>
            <label>Nhập lại mật khẩu mới <input type="password" name="password2" required autocomplete="new-password"></label>
            <button class="btn-primary" type="submit">Lưu mật khẩu mới</button>
        </form>
    <?php endif; ?>
</main>
<?php include 'footer.php';
