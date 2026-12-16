<?php
require 'functions.php';
$id = (int)($_GET['id'] ?? 0);

$sql = "SELECT p.*, c.name AS category_name,
          COALESCE((SELECT SUM(oi.quantity) FROM order_items oi JOIN orders o ON o.id = oi.order_id
                    WHERE oi.product_id = p.id AND o.status <> 'cancelled'), 0) AS sold,
          (SELECT ROUND(AVG(r.rating),1) FROM reviews r WHERE r.product_id = p.id) AS avg_rating,
          (SELECT COUNT(*) FROM reviews r WHERE r.product_id = p.id) AS review_count
        FROM products p LEFT JOIN categories c ON c.id = p.category_id
        WHERE p.id = ? AND p.status = 'active'
          AND p.user_id IN (SELECT id FROM users_new WHERE status = 'active' AND shop_status = 'approved')";
$st = $pdo->prepare($sql);
$st->execute([$id]);
$p = $st->fetch();

if (!$p) {
    http_response_code(404);
    $pageTitle = 'Không tìm thấy sản phẩm';
    include 'header.php';
    echo '<main class="page"><p class="empty">Sản phẩm không tồn tại hoặc đã ngừng bán. <a href="index.php">Về trang chủ</a></p></main>';
    include 'footer.php';
    exit;
}

$me = current_customer();
$seller = get_seller_profile($pdo, (int)($p['user_id'] ?? 0));
$sellerStats = $seller ? get_seller_stats($pdo, (int)$seller['id']) : null;

// --- LẤY DANH SÁCH ẢNH SẢN PHẨM ---
$stImg = $pdo->prepare("SELECT id, image_path, color FROM product_images WHERE product_id = ? ORDER BY is_primary DESC, sort_order ASC, id ASC");
$stImg->execute([$id]);
$imgRows = $stImg->fetchAll();

// Ảnh cũ lưu trong cột products.image (chưa có id trong product_images) -> image_id = 0
if (empty($imgRows) && !empty($p['image'])) {
    $imgRows[] = ['id' => 0, 'image_path' => $p['image']];
}

$productImages = array_map(fn($r) => resolve_product_image_url($r['image_path']), $imgRows);
$productImageIds = array_map(fn($r) => (int)$r['id'], $imgRows);
$productImageColors = array_map(fn($r) => (string)($r['color'] ?? ''), $imgRows);   // màu gắn với từng ảnh (người bán chọn)
// ----------------------------------


// ---- Gửi / sửa đánh giá ----
// ---- Gửi / sửa / xóa đánh giá ----
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $me = require_login();
    $action = $_POST['review_action'] ?? 'save';

    // 1. KIỂM TRA LỆNH XÓA TRƯỚC TIÊN
    if ($action === 'delete') {
        $stDel = $pdo->prepare('DELETE FROM reviews WHERE product_id = ? AND customer_id = ?');
        $stDel->execute([$id, $me['id']]);
        if ($stDel->rowCount() > 0) {
            flash('success', 'Đã xóa đánh giá của bạn.');
        } else {
            flash('error', 'Không tìm thấy đánh giá hoặc bạn không có quyền xóa.');
        }
        shop_redirect('product.php?id=' . $id . '#danh-gia');
    }

    // 2. SAU ĐÓ MỚI XỬ LÝ THÊM / SỬA ĐÁNH GIÁ
    $rating  = (int)($_POST['rating'] ?? 0);
    $comment = trim($_POST['comment'] ?? '');
    if (!has_purchased($me['id'], $id)) {
        flash('error', 'Bạn chỉ có thể đánh giá sản phẩm sau khi đã mua và nhận hàng.');
    } elseif ($rating < 1 || $rating > 5) {
        flash('error', 'Vui lòng chọn số sao từ 1 đến 5.');
    } elseif (mb_strlen($comment) > 1000) {
        flash('error', 'Nội dung đánh giá tối đa 1000 ký tự.');
    } else {
        $pdo->prepare('INSERT INTO reviews (product_id, customer_id, rating, comment) VALUES (?,?,?,?)
                       ON DUPLICATE KEY UPDATE rating = VALUES(rating), comment = VALUES(comment), created_at = NOW()')
            ->execute([$id, $me['id'], $rating, $comment]);
        notify($me['id'], 'Cảm ơn bạn đã đánh giá "' . $p['name'] . '".', 'product.php?id=' . $id . '#danh-gia');
        flash('success', 'Đã lưu đánh giá của bạn.');
    }
    shop_redirect('product.php?id=' . $id . '#danh-gia');
}


ensure_avatar_column($pdo, 'customers');
$st = $pdo->prepare('SELECT r.*, c.full_name, c.avatar AS customer_avatar FROM reviews r JOIN customers c ON c.id = r.customer_id
                     WHERE r.product_id = ? ORDER BY r.created_at DESC');
$st->execute([$id]);
$reviews = $st->fetchAll();

$myReview = null; $canReview = false;
if ($me) {
    $canReview = has_purchased($me['id'], $id);
    foreach ($reviews as $r) if ($r['customer_id'] == $me['id']) $myReview = $r;
}

$pageTitle = $p['name'];
include 'header.php';
?>

<style>
    .detail-image-box {
        display: flex;
        flex-direction: column;
        gap: 12px;
    }
    .detail-image {
        width: 100%;
        height: 380px !important;
        background: #ffffff !important;
        border: 1px solid #f1f5f9;
        border-radius: 10px;
        padding: 20px !important;
        display: flex !important;
        align-items: center;
        justify-content: center;
        overflow: hidden;
    }
    .detail-image img {
        max-width: 100% !important;
        max-height: 100% !important;
        width: auto !important;
        height: auto !important;
        object-fit: contain !important;
        transition: opacity 0.2s ease;
    }
    .detail-thumbs {
        display: flex;
        gap: 10px;
        flex-wrap: wrap;
    }
    .thumb-item {
        width: 64px;
        height: 64px;
        padding: 4px;
        object-fit: contain;
        background: #fff;
        border: 2px solid #e2e8f0;
        border-radius: 8px;
        cursor: pointer;
        transition: border-color 0.2s;
    }
    .thumb-item.active, .thumb-item:hover {
        border-color: #ef4444;
    }
    .detail-image img#mainProductImg { cursor: zoom-in; }
    .zoom-hint { font-size: 12px; color: #94a3b8; margin: -4px 0 0; }
    .variant-note { margin: 10px 0 0; font-size: 14px; color: #475569; }
    .variant-note strong { color: #ef4444; }

    /* ---- Xem ảnh lớn (lightbox) ---- */
    .lb { position: fixed; inset: 0; z-index: 9999; display: none; align-items: center; justify-content: center;
          background: rgba(15, 23, 42, .88); }
    .lb.open { display: flex; }
    .lb-stage { max-width: 92vw; max-height: 86vh; display: flex; align-items: center; justify-content: center; }
    .lb-stage img { max-width: 92vw; max-height: 86vh; object-fit: contain; background: #fff; border-radius: 10px; box-shadow: 0 10px 40px rgba(0,0,0,.4); }
    .lb button { position: absolute; border: 0; cursor: pointer; color: #fff; background: rgba(255,255,255,.16);
                 width: 46px; height: 46px; border-radius: 50%; font-size: 24px; line-height: 1; transition: background .2s; }
    .lb button:hover { background: rgba(255,255,255,.3); }
    .lb-close { top: 18px; right: 22px; }
    .lb-prev { left: 22px; top: 50%; transform: translateY(-50%); }
    .lb-next { right: 22px; top: 50%; transform: translateY(-50%); }
    .lb-count { position: absolute; bottom: 18px; left: 50%; transform: translateX(-50%); color: #fff; font-size: 14px;
                background: rgba(0,0,0,.35); padding: 4px 12px; border-radius: 20px; }

      .btn-delete-review {
        background: transparent;
        border: 1px solid #fca5a5;
        color: #ef4444;
        padding: 3px 10px;
        border-radius: 6px;
        font-size: 13px;
        cursor: pointer;
        transition: all 0.2s;
    }
    .btn-delete-review:hover {
        background: #fef2f2;
        border-color: #ef4444;
    }
        .review-top {
        display: flex;
        justify-content: space-between;
        align-items: center;
        gap: 10px;
    }

</style>

<script>
    const IMG_SRCS = <?= json_encode(array_values($productImages), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?>;
    const IMG_IDS  = <?= json_encode(array_values($productImageIds)) ?>;
    const IMG_COLORS = <?= json_encode(array_values($productImageColors), JSON_UNESCAPED_UNICODE) ?>;
    let curImg = 0;

    // Chọn ảnh/màu: đổi ảnh chính + ghi nhớ ảnh đã chọn để gửi kèm khi "Thêm vào giỏ"
    function selectImg(i, fromColor) {
        if (!IMG_SRCS.length) return;
        curImg = (i + IMG_SRCS.length) % IMG_SRCS.length;
        const mainImg = document.getElementById('mainProductImg');
        if (mainImg) mainImg.src = IMG_SRCS[curImg];
        document.querySelectorAll('.thumb-item').forEach((t, k) => t.classList.toggle('active', k === curImg));
        const hid = document.getElementById('selectedImageId');
        if (hid) hid.value = IMG_IDS[curImg] || 0;
        const note = document.getElementById('variantNo');
        if (note) note.textContent = (curImg + 1) + '/' + IMG_SRCS.length;
        const lbImg = document.getElementById('lbImg'), lbCnt = document.getElementById('lbCount');
        if (lbImg) lbImg.src = IMG_SRCS[curImg];
        if (lbCnt) lbCnt.textContent = (curImg + 1) + ' / ' + IMG_SRCS.length;
        // Khách bấm vào ảnh của 1 màu -> tự chọn màu đó (không lặp lại khi chính việc chọn màu đổi ảnh)
        if (!fromColor && typeof window.onImageChosen === 'function') window.onImageChosen(curImg);
    }
    function changeDetailImg(el, src, i) { selectImg(i); }

    function openLightbox() {
        if (!IMG_SRCS.length) return;
        document.getElementById('lb').classList.add('open');
        document.body.style.overflow = 'hidden';
        selectImg(curImg);
    }
    function closeLightbox() {
        document.getElementById('lb').classList.remove('open');
        document.body.style.overflow = '';
    }
    document.addEventListener('keydown', function (ev) {
        const lb = document.getElementById('lb');
        if (!lb || !lb.classList.contains('open')) return;
        if (ev.key === 'Escape') closeLightbox();
        else if (ev.key === 'ArrowLeft') selectImg(curImg - 1);
        else if (ev.key === 'ArrowRight') selectImg(curImg + 1);
    });
</script>


<main class="page">
    <p class="breadcrumb"><a href="index.php">Trang chủ</a> › <a href="index.php?category=<?= (int)$p['category_id'] ?>#san-pham"><?= e($p['category_name'] ?? 'Sản phẩm') ?></a> › <?= e($p['name']) ?></p>

    <div class="detail">
<div class="detail-image-box">
    <div class="detail-image">
        <?php if (!empty($productImages)): ?>
            <img id="mainProductImg" src="<?= e($productImages[0]) ?>" alt="<?= e($p['name']) ?>" title="Bấm để xem ảnh lớn" onclick="openLightbox()">
        <?php else: ?>
            Chưa có ảnh
        <?php endif; ?>
    </div>

    <?php if (count($productImages) > 1): ?>
    <div class="detail-thumbs">
        <?php foreach ($productImages as $idx => $src): ?>
            <img src="<?= e($src) ?>" 
                 alt="<?= e($p['name']) ?>" 
                 class="thumb-item <?= $idx === 0 ? 'active' : '' ?>"
                 onclick="selectImg(<?= (int)$idx ?>)">
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <?php if (!empty($productImages)): ?>
        <p class="zoom-hint">🔍 Bấm vào ảnh để xem lớn<?= count($productImages) > 1 ? ' · chọn ảnh/màu bên dưới rồi thêm vào giỏ' : '' ?></p>
    <?php endif; ?>
</div>

<?php if (!empty($productImages)): ?>
<div class="lb" id="lb" onclick="if (event.target === this || event.target.classList.contains('lb-stage')) closeLightbox()" role="dialog" aria-modal="true" aria-label="Xem ảnh sản phẩm">
    <button type="button" class="lb-close" onclick="closeLightbox()" aria-label="Đóng">×</button>
    <?php if (count($productImages) > 1): ?>
        <button type="button" class="lb-prev" onclick="selectImg(curImg - 1)" aria-label="Ảnh trước">‹</button>
        <button type="button" class="lb-next" onclick="selectImg(curImg + 1)" aria-label="Ảnh sau">›</button>
    <?php endif; ?>
    <div class="lb-stage"><img id="lbImg" src="<?= e($productImages[0]) ?>" alt="<?= e($p['name']) ?>"></div>
    <div class="lb-count" id="lbCount">1 / <?= count($productImages) ?></div>
</div>
<?php endif; ?>
        <div class="detail-info">
            <h1><?= e($p['name']) ?></h1>
            <p class="product-meta big">
                <span class="star"><?= $p['review_count'] ? stars($p['avg_rating']) . ' ' . $p['avg_rating'] . ' (' . $p['review_count'] . ' đánh giá)' : 'Chưa có đánh giá' ?></span>
                <span>Đã bán <?= (int)$p['sold'] ?></span>
            </p>
            <?php
            // Phân loại màu/kích cỡ (nếu người bán có tạo): hiển thị khoảng giá + các lựa chọn
            $pvList = get_product_variants($pdo, [(int)$p['id']])[(int)$p['id']] ?? [];
            $pvBase = (!empty($p['sale_price']) && $p['sale_price'] > 0 && $p['sale_price'] < $p['price']) ? (float)$p['sale_price'] : (float)$p['price'];
            $pvPrices = array_map(fn($v) => $v['price'] ?? $pvBase, $pvList);
            ?>
            <?php if ($pvList && min($pvPrices) !== max($pvPrices)): ?>
                <p class="detail-price" id="detailPrice"><?= money(min($pvPrices)) ?> – <?= money(max($pvPrices)) ?></p>
            <?php else: ?>
                <p class="detail-price" id="detailPrice"><?= $pvList ? money($pvPrices[0]) : money($p['price']) ?></p>
            <?php endif; ?>
            <?php if ($pvList):
                $pvColors = array_values(array_unique(array_filter(array_column($pvList, 'color'), fn($c) => $c !== '')));
                $pvSizes  = array_values(array_unique(array_filter(array_column($pvList, 'size'),  fn($c) => $c !== '')));
            ?>
                <style>
                    .vopt { margin:12px 0 4px; }
                    .vopt-label { font-size:14px; color:#475569; margin-bottom:6px; }
                    .vopt-label strong { color:#ef4444; }
                    .vopt-list { display:flex; flex-wrap:wrap; gap:8px; }
                    .vchip { min-width:44px; padding:7px 14px; border:1.5px solid #e2e8f0; border-radius:8px; background:#fff; color:#1e293b; font-size:14px; cursor:pointer; transition:all .15s; font-family:inherit; display:inline-flex; align-items:center; gap:6px; }
                    .vchip:hover:not(:disabled) { border-color:#ef4444; }
                    .vchip.active { border-color:#ef4444; background:#fff5f5; color:#ef4444; font-weight:700; }
                    .vchip:disabled { opacity:.4; cursor:not-allowed; text-decoration:line-through; background:#f8fafc; }
                    .vchip img { width:26px; height:26px; object-fit:contain; border-radius:4px; background:#fff; }
                    .pick-hint { font-size:13px; color:#dc2626; margin:8px 0 0; min-height:18px; }
                    #addBtn:disabled { opacity:.5; cursor:not-allowed; }
                </style>
                <div class="variant-pick-box">
                    <?php if ($pvColors): ?>
                    <div class="vopt">
                        <div class="vopt-label">Màu: <strong id="selColorText">Chưa chọn</strong></div>
                        <div class="vopt-list" id="colorList"></div>
                    </div>
                    <?php endif; ?>
                    <?php if ($pvSizes): ?>
                    <div class="vopt">
                        <div class="vopt-label">Kích cỡ: <strong id="selSizeText">Chưa chọn</strong> <small>(giá có thể khác nhau theo kích cỡ)</small></div>
                        <div class="vopt-list" id="sizeList"></div>
                    </div>
                    <?php endif; ?>
                    <p class="pick-hint" id="pickHint"></p>
                </div>
            <?php endif; ?>
            <?php $productCoupons = get_product_coupons($pdo, (int)$p['user_id'], (int)$p['id']); ?>
            <?php if ($productCoupons): ?>
            <div class="coupon-box" style="margin:10px 0 14px; padding:12px 14px; background:#fff5f5; border:1px solid #fecaca; border-radius:10px;">
                <div style="font-weight:700; color:#b91c1c; margin-bottom:8px;">🏷 Mã giảm giá của shop</div>
                <div style="display:flex; flex-wrap:wrap; gap:10px;">
                <?php foreach ($productCoupons as $cp): ?>
                    <div style="border:1px dashed #ef4444; background:#fff; border-radius:8px; padding:8px 12px; min-width:190px;">
                        <div style="font-weight:700; color:#dc2626;"><?= e(coupon_discount_label($cp)) ?></div>
                        <div style="font-size:12px; color:#64748b;">
                            <?= $cp['min_order'] > 0 ? 'Đơn từ ' . money($cp['min_order']) : 'Không yêu cầu đơn tối thiểu' ?>
                            <?= $cp['end_at'] ? ' · HSD ' . date('d/m/Y H:i', strtotime($cp['end_at'])) : '' ?>
                        </div>
                        <div style="display:flex; align-items:center; gap:8px; margin-top:6px;">
                            <code style="background:#fef3c7; padding:2px 8px; border-radius:4px; font-weight:700;"><?= e($cp['code']) ?></code>
                            <button type="button" class="btn-small copy-code" data-code="<?= e($cp['code']) ?>">Sao chép</button>
                        </div>
                    </div>
                <?php endforeach; ?>
                </div>
                <div style="font-size:12px; color:#64748b; margin-top:8px;">Chọn mã này ở bước thanh toán để được giảm giá.</div>
            </div>
            <script>
            document.querySelectorAll('.copy-code').forEach(function (b) {
                b.addEventListener('click', function () {
                    var c = b.dataset.code;
                    (navigator.clipboard ? navigator.clipboard.writeText(c) : Promise.reject()).catch(function () {
                        var t = document.createElement('textarea'); t.value = c; document.body.appendChild(t); t.select(); document.execCommand('copy'); t.remove();
                    });
                    var old = b.textContent; b.textContent = 'Đã chép ✓'; setTimeout(function () { b.textContent = old; }, 1500);
                });
            });
            </script>
            <?php endif; ?>
            <p>Danh mục: <strong><?= e($p['category_name'] ?? 'Chưa phân loại') ?></strong></p>
            <p>Tình trạng: <span id="stockText"><?= $p['stock'] > 0 ? '<strong class="ok">Còn ' . (int)$p['stock'] . ' sản phẩm</strong>' : '<strong class="bad">Hết hàng</strong>' ?></span></p>

            <?php if ($p['stock'] > 0): ?>
            <form method="post" action="cart_action.php" class="buy-form" id="buyForm">
                <?= shop_csrf_field() ?>
                <input type="hidden" name="action" value="add">
                <input type="hidden" name="product_id" value="<?= $p['id'] ?>">
                <input type="hidden" name="image_id" id="selectedImageId" value="<?= (int)($productImageIds[0] ?? 0) ?>">
                <input type="hidden" name="variant_id" id="selectedVariantId" value="0">
                <input type="hidden" name="back" value="product.php?id=<?= $p['id'] ?>">
                <?php if (count($productImages) > 1 && !$pvList): ?>
                    <p class="variant-note">Đang chọn ảnh/màu: <strong id="variantNo">1/<?= count($productImages) ?></strong></p>
                <?php endif; ?>
                <label>Số lượng
                    <input type="number" name="qty" id="qtyInput" value="1" min="1" max="<?= (int)$p['stock'] ?>">
                </label>
                <button class="btn-primary" type="submit" id="addBtn" <?= $pvList ? 'disabled' : '' ?>>🛒 Thêm vào giỏ</button>
            </form>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($seller && $sellerStats): ?>
    <section class="box seller-card" aria-label="Thông tin người bán">
        <div class="seller-identity">
            <a class="seller-avatar-link" href="shop.php?id=<?= (int)$seller['id'] ?>" title="Xem hồ sơ shop <?= e($seller['display_name']) ?>">
                <?= render_avatar($seller['avatar_url'], $seller['display_name'], 'avatar-md') ?>
            </a>
            <div class="seller-meta">
                <h3><a href="shop.php?id=<?= (int)$seller['id'] ?>"><?= e($seller['display_name']) ?></a></h3>
                 <div class="seller-sub">
                    <?= $seller['province_name'] !== '' ? e($seller['province_name']) . ' · ' : '' ?>Tham gia <?= date('d/m/Y', strtotime($seller['created_at'])) ?>
                </div>
                <div style="display:flex; flex-wrap:wrap; gap:8px; margin-top:8px;">
                    <a class="btn-shop-view" href="shop.php?id=<?= (int)$seller['id'] ?>">Xem hồ sơ shop</a>
                    <button type="button" class="btn-chat-shop" onclick="openProductChat()">💬 Chat với Shop</button>
                </div>
            </div>
        </div>
        <div class="seller-stats">
            <div class="seller-stat">
                <span class="stat-label">Sản phẩm</span>
                <span class="stat-val"><?= (int)$sellerStats['product_count'] ?></span>
            </div>
            <div class="seller-stat">
                <span class="stat-label">Đánh giá trung bình</span>
                <?= render_seller_rating_block($sellerStats) ?>
            </div>
            <div class="seller-stat">
                <span class="stat-label">Tỷ lệ phản hồi</span>
                <?= render_seller_response_block($sellerStats) ?>
            </div>
        </div>
    </section>
    <?php endif; ?>

    <section class="box">
        <h2>Mô tả sản phẩm</h2>
        <p><?= $p['description'] ? nl2br(e($p['description'])) : 'Chưa có mô tả.' ?></p>
    </section>

    <section class="box" id="danh-gia">
        <h2>Đánh giá sản phẩm (<?= count($reviews) ?>)</h2>

        <?php if (!$me): ?>
            <p class="hint">Vui lòng <a href="login.php?redirect=<?= urlencode('product.php?id=' . $id . '#danh-gia') ?>">đăng nhập</a> để đánh giá sản phẩm.</p>
        <?php elseif (!$canReview): ?>
            <p class="hint">Bạn cần mua và nhận hàng (đơn ở trạng thái "Hoàn thành") để đánh giá sản phẩm này.</p>
        <?php else: ?>
            <form method="post" class="review-form">
                <?= shop_csrf_field() ?>
                <p><strong><?= $myReview ? 'Chỉnh sửa đánh giá của bạn' : 'Viết đánh giá của bạn' ?></strong></p>
                <div class="star-input">
                    <?php for ($i = 5; $i >= 1; $i--): ?>
                        <input type="radio" id="s<?= $i ?>" name="rating" value="<?= $i ?>" <?= ($myReview['rating'] ?? 0) == $i ? 'checked' : '' ?> required>
                        <label for="s<?= $i ?>" title="<?= $i ?> sao">★</label>
                    <?php endfor; ?>
                </div>
                <textarea name="comment" rows="3" maxlength="1000" placeholder="Chia sẻ cảm nhận của bạn về sản phẩm..."><?= e($myReview['comment'] ?? '') ?></textarea>
                <button class="btn-primary" type="submit">Gửi đánh giá</button>
            </form>
        <?php endif; ?>

        <?php if (!$reviews): ?>
            <p class="empty">Chưa có đánh giá nào.</p>
        <?php endif; ?>
<?php foreach ($reviews as $r): ?>
    <div class="review">
        <div class="review-top">
            <div class="reviewer-row">
                <?= render_avatar(customer_avatar_url($r['customer_avatar'] ?? null), $r['full_name'], 'avatar-sm') ?>
                <div>
                    <strong><?= e($r['full_name']) ?></strong>
                    <span class="star"><?= stars($r['rating']) ?></span>
                    <small><?= date('d/m/Y H:i', strtotime($r['created_at'])) ?></small>
                </div>
            </div>

            <!-- Nút Xóa chỉ hiện khi đúng là chủ tài khoản -->
            <?php if ($me && (int)$r['customer_id'] === (int)$me['id']): ?>
                <form method="post" onsubmit="return confirm('Bạn có chắc muốn xóa đánh giá này?');">
                    <?= shop_csrf_field() ?>
                    <input type="hidden" name="review_action" value="delete">
                    <button type="submit" class="btn-delete-review">Xóa</button>
                </form>
            <?php endif; ?>
        </div>

        <?php if ($r['comment']): ?>
            <p><?= nl2br(e($r['comment'])) ?></p>
        <?php endif; ?>
    </div>
<?php endforeach; ?>

    </section>
</main>
<?php if ($pvList): ?>
<script>
(function () {
    const PV = <?= json_encode($pvList, JSON_UNESCAPED_UNICODE) ?>;          // [{id,color,size,price,stock}]
    const BASE = <?= json_encode((float)$pvBase) ?>;                        // giá sản phẩm khi phân loại không có giá riêng
    const fmt = n => new Intl.NumberFormat('vi-VN').format(Math.round(n)) + ' đ';
    const priceOf = v => (v.price !== null && v.price !== undefined) ? v.price : BASE;
    const colors = [...new Set(PV.map(v => v.color).filter(c => c !== ''))];
    const sizes  = [...new Set(PV.map(v => v.size).filter(c => c !== ''))];
    let selColor = '', selSize = '';
    const $ = id => document.getElementById(id);
    const colorImgIdx = c => IMG_COLORS.findIndex(x => x !== '' && x.toLowerCase() === c.toLowerCase());
    const inStock = (c, z) => PV.some(v => (c === null || v.color === c) && (z === null || v.size === z) && v.stock > 0);

    function current() {
        if (colors.length && !selColor) return null;
        if (sizes.length && !selSize) return null;
        return PV.find(v => (!colors.length || v.color === selColor) && (!sizes.length || v.size === selSize)) || null;
    }
    function mkChip(label, active, disabled, onClick, img) {
        const b = document.createElement('button');
        b.type = 'button'; b.className = 'vchip' + (active ? ' active' : ''); b.disabled = disabled;
        if (img) { const i = document.createElement('img'); i.src = img; i.alt = ''; b.appendChild(i); }
        b.appendChild(document.createTextNode(label)); b.addEventListener('click', onClick); return b;
    }
    function render() {
        const cl = $('colorList'), sl = $('sizeList');
        if (cl) {
            cl.innerHTML = '';
            colors.forEach(c => {
                const ix = colorImgIdx(c);
                cl.appendChild(mkChip(c, c === selColor, !inStock(c, null), () => pickColor(c === selColor ? '' : c), ix >= 0 ? IMG_SRCS[ix] : ''));
            });
            $('selColorText').textContent = selColor || 'Chưa chọn';
        }
        if (sl) {
            sl.innerHTML = '';
            sizes.forEach(z => sl.appendChild(mkChip(z, z === selSize, !inStock(selColor || null, z), () => pickSize(z === selSize ? '' : z))));
            $('selSizeText').textContent = selSize || 'Chưa chọn';
        }
        const v = current(), btn = $('addBtn'), qty = $('qtyInput'), hint = $('pickHint');
        // Giá: đã chọn đủ -> giá của phân loại; chưa đủ -> khoảng giá của các phân loại còn khớp
        const pool = PV.filter(x => (!selColor || x.color === selColor) && (!selSize || x.size === selSize));
        const prices = (pool.length ? pool : PV).map(priceOf), lo = Math.min(...prices), hi = Math.max(...prices);
        $('detailPrice').textContent = v ? fmt(priceOf(v)) : (lo === hi ? fmt(lo) : fmt(lo) + ' – ' + fmt(hi));
        const total = PV.reduce((a, x) => a + x.stock, 0), left = v ? v.stock : total;
        $('stockText').innerHTML = left > 0 ? '<strong class="ok">Còn ' + left + ' sản phẩm</strong>' : '<strong class="bad">Hết hàng</strong>';
        $('selectedVariantId').value = v ? v.id : 0;
        if (v) {
            qty.max = Math.max(1, v.stock);
            if (parseInt(qty.value, 10) > v.stock) qty.value = Math.max(1, v.stock);
        }
        const ok = !!v && v.stock > 0;
        btn.disabled = !ok;
        const need = colors.length && sizes.length ? 'màu và kích cỡ' : (sizes.length ? 'kích cỡ' : 'màu');
        hint.textContent = ok ? '' : (v ? 'Phân loại này đã hết hàng.' : 'Vui lòng chọn ' + need + ' trước khi thêm vào giỏ.');
        hint.style.color = ok ? '' : '#dc2626';
    }
    function pickColor(c) {
        selColor = c;
        if (selSize && c && !PV.some(v => v.color === c && v.size === selSize && v.stock > 0)) selSize = '';
        // Ảnh đổi theo màu: màu đen -> ảnh sản phẩm màu đen
        const ix = c ? colorImgIdx(c) : -1;
        if (ix >= 0) selectImg(ix, true);
        render();
    }
    function pickSize(z) { selSize = z; render(); }
    // Bấm vào ảnh nhỏ của 1 màu -> chọn luôn màu đó
    window.onImageChosen = function (i) {
        const c = IMG_COLORS[i];
        if (!c) return;
        const real = colors.find(x => x.toLowerCase() === c.toLowerCase());
        if (!real || real === selColor || !inStock(real, null)) return;
        selColor = real;
        if (selSize && !PV.some(v => v.color === real && v.size === selSize && v.stock > 0)) selSize = '';
        render();
    };
    // Chỉ có 1 lựa chọn thì chọn sẵn
    if (colors.length === 1) selColor = colors[0];
    if (sizes.length === 1) selSize = sizes[0];
    if (selColor) { const ix = colorImgIdx(selColor); if (ix >= 0) selectImg(ix, true); }
    $('buyForm').addEventListener('submit', e => { const v = current(); if (!v || v.stock <= 0) e.preventDefault(); });
    render();
})();
</script>
<?php endif; ?>



<?php if ($seller): ?>
<style>
    .btn-chat-shop {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 7px 14px;
        border-radius: 8px;
        border: 1.5px solid #ef4444;
        background: #fff5f5;
        color: #ef4444;
        font-weight: 600;
        font-size: 13.5px;
        cursor: pointer;
        font-family: inherit;
        transition: all .15s;
    }
    .btn-chat-shop:hover {
        background: #ef4444;
        color: #fff;
    }
    .chat-fab {
        position: fixed;
        right: 22px;
        bottom: 22px;
        z-index: 9980;
        background: #ef4444;
        color: #fff;
        border: none;
        border-radius: 999px;
        padding: 12px 18px;
        font-size: 14px;
        font-weight: 600;
        box-shadow: 0 8px 24px rgba(239, 68, 68, .35);
        cursor: pointer;
        display: inline-flex;
        align-items: center;
        gap: 8px;
        font-family: inherit;
    }
    .chat-fab:hover { background: #dc2626; }
    .chat-box {
        position: fixed;
        right: 22px;
        bottom: 22px;
        width: 360px;
        max-width: calc(100vw - 28px);
        height: 490px;
        max-height: calc(100vh - 40px);
        background: #fff;
        border-radius: 14px;
        box-shadow: 0 16px 48px rgba(15, 23, 42, .22);
        border: 1px solid #e2e8f0;
        display: none;
        flex-direction: column;
        overflow: hidden;
        z-index: 9990;
    }
    .chat-box.open { display: flex; }
    .chat-head {
        background: linear-gradient(135deg, #ef4444, #dc2626);
        color: #fff;
        padding: 12px 14px;
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 10px;
    }
    .chat-head-info strong { display: block; font-size: 14.5px; }
    .chat-head-info small { font-size: 11.5px; opacity: .9; }
    .chat-close {
        background: rgba(255,255,255,.2);
        border: none;
        color: #fff;
        width: 28px;
        height: 28px;
        border-radius: 50%;
        font-size: 18px;
        cursor: pointer;
        line-height: 1;
    }
    .chat-prod-pin {
        display: flex;
        align-items: center;
        gap: 10px;
        padding: 8px 12px;
        background: #f8fafc;
        border-bottom: 1px solid #e2e8f0;
        font-size: 12.5px;
    }
    .chat-prod-pin img {
        width: 40px;
        height: 40px;
        object-fit: cover;
        border-radius: 6px;
        border: 1px solid #e2e8f0;
        background: #fff;
        flex-shrink: 0;
    }
    .chat-prod-pin .cp-name {
        font-weight: 600;
        color: #1e293b;
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
        max-width: 250px;
    }
    .chat-prod-pin .cp-price { color: #ef4444; font-weight: 700; }
    .chat-body {
        flex: 1;
        padding: 12px;
        overflow-y: auto;
        display: flex;
        flex-direction: column;
        gap: 8px;
        background: #f1f5f9;
    }
    .cmsg {
        max-width: 82%;
        padding: 8px 12px;
        border-radius: 12px;
        font-size: 13.5px;
        line-height: 1.45;
        word-wrap: break-word;
        white-space: pre-wrap;
    }
    .cmsg-customer {
        align-self: flex-end;
        background: #ef4444;
        color: #fff;
        border-bottom-right-radius: 3px;
    }
    .cmsg-seller {
        align-self: flex-start;
        background: #fff;
        color: #1e293b;
        border: 1px solid #e2e8f0;
        border-bottom-left-radius: 3px;
    }
    .cmsg-bot {
        align-self: flex-start;
        background: #eff6ff;
        color: #1e3a8a;
        border: 1px solid #bfdbfe;
        border-bottom-left-radius: 3px;
    }
    .cmsg-time {
        display: block;
        font-size: 10.5px;
        opacity: .72;
        margin-top: 3px;
        text-align: right;
    }
    .chat-quick {
        display: flex;
        gap: 6px;
        padding: 6px 10px;
        background: #fff;
        border-top: 1px solid #f1f5f9;
        overflow-x: auto;
    }
    .chat-quick button {
        border: 1px solid #cbd5e1;
        background: #f8fafc;
        color: #334155;
        border-radius: 999px;
        padding: 4px 10px;
        font-size: 11.5px;
        cursor: pointer;
        white-space: nowrap;
        font-family: inherit;
    }
    .chat-quick button:hover { border-color: #ef4444; color: #ef4444; }
    .chat-foot {
        display: flex;
        gap: 6px;
        padding: 8px 10px;
        background: #fff;
        border-top: 1px solid #e2e8f0;
    }
    .chat-foot input {
        flex: 1;
        border: 1px solid #cbd5e1;
        border-radius: 8px;
        padding: 8px 10px;
        font-size: 13.5px;
        font-family: inherit;
        outline: none;
    }
    .chat-foot input:focus { border-color: #ef4444; }
    .chat-foot button {
        background: #ef4444;
        color: #fff;
        border: none;
        border-radius: 8px;
        padding: 0 14px;
        font-weight: 600;
        font-size: 13.5px;
        cursor: pointer;
        font-family: inherit;
    }
    .chat-foot button:disabled { opacity: .55; cursor: not-allowed; }
</style>

<button type="button" class="chat-fab" id="chatFab" onclick="openProductChat()">
    💬 Chat với Shop
</button>

<div class="chat-box" id="productChatBox" aria-label="Hộp thoại trò chuyện với người bán">
    <div class="chat-head">
        <div class="chat-head-info">
            <strong><?= e($seller['display_name']) ?></strong>
            <small>● Trợ lý & Người bán sẵn sàng hỗ trợ</small>
        </div>
        <button type="button" class="chat-close" onclick="closeProductChat()" aria-label="Đóng chat">×</button>
    </div>

    <div class="chat-prod-pin">
        <?php if (!empty($productImages)): ?>
            <img src="<?= e($productImages[0]) ?>" alt="<?= e($p['name']) ?>">
        <?php endif; ?>
        <div>
            <div class="cp-name" title="<?= e($p['name']) ?>"><?= e($p['name']) ?></div>
            <div class="cp-price"><?= money($pvBase) ?></div>
        </div>
    </div>

    <div class="chat-body" id="chatMessages">
        <div style="text-align:center;color:#64748b;font-size:13px;margin-top:20px;">Đang tải hội thoại...</div>
    </div>

    <div class="chat-quick">
        <button type="button" onclick="sendQuickMsg('Sản phẩm này còn hàng không ạ?')">Còn hàng không?</button>
        <button type="button" onclick="sendQuickMsg('Giá hiện tại bao nhiêu ạ?')">Hỏi giá & ưu đãi</button>
        <button type="button" onclick="sendQuickMsg('Shop tư vấn thêm giúp mình sản phẩm này nhé!')">Cần tư vấn</button>
    </div>

    <form class="chat-foot" id="chatForm" onsubmit="submitProductChat(event)">
        <input type="text" id="chatInput" maxlength="1000" placeholder="Nhập tin nhắn cho Shop..." autocomplete="off">
        <button type="submit" id="chatSendBtn">Gửi</button>
    </form>
</div>

<script>
(function () {
    const IS_LOGGED_IN = <?= $me ? 'true' : 'false' ?>;
    const PRODUCT_ID   = <?= (int)$p['id'] ?>;
    const LOGIN_URL    = <?= json_encode('login.php?redirect=' . urlencode('product.php?id=' . (int)$p['id'])) ?>;
    let pollTimer = null;
    let lastMsgCount = -1;

    function escHtml(s) {
        const d = document.createElement('div');
        d.textContent = s;
        return d.innerHTML;
    }

    function renderMessages(list) {
        const box = document.getElementById('chatMessages');
        if (!box) return;
        const atBottom = (box.scrollHeight - box.scrollTop - box.clientHeight) < 60;
        box.innerHTML = list.map(m => {
            const cls = m.sender_role === 'customer' ? 'cmsg-customer' : (m.sender_role === 'bot' ? 'cmsg-bot' : 'cmsg-seller');
            return `<div class="cmsg ${cls}">${escHtml(m.message)}<span class="cmsg-time">${escHtml(m.time || '')}</span></div>`;
        }).join('');
        if (atBottom || list.length !== lastMsgCount) {
            box.scrollTop = box.scrollHeight;
        }
        lastMsgCount = list.length;
    }

    async function fetchChat() {
        try {
            const res = await fetch(`chat_api.php?role=customer&action=fetch&product_id=${PRODUCT_ID}`);
            if (res.status === 401) {
                window.location.href = LOGIN_URL;
                return;
            }
            const data = await res.json();
            if (!data.ok) throw new Error(data.msg);
            renderMessages(data.messages || []);
        } catch (e) {
            console.error('chat fetch:', e);
            const box = document.getElementById('chatMessages');
            if (box && lastMsgCount === -1) box.textContent = 'Không tải được hội thoại, đang thử lại...';
        }
    }

    window.openProductChat = function () {
        if (!IS_LOGGED_IN) {
            window.location.href = LOGIN_URL;
            return;
        }
        document.getElementById('productChatBox').classList.add('open');
        document.getElementById('chatFab').style.display = 'none';
        fetchChat();
        if (!pollTimer) pollTimer = setInterval(fetchChat, 3000);
        setTimeout(() => document.getElementById('chatInput')?.focus(), 100);
    };

    window.closeProductChat = function () {
        document.getElementById('productChatBox').classList.remove('open');
        document.getElementById('chatFab').style.display = 'inline-flex';
        if (pollTimer) { clearInterval(pollTimer); pollTimer = null; }
    };

    window.sendQuickMsg = function (text) {
        const inp = document.getElementById('chatInput');
        if (!inp) return;
        inp.value = text;
        submitProductChat(new Event('submit'));
    };

    window.submitProductChat = async function (e) {
        e.preventDefault();
        const inp = document.getElementById('chatInput');
        const btn = document.getElementById('chatSendBtn');
        const text = (inp.value || '').trim();
        if (!text) return;

        inp.value = '';
        btn.disabled = true;
        try {
            const fd = new FormData();
            fd.append('role', 'customer');
            fd.append('action', 'send');
            fd.append('product_id', String(PRODUCT_ID));
            fd.append('message', text);

            const res = await fetch('chat_api.php', { method: 'POST', body: fd });
            const data = await res.json();
            if (data.ok) await fetchChat();
            else if (data.msg) alert(data.msg);
        } catch (err) {
        } finally {
            btn.disabled = false;
            inp.focus();
        }
    };
})();
</script>
<?php endif; ?>

<?php include 'footer.php';
