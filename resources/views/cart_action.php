<?php
require 'functions.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') shop_redirect('cart.php');
csrf_check();

$back = safe_redirect($_POST['back'] ?? '', 'cart.php');
$me = current_customer();
if (!$me) {
    flash('error', 'Vui lòng đăng nhập để thêm sản phẩm vào giỏ hàng.');
    shop_redirect('login.php?redirect=' . urlencode($back));
}

$action = $_POST['action'] ?? '';
$pid    = (int)($_POST['product_id'] ?? 0);
$qty    = max(1, (int)($_POST['qty'] ?? 1));
$imgId  = max(0, (int)($_POST['image_id'] ?? 0));

// Khi thêm vào giỏ: ảnh/màu được chọn phải thuộc đúng sản phẩm, nếu không thì dùng ảnh chính.
// Khi cập nhật/xóa: dùng nguyên image_id của dòng giỏ hàng.
if ($action === 'add') {
    if ($imgId > 0) {
        $chk = $pdo->prepare('SELECT id FROM product_images WHERE id = ? AND product_id = ?');
        $chk->execute([$imgId, $pid]);
        if (!$chk->fetchColumn()) $imgId = 0;
    }
    if ($imgId === 0) {
        $pr = $pdo->prepare('SELECT id FROM product_images WHERE product_id = ? ORDER BY is_primary DESC, sort_order ASC, id ASC LIMIT 1');
        $pr->execute([$pid]);
        $imgId = (int)$pr->fetchColumn();
    }
}

$st = $pdo->prepare('SELECT id, name, stock, status FROM products WHERE id = ?');
$st->execute([$pid]);
$p = $st->fetch();

if ($action === 'remove') {
    $pdo->prepare('DELETE FROM cart_items WHERE customer_id = ? AND product_id = ? AND image_id = ?')->execute([$me['id'], $pid, $imgId]);
    flash('success', 'Đã xóa sản phẩm khỏi giỏ hàng.');
    shop_redirect($back);
}

if (!$p || $p['status'] !== 'active') {
    flash('error', 'Sản phẩm không tồn tại hoặc đã ngừng bán.');
    shop_redirect($back);
}
if ($p['stock'] <= 0) {
    flash('error', '"' . $p['name'] . '" đã hết hàng.');
    shop_redirect($back);
}

// Số lượng của các màu/ảnh KHÁC của cùng sản phẩm (dùng chung 1 kho)
$st = $pdo->prepare('SELECT COALESCE(SUM(quantity),0) FROM cart_items WHERE customer_id = ? AND product_id = ? AND image_id <> ?');
$st->execute([$me['id'], $pid, $imgId]);
$others = (int)$st->fetchColumn();
$room   = max(0, (int)$p['stock'] - $others);   // số lượng tối đa cho dòng này

if ($action === 'add') {
    $st = $pdo->prepare('SELECT quantity FROM cart_items WHERE customer_id = ? AND product_id = ? AND image_id = ?');
    $st->execute([$me['id'], $pid, $imgId]);
    $newQty = (int)$st->fetchColumn() + $qty;
    $clamped = $newQty > $room;
    $newQty = min($newQty, $room);
    if ($newQty <= 0) {
        flash('warning', 'Giỏ hàng đã có đủ số lượng tối đa của "' . $p['name'] . '" (còn ' . $p['stock'] . ' sản phẩm trong kho).');
        shop_redirect($back);
    }
    $pdo->prepare('INSERT INTO cart_items (customer_id, product_id, image_id, quantity) VALUES (?,?,?,?)
                   ON DUPLICATE KEY UPDATE quantity = VALUES(quantity)')->execute([$me['id'], $pid, $imgId, $newQty]);
    if ($clamped) flash('warning', 'Chỉ còn ' . $p['stock'] . ' sản phẩm "' . $p['name'] . '", giỏ hàng đã được điều chỉnh.');
    else          flash('success', 'Đã thêm "' . $p['name'] . '" vào giỏ hàng.');
} elseif ($action === 'update') {
    $newQty = max(1, min($qty, $room));
    $pdo->prepare('UPDATE cart_items SET quantity = ? WHERE customer_id = ? AND product_id = ? AND image_id = ?')->execute([$newQty, $me['id'], $pid, $imgId]);
    if ($newQty < $qty) flash('warning', 'Chỉ còn ' . $p['stock'] . ' sản phẩm "' . $p['name'] . '" trong kho.');
    else                flash('success', 'Đã cập nhật số lượng.');
}
shop_redirect($back);
