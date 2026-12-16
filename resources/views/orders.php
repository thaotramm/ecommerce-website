<?php
require 'functions.php';
$me = require_login();

// ---- Hủy đơn / xác nhận đã nhận hàng ----
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $oid = (int)($_POST['order_id'] ?? 0);
    $act = $_POST['action'] ?? '';
    try {
        $pdo->beginTransaction();
        $st = $pdo->prepare('SELECT id, status FROM orders WHERE id = ? AND customer_id = ? FOR UPDATE');
        $st->execute([$oid, $me['id']]);
        $o = $st->fetch();
        if (!$o) {
            flash('error', 'Không tìm thấy đơn hàng.');
        } elseif ($act === 'cancel' && $o['status'] === 'pending') {
            $pdo->prepare("UPDATE orders SET status = 'cancelled' WHERE id = ?")->execute([$oid]);
            $pdo->prepare('UPDATE products p JOIN order_items oi ON oi.product_id = p.id
                           SET p.stock = p.stock + oi.quantity WHERE oi.order_id = ?')->execute([$oid]);
            restock_order_variants($pdo, $oid);
            release_coupon_for_order($pdo, $oid);
            notify($me['id'], 'Bạn đã hủy đơn hàng #' . $oid . '.', 'orders.php#order-' . $oid);
            flash('success', 'Đã hủy đơn hàng #' . $oid . '.');
        } elseif ($act === 'received' && $o['status'] === 'shipping') {
            $pdo->prepare("UPDATE orders SET status = 'completed' WHERE id = ?")->execute([$oid]);
            notify($me['id'], 'Đơn hàng #' . $oid . ' đã hoàn thành. Hãy đánh giá sản phẩm bạn đã mua nhé!', 'orders.php#order-' . $oid);
            flash('success', 'Cảm ơn bạn! Giờ bạn có thể đánh giá các sản phẩm trong đơn.');
        } else {
            flash('error', 'Không thể thực hiện thao tác với trạng thái đơn hiện tại.');
        }
        $pdo->commit();
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        flash('error', 'Có lỗi xảy ra, vui lòng thử lại.');
    }
    shop_redirect('orders.php');
}

$st = $pdo->prepare('SELECT o.*, COALESCE(NULLIF(TRIM(u.shop_name), ""), u.username) AS shop_name
                     FROM orders o
                     LEFT JOIN users_new u ON u.id = o.seller_id
                     WHERE o.customer_id = ? ORDER BY o.created_at DESC, o.id DESC');
$st->execute([$me['id']]);
$orders = $st->fetchAll();

$itemsByOrder = [];
if ($orders) {
    $ids = array_column($orders, 'id');
    $in = implode(',', array_fill(0, count($ids), '?'));
    $st = $pdo->prepare("SELECT oi.*,
                                COALESCE(NULLIF(oi.image_path, ''),
                                         (SELECT pi.image_path FROM product_images pi WHERE pi.product_id = oi.product_id
                                          ORDER BY pi.is_primary DESC, pi.sort_order ASC, pi.id ASC LIMIT 1),
                                         p.image) AS thumb
                         FROM order_items oi LEFT JOIN products p ON p.id = oi.product_id
                         WHERE oi.order_id IN ($in)");
    $st->execute($ids);
    foreach ($st->fetchAll() as $it) $itemsByOrder[$it['order_id']][] = $it;
}

$pageTitle = 'Lịch sử mua hàng';
include 'header.php';

$unpaidBankIds = [];
foreach ($orders as $o) {
    if (in_array($o['payment_method'], ['bank', 'vnpay'], true) && ($o['payment_status'] ?? 'unpaid') !== 'paid' && $o['status'] !== 'cancelled') {
        $unpaidBankIds[] = (int)$o['id'];
    }
}
?>
<main class="page">
    <h1>Lịch sử mua hàng</h1>
    <?php if (count($unpaidBankIds) > 1): ?>
        <div class="box" style="padding:14px 18px; margin-bottom:16px; background:#eff6ff; border:1px solid #bfdbfe; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px;">
            <span style="font-size:14px; color:#1e3a8a;">
                Bạn có <strong><?= count($unpaidBankIds) ?> đơn hàng thanh toán online</strong> chưa thanh toán — có thể thanh toán gộp một lần qua VNPay.
            </span>
            <a href="payment.php?orders=<?= implode(',', $unpaidBankIds) ?>" class="btn-small" style="background:#2563eb; color:#fff; text-decoration:none;">Thanh toán các đơn qua VNPay →</a>
        </div>
    <?php endif; ?>
    <?php if (!$orders): ?>
        <p class="empty">Bạn chưa có đơn hàng nào. <a href="index.php#san-pham">Mua sắm ngay</a></p>
    <?php endif; ?>
    <?php foreach ($orders as $o): ?>
    <section class="box order" id="order-<?= $o['id'] ?>">
       <div class="order-head">
            <div>
                <strong>Đơn #<?= $o['id'] ?></strong>
                <?php if (!empty($o['seller_id'])): ?>
                    · <a href="shop.php?id=<?= (int)$o['seller_id'] ?>"><strong><?= e($o['shop_name'] ?: 'Cửa hàng #' . $o['seller_id']) ?></strong></a>
                <?php endif; ?>
                <small> · <?= date('d/m/Y H:i', strtotime($o['created_at'])) ?></small>
            </div>
            <span class="status status-<?= e($o['status']) ?>"><?= e(ORDER_STATUS[$o['status']] ?? $o['status']) ?></span>
        </div>
        <?php foreach ($itemsByOrder[$o['id']] ?? [] as $it): ?>
            <div class="sum-row sum-row-img">
                <span class="sum-prod">
                    <?= product_thumb(resolve_product_image_url($it['thumb'] ?? ''), $it['product_name'], 'cart-thumb cart-thumb-sm') ?>
                    <span><a href="product.php?id=<?= $it['product_id'] ?>"><?= e($it['product_name']) ?></a> × <?= (int)$it['quantity'] ?>
                    <?php $vl = trim(($it['variant_color'] ?? '') . ' ' . ($it['variant_size'] ?? '')); if ($vl !== ''): ?><br><small style="color:#64748b;">Phân loại: <?= e(trim(implode(' / ', array_filter([$it['variant_color'] ?? '', $it['variant_size'] ?? ''])))) ?></small><?php endif; ?>
                    <?php if ($o['status'] === 'completed'): ?> · <a href="product.php?id=<?= $it['product_id'] ?>#danh-gia">Đánh giá</a><?php endif; ?>
                    </span>
                </span>
                <span><?= money($it['price'] * $it['quantity']) ?></span>
            </div>
        <?php endforeach; ?>
        <?php if ((float)($o['shipping_fee'] ?? 0) > 0 || (float)($o['discount_amount'] ?? 0) > 0): ?>
            <div class="sum-row" style="font-size:13px; color:#475569;"><span>Tiền hàng</span><span><?= money($o['subtotal'] > 0 ? $o['subtotal'] : $o['total']) ?></span></div>
            <?php if ((float)$o['discount_amount'] > 0): ?>
                <div class="sum-row" style="font-size:13px; color:#16a34a;"><span>Giảm giá <?= !empty($o['coupon_code']) ? '(' . e($o['coupon_code']) . ')' : '' ?></span><span>- <?= money($o['discount_amount']) ?></span></div>
            <?php endif; ?>
            <div class="sum-row" style="font-size:13px; color:#475569;"><span>Phí vận chuyển<?= !empty($o['distance_km']) ? ' (' . e($o['distance_km']) . ' km)' : '' ?></span><span><?= money($o['shipping_fee']) ?></span></div>
        <?php endif; ?>
        <div class="sum-row total">
            <span>
                Tổng cộng (<?= $o['payment_method'] === 'cod' ? 'COD' : 'VNPay' ?>)
                <?php if ($o['payment_method'] !== 'cod'): ?>
                    <?php if (($o['payment_status'] ?? '') === 'paid'): ?>
                        · <strong style="color:#16a34a;">Đã thanh toán</strong>
                        <?php if (!empty($o['transaction_code'])): ?>
                            <small style="color:#475569; font-weight:normal;">(Mã GD: <code><?= e($o['transaction_code']) ?></code>)</small>
                        <?php endif; ?>
                    <?php elseif (($o['payment_status'] ?? '') === 'failed'): ?>
                        · <strong style="color:#dc2626;">Thanh toán thất bại</strong>
                    <?php else: ?>
                        · <strong style="color:#d97706;">Chưa thanh toán</strong>
                    <?php endif; ?>
                <?php endif; ?>
            </span>
            <span><?= money($o['total']) ?></span>
        </div>

        <?php $canTrack = $o['status'] !== 'cancelled' && (($o['payment_status'] ?? '') === 'paid' || ($o['payment_method'] === 'cod' && in_array($o['status'], ['confirmed', 'shipping', 'completed'], true))); ?>
        <div style="margin: 8px 0; display:flex; gap:8px; flex-wrap:wrap;">
        <?php if ($o['payment_method'] !== 'cod' && ($o['payment_status'] ?? 'unpaid') !== 'paid' && $o['status'] !== 'cancelled'): ?>
            <a href="payment.php?orders=<?= (int)$o['id'] ?>" class="btn-small" style="background:#2563eb; color:#fff; text-decoration:none; display:inline-block;">Thanh toán ngay (VNPay)</a>
        <?php endif; ?>
        <?php if ($canTrack): ?>
            <a href="track_order.php?id=<?= (int)$o['id'] ?>" class="btn-small" style="background:#16a34a; color:#fff; text-decoration:none; display:inline-block;">📍 Theo dõi đơn hàng</a>
        <?php endif; ?>
        </div>
        <p class="hint">Giao tới: <?= e($o['receiver_name']) ?> · <?= e($o['phone']) ?> · <?= e($o['address']) ?></p>

        <?php if (in_array($o['status'], ['pending', 'shipping'], true)): ?>
        <form method="post" class="inline" onsubmit="return confirm('Bạn chắc chắn muốn thực hiện thao tác này?')">
            <?= shop_csrf_field() ?>
            <input type="hidden" name="order_id" value="<?= $o['id'] ?>">
            <?php if ($o['status'] === 'pending'): ?>
                <button class="btn-small danger" name="action" value="cancel">Hủy đơn</button>
            <?php else: ?>
                <button class="btn-small" name="action" value="received">Đã nhận hàng</button>
            <?php endif; ?>
        </form>
        <?php endif; ?>
    </section>
    <?php endforeach; ?>
</main>
<?php include 'footer.php';
