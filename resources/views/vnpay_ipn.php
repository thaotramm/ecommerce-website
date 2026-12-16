<?php
// URL IPN — VNPay gọi server-to-server để xác nhận kết quả (kể cả khi khách đóng trình duyệt).
// Khai báo URL này trong cấu hình merchant VNPay (cần địa chỉ công khai, ví dụ ngrok khi chạy localhost).
require 'functions.php';
header('Content-Type: application/json; charset=utf-8');
try {
    $vnp = $_GET;
    if (!vnpay_verify($vnp)) { echo json_encode(['RspCode' => '97', 'Message' => 'Invalid signature']); exit; }
    $txnRef = (string)($vnp['vnp_TxnRef'] ?? '');
    $st = $pdo->prepare('SELECT * FROM payment_groups WHERE txn_ref = ?');
    $st->execute([$txnRef]);
    $g = $st->fetch();
    if (!$g) { echo json_encode(['RspCode' => '01', 'Message' => 'Order not found']); exit; }
    if ((int)($vnp['vnp_Amount'] ?? 0) !== (int)$g['amount'] * 100) { echo json_encode(['RspCode' => '04', 'Message' => 'Invalid amount']); exit; }
    if ($g['status'] !== 'pending') { echo json_encode(['RspCode' => '02', 'Message' => 'Order already confirmed']); exit; }
    if (($vnp['vnp_ResponseCode'] ?? '') === '00' && ($vnp['vnp_TransactionStatus'] ?? '') === '00') vnpay_mark_paid($pdo, $txnRef, $vnp);
    else vnpay_mark_failed($pdo, $txnRef, $vnp);
    echo json_encode(['RspCode' => '00', 'Message' => 'Confirm Success']);
} catch (Throwable $e) {
    echo json_encode(['RspCode' => '99', 'Message' => 'Unknown error']);
}
