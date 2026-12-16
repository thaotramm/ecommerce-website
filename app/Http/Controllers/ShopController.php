<?php

namespace App\Http\Controllers;

use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ShopController extends Controller
{
        private const CUSTOMER_FILES = [
        'index',
        'product',
        'cart',
        'cart_action',
        'checkout',
        'checkout_quote',
        'orders',
        'payment',
        'sepay_webhook',
        'vnpay_pay',
        'vnpay_return',
        'vnpay_ipn',
        'track_order',
        'forgot_password',
        'reset_password',
        'shop',
        'profile',
        'login',
        'register',
        'logout',
        'notifications',
        'locations',
        'chat_api',
    ];

    private const SELLER_FILES = [
        'index',
        'admin',
        'login',
        'register',
        'logout',
        'get_wards',
        'create_admin',
        'coupons',
        'forgot_password',
        'reset_password',
    ];

    public function index(): Response
    {
        return $this->runPhpFile(resource_path('views'), 'index.php');
    }

    public function legacy(string $file): Response
    {
        if (!in_array($file, self::CUSTOMER_FILES, true)) {
            abort(404);
        }

        return $this->runPhpFile(resource_path('views'), $file . '.php');
    }

    public function legacySeller(string $file): Response
    {
        if (!in_array($file, self::SELLER_FILES, true)) {
            abort(404);
        }

        return $this->runPhpFile(resource_path('views/use'), $file . '.php');
    }

    public function customerUpload(string $path): BinaryFileResponse
    {
        return $this->serveUpload('uploads', $path);
    }

    public function sellerUpload(string $path): BinaryFileResponse
    {
        return $this->serveUpload('use/uploads', $path);
    }

    private function runPhpFile(string $dir, string $filename): Response
    {
        $fullPath = $dir . DIRECTORY_SEPARATOR . $filename;
        if (!is_file($fullPath)) {
            abort(404);
        }

        $prevCwd = getcwd();
        chdir($dir);

        // Đảm bảo biến toàn cục ($pdo, $csrf) khả dụng trong các hàm PHP thuần
        global $pdo, $csrf;

        ob_start();
        try {
            require $fullPath;
            $output = (string) ob_get_clean();
        } catch (\Throwable $e) {
            if (ob_get_level() > 0) {
                ob_end_clean();
            }
            if ($prevCwd !== false) {
                chdir($prevCwd);
            }
            throw $e;
        }

        if ($prevCwd !== false) {
            chdir($prevCwd);
        }

        $status = http_response_code() ?: 200;
        $headers = [];
        foreach (headers_list() as $h) {
            if (stripos($h, 'Content-Type:') === 0) {
                $headers['Content-Type'] = trim(substr($h, strlen('Content-Type:')));
            }
        }

        return response($output, $status, $headers);
    }

    private function serveUpload(string $subDir, string $path): BinaryFileResponse
    {
        $baseDir = realpath(resource_path('views/' . $subDir));
        if ($baseDir === false) {
            abort(404);
        }

        $cleanRel = ltrim(str_replace(['\\', "\0"], ['/', ''], $path), '/');
        $target = realpath($baseDir . DIRECTORY_SEPARATOR . $cleanRel);

        if (
            $target === false ||
            !str_starts_with($target, $baseDir . DIRECTORY_SEPARATOR) ||
            !is_file($target)
        ) {
            abort(404);
        }

        $ext = strtolower(pathinfo($target, PATHINFO_EXTENSION));
        $basename = basename($target);
        if ($basename === '' || $basename[0] === '.' || in_array($ext, ['php', 'phtml', 'php3', 'php5', 'phar', 'htaccess'], true)) {
            abort(403);
        }

        return response()->file($target);
    }
}
