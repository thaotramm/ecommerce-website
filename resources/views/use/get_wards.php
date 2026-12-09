<?php
require_once 'db.php';
header('Content-Type: application/json; charset=utf-8');

$province_id = (int)($_GET['province_id'] ?? 0);
if ($province_id <= 0) {
    echo json_encode([]);
    exit;
}

$stmt = $pdo->prepare("SELECT id, COALESCE(name_with_type, name) AS name FROM wards WHERE province_id = ? ORDER BY name ASC");
$stmt->execute([$province_id]);
echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
