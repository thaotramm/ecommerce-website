<?php
require 'functions.php';
if (current_customer()) shop_redirect('index.php');

$errors = []; $old = ['full_name' => '', 'email' => '', 'phone' => ''];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $old['full_name'] = trim($_POST['full_name'] ?? '');
    $old['email']     = strtolower(trim($_POST['email'] ?? ''));
    $old['phone']     = preg_replace('/\s+/', '', $_POST['phone'] ?? '');
    $pass = $_POST['password'] ?? '';
    $pass2 = $_POST['password2'] ?? '';

    if ($old['full_name'] === '' || mb_strlen($old['full_name']) > 100) $errors[] = 'Vui lòng nhập họ tên (tối đa 100 ký tự).';
    if (!filter_var($old['email'], FILTER_VALIDATE_EMAIL)) $errors[] = 'Email không hợp lệ.';
    if ($old['phone'] !== '' && !preg_match('/^(0|\+84)[0-9]{9,10}$/', $old['phone'])) $errors[] = 'Số điện thoại không hợp lệ.';
    if (strlen($pass) < 8) $errors[] = 'Mật khẩu phải có ít nhất 8 ký tự.';
    if ($pass !== $pass2) $errors[] = 'Mật khẩu nhập lại không khớp.';

    if (!$errors) {
        $st = $pdo->prepare('SELECT 1 FROM customers WHERE email = ?');
        $st->execute([$old['email']]);
        if ($st->fetchColumn()) $errors[] = 'Email này đã được đăng ký.';
    }
    if (!$errors) {
        $pdo->prepare('INSERT INTO customers (full_name, email, password, phone) VALUES (?,?,?,?)')
            ->execute([$old['full_name'], $old['email'], password_hash($pass, PASSWORD_DEFAULT), $old['phone'] ?: null]);
        $cid = (int)$pdo->lastInsertId();
        session_regenerate_id(true);
        $_SESSION['customer_id'] = $cid;
        notify($cid, 'Chào mừng ' . $old['full_name'] . ' đến với ShopLogo! Chúc bạn mua sắm vui vẻ.');
        flash('success', 'Đăng ký thành công!');
        shop_redirect('index.php');
    }
}
$pageTitle = 'Đăng ký';
include 'header.php';
?>
<main class="page narrow">
    <h1>Đăng ký tài khoản</h1>
    <?php foreach ($errors as $er): ?><div class="alert"><?= e($er) ?></div><?php endforeach; ?>
    <form method="post" class="form">
        <?= shop_csrf_field() ?>
        <label>Họ và tên <input type="text" name="full_name" value="<?= e($old['full_name']) ?>" required></label>
        <label>Email <input type="email" name="email" value="<?= e($old['email']) ?>" required></label>
        <label>Số điện thoại (không bắt buộc) <input type="tel" name="phone" value="<?= e($old['phone']) ?>"></label>
        <label>Mật khẩu (tối thiểu 8 ký tự) <input type="password" name="password" required></label>
        <label>Nhập lại mật khẩu <input type="password" name="password2" required></label>
        <button class="btn-primary" type="submit">Đăng ký</button>
        <p class="hint">Đã có tài khoản? <a href="login.php">Đăng nhập</a></p>
    </form>
</main>
<?php include 'footer.php';
