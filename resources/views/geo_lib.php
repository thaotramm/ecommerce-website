<?php
/** Bản đồ: tọa độ, khoảng cách, phí vận chuyển. */

// Tọa độ trung tâm các tỉnh/thành (34 tỉnh sau sáp nhập 2025 + một số tên cũ) — dùng khi không định vị được chính xác
function province_centroids(): array {
    return [
        'ha noi'=>[21.0285,105.8542],'hue'=>[16.4637,107.5909],'lai chau'=>[22.3964,103.4584],'dien bien'=>[21.3860,103.0230],
        'son la'=>[21.3256,103.9188],'lang son'=>[21.8537,106.7610],'quang ninh'=>[20.9500,107.0800],'thanh hoa'=>[19.8067,105.7852],
        'nghe an'=>[18.6796,105.6813],'ha tinh'=>[18.3428,105.9057],'cao bang'=>[22.6657,106.2522],'tuyen quang'=>[21.8233,105.2181],
        'lao cai'=>[22.4809,103.9755],'thai nguyen'=>[21.5672,105.8252],'phu tho'=>[21.3227,105.4019],'bac ninh'=>[21.1861,106.0763],
        'hung yen'=>[20.6464,106.0511],'hai phong'=>[20.8449,106.6881],'ninh binh'=>[20.2506,105.9745],'quang tri'=>[16.8163,107.1003],
        'da nang'=>[16.0544,108.2022],'quang ngai'=>[15.1205,108.7923],'gia lai'=>[13.9833,108.0000],'khanh hoa'=>[12.2388,109.1967],
        'lam dong'=>[11.9404,108.4583],'dak lak'=>[12.6667,108.0500],'ho chi minh'=>[10.8231,106.6297],'dong nai'=>[10.9574,106.8427],
        'tay ninh'=>[11.3100,106.0980],'can tho'=>[10.0452,105.7469],'vinh long'=>[10.2537,105.9722],'dong thap'=>[10.4600,105.6330],
        'ca mau'=>[9.1769,105.1524],'an giang'=>[10.3711,105.4328],
        // tên cũ
        'quang nam'=>[15.5394,108.0191],'binh duong'=>[10.9804,106.6519],'ba ria vung tau'=>[10.3460,107.0843],'thua thien hue'=>[16.4637,107.5909],
        'kien giang'=>[10.0125,105.0809],'long an'=>[10.5333,106.4167],'tien giang'=>[10.3600,106.3600],'ben tre'=>[10.2434,106.3756],
        'binh dinh'=>[13.7820,109.2190],'phu yen'=>[13.0882,109.0929],'binh thuan'=>[10.9289,108.1021],'dak nong'=>[12.0000,107.6900],
        'kon tum'=>[14.3500,108.0000],'ninh thuan'=>[11.5650,108.9886],'nam dinh'=>[20.4388,106.1621],'thai binh'=>[20.4463,106.3366],
        'hai duong'=>[20.9373,106.3146],'vinh phuc'=>[21.3089,105.6049],'bac giang'=>[21.2731,106.1946],'hoa binh'=>[20.8133,105.3383],
        'yen bai'=>[21.7168,104.8986],'ha giang'=>[22.8233,104.9836],'bac kan'=>[22.1470,105.8348],'ha nam'=>[20.5835,105.9230],
        'quang binh'=>[17.4690,106.6220],'tra vinh'=>[9.9347,106.3453],'soc trang'=>[9.6037,105.9739],'bac lieu'=>[9.2940,105.7216],
        'hau giang'=>[9.7840,105.4700],'binh phuoc'=>[11.7512,106.7235],
    ];
}

function geo_norm(string $name): string {
    $s = strtolower(vietqr_ascii($name));
    $s = preg_replace('/^(thanh pho|tinh|tp)\s+/', '', trim($s));
    $s = str_replace(['tp hcm', 'sai gon', 'thanh pho ho chi minh'], 'ho chi minh', $s);
    return trim($s);
}

function province_centroid(string $provinceName): ?array {
    $key = geo_norm($provinceName);
    $map = province_centroids();
    if (isset($map[$key])) return ['lat' => $map[$key][0], 'lng' => $map[$key][1], 'precision' => 'province'];
    foreach ($map as $k => $v) if ($key !== '' && (str_contains($key, $k) || str_contains($k, $key))) return ['lat' => $v[0], 'lng' => $v[1], 'precision' => 'province'];
    return null;
}

function geo_http_get(string $url, int $timeout = 4): ?string {
    $ctx = stream_context_create(['http' => [
        'method' => 'GET', 'timeout' => $timeout, 'ignore_errors' => true,
        'header' => "User-Agent: KoraBox-Shop/1.0 (contact: " . MAIL_FROM . ")\r\nAccept: application/json\r\n",
    ], 'ssl' => ['verify_peer' => true]]);
    $r = @file_get_contents($url, false, $ctx);
    return $r === false ? null : $r;
}

/** Định vị bằng OpenStreetMap Nominatim (có cache). Trả về ['lat','lng','precision'] hoặc null. */
function geocode_query(PDO $pdo, string $q): ?array {
    $q = trim(preg_replace('/\s+/', ' ', $q));
    if ($q === '') return null;
    $h = sha1(mb_strtolower($q));
    try {
        $st = $pdo->prepare('SELECT lat, lng FROM geo_cache WHERE qhash = ?');
        $st->execute([$h]);
        if ($r = $st->fetch()) return ['lat' => (float)$r['lat'], 'lng' => (float)$r['lng'], 'precision' => 'cached'];
    } catch (Throwable $e) { // bảng cache chưa có -> tự tạo, vẫn tiếp tục định vị bình thường
        try {
            $pdo->exec('CREATE TABLE IF NOT EXISTS geo_cache (qhash CHAR(40) NOT NULL PRIMARY KEY, query_text VARCHAR(300) NOT NULL,
                        lat DECIMAL(10,7) NOT NULL, lng DECIMAL(10,7) NOT NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        } catch (Throwable $e2) {}
    }

    $json = geo_http_get('https://nominatim.openstreetmap.org/search?format=jsonv2&limit=1&countrycodes=vn&q=' . rawurlencode($q));
    if ($json) {
        $arr = json_decode($json, true);
        if (is_array($arr) && !empty($arr[0]['lat'])) {
            $lat = (float)$arr[0]['lat']; $lng = (float)$arr[0]['lon'];
            try {
                $pdo->prepare('INSERT IGNORE INTO geo_cache (qhash, query_text, lat, lng) VALUES (?,?,?,?)')->execute([$h, mb_substr($q, 0, 300), $lat, $lng]);
            } catch (Throwable $e) {}
            return ['lat' => $lat, 'lng' => $lng, 'precision' => 'address'];
        }
    }
    return null;
}

/** Tọa độ của 1 địa chỉ: thử đầy đủ -> xã/phường -> tâm tỉnh. */
function geocode_address(PDO $pdo, string $street, string $ward, string $province): ?array {
    $tries = [];
    if (trim($street) !== '') $tries[] = trim($street) . ', ' . $ward . ', ' . $province . ', Việt Nam';
    if (trim($ward) !== '')   $tries[] = $ward . ', ' . $province . ', Việt Nam';
    foreach ($tries as $i => $q) {
        $g = geocode_query($pdo, $q);
        if ($g) { $g['precision'] = $i === 0 && trim($street) !== '' ? 'address' : 'ward'; return $g; }
    }
    return province_centroid($province);
}

function haversine_km(float $lat1, float $lng1, float $lat2, float $lng2): float {
    $R = 6371.0;
    $dLat = deg2rad($lat2 - $lat1); $dLng = deg2rad($lng2 - $lng1);
    $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
    return $R * 2 * atan2(sqrt($a), sqrt(1 - $a));
}

/** Quãng đường lái xe (km) theo OSRM; nếu lỗi thì dùng đường chim bay × hệ số. */
function route_distance_km(float $lat1, float $lng1, float $lat2, float $lng2): array {
    $url = sprintf('https://router.project-osrm.org/route/v1/driving/%F,%F;%F,%F?overview=false', $lng1, $lat1, $lng2, $lat2);
    $json = geo_http_get($url, 4);
    if ($json) {
        $d = json_decode($json, true);
        if (($d['code'] ?? '') === 'Ok' && isset($d['routes'][0]['distance'])) {
            return ['km' => round($d['routes'][0]['distance'] / 1000, 1), 'source' => 'osrm'];
        }
    }
    return ['km' => round(haversine_km($lat1, $lng1, $lat2, $lng2) * SHIP_ROAD_FACTOR, 1), 'source' => 'estimate'];
}

function shipping_fee_for_km(float $km): int {
    $fee = SHIP_BASE_FEE;
    if ($km > SHIP_BASE_KM) $fee += (min($km, SHIP_MID_KM) - SHIP_BASE_KM) * SHIP_MID_PER_KM;
    if ($km > SHIP_MID_KM)  $fee += ($km - SHIP_MID_KM) * SHIP_FAR_PER_KM;
    $fee = min($fee, SHIP_MAX_FEE);
    return (int)(round($fee / 1000) * 1000);
}

/** Địa chỉ + tọa độ gốc của người bán (lấy từ hồ sơ người bán use/seller_profiles.json). */
function get_seller_origin(PDO $pdo, int $sellerId): ?array {
    static $cache = [];
    if (isset($cache[$sellerId])) return $cache[$sellerId];
    try { return $cache[$sellerId] = get_seller_origin_raw($pdo, $sellerId); }
    catch (Throwable $e) { error_log('get_seller_origin: ' . $e->getMessage()); return $cache[$sellerId] = null; }
}
function get_seller_origin_raw(PDO $pdo, int $sellerId): ?array {
    $cache = [];
    $file = __DIR__ . '/use/seller_profiles.json';
    $all = is_file($file) ? (json_decode((string)file_get_contents($file), true) ?: []) : [];
    $ex = $all[(string)$sellerId] ?? [];
    $provId = (int)($ex['province_id'] ?? 0); $wardId = (int)($ex['ward_id'] ?? 0);
    if ($provId <= 0) return $cache[$sellerId] = null;
    $loc = $wardId > 0 ? find_location($provId, $wardId) : null;
    if (!$loc) {
        $st = $pdo->prepare('SELECT full_name FROM provinces WHERE id = ?'); $st->execute([$provId]);
        $pn = (string)($st->fetchColumn() ?: '');
        if ($pn === '') return $cache[$sellerId] = null;
        $loc = ['ward' => '', 'province' => $pn];
    }
    $street = trim((string)($ex['address_detail'] ?? ''));
    $g = geocode_address($pdo, $street, $loc['ward'], $loc['province']);
    if (!$g) return $cache[$sellerId] = null;
    return $cache[$sellerId] = [
        'lat' => $g['lat'], 'lng' => $g['lng'], 'precision' => $g['precision'],
        'province' => $loc['province'], 'ward' => $loc['ward'],
        'label' => trim(($street !== '' ? $street . ', ' : '') . ($loc['ward'] !== '' ? $loc['ward'] . ', ' : '') . $loc['province']),
    ];
}

/** Phí ship từ shop tới điểm giao. */
function calc_shipping(PDO $pdo, int $sellerId, array $dest): array {
    try { $o = get_seller_origin($pdo, $sellerId); } catch (Throwable $e) { $o = null; }
    if (!$o || empty($dest['lat'])) {
        return ['fee' => SHIP_DEFAULT_FEE, 'km' => null, 'source' => 'default', 'origin' => $o,
                'note' => 'Shop chưa cập nhật địa chỉ hoặc không định vị được — áp dụng phí ship mặc định.'];
    }
    $r = route_distance_km($o['lat'], $o['lng'], (float)$dest['lat'], (float)$dest['lng']);
    return ['fee' => shipping_fee_for_km($r['km']), 'km' => $r['km'], 'source' => $r['source'], 'origin' => $o, 'note' => ''];
}
