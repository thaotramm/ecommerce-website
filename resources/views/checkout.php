<?php
require 'functions.php';
$me = require_login();

$allItems = get_cart($me['id']);
if (!$allItems) { flash('error', 'Giỏ hàng đang trống.'); shop_redirect('cart.php'); }

// Biến thể màu/kích cỡ khách chọn (variant[cart_id] = id biến thể) -> áp giá theo biến thể lên từng dòng
$vPost = [];
foreach ((array)($_POST['variant'] ?? []) as $k => $v) $vPost[(int)$k] = (int)$v;
$variantsByProduct = checkout_prepare_variants($pdo, $allItems, $vPost);
// Sản phẩm lỗi (hết hàng/ngừng bán) không còn chặn cả trang: dòng đó bị khóa ô tích, khách vẫn thanh toán các sản phẩm khác.

// ---- Sản phẩm được tích chọn ----
// POST: sel[] của form. GET: ?sel[]=cart_id nếu có, mặc định tích tất cả sản phẩm còn mua được.
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
if ($isPost)                       $items = checkout_selected_items($allItems, $_POST);
elseif (isset($_GET['sel']))       $items = array_values(array_filter(checkout_selected_items($allItems, $_GET), fn($it) => !$it['problem']));
else                               $items = array_values(array_filter($allItems, fn($it) => !$it['problem']));
$selIds = array_map(fn($it) => (int)$it['cart_id'], $items);

// Gom theo shop (để hiển thị cả shop/sản phẩm chưa được tích)
$byShop = [];
foreach ($allItems as $it) {
    $sid0 = (int)$it['seller_id'];
    $byShop[$sid0]['name'] = $it['shop_name'] ?: ('Cửa hàng #' . $sid0);
    $byShop[$sid0]['items'][] = $it;
}

// VNPay chỉ dùng được khi mọi shop ĐƯỢC CHỌN đã đăng ký tài khoản ngân hàng nhận tiền
$noBankAll = [];   // sellerId => tên shop chưa có tài khoản nhận tiền
$qb = $pdo->prepare("SELECT COALESCE(NULLIF(TRIM(shop_name),''), username) AS n, bank_id, bank_account_no FROM users_new WHERE id = ?");
foreach (array_keys($byShop) as $sid0) {
    $qb->execute([$sid0]);
    $r0 = $qb->fetch();
    if (!$r0 || (int)$r0['bank_id'] <= 0 || trim((string)$r0['bank_account_no']) === '') $noBankAll[$sid0] = $r0['n'] ?? ('Cửa hàng #' . $sid0);
}


$couponInputs = $isPost ? checkout_coupon_inputs($_POST) : [];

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

if ($isPost) {
    csrf_check();
    foreach ($f as $k => $_) $f[$k] = trim($_POST[$k] ?? '');
    $f['phone'] = preg_replace('/\s+/', '', $f['phone']);

    // 1) Phải tích chọn ít nhất 1 sản phẩm, và sản phẩm được tích phải mua được
    if (!$items) $errors[] = 'Vui lòng tích chọn ít nhất một sản phẩm để thanh toán.';
    foreach ($items as $it) {
        if ($it['problem']) $errors[] = '"' . $it['name'] . '": ' . $it['problem'] . '. Hãy bỏ tích sản phẩm này hoặc kiểm tra lại giỏ hàng.';
    }

    // 2) Biến thể màu/kích cỡ: sản phẩm có biến thể thì bắt buộc chọn đủ, và còn hàng
    $variantPick = [];   // cart_id => biến thể đã chọn
    $qtyByVariant = [];
    foreach ($items as $it) {
        $vs = $variantsByProduct[(int)$it['product_id']] ?? [];
        if (!$vs) continue;
        $vid = $vPost[(int)$it['cart_id']] ?? 0;
        $found = null;
        foreach ($vs as $v) if ($v['id'] === $vid) { $found = $v; break; }
        if (!$found) {
            $hasColor = (bool)array_filter($vs, fn($v) => $v['color'] !== '');
            $hasSize  = (bool)array_filter($vs, fn($v) => $v['size'] !== '');
            $need = $hasColor && $hasSize ? 'màu và kích cỡ' : ($hasSize ? 'kích cỡ' : 'màu');
            $errors[] = 'Vui lòng chọn ' . $need . ' cho "' . $it['name'] . '".';
            continue;
        }
        $variantPick[(int)$it['cart_id']] = $found;
        $qtyByVariant[$found['id']] = ($qtyByVariant[$found['id']] ?? 0) + (int)$it['quantity'];
    }
    foreach ($variantPick as $cid => $v) {
        if ($v['stock'] < $qtyByVariant[$v['id']]) {
            $nm = '';
            foreach ($items as $it) if ((int)$it['cart_id'] === $cid) { $nm = $it['name']; break; }
            $errors[] = '"' . $nm . '" (' . trim($v['color'] . ' ' . $v['size']) . ') chỉ còn ' . $v['stock'] . ' sản phẩm.';
        }
    }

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
    if (!in_array($f['payment_method'], ['cod', 'vnpay'], true)) $errors[] = 'Phương thức thanh toán không hợp lệ.';
    $selSellerIds = array_values(array_unique(array_map(fn($it) => (int)$it['seller_id'], $items)));
    $noBankSel = array_intersect_key($noBankAll, array_flip($selSellerIds));
    if ($f['payment_method'] === 'vnpay' && $noBankSel) $errors[] = 'Shop ' . implode(', ', $noBankSel) . ' chưa đăng ký tài khoản nhận tiền nên chưa thanh toán VNPay được. Vui lòng chọn Thanh toán khi nhận hàng (COD).';

    // 3) Định vị địa chỉ nhận + tính phí ship theo bản đồ + mã giảm giá (chỉ trên sản phẩm được tích)
    $comp = null;
    if ($loc && !$errors) {
        $dest = geocode_address($pdo, $addrVals['street'], $loc['ward'], $loc['province']);
        if (!$dest) $errors[] = 'Không định vị được địa chỉ giao hàng trên bản đồ, vui lòng kiểm tra lại địa chỉ.';
        else {
            $comp = compute_checkout($pdo, $items, $dest, $couponInputs, (int)$me['id']);
            foreach ($comp['shops'] as $g) {
                if ($g['coupon_error'])      $errors[] = $g['shop_name'] . ': ' . $g['coupon_error'];
                if ($g['ship_coupon_error']) $errors[] = $g['shop_name'] . ': ' . $g['ship_coupon_error'];
            }
        }
    }

    if (!$errors) {
        try {
            $pdo->beginTransaction();

            // Khóa các dòng sản phẩm để kiểm tra lại tồn kho lần cuối
            $ids = array_values(array_unique(array_column($items, 'product_id')));
            $in  = implode(',', array_fill(0, count($ids), '?'));
            $st = $pdo->prepare("SELECT id, user_id, name, price, sale_price, stock, status FROM products WHERE id IN ($in) FOR UPDATE");
            $st->execute($ids);
            $fresh = [];
            foreach ($st->fetchAll() as $r) $fresh[$r['id']] = $r;

            // Khóa + kiểm tra lại tồn kho của từng biến thể (màu/kích cỡ)
            $freshV = []; $freshVPrice = [];
            if ($qtyByVariant) {
                $vIds = array_keys($qtyByVariant);
                $inV = implode(',', array_fill(0, count($vIds), '?'));
                $sv = $pdo->prepare("SELECT id, stock, price FROM product_variants WHERE id IN ($inV) FOR UPDATE");
                $sv->execute($vIds);
                foreach ($sv->fetchAll() as $r) { $freshV[(int)$r['id']] = (int)$r['stock']; $freshVPrice[(int)$r['id']] = ($r['price'] !== null && (float)$r['price'] > 0) ? (float)$r['price'] : null; }
                foreach ($qtyByVariant as $vid => $q) {
                    if (($freshV[$vid] ?? 0) < $q) throw new RuntimeException('Một phân loại (màu/kích cỡ) bạn chọn không đủ hàng, vui lòng kiểm tra lại.');
                }
            }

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
                    $ordersBySeller[$sid] = ['subtotal' => 0, 'items' => []];
                }
                $r['price'] = (!empty($r['sale_price']) && $r['sale_price'] > 0 && $r['sale_price'] < $r['price'])
                    ? (float)$r['sale_price']
                    : (float)$r['price'];
                // Giá riêng của biến thể (theo kích cỡ) thay cho giá sản phẩm; không có -> giữ giá sản phẩm
                $vSel = $variantPick[(int)$it['cart_id']] ?? null;
                if ($vSel && !empty($freshVPrice[$vSel['id']])) $r['price'] = $freshVPrice[$vSel['id']];
                $ordersBySeller[$sid]['subtotal'] += $r['price'] * $it['quantity'];
                $ordersBySeller[$sid]['items'][] = ['product' => $r, 'qty' => (int)$it['quantity'], 'image' => $it['image_raw'],
                                                    'variant' => $vSel];
            }

            $insOrder = $pdo->prepare('INSERT INTO orders (customer_id, seller_id, receiver_name, phone, address, note, payment_method, subtotal, discount_amount, coupon_code, shipping_fee, ship_discount, ship_coupon_code, distance_km, ship_lat, ship_lng, total)
                                       VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
            $insItem  = $pdo->prepare('INSERT INTO order_items (order_id, product_id, product_name, image_path, price, quantity, variant_id, variant_color, variant_size) VALUES (?,?,?,?,?,?,?,?,?)');
            $updStock = $pdo->prepare('UPDATE products SET stock = stock - ? WHERE id = ?');
            $updVStock = $pdo->prepare('UPDATE product_variants SET stock = stock - ? WHERE id = ?');
            $lockCp   = $pdo->prepare('SELECT used_count, usage_limit FROM coupons WHERE id = ? FOR UPDATE');
            $bumpCp   = $pdo->prepare('UPDATE coupons SET used_count = used_count + 1 WHERE id = ?');
            $insUse   = $pdo->prepare('INSERT INTO coupon_usages (coupon_id, customer_id, order_id) VALUES (?,?,?)');

            $createdOrders = [];
            foreach ($ordersBySeller as $sid => $group) {
                $cg = $comp['shops'][$sid];
                $discount = (int)$cg['discount'];            // giảm giá sản phẩm
                $shipDisc = (int)$cg['ship_discount'];       // giảm phí vận chuyển
                $coupon = $cg['coupon'];
                $shipCoupon = $cg['ship_coupon'];
                foreach (array_filter([$coupon, $shipCoupon]) as $cp) {
                    $lockCp->execute([$cp['id']]);
                    $cu = $lockCp->fetch();
                    if (!$cu || ($cu['usage_limit'] !== null && $cu['used_count'] >= $cu['usage_limit'])) {
                        throw new RuntimeException('Mã giảm giá "' . $cp['code'] . '" đã hết lượt sử dụng.');
                    }
                }
                $ship = (int)$cg['ship_fee'];                // phí ship khách còn phải trả (đã trừ mã giảm ship)
                $orderTotal = max(0, $group['subtotal'] - $discount) + $ship;
                $km = $cg['shipping']['km'] ?? null;
                $insOrder->execute([$me['id'], $sid, $f['receiver_name'], $f['phone'], $f['address'], $f['note'] ?: null, $f['payment_method'],
                                    $group['subtotal'], $discount, $coupon['code'] ?? null, $ship, $shipDisc, $shipCoupon['code'] ?? null,
                                    $km, $dest['lat'], $dest['lng'], $orderTotal]);
                $orderId = (int)$pdo->lastInsertId();
                $createdOrders[] = ['id' => $orderId, 'total' => $orderTotal];
                foreach (array_filter([$coupon, $shipCoupon]) as $cp) {
                    $bumpCp->execute([$cp['id']]);
                    $insUse->execute([$cp['id'], $me['id'], $orderId]);
                }

                foreach ($group['items'] as $entry) {
                    $r = $entry['product'];
                    $qty = $entry['qty'];
                    $v = $entry['variant'];
                    $insItem->execute([$orderId, $r['id'], $r['name'], $entry['image'] !== '' ? $entry['image'] : null, $r['price'], $qty,
                                       $v['id'] ?? null, ($v && $v['color'] !== '') ? $v['color'] : null, ($v && $v['size'] !== '') ? $v['size'] : null]);
                    $updStock->execute([$qty, $r['id']]);
                    if ($v) $updVStock->execute([$qty, $v['id']]);
                }
            }

            // COD: chỉ xóa khỏi giỏ những sản phẩm đã đặt; sản phẩm không tích vẫn ở lại giỏ
            if ($f['payment_method'] === 'cod') {
                $cids = array_map(fn($it) => (int)$it['cart_id'], $items);
                $inC = implode(',', array_fill(0, count($cids), '?'));
                $pdo->prepare("DELETE FROM cart_items WHERE customer_id = ? AND id IN ($inC)")->execute(array_merge([$me['id']], $cids));
            }
            $pdo->commit();

            if ($saveAddr) {
                $pdo->prepare('UPDATE customers SET province_id = ?, ward_id = ?, address = ? WHERE id = ?')
                    ->execute([$addrVals['province_id'], $addrVals['ward_id'], $addrVals['street'], $me['id']]);
            }

            foreach ($createdOrders as $co) {
                $msg = $f['payment_method'] === 'vnpay'
                    ? 'Đơn #' . $co['id'] . ' (' . money($co['total']) . ') đã tạo. Vui lòng hoàn tất thanh toán qua VNPay.'
                    : 'Đặt hàng thành công! Đơn #' . $co['id'] . ' (' . money($co['total']) . ') đang chờ shop xác nhận.';
                notify($me['id'], $msg, 'orders.php#order-' . $co['id']);
            }

            if ($f['payment_method'] === 'vnpay') {
                $idList = implode(',', array_column($createdOrders, 'id'));
                shop_redirect('payment.php?orders=' . urlencode($idList));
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

// Báo giá ban đầu cho các sản phẩm đang được tích (chưa có địa chỉ -> phí ship tính khi chọn địa chỉ)
$quoteItems = array_values(array_filter($items, fn($it) => !$it['problem']));
$quote = compute_checkout($pdo, $quoteItems, null, $couponInputs, (int)$me['id']);
// Biến thể đang chọn của từng dòng: khách đã chọn ở bước này, nếu chưa thì lấy phân loại đã chọn khi thêm vào giỏ
$curPicks = [];
foreach ($allItems as $it0) if (!empty($it0['variant'])) $curPicks[(int)$it0['cart_id']] = (int)$it0['variant']['id'];
$initData = [
    'quote'    => checkout_quote_payload($quote, null),
    'coupons'  => (object)array_map(fn($c) => ['product' => $c['product'] ?? '', 'ship' => $c['ship'] ?? ''], $couponInputs),
    'variants' => (object)$curPicks,
    'variantsByProduct' => (object)$variantsByProduct,
    'noBank'   => (object)$noBankAll,
];
$jsonFlags = JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;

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

  /* ---- Chọn sản phẩm để thanh toán ---- */
  .sel-bar { display:flex; align-items:center; justify-content:space-between; gap:8px; padding:8px 10px; margin-bottom:12px; background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; font-size:13px; }
  .sel-bar label { display:flex; align-items:center; gap:8px; cursor:pointer; font-weight:600; }
  .sel-bar input, .shop-head input, .sum-line > .sel-box input { width:18px; height:18px; accent-color:#ef4444; cursor:pointer; margin:0; }
  .shop-head { display:flex; align-items:center; gap:8px; font-size:13px; font-weight:700; color:#0f172a; margin-bottom:6px; }
  .shop-head label { display:flex; align-items:center; gap:8px; cursor:pointer; }
  .sum-line { display:flex; align-items:flex-start; gap:10px; padding:6px 0; border-bottom:1px dotted #e2e8f0; }
  .sum-line > .sel-box { padding-top:6px; }
  .sum-line-main { flex:1; min-width:0; }
  .sum-line.is-off .sum-prod, .sum-line.is-off .sum-row > span:last-child { opacity:.5; }
  .sum-line.is-problem { background:#fef2f2; border-radius:6px; }
  .line-problem { font-size:12px; color:#dc2626; margin-top:2px; }
  .shop-block.shop-empty .shop-money { opacity:.45; }

  /* ---- Biến thể màu / kích cỡ ---- */
  .variant-pick { display:flex; flex-wrap:wrap; align-items:center; gap:6px; margin:6px 0 2px; font-size:12px; color:#475569; }
  .variant-pick select { height:32px !important; width:auto !important; min-width:96px; margin:0 !important; padding:0 28px 0 10px !important; font-size:13px !important; border-radius:6px !important; background-position:right 8px center !important; background-size:12px !important; }
  .variant-note { font-size:12px; }
  .variant-note.ok { color:#16a34a; } .variant-note.bad { color:#dc2626; font-weight:600; }

  /* ---- Mã giảm giá: chọn từ danh sách ---- */
  .cp-wrap { margin:8px 0 4px; }
  .cp-title { font-size:12px; font-weight:700; color:#334155; margin:8px 0 4px; }
  .cp-list { display:flex; flex-direction:column; gap:6px; }
  .cp-opt { display:flex; align-items:flex-start; gap:8px; padding:7px 9px; border:1px dashed #cbd5e1; border-radius:8px; background:#fff; cursor:pointer; font-size:12px; line-height:1.35; }
  .cp-opt input { margin-top:2px; accent-color:#ef4444; }
  .cp-opt.checked { border-color:#ef4444; background:#fff5f5; }
  .cp-opt.disabled { opacity:.55; cursor:not-allowed; background:#f8fafc; }
  .cp-opt b { color:#b91c1c; } .cp-opt small { display:block; color:#64748b; }
  .cp-opt .cp-code { background:#fef3c7; padding:1px 6px; border-radius:4px; font-weight:700; color:#92400e; margin-right:4px; }
  .cp-opt .cp-why { color:#dc2626; }
  .cp-none { font-size:12px; color:#94a3b8; }
  .cp-msg { font-size:12px; margin-top:4px; }
</style>

<main class="page">
    <h1>Thanh toán</h1>
    <?php foreach ($errors as $er): ?><div class="alert"><?= e($er) ?></div><?php endforeach; ?>
    <div class="checkout">
        <form method="post" class="form" id="checkoutForm">
            <?= shop_csrf_field() ?>
            <h2>Thông tin giao hàng</h2>
            <label>Người nhận <input type="text" name="receiver_name" value="<?= e($f['receiver_name']) ?>" required></label>
            <label>Số điện thoại <input type="tel" name="phone" value="<?= e($f['phone']) ?>" required></label>
            <?php include 'address_fields.php'; ?>
            <label class="radio"><input type="checkbox" name="save_address" value="1" <?= $saveAddr ? 'checked' : '' ?>> Lưu địa chỉ này vào hồ sơ</label>
            <label>Ghi chú <textarea name="note" rows="2" maxlength="255"><?= e($f['note']) ?></textarea></label>

            <h2>Phương thức thanh toán</h2>
            <label class="radio"><input type="radio" name="payment_method" value="cod" <?= $f['payment_method'] === 'cod' ? 'checked' : '' ?>> Thanh toán khi nhận hàng (COD)</label>
            <label class="radio"><input type="radio" name="payment_method" id="payVnpay" value="vnpay" <?= $f['payment_method'] === 'vnpay' ? 'checked' : '' ?>> Thanh toán online qua VNPay (quét mã QR / thẻ ATM / Internet Banking)</label>
            <p class="hint" id="vnpayHint" style="margin:4px 0 12px;"></p>
            <button class="btn-primary" type="submit" id="placeOrder">Đặt hàng</button>
            <p class="hint" id="placeOrderHint" style="margin-top:8px;">Phí vận chuyển được tính tự động theo quãng đường trên bản đồ từ kho của shop tới địa chỉ nhận hàng.</p>
        </form>

        <aside class="box summary">
            <h2>Đơn hàng của bạn</h2>
            <div class="sel-bar">
                <label><input type="checkbox" id="selAll"> Chọn tất cả</label>
                <span id="selCount" style="color:#64748b;"></span>
            </div>
            <div id="shipmap-wrap" style="display:none; margin-bottom:14px;">
                <div id="shipmap" style="height:230px; border-radius:10px; border:1px solid #e2e8f0; z-index:0;"></div>
                <div id="shipmap-legend" style="font-size:12px; color:#64748b; margin-top:6px;"></div>
            </div>
            <?php foreach ($byShop as $sid => $grp): ?>
                <div class="shop-block" data-sid="<?= (int)$sid ?>" data-nobank="<?= isset($noBankAll[$sid]) ? '1' : '0' ?>" style="margin-bottom:14px; padding-bottom:10px; border-bottom:1px dashed #e2e8f0;">
                    <div class="shop-head">
                        <label><input type="checkbox" class="sel-shop" data-sid="<?= (int)$sid ?>"> Cửa hàng: <?= e($grp['name']) ?></label>
                    </div>
                    <?php foreach ($grp['items'] as $it): $cid = (int)$it['cart_id']; $on = in_array($cid, $selIds, true) && !$it['problem']; ?>
                        <div class="sum-line <?= $it['problem'] ? 'is-problem' : '' ?> <?= $on ? '' : 'is-off' ?>" data-cart="<?= $cid ?>" data-pid="<?= (int)$it['product_id'] ?>" data-qty="<?= (int)$it['quantity'] ?>">
                            <span class="sel-box"><input type="checkbox" class="sel-line" name="sel[]" value="<?= $cid ?>" form="checkoutForm" data-sid="<?= (int)$sid ?>" <?= $on ? 'checked' : '' ?> <?= $it['problem'] ? 'disabled' : '' ?> aria-label="Chọn <?= e($it['name']) ?>"></span>
                            <div class="sum-line-main">
                                <div class="sum-row sum-row-img">
                                    <span class="sum-prod"><?= product_thumb($it['image_url'], $it['name'], 'cart-thumb cart-thumb-sm line-thumb') ?><span><?= e($it['name']) ?> × <?= (int)$it['quantity'] ?></span></span>
                                    <span class="line-total"><?= money($it['subtotal']) ?></span>
                                </div>
                                <div class="variant-pick" data-cart="<?= $cid ?>" data-pid="<?= (int)$it['product_id'] ?>"></div>
                                <?php if ($it['problem']): ?><div class="line-problem">⚠ <?= e($it['problem']) ?> — không thể thanh toán sản phẩm này.</div><?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>

                    <div class="shop-empty-note" style="display:none; font-size:12px; color:#94a3b8; margin:8px 0;">Chưa tích chọn sản phẩm nào của shop này.</div>
                    <div class="shop-money">
                        <div class="cp-wrap">
                            <div class="cp-title">🏷 Mã giảm giá sản phẩm</div>
                            <div class="cp-list" id="cp-product-<?= (int)$sid ?>"></div>
                            <div class="cp-title">🚚 Mã giảm phí vận chuyển</div>
                            <div class="cp-list" id="cp-ship-<?= (int)$sid ?>"></div>
                            <div class="cp-msg" id="coupon-msg-<?= (int)$sid ?>"></div>
                        </div>

                        <div class="sum-row" style="font-size:13px; color:#475569; margin-top:6px;"><span>Tạm tính</span><span id="sub-<?= (int)$sid ?>">0 đ</span></div>
                        <div class="sum-row" style="font-size:13px; color:#16a34a;"><span>Giảm giá</span><span id="disc-<?= (int)$sid ?>">- 0 đ</span></div>
                        <div class="sum-row" style="font-size:13px; color:#475569;"><span>Phí vận chuyển <small id="km-<?= (int)$sid ?>"></small></span><span id="ship-<?= (int)$sid ?>">Chọn địa chỉ để tính</span></div>
                        <div class="sum-row" style="font-size:13px; color:#16a34a;"><span>Giảm phí vận chuyển</span><span id="sdisc-<?= (int)$sid ?>">- 0 đ</span></div>
                        <div class="sum-row" style="font-size:14px; font-weight:700;"><span>Thành tiền shop</span><span id="shoptotal-<?= (int)$sid ?>">0 đ</span></div>
                    </div>
                </div>
            <?php endforeach; ?>
            <div class="sum-row" style="font-size:13px;"><span>Tổng tiền hàng</span><span id="sum-sub">0 đ</span></div>
            <div class="sum-row" style="font-size:13px; color:#16a34a;"><span>Tổng giảm giá</span><span id="sum-disc">- 0 đ</span></div>
            <div class="sum-row" style="font-size:13px;"><span>Tổng phí vận chuyển</span><span id="sum-ship">—</span></div>
            <div class="sum-row" style="font-size:13px; color:#16a34a;"><span>Giảm phí vận chuyển</span><span id="sum-sdisc">- 0 đ</span></div>
            <div class="sum-row total"><span>Tổng thanh toán</span><span id="grand">0 đ</span></div>
            <a href="cart.php">← Quay lại giỏ hàng</a>
        </aside>
    </div>
</main>

<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<script>
(function () {
    const INIT = <?= json_encode($initData, $jsonFlags) ?>;
    const form = document.getElementById('checkoutForm');
    const fmt = n => new Intl.NumberFormat('vi-VN').format(Math.round(n)) + ' đ';
    const $ = id => document.getElementById(id);
    const province = $('province');
    const ward = $('ward');
    const street = form.querySelector('input[name="street"]');
    const csrf = form.querySelector('input[name="csrf"]').value;
    const colors = ['#2563eb', '#16a34a', '#d97706', '#9333ea', '#dc2626'];
    const placeBtn = $('placeOrder'), placeHint = $('placeOrderHint');
    const defaultHint = placeHint ? placeHint.textContent : '';
    let map = null, layer = null, timer = null, seq = 0, quoteBusy = false, hintText = defaultHint;

    // ---------- Lựa chọn của khách ----------
    const chosen = {};   // sid -> {product:'', ship:''}  (mã khách đã chọn từ danh sách)
    Object.entries(INIT.coupons || {}).forEach(([sid, c]) => { chosen[sid] = { product: c.product || '', ship: c.ship || '' }; });
    const lastShops = {};   // sid -> dữ liệu shop trong báo giá gần nhất

    const lines = () => Array.from(document.querySelectorAll('.sum-line'));
    const lineBox = el => el.querySelector('.sel-line');
    const isOn = el => { const b = lineBox(el); return !!b && b.checked && !b.disabled; };
    const selectedLines = () => lines().filter(isOn);

    // ---------- Biến thể màu / kích cỡ ----------
    const variantState = {};   // cart_id -> biến thể đang chọn
    function buildVariant(box) {
        const pid = box.dataset.pid, cid = box.dataset.cart;
        const V = (INIT.variantsByProduct || {})[pid] || [];
        if (!V.length) return;
        const qty = parseInt(box.closest('.sum-line').dataset.qty, 10) || 1;
        const colorsList = [...new Set(V.map(v => v.color).filter(c => c !== ''))];
        let cur = V.find(v => v.id === (INIT.variants || {})[cid]) || V.find(v => v.stock >= qty) || V.find(v => v.stock > 0) || V[0];

        const hid = document.createElement('input');
        hid.type = 'hidden'; hid.name = 'variant[' + cid + ']'; hid.setAttribute('form', 'checkoutForm');
        const colorSel = document.createElement('select'), sizeSel = document.createElement('select');
        const note = document.createElement('span'); note.className = 'variant-note';
        const lab = document.createElement('span'); lab.textContent = 'Phân loại:';
        box.append(lab, colorSel, sizeSel, note, hid);

        const sizesFor = c => V.filter(v => v.color === c);
        function fillColor() {
            colorSel.innerHTML = '';
            colorsList.forEach(c => {
                const o = document.createElement('option'); o.value = c;
                const out = sizesFor(c).every(v => v.stock <= 0);
                o.textContent = 'Màu: ' + c + (out ? ' (hết hàng)' : ''); o.disabled = out && c !== cur.color;
                colorSel.appendChild(o);
            });
            colorSel.value = cur.color; colorSel.style.display = colorsList.length ? '' : 'none';
        }
        function fillSize() {
            const list = sizesFor(cur.color), hasSize = list.some(v => v.size !== '');
            sizeSel.innerHTML = '';
            list.forEach(v => {
                const o = document.createElement('option'); o.value = v.id;
                o.textContent = (v.size !== '' ? 'Cỡ: ' + v.size : 'Mặc định') + ' · ' + fmt(v.eff_price) + (v.stock <= 0 ? ' (hết hàng)' : '');
                o.disabled = v.stock <= 0 && v.id !== cur.id;
                sizeSel.appendChild(o);
            });
            sizeSel.value = String(cur.id); sizeSel.style.display = hasSize ? '' : 'none';
        }
        const lineEl = box.closest('.sum-line');
        function sync(userChange) {
            hid.value = cur.id; variantState[cid] = cur;
            // Đổi màu/kích cỡ = đổi sang phân loại khác: cập nhật đơn giá + thành tiền của dòng này
            const tot = lineEl.querySelector('.line-total');
            if (tot) tot.textContent = fmt(cur.eff_price * qty);
            // Đổi màu -> đổi ảnh sản phẩm theo màu đó (nếu người bán đã gán ảnh cho màu)
            const th = lineEl.querySelector('.line-thumb');
            if (th && cur.image && th.tagName === 'IMG') th.src = cur.image;
            lineEl.dataset.unit = cur.eff_price;
            if (cur.stock <= 0) { note.textContent = 'Hết hàng'; note.className = 'variant-note bad'; }
            else if (cur.stock < qty) { note.textContent = 'Chỉ còn ' + cur.stock + ' (bạn cần ' + qty + ')'; note.className = 'variant-note bad'; }
            else { note.textContent = 'Còn ' + cur.stock; note.className = 'variant-note ok'; }
            refreshSubmit();
            if (userChange === true) requestQuote();   // tính lại tạm tính, mã giảm giá, tổng tiền
        }
        colorSel.addEventListener('change', () => {
            const list = sizesFor(colorSel.value);
            cur = list.find(v => v.size === cur.size && v.stock > 0) || list.find(v => v.stock >= qty) || list.find(v => v.stock > 0) || list[0];
            fillColor(); fillSize(); sync(true);
        });
        sizeSel.addEventListener('change', () => { cur = V.find(v => v.id === parseInt(sizeSel.value, 10)) || cur; sync(true); });
        fillColor(); fillSize(); sync();
    }
    const variantProblem = () => selectedLines().some(l => { const v = variantState[l.dataset.cart]; return v && v.stock < (parseInt(l.dataset.qty, 10) || 1); });

    // ---------- Nút đặt hàng ----------
    function refreshSubmit() {
        const n = selectedLines().length;
        let hint = hintText, block = quoteBusy;
        if (n === 0) { block = true; hint = 'Vui lòng tích chọn ít nhất một sản phẩm để thanh toán.'; }
        else if (variantProblem()) { block = true; hint = 'Có phân loại (màu/kích cỡ) không đủ hàng, vui lòng chọn phân loại khác.'; }
        placeBtn.disabled = block;
        if (placeHint) placeHint.textContent = hint;
        $('selCount').textContent = 'Đã chọn ' + n + '/' + lines().filter(l => !lineBox(l).disabled).length + ' sản phẩm';
    }
    function setReady(ok, hint) { quoteBusy = !ok; hintText = hint || ''; refreshSubmit(); }

    // ---------- Ô tích chọn ----------
    function syncChecks() {
        lines().forEach(l => l.classList.toggle('is-off', !isOn(l)));
        document.querySelectorAll('.shop-block').forEach(b => {
            const ls = lines().filter(l => lineBox(l).dataset.sid === b.dataset.sid && !lineBox(l).disabled);
            const sc = b.querySelector('.sel-shop');
            sc.disabled = !ls.length;
            sc.checked = ls.length > 0 && ls.every(isOn);
            sc.indeterminate = ls.some(isOn) && !ls.every(isOn);
        });
        const all = lines().filter(l => !lineBox(l).disabled);
        const sa = $('selAll');
        sa.checked = all.length > 0 && all.every(isOn);
        sa.indeterminate = all.some(isOn) && !all.every(isOn);
        updateVnpay();
        refreshSubmit();
    }
    function updateVnpay() {
        const sids = [...new Set(selectedLines().map(l => lineBox(l).dataset.sid))];
        const missing = sids.filter(s => (INIT.noBank || {})[s]).map(s => INIT.noBank[s]);
        const radio = $('payVnpay'), hint = $('vnpayHint');
        radio.disabled = missing.length > 0;
        if (radio.disabled && radio.checked) form.querySelector('input[name="payment_method"][value="cod"]').checked = true;
        if (missing.length) { hint.style.color = '#dc2626'; hint.textContent = 'Shop ' + missing.join(', ') + ' chưa đăng ký tài khoản nhận tiền nên chưa thanh toán VNPay được, vui lòng chọn COD.'; }
        else if (sids.length > 1) { hint.style.color = '#1e40af'; hint.textContent = 'Các sản phẩm bạn chọn thuộc ' + sids.length + ' cửa hàng: hệ thống tách thành từng đơn riêng (phí ship tính theo từng shop) nhưng bạn chỉ thanh toán một lần qua VNPay.'; }
        else hint.textContent = '';
    }

    // ---------- Mã giảm giá: danh sách để chọn (không gõ mã) ----------
    function renderCouponList(sid, slot, list) {
        const box = $('cp-' + slot + '-' + sid);
        if (!box) return;
        box.innerHTML = '';
        const cur = (chosen[sid] || {})[slot] || '';
        if (!list.length) { const d = document.createElement('div'); d.className = 'cp-none'; d.textContent = slot === 'ship' ? 'Shop chưa có mã giảm phí vận chuyển.' : 'Shop chưa có mã giảm giá sản phẩm.'; box.appendChild(d); return; }
        const name = 'coupon_' + slot + '[' + sid + ']';
        const mk = (code, titleText, sub, usable, why) => {
            const lb = document.createElement('label');
            lb.className = 'cp-opt' + (usable ? '' : ' disabled') + (cur === code ? ' checked' : '');
            const r = document.createElement('input'); r.type = 'radio'; r.name = name; r.value = code; r.disabled = !usable; r.checked = cur === code;
            r.setAttribute('form', 'checkoutForm'); r.dataset.sid = sid; r.dataset.slot = slot;
            const d = document.createElement('div');
            const t = document.createElement('div');
            if (code) { const c = document.createElement('span'); c.className = 'cp-code'; c.textContent = code; t.appendChild(c); }
            const b = document.createElement('b'); b.textContent = titleText; t.appendChild(b); d.appendChild(t);
            if (sub) { const s = document.createElement('small'); s.textContent = sub; d.appendChild(s); }
            if (why) { const w = document.createElement('small'); w.className = 'cp-why'; w.textContent = why; d.appendChild(w); }
            lb.append(r, d); box.appendChild(lb);
        };
        mk('', 'Không dùng mã', '', true, '');
        list.forEach(c => mk(c.code, c.label, (c.title ? c.title + ' · ' : '') + c.detail, c.usable, c.usable ? '' : c.reason));
        if (cur && !list.some(c => c.code === cur)) chosen[sid][slot] = '';
    }
    function renderCoupons(sid, s) {
        chosen[sid] = chosen[sid] || { product: '', ship: '' };
        renderCouponList(sid, 'product', s.product_coupons || []);
        renderCouponList(sid, 'ship', s.ship_coupons || []);
    }
    function setMsg(sid, parts) {
        const el = $('coupon-msg-' + sid); if (!el) return;
        el.innerHTML = '';
        parts.forEach(p => { if (!p.text) return; const d = document.createElement('div'); d.textContent = p.text; d.style.color = p.ok ? '#16a34a' : '#dc2626'; el.appendChild(d); });
    }

    // ---------- Bản đồ phí ship ----------
    async function drawRoute(o, d, color) {
        try {
            const r = await fetch('https://router.project-osrm.org/route/v1/driving/' + o.lng + ',' + o.lat + ';' + d.lng + ',' + d.lat + '?overview=full&geometries=geojson');
            const j = await r.json();
            if (j.code === 'Ok') { L.geoJSON(j.routes[0].geometry, { style: { color: color, weight: 4, opacity: .85 } }).addTo(layer); return; }
        } catch (e) {}
        L.polyline([[o.lat, o.lng], [d.lat, d.lng]], { color: color, weight: 3, dashArray: '6 6' }).addTo(layer);
    }
    async function showMap(data) {
        const wrap = $('shipmap-wrap');
        const shops = Object.values(data.shops).filter(s => s.origin);
        if (!data.dest || !shops.length) { wrap.style.display = 'none'; return; }
        wrap.style.display = 'block';
        if (!map) { map = L.map('shipmap', { scrollWheelZoom: false }); L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { attribution: '© OpenStreetMap' }).addTo(map); }
        if (layer) layer.remove();
        layer = L.layerGroup().addTo(map);
        const pts = [[data.dest.lat, data.dest.lng]];
        L.marker([data.dest.lat, data.dest.lng]).addTo(layer).bindPopup('<b>Địa chỉ nhận hàng</b>').openPopup();
        const legend = [];
        const esc = t => String(t).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
        shops.forEach((s, i) => {
            pts.push([s.origin.lat, s.origin.lng]);
            L.circleMarker([s.origin.lat, s.origin.lng], { radius: 8, color: colors[i % colors.length], fillOpacity: .9 }).addTo(layer)
                .bindPopup('<b>' + esc(s.shop_name) + '</b><br>' + esc(s.origin.province));
            drawRoute(s.origin, data.dest, colors[i % colors.length]);
            legend.push('<span style="color:' + colors[i % colors.length] + '">●</span> ' + esc(s.shop_name) + ' (' + esc(s.origin.province) + ')' + (s.km ? ' · ' + s.km + ' km' : ''));
        });
        $('shipmap-legend').innerHTML = legend.join('<br>');
        map.fitBounds(pts, { padding: [30, 30], maxZoom: 14 });
        setTimeout(() => map.invalidateSize(), 50);
    }

    // ---------- Áp dụng báo giá lên giao diện ----------
    function applyQuote(data) {
        document.querySelectorAll('.shop-block').forEach(b => {
            const sid = b.dataset.sid, s = data.shops[sid];
            const empty = !s;
            b.classList.toggle('shop-empty', empty);
            b.querySelector('.shop-empty-note').style.display = empty ? '' : 'none';
            b.querySelector('.shop-money').style.display = empty ? 'none' : '';
            if (empty) return;
            lastShops[sid] = s;
            chosen[sid] = chosen[sid] || { product: '', ship: '' };
            const msgs = [];
            // Mã đã chọn nhưng không còn đủ điều kiện -> tự bỏ chọn, báo cho khách
            if (s.coupon_error) { msgs.push({ text: s.coupon_error + ' (đã bỏ chọn mã)', ok: false }); chosen[sid].product = ''; }
            else if (s.coupon_code) msgs.push({ text: 'Đã áp dụng ' + s.coupon_code + ': - ' + fmt(s.discount), ok: true });
            if (s.ship_coupon_error) { msgs.push({ text: s.ship_coupon_error + ' (đã bỏ chọn mã)', ok: false }); chosen[sid].ship = ''; }
            else if (s.ship_coupon_code) msgs.push({ text: data.dest ? 'Đã áp dụng ' + s.ship_coupon_code + ': giảm ' + fmt(s.ship_discount) + ' phí vận chuyển' : 'Đã chọn ' + s.ship_coupon_code + ' — sẽ trừ vào phí ship khi có địa chỉ giao hàng', ok: true });
            renderCoupons(sid, s);
            setMsg(sid, msgs);

            $('sub-' + sid).textContent = fmt(s.subtotal);
            $('disc-' + sid).textContent = '- ' + fmt(s.discount);
            $('sdisc-' + sid).textContent = '- ' + fmt(s.ship_discount);
            $('shoptotal-' + sid).textContent = fmt(s.total);
            const shipEl = $('ship-' + sid), kmEl = $('km-' + sid);
            if (data.dest) {
                shipEl.textContent = s.ship_fee_raw === 0 ? 'Miễn phí' : fmt(s.ship_fee_raw);
                kmEl.textContent = s.km ? '(' + s.km + ' km' + (s.source === 'estimate' ? ', ước tính' : '') + ')' : '(phí mặc định)';
            } else { shipEl.textContent = 'Chọn địa chỉ để tính'; kmEl.textContent = ''; }
        });
        $('sum-sub').textContent = fmt(data.subtotal);
        $('sum-disc').textContent = '- ' + fmt(data.discount_total);
        $('sum-sdisc').textContent = '- ' + fmt(data.ship_discount_total);
        $('sum-ship').textContent = data.dest ? ((data.ship_total + data.ship_discount_total) === 0 ? 'Miễn phí' : fmt(data.ship_total + data.ship_discount_total)) : '—';
        $('grand').textContent = fmt(data.grand);
        showMap(data);
    }

    async function requestQuote() {
        const my = ++seq;
        const fd = new FormData(form);
        fd.set('csrf', csrf);
        setReady(false, 'Đang tính phí vận chuyển...');
        setTimeout(() => { if (my === seq && quoteBusy) setReady(true, 'Phí vận chuyển sẽ được tính chính xác khi bạn đặt hàng.'); }, 20000);
        if (province.value && ward.value && selectedLines().length) {
            document.querySelectorAll('.shop-block:not(.shop-empty) [id^="ship-"]').forEach(el => { el.textContent = 'Đang tính...'; });
            $('sum-ship').textContent = 'Đang tính...';
        }
        const fail = () => {
            document.querySelectorAll('.shop-block [id^="ship-"]').forEach(el => el.textContent = 'Tính khi đặt hàng');
            $('sum-ship').textContent = 'Tính khi đặt hàng';
        };
        try {
            const res = await fetch('checkout_quote.php', { method: 'POST', body: fd });
            const data = await res.json();
            if (my !== seq) return;
            if (!data.ok) { setReady(true, 'Chưa tính được phí vận chuyển' + (data.detail ? ' (' + data.detail + ')' : '') + '. Phí sẽ được tính khi bạn đặt hàng.'); fail(); return; }
            applyQuote(data);
            if (data.dest) setReady(true, defaultHint);
            else setReady(true, province.value && ward.value && selectedLines().length ? 'Chưa xác định được địa chỉ trên bản đồ, vui lòng kiểm tra lại số nhà, tên đường.' : defaultHint);
        } catch (e) { if (my !== seq) return; setReady(true, 'Chưa tính được phí vận chuyển lúc này. Phí sẽ được tính khi bạn đặt hàng.'); fail(); }
    }
    const later = () => { clearTimeout(timer); timer = setTimeout(requestQuote, 600); };

    // ---------- Sự kiện ----------
    document.querySelectorAll('.variant-pick').forEach(buildVariant);

    document.querySelectorAll('.sel-line').forEach(c => c.addEventListener('change', () => { syncChecks(); requestQuote(); }));
    document.querySelectorAll('.sel-shop').forEach(c => c.addEventListener('change', () => {
        lines().filter(l => lineBox(l).dataset.sid === c.dataset.sid && !lineBox(l).disabled).forEach(l => { lineBox(l).checked = c.checked; });
        syncChecks(); requestQuote();
    }));
    $('selAll').addEventListener('change', e => {
        lines().filter(l => !lineBox(l).disabled).forEach(l => { lineBox(l).checked = e.target.checked; });
        syncChecks(); requestQuote();
    });
    // Chọn / bỏ chọn mã giảm giá từ danh sách
    document.querySelector('.summary').addEventListener('change', e => {
        const r = e.target;
        if (!r.matches || !r.matches('.cp-opt input')) return;
        chosen[r.dataset.sid] = chosen[r.dataset.sid] || { product: '', ship: '' };
        chosen[r.dataset.sid][r.dataset.slot] = r.value;
        r.closest('.cp-list').querySelectorAll('.cp-opt').forEach(o => o.classList.toggle('checked', o.querySelector('input').checked));
        requestQuote();
    });

    province.addEventListener('change', later);
    ward.addEventListener('change', requestQuote);
    street.addEventListener('input', later);

    // Chặn gửi form khi chưa tích sản phẩm / phân loại thiếu hàng (server vẫn kiểm tra lại)
    form.addEventListener('submit', e => { if (!selectedLines().length || variantProblem()) e.preventDefault(); });

    // Khởi tạo
    applyQuote(INIT.quote);
    syncChecks();
    if (province.value && ward.value) requestQuote();
})();
</script>
<?php include 'footer.php';
