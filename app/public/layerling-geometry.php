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
    "SELECT mf.*, l.root_path FROM model_files mf JOIN models m ON m.id = mf.model_id JOIN libraries l ON l.id = m.library_id WHERE mf.id = :id AND mf.missing_at IS NULL AND lower(mf.extension) = 'lyl'",
    ['id' => $id]
);
if ($file === null) {
    http_response_code(404);
    exit('Renderable Layerling file not found.');
}
try {
    $path = model_file_absolute_path($file);
} catch (Throwable) {
    http_response_code(404);
    exit('Layerling file is unavailable.');
}
$maxBytes = max(10, (int) (env_value('VIEWER_MAX_FILE_MB', '250') ?? '250')) * 1024 * 1024;
if ((int) $file['size_bytes'] > $maxBytes) {
    http_response_code(413);
    exit('This Layerling design exceeds the configured interactive-viewer size limit.');
}
$maxTriangles = max(1000, (int) (env_value('VIEWER_MAX_TRIANGLES', '150000') ?? '150000'));
$sourceIdentity = (string) ($file['sha256'] ?: hash('sha256', implode('|', [$file['id'], $file['size_bytes'], $file['modified_at']])));
$cacheDir = app_data_dir() . '/geometry-cache';
if (!is_dir($cacheDir) && !mkdir($cacheDir, 0770, true) && !is_dir($cacheDir)) {
    http_response_code(500);
    exit('Unable to create the geometry cache.');
}
$cacheVersion = geometry_pipeline_version() . '-lyl2';
$cachePath = $cacheDir . '/' . $sourceIdentity . '-' . $maxTriangles . '-v' . preg_replace('/[^A-Za-z0-9._-]/', '-', $cacheVersion) . '.ppg';

if (!is_readable($cachePath)) {
    try {
        $scene = layerling_scene_geometry($path, $maxTriangles);
        if ($scene === null || ($scene['triangles'] ?? []) === []) {
            throw new RuntimeException('The Layerling file does not contain a renderable mesh scene.');
        }
        $temporary = $cachePath . '.tmp.' . getmypid();
        $handle = fopen($temporary, 'wb');
        if ($handle === false) {
            throw new RuntimeException('Unable to create the geometry cache file.');
        }
        $triangles = $scene['triangles'];
        $vertexCount = count($triangles) * 3;
        $bounds = $scene['bounds'];
        fwrite($handle, 'PPG1');
        fwrite($handle, pack('V', $vertexCount));
        fwrite($handle, pack('g6',
            (float) $bounds['min'][0], (float) $bounds['min'][1], (float) $bounds['min'][2],
            (float) $bounds['max'][0], (float) $bounds['max'][1], (float) $bounds['max'][2]
        ));
        foreach ($triangles as $triangle) {
            $normal = is_array($triangle['normal'] ?? null) ? $triangle['normal'] : [0.0, 1.0, 0.0];
            foreach (($triangle['v'] ?? []) as $vertex) {
                fwrite($handle, pack('g6',
                    (float) ($vertex[0] ?? 0.0), (float) ($vertex[1] ?? 0.0), (float) ($vertex[2] ?? 0.0),
                    (float) ($normal[0] ?? 0.0), (float) ($normal[1] ?? 1.0), (float) ($normal[2] ?? 0.0)
                ));
            }
        }
        fclose($handle);
        chmod($temporary, 0660);
        rename($temporary, $cachePath);
    } catch (Throwable $exception) {
        if (isset($temporary) && is_file($temporary)) {
            @unlink($temporary);
        }
        http_response_code(422);
        header('Content-Type: text/plain; charset=utf-8');
        exit($exception->getMessage());
    }
}

header('Content-Type: application/vnd.printpilot.geometry');
header('Content-Length: ' . filesize($cachePath));
header('Content-Disposition: inline; filename="layerling-' . $id . '.ppg"');
header('Cache-Control: private, max-age=3600');
header('ETag: "' . $sourceIdentity . '-' . $maxTriangles . '-v' . $cacheVersion . '"');
header('X-PrintPilot-Geometry-Pipeline: ' . $cacheVersion);
header('X-Content-Type-Options: nosniff');
readfile($cachePath);
