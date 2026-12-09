<?php
require 'functions.php';
$me = require_login();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (($_POST['action'] ?? '') === 'clear') {
        $pdo->prepare('DELETE FROM notifications WHERE customer_id = ?')->execute([$me['id']]);
        flash('success', 'Đã xóa tất cả thông báo.');
    }
    shop_redirect('notifications.php');
}

$st = $pdo->prepare('SELECT * FROM notifications WHERE customer_id = ? ORDER BY created_at DESC, id DESC LIMIT 100');
$st->execute([$me['id']]);
$list = $st->fetchAll();

// Đánh dấu đã đọc sau khi đã lấy danh sách (để vẫn thấy mục nào mới)
$pdo->prepare('UPDATE notifications SET is_read = 1 WHERE customer_id = ? AND is_read = 0')->execute([$me['id']]);

$pageTitle = 'Thông báo';
$isHome = false;
include 'header.php';
?>
<main class="page narrow">
    <h1>Thông báo</h1>
    <?php if (!$list): ?>
        <p class="empty">Bạn chưa có thông báo nào.</p>
    <?php else: ?>
        <form method="post" class="inline"><?= shop_csrf_field() ?><input type="hidden" name="action" value="clear">
            <button class="btn-small danger" type="submit">Xóa tất cả</button></form>
        <?php foreach ($list as $n): ?>
            <div class="notice <?= $n['is_read'] ? '' : 'unread' ?>">
                <?php if ($n['link']): ?><a href="<?= e(safe_redirect($n['link'], '#')) ?>"><?= e($n['message']) ?></a>
                <?php else: ?><?= e($n['message']) ?><?php endif; ?>
                <small><?= date('d/m/Y H:i', strtotime($n['created_at'])) ?></small>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>
</main>
<?php include 'footer.php';
