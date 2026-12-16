<?php
require 'functions.php';
$me = require_login();
$items = get_cart($me['id']);
$vmap = checkout_prepare_variants($pdo, $items, []);   // giá + ảnh theo phân loại khách đã chọn khi thêm vào giỏ
$total = 0; $hasProblem = false;
foreach ($items as $it) { $total += $it['subtotal']; if ($it['problem']) $hasProblem = true; }

$pageTitle = 'Giỏ hàng';
include 'header.php';
?>
<style>
    .variant-change { display:flex; flex-wrap:wrap; align-items:center; gap:6px; margin:6px 0 2px; font-size:12px; color:#475569; }
    .variant-change select { height:30px; padding:0 8px; font-size:13px; border:1px solid #d1d5db; border-radius:6px; background:#fff; width:auto; min-width:90px; }
</style>
<main class="page">
    <h1>Giỏ hàng của bạn</h1>
    <?php if (!$items): ?>
        <p class="empty">Giỏ hàng đang trống. <a href="index.php#san-pham">Tiếp tục mua sắm</a></p>
    <?php else: ?>
    <?php if ($hasProblem): ?><div class="alert">Một số sản phẩm trong giỏ có vấn đề. Vui lòng điều chỉnh hoặc xóa trước khi thanh toán.</div><?php endif; ?>
    <div class="table-wrap">
    <table class="table">
        <thead><tr><th>Sản phẩm</th><th>Đơn giá</th><th>Số lượng</th><th>Thành tiền</th><th></th></tr></thead>
               <tbody>
        <?php 
        $currentSeller = null;
        foreach ($items as $it): 
            if ($currentSeller !== $it['seller_id']):
                $currentSeller = $it['seller_id'];
        ?>
            <tr style="background:#f8fafc;">
                <td colspan="5">
                    <strong>Cửa hàng: <a href="shop.php?id=<?= (int)$it['seller_id'] ?>"><?= e($it['shop_name'] ?: 'Cửa hàng #' . $it['seller_id']) ?></a></strong>
                </td>
            </tr>
        <?php endif; ?>
            <tr class="<?= $it['problem'] ? 'row-problem' : '' ?>">
                <td>
                    <div class="cart-prod">
                        <a href="product.php?id=<?= $it['product_id'] ?>" class="cart-thumb-link"><?= product_thumb($it['image_url'], $it['name']) ?></a>
                        <div class="cart-prod-info">
                            <a href="product.php?id=<?= $it['product_id'] ?>"><strong><?= e($it['name']) ?></strong></a>
                            <?php $pvs = $vmap[(int)$it['product_id']] ?? []; if ($pvs && !empty($it['variant'])): ?>
                                <form method="post" action="cart_action.php" class="variant-change" data-variants="<?= e(json_encode(array_map(fn($v) => ['id' => $v['id'], 'color' => $v['color'], 'size' => $v['size'], 'stock' => $v['stock'], 'price' => $v['eff_price']], $pvs), JSON_UNESCAPED_UNICODE)) ?>" data-cur="<?= (int)$it['variant']['id'] ?>">
                                    <?= shop_csrf_field() ?>
                                    <input type="hidden" name="action" value="change_variant">
                                    <input type="hidden" name="product_id" value="<?= (int)$it['product_id'] ?>">
                                    <input type="hidden" name="image_id" value="<?= (int)$it['image_id'] ?>">
                                    <input type="hidden" name="variant_id" value="<?= (int)$it['variant_id'] ?>">
                                    <input type="hidden" name="new_variant_id" value="<?= (int)$it['variant']['id'] ?>">
                                    <input type="hidden" name="back" value="cart.php">
                                    <span class="vc-label">Phân loại:</span>
                                    <select class="vc-color" aria-label="Màu"></select>
                                    <select class="vc-size" aria-label="Kích cỡ"></select>
                                </form>
                            <?php endif; ?>
                            <?php if ($it['problem']): ?><div class="bad">⚠ <?= e($it['problem']) ?></div>
                            <?php elseif (!empty($it['variant_warn'])): ?><div class="bad">⚠ <?= e($it['variant_warn']) ?></div><?php endif; ?>
                        </div>
                    </div>
                </td>
                <td><?= money($it['price']) ?></td>
                <td>
                    <form method="post" action="cart_action.php" class="inline">
                        <?= shop_csrf_field() ?>
                        <input type="hidden" name="action" value="update">
                        <input type="hidden" name="product_id" value="<?= $it['product_id'] ?>">
                        <input type="hidden" name="image_id" value="<?= (int)$it['image_id'] ?>">
                        <input type="hidden" name="variant_id" value="<?= (int)$it['variant_id'] ?>">
                        <input type="hidden" name="back" value="cart.php">
                        <input type="number" name="qty" value="<?= (int)$it['quantity'] ?>" min="1" max="<?= max(1, !empty($it['variant']) ? (int)$it['variant']['stock'] : (int)$it['stock']) ?>">
                        <button class="btn-small" type="submit">Cập nhật</button>
                    </form>
                </td>
                <td><strong><?= money($it['subtotal']) ?></strong></td>
                <td>
                    <form method="post" action="cart_action.php" class="inline">
                        <?= shop_csrf_field() ?>
                        <input type="hidden" name="action" value="remove">
                        <input type="hidden" name="product_id" value="<?= $it['product_id'] ?>">
                        <input type="hidden" name="image_id" value="<?= (int)$it['image_id'] ?>">
                        <input type="hidden" name="variant_id" value="<?= (int)$it['variant_id'] ?>">
                        <input type="hidden" name="back" value="cart.php">
                        <button class="btn-small danger" type="submit">Xóa</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <div class="cart-total">
        <p>Tổng cộng: <strong class="big-price"><?= money($total) ?></strong></p>
        <a class="btn-primary" href="index.php#san-pham">← Tiếp tục mua sắm</a>
        <?php if ($hasProblem): ?>
            <button class="btn-primary" disabled>Thanh toán</button>
        <?php else: ?>
            <a class="btn-primary" href="checkout.php">Thanh toán →</a>
        <?php endif; ?>
    </div>
    <?php endif; ?>
</main>
<script>
// Đổi màu / kích cỡ ngay trong giỏ hàng: chọn xong tự gửi form, ảnh + giá đổi theo phân loại mới
document.querySelectorAll('form.variant-change').forEach(function (f) {
    var V = JSON.parse(f.dataset.variants || '[]'), cur = V.find(function (v) { return v.id === parseInt(f.dataset.cur, 10); }) || V[0];
    var cs = f.querySelector('.vc-color'), ss = f.querySelector('.vc-size'), hid = f.querySelector('[name=new_variant_id]');
    var fmt = function (n) { return new Intl.NumberFormat('vi-VN').format(Math.round(n)) + ' đ'; };
    var colors = V.map(function (v) { return v.color; }).filter(function (c, i, a) { return c !== '' && a.indexOf(c) === i; });
    function fill() {
        cs.innerHTML = '';
        colors.forEach(function (c) {
            var o = document.createElement('option'); o.value = c;
            var out = V.filter(function (v) { return v.color === c; }).every(function (v) { return v.stock <= 0; });
            o.textContent = 'Màu: ' + c + (out ? ' (hết hàng)' : ''); o.disabled = out && c !== cur.color; cs.appendChild(o);
        });
        cs.value = cur.color; cs.style.display = colors.length ? '' : 'none';
        var list = V.filter(function (v) { return v.color === cur.color; }), hasSize = list.some(function (v) { return v.size !== ''; });
        ss.innerHTML = '';
        list.forEach(function (v) {
            var o = document.createElement('option'); o.value = v.id;
            o.textContent = (v.size !== '' ? 'Cỡ: ' + v.size : 'Mặc định') + ' · ' + fmt(v.price) + (v.stock <= 0 ? ' (hết hàng)' : '');
            o.disabled = v.stock <= 0 && v.id !== cur.id; ss.appendChild(o);
        });
        ss.value = String(cur.id); ss.style.display = hasSize || !colors.length ? '' : 'none';
    }
    cs.addEventListener('change', function () {
        var list = V.filter(function (v) { return v.color === cs.value; });
        var next = list.find(function (v) { return v.size === cur.size && v.stock > 0; }) || list.find(function (v) { return v.stock > 0; }) || list[0];
        hid.value = next.id; f.submit();
    });
    ss.addEventListener('change', function () { hid.value = ss.value; f.submit(); });
    fill();
});
</script>
<?php include 'footer.php';
