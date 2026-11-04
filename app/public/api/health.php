<?php
declare(strict_types=1);
require_once __DIR__ . '/../../src/bootstrap.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$status = 'ok';
$checks = [];
try {
    $dbCheck = db_one('SELECT 1 AS healthy');
    $checks['database'] = (($dbCheck['healthy'] ?? 0) == 1) ? 'ok' : 'failed';
} catch (Throwable $exception) {
    $status = 'error';
    $checks['database'] = 'failed';
}

$dataDir = app_data_dir();
$checks['data_directory'] = is_dir($dataDir) && is_writable($dataDir) ? 'ok' : 'failed';
if ($checks['data_directory'] !== 'ok') {
    $status = 'error';
}

http_response_code($status === 'ok' ? 200 : 503);
echo json_encode([
    'status' => $status,
    'application' => app_name(),
    'version' => app_version(),
    'timestamp' => gmdate('c'),
    'checks' => $checks,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
