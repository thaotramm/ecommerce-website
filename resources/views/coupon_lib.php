<?php
/** Mã giảm giá của người bán + tính tiền thanh toán (giảm giá + phí ship). */

function coupon_discount_label(array $c): string {
    $v = (int)$c['discount_value'];
    if ($c['discount_type'] === 'shipping') {
        return 'Giảm phí ship ' . money($v);
    }
    if ($c['discount_type'] === 'percent') {
        $s = 'Giảm ' . $v . '%';
        if (!empty($c['max_discount'])) $s .= ' (tối đa ' . money($c['max_discount']) . ')';
        return $s;
    }
    return 'Giảm ' . money($v);
}


/** Các mã đang dùng được (đang bật, trong hạn, còn lượt) của 1 shop, kèm danh sách sản phẩm áp dụng. */
function get_active_coupons(PDO $pdo, int $sellerId): array {
    $st = $pdo->prepare("SELECT * FROM coupons
                         WHERE seller_id = ? AND status = 'active'
                           AND (start_at IS NULL OR start_at <= NOW())
                           AND (end_at IS NULL OR end_at >= NOW())
                           AND (usage_limit IS NULL OR used_count < usage_limit)
                         ORDER BY created_at DESC");
    $st->execute([$sellerId]);
    $rows = $st->fetchAll();
    if (!$rows) return [];
    $ids = array_column($rows, 'id');
    $in = implode(',', array_fill(0, count($ids), '?'));
    $sp = $pdo->prepare("SELECT coupon_id, product_id FROM coupon_products WHERE coupon_id IN ($in)");
    $sp->execute($ids);
    $map = [];
    foreach ($sp->fetchAll() as $r) $map[(int)$r['coupon_id']][] = (int)$r['product_id'];
    foreach ($rows as &$c) $c['product_ids'] = $map[(int)$c['id']] ?? [];   // rỗng = áp dụng toàn shop
    unset($c);
    return $rows;
}

/** Mã đang áp dụng cho 1 sản phẩm (hiển thị ở trang sản phẩm). */
function get_product_coupons(PDO $pdo, int $sellerId, int $productId): array {
    return array_values(array_filter(get_active_coupons($pdo, $sellerId),
        fn($c) => !$c['product_ids'] || in_array($productId, $c['product_ids'], true)));
}

/** Tính giảm giá của 1 mã cho các dòng hàng của shop. Trả về ['discount'=>int] hoặc ['error'=>string]. */
function coupon_apply(PDO $pdo, array $coupon, array $shopItems, int $customerId): array {
    $eligible = 0;
    foreach ($shopItems as $it) {
        if (!$coupon['product_ids'] || in_array((int)$it['product_id'], $coupon['product_ids'], true)) $eligible += $it['subtotal'];
    }
    if ($eligible <= 0) return ['error' => 'Mã này không áp dụng cho các sản phẩm trong giỏ của shop.'];
    if ($eligible < (float)$coupon['min_order']) {
        return ['error' => 'Cần mua tối thiểu ' . money($coupon['min_order']) . ' sản phẩm áp dụng để dùng mã này.'];
    }
    $st = $pdo->prepare('SELECT COUNT(*) FROM coupon_usages cu JOIN orders o ON o.id = cu.order_id
                         WHERE cu.coupon_id = ? AND cu.customer_id = ? AND o.status <> \'cancelled\'');
    $st->execute([$coupon['id'], $customerId]);
    if ((int)$st->fetchColumn() > 0) return ['error' => 'Bạn đã sử dụng mã này rồi.'];

    if ($coupon['discount_type'] === 'shipping') {
        return ['discount' => (int)floor((float)$coupon['discount_value']), 'is_shipping' => true];
    }

    $d = $coupon['discount_type'] === 'percent'
        ? $eligible * ((float)$coupon['discount_value'] / 100)
        : (float)$coupon['discount_value'];
    if ($coupon['discount_type'] === 'percent' && !empty($coupon['max_discount'])) $d = min($d, (float)$coupon['max_discount']);
    $d = (int)floor(min($d, $eligible));
    return ['discount' => $d];

}

/**
 * Báo giá thanh toán cho từng shop từ CÁC SẢN PHẨM ĐƯỢC TÍCH CHỌN: tạm tính, mã giảm giá sản phẩm,
 * mã giảm phí vận chuyển, phí ship, tổng.
 * $items       = chỉ các dòng giỏ hàng khách đã tích chọn.
 * $couponInputs = [sellerId => ['product' => 'MÃ' | '', 'ship' => 'MÃ' | '']] (khách chọn từ danh sách, không gõ mã).
 * $dest        = ['lat','lng'] hoặc null nếu chưa chọn địa chỉ.
 */
function compute_checkout(PDO $pdo, array $items, ?array $dest, array $couponInputs, int $customerId): array {
    $bySeller = [];
    foreach ($items as $it) {
        $sid = (int)$it['seller_id'];
        $bySeller[$sid]['shop_name'] = $it['shop_name'] ?: ('Cửa hàng #' . $sid);
        $bySeller[$sid]['items'][] = $it;
        $bySeller[$sid]['subtotal'] = ($bySeller[$sid]['subtotal'] ?? 0) + $it['subtotal'];
    }
    $grand = 0; $shipTotal = 0; $discTotal = 0; $shipDiscTotal = 0; $subTotal = 0;
    foreach ($bySeller as $sid => &$g) {
        // 1) Danh sách mã của shop, tách 2 nhóm; mỗi mã kèm trạng thái "dùng được / chưa đủ điều kiện"
        $g['product_coupons'] = []; $g['ship_coupons'] = [];
        foreach (get_active_coupons($pdo, $sid) as $c) {
            $res = coupon_apply($pdo, $c, $g['items'], $customerId);
            $c['usable']  = !isset($res['error']);
            $c['reason']  = $res['error'] ?? '';
            $c['preview'] = (int)($res['discount'] ?? 0);
            if ($c['discount_type'] === 'shipping') $g['ship_coupons'][] = $c; else $g['product_coupons'][] = $c;
        }

        // 2) Mã khách đã chọn (mỗi nhóm tối đa 1 mã)
        $in = $couponInputs[$sid] ?? [];
        if (is_string($in)) $in = ['product' => $in];   // tương thích kiểu cũ
        $g['coupon'] = null; $g['coupon_error'] = ''; $g['ship_coupon'] = null; $g['ship_coupon_error'] = '';
        $pick = function (array $list, string $code, &$chosen, &$err) {
            $chosen = null; $err = '';
            $code = strtoupper(trim($code));
            if ($code === '') return;
            foreach ($list as $c) {
                if (strtoupper($c['code']) !== $code) continue;
                if ($c['usable']) $chosen = $c; else $err = 'Mã ' . $c['code'] . ': ' . $c['reason'];
                return;
            }
            $err = 'Mã "' . $code . '" không tồn tại, đã hết hạn hoặc hết lượt.';
        };
        $pick($g['product_coupons'], (string)($in['product'] ?? ''), $g['coupon'],      $g['coupon_error']);
        $pick($g['ship_coupons'],    (string)($in['ship'] ?? ''),    $g['ship_coupon'], $g['ship_coupon_error']);

        // 3) Giảm giá sản phẩm
        $g['discount'] = $g['coupon'] ? (int)$g['coupon']['preview'] : 0;

        // 4) Phí vận chuyển (theo bản đồ) rồi trừ mã giảm phí ship (tối đa bằng đúng phí ship)
        $g['shipping'] = null; $g['ship_fee_raw'] = 0;
        if ($dest) {
            $g['shipping'] = calc_shipping($pdo, $sid, $dest);
            $g['ship_fee_raw'] = (int)$g['shipping']['fee'];
            if (SHIP_FREE_OVER > 0 && ($g['subtotal'] - $g['discount']) >= SHIP_FREE_OVER) $g['ship_fee_raw'] = 0;
        }
        $g['ship_discount'] = ($g['ship_coupon'] && $dest) ? min((int)$g['ship_coupon']['preview'], $g['ship_fee_raw']) : 0;
        $g['ship_fee'] = $g['ship_fee_raw'] - $g['ship_discount'];

        // 5) Thành tiền của shop = tiền hàng - giảm giá + phí ship còn phải trả
        $g['total'] = max(0, $g['subtotal'] - $g['discount']) + $g['ship_fee'];

        $grand += $g['total']; $shipTotal += $g['ship_fee']; $discTotal += $g['discount'];
        $shipDiscTotal += $g['ship_discount']; $subTotal += $g['subtotal'];
    }
    unset($g);
    return ['shops' => $bySeller, 'grand' => $grand, 'ship_total' => $shipTotal, 'discount_total' => $discTotal,
            'ship_discount_total' => $shipDiscTotal, 'subtotal' => $subTotal];
}

/** Dữ liệu JSON gửi cho trang thanh toán (dùng chung cho checkout.php và checkout_quote.php). */
function checkout_quote_payload(array $q, ?array $dest): array {
    $couponRow = function (array $c): array {
        $detail = ($c['min_order'] > 0 ? 'Đơn từ ' . money($c['min_order']) : 'Không yêu cầu đơn tối thiểu')
                . (!empty($c['end_at']) ? ' · HSD ' . date('d/m/Y', strtotime($c['end_at'])) : '');
        if (!empty($c['product_ids'])) $detail .= ' · chỉ một số sản phẩm';
        return ['code' => $c['code'], 'title' => (string)($c['title'] ?? ''), 'label' => coupon_discount_label($c),
                'detail' => $detail, 'usable' => (bool)$c['usable'], 'reason' => (string)$c['reason']];
    };
    $out = [
        'ok' => true,
        'dest' => $dest ? ['lat' => $dest['lat'], 'lng' => $dest['lng'], 'precision' => $dest['precision'] ?? null] : null,
        'subtotal' => $q['subtotal'], 'discount_total' => $q['discount_total'], 'ship_discount_total' => $q['ship_discount_total'],
        'ship_total' => $q['ship_total'], 'grand' => $q['grand'], 'shops' => [],
    ];
    foreach ($q['shops'] as $sid => $g) {
        $out['shops'][$sid] = [
            'shop_name' => $g['shop_name'], 'subtotal' => $g['subtotal'],
            'discount' => $g['discount'], 'coupon_code' => $g['coupon']['code'] ?? null, 'coupon_error' => $g['coupon_error'],
            'ship_discount' => $g['ship_discount'], 'ship_coupon_code' => $g['ship_coupon']['code'] ?? null, 'ship_coupon_error' => $g['ship_coupon_error'],
            'ship_fee' => $g['ship_fee'], 'ship_fee_raw' => $g['ship_fee_raw'], 'total' => $g['total'],
            'km' => $g['shipping']['km'] ?? null, 'source' => $g['shipping']['source'] ?? null,
            'origin' => ($g['shipping']['origin'] ?? null) ? ['lat' => $g['shipping']['origin']['lat'], 'lng' => $g['shipping']['origin']['lng'], 'province' => $g['shipping']['origin']['province'], 'label' => $g['shipping']['origin']['label']] : null,
            'product_coupons' => array_map($couponRow, $g['product_coupons']),
            'ship_coupons'    => array_map($couponRow, $g['ship_coupons']),
        ];
    }
    return $out;
}

/** Mã khách đã chọn từ form: coupon_product[sid]=MÃ, coupon_ship[sid]=MÃ  ->  [sid => ['product'=>..., 'ship'=>...]] */
function checkout_coupon_inputs(array $post): array {
    $out = [];
    foreach (['product' => 'coupon_product', 'ship' => 'coupon_ship'] as $slot => $key) {
        foreach ((array)($post[$key] ?? []) as $k => $v) $out[(int)$k][$slot] = strtoupper(trim((string)$v));
    }
    return $out;
}

/** Các dòng giỏ hàng khách đã tích chọn (sel[] = cart_id), giữ nguyên thứ tự giỏ. */
function checkout_selected_items(array $allItems, array $post): array {
    $ids = array_map('intval', (array)($post['sel'] ?? []));
    return array_values(array_filter($allItems, fn($it) => in_array((int)$it['cart_id'], $ids, true)));
}

/** Hoàn lại lượt dùng mã khi đơn bị hủy. */
function release_coupon_for_order(PDO $pdo, int $orderId): void {
    $st = $pdo->prepare('SELECT id, coupon_id FROM coupon_usages WHERE order_id = ?');
    $st->execute([$orderId]);
    foreach ($st->fetchAll() as $u) {
        $pdo->prepare('UPDATE coupons SET used_count = GREATEST(0, used_count - 1) WHERE id = ?')->execute([$u['coupon_id']]);
        $pdo->prepare('DELETE FROM coupon_usages WHERE id = ?')->execute([$u['id']]);
    }
}
