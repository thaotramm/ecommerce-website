<?php
// POST: province_id, ward_id, street, sel[]=cart_id (sản phẩm được tích), coupon_product[sid], coupon_ship[sid], csrf
//   ->  JSON báo giá (phí ship theo bản đồ + giảm giá + danh sách mã dùng được)
ob_start();
ini_set('display_errors', '0');
require 'functions.php';
header('Content-Type: application/json; charset=utf-8');
function quote_out(array $d) { if (ob_get_length()) ob_clean(); echo json_encode($d, JSON_UNESCAPED_UNICODE); exit; }
set_exception_handler(function ($e) { error_log('checkout_quote: ' . $e->getMessage()); $local = in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
    quote_out(['ok' => false, 'error' => 'server', 'detail' => $local ? $e->getMessage() : null]); });
$me = current_customer();
if (!$me) { http_response_code(401); echo json_encode(['ok' => false, 'error' => 'login']); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'] ?? '')) {
    http_response_code(419); echo json_encode(['ok' => false, 'error' => 'csrf']); exit;
}
$allItems = get_cart($me['id']);
if (!$allItems) { echo json_encode(['ok' => false, 'error' => 'empty']); exit; }

// Giá theo biến thể (màu/kích cỡ) khách đang chọn
$vPost = [];
foreach ((array)($_POST['variant'] ?? []) as $k => $v) $vPost[(int)$k] = (int)$v;
checkout_prepare_variants($pdo, $allItems, $vPost);

// Chỉ tính các sản phẩm khách tích chọn (và còn mua được)
$items = array_values(array_filter(checkout_selected_items($allItems, $_POST), fn($it) => !$it['problem']));
$couponInputs = checkout_coupon_inputs($_POST);

$dest = null;
$pid = (int)($_POST['province_id'] ?? 0); $wid = (int)($_POST['ward_id'] ?? 0);
$street = trim((string)($_POST['street'] ?? ''));
if ($items && $pid && $wid && ($loc = find_location($pid, $wid))) {
    $dest = geocode_address($pdo, $street, $loc['ward'], $loc['province']);
}

$q = compute_checkout($pdo, $items, $dest, $couponInputs, (int)$me['id']);
quote_out(checkout_quote_payload($q, $dest));
