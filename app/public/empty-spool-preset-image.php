<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/bootstrap.php';
require_authentication();

$presetId = (int) ($_GET['id'] ?? 0);
$weight = filter_input(INPUT_GET, 'weight', FILTER_VALIDATE_FLOAT);
if ($presetId > 0) {
    $preset = db_one('SELECT id FROM filament_empty_spool_presets WHERE id = :id', ['id' => $presetId]);
} elseif ($weight !== false && $weight !== null && $weight >= 0) {
    $preset = db_one('SELECT id FROM filament_empty_spool_presets WHERE enabled = TRUE AND ABS(weight_g - :weight) < 0.005 ORDER BY sort_order, id LIMIT 1', ['weight' => $weight]);
    $presetId = (int) ($preset['id'] ?? 0);
} else {
    $preset = null;
}
if ($preset === null) {
    http_response_code(404);
    exit('Spool preset picture not found.');
}

$directory = app_data_dir() . '/empty-spool-preset-images';
$path = null;
$mime = null;
foreach (['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'] as $extension => $type) {
    $candidate = $directory . '/' . $presetId . '.' . $extension;
    if (is_file($candidate)) { $path = $candidate; $mime = $type; break; }
}
if ($path === null || $mime === null) {
    http_response_code(404);
    exit('Spool preset picture not found.');
}

header('Content-Type: ' . $mime);
header('Content-Length: ' . (string) filesize($path));
header('Content-Disposition: inline; filename="empty-spool-preset-' . $presetId . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=300');
readfile($path);
