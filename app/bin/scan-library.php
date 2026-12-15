#!/usr/bin/env php
<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/bootstrap.php';
svg_cleanup_expired_conversions();
image_vector_cleanup_expired_previews();

function slugify(string $value): string
{
    $value = mb_strtolower(trim($value));
    $value = preg_replace('/[^a-z0-9]+/u', '-', $value) ?? '';
    return trim($value, '-') ?: 'model';
}

function relative_path(string $root, string $path): string
{
    $root = rtrim(str_replace('\\', '/', $root), '/');
    $path = str_replace('\\', '/', $path);
    if (!str_starts_with($path, $root . '/')) {
        throw new RuntimeException("Path escaped library root: {$path}");
    }
    return ltrim(substr($path, strlen($root)), '/');
}

function path_depth(string $path): int
{
    return $path === '' ? 0 : substr_count($path, '/') + 1;
}

function scan_library(array $library): void
{
    $libraryId = (int) $library['id'];
    $root = rtrim((string) $library['root_path'], DIRECTORY_SEPARATOR);
    if (!is_dir($root) || !is_readable($root)) {
        throw new RuntimeException("Library path is not readable: {$root}");
    }

    $run = db_one("INSERT INTO scan_runs (library_id, status) VALUES (:library_id, 'running') RETURNING id", ['library_id' => $libraryId]);
    $runId = (int) $run['id'];
    $filesSeen = 0;
    $modelsSeen = [];
    $filesAdded = 0;
    $filesUpdated = 0;
    $warnings = [];
    $previewCandidates = [];

    try {
        $flags = FilesystemIterator::SKIP_DOTS | FilesystemIterator::CURRENT_AS_FILEINFO;
        $walker = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, $flags),
            RecursiveIteratorIterator::SELF_FIRST
        );

        $directoryPaths = [];
        $fileEntries = [];
        $modelKeys = [];
        $sidecarDirectories = [];
        $categoryMarkerDirectories = [];

        foreach ($walker as $item) {
            if (!$item instanceof SplFileInfo || $item->isLink()) {
                continue;
            }
            $absolutePath = $item->getPathname();
            if ($item->isDir()) {
                $directoryPaths[relative_path($root, $absolutePath)] = true;
                continue;
            }
            if (!$item->isFile()) {
                continue;
            }
            $filename = $item->getFilename();
            $relativeFile = relative_path($root, $absolutePath);
            $directory = str_replace('\\', '/', dirname($relativeFile));
            $directory = $directory === '.' ? '' : $directory;
            if ($filename === '.printpilot-category') {
                $categoryMarkerDirectories[$directory] = true;
                continue;
            }
            if (str_starts_with($filename, '.')) {
                continue;
            }
            if ($filename === 'datapackage.json') {
                if ($directory !== '') {
                    $sidecarDirectories[$directory] = true;
                    $modelKeys[$directory] = true;
                }
                continue;
            }
            $extension = mb_strtolower($item->getExtension());
            if (!in_array($extension, allowed_model_extensions(), true)) {
                continue;
            }
            $fileEntries[] = [
                'absolute_path' => $absolutePath,
                'relative_path' => $relativeFile,
                'directory' => $directory,
                'filename' => $filename,
                'extension' => $extension,
                'size' => $item->getSize(),
                'modified_epoch' => $item->getMTime(),
            ];
        }

        foreach ($fileEntries as $entry) {
            $directory = (string) $entry['directory'];
            if (in_array((string) $entry['extension'], printable_extensions(), true) && !isset($categoryMarkerDirectories[$directory])) {
                $key = $directory === '' ? '@root/' . pathinfo((string) $entry['filename'], PATHINFO_FILENAME) : $directory;
                $modelKeys[$key] = true;
            }
        }

        $modelDirectorySet = [];
        foreach (array_keys($modelKeys) as $key) {
            if (!str_starts_with($key, '@root/') && !str_starts_with($key, '@file/')) {
                $modelDirectorySet[$key] = true;
            }
        }

        $categoryPaths = [];
        foreach (array_keys($directoryPaths) as $directoryPath) {
            if ($directoryPath === '') {
                continue;
            }
            $insideModel = false;
            $candidatePath = $directoryPath;
            while ($candidatePath !== '') {
                if (isset($modelDirectorySet[$candidatePath])) {
                    $insideModel = true;
                    break;
                }
                $candidatePath = relative_parent_path($candidatePath);
            }
            if (!$insideModel) {
                $categoryPaths[] = $directoryPath;
            }
        }
        usort($categoryPaths, static fn(string $a, string $b): int => path_depth($a) <=> path_depth($b) ?: strnatcasecmp($a, $b));
        $categoryMap = [];
        foreach ($categoryPaths as $categoryPath) {
            $category = ensure_category_path($libraryId, $categoryPath, $runId);
            if ($category !== null) {
                $categoryMap[$categoryPath] = (int) $category['id'];
            }
        }

        $modelCache = [];
        foreach ($fileEntries as $entry) {
            $directory = (string) $entry['directory'];
            $modelKey = null;
            if ($directory === '') {
                $rootKey = '@root/' . pathinfo((string) $entry['filename'], PATHINFO_FILENAME);
                if (isset($modelKeys[$rootKey])) {
                    $modelKey = $rootKey;
                }
            } else {
                $candidate = $directory;
                while ($candidate !== '') {
                    if (isset($modelKeys[$candidate])) {
                        $modelKey = $candidate;
                        break;
                    }
                    $candidate = relative_parent_path($candidate);
                }
            }
            if ($modelKey === null) {
                $modelKey = '@file/' . (string) $entry['relative_path'];
            }

            if (!isset($modelCache[$modelKey])) {
                $isRootModel = str_starts_with($modelKey, '@root/');
                $isLooseFile = str_starts_with($modelKey, '@file/');
                $modelDirectory = ($isRootModel || $isLooseFile) ? $root : $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $modelKey);
                $defaultName = $isRootModel
                    ? substr($modelKey, strlen('@root/'))
                    : ($isLooseFile ? (string) $entry['filename'] : relative_basename($modelKey));
                $sidecar = ($isRootModel || $isLooseFile) ? [] : sidecar_metadata($modelDirectory);
                $modelName = trim((string) ($sidecar['name'] ?? '')) ?: $defaultName;
                $parentPath = $isRootModel ? '' : ($isLooseFile ? (string) $entry['directory'] : relative_parent_path($modelKey));
                while ($parentPath !== '' && !isset($categoryMap[$parentPath])) {
                    $parentPath = relative_parent_path($parentPath);
                }
                $categoryId = $parentPath === '' ? null : $categoryMap[$parentPath];

                $model = db_one(
                    <<<'SQL'
INSERT INTO models (
    library_id, category_id, name, slug, relative_path, description, creator_name,
    license_identifier, source_url, external_source, external_metadata,
    missing_at, last_seen_scan_id
) VALUES (
    :library_id, :category_id, :name, :slug, :relative_path, NULLIF(:description, ''), NULLIF(:creator_name, ''),
    NULLIF(:license_identifier, ''), NULLIF(:source_url, ''), :external_source, CAST(:external_metadata AS jsonb),
    NULL, :scan_id
)
ON CONFLICT (library_id, relative_path) DO UPDATE SET
    category_id = EXCLUDED.category_id,
    name = models.name,
    description = COALESCE(models.description, EXCLUDED.description),
    creator_name = COALESCE(models.creator_name, EXCLUDED.creator_name),
    license_identifier = COALESCE(models.license_identifier, EXCLUDED.license_identifier),
    source_url = COALESCE(models.source_url, EXCLUDED.source_url),
    external_source = COALESCE(models.external_source, EXCLUDED.external_source),
    external_metadata = CASE WHEN EXCLUDED.external_metadata = '{}'::jsonb THEN models.external_metadata ELSE EXCLUDED.external_metadata END,
    missing_at = NULL,
    last_seen_scan_id = EXCLUDED.last_seen_scan_id
RETURNING id
SQL,
                    [
                        'library_id' => $libraryId,
                        'category_id' => $categoryId,
                        'name' => $modelName,
                        'slug' => slugify($modelName),
                        'relative_path' => $modelKey,
                        'description' => (string) ($sidecar['description'] ?? ''),
                        'creator_name' => (string) ($sidecar['creator_name'] ?? ''),
                        'license_identifier' => (string) ($sidecar['license_identifier'] ?? ''),
                        'source_url' => (string) ($sidecar['source_url'] ?? ''),
                        'external_source' => $sidecar !== [] ? 'manyfold-sidecar' : null,
                        'external_metadata' => json_encode($sidecar['raw'] ?? [], JSON_UNESCAPED_SLASHES),
                        'scan_id' => $runId,
                    ]
                );
                $modelId = (int) $model['id'];
                $modelCache[$modelKey] = $modelId;
                $modelsSeen[$modelId] = true;
                if (!empty($sidecar['tags'])) {
                    set_model_tags($modelId, array_values(array_unique(array_merge(model_tags($modelId), $sidecar['tags']))));
                }
            }

            $modelId = $modelCache[$modelKey];
            $relativeFile = (string) $entry['relative_path'];
            $existing = db_one(
                'SELECT id, size_bytes, modified_at, sha256 FROM model_files WHERE model_id = :model_id AND relative_path = :relative_path',
                ['model_id' => $modelId, 'relative_path' => $relativeFile]
            );
            $size = (int) $entry['size'];
            $modifiedEpoch = (int) $entry['modified_epoch'];
            $modifiedAt = gmdate('c', $modifiedEpoch);
            $needsHash = $existing === null
                || (int) $existing['size_bytes'] !== $size
                || strtotime((string) $existing['modified_at']) !== $modifiedEpoch
                || empty($existing['sha256']);
            $sha256 = $needsHash ? hash_file('sha256', (string) $entry['absolute_path']) : (string) $existing['sha256'];
            if ($sha256 === false || $sha256 === '') {
                $warnings[] = "Could not hash {$relativeFile}";
                $sha256 = null;
            }

            $extension = (string) $entry['extension'];
            $filename = (string) $entry['filename'];
            $isImage = in_array($extension, image_extensions(), true);
            $previewScore = $isImage ? 10 : 0;
            if ($isImage && preg_match('/(cover|preview|thumbnail|thumb|render)/', mb_strtolower($filename))) {
                $previewScore += 20;
            }
            if ($isImage) {
                $previewCandidates[$modelId][] = ['relative_path' => $relativeFile, 'score' => $previewScore];
            }

            $file = db_one(
                <<<'SQL'
INSERT INTO model_files (
    model_id, relative_path, filename, extension, media_type, size_bytes,
    sha256, modified_at, is_preview, is_primary, missing_at, last_seen_scan_id
) VALUES (
    :model_id, :relative_path, :filename, :extension, :media_type, :size_bytes,
    :sha256, :modified_at, FALSE, FALSE, NULL, :scan_id
)
ON CONFLICT (model_id, relative_path) DO UPDATE SET
    filename = EXCLUDED.filename,
    extension = EXCLUDED.extension,
    media_type = EXCLUDED.media_type,
    size_bytes = EXCLUDED.size_bytes,
    sha256 = EXCLUDED.sha256,
    modified_at = EXCLUDED.modified_at,
    missing_at = NULL,
    last_seen_scan_id = EXCLUDED.last_seen_scan_id
RETURNING id, (xmax = 0) AS inserted
SQL,
                [
                    'model_id' => $modelId,
                    'relative_path' => $relativeFile,
                    'filename' => $filename,
                    'extension' => $extension,
                    'media_type' => mime_for_extension($extension),
                    'size_bytes' => $size,
                    'sha256' => $sha256,
                    'modified_at' => $modifiedAt,
                    'scan_id' => $runId,
                ]
            );
            if (($file['inserted'] ?? false) === true || ($file['inserted'] ?? '') === 't') {
                $filesAdded++;
            } else {
                $filesUpdated++;
            }
            $filesSeen++;
        }

        foreach ($previewCandidates as $modelId => $candidates) {
            usort($candidates, static fn(array $a, array $b): int => $b['score'] <=> $a['score']);
            $selected = db_one('SELECT id FROM model_files WHERE model_id = :model_id AND relative_path = :relative_path', ['model_id' => $modelId, 'relative_path' => $candidates[0]['relative_path']]);
            if ($selected !== null) {
                db_execute('UPDATE model_files SET is_preview = (id = :file_id) WHERE model_id = :model_id', ['file_id' => (int) $selected['id'], 'model_id' => $modelId]);
                db_execute('UPDATE models SET preview_file_id = :file_id WHERE id = :model_id', ['file_id' => (int) $selected['id'], 'model_id' => $modelId]);
            }
        }

        $filesMissing = db_execute(
            'UPDATE model_files mf SET missing_at = COALESCE(mf.missing_at, NOW()) FROM models m WHERE mf.model_id = m.id AND m.library_id = :library_id AND (mf.last_seen_scan_id IS NULL OR mf.last_seen_scan_id <> :scan_id) AND mf.missing_at IS NULL',
            ['library_id' => $libraryId, 'scan_id' => $runId]
        );
        db_execute('UPDATE models m SET preview_file_id = NULL FROM model_files mf WHERE m.preview_file_id = mf.id AND m.library_id = :library_id AND mf.missing_at IS NOT NULL', ['library_id' => $libraryId]);
        foreach (array_keys($modelsSeen) as $modelId) {
            $primary = db_one(
                "SELECT id FROM model_files WHERE model_id = :model_id AND missing_at IS NULL AND extension IN ('3mf','stl','obj','ply','step','stp','amf','glb','gltf','scad','fcstd') ORDER BY CASE extension WHEN 'stl' THEN 1 WHEN '3mf' THEN 2 WHEN 'obj' THEN 3 WHEN 'ply' THEN 4 ELSE 10 END, size_bytes ASC, id ASC LIMIT 1",
                ['model_id' => $modelId]
            );
            db_execute('UPDATE model_files SET is_primary = (id = :primary_id) WHERE model_id = :model_id', ['primary_id' => (int) ($primary['id'] ?? 0), 'model_id' => $modelId]);
            if (setting_bool('previews.generate_automatically', true)) {
                try {
                    generate_mesh_preview((int) $modelId);
                } catch (Throwable $previewException) {
                    $warnings[] = "Preview failed for model {$modelId}: " . $previewException->getMessage();
                }
            }
        }
        db_execute(
            'UPDATE models SET missing_at = COALESCE(missing_at, NOW()) WHERE library_id = :library_id AND (last_seen_scan_id IS NULL OR last_seen_scan_id <> :scan_id) AND missing_at IS NULL',
            ['library_id' => $libraryId, 'scan_id' => $runId]
        );
        db_execute(
            'UPDATE categories SET missing_at = COALESCE(missing_at, NOW()) WHERE library_id = :library_id AND (last_seen_scan_id IS NULL OR last_seen_scan_id <> :scan_id) AND missing_at IS NULL',
            ['library_id' => $libraryId, 'scan_id' => $runId]
        );
        db_execute(
            <<<'SQL'
UPDATE upload_receipts ur
SET status = 'indexed',
    model_file_id = mf.id,
    sha256 = mf.sha256,
    indexed_at = COALESCE(ur.indexed_at, NOW()),
    updated_at = NOW(),
    error_message = NULL
FROM model_files mf
JOIN models m ON m.id = mf.model_id
WHERE ur.library_id = :library_id
  AND ur.status IN ('stored', 'pending')
  AND m.library_id = ur.library_id
  AND mf.relative_path = ur.relative_path
  AND mf.missing_at IS NULL
  AND m.missing_at IS NULL
SQL,
            ['library_id' => $libraryId]
        );
        db_execute('UPDATE libraries SET last_scanned_at = NOW(), scan_requested_at = NULL WHERE id = :id', ['id' => $libraryId]);

        $status = $warnings === [] ? 'completed' : 'completed_with_warnings';
        db_execute(
            'UPDATE scan_runs SET status = :status, files_seen = :files_seen, models_seen = :models_seen, files_added = :files_added, files_updated = :files_updated, files_missing = :files_missing, warnings = CAST(:warnings AS jsonb), completed_at = NOW() WHERE id = :id',
            [
                'status' => $status,
                'files_seen' => $filesSeen,
                'models_seen' => count($modelsSeen),
                'files_added' => $filesAdded,
                'files_updated' => $filesUpdated,
                'files_missing' => $filesMissing,
                'warnings' => json_encode(array_slice($warnings, 0, 100), JSON_UNESCAPED_SLASHES),
                'id' => $runId,
            ]
        );
        fwrite(STDOUT, sprintf("Scanned %s: %d models, %d files, %d categories, %d missing\n", $library['name'], count($modelsSeen), $filesSeen, count($categoryPaths), $filesMissing));
    } catch (Throwable $exception) {
        db_execute("UPDATE scan_runs SET status = 'failed', error_message = :error, completed_at = NOW() WHERE id = :id", ['error' => substr($exception->getMessage(), 0, 4000), 'id' => $runId]);
        throw $exception;
    }
}

$options = getopt('', ['library:', 'due', 'all']);
$lockPath = app_data_dir() . '/locks/scanner.lock';
@mkdir(dirname($lockPath), 0770, true);
$lock = fopen($lockPath, 'c+');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    fwrite(STDOUT, "Another scanner process is already running.\n");
    exit(0);
}

// The scanner lock also serializes Settings thumbnail rebuild jobs.
$job = setting_value('previews.rebuild_job', []);
if (in_array($job['status'] ?? '', ['queued', 'running'], true)) {
    $mode = $job['mode'] ?? 'all';
    $where = match ($mode) {
        'missing' => " AND COALESCE(generated_preview_status, 'pending') NOT IN ('ready','unsupported','failed')",
        'failed' => " AND generated_preview_status = 'failed'",
        default => '',
    };
    if ($job['status'] === 'queued') {
        $job['status'] = 'running';
        $job['total'] = (int) db_one("SELECT COUNT(*) AS total FROM models WHERE missing_at IS NULL" . $where)['total'];
        $job['done'] = 0;
        $job['failed'] = 0;
        $job['last_id'] = 0;
        $job['max_id'] = (int) db_one("SELECT COALESCE(MAX(id),0) AS max_id FROM models WHERE missing_at IS NULL" . $where)['max_id'];
        save_setting('previews.rebuild_job', $job);
    }
    // Batches keep the regular library scanner responsive and allow restart.
    $ids = db_all("SELECT id FROM models WHERE missing_at IS NULL AND id > :last AND id <= :max" . $where . " ORDER BY id LIMIT 100", ['last' => $job['last_id'], 'max' => $job['max_id']]);
    foreach ($ids as $row) {
        try {
            generate_mesh_preview((int) $row['id'], true);
        } catch (Throwable $error) {
            $job['failed']++;
            $job['last_error'] = substr($error->getMessage(), 0, 500);
            log_message('error', 'Thumbnail rebuild failed', ['model_id' => $row['id'], 'error' => $error->getMessage()]);
        }
        $job['done']++;
        $job['last_id'] = (int) $row['id'];
        save_setting('previews.rebuild_job', $job);
    }
    if (count($ids) < 100 || $job['last_id'] >= $job['max_id']) {
        $job['status'] = 'completed';
        $job['completed_at'] = gmdate('c');
        save_setting('previews.rebuild_job', $job);
    }
}

if (isset($options['library'])) {
    $libraries = db_all('SELECT * FROM libraries WHERE id = :id', ['id' => (int) $options['library']]);
} elseif (isset($options['all'])) {
    $libraries = db_all('SELECT * FROM libraries WHERE scan_enabled = TRUE ORDER BY id');
} else {
    $libraries = db_all("SELECT * FROM libraries WHERE scan_enabled = TRUE AND (scan_requested_at IS NOT NULL OR last_scanned_at IS NULL OR last_scanned_at <= NOW() - (scan_interval_minutes || ' minutes')::interval) ORDER BY COALESCE(scan_requested_at, last_scanned_at, created_at) ASC");
}

foreach ($libraries as $library) {
    try {
        scan_library($library);
    } catch (Throwable $exception) {
        log_message('error', 'Library scan failed', ['library_id' => $library['id'], 'error' => $exception->getMessage()]);
        fwrite(STDERR, "Scan failed for {$library['name']}: {$exception->getMessage()}\n");
    }
}

flock($lock, LOCK_UN);
fclose($lock);
