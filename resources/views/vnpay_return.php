<?php
// VNPay chuyển trình duyệt của khách về đây sau khi thanh toán xong (tự động hiện kết quả).
require 'functions.php';

$vnp = $_GET;
$valid = vnpay_verify($vnp);
$txnRef = (string)($vnp['vnp_TxnRef'] ?? '');
$respCode = (string)($vnp['vnp_ResponseCode'] ?? '');
$success = false; $group = null; $orders = []; $message = '';

if (!$valid) {
    $message = 'Chữ ký không hợp lệ — dữ liệu thanh toán có thể đã bị thay đổi.';
} else {
    $st = $pdo->prepare('SELECT * FROM payment_groups WHERE txn_ref = ?');
    $st->execute([$txnRef]);
    $group = $st->fetch();
    if (!$group) {
        $message = 'Không tìm thấy giao dịch.';
    } elseif ((int)($vnp['vnp_Amount'] ?? 0) !== (int)$group['amount'] * 100) {
        $message = 'Số tiền giao dịch không khớp.';
    } elseif ($respCode === '00' && ($vnp['vnp_TransactionStatus'] ?? '00') === '00') {
        $group = vnpay_mark_paid($pdo, $txnRef, $vnp);
        $success = true;
    } else {
        vnpay_mark_failed($pdo, $txnRef, $vnp);
        $message = vnpay_response_message($respCode);
    }
    if ($group) {
        $ids = array_values(array_filter(array_map('intval', explode(',', $group['order_ids']))));
        if ($ids) {
            $in = implode(',', array_fill(0, count($ids), '?'));
            $so = $pdo->prepare("SELECT o.id, o.total, o.seller_id, COALESCE(NULLIF(TRIM(u.shop_name), ''), u.username) AS shop_name
                                 FROM orders o LEFT JOIN users_new u ON u.id = o.seller_id WHERE o.id IN ($in) ORDER BY o.id");
            $so->execute($ids);
            $orders = $so->fetchAll();
        }
    }
}
$pageTitle = $success ? 'Thanh toán thành công' : 'Thanh toán chưa hoàn tất';
include 'header.php';
?>
<main class="page" style="max-width:640px; margin:40px auto;">
<?php if ($success): ?>
    <section class="box" style="padding:32px 26px; text-align:center; border-radius:14px; border:1px solid #bbf7d0;">
        <div style="width:72px; height:72px; margin:0 auto 14px; border-radius:50%; background:#16a34a; color:#fff; font-size:40px; line-height:72px;">✓</div>
        <h1 style="margin:0 0 6px; font-size:24px; color:#166534;">Thanh toán thành công!</h1>
        <p style="margin:0 0 18px; color:#475569;">Cảm ơn bạn. Người bán đã <strong>tự động nhận đơn</strong> và sẽ chuẩn bị giao hàng cho bạn.</p>
        <div style="text-align:left; background:#f8fafc; border-radius:10px; padding:14px 16px; font-size:15px;">
            <div class="sum-row"><span>Mã giao dịch VNPay</span><strong><code><?= e($vnp['vnp_TransactionNo'] ?? '') ?></code></strong></div>
            <div class="sum-row"><span>Ngân hàng</span><strong><?= e($vnp['vnp_BankCode'] ?? '') ?></strong></div>
            <div class="sum-row"><span>Số tiền</span><strong style="color:#16a34a;"><?= money($group['amount']) ?></strong></div>
            <?php foreach ($orders as $o): ?>
                <div class="sum-row"><span>Đơn #<?= (int)$o['id'] ?> · <?= e($o['shop_name']) ?></span>
                    <a href="track_order.php?id=<?= (int)$o['id'] ?>">Theo dõi trên bản đồ →</a></div>
            <?php endforeach; ?>
        </div>
        <div style="margin-top:20px; display:flex; gap:10px; justify-content:center; flex-wrap:wrap;">
            <a class="btn-primary" href="<?= count($orders) === 1 ? 'track_order.php?id=' . (int)$orders[0]['id'] : 'orders.php' ?>" style="text-decoration:none;"><?= count($orders) === 1 ? 'Theo dõi đơn hàng' : 'Xem đơn hàng của tôi' ?></a>
            <a class="btn-small" href="index.php" style="text-decoration:none; padding:10px 18px;">Tiếp tục mua sắm</a>
        </div>
    </section>
<?php else: ?>
    <section class="box" style="padding:32px 26px; text-align:center; border-radius:14px; border:1px solid #fecaca;">
        <div style="width:72px; height:72px; margin:0 auto 14px; border-radius:50%; background:#dc2626; color:#fff; font-size:40px; line-height:72px;">✕</div>
        <h1 style="margin:0 0 6px; font-size:24px; color:#991b1b;">Thanh toán chưa hoàn tất</h1>
        <p style="margin:0 0 18px; color:#475569;"><?= e($message) ?></p>
        <div style="display:flex; gap:10px; justify-content:center; flex-wrap:wrap;">
            <?php if ($group && $orders): ?>
                <a class="btn-primary" href="payment.php?orders=<?= e(implode(',', array_column($orders, 'id'))) ?>" style="text-decoration:none;">Thử thanh toán lại</a>
            <?php endif; ?>
            <a class="btn-small" href="orders.php" style="text-decoration:none; padding:10px 18px;">Lịch sử mua hàng</a>
        </div>
    </section>
<?php endif; ?>
</main>
<?php include 'footer.php'; ?>
