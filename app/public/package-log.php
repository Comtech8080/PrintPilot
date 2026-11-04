<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/bootstrap.php';
$user = require_authentication();
require_role($user, ['owner', 'admin']);

$id = (string) ($_GET['id'] ?? '');
if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $id)) {
    http_response_code(400);
    exit('Invalid package ID.');
}
$record = db_one('SELECT id, original_name FROM package_uploads WHERE id = :id', ['id' => $id]);
if ($record === null) {
    http_response_code(404);
    exit('Package not found.');
}
$logRoot = realpath(app_data_dir() . '/packages/logs');
$path = realpath(app_data_dir() . '/packages/logs/' . $id . '.log');
if ($logRoot === false || $path === false || !str_starts_with($path, $logRoot . DIRECTORY_SEPARATOR) || !is_file($path) || !is_readable($path)) {
    http_response_code(404);
    exit('No installation log is available yet.');
}
header('Content-Type: text/plain; charset=utf-8');
header('Content-Disposition: inline; filename="printpilot-package-' . $id . '.log"');
header('Cache-Control: no-store');
readfile($path);
