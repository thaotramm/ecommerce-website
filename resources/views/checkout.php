<?php
require 'functions.php';
$me = require_login();

$items = get_cart($me['id']);
if (!$items) { flash('error', 'Giỏ hàng đang trống.'); shop_redirect('cart.php'); }
foreach ($items as $it) {
    if ($it['problem']) { flash('error', '"' . $it['name'] . '": ' . $it['problem'] . '. Vui lòng kiểm tra lại giỏ hàng.'); shop_redirect('cart.php'); }
}
$total = array_sum(array_column($items, 'subtotal'));

// Gom nhóm theo cửa hàng & kiểm tra cấu hình tài khoản ngân hàng của từng shop
$sellerIds = array_values(array_unique(array_map(fn($it) => (int)$it['seller_id'], $items)));
$sellerBanks = [];
$missingBankShops = [];
if ($sellerIds) {
    $inS = implode(',', array_fill(0, count($sellerIds), '?'));
    $stS = $pdo->prepare("
        SELECT u.id, COALESCE(NULLIF(TRIM(u.shop_name), ''), u.username) AS shop_name,
               u.bank_id, u.bank_account_no, b.bank_code, b.name AS bank_name
        FROM users_new u
        LEFT JOIN banks b ON b.id = u.bank_id
        WHERE u.id IN ($inS)
    ");
    $stS->execute($sellerIds);
    foreach ($stS->fetchAll() as $sr) {
        $sid = (int)$sr['id'];
        $sellerBanks[$sid] = $sr;
        if (empty($sr['bank_id']) || empty($sr['bank_code']) || empty($sr['bank_account_no'])) {
            $missingBankShops[] = $sr['shop_name'];
        }
    }
}

$itemsBySeller = [];
foreach ($items as $it) {
    $sid = (int)$it['seller_id'];
    if (!isset($itemsBySeller[$sid])) {
        $itemsBySeller[$sid] = [
            'shop_name' => $it['shop_name'] ?: ('Cửa hàng #' . $sid),
            'subtotal'  => 0,
            'items'     => [],
        ];
    }
    $itemsBySeller[$sid]['subtotal'] += $it['subtotal'];
    $itemsBySeller[$sid]['items'][] = $it;
}

$f = [
    'receiver_name'  => $me['full_name'],
    'phone'          => $me['phone'] ?? '',
    'note'           => '',
    'payment_method' => 'cod',
];
$errors = [];
$addrVals = [
    'province_id' => (int)($me['province_id'] ?? 0),
    'ward_id'     => (int)($me['ward_id'] ?? 0),
    'street'      => $me['address'] ?? '',
];
$addrRequired = true;
$saveAddr = empty($me['province_id']) || empty($me['ward_id']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    foreach ($f as $k => $_) $f[$k] = trim($_POST[$k] ?? '');
    $f['phone'] = preg_replace('/\s+/', '', $f['phone']);

    if ($f['receiver_name'] === '') $errors[] = 'Vui lòng nhập tên người nhận.';
    if (!preg_match('/^(0|\+84)[0-9]{9,10}$/', $f['phone'])) $errors[] = 'Số điện thoại không hợp lệ.';
    $addrVals = [
        'province_id' => (int)($_POST['province_id'] ?? 0),
        'ward_id'     => (int)($_POST['ward_id'] ?? 0),
        'street'      => trim($_POST['street'] ?? ''),
    ];
    $saveAddr = !empty($_POST['save_address']);
    $loc = find_location($addrVals['province_id'], $addrVals['ward_id']);
    if (!$loc) $errors[] = 'Vui lòng chọn Tỉnh/Thành phố và Xã/Phường.';
    if ($addrVals['street'] === '' || mb_strlen($addrVals['street']) > 150) $errors[] = 'Vui lòng nhập số nhà, tên đường (tối đa 150 ký tự).';
    if ($loc && !$errors) $f['address'] = full_address($addrVals['street'], $loc);
    if (!in_array($f['payment_method'], ['cod', 'bank'], true)) $errors[] = 'Phương thức thanh toán không hợp lệ.';
    if ($f['payment_method'] === 'bank' && $missingBankShops) {
        $errors[] = 'Cửa hàng "' . implode('", "', $missingBankShops) . '" chưa cấu hình tài khoản ngân hàng nhận chuyển khoản. Vui lòng chọn Thanh toán khi nhận hàng (COD).';
    }

    if (!$errors) {
               try {
            $pdo->beginTransaction();

            // Khóa các dòng sản phẩm để kiểm tra lại tồn kho lần cuối
            $ids = array_column($items, 'product_id');
            $in  = implode(',', array_fill(0, count($ids), '?'));
            $st  = $pdo->prepare("SELECT id, user_id, name, price, stock, status FROM products WHERE id IN ($in) FOR UPDATE");
            $st->execute($ids);
            $fresh = [];
            foreach ($st->fetchAll() as $r) $fresh[$r['id']] = $r;

            // Tổng số lượng theo sản phẩm (nhiều màu/ảnh của cùng 1 sản phẩm dùng chung 1 kho)
            $qtyByProduct = [];
            foreach ($items as $it) $qtyByProduct[$it['product_id']] = ($qtyByProduct[$it['product_id']] ?? 0) + (int)$it['quantity'];

            // Gom nhóm sản phẩm theo từng cửa hàng (seller_id)
            $ordersBySeller = [];
            foreach ($items as $it) {
                $r = $fresh[$it['product_id']] ?? null;
                if (!$r || $r['status'] !== 'active' || $r['stock'] < $qtyByProduct[$it['product_id']]) {
                    throw new RuntimeException('"' . $it['name'] . '" không đủ hàng, vui lòng kiểm tra lại giỏ.');
                }
                $sid = (int)$r['user_id'];
                if (!isset($ordersBySeller[$sid])) {
                    $ordersBySeller[$sid] = ['total' => 0, 'items' => []];
                }
                $ordersBySeller[$sid]['total'] += $r['price'] * $it['quantity'];
                $ordersBySeller[$sid]['items'][] = ['product' => $r, 'qty' => (int)$it['quantity'], 'image' => $it['image_raw']];
            }

            $insOrder = $pdo->prepare('INSERT INTO orders (customer_id, seller_id, receiver_name, phone, address, note, payment_method, total)
                                       VALUES (?,?,?,?,?,?,?,?)');
            $insItem  = $pdo->prepare('INSERT INTO order_items (order_id, product_id, product_name, image_path, price, quantity) VALUES (?,?,?,?,?,?)');
            $updStock = $pdo->prepare('UPDATE products SET stock = stock - ? WHERE id = ?');

            $createdOrders = [];
            foreach ($ordersBySeller as $sid => $group) {
                $insOrder->execute([$me['id'], $sid, $f['receiver_name'], $f['phone'], $f['address'], $f['note'] ?: null, $f['payment_method'], $group['total']]);
                $orderId = (int)$pdo->lastInsertId();
                $createdOrders[] = ['id' => $orderId, 'total' => $group['total']];

                foreach ($group['items'] as $entry) {
                    $r = $entry['product'];
                    $qty = $entry['qty'];
                    $insItem->execute([$orderId, $r['id'], $r['name'], $entry['image'] !== '' ? $entry['image'] : null, $r['price'], $qty]);
                    $updStock->execute([$qty, $r['id']]);
                }
            }

            if ($f['payment_method'] === 'cod') {
                $pdo->prepare('DELETE FROM cart_items WHERE customer_id = ?')->execute([$me['id']]);
            }
            $pdo->commit();

            if ($saveAddr) {
                $pdo->prepare('UPDATE customers SET province_id = ?, ward_id = ?, address = ? WHERE id = ?')
                    ->execute([$addrVals['province_id'], $addrVals['ward_id'], $addrVals['street'], $me['id']]);
            }

                       foreach ($createdOrders as $co) {
                $msg = $f['payment_method'] === 'bank'
                    ? 'Đơn #' . $co['id'] . ' (' . money($co['total']) . ') đã tạo. Vui lòng hoàn tất thanh toán chuyển khoản.'
                    : 'Đặt hàng thành công! Đơn #' . $co['id'] . ' (' . money($co['total']) . ') đang chờ shop xác nhận.';
                notify($me['id'], $msg, 'orders.php#order-' . $co['id']);
            }

            if ($f['payment_method'] === 'bank') {
                $idList = implode(',', array_column($createdOrders, 'id'));
                shop_redirect('payment_sandbox.php?orders=' . urlencode($idList));
            }

            $orderCodes = implode(', ', array_map(fn($o) => '#' . $o['id'], $createdOrders));
            flash('success', 'Đặt hàng thành công! Mã đơn của bạn: ' . $orderCodes . '.');
            shop_redirect('orders.php');

        } catch (RuntimeException $ex) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            flash('error', $ex->getMessage());
            shop_redirect('cart.php');
        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $errors[] = 'Có lỗi xảy ra khi đặt hàng, vui lòng thử lại.';
        }
    }
}
$pageTitle = 'Thanh toán';
include 'header.php';
?>
<style>
  /* Đồng bộ kích thước, bo góc, viền của select giống hệt input */
  .form select {
    display: block;
    width: 100%;
    height: 46px; /* Điều chỉnh số này (44px - 48px) cho khớp với chiều cao input của bạn */
    padding: 0 38px 0 14px;
    margin-top: 6px;
    font-size: 15px;
    font-family: inherit;
    color: #1f2937;
    background-color: #ffffff;
    border: 1px solid #d1d5db; /* Màu viền xám nhạt giống ô input */
    border-radius: 8px; /* Bo góc mềm mại giống ô input */
    box-sizing: border-box;
    cursor: pointer;
    transition: border-color 0.2s, box-shadow 0.2s;

    /* Ẩn mũi tên mặc định xấu của trình duyệt và thay bằng icon mũi tên hiện đại */
    appearance: none;
    -webkit-appearance: none;
    -moz-appearance: none;
    background-image: url("data:image/svg+xml,%3Csvg xmlns='http://w3.org' fill='none' viewBox='0 0 24 24' stroke='%236b7280'%3E%3Cpath stroke-linecap='round' stroke-linejoin='round' stroke-width='2' d='M19 9l-7 7-7-7'%3E%3C/path%3E%3C/svg%3E");
    background-repeat: no-repeat;
    background-position: right 14px center;
    background-size: 16px;
  }

  /* Hiệu ứng khi bấm vào ô chọn */
  .form select:focus {
    outline: none;
    border-color: #ef4444; /* Đổi thành màu chủ đạo của nút Lưu thay đổi */
    box-shadow: 0 0 0 3px rgba(239, 68, 68, 0.15);
  }

  /* Đảm bảo ô input cũng cùng chiều cao cho đều tăm tắp */
  .form input[type="text"],
  .form input[type="email"],
  .form input[type="tel"],
  .form input[type="password"] {
    height: 46px;
    border-radius: 8px;
    border: 1px solid #d1d5db;
    padding: 0 14px;
    box-sizing: border-box;
  }
</style>

<main class="page">
    <h1>Thanh toán</h1>
    <?php foreach ($errors as $er): ?><div class="alert"><?= e($er) ?></div><?php endforeach; ?>
    <div class="checkout">
        <form method="post" class="form">
            <?= shop_csrf_field() ?>
            <h2>Thông tin giao hàng</h2>
            <label>Người nhận <input type="text" name="receiver_name" value="<?= e($f['receiver_name']) ?>" required></label>
            <label>Số điện thoại <input type="tel" name="phone" value="<?= e($f['phone']) ?>" required></label>
            <?php include 'address_fields.php'; ?>
            <label class="radio"><input type="checkbox" name="save_address" value="1" <?= $saveAddr ? 'checked' : '' ?>> Lưu địa chỉ này vào hồ sơ</label>
            <label>Ghi chú <textarea name="note" rows="2" maxlength="255"><?= e($f['note']) ?></textarea></label>
            <h2>Phương thức thanh toán</h2>
            <label class="radio"><input type="radio" name="payment_method" value="cod" <?= $f['payment_method'] === 'cod' ? 'checked' : '' ?>> Thanh toán khi nhận hàng (COD)</label>
            <label class="radio"><input type="radio" name="payment_method" value="bank" <?= $f['payment_method'] === 'bank' ? 'checked' : '' ?> <?= $missingBankShops ? 'disabled' : '' ?>> Chuyển khoản ngân hàng (VietQR)</label>
            <?php if ($missingBankShops): ?>
                <p class="hint" style="color:#dc2626; margin:4px 0 12px;">Không thể chuyển khoản vì shop <strong><?= e(implode(', ', $missingBankShops)) ?></strong> chưa cấu hình tài khoản ngân hàng.</p>
            <?php elseif (count($sellerIds) > 1): ?>
                <p class="hint" style="color:#1e40af; margin:4px 0 12px;">Đơn hàng gồm <strong><?= count($sellerIds) ?> cửa hàng khác nhau</strong>: nếu chọn chuyển khoản, hệ thống sẽ tách riêng mã thanh toán VietQR cho từng shop.</p>
            <?php endif; ?>
            <button class="btn-primary" type="submit">Đặt hàng</button>
        </form>

        <aside class="box summary">
            <h2>Đơn hàng của bạn</h2>
            <?php foreach ($itemsBySeller as $sid => $grp): ?>
                <div style="margin-bottom:14px; padding-bottom:10px; border-bottom:1px dashed #e2e8f0;">
                    <div style="font-size:13px; font-weight:700; color:#0f172a; margin-bottom:6px;">
                        Cửa hàng: <?= e($grp['shop_name']) ?>
                    </div>
                    <?php foreach ($grp['items'] as $it): ?>
                        <div class="sum-row sum-row-img">
                            <span class="sum-prod"><?= product_thumb($it['image_url'], $it['name'], 'cart-thumb cart-thumb-sm') ?><span><?= e($it['name']) ?> × <?= (int)$it['quantity'] ?></span></span>
                            <span><?= money($it['subtotal']) ?></span>
                        </div>
                    <?php endforeach; ?>
                    <?php if (count($itemsBySeller) > 1): ?>
                        <div class="sum-row" style="font-size:13px; color:#475569; margin-top:4px;">
                            <span>Tạm tính shop</span>
                            <strong><?= money($grp['subtotal']) ?></strong>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
            <div class="sum-row total"><span>Tổng cộng</span><span><?= money($total) ?></span></div>
            <a href="cart.php">← Quay lại giỏ hàng</a>
        </aside>
    </div>
</main>
<?php include 'footer.php';
