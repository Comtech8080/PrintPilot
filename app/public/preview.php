<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/bootstrap.php';
require_authentication();

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$id) {
    http_response_code(400);
    exit('Invalid model ID.');
}
$model = db_one('SELECT id, generated_preview_status, generated_preview_updated_at FROM models WHERE id = :id AND missing_at IS NULL', ['id' => $id]);
if ($model === null || (string) $model['generated_preview_status'] !== 'ready') {
    http_response_code(404);
    exit('Generated preview is not available.');
}
$previewRoot = realpath(app_data_dir() . '/previews');
$path = realpath(app_data_dir() . '/previews/' . $id . '.png');
if ($previewRoot === false || $path === false || !str_starts_with($path, $previewRoot . DIRECTORY_SEPARATOR) || !is_file($path) || !is_readable($path)) {
    http_response_code(404);
    exit('Generated preview is unavailable.');
}
header('Content-Type: image/png');
header('Content-Length: ' . filesize($path));
header('Content-Disposition: inline; filename="model-' . $id . '-preview.png"');
header('Cache-Control: private, max-age=86400');
header('X-Content-Type-Options: nosniff');
readfile($path);
