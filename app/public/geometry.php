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
if ($file === null || !in_array((string) $file['extension'], mesh_supported_extensions(), true)) {
    http_response_code(404);
    exit('Renderable model file not found.');
}
$maxBytes = max(10, (int) (env_value('VIEWER_MAX_FILE_MB', '250') ?? '250')) * 1024 * 1024;
if ((int) $file['size_bytes'] > $maxBytes) {
    http_response_code(413);
    exit('This model exceeds the configured interactive-viewer size limit.');
}
$configuredMaxTriangles = (int) (env_value('VIEWER_MAX_TRIANGLES', '500000') ?? '500000');
// 120000 was PrintPilot's historical default. Treat that exact legacy value as
// the modern default so older .env files cannot silently re-enable the old cap.
if ($configuredMaxTriangles === 120000) $configuredMaxTriangles = 500000;
$maxTriangles = max(1000, min(500000, $configuredMaxTriangles));
$maxInstancedTriangles = max($maxTriangles, min(5000000, (int) (env_value('VIEWER_MAX_INSTANCED_TRIANGLES', '2000000') ?? '2000000')));
$sourceIdentity = (string) ($file['sha256'] ?: hash('sha256', implode('|', [$file['id'], $file['size_bytes'], $file['modified_at']])));
$cacheDir = app_data_dir() . '/geometry-cache';
if (!is_dir($cacheDir) && !mkdir($cacheDir, 0770, true) && !is_dir($cacheDir)) {
    http_response_code(500);
    exit('Unable to create the geometry cache.');
}
$cacheVersion = geometry_pipeline_version();
$extension = strtolower((string) $file['extension']);
$cacheLimitKey = $extension === '3mf' ? $maxTriangles . '-i' . $maxInstancedTriangles : (string) $maxTriangles;
$cachePath = $cacheDir . '/' . $sourceIdentity . '-' . $cacheLimitKey . '-v' . $cacheVersion . '.ppg';

// Never serve a partially written cache. Validate its self-described size first.
if (is_readable($cachePath)) {
    $probe = @fopen($cachePath, 'rb');
    $validCache = false;
    if (is_resource($probe)) {
        $header = fread($probe, 36);
        fclose($probe);
        if (is_string($header) && strlen($header) >= 32) {
            $signature = substr($header, 0, 4);
            if ($signature === 'PPG1' && strlen($header) >= 32) {
                $count = unpack('Vvertices', substr($header, 4, 4));
                $vertices = (int) ($count['vertices'] ?? 0);
                $validCache = $vertices >= 3 && geometry_cache_size_matches($cachePath, 32 + $vertices * 24);
            } elseif ($signature === 'PPG2' && strlen($header) >= 36) {
                $counts = unpack('Vvertices/Vinstances', substr($header, 4, 8));
                $vertices = (int) ($counts['vertices'] ?? 0);
                $instances = (int) ($counts['instances'] ?? 0);
                $validCache = $vertices >= 3 && $instances >= 1 && geometry_cache_size_matches($cachePath, 36 + $vertices * 24 + $instances * 64);
            }
        }
    }
    if (!$validCache) @unlink($cachePath);
}

if (!is_readable($cachePath)) {
    try {
        $sourcePath = model_file_absolute_path($file);
        $instanced = $extension === '3mf' ? threemf_instanced_scene($sourcePath, $maxInstancedTriangles, $maxTriangles) : null;
        $temporary = $cachePath . '.tmp.' . getmypid();
        $handle = fopen($temporary, 'wb');
        if ($handle === false) {
            throw new RuntimeException('Unable to create the geometry cache file.');
        }
        if (is_array($instanced)) {
            $vertexCount = (int) $instanced['vertex_count'];
            $instances = $instanced['instances'];
            geometry_write_all($handle, 'PPG2');
            geometry_write_all($handle, pack('V2', $vertexCount, count($instances)));
            geometry_write_all($handle, pack('g6',
                (float) $instanced['bounds']['min'][0], (float) $instanced['bounds']['min'][1], (float) $instanced['bounds']['min'][2],
                (float) $instanced['bounds']['max'][0], (float) $instanced['bounds']['max'][1], (float) $instanced['bounds']['max'][2]
            ));
            geometry_write_all($handle, (string) $instanced['geometry']);
            foreach ($instances as $matrix) geometry_write_all($handle, pack('g16', ...array_map('floatval', $matrix)));
            $expectedBytes = 36 + $vertexCount * 24 + count($instances) * 64;
        } else {
            $mesh = load_mesh_for_viewer($sourcePath, $extension, $maxTriangles);
            $vertexCount = count($mesh['triangles']) * 3;
            geometry_write_all($handle, 'PPG1');
            geometry_write_all($handle, pack('V', $vertexCount));
            geometry_write_all($handle, pack('g6',
                (float) $mesh['bounds']['min'][0], (float) $mesh['bounds']['min'][1], (float) $mesh['bounds']['min'][2],
                (float) $mesh['bounds']['max'][0], (float) $mesh['bounds']['max'][1], (float) $mesh['bounds']['max'][2]
            ));
            foreach ($mesh['triangles'] as $triangle) {
                $normal = [(float) $triangle[9], (float) $triangle[10], (float) $triangle[11]];
                for ($offset = 0; $offset < 9; $offset += 3) {
                    geometry_write_all($handle, pack('g6',
                        (float) $triangle[$offset], (float) $triangle[$offset + 1], (float) $triangle[$offset + 2],
                        $normal[0], $normal[1], $normal[2]
                    ));
                }
            }
            $expectedBytes = 32 + $vertexCount * 24;
        }
        if (!fflush($handle)) throw new RuntimeException('Unable to flush the geometry cache.');
        if (function_exists('fsync')) @fsync($handle);
        fclose($handle);
        $handle = null;
        if (!geometry_cache_size_matches($temporary, (int) $expectedBytes)) {
            throw new RuntimeException('The generated geometry cache was incomplete. Please retry the preview.');
        }
        chmod($temporary, 0660);
        if (!rename($temporary, $cachePath)) throw new RuntimeException('Unable to publish the geometry cache.');
    } catch (Throwable $exception) {
        if (isset($handle) && is_resource($handle)) fclose($handle);
        if (isset($temporary) && is_file($temporary)) @unlink($temporary);
        http_response_code(422);
        header('Content-Type: text/plain; charset=utf-8');
        exit($exception->getMessage());
    }
}

header('Content-Type: application/vnd.printpilot.geometry');
header('Content-Length: ' . filesize($cachePath));
header('Content-Disposition: inline; filename="model-' . $id . '.ppg"');
header('Cache-Control: private, max-age=3600');
header('ETag: "' . $sourceIdentity . '-' . $cacheLimitKey . '-v' . $cacheVersion . '"');
header('X-PrintPilot-Geometry-Pipeline: ' . $cacheVersion);
header('X-Content-Type-Options: nosniff');
readfile($cachePath);
