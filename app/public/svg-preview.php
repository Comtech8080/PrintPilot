<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/bootstrap.php';
require_authentication();

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$id) {
    http_response_code(400);
    exit('Invalid SVG file ID.');
}
$file = db_one(
    'SELECT mf.*, l.root_path FROM model_files mf JOIN models m ON m.id = mf.model_id JOIN libraries l ON l.id = m.library_id WHERE mf.id = :id AND mf.missing_at IS NULL AND m.missing_at IS NULL',
    ['id' => $id]
);
if ($file === null || strtolower((string) $file['extension']) !== 'svg') {
    http_response_code(404);
    exit('SVG file not found.');
}

try {
    $path = model_file_absolute_path($file);
    $safe = svg_sanitized_markup($path);
} catch (Throwable $exception) {
    http_response_code(422);
    header('Content-Type: text/plain; charset=utf-8');
    exit($exception->getMessage());
}

$modified = filemtime($path) ?: time();
$etag = '"' . hash('sha256', (string) ($file['sha256'] ?? '') . '|' . $modified . '|svg-safe-v1') . '"';
if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
    http_response_code(304);
    exit;
}

header('Content-Type: image/svg+xml; charset=utf-8');
header('Content-Disposition: inline; filename="safe-preview.svg"');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Cross-Origin-Resource-Policy: same-origin');
header("Content-Security-Policy: default-src 'none'; img-src data:; style-src 'unsafe-inline'; sandbox");
header('Cache-Control: private, max-age=3600');
header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $modified) . ' GMT');
header('ETag: ' . $etag);
echo $safe['markup'];
