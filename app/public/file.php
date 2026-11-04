<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/bootstrap.php';
require_authentication();

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$id) {
    http_response_code(400);
    exit('Invalid file ID.');
}

$file = db_one(
    'SELECT mf.*, l.root_path FROM model_files mf JOIN models m ON m.id = mf.model_id JOIN libraries l ON l.id = m.library_id WHERE mf.id = :id AND mf.missing_at IS NULL',
    ['id' => $id]
);
if ($file === null) {
    http_response_code(404);
    exit('File not found.');
}

$root = realpath((string) $file['root_path']);
$path = realpath(safe_join((string) $file['root_path'], (string) $file['relative_path']));
if ($root === false || $path === false || (!str_starts_with($path, $root . DIRECTORY_SEPARATOR) && $path !== $root) || !is_file($path) || !is_readable($path)) {
    http_response_code(404);
    exit('File is unavailable.');
}

$extension = mb_strtolower((string) $file['extension']);
$textExtensions = ['txt', 'md', 'markdown', 'json', 'csv', 'log', 'gcode', 'ini', 'cfg', 'yaml', 'yml', 'xml'];
$inlineAllowed = in_array($extension, image_extensions(), true)
    || $extension === 'pdf'
    || in_array($extension, $textExtensions, true);
$inline = isset($_GET['inline']) && $inlineAllowed;
$disposition = $inline ? 'inline' : 'attachment';
$contentType = (string) ($file['media_type'] ?? '');
if ($extension === 'pdf') {
    $contentType = 'application/pdf';
} elseif ($inline && in_array($extension, $textExtensions, true)) {
    $contentType = 'text/plain; charset=utf-8';
} elseif ($contentType === '') {
    $detected = function_exists('mime_content_type') ? @mime_content_type($path) : false;
    $contentType = is_string($detected) && $detected !== '' ? $detected : 'application/octet-stream';
}

$size = filesize($path);
if ($size === false) {
    http_response_code(500);
    exit('Unable to determine file size.');
}
$size = (int) $size;
$filename = sanitize_upload_filename((string) $file['filename']);
$asciiFilename = preg_replace('/[^A-Za-z0-9._ -]+/', '_', $filename) ?: 'download';
$modified = filemtime($path) ?: time();
$etag = '"' . hash('sha256', $path . '|' . $size . '|' . $modified) . '"';

header('Content-Type: ' . $contentType);
header("Content-Disposition: {$disposition}; filename=\"" . addcslashes($asciiFilename, "\\\"") . "\"; filename*=UTF-8''" . rawurlencode($filename));
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Cross-Origin-Resource-Policy: same-origin');
header('Cache-Control: private, max-age=3600');
header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $modified) . ' GMT');
header('ETag: ' . $etag);
header('Accept-Ranges: bytes');
if ($inline && in_array($extension, $textExtensions, true)) {
    header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; sandbox");
}

if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
    http_response_code(304);
    exit;
}

$start = 0;
$end = max(0, $size - 1);
$status = 200;
$range = trim((string) ($_SERVER['HTTP_RANGE'] ?? ''));
if ($range !== '') {
    if (preg_match('/^bytes=(\d*)-(\d*)$/', $range, $matches) !== 1 || ($matches[1] === '' && $matches[2] === '')) {
        header('Content-Range: bytes */' . $size);
        http_response_code(416);
        exit;
    }

    if ($matches[1] === '') {
        $suffix = (int) $matches[2];
        if ($suffix <= 0) {
            header('Content-Range: bytes */' . $size);
            http_response_code(416);
            exit;
        }
        $start = max(0, $size - $suffix);
    } else {
        $start = (int) $matches[1];
        if ($matches[2] !== '') {
            $end = min($end, (int) $matches[2]);
        }
    }

    if ($start > $end || $start >= $size) {
        header('Content-Range: bytes */' . $size);
        http_response_code(416);
        exit;
    }
    $status = 206;
    header("Content-Range: bytes {$start}-{$end}/{$size}");
}

$length = $size === 0 ? 0 : ($end - $start + 1);
http_response_code($status);
header('Content-Length: ' . $length);
if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'HEAD' || $length === 0) {
    exit;
}

set_time_limit(0);
$handle = fopen($path, 'rb');
if (!is_resource($handle)) {
    http_response_code(500);
    exit('Unable to open file.');
}
if ($start > 0) {
    fseek($handle, $start);
}
$remaining = $length;
while ($remaining > 0 && !feof($handle)) {
    $chunk = fread($handle, min(1024 * 1024, $remaining));
    if ($chunk === false) {
        break;
    }
    echo $chunk;
    $remaining -= strlen($chunk);
    if (connection_aborted()) {
        break;
    }
    flush();
}
fclose($handle);
