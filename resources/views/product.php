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
$stImg = $pdo->prepare("SELECT id, image_path FROM product_images WHERE product_id = ? ORDER BY is_primary DESC, sort_order ASC, id ASC");
$stImg->execute([$id]);
$imgRows = $stImg->fetchAll();

// Ảnh cũ lưu trong cột products.image (chưa có id trong product_images) -> image_id = 0
if (empty($imgRows) && !empty($p['image'])) {
    $imgRows[] = ['id' => 0, 'image_path' => $p['image']];
}

$productImages = array_map(fn($r) => resolve_product_image_url($r['image_path']), $imgRows);
$productImageIds = array_map(fn($r) => (int)$r['id'], $imgRows);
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
    let curImg = 0;

    // Chọn ảnh/màu: đổi ảnh chính + ghi nhớ ảnh đã chọn để gửi kèm khi "Thêm vào giỏ"
    function selectImg(i) {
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
            <p class="detail-price"><?= money($p['price']) ?></p>
            <p>Danh mục: <strong><?= e($p['category_name'] ?? 'Chưa phân loại') ?></strong></p>
            <p>Tình trạng: <?= $p['stock'] > 0 ? '<strong class="ok">Còn ' . (int)$p['stock'] . ' sản phẩm</strong>' : '<strong class="bad">Hết hàng</strong>' ?></p>

            <?php if ($p['stock'] > 0): ?>
            <form method="post" action="cart_action.php" class="buy-form">
                <?= shop_csrf_field() ?>
                <input type="hidden" name="action" value="add">
                <input type="hidden" name="product_id" value="<?= $p['id'] ?>">
                <input type="hidden" name="image_id" id="selectedImageId" value="<?= (int)($productImageIds[0] ?? 0) ?>">
                <input type="hidden" name="back" value="product.php?id=<?= $p['id'] ?>">
                <?php if (count($productImages) > 1): ?>
                    <p class="variant-note">Đang chọn ảnh/màu: <strong id="variantNo">1/<?= count($productImages) ?></strong></p>
                <?php endif; ?>
                <label>Số lượng
                    <input type="number" name="qty" value="1" min="1" max="<?= (int)$p['stock'] ?>">
                </label>
                <button class="btn-primary" type="submit">🛒 Thêm vào giỏ</button>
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
                <a class="btn-shop-view" href="shop.php?id=<?= (int)$seller['id'] ?>">Xem hồ sơ shop</a>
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
<?php include 'footer.php';
