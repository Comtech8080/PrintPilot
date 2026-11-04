<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/folder_properties.php';
$user = require_authentication();
require_permission($user, 'view_library');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
session_write_close();
try {
    $library = library_by_id((int) ($_GET['library_id'] ?? 0));
    $relative = normalize_library_relative_path((string) ($_GET['path'] ?? ''));
    $path = library_absolute_path($library, $relative);
    $properties = folder_properties($path);
    echo json_encode(['status' => 'ok', 'name' => $relative === '' ? 'Library root' : basename($relative), 'path' => $relative === '' ? '/' : $relative, 'library' => $library['name'], 'properties' => $properties], JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    http_response_code(422);
    echo json_encode(['status' => 'error', 'message' => $e->getMessage()], JSON_THROW_ON_ERROR);
}
