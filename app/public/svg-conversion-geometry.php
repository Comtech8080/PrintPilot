<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/bootstrap.php';
$user = require_authentication();

$token = trim((string) ($_GET['token'] ?? ''));
try {
    $path = svg_conversion_geometry_path($token, (int) $user['id'], (string) ($user['role'] ?? '') === 'owner');
    $maxTriangles = max(1000, (int) (env_value('VIEWER_MAX_TRIANGLES', '120000') ?? '120000'));
    $identity = hash_file('sha256', $path) ?: hash('sha256', $token);
    $cacheDir = app_data_dir() . '/geometry-cache';
    if (!is_dir($cacheDir) && !mkdir($cacheDir, 0770, true) && !is_dir($cacheDir)) {
        throw new RuntimeException('Unable to create the geometry cache.');
    }
    $cacheVersion = geometry_pipeline_version();
    $cachePath = $cacheDir . '/' . $identity . '-' . $maxTriangles . '-v' . $cacheVersion . '.ppg';
    if (!is_readable($cachePath)) {
        $mesh = load_mesh($path, 'stl', $maxTriangles);
        $temporary = $cachePath . '.tmp.' . getmypid();
        $handle = fopen($temporary, 'wb');
        if ($handle === false) throw new RuntimeException('Unable to create the geometry preview cache.');
        $vertexCount = count($mesh['triangles']) * 3;
        fwrite($handle, 'PPG1');
        fwrite($handle, pack('V', $vertexCount));
        fwrite($handle, pack('g6',
            (float) $mesh['bounds']['min'][0], (float) $mesh['bounds']['min'][1], (float) $mesh['bounds']['min'][2],
            (float) $mesh['bounds']['max'][0], (float) $mesh['bounds']['max'][1], (float) $mesh['bounds']['max'][2]
        ));
        foreach ($mesh['triangles'] as $triangle) {
            $normal = [(float) $triangle[9], (float) $triangle[10], (float) $triangle[11]];
            for ($offset = 0; $offset < 9; $offset += 3) {
                fwrite($handle, pack('g6',
                    (float) $triangle[$offset], (float) $triangle[$offset + 1], (float) $triangle[$offset + 2],
                    $normal[0], $normal[1], $normal[2]
                ));
            }
        }
        fclose($handle);
        @chmod($temporary, 0660);
        if (!rename($temporary, $cachePath)) {
            @unlink($temporary);
            throw new RuntimeException('Unable to activate the geometry preview cache.');
        }
    }
} catch (Throwable $exception) {
    http_response_code(422);
    header('Content-Type: text/plain; charset=utf-8');
    exit($exception->getMessage());
}

header('Content-Type: application/vnd.printpilot.geometry');
header('Content-Length: ' . filesize($cachePath));
header('Content-Disposition: inline; filename="svg-conversion.ppg"');
header('Cache-Control: private, max-age=300');
header('ETag: "' . $identity . '-' . $maxTriangles . '-v' . $cacheVersion . '"');
header('X-Content-Type-Options: nosniff');
readfile($cachePath);
