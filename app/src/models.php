<?php
declare(strict_types=1);

function allowed_model_extensions(): array
{
    return ['stl', '3mf', 'obj', 'step', 'stp', 'gcode', 'bgcode', 'amf', 'ply', 'glb', 'gltf', 'scad', 'fcstd', 'zip', 'rar', '7z', 'jpg', 'jpeg', 'png', 'bmp', 'webp', 'gif', 'pdf', 'txt', 'md', 'json', 'dxf', 'svg', 'lyl'];
}

function printable_extensions(): array
{
    return ['stl', '3mf', 'obj', 'step', 'stp', 'gcode', 'bgcode', 'amf', 'ply', 'glb', 'gltf', 'scad', 'fcstd'];
}

function image_extensions(): array
{
    return ['jpg', 'jpeg', 'png', 'bmp', 'webp', 'gif'];
}

function sanitize_folder_name(string $name): string
{
    $name = trim($name);
    $name = preg_replace('/[^A-Za-z0-9._ -]+/', '-', $name) ?? '';
    $name = preg_replace('/\s+/', ' ', $name) ?? '';
    $name = trim($name, " .-");
    return $name !== '' ? $name : 'Untitled Model';
}

function safe_join(string $root, string $relative): string
{
    $root = rtrim($root, DIRECTORY_SEPARATOR);
    $relative = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $relative);
    $parts = [];
    foreach (explode(DIRECTORY_SEPARATOR, $relative) as $part) {
        if ($part === '' || $part === '.') {
            continue;
        }
        if ($part === '..') {
            array_pop($parts);
            continue;
        }
        $parts[] = $part;
    }
    return $root . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $parts);
}


function archive_relative_path(string $path): string
{
    $path = trim(str_replace('\\', '/', $path), '/');
    if ($path === '') {
        return '';
    }
    $parts = [];
    foreach (explode('/', $path) as $part) {
        if ($part === '' || $part === '.') {
            continue;
        }
        if ($part === '..') {
            throw new RuntimeException('A ZIP archive contained an unsafe parent-directory path.');
        }
        $part = preg_replace('/[^A-Za-z0-9._ ()\[\]-]+/', '_', $part) ?? 'file';
        $part = trim($part, ' .');
        if ($part !== '') {
            $parts[] = $part;
        }
    }
    return implode('/', $parts);
}

function extract_model_zip(string $zipPath, string $destinationRoot, int $maximumEntryBytes, int $maximumTotalBytes): array
{
    if (!class_exists(ZipArchive::class)) {
        throw new RuntimeException('ZIP extraction is unavailable because the PHP ZIP extension is not loaded.');
    }
    $zip = new ZipArchive();
    $result = $zip->open($zipPath, ZipArchive::RDONLY);
    if ($result !== true) {
        throw new RuntimeException('The uploaded ZIP archive could not be opened.');
    }

    $extracted = 0;
    $skipped = 0;
    $totalBytes = 0;
    try {
        if ($zip->numFiles > 5000) {
            throw new RuntimeException('The ZIP archive contains too many entries.');
        }
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $stat = $zip->statIndex($index);
            if (!is_array($stat)) {
                $skipped++;
                continue;
            }
            $entryName = (string) ($stat['name'] ?? '');
            if ($entryName === '' || str_ends_with($entryName, '/')) {
                continue;
            }

            $operatingSystem = 0;
            $attributes = 0;
            if ($zip->getExternalAttributesIndex($index, $operatingSystem, $attributes)) {
                $fileType = ($attributes >> 16) & 0170000;
                if ($fileType === 0120000) {
                    $skipped++;
                    continue;
                }
            }

            $relative = archive_relative_path($entryName);
            if ($relative === '' || str_starts_with($relative, '__MACOSX/')) {
                $skipped++;
                continue;
            }
            $extension = mb_strtolower(pathinfo($relative, PATHINFO_EXTENSION));
            if ($extension === 'zip' || !in_array($extension, allowed_model_extensions(), true)) {
                $skipped++;
                continue;
            }
            $entryBytes = max(0, (int) ($stat['size'] ?? 0));
            if ($entryBytes > $maximumEntryBytes) {
                throw new RuntimeException("A ZIP entry exceeds the configured model upload limit: {$relative}");
            }
            $totalBytes += $entryBytes;
            if ($totalBytes > $maximumTotalBytes) {
                throw new RuntimeException('The ZIP archive expands beyond the safe extraction limit.');
            }

            $destination = $destinationRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
            $directory = dirname($destination);
            if (!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) {
                throw new RuntimeException("Unable to create a folder while extracting {$relative}");
            }
            if (file_exists($destination)) {
                $destination = $directory . DIRECTORY_SEPARATOR . unique_destination_filename($directory, basename($destination));
            }
            $input = $zip->getStream($entryName);
            if (!is_resource($input)) {
                throw new RuntimeException("Unable to read {$relative} from the ZIP archive.");
            }
            $output = fopen($destination, 'xb');
            if (!is_resource($output)) {
                fclose($input);
                throw new RuntimeException("Unable to create {$relative} while extracting the ZIP archive.");
            }
            $written = stream_copy_to_stream($input, $output, $maximumEntryBytes + 1);
            fclose($input);
            fclose($output);
            if ($written === false || $written > $maximumEntryBytes) {
                @unlink($destination);
                throw new RuntimeException("Unable to safely extract {$relative}.");
            }
            @chmod($destination, 0660);
            $extracted++;
        }
    } finally {
        $zip->close();
    }
    return ['files' => $extracted, 'skipped' => $skipped, 'bytes' => $totalBytes];
}

function mime_for_extension(string $extension): string
{
    return match (strtolower($extension)) {
        'stl' => 'model/stl',
        '3mf' => 'model/3mf',
        'obj' => 'model/obj',
        'step', 'stp' => 'model/step',
        'gcode', 'bgcode' => 'text/x.gcode',
        'amf' => 'application/x-amf',
        'ply' => 'application/ply',
        'glb' => 'model/gltf-binary',
        'gltf' => 'model/gltf+json',
        'jpg', 'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'webp' => 'image/webp',
        'gif' => 'image/gif',
        'pdf' => 'application/pdf',
        'dxf' => 'application/dxf',
        'svg' => 'image/svg+xml',
        'lyl' => 'application/x-layerling-design',
        'json' => 'application/json',
        'zip' => 'application/zip',
        default => 'application/octet-stream',
    };
}

function human_bytes(int|string|null $bytes): string
{
    $value = max(0, (float) ($bytes ?? 0));
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $index = 0;
    while ($value >= 1024 && $index < count($units) - 1) {
        $value /= 1024;
        $index++;
    }
    return $index === 0 ? sprintf('%d %s', (int) $value, $units[$index]) : sprintf('%.1f %s', $value, $units[$index]);
}

function normalize_tags(string $input): array
{
    $tags = preg_split('/[,\n]+/', $input) ?: [];
    $result = [];
    foreach ($tags as $tag) {
        $tag = trim(mb_strtolower($tag));
        if ($tag !== '') {
            $result[$tag] = true;
        }
    }
    return array_keys($result);
}

function set_model_tags(int $modelId, array $tags): void
{
    db_transaction(static function () use ($modelId, $tags): void {
        db_execute('DELETE FROM model_tags WHERE model_id = :model_id', ['model_id' => $modelId]);
        foreach ($tags as $tag) {
            $row = db_one(
                'INSERT INTO tags (name) VALUES (:name) ON CONFLICT (name) DO UPDATE SET name = EXCLUDED.name RETURNING id',
                ['name' => $tag]
            );
            db_execute('INSERT INTO model_tags (model_id, tag_id) VALUES (:model_id, :tag_id) ON CONFLICT DO NOTHING', [
                'model_id' => $modelId,
                'tag_id' => (int) $row['id'],
            ]);
        }
    });
}

function model_tags(int $modelId): array
{
    return array_column(db_all('SELECT t.name FROM tags t JOIN model_tags mt ON mt.tag_id = t.id WHERE mt.model_id = :id ORDER BY t.name', ['id' => $modelId]), 'name');
}

function queue_library_scan(int $libraryId): void
{
    db_execute('UPDATE libraries SET scan_requested_at = NOW() WHERE id = :id', ['id' => $libraryId]);
}

function sidecar_metadata(string $directory): array
{
    $path = rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'datapackage.json';
    if (!is_readable($path)) {
        return [];
    }
    $decoded = json_decode((string) file_get_contents($path), true);
    if (!is_array($decoded)) {
        return [];
    }

    $creator = null;
    if (isset($decoded['author']) && is_string($decoded['author'])) {
        $creator = $decoded['author'];
    } elseif (isset($decoded['creator']['name']) && is_string($decoded['creator']['name'])) {
        $creator = $decoded['creator']['name'];
    } elseif (isset($decoded['contributors'][0]['title']) && is_string($decoded['contributors'][0]['title'])) {
        $creator = $decoded['contributors'][0]['title'];
    }

    $license = null;
    if (isset($decoded['license']) && is_string($decoded['license'])) {
        $license = $decoded['license'];
    } elseif (isset($decoded['licenses'][0]['name']) && is_string($decoded['licenses'][0]['name'])) {
        $license = $decoded['licenses'][0]['name'];
    } elseif (isset($decoded['licenses'][0]['path']) && is_string($decoded['licenses'][0]['path'])) {
        $license = $decoded['licenses'][0]['path'];
    }

    $keywords = [];
    if (isset($decoded['keywords']) && is_array($decoded['keywords'])) {
        $keywords = array_values(array_filter(array_map('strval', $decoded['keywords'])));
    }

    return [
        'name' => (string) ($decoded['title'] ?? $decoded['name'] ?? ''),
        'description' => (string) ($decoded['description'] ?? ''),
        'source_url' => (string) ($decoded['homepage'] ?? $decoded['path'] ?? ''),
        'creator_name' => $creator ?? '',
        'license_identifier' => $license ?? '',
        'tags' => $keywords,
        'raw' => $decoded,
    ];
}
