<?php
require_once __DIR__ . '/db.php';
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/features_schema.php';
ensure_features_schema($pdo);

// ---- Biến thể ảnh/màu: mỗi (sản phẩm + ảnh được chọn) là 1 dòng riêng trong giỏ hàng ----
// Tự thêm cột/chỉ mục còn thiếu (chạy 1 lần mỗi phiên). Có thể chạy tay: migration_variants.sql
function ensure_variant_schema(PDO $pdo): void {
    if (!empty($_SESSION['variant_schema_ok2'])) return;
    try {
        // Ảnh sản phẩm gắn với 1 màu (người bán chọn khi đăng ảnh) -> khách chọn màu thì ảnh tự đổi theo
        if (!$pdo->query("SHOW COLUMNS FROM product_images LIKE 'color'")->fetch()) {
            $pdo->exec("ALTER TABLE product_images ADD COLUMN color VARCHAR(50) NULL DEFAULT NULL");
        }
        // Giỏ hàng: lưu biến thể (màu + kích cỡ) khách đã chọn
        if (!$pdo->query("SHOW COLUMNS FROM cart_items LIKE 'variant_id'")->fetch()) {
            $pdo->exec("ALTER TABLE cart_items ADD COLUMN variant_id INT(11) NOT NULL DEFAULT 0 AFTER image_id");
        }
        if (!$pdo->query("SHOW COLUMNS FROM cart_items LIKE 'image_id'")->fetch()) {
            $pdo->exec("ALTER TABLE cart_items ADD COLUMN image_id INT(11) NOT NULL DEFAULT 0 AFTER product_id");
        }
        $idx = [];
        foreach ($pdo->query("SHOW INDEX FROM cart_items")->fetchAll() as $r) $idx[$r['Key_name']] = true;
        if (!isset($idx['uq_cart_v2'])) {
            // Khóa mới gồm cả biến thể (bắt đầu bằng customer_id nên vẫn thỏa khóa ngoại) rồi mới bỏ các khóa cũ
            $pdo->exec("ALTER TABLE cart_items ADD UNIQUE KEY uq_cart_v2 (customer_id, product_id, image_id, variant_id)");
        }
        if (isset($idx['uq_cart_variant'])) {
            $pdo->exec("ALTER TABLE cart_items DROP INDEX uq_cart_variant");
        }
        if (isset($idx['uq_cart'])) {
            $pdo->exec("ALTER TABLE cart_items DROP INDEX uq_cart");
        }
        if (!$pdo->query("SHOW COLUMNS FROM order_items LIKE 'image_path'")->fetch()) {
            $pdo->exec("ALTER TABLE order_items ADD COLUMN image_path VARCHAR(255) NULL AFTER product_name");
        }
        $_SESSION['variant_schema_ok2'] = true;
    } catch (Throwable $e) {
        // Không chặn trang nếu thiếu quyền ALTER; hãy chạy migration_variants.sql thủ công
    }
}
ensure_variant_schema($pdo);

// ---- Thanh toán chọn sản phẩm + biến thể màu/kích cỡ + mã giảm giá sản phẩm / phí ship ----
// Tự thêm bảng/cột còn thiếu (chạy 1 lần mỗi phiên). Có thể chạy tay: migration_checkout.sql
function ensure_checkout_schema(PDO $pdo): void {
    if (!empty($_SESSION['checkout_schema_v2'])) return;
    $ex = function (string $sql) use ($pdo) {
        try { $pdo->exec($sql); } catch (Throwable $e) { error_log('checkout_schema: ' . $e->getMessage()); }
    };
    try {
        $hasCol = function (string $t, string $c) use ($pdo): bool {
            return (bool)$pdo->query("SHOW COLUMNS FROM `$t` LIKE " . $pdo->quote($c))->fetch();
        };
        // Biến thể: mỗi dòng = 1 cặp (màu, kích cỡ) của 1 sản phẩm, có tồn kho riêng
        $ex("CREATE TABLE IF NOT EXISTS product_variants (
            id INT(11) NOT NULL AUTO_INCREMENT PRIMARY KEY,
            product_id INT(11) NOT NULL,
            color VARCHAR(50) NOT NULL DEFAULT '',
            size VARCHAR(30) NOT NULL DEFAULT '',
            price DECIMAL(12,0) NULL DEFAULT NULL,
            stock INT(11) NOT NULL DEFAULT 0,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_variant (product_id, color, size),
            KEY idx_product (product_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        // Bảng biến thể tạo từ bản cũ: bổ sung cột giá riêng theo phân loại (NULL = dùng giá sản phẩm)
        if (!$hasCol('product_variants', 'price')) $ex("ALTER TABLE product_variants ADD COLUMN price DECIMAL(12,0) NULL DEFAULT NULL AFTER size");
        // Chi tiết đơn: lưu biến thể khách đã chọn
        foreach ([['variant_id', 'INT(11) NULL'], ['variant_color', 'VARCHAR(50) NULL'], ['variant_size', 'VARCHAR(30) NULL']] as [$c, $ddl]) {
            if (!$hasCol('order_items', $c)) $ex("ALTER TABLE order_items ADD COLUMN `$c` $ddl");
        }
        // Đơn hàng: tách riêng mã giảm phí vận chuyển
        foreach ([['ship_discount', 'DECIMAL(12,0) NOT NULL DEFAULT 0'], ['ship_coupon_code', 'VARCHAR(30) NULL']] as [$c, $ddl]) {
            if (!$hasCol('orders', $c)) $ex("ALTER TABLE orders ADD COLUMN `$c` $ddl");
        }
        // Mã giảm phí vận chuyển (người bán tạo trong "Mã giảm giá")
        $ex("ALTER TABLE coupons MODIFY COLUMN discount_type ENUM('percent','fixed','shipping') NOT NULL DEFAULT 'percent'");
        $_SESSION['checkout_schema_v2'] = true;
    } catch (Throwable $e) {
        // thiếu quyền ALTER/CREATE -> chạy tay migration_checkout.sql
    }
}
ensure_checkout_schema($pdo);

/** Biến thể màu/kích cỡ của các sản phẩm: [product_id => [[id,color,size,price,stock], ...]]. price = null -> dùng giá sản phẩm. Bảng chưa có -> []. */
function get_product_variants(PDO $pdo, array $productIds): array {
    $productIds = array_values(array_unique(array_filter(array_map('intval', $productIds))));
    if (!$productIds) return [];
    try {
        $in = implode(',', array_fill(0, count($productIds), '?'));
        $st = $pdo->prepare("SELECT id, product_id, color, size, price, stock FROM product_variants WHERE product_id IN ($in) ORDER BY id");
        $st->execute($productIds);
        $map = [];
        foreach ($st->fetchAll() as $r) {
            $map[(int)$r['product_id']][] = ['id' => (int)$r['id'], 'color' => (string)$r['color'], 'size' => (string)$r['size'],
                'price' => ($r['price'] !== null && (float)$r['price'] > 0) ? (float)$r['price'] : null, 'stock' => (int)$r['stock']];
        }
        return $map;
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * Ảnh theo màu của các sản phẩm: [product_id => [màu(viết thường) => ['id' => image_id, 'path' => đường dẫn, 'url' => URL]]].
 * Mỗi màu lấy ảnh đầu tiên (ưu tiên ảnh chính). Cột color chưa có -> [].
 */
function get_product_color_images(PDO $pdo, array $productIds): array {
    $productIds = array_values(array_unique(array_filter(array_map('intval', $productIds))));
    if (!$productIds) return [];
    try {
        $in = implode(',', array_fill(0, count($productIds), '?'));
        $st = $pdo->prepare("SELECT id, product_id, image_path, color FROM product_images
                             WHERE product_id IN ($in) AND color IS NOT NULL AND color <> ''
                             ORDER BY is_primary DESC, sort_order ASC, id ASC");
        $st->execute($productIds);
        $map = [];
        foreach ($st->fetchAll() as $r) {
            $k = mb_strtolower(trim((string)$r['color']), 'UTF-8');
            if (!isset($map[(int)$r['product_id']][$k])) {
                $map[(int)$r['product_id']][$k] = ['id' => (int)$r['id'], 'path' => (string)$r['image_path'], 'url' => resolve_product_image_url($r['image_path'])];
            }
        }
        return $map;
    } catch (Throwable $e) {
        return [];
    }
}

/** Chọn biến thể mặc định cho 1 dòng giỏ: ưu tiên id khách đã chọn, rồi biến thể đủ hàng đầu tiên. (Khớp với buildVariant() trong checkout.php) */
function pick_variant(array $vs, int $wantedId, int $qty): ?array {
    if (!$vs) return null;
    foreach ($vs as $v) if ($v['id'] === $wantedId) return $v;
    foreach ($vs as $v) if ($v['stock'] >= $qty) return $v;
    foreach ($vs as $v) if ($v['stock'] > 0) return $v;
    return $vs[0];
}

/**
 * Áp GIÁ THEO BIẾN THỂ lên các dòng giỏ hàng (màu không đổi giá, kích cỡ có thể đổi giá).
 * $picks = [cart_id => variant_id] khách đã chọn (trống -> biến thể mặc định).
 * Sửa trực tiếp $items (price, subtotal, variant) và trả về danh sách biến thể đã kèm 'eff_price' (giá thực tế khi chọn biến thể đó).
 */
function checkout_prepare_variants(PDO $pdo, array &$items, array $picks): array {
    $vmap = get_product_variants($pdo, array_column($items, 'product_id'));
    $cimg = get_product_color_images($pdo, array_column($items, 'product_id'));
    $basePrice = [];
    foreach ($items as $it) $basePrice[(int)$it['product_id']] = (float)$it['price'];   // giá sản phẩm (đã trừ khuyến mãi)
    foreach ($vmap as $pid => &$list) {
        foreach ($list as &$v) {
            $v['eff_price'] = $v['price'] !== null ? $v['price'] : ($basePrice[$pid] ?? 0);
            // Ảnh của màu này (rỗng nếu người bán chưa gán ảnh cho màu)
            $v['image'] = $cimg[$pid][mb_strtolower($v['color'], 'UTF-8')]['url'] ?? '';
        }
        unset($v);
    }
    unset($list);
    foreach ($items as &$it) {
        $it['variant'] = null;
        $vs = $vmap[(int)$it['product_id']] ?? [];
        if (!$vs) continue;
        // Khách chọn ở bước thanh toán -> ưu tiên; không thì dùng biến thể đã chọn lúc thêm vào giỏ
        $wanted = (int)($picks[(int)$it['cart_id']] ?? 0);
        if ($wanted <= 0) $wanted = (int)($it['variant_id'] ?? 0);
        $v = pick_variant($vs, $wanted, (int)$it['quantity']);
        $it['variant'] = $v;
        $it['price'] = (float)$v['eff_price'];
        $it['subtotal'] = $it['price'] * (int)$it['quantity'];
        // Ảnh đổi theo màu của biến thể
        $ci = $cimg[(int)$it['product_id']][mb_strtolower($v['color'], 'UTF-8')] ?? null;
        if ($ci) { $it['image_raw'] = $ci['path']; $it['image_url'] = $ci['url']; }   // image_id/variant_id giữ nguyên: là khóa dòng trong giỏ
        // Cảnh báo tồn kho theo biến thể (khách có thể đổi phân loại khác)
        $it['variant_warn'] = null;
        if ($v['stock'] <= 0) $it['variant_warn'] = 'Phân loại này đã hết hàng, vui lòng chọn phân loại khác';
        elseif ($v['stock'] < (int)$it['quantity']) $it['variant_warn'] = 'Phân loại này chỉ còn ' . $v['stock'] . ' sản phẩm';
    }
    unset($it);
    return $vmap;
}

/**
 * Dữ liệu cho hộp thoại "chọn phân loại" ở danh sách sản phẩm: [product_id => [name, base, variants, images]].
 * Chỉ gồm các sản phẩm có phân loại màu/kích cỡ; sản phẩm thường thêm thẳng vào giỏ.
 */
function build_quick_add_data(PDO $pdo, array $products): array {
    if (!$products) return [];
    $pids = array_map('intval', array_column($products, 'id'));
    $pvMap = get_product_variants($pdo, $pids);
    if (!$pvMap) return [];
    $quick = [];
    try {
        $inQ = implode(',', array_fill(0, count($pids), '?'));
        $stQ = $pdo->prepare("SELECT product_id, image_path, color FROM product_images WHERE product_id IN ($inQ) ORDER BY is_primary DESC, sort_order ASC, id ASC");
        $stQ->execute($pids);
        $qImgs = [];
        foreach ($stQ->fetchAll() as $r) $qImgs[(int)$r['product_id']][] = ['url' => resolve_product_image_url($r['image_path']), 'color' => (string)($r['color'] ?? '')];
    } catch (Throwable $e) { $qImgs = []; }
    foreach ($products as $pr) {
        $pid0 = (int)$pr['id'];
        if (empty($pvMap[$pid0])) continue;
        $base0 = (!empty($pr['sale_price']) && $pr['sale_price'] > 0 && $pr['sale_price'] < $pr['price']) ? (float)$pr['sale_price'] : (float)$pr['price'];
        $quick[$pid0] = [
            'name' => $pr['name'], 'base' => $base0, 'variants' => $pvMap[$pid0],
            'images' => $qImgs[$pid0] ?? (!empty($pr['image']) ? [['url' => resolve_product_image_url($pr['image']), 'color' => '']] : []),
        ];
    }
    return $quick;
}

const ORDER_STATUS = [
    'pending'   => 'Chờ xác nhận',
    'confirmed' => 'Đã xác nhận',
    'shipping'  => 'Đang giao',
    'completed' => 'Hoàn thành',
    'cancelled' => 'Đã hủy',
];

if (!function_exists('e')) {
    function e($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
}
function money($n) { return number_format((float)$n, 0, ',', '.') . ' đ'; }
function vietqr_ascii(string $str): string {
    $map = [
        'á'=>'a','à'=>'a','ả'=>'a','ã'=>'a','ạ'=>'a','ă'=>'a','ắ'=>'a','ằ'=>'a','ẳ'=>'a','ẵ'=>'a','ặ'=>'a','â'=>'a','ấ'=>'a','ầ'=>'a','ẩ'=>'a','ẫ'=>'a','ậ'=>'a',
        'Á'=>'A','À'=>'A','Ả'=>'A','Ã'=>'A','Ạ'=>'A','Ă'=>'A','Ắ'=>'A','Ằ'=>'A','Ẳ'=>'A','Ẵ'=>'A','Ặ'=>'A','Â'=>'A','Ấ'=>'A','Ầ'=>'A','Ẩ'=>'A','Ẫ'=>'A','Ậ'=>'A',
        'đ'=>'d','Đ'=>'D',
        'é'=>'e','è'=>'e','ẻ'=>'e','ẽ'=>'e','ẹ'=>'e','ê'=>'e','ế'=>'e','ề'=>'e','ể'=>'e','ễ'=>'e','ệ'=>'e',
        'É'=>'E','È'=>'E','Ẻ'=>'E','Ẽ'=>'E','Ẹ'=>'E','Ê'=>'E','Ế'=>'E','Ề'=>'E','Ể'=>'E','Ễ'=>'E','Ệ'=>'E',
        'í'=>'i','ì'=>'i','ỉ'=>'i','ĩ'=>'i','ị'=>'i','Í'=>'I','Ì'=>'I','Ỉ'=>'I','Ĩ'=>'I','Ị'=>'I',
        'ó'=>'o','ò'=>'o','ỏ'=>'o','õ'=>'o','ọ'=>'o','ô'=>'o','ố'=>'o','ồ'=>'o','ổ'=>'o','ỗ'=>'o','ộ'=>'o','ơ'=>'o','ớ'=>'o','ờ'=>'o','ở'=>'o','ỡ'=>'o','ợ'=>'o',
        'Ó'=>'O','Ò'=>'O','Ỏ'=>'O','Õ'=>'O','Ọ'=>'O','Ô'=>'O','Ố'=>'O','Ồ'=>'O','Ổ'=>'O','Ỗ'=>'O','Ộ'=>'O','Ơ'=>'O','Ớ'=>'O','Ờ'=>'O','Ở'=>'O','Ỡ'=>'O','Ợ'=>'O',
        'ú'=>'u','ù'=>'u','ủ'=>'u','ũ'=>'u','ụ'=>'u','ư'=>'u','ứ'=>'u','ừ'=>'u','ử'=>'u','ữ'=>'u','ự'=>'u',
        'Ú'=>'U','Ù'=>'U','Ủ'=>'U','Ũ'=>'U','Ụ'=>'U','Ư'=>'U','Ứ'=>'U','Ừ'=>'U','Ử'=>'U','Ữ'=>'U','Ự'=>'U',
        'ý'=>'y','ỳ'=>'y','ỷ'=>'y','ỹ'=>'y','ỵ'=>'y','Ý'=>'Y','Ỳ'=>'Y','Ỷ'=>'Y','Ỹ'=>'Y','Ỵ'=>'Y',
    ];
    $s = strtoupper(strtr(trim($str), $map));
    $s = preg_replace('/[^A-Z0-9 ]+/', ' ', $s);
    return trim(preg_replace('/\s+/', ' ', (string)$s));
}
function stars($n) { $n = (int)round($n); return str_repeat('★', $n) . str_repeat('☆', 5 - $n); }
function shop_redirect($url) { header('Location: ' . $url); exit; }
function flash($type, $msg) { $_SESSION['flash'][] = ['type' => $type, 'msg' => $msg]; }

// Chỉ cho phép chuyển hướng nội bộ (chống open redirect)
function safe_redirect($url, $default = 'index.php') {
    $url = (string)$url;
    if ($url === '' || preg_match('#^[a-z][a-z0-9+.\-]*:|^//|\\\\|[\r\n]#i', $url)) return $default;
    return $url;
}
function current_page() {
    $path = basename(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
    $q = parse_url($_SERVER['REQUEST_URI'], PHP_URL_QUERY);
    return $path . ($q ? '?' . $q : '');
}

// ---- CSRF ----
function shop_csrf_token() {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
    return $_SESSION['csrf'];
}
function shop_csrf_field() { return '<input type="hidden" name="csrf" value="' . shop_csrf_token() . '">'; }
function csrf_check() {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && !hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'] ?? '')) {
        http_response_code(419);
        die('Phiên làm việc không hợp lệ, vui lòng tải lại trang và thử lại.');
    }
}

// ---- Avatar & Hồ sơ người bán ----
function ensure_avatar_column(PDO $pdo, string $table): bool {
    static $cache = [];
    if (isset($cache[$table])) return $cache[$table];
    if (!in_array($table, ['customers', 'users_new'], true)) return false;
    try {
        $col = $pdo->query("SHOW COLUMNS FROM `$table` LIKE 'avatar'")->fetch();
        if (!$col) {
            $after = $table === 'customers' ? 'full_name' : 'shop_name';
            $pdo->exec("ALTER TABLE `$table` ADD COLUMN `avatar` VARCHAR(255) NULL AFTER `$after`");
            $col = $pdo->query("SHOW COLUMNS FROM `$table` LIKE 'avatar'")->fetch();
        }
        return $cache[$table] = (bool)$col;
    } catch (Throwable $e) {
        return $cache[$table] = false;
    }
}

function avatar_url_from_dir(?string $filename, string $relDir): ?string {
    $fn = basename((string)$filename);
    if ($fn === '') return null;
    $full = __DIR__ . '/' . trim($relDir, '/') . '/' . $fn;
    return is_file($full) ? (trim($relDir, '/') . '/' . rawurlencode($fn)) : null;
}

function customer_avatar_url(?string $filename): ?string {
    return avatar_url_from_dir($filename, 'uploads/avatars');
}

function seller_avatar_url(?string $filename): ?string {
    return avatar_url_from_dir($filename, 'use/uploads/avatars');
}

function render_avatar(?string $url, string $name = '', string $class = 'nav-avatar'): string {
    $alt = e($name !== '' ? $name : 'Avatar');
    if ($url !== null && $url !== '') {
        return '<span class="avatar-wrap ' . e($class) . '"><img src="' . e($url) . '" alt="' . $alt . '" loading="lazy"></span>';
    }
    return '<span class="avatar-wrap avatar-default ' . e($class) . '" aria-label="' . $alt . '">'
         . '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
         . '<path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/>'
         . '<circle cx="12" cy="7" r="4"/>'
         . '</svg></span>';
}

function delete_avatar_file(?string $filename, string $absDir): void {
    $fn = basename((string)$filename);
    if ($fn === '') return;
    $path = rtrim($absDir, '/\\') . '/' . $fn;
    if (is_file($path)) @unlink($path);
}

function process_avatar_upload(string $field, string $absDir, string &$error): ?string {
    if (empty($_FILES[$field]) || ($_FILES[$field]['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    $f = $_FILES[$field];
    $maxSize = 3 * 1024 * 1024;
    if ($f['error'] === UPLOAD_ERR_INI_SIZE || $f['error'] === UPLOAD_ERR_FORM_SIZE || ($f['size'] ?? 0) > $maxSize) {
        $error = 'Ảnh đại diện vượt quá dung lượng tối đa 3MB.';
        return null;
    }
    if ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
        $error = 'Không thể tải ảnh đại diện lên, vui lòng thử lại.';
        return null;
    }
    $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
    if (!isset($allowed[$mime]) || !@getimagesize($f['tmp_name'])) {
        $error = 'Ảnh đại diện phải là định dạng JPG, PNG, WEBP hoặc GIF hợp lệ.';
        return null;
    }
    if (!is_dir($absDir)) @mkdir($absDir, 0755, true);
    $parentHt = dirname($absDir) . '/.htaccess';
    if (is_dir(dirname($absDir)) && !is_file($parentHt)) {
        @file_put_contents($parentHt, "php_flag engine off\nRemoveHandler .php .phtml .php3 .php5\nOptions -ExecCGI\n");
    }
    $name = bin2hex(random_bytes(16)) . '.' . $allowed[$mime];
    if (!move_uploaded_file($f['tmp_name'], rtrim($absDir, '/\\') . '/' . $name)) {
        $error = 'Không thể lưu ảnh đại diện, hãy kiểm tra quyền ghi thư mục.';
        return null;
    }
    return $name;
}

function resolve_product_image_url(?string $img): string {
    $img = (string)$img;
    if ($img === '') return '';
    return (str_starts_with($img, 'http') || str_starts_with($img, 'use/'))
        ? $img
        : 'use/uploads/products/' . ltrim($img, '/');
}

// Ảnh nhỏ của sản phẩm (dùng ở giỏ hàng, thanh toán, đơn hàng)
function product_thumb(?string $url, string $alt = '', string $class = 'cart-thumb'): string {
    if ($url === null || $url === '') {
        return '<span class="' . e($class) . ' no-img" aria-hidden="true">📦</span>';
    }
    return '<img class="' . e($class) . '" src="' . e($url) . '" alt="' . e($alt) . '" loading="lazy">';
}

function get_seller_profile(PDO $pdo, int $sellerId): ?array {
    if ($sellerId <= 0) return null;
    $hasAvatar = ensure_avatar_column($pdo, 'users_new');
    $cols = 'id, username, email, role, shop_name, created_at' . ($hasAvatar ? ', avatar' : '');
    $st = $pdo->prepare("SELECT $cols FROM users_new WHERE id = ?");
    $st->execute([$sellerId]);
    $seller = $st->fetch();
    if (!$seller) return null;

    $jsonFile = __DIR__ . '/use/seller_profiles.json';
    $allProfiles = is_file($jsonFile) ? (json_decode((string)file_get_contents($jsonFile), true) ?: []) : [];
    $extra = $allProfiles[(string)$sellerId] ?? [];

    $seller['display_name'] = trim((string)($seller['shop_name'] ?? '')) !== '' ? $seller['shop_name'] : $seller['username'];
    $seller['avatar'] = $seller['avatar'] ?? ($extra['avatar'] ?? null);
    $seller['avatar_url'] = seller_avatar_url($seller['avatar']);
    $seller['province_name'] = '';
    $provId = (int)($extra['province_id'] ?? 0);
    if ($provId > 0) {
        try {
            $stP = $pdo->prepare('SELECT full_name FROM provinces WHERE id = ?');
            $stP->execute([$provId]);
            $seller['province_name'] = (string)($stP->fetchColumn() ?: '');
        } catch (Throwable $e) {}
    }
    return $seller;
}

function get_seller_stats(PDO $pdo, int $sellerId): array {
    $stProd = $pdo->prepare("SELECT COUNT(*) FROM products WHERE user_id = ? AND status = 'active'");
    $stProd->execute([$sellerId]);
    $productCount = (int)$stProd->fetchColumn();

    $stRev = $pdo->prepare(
        "SELECT COUNT(r.id) AS total_reviews,
                ROUND(AVG(r.rating), 1) AS avg_rating,
                COALESCE(SUM(CASE WHEN r.rating >= 4 THEN 1 ELSE 0 END), 0) AS positive_count,
                COALESCE(SUM(CASE WHEN r.rating = 3 THEN 1 ELSE 0 END), 0) AS neutral_count,
                COALESCE(SUM(CASE WHEN r.rating <= 2 THEN 1 ELSE 0 END), 0) AS negative_count
         FROM reviews r
         JOIN products p ON p.id = r.product_id
         WHERE p.user_id = ?"
    );
    $stRev->execute([$sellerId]);
    $rev = $stRev->fetch() ?: [];

    $stOrd = $pdo->prepare(
        "SELECT COUNT(DISTINCT o.id) AS total_orders,
                COUNT(DISTINCT CASE WHEN o.status <> 'pending' THEN o.id END) AS responded_orders
         FROM orders o
         JOIN order_items oi ON oi.order_id = o.id
         JOIN products p ON p.id = oi.product_id
         WHERE p.user_id = ?"
    );
    $stOrd->execute([$sellerId]);
    $ord = $stOrd->fetch() ?: [];

    $totalOrders = (int)($ord['total_orders'] ?? 0);
    $respondedOrders = (int)($ord['responded_orders'] ?? 0);
    $responseRate = $totalOrders > 0 ? (int)round(($respondedOrders / $totalOrders) * 100) : null;

    return [
        'product_count'    => $productCount,
        'total_reviews'    => (int)($rev['total_reviews'] ?? 0),
        'avg_rating'       => $rev['avg_rating'] !== null ? (float)$rev['avg_rating'] : null,
        'positive_count'   => (int)($rev['positive_count'] ?? 0),
        'neutral_count'    => (int)($rev['neutral_count'] ?? 0),
        'negative_count'   => (int)($rev['negative_count'] ?? 0),
        'total_orders'     => $totalOrders,
        'responded_orders' => $respondedOrders,
        'response_rate'    => $responseRate,
    ];
}

function render_seller_rating_block(array $stats): string {
    if ($stats['total_reviews'] > 0) {
        $main = '<span class="star">★ ' . number_format($stats['avg_rating'], 1) . '</span> '
              . '<small style="font-weight:500;color:var(--muted);">(' . (int)$stats['total_reviews'] . ')</small>';
    } else {
        $main = '<span style="color:var(--muted);font-weight:500;">Chưa có</span>';
    }
    return '<span class="stat-val">' . $main . '</span>'
         . '<div class="rating-pills">'
         . '<span class="r-pill pos" title="Đánh giá 4–5 sao">Tích cực: ' . (int)$stats['positive_count'] . '</span>'
         . '<span class="r-pill neu" title="Đánh giá 3 sao">Trung bình: ' . (int)$stats['neutral_count'] . '</span>'
         . '<span class="r-pill neg" title="Đánh giá 1–2 sao">Tiêu cực: ' . (int)$stats['negative_count'] . '</span>'
         . '</div>';
}

function render_seller_response_block(array $stats): string {
    if ($stats['response_rate'] !== null) {
        return '<span class="stat-val" title="Tính theo tỷ lệ đơn hàng shop đã tiếp nhận xử lý">'
             . (int)$stats['response_rate'] . '%'
             . '<small style="display:block;font-weight:400;font-size:.8rem;color:var(--muted);">'
             . '(' . (int)$stats['responded_orders'] . '/' . (int)$stats['total_orders'] . ' đơn)</small></span>';
    }
    return '<span class="stat-val" title="Chưa có đơn hàng nào"><span style="color:var(--muted);font-weight:500;">Chưa có</span></span>';
}

// ---- Xác thực ----
function current_customer() {
    global $pdo;
    static $c = false;
    if ($c !== false) return $c;
    if (empty($_SESSION['customer_id'])) return $c = null;
    ensure_avatar_column($pdo, 'customers');
    $st = $pdo->prepare('SELECT * FROM customers WHERE id = ?');
    $st->execute([$_SESSION['customer_id']]);
    return $c = ($st->fetch() ?: null);
}
function require_login() {
    $me = current_customer();
    if (!$me) {
        flash('error', 'Vui lòng đăng nhập để tiếp tục.');
        shop_redirect('login.php?redirect=' . urlencode(current_page()));
    }
    return $me;
}

/** Hoàn lại tồn kho biến thể (màu/kích cỡ) của 1 đơn khi bị hủy. $sellerId = chỉ hoàn phần hàng của shop đó. */
function restock_order_variants(PDO $pdo, int $orderId, ?int $sellerId = null): void {
    try {
        $sql = 'SELECT oi.variant_id, SUM(oi.quantity) AS q FROM order_items oi JOIN products p ON p.id = oi.product_id
                WHERE oi.order_id = ? AND oi.variant_id IS NOT NULL' . ($sellerId ? ' AND p.user_id = ?' : '') . ' GROUP BY oi.variant_id';
        $st = $pdo->prepare($sql);
        $st->execute($sellerId ? [$orderId, $sellerId] : [$orderId]);
        $up = $pdo->prepare('UPDATE product_variants SET stock = stock + ? WHERE id = ?');
        foreach ($st->fetchAll() as $r) $up->execute([(int)$r['q'], (int)$r['variant_id']]);
    } catch (Throwable $e) { error_log('restock_order_variants: ' . $e->getMessage()); }
}

// ---- Giỏ hàng / thông báo ----
function cart_count($cid) {
    global $pdo;
    $st = $pdo->prepare('SELECT COALESCE(SUM(quantity),0) FROM cart_items WHERE customer_id = ?');
    $st->execute([$cid]);
    return (int)$st->fetchColumn();
}
function unread_count($cid) {
    global $pdo;
    $st = $pdo->prepare('SELECT COUNT(*) FROM notifications WHERE customer_id = ? AND is_read = 0');
    $st->execute([$cid]);
    return (int)$st->fetchColumn();
}
function notify($cid, $message, $link = null) {
    global $pdo;
    $pdo->prepare('INSERT INTO notifications (customer_id, message, link) VALUES (?,?,?)')->execute([$cid, $message, $link]);
}

// Lấy giỏ hàng + kiểm tra tình trạng từng mặt hàng + thông tin cửa hàng
// Mỗi dòng = 1 sản phẩm + 1 ảnh/màu khách đã chọn (image_id)
function get_cart($cid) {
    global $pdo;
      $st = $pdo->prepare('SELECT c.id AS cart_id, c.quantity, c.image_id, c.variant_id,
                                p.id AS product_id, p.user_id AS seller_id, p.name, p.price, p.sale_price, p.stock, p.status, p.image,
                                pi.image_path AS variant_image,
                                (SELECT image_path FROM product_images WHERE product_id = p.id
                                 ORDER BY is_primary DESC, sort_order ASC, id ASC LIMIT 1) AS primary_image,
                                COALESCE(NULLIF(TRIM(u.shop_name), ""), u.username) AS shop_name
                         FROM cart_items c
                         JOIN products p ON p.id = c.product_id
                         LEFT JOIN product_images pi ON pi.id = c.image_id AND pi.product_id = c.product_id
                         LEFT JOIN users_new u ON u.id = p.user_id
                         WHERE c.customer_id = ? ORDER BY p.user_id ASC, c.id DESC');
    $st->execute([$cid]);
    $items = $st->fetchAll();

    // Tồn kho tính theo sản phẩm (các màu khác nhau dùng chung 1 kho)
    $qtyByProduct = [];
    foreach ($items as $it) $qtyByProduct[$it['product_id']] = ($qtyByProduct[$it['product_id']] ?? 0) + (int)$it['quantity'];

    foreach ($items as &$it) {
        $it['problem'] = null;
        if ($it['status'] !== 'active')                              $it['problem'] = 'Sản phẩm đã ngừng bán';
        elseif ($it['stock'] <= 0)                                   $it['problem'] = 'Sản phẩm đã hết hàng';
        elseif ($qtyByProduct[$it['product_id']] > $it['stock'])     $it['problem'] = 'Chỉ còn ' . $it['stock'] . ' sản phẩm trong kho';

        $effectivePrice = (!empty($it['sale_price']) && $it['sale_price'] > 0 && $it['sale_price'] < $it['price'])
            ? (float)$it['sale_price']
            : (float)$it['price'];
        $it['price'] = $effectivePrice;
        $it['subtotal'] = $effectivePrice * $it['quantity'];

        $raw = $it['variant_image'] ?: ($it['primary_image'] ?: $it['image']);
        $it['image_raw'] = (string)$raw;
        $it['image_url'] = resolve_product_image_url($raw);
    }
    unset($it);
    return $items;
}


// Đã mua hàng = có đơn "Hoàn thành" chứa sản phẩm này.
// (Khi test có thể đổi thành: o.status <> 'cancelled')
function has_purchased($cid, $pid) {
    global $pdo;
    $st = $pdo->prepare("SELECT 1 FROM order_items oi JOIN orders o ON o.id = oi.order_id
                         WHERE o.customer_id = ? AND oi.product_id = ? AND o.status = 'completed' LIMIT 1");
    $st->execute([$cid, $pid]);
    return (bool)$st->fetchColumn();
}

// ---- Địa chỉ: tỉnh/thành -> xã/phường ----
function get_provinces() {
    global $pdo;
    return $pdo->query('SELECT id, full_name FROM provinces ORDER BY name')->fetchAll();
}
function get_wards($provinceId) {
    global $pdo;
    $st = $pdo->prepare('SELECT id, name_with_type AS name FROM wards WHERE province_id = ? ORDER BY name');
    $st->execute([(int)$provinceId]);
    return $st->fetchAll();
}
// Trả về ['ward' => ..., 'province' => ...] nếu xã/phường thuộc đúng tỉnh/thành, ngược lại null
function find_location($provinceId, $wardId) {
    global $pdo;
    $st = $pdo->prepare('SELECT w.name_with_type AS ward, p.full_name AS province
                         FROM wards w JOIN provinces p ON p.id = w.province_id
                         WHERE w.id = ? AND p.id = ?');
    $st->execute([(int)$wardId, (int)$provinceId]);
    return $st->fetch() ?: null;
}
function full_address($street, array $loc) {
    return trim($street) . ', ' . $loc['ward'] . ', ' . $loc['province'];
}


require_once __DIR__ . '/geo_lib.php';
require_once __DIR__ . '/coupon_lib.php';
require_once __DIR__ . '/vnpay_lib.php';
require_once __DIR__ . '/password_reset_lib.php';
