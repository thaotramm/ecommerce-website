<?php
// GET locations.php?province_id=12  ->  [{"id":..,"name":"Phường ..."}, ...]
require_once __DIR__ . '/db.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: public, max-age=86400');
$st = $pdo->prepare('SELECT id, name_with_type AS name FROM wards WHERE province_id = ? ORDER BY name');
$st->execute([(int)($_GET['province_id'] ?? 0)]);
echo json_encode($st->fetchAll(), JSON_UNESCAPED_UNICODE);
