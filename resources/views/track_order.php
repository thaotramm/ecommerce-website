<?php
// Theo dõi đơn hàng trên bản đồ: từ tỉnh/thành của người bán đến địa chỉ nhận hàng.
require 'functions.php';
$me = require_login();
$oid = (int)($_GET['id'] ?? 0);

$st = $pdo->prepare("SELECT o.*, COALESCE(NULLIF(TRIM(u.shop_name), ''), u.username) AS shop_name
                     FROM orders o LEFT JOIN users_new u ON u.id = o.seller_id
                     WHERE o.id = ? AND o.customer_id = ?");
$st->execute([$oid, $me['id']]);
$o = $st->fetch();
if (!$o) { flash('error', 'Không tìm thấy đơn hàng.'); shop_redirect('orders.php'); }

$canTrack = $o['status'] !== 'cancelled' && ($o['payment_status'] === 'paid'
            || ($o['payment_method'] === 'cod' && in_array($o['status'], ['confirmed', 'shipping', 'completed'], true)));

/** Tiến độ vận chuyển 0..1 (ước tính theo thời gian từ lúc shop bắt đầu giao). */
function ship_progress(array $o): float {
    if ($o['status'] === 'completed') return 1.0;
    if ($o['status'] !== 'shipping') return 0.0;
    $km = (float)($o['distance_km'] ?? 0);
    $speed = $km > 60 ? 45 : 30;                         // km/h trung bình
    $etaSec = max(1800, ($km / $speed) * 3600);
    $start = !empty($o['shipped_at']) ? strtotime($o['shipped_at']) : time();
    return max(0.03, min(0.95, (time() - $start) / $etaSec));
}

if (isset($_GET['json'])) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['status' => $o['status'], 'label' => ORDER_STATUS[$o['status']] ?? $o['status'], 'progress' => ship_progress($o)]);
    exit;
}

if (!$canTrack) {
    flash('error', $o['status'] === 'cancelled' ? 'Đơn hàng đã bị hủy.' : 'Bạn có thể theo dõi đơn hàng trên bản đồ sau khi thanh toán thành công.');
    shop_redirect('orders.php#order-' . $oid);
}

$origin = get_seller_origin($pdo, (int)$o['seller_id']);
$dest = ($o['ship_lat'] !== null && $o['ship_lng'] !== null) ? ['lat' => (float)$o['ship_lat'], 'lng' => (float)$o['ship_lng']] : null;
if (!$dest) {   // đơn cũ chưa lưu tọa độ -> định vị lại từ địa chỉ
    $parts = array_map('trim', explode(',', $o['address']));
    $prov = array_pop($parts) ?: ''; $ward = array_pop($parts) ?: '';
    $g = geocode_address($pdo, implode(', ', $parts), $ward, $prov);
    if ($g) $dest = ['lat' => $g['lat'], 'lng' => $g['lng']];
}
$addrParts = array_map('trim', explode(',', $o['address']));
$destProvince = (string)end($addrParts);

$steps = [
    ['Đặt hàng thành công', $o['created_at'], true],
    ['Thanh toán', $o['paid_at'], $o['payment_status'] === 'paid' || $o['payment_method'] === 'cod'],
    ['Shop đã nhận đơn', null, in_array($o['status'], ['confirmed', 'shipping', 'completed'], true)],
    ['Đang vận chuyển', $o['shipped_at'], in_array($o['status'], ['shipping', 'completed'], true)],
    ['Giao thành công', null, $o['status'] === 'completed'],
];
if ($o['payment_method'] === 'cod') $steps[1] = ['Thanh toán khi nhận hàng (COD)', null, true];

$pageTitle = 'Theo dõi đơn #' . $oid;
include 'header.php';
?>
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
<main class="page">
    <h1>Theo dõi đơn hàng #<?= $oid ?></h1>
    <div class="track-grid" style="display:grid; grid-template-columns:minmax(0,2fr) minmax(260px,1fr); gap:20px; align-items:start;">
        <section class="box" style="padding:14px;">
            <div style="display:flex; justify-content:space-between; flex-wrap:wrap; gap:8px; margin-bottom:10px; font-size:14px;">
                <div>📦 <strong><?= e($o['shop_name']) ?></strong> · <?= e($origin['province'] ?? 'Chưa rõ tỉnh/thành') ?></div>
                <div>🏠 <?= e($destProvince) ?></div>
            </div>
            <?php if ($origin && $dest): ?>
                <div id="trackmap" style="height:460px; border-radius:10px; border:1px solid #e2e8f0;"></div>
                <div style="display:flex; justify-content:space-between; flex-wrap:wrap; gap:8px; margin-top:10px; font-size:14px; color:#475569;">
                    <span>Quãng đường: <strong><?= $o['distance_km'] ? e($o['distance_km']) . ' km' : '—' ?></strong></span>
                    <span id="eta"></span>
                </div>
            <?php else: ?>
                <div class="alert" style="margin:0;">Chưa thể hiển thị bản đồ vì shop chưa cập nhật địa chỉ kho hàng hoặc không định vị được địa chỉ giao.</div>
            <?php endif; ?>
        </section>

        <aside class="box" style="padding:18px;">
            <h2 style="margin-top:0; font-size:18px;">Trạng thái: <span id="curLabel" class="status status-<?= e($o['status']) ?>"><?= e(ORDER_STATUS[$o['status']] ?? $o['status']) ?></span></h2>
            <ol id="steps" style="list-style:none; padding:0; margin:14px 0 0;">
                <?php foreach ($steps as [$label, $time, $done]): ?>
                    <li style="display:flex; gap:10px; padding:8px 0; <?= $done ? '' : 'opacity:.45;' ?>">
                        <span style="width:22px; height:22px; border-radius:50%; flex:none; text-align:center; font-size:13px; line-height:22px; color:#fff; background:<?= $done ? '#16a34a' : '#cbd5e1' ?>;"><?= $done ? '✓' : '' ?></span>
                        <span><strong style="font-size:14px;"><?= e($label) ?></strong>
                            <?php if ($time): ?><br><small style="color:#64748b;"><?= date('d/m/Y H:i', strtotime($time)) ?></small><?php endif; ?></span>
                    </li>
                <?php endforeach; ?>
            </ol>
            <hr style="border:0; border-top:1px dashed #e2e8f0; margin:12px 0;">
            <div style="font-size:14px; color:#475569;">
                <div>Giao tới: <strong><?= e($o['receiver_name']) ?></strong> · <?= e($o['phone']) ?></div>
                <div style="margin-top:4px;"><?= e($o['address']) ?></div>
                <div style="margin-top:8px;">Phí vận chuyển: <strong><?= money($o['shipping_fee']) ?></strong> · Tổng: <strong><?= money($o['total']) ?></strong></div>
            </div>
            <a href="orders.php#order-<?= $oid ?>" style="display:inline-block; margin-top:12px;">← Quay lại đơn hàng</a>
        </aside>
    </div>
</main>
<style>@media (max-width: 860px) { .track-grid { grid-template-columns: 1fr !important; } }</style>
<?php if ($origin && $dest): ?>
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<script>
(function () {
    const O = <?= json_encode(['lat' => $origin['lat'], 'lng' => $origin['lng']]) ?>;
    const D = <?= json_encode($dest) ?>;
    const shipKm = <?= (float)($o['distance_km'] ?? 0) ?>;
    const map = L.map('trackmap');
    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { attribution: '© OpenStreetMap' }).addTo(map);
    const icon = (emoji) => L.divIcon({ html: '<div style="font-size:26px; line-height:26px; text-shadow:0 1px 3px rgba(0,0,0,.4)">' + emoji + '</div>', className: '', iconSize: [26, 26], iconAnchor: [13, 13] });
    L.marker([O.lat, O.lng], { icon: icon('📦') }).addTo(map).bindPopup('<b><?= e($o['shop_name']) ?></b><br><?= e($origin['province']) ?>');
    L.marker([D.lat, D.lng], { icon: icon('🏠') }).addTo(map).bindPopup('<b>Địa chỉ nhận hàng</b><br><?= e($destProvince) ?>');
    map.fitBounds([[O.lat, O.lng], [D.lat, D.lng]], { padding: [40, 40] });

    let path = [[O.lat, O.lng], [D.lat, D.lng]], cum = [], total = 0;
    const courier = L.marker([O.lat, O.lng], { icon: icon('🚚'), zIndexOffset: 1000 }).addTo(map);
    function hav(a, b) { const R = 6371, r = x => x * Math.PI / 180, dLa = r(b[0] - a[0]), dLo = r(b[1] - a[1]);
        const x = Math.sin(dLa / 2) ** 2 + Math.cos(r(a[0])) * Math.cos(r(b[0])) * Math.sin(dLo / 2) ** 2; return 2 * R * Math.atan2(Math.sqrt(x), Math.sqrt(1 - x)); }
    function prepare() { cum = [0]; total = 0; for (let i = 1; i < path.length; i++) { total += hav(path[i - 1], path[i]); cum.push(total); } }
    function place(p) {
        if (total === 0) return;
        const target = total * p; let i = 1; while (i < cum.length - 1 && cum[i] < target) i++;
        const seg = cum[i] - cum[i - 1] || 1, t = Math.min(1, Math.max(0, (target - cum[i - 1]) / seg));
        courier.setLatLng([path[i - 1][0] + (path[i][0] - path[i - 1][0]) * t, path[i - 1][1] + (path[i][1] - path[i - 1][1]) * t]);
    }
    let progress = <?= json_encode(ship_progress($o)) ?>;
    prepare(); place(progress);

    fetch('https://router.project-osrm.org/route/v1/driving/' + O.lng + ',' + O.lat + ';' + D.lng + ',' + D.lat + '?overview=full&geometries=geojson')
        .then(r => r.json()).then(j => {
            if (j.code === 'Ok') {
                const g = j.routes[0].geometry; L.geoJSON(g, { style: { color: '#2563eb', weight: 5, opacity: .85 } }).addTo(map);
                path = g.coordinates.map(c => [c[1], c[0]]); prepare(); place(progress);
                map.fitBounds(L.geoJSON(g).getBounds(), { padding: [40, 40] });
            } else throw 0;
        }).catch(() => L.polyline(path, { color: '#2563eb', weight: 4, dashArray: '8 8' }).addTo(map));

    function eta(p, status) {
        const el = document.getElementById('eta'); if (!el) return;
        if (status === 'completed') { el.textContent = 'Đã giao thành công'; return; }
        if (status !== 'shipping') { el.textContent = 'Shop đang chuẩn bị hàng'; return; }
        el.textContent = 'Đã đi được khoảng ' + Math.round(p * 100) + '% quãng đường' + (shipKm ? ' (~' + (shipKm * (1 - p)).toFixed(1) + ' km còn lại)' : '');
    }
    eta(progress, <?= json_encode($o['status']) ?>);
    // Cập nhật tự động mỗi 20 giây
    setInterval(() => {
        fetch('track_order.php?id=<?= $oid ?>&json=1').then(r => r.json()).then(d => {
            progress = d.progress; place(progress); eta(progress, d.status);
            const lb = document.getElementById('curLabel');
            if (lb.textContent !== d.label) location.reload();
        }).catch(() => {});
    }, 20000);
})();
</script>
<?php endif; ?>
<?php include 'footer.php';
