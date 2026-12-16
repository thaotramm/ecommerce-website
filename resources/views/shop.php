<?php
require 'functions.php';

$sellerId = (int)($_GET['id'] ?? 0);
$seller = get_seller_profile($pdo, $sellerId);
// Ẩn gian hàng chưa được duyệt hoặc đã bị khóa (quản trị viên vẫn xem được để kiểm tra)
if ($seller && ($_SESSION['role'] ?? '') !== 'admin') {
    $stOk = $pdo->prepare("SELECT COUNT(*) FROM users_new WHERE id = ? AND status = 'active' AND shop_status = 'approved'");
    $stOk->execute([$sellerId]);
    if (!$stOk->fetchColumn()) { $seller = null; }
}

if (!$seller) {
    http_response_code(404);
    $pageTitle = 'Không tìm thấy gian hàng';
    include 'header.php';
    echo '<main class="page"><p class="empty">Gian hàng không tồn tại. <a href="index.php">Về trang chủ</a></p></main>';
    include 'footer.php';
    exit;
}

$stats = get_seller_stats($pdo, $sellerId);

// Danh mục của riêng người bán này
$stCat = $pdo->prepare(
    "SELECT c.id, c.name, COUNT(p.id) AS product_count
     FROM categories c
     LEFT JOIN products p ON p.category_id = c.id AND p.user_id = ? AND p.status = 'active'
     WHERE c.user_id = ?
     GROUP BY c.id
     ORDER BY c.name ASC"
);
$stCat->execute([$sellerId, $sellerId]);
$shopCategories = $stCat->fetchAll();

$stUncat = $pdo->prepare("SELECT COUNT(*) FROM products WHERE user_id = ? AND status = 'active' AND category_id IS NULL");
$stUncat->execute([$sellerId]);
$uncatCount = (int)$stUncat->fetchColumn();

// Bộ lọc sản phẩm trong shop
$cat  = $_GET['category'] ?? '';
$q    = trim($_GET['q'] ?? '');
$sort = $_GET['sort'] ?? 'best';
$page = max(1, (int)($_GET['page'] ?? 1));
$per  = 12;

$where = ['p.user_id = ?', "p.status = 'active'"];
$params = [$sellerId];
if ($cat === 'none') {
    $where[] = 'p.category_id IS NULL';
} elseif ((int)$cat > 0) {
    $where[] = 'p.category_id = ?';
    $params[] = (int)$cat;
}
if ($q !== '') {
    $where[] = 'p.name LIKE ?';
    $params[] = '%' . $q . '%';
}
$whereSql = implode(' AND ', $where);

$orderMap = [
    'best'       => 'sold DESC, p.created_at DESC',
    'new'        => 'p.created_at DESC',
    'price_asc'  => 'p.price ASC',
    'price_desc' => 'p.price DESC',
];
$orderSql = $orderMap[$sort] ?? $orderMap['best'];

$stTotal = $pdo->prepare("SELECT COUNT(*) FROM products p WHERE $whereSql");
$stTotal->execute($params);
$total = (int)$stTotal->fetchColumn();
$pages = max(1, (int)ceil($total / $per));
$page  = min($page, $pages);
$offset = ($page - 1) * $per;

$sql = "SELECT p.*, c.name AS category_name,
          COALESCE((SELECT SUM(oi.quantity) FROM order_items oi JOIN orders o ON o.id = oi.order_id
                    WHERE oi.product_id = p.id AND o.status <> 'cancelled'), 0) AS sold,
          (SELECT ROUND(AVG(r.rating),1) FROM reviews r WHERE r.product_id = p.id) AS avg_rating,
          (SELECT COUNT(*) FROM reviews r WHERE r.product_id = p.id) AS review_count
        FROM products p
        LEFT JOIN categories c ON c.id = p.category_id
        WHERE $whereSql
        ORDER BY $orderSql
        LIMIT $per OFFSET $offset";
$stProd = $pdo->prepare($sql);
$stProd->execute($params);
$products = $stProd->fetchAll();

$imgMap = [];
if (!empty($products)) {
    $ids = array_column($products, 'id');
    $in = implode(',', array_fill(0, count($ids), '?'));
    $stImg = $pdo->prepare("SELECT product_id, image_path FROM product_images WHERE product_id IN ($in) ORDER BY is_primary DESC, sort_order ASC, id ASC");
    $stImg->execute($ids);
    foreach ($stImg->fetchAll() as $row) {
        if (!isset($imgMap[$row['product_id']])) {
            $imgMap[$row['product_id']] = $row['image_path'];
        }
    }
}

$quick = build_quick_add_data($pdo, $products);

function shop_qs(int $sellerId, array $over = []): string {
    $p = array_merge($_GET, ['id' => $sellerId], $over);
    $p = array_filter($p, fn($v) => $v !== '' && $v !== null && $v !== 0 && $v !== '0');
    return 'shop.php?' . http_build_query($p) . '#shop-products';
}

$pageTitle = 'Shop ' . $seller['display_name'];
include 'header.php';
?>
<main class="page">
    <p class="breadcrumb"><a href="index.php">Trang chủ</a> › Gian hàng <strong><?= e($seller['display_name']) ?></strong></p>

    <section class="shop-banner">
        <div class="shop-banner-left">
            <?= render_avatar($seller['avatar_url'], $seller['display_name'], 'avatar-xl') ?>
            <div>
                <h1 class="shop-banner-title"><?= e($seller['display_name']) ?></h1>
                <div class="shop-banner-meta">
                    <?php if ($seller['province_name'] !== ''): ?>
                        <span>📍 <?= e($seller['province_name']) ?></span>
                    <?php endif; ?>
                    <span>📅 Tham gia từ <?= date('d/m/Y', strtotime($seller['created_at'])) ?></span>
                    <span>🏷️ <?= count($shopCategories) ?> danh mục</span>
                </div>
            </div>
        </div>

        <div class="shop-stats-cards">
            <div class="shop-stat-card">
                <span class="stat-label">Sản phẩm</span>
                <span class="stat-val"><?= (int)$stats['product_count'] ?></span>
            </div>
            <div class="shop-stat-card">
                <span class="stat-label">Đánh giá trung bình</span>
                <?= render_seller_rating_block($stats) ?>
            </div>
            <div class="shop-stat-card">
                <span class="stat-label">Tỷ lệ phản hồi</span>
                <?= render_seller_response_block($stats) ?>
            </div>
        </div>
    </section>

    <?php $shopCoupons = get_active_coupons($pdo, (int)$sellerId); ?>
    <?php if ($shopCoupons): ?>
    <section class="box" id="shop-coupons">
        <h2>🏷 Mã giảm giá của shop</h2>
        <div style="display:flex; flex-wrap:wrap; gap:10px;">
            <?php foreach ($shopCoupons as $cp): ?>
                <div style="border:1px dashed #ef4444; background:#fff5f5; border-radius:8px; padding:8px 12px; min-width:200px;">
                    <div style="font-weight:700; color:#dc2626;"><?= e(coupon_discount_label($cp)) ?></div>
                    <div style="font-size:12px; color:#64748b;">
                        <?= $cp['product_ids'] ? 'Áp dụng ' . count($cp['product_ids']) . ' sản phẩm' : 'Toàn shop' ?>
                        · <?= $cp['min_order'] > 0 ? 'Đơn từ ' . money($cp['min_order']) : 'Không tối thiểu' ?>
                    </div>
                    <code style="background:#fef3c7; padding:2px 8px; border-radius:4px; font-weight:700; display:inline-block; margin-top:6px;"><?= e($cp['code']) ?></code>
                </div>
            <?php endforeach; ?>
        </div>
    </section>
    <?php endif; ?>

    <section class="shop-cat-section" id="shop-categories">
        <h2>Danh mục hàng của <?= e($seller['display_name']) ?></h2>
        <div class="shop-cat-list">
            <a class="shop-cat-pill <?= $cat === '' ? 'active' : '' ?>" href="<?= e(shop_qs($sellerId, ['category' => '', 'page' => 1])) ?>">
                Tất cả <span class="pill-cnt">(<?= (int)$stats['product_count'] ?>)</span>
            </a>
            <?php foreach ($shopCategories as $c): ?>
                <a class="shop-cat-pill <?= (string)$cat === (string)$c['id'] ? 'active' : '' ?>" href="<?= e(shop_qs($sellerId, ['category' => $c['id'], 'page' => 1])) ?>">
                    <?= e($c['name']) ?> <span class="pill-cnt">(<?= (int)$c['product_count'] ?>)</span>
                </a>
            <?php endforeach; ?>
            <?php if ($uncatCount > 0): ?>
                <a class="shop-cat-pill <?= $cat === 'none' ? 'active' : '' ?>" href="<?= e(shop_qs($sellerId, ['category' => 'none', 'page' => 1])) ?>">
                    Chưa phân loại <span class="pill-cnt">(<?= $uncatCount ?>)</span>
                </a>
            <?php endif; ?>
        </div>
    </section>

    <section id="shop-products">
        <form class="filter-bar" method="get" action="shop.php#shop-products">
            <input type="hidden" name="id" value="<?= $sellerId ?>">
            <?php if ($cat !== ''): ?><input type="hidden" name="category" value="<?= e($cat) ?>"><?php endif; ?>
            <input type="text" name="q" value="<?= e($q) ?>" placeholder="Tìm sản phẩm trong shop...">
            <select name="sort" onchange="this.form.submit()">
                <option value="best"       <?= $sort === 'best' ? 'selected' : '' ?>>Bán chạy nhất</option>
                <option value="new"        <?= $sort === 'new' ? 'selected' : '' ?>>Mới nhất</option>
                <option value="price_asc"  <?= $sort === 'price_asc' ? 'selected' : '' ?>>Giá tăng dần</option>
                <option value="price_desc" <?= $sort === 'price_desc' ? 'selected' : '' ?>>Giá giảm dần</option>
            </select>
            <button type="submit" class="btn-primary">Lọc</button>
            <?php if ($cat !== '' || $q !== ''): ?>
                <a class="btn-small danger" style="align-self:center;" href="shop.php?id=<?= $sellerId ?>#shop-products">Xóa lọc</a>
            <?php endif; ?>
        </form>

        <?php if (!$products): ?>
            <p class="empty">Shop hiện chưa có sản phẩm nào phù hợp.</p>
        <?php else: ?>
            <div class="shop-product-grid">
                <?php foreach ($products as $p):
                    $imgSrc = resolve_product_image_url($imgMap[$p['id']] ?? $p['image'] ?? '');
                ?>
                <div class="product-card">
                    <div class="product-image">
                        <a href="product.php?id=<?= (int)$p['id'] ?>">
                            <?php if ($imgSrc !== ''): ?>
                                <img src="<?= e($imgSrc) ?>" alt="<?= e($p['name']) ?>" loading="lazy">
                            <?php else: ?>
                                Chưa có ảnh
                            <?php endif; ?>
                        </a>
                    </div>
                    <div class="product-info">
                        <h3 class="product-name"><a href="product.php?id=<?= (int)$p['id'] ?>"><?= e($p['name']) ?></a></h3>
                        <p class="product-price"><?= money($p['price']) ?></p>
                        <p class="product-meta">
                            <span class="star"><?= $p['review_count'] ? '★ ' . $p['avg_rating'] . ' (' . $p['review_count'] . ')' : 'Chưa có đánh giá' ?></span>
                            <span>Đã bán <?= (int)$p['sold'] ?></span>
                        </p>
                        <?php if ($p['stock'] > 0 && !empty($quick[(int)$p['id']])): ?>
                            <button class="btn-add-cart" type="button" data-quick="<?= (int)$p['id'] ?>">Thêm vào giỏ</button>
                        <?php elseif ($p['stock'] > 0): ?>
                        <form method="post" action="cart_action.php">
                            <?= shop_csrf_field() ?>
                            <input type="hidden" name="action" value="add">
                            <input type="hidden" name="product_id" value="<?= (int)$p['id'] ?>">
                            <input type="hidden" name="qty" value="1">
                            <input type="hidden" name="back" value="<?= e(shop_qs($sellerId)) ?>">
                            <button class="btn-add-cart" type="submit">Thêm vào giỏ</button>
                        </form>
                        <?php else: ?>
                            <button class="btn-add-cart" disabled>Hết hàng</button>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>

            <?php if ($pages > 1): ?>
            <div class="pagination">
                <?php for ($i = 1; $i <= $pages; $i++): ?>
                    <a class="<?= $i === $page ? 'active' : '' ?>" href="<?= e(shop_qs($sellerId, ['page' => $i])) ?>"><?= $i ?></a>
                <?php endfor; ?>
            </div>
            <?php endif; ?>
        <?php endif; ?>
    </section>
</main>
<?php $quickBack = shop_qs($sellerId); include 'quick_add.php'; ?>
<?php include 'footer.php';
