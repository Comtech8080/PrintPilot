<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/bootstrap.php';

$fileId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
$expiresAt = filter_input(INPUT_GET, 'expires', FILTER_VALIDATE_INT);
$signature = trim((string) ($_GET['signature'] ?? ''));
if (!$fileId || !$expiresAt || !model_launch_signature_is_valid((int) $fileId, (int) $expiresAt, $signature)) {
    http_response_code(403);
    exit('This model launch link is invalid or has expired. Return to PrintPilot and try again.');
}

$file = db_one(
    'SELECT mf.*, l.root_path FROM model_files mf JOIN models m ON m.id = mf.model_id JOIN libraries l ON l.id = m.library_id WHERE mf.id = :id AND mf.missing_at IS NULL AND m.missing_at IS NULL',
    ['id' => (int) $fileId]
);
if ($file === null || mb_strtolower((string) $file['extension']) !== '3mf') {
    http_response_code(404);
    exit('3MF file not found.');
}

$root = realpath((string) $file['root_path']);
$path = realpath(safe_join((string) $file['root_path'], (string) $file['relative_path']));
if ($root === false || $path === false || (!str_starts_with($path, $root . DIRECTORY_SEPARATOR) && $path !== $root) || !is_file($path) || !is_readable($path)) {
    http_response_code(404);
    exit('File is unavailable.');
}

$size = filesize($path);
if ($size === false) {
    http_response_code(500);
    exit('Unable to determine file size.');
}

$filename = sanitize_upload_filename((string) $file['filename']);
$asciiFilename = preg_replace('/[^A-Za-z0-9._ -]+/', '_', $filename) ?: 'model.3mf';
header('Content-Type: application/vnd.ms-package.3dmanufacturing-3dmodel+xml');
header('Content-Disposition: attachment; filename="' . addcslashes($asciiFilename, "\\\"") . '"; filename*=UTF-8\'\'' . rawurlencode($filename));
header('Content-Length: ' . (int) $size);
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store, max-age=0');
header('Pragma: no-cache');

if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'HEAD' || (int) $size === 0) {
    exit;
}

set_time_limit(0);
$handle = fopen($path, 'rb');
if (!is_resource($handle)) {
    http_response_code(500);
    exit('Unable to open file.');
}

while (!feof($handle)) {
    $chunk = fread($handle, 1024 * 1024);
    if ($chunk === false) {
        break;
    }
    echo $chunk;
    if (connection_aborted()) {
        break;
    }
    flush();
}
fclose($handle);
