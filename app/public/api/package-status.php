<?php
declare(strict_types=1);
require_once __DIR__ . '/../../src/bootstrap.php';
$user = require_authentication();
require_role($user, ['owner', 'admin']);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
$id = (string) ($_GET['id'] ?? '');
if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $id)) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Invalid package ID.']);
    exit;
}
$row = db_one('SELECT id, original_name, package_version, status, size_bytes, sha256, metadata, error_message, uploaded_at, validated_at, installed_at, updated_at FROM package_uploads WHERE id = :id', ['id' => $id]);
if ($row === null) {
    http_response_code(404);
    echo json_encode(['status' => 'error', 'message' => 'Package not found.']);
    exit;
}
echo json_encode(['status' => 'ok', 'package' => $row], JSON_UNESCAPED_SLASHES);
