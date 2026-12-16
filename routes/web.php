<?php

use App\Http\Controllers\ShopController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
 * Trang thử gửi mail — CHỈ chạy trên localhost, thử xong hãy XÓA route này.
 * Phải đặt TRƯỚC route '/{file}.php' bên dưới, nếu không ShopController::legacy sẽ bắt trước và trả 404.
 */
Route::get('/mail_test.php', function (Request $request) {
    abort_unless(in_array($request->ip(), ['127.0.0.1', '::1'], true), 404);

    $views = null;
    foreach ([resource_path('views'), base_path('views')] as $dir) {
        if (is_file($dir . '/config.php') && is_file($dir . '/password_reset_lib.php')) { $views = $dir; break; }
    }
    if (!$views) return response("Không tìm thấy config.php / password_reset_lib.php trong resources/views\n", 500, ['Content-Type' => 'text/plain; charset=utf-8']);

    require_once $views . '/config.php';
    require_once $views . '/password_reset_lib.php';

    $to = (string) $request->query('to', MAIL_USERNAME);
    $out = [
        'Thư mục views   : ' . $views,
        'Thư mục dự án   : ' . (laravel_base_path() ?: 'KHÔNG TÌM THẤY vendor/autoload.php'),
        'Đọc được .env   : ' . (count(dotenv_values()) ? 'có (' . count(dotenv_values()) . ' biến)' : 'KHÔNG'),
        'MAIL_HOST       : ' . MAIL_HOST,
        'MAIL_PORT       : ' . MAIL_PORT,
        'MAIL_USERNAME   : ' . MAIL_USERNAME,
        'MAIL_PASSWORD   : ' . (MAIL_PASSWORD === '' ? 'TRỐNG' : strlen(MAIL_PASSWORD) . ' ký tự (Gmail cần đúng 16)'),
        'MAIL_FROM       : ' . MAIL_FROM,
        'MAIL_VERIFY_PEER: ' . (MAIL_VERIFY_PEER ? 'true' : 'false'),
        '',
    ];

    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        $out[] = 'Email nhận không hợp lệ: ' . $to;
    } else {
        $err = null;
        $ok = mail_smtp_send($to, 'Thử gửi mail KoraBox', 'Nếu bạn thấy thư này thì SMTP đã chạy đúng.', $err);
        $out[] = $ok
            ? "OK: đã gửi tới $to. Kiểm tra Hộp thư đến, Spam, Tất cả thư."
            : "LỖI GỬI MAIL:\n" . $err;
    }

    return response(implode("\n", $out) . "\n", 200, ['Content-Type' => 'text/plain; charset=utf-8']);
});

Route::any('/', [ShopController::class, 'index'])->name('home');
Route::any('/{file}.php', [ShopController::class, 'legacy'])->where('file', '[A-Za-z0-9_-]+');

Route::get('/use', fn () => redirect('/use/index.php'));
Route::get('/use/', fn () => redirect('/use/index.php'));
Route::any('/use/{file}.php', [ShopController::class, 'legacySeller'])->where('file', '[A-Za-z0-9_-]+');

Route::get('/uploads/{path}', [ShopController::class, 'customerUpload'])->where('path', '.*');
Route::get('/use/uploads/{path}', [ShopController::class, 'sellerUpload'])->where('path', '.*');
