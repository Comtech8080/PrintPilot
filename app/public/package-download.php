<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/bootstrap.php';
$user = require_authentication();
require_permission($user, 'manage_packages');

$id = (string) ($_GET['id'] ?? '');
if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $id)) {
    http_response_code(400);
    exit('Invalid package ID.');
}

$record = db_one(
    'SELECT id, original_name, stored_path, package_version, status, size_bytes, sha256 FROM package_uploads WHERE id = :id',
    ['id' => $id]
);
if ($record === null) {
    http_response_code(404);
    exit('Package not found.');
}

$packagesRoot = realpath(app_data_dir() . '/packages');
$path = realpath((string) $record['stored_path']);
if ($packagesRoot === false || $path === false || !str_starts_with($path, $packagesRoot . DIRECTORY_SEPARATOR) || !is_file($path) || !is_readable($path)) {
    http_response_code(404);
    exit('The saved package archive is no longer available.');
}

$version = trim((string) ($record['package_version'] ?? ''));
$downloadName = $version !== '' ? 'printpilot-' . preg_replace('/[^0-9A-Za-z._-]+/', '-', $version) . '.tar.gz' : sanitize_upload_filename((string) $record['original_name']);
if (!str_ends_with(strtolower($downloadName), '.tar.gz')) {
    $downloadName .= '.tar.gz';
}
$asciiName = preg_replace('/[^A-Za-z0-9._-]+/', '_', $downloadName) ?: 'printpilot-package.tar.gz';
$size = filesize($path);
if ($size === false) {
    http_response_code(500);
    exit('Unable to determine package size.');
}

header('Content-Type: application/gzip');
header('Content-Disposition: attachment; filename="' . addcslashes($asciiName, "\\\"") . '"; filename*=UTF-8\'\'' . rawurlencode($downloadName));
header('Content-Length: ' . (string) $size);
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
readfile($path);
