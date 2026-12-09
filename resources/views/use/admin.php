<?php
session_start();
require_once 'db.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'admin') {
    header('Location: login.php');
    exit;
}

function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function money($n) { return number_format((float)$n, 0, ',', '.') . 'đ'; }
function flash($type, $msg) { $_SESSION['flash'] = ['type' => $type, 'msg' => $msg]; }
function shop_redirect($url) { header('Location: ' . $url); exit; }

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf'];
$uid  = (int)$_SESSION['user_id'];

/* ---------- Xử lý thao tác ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $back = $_POST['back'] ?? 'admin.php';
    if (strpos($back, 'admin.php') !== 0) $back = 'admin.php';

    if (!hash_equals($csrf, $_POST['csrf'] ?? '')) {
        flash('error', 'Phiên làm việc hết hạn, hãy thử lại.');
        shop_redirect($back);
    }
    $action = $_POST['action'] ?? '';
    $id     = (int)($_POST['id'] ?? 0);

    switch ($action) {
        case 'customer_lock':
        case 'customer_unlock':
            $new = $action === 'customer_lock' ? 'locked' : 'active';
            $pdo->prepare("UPDATE customers SET status = ? WHERE id = ?")->execute([$new, $id]);
            flash('ok', ($new === 'locked' ? 'Đã khóa' : 'Đã mở khóa') . " khách hàng #$id.");
            break;

        case 'customer_reset':
            $tmp = substr(bin2hex(random_bytes(6)), 0, 10);
            $pdo->prepare("UPDATE customers SET password = ? WHERE id = ?")
                ->execute([password_hash($tmp, PASSWORD_BCRYPT), $id]);
            flash('ok', "Đã đặt lại mật khẩu khách hàng #$id. Mật khẩu tạm: $tmp (chỉ hiện một lần, hãy gửi cho khách và yêu cầu đổi).");
            break;

        case 'seller_approve':
            $pdo->prepare("UPDATE users_new SET shop_status = 'approved', reject_reason = NULL WHERE id = ? AND role = 'seller'")->execute([$id]);
            flash('ok', "Đã duyệt cửa hàng #$id.");
            break;

        case 'seller_reject':
            $reason = trim($_POST['reason'] ?? '');
            if ($reason === '') {
                flash('error', 'Hãy nhập lý do từ chối.');
                break;
            }
            $pdo->prepare("UPDATE users_new SET shop_status = 'rejected', reject_reason = ? WHERE id = ? AND role = 'seller'")
                ->execute([mb_substr($reason, 0, 255), $id]);
            flash('ok', "Đã từ chối cửa hàng #$id.");
            break;

        case 'seller_lock':
        case 'seller_unlock':
            $new = $action === 'seller_lock' ? 'locked' : 'active';
            $pdo->prepare("UPDATE users_new SET status = ? WHERE id = ? AND role = 'seller'")->execute([$new, $id]);
            flash('ok', ($new === 'locked' ? 'Đã khóa' : 'Đã mở khóa') . " cửa hàng #$id.");
            break;

        case 'bank_save':
            $bankCode = strtoupper(trim($_POST['bank_code'] ?? ''));
            $bankName = trim($_POST['name'] ?? '');
            if ($bankCode === '' || !preg_match('/^[A-Z0-9_-]{2,30}$/', $bankCode)) {
                flash('error', 'Mã ID ngân hàng phải dài 2–30 ký tự (chữ không dấu, số, - hoặc _).');
                break;
            }
            if ($bankName === '' || mb_strlen($bankName) > 150) {
                flash('error', 'Vui lòng nhập tên ngân hàng (tối đa 150 ký tự).');
                break;
            }
            $chk = $pdo->prepare("SELECT id FROM banks WHERE bank_code = ? AND id <> ?");
            $chk->execute([$bankCode, $id]);
            if ($chk->fetch()) {
                flash('error', 'Mã ID ngân hàng "' . $bankCode . '" đã tồn tại.');
                break;
            }
            if ($id > 0) {
                $pdo->prepare("UPDATE banks SET bank_code = ?, name = ? WHERE id = ?")->execute([$bankCode, $bankName, $id]);
                flash('ok', "Đã cập nhật ngân hàng $bankCode.");
            } else {
                $pdo->prepare("INSERT INTO banks (bank_code, name) VALUES (?, ?)")->execute([$bankCode, $bankName]);
                flash('ok', "Đã thêm ngân hàng $bankCode - $bankName.");
            }
            break;

        case 'bank_delete':
            $chkUsed = $pdo->prepare("SELECT COUNT(*) FROM users_new WHERE bank_id = ?");
            $chkUsed->execute([$id]);
            $usedCnt = (int)$chkUsed->fetchColumn();
            if ($usedCnt > 0) {
                flash('error', "Không thể xóa vì đang có $usedCnt người bán sử dụng ngân hàng này.");
                break;
            }
            $pdo->prepare("DELETE FROM banks WHERE id = ?")->execute([$id]);
            flash('ok', "Đã xóa ngân hàng #$id.");
            break;
    }
    shop_redirect($back);
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$page = $_GET['page'] ?? 'dashboard';
if (!in_array($page, ['dashboard', 'customers', 'customer', 'sellers', 'seller', 'banks'], true)) $page = 'dashboard';
$navPage = $page === 'customer' ? 'customers' : ($page === 'seller' ? 'sellers' : $page);

/* ---------- Tiện ích ---------- */
function qs(array $over = []) {
    $q = array_merge($_GET, $over);
    foreach ($q as $k => $v) if ($v === '' || $v === null) unset($q[$k]);
    return 'admin.php?' . http_build_query($q);
}
function pager($total, $per, $pg) {
    $pages = max(1, (int)ceil($total / $per));
    if ($pages <= 1) return '';
    $out = '<div class="pager">';
    if ($pg > 1) $out .= '<a href="' . h(qs(['p' => $pg - 1])) . '">‹ Trước</a>';
    $out .= '<span>Trang ' . $pg . '/' . $pages . '</span>';
    if ($pg < $pages) $out .= '<a href="' . h(qs(['p' => $pg + 1])) . '">Sau ›</a>';
    return $out . '</div>';
}
function back_url() {
    return preg_replace('~^.*?(admin\.php)~', '$1', ltrim($_SERVER['REQUEST_URI'], '/'));
}
function post_form($action, $id, $label, $cls = 'btn btn-sm btn-ghost', $confirm = '') {
    global $csrf;
    return '<form method="post"' . ($confirm ? ' onsubmit="return confirm(\'' . h($confirm) . '\');"' : '') . '>'
        . '<input type="hidden" name="csrf" value="' . h($csrf) . '">'
        . '<input type="hidden" name="action" value="' . h($action) . '">'
        . '<input type="hidden" name="id" value="' . (int)$id . '">'
        . '<input type="hidden" name="back" value="' . h(back_url()) . '">'
        . '<button type="submit" class="' . h($cls) . '">' . h($label) . '</button></form>';
}
$orderLabels = [
    'pending' => 'Chờ xác nhận', 'confirmed' => 'Đã xác nhận', 'shipping' => 'Đang giao',
    'completed' => 'Hoàn thành', 'cancelled' => 'Đã hủy',
];

/* ---------- Số liệu cho sidebar ---------- */
$cntCustomers = (int)$pdo->query("SELECT COUNT(*) FROM customers")->fetchColumn();
$cntPending   = (int)$pdo->query("SELECT COUNT(*) FROM users_new WHERE role='seller' AND shop_status='pending' AND status='active'")->fetchColumn();
$cntSellers   = (int)$pdo->query("SELECT COUNT(*) FROM users_new WHERE role='seller'")->fetchColumn();
$cntBanks     = (int)$pdo->query("SELECT COUNT(*) FROM banks")->fetchColumn();

$per = 12;
$pg  = max(1, (int)($_GET['p'] ?? 1));
$off = ($pg - 1) * $per;

/* ---------- Dữ liệu theo trang ---------- */
if ($page === 'dashboard') {
    $totalProducts = (int)$pdo->query("SELECT COUNT(*) FROM products")->fetchColumn();
    $ordRow = $pdo->query(
        "SELECT COUNT(*) AS total_orders,
                COALESCE(SUM(CASE WHEN status='completed' THEN total ELSE 0 END),0) AS total_rev,
                COALESCE(SUM(CASE WHEN status='pending' THEN 1 ELSE 0 END),0) AS pending_orders
         FROM orders"
    )->fetch() ?: [];
    $totalOrders   = (int)($ordRow['total_orders'] ?? 0);
    $totalRevenue  = (float)($ordRow['total_rev'] ?? 0);
    $pendingOrders = (int)($ordRow['pending_orders'] ?? 0);

    $stDay = $pdo->query(
        "SELECT DATE(created_at) AS d, COALESCE(SUM(total),0) AS rev FROM orders
         WHERE status='completed' AND created_at >= DATE_SUB(CURDATE(), INTERVAL 6 DAY) GROUP BY DATE(created_at)"
    );
    $dayMap = [];
    foreach ($stDay->fetchAll() as $r) $dayMap[$r['d']] = (float)$r['rev'];
    $dailyChart = [];
    for ($i = 6; $i >= 0; $i--) {
        $k = date('Y-m-d', strtotime("-$i days"));
        $dailyChart[] = ['label' => date('d/m', strtotime($k)), 'rev' => $dayMap[$k] ?? 0];
    }
    $maxRev = max(1, max(array_column($dailyChart, 'rev')));

    $pendingShops = $pdo->query(
        "SELECT id, username, shop_name, email, created_at FROM users_new
         WHERE role='seller' AND shop_status='pending' AND status='active' ORDER BY id ASC LIMIT 5"
    )->fetchAll();

    $topShops = $pdo->query(
        "SELECT u.id, u.shop_name, u.username,
                COUNT(DISTINCT o.id) AS order_count,
                COALESCE(SUM(o.total),0) AS revenue
         FROM users_new u
         JOIN orders o ON o.seller_id = u.id AND o.status='completed'
         WHERE u.role='seller' GROUP BY u.id ORDER BY revenue DESC LIMIT 5"
    )->fetchAll();
}

if ($page === 'customers') {
    $q  = trim($_GET['q'] ?? '');
    $st = $_GET['status'] ?? '';
    $where = ['1=1']; $params = [];
    if ($q !== '') {
        $where[] = '(c.full_name LIKE ? OR c.email LIKE ? OR c.phone LIKE ?)';
        array_push($params, "%$q%", "%$q%", "%$q%");
    }
    if (in_array($st, ['active', 'locked'], true)) { $where[] = 'c.status = ?'; $params[] = $st; }
    $whereSql = implode(' AND ', $where);

    $s = $pdo->prepare("SELECT COUNT(*) FROM customers c WHERE $whereSql");
    $s->execute($params);
    $total = (int)$s->fetchColumn();

    $s = $pdo->prepare(
        "SELECT c.id, c.full_name, c.email, c.phone, c.status, c.created_at,
                (SELECT COUNT(*) FROM orders o WHERE o.customer_id = c.id) AS order_count,
                (SELECT COALESCE(SUM(o.total),0) FROM orders o WHERE o.customer_id = c.id AND o.status='completed') AS spent
         FROM customers c WHERE $whereSql ORDER BY c.id DESC LIMIT $per OFFSET $off"
    );
    $s->execute($params);
    $customers = $s->fetchAll();

    $newMonth = (int)$pdo->query("SELECT COUNT(*) FROM customers WHERE created_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01')")->fetchColumn();
    $lockedC  = (int)$pdo->query("SELECT COUNT(*) FROM customers WHERE status='locked'")->fetchColumn();
}

if ($page === 'customer') {
    $cid = (int)($_GET['id'] ?? 0);
    $s = $pdo->prepare("SELECT * FROM customers WHERE id = ?");
    $s->execute([$cid]);
    $cust = $s->fetch();
    if (!$cust) { flash('error', 'Không tìm thấy khách hàng.'); shop_redirect('admin.php?page=customers'); }
    $s = $pdo->prepare(
        "SELECT o.id, o.total, o.status, o.created_at, u.shop_name, u.username
         FROM orders o LEFT JOIN users_new u ON u.id = o.seller_id
         WHERE o.customer_id = ? ORDER BY o.id DESC LIMIT 30"
    );
    $s->execute([$cid]);
    $custOrders = $s->fetchAll();
}

if ($page === 'sellers') {
    $tab = $_GET['tab'] ?? 'pending';
    if (!in_array($tab, ['pending', 'approved', 'locked', 'rejected', 'all'], true)) $tab = 'pending';
    $q = trim($_GET['q'] ?? '');

    $tabCond = [
        'pending'  => "u.shop_status='pending' AND u.status='active'",
        'approved' => "u.shop_status='approved' AND u.status='active'",
        'locked'   => "u.status='locked'",
        'rejected' => "u.shop_status='rejected' AND u.status='active'",
        'all'      => '1=1',
    ][$tab];

    $where = ["u.role='seller'", $tabCond]; $params = [];
    if ($q !== '') {
        $where[] = '(u.shop_name LIKE ? OR u.username LIKE ? OR u.email LIKE ?)';
        array_push($params, "%$q%", "%$q%", "%$q%");
    }
    $whereSql = implode(' AND ', $where);

    $s = $pdo->prepare("SELECT COUNT(*) FROM users_new u WHERE $whereSql");
    $s->execute($params);
    $total = (int)$s->fetchColumn();

    $s = $pdo->prepare(
        "SELECT u.id, u.username, u.email, u.shop_name, u.status, u.shop_status, u.reject_reason, u.created_at,
                (SELECT COUNT(*) FROM products p WHERE p.user_id = u.id) AS product_count,
                (SELECT COUNT(*) FROM orders o WHERE o.seller_id = u.id) AS order_count,
                (SELECT COALESCE(SUM(o.total),0) FROM orders o WHERE o.seller_id = u.id AND o.status='completed') AS revenue
         FROM users_new u WHERE $whereSql ORDER BY u.id DESC LIMIT $per OFFSET $off"
    );
    $s->execute($params);
    $sellers = $s->fetchAll();

    $tc = $pdo->query(
        "SELECT COALESCE(SUM(shop_status='pending' AND status='active'),0) AS pending,
                COALESCE(SUM(shop_status='approved' AND status='active'),0) AS approved,
                COALESCE(SUM(status='locked'),0) AS locked,
                COALESCE(SUM(shop_status='rejected' AND status='active'),0) AS rejected,
                COUNT(*) AS total
         FROM users_new WHERE role='seller'"
    )->fetch();
}

if ($page === 'seller') {
    $sid = (int)($_GET['id'] ?? 0);
    $s = $pdo->prepare("SELECT u.*, b.bank_code, b.name AS bank_name FROM users_new u LEFT JOIN banks b ON b.id = u.bank_id WHERE u.id = ? AND u.role = 'seller'");
    $s->execute([$sid]);
    $sel = $s->fetch();
    if (!$sel) { flash('error', 'Không tìm thấy cửa hàng.'); shop_redirect('admin.php?page=sellers'); }

    $s = $pdo->prepare(
        "SELECT COUNT(*) AS orders,
                COALESCE(SUM(CASE WHEN status='completed' THEN total ELSE 0 END),0) AS revenue,
                COALESCE(SUM(CASE WHEN status IN ('confirmed','shipping') THEN total ELSE 0 END),0) AS inflight
         FROM orders WHERE seller_id = ?"
    );
    $s->execute([$sid]);
    $selStats = $s->fetch();

    $s = $pdo->prepare("SELECT id, name, price, stock, status FROM products WHERE user_id = ? ORDER BY id DESC LIMIT 30");
    $s->execute([$sid]);
    $selProducts = $s->fetchAll();

    $s = $pdo->prepare(
        "SELECT o.id, o.total, o.status, o.created_at, c.full_name
         FROM orders o LEFT JOIN customers c ON c.id = o.customer_id
         WHERE o.seller_id = ? ORDER BY o.id DESC LIMIT 10"
    );
    $s->execute([$sid]);
    $selOrders = $s->fetchAll();
}

if ($page === 'banks') {
    $q = trim($_GET['q'] ?? '');
    $where = ['1=1']; $params = [];
    if ($q !== '') {
        $where[] = '(b.bank_code LIKE ? OR b.name LIKE ?)';
        array_push($params, "%$q%", "%$q%");
    }
    $whereSql = implode(' AND ', $where);
    $s = $pdo->prepare("SELECT COUNT(*) FROM banks b WHERE $whereSql");
    $s->execute($params);
    $total = (int)$s->fetchColumn();

    $s = $pdo->prepare(
        "SELECT b.*, (SELECT COUNT(*) FROM users_new u WHERE u.bank_id = b.id) AS seller_count
         FROM banks b WHERE $whereSql ORDER BY b.id DESC LIMIT $per OFFSET $off"
    );
    $s->execute($params);
    $banks = $s->fetchAll();
}

function shop_badge($row) {
    if ($row['status'] === 'locked')          return '<span class="badge badge-bad">Bị khóa</span>';
    if ($row['shop_status'] === 'pending')    return '<span class="badge badge-warn">Chờ duyệt</span>';
    if ($row['shop_status'] === 'rejected')   return '<span class="badge badge-bad">Bị từ chối</span>';
    return '<span class="badge badge-on">Đang hoạt động</span>';
}
function order_badge($status, $labels) {
    $cls = ['completed' => 'badge-on', 'cancelled' => 'badge-bad', 'pending' => 'badge-warn'][$status] ?? 'badge-off';
    return '<span class="badge ' . $cls . '">' . h($labels[$status] ?? $status) . '</span>';
}
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Quản trị sàn</title>
    <link rel="icon" type="image/png" sizes="192x192" href="<?= asset('favicon.png') ?>?v=2">
    <link rel="shortcut icon" href="<?= asset('favicon.ico') ?>?v=2">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Be+Vietnam+Pro:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="dashboard.css">
    <style>
        .badge-warn{background:var(--warn-bg);color:var(--warn)}
        .badge-bad{background:var(--danger-bg);color:var(--danger)}
        .nav .count.alert-count{background:#dc2626;color:#fff;border-radius:4px;padding:0 6px}
        .tabs{display:flex;gap:6px;flex-wrap:wrap;margin-bottom:16px}
        .tabs a{padding:8px 14px;border-radius:99px;border:1px solid var(--line);background:var(--white);color:var(--ink);text-decoration:none;font-size:14px;font-weight:500}
        .tabs a:hover{background:var(--green-soft)}
        .tabs a.on{background:var(--green);border-color:var(--green);color:#fff;font-weight:600}
        .tabs .n{opacity:.75;margin-left:6px}
        .pager{display:flex;gap:16px;align-items:center;justify-content:center;padding:16px;font-size:14px;color:var(--muted)}
        .pager a{font-weight:600;text-decoration:none}
        .grid2{display:grid;grid-template-columns:1.4fr 1fr;gap:20px;margin-bottom:24px}
        .card{background:var(--white);border:1px solid var(--line);border-radius:10px;padding:24px}
        .card h2{margin:0 0 4px;font-size:18px}
        .card .sub{margin:0 0 18px;font-size:13px;color:var(--muted)}
        .card table{min-width:0}
        .back{display:inline-block;margin-bottom:14px;font-size:14px;text-decoration:none}
        .reason{font-size:13px;color:var(--danger);margin-top:2px}
        .info-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:14px;margin-bottom:20px}
        .section-gap{margin-bottom:24px}
        .section-title{padding:16px 20px;border-bottom:1px solid var(--line);font-weight:700;font-size:16px}
        @media(max-width:900px){.grid2{grid-template-columns:1fr}}
    </style>
</head>
<body>
<div class="shell">
    <aside class="side">
        <a class="brand" href="admin.php">
            <span class="brand-mark" aria-hidden="true">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3l8 3v6c0 4.5-3.2 8-8 9-4.8-1-8-4.5-8-9V6l8-3z"/><path d="M9 12l2 2 4-4"/></svg>
            </span>
            <span>Quản Trị Sàn<small>Khách hàng &amp; người bán</small></span>
        </a>
        <nav class="nav" aria-label="Menu quản trị">
            <a href="admin.php?page=dashboard" <?= $navPage === 'dashboard' ? 'aria-current="page"' : '' ?>>Tổng quan</a>
            <a href="admin.php?page=customers" <?= $navPage === 'customers' ? 'aria-current="page"' : '' ?>>
                Khách hàng <span class="count"><?= $cntCustomers ?></span>
            </a>
            <a href="admin.php?page=sellers" <?= $navPage === 'sellers' ? 'aria-current="page"' : '' ?>>
                Người bán <span class="count<?= $cntPending > 0 ? ' alert-count' : '' ?>"><?= $cntPending > 0 ? $cntPending . ' chờ duyệt' : $cntSellers ?></span>
            </a>
            <a href="admin.php?page=banks" <?= $navPage === 'banks' ? 'aria-current="page"' : '' ?>>
                Ngân hàng <span class="count"><?= $cntBanks ?></span>
            </a>
        </nav>
        <div class="side-user">
            <strong><?= h($_SESSION['username']) ?></strong>
            <span>Quản trị viên</span>
            <div class="links">
                <a href="../index.php" target="_blank">Xem sàn</a>
                <a href="logout.php">Đăng xuất</a>
            </div>
        </div>
    </aside>

    <main class="content">
        <?php if ($flash): ?>
            <div class="alert alert-<?= $flash['type'] === 'ok' ? 'ok' : 'error' ?>"><?= h($flash['msg']) ?></div>
        <?php endif; ?>

<?php /* ======================= TỔNG QUAN ======================= */ if ($page === 'dashboard'): ?>
        <div class="page-head">
            <div>
                <h1>Tổng quan toàn sàn</h1>
                <p>Doanh thu, đơn hàng và những việc cần xử lý.</p>
            </div>
        </div>

        <div class="shop-overview-grid" style="grid-template-columns:repeat(auto-fit,minmax(210px,1fr));margin-bottom:24px">
            <div class="ov-card">
                <span class="ov-label">Doanh thu toàn sàn</span>
                <div class="ov-val" style="color:var(--ok)"><?= money($totalRevenue) ?></div>
                <small class="muted">Đơn đã hoàn thành</small>
            </div>
            <div class="ov-card">
                <span class="ov-label">Đơn hàng</span>
                <div class="ov-val"><?= $totalOrders ?> đơn</div>
                <small class="muted"><?= $pendingOrders ?> đơn chờ xác nhận</small>
            </div>
            <div class="ov-card">
                <span class="ov-label">Người bán</span>
                <div class="ov-val"><?= $cntSellers ?> shop</div>
                <small class="<?= $cntPending > 0 ? 'low' : 'muted' ?>"><?= $cntPending ?> shop chờ duyệt · <?= $totalProducts ?> sản phẩm</small>
            </div>
            <div class="ov-card">
                <span class="ov-label">Khách hàng</span>
                <div class="ov-val"><?= $cntCustomers ?> tài khoản</div>
                <small class="muted">Người mua hàng</small>
            </div>
        </div>

        <div class="grid2">
            <div class="card">
                <h2>Doanh thu 7 ngày gần nhất</h2>
                <p class="sub">Tổng hợp từ mọi cửa hàng, tính theo đơn đã hoàn thành.</p>
                <div style="display:flex;align-items:flex-end;justify-content:space-between;height:200px;gap:14px;padding-top:24px;border-bottom:1px solid var(--line)">
                    <?php foreach ($dailyChart as $d): $pct = round(($d['rev'] / $maxRev) * 100); ?>
                        <div style="flex:1;display:flex;flex-direction:column;align-items:center;height:100%;justify-content:flex-end">
                            <small style="font-size:12px;color:var(--muted);margin-bottom:6px;font-weight:600"><?= $d['rev'] > 0 ? number_format($d['rev'] / 1000, 0, ',', '.') . 'k' : '0' ?></small>
                            <div title="<?= h($d['label'] . ': ' . money($d['rev'])) ?>" style="width:100%;max-width:54px;height:<?= max(4, $pct) ?>%;background:<?= $d['rev'] > 0 ? '#16a34a' : '#E6EBE9' ?>;border-radius:6px 6px 0 0"></div>
                        </div>
                    <?php endforeach; ?>
                </div>
                <div style="display:flex;justify-content:space-between;gap:14px;margin-top:8px">
                    <?php foreach ($dailyChart as $d): ?>
                        <div style="flex:1;text-align:center;font-size:12px;color:var(--muted)"><?= h($d['label']) ?></div>
                    <?php endforeach; ?>
                </div>
            </div>

            <div class="card">
                <h2>Cửa hàng chờ duyệt</h2>
                <p class="sub">Xử lý sớm để người bán bắt đầu kinh doanh.</p>
                <?php if (!$pendingShops): ?>
                    <p class="muted" style="margin:0">Không có cửa hàng nào đang chờ.</p>
                <?php else: ?>
                    <table>
                        <tbody>
                        <?php foreach ($pendingShops as $p): ?>
                            <tr>
                                <td>
                                    <a class="pname" href="admin.php?page=seller&id=<?= (int)$p['id'] ?>"><?= h($p['shop_name'] ?: $p['username']) ?></a>
                                    <div class="muted" style="font-size:13px"><?= h($p['email']) ?></div>
                                </td>
                                <td class="num">
                                    <div class="actions"><?= post_form('seller_approve', $p['id'], 'Duyệt', 'btn btn-sm') ?></div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                    <?php if ($cntPending > 5): ?><p style="margin:12px 0 0"><a href="admin.php?page=sellers&tab=pending">Xem tất cả <?= $cntPending ?> shop chờ duyệt →</a></p><?php endif; ?>
                <?php endif; ?>
            </div>
        </div>

        <div class="table-wrap">
            <div class="section-title">Top cửa hàng theo doanh thu</div>
            <table>
                <thead><tr><th>Cửa hàng</th><th class="num">Đơn hoàn thành</th><th class="num">Doanh thu</th></tr></thead>
                <tbody>
                <?php if (!$topShops): ?>
                    <tr><td colspan="3" class="muted" style="text-align:center;padding:32px">Chưa có đơn hoàn thành.</td></tr>
                <?php endif; ?>
                <?php foreach ($topShops as $t): ?>
                    <tr>
                        <td><a class="pname" href="admin.php?page=seller&id=<?= (int)$t['id'] ?>"><?= h($t['shop_name'] ?: $t['username']) ?></a></td>
                        <td class="num"><?= (int)$t['order_count'] ?></td>
                        <td class="num"><?= money($t['revenue']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>

<?php /* ======================= KHÁCH HÀNG ======================= */ elseif ($page === 'customers'): ?>
        <div class="page-head">
            <div>
                <h1>Khách hàng</h1>
                <p>Tìm, xem lịch sử mua hàng, khóa hoặc mở khóa tài khoản người mua.</p>
            </div>
        </div>

        <div class="shop-overview-grid" style="grid-template-columns:repeat(auto-fit,minmax(190px,1fr));margin-bottom:20px">
            <div class="ov-card"><span class="ov-label">Tổng khách hàng</span><div class="ov-val"><?= $cntCustomers ?></div></div>
            <div class="ov-card"><span class="ov-label">Đăng ký trong tháng này</span><div class="ov-val"><?= $newMonth ?></div></div>
            <div class="ov-card"><span class="ov-label">Đang bị khóa</span><div class="ov-val <?= $lockedC ? 'stock-out' : '' ?>"><?= $lockedC ?></div></div>
        </div>

        <form class="toolbar" method="get">
            <input type="hidden" name="page" value="customers">
            <input type="search" name="q" value="<?= h($q) ?>" placeholder="Tìm theo tên, email hoặc số điện thoại">
            <select name="status">
                <option value="">Mọi trạng thái</option>
                <option value="active" <?= $st === 'active' ? 'selected' : '' ?>>Hoạt động</option>
                <option value="locked" <?= $st === 'locked' ? 'selected' : '' ?>>Bị khóa</option>
            </select>
            <button class="btn" type="submit">Lọc</button>
            <?php if ($q !== '' || $st !== ''): ?><a class="clear" href="admin.php?page=customers">Xóa lọc</a><?php endif; ?>
        </form>

        <?php if (!$customers): ?>
            <div class="empty"><h2>Không có khách hàng phù hợp</h2><p>Thử đổi từ khóa hoặc bộ lọc.</p></div>
        <?php else: ?>
        <div class="table-wrap">
            <table>
                <thead>
                    <tr><th>ID</th><th>Khách hàng</th><th>SĐT</th><th>Ngày đăng ký</th><th class="num">Đơn</th><th class="num">Đã chi tiêu</th><th>Trạng thái</th><th class="num">Thao tác</th></tr>
                </thead>
                <tbody>
                <?php foreach ($customers as $c): ?>
                    <tr>
                        <td>#<?= (int)$c['id'] ?></td>
                        <td>
                            <a class="pname" href="admin.php?page=customer&id=<?= (int)$c['id'] ?>"><?= h($c['full_name']) ?></a>
                            <div class="muted" style="font-size:13px"><?= h($c['email']) ?></div>
                        </td>
                        <td><?= h($c['phone'] ?: '—') ?></td>
                        <td><?= h(date('d/m/Y', strtotime($c['created_at']))) ?></td>
                        <td class="num"><?= (int)$c['order_count'] ?></td>
                        <td class="num"><?= money($c['spent']) ?></td>
                        <td><?= $c['status'] === 'locked' ? '<span class="badge badge-bad">Bị khóa</span>' : '<span class="badge badge-on">Hoạt động</span>' ?></td>
                        <td>
                            <div class="actions">
                                <a class="btn btn-sm btn-ghost" href="admin.php?page=customer&id=<?= (int)$c['id'] ?>">Xem</a>
                                <?php if ($c['status'] === 'locked'): ?>
                                    <?= post_form('customer_unlock', $c['id'], 'Mở khóa') ?>
                                <?php else: ?>
                                    <?= post_form('customer_lock', $c['id'], 'Khóa', 'btn btn-sm btn-danger', 'Khóa tài khoản khách hàng này? Họ sẽ không đăng nhập được.') ?>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?= pager($total, $per, $pg) ?>
        </div>
        <?php endif; ?>

<?php /* ======================= CHI TIẾT KHÁCH ======================= */ elseif ($page === 'customer'): ?>
        <a class="back" href="admin.php?page=customers">← Danh sách khách hàng</a>
        <div class="page-head">
            <div>
                <h1><?= h($cust['full_name']) ?></h1>
                <p><?= h($cust['email']) ?> · <?= h($cust['phone'] ?: 'chưa có SĐT') ?></p>
            </div>
            <div class="actions">
                <?= post_form('customer_reset', $cust['id'], 'Đặt lại mật khẩu', 'btn btn-ghost', 'Đặt lại mật khẩu cho khách này?') ?>
                <?php if (($cust['status'] ?? 'active') === 'locked'): ?>
                    <?= post_form('customer_unlock', $cust['id'], 'Mở khóa', 'btn') ?>
                <?php else: ?>
                    <?= post_form('customer_lock', $cust['id'], 'Khóa tài khoản', 'btn btn-danger', 'Khóa tài khoản khách hàng này?') ?>
                <?php endif; ?>
            </div>
        </div>

        <div class="info-grid">
            <div class="ov-card"><span class="ov-label">Trạng thái</span><div class="ov-val"><?= ($cust['status'] ?? 'active') === 'locked' ? 'Bị khóa' : 'Hoạt động' ?></div></div>
            <div class="ov-card"><span class="ov-label">Ngày đăng ký</span><div class="ov-val"><?= h(date('d/m/Y', strtotime($cust['created_at']))) ?></div></div>
            <div class="ov-card"><span class="ov-label">Địa chỉ</span><div style="font-weight:600"><?= h($cust['address'] ?: '—') ?></div></div>
        </div>

        <div class="table-wrap">
            <div class="section-title">Lịch sử đơn hàng (30 đơn gần nhất)</div>
            <table>
                <thead><tr><th>Mã đơn</th><th>Cửa hàng</th><th>Ngày đặt</th><th class="num">Tổng tiền</th><th>Trạng thái</th></tr></thead>
                <tbody>
                <?php if (!$custOrders): ?><tr><td colspan="5" class="muted" style="text-align:center;padding:32px">Khách chưa có đơn hàng.</td></tr><?php endif; ?>
                <?php foreach ($custOrders as $o): ?>
                    <tr>
                        <td>#<?= (int)$o['id'] ?></td>
                        <td><?= h($o['shop_name'] ?: $o['username'] ?: '—') ?></td>
                        <td><?= h(date('d/m/Y H:i', strtotime($o['created_at']))) ?></td>
                        <td class="num"><?= money($o['total']) ?></td>
                        <td><?= order_badge($o['status'], $orderLabels) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>

<?php /* ======================= NGƯỜI BÁN ======================= */ elseif ($page === 'sellers'): ?>
        <div class="page-head">
            <div>
                <h1>Người bán</h1>
                <p>Duyệt cửa hàng mới, theo dõi hoạt động, khóa hoặc mở khóa khi cần.</p>
            </div>
        </div>

        <div class="tabs">
            <?php
            $tabDefs = ['pending' => 'Chờ duyệt', 'approved' => 'Đang hoạt động', 'locked' => 'Bị khóa', 'rejected' => 'Bị từ chối', 'all' => 'Tất cả'];
            $tabCnt  = ['pending' => $tc['pending'], 'approved' => $tc['approved'], 'locked' => $tc['locked'], 'rejected' => $tc['rejected'], 'all' => $tc['total']];
            foreach ($tabDefs as $k => $label): ?>
                <a href="<?= h(qs(['tab' => $k, 'p' => null])) ?>" class="<?= $tab === $k ? 'on' : '' ?>"><?= h($label) ?><span class="n"><?= (int)$tabCnt[$k] ?></span></a>
            <?php endforeach; ?>
        </div>

        <form class="toolbar" method="get">
            <input type="hidden" name="page" value="sellers">
            <input type="hidden" name="tab" value="<?= h($tab) ?>">
            <input type="search" name="q" value="<?= h($q) ?>" placeholder="Tìm theo tên shop, tài khoản hoặc email">
            <button class="btn" type="submit">Tìm</button>
            <?php if ($q !== ''): ?><a class="clear" href="<?= h(qs(['q' => null, 'p' => null])) ?>">Xóa tìm kiếm</a><?php endif; ?>
        </form>

        <?php if (!$sellers): ?>
            <div class="empty"><h2>Không có cửa hàng nào ở mục này</h2><p>Chọn tab khác hoặc đổi từ khóa tìm kiếm.</p></div>
        <?php else: ?>
        <div class="table-wrap">
            <table>
                <thead>
                    <tr><th>ID</th><th>Cửa hàng</th><th>Ngày đăng ký</th><th class="num">Sản phẩm</th><th class="num">Đơn</th><th class="num">Doanh thu</th><th>Trạng thái</th><th class="num">Thao tác</th></tr>
                </thead>
                <tbody>
                <?php foreach ($sellers as $s): ?>
                    <tr>
                        <td>#<?= (int)$s['id'] ?></td>
                        <td>
                            <a class="pname" href="admin.php?page=seller&id=<?= (int)$s['id'] ?>"><?= h($s['shop_name'] ?: $s['username']) ?></a>
                            <div class="muted" style="font-size:13px"><?= h($s['username']) ?> · <?= h($s['email']) ?></div>
                            <?php if ($s['shop_status'] === 'rejected' && $s['reject_reason']): ?><div class="reason">Lý do: <?= h($s['reject_reason']) ?></div><?php endif; ?>
                        </td>
                        <td><?= h(date('d/m/Y', strtotime($s['created_at']))) ?></td>
                        <td class="num"><?= (int)$s['product_count'] ?></td>
                        <td class="num"><?= (int)$s['order_count'] ?></td>
                        <td class="num"><?= money($s['revenue']) ?></td>
                        <td><?= shop_badge($s) ?></td>
                        <td>
                            <div class="actions">
                                <?php if ($s['status'] === 'locked'): ?>
                                    <?= post_form('seller_unlock', $s['id'], 'Mở khóa') ?>
                                <?php elseif ($s['shop_status'] === 'pending'): ?>
                                    <?= post_form('seller_approve', $s['id'], 'Duyệt', 'btn btn-sm') ?>
                                    <button type="button" class="btn btn-sm btn-danger" onclick="openReject(<?= (int)$s['id'] ?>, <?= h(json_encode($s['shop_name'] ?: $s['username'])) ?>)">Từ chối</button>
                                <?php elseif ($s['shop_status'] === 'rejected'): ?>
                                    <?= post_form('seller_approve', $s['id'], 'Duyệt lại') ?>
                                <?php else: ?>
                                    <?= post_form('seller_lock', $s['id'], 'Khóa shop', 'btn btn-sm btn-danger', 'Khóa cửa hàng này? Sản phẩm sẽ bị ẩn khỏi sàn và chủ shop không đăng nhập được.') ?>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?= pager($total, $per, $pg) ?>
        </div>
        <?php endif; ?>

<?php /* ======================= CHI TIẾT SHOP ======================= */ elseif ($page === 'seller'): ?>
        <a class="back" href="admin.php?page=sellers">← Danh sách người bán</a>
        <div class="page-head">
            <div>
                <h1><?= h($sel['shop_name'] ?: $sel['username']) ?> <?= shop_badge($sel) ?></h1>
                <p><?= h($sel['username']) ?> · <?= h($sel['email']) ?> · tham gia <?= h(date('d/m/Y', strtotime($sel['created_at']))) ?></p>
                <?php if ($sel['shop_status'] === 'rejected' && $sel['reject_reason']): ?><div class="reason">Lý do từ chối: <?= h($sel['reject_reason']) ?></div><?php endif; ?>
            </div>
            <div class="actions">
                <a class="btn btn-ghost" href="../shop.php?id=<?= (int)$sel['id'] ?>" target="_blank">Xem gian hàng</a>
                <?php if ($sel['status'] === 'locked'): ?>
                    <?= post_form('seller_unlock', $sel['id'], 'Mở khóa', 'btn') ?>
                <?php elseif ($sel['shop_status'] === 'pending'): ?>
                    <?= post_form('seller_approve', $sel['id'], 'Duyệt cửa hàng', 'btn') ?>
                    <button type="button" class="btn btn-danger" onclick="openReject(<?= (int)$sel['id'] ?>, <?= h(json_encode($sel['shop_name'] ?: $sel['username'])) ?>)">Từ chối</button>
                <?php elseif ($sel['shop_status'] === 'rejected'): ?>
                    <?= post_form('seller_approve', $sel['id'], 'Duyệt lại', 'btn') ?>
                <?php else: ?>
                    <?= post_form('seller_lock', $sel['id'], 'Khóa shop', 'btn btn-danger', 'Khóa cửa hàng này?') ?>
                <?php endif; ?>
            </div>
        </div>

        <div class="info-grid">
            <div class="ov-card"><span class="ov-label">Doanh thu thực nhận</span><div class="ov-val" style="color:var(--ok)"><?= money($selStats['revenue']) ?></div></div>
            <div class="ov-card"><span class="ov-label">Đang xử lý / giao</span><div class="ov-val"><?= money($selStats['inflight']) ?></div></div>
            <div class="ov-card"><span class="ov-label">Tổng đơn</span><div class="ov-val"><?= (int)$selStats['orders'] ?></div></div>
            <div class="ov-card"><span class="ov-label">Sản phẩm</span><div class="ov-val"><?= count($selProducts) ?></div></div>
            <div class="ov-card">
                <span class="ov-label">Ngân hàng nhận tiền</span>
                <?php if (!empty($sel['bank_code']) && !empty($sel['bank_account_no'])): ?>
                    <div style="font-weight:700;font-size:14px"><?= h($sel['bank_code']) ?> · <?= h($sel['bank_account_no']) ?></div>
                    <small class="muted"><?= h($sel['bank_name'] ?: '') ?><?= !empty($sel['bank_account_name']) ? ' · ' . h($sel['bank_account_name']) : '' ?></small>
                <?php else: ?>
                    <div class="muted" style="font-size:14px">Chưa cấu hình</div>
                <?php endif; ?>
            </div>
        </div>

        <div class="table-wrap section-gap">
            <div class="section-title">Sản phẩm</div>
            <table>
                <thead><tr><th>Tên</th><th class="num">Giá</th><th class="num">Tồn kho</th><th>Trạng thái</th></tr></thead>
                <tbody>
                <?php if (!$selProducts): ?><tr><td colspan="4" class="muted" style="text-align:center;padding:32px">Shop chưa đăng sản phẩm.</td></tr><?php endif; ?>
                <?php foreach ($selProducts as $p): ?>
                    <tr>
                        <td class="pname"><?= h($p['name']) ?></td>
                        <td class="num"><?= money($p['price']) ?></td>
                        <td class="num <?= (int)$p['stock'] === 0 ? 'stock-out' : ((int)$p['stock'] <= 5 ? 'stock-low' : '') ?>"><?= (int)$p['stock'] ?></td>
                        <td><?= $p['status'] === 'active' ? '<span class="badge badge-on">Đang bán</span>' : '<span class="badge badge-off">Ẩn</span>' ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <div class="table-wrap">
            <div class="section-title">Đơn hàng gần nhất</div>
            <table>
                <thead><tr><th>Mã đơn</th><th>Khách hàng</th><th>Ngày đặt</th><th class="num">Tổng tiền</th><th>Trạng thái</th></tr></thead>
                <tbody>
                <?php if (!$selOrders): ?><tr><td colspan="5" class="muted" style="text-align:center;padding:32px">Chưa có đơn hàng.</td></tr><?php endif; ?>
                <?php foreach ($selOrders as $o): ?>
                    <tr>
                        <td>#<?= (int)$o['id'] ?></td>
                        <td><?= h($o['full_name'] ?: '—') ?></td>
                        <td><?= h(date('d/m/Y H:i', strtotime($o['created_at']))) ?></td>
                        <td class="num"><?= money($o['total']) ?></td>
                        <td><?= order_badge($o['status'], $orderLabels) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>

<?php /* ======================= NGÂN HÀNG ======================= */ elseif ($page === 'banks'): ?>
        <div class="page-head">
            <div>
                <h1>Quản lý ngân hàng</h1>
                <p>Thêm mã ID (VietQR / BIN) và tên ngân hàng để người bán chọn cấu hình tài khoản nhận chuyển khoản.</p>
            </div>
            <button type="button" class="btn" onclick="openBankDlg()">+ Thêm ngân hàng</button>
        </div>

        <form class="toolbar" method="get">
            <input type="hidden" name="page" value="banks">
            <input type="search" name="q" value="<?= h($q) ?>" placeholder="Tìm theo mã ID hoặc tên ngân hàng">
            <button class="btn" type="submit">Tìm</button>
            <?php if ($q !== ''): ?><a class="clear" href="admin.php?page=banks">Xóa tìm kiếm</a><?php endif; ?>
        </form>

        <?php if (!$banks): ?>
            <div class="empty">
                <h2>Chưa có ngân hàng nào</h2>
                <p>Thêm mã ID (VD: VCB, 970436, VBA, MB...) và tên ngân hàng để người bán sử dụng.</p>
                <button type="button" class="btn" onclick="openBankDlg()">+ Thêm ngân hàng</button>
            </div>
        <?php else: ?>
        <div class="table-wrap">
            <table>
                <thead>
                    <tr><th>ID</th><th>Mã ID ngân hàng (VietQR/BIN)</th><th>Tên ngân hàng</th><th class="num">Shop đang dùng</th><th class="num">Thao tác</th></tr>
                </thead>
                <tbody>
                <?php foreach ($banks as $b): ?>
                    <tr>
                        <td>#<?= (int)$b['id'] ?></td>
                        <td><code style="background:var(--green-soft);color:var(--green-dark);padding:3px 8px;border-radius:6px;font-weight:700"><?= h($b['bank_code']) ?></code></td>
                        <td class="pname"><?= h($b['name']) ?></td>
                        <td class="num"><?= (int)$b['seller_count'] ?></td>
                        <td>
                            <div class="actions">
                                <button type="button" class="btn btn-sm btn-ghost" onclick="openBankDlg(<?= (int)$b['id'] ?>, <?= h(json_encode($b['bank_code'])) ?>, <?= h(json_encode($b['name'])) ?>)">Sửa</button>
                                <?= post_form('bank_delete', $b['id'], 'Xóa', 'btn btn-sm btn-danger', 'Xóa ngân hàng ' . $b['bank_code'] . '?') ?>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?= pager($total, $per, $pg) ?>
        </div>
        <?php endif; ?>
<?php endif; ?>
    </main>
</div>

<dialog class="dlg" id="rejectDlg">
    <form method="post" class="dlg-form">
        <div class="dlg-head">
            <h2 id="rejectTitle">Từ chối cửa hàng</h2>
            <button type="button" class="dlg-close" onclick="document.getElementById('rejectDlg').close()" aria-label="Đóng">×</button>
        </div>
        <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
        <input type="hidden" name="action" value="seller_reject">
        <input type="hidden" name="id" id="rejectId">
        <input type="hidden" name="back" value="<?= h(back_url()) ?>">
        <div class="field">
            <label for="rejectReason">Lý do từ chối</label>
            <textarea id="rejectReason" name="reason" maxlength="255" required placeholder="Ví dụ: Thông tin cửa hàng chưa đầy đủ, tên shop vi phạm quy định…"></textarea>
            <div class="hint">Người bán sẽ thấy lý do này khi đăng nhập.</div>
        </div>
        <div class="dlg-foot">
            <button type="button" class="btn btn-ghost" onclick="document.getElementById('rejectDlg').close()">Hủy</button>
            <button type="submit" class="btn btn-danger">Từ chối</button>
        </div>
    </form>
</dialog>
<dialog class="dlg" id="bankDlg">
    <form method="post" class="dlg-form">
        <div class="dlg-head">
            <h2 id="bankDlgTitle">Thêm ngân hàng</h2>
            <button type="button" class="dlg-close" onclick="document.getElementById('bankDlg').close()" aria-label="Đóng">×</button>
        </div>
        <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
        <input type="hidden" name="action" value="bank_save">
        <input type="hidden" name="id" id="bankId" value="0">
        <input type="hidden" name="back" value="<?= h(back_url()) ?>">
        <div class="field">
            <label for="bankCode">Mã ID ngân hàng (VietQR / BIN)</label>
            <input type="text" id="bankCode" name="bank_code" maxlength="30" required placeholder="Ví dụ: VCB hoặc 970436">
            <div class="hint">Mã chuẩn VietQR (VD: VCB, VBA, MB, TCB, BIDV...) hoặc mã BIN 6 số (VD: 970436).</div>
        </div>
        <div class="field">
            <label for="bankName">Tên ngân hàng</label>
            <input type="text" id="bankName" name="name" maxlength="150" required placeholder="Ví dụ: Vietcombank - Ngân hàng TMCP Ngoại thương Việt Nam">
        </div>
        <div class="dlg-foot">
            <button type="button" class="btn btn-ghost" onclick="document.getElementById('bankDlg').close()">Hủy</button>
            <button type="submit" class="btn">Lưu ngân hàng</button>
        </div>
    </form>
</dialog>
<script>
function openReject(id, name) {
    document.getElementById('rejectId').value = id;
    document.getElementById('rejectTitle').textContent = 'Từ chối: ' + name;
    document.getElementById('rejectReason').value = '';
    document.getElementById('rejectDlg').showModal();
}
function openBankDlg(id, code, name) {
    document.getElementById('bankId').value = id || 0;
    document.getElementById('bankCode').value = code || '';
    document.getElementById('bankName').value = name || '';
    document.getElementById('bankDlgTitle').textContent = id ? 'Sửa thông tin ngân hàng' : 'Thêm ngân hàng mới';
    document.getElementById('bankDlg').showModal();
}
</script>
</body>
</html>
