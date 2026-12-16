<?php
session_start();
require_once 'db.php';

if (!isset($_SESSION['user_id'])) { header('Location: login.php'); exit; }
if (!in_array($_SESSION['role'] ?? '', ['seller', 'admin'], true)) { session_unset(); session_destroy(); header('Location: login.php'); exit; }
$uid = (int)$_SESSION['user_id'];

function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function money($n) { return number_format((float)$n, 0, ',', '.') . 'đ'; }
function flash($type, $msg) { $_SESSION['flash'] = ['type' => $type, 'msg' => $msg]; }

if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
$csrf = $_SESSION['csrf'];

$unread_chats = 0;
try {
    $st = $pdo->prepare("SELECT COUNT(*) FROM chat_messages WHERE seller_id = ? AND sender_role = 'customer' AND is_read = 0");
    $st->execute([$uid]);
    $unread_chats = (int)$st->fetchColumn();
} catch (Throwable $e) {}

/* ---------- Xử lý thao tác ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, $_POST['csrf'] ?? '')) { flash('error', 'Phiên làm việc đã hết hạn. Hãy tải lại trang.'); header('Location: coupons.php'); exit; }
    $action = $_POST['action'] ?? '';
    $id = (int)($_POST['id'] ?? 0);

    if ($action === 'coupon_save') {
        $code  = strtoupper(trim($_POST['code'] ?? ''));
        $title = trim($_POST['title'] ?? '');
        $type  = in_array($_POST['discount_type'] ?? '', ['fixed', 'shipping'], true) ? $_POST['discount_type'] : 'percent';
        $value = (int)preg_replace('/\D/', '', $_POST['discount_value'] ?? '0');
        $maxD  = (int)preg_replace('/\D/', '', $_POST['max_discount'] ?? '0');
        $minO  = (int)preg_replace('/\D/', '', $_POST['min_order'] ?? '0');
        $limit = trim($_POST['usage_limit'] ?? '') === '' ? null : max(1, (int)$_POST['usage_limit']);
        $start = trim($_POST['start_at'] ?? '') !== '' ? date('Y-m-d H:i:s', strtotime($_POST['start_at'])) : null;
        $end   = trim($_POST['end_at'] ?? '') !== '' ? date('Y-m-d H:i:s', strtotime($_POST['end_at'])) : null;
        $scope = ($_POST['scope'] ?? 'all') === 'products' ? 'products' : 'all';
        $pids  = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['product_ids'] ?? [])))));

        $err = '';
        if (!preg_match('/^[A-Z0-9]{4,20}$/', $code)) $err = 'Mã giảm giá gồm 4–20 ký tự chữ HOA không dấu hoặc số (ví dụ: SALE10).';
        elseif (mb_strlen($title) > 150) $err = 'Tên chương trình tối đa 150 ký tự.';
        elseif ($type === 'percent' && ($value < 1 || $value > 100)) $err = 'Phần trăm giảm phải từ 1 đến 100.';
        elseif (in_array($type, ['fixed', 'shipping'], true) && $value < 1000) $err = 'Số tiền giảm tối thiểu là 1.000đ.';
        elseif ($start && $end && strtotime($end) <= strtotime($start)) $err = 'Thời gian kết thúc phải sau thời gian bắt đầu.';
        elseif ($scope === 'products' && !$pids) $err = 'Hãy chọn ít nhất một sản phẩm áp dụng mã.';

        if (!$err && $scope === 'products') {
            $in = implode(',', array_fill(0, count($pids), '?'));
            $chk = $pdo->prepare("SELECT id FROM products WHERE user_id = ? AND id IN ($in)");
            $chk->execute(array_merge([$uid], $pids));
            $pids = array_map('intval', array_column($chk->fetchAll(), 'id'));
            if (!$pids) $err = 'Sản phẩm đã chọn không thuộc gian hàng của bạn.';
        }
        if (!$err) {
            $dup = $pdo->prepare('SELECT id FROM coupons WHERE seller_id = ? AND code = ? AND id <> ?');
            $dup->execute([$uid, $code, $id]);
            if ($dup->fetch()) $err = 'Mã "' . $code . '" đã tồn tại trong gian hàng của bạn.';
        }
        if ($err) {
            flash('error', $err);
        } else {
            $maxVal = ($type === 'percent' && $maxD > 0) ? $maxD : null;
            try {
                $pdo->beginTransaction();
                if ($id > 0) {
                    $own = $pdo->prepare('SELECT id FROM coupons WHERE id = ? AND seller_id = ? FOR UPDATE');
                    $own->execute([$id, $uid]);
                    if (!$own->fetch()) throw new Exception('Không tìm thấy mã giảm giá.');
                    $pdo->prepare('UPDATE coupons SET code=?, title=?, discount_type=?, discount_value=?, max_discount=?, min_order=?, usage_limit=?, start_at=?, end_at=? WHERE id=? AND seller_id=?')
                        ->execute([$code, $title ?: null, $type, $value, $maxVal, $minO, $limit, $start, $end, $id, $uid]);
                } else {
                    $pdo->prepare('INSERT INTO coupons (seller_id, code, title, discount_type, discount_value, max_discount, min_order, usage_limit, start_at, end_at) VALUES (?,?,?,?,?,?,?,?,?,?)')
                        ->execute([$uid, $code, $title ?: null, $type, $value, $maxVal, $minO, $limit, $start, $end]);
                    $id = (int)$pdo->lastInsertId();
                }
                $pdo->prepare('DELETE FROM coupon_products WHERE coupon_id = ?')->execute([$id]);
                if ($scope === 'products') {
                    $ins = $pdo->prepare('INSERT INTO coupon_products (coupon_id, product_id) VALUES (?,?)');
                    foreach ($pids as $pid) $ins->execute([$id, $pid]);
                }
                $pdo->commit();
                flash('ok', 'Đã lưu mã giảm giá ' . $code . '. Khách hàng sẽ thấy mã này ở trang sản phẩm.');
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                flash('error', $e->getMessage() ?: 'Không lưu được mã giảm giá.');
            }
        }
    } elseif ($action === 'coupon_toggle') {
        $pdo->prepare("UPDATE coupons SET status = IF(status='active','paused','active') WHERE id = ? AND seller_id = ?")->execute([$id, $uid]);
        flash('ok', 'Đã cập nhật trạng thái mã giảm giá.');
    } elseif ($action === 'coupon_delete') {
        $own = $pdo->prepare('SELECT id FROM coupons WHERE id = ? AND seller_id = ?');
        $own->execute([$id, $uid]);
        if ($own->fetch()) {
            $pdo->prepare('DELETE FROM coupon_products WHERE coupon_id = ?')->execute([$id]);
            $pdo->prepare('DELETE FROM coupons WHERE id = ? AND seller_id = ?')->execute([$id, $uid]);
            flash('ok', 'Đã xóa mã giảm giá.');
        }
    }
    header('Location: coupons.php'); exit;
}

$flash = $_SESSION['flash'] ?? null; unset($_SESSION['flash']);

/* ---------- Dữ liệu ---------- */
$st = $pdo->prepare('SELECT * FROM coupons WHERE seller_id = ? ORDER BY created_at DESC');
$st->execute([$uid]);
$coupons = $st->fetchAll();
$cpProducts = [];
if ($coupons) {
    $ids = array_column($coupons, 'id');
    $in = implode(',', array_fill(0, count($ids), '?'));
    $sp = $pdo->prepare("SELECT cp.coupon_id, p.id, p.name FROM coupon_products cp JOIN products p ON p.id = cp.product_id WHERE cp.coupon_id IN ($in)");
    $sp->execute($ids);
    foreach ($sp->fetchAll() as $r) $cpProducts[(int)$r['coupon_id']][] = ['id' => (int)$r['id'], 'name' => $r['name']];
}
$sp = $pdo->prepare('SELECT id, name FROM products WHERE user_id = ? ORDER BY name');
$sp->execute([$uid]);
$myProducts = $sp->fetchAll();

$hasAvatarCol = true;
$nav = $pdo->prepare('SELECT username, shop_name' . (($pdo->query("SHOW COLUMNS FROM users_new LIKE 'avatar'")->fetch()) ? ', avatar' : ', NULL AS avatar') . ' FROM users_new WHERE id = ?');
$nav->execute([$uid]);
$me = $nav->fetch() ?: ['username' => $_SESSION['username'] ?? '', 'shop_name' => '', 'avatar' => null];
$role_label = ($_SESSION['role'] ?? '') === 'admin' ? 'Quản trị viên' : 'Người bán';
$cnt = $pdo->prepare('SELECT (SELECT COUNT(*) FROM products WHERE user_id = ?) p, (SELECT COUNT(*) FROM categories WHERE user_id = ?) c, (SELECT COUNT(*) FROM orders WHERE seller_id = ?) o');
$cnt->execute([$uid, $uid, $uid]);
$counts = $cnt->fetch();

function coupon_state(array $c): array {
    $now = time();
    if ($c['status'] !== 'active') return ['Tạm dừng', 'badge-off'];
    if (!empty($c['end_at']) && strtotime($c['end_at']) < $now) return ['Hết hạn', 'badge-off'];
    if (!empty($c['start_at']) && strtotime($c['start_at']) > $now) return ['Sắp diễn ra', ''];
    if ($c['usage_limit'] !== null && $c['used_count'] >= $c['usage_limit']) return ['Hết lượt', 'badge-off'];
    return ['Đang chạy', 'badge-on'];
}
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Mã giảm giá</title>
    <link rel="icon" type="image/png" sizes="192x192" href="<?= asset('favicon.png') ?>?v=2">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Be+Vietnam+Pro:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="dashboard.css">
    <style>
        .row2{display:grid;grid-template-columns:1fr 1fr;gap:12px}
        .scope-list{max-height:180px;overflow:auto;border:1px solid var(--line);border-radius:8px;padding:8px 12px}
        .scope-list label{display:flex;gap:8px;align-items:center;font-weight:500;margin:4px 0}
        .scope-list input{width:auto;height:auto}
        .code{font-family:ui-monospace,Consolas,monospace;font-weight:700;background:#FFF7E0;border:1px dashed #E6B422;border-radius:6px;padding:2px 8px}
        .chips{display:flex;flex-wrap:wrap;gap:4px;margin-top:4px}
        .chip{background:#EEF3F1;border-radius:99px;font-size:12px;padding:1px 8px}
    </style>
</head>
<body>
<div class="shell">
    <aside class="side">
        <a class="brand" href="index.php">
            <span class="brand-mark" aria-hidden="true"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 9l1.5-5h15L21 9"/><path d="M4 9v11h16V9"/><path d="M9 20v-6h6v6"/></svg></span>
            <span>Kênh Người Bán<small>Quản lý gian hàng</small></span>
        </a>
        <nav class="nav" aria-label="Menu chính">
            <a href="index.php?page=stats">Doanh thu</a>
            <a href="index.php?page=products">Sản phẩm <span class="count"><?= (int)$counts['p'] ?></span></a>
            <a href="index.php?page=categories">Danh mục <span class="count"><?= (int)$counts['c'] ?></span></a>
            <a href="index.php?page=orders">Đơn hàng <span class="count"><?= (int)$counts['o'] ?></span></a>
            <a href="coupons.php" aria-current="page">Mã giảm giá <span class="count"><?= count($coupons) ?></span></a>
            <a href="index.php?page=messages">Tin nhắn <?php if ($unread_chats > 0): ?><span class="count" style="background:#dc2626;color:#fff;"><?= $unread_chats ?></span><?php endif; ?></a>
        </nav>
        <div class="side-user">
            <a href="index.php?page=profile" class="side-user-profile" title="Hồ sơ người bán">
                <div><strong><?= h($_SESSION['username']) ?> ✎</strong><span><?= h($role_label) ?></span></div>
            </a>
            <div class="links">
                <a href="../shop.php?id=<?= $uid ?>" target="_blank" rel="noopener">Xem Shop</a>
                <a href="logout.php">Đăng xuất</a>
            </div>
        </div>
    </aside>

    <main class="content">
        <?php if ($flash): ?><div class="alert alert-<?= $flash['type'] === 'ok' ? 'ok' : 'error' ?>" role="status"><?= h($flash['msg']) ?></div><?php endif; ?>

        <div class="page-head">
            <div>
                <h1>Mã giảm giá</h1>
                <p>Tạo mã giảm giá cho sản phẩm của bạn. Khách hàng thấy mã ở trang sản phẩm và nhập khi thanh toán.</p>
            </div>
            <button type="button" class="btn" id="btnNew">+ Tạo mã giảm giá</button>
        </div>

        <?php if (!$coupons): ?>
            <div class="empty"><h2>Chưa có mã giảm giá nào</h2><p>Tạo mã đầu tiên để thu hút khách hàng mua sản phẩm của bạn.</p></div>
        <?php else: ?>
        <div class="table-wrap">
            <table>
                <thead><tr><th>Mã</th><th>Ưu đãi</th><th>Áp dụng cho</th><th class="num">Đơn tối thiểu</th><th class="num">Đã dùng</th><th>Hiệu lực</th><th>Trạng thái</th><th class="num">Thao tác</th></tr></thead>
                <tbody>
                <?php foreach ($coupons as $c):
                    [$stLabel, $stCls] = coupon_state($c);
                    $plist = $cpProducts[(int)$c['id']] ?? [];
                    $data = [
                        'id' => (int)$c['id'], 'code' => $c['code'], 'title' => $c['title'], 'type' => $c['discount_type'],
                        'value' => (int)$c['discount_value'], 'max' => (int)$c['max_discount'], 'min' => (int)$c['min_order'],
                        'limit' => $c['usage_limit'], 'start' => $c['start_at'] ? date('Y-m-d\TH:i', strtotime($c['start_at'])) : '',
                        'end' => $c['end_at'] ? date('Y-m-d\TH:i', strtotime($c['end_at'])) : '',
                        'scope' => $plist ? 'products' : 'all', 'pids' => array_column($plist, 'id'),
                    ]; ?>
                    <tr>
                        <td><span class="code"><?= h($c['code']) ?></span><?php if ($c['title']): ?><br><small class="muted"><?= h($c['title']) ?></small><?php endif; ?></td>
                        <td><strong><?= $c['discount_type'] === 'percent' ? (int)$c['discount_value'] . '%' : ($c['discount_type'] === 'shipping' ? 'Ship -' : '') . money($c['discount_value']) ?></strong>
                            <?php if ($c['discount_type'] === 'percent' && $c['max_discount']): ?><br><small class="muted">Tối đa <?= money($c['max_discount']) ?></small><?php endif; ?></td>
                        <td>
                            <?php if (!$plist): ?>Toàn bộ sản phẩm của shop
                            <?php else: ?><?= count($plist) ?> sản phẩm<div class="chips"><?php foreach (array_slice($plist, 0, 3) as $pp): ?><span class="chip"><?= h(mb_strimwidth($pp['name'], 0, 26, '…')) ?></span><?php endforeach; ?><?php if (count($plist) > 3): ?><span class="chip">+<?= count($plist) - 3 ?></span><?php endif; ?></div><?php endif; ?>
                        </td>
                        <td class="num"><?= $c['min_order'] > 0 ? money($c['min_order']) : '—' ?></td>
                        <td class="num"><?= (int)$c['used_count'] ?><?= $c['usage_limit'] !== null ? ' / ' . (int)$c['usage_limit'] : '' ?></td>
                        <td><small><?= $c['start_at'] ? date('d/m/Y H:i', strtotime($c['start_at'])) : 'Ngay' ?><br>→ <?= $c['end_at'] ? date('d/m/Y H:i', strtotime($c['end_at'])) : 'Không giới hạn' ?></small></td>
                        <td><span class="badge <?= $stCls ?>"><?= h($stLabel) ?></span></td>
                        <td>
                            <div class="actions">
                                <button type="button" class="btn btn-ghost btn-sm btn-edit" data-c="<?= h(json_encode($data, JSON_UNESCAPED_UNICODE)) ?>">Sửa</button>
                                <form method="POST"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="coupon_toggle"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
                                    <button class="btn btn-ghost btn-sm" type="submit"><?= $c['status'] === 'active' ? 'Tạm dừng' : 'Bật lại' ?></button></form>
                                <form method="POST" onsubmit="return confirm('Xóa mã <?= h($c['code']) ?>?')"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="coupon_delete"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
                                    <button class="btn btn-danger btn-sm" type="submit">Xóa</button></form>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </main>
</div>

<dialog class="dlg" id="dlg">
    <form method="POST" class="dlg-form" id="cpForm">
        <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
        <input type="hidden" name="action" value="coupon_save">
        <input type="hidden" name="id" id="f_id" value="0">
        <div class="dlg-head"><h2 id="dlgTitle">Tạo mã giảm giá</h2><button type="button" class="dlg-close" id="dlgClose" aria-label="Đóng">×</button></div>

        <div class="row2">
            <div class="field"><label for="f_code">Mã giảm giá</label><input id="f_code" name="code" maxlength="20" placeholder="SALE10" style="text-transform:uppercase" required></div>
            <div class="field"><label for="f_title">Tên chương trình (tuỳ chọn)</label><input id="f_title" name="title" maxlength="150" placeholder="Khuyến mãi cuối năm"></div>
        </div>
        <div class="row2">
            <div class="field"><label for="f_type">Loại giảm</label>
                <select id="f_type" name="discount_type"><option value="percent">Giảm theo phần trăm (%)</option>
<option value="fixed">Giảm số tiền cố định (đ)</option>
<option value="shipping">Giảm phí vận chuyển (đ)</option>
</select></div>
            <div class="field"><label for="f_value" id="lblValue">Phần trăm giảm</label><input id="f_value" name="discount_value" inputmode="numeric" required></div>
        </div>
        <div class="row2">
            <div class="field" id="boxMax"><label for="f_max">Giảm tối đa (đ, tuỳ chọn)</label><input id="f_max" name="max_discount" inputmode="numeric" placeholder="Không giới hạn"></div>
            <div class="field"><label for="f_min">Đơn tối thiểu (đ)</label><input id="f_min" name="min_order" inputmode="numeric" placeholder="0"></div>
        </div>
        <div class="row2">
            <div class="field"><label for="f_start">Bắt đầu</label><input id="f_start" name="start_at" type="datetime-local"></div>
            <div class="field"><label for="f_end">Kết thúc</label><input id="f_end" name="end_at" type="datetime-local"></div>
        </div>
        <div class="field"><label for="f_limit">Tổng số lượt dùng (để trống = không giới hạn)</label><input id="f_limit" name="usage_limit" inputmode="numeric"></div>
        <div class="field">
            <label>Áp dụng cho</label>
            <select name="scope" id="f_scope"><option value="all">Toàn bộ sản phẩm của shop</option><option value="products">Chỉ sản phẩm được chọn</option></select>
            <div class="scope-list" id="scopeList" style="display:none; margin-top:8px;">
                <?php foreach ($myProducts as $p): ?>
                    <label><input type="checkbox" name="product_ids[]" value="<?= (int)$p['id'] ?>"> <?= h($p['name']) ?></label>
                <?php endforeach; ?>
                <?php if (!$myProducts): ?><span class="muted">Bạn chưa có sản phẩm nào.</span><?php endif; ?>
            </div>
            <div class="hint">Mỗi khách chỉ dùng được một mã một lần.</div>
        </div>
        <div style="display:flex; justify-content:flex-end; gap:10px;"><button type="button" class="btn btn-ghost" id="dlgCancel">Hủy</button><button type="submit" class="btn">Lưu mã giảm giá</button></div>
    </form>
</dialog>

<script>
(function () {
    const dlg = document.getElementById('dlg'), $ = id => document.getElementById(id);
    const type = $('f_type'), scope = $('f_scope');
    function sync() {
        $('lblValue').textContent = type.value === 'percent' ? 'Phần trăm giảm (1–100)' : 'Số tiền giảm (đ)';
        $('boxMax').style.display = type.value === 'percent' ? '' : 'none';
        $('scopeList').style.display = scope.value === 'products' ? '' : 'none';
    }
    type.addEventListener('change', sync); scope.addEventListener('change', sync);
    function open(c) {
        $('cpForm').reset();
        $('dlgTitle').textContent = c ? 'Sửa mã giảm giá' : 'Tạo mã giảm giá';
        $('f_id').value = c ? c.id : 0;
        if (c) {
            $('f_code').value = c.code; $('f_title').value = c.title || ''; type.value = c.type; $('f_value').value = c.value;
            $('f_max').value = c.max || ''; $('f_min').value = c.min || ''; $('f_limit').value = c.limit ?? '';
            $('f_start').value = c.start; $('f_end').value = c.end; scope.value = c.scope;
            document.querySelectorAll('#scopeList input').forEach(i => i.checked = c.pids.includes(parseInt(i.value)));
        }
        sync(); dlg.showModal();
    }
    $('btnNew').addEventListener('click', () => open(null));
    document.querySelectorAll('.btn-edit').forEach(b => b.addEventListener('click', () => open(JSON.parse(b.dataset.c))));
    $('dlgClose').addEventListener('click', () => dlg.close()); $('dlgCancel').addEventListener('click', () => dlg.close());
})();
</script>
</body>
</html>
