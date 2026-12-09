<?php
require 'functions.php';
$me = require_login();

$rawIds = $_GET['orders'] ?? ($_POST['orders'] ?? '');
$orderIds = array_values(array_unique(array_filter(array_map('intval', explode(',', (string)$rawIds)))));

if (!$orderIds) {
    flash('error', 'Không tìm thấy thông tin giao dịch thanh toán.');
    shop_redirect('orders.php');
}

$in = implode(',', array_fill(0, count($orderIds), '?'));
$st = $pdo->prepare("
    SELECT o.*,
           COALESCE(NULLIF(TRIM(u.shop_name), ''), u.username) AS shop_name,
           u.bank_account_no,
           u.bank_account_name,
           b.bank_code,
           b.name AS bank_name
    FROM orders o
    LEFT JOIN users_new u ON u.id = o.seller_id
    LEFT JOIN banks b ON b.id = u.bank_id
    WHERE o.id IN ($in) AND o.customer_id = ? AND o.payment_method = 'bank'
    ORDER BY o.id ASC
");
$st->execute(array_merge($orderIds, [$me['id']]));
$orders = $st->fetchAll();

if (!$orders) {
    flash('error', 'Không tìm thấy đơn hàng chuyển khoản hợp lệ.');
    shop_redirect('orders.php');
}

$activeOrders = array_values(array_filter($orders, fn($o) => $o['status'] !== 'cancelled'));
$unpaidOrders = array_values(array_filter($activeOrders, fn($o) => $o['payment_status'] !== 'paid'));

if (!$activeOrders) {
    flash('error', 'Các đơn hàng này đã bị hủy.');
    shop_redirect('orders.php');
}
if (!$unpaidOrders) {
    flash('success', 'Các đơn hàng này đã được thanh toán.');
    shop_redirect('orders.php');
}

$idsParam = implode(',', array_column($activeOrders, 'id'));
$ordersById = [];
foreach ($activeOrders as $ao) {
    $ordersById[(int)$ao['id']] = $ao;
}

// Xử lý mô phỏng kết quả thanh toán riêng cho từng đơn hàng (tách theo từng shop)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $simResult     = $_POST['sim_result'] ?? '';
    $targetOrderId = (int)($_POST['order_id'] ?? 0);
    $targetOrder   = $ordersById[$targetOrderId] ?? null;

    if (!$targetOrder || $targetOrder['payment_status'] === 'paid') {
        flash('error', 'Đơn hàng thanh toán không hợp lệ hoặc đã được thanh toán trước đó.');
        shop_redirect('payment_sandbox.php?orders=' . urlencode($idsParam));
    }

    if ($simResult === 'success') {
        if (empty($targetOrder['bank_code']) || empty($targetOrder['bank_account_no'])) {
            flash('error', 'Cửa hàng "' . $targetOrder['shop_name'] . '" chưa cấu hình tài khoản ngân hàng.');
            shop_redirect('payment_sandbox.php?orders=' . urlencode($idsParam));
        }

        $txnCode = 'TXN' . $targetOrderId . '_' . date('YmdHis') . strtoupper(bin2hex(random_bytes(2)));
        try {
            $pdo->beginTransaction();
            $upd = $pdo->prepare("UPDATE orders SET payment_status = 'paid', transaction_code = ?, paid_at = NOW() WHERE id = ? AND customer_id = ? AND payment_status <> 'paid'");
            $upd->execute([$txnCode, $targetOrderId, $me['id']]);

            notify(
                $me['id'],
                "Thanh toán thành công đơn #{$targetOrderId} - Shop {$targetOrder['shop_name']} (" . money($targetOrder['total']) . "). Mã GD: $txnCode.",
                "orders.php#order-{$targetOrderId}"
            );

            // Dọn giỏ hàng nếu còn sót sản phẩm thuộc đơn đã thanh toán
            $delCart = $pdo->prepare("
                DELETE ci FROM cart_items ci
                JOIN order_items oi ON oi.product_id = ci.product_id
                WHERE ci.customer_id = ? AND oi.order_id = ?
            ");
            $delCart->execute([$me['id'], $targetOrderId]);
            $pdo->commit();

            $remainingUnpaid = array_filter($unpaidOrders, fn($uo) => (int)$uo['id'] !== $targetOrderId);
            if (!$remainingUnpaid) {
                flash('success', "Thanh toán thành công đơn #{$targetOrderId}! Mã giao dịch: $txnCode.");
                shop_redirect('orders.php');
            }
            flash('success', "Đã thanh toán đơn #{$targetOrderId} (Mã GD: $txnCode). Vui lòng tiếp tục thanh toán các đơn còn lại.");
            shop_redirect('payment_sandbox.php?orders=' . urlencode($idsParam));
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            flash('error', 'Lỗi xử lý giao dịch mô phỏng, vui lòng thử lại.');
            shop_redirect('payment_sandbox.php?orders=' . urlencode($idsParam));
        }
    } elseif ($simResult === 'fail') {
        $upd = $pdo->prepare("UPDATE orders SET payment_status = 'failed' WHERE id = ? AND customer_id = ? AND payment_status = 'unpaid'");
        $upd->execute([$targetOrderId, $me['id']]);

        if (count($unpaidOrders) <= 1) {
            flash('error', "Giao dịch thanh toán đơn #{$targetOrderId} thất bại hoặc đã bị hủy. Bạn có thể thanh toán lại trong Lịch sử mua hàng.");
            shop_redirect('orders.php');
        }
        flash('error', "Giao dịch thanh toán đơn #{$targetOrderId} thất bại. Bạn có thể thử lại hoặc thanh toán các đơn khác bên dưới.");
        shop_redirect('payment_sandbox.php?orders=' . urlencode($idsParam));
    }
}

$totalAll     = array_sum(array_column($activeOrders, 'total'));
$paidCount    = count($activeOrders) - count($unpaidOrders);
$multiShop    = count($activeOrders) > 1;
$pageTitle    = 'Cổng thanh toán Sandbox';
include 'header.php';
?>
<main class="page" style="max-width: 720px; margin: 30px auto;">
    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:18px;">
        <h1 style="margin:0; font-size:22px;">Cổng Thanh Toán Trực Tuyến (Sandbox)</h1>
        <span style="background:#dbeafe; color:#1e40af; font-size:12px; font-weight:600; padding:4px 12px; border-radius:99px;">Môi trường giả lập VietQR</span>
    </div>

    <?php if ($multiShop): ?>
        <div class="box" style="padding:16px 20px; margin-bottom:20px; border-radius:10px; border:1px solid #bfdbfe; background:#eff6ff; color:#1e3a8a;">
            <div style="font-weight:700; margin-bottom:4px;">
                Tách riêng <?= count($activeOrders) ?> mã thanh toán theo từng cửa hàng
            </div>
            <div style="font-size:14px; line-height:1.5;">
                Các đơn hàng thuộc những shop khác nhau nên mỗi đơn có tài khoản ngân hàng, số tiền và mã VietQR riêng (không dùng chung mã).
                Tiến độ: <strong><?= $paidCount ?>/<?= count($activeOrders) ?> đơn đã thanh toán</strong> · Tổng giá trị: <strong><?= money($totalAll) ?></strong>.
            </div>
        </div>
    <?php endif; ?>

    <?php foreach ($activeOrders as $idx => $o):
        $oid        = (int)$o['id'];
        $isPaid     = ($o['payment_status'] === 'paid');
        $isFailed   = ($o['payment_status'] === 'failed');
        $hasBank    = !empty($o['bank_code']) && !empty($o['bank_account_no']);
        $bankCode   = (string)($o['bank_code'] ?? '');
        $bankName   = (string)($o['bank_name'] ?? '');
        $accountNo  = (string)($o['bank_account_no'] ?? '');
        $accNameRaw = trim((string)($o['bank_account_name'] ?? '')) !== '' ? $o['bank_account_name'] : $o['shop_name'];
        $accountName = vietqr_ascii((string)$accNameRaw) ?: 'CHU TAI KHOAN';
        $addInfo    = 'TT DON ' . $oid;
        $vietQrUrl  = $hasBank ? sprintf(
            'https://img.vietqr.io/image/%s-%s-compact2.png?amount=%d&addInfo=%s&accountName=%s',
            rawurlencode($bankCode),
            rawurlencode($accountNo),
            (int)$o['total'],
            rawurlencode($addInfo),
            rawurlencode($accountName)
        ) : '';
    ?>
    <section class="box" style="padding: 24px; border-radius: 12px; border: 1px solid <?= $isPaid ? '#bbf7d0' : '#e5e7eb' ?>; margin-bottom: 20px;">
        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; border-bottom:1px solid #eee; padding-bottom:12px; margin-bottom:16px;">
            <div>
                <strong style="font-size:17px;">Đơn hàng #<?= $oid ?></strong>
                <span style="color:#64748b;"> · Shop: </span>
                <strong style="color:#0f172a;"><?= e($o['shop_name']) ?></strong>
            </div>
            <?php if ($isPaid): ?>
                <span style="background:#dcfce7; color:#166534; font-size:12px; font-weight:700; padding:4px 10px; border-radius:99px;">✓ Đã thanh toán</span>
            <?php elseif ($isFailed): ?>
                <span style="background:#fee2e2; color:#991b1b; font-size:12px; font-weight:700; padding:4px 10px; border-radius:99px;">Thanh toán thất bại (Thử lại)</span>
            <?php else: ?>
                <span style="background:#fef3c7; color:#92400e; font-size:12px; font-weight:700; padding:4px 10px; border-radius:99px;">Chờ thanh toán</span>
            <?php endif; ?>
        </div>

        <div style="background:#f8fafc; padding:16px; border-radius:8px; margin-bottom:18px; font-size:15px;">
            <div style="display:flex; justify-content:space-between; gap:12px; margin-bottom:8px;">
                <span style="color:#64748b;">Cửa hàng thụ hưởng:</span>
                <strong><?= e($o['shop_name']) ?></strong>
            </div>
            <?php if ($hasBank): ?>
                <div style="display:flex; justify-content:space-between; gap:12px; margin-bottom:8px;">
                    <span style="color:#64748b;">Ngân hàng thụ hưởng:</span>
                    <strong style="text-align:right;"><?= e($bankName) ?> (<?= e($bankCode) ?>)</strong>
                </div>
                <div style="display:flex; justify-content:space-between; gap:12px; margin-bottom:8px;">
                    <span style="color:#64748b;">Số tài khoản:</span>
                    <strong><?= e($accountNo) ?></strong>
                </div>
                <div style="display:flex; justify-content:space-between; gap:12px; margin-bottom:8px;">
                    <span style="color:#64748b;">Chủ tài khoản:</span>
                    <strong><?= e($accountName) ?></strong>
                </div>
            <?php endif; ?>
            <div style="display:flex; justify-content:space-between; gap:12px; margin-bottom:8px;">
                <span style="color:#64748b;">Nội dung chuyển khoản:</span>
                <strong style="color:#0f172a;"><code><?= e($addInfo) ?></code></strong>
            </div>
            <?php if ($isPaid && !empty($o['transaction_code'])): ?>
                <div style="display:flex; justify-content:space-between; gap:12px; margin-bottom:8px;">
                    <span style="color:#64748b;">Mã giao dịch:</span>
                    <strong style="color:#16a34a;"><code><?= e($o['transaction_code']) ?></code></strong>
                </div>
            <?php endif; ?>
            <div style="display:flex; justify-content:space-between; border-top:1px dashed #cbd5e1; padding-top:10px; margin-top:10px; font-size:17px;">
                <span>Số tiền thanh toán:</span>
                <strong style="color:#dc2626;"><?= money($o['total']) ?></strong>
            </div>
        </div>

        <?php if ($isPaid): ?>
            <div style="background:#f0fdf4; border:1px solid #bbf7d0; color:#166534; padding:12px 14px; border-radius:8px; font-size:14px; text-align:center;">
                Đơn hàng #<?= $oid ?> đã hoàn tất thanh toán chuyển khoản<?= !empty($o['paid_at']) ? ' lúc ' . date('d/m/Y H:i', strtotime($o['paid_at'])) : '' ?>.
            </div>
        <?php elseif (!$hasBank): ?>
            <div class="alert" style="margin:0;">
                Cửa hàng <strong><?= e($o['shop_name']) ?></strong> chưa cấu hình ngân hàng và số tài khoản nhận tiền, nên chưa thể tạo mã VietQR cho đơn hàng #<?= $oid ?>.
            </div>
        <?php else: ?>
            <div style="text-align:center; margin-bottom:20px;">
                <p style="font-size:14px; color:#475569; margin-bottom:12px;">
                    Quét mã VietQR riêng của đơn <strong>#<?= $oid ?></strong> để thanh toán đúng số tiền <strong><?= money($o['total']) ?></strong>:
                </p>
                <img src="<?= e($vietQrUrl) ?>" alt="Mã VietQR đơn #<?= $oid ?>" style="width: 240px; height: auto; border: 1px solid #e2e8f0; padding: 8px; border-radius: 8px; background: #fff;">
            </div>

            <form method="post" style="display:grid; grid-template-columns: 1fr 1fr; gap:12px;">
                <?= shop_csrf_field() ?>
                <input type="hidden" name="orders" value="<?= e($idsParam) ?>">
                <input type="hidden" name="order_id" value="<?= $oid ?>">
                <button type="submit" name="sim_result" value="success" class="btn-primary" style="background:#16a34a; border-color:#16a34a; justify-content:center;">
                    ✓ Mô phỏng: Thanh toán thành công
                </button>
                <button type="submit" name="sim_result" value="fail" class="btn-primary" style="background:#dc2626; border-color:#dc2626; justify-content:center;">
                    ✕ Mô phỏng: Giao dịch thất bại
                </button>
            </form>
        <?php endif; ?>
    </section>
    <?php endforeach; ?>

    <div style="text-align:center; margin-top:16px;">
        <a href="orders.php" style="font-size:14px; color:#64748b;">← Quay lại Lịch sử mua hàng</a>
    </div>
</main>
<?php include 'footer.php'; ?>
