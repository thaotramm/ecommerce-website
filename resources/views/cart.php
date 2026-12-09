<?php
require 'functions.php';
$me = require_login();
$items = get_cart($me['id']);
$total = 0; $hasProblem = false;
foreach ($items as $it) { $total += $it['subtotal']; if ($it['problem']) $hasProblem = true; }

$pageTitle = 'Giỏ hàng';
include 'header.php';
?>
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
                            <?php if ($it['problem']): ?><div class="bad">⚠ <?= e($it['problem']) ?></div><?php endif; ?>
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
                        <input type="hidden" name="back" value="cart.php">
                        <input type="number" name="qty" value="<?= (int)$it['quantity'] ?>" min="1" max="<?= max(1, (int)$it['stock']) ?>">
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
<?php include 'footer.php';
