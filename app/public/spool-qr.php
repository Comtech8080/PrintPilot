<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/bootstrap.php';
require_authentication();

$token = trim((string) ($_GET['token'] ?? ''));
if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $token) !== 1) {
    http_response_code(400);
    exit('Invalid spool token.');
}

$spool = db_one('SELECT id, name, tag_token FROM filament_spools WHERE tag_token = :token AND active = TRUE', ['token' => $token]);
if ($spool === null) {
    http_response_code(404);
    exit('Spool not found.');
}

$url = app_url() . '/?page=spool&token=' . rawurlencode($token) . '&tag_kind=qr';
$binary = '/usr/bin/qrencode';
if (!is_executable($binary)) {
    http_response_code(503);
    exit('QR encoder is not installed.');
}

$command = $binary . ' -t SVG -l Q -m 1 -s 6 -o - ' . escapeshellarg($url) . ' 2>/dev/null';
$svg = shell_exec($command);
if (!is_string($svg) || !str_contains($svg, '<svg')) {
    http_response_code(500);
    exit('Unable to generate QR code.');
}

header('Content-Type: image/svg+xml; charset=utf-8');
header('Content-Disposition: inline; filename="printpilot-spool-qr.svg"');
header('X-Content-Type-Options: nosniff');
header('Cross-Origin-Resource-Policy: same-origin');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; sandbox");
header('Cache-Control: private, max-age=300');
echo $svg;
