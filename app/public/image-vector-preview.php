<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/bootstrap.php';
$user = require_authentication();

$token = trim((string) ($_GET['token'] ?? ''));
try {
    $path = image_vector_preview_path($token, (int) $user['id'], (string) ($user['role'] ?? '') === 'owner');
    $safe = svg_sanitized_markup($path);
} catch (Throwable $exception) {
    http_response_code(422);
    header('Content-Type: text/plain; charset=utf-8');
    exit($exception->getMessage());
}

$modified = filemtime($path) ?: time();
$etag = '"' . hash('sha256', $token . '|' . $modified . '|image-vector-v1') . '"';
if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
    http_response_code(304);
    exit;
}

header('Content-Type: image/svg+xml; charset=utf-8');
header('Content-Disposition: inline; filename="image-trace-preview.svg"');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Cross-Origin-Resource-Policy: same-origin');
header("Content-Security-Policy: default-src 'none'; img-src data:; style-src 'unsafe-inline'; sandbox");
header('Cache-Control: private, max-age=300');
header('ETag: ' . $etag);
echo $safe['markup'];
