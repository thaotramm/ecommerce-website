<?php
$isHome = $isHome ?? false;
$base   = $isHome ? '' : 'index.php';
$me     = current_customer();
$cartCount = $me ? cart_count($me['id']) : 0;
$unread    = $me ? unread_count($me['id']) : 0;
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($pageTitle ?? 'Cửa Hàng Ecommerce') ?></title>
    <link rel="icon" type="image/png" sizes="192x192" href="<?= asset('favicon.png') ?>?v=2">
    <link rel="shortcut icon" href="<?= asset('favicon.ico') ?>?v=2">
    <link rel="stylesheet" href="style.css">
    <link rel="stylesheet" href="extra.css">
</head>
<body>
<header class="navbar">
<a href="index.php" class="logo" style="display: inline-flex; align-items: center; height: 70px; flex-shrink: 0;">
    <img src="<?= asset('logo.png') ?>?v=2" alt="KoraBox" style="height: 100%; width: auto; display: block; object-fit: contain;">
</a>

    <nav>
        <ul class="nav-links">
            <li><a href="<?= $base ?>#trang-chu">Trang chủ</a></li>
            <li><a href="<?= $base ?>#san-pham">Sản phẩm</a></li>
            <li><a href="<?= $base ?>#danh-muc">Danh mục</a></li>
            <li><a href="<?= $base ?>#lien-he">Liên hệ</a></li>
        </ul>
    </nav>
    <div class="nav-right">
        <?php if ($me): ?>
            <a class="nav-bell" href="notifications.php" title="Thông báo">🔔<?php if ($unread): ?><span class="badge"><?= $unread ?></span><?php endif; ?></a>
            <div class="user-menu">
                <span class="user-name">
                    <?= render_avatar(customer_avatar_url($me['avatar'] ?? null), $me['full_name'], 'nav-avatar') ?>
                    <span><?= e($me['full_name']) ?></span>
                </span>
                <div class="dropdown">
                    <a href="profile.php">Hồ sơ của tôi</a>
                    <a href="orders.php">Lịch sử mua hàng</a>
                    <a href="notifications.php">Thông báo</a>
                    <a href="logout.php">Đăng xuất</a>
                </div>
            </div>
        <?php else: ?>
            <a class="nav-text" href="login.php">Đăng nhập</a>
            <a class="nav-text" href="register.php">Đăng ký</a>
        <?php endif; ?>
        <div class="cart-icon"><a href="cart.php">🛒 Giỏ hàng (<?= $cartCount ?>)</a></div>
    </div>
</header>
<?php if (!empty($_SESSION['flash'])): ?>
<div class="toast-wrap">
    <?php foreach ($_SESSION['flash'] as $f): ?>
        <div class="toast toast-<?= e($f['type']) ?>"><?= e($f['msg']) ?></div>
    <?php endforeach; unset($_SESSION['flash']); ?>
</div>
<?php endif; ?>
