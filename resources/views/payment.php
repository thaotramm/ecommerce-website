<?php
require 'functions.php';
$me = require_login();

// Trang QR hỏi mỗi 3 giây xem tiền đã vào chưa
if (isset($_GET['check'])) {
    $q = $pdo->prepare('SELECT status FROM payment_groups WHERE txn_ref = ? AND customer_id = ?');
    $q->execute([(string)$_GET['check'], $me['id']]);
    header('Content-Type: application/json');
    echo json_encode(['paid' => $q->fetchColumn() === 'paid']);
    exit;
}

// ---- Xác nhận đã chuyển khoản (chế độ chưa nối cổng VNPay thật) ----
$isLocalDev = in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['do'] ?? '') === 'confirm' && !vnpay_configured() && $isLocalDev) {
    csrf_check();
    $ref = (string)($_POST['ref'] ?? '');
    $stc = $pdo->prepare('SELECT * FROM payment_groups WHERE txn_ref = ? AND customer_id = ?');
    $stc->execute([$ref, $me['id']]);
    $gc = $stc->fetch();
    if (!$gc) { flash('error', 'Không tìm thấy giao dịch thanh toán.'); shop_redirect('orders.php'); }
    if ($gc['status'] !== 'paid') {
        vnpay_mark_paid($pdo, $ref, ['vnp_TransactionNo' => 'KB' . time(), 'vnp_BankCode' => 'VNPAY', 'vnp_ResponseCode' => '00']);
    }
    flash('success', 'Thanh toán VNPay thành công! Shop đã nhận đơn và sẽ sớm giao hàng.');
    shop_redirect('orders.php');
}

$rawIds = $_GET['orders'] ?? '';
$orderIds = array_values(array_unique(array_filter(array_map('intval', explode(',', (string)$rawIds)))));
if (!$orderIds) { flash('error', 'Không tìm thấy thông tin thanh toán.'); shop_redirect('orders.php'); }

$in = implode(',', array_fill(0, count($orderIds), '?'));
$st = $pdo->prepare("SELECT o.*, COALESCE(NULLIF(TRIM(u.shop_name), ''), u.username) AS shop_name
                     FROM orders o LEFT JOIN users_new u ON u.id = o.seller_id
                     WHERE o.id IN ($in) AND o.customer_id = ? AND o.payment_method IN ('vnpay','bank') AND o.status <> 'cancelled'
                     ORDER BY o.id ASC");
$st->execute(array_merge($orderIds, [$me['id']]));
$orders = $st->fetchAll();
if (!$orders) { flash('error', 'Không tìm thấy đơn hàng cần thanh toán online.'); shop_redirect('orders.php'); }

$unpaid = array_values(array_filter($orders, fn($o) => $o['payment_status'] !== 'paid'));
if (!$unpaid) { flash('success', 'Các đơn hàng này đã được thanh toán.'); shop_redirect('orders.php'); }

$total = array_sum(array_map(fn($o) => (float)$o['total'], $unpaid));
$idsParam = implode(',', array_column($unpaid, 'id'));

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['do'] ?? '') === 'pay') {
    csrf_check();
    $ids = array_column($unpaid, 'id');
    $inU = implode(',', array_fill(0, count($ids), '?'));
    $pdo->prepare("UPDATE orders SET payment_method='vnpay', payment_status='unpaid' WHERE id IN ($inU)")->execute($ids);
    $grp = vnpay_create_group($pdo, (int)$me['id'], $unpaid);
    if ($grp['amount'] < 5000) { flash('error', 'Số tiền thanh toán tối thiểu của VNPay là 5.000 đ.'); shop_redirect('orders.php'); }

    // ---- Nút "Quét mã QR": hiện mã VietQR Vietcombank ngay trên web ----
    if (($_POST['method'] ?? '') === 'VIETQR') {
        $accNo   = preg_replace('/[^A-Za-z0-9]/', '', (string)cfg('VIETQR_ACCOUNT_NO', '1043973839'));
        $accName = (string)cfg('VIETQR_ACCOUNT_NAME', 'DOAN THUY THAO TRAM');
        if ($accNo === '' || $accName === '') { flash('error', 'Chưa cấu hình VIETQR_ACCOUNT_NO / VIETQR_ACCOUNT_NAME trong file .env.'); shop_redirect('payment.php?orders=' . $idsParam); }
        $pdo->prepare("UPDATE orders SET payment_method='bank' WHERE id IN ($inU)")->execute($ids);
        $qrUrl = 'https://img.vietqr.io/image/vietcombank-' . $accNo . '-compact2.png?'
               . http_build_query(['amount' => (int)$grp['amount'], 'addInfo' => $grp['txn_ref'], 'accountName' => $accName], '', '&', PHP_QUERY_RFC3986);
        $pageTitle = 'Quét mã VietQR';
        include 'header.php';
        ?>
<main class="page" style="max-width:520px; margin:30px auto;">
    <section class="box" style="padding:22px; border-radius:12px; text-align:center;">
        <h1 style="margin:0 0 14px; font-size:22px;">Quét mã VietQR - Vietcombank</h1>
        <img src="<?= e($qrUrl) ?>" alt="Mã VietQR Vietcombank" style="max-width:100%; width:360px;">
        <div class="sum-row"><span>Số tài khoản</span><strong><?= e($accNo) ?></strong></div>
        <div class="sum-row"><span>Chủ tài khoản</span><strong><?= e($accName) ?></strong></div>
        <div class="sum-row"><span>Số tiền</span><strong><?= money($grp['amount']) ?></strong></div>
        <div class="sum-row"><span>Nội dung</span><strong><?= e($grp['txn_ref']) ?></strong></div>
        <p id="pay-status" style="font-size:14px; color:#92400e;">Đây là chuyển khoản thật. Giữ nguyên số tiền và nội dung. Đang chờ tiền vào...</p>
        <script>
        const timer = setInterval(async () => {
            try {
                const r = await fetch('payment.php?check=<?= urlencode($grp['txn_ref']) ?>');
                if (!(await r.json()).paid) return;
                clearInterval(timer);
                const p = document.getElementById('pay-status');
                p.textContent = '✅ Thanh toán thành công!';
                p.style.cssText = 'font-size:20px; font-weight:800; color:#16a34a;';
            } catch (e) {}
        }, 3000);
        </script>
        <a href="orders.php" style="font-size:14px; color:#64748b;">← Quay lại Lịch sử mua hàng</a>
    </section>
</main>
<?php include 'footer.php'; exit; }

    if (vnpay_configured()) { // cổng VNPay thật
        $info = 'Thanh toan don hang ' . implode(' ', $grp['order_ids']);
        // Để trống mã ngân hàng: VNPay tự liệt kê phương thức được hỗ trợ
        $url = vnpay_build_url($grp['txn_ref'], $grp['amount'], preg_replace('/[^A-Za-z0-9 ]/', '', $info), '');
        header('Location: ' . $url);
        exit;
    }

    // Chưa nối cổng VNPay thật: hiện thông tin chuyển khoản tới tài khoản của từng shop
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
        <div style="background:#fef3c7; color:#92400e; border-radius:10px; padding:12px 14px; font-size:13px; text-align:left; margin-bottom:14px;">
            Hệ thống chưa kết nối cổng VNPay (chưa điền <code>VNPAY_TMN_CODE</code> / <code>VNPAY_HASH_SECRET</code> trong <code>config.php</code>)
            nên chưa có mã QR VNPay thật và chưa tự động xác nhận thanh toán được.
        </div>
        <?php if ($isLocalDev): ?>
        <form method="post" action="payment.php?orders=<?= e($idsParam) ?>">
            <?= shop_csrf_field() ?>
            <input type="hidden" name="do" value="confirm">
            <input type="hidden" name="ref" value="<?= e($grp['txn_ref']) ?>">
            <button type="submit" class="btn-primary" style="min-width:260px; justify-content:center;">Xác nhận thủ công (chỉ để thử trên localhost)</button>
        </form>
        <?php endif; ?>
    </section>
    <div style="text-align:center; margin-top:16px;"><a href="orders.php" style="font-size:14px; color:#64748b;">← Quay lại Lịch sử mua hàng</a></div>
</main>
<?php include 'footer.php'; exit; } ?>
<?php
$pageTitle = 'Thanh toán VNPay';
include 'header.php';
?>
<main class="page" style="max-width:720px; margin:30px auto;">
    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:18px;">
        <h1 style="margin:0; font-size:22px;">Thanh toán đơn hàng</h1>
        <span style="background:#e0f2fe; color:#075985; font-size:12px; font-weight:700; padding:4px 12px; border-radius:99px;">Cổng thanh toán VNPay</span>
    </div>

    <?php foreach ($unpaid as $o): ?>
    <section class="box" style="padding:20px; border-radius:12px; margin-bottom:16px;">
        <div style="display:flex; justify-content:space-between; flex-wrap:wrap; gap:8px; border-bottom:1px solid #eee; padding-bottom:10px; margin-bottom:12px;">
            <div><strong>Đơn #<?= (int)$o['id'] ?></strong> <span style="color:#64748b;">· Shop:</span> <strong><?= e($o['shop_name']) ?></strong></div>
            <?php if ($o['payment_status'] === 'failed'): ?>
                <span style="background:#fee2e2; color:#991b1b; font-size:12px; font-weight:700; padding:4px 10px; border-radius:99px;">Lần thanh toán trước thất bại</span>
            <?php else: ?>
                <span style="background:#fef3c7; color:#92400e; font-size:12px; font-weight:700; padding:4px 10px; border-radius:99px;">Chờ thanh toán</span>
            <?php endif; ?>
        </div>
        <div class="sum-row"><span>Tiền hàng</span><span><?= money($o['subtotal'] > 0 ? $o['subtotal'] : $o['total']) ?></span></div>
        <?php if ($o['discount_amount'] > 0): ?>
            <div class="sum-row" style="color:#16a34a;"><span>Giảm giá <?= $o['coupon_code'] ? '(' . e($o['coupon_code']) . ')' : '' ?></span><span>- <?= money($o['discount_amount']) ?></span></div>
        <?php endif; ?>
        <div class="sum-row"><span>Phí vận chuyển<?= $o['distance_km'] ? ' (' . e($o['distance_km']) . ' km)' : '' ?></span><span><?= money($o['shipping_fee']) ?></span></div>
        <div class="sum-row total"><span>Thành tiền</span><span><?= money($o['total']) ?></span></div>
    </section>
    <?php endforeach; ?>

    <section class="box" style="padding:22px; border-radius:12px; text-align:center;">
        <div style="font-size:15px; color:#475569;">Tổng số tiền cần thanh toán</div>
        <div style="font-size:30px; font-weight:800; color:#dc2626; margin:4px 0 14px;"><?= money($total) ?></div>
        <form method="post" action="payment.php?orders=<?= e($idsParam) ?>">
            <?= shop_csrf_field() ?>
            <input type="hidden" name="do" value="pay">
            <div style="display:flex; flex-direction:column; align-items:center; gap:10px;">
                <button type="submit" name="method" value="VIETQR" class="btn-primary" style="min-width:260px; justify-content:center;">Quét mã QR</button>
                <button type="submit" name="method" value="CARD" class="btn-primary" style="min-width:260px; justify-content:center;">Nhập thẻ (thanh toán sandbox)</button>
            </div>
        </form>
        <?php if (VNPAY_SANDBOX): ?>
        <div style="margin-top:14px; text-align:left; background:#fffbeb; border:1px solid #fde68a; border-radius:10px; padding:12px 14px; font-size:14px; color:#92400e; line-height:1.6;">
            <strong>Môi trường VNPay Sandbox (thử nghiệm) — thanh toán thẻ test không trừ tiền thật.</strong><br>
            Để thử thanh toán, chọn <strong>Nhập thẻ</strong>, chọn thẻ nội địa, ngân hàng NCB, rồi dùng thẻ test dưới đây (nút <u>Quét mã QR</u> là chuyển khoản thật, không thuộc sandbox):<br>
            Ngân hàng <strong>NCB</strong> · Số thẻ <code>9704198526191432198</code> · Tên <code>NGUYEN VAN A</code> · Ngày phát hành <code>07/15</code> · OTP <code>123456</code>
        </div>
        <?php else: ?>
        <p class="hint" style="margin-top:12px;">Bạn sẽ được chuyển sang trang VNPay để quét mã QR bằng ứng dụng ngân hàng hoặc thanh toán bằng thẻ ATM / Internet Banking. Thanh toán xong, hệ thống tự động ghi nhận và báo cho người bán.</p>
        <?php endif; ?>
    </section>

    <div style="text-align:center; margin-top:16px;"><a href="orders.php" style="font-size:14px; color:#64748b;">← Quay lại Lịch sử mua hàng</a></div>
</main>
<?php include 'footer.php'; ?>
