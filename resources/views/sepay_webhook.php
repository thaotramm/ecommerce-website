<?php
// SePay gọi vào đây mỗi khi tài khoản Vietcombank có giao dịch.
require 'functions.php';
header('Content-Type: application/json; charset=utf-8');

function sepay_reply(int $code, bool $ok, string $message): void {
    http_response_code($code);
    echo json_encode(['success' => $ok, 'message' => $message]);
    exit;
}

$key = (string)cfg('SEPAY_API_KEY', '');
if ($key === '') sepay_reply(500, false, 'Chua doc duoc SEPAY_API_KEY trong .env');

$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if ($auth === '' && function_exists('getallheaders')) $auth = getallheaders()['Authorization'] ?? '';
if (!hash_equals('Apikey ' . $key, $auth)) sepay_reply(401, false, 'Sai API key');

$d = json_decode(file_get_contents('php://input'), true);
if (!is_array($d)) sepay_reply(400, false, 'Du lieu khong hop le');

// Giao dịch không liên quan vẫn trả thành công để SePay không gửi lại
$account = (string)cfg('VIETQR_ACCOUNT_NO', '1043973839');
if (($d['transferType'] ?? '') !== 'in' || (string)($d['accountNumber'] ?? '') !== $account) sepay_reply(200, true, 'Bo qua');
if (!preg_match('/KB\d{12}[0-9A-F]{6}/i', (string)($d['content'] ?? ''), $m)) sepay_reply(200, true, 'Khong co ma don');

$ref = strtoupper($m[0]);
$st = $pdo->prepare('SELECT amount FROM payment_groups WHERE txn_ref = ?');
$st->execute([$ref]);
$amount = $st->fetchColumn();
if ($amount === false) sepay_reply(200, true, 'Khong tim thay giao dich');
if ((int)($d['transferAmount'] ?? 0) !== (int)$amount) sepay_reply(200, true, 'Sai so tien');

vnpay_mark_paid($pdo, $ref, [
    'vnp_TransactionNo' => substr((string)($d['referenceCode'] ?? $d['id'] ?? ''), 0, 40),
    'vnp_BankCode'      => 'VCB',
    'vnp_ResponseCode'  => '00',
    'method'            => 'bank',
    'label'             => 'VietQR',
]);
sepay_reply(200, true, 'Da ghi nhan thanh toan');
