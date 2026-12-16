<?php
/** Tích hợp cổng thanh toán VNPay (API 2.1.0). */

function vnpay_client_ip(): string {
    $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
    return $ip === '::1' ? '127.0.0.1' : $ip;
}

/** URL gốc của thư mục chứa các trang khách hàng (…/views). */
function app_base_url(): string {
    if (APP_PUBLIC_URL !== '') return APP_PUBLIC_URL;
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    return ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $dir;
}

function vnpay_hash(array $params): string {
    ksort($params);
    $pairs = [];
    foreach ($params as $k => $v) {
        if ($v === '' || $v === null) continue;
        $pairs[] = urlencode((string)$k) . '=' . urlencode((string)$v);
    }
    return hash_hmac('sha512', implode('&', $pairs), VNPAY_HASH_SECRET);
}

/** Tạo URL chuyển sang cổng VNPay (trang VNPay có mã QR để quét bằng app ngân hàng). */
function vnpay_build_url(string $txnRef, int $amount, string $orderInfo, ?string $bankCode = null): string {
    $tz = new DateTimeZone('Asia/Ho_Chi_Minh');
    $now = new DateTime('now', $tz);
    $exp = (clone $now)->modify('+15 minutes');
    $p = [
        'vnp_Version'    => '2.1.0',
        'vnp_Command'    => 'pay',
        'vnp_TmnCode'    => VNPAY_TMN_CODE,
        'vnp_Amount'     => $amount * 100,
        'vnp_CreateDate' => $now->format('YmdHis'),
        'vnp_CurrCode'   => 'VND',
        'vnp_IpAddr'     => vnpay_client_ip(),
        'vnp_Locale'     => 'vn',
        'vnp_OrderInfo'  => $orderInfo,
        'vnp_OrderType'  => 'other',
        'vnp_ReturnUrl'  => app_base_url() . '/vnpay_return.php',
        'vnp_TxnRef'     => $txnRef,
        'vnp_ExpireDate' => $exp->format('YmdHis'),
    ];
    // Khách chọn trên trang thanh toán thì ưu tiên, không chọn thì lấy theo .env
    $bankCode = $bankCode ?? VNPAY_BANKCODE;
    if ($bankCode !== '') $p['vnp_BankCode'] = $bankCode;
    ksort($p);
    $q = [];
    foreach ($p as $k => $v) $q[] = urlencode($k) . '=' . urlencode((string)$v);
    return VNPAY_PAY_URL . '?' . implode('&', $q) . '&vnp_SecureHash=' . vnpay_hash($p);
}

/** Kiểm tra chữ ký VNPay gửi về (return URL hoặc IPN). */
function vnpay_verify(array $get): bool {
    $given = (string)($get['vnp_SecureHash'] ?? '');
    $data = [];
    foreach ($get as $k => $v) {
        if (str_starts_with((string)$k, 'vnp_') && $k !== 'vnp_SecureHash' && $k !== 'vnp_SecureHashType') $data[$k] = $v;
    }
    return $given !== '' && hash_equals(vnpay_hash($data), strtolower($given));
}

/** Tạo nhóm thanh toán cho các đơn chưa trả tiền. */
function vnpay_create_group(PDO $pdo, int $customerId, array $orders): array {
    $ids = array_map(fn($o) => (int)$o['id'], $orders);
    $amount = (int)array_sum(array_map(fn($o) => (float)$o['total'], $orders));
    $ref = 'KB' . date('ymdHis') . strtoupper(bin2hex(random_bytes(3)));
    $pdo->prepare('INSERT INTO payment_groups (txn_ref, customer_id, order_ids, amount) VALUES (?,?,?,?)')
        ->execute([$ref, $customerId, implode(',', $ids), $amount]);
    return ['txn_ref' => $ref, 'amount' => $amount, 'order_ids' => $ids];
}

/**
 * Ghi nhận thanh toán thành công (idempotent — gọi từ return URL và IPN đều an toàn).
 * Đơn chuyển sang "Đã xác nhận" để người bán nhận đơn ngay.
 * @return array|null nhóm thanh toán sau khi cập nhật, null nếu không tìm thấy
 */
function vnpay_mark_paid(PDO $pdo, string $txnRef, array $vnp): ?array {
    $own = !$pdo->inTransaction();
    if ($own) $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT * FROM payment_groups WHERE txn_ref = ? FOR UPDATE');
        $st->execute([$txnRef]);
        $g = $st->fetch();
        if (!$g) { if ($own) $pdo->rollBack(); return null; }
        if ($g['status'] === 'paid') { if ($own) $pdo->commit(); return $g; }

        $txnNo = (string)($vnp['vnp_TransactionNo'] ?? '');
        $pdo->prepare("UPDATE payment_groups SET status='paid', paid_at=NOW(), vnp_transaction_no=?, vnp_bank_code=?, vnp_response_code=? WHERE id=?")
            ->execute([$txnNo, (string)($vnp['vnp_BankCode'] ?? ''), (string)($vnp['vnp_ResponseCode'] ?? ''), $g['id']]);

        $ids = array_values(array_filter(array_map('intval', explode(',', $g['order_ids']))));
        if ($ids) {
            $in = implode(',', array_fill(0, count($ids), '?'));
            $pdo->prepare("UPDATE orders SET payment_status='paid', payment_method=?, transaction_code=?, paid_at=NOW(),
                                  status = IF(status='pending','confirmed',status)
                           WHERE id IN ($in) AND customer_id = ? AND status <> 'cancelled'")
                ->execute(array_merge([$vnp['method'] ?? 'vnpay', $txnNo], $ids, [$g['customer_id']]));
            // dọn các sản phẩm đã thanh toán khỏi giỏ
            $pdo->prepare("DELETE ci FROM cart_items ci JOIN order_items oi ON oi.product_id = ci.product_id
                           WHERE ci.customer_id = ? AND oi.order_id IN ($in)")->execute(array_merge([$g['customer_id']], $ids));
            foreach ($ids as $oid) {
                notify((int)$g['customer_id'], "Thanh toán " . ($vnp['label'] ?? 'VNPay') . " thành công đơn #$oid. Shop đã nhận đơn và sẽ sớm giao hàng. Mã GD: $txnNo.", "orders.php#order-$oid");
            }
        }
        if ($own) $pdo->commit();
        $g['status'] = 'paid'; $g['vnp_transaction_no'] = $txnNo;
        return $g;
    } catch (Throwable $e) {
        if ($own && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function vnpay_mark_failed(PDO $pdo, string $txnRef, array $vnp): void {
    $pdo->prepare("UPDATE payment_groups SET status='failed', vnp_response_code=? WHERE txn_ref=? AND status='pending'")
        ->execute([(string)($vnp['vnp_ResponseCode'] ?? ''), $txnRef]);
    $st = $pdo->prepare('SELECT order_ids, customer_id FROM payment_groups WHERE txn_ref = ?');
    $st->execute([$txnRef]);
    if ($g = $st->fetch()) {
        $ids = array_values(array_filter(array_map('intval', explode(',', $g['order_ids']))));
        if ($ids) {
            $in = implode(',', array_fill(0, count($ids), '?'));
            $pdo->prepare("UPDATE orders SET payment_status='failed' WHERE id IN ($in) AND customer_id=? AND payment_status='unpaid'")
                ->execute(array_merge($ids, [$g['customer_id']]));
        }
    }
}

function vnpay_response_message(string $code): string {
    $m = [
        '00' => 'Giao dịch thành công.', '07' => 'Giao dịch bị nghi ngờ gian lận.', '09' => 'Thẻ/tài khoản chưa đăng ký Internet Banking.',
        '10' => 'Xác thực thông tin sai quá 3 lần.', '11' => 'Đã hết thời gian chờ thanh toán.', '12' => 'Thẻ/tài khoản bị khóa.',
        '13' => 'Sai mật khẩu xác thực (OTP).', '24' => 'Bạn đã hủy giao dịch.', '51' => 'Tài khoản không đủ số dư.',
        '65' => 'Vượt hạn mức giao dịch trong ngày.', '75' => 'Ngân hàng đang bảo trì.', '79' => 'Nhập sai mật khẩu thanh toán quá số lần quy định.',
    ];
    return $m[$code] ?? 'Giao dịch không thành công (mã ' . $code . ').';
}
