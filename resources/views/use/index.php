<?php
session_start();
require_once 'db.php';

/* ---------- Kiểm tra đăng nhập & quyền ---------- */
if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}
if (!in_array($_SESSION['role'] ?? '', ['seller', 'admin'], true)) {
    session_unset();
    session_destroy();
    header('Location: login.php');
    exit;
}

$uid = (int)$_SESSION['user_id'];

/* ---------- Hàm tiện ích ---------- */
function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function money($n) { return number_format((float)$n, 0, ',', '.') . 'đ'; }
function flash($type, $msg) { $_SESSION['flash'] = ['type' => $type, 'msg' => $msg]; }
function shop_redirect($url) { header('Location: ' . $url); exit; }

/* ---------- Ảnh sản phẩm ---------- */
define('UPLOAD_DIR', __DIR__ . '/uploads/products/');
define('UPLOAD_URL', 'uploads/products/');
define('AVATAR_DIR', __DIR__ . '/uploads/avatars/');
define('AVATAR_URL', 'uploads/avatars/');
const MAX_IMG_SIZE = 3 * 1024 * 1024;   // 3 MB / ảnh
const MAX_IMG_PER_PRODUCT = 8;          // tối đa 8 ảnh / sản phẩm

function ensure_seller_avatar_column(PDO $pdo): bool {
    static $has = null;
    if ($has !== null) return $has;
    try {
        $col = $pdo->query("SHOW COLUMNS FROM `users_new` LIKE 'avatar'")->fetch();
        if (!$col) {
            $pdo->exec("ALTER TABLE `users_new` ADD COLUMN `avatar` VARCHAR(255) NULL AFTER `shop_name`");
            $col = $pdo->query("SHOW COLUMNS FROM `users_new` LIKE 'avatar'")->fetch();
        }
        return $has = (bool)$col;
    } catch (Throwable $e) {
        return $has = false;
    }
}

function seller_avatar_src(?string $fn): ?string {
    $fn = basename((string)$fn);
    if ($fn === '') return null;
    return is_file(AVATAR_DIR . $fn) ? (AVATAR_URL . rawurlencode($fn)) : null;
}

function render_seller_avatar(?string $url, string $name = '', string $cls = 's-avatar-nav'): string {
    $alt = h($name !== '' ? $name : 'Avatar');
    if ($url !== null && $url !== '') {
        return '<span class="s-avatar ' . h($cls) . '"><img src="' . h($url) . '" alt="' . $alt . '" loading="lazy"></span>';
    }
    return '<span class="s-avatar ' . h($cls) . '" aria-label="' . $alt . '">'
         . '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
         . '<path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/>'
         . '<circle cx="12" cy="7" r="4"/>'
         . '</svg></span>';
}

function delete_seller_avatar_file(?string $fn): void {
    $fn = basename((string)$fn);
    if ($fn !== '' && is_file(AVATAR_DIR . $fn)) {
        @unlink(AVATAR_DIR . $fn);
    }
}

function ensure_upload_dir() {
    if (!is_dir(UPLOAD_DIR)) { @mkdir(UPLOAD_DIR, 0755, true); }
    // Chặn chạy file PHP trong thư mục upload (Apache)
    $ht = dirname(UPLOAD_DIR) . '/.htaccess';
    if (is_dir(dirname(UPLOAD_DIR)) && !is_file($ht)) {
        @file_put_contents($ht, "php_flag engine off\nRemoveHandler .php .phtml .php3 .php5\nOptions -ExecCGI\n");
    }
}

function normalize_files($key) {
    $out = [];
    if (empty($_FILES[$key]) || !is_array($_FILES[$key]['name'])) return $out;
    foreach ($_FILES[$key]['name'] as $i => $name) {
        if ($_FILES[$key]['error'][$i] === UPLOAD_ERR_NO_FILE) continue;
        $out[] = [
            'name'     => $name,
            'tmp_name' => $_FILES[$key]['tmp_name'][$i],
            'error'    => $_FILES[$key]['error'][$i],
            'size'     => $_FILES[$key]['size'][$i],
        ];
    }
    return $out;
}

function check_image($file, &$ext) {
    $n = $file['name'];
    if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE || $file['size'] > MAX_IMG_SIZE) {
        return 'Ảnh "' . $n . '" vượt quá 3MB.';
    }
    if ($file['error'] !== UPLOAD_ERR_OK) {
        return 'Ảnh "' . $n . '" tải lên không thành công (mã lỗi ' . $file['error'] . ').';
    }
    $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    if (!isset($allowed[$mime]) || !@getimagesize($file['tmp_name'])) {
        return 'File "' . $n . '" không phải ảnh hợp lệ (chỉ nhận JPG, PNG, WEBP, GIF).';
    }
    $ext = $allowed[$mime];
    return '';
}

function delete_image_file($name) {
    $f = UPLOAD_DIR . basename((string)$name);
    if (is_file($f)) { @unlink($f); }
}

function format_images(array $rows) {
    $out = [];
    foreach ($rows as $r) {
        $out[] = ['id' => (int)$r['id'], 'url' => UPLOAD_URL . rawurlencode($r['image_path']), 'primary' => (int)$r['is_primary'] === 1];
    }
    return $out;
}

function apply_image_changes(PDO $pdo, $pid, array $new_files, array $exts) {
    $warn = '';

    // 1. Xóa ảnh được tick
    $del = array_values(array_filter(array_map('intval', (array)($_POST['delete_images'] ?? []))));
    if ($del) {
        $in = implode(',', array_fill(0, count($del), '?'));
        $stmt = $pdo->prepare("SELECT id, image_path FROM product_images WHERE product_id = ? AND id IN ($in)");
        $stmt->execute(array_merge([$pid], $del));
        foreach ($stmt->fetchAll() as $r) {
            delete_image_file($r['image_path']);
            $pdo->prepare("DELETE FROM product_images WHERE id = ?")->execute([$r['id']]);
        }
    }

    // 2. Lưu ảnh mới
    if ($new_files) {
        ensure_upload_dir();
        $stmt = $pdo->prepare("SELECT COALESCE(MAX(sort_order), 0) FROM product_images WHERE product_id = ?");
        $stmt->execute([$pid]);
        $order = (int)$stmt->fetchColumn();
        $ins = $pdo->prepare("INSERT INTO product_images (product_id, image_path, is_primary, sort_order) VALUES (?, ?, 0, ?)");
        foreach ($new_files as $i => $file) {
            $name = bin2hex(random_bytes(16)) . '.' . $exts[$i];
            if (move_uploaded_file($file['tmp_name'], UPLOAD_DIR . $name)) {
                $ins->execute([$pid, $name, ++$order]);
            } else {
                $warn = ' Một số ảnh không lưu được, hãy kiểm tra quyền ghi của thư mục uploads/products.';
            }
        }
    }

    // 3. Đặt ảnh chính được chọn
    $pri = (int)($_POST['primary_image'] ?? 0);
    if ($pri) {
        $stmt = $pdo->prepare("SELECT id FROM product_images WHERE id = ? AND product_id = ?");
        $stmt->execute([$pri, $pid]);
        if ($stmt->fetch()) {
            $pdo->prepare("UPDATE product_images SET is_primary = 0 WHERE product_id = ?")->execute([$pid]);
            $pdo->prepare("UPDATE product_images SET is_primary = 1 WHERE id = ?")->execute([$pri]);
        }
    }

    // 4. Luôn có đúng 1 ảnh chính nếu sản phẩm có ảnh
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM product_images WHERE product_id = ? AND is_primary = 1");
    $stmt->execute([$pid]);
    if ((int)$stmt->fetchColumn() === 0) {
        $pdo->prepare("UPDATE product_images SET is_primary = 1 WHERE product_id = ? ORDER BY sort_order, id LIMIT 1")->execute([$pid]);
    }
    return $warn;
}

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf'];

$page = in_array($_GET['page'] ?? '', ['stats', 'products', 'categories', 'orders', 'profile'], true) ? $_GET['page'] : 'products';
$dialog_state = null;   // dùng để mở lại hộp thoại khi nhập sai
$dialog_error = '';


/* ---------- Xử lý thêm / sửa / xóa ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, $_POST['csrf'] ?? '')) {
        flash('error', 'Phiên làm việc đã hết hạn. Hãy tải lại trang và thử lại.');
        shop_redirect('index.php');
    }

    $action = $_POST['action'] ?? '';
    $id = (int)($_POST['id'] ?? 0);

    switch ($action) {

case 'order_confirm':
case 'order_complete':
case 'order_cancel':
    $oid = (int)($_POST['order_id'] ?? 0);
    try {
        $pdo->beginTransaction();
        
        // 1. Lấy và khóa dòng đơn hàng để kiểm tra trạng thái hiện tại
        $stmt = $pdo->prepare(
            "SELECT o.id, o.status, o.customer_id 
             FROM orders o
             JOIN order_items oi ON oi.order_id = o.id
             JOIN products p ON p.id = oi.product_id
             WHERE o.id = ? AND p.user_id = ?
             LIMIT 1 FOR UPDATE"
        );
               // 1. Lấy và khóa dòng đơn hàng thuộc đúng người bán này
        $stmt = $pdo->prepare("SELECT id, status, customer_id FROM orders WHERE id = ? AND seller_id = ? FOR UPDATE");
        $stmt->execute([$oid, $uid]);
        $order = $stmt->fetch();


        if (!$order) {
            throw new Exception('Không tìm thấy đơn hàng hoặc đơn không thuộc gian hàng của bạn.');
        }

        // 2. Lấy danh sách sản phẩm trong đơn để hoàn kho nếu hủy
        $stmtItems = $pdo->prepare("SELECT product_id, quantity FROM order_items WHERE order_id = ? FOR UPDATE");
        $stmtItems->execute([$oid]);
        $sellerItems = $stmtItems->fetchAll();

        $insNotif = $pdo->prepare("INSERT INTO notifications (customer_id, message, link) VALUES (?, ?, ?)");

        // 3. KHI NGƯỜI BÁN XÁC NHẬN ĐƠN (pending -> shipping)
        if ($action === 'order_confirm' && $order['status'] === 'pending') {
            $pdo->prepare("UPDATE orders SET status = 'shipping' WHERE id = ?")->execute([$oid]);
            $insNotif->execute([$order['customer_id'], "Đơn hàng #$oid đã được người bán xác nhận và đang giao đến bạn.", "orders.php#order-$oid"]);
            flash('ok', "Đã xác nhận đơn hàng #$oid và chuyển sang trạng thái đang giao.");

        // 4. KHI XÁC NHẬN ĐÃ GIAO XONG (shipping -> completed)
        } elseif ($action === 'order_complete' && $order['status'] === 'shipping') {
            $pdo->prepare("UPDATE orders SET status = 'completed' WHERE id = ?")->execute([$oid]);
            $insNotif->execute([$order['customer_id'], "Đơn hàng #$oid đã giao thành công. Hãy đánh giá sản phẩm nhé!", "orders.php#order-$oid"]);
            flash('ok', "Đơn hàng #$oid đã hoàn thành.");

        // 5. KHI HỦY ĐƠN (pending hoặc shipping -> cancelled): Hoàn kho & báo khách
        } elseif ($action === 'order_cancel' && in_array($order['status'], ['pending', 'shipping'], true)) {
            $restock = $pdo->prepare("UPDATE products SET stock = stock + ? WHERE id = ? AND user_id = ?");
            foreach ($sellerItems as $item) {
                $restock->execute([(int)$item['quantity'], (int)$item['product_id'], $uid]);
            }
            $pdo->prepare("UPDATE orders SET status = 'cancelled' WHERE id = ?")->execute([$oid]);
            $insNotif->execute([$order['customer_id'], "Đơn hàng #$oid đã bị người bán hủy.", "orders.php#order-$oid"]);
            flash('ok', "Đã hủy đơn hàng #$oid và hoàn lại số lượng tồn kho.");
        } else {
            throw new Exception('Thao tác không hợp lệ với trạng thái hiện tại của đơn hàng.');
        }

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        flash('error', $e->getMessage());
    }
    shop_redirect('index.php?page=orders');




    /////

        case 'category_save':
            $f = [
                'id'          => $id,
                'name'        => trim($_POST['name'] ?? ''),
                'description' => trim($_POST['description'] ?? ''),
            ];
            $err = '';
            if ($f['name'] === '') {
                $err = 'Nhập tên danh mục.';
            } elseif (mb_strlen($f['name']) > 100) {
                $err = 'Tên danh mục tối đa 100 ký tự.';
            } elseif (mb_strlen($f['description']) > 255) {
                $err = 'Mô tả tối đa 255 ký tự.';
            } else {
                $stmt = $pdo->prepare("SELECT id FROM categories WHERE user_id = ? AND name = ? AND id <> ?");
                $stmt->execute([$uid, $f['name'], $id]);
                if ($stmt->fetch()) {
                    $err = 'Bạn đã có danh mục tên "' . $f['name'] . '". Hãy dùng tên khác.';
                }
            }
            if ($err) {
                $dialog_error = $err;
                $dialog_state = ['type' => 'category', 'data' => $f];
                break;
            }
            if ($id) {
                $stmt = $pdo->prepare("UPDATE categories SET name = ?, description = ? WHERE id = ? AND user_id = ?");
                $stmt->execute([$f['name'], $f['description'] ?: null, $id, $uid]);
                flash('ok', 'Đã lưu thay đổi danh mục.');
            } else {
                $stmt = $pdo->prepare("INSERT INTO categories (user_id, name, description) VALUES (?, ?, ?)");
                $stmt->execute([$uid, $f['name'], $f['description'] ?: null]);
                flash('ok', 'Đã thêm danh mục "' . $f['name'] . '".');
            }
            shop_redirect('index.php?page=categories');

        case 'category_delete':
            $stmt = $pdo->prepare("DELETE FROM categories WHERE id = ? AND user_id = ?");
            $stmt->execute([$id, $uid]);
            flash('ok', 'Đã xóa danh mục. Sản phẩm thuộc danh mục này chuyển sang "Chưa phân loại".');
            shop_redirect('index.php?page=categories');

        case 'product_save':
            $f = [
                'id'          => $id,
                'name'        => trim($_POST['name'] ?? ''),
                'description' => trim($_POST['description'] ?? ''),
                'price'       => preg_replace('/\D/', '', (string)($_POST['price'] ?? '')),
                'stock'       => preg_replace('/\D/', '', (string)($_POST['stock'] ?? '')),
                'category_id' => (int)($_POST['category_id'] ?? 0),
                'status'      => (($_POST['status'] ?? '') === 'hidden') ? 'hidden' : 'active',
            ];
            $err = '';
            if ($f['name'] === '') {
                $err = 'Nhập tên sản phẩm.';
            } elseif (mb_strlen($f['name']) > 200) {
                $err = 'Tên sản phẩm tối đa 200 ký tự.';
            } elseif ($f['price'] === '') {
                $err = 'Nhập giá bán (chỉ gồm chữ số).';
            } elseif (strlen($f['price']) > 11) {
                $err = 'Giá bán quá lớn. Hãy kiểm tra lại.';
            } elseif ($f['stock'] === '' || strlen($f['stock']) > 7) {
                $err = 'Nhập số lượng tồn kho hợp lệ.';
            } elseif ($f['category_id'] > 0) {
                $stmt = $pdo->prepare("SELECT id FROM categories WHERE id = ? AND user_id = ?");
                $stmt->execute([$f['category_id'], $uid]);
                if (!$stmt->fetch()) {
                    $err = 'Danh mục đã chọn không tồn tại.';
                }
            }

            // --- Kiểm tra ảnh tải lên ---
            $new_files = normalize_files('images');
            $exts = [];
            if (!$err && $id) {
                $stmt = $pdo->prepare("SELECT id FROM products WHERE id = ? AND user_id = ?");
                $stmt->execute([$id, $uid]);
                if (!$stmt->fetch()) { $err = 'Sản phẩm không tồn tại.'; }
            }
            if (!$err && $new_files) {
                $current = [];
                if ($id) {
                    $stmt = $pdo->prepare("SELECT id FROM product_images WHERE product_id = ?");
                    $stmt->execute([$id]);
                    $current = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
                }
                $del_ids = array_map('intval', (array)($_POST['delete_images'] ?? []));
                $remaining = count(array_diff($current, $del_ids));
                if ($remaining + count($new_files) > MAX_IMG_PER_PRODUCT) {
                    $err = 'Mỗi sản phẩm tối đa ' . MAX_IMG_PER_PRODUCT . ' ảnh.';
                }
                foreach ($new_files as $i => $file) {
                    if ($err) break;
                    $ext = '';
                    $err = check_image($file, $ext);
                    $exts[$i] = $ext;
                }
            }

            if ($err) {
                $dialog_error = $err;
                if ($id) {
                    $stmt = $pdo->prepare("SELECT pi.* FROM product_images pi JOIN products p ON p.id = pi.product_id
                                           WHERE pi.product_id = ? AND p.user_id = ? ORDER BY pi.is_primary DESC, pi.sort_order, pi.id");
                    $stmt->execute([$id, $uid]);
                    $f['images'] = format_images($stmt->fetchAll());
                }
                $dialog_state = ['type' => 'product', 'data' => $f];
                break;
            }
            $cat = $f['category_id'] > 0 ? $f['category_id'] : null;
            if ($id) {
                $stmt = $pdo->prepare(
                    "UPDATE products SET name = ?, description = ?, price = ?, stock = ?, category_id = ?, status = ?
                     WHERE id = ? AND user_id = ?"
                );
                $stmt->execute([$f['name'], $f['description'] ?: null, $f['price'], $f['stock'], $cat, $f['status'], $id, $uid]);
                $pid = $id;
                flash('ok', 'Đã lưu thay đổi sản phẩm.');
            } else {
                $stmt = $pdo->prepare(
                    "INSERT INTO products (user_id, category_id, name, description, price, stock, status)
                     VALUES (?, ?, ?, ?, ?, ?, ?)"
                );
                $stmt->execute([$uid, $cat, $f['name'], $f['description'] ?: null, $f['price'], $f['stock'], $f['status']]);
                $pid = (int)$pdo->lastInsertId();
                flash('ok', 'Đã thêm sản phẩm "' . $f['name'] . '".');
            }
            $warn = apply_image_changes($pdo, $pid, $new_files, $exts);
            if ($warn) { flash('error', 'Đã lưu sản phẩm nhưng:' . $warn); }
            shop_redirect('index.php?page=products');

        case 'product_delete':
            $stmt = $pdo->prepare("SELECT pi.image_path FROM product_images pi JOIN products p ON p.id = pi.product_id
                                   WHERE p.id = ? AND p.user_id = ?");
            $stmt->execute([$id, $uid]);
            $old_files = $stmt->fetchAll(PDO::FETCH_COLUMN);
            $stmt = $pdo->prepare("DELETE FROM products WHERE id = ? AND user_id = ?");
            $stmt->execute([$id, $uid]);
            if ($stmt->rowCount() > 0) {   // bảng product_images tự xóa theo (ON DELETE CASCADE)
                foreach ($old_files as $fn) { delete_image_file($fn); }
            }
            flash('ok', 'Đã xóa sản phẩm.');
            shop_redirect('index.php?page=products');

////////

                    case 'profile_save':
            $shop_name      = trim($_POST['shop_name'] ?? '');
            $email          = trim($_POST['email'] ?? '');
            $phone          = trim($_POST['phone'] ?? '');
            $province_id    = (int)($_POST['province_id'] ?? 0);
            $ward_id        = (int)($_POST['ward_id'] ?? 0);
            $address_detail = trim($_POST['address_detail'] ?? '');

            if ($shop_name === '') {
                flash('error', 'Tên gian hàng không được để trống.');
                shop_redirect('index.php?page=profile');
            }
            if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                flash('error', 'Địa chỉ email không hợp lệ.');
                shop_redirect('index.php?page=profile');
            }

            // Kiểm tra trùng email với tài khoản khác trong bảng users_new
            $chk = $pdo->prepare("SELECT id FROM users_new WHERE email = ? AND id <> ?");
            $chk->execute([$email, $uid]);
            if ($chk->fetch()) {
                flash('error', 'Email này đã được sử dụng bởi tài khoản khác.');
                shop_redirect('index.php?page=profile');
            }

            // Đọc hồ sơ JSON hiện tại & avatar hiện tại
            $jsonFile = __DIR__ . '/seller_profiles.json';
            $allProfiles = is_file($jsonFile) ? (json_decode((string)file_get_contents($jsonFile), true) ?: []) : [];
            $curProfile = $allProfiles[(string)$uid] ?? [];
            $hasAvatarCol = ensure_seller_avatar_column($pdo);
            $curDbAvatar = null;
            if ($hasAvatarCol) {
                $stAv = $pdo->prepare("SELECT avatar FROM users_new WHERE id = ?");
                $stAv->execute([$uid]);
                $curDbAvatar = $stAv->fetchColumn() ?: null;
            }
            $oldAvatar = $curDbAvatar ?: ($curProfile['avatar'] ?? null);
            $newAvatar = $oldAvatar;

            // Xử lý tải ảnh đại diện mới hoặc xóa ảnh
            if (!empty($_FILES['avatar']) && ($_FILES['avatar']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                $avExt = '';
                $avErr = check_image($_FILES['avatar'], $avExt);
                if ($avErr !== '') {
                    flash('error', $avErr);
                    shop_redirect('index.php?page=profile');
                }
                ensure_upload_dir();
                if (!is_dir(AVATAR_DIR)) { @mkdir(AVATAR_DIR, 0755, true); }
                $avName = bin2hex(random_bytes(16)) . '.' . $avExt;
                if (!move_uploaded_file($_FILES['avatar']['tmp_name'], AVATAR_DIR . $avName)) {
                    flash('error', 'Không thể lưu ảnh đại diện, hãy kiểm tra quyền ghi thư mục uploads/avatars.');
                    shop_redirect('index.php?page=profile');
                }
                delete_seller_avatar_file($oldAvatar);
                $newAvatar = $avName;
            } elseif (!empty($_POST['remove_avatar'])) {
                delete_seller_avatar_file($oldAvatar);
                $newAvatar = null;
            }

            // 1. Cập nhật shop_name, email (và avatar) vào bảng users_new
            if ($hasAvatarCol) {
                $stmt = $pdo->prepare("UPDATE users_new SET shop_name = ?, email = ?, avatar = ? WHERE id = ?");
                $stmt->execute([$shop_name, $email, $newAvatar, $uid]);
            } else {
                $stmt = $pdo->prepare("UPDATE users_new SET shop_name = ?, email = ? WHERE id = ?");
                $stmt->execute([$shop_name, $email, $uid]);
            }

            // 2. Lưu thông tin địa chỉ, số điện thoại & avatar dự phòng vào file JSON
            $allProfiles[(string)$uid] = [
                'phone'          => $phone,
                'province_id'    => $province_id > 0 ? $province_id : 0,
                'ward_id'        => ($province_id > 0 && $ward_id > 0) ? $ward_id : 0,
                'address_detail' => $address_detail,
                'avatar'         => $newAvatar,
            ];
            file_put_contents($jsonFile, json_encode($allProfiles, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            flash('ok', 'Đã cập nhật hồ sơ gian hàng.');
            shop_redirect('index.php?page=profile');

        case 'password_change':
            $cur_pass = $_POST['current_password'] ?? '';
            $new_pass = $_POST['new_password'] ?? '';
            $cfm_pass = $_POST['confirm_password'] ?? '';

            if ($cur_pass === '' || $new_pass === '' || $cfm_pass === '') {
                flash('error', 'Vui lòng nhập đầy đủ các trường mật khẩu.');
                shop_redirect('index.php?page=profile');
            }
            if (strlen($new_pass) < 6) {
                flash('error', 'Mật khẩu mới phải có ít nhất 6 ký tự.');
                shop_redirect('index.php?page=profile');
            }
            if ($new_pass !== $cfm_pass) {
                flash('error', 'Mật khẩu nhập lại không khớp.');
                shop_redirect('index.php?page=profile');
            }

            // Đọc đúng cột PASSWORD có sẵn của bảng users_new
            $stmt = $pdo->prepare("SELECT PASSWORD FROM users_new WHERE id = ?");
            $stmt->execute([$uid]);
            $row = $stmt->fetch();

            if (!$row || !password_verify($cur_pass, $row['PASSWORD'])) {
                flash('error', 'Mật khẩu hiện tại không chính xác.');
                shop_redirect('index.php?page=profile');
            }

            $hash = password_hash($new_pass, PASSWORD_DEFAULT);
            $pdo->prepare("UPDATE users_new SET PASSWORD = ? WHERE id = ?")->execute([$hash, $uid]);
            flash('ok', 'Đổi mật khẩu thành công.');
            shop_redirect('index.php?page=profile');

        case 'bank_save':
            $bank_id           = (int)($_POST['bank_id'] ?? 0);
            $bank_account_no   = preg_replace('/\s+/', '', trim($_POST['bank_account_no'] ?? ''));
            $bank_account_name = trim($_POST['bank_account_name'] ?? '');

            if ($bank_id <= 0) {
                flash('error', 'Vui lòng chọn ngân hàng.');
                shop_redirect('index.php?page=profile');
            }
            $chkBank = $pdo->prepare("SELECT id FROM banks WHERE id = ?");
            $chkBank->execute([$bank_id]);
            if (!$chkBank->fetch()) {
                flash('error', 'Ngân hàng đã chọn không tồn tại trong hệ thống.');
                shop_redirect('index.php?page=profile');
            }
            if ($bank_account_no === '' || !preg_match('/^[A-Za-z0-9]{4,50}$/', $bank_account_no)) {
                flash('error', 'Số tài khoản phải dài 4–50 ký tự (chỉ gồm chữ hoặc số, không dấu cách).');
                shop_redirect('index.php?page=profile');
            }
            if (mb_strlen($bank_account_name) > 120) {
                flash('error', 'Tên chủ tài khoản tối đa 120 ký tự.');
                shop_redirect('index.php?page=profile');
            }

            $pdo->prepare("UPDATE users_new SET bank_id = ?, bank_account_no = ?, bank_account_name = ? WHERE id = ?")
                ->execute([$bank_id, $bank_account_no, $bank_account_name !== '' ? $bank_account_name : null, $uid]);
            flash('ok', 'Đã lưu thông tin tài khoản ngân hàng nhận thanh toán.');
            shop_redirect('index.php?page=profile');

    }
}

/* ---------- Lấy dữ liệu hiển thị ---------- */
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$stmt = $pdo->prepare(
    "SELECT c.*, COUNT(p.id) AS product_count
     FROM categories c LEFT JOIN products p ON p.category_id = c.id
     WHERE c.user_id = ? GROUP BY c.id ORDER BY c.name"
);
$stmt->execute([$uid]);
$categories = $stmt->fetchAll();

$stmt = $pdo->prepare("SELECT COUNT(*) AS total, COALESCE(SUM(stock <= 5), 0) AS low FROM products WHERE user_id = ?");
$stmt->execute([$uid]);
$sum = $stmt->fetch();
$total_products = (int)$sum['total'];
$low_stock = (int)$sum['low'];

$q = trim($_GET['q'] ?? '');
$cat_filter = $_GET['cat'] ?? '';
$products = [];
if ($page === 'products') {
    $where = ['p.user_id = ?'];
    $params = [$uid];
    if ($q !== '') { $where[] = 'p.name LIKE ?'; $params[] = '%' . $q . '%'; }
    if ($cat_filter === 'none') { $where[] = 'p.category_id IS NULL'; }
    elseif ((int)$cat_filter > 0) { $where[] = 'p.category_id = ?'; $params[] = (int)$cat_filter; }

    $stmt = $pdo->prepare(
        "SELECT p.*, c.name AS category_name FROM products p
         LEFT JOIN categories c ON c.id = p.category_id
         WHERE " . implode(' AND ', $where) . " ORDER BY p.id DESC"
    );
    $stmt->execute($params);
    $products = $stmt->fetchAll();
}
$images_by_product = [];
if ($products) {
    $ids = array_map('intval', array_column($products, 'id'));
    $in = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $pdo->prepare("SELECT * FROM product_images WHERE product_id IN ($in) ORDER BY is_primary DESC, sort_order, id");
    $stmt->execute($ids);
    foreach ($stmt->fetchAll() as $r) { $images_by_product[(int)$r['product_id']][] = $r; }
}
$filtering = ($q !== '' || $cat_filter !== '');
$role_label = $_SESSION['role'] === 'admin' ? 'Quản trị viên' : 'Người bán';


// Lấy thống kê và danh sách đơn hàng của người bán
$stmt = $pdo->prepare(
    "SELECT COUNT(*) AS total_orders,
            COALESCE(SUM(status = 'pending'), 0) AS pending_orders
     FROM orders WHERE seller_id = ?"
);
$stmt->execute([$uid]);
$order_sum = $stmt->fetch();
$total_orders = (int)$order_sum['total_orders'];
$pending_orders = (int)$order_sum['pending_orders'];

$orders = [];
$order_items_map = [];
if ($page === 'orders') {
    $stmt = $pdo->prepare(
        "SELECT * FROM orders
         WHERE seller_id = ?
         ORDER BY FIELD(status, 'pending', 'shipping', 'completed', 'cancelled'), created_at DESC"
    );
    $stmt->execute([$uid]);
    $orders = $stmt->fetchAll();

    if ($orders) {
        $oids = array_map('intval', array_column($orders, 'id'));
        $in = implode(',', array_fill(0, count($oids), '?'));
        $stmt = $pdo->prepare(
            "SELECT oi.*, p.stock AS current_stock FROM order_items oi
             LEFT JOIN products p ON p.id = oi.product_id
             WHERE oi.order_id IN ($in)"
        );
        $stmt->execute($oids);
        $order_rows = $stmt->fetchAll();

        // Ảnh sản phẩm khách đã chọn (order_items.image_path). Đơn cũ chưa có -> dùng ảnh chính của sản phẩm
        $need = [];
        foreach ($order_rows as $it) {
            if (empty($it['image_path'])) $need[(int)$it['product_id']] = true;
        }
        $fallback_img = [];
        if ($need) {
            $pids = array_keys($need);
            $inP = implode(',', array_fill(0, count($pids), '?'));
            $stP = $pdo->prepare("SELECT product_id, image_path FROM product_images WHERE product_id IN ($inP) ORDER BY is_primary DESC, sort_order, id");
            $stP->execute($pids);
            foreach ($stP->fetchAll() as $r) {
                if (!isset($fallback_img[(int)$r['product_id']])) $fallback_img[(int)$r['product_id']] = $r['image_path'];
            }
        }
        foreach ($order_rows as $it) {
            $img = $it['image_path'] ?? '';
            if ($img === '' || $img === null) $img = $fallback_img[(int)$it['product_id']] ?? '';
            $it['thumb_url'] = $img === '' ? '' : ((str_starts_with($img, 'http')) ? $img : UPLOAD_URL . rawurlencode(basename($img)));
            $order_items_map[(int)$it['order_id']][] = $it;
        }
    }
}



// Thông tin cơ bản cho thanh điều hướng người bán (hiển thị ở mọi tab)
$hasAvatarCol = ensure_seller_avatar_column($pdo);
$navCols = 'id, username, email, shop_name, bank_id, bank_account_no, bank_account_name' . ($hasAvatarCol ? ', avatar' : '');
$stmtNav = $pdo->prepare("SELECT $navCols FROM users_new WHERE id = ?");
$stmtNav->execute([$uid]);
$sellerNav = $stmtNav->fetch() ?: ['id' => $uid, 'username' => $_SESSION['username'] ?? '', 'email' => '', 'shop_name' => ''];
$jsonFile = __DIR__ . '/seller_profiles.json';
$allProfiles = is_file($jsonFile) ? (json_decode((string)file_get_contents($jsonFile), true) ?: []) : [];
$extra = $allProfiles[(string)$uid] ?? [];
$sellerAvatarFile = $sellerNav['avatar'] ?? ($extra['avatar'] ?? null);
$sellerAvatarUrl = seller_avatar_src($sellerAvatarFile);
$sellerDisplayName = trim((string)($sellerNav['shop_name'] ?? '')) !== '' ? $sellerNav['shop_name'] : $sellerNav['username'];

$seller = null;
$sellerStats = null;
$provinces = [];
$wards = [];
$banksList = [];
if ($page === 'profile') {
    $seller = $sellerNav;
    $seller['avatar']            = $sellerAvatarFile;
    $seller['avatar_url']        = $sellerAvatarUrl;
    $seller['phone']             = $extra['phone'] ?? '';
    $seller['province_id']       = (int)($extra['province_id'] ?? 0);
    $seller['ward_id']           = (int)($extra['ward_id'] ?? 0);
    $seller['address_detail']    = $extra['address_detail'] ?? '';
    $seller['bank_id']           = (int)($sellerNav['bank_id'] ?? 0);
    $seller['bank_account_no']   = (string)($sellerNav['bank_account_no'] ?? '');
    $seller['bank_account_name'] = (string)($sellerNav['bank_account_name'] ?? '');
    $banksList = $pdo->query("SELECT id, bank_code, name FROM banks ORDER BY name ASC")->fetchAll();

    // Thống kê đánh giá, tỷ lệ phản hồi & sản phẩm đang bán của chính người bán này
    $stmtRev = $pdo->prepare(
        "SELECT COUNT(r.id) AS total_reviews,
                ROUND(AVG(r.rating), 1) AS avg_rating,
                COALESCE(SUM(CASE WHEN r.rating >= 4 THEN 1 ELSE 0 END), 0) AS positive_count,
                COALESCE(SUM(CASE WHEN r.rating = 3 THEN 1 ELSE 0 END), 0) AS neutral_count,
                COALESCE(SUM(CASE WHEN r.rating <= 2 THEN 1 ELSE 0 END), 0) AS negative_count
         FROM reviews r
         JOIN products p ON p.id = r.product_id
         WHERE p.user_id = ?"
    );
    $stmtRev->execute([$uid]);
    $revRow = $stmtRev->fetch() ?: [];

    $stmtAct = $pdo->prepare("SELECT COUNT(*) FROM products WHERE user_id = ? AND status = 'active'");
    $stmtAct->execute([$uid]);
    $activeCount = (int)$stmtAct->fetchColumn();

    $respondedOrders = $total_orders - $pending_orders;
    $sellerStats = [
        'active_products'  => $activeCount,
        'total_reviews'    => (int)($revRow['total_reviews'] ?? 0),
        'avg_rating'       => $revRow['avg_rating'] !== null ? (float)$revRow['avg_rating'] : null,
        'positive_count'   => (int)($revRow['positive_count'] ?? 0),
        'neutral_count'    => (int)($revRow['neutral_count'] ?? 0),
        'negative_count'   => (int)($revRow['negative_count'] ?? 0),
        'responded_orders' => $respondedOrders,
        'total_orders'     => $total_orders,
        'response_rate'    => $total_orders > 0 ? (int)round(($respondedOrders / $total_orders) * 100) : null,
    ];

    // Đọc danh sách tỉnh/thành từ bảng provinces (chỉ dùng cột name)
    $provinces = $pdo->query("SELECT id, name FROM provinces ORDER BY name ASC")->fetchAll();

    // Đọc danh sách xã/phường từ bảng wards nếu đã chọn tỉnh/thành
    if ($seller['province_id'] > 0) {
        $stmtW = $pdo->prepare("SELECT id, name FROM wards WHERE province_id = ? ORDER BY name ASC");
        $stmtW->execute([$seller['province_id']]);
        $wards = $stmtW->fetchAll();
    }
}

// Lấy dữ liệu thống kê doanh thu & biểu đồ cho tab stats
$revStats = ['completed_rev' => 0, 'shipping_rev' => 0, 'completed_orders' => 0, 'avg_order' => 0];
$dailyChart = [];
$topProducts = [];

if ($page === 'stats') {
    $stRev = $pdo->prepare(
        "SELECT 
            COALESCE(SUM(CASE WHEN status = 'completed' THEN total ELSE 0 END), 0) AS completed_rev,
            COALESCE(SUM(CASE WHEN status = 'shipping' THEN total ELSE 0 END), 0) AS shipping_rev,
            COUNT(CASE WHEN status = 'completed' THEN 1 END) AS completed_orders
         FROM orders WHERE seller_id = ?"
    );
    $stRev->execute([$uid]);
    $rowRev = $stRev->fetch() ?: [];
    $revStats['completed_rev']    = (float)($rowRev['completed_rev'] ?? 0);
    $revStats['shipping_rev']     = (float)($rowRev['shipping_rev'] ?? 0);
    $revStats['completed_orders'] = (int)($rowRev['completed_orders'] ?? 0);
    $revStats['avg_order']        = $revStats['completed_orders'] > 0 
                                    ? ($revStats['completed_rev'] / $revStats['completed_orders']) : 0;

    // Doanh thu 7 ngày gần nhất (đơn đã hoàn thành)
    $stDay = $pdo->prepare(
        "SELECT DATE(created_at) AS d, COALESCE(SUM(total), 0) AS rev
         FROM orders
         WHERE seller_id = ? AND status = 'completed' AND created_at >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)
         GROUP BY DATE(created_at)"
    );
    $stDay->execute([$uid]);
    $dayMap = [];
    foreach ($stDay->fetchAll() as $r) $dayMap[$r['d']] = (float)$r['rev'];

    for ($i = 6; $i >= 0; $i--) {
        $dKey = date('Y-m-d', strtotime("-$i days"));
        $dailyChart[] = [
            'label' => date('d/m', strtotime($dKey)),
            'rev'   => $dayMap[$dKey] ?? 0,
        ];
    }

    // Top 5 sản phẩm bán chạy nhất của shop
    $stTop = $pdo->prepare(
        "SELECT oi.product_name, SUM(oi.quantity) AS total_sold, SUM(oi.price * oi.quantity) AS total_money
         FROM order_items oi
         JOIN orders o ON o.id = oi.order_id
         WHERE o.seller_id = ? AND o.status = 'completed'
         GROUP BY oi.product_id, oi.product_name
         ORDER BY total_sold DESC LIMIT 5"
    );
    $stTop->execute([$uid]);
    $topProducts = $stTop->fetchAll();
}

?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Quản lý gian hàng</title>
    <link rel="icon" type="image/png" sizes="192x192" href="<?= asset('favicon.png') ?>?v=2">
    <link rel="shortcut icon" href="<?= asset('favicon.ico') ?>?v=2">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Be+Vietnam+Pro:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="dashboard.css">
    <style>
        .pcell { display: flex; align-items: center; gap: 12px; }
        .thumb { position: relative; flex: 0 0 52px; width: 52px; height: 52px; border-radius: 8px; overflow: hidden; background: #eef1ef; border: 1px solid #dfe5e2; }
        .thumb img { width: 100%; height: 100%; object-fit: cover; display: block; }
        .thumb-n { position: absolute; right: 2px; bottom: 2px; background: rgba(0,0,0,.65); color: #fff; font-size: 11px; line-height: 1; padding: 2px 5px; border-radius: 99px; }
        .thumb-empty { display: flex; align-items: center; justify-content: center; text-align: center; font-size: 10px; line-height: 1.2; color: #7b8a84; }
        .img-existing, .img-preview { display: flex; flex-wrap: wrap; gap: 10px; margin-bottom: 8px; }
        .img-existing:empty, .img-preview:empty { display: none; }
        .img-item { width: 96px; font-size: 12px; }
        .img-item img, .img-preview img { width: 96px; height: 96px; object-fit: cover; border-radius: 8px; border: 1px solid #dfe5e2; display: block; }
        .img-item label { display: flex; align-items: center; gap: 4px; margin-top: 4px; font-weight: 500; cursor: pointer; }
        .img-item input { width: auto; margin: 0; }
        .img-preview img { width: 64px; height: 64px; }
        .dlg input[type=file] { width: 100%; padding: 8px; }
        .img-zoom { cursor: zoom-in; }
        .thumb.img-zoom:hover, a.img-zoom:hover .oi-thumb { border-color: #1f6f54; box-shadow: 0 0 0 2px rgba(31,111,84,.18); }
        .lb { position: fixed; inset: 0; z-index: 9999; display: none; align-items: center; justify-content: center; background: rgba(15, 23, 42, .88); }
        .lb.open { display: flex; }
        .lb-stage { max-width: 92vw; max-height: 86vh; display: flex; align-items: center; justify-content: center; }
        .lb-stage img { max-width: 92vw; max-height: 86vh; object-fit: contain; background: #fff; border-radius: 10px; box-shadow: 0 10px 40px rgba(0,0,0,.4); }
        .lb button { position: absolute; border: 0; cursor: pointer; color: #fff; background: rgba(255,255,255,.16); width: 46px; height: 46px; border-radius: 50%; font-size: 24px; line-height: 1; transition: background .2s; }
        .lb button:hover { background: rgba(255,255,255,.3); }
        .lb-close { top: 18px; right: 22px; }
        .lb-prev { left: 22px; top: 50%; transform: translateY(-50%); }
        .lb-next { right: 22px; top: 50%; transform: translateY(-50%); }
        .lb-count { position: absolute; bottom: 18px; left: 50%; transform: translateX(-50%); color: #fff; font-size: 14px; background: rgba(0,0,0,.35); padding: 4px 12px; border-radius: 20px; }
    </style>
</head>
<body>
<div class="shell">

    <aside class="side">
        <a class="brand" href="index.php">
            <span class="brand-mark" aria-hidden="true">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 9l1.5-5h15L21 9"/><path d="M4 9v11h16V9"/><path d="M9 20v-6h6v6"/></svg>
            </span>
            <span>Kênh Người Bán<small>Quản lý gian hàng</small></span>
        </a>

                      <nav class="nav" aria-label="Menu chính">
            <a href="index.php?page=stats" <?= $page === 'stats' ? 'aria-current="page"' : '' ?>>
                Doanh thu
            </a>
            <a href="index.php?page=products" <?= $page === 'products' ? 'aria-current="page"' : '' ?>>
                Sản phẩm <span class="count"><?= $total_products ?></span>
            </a>
            <a href="index.php?page=categories" <?= $page === 'categories' ? 'aria-current="page"' : '' ?>>
                Danh mục <span class="count"><?= count($categories) ?></span>
            </a>
            <a href="index.php?page=orders" <?= $page === 'orders' ? 'aria-current="page"' : '' ?>>
                Đơn hàng <span class="count" <?= $pending_orders > 0 ? 'style="background:#dc2626;color:#fff;"' : '' ?>><?= $total_orders ?></span>
            </a>
        </nav>


        <div class="side-user">
            <a href="index.php?page=profile" class="side-user-profile" title="Hồ sơ người bán">
                <?= render_seller_avatar($sellerAvatarUrl, $sellerDisplayName, 's-avatar-nav') ?>
                <div>
                    <strong><?= h($_SESSION['username']) ?> ✎</strong>
                    <span><?= h($role_label) ?></span>
                </div>
            </a>
            <div class="links">
                <a href="../shop.php?id=<?= $uid ?>" target="_blank" rel="noopener">Xem Shop</a>
                <?php if ($_SESSION['role'] === 'admin'): ?><a href="admin.php">Quản trị</a><?php endif; ?>
                <a href="logout.php">Đăng xuất</a>
            </div>
        </div>
    </aside>

    <main class="content">
        <?php if ($flash): ?>
            <div class="alert alert-<?= $flash['type'] === 'ok' ? 'ok' : 'error' ?>" role="status"><?= h($flash['msg']) ?></div>
        <?php endif; ?>

  <?php if ($page === 'stats'): ?>

        <div class="page-head">
            <div>
                <h1>Thống kê & Doanh thu</h1>
                <p>Theo dõi doanh thu thực nhận, đơn hàng hoàn thành và hiệu quả kinh doanh 7 ngày qua.</p>
            </div>
        </div>

        <div class="shop-overview-grid" style="margin-bottom: 24px;">
            <div class="ov-card">
                <span class="ov-label">Doanh thu thực nhận (Hoàn thành)</span>
                <div class="ov-val" style="color:#16a34a; font-size:24px;"><?= money($revStats['completed_rev']) ?></div>
                <small class="muted">Từ <?= $revStats['completed_orders'] ?> đơn đã giao thành công</small>
            </div>
            <div class="ov-card">
                <span class="ov-label">Doanh thu đang giao (Tạm tính)</span>
                <div class="ov-val" style="color:#d97706; font-size:24px;"><?= money($revStats['shipping_rev']) ?></div>
                <small class="muted">Sẽ cộng vào doanh thu khi khách nhận hàng</small>
            </div>
            <div class="ov-card">
                <span class="ov-label">Giá trị trung bình / đơn</span>
                <div class="ov-val" style="font-size:24px;"><?= money($revStats['avg_order']) ?></div>
                <small class="muted">Tỷ lệ hoàn thành: <?= $total_orders > 0 ? round(($revStats['completed_orders'] / $total_orders) * 100) : 0 ?>%</small>
            </div>
        </div>

        <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(360px, 1fr)); gap: 20px; align-items: start;">
            <!-- Biểu đồ doanh thu 7 ngày -->
            <div class="table-wrap" style="padding: 24px;">
                <h2 style="margin-top:0; margin-bottom:6px; font-size:18px;">Biểu đồ doanh thu 7 ngày gần nhất</h2>
                <p class="muted" style="font-size:13px; margin-top:0; margin-bottom:20px;">Tính theo các đơn hàng đã hoàn thành.</p>
                <?php $maxRev = max(1, max(array_column($dailyChart, 'rev'))); ?>
                <div style="display:flex; align-items:flex-end; justify-content:space-between; height:210px; gap:10px; padding-top:24px; border-bottom:1px solid #e2e8f0;">
                    <?php foreach ($dailyChart as $d): 
                        $pct = round(($d['rev'] / $maxRev) * 100);
                    ?>
                        <div style="flex:1; display:flex; flex-direction:column; align-items:center; height:100%; justify-content:flex-end;">
                            <small style="font-size:11px; color:#475569; margin-bottom:6px; font-weight:600;">
                                <?= $d['rev'] > 0 ? number_format($d['rev'] / 1000, 0) . 'k' : '0' ?>
                            </small>
                            <div title="<?= h($d['label'] . ': ' . money($d['rev'])) ?>" 
                                 style="width:100%; max-width:42px; height:<?= max(4, $pct) ?>%; background:<?= $d['rev'] > 0 ? '#16a34a' : '#e2e8f0' ?>; border-radius:6px 6px 0 0; transition:height 0.3s;">
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
                <div style="display:flex; justify-content:space-between; gap:10px; margin-top:8px;">
                    <?php foreach ($dailyChart as $d): ?>
                        <div style="flex:1; text-align:center; font-size:12px; color:#64748b;"><?= h($d['label']) ?></div>
                    <?php endforeach; ?>
                </div>
            </div>

            <!-- Top sản phẩm bán chạy -->
            <div class="table-wrap" style="padding: 24px;">
                <h2 style="margin-top:0; margin-bottom:16px; font-size:18px;">Top sản phẩm bán chạy</h2>
                <?php if (!$topProducts): ?>
                    <p class="muted">Chưa có dữ liệu đơn hàng hoàn thành.</p>
                <?php else: ?>
                    <table>
                        <thead>
                            <tr>
                                <th>Sản phẩm</th>
                                <th class="num">Đã bán</th>
                                <th class="num">Doanh thu</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($topProducts as $tp): ?>
                                <tr>
                                    <td><strong><?= h($tp['product_name']) ?></strong></td>
                                    <td class="num"><?= (int)$tp['total_sold'] ?></td>
                                    <td class="num" style="color:#16a34a; font-weight:600;"><?= money($tp['total_money']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </div>
        </div>

<?php elseif ($page === 'products'): ?>

        <div class="page-head">
            <div>
                <h1>Sản phẩm</h1>
                <p>
                    Bạn có <?= $total_products ?> sản phẩm trong <?= count($categories) ?> danh mục.
                    <?php if ($low_stock > 0): ?><span class="low"><?= $low_stock ?> sản phẩm còn từ 5 cái trở xuống.</span><?php endif; ?>
                </p>
            </div>
            <button type="button" class="btn" data-open="product-dialog">Thêm sản phẩm</button>
        </div>

        <?php if ($total_products > 0): ?>
        <form class="toolbar" method="GET">
            <input type="hidden" name="page" value="products">
            <input type="search" name="q" value="<?= h($q) ?>" placeholder="Tìm theo tên sản phẩm" aria-label="Tìm theo tên sản phẩm">
            <select name="cat" aria-label="Lọc theo danh mục">
                <option value="">Tất cả danh mục</option>
                <option value="none" <?= $cat_filter === 'none' ? 'selected' : '' ?>>Chưa phân loại</option>
                <?php foreach ($categories as $c): ?>
                    <option value="<?= (int)$c['id'] ?>" <?= (string)$cat_filter === (string)$c['id'] ? 'selected' : '' ?>><?= h($c['name']) ?></option>
                <?php endforeach; ?>
            </select>
            <button class="btn btn-ghost" type="submit">Lọc</button>
            <?php if ($filtering): ?><a class="clear" href="index.php?page=products">Xóa bộ lọc</a><?php endif; ?>
        </form>
        <?php endif; ?>

        <?php if (!$products): ?>
            <div class="empty">
                <?php if ($total_products === 0): ?>
                    <h2>Gian hàng chưa có sản phẩm</h2>
                    <p>Thêm sản phẩm đầu tiên để bắt đầu bán hàng.</p>
                    <button type="button" class="btn" data-open="product-dialog">Thêm sản phẩm</button>
                <?php else: ?>
                    <h2>Không tìm thấy sản phẩm phù hợp</h2>
                    <p>Thử đổi từ khóa hoặc bỏ bộ lọc danh mục.</p>
                    <a class="btn btn-ghost" href="index.php?page=products">Xóa bộ lọc</a>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Sản phẩm</th>
                            <th>Danh mục</th>
                            <th class="num">Giá bán</th>
                            <th class="num">Tồn kho</th>
                            <th>Trạng thái</th>
                            <th class="num">Thao tác</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($products as $p):
                        $item = [
                            'id' => (int)$p['id'], 'name' => $p['name'], 'description' => (string)$p['description'],
                            'price' => (string)(int)$p['price'], 'stock' => (string)(int)$p['stock'],
                            'category_id' => $p['category_id'] ? (string)$p['category_id'] : '', 'status' => $p['status'],
                            'images' => format_images($images_by_product[(int)$p['id']] ?? []),
                        ];
                        $imgs = $images_by_product[(int)$p['id']] ?? [];
                    ?>
                        <tr>
                            <td>
                                <div class="pcell">
                                    <?php if ($imgs): ?>
                                        <div class="thumb img-zoom" title="Bấm để xem ảnh lớn" data-images="<?= h(json_encode(array_column($item['images'], 'url'), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) ?>" onclick="openImgViewer(this)">
                                            <img src="<?= h(UPLOAD_URL . rawurlencode($imgs[0]['image_path'])) ?>" alt="<?= h($p['name']) ?>" loading="lazy">
                                            <?php if (count($imgs) > 1): ?><span class="thumb-n">+<?= count($imgs) - 1 ?></span><?php endif; ?>
                                        </div>
                                    <?php else: ?>
                                        <div class="thumb thumb-empty" title="Chưa có ảnh">Chưa<br>có ảnh</div>
                                    <?php endif; ?>
                                    <div>
                                        <div class="pname"><?= h($p['name']) ?></div>
                                        <?php if ($p['description']): ?><div class="pdesc"><?= h($p['description']) ?></div><?php endif; ?>
                                    </div>
                                </div>
                            </td>
                            <td><?= $p['category_name'] ? h($p['category_name']) : '<span class="muted">Chưa phân loại</span>' ?></td>
                            <td class="num"><?= money($p['price']) ?></td>
                            <td class="num">
                                <?php if ((int)$p['stock'] === 0): ?><span class="stock-out">Hết hàng</span>
                                <?php elseif ((int)$p['stock'] <= 5): ?><span class="stock-low">Còn <?= (int)$p['stock'] ?></span>
                                <?php else: ?><?= (int)$p['stock'] ?><?php endif; ?>
                            </td>
                            <td>
                                <?php if ($p['status'] === 'active'): ?><span class="badge badge-on">Đang bán</span>
                                <?php else: ?><span class="badge badge-off">Đang ẩn</span><?php endif; ?>
                            </td>
                            <td>
                                <div class="actions">
                                    <button type="button" class="btn btn-ghost btn-sm" data-open="product-dialog" data-item="<?= h(json_encode($item, JSON_UNESCAPED_UNICODE)) ?>">Sửa</button>
                                    <form method="POST" action="index.php?page=products" data-confirm="<?= h('Xóa sản phẩm "' . $p['name'] . '"? Bạn không thể hoàn tác.') ?>">
                                        <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
                                        <input type="hidden" name="action" value="product_delete">
                                        <input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
                                        <button type="submit" class="btn btn-danger btn-sm">Xóa</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>

<?php elseif ($page === 'categories'): ?>

        <div class="page-head">
            <div>
                <h1>Danh mục</h1>
                <p>Nhóm sản phẩm theo danh mục để khách dễ tìm.</p>
            </div>
            <button type="button" class="btn" data-open="category-dialog">Thêm danh mục</button>
        </div>

        <?php if (!$categories): ?>
            <div class="empty">
                <h2>Chưa có danh mục nào</h2>
                <p>Tạo danh mục đầu tiên, ví dụ "Thời trang" hoặc "Đồ gia dụng".</p>
                <button type="button" class="btn" data-open="category-dialog">Thêm danh mục</button>
            </div>
        <?php else: ?>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Tên danh mục</th>
                            <th>Mô tả</th>
                            <th class="num">Số sản phẩm</th>
                            <th class="num">Thao tác</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($categories as $c):
                        $item = ['id' => (int)$c['id'], 'name' => $c['name'], 'description' => (string)$c['description']];
                        $msg = 'Xóa danh mục "' . $c['name'] . '"?';
                        if ((int)$c['product_count'] > 0) {
                            $msg .= ' ' . (int)$c['product_count'] . ' sản phẩm trong danh mục sẽ chuyển sang "Chưa phân loại".';
                        }
                    ?>
                        <tr>
                            <td class="pname"><?= h($c['name']) ?></td>
                            <td class="muted"><?= $c['description'] ? h($c['description']) : '—' ?></td>
                            <td class="num"><a href="index.php?page=products&amp;cat=<?= (int)$c['id'] ?>"><?= (int)$c['product_count'] ?></a></td>
                            <td>
                                <div class="actions">
                                    <button type="button" class="btn btn-ghost btn-sm" data-open="category-dialog" data-item="<?= h(json_encode($item, JSON_UNESCAPED_UNICODE)) ?>">Sửa</button>
                                    <form method="POST" action="index.php?page=categories" data-confirm="<?= h($msg) ?>">
                                        <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
                                        <input type="hidden" name="action" value="category_delete">
                                        <input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
                                        <button type="submit" class="btn btn-danger btn-sm">Xóa</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>    
        
    
        
<?php elseif ($page === 'orders'): ?>

        <div class="page-head">
            <div>
                <h1>Quản lý đơn hàng</h1>
                <p>
                    Bạn có <?= $total_orders ?> đơn hàng.
                    <?php if ($pending_orders > 0): ?><span class="low">Có <?= $pending_orders ?> đơn đang chờ xác nhận.</span><?php endif; ?>
                </p>
            </div>
        </div>

        <?php if (!$orders): ?>
            <div class="empty">
                <h2>Chưa có đơn hàng nào</h2>
                <p>Khi khách hàng đặt mua sản phẩm của bạn, đơn hàng sẽ xuất hiện tại đây.</p>
            </div>
        <?php else: ?>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Mã đơn</th>
                            <th>Khách hàng & Địa chỉ</th>
                            <th>Sản phẩm đặt mua</th>
                            <th class="num">Tổng tiền</th>
                            <th>Trạng thái</th>
                            <th class="num">Thao tác</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php 
                    $status_text = [
                        'pending'   => 'Chờ xác nhận',
                        'shipping'  => 'Đang giao',
                        'completed' => 'Hoàn thành',
                        'cancelled' => 'Đã hủy',
                    ];
                    foreach ($orders as $o): 
                        $oid = (int)$o['id'];
                        $items = $order_items_map[$oid] ?? [];
                    ?>
                        <tr>
                            <td>
                                <strong>#<?= $oid ?></strong><br>
                                <small class="muted"><?= date('d/m/Y H:i', strtotime($o['created_at'])) ?></small>
                            </td>
                            <td>
                                <strong><?= h($o['receiver_name']) ?></strong> · <?= h($o['phone']) ?><br>
                                <small class="muted"><?= h($o['address']) ?></small>
                                <?php if (!empty($o['note'])): ?>
                                    <br><small style="color:#b45309;">Ghi chú: <?= h($o['note']) ?></small>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php foreach ($items as $it): ?>
                                    <div class="oi-row">
                                        <?php if (!empty($it['thumb_url'])): ?>
                                            <a href="<?= h($it['thumb_url']) ?>" class="img-zoom" title="Bấm để xem ảnh lớn" data-images="<?= h(json_encode([$it['thumb_url']], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) ?>" onclick="openImgViewer(this); return false;">
                                                <img class="oi-thumb" src="<?= h($it['thumb_url']) ?>" alt="<?= h($it['product_name']) ?>" loading="lazy">
                                            </a>
                                        <?php else: ?>
                                            <span class="oi-thumb oi-noimg">📦</span>
                                        <?php endif; ?>
                                        <div>
                                            <?= h($it['product_name']) ?> <strong>× <?= (int)$it['quantity'] ?></strong>
                                            <?php if ($o['status'] === 'pending'): ?>
                                                <br><small class="muted">(Kho còn: <?= (int)$it['current_stock'] ?>)</small>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </td>
                            <td class="num">
                                <strong><?= money($o['total']) ?></strong><br>
                                <?php if (($o['payment_method'] ?? 'cod') === 'bank'): ?>
                                    <?php if (($o['payment_status'] ?? '') === 'paid'): ?>
                                        <small style="color:#16a34a; font-weight:600;">Đã thanh toán (CK)</small>
                                        <?php if (!empty($o['transaction_code'])): ?>
                                            <br><small class="muted" style="font-size:11px;"><?= h($o['transaction_code']) ?></small>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <small style="color:#d97706;">Chưa thanh toán (CK)</small>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <small class="muted">COD</small>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($o['status'] === 'completed'): ?>
                                    <span class="badge badge-on">Hoàn thành</span>
                                <?php elseif ($o['status'] === 'cancelled'): ?>
                                    <span class="badge badge-off">Đã hủy</span>
                                <?php else: ?>
                                    <span class="badge" style="background:#fef3c7;color:#92400e;"><?= h($status_text[$o['status']] ?? $o['status']) ?></span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <div class="actions">
                                    <?php if ($o['status'] === 'pending'): ?>
                                        <form method="POST" action="index.php?page=orders" data-confirm="Xác nhận đơn #<?= $oid ?> và trừ số lượng tồn kho?">
    <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
    <input type="hidden" name="action" value="order_confirm">
    <input type="hidden" name="order_id" value="<?= $oid ?>">
    <button type="submit" class="btn btn-sm" style="white-space: nowrap; padding: 6px 14px; display: inline-flex; align-items: center; justify-content: center;">
        Xác nhận đơn
    </button>
</form>

                                        <form method="POST" action="index.php?page=orders" data-confirm="Hủy đơn hàng #<?= $oid ?>?">
                                            <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
                                            <input type="hidden" name="action" value="order_cancel">
                                            <input type="hidden" name="order_id" value="<?= $oid ?>">
                                            <button type="submit" class="btn btn-danger btn-sm">Hủy</button>
                                        </form>
                                    <?php elseif ($o['status'] === 'shipping'): ?>
                                        <form method="POST" action="index.php?page=orders" data-confirm="Xác nhận khách đã nhận hàng thành công?">
                                            <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
                                            <input type="hidden" name="action" value="order_complete">
                                            <input type="hidden" name="order_id" value="<?= $oid ?>">
                                            <button type="submit" class="btn btn-sm" style="white-space: nowrap; padding: 6px 14px; display: inline-flex; align-items: center; justify-content: center;">Đã giao xong</button>
                                        </form>
                                        <form method="POST" action="index.php?page=orders" data-confirm="Hủy đơn #<?= $oid ?> và hoàn lại tồn kho?">
                                            <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
                                            <input type="hidden" name="action" value="order_cancel">
                                            <input type="hidden" name="order_id" value="<?= $oid ?>">
                                            <button type="submit" class="btn btn-danger btn-sm">Hủy đơn</button>
                                        </form>
                                    <?php else: ?>
                                        <span class="muted">—</span>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
<?php elseif ($page === 'profile' && $seller): ?>

        <div class="page-head">
            <div>
                <h1>Hồ sơ người bán</h1>
                <p>Quản lý thông tin gian hàng, ảnh đại diện, địa chỉ và bảo mật tài khoản.</p>
            </div>
            <a class="btn btn-ghost" href="../shop.php?id=<?= $uid ?>" target="_blank" rel="noopener">Xem trang Shop (Khách hàng)</a>
        </div>

        <?php if ($sellerStats): ?>
        <section class="shop-overview" aria-label="Tổng quan gian hàng">
            <div class="shop-overview-top">
                <div class="shop-overview-id">
                    <?= render_seller_avatar($seller['avatar_url'], $sellerDisplayName, 's-avatar-lg') ?>
                    <div>
                        <h2><?= h($sellerDisplayName) ?></h2>
                        <span class="muted">@<?= h($seller['username']) ?> · <?= $sellerStats['active_products'] ?>/<?= $total_products ?> sản phẩm đang bán</span>
                    </div>
                </div>
                <a class="btn btn-sm" href="index.php?page=products">Quản lý sản phẩm</a>
            </div>

            <div class="shop-overview-grid">
                <div class="ov-card">
                    <span class="ov-label">Đánh giá trung bình</span>
                    <div class="ov-val">
                        <?php if ($sellerStats['total_reviews'] > 0): ?>
                            <span class="ov-star">★ <?= number_format($sellerStats['avg_rating'], 1) ?></span>
                            <small class="muted" style="font-weight:500;">(<?= $sellerStats['total_reviews'] ?> đánh giá)</small>
                        <?php else: ?>
                            <span class="muted" style="font-weight:500;">Chưa có đánh giá</span>
                        <?php endif; ?>
                    </div>
                    <div class="ov-pills">
                        <span class="ov-pill pos">Tích cực: <?= $sellerStats['positive_count'] ?></span>
                        <span class="ov-pill neu">Trung bình: <?= $sellerStats['neutral_count'] ?></span>
                        <span class="ov-pill neg">Tiêu cực: <?= $sellerStats['negative_count'] ?></span>
                    </div>
                </div>
                <div class="ov-card">
                    <span class="ov-label">Tỷ lệ phản hồi đơn hàng</span>
                    <div class="ov-val">
                        <?php if ($sellerStats['response_rate'] !== null): ?>
                            <?= $sellerStats['response_rate'] ?>%
                            <small class="muted" style="display:block;font-size:13px;font-weight:400;">
                                (<?= $sellerStats['responded_orders'] ?>/<?= $sellerStats['total_orders'] ?> đơn đã xử lý)
                            </small>
                        <?php else: ?>
                            <span class="muted" style="font-weight:500;">Chưa có đơn hàng</span>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="ov-card">
                    <span class="ov-label">Sản phẩm & Danh mục</span>
                    <div class="ov-val"><?= $total_products ?> sản phẩm</div>
                    <small class="muted"><?= count($categories) ?> danh mục của shop</small>
                </div>
            </div>

            <div class="ov-cats">
                <span class="muted" style="font-size:13px;font-weight:600;">Danh mục của shop:</span>
                <?php if (!$categories): ?>
                    <span class="muted" style="font-size:13px;">Chưa có danh mục nào. <a href="index.php?page=categories">Tạo danh mục</a></span>
                <?php else: ?>
                    <?php foreach ($categories as $c): ?>
                        <a class="ov-cat-pill" href="index.php?page=products&amp;cat=<?= (int)$c['id'] ?>">
                            <?= h($c['name']) ?> (<?= (int)$c['product_count'] ?>)
                        </a>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </section>
        <?php endif; ?>

        <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(360px, 1fr)); gap: 20px; align-items: start;">
            <!-- Khung 1: Thông tin gian hàng & Địa chỉ -->
            <div class="table-wrap" style="padding: 24px;">
                <h2 style="margin-top:0; margin-bottom:18px; font-size:18px;">Thông tin gian hàng & Địa chỉ</h2>
                <form method="POST" action="index.php?page=profile" enctype="multipart/form-data">
                    <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
                    <input type="hidden" name="action" value="profile_save">

                    <div class="avatar-box">
                        <div id="sellerAvatarPreview">
                            <?= render_seller_avatar($seller['avatar_url'], $sellerDisplayName, 's-avatar-lg') ?>
                        </div>
                        <div class="avatar-box-ctrl">
                            <label for="s-avatar" style="display:block;font-weight:600;font-size:14px;margin-bottom:6px;">Ảnh đại diện Shop</label>
                            <input type="file" id="s-avatar" name="avatar" accept="image/jpeg,image/png,image/webp,image/gif">
                            <div class="hint" style="font-size:12px;color:var(--muted);margin-top:4px;">JPG, PNG, WEBP hoặc GIF (tối đa 3MB).</div>
                            <?php if ($seller['avatar_url']): ?>
                                <label class="avatar-rm">
                                    <input type="checkbox" name="remove_avatar" value="1"> Xóa ảnh đại diện hiện tại
                                </label>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="field">
                        <label>Tên đăng nhập</label>
                        <input type="text" value="<?= h($seller['username']) ?>" disabled style="background:#f3f4f6; color:#6b7280;">
                    </div>

                    <div class="field">
                        <label for="s-shop">Tên gian hàng (Shop)</label>
                        <input type="text" id="s-shop" name="shop_name" value="<?= h($seller['shop_name']) ?>" maxlength="100" required>
                    </div>

                    <div class="row2">
                        <div class="field">
                            <label for="s-email">Email liên hệ</label>
                            <input type="email" id="s-email" name="email" value="<?= h($seller['email']) ?>" maxlength="100" required>
                        </div>
                        <div class="field">
                            <label for="s-phone">Số điện thoại</label>
                            <input type="text" id="s-phone" name="phone" value="<?= h($seller['phone']) ?>" maxlength="20" placeholder="Ví dụ: 0905123456">
                        </div>
                    </div>

                    <div class="field">
                        <label for="s-province">Tỉnh / Thành phố</label>
                        <select id="s-province" name="province_id">
                            <option value="">-- Chọn tỉnh / thành phố --</option>
                            <?php foreach ($provinces as $prov): ?>
                                <option value="<?= (int)$prov['id'] ?>" <?= $seller['province_id'] === (int)$prov['id'] ? 'selected' : '' ?>>
                                    <?= h($prov['name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="field">
                        <label for="s-ward">Xã / Phường</label>
                        <select id="s-ward" name="ward_id" <?= $seller['province_id'] <= 0 ? 'disabled' : '' ?>>
                            <option value=""><?= $seller['province_id'] <= 0 ? '-- Chọn tỉnh / thành phố trước --' : '-- Chọn xã / phường --' ?></option>
                            <?php foreach ($wards as $w): ?>
                                <option value="<?= (int)$w['id'] ?>" <?= $seller['ward_id'] === (int)$w['id'] ? 'selected' : '' ?>>
                                    <?= h($w['name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="field">
                        <label for="s-addr">Số nhà, tên đường</label>
                        <input type="text" id="s-addr" name="address_detail" value="<?= h($seller['address_detail']) ?>" maxlength="255" placeholder="Ví dụ: 12 Lê Lợi">
                    </div>

                    <button type="submit" class="btn" style="width:100%; margin-top:8px;">Lưu thay đổi</button>
                </form>
            </div>

            <!-- Cột phải: Đổi mật khẩu & Tài khoản ngân hàng -->
            <div style="display:flex; flex-direction:column; gap:20px;">
                <!-- Khung 2: Đổi mật khẩu -->
                <div class="table-wrap" style="padding: 24px;">
                    <h2 style="margin-top:0; margin-bottom:18px; font-size:18px;">Đổi mật khẩu</h2>
                    <form method="POST" action="index.php?page=profile">
                        <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
                        <input type="hidden" name="action" value="password_change">

                        <div class="field">
                            <label for="cur-pass">Mật khẩu hiện tại</label>
                            <input type="password" id="cur-pass" name="current_password" required>
                        </div>

                        <div class="field">
                            <label for="new-pass">Mật khẩu mới</label>
                            <input type="password" id="new-pass" name="new_password" minlength="6" placeholder="Ít nhất 6 ký tự" required>
                        </div>

                        <div class="field">
                            <label for="cfm-pass">Nhập lại mật khẩu mới</label>
                            <input type="password" id="cfm-pass" name="confirm_password" minlength="6" required>
                        </div>

                        <button type="submit" class="btn" style="width:100%; margin-top:8px;">Đổi mật khẩu</button>
                    </form>
                </div>

                <!-- Khung 3: Tài khoản ngân hàng nhận thanh toán -->
                <div class="table-wrap" style="padding: 24px;">
                    <div style="display:flex; justify-content:space-between; align-items:center; gap:10px; margin-bottom:14px;">
                        <h2 style="margin:0; font-size:18px;">Tài khoản ngân hàng</h2>
                        <?php if ($seller['bank_id'] > 0 && $seller['bank_account_no'] !== ''): ?>
                            <span class="badge badge-on">Đã cấu hình</span>
                        <?php else: ?>
                            <span class="badge" style="background:var(--warn-bg);color:var(--warn);">Chưa cấu hình</span>
                        <?php endif; ?>
                    </div>
                    <p class="muted" style="font-size:13px; margin-top:0; margin-bottom:16px;">Khách hàng sẽ chuyển khoản đúng số tiền đơn hàng trực tiếp về tài khoản này qua mã VietQR.</p>

                    <form method="POST" action="index.php?page=profile">
                        <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
                        <input type="hidden" name="action" value="bank_save">

                        <div class="field">
                            <label for="s-bank">Ngân hàng</label>
                            <select id="s-bank" name="bank_id" required>
                                <option value="">-- Chọn ngân hàng --</option>
                                <?php foreach ($banksList as $bk): ?>
                                    <option value="<?= (int)$bk['id'] ?>" <?= $seller['bank_id'] === (int)$bk['id'] ? 'selected' : '' ?>>
                                        <?= h($bk['name'] . ' (' . $bk['bank_code'] . ')') ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="field">
                            <label for="s-bank-acc">Số tài khoản</label>
                            <input type="text" id="s-bank-acc" name="bank_account_no" value="<?= h($seller['bank_account_no']) ?>" maxlength="50" placeholder="Ví dụ: 1043973839" required>
                        </div>

                        <div class="field">
                            <label for="s-bank-name">Tên chủ tài khoản (tùy chọn)</label>
                            <input type="text" id="s-bank-name" name="bank_account_name" value="<?= h($seller['bank_account_name']) ?>" maxlength="120" placeholder="Ví dụ: NGUYEN VAN A">
                            <div class="hint">Viết hoa không dấu để hiển thị trên mã VietQR (để trống sẽ tự dùng tên gian hàng).</div>
                        </div>

                        <button type="submit" class="btn" style="width:100%; margin-top:8px;">Lưu tài khoản ngân hàng</button>
                    </form>
                </div>
            </div>
        </div>

        <script>
        (function() {
            var avInp = document.getElementById('s-avatar');
            var avBox = document.getElementById('sellerAvatarPreview');
            if (avInp && avBox) {
                avInp.addEventListener('change', function() {
                    var f = avInp.files && avInp.files[0];
                    if (!f) return;
                    var url = URL.createObjectURL(f);
                    avBox.innerHTML = '<span class="s-avatar s-avatar-lg"><img src="' + url + '" alt="Avatar preview"></span>';
                });
            }

            var provSel = document.getElementById('s-province');
            var wardSel = document.getElementById('s-ward');
            if (!provSel || !wardSel) return;

            provSel.addEventListener('change', function() {
                var pid = this.value;
                wardSel.innerHTML = '<option value="">Đang tải...</option>';
                wardSel.disabled = true;

                if (!pid) {
                    wardSel.innerHTML = '<option value="">-- Chọn tỉnh / thành phố trước --</option>';
                    return;
                }

                fetch('get_wards.php?province_id=' + encodeURIComponent(pid))
                    .then(function(res) { return res.json(); })
                    .then(function(list) {
                        wardSel.innerHTML = '<option value="">-- Chọn xã / phường --</option>';
                        list.forEach(function(item) {
                            var opt = document.createElement('option');
                            opt.value = item.id;
                            opt.textContent = item.name;
                            wardSel.appendChild(opt);
                        });
                        wardSel.disabled = false;
                    })
                    .catch(function() {
                        wardSel.innerHTML = '<option value="">Lỗi tải dữ liệu</option>';
                    });
            });
        })();
        </script>

<?php endif; ?>

    </main>
</div>

<!-- ===== Hộp thoại: sản phẩm ===== -->
<dialog class="dlg" id="product-dialog" data-new-title="Thêm sản phẩm" data-edit-title="Sửa sản phẩm">
    <form class="dlg-form" method="POST" action="index.php?page=products" enctype="multipart/form-data">
        <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
        <input type="hidden" name="action" value="product_save">
        <input type="hidden" name="id" value="">
        <div class="dlg-head">
            <h2 class="dlg-title"></h2>
            <button type="button" class="dlg-close" data-close aria-label="Đóng">&times;</button>
        </div>

        <?php if ($dialog_error && ($dialog_state['type'] ?? '') === 'product'): ?>
            <div class="alert alert-error" role="alert"><?= h($dialog_error) ?></div>
        <?php endif; ?>

        <div class="field">
            <label for="p-name">Tên sản phẩm</label>
            <input type="text" id="p-name" name="name" maxlength="200" required>
        </div>
        <div class="field">
            <label for="p-desc">Mô tả</label>
            <textarea id="p-desc" name="description"></textarea>
        </div>
        <div class="row2">
            <div class="field">
                <label for="p-price">Giá bán (đồng)</label>
                <input type="text" id="p-price" name="price" inputmode="numeric" placeholder="150000" required>
            </div>
            <div class="field">
                <label for="p-stock">Số lượng tồn kho</label>
                <input type="text" id="p-stock" name="stock" inputmode="numeric" value="0" required>
            </div>
        </div>
        <div class="row2">
            <div class="field">
                <label for="p-cat">Danh mục</label>
                <select id="p-cat" name="category_id">
                    <option value="">Chưa phân loại</option>
                    <?php foreach ($categories as $c): ?>
                        <option value="<?= (int)$c['id'] ?>"><?= h($c['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label for="p-status">Trạng thái</label>
                <select id="p-status" name="status">
                    <option value="active">Đang bán</option>
                    <option value="hidden">Ẩn khỏi gian hàng</option>
                </select>
            </div>
        </div>

        <div class="field">
            <label for="p-images">Ảnh sản phẩm</label>
            <div class="img-existing"></div>
            <div class="img-preview"></div>
            <input type="file" id="p-images" name="images[]" accept="image/jpeg,image/png,image/webp,image/gif" multiple>
            <div class="hint">JPG, PNG, WEBP hoặc GIF, tối đa 3MB/ảnh, tối đa <?= MAX_IMG_PER_PRODUCT ?> ảnh. Ảnh đầu tiên được dùng làm ảnh chính nếu bạn chưa chọn.</div>
        </div>

        <div class="dlg-foot">
            <button type="button" class="btn btn-ghost" data-close>Hủy</button>
            <button type="submit" class="btn dlg-submit"></button>
        </div>
    </form>
</dialog>

<!-- ===== Hộp thoại: danh mục ===== -->
<dialog class="dlg" id="category-dialog" data-new-title="Thêm danh mục" data-edit-title="Sửa danh mục">
    <form class="dlg-form" method="POST" action="index.php?page=categories">
        <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
        <input type="hidden" name="action" value="category_save">
        <input type="hidden" name="id" value="">
        <div class="dlg-head">
            <h2 class="dlg-title"></h2>
            <button type="button" class="dlg-close" data-close aria-label="Đóng">&times;</button>
        </div>

        <?php if ($dialog_error && ($dialog_state['type'] ?? '') === 'category'): ?>
            <div class="alert alert-error" role="alert"><?= h($dialog_error) ?></div>
        <?php endif; ?>

        <div class="field">
            <label for="c-name">Tên danh mục</label>
            <input type="text" id="c-name" name="name" maxlength="100" required>
        </div>
        <div class="field">
            <label for="c-desc">Mô tả</label>
            <input type="text" id="c-desc" name="description" maxlength="255">
            <div class="hint">Không bắt buộc.</div>
        </div>

        <div class="dlg-foot">
            <button type="button" class="btn btn-ghost" data-close>Hủy</button>
            <button type="submit" class="btn dlg-submit"></button>
        </div>
    </form>
</dialog>

<script>
function renderImages(dlg, images) {
    var box = dlg.querySelector('.img-existing');
    if (!box) return;
    box.innerHTML = '';
    var prev = dlg.querySelector('.img-preview');
    if (prev) prev.innerHTML = '';
    images.forEach(function (im) {
        var item = document.createElement('div');
        item.className = 'img-item';
        var img = document.createElement('img');
        img.src = im.url; img.alt = '';
        var l1 = document.createElement('label');
        var r = document.createElement('input');
        r.type = 'radio'; r.name = 'primary_image'; r.value = im.id; r.checked = !!im.primary;
        l1.appendChild(r); l1.appendChild(document.createTextNode('Ảnh chính'));
        var l2 = document.createElement('label');
        var c = document.createElement('input');
        c.type = 'checkbox'; c.name = 'delete_images[]'; c.value = im.id;
        l2.appendChild(c); l2.appendChild(document.createTextNode('Xóa ảnh'));
        item.appendChild(img); item.appendChild(l1); item.appendChild(l2);
        box.appendChild(item);
    });
}

var imgInput = document.getElementById('p-images');
if (imgInput) {
    imgInput.addEventListener('change', function () {
        var prev = imgInput.closest('.field').querySelector('.img-preview');
        prev.innerHTML = '';
        Array.prototype.forEach.call(imgInput.files, function (file) {
            var img = document.createElement('img');
            img.src = URL.createObjectURL(file); img.alt = '';
            prev.appendChild(img);
        });
    });
}

function openDialog(dlg, data) {
    var f = dlg.querySelector('form');
    f.reset();
    f.elements['id'].value = data.id || '';
    ['name', 'description', 'price', 'stock', 'category_id', 'status'].forEach(function (k) {
        if (f.elements[k] && data[k] !== undefined && data[k] !== null) f.elements[k].value = data[k];
    });
    renderImages(dlg, data.images || []);
    var editing = !!data.id;
    dlg.querySelector('.dlg-title').textContent = editing ? dlg.dataset.editTitle : dlg.dataset.newTitle;
    dlg.querySelector('.dlg-submit').textContent = editing ? 'Lưu thay đổi' : dlg.dataset.newTitle;
    dlg.showModal();
}

document.querySelectorAll('[data-open]').forEach(function (btn) {
    btn.addEventListener('click', function () {
        var data = btn.dataset.item ? JSON.parse(btn.dataset.item) : {};
        openDialog(document.getElementById(btn.dataset.open), data);
    });
});

document.querySelectorAll('dialog').forEach(function (dlg) {
    dlg.addEventListener('click', function (e) {
        if (e.target === dlg || e.target.hasAttribute('data-close')) dlg.close();
    });
});

document.querySelectorAll('form[data-confirm]').forEach(function (form) {
    form.addEventListener('submit', function (e) {
        if (!confirm(form.dataset.confirm)) e.preventDefault();
    });
});

var openState = <?= json_encode($dialog_state, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;
if (openState) openDialog(document.getElementById(openState.type + '-dialog'), openState.data);
</script>
<div class="lb" id="lb" onclick="if (event.target === this || event.target.classList.contains('lb-stage')) closeImgViewer()" role="dialog" aria-modal="true" aria-label="Xem ảnh sản phẩm">
    <button type="button" class="lb-close" onclick="closeImgViewer()" aria-label="Đóng">×</button>
    <button type="button" class="lb-prev" id="lbPrev" onclick="lbGo(-1)" aria-label="Ảnh trước">‹</button>
    <button type="button" class="lb-next" id="lbNext" onclick="lbGo(1)" aria-label="Ảnh sau">›</button>
    <div class="lb-stage"><img id="lbImg" src="" alt="Ảnh sản phẩm"></div>
    <div class="lb-count" id="lbCount"></div>
</div>
<script>
var lbSrcs = [], lbCur = 0;
function lbRender() {
    document.getElementById('lbImg').src = lbSrcs[lbCur];
    document.getElementById('lbCount').textContent = (lbCur + 1) + ' / ' + lbSrcs.length;
    var multi = lbSrcs.length > 1;
    document.getElementById('lbPrev').style.display = multi ? '' : 'none';
    document.getElementById('lbNext').style.display = multi ? '' : 'none';
    document.getElementById('lbCount').style.display = multi ? '' : 'none';
}
function lbGo(d) { lbCur = (lbCur + d + lbSrcs.length) % lbSrcs.length; lbRender(); }
function openImgViewer(el) {
    try { lbSrcs = JSON.parse(el.getAttribute('data-images') || '[]'); } catch (e) { lbSrcs = []; }
    if (!lbSrcs.length) return;
    lbCur = 0;
    lbRender();
    document.getElementById('lb').classList.add('open');
    document.body.style.overflow = 'hidden';
}
function closeImgViewer() {
    document.getElementById('lb').classList.remove('open');
    document.body.style.overflow = '';
}
document.addEventListener('keydown', function (ev) {
    var lb = document.getElementById('lb');
    if (!lb || !lb.classList.contains('open')) return;
    if (ev.key === 'Escape') closeImgViewer();
    else if (ev.key === 'ArrowLeft' && lbSrcs.length > 1) lbGo(-1);
    else if (ev.key === 'ArrowRight' && lbSrcs.length > 1) lbGo(1);
});
</script>
</body>
</html>