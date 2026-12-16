<?php
require 'functions.php';
$pageTitle = 'Trang Chủ Cửa Hàng Ecommerce';
$isHome = true;

// ---- Bộ lọc ----
$cat       = (int)($_GET['category'] ?? 0);
$q         = trim($_GET['q'] ?? '');
$min_price = (isset($_GET['min_price']) && $_GET['min_price'] !== '') ? max(0, (int)preg_replace('/\D/', '', (string)$_GET['min_price'])) : null;
$max_price = (isset($_GET['max_price']) && $_GET['max_price'] !== '') ? max(0, (int)preg_replace('/\D/', '', (string)$_GET['max_price'])) : null;
$sort      = $_GET['sort'] ?? 'best';
$page      = max(1, (int)($_GET['page'] ?? 1));
$per       = 8;

$where = ["p.status = 'active'", "p.user_id IN (SELECT id FROM users_new WHERE status = 'active' AND shop_status = 'approved')"];
$params = [];
if ($cat) {
    // $cat là id của 1 danh mục bất kỳ; lọc theo mọi danh mục (của mọi shop) cùng tên
    $stName = $pdo->prepare('SELECT name FROM categories WHERE id = ?');
    $stName->execute([$cat]);
    $catName = $stName->fetchColumn();
    $sameIds = [$cat];
    if ($catName !== false) {
        $key = mb_strtolower(preg_replace('/\s+/u', ' ', trim($catName)), 'UTF-8');
        foreach ($pdo->query('SELECT id, name FROM categories')->fetchAll() as $r) {
            if (mb_strtolower(preg_replace('/\s+/u', ' ', trim($r['name'])), 'UTF-8') === $key) $sameIds[] = (int)$r['id'];
        }
    }
    $sameIds = array_values(array_unique($sameIds));
    $where[] = 'p.category_id IN (' . implode(',', array_fill(0, count($sameIds), '?')) . ')';
    foreach ($sameIds as $sid) $params[] = $sid;
}
if ($q !== '')            { $where[] = 'p.name LIKE ?';     $params[] = '%' . $q . '%'; }
if ($min_price !== null)  { $where[] = 'p.price >= ?';      $params[] = $min_price; }
if ($max_price !== null)  { $where[] = 'p.price <= ?';      $params[] = $max_price; }
$whereSql = implode(' AND ', $where);


$orderMap = [
    'best'       => 'sold DESC, p.created_at DESC',
    'new'        => 'p.created_at DESC',
    'price_asc'  => 'p.price ASC',
    'price_desc' => 'p.price DESC',
];
$orderSql = $orderMap[$sort] ?? $orderMap['best'];

$st = $pdo->prepare("SELECT COUNT(*) FROM products p WHERE $whereSql");
$st->execute($params);
$total = (int)$st->fetchColumn();
$pages = max(1, (int)ceil($total / $per));
$page  = min($page, $pages);
$offset = ($page - 1) * $per;

$sql = "SELECT p.*,
          COALESCE((SELECT SUM(oi.quantity) FROM order_items oi JOIN orders o ON o.id = oi.order_id
                    WHERE oi.product_id = p.id AND o.status <> 'cancelled'), 0) AS sold,
          (SELECT ROUND(AVG(r.rating),1) FROM reviews r WHERE r.product_id = p.id) AS avg_rating,
          (SELECT COUNT(*) FROM reviews r WHERE r.product_id = p.id) AS review_count
        FROM products p
        WHERE $whereSql
        ORDER BY $orderSql
        LIMIT $per OFFSET $offset";
$st = $pdo->prepare($sql);
$st->execute($params);
$products = $st->fetchAll();

// --- BỔ SUNG PHẦN PHP LẤY ẢNH ---
$imgMap = [];
if (!empty($products)) {
    $ids = array_column($products, 'id');
    $in  = implode(',', array_fill(0, count($ids), '?'));
    $stImg = $pdo->prepare("SELECT product_id, image_path FROM product_images WHERE product_id IN ($in) ORDER BY is_primary DESC, sort_order ASC, id ASC");
    $stImg->execute($ids);
    foreach ($stImg->fetchAll() as $row) {
        if (!isset($imgMap[$row['product_id']])) {
            $imgMap[$row['product_id']] = $row['image_path'];
        }
    }
}
// --------------------------------

// --- Dữ liệu cho hộp thoại chọn phân loại (màu / kích cỡ) khi bấm "Thêm vào giỏ" ---
$quick = build_quick_add_data($pdo, $products);


// Mỗi shop tạo danh mục riêng (cùng tên vẫn là các dòng khác nhau trong DB),
// nên khi hiển thị cho khách phải gộp các danh mục trùng tên thành 1.
function cat_key(string $name): string {
    return mb_strtolower(preg_replace('/\s+/u', ' ', trim($name)), 'UTF-8');
}
$categories = [];   // key => ['id' => id đại diện, 'name' => tên hiển thị, 'ids' => [tất cả id cùng tên]]
$rows = $pdo->query("SELECT id, name FROM categories
                     WHERE user_id IN (SELECT id FROM users_new WHERE status = 'active' AND shop_status = 'approved')
                     ORDER BY name, id")->fetchAll();
foreach ($rows as $r) {
    $k = cat_key($r['name']);
    if ($k === '') continue;
    if (!isset($categories[$k])) {
        $categories[$k] = ['id' => (int)$r['id'], 'name' => trim($r['name']), 'ids' => []];
    }
    $categories[$k]['ids'][] = (int)$r['id'];
}
$categories = array_values($categories);

function qs(array $over = []) {
    $p = array_merge($_GET, $over);
    $p = array_filter($p, fn($v) => $v !== '' && $v !== null && $v !== 0 && $v !== '0');
    return 'index.php' . ($p ? '?' . http_build_query($p) : '') . '#san-pham';
}

include 'header.php';
?>
<style>
    /* --- TỐI ƯU ẢNH BÌA SHOP.JPEG RÕ NÉT --- */
    .hero {
        background: url('shop.jpeg') center/cover no-repeat !important;
        min-height: 460px !important;
        display: flex !important;
        align-items: center !important;
        justify-content: center !important;
        position: relative !important;
        image-rendering: -webkit-optimize-contrast;
    }

    .hero-content h1, 
    .hero-content p {
        color: #ffffff !important;
        text-shadow: 0 2px 10px rgba(0, 0, 0, 0.45); /* Tạo bóng đổ để chữ nổi bật trên nền ảnh */
    }

    /* --- TỐI ƯU LƯỚI SẢN PHẨM (4 CỘT & THU GỌN KHOẢNG CÁCH) --- */
/* --- SỬA LỖI BÓP THẺ & CHIA LƯỚI 4 CỘT CHUẨN --- */
.products {
    width: 100% !important;
    max-width: 1200px !important;
    margin: 0 auto !important;
    padding: 30px 20px 50px !important;
    box-sizing: border-box !important;
}

.product-grid {
    display: grid !important;
    grid-template-columns: repeat(4, minmax(0, 1fr)) !important; /* Chia đều 4 cột chuẩn xác */
    gap: 50px !important; /* Khoảng cách giữa các sản phẩm */
    justify-items: stretch !important; /* Bắt buộc các thẻ giãn hết chiều rộng cột */
    align-items: stretch !important;
    width: 100% !important;
}

.product-card {
    width: 100% !important; /* Phá bỏ giới hạn chiều rộng cũ của thẻ */
    max-width: 100% !important;
    min-width: 0 !important;
    margin: 0 !important;
    box-sizing: border-box !important;
    display: flex !important;
    flex-direction: column !important;
}

/* Tự động điều chỉnh trên màn hình nhỏ */
@media (max-width: 1024px) {
    .product-grid {
        grid-template-columns: repeat(3, minmax(0, 1fr)) !important;
    }
}

@media (max-width: 768px) {
    .product-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr)) !important;
        gap: 12px !important;
    }
}

@media (max-width: 480px) {
    .product-grid {
        grid-template-columns: 1fr !important;
    }
}


    .product-image {
        height: 220px !important;
        background: #fff !important;
        padding: 15px !important;
        display: flex !important;
        align-items: center;
        justify-content: center;
    }
    .product-image a {
        width: 100%;
        height: 100%;
        display: flex;
        align-items: center;
        justify-content: center;
    }
    .product-image img {
        max-width: 100% !important;
        max-height: 100% !important;
        width: auto !important;
        height: auto !important;
        object-fit: contain !important;
        transition: transform 0.25s ease;
    }
    .product-card:hover .product-image img {
        transform: scale(1.05);
    }

        /* --- LÀM ĐẸP DANH MỤC NỔI BẬT --- */
    .categories {
        padding: 40px 20px 20px !important;
        max-width: 1200px;
        margin: 0 auto;
    }
    .categories .section-title {
        font-size: 24px !important;
        font-weight: 700 !important;
        color: #1e293b !important;
        margin-bottom: 24px !important;
        text-align: center;
    }
    .category-grid {
        display: flex !important;
        flex-wrap: wrap;
        justify-content: center !important;
        gap: 14px !important;
    }
    .category-card {
        display: inline-flex !important;
        align-items: center !important;
        justify-content: center !important;
        min-width: 140px;
        height: auto !important;
        padding: 12px 26px !important;
        background: #ffffff !important;
        border: 1.5px solid #e2e8f0 !important;
        border-radius: 999px !important; /* Bo tròn dạng viên thuốc hiện đại */
        text-decoration: none !important;
        box-shadow: 0 2px 6px rgba(15, 23, 42, 0.04);
        transition: all 0.25s ease !important;
    }
    .category-card h3 {
        margin: 0 !important;
        padding: 0 !important;
        font-size: 15px !important;
        font-weight: 600 !important;
        color: #334155 !important;
        letter-spacing: 0.2px;
        transition: color 0.25s ease;
    }
    /* Hiệu ứng khi di chuột vào */
    .category-card:hover {
        border-color: #ef4444 !important;
        background: #fff5f5 !important;
        transform: translateY(-2px);
        box-shadow: 0 6px 14px rgba(239, 68, 68, 0.12);
    }
    .category-card:hover h3 {
        color: #ef4444 !important;
    }
    /* Trạng thái danh mục đang được chọn */
    .category-card.active {
        background: #ef4444 !important;
        border-color: #ef4444 !important;
        box-shadow: 0 4px 12px rgba(239, 68, 68, 0.28);
    }
    .category-card.active h3 {
        color: #ffffff !important;
    }

</style>

<!-- HERO BANNER -->
<section class="hero" id="trang-chu" style="background: linear-gradient(rgba(0,0,0,0.35), rgba(0,0,0,0.35)), url('<?= asset('shop.jpeg') ?>') center/cover no-repeat !important;">
    <div class="hero-content" style="color: #fff; text-shadow: 0 2px 8px rgba(0,0,0,0.5);">
        <h1>Mua Sắm Thả Ga - Săn Deal Cực Đỉnh</h1>
        <p>Hàng chính hãng 100% • Ưu đãi đến 50% • Miễn phí vận chuyển toàn quốc.</p>
        <a href="#san-pham" class="btn-shop">Mua Ngay Nào</a>
    </div>
</section>



<!-- DANH MỤC (bấm để lọc) -->
<section class="categories" id="danh-muc">
    <h2 class="section-title">Danh Mục Nổi Bật</h2>
    <div class="category-grid">
        <a class="category-card <?= !$cat ? 'active' : '' ?>" href="<?= e(qs(['category' => 0, 'page' => 1])) ?>"><h3>Tất cả</h3></a>
        <?php foreach ($categories as $c): ?>
            <a class="category-card <?= ($cat && in_array($cat, $c['ids'], true)) ? 'active' : '' ?>" href="<?= e(qs(['category' => $c['id'], 'page' => 1])) ?>">
                <h3><?= e($c['name']) ?></h3>
            </a>
        <?php endforeach; ?>
    </div>
</section>

<!-- SẢN PHẨM -->
<section class="products" id="san-pham">
    <h2 class="section-title">Sản Phẩm Bán Chạy</h2>

    <form class="filter-bar" method="get" action="index.php#san-pham" style="flex-wrap: wrap; gap: 10px;">
        <?php if ($cat): ?><input type="hidden" name="category" value="<?= $cat ?>"><?php endif; ?>
        <input type="text" name="q" value="<?= e($q) ?>" placeholder="Tìm sản phẩm...">
        <input type="number" name="min_price" value="<?= $min_price !== null ? $min_price : '' ?>" placeholder="Giá từ (đ)" min="0" step="1000" style="width: 135px;">
        <input type="number" name="max_price" value="<?= $max_price !== null ? $max_price : '' ?>" placeholder="Giá đến (đ)" min="0" step="1000" style="width: 135px;">
        <select name="sort" onchange="this.form.submit()">
            <option value="best"       <?= $sort === 'best' ? 'selected' : '' ?>>Bán chạy nhất</option>
            <option value="new"        <?= $sort === 'new' ? 'selected' : '' ?>>Mới nhất</option>
            <option value="price_asc"  <?= $sort === 'price_asc' ? 'selected' : '' ?>>Giá tăng dần</option>
            <option value="price_desc" <?= $sort === 'price_desc' ? 'selected' : '' ?>>Giá giảm dần</option>
        </select>
        <button type="submit" class="btn-primary">Lọc</button>
        <?php if ($q !== '' || $min_price !== null || $max_price !== null || $cat): ?>
            <a href="index.php#san-pham" class="btn-small" style="text-decoration:none; align-self:center;">Xóa lọc</a>
        <?php endif; ?>
    </form>

    <?php if (!$products): ?>
        <p class="empty">Không tìm thấy sản phẩm phù hợp.</p>
    <?php else: ?>
    <div class="product-grid">
        <?php foreach ($products as $p): ?>
        <div class="product-card">
<div class="product-image">
    <a href="product.php?id=<?= $p['id'] ?>">
        <?php 
            $imgFile = $imgMap[$p['id']] ?? $p['image'] ?? ''; 
            if ($imgFile !== ''): 
                $imgSrc = (str_starts_with($imgFile, 'http') || str_starts_with($imgFile, 'use/')) 
                          ? $imgFile 
                          : 'use/uploads/products/' . ltrim($imgFile, '/');
        ?>
            <img src="<?= e($imgSrc) ?>" alt="<?= e($p['name']) ?>" loading="lazy">
        <?php else: ?>
            Chưa có ảnh
        <?php endif; ?>
    </a>
</div>

            <div class="product-info">
                <h3 class="product-name"><a href="product.php?id=<?= $p['id'] ?>"><?= e($p['name']) ?></a></h3>
                 <?php
                $origPrice = (float)$p['price'];
                $salePrice = isset($p['sale_price']) && $p['sale_price'] > 0 && $p['sale_price'] < $origPrice ? (float)$p['sale_price'] : null;
                $discountPercent = $salePrice ? round((($origPrice - $salePrice) / $origPrice) * 100) : 0;
                ?>

                <?php if ($salePrice): ?>
                    <div style="display:flex; align-items:center; gap:6px; flex-wrap:wrap; margin: 4px 0;">
                        <span style="color:#e53935; font-weight:700; font-size:16px;">
                            <?= number_format($salePrice, 0, ',', '.') ?> đ
                        </span>
                        <span style="color:#888; text-decoration:line-through; font-size:13px;">
                            <?= number_format($origPrice, 0, ',', '.') ?> đ
                        </span>
                        <span style="background:#ffebee; color:#d32f2f; font-size:11px; font-weight:700; padding:2px 6px; border-radius:4px;">
                            -<?= $discountPercent ?>%
                        </span>
                    </div>
                <?php else: ?>
                    <p class="product-price"><?= money($origPrice) ?></p>
                <?php endif; ?>
                <p class="product-meta">
                    <span class="star"><?= $p['review_count'] ? '★ ' . $p['avg_rating'] . ' (' . $p['review_count'] . ')' : 'Chưa có đánh giá' ?></span>
                    <span>Đã bán <?= (int)$p['sold'] ?></span>
                </p>
                <?php if ($p['stock'] > 0 && !empty($quick[(int)$p['id']])): ?>
                    <!-- Có phân loại: mở hộp thoại chọn màu / kích cỡ, bấm xác nhận mới thêm vào giỏ -->
                    <button class="btn-add-cart" type="button" data-quick="<?= (int)$p['id'] ?>">Thêm vào giỏ</button>
                <?php elseif ($p['stock'] > 0): ?>
                <form method="post" action="cart_action.php">
                    <?= shop_csrf_field() ?>
                    <input type="hidden" name="action" value="add">
                    <input type="hidden" name="product_id" value="<?= $p['id'] ?>">
                    <input type="hidden" name="qty" value="1">
                    <input type="hidden" name="back" value="<?= e(qs()) ?>">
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
            <a class="<?= $i === $page ? 'active' : '' ?>" href="<?= e(qs(['page' => $i])) ?>"><?= $i ?></a>
        <?php endfor; ?>
    </div>
    <?php endif; endif; ?>
</section>

<?php $quickBack = qs(); include 'quick_add.php'; ?>

<?php
// Script tô đỏ menu khi cuộn (giữ nguyên từ bản cũ)
$extraJs = <<<'JS'
<script>
    const sections = document.querySelectorAll('section[id], footer[id]');
    const links = document.querySelectorAll('.nav-links a');
    let isClickScrolling = false;
    let unlockTimer;

    function setActive(id) {
        links.forEach(link => link.classList.toggle('active', link.getAttribute('href') === '#' + id));
    }
    function updateActiveLink() {
        if (isClickScrolling) return;
        let current = '';
        sections.forEach(sec => { if (window.scrollY >= sec.offsetTop - 120) current = sec.id; });
        const atBottom = window.innerHeight + window.scrollY >= document.documentElement.scrollHeight - 2;
        if (atBottom) current = sections[sections.length - 1].id;
        setActive(current);
    }
    function unlock() { isClickScrolling = false; }
    links.forEach(link => {
        link.addEventListener('click', () => {
            setActive(link.getAttribute('href').slice(1));
            isClickScrolling = true;
            clearTimeout(unlockTimer);
            unlockTimer = setTimeout(unlock, 1000);
        });
    });
    window.addEventListener('scrollend', () => { clearTimeout(unlockTimer); unlock(); });
    window.addEventListener('wheel', unlock, { passive: true });
    window.addEventListener('touchstart', unlock, { passive: true });
    window.addEventListener('scroll', updateActiveLink);
    updateActiveLink();
</script>
JS;
include 'footer.php';
