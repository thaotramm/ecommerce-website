<?php
require 'functions.php';
$me = require_login();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') shop_redirect('orders.php');
csrf_check();

// ---- Xác nhận đã thanh toán (chế độ chưa nối cổng VNPay thật) ----
$isLocalDev = in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
if (!vnpay_configured() && $isLocalDev && ($_POST['do'] ?? '') === 'confirm') {
    $ref = (string)($_POST['ref'] ?? '');
    $st = $pdo->prepare('SELECT * FROM payment_groups WHERE txn_ref = ? AND customer_id = ?');
    $st->execute([$ref, $me['id']]);
    $g = $st->fetch();
    if (!$g) { flash('error', 'Không tìm thấy giao dịch thanh toán.'); shop_redirect('orders.php'); }
    if ($g['status'] !== 'paid') {
        vnpay_mark_paid($pdo, $ref, ['vnp_TransactionNo' => 'KB' . time(), 'vnp_BankCode' => 'VNPAY', 'vnp_ResponseCode' => '00']);
    }
    flash('success', 'Thanh toán VNPay thành công! Shop đã nhận đơn và sẽ sớm giao hàng.');
    shop_redirect('orders.php');
}

$orderIds = array_values(array_unique(array_filter(array_map('intval', explode(',', (string)($_POST['orders'] ?? ''))))));
if (!$orderIds) shop_redirect('orders.php');
$in = implode(',', array_fill(0, count($orderIds), '?'));
$st = $pdo->prepare("SELECT id, total FROM orders WHERE id IN ($in) AND customer_id = ? AND payment_method IN ('vnpay','bank')
                     AND payment_status <> 'paid' AND status <> 'cancelled' ORDER BY id");
$st->execute(array_merge($orderIds, [$me['id']]));
$orders = $st->fetchAll();
if (!$orders) { flash('error', 'Không có đơn hàng nào cần thanh toán.'); shop_redirect('orders.php'); }

// Đơn cũ chọn "chuyển khoản VietQR" được chuyển sang VNPay; đặt lại trạng thái "thất bại" -> "chưa thanh toán"
$ids = array_column($orders, 'id');
$inU = implode(',', array_fill(0, count($ids), '?'));
$pdo->prepare("UPDATE orders SET payment_method='vnpay', payment_status='unpaid' WHERE id IN ($inU)")->execute($ids);

$grp = vnpay_create_group($pdo, (int)$me['id'], $orders);
if ($grp['amount'] < 5000) { flash('error', 'Số tiền thanh toán tối thiểu của VNPay là 5.000 đ.'); shop_redirect('orders.php'); }

// ---- Cổng VNPay thật ----
if (vnpay_configured()) {
    $info = 'Thanh toan don hang ' . implode(' ', $grp['order_ids']);
    header('Location: ' . vnpay_build_url($grp['txn_ref'], $grp['amount'], preg_replace('/[^A-Za-z0-9 ]/', '', $info)));
    exit;
}

// ---- Chưa nối cổng VNPay thật: hiện thông tin chuyển khoản tới tài khoản của từng shop ----
$in2 = implode(',', array_fill(0, count($grp['order_ids']), '?'));
$so = $pdo->prepare("SELECT o.id, o.total, COALESCE(NULLIF(TRIM(u.shop_name), ''), u.username) AS shop_name,
                            b.bank_code, b.name AS bank_name, u.bank_account_no, u.bank_account_name
                     FROM orders o LEFT JOIN users_new u ON u.id = o.seller_id LEFT JOIN banks b ON b.id = u.bank_id
                     WHERE o.id IN ($in2) ORDER BY o.id");
$so->execute($grp['order_ids']);
$shops = $so->fetchAll();
$pageTitle = 'Thanh toán VNPay';
include 'header.php';
?>
<main class="page" style="max-width:720px; margin:30px auto;">
    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:18px;">
        <h1 style="margin:0; font-size:22px;">Thanh toán VNPay</h1>
        <span style="background:#e0f2fe; color:#075985; font-size:12px; font-weight:700; padding:4px 12px; border-radius:99px;">Mã giao dịch <?= e($grp['txn_ref']) ?></span>
    </div>

    <?php foreach ($shops as $o): ?>
    <section class="box" style="padding:20px; border-radius:12px; margin-bottom:16px;">
        <div class="sum-row"><span><strong>Đơn #<?= (int)$o['id'] ?></strong> · <?= e($o['shop_name']) ?></span><strong><?= money($o['total']) ?></strong></div>
        <?php if (!empty($o['bank_account_no'])): ?>
            <div class="sum-row"><span>Ngân hàng nhận</span><strong><?= e($o['bank_name'] . ' (' . $o['bank_code'] . ')') ?></strong></div>
            <div class="sum-row"><span>Số tài khoản</span><strong><code><?= e($o['bank_account_no']) ?></code></strong></div>
            <div class="sum-row"><span>Chủ tài khoản</span><strong><?= e($o['bank_account_name'] ?: $o['shop_name']) ?></strong></div>
        <?php endif; ?>
    </section>
    <?php endforeach; ?>

    <section class="box" style="padding:22px; border-radius:12px; text-align:center;">
        <div style="font-size:15px; color:#475569;">Tổng số tiền cần thanh toán</div>
        <div style="font-size:30px; font-weight:800; color:#dc2626; margin:4px 0 6px;"><?= money($grp['amount']) ?></div>
        <div style="font-size:13px; color:#64748b; margin-bottom:14px;">Nội dung chuyển khoản: <code><?= e($grp['txn_ref']) ?></code></div>
        <form method="post" action="vnpay_pay.php">
            <?= shop_csrf_field() ?>
            <input type="hidden" name="do" value="confirm">
            <input type="hidden" name="ref" value="<?= e($grp['txn_ref']) ?>">
            <button type="submit" class="btn-primary" style="min-width:260px; justify-content:center;">Xác nhận đã thanh toán</button>
        </form>
    </section>
    <div style="text-align:center; margin-top:16px;"><a href="orders.php" style="font-size:14px; color:#64748b;">← Quay lại Lịch sử mua hàng</a></div>
</main>
<?php include 'footer.php'; ?>
