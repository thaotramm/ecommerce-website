<?php
require 'functions.php';
if (current_customer()) shop_redirect('index.php');

$redirect = safe_redirect($_POST['redirect'] ?? $_GET['redirect'] ?? '', 'index.php');
$error = ''; $email = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $email = strtolower(trim($_POST['email'] ?? ''));
    $st = $pdo->prepare('SELECT * FROM customers WHERE email = ?');
    $st->execute([$email]);
    $u = $st->fetch();
    if ($u && password_verify($_POST['password'] ?? '', $u['password'])) {
        if (($u['status'] ?? 'active') === 'locked') {
            $error = 'Tài khoản của bạn đã bị khóa. Vui lòng liên hệ quản trị viên.';
        } else {
        session_regenerate_id(true);
        $_SESSION['customer_id'] = $u['id'];
        flash('success', 'Đăng nhập thành công. Xin chào ' . $u['full_name'] . '!');
        shop_redirect($redirect);
        }
    } else {
        $error = 'Email hoặc mật khẩu không đúng.';
    }
}
$pageTitle = 'Đăng nhập';
include 'header.php';
?>
<main class="page narrow">
    <h1>Đăng nhập</h1>
    <?php if ($error): ?><div class="alert"><?= e($error) ?></div><?php endif; ?>
    <form method="post" class="form">
        <?= shop_csrf_field() ?>
        <input type="hidden" name="redirect" value="<?= e($redirect) ?>">
        <label>Email <input type="email" name="email" value="<?= e($email) ?>" required autofocus></label>
        <label>Mật khẩu <input type="password" name="password" required></label>
        <p class="hint" style="margin:-4px 0 12px; text-align:right;"><a href="forgot_password.php">Quên mật khẩu?</a></p>
        <button class="btn-primary" type="submit">Đăng nhập</button>
        <p class="hint">Chưa có tài khoản? <a href="register.php">Đăng ký ngay</a></p>
    </form>
</main>
<?php include 'footer.php';
