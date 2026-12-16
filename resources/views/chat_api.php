<?php
// resources/views/chat_api.php
require_once __DIR__ . '/functions.php';

header('Content-Type: application/json; charset=utf-8');

// 1. Tự động tạo bảng chat_messages nếu chưa tồn tại (an toàn kể cả khi bạn chưa chạy SQL)
try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS chat_messages (
        id INT AUTO_INCREMENT PRIMARY KEY,
        product_id INT NOT NULL,
        customer_id INT NOT NULL,
        seller_id INT NOT NULL,
        sender_role ENUM('customer', 'seller', 'bot') NOT NULL,
        message TEXT NOT NULL,
        is_read TINYINT(1) DEFAULT 0,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_chat_thread (product_id, customer_id, seller_id),
        INDEX idx_seller_unread (seller_id, is_read)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
} catch (Throwable $e) {
    // Bỏ qua nếu bảng đã tồn tại
}

$role   = $_REQUEST['role'] ?? 'customer'; // 'customer' hoặc 'seller'
$action = $_REQUEST['action'] ?? '';

$customer = current_customer();
$sellerIdSession = (isset($_SESSION['user_id']) && in_array($_SESSION['role'] ?? '', ['seller', 'admin'], true))
    ? (int)$_SESSION['user_id']
    : 0;

function json_out(array $data, int $code = 200): void {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

// Hàm sinh câu trả lời Chatbot tự động theo sản phẩm
function generate_bot_reply(PDO $pdo, int $productId, string $userMsg): ?string {
    $st = $pdo->prepare("SELECT name, price, sale_price, stock FROM products WHERE id = ?");
    $st->execute([$productId]);
    $prod = $st->fetch();
    if (!$prod) return null;

    $msgLower = mb_strtolower($userMsg, 'UTF-8');
    $price = (!empty($prod['sale_price']) && $prod['sale_price'] > 0 && $prod['sale_price'] < $prod['price'])
        ? (float)$prod['sale_price']
        : (float)$prod['price'];
    $priceFmt = number_format($price, 0, ',', '.') . 'đ';
    $stock = (int)$prod['stock'];

    if (preg_match('/(còn hàng|tồn kho|sẵn hàng|còn không|hết chưa)/u', $msgLower)) {
        return $stock > 0
            ? "🤖 Trợ lý tự động: Sản phẩm \"{$prod['name']}\" hiện đang CÒN HÀNG (còn {$stock} sản phẩm) với giá {$priceFmt}. Bạn có thể đặt mua ngay hoặc chờ Shop tư vấn thêm nhé!"
            : "🤖 Trợ lý tự động: Rất tiếc sản phẩm \"{$prod['name']}\" hiện đang tạm hết hàng. Shop sẽ phản hồi bạn sớm nhất về thời gian nhập thêm!";
    }
    if (preg_match('/(giá|bao nhiêu|khuyến mãi|giảm giá)/u', $msgLower)) {
        return "🤖 Trợ lý tự động: Sản phẩm \"{$prod['name']}\" hiện có giá {$priceFmt} (kho còn {$stock} sản phẩm). Bạn kiểm tra thêm mã giảm giá của Shop ngay trên trang sản phẩm nhé!";
    }
    return null;
}

// =========================================================================
// LUỒNG 1: KHÁCH HÀNG CHAT TẠI TRANG CHI TIẾT SẢN PHẨM
// =========================================================================
if ($role === 'customer') {
    if (!$customer) {
        json_out(['ok' => false, 'error' => 'UNAUTHENTICATED', 'msg' => 'Vui lòng đăng nhập để chat với người bán.'], 401);
    }
    $cid = (int)$customer['id'];
    $pid = (int)($_REQUEST['product_id'] ?? 0);

    // Lấy thông tin sản phẩm & chủ shop
    $stP = $pdo->prepare("SELECT p.id, p.name, p.price, p.sale_price, p.stock, p.user_id AS seller_id,
                                 COALESCE(NULLIF(u.shop_name, ''), u.username) AS shop_name
                          FROM products p
                          JOIN users_new u ON u.id = p.user_id
                          WHERE p.id = ?");
    $stP->execute([$pid]);
    $product = $stP->fetch();
    if (!$product) {
        json_out(['ok' => false, 'msg' => 'Không tìm thấy sản phẩm.'], 404);
    }
    $sid = (int)$product['seller_id'];

    // Lấy lịch sử chat của khách với shop theo đúng sản phẩm này
    if ($action === 'fetch') {
        // Nếu chưa có tin nhắn nào -> Chatbot gửi lời chào mở đầu gắn với sản phẩm
        $stCnt = $pdo->prepare("SELECT COUNT(*) FROM chat_messages WHERE product_id = ? AND customer_id = ? AND seller_id = ?");
        $stCnt->execute([$pid, $cid, $sid]);
        if ((int)$stCnt->fetchColumn() === 0) {
            $welcome = "🤖 Xin chào {$customer['full_name']}! Bạn đang quan tâm đến sản phẩm \"{$product['name']}\". Hãy nhắn câu hỏi tại đây, {$product['shop_name']} sẽ phản hồi bạn ngay!";
            $pdo->prepare("INSERT INTO chat_messages (product_id, customer_id, seller_id, sender_role, message, is_read) VALUES (?, ?, ?, 'bot', ?, 1)")
                ->execute([$pid, $cid, $sid, $welcome]);
        }

        // Đánh dấu tin nhắn từ người bán là đã đọc
        $pdo->prepare("UPDATE chat_messages SET is_read = 1 WHERE product_id = ? AND customer_id = ? AND seller_id = ? AND sender_role = 'seller' AND is_read = 0")
            ->execute([$pid, $cid, $sid]);

        $stMsg = $pdo->prepare("SELECT id, sender_role, message, DATE_FORMAT(created_at, '%H:%i %d/%m') AS time
                                FROM chat_messages
                                WHERE product_id = ? AND customer_id = ? AND seller_id = ?
                                ORDER BY id ASC LIMIT 200");
        $stMsg->execute([$pid, $cid, $sid]);

        json_out([
            'ok'       => true,
            'shopName' => $product['shop_name'],
            'messages' => $stMsg->fetchAll(),
        ]);
    }

    // Khách gửi tin nhắn mới
    if ($action === 'send' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $text = trim((string)($_POST['message'] ?? ''));
        if ($text === '') {
            json_out(['ok' => false, 'msg' => 'Nội dung tin nhắn trống.'], 400);
        }
        if (mb_strlen($text) > 1000) {
            json_out(['ok' => false, 'msg' => 'Tin nhắn tối đa 1000 ký tự.'], 400);
        }

        $ins = $pdo->prepare("INSERT INTO chat_messages (product_id, customer_id, seller_id, sender_role, message, is_read) VALUES (?, ?, ?, 'customer', ?, 0)");
        $ins->execute([$pid, $cid, $sid, $text]);

        // Kiểm tra câu hỏi nhanh (giá, tồn kho) để Chatbot phản hồi tức thì
        $botReply = generate_bot_reply($pdo, $pid, $text);
        if ($botReply !== null) {
            $pdo->prepare("INSERT INTO chat_messages (product_id, customer_id, seller_id, sender_role, message, is_read) VALUES (?, ?, ?, 'bot', ?, 1)")
                ->execute([$pid, $cid, $sid, $botReply]);
        }

        json_out(['ok' => true]);
    }
}

// =========================================================================
// LUỒNG 2: NGƯỜI BÁN QUẢN LÝ & TRẢ LỜI CHAT TRONG KÊNH NGƯỜI BÁN
// =========================================================================
if ($role === 'seller') {
    if ($sellerIdSession <= 0) {
        json_out(['ok' => false, 'error' => 'UNAUTHENTICATED', 'msg' => 'Phiên đăng nhập người bán đã hết hạn.'], 401);
    }
    $sid = $sellerIdSession;

    // 1. Lấy danh sách các cuộc trò chuyện theo từng (Sản phẩm + Khách hàng)
    if ($action === 'threads') {
        $sql = "SELECT
                    cm.product_id,
                    cm.customer_id,
                    p.name AS product_name,
                    p.price AS product_price,
                    p.sale_price AS product_sale_price,
                    (SELECT image_path FROM product_images WHERE product_id = p.id ORDER BY is_primary DESC, sort_order ASC, id ASC LIMIT 1) AS product_image,
                    c.full_name AS customer_name,
                    c.email AS customer_email,
                    (SELECT message FROM chat_messages
                     WHERE product_id = cm.product_id AND customer_id = cm.customer_id AND seller_id = cm.seller_id
                     ORDER BY id DESC LIMIT 1) AS last_message,
                    (SELECT DATE_FORMAT(created_at, '%H:%i %d/%m') FROM chat_messages
                     WHERE product_id = cm.product_id AND customer_id = cm.customer_id AND seller_id = cm.seller_id
                     ORDER BY id DESC LIMIT 1) AS last_time,
                    MAX(cm.id) AS last_id,
                    SUM(CASE WHEN cm.sender_role = 'customer' AND cm.is_read = 0 THEN 1 ELSE 0 END) AS unread_count
                FROM chat_messages cm
                JOIN products p ON p.id = cm.product_id
                JOIN customers c ON c.id = cm.customer_id
                WHERE cm.seller_id = ?
                GROUP BY cm.product_id, cm.customer_id, p.name, p.price, p.sale_price, c.full_name, c.email
                ORDER BY last_id DESC";
        $st = $pdo->prepare($sql);
        $st->execute([$sid]);
        $threads = $st->fetchAll();

        foreach ($threads as &$t) {
            $t['product_thumb'] = !empty($t['product_image'])
                ? resolve_product_image_url($t['product_image'])
                : '';
            $t['unread_count'] = (int)$t['unread_count'];
        }
        unset($t);

        json_out(['ok' => true, 'threads' => $threads]);
    }

    // 2. Lấy chi tiết tin nhắn của 1 cuộc hội thoại cụ thể (đúng sản phẩm & khách hàng)
    if ($action === 'fetch') {
        $pid = (int)($_GET['product_id'] ?? 0);
        $cid = (int)($_GET['customer_id'] ?? 0);

        // Đánh dấu tin nhắn khách gửi là đã đọc
        $pdo->prepare("UPDATE chat_messages SET is_read = 1 WHERE product_id = ? AND customer_id = ? AND seller_id = ? AND sender_role = 'customer' AND is_read = 0")
            ->execute([$pid, $cid, $sid]);

        $stMsg = $pdo->prepare("SELECT id, sender_role, message, DATE_FORMAT(created_at, '%H:%i %d/%m') AS time
                                FROM chat_messages
                                WHERE product_id = ? AND customer_id = ? AND seller_id = ?
                                ORDER BY id ASC LIMIT 300");
        $stMsg->execute([$pid, $cid, $sid]);

        json_out(['ok' => true, 'messages' => $stMsg->fetchAll()]);
    }
    // 3. Người bán gửi tin nhắn phản hồi khách theo sản phẩm
    if ($action === 'send' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $pid  = (int)($_POST['product_id'] ?? 0);
        $cid  = (int)($_POST['customer_id'] ?? 0);
        $text = trim((string)($_POST['message'] ?? ''));

        if ($pid <= 0 || $cid <= 0 || $text === '') {
            json_out(['ok' => false, 'msg' => 'Dữ liệu gửi tin không hợp lệ.'], 400);
        }

        // Xác nhận sản phẩm đúng thuộc người bán này
        $chk = $pdo->prepare("SELECT id FROM products WHERE id = ? AND user_id = ?");
        $chk->execute([$pid, $sid]);
        if (!$chk->fetch()) {
            json_out(['ok' => false, 'msg' => 'Sản phẩm không thuộc quyền quản lý của bạn.'], 403);
        }

        $ins = $pdo->prepare("INSERT INTO chat_messages (product_id, customer_id, seller_id, sender_role, message, is_read) VALUES (?, ?, ?, 'seller', ?, 0)");
        $ins->execute([$pid, $cid, $sid, $text]);
        json_out(['ok' => true]);
    }
}

json_out(['ok' => false, 'msg' => 'Yêu cầu không hợp lệ.'], 400);