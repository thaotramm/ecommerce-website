<?php
require_once __DIR__ . '/config.php'; // tự nạp cấu hình MAIL_* (trang người bán /use/ không include config.php)
/** Quên mật khẩu dùng chung cho khách hàng (customers) và người bán (users_new). */

const RESET_TTL_MIN = 30;

function is_local_request(): bool {
    $h = strtolower(preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST'] ?? ''));
    return in_array($h, ['localhost', '127.0.0.1', '::1'], true) || str_ends_with($h, '.local') || str_ends_with($h, '.test');
}

function reset_find_account(PDO $pdo, string $type, string $identifier): ?array {
    $identifier = trim($identifier);
    if ($identifier === '') return null;
    if ($type === 'customer') {
        $st = $pdo->prepare('SELECT id, full_name AS name, email FROM customers WHERE email = ? LIMIT 1');
        $st->execute([strtolower($identifier)]);
    } else {
        $st = $pdo->prepare("SELECT id, COALESCE(NULLIF(TRIM(shop_name), ''), username) AS name, email FROM users_new
                             WHERE (email = ? OR username = ?) AND role = 'seller' LIMIT 1");
        $st->execute([strtolower($identifier), $identifier]);
    }
    return $st->fetch() ?: null;
}

/** Tạo token (lưu bản băm), trả về token gốc; null nếu bị giới hạn tần suất. */
function reset_create_token(PDO $pdo, string $type, int $accountId): ?string {
    $st = $pdo->prepare('SELECT COUNT(*) FROM password_resets WHERE account_type = ? AND account_id = ? AND created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)');
    $st->execute([$type, $accountId]);
    if ((int)$st->fetchColumn() >= 3) return null;
    $token = bin2hex(random_bytes(32));
    $pdo->prepare('INSERT INTO password_resets (account_type, account_id, token_hash, expires_at) VALUES (?,?,?, DATE_ADD(NOW(), INTERVAL ' . RESET_TTL_MIN . ' MINUTE))')
        ->execute([$type, $accountId, hash('sha256', $token)]);
    return $token;
}

function reset_lookup_token(PDO $pdo, string $type, string $token): ?array {
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) return null;
    $st = $pdo->prepare('SELECT * FROM password_resets WHERE token_hash = ? AND account_type = ? AND used_at IS NULL AND expires_at > NOW() LIMIT 1');
    $st->execute([hash('sha256', $token), $type]);
    return $st->fetch() ?: null;
}

function reset_apply_password(PDO $pdo, array $reset, string $newPassword): void {
    $hash = password_hash($newPassword, PASSWORD_DEFAULT);
    $pdo->beginTransaction();
    try {
        if ($reset['account_type'] === 'customer') {
            $pdo->prepare('UPDATE customers SET password = ? WHERE id = ?')->execute([$hash, $reset['account_id']]);
        } else {
            $pdo->prepare('UPDATE users_new SET PASSWORD = ? WHERE id = ?')->execute([$hash, $reset['account_id']]);
        }
        $pdo->prepare('UPDATE password_resets SET used_at = NOW() WHERE account_type = ? AND account_id = ? AND used_at IS NULL')
            ->execute([$reset['account_type'], $reset['account_id']]);
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}

/**
 * Gửi mail bằng Mail của Laravel (đọc config/mail.php <- .env: MAIL_MAILER, MAIL_HOST, MAIL_PORT,
 * MAIL_USERNAME, MAIL_PASSWORD, MAIL_FROM_ADDRESS, MAIL_FROM_NAME).
 * Trả về true nếu gửi được; ngược lại trả về false và điền lý do vào $error.
 */
function mail_smtp_send(string $to, string $subject, string $body, ?string &$error = null): bool {
    $error = null;
    $user = (string) config('mail.mailers.smtp.username');
    $pass = str_replace(' ', '', (string) config('mail.mailers.smtp.password'));
    if ((string) config('mail.mailers.smtp.host') === '' || $user === '' || $pass === '') {
        $error = 'Thiếu cấu hình trong .env: cần MAIL_HOST, MAIL_USERNAME, MAIL_PASSWORD (mật khẩu ứng dụng Gmail 16 ký tự). '
               . 'Sửa .env xong hãy chạy: php artisan config:clear';
        return false;
    }
    try {
        $from = (string) config('mail.from.address');
        // Chỉ Gmail mới bắt buộc "From" trùng tài khoản đăng nhập SMTP; Brevo/Resend... dùng MAIL_FROM_ADDRESS
        if ($from === '' || (stripos((string) config('mail.mailers.smtp.host'), 'gmail') !== false && strcasecmp($from, $user) !== 0)) $from = $user;

        \Illuminate\Support\Facades\Mail::mailer('smtp')->raw($body, function ($m) use ($to, $subject, $from) {
            $m->from($from, (string) config('mail.from.name'))->to($to)->subject($subject);
        });
        return true;
    } catch (\Throwable $e) {
        $error = get_class($e) . ': ' . $e->getMessage();
        error_log('[KoraBox] Gửi mail thất bại (' . $to . '): ' . $error);
        try { \Illuminate\Support\Facades\Log::error('[KoraBox] Gửi mail thất bại: ' . $error); } catch (\Throwable $ignored) {}
        return false;
    }
}

function send_reset_mail(string $to, string $name, string $link, ?string &$error = null): bool {
    $subject = 'Đặt lại mật khẩu ' . MAIL_FROM_NAME;
    $body = "Xin chào $name,\r\n\r\nBạn (hoặc ai đó) vừa yêu cầu đặt lại mật khẩu.\r\n"
          . "Bấm vào liên kết sau để đặt mật khẩu mới (có hiệu lực " . RESET_TTL_MIN . " phút):\r\n\r\n$link\r\n\r\n"
          . "Nếu không phải bạn yêu cầu, hãy bỏ qua email này — mật khẩu của bạn vẫn an toàn.\r\n";

    return mail_smtp_send($to, $subject, $body, $error);
}

/**
 * Xử lý yêu cầu quên mật khẩu. Ngoài localhost luôn trả thông báo chung (không lộ email nào tồn tại).
 * Trên localhost sẽ nói rõ lý do (không có tài khoản / lỗi SMTP) để dễ sửa.
 * @return array ['message'=>string, 'dev_link'=>?string]
 */
function handle_forgot_request(PDO $pdo, string $type, string $identifier, string $resetPageUrl): array {
    $res = ['message' => 'Nếu tài khoản tồn tại, chúng tôi đã gửi hướng dẫn đặt lại mật khẩu tới email đã đăng ký. Vui lòng kiểm tra hộp thư (cả mục Spam).', 'dev_link' => null];
    $local = is_local_request();

    $acc = reset_find_account($pdo, $type, $identifier);
    if (!$acc || empty($acc['email'])) {
        if ($local) $res['message'] = '[Chỉ hiện trên localhost] Không có tài khoản nào dùng email/tên đăng nhập "' . $identifier . '" trong CSDL nên KHÔNG gửi mail. Hãy nhập đúng email đã đăng ký.';
        return $res;
    }
    $token = reset_create_token($pdo, $type, (int)$acc['id']);
    if ($token === null) {
        if ($local) $res['message'] = '[Chỉ hiện trên localhost] Đã yêu cầu quá 3 lần trong 1 giờ cho tài khoản này, hãy thử lại sau (hoặc xóa bớt dòng trong bảng password_resets).';
        return $res;
    }
    $link = $resetPageUrl . '?token=' . $token;
    $err = null;
    $sent = send_reset_mail($acc['email'], $acc['name'], $link, $err);
    if ($sent) {
        if ($local) $res['message'] = 'Đã gửi email đặt lại mật khẩu tới ' . $acc['email'] . '. Vui lòng kiểm tra Hộp thư đến, Spam và Tất cả thư.';
        return $res;
    }
    // Gửi lỗi: trên localhost hiển thị lý do + liên kết trực tiếp để thử
    if ($local) {
        $res['dev_link'] = $link;
        $res['message'] = '[Chỉ hiện trên localhost] Gửi email thất bại: ' . $err;
    }
    return $res;
}
