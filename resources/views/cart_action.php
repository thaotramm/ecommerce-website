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
$imgId  = max(0, (int)($_POST['image_id'] ?? 0));     // ảnh của dòng giỏ hàng (khi cập nhật/xóa/đổi phân loại)
$varId  = max(0, (int)($_POST['variant_id'] ?? 0));   // biến thể (màu + kích cỡ) của dòng giỏ hàng / biến thể khách vừa chọn

$st = $pdo->prepare('SELECT id, name, stock, status FROM products WHERE id = ?');
$st->execute([$pid]);
$p = $st->fetch();

/** Biến thể của sản phẩm: [id => [id,color,size,price,stock]]. Rỗng = sản phẩm không có phân loại. */
$variants = [];
foreach ((get_product_variants($pdo, [$pid])[$pid] ?? []) as $v) $variants[$v['id']] = $v;

/** Ảnh theo màu (nếu người bán đã gán ảnh cho màu): [màu viết thường => ['id' => ...]]. */
$colorImgs = get_product_color_images($pdo, [$pid])[$pid] ?? [];
$imageForVariant = function (array $v) use ($colorImgs): int {
    $ci = $colorImgs[mb_strtolower($v['color'], 'UTF-8')] ?? null;
    return $ci ? (int)$ci['id'] : 0;
};
/** Ảnh chính của sản phẩm (dùng khi màu chưa có ảnh riêng). */
$primaryImageId = function () use ($pdo, $pid): int {
    $pr = $pdo->prepare('SELECT id FROM product_images WHERE product_id = ? ORDER BY is_primary DESC, sort_order ASC, id ASC LIMIT 1');
    $pr->execute([$pid]);
    return (int)$pr->fetchColumn();
};
/** Ảnh/màu lưu cho dòng giỏ khi chọn biến thể $v. */
$resolveImage = function (?array $v, int $requested) use ($pdo, $pid, $imageForVariant, $primaryImageId): int {
    if ($v) {
        $id = $imageForVariant($v);
        if ($id > 0) return $id;
    }
    if ($requested > 0) {
        $chk = $pdo->prepare('SELECT id FROM product_images WHERE id = ? AND product_id = ?');
        $chk->execute([$requested, $pid]);
        if ($chk->fetchColumn()) return $requested;
    }
    return $primaryImageId();
};

// ---- Xóa ----
if ($action === 'remove') {
    $pdo->prepare('DELETE FROM cart_items WHERE customer_id = ? AND product_id = ? AND image_id = ? AND variant_id = ?')->execute([$me['id'], $pid, $imgId, $varId]);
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

// Số lượng tối đa cho 1 dòng giỏ:
//  - có phân loại: tồn kho của đúng phân loại đó (màu + kích cỡ)
//  - không có phân loại: tồn kho sản phẩm trừ số lượng các ảnh/màu khác của cùng sản phẩm trong giỏ
$roomFor = function (?array $v, int $imageId, int $variantId) use ($pdo, $me, $pid, $p): int {
    if ($v) return max(0, (int)$v['stock']);
    $st = $pdo->prepare('SELECT COALESCE(SUM(quantity),0) FROM cart_items WHERE customer_id = ? AND product_id = ? AND NOT (image_id = ? AND variant_id = ?)');
    $st->execute([$me['id'], $pid, $imageId, $variantId]);
    return max(0, (int)$p['stock'] - (int)$st->fetchColumn());
};
$label = function (?array $v) use ($p): string {
    return $v ? '"' . $p['name'] . '" (' . trim($v['color'] . ' ' . $v['size']) . ')' : '"' . $p['name'] . '"';
};

if ($action === 'add') {
    $v = null;
    if ($variants) {
        // Sản phẩm có phân loại -> bắt buộc chọn đúng 1 phân loại hợp lệ và còn hàng
        if (!isset($variants[$varId])) {
            flash('error', 'Vui lòng chọn phân loại (màu / kích cỡ) cho "' . $p['name'] . '".');
            shop_redirect($back);
        }
        $v = $variants[$varId];
        if ($v['stock'] <= 0) {
            flash('error', $label($v) . ' đã hết hàng.');
            shop_redirect($back);
        }
    } else {
        $varId = 0;
    }
    $imgId = $resolveImage($v, $imgId);
    $room  = $roomFor($v, $imgId, $varId);

    $st = $pdo->prepare('SELECT quantity FROM cart_items WHERE customer_id = ? AND product_id = ? AND image_id = ? AND variant_id = ?');
    $st->execute([$me['id'], $pid, $imgId, $varId]);
    $newQty  = (int)$st->fetchColumn() + $qty;
    $clamped = $newQty > $room;
    $newQty  = min($newQty, $room);
    if ($newQty <= 0) {
        flash('warning', 'Giỏ hàng đã có đủ số lượng tối đa của ' . $label($v) . ' (còn ' . ($v ? $v['stock'] : $p['stock']) . ' sản phẩm trong kho).');
        shop_redirect($back);
    }
    $pdo->prepare('INSERT INTO cart_items (customer_id, product_id, image_id, variant_id, quantity) VALUES (?,?,?,?,?)
                   ON DUPLICATE KEY UPDATE quantity = VALUES(quantity)')->execute([$me['id'], $pid, $imgId, $varId, $newQty]);
    if ($clamped) flash('warning', 'Chỉ còn ' . ($v ? $v['stock'] : $p['stock']) . ' sản phẩm ' . $label($v) . ', giỏ hàng đã được điều chỉnh.');
    else          flash('success', 'Đã thêm ' . $label($v) . ' vào giỏ hàng.');

} elseif ($action === 'update') {
    $v = $variants[$varId] ?? null;
    $room = $roomFor($v, $imgId, $varId);
    $newQty = max(1, min($qty, max(1, $room)));
    $pdo->prepare('UPDATE cart_items SET quantity = ? WHERE customer_id = ? AND product_id = ? AND image_id = ? AND variant_id = ?')->execute([$newQty, $me['id'], $pid, $imgId, $varId]);
    if ($newQty < $qty) flash('warning', 'Chỉ còn ' . ($v ? $v['stock'] : $p['stock']) . ' sản phẩm ' . $label($v) . ' trong kho.');
    else                flash('success', 'Đã cập nhật số lượng.');

} elseif ($action === 'change_variant') {
    // Đổi màu / kích cỡ của 1 dòng trong giỏ: (image_id + variant_id) cũ -> biến thể mới (ảnh đổi theo màu)
    $newVid = max(0, (int)($_POST['new_variant_id'] ?? 0));
    if (!$variants || !isset($variants[$newVid])) {
        flash('error', 'Phân loại bạn chọn không hợp lệ.');
        shop_redirect($back);
    }
    $nv = $variants[$newVid];
    if ($nv['stock'] <= 0) {
        flash('error', $label($nv) . ' đã hết hàng.');
        shop_redirect($back);
    }
    $st = $pdo->prepare('SELECT quantity FROM cart_items WHERE customer_id = ? AND product_id = ? AND image_id = ? AND variant_id = ?');
    $st->execute([$me['id'], $pid, $imgId, $varId]);
    $oldQty = (int)$st->fetchColumn();
    if ($oldQty <= 0) shop_redirect($back);

    $newImg = $resolveImage($nv, 0);
    if ($newImg === $imgId && $newVid === $varId) shop_redirect($back);

    // Nếu giỏ đã có dòng đúng phân loại mới thì gộp số lượng vào dòng đó
    $st->execute([$me['id'], $pid, $newImg, $newVid]);
    $exist = (int)$st->fetchColumn();
    $total = min($exist + $oldQty, (int)$nv['stock']);
    try {
        $pdo->beginTransaction();
        $pdo->prepare('DELETE FROM cart_items WHERE customer_id = ? AND product_id = ? AND image_id = ? AND variant_id = ?')->execute([$me['id'], $pid, $imgId, $varId]);
        $pdo->prepare('INSERT INTO cart_items (customer_id, product_id, image_id, variant_id, quantity) VALUES (?,?,?,?,?)
                       ON DUPLICATE KEY UPDATE quantity = VALUES(quantity)')->execute([$me['id'], $pid, $newImg, $newVid, $total]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        flash('error', 'Không đổi được phân loại, vui lòng thử lại.');
        shop_redirect($back);
    }
    if ($exist + $oldQty > $nv['stock']) flash('warning', 'Chỉ còn ' . $nv['stock'] . ' sản phẩm ' . $label($nv) . ', số lượng đã được điều chỉnh.');
    else                                 flash('success', 'Đã đổi phân loại thành ' . trim($nv['color'] . ' ' . $nv['size']) . '.');
}
shop_redirect($back);
