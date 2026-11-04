<?php
declare(strict_types=1);

/**
 * Return a safe single filename while retaining a useful extension.
 * Directory components are never accepted by this function.
 */
function sanitize_upload_filename(string $filename): string
{
    $filename = str_replace('\\', '/', $filename);
    $filename = basename($filename);
    $filename = trim(str_replace(["\0", "\r", "\n", '/', '\\'], '_', $filename));
    $filename = preg_replace('/[\x00-\x1F\x7F]+/', '', $filename) ?? '';

    $rawExtension = (string) pathinfo($filename, PATHINFO_EXTENSION);
    $extension = function_exists('mb_strtolower') ? mb_strtolower($rawExtension, 'UTF-8') : strtolower($rawExtension);
    $stem = (string) pathinfo($filename, PATHINFO_FILENAME);
    $stem = preg_replace('/[^\pL\pN._()\[\] -]+/u', '_', $stem) ?? '';
    $stem = preg_replace('/[ _]+/u', ' ', $stem) ?? $stem;
    $stem = trim($stem, " ._-");
    if ($stem === '' || $stem === '.' || $stem === '..') {
        $stem = 'upload';
    }

    $extension = preg_replace('/[^a-z0-9]+/', '', $extension) ?? '';
    $maximumBytes = 240;
    $suffix = $extension !== '' ? '.' . $extension : '';
    $stemMaximum = max(1, $maximumBytes - strlen($suffix));
    if (strlen($stem) > $stemMaximum) {
        $stem = function_exists('mb_strcut') ? mb_strcut($stem, 0, $stemMaximum, 'UTF-8') : substr($stem, 0, $stemMaximum);
        $stem = rtrim($stem, " ._-");
        if ($stem === '') {
            $stem = 'upload';
        }
    }

    return $stem . $suffix;
}

function php_ini_size_to_bytes(string|false $value): int
{
    if ($value === false) {
        return 0;
    }
    $value = trim((string) $value);
    if ($value === '' || $value === '-1') {
        return 0;
    }
    if (preg_match('/^([0-9]+(?:\.[0-9]+)?)\s*([kmgtp]?)(?:b)?$/i', $value, $matches) !== 1) {
        return max(0, (int) $value);
    }
    $number = (float) $matches[1];
    $unit = strtolower($matches[2]);
    $power = match ($unit) {
        'k' => 1,
        'm' => 2,
        'g' => 3,
        't' => 4,
        'p' => 5,
        default => 0,
    };
    return (int) floor($number * (1024 ** $power));
}

function php_ini_size_to_mb(string|false $value, int $fallback): int
{
    $bytes = php_ini_size_to_bytes($value);
    return $bytes > 0 ? max(1, (int) floor($bytes / 1024 / 1024)) : $fallback;
}

function configured_php_upload_limits(): array
{
    return [
        'upload_max_filesize_mb' => setting_int('php.upload_max_filesize_mb', 256, 1, 8192),
        'post_max_size_mb' => setting_int('php.post_max_size_mb', 272, 2, 16384),
        'memory_limit_mb' => setting_int('php.memory_limit_mb', 512, 128, 16384),
        'max_execution_time' => setting_int('php.max_execution_time', 120, 30, 3600),
        'max_input_time' => setting_int('php.max_input_time', 120, 30, 3600),
        'max_file_uploads' => setting_int('php.max_file_uploads', 50, 1, 1000),
    ];
}

function effective_php_upload_limits(): array
{
    return [
        'upload_max_filesize' => (string) ini_get('upload_max_filesize'),
        'post_max_size' => (string) ini_get('post_max_size'),
        'memory_limit' => (string) ini_get('memory_limit'),
        'max_execution_time' => (string) ini_get('max_execution_time'),
        'max_input_time' => (string) ini_get('max_input_time'),
        'max_file_uploads' => (string) ini_get('max_file_uploads'),
    ];
}

function effective_model_upload_limit_mb(): int
{
    $application = setting_int('uploads.model_max_mb', 256, 1, 8192);
    $upload = php_ini_size_to_mb(ini_get('upload_max_filesize'), 256);
    $post = php_ini_size_to_mb(ini_get('post_max_size'), 272);
    return max(1, min($application, $upload, max(1, $post - 1)));
}

function effective_package_upload_limit_mb(): int
{
    $application = setting_int('uploads.package_max_mb', 256, 1, 8192);
    $upload = php_ini_size_to_mb(ini_get('upload_max_filesize'), 256);
    $post = php_ini_size_to_mb(ini_get('post_max_size'), 272);
    return max(1, min($application, $upload, max(1, $post - 1)));
}

function effective_max_file_uploads(): int
{
    return max(1, (int) ini_get('max_file_uploads'));
}

function request_exceeds_post_max_size(): bool
{
    $length = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
    $maximum = php_ini_size_to_bytes(ini_get('post_max_size'));
    return $length > 0 && $maximum > 0 && $length > $maximum;
}

function upload_error_message(int $error, string $filename = ''): string
{
    $prefix = $filename !== '' ? $filename . ': ' : '';
    return $prefix . match ($error) {
        UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'The file exceeds the configured upload limit.',
        UPLOAD_ERR_PARTIAL => 'The file was only partially received. Retry the upload.',
        UPLOAD_ERR_NO_FILE => 'No file was received.',
        UPLOAD_ERR_NO_TMP_DIR => 'The server upload temporary directory is unavailable.',
        UPLOAD_ERR_CANT_WRITE => 'The server could not write the uploaded file.',
        UPLOAD_ERR_EXTENSION => 'A server extension stopped the upload.',
        default => 'The file could not be received.',
    };
}

function pdf_page_count(string $path): ?int
{
    if (!is_file($path) || !is_readable($path) || !is_executable('/usr/bin/pdfinfo')) {
        return null;
    }

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $process = @proc_open(['/usr/bin/pdfinfo', $path], $descriptors, $pipes);
    if (!is_resource($process)) {
        return null;
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1], 262144);
    $stderr = stream_get_contents($pipes[2], 65536);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($process);
    if ($status !== 0 || !is_string($stdout)) {
        return null;
    }
    if (preg_match('/^Pages:\s+([0-9]+)\s*$/mi', $stdout, $matches) !== 1) {
        return null;
    }
    $pages = (int) $matches[1];
    return $pages > 0 ? $pages : null;
}

/**
 * Return true when a directory currently contains at least one printable model
 * file. This is intentionally non-recursive so it matches the scanner's model
 * folder boundary rules.
 */
function upload_directory_has_printable_file(string $directory): bool
{
    if (!is_dir($directory) || !is_readable($directory)) {
        return false;
    }
    $entries = @scandir($directory);
    if (!is_array($entries)) {
        return false;
    }
    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..' || str_starts_with($entry, '.')) {
            continue;
        }
        $path = $directory . DIRECTORY_SEPARATOR . $entry;
        if (!is_file($path)) {
            continue;
        }
        $rawExtension = (string) pathinfo($entry, PATHINFO_EXTENSION);
        $extension = function_exists('mb_strtolower') ? mb_strtolower($rawExtension, 'UTF-8') : strtolower($rawExtension);
        if (in_array($extension, printable_extensions(), true)) {
            return true;
        }
    }
    return false;
}

function upload_index_slugify(string $value): string
{
    $value = function_exists('mb_strtolower') ? mb_strtolower(trim($value), 'UTF-8') : strtolower(trim($value));
    $value = preg_replace('/[^a-z0-9]+/u', '-', $value) ?? '';
    return trim($value, '-') ?: 'model';
}

/**
 * Resolve the model record boundary used by the full library scanner for one
 * file that has just been written to disk.
 */
function upload_model_key_for_file(array $library, string $relativePath): array
{
    $relativePath = normalize_library_relative_path($relativePath);
    $directory = relative_parent_path($relativePath);
    $filename = relative_basename($relativePath);
    $rawExtension = (string) pathinfo($filename, PATHINFO_EXTENSION);
    $extension = function_exists('mb_strtolower') ? mb_strtolower($rawExtension, 'UTF-8') : strtolower($rawExtension);
    $printable = in_array($extension, printable_extensions(), true);

    if ($directory === '') {
        if ($printable) {
            $stem = trim((string) pathinfo($filename, PATHINFO_FILENAME));
            return [
                'model_key' => '@root/' . ($stem !== '' ? $stem : $filename),
                'model_name' => $stem !== '' ? $stem : $filename,
                'category_path' => '',
            ];
        }
        return [
            'model_key' => '@file/' . $relativePath,
            'model_name' => $filename,
            'category_path' => '',
        ];
    }

    $candidate = $directory;
    while ($candidate !== '') {
        $existing = db_one(
            "SELECT id, name, relative_path FROM models WHERE library_id = :library_id AND relative_path = :path AND missing_at IS NULL AND relative_path NOT LIKE '@%'",
            ['library_id' => (int) $library['id'], 'path' => $candidate]
        );
        if ($existing !== null) {
            return [
                'model_key' => $candidate,
                'model_name' => (string) $existing['name'],
                'category_path' => relative_parent_path($candidate),
            ];
        }

        $absoluteDirectory = library_absolute_path($library, $candidate);
        if (is_file($absoluteDirectory . DIRECTORY_SEPARATOR . '.printpilot-category')) {
            break;
        }
        if (is_file($absoluteDirectory . DIRECTORY_SEPARATOR . 'datapackage.json') || upload_directory_has_printable_file($absoluteDirectory)) {
            return [
                'model_key' => $candidate,
                'model_name' => relative_basename($candidate),
                'category_path' => relative_parent_path($candidate),
            ];
        }
        $candidate = relative_parent_path($candidate);
    }

    return [
        'model_key' => '@file/' . $relativePath,
        'model_name' => $filename,
        'category_path' => $directory,
    ];
}

/**
 * Immediately create or repair the database index entry for one file that is
 * already present beneath a library root. This avoids waiting for a complete
 * background library scan before the file becomes visible in File Manager.
 */
function index_library_file_now(array $library, string $relativePath): array
{
    $libraryId = (int) ($library['id'] ?? 0);
    if ($libraryId <= 0) {
        throw new InvalidArgumentException('The upload library is invalid.');
    }
    $relativePath = normalize_library_relative_path($relativePath);
    if ($relativePath === '') {
        throw new InvalidArgumentException('The uploaded file path is empty.');
    }
    $absolutePath = library_absolute_path($library, $relativePath);
    if (!is_file($absolutePath) || !is_readable($absolutePath)) {
        throw new RuntimeException('The uploaded file is no longer available on disk.');
    }

    $filename = basename($absolutePath);
    $rawExtension = (string) pathinfo($filename, PATHINFO_EXTENSION);
    $extension = function_exists('mb_strtolower') ? mb_strtolower($rawExtension, 'UTF-8') : strtolower($rawExtension);
    if (!in_array($extension, allowed_model_extensions(), true)) {
        throw new InvalidArgumentException('The uploaded file type is not supported.');
    }
    $size = filesize($absolutePath);
    $modified = filemtime($absolutePath);
    if ($size === false || $modified === false) {
        throw new RuntimeException('Unable to read the uploaded file metadata.');
    }
    $sha256 = hash_file('sha256', $absolutePath);
    if ($sha256 === false || $sha256 === '') {
        throw new RuntimeException('Unable to calculate the uploaded file checksum.');
    }

    $placement = upload_model_key_for_file($library, $relativePath);
    $modelKey = (string) $placement['model_key'];
    $modelName = (string) $placement['model_name'];
    $categoryPath = (string) $placement['category_path'];

    return db_transaction(static function () use (
        $libraryId,
        $relativePath,
        $filename,
        $extension,
        $size,
        $modified,
        $sha256,
        $modelKey,
        $modelName,
        $categoryPath
    ): array {
        $category = $categoryPath === '' ? null : ensure_category_path($libraryId, $categoryPath, null);
        $categoryId = $category === null ? null : (int) $category['id'];
        $sidecar = [];
        $model = db_one(
            <<<'SQL'
INSERT INTO models (
    library_id, category_id, name, slug, relative_path, description, creator_name,
    license_identifier, source_url, external_source, external_metadata,
    missing_at, last_seen_scan_id
) VALUES (
    :library_id, :category_id, :name, :slug, :relative_path, NULL, NULL,
    NULL, NULL, NULL, '{}'::jsonb, NULL, NULL
)
ON CONFLICT (library_id, relative_path) DO UPDATE SET
    category_id = EXCLUDED.category_id,
    missing_at = NULL,
    updated_at = NOW()
RETURNING id, name
SQL,
            [
                'library_id' => $libraryId,
                'category_id' => $categoryId,
                'name' => $modelName,
                'slug' => upload_index_slugify($modelName),
                'relative_path' => $modelKey,
            ]
        );
        if ($model === null) {
            throw new RuntimeException('Unable to create the uploaded file index model.');
        }
        $modelId = (int) $model['id'];

        $existing = db_one(
            'SELECT mf.id, mf.model_id FROM model_files mf JOIN models m ON m.id = mf.model_id WHERE m.library_id = :library_id AND mf.relative_path = :path ORDER BY (mf.missing_at IS NULL) DESC, mf.id LIMIT 1',
            ['library_id' => $libraryId, 'path' => $relativePath]
        );
        $oldModelId = $existing === null ? 0 : (int) $existing['model_id'];
        if ($existing !== null && $oldModelId !== $modelId) {
            db_execute(
                'DELETE FROM model_files WHERE model_id = :model_id AND relative_path = :path AND id <> :id',
                ['model_id' => $modelId, 'path' => $relativePath, 'id' => (int) $existing['id']]
            );
            db_execute('UPDATE model_files SET model_id = :model_id WHERE id = :id', [
                'model_id' => $modelId,
                'id' => (int) $existing['id'],
            ]);
        }

        $file = db_one(
            <<<'SQL'
INSERT INTO model_files (
    model_id, relative_path, filename, extension, media_type, size_bytes,
    sha256, modified_at, is_preview, is_primary, missing_at, last_seen_scan_id
) VALUES (
    :model_id, :relative_path, :filename, :extension, :media_type, :size_bytes,
    :sha256, :modified_at, FALSE, FALSE, NULL, NULL
)
ON CONFLICT (model_id, relative_path) DO UPDATE SET
    filename = EXCLUDED.filename,
    extension = EXCLUDED.extension,
    media_type = EXCLUDED.media_type,
    size_bytes = EXCLUDED.size_bytes,
    sha256 = EXCLUDED.sha256,
    modified_at = EXCLUDED.modified_at,
    missing_at = NULL,
    updated_at = NOW()
RETURNING id
SQL,
            [
                'model_id' => $modelId,
                'relative_path' => $relativePath,
                'filename' => $filename,
                'extension' => $extension,
                'media_type' => mime_for_extension($extension),
                'size_bytes' => (int) $size,
                'sha256' => $sha256,
                'modified_at' => gmdate('c', (int) $modified),
            ]
        );
        if ($file === null) {
            throw new RuntimeException('Unable to create the uploaded file index entry.');
        }
        $fileId = (int) $file['id'];

        if (in_array($extension, printable_extensions(), true)) {
            $primary = db_one(
                "SELECT id FROM model_files WHERE model_id = :model_id AND missing_at IS NULL AND extension IN ('3mf','stl','obj','step','stp','gcode','bgcode','amf','ply','glb','gltf','scad','fcstd') ORDER BY is_primary DESC, CASE extension WHEN 'stl' THEN 1 WHEN '3mf' THEN 2 WHEN 'obj' THEN 3 WHEN 'ply' THEN 4 ELSE 10 END, size_bytes ASC, id ASC LIMIT 1",
                ['model_id' => $modelId]
            );
            if ($primary !== null) {
                db_execute('UPDATE model_files SET is_primary = (id = :primary_id) WHERE model_id = :model_id', [
                    'primary_id' => (int) $primary['id'],
                    'model_id' => $modelId,
                ]);
            }
        }

        if ($oldModelId > 0 && $oldModelId !== $modelId) {
            db_execute(
                "DELETE FROM models WHERE id = :id AND relative_path LIKE '@file/%' AND NOT EXISTS (SELECT 1 FROM model_files WHERE model_id = :id AND missing_at IS NULL)",
                ['id' => $oldModelId]
            );
        }

        return [
            'file_id' => $fileId,
            'model_id' => $modelId,
            'relative_path' => $relativePath,
            'sha256' => $sha256,
            'size_bytes' => (int) $size,
            'status' => 'indexed',
        ];
    });
}

function reconcile_library_folder_now(array $library, string $relativePath, int $maximumFiles = 5000): array
{
    $relativePath = normalize_library_relative_path($relativePath);
    $directory = library_absolute_path($library, $relativePath);
    if (!is_dir($directory) || !is_readable($directory)) {
        throw new RuntimeException('The selected folder is not available for rescanning.');
    }

    $indexed = 0;
    $failed = [];
    $seen = 0;
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS | FilesystemIterator::CURRENT_AS_FILEINFO),
        RecursiveIteratorIterator::LEAVES_ONLY
    );
    foreach ($iterator as $item) {
        if (!$item instanceof SplFileInfo || !$item->isFile() || $item->isLink()) {
            continue;
        }
        $filename = $item->getFilename();
        if ($filename === '.printpilot-category' || $filename === 'datapackage.json' || str_starts_with($filename, '.')) {
            continue;
        }
        $rawExtension = $item->getExtension();
        $extension = function_exists('mb_strtolower') ? mb_strtolower($rawExtension, 'UTF-8') : strtolower($rawExtension);
        if (!in_array($extension, allowed_model_extensions(), true)) {
            continue;
        }
        $seen++;
        if ($seen > $maximumFiles) {
            $failed[] = 'The folder contains more than ' . $maximumFiles . ' supported files. A full background scan was queued.';
            break;
        }
        $absolute = str_replace('\\', '/', $item->getPathname());
        $rootPath = realpath((string) $library['root_path']) ?: (string) $library['root_path'];
        $root = rtrim(str_replace('\\', '/', $rootPath), '/');
        if (!str_starts_with($absolute, $root . '/')) {
            $failed[] = $filename . ': path escaped the library root.';
            continue;
        }
        $fileRelative = ltrim(substr($absolute, strlen($root)), '/');
        try {
            index_library_file_now($library, $fileRelative);
            $indexed++;
        } catch (Throwable $exception) {
            $failed[] = $fileRelative . ': ' . $exception->getMessage();
        }
    }

    return ['indexed' => $indexed, 'failed' => $failed, 'seen' => $seen];
}

function effective_upload_batch_limit_bytes(): int
{
    $postBytes = php_ini_size_to_bytes(ini_get('post_max_size'));
    if ($postBytes <= 0) {
        return effective_model_upload_limit_mb() * 1024 * 1024;
    }
    return max(1024 * 1024, $postBytes - (1024 * 1024));
}
