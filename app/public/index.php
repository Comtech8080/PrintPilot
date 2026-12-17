<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/github_updates.php';
start_secure_session();

function redirect_to(string $page, array $params = []): never
{
    $params = array_merge(['page' => $page], $params);
    header('Location: ?' . http_build_query($params));
    exit;
}

function page_title(string $page): string
{
    return match ($page) {
        'models' => 'Models',
        'browser' => 'File Manager',
        'model' => 'Model details',
        'file' => 'File preview and properties',
        'svg-convert' => 'SVG to STL conversion',
        'image-vectorize' => 'Image to SVG conversion',
        'libraries' => 'Libraries',
        'jobs' => 'Print jobs',
        'inventory' => 'Filament inventory',
        'spool' => 'Filament spool',
        'spool-label' => 'Spool QR label',
        'imports' => 'Data imports',
        'activity' => 'Activity',
        'packages' => 'Package Manager',
        'settings' => 'Settings',
        'scan' => 'Scan details',
        'trash' => 'Trash',
        'setup' => 'Initial setup',
        'login' => 'Sign in',
        default => 'Dashboard',
    };
}

function post_string(string $key): string
{
    return trim((string) ($_POST[$key] ?? ''));
}

function is_valid_http_url(string $value): bool
{
    $value = trim($value);
    if ($value === '' || !filter_var($value, FILTER_VALIDATE_URL)) {
        return false;
    }
    $parts = parse_url($value);
    return in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true);
}

function validated_optional_http_url(string $value, string $label = 'URL'): string
{
    $value = trim($value);
    if ($value === '') {
        return '';
    }
    if (!is_valid_http_url($value)) {
        throw new InvalidArgumentException($label . ' must be a valid http:// or https:// address.');
    }
    return $value;
}

function validated_optional_weight_input(string $value, string $label, float $maximum = 100000.0): string
{
    $value = trim($value);
    if ($value === '') {
        return '';
    }
    if (!is_numeric($value)) {
        throw new InvalidArgumentException($label . ' must be a number in grams.');
    }
    $weight = (float) $value;
    if (!is_finite($weight) || $weight < 0 || $weight > $maximum) {
        throw new InvalidArgumentException($label . ' must be between 0 and ' . number_format($maximum, 0, '.', '') . ' grams.');
    }
    return number_format($weight, 2, '.', '');
}

function empty_spool_preset_image_path(int $presetId): ?string
{
    $directory = app_data_dir() . '/empty-spool-preset-images';
    foreach (['jpg', 'png', 'webp'] as $extension) {
        $path = $directory . '/' . $presetId . '.' . $extension;
        if (is_file($path)) return $path;
    }
    return null;
}

function save_empty_spool_preset_image(int $presetId, array $upload): void
{
    $error = (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($error === UPLOAD_ERR_NO_FILE) return;
    if ($error !== UPLOAD_ERR_OK) throw new RuntimeException(upload_error_message($error, 'spool picture'));
    $temporary = (string) ($upload['tmp_name'] ?? '');
    $size = (int) ($upload['size'] ?? 0);
    if (!is_uploaded_file($temporary) || $size < 1 || $size > 5 * 1024 * 1024) throw new InvalidArgumentException('Spool picture must be no larger than 5 MB.');
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($temporary) ?: '';
    $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    if (!isset($extensions[$mime])) throw new InvalidArgumentException('Spool picture must be a JPEG, PNG, or WebP image.');
    $imageInfo = @getimagesize($temporary);
    if (!is_array($imageInfo) || ($imageInfo[0] ?? 0) < 1 || ($imageInfo[1] ?? 0) < 1 || ($imageInfo[0] ?? 0) > 8000 || ($imageInfo[1] ?? 0) > 8000) throw new InvalidArgumentException('Spool picture dimensions are invalid or exceed 8000 × 8000 pixels.');
    $directory = app_data_dir() . '/empty-spool-preset-images';
    if (!is_dir($directory) && !@mkdir($directory, 0770, true) && !is_dir($directory)) throw new RuntimeException('Unable to create spool picture storage.');
    foreach (['jpg', 'png', 'webp'] as $extension) @unlink($directory . '/' . $presetId . '.' . $extension);
    if (!move_uploaded_file($temporary, $directory . '/' . $presetId . '.' . $extensions[$mime])) throw new RuntimeException('Unable to save the spool picture.');
}

function resolve_filament_weight_inputs(string $initialRaw, string $initialTotalRaw, string $remainingRaw, string $emptySpoolRaw, string $measuredTotalRaw, bool $defaultRemainingToInitial): array
{
    $initial = validated_optional_weight_input($initialRaw, 'Initial filament weight');
    $initialTotal = validated_optional_weight_input($initialTotalRaw, 'Initial spool weight');
    $remaining = validated_optional_weight_input($remainingRaw, 'Remaining filament');
    $emptySpool = validated_optional_weight_input($emptySpoolRaw, 'Empty spool weight');
    $measuredTotal = validated_optional_weight_input($measuredTotalRaw, 'Remaining spool weight');

    if ($initialTotal !== '') {
        if ($emptySpool === '') {
            throw new InvalidArgumentException('Empty spool weight is required when entering the initial spool weight.');
        }
        $calculatedInitial = (float) $initialTotal - (float) $emptySpool;
        if ($calculatedInitial < -0.005) {
            throw new InvalidArgumentException('Initial spool weight cannot be less than the empty spool weight.');
        }
        $initial = number_format(max(0.0, $calculatedInitial), 2, '.', '');
    }

    if ($measuredTotal !== '') {
        if ($emptySpool === '') {
            throw new InvalidArgumentException('Empty spool weight is required when entering the remaining spool weight.');
        }
        $calculatedRemaining = (float) $measuredTotal - (float) $emptySpool;
        if ($calculatedRemaining < -0.005) {
            throw new InvalidArgumentException('Remaining spool weight cannot be less than the empty spool weight.');
        }
        $remaining = number_format(max(0.0, $calculatedRemaining), 2, '.', '');
    } elseif ($remaining !== '' && $emptySpool !== '') {
        // Preserve the gross source value for records created before it was stored.
        $measuredTotal = number_format((float) $remaining + (float) $emptySpool, 2, '.', '');
    } elseif ($defaultRemainingToInitial && $remaining === '' && $initial !== '') {
        $remaining = $initial;
        if ($emptySpool !== '') {
            $measuredTotal = number_format((float) $remaining + (float) $emptySpool, 2, '.', '');
        }
    }

    if ($initial !== '' && $remaining !== '' && (float) $remaining > (float) $initial + 0.005) {
        throw new InvalidArgumentException('Remaining filament cannot be greater than the initial filament weight.');
    }

    return [
        'initial' => $initial,
        'initial_total' => $initialTotal,
        'remaining' => $remaining,
        'empty_spool' => $emptySpool,
        'measured_total' => $measuredTotal,
    ];
}

function status_badge(string $status): string
{
    $class = match ($status) {
        'completed', 'ok', 'active', 'installed', 'validated' => 'success',
        'failed', 'error', 'rejected' => 'danger',
        'printing', 'running', 'installing', 'validating' => 'info',
        'queued', 'planned', 'uploaded', 'completed_with_warnings' => 'warning',
        'cancelled', 'missing' => 'muted',
        default => 'neutral',
    };
    return '<span class="badge badge-' . $class . '">' . e(ucwords(str_replace('_', ' ', $status))) . '</span>';
}

function scan_status_badge(int $scanId, string $status): string
{
    return '<a class="status-badge-link" href="?page=scan&id=' . $scanId . '" title="View scan details">' . status_badge($status) . '</a>';
}

function wants_json_response(): bool
{
    $requestedWith = strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? ''));
    $accept = strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? ''));
    return $requestedWith === 'xmlhttprequest' || str_contains($accept, 'application/json');
}

function json_response(array $payload, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    exit;
}

function safe_upload_relative_path(string $path, string $fallback): string
{
    $path = trim(str_replace('\\', '/', $path), '/');
    if ($path === '') {
        return basename($fallback);
    }
    $parts = [];
    foreach (explode('/', $path) as $part) {
        $part = trim($part);
        if ($part === '' || $part === '.' || $part === '..') {
            continue;
        }
        $part = preg_replace('/[^A-Za-z0-9._ ()\[\]-]+/', '_', $part) ?? 'file';
        $part = trim($part, ' .');
        if ($part !== '') {
            $parts[] = $part;
        }
    }
    return $parts === [] ? basename($fallback) : implode('/', $parts);
}

function uuid_v4(): string
{
    $bytes = random_bytes(16);
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
}

function valid_uuid_token(string $value): bool
{
    return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $value) === 1;
}

function spool_tag_url(string $token, string $kind = 'qr'): string
{
    $kind = in_array($kind, ['nfc', 'qr'], true) ? $kind : 'qr';
    return app_url() . '/?page=spool&token=' . rawurlencode($token) . '&tag_kind=' . rawurlencode($kind);
}

function queue_package_manager_request(string $action, string $value = ''): string
{
    if (!in_array($action, ['validate', 'queue-install', 'queue-rollback', 'apply-upload-limits', 'configure-tailscale'], true)) {
        throw new InvalidArgumentException('Unsupported Package Manager request.');
    }
    if (str_contains($value, "\n") || str_contains($value, "\r") || strlen($value) > 128) {
        throw new InvalidArgumentException('Invalid Package Manager request value.');
    }

    $directory = app_data_dir() . '/packages/requests';
    if (!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) {
        throw new RuntimeException('Unable to create the Package Manager request queue.');
    }
    if (!is_writable($directory)) {
        throw new RuntimeException('The Package Manager request queue is not writable.');
    }

    $requestId = uuid_v4();
    $finalPath = $directory . '/' . $requestId . '.request.json';
    $temporaryPath = $directory . '/.' . $requestId . '.tmp';
    $payload = json_encode([
        'request_id' => $requestId,
        'action' => $action,
        'value' => $value,
        'requested_by' => (int) (current_user()['id'] ?? 0),
        'requested_at' => gmdate('c'),
    ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

    if (file_put_contents($temporaryPath, $payload . "\n", LOCK_EX) === false) {
        throw new RuntimeException('Unable to write the Package Manager request.');
    }
    chmod($temporaryPath, 0660);
    if (!rename($temporaryPath, $finalPath)) {
        @unlink($temporaryPath);
        throw new RuntimeException('Unable to queue the Package Manager request.');
    }

    return $requestId;
}

function queue_mobile_https_recovery(bool $enabled, int $port): string
{
    if ($port < 1 || $port > 65535) {
        throw new RuntimeException('The Mobile HTTPS local port is invalid.');
    }
    $requestId = uuid_v4();
    $finalPath = app_data_dir() . '/mobile-https-recovery.request';
    $temporaryPath = app_data_dir() . '/.mobile-https-recovery.' . $requestId . '.tmp';
    $payload = json_encode([
        'request_id' => $requestId,
        'enabled' => $enabled,
        'upstream_port' => $port,
        'requested_by' => (int) (current_user()['id'] ?? 0),
        'requested_at' => gmdate('c'),
    ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    if (file_put_contents($temporaryPath, $payload . "\n", LOCK_EX) === false) {
        throw new RuntimeException('Unable to create the Mobile HTTPS recovery request.');
    }
    chmod($temporaryPath, 0660);
    if (!rename($temporaryPath, $finalPath)) {
        @unlink($temporaryPath);
        throw new RuntimeException('Unable to queue Mobile HTTPS recovery.');
    }
    $statusPath = app_data_dir() . '/tailscale-status.json';
    $statusTemporaryPath = app_data_dir() . '/.tailscale-status.' . $requestId . '.tmp';
    $statusPayload = json_encode([
        'state' => $enabled ? 'pending' : 'disabled',
        'url' => '',
        'login_url' => '',
        'message' => $enabled
            ? 'Starting Tailscale and requesting the one-time browser registration link.'
            : 'Disabling PrintPilot-managed Tailscale HTTPS.',
        'updated_at' => gmdate('c'),
    ], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
    if (file_put_contents($statusTemporaryPath, $statusPayload . "\n", LOCK_EX) !== false) {
        chmod($statusTemporaryPath, 0640);
        if (!rename($statusTemporaryPath, $statusPath)) {
            @unlink($statusTemporaryPath);
        }
    }
    return $requestId;
}

function start_library_scan_background(int $libraryId): void
{
    $script = realpath(__DIR__ . '/../bin/scan-library.php');
    if ($script === false) {
        return;
    }
    $log = env_value('LOG_DIR', '/var/log/printpilot') . '/scanner.log';
    $command = sprintf('nohup /usr/bin/php %s --library=%d >> %s 2>&1 < /dev/null &', escapeshellarg($script), $libraryId, escapeshellarg($log));
    if (function_exists('exec')) {
        @exec($command);
    }
}

function wait_for_uploaded_model_index(int $libraryId, string $relativePath, int $timeoutMilliseconds = 5000): bool
{
    $deadline = microtime(true) + (max(0, $timeoutMilliseconds) / 1000);
    do {
        $model = db_one(
            'SELECT id FROM models WHERE library_id = :library_id AND relative_path = :relative_path AND missing_at IS NULL',
            ['library_id' => $libraryId, 'relative_path' => $relativePath]
        );
        if ($model !== null) {
            return true;
        }
        usleep(200000);
    } while (microtime(true) < $deadline);

    return false;
}

function wait_for_uploaded_file_index(int $libraryId, string $relativePath, int $timeoutMilliseconds = 5000): bool
{
    return wait_for_uploaded_files_index($libraryId, [$relativePath], $timeoutMilliseconds);
}

function wait_for_uploaded_files_index(int $libraryId, array $relativePaths, int $timeoutMilliseconds = 8000): bool
{
    $relativePaths = array_values(array_unique(array_filter(array_map(
        static fn(mixed $path): string => normalize_library_relative_path((string) $path),
        $relativePaths
    ), static fn(string $path): bool => $path !== '')));
    if ($relativePaths === []) return true;

    $deadline = microtime(true) + (max(0, $timeoutMilliseconds) / 1000);
    do {
        $remaining = 0;
        foreach ($relativePaths as $relativePath) {
            $file = db_one(
                'SELECT mf.id FROM model_files mf JOIN models m ON m.id = mf.model_id WHERE m.library_id = :library_id AND mf.relative_path = :relative_path AND mf.missing_at IS NULL AND m.missing_at IS NULL',
                ['library_id' => $libraryId, 'relative_path' => $relativePath]
            );
            if ($file === null) $remaining++;
        }
        if ($remaining === 0) return true;
        usleep(200000);
    } while (microtime(true) < $deadline);
    return false;
}

function safe_browser_return_url(string $candidate, string $fallback): string
{
    $candidate = trim($candidate);
    if ($candidate === '' || strlen($candidate) > 2048) return $fallback;
    $parts = parse_url($candidate);
    if ($parts === false || isset($parts['scheme']) || isset($parts['host']) || isset($parts['user']) || isset($parts['pass'])) return $fallback;
    $query = (string) ($parts['query'] ?? (str_starts_with($candidate, '?') ? substr($candidate, 1) : ''));
    parse_str($query, $params);
    if (($params['page'] ?? '') !== 'browser') return $fallback;
    return '?' . http_build_query($params);
}

function model_preview_markup(array $model, string $class = ''): string
{
    $classAttribute = $class !== '' ? ' class="' . e($class) . '"' : '';
    if (!empty($model['preview_id'])) {
        return '<img' . $classAttribute . ' src="file.php?id=' . (int) $model['preview_id'] . '&inline=1" alt="">';
    }
    if (($model['generated_preview_status'] ?? '') === 'ready') {
        return '<img' . $classAttribute . ' src="preview.php?id=' . (int) $model['id'] . '&v=' . rawurlencode((string) ($model['generated_preview_updated_at'] ?? '') . '-' . app_version()) . '" alt="">';
    }
    $status = (string) ($model['generated_preview_status'] ?? 'pending');
    return '<div class="model-placeholder">' . ($status === 'failed' ? '!' : '3D') . '</div>';
}

function file_preview_kind(array $file): string
{
    $extension = mb_strtolower((string) ($file['extension'] ?? ''));
    if (in_array($extension, mesh_supported_extensions(), true)) {
        return 'mesh';
    }
    if ($extension === 'svg') {
        return 'svg';
    }
    if ($extension === 'lyl') {
        return 'layerling';
    }
    if (in_array($extension, image_extensions(), true)) {
        return 'image';
    }
    if ($extension === 'pdf') {
        return 'pdf';
    }
    if (in_array($extension, ['txt', 'md', 'markdown', 'json', 'csv', 'log', 'gcode', 'ini', 'cfg', 'yaml', 'yml', 'xml'], true)) {
        return 'text';
    }
    return 'file';
}

function file_preview_markup(array $file, string $class = ''): string
{
    $fileId = (int) $file['id'];
    $kind = file_preview_kind($file);
    $classAttribute = $class !== '' ? ' ' . e($class) : '';
    if ($kind === 'mesh') {
        return '<div class="model-viewer file-preview-viewer' . $classAttribute . '" data-geometry-url="geometry.php?id=' . $fileId . '"><div class="viewer-stage"><canvas aria-label="Interactive 3D file preview"></canvas><div class="viewer-message" data-viewer-message>Loading 3D model…</div></div><div class="viewer-controls" role="toolbar" aria-label="3D preview controls"><button type="button" class="button secondary small" data-viewer-fit>Fit to view</button><button type="button" class="button secondary small" data-viewer-reset>Reset view</button><button type="button" class="button secondary small" data-viewer-spin>Auto rotate</button><button type="button" class="button secondary small" data-viewer-two-sided>Two-sided</button><button type="button" class="button secondary small" data-viewer-fullscreen>Full screen</button></div></div>';
    }
    if ($kind === 'image') {
        return '<img class="file-inline-image' . $classAttribute . '" src="file.php?id=' . $fileId . '&inline=1" alt="' . e((string) $file['filename']) . '">';
    }
    if ($kind === 'layerling') {
        return '<div class="model-preview-switcher layerling-viewer-shell' . $classAttribute . '" data-preview-switcher><div class="layerling-viewer-toolbar"><span class="badge">Layerling .LYL</span><div class="preview-source-switch"><button type="button" class="button secondary small active" data-preview-source="3d">3D Model</button><button type="button" class="button secondary small" data-preview-source="image">Thumbnail</button></div><a class="button secondary small" href="file.php?id=' . $fileId . '">Download</a></div><div data-preview-panel="3d"><div class="model-viewer file-preview-viewer layerling-model-viewer" data-geometry-url="layerling-geometry.php?id=' . $fileId . '"><div class="viewer-stage"><canvas aria-label="Interactive Layerling 3D preview"></canvas><div class="viewer-message" data-viewer-message>Loading Layerling model…</div></div><div class="viewer-controls" role="toolbar" aria-label="Layerling 3D preview controls"><button type="button" class="button secondary small" data-viewer-fit>Fit to view</button><button type="button" class="button secondary small" data-viewer-reset>Reset view</button><button type="button" class="button secondary small" data-viewer-spin>Auto rotate</button><button type="button" class="button secondary small" data-viewer-two-sided>Two-sided</button><button type="button" class="button secondary small" data-viewer-fullscreen>Full screen</button></div></div></div><div data-preview-panel="image" hidden><div class="layerling-viewer-stage"><img class="file-inline-image layerling-preview-image" src="layerling-preview.php?id=' . $fileId . '" alt="Preview of ' . e((string) $file['filename']) . '"></div></div></div>';
    }
    if ($kind === 'svg') {
        return '<div class="svg-viewer-shell' . $classAttribute . '" data-svg-viewer><div class="svg-viewer-toolbar" role="toolbar" aria-label="SVG controls"><button type="button" class="button secondary small" data-svg-zoom-out>Zoom out</button><button type="button" class="button secondary small" data-svg-zoom-in>Zoom in</button><button type="button" class="button secondary small" data-svg-fit>Fit</button><button type="button" class="button secondary small" data-svg-rotate>Rotate</button><button type="button" class="button secondary small" data-svg-fullscreen>Full screen</button><a class="button secondary small" href="file.php?id=' . $fileId . '">Download</a></div><div class="svg-viewer-stage" data-svg-stage><iframe class="svg-reader" src="svg-preview.php?id=' . $fileId . '" title="Safe SVG preview of ' . e((string) $file['filename']) . '" sandbox></iframe></div></div>';
    }
    if ($kind === 'pdf') {
        $inlineUrl = 'file.php?id=' . $fileId . '&inline=1#toolbar=1&navpanes=0&view=FitH';
        return '<div class="pdf-viewer-shell' . $classAttribute . '" data-pdf-viewer><div class="pdf-viewer-toolbar" role="toolbar" aria-label="PDF controls"><a class="button secondary small" href="file.php?id=' . $fileId . '&inline=1" target="_blank" rel="noopener">Open in new tab</a><button type="button" class="button secondary small" data-pdf-fullscreen>Full screen</button><a class="button secondary small" href="file.php?id=' . $fileId . '">Download</a></div><iframe class="file-document-preview pdf-reader" src="' . $inlineUrl . '" title="PDF reader for ' . e((string) $file['filename']) . '" allowfullscreen></iframe><div class="pdf-viewer-fallback"><p>The embedded reader uses your browser PDF controls for page navigation, zoom, search, print, and download.</p><a class="button primary small" href="file.php?id=' . $fileId . '&inline=1" target="_blank" rel="noopener">Open PDF viewer</a></div></div>';
    }
    if ($kind === 'text') {
        return '<iframe class="file-document-preview' . $classAttribute . '" src="file.php?id=' . $fileId . '&inline=1" title="Preview of ' . e((string) $file['filename']) . '" sandbox></iframe>';
    }
    return '<div class="file-preview-placeholder' . $classAttribute . '"><span>' . e(strtoupper((string) (($file['extension'] ?? '') ?: 'FILE'))) . '</span><strong>No inline preview available</strong><p>Use Download to open this file in a compatible application.</p></div>';
}

function browser_item_data_attributes(array $values): string
{
    $html = '';
    foreach ($values as $key => $value) {
        if ($value === null) {
            continue;
        }
        $html .= ' data-' . str_replace('_', '-', $key) . '="' . e((string) $value) . '"';
    }
    return $html;
}

function model_preview_url(array $model): string
{
    if (!empty($model['preview_id'])) {
        return 'file.php?id=' . (int) $model['preview_id'] . '&inline=1';
    }
    if (($model['generated_preview_status'] ?? '') === 'ready') {
        return 'preview.php?id=' . (int) $model['id'] . '&v=' . rawurlencode((string) ($model['generated_preview_updated_at'] ?? ''));
    }
    return '';
}

function browser_entry_data(array $entry, string $kind, int $libraryId, string $currentPath, string $view, string $sort, string $direction, ?int $openModelId = null, string $search = ''): array
{
    $returnUrl = browser_query_url($libraryId, $currentPath, $view, $search, $sort, $direction, $openModelId);
    if ($kind === 'category') {
        return [
            'item_kind' => 'category',
            'item_id' => (int) $entry['id'],
            'item_reference' => 'category:' . (int) $entry['id'],
            'item_name' => (string) $entry['name'],
            'item_type' => 'Folder',
            'item_size' => human_bytes($entry['total_size'] ?? 0),
            'item_owner' => (string) ($entry['_owner'] ?? '—'),
            'item_permissions' => (string) ($entry['_permissions'] ?? '—'),
            'item_modified' => (string) ($entry['_modified'] ?? '—'),
            'item_folder' => (string) $entry['relative_path'],
            'item_preview_kind' => 'folder',
            'item_open_url' => browser_query_url($libraryId, (string) $entry['relative_path'], $view, '', $sort, $direction),
            'item_double_click_url' => browser_query_url($libraryId, (string) $entry['relative_path'], $view, '', $sort, $direction),
            'item_properties_url' => '',
            'item_download_url' => '',
        ];
    }
    if ($kind === 'model') {
        $viewerFileId = (int) ($entry['viewer_file_id'] ?? 0);
        $thumbnailUrl = model_preview_url($entry);
        $previewKind = $viewerFileId > 0 ? 'mesh' : ($thumbnailUrl !== '' ? 'image' : 'model');
        return [
            'item_kind' => 'model',
            'item_id' => (int) $entry['id'],
            'item_reference' => 'model:' . (int) $entry['id'],
            'item_name' => (string) $entry['name'],
            'item_type' => 'Model folder',
            'item_size' => human_bytes($entry['total_size'] ?? 0),
            'item_owner' => (string) ($entry['_owner'] ?? '—'),
            'item_permissions' => (string) ($entry['_permissions'] ?? '—'),
            'item_modified' => (string) ($entry['_modified'] ?? '—'),
            'item_folder' => (string) $entry['relative_path'],
            'item_preview_kind' => $previewKind,
            'item_preview_url' => $previewKind === 'image' ? $thumbnailUrl : '',
            'item_geometry_url' => $viewerFileId > 0 ? 'geometry.php?id=' . $viewerFileId : '',
            'item_thumbnail_url' => $thumbnailUrl,
            'item_preview_source' => $viewerFileId > 0 ? 'Interactive 3D model' : ($thumbnailUrl !== '' ? 'Thumbnail image' : 'No preview'),
            'item_viewer_file_id' => $viewerFileId,
            'item_viewer_extension' => (string) ($entry['viewer_extension'] ?? ''),
            'item_open_url' => '?page=model&id=' . (int) $entry['id'],
            'item_double_click_url' => '?page=model&id=' . (int) $entry['id'] . '&return=' . rawurlencode($returnUrl . '&focus=model:' . (int) $entry['id']),
            'item_properties_url' => '?page=model&id=' . (int) $entry['id'] . '&return=' . rawurlencode($returnUrl . '&focus=model:' . (int) $entry['id']),
            'item_download_url' => '',
            'item_file_count' => (int) ($entry['file_count'] ?? 0),
        ];
    }
    $previewKind = file_preview_kind($entry);
    return [
        'item_kind' => 'file',
        'item_id' => (int) $entry['id'],
        'item_reference' => 'file:' . (int) $entry['id'],
        'item_name' => (string) $entry['filename'],
        'item_type' => strtoupper((string) (($entry['extension'] ?? '') ?: 'File')),
        'item_extension' => strtolower((string) ($entry['extension'] ?? '')),
        'item_size' => human_bytes($entry['size_bytes'] ?? 0),
        'item_owner' => (string) ($entry['_owner'] ?? '—'),
        'item_permissions' => (string) ($entry['_permissions'] ?? '—'),
        'item_modified' => (string) ($entry['_modified'] ?? '—'),
        'item_folder' => relative_parent_path((string) $entry['relative_path']),
        'item_hash' => (string) ($entry['sha256'] ?? ''),
        'item_preview_kind' => $previewKind,
        'item_preview_url' => $previewKind === 'svg' ? 'svg-preview.php?id=' . (int) $entry['id'] : ($previewKind === 'layerling' ? 'layerling-preview.php?id=' . (int) $entry['id'] : (in_array($previewKind, ['image', 'pdf', 'text'], true) ? 'file.php?id=' . (int) $entry['id'] . '&inline=1' : '')),
        'item_geometry_url' => $previewKind === 'mesh' ? 'geometry.php?id=' . (int) $entry['id'] : ($previewKind === 'layerling' ? 'layerling-geometry.php?id=' . (int) $entry['id'] : ''),
        'item_open_url' => '?page=file&id=' . (int) $entry['id'],
        'item_double_click_url' => '?page=file&id=' . (int) $entry['id'] . '&return=' . rawurlencode($returnUrl . '&focus=file:' . (int) $entry['id']),
        'item_properties_url' => '?page=file&id=' . (int) $entry['id'] . '&return=' . rawurlencode($returnUrl . '&focus=file:' . (int) $entry['id']),
        'item_relative_path' => (string) $entry['relative_path'],
        'item_download_url' => 'file.php?id=' . (int) $entry['id'],
        'item_model_id' => (int) ($entry['model_id'] ?? $openModelId ?? 0),
        'item_role' => !empty($entry['is_primary']) ? 'Primary model file' : (!empty($entry['is_preview']) ? 'Preview image' : 'Indexed file'),
    ];
}

function file_manager_context_menu(array $data, bool $writableLibrary, int $libraryId, string $currentPath, ?int $currentModelId, string $csrfToken): string
{
    $kind = (string) $data['item_kind'];
    $id = (int) $data['item_id'];
    $name = (string) $data['item_name'];
    $html = '<div class="file-context-source" data-context-actions hidden><div class="context-menu-links" role="menu" aria-label="Actions for ' . e($name) . '">';
    if ($kind === 'category' && !empty($data['item_open_url'])) {
        $html .= '<a role="menuitem" href="' . e((string) $data['item_open_url']) . '">Open</a>';
    } elseif ($kind === 'file' && !empty($data['item_properties_url'])) {
        $html .= '<a role="menuitem" href="' . e((string) $data['item_properties_url']) . '">Preview</a>';
    }
    if (!empty($data['item_download_url'])) {
        $html .= '<a role="menuitem" href="' . e((string) $data['item_download_url']) . '">Download</a>';
    }
    if ($writableLibrary && $kind === 'file' && strtolower((string) ($data['item_extension'] ?? '')) === 'svg' && !empty($data['item_properties_url'])) {
        $separator = str_contains((string) $data['item_properties_url'], '?') ? '&' : '?';
        $html .= '<a role="menuitem" href="' . e((string) $data['item_properties_url'] . $separator . 'convert=1') . '">Convert to STL</a>';
    }
    if ($writableLibrary && $kind === 'file' && in_array(strtolower((string) ($data['item_extension'] ?? '')), image_vector_supported_extensions(), true) && !empty($data['item_properties_url'])) {
        $separator = str_contains((string) $data['item_properties_url'], '?') ? '&' : '?';
        $html .= '<a role="menuitem" href="' . e((string) $data['item_properties_url'] . $separator . 'vectorize=1') . '">Convert to SVG</a>';
    }
    $html .= '<button type="button" role="menuitem" data-context-cut>Cut</button><button type="button" role="menuitem" data-context-copy>Copy</button>';
    if ($writableLibrary) {
        $html .= '<button type="button" role="menuitem" data-context-paste disabled>Paste here</button>';
        $html .= '<button type="button" role="menuitem" data-context-rename>Rename</button>';
        $action = match ($kind) {
            'category' => 'trash_category',
            'model' => 'trash_model',
            default => 'trash_file',
        };
        $idName = match ($kind) {
            'category' => 'category_id',
            'model' => 'model_id',
            default => 'file_id',
        };
        $html .= '<form class="context-menu-delete-form" method="post" onsubmit="return confirm(\'Move ' . e($name) . ' to Trash?\');">';
        $html .= '<input type="hidden" name="csrf_token" value="' . e($csrfToken) . '"><input type="hidden" name="action" value="' . e($action) . '"><input type="hidden" name="' . e($idName) . '" value="' . $id . '"><input type="hidden" name="library_id" value="' . $libraryId . '"><input type="hidden" name="return_page" value="browser"><input type="hidden" name="current_path" value="' . e($currentPath) . '">';
        if ($currentModelId !== null && $currentModelId > 0) {
            $html .= '<input type="hidden" name="model_id" value="' . $currentModelId . '">';
        }
        $html .= '<button type="submit" role="menuitem" class="context-danger">Delete</button></form>';
    }
    if (!empty($data['item_properties_url'])) {
        $html .= '<a role="menuitem" class="context-properties" href="' . e((string) $data['item_properties_url']) . '">Properties</a>';
    }
    return $html . '</div></div>';
}

function category_options_markup(array $categories, int $libraryId, string $selectedPath = '', bool $includeRoot = true): string
{
    $html = $includeRoot ? '<option value="" data-library-id="' . $libraryId . '"' . ($selectedPath === '' ? ' selected' : '') . '>Library root</option>' : '';
    foreach ($categories as $category) {
        $path = (string) $category['relative_path'];
        $depth = substr_count($path, '/');
        $label = str_repeat('— ', $depth) . (string) $category['name'];
        $selected = $path === $selectedPath ? ' selected' : '';
        $html .= '<option value="' . e($path) . '" data-library-id="' . $libraryId . '"' . $selected . '>' . e($label) . '</option>';
    }
    return $html;
}

function browser_redirect_params(int $libraryId, string $path = ''): array
{
    return ['library_id' => $libraryId, 'path' => normalize_library_relative_path($path)];
}

function browser_query_url(int $libraryId, string $path, string $view, string $search, string $sort, string $direction, ?int $modelId = null): string
{
    $params = [
        'page' => 'browser',
        'library_id' => $libraryId,
        'path' => normalize_library_relative_path($path),
        'view' => $view,
        'sort' => $sort,
        'direction' => $direction,
    ];
    if ($search !== '') {
        $params['q'] = $search;
    }
    if ($modelId !== null && $modelId > 0) {
        $params['model_id'] = $modelId;
    }
    return '?' . http_build_query($params);
}

function browser_sort_link(string $label, string $key, int $libraryId, string $path, string $view, string $search, string $sort, string $direction, ?int $modelId = null): string
{
    $nextDirection = $sort === $key && $direction === 'asc' ? 'desc' : 'asc';
    $indicator = $sort === $key ? ($direction === 'asc' ? ' ↑' : ' ↓') : '';
    return '<a class="file-sort-link" href="' . e(browser_query_url($libraryId, $path, $view, $search, $key, $nextDirection, $modelId)) . '">' . e($label . $indicator) . '</a>';
}

function filesystem_display_metadata(array $library, string $relativePath, ?string $fallbackModified = null): array
{
    $owner = (string) (((string) ($library['mode'] ?? '')) === 'managed' ? 'PrintPilot' : 'External');
    $permissions = (string) (((string) ($library['mode'] ?? '')) === 'read_only' ? 'Read only' : 'Managed');
    $modified = $fallbackModified;

    try {
        $absolute = library_absolute_path($library, $relativePath);
        $stat = @stat($absolute);
        if (is_array($stat)) {
            if (function_exists('posix_getpwuid')) {
                $account = @posix_getpwuid((int) $stat['uid']);
                if (is_array($account) && isset($account['name'])) {
                    $owner = (string) $account['name'];
                }
            }
            $permissions = sprintf('%04o', ((int) $stat['mode']) & 07777);
            $modified = gmdate('Y-m-d H:i', (int) $stat['mtime']);
        }
    } catch (Throwable) {
        // The scanner or health page will report inaccessible paths. File Manager remains usable.
    }

    if ($modified !== null && !preg_match('/^\d{4}-\d{2}-\d{2} /', $modified)) {
        $timestamp = strtotime($modified);
        $modified = $timestamp === false ? null : gmdate('Y-m-d H:i', $timestamp);
    }

    return ['owner' => $owner, 'permissions' => $permissions, 'modified' => $modified ?? '—'];
}

function sort_browser_rows(array &$rows, string $kind, string $sort, string $direction): void
{
    $factor = $direction === 'desc' ? -1 : 1;
    usort($rows, static function (array $left, array $right) use ($kind, $sort, $factor): int {
        $value = static function (array $row) use ($kind, $sort): string|int|float {
            return match ($sort) {
                'size' => (int) ($row['total_size'] ?? $row['size_bytes'] ?? 0),
                'type' => mb_strtolower((string) ($kind === 'file' ? ($row['extension'] ?? 'file') : ($kind === 'category' ? 'folder' : 'model folder'))),
                'owner' => mb_strtolower((string) ($row['_owner'] ?? '')),
                'mode' => mb_strtolower((string) ($row['_permissions'] ?? '')),
                'modified' => strtotime((string) ($row['modified_at'] ?? $row['updated_at'] ?? '1970-01-01')) ?: 0,
                default => mb_strtolower((string) ($row['filename'] ?? $row['name'] ?? '')),
            };
        };
        $a = $value($left);
        $b = $value($right);
        $comparison = is_numeric($a) && is_numeric($b) ? ((float) $a <=> (float) $b) : strnatcasecmp((string) $a, (string) $b);
        if ($comparison === 0) {
            $comparison = strnatcasecmp((string) ($left['filename'] ?? $left['name'] ?? ''), (string) ($right['filename'] ?? $right['name'] ?? ''));
        }
        return $comparison * $factor;
    });
}

function filesystem_last_error_detail(): string
{
    $error = error_get_last();
    if (!is_array($error) || trim((string) ($error['message'] ?? '')) === '') {
        return 'The operating system did not provide an additional error message.';
    }
    return trim((string) $error['message']);
}

function database_boolean(mixed $value): bool
{
    return $value === true || $value === 1 || $value === '1' || $value === 't' || $value === 'true';
}

function managed_library_storage_root(): string
{
    $configured = trim((string) (env_value('MANAGED_LIBRARY_ROOT', '/srv/printpilot/libraries') ?? '/srv/printpilot/libraries'));
    $base = rtrim($configured, DIRECTORY_SEPARATOR);
    if ($base === '' || $base === '.') {
        throw new RuntimeException('The managed library storage root is not configured correctly.');
    }
    if (file_exists($base) && !is_dir($base)) {
        throw new RuntimeException("Managed library storage path exists but is not a directory: {$base}");
    }
    if (!is_dir($base)) {
        error_clear_last();
        if (!@mkdir($base, 0770, true) && !is_dir($base)) {
            throw new RuntimeException("PrintPilot could not create managed library storage at {$base}. " . filesystem_last_error_detail());
        }
    }
    clearstatcache(true, $base);
    if (!is_readable($base) || !is_writable($base)) {
        $permissions = @fileperms($base);
        $mode = $permissions === false ? 'unknown' : substr(sprintf('%o', $permissions), -4);
        throw new RuntimeException("Managed library storage is not writable by the web service: {$base} (mode {$mode}). Run the latest PrintPilot installer to repair storage permissions.");
    }

    // Verify directory creation, file creation, and cleanup using the same account
    // that handles the Add Library request. This catches ACL and parent-path drift.
    $probe = $base . DIRECTORY_SEPARATOR . '.printpilot-library-probe-' . bin2hex(random_bytes(6));
    error_clear_last();
    if (!@mkdir($probe, 0770, false)) {
        throw new RuntimeException("PrintPilot cannot create folders beneath {$base}. " . filesystem_last_error_detail());
    }
    try {
        $probeFile = $probe . DIRECTORY_SEPARATOR . 'write-test';
        error_clear_last();
        if (@file_put_contents($probeFile, "PrintPilot managed library test\n", LOCK_EX) === false) {
            throw new RuntimeException("PrintPilot cannot create files beneath {$base}. " . filesystem_last_error_detail());
        }
        @unlink($probeFile);
    } finally {
        @rmdir($probe);
    }

    return realpath($base) ?: $base;
}

function managed_library_path_for_name(string $name): string
{
    $base = managed_library_storage_root();
    $slug = mb_strtolower(sanitize_folder_name($name));
    $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? '';
    $slug = trim($slug, '-');
    if ($slug === '') {
        $slug = 'library';
    }

    $candidate = $base . DIRECTORY_SEPARATOR . $slug;
    $suffix = 2;
    while (file_exists($candidate) || db_one('SELECT id FROM libraries WHERE root_path = :path', ['path' => $candidate]) !== null) {
        $candidate = $base . DIRECTORY_SEPARATOR . $slug . '-' . $suffix;
        $suffix++;
    }

    error_clear_last();
    if (!@mkdir($candidate, 0770, false)) {
        throw new RuntimeException("PrintPilot could not create managed library folder {$candidate}. " . filesystem_last_error_detail());
    }
    $marker = $candidate . DIRECTORY_SEPARATOR . '.printpilot-library';
    @file_put_contents($marker, "Managed by PrintPilot\n", LOCK_EX);
    @chmod($marker, 0660);
    return $candidate;
}

function library_scan_interval_label(int $minutes): string
{
    return match ($minutes) {
        5 => 'Every 5 minutes',
        15 => 'Every 15 minutes',
        30 => 'Every 30 minutes',
        60 => 'Every hour',
        360 => 'Every 6 hours',
        720 => 'Every 12 hours',
        1440 => 'Daily',
        10080 => 'Weekly',
        default => "Every {$minutes} minutes",
    };
}

function library_next_scan_label(array $library): string
{
    if (!database_boolean($library['scan_enabled'] ?? false)) {
        return 'Automatic scans disabled';
    }
    if (!empty($library['scan_requested_at'])) {
        return 'Scan queued';
    }
    if (empty($library['last_scanned_at'])) {
        return 'Due now';
    }
    $next = strtotime((string) $library['last_scanned_at']) + ((int) $library['scan_interval_minutes'] * 60);
    if ($next <= time()) {
        return 'Due now';
    }
    return 'Next scan ' . gmdate('Y-m-d H:i', $next) . ' UTC';
}

$ownerExists = owner_exists();
$page = (string) ($_GET['page'] ?? ($ownerExists ? 'dashboard' : 'setup'));
if ($page === 'login' && isset($_GET['restart'])) { unset($_SESSION['mfa_pending_user_id'], $_SESSION['mfa_pending_started_at']); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (request_exceeds_post_max_size()) {
        $maximum = (string) ini_get('post_max_size');
        $message = 'The upload exceeds the server request limit of ' . ($maximum !== '' ? $maximum : 'the configured maximum') . '. Reduce the selection or increase Upload Limits in Settings.';
        if (wants_json_response()) {
            json_response(['status' => 'error', 'message' => $message], 413);
        }
        http_response_code(413);
        exit('<!doctype html><html><body><h1>Upload too large</h1><p>' . e($message) . '</p></body></html>');
    }
    try {
        verify_csrf();
    } catch (Throwable $exception) {
        if (wants_json_response()) {
            json_response(['status' => 'error', 'message' => $exception->getMessage()], 419);
        }
        throw $exception;
    }
    $action = post_string('action');

    try {
        if ($action === 'setup_owner' && !$ownerExists) {
            $name = post_string('display_name');
            $email = post_string('email');
            $password = (string) ($_POST['password'] ?? '');
            $confirm = (string) ($_POST['password_confirm'] ?? '');
            if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new InvalidArgumentException('Enter a display name and valid email address.');
            }
            if (strlen($password) < 10 || $password !== $confirm) {
                throw new InvalidArgumentException('Passwords must match and contain at least 10 characters.');
            }
            $user = db_one(
                "INSERT INTO users (email, display_name, password_hash, role) VALUES (:email, :name, :password, 'owner') RETURNING id",
                ['email' => $email, 'name' => $name, 'password' => password_hash($password, PASSWORD_DEFAULT)]
            );
            $_SESSION['user_id'] = (int) $user['id'];
            session_regenerate_id(true);
            audit('system.owner_created', 'user', (int) $user['id'], 'Initial owner account created');
            flash('success', 'PrintPilot is ready. Your Main Model Library has already been configured.');
            $mainLibrary = db_one("SELECT id FROM libraries ORDER BY CASE WHEN root_path = '/srv/printpilot/models' THEN 0 ELSE 1 END, id LIMIT 1");
            redirect_to('browser', ['library_id' => (int) ($mainLibrary['id'] ?? 0)]);
        }

        if ($action === 'login') {
            $result = begin_password_login(post_string('email'), (string) ($_POST['password'] ?? ''));
            if ($result === 'failed') {
                throw new RuntimeException('The email address or password was not accepted.');
            }
            if ($result === 'mfa_required') {
                redirect_to('login', ['mfa' => 1, 'admin' => 1]);
            }
            if ($result === 'mfa_enrollment_required') {
                flash('warning', 'Microsoft Authenticator enrollment is required for this account.');
                redirect_to('settings', ['tab' => 'authentication', 'mfa' => 'required']);
            }
            $returnTo = (string) ($_SESSION['return_after_login'] ?? '');
            unset($_SESSION['return_after_login']);
            if ($returnTo !== '' && str_starts_with($returnTo, '/')) {
                header('Location: ' . $returnTo);
                exit;
            }
            redirect_to('dashboard');
        }

        if ($action === 'verify_mfa_login') {
            if (!verify_pending_mfa_login(post_string('mfa_code'))) {
                throw new RuntimeException('The verification or recovery code was not accepted.');
            }
            $returnTo = (string) ($_SESSION['return_after_login'] ?? '');
            unset($_SESSION['return_after_login']);
            if ($returnTo !== '' && str_starts_with($returnTo, '/')) {
                header('Location: ' . $returnTo);
                exit;
            }
            redirect_to('dashboard');
        }

        if ($action === 'logout') {
            logout_user();
            redirect_to('login');
        }

        if (wants_json_response() && current_user() === null) {
            json_response(['status' => 'error', 'message' => 'Your session expired. Refresh the page and sign in again before retrying.'], 401);
        }
        $user = require_authentication();
        if (!is_anonymous_user($user) && mfa_policy_requires_enrollment($user) && !in_array($action, ['begin_mfa_enrollment', 'confirm_mfa_enrollment', 'logout'], true)) {
            $_SESSION['mfa_enrollment_required'] = true;
            throw new RuntimeException('Microsoft Authenticator enrollment is required before continuing.');
        }
        $actionPermissions = [
            'add_library' => 'manage_libraries', 'add_advanced_library' => 'manage_libraries',
            'scan_library' => 'manage_libraries', 'rescan_current_folder' => 'manage_models', 'delete_library' => 'manage_libraries',
            'rename_library' => 'manage_libraries', 'update_library_scan' => 'manage_libraries',
            'create_category' => 'manage_models', 'rename_category' => 'manage_models',
            'move_category' => 'manage_models', 'delete_category' => 'manage_models',
            'move_model' => 'manage_models', 'rename_browser_item' => 'manage_models',
            'undo_browser_move' => 'manage_models',
            'move_browser_item' => 'manage_models', 'bulk_browser_action' => 'manage_models',
            'trash_model' => 'manage_models', 'trash_category' => 'manage_models',
            'trash_file' => 'manage_models', 'restore_trash' => 'manage_models',
            'update_model' => 'manage_models', 'update_file_metadata' => 'manage_models', 'regenerate_preview' => 'manage_models', 'queue_preview_rebuild' => 'manage_settings',
            'upload_model' => 'upload_models', 'upload_files' => 'upload_models',
            'convert_model_to_3mf' => 'upload_models',
            'preview_svg_conversion' => 'upload_models', 'save_svg_conversion' => 'upload_models',
            'cancel_svg_conversion' => 'upload_models',
            'preview_image_vectorization' => 'upload_models', 'save_image_vectorization' => 'upload_models',
            'cancel_image_vectorization' => 'upload_models',
            'github_save_access' => 'manage_packages', 'github_check_update' => 'manage_packages', 'github_download_update' => 'manage_packages',
            'upload_package' => 'manage_packages', 'install_package' => 'manage_packages',
            'rollback_release' => 'manage_packages', 'add_printer' => 'manage_print_jobs',
            'add_print_job' => 'manage_print_jobs', 'update_job_status' => 'manage_print_jobs',
            'add_spool' => 'manage_inventory', 'clone_spool' => 'manage_inventory', 'update_spool' => 'manage_inventory', 'assign_spool_tag' => 'manage_inventory',
            'unassign_spool_tag' => 'manage_inventory', 'delete_spool' => 'manage_inventory',
            'add_empty_spool_preset' => 'manage_settings', 'update_empty_spool_preset' => 'manage_settings',
            'toggle_empty_spool_preset' => 'manage_settings', 'delete_empty_spool_preset' => 'manage_settings',
            'move_empty_spool_preset' => 'manage_settings', 'save_settings' => 'manage_settings',
            'create_user' => 'manage_users', 'update_user' => 'manage_users',
            'toggle_user' => 'manage_users', 'delete_user' => 'manage_users',
            'reset_user_password' => 'manage_users', 'reset_user_mfa' => 'manage_users',
            'begin_mfa_enrollment' => 'view_library', 'confirm_mfa_enrollment' => 'view_library',
            'disable_own_mfa' => 'view_library',
        ];
        if (isset($actionPermissions[$action])) {
            require_permission($user, $actionPermissions[$action]);
        }

        if ($action === 'add_library') {
            $name = post_string('name');
            $interval = max(5, min(10080, (int) ($_POST['scan_interval_minutes'] ?? setting_int('libraries.default_scan_interval_minutes', 60, 5, 10080))));
            if ($name === '') {
                throw new InvalidArgumentException('A library name is required.');
            }
            $path = managed_library_path_for_name($name);
            try {
                $library = db_one(
                    "INSERT INTO libraries (name, root_path, mode, scan_interval_minutes, scan_requested_at) VALUES (:name, :path, 'managed', :interval, NOW()) RETURNING id",
                    ['name' => $name, 'path' => $path, 'interval' => $interval]
                );
            } catch (Throwable $exception) {
                if (is_dir($path)) {
                    @rmdir($path);
                }
                throw $exception;
            }
            audit('library.created', 'library', (int) $library['id'], 'Managed model library added', ['path' => $path, 'mode' => 'managed']);
            flash('success', 'Managed library created and its first scan was queued.');
            redirect_to('browser', ['library_id' => (int) $library['id']]);
        }

        if ($action === 'rename_library') {
            $libraryId = (int) ($_POST['library_id'] ?? 0);
            $name = post_string('name');
            if ($libraryId <= 0 || $name === '') {
                throw new InvalidArgumentException('Choose a library and enter its new name.');
            }
            $library = db_one('SELECT id, name, root_path FROM libraries WHERE id = :id', ['id' => $libraryId]);
            if ($library === null) {
                throw new InvalidArgumentException('Library not found.');
            }
            $duplicate = db_one('SELECT id FROM libraries WHERE LOWER(name) = LOWER(:name) AND id <> :id', ['name' => $name, 'id' => $libraryId]);
            if ($duplicate !== null) {
                throw new RuntimeException('Another library already uses that name.');
            }
            db_execute('UPDATE libraries SET name = :name, updated_at = NOW() WHERE id = :id', ['name' => $name, 'id' => $libraryId]);
            audit('library.renamed', 'library', $libraryId, 'Library display name changed', ['old_name' => (string) $library['name'], 'new_name' => $name, 'root_path' => (string) $library['root_path']]);
            flash('success', 'Library renamed. Its storage path and files were not moved.');
            redirect_to('libraries');
        }

        if ($action === 'update_library_scan') {
            $libraryId = (int) ($_POST['library_id'] ?? 0);
            $interval = max(5, min(10080, (int) ($_POST['scan_interval_minutes'] ?? 60)));
            $enabled = isset($_POST['scan_enabled']) && (string) $_POST['scan_enabled'] === '1';
            $library = db_one('SELECT id, name, scan_enabled, scan_interval_minutes FROM libraries WHERE id = :id', ['id' => $libraryId]);
            if ($library === null) {
                throw new InvalidArgumentException('Library not found.');
            }
            $wasEnabled = database_boolean($library['scan_enabled'] ?? false);
            db_execute(
                "UPDATE libraries SET scan_interval_minutes = :interval, scan_enabled = CASE WHEN :enabled = '1' THEN TRUE ELSE FALSE END, scan_requested_at = CASE WHEN :enabled = '1' AND scan_enabled = FALSE THEN NOW() ELSE scan_requested_at END, updated_at = NOW() WHERE id = :id",
                ['interval' => $interval, 'enabled' => $enabled ? '1' : '0', 'id' => $libraryId]
            );
            audit('library.scan_schedule_updated', 'library', $libraryId, 'Library scan schedule updated', [
                'old_interval_minutes' => (int) $library['scan_interval_minutes'],
                'new_interval_minutes' => $interval,
                'old_enabled' => $wasEnabled,
                'new_enabled' => $enabled,
            ]);
            flash('success', $enabled ? 'Library scan schedule updated.' : 'Automatic scans disabled for this library. Manual Scan now remains available.');
            redirect_to('libraries');
        }

        if ($action === 'add_advanced_library') {
            require_permission($user, 'manage_libraries');
            $name = post_string('name');
            $libraryType = post_string('library_type');
            $path = rtrim(post_string('root_path'), '/');
            $interval = max(5, min(10080, (int) ($_POST['scan_interval_minutes'] ?? 60)));
            if ($name === '' || !in_array($libraryType, ['existing', 'imported'], true)) {
                throw new InvalidArgumentException('Enter a library name and select a supported advanced library type.');
            }
            $mode = $libraryType === 'imported' ? 'imported' : (post_string('existing_mode') === 'managed' ? 'managed' : 'read_only');
            if ($path === '' || $path === '/' || !str_starts_with($path, '/')) {
                throw new InvalidArgumentException('Choose a valid absolute server folder.');
            }
            if (!is_dir($path) || !is_readable($path)) {
                throw new InvalidArgumentException('The selected server folder does not exist or is not readable by PrintPilot.');
            }
            if ($mode !== 'read_only' && !is_writable($path)) {
                throw new InvalidArgumentException('This library type requires a folder that PrintPilot can write to.');
            }
            $library = db_one(
                'INSERT INTO libraries (name, root_path, mode, scan_interval_minutes, scan_requested_at, external_source) VALUES (:name, :path, :mode, :interval, NOW(), :source) RETURNING id',
                ['name' => $name, 'path' => $path, 'mode' => $mode, 'interval' => $interval, 'source' => $libraryType === 'imported' ? 'manyfold' : null]
            );
            audit('library.advanced_created', 'library', (int) $library['id'], 'Advanced model library added', ['path' => $path, 'mode' => $mode, 'type' => $libraryType]);
            flash('success', 'Advanced library added and its first scan was queued.');
            redirect_to('settings', ['tab' => 'libraries']);
        }

        if ($action === 'add_empty_spool_preset') {
            $name = post_string('preset_name');
            $weightRaw = post_string('weight_g');
            if ($name === '') throw new InvalidArgumentException('Empty spool preset name is required.');
            if ($weightRaw === '' || !is_numeric($weightRaw) || (float) $weightRaw < 0 || (float) $weightRaw > 10000) {
                throw new InvalidArgumentException('Empty spool weight must be between 0 and 10000 grams.');
            }
            $next = db_one('SELECT COALESCE(MAX(sort_order), 0) + 10 AS next_order FROM filament_empty_spool_presets');
            $created = db_one(
                'INSERT INTO filament_empty_spool_presets (name, weight_g, sort_order) VALUES (:name, :weight, :sort_order) RETURNING id',
                ['name' => $name, 'weight' => $weightRaw, 'sort_order' => (int) ($next['next_order'] ?? 10)]
            );
            save_empty_spool_preset_image((int) $created['id'], $_FILES['preset_image'] ?? []);
            audit('filament.empty_spool_preset_created', 'filament_empty_spool_preset', (int) $created['id'], 'Empty spool preset created', ['name' => $name, 'weight_g' => (float) $weightRaw]);
            flash('success', 'Empty spool preset added.');
            redirect_to('settings', ['tab' => 'filament']);
        }

        if ($action === 'update_empty_spool_preset') {
            $presetId = (int) ($_POST['preset_id'] ?? 0);
            $preset = db_one('SELECT * FROM filament_empty_spool_presets WHERE id = :id', ['id' => $presetId]);
            if ($preset === null) throw new InvalidArgumentException('Empty spool preset not found.');
            $name = post_string('preset_name');
            $weightRaw = post_string('weight_g');
            if ($name === '') throw new InvalidArgumentException('Empty spool preset name is required.');
            if ($weightRaw === '' || !is_numeric($weightRaw) || (float) $weightRaw < 0 || (float) $weightRaw > 10000) {
                throw new InvalidArgumentException('Empty spool weight must be between 0 and 10000 grams.');
            }
            db_execute('UPDATE filament_empty_spool_presets SET name = :name, weight_g = :weight, updated_at = NOW() WHERE id = :id', ['id' => $presetId, 'name' => $name, 'weight' => $weightRaw]);
            if (isset($_POST['remove_preset_image']) && (string) $_POST['remove_preset_image'] === '1') {
                $existingImage = empty_spool_preset_image_path($presetId);
                if ($existingImage !== null) @unlink($existingImage);
            }
            save_empty_spool_preset_image($presetId, $_FILES['preset_image'] ?? []);
            audit('filament.empty_spool_preset_updated', 'filament_empty_spool_preset', $presetId, 'Empty spool preset updated', ['name' => $name, 'weight_g' => (float) $weightRaw]);
            flash('success', 'Empty spool preset saved.');
            redirect_to('settings', ['tab' => 'filament']);
        }

        if ($action === 'toggle_empty_spool_preset') {
            $presetId = (int) ($_POST['preset_id'] ?? 0);
            $preset = db_one('SELECT * FROM filament_empty_spool_presets WHERE id = :id', ['id' => $presetId]);
            if ($preset === null) throw new InvalidArgumentException('Empty spool preset not found.');
            $enabled = !database_boolean($preset['enabled'] ?? false);
            db_execute('UPDATE filament_empty_spool_presets SET enabled = :enabled, updated_at = NOW() WHERE id = :id', ['id' => $presetId, 'enabled' => $enabled ? 'true' : 'false']);
            audit('filament.empty_spool_preset_toggled', 'filament_empty_spool_preset', $presetId, $enabled ? 'Empty spool preset enabled' : 'Empty spool preset disabled');
            flash('success', $enabled ? 'Empty spool preset enabled.' : 'Empty spool preset disabled.');
            redirect_to('settings', ['tab' => 'filament']);
        }

        if ($action === 'delete_empty_spool_preset') {
            $presetId = (int) ($_POST['preset_id'] ?? 0);
            $preset = db_one('SELECT * FROM filament_empty_spool_presets WHERE id = :id', ['id' => $presetId]);
            if ($preset === null) throw new InvalidArgumentException('Empty spool preset not found.');
            db_execute('DELETE FROM filament_empty_spool_presets WHERE id = :id', ['id' => $presetId]);
            $existingImage = empty_spool_preset_image_path($presetId);
            if ($existingImage !== null) @unlink($existingImage);
            audit('filament.empty_spool_preset_deleted', 'filament_empty_spool_preset', $presetId, 'Empty spool preset deleted', ['name' => (string) $preset['name'], 'weight_g' => (float) $preset['weight_g']]);
            flash('success', 'Empty spool preset deleted. Existing spool tare weights were not changed.');
            redirect_to('settings', ['tab' => 'filament']);
        }

        if ($action === 'move_empty_spool_preset') {
            $presetId = (int) ($_POST['preset_id'] ?? 0);
            $direction = post_string('direction');
            if (!in_array($direction, ['up', 'down'], true)) throw new InvalidArgumentException('Invalid preset move direction.');
            $preset = db_one('SELECT * FROM filament_empty_spool_presets WHERE id = :id', ['id' => $presetId]);
            if ($preset === null) throw new InvalidArgumentException('Empty spool preset not found.');
            $operator = $direction === 'up' ? '<' : '>';
            $ordering = $direction === 'up' ? 'DESC' : 'ASC';
            $other = db_one(
                "SELECT * FROM filament_empty_spool_presets WHERE sort_order {$operator} :sort_order ORDER BY sort_order {$ordering}, id {$ordering} LIMIT 1",
                ['sort_order' => (int) $preset['sort_order']]
            );
            if ($other !== null) {
                db_transaction(static function () use ($presetId, $preset, $other): void {
                    db_execute('UPDATE filament_empty_spool_presets SET sort_order = :sort_order WHERE id = :id', ['id' => $presetId, 'sort_order' => (int) $other['sort_order']]);
                    db_execute('UPDATE filament_empty_spool_presets SET sort_order = :sort_order WHERE id = :id', ['id' => (int) $other['id'], 'sort_order' => (int) $preset['sort_order']]);
                });
                audit('filament.empty_spool_preset_reordered', 'filament_empty_spool_preset', $presetId, 'Empty spool preset reordered', ['direction' => $direction]);
            }
            redirect_to('settings', ['tab' => 'filament']);
        }

        if ($action === 'save_settings') {
            require_permission($user, 'manage_settings');
            $tab = post_string('settings_tab') ?: 'general';
            if ($tab === 'label-printers') {
                $lines = preg_split('/\R/', post_string('label_presets_text')) ?: [];
                $presets = [];
                foreach ($lines as $line) {
                    $line = trim($line);
                    if ($line === '') continue;
                    $parts = array_map('trim', explode('|', $line));
                    if (!in_array(count($parts), [3, 4, 5], true) || $parts[0] === '' || !is_numeric($parts[1]) || !is_numeric($parts[2]) || (isset($parts[3]) && !is_numeric($parts[3]))) {
                        throw new InvalidArgumentException('Each label preset requires a name, width, height, and density.');
                    }
                    $width = round(max(10.0, min(72.0, (float) $parts[1])), 1);
                    $height = round(max(10.0, min(150.0, (float) $parts[2])), 1);
                    $density = max(1, min(8, (int) ($parts[3] ?? setting_int('label_printers.m220_density', 6, 1, 8))));
                    $isDefault = isset($parts[4]) && $parts[4] === '1';
                    $presets[] = ['name' => mb_substr($parts[0], 0, 80), 'width_mm' => $width, 'height_mm' => $height, 'density' => $density, 'default' => $isDefault];
                    if (count($presets) >= 50) break;
                }
                if ($presets === []) throw new InvalidArgumentException('Add at least one label-size preset.');
                $defaultFound = false;
                foreach ($presets as &$preset) {
                    if (!$defaultFound && !empty($preset['default'])) { $defaultFound = true; continue; }
                    $preset['default'] = false;
                }
                unset($preset);
                if (!$defaultFound) $presets[0]['default'] = true;
                save_setting('label_printers.presets', $presets);
            }
            if ($tab === 'models-uploads' && array_key_exists('php.upload_max_filesize_mb', $_POST)) {
                $restoreUploadDefaults = isset($_POST['restore_upload_defaults']) && (string) $_POST['restore_upload_defaults'] === '1';
                $uploadMax = $restoreUploadDefaults ? 256 : max(1, min(8192, (int) ($_POST['php.upload_max_filesize_mb'] ?? 256)));
                $postMax = $restoreUploadDefaults ? 272 : max(2, min(16384, (int) ($_POST['php.post_max_size_mb'] ?? 272)));
                $memoryLimit = $restoreUploadDefaults ? 512 : max(128, min(16384, (int) ($_POST['php.memory_limit_mb'] ?? 512)));
                $executionTime = $restoreUploadDefaults ? 120 : max(30, min(3600, (int) ($_POST['php.max_execution_time'] ?? 120)));
                $inputTime = $restoreUploadDefaults ? 120 : max(30, min(3600, (int) ($_POST['php.max_input_time'] ?? 120)));
                $maxFiles = $restoreUploadDefaults ? 50 : max(1, min(1000, (int) ($_POST['php.max_file_uploads'] ?? 50)));
                $modelLimit = $restoreUploadDefaults ? 256 : max(1, min(8192, (int) ($_POST['uploads.model_max_mb'] ?? 256)));
                if ($restoreUploadDefaults) {
                    save_setting('uploads.model_max_mb', 256);
                }
                if ($postMax <= $uploadMax) {
                    throw new InvalidArgumentException('POST maximum size must be larger than the per-file upload maximum.');
                }
                if ($modelLimit > $uploadMax) {
                    throw new InvalidArgumentException('The PrintPilot model upload limit cannot exceed PHP upload_max_filesize.');
                }
                foreach ([
                    'php.upload_max_filesize_mb' => $uploadMax,
                    'php.post_max_size_mb' => $postMax,
                    'php.memory_limit_mb' => $memoryLimit,
                    'php.max_execution_time' => $executionTime,
                    'php.max_input_time' => $inputTime,
                    'php.max_file_uploads' => $maxFiles,
                ] as $key => $value) {
                    save_setting($key, $value);
                }
                $requestValue = implode(',', [$uploadMax, $postMax, $memoryLimit, $executionTime, $inputTime, $maxFiles]);
                $requestId = queue_package_manager_request('apply-upload-limits', $requestValue);
                audit('settings.upload_limits_queued', 'settings', null, 'PHP upload limits queued for application', [
                    'request_id' => $requestId,
                    'upload_max_filesize_mb' => $uploadMax,
                    'post_max_size_mb' => $postMax,
                    'memory_limit_mb' => $memoryLimit,
                    'max_execution_time' => $executionTime,
                    'max_input_time' => $inputTime,
                    'max_file_uploads' => $maxFiles,
                ]);
            }
            $allowed = [
                'libraries.default_scan_interval_minutes' => ['int', 5, 10080],
                'uploads.model_max_mb' => ['int', 1, 2048],
                'uploads.package_max_mb' => ['int', 64, 8192],
                'file_manager.default_view' => ['enum', ['details', 'grid', 'compact']],
                'file_manager.default_sort' => ['enum', ['name', 'size', 'type', 'owner', 'mode', 'modified']],
                'file_manager.default_direction' => ['enum', ['asc', 'desc']],
                'file_manager.show_owner' => ['bool'],
                'file_manager.show_permissions' => ['bool'],
                'file_manager.confirm_moves' => ['bool'],
                'file_manager.preview_pane_default' => ['bool'],
                'viewer.auto_rotate' => ['bool'],
                'previews.generate_automatically' => ['bool'],
                'trash.retention_days' => ['int', 1, 3650],
                'authentication.login_required' => ['bool'],
                'authentication.anonymous_role' => ['enum', ['viewer', 'member']],
                'authentication.mfa_policy' => ['enum', ['optional', 'administrators', 'all']],
                'mobile_https.enabled' => ['bool'],
                'mobile_https.upstream_port' => ['int', 1, 65535],
                'label_printers.m220_density' => ['int', 1, 8],
            ];
            save_submitted_settings($allowed, $_POST);
            if ($tab === 'mobile-https') {
                $enabled = isset($_POST['mobile_https.enabled']) && (string) $_POST['mobile_https.enabled'] === '1';
                $port = max(1, min(65535, (int) ($_POST['mobile_https.upstream_port'] ?? 80)));
                $recover = isset($_POST['mobile_https.recover']) && (string) $_POST['mobile_https.recover'] === '1';
                $requestId = queue_mobile_https_recovery($enabled, $port);
                audit('settings.mobile_https_setup_queued', 'settings', null, 'Mobile HTTPS UI setup queued', [
                    'request_id' => $requestId, 'enabled' => $enabled, 'upstream_port' => $port,
                ]);
            }
            audit('settings.updated', 'settings', null, 'PrintPilot settings updated', ['tab' => $tab]);
            $settingsMessage = $tab === 'models-uploads'
                ? 'Upload settings saved. The server limits are being applied and Apache will reload automatically.'
                : ($tab === 'mobile-https' ? ($enabled ? 'Mobile HTTPS setup started. This page will refresh as installation and authorization progress.' : 'Mobile HTTPS is being disabled.') : 'Settings saved.');
            flash('success', $settingsMessage);
            redirect_to('settings', ['tab' => $tab]);
        }

        if ($action === 'create_user') {
            require_real_user($user);
            $name = post_string('display_name');
            $email = post_string('email');
            $role = post_string('role');
            $password = (string) ($_POST['password'] ?? '');
            if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new InvalidArgumentException('Enter a display name and valid email address.');
            }
            if (!in_array($role, ['owner', 'admin', 'member', 'viewer'], true)) {
                throw new InvalidArgumentException('Choose a supported role.');
            }
            if (strlen($password) < 10) {
                throw new InvalidArgumentException('The temporary password must contain at least 10 characters.');
            }
            $permissions = [];
            foreach (available_permission_labels() as $permission => $_label) {
                $permissions[$permission] = isset($_POST['permissions'][$permission]);
            }
            $created = db_one(
                'INSERT INTO users (email, display_name, password_hash, role, permissions, password_changed_at) VALUES (:email, :name, :password, :role, CAST(:permissions AS jsonb), NOW()) RETURNING id',
                ['email' => $email, 'name' => $name, 'password' => password_hash($password, PASSWORD_DEFAULT), 'role' => $role, 'permissions' => json_encode($permissions, JSON_THROW_ON_ERROR)]
            );
            audit('user.created', 'user', (int) $created['id'], 'User account created', ['email' => $email, 'role' => $role]);
            flash('success', 'User account created.');
            redirect_to('settings', ['tab' => 'users-permissions']);
        }

        if ($action === 'update_user') {
            require_real_user($user);
            $targetId = (int) ($_POST['user_id'] ?? 0);
            $target = db_one('SELECT * FROM users WHERE id = :id', ['id' => $targetId]);
            if ($target === null) throw new InvalidArgumentException('User not found.');
            $name = post_string('display_name');
            $email = post_string('email');
            $role = post_string('role');
            if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || !in_array($role, ['owner', 'admin', 'member', 'viewer'], true)) {
                throw new InvalidArgumentException('Enter a valid name, email, and role.');
            }
            if ((string) $target['role'] === 'owner' && $role !== 'owner') {
                $owners = (int) (db_one("SELECT COUNT(*) AS count FROM users WHERE role = 'owner' AND active = TRUE")['count'] ?? 0);
                if ($owners <= 1) throw new RuntimeException('PrintPilot must retain at least one active Owner.');
            }
            $permissions = [];
            foreach (available_permission_labels() as $permission => $_label) {
                $permissions[$permission] = isset($_POST['permissions'][$permission]);
            }
            db_execute('UPDATE users SET display_name = :name, email = :email, role = :role, permissions = CAST(:permissions AS jsonb), updated_at = NOW() WHERE id = :id', [
                'name' => $name, 'email' => $email, 'role' => $role,
                'permissions' => json_encode($permissions, JSON_THROW_ON_ERROR), 'id' => $targetId,
            ]);
            audit('user.updated', 'user', $targetId, 'User account updated', ['role' => $role]);
            flash('success', 'User account updated.');
            redirect_to('settings', ['tab' => 'users-permissions']);
        }

        if ($action === 'toggle_user') {
            require_real_user($user);
            $targetId = (int) ($_POST['user_id'] ?? 0);
            $target = db_one('SELECT id, role, active FROM users WHERE id = :id', ['id' => $targetId]);
            if ($target === null) throw new InvalidArgumentException('User not found.');
            $enable = post_string('enabled') === '1';
            if (!$enable && $targetId === (int) $user['id']) throw new RuntimeException('You cannot disable your own account.');
            if (!$enable && (string) $target['role'] === 'owner') {
                $owners = (int) (db_one("SELECT COUNT(*) AS count FROM users WHERE role = 'owner' AND active = TRUE")['count'] ?? 0);
                if ($owners <= 1) throw new RuntimeException('PrintPilot must retain at least one active Owner.');
            }
            db_execute('UPDATE users SET active = :active, updated_at = NOW() WHERE id = :id', ['active' => $enable, 'id' => $targetId]);
            audit($enable ? 'user.enabled' : 'user.disabled', 'user', $targetId, $enable ? 'User account enabled' : 'User account disabled');
            flash('success', $enable ? 'User login enabled.' : 'User login disabled.');
            redirect_to('settings', ['tab' => 'users-permissions']);
        }

        if ($action === 'delete_user') {
            require_real_user($user);
            $targetId = (int) ($_POST['user_id'] ?? 0);
            $target = db_one('SELECT id, role FROM users WHERE id = :id', ['id' => $targetId]);
            if ($target === null) throw new InvalidArgumentException('User not found.');
            if ($targetId === (int) $user['id']) throw new RuntimeException('You cannot delete your own account.');
            if ((string) $target['role'] === 'owner') {
                $owners = (int) (db_one("SELECT COUNT(*) AS count FROM users WHERE role = 'owner' AND active = TRUE")['count'] ?? 0);
                if ($owners <= 1) throw new RuntimeException('PrintPilot must retain at least one active Owner.');
            }
            audit('user.deleted', 'user', $targetId, 'User account deleted');
            db_execute('DELETE FROM users WHERE id = :id', ['id' => $targetId]);
            flash('success', 'User account deleted.');
            redirect_to('settings', ['tab' => 'users-permissions']);
        }

        if ($action === 'reset_user_password') {
            require_real_user($user);
            $targetId = (int) ($_POST['user_id'] ?? 0);
            $password = (string) ($_POST['new_password'] ?? '');
            if (strlen($password) < 10) throw new InvalidArgumentException('The new password must contain at least 10 characters.');
            if (db_execute('UPDATE users SET password_hash = :hash, password_changed_at = NOW(), updated_at = NOW() WHERE id = :id', ['hash' => password_hash($password, PASSWORD_DEFAULT), 'id' => $targetId]) !== 1) {
                throw new InvalidArgumentException('User not found.');
            }
            audit('user.password_reset', 'user', $targetId, 'Administrator reset the user password');
            flash('success', 'User password reset.');
            redirect_to('settings', ['tab' => 'users-permissions']);
        }

        if ($action === 'reset_user_mfa') {
            require_real_user($user);
            $targetId = (int) ($_POST['user_id'] ?? 0);
            db_execute("UPDATE users SET mfa_enabled = FALSE, mfa_secret = NULL, mfa_enrolled_at = NULL, mfa_recovery_codes = '[]'::jsonb, updated_at = NOW() WHERE id = :id", ['id' => $targetId]);
            audit('user.mfa_reset', 'user', $targetId, 'Administrator reset MFA enrollment');
            flash('success', 'MFA enrollment reset.');
            redirect_to('settings', ['tab' => 'users-permissions']);
        }

        if ($action === 'begin_mfa_enrollment') {
            $realUser = require_real_user($user);
            $_SESSION['mfa_enrollment_secret'] = generate_mfa_secret();
            $_SESSION['mfa_enrollment_user_id'] = (int) $realUser['id'];
            redirect_to('settings', ['tab' => 'authentication', 'mfa' => 'enroll']);
        }

        if ($action === 'confirm_mfa_enrollment') {
            $realUser = require_real_user($user);
            $secret = (string) ($_SESSION['mfa_enrollment_secret'] ?? '');
            if ($secret === '' || (int) ($_SESSION['mfa_enrollment_user_id'] ?? 0) !== (int) $realUser['id']) {
                throw new RuntimeException('Start MFA enrollment again.');
            }
            if (!verify_totp($secret, post_string('mfa_code'))) {
                throw new RuntimeException('The Microsoft Authenticator code was not accepted.');
            }
            $recoveryCodes = generate_recovery_codes();
            db_execute('UPDATE users SET mfa_enabled = TRUE, mfa_secret = :secret, mfa_enrolled_at = NOW(), mfa_recovery_codes = CAST(:codes AS jsonb), updated_at = NOW() WHERE id = :id', [
                'secret' => encrypt_mfa_secret($secret), 'codes' => json_encode(hash_recovery_codes($recoveryCodes), JSON_THROW_ON_ERROR), 'id' => (int) $realUser['id'],
            ]);
            unset($_SESSION['mfa_enrollment_secret'], $_SESSION['mfa_enrollment_user_id'], $_SESSION['mfa_enrollment_required']);
            $_SESSION['mfa_new_recovery_codes'] = $recoveryCodes;
            audit('auth.mfa_enabled', 'user', (int) $realUser['id'], 'Microsoft Authenticator MFA enabled');
            flash('success', 'Microsoft Authenticator is now enabled. Save the recovery codes shown below.');
            redirect_to('settings', ['tab' => 'authentication', 'mfa' => 'complete']);
        }

        if ($action === 'disable_own_mfa') {
            $realUser = require_real_user($user);
            if (!verify_user_password((int) $realUser['id'], (string) ($_POST['password'] ?? ''))) {
                throw new RuntimeException('Your password was not accepted.');
            }
            db_execute("UPDATE users SET mfa_enabled = FALSE, mfa_secret = NULL, mfa_enrolled_at = NULL, mfa_recovery_codes = '[]'::jsonb, updated_at = NOW() WHERE id = :id", ['id' => (int) $realUser['id']]);
            audit('auth.mfa_disabled', 'user', (int) $realUser['id'], 'Microsoft Authenticator MFA disabled');
            flash('success', 'Microsoft Authenticator has been disabled.');
            redirect_to('settings', ['tab' => 'authentication']);
        }

        if ($action === 'scan_library') {
            $libraryId = (int) ($_POST['library_id'] ?? 0);
            $library = db_one('SELECT id FROM libraries WHERE id = :id', ['id' => $libraryId]);
            if ($library === null) {
                throw new InvalidArgumentException('Library not found.');
            }
            queue_library_scan($libraryId);
            audit('library.scan_queued', 'library', $libraryId, 'Library scan requested');
            flash('success', 'The library scan has been queued.');
            if (post_string('return_page') === 'browser') {
                redirect_to('browser', browser_redirect_params($libraryId, post_string('current_path')));
            }
            redirect_to('libraries');
        }

        if ($action === 'rescan_current_folder') {
            $libraryId = (int) ($_POST['library_id'] ?? 0);
            $currentPath = normalize_library_relative_path(post_string('current_path'));
            $library = db_one('SELECT * FROM libraries WHERE id = :id', ['id' => $libraryId]);
            if ($library === null) {
                throw new InvalidArgumentException('Library not found.');
            }
            $result = reconcile_library_folder_now($library, $currentPath);
            queue_library_scan($libraryId);
            start_library_scan_background($libraryId);
            audit('library.folder_rescanned', 'library', $libraryId, 'Current File Manager folder reconciled', [
                'path' => $currentPath,
                'indexed' => (int) $result['indexed'],
                'failed' => count((array) $result['failed']),
            ]);
            $message = 'Reconciled ' . (int) $result['indexed'] . ' file' . ((int) $result['indexed'] === 1 ? '' : 's') . ' in the current folder.';
            if ((array) $result['failed'] !== []) {
                $message .= ' ' . count((array) $result['failed']) . ' item' . (count((array) $result['failed']) === 1 ? '' : 's') . ' will retry during the background scan.';
            }
            flash((array) $result['failed'] === [] ? 'success' : 'warning', $message);
            redirect_to('browser', browser_redirect_params($libraryId, $currentPath));
        }

        if ($action === 'delete_library') {
            $libraryId = (int) ($_POST['library_id'] ?? 0);
            $library = db_one('SELECT * FROM libraries WHERE id = :id', ['id' => $libraryId]);
            if ($library === null) {
                throw new InvalidArgumentException('Library not found.');
            }
            db_execute('DELETE FROM libraries WHERE id = :id', ['id' => $libraryId]);
            audit('library.deleted', 'library', $libraryId, 'Library removed from PrintPilot', ['path' => $library['root_path']]);
            flash('success', 'Library removed from PrintPilot. Files on disk were not deleted.');
            redirect_to('libraries');
        }

        if ($action === 'create_category') {
            $libraryId = (int) ($_POST['library_id'] ?? 0);
            $parentPath = normalize_library_relative_path(post_string('parent_path'));
            $category = create_category_folder($libraryId, $parentPath, (string) ($_POST['name'] ?? ''));
            audit('category.created', 'category', (int) $category['id'], 'Category folder created', ['path' => $category['relative_path']]);
            if (wants_json_response()) {
                json_response(['status' => 'ok', 'message' => 'Folder created.']);
            }
            flash('success', 'Category folder created.');
            redirect_to('browser', browser_redirect_params($libraryId, $parentPath));
        }

        if ($action === 'rename_category') {
            $categoryId = (int) ($_POST['category_id'] ?? 0);
            $existing = db_one('SELECT library_id, relative_path FROM categories WHERE id = :id', ['id' => $categoryId]);
            if ($existing === null) {
                throw new InvalidArgumentException('Category not found.');
            }
            $parentPath = relative_parent_path((string) $existing['relative_path']);
            $category = move_category_folder($categoryId, $parentPath, post_string('name'));
            audit('category.renamed', 'category', $categoryId, 'Category folder renamed', ['path' => $category['relative_path']]);
            flash('success', 'Category renamed.');
            redirect_to('browser', browser_redirect_params((int) $existing['library_id'], $parentPath));
        }

        if ($action === 'move_category') {
            $categoryId = (int) ($_POST['category_id'] ?? 0);
            $existing = db_one('SELECT library_id, relative_path FROM categories WHERE id = :id', ['id' => $categoryId]);
            if ($existing === null) {
                throw new InvalidArgumentException('Category not found.');
            }
            $destinationPath = normalize_library_relative_path(post_string('destination_path'));
            $category = move_category_folder($categoryId, $destinationPath, post_string('folder_name'));
            audit('category.moved', 'category', $categoryId, 'Category folder moved', ['from' => $existing['relative_path'], 'to' => $category['relative_path']]);
            flash('success', 'Category moved.');
            redirect_to('browser', browser_redirect_params((int) $existing['library_id'], $destinationPath));
        }

        if ($action === 'delete_category') {
            $categoryId = (int) ($_POST['category_id'] ?? 0);
            $existing = db_one('SELECT library_id, relative_path FROM categories WHERE id = :id', ['id' => $categoryId]);
            if ($existing === null) {
                throw new InvalidArgumentException('Category not found.');
            }
            $parentPath = relative_parent_path((string) $existing['relative_path']);
            delete_empty_category_folder($categoryId);
            audit('category.deleted', 'category', $categoryId, 'Empty category folder deleted', ['path' => $existing['relative_path']]);
            flash('success', 'Empty category deleted.');
            redirect_to('browser', browser_redirect_params((int) $existing['library_id'], $parentPath));
        }

        if ($action === 'move_model') {
            $modelId = (int) ($_POST['model_id'] ?? 0);
            $existing = db_one('SELECT library_id, relative_path FROM models WHERE id = :id', ['id' => $modelId]);
            if ($existing === null) {
                throw new InvalidArgumentException('Model not found.');
            }
            $destinationPath = normalize_library_relative_path(post_string('destination_path'));
            $model = move_model_folder($modelId, $destinationPath, post_string('folder_name'));
            audit('model.moved', 'model', $modelId, 'Model folder moved', ['from' => $existing['relative_path'], 'to' => $model['relative_path']]);
            flash('success', 'Model folder moved.');
            $returnPage = post_string('return_page');
            if ($returnPage === 'model') {
                redirect_to('model', ['id' => $modelId]);
            }
            redirect_to('browser', browser_redirect_params((int) $existing['library_id'], $destinationPath));
        }

        if ($action === 'rename_browser_item') {
            $kind = post_string('item_kind');
            $itemId = (int) ($_POST['item_id'] ?? 0);
            $libraryId = (int) ($_POST['library_id'] ?? 0);
            $currentPath = normalize_library_relative_path(post_string('current_path'));
            $newName = post_string('new_name');
            if ($newName === '') {
                throw new InvalidArgumentException('Enter a new name.');
            }
            $displayName = category_folder_name($newName);
            if ($kind === 'category') {
                $row = db_one('SELECT relative_path FROM categories WHERE id = :id AND library_id = :library_id AND missing_at IS NULL', ['id' => $itemId, 'library_id' => $libraryId]);
                if ($row === null) throw new InvalidArgumentException('The folder no longer exists.');
                move_category_folder($itemId, relative_parent_path((string) $row['relative_path']), $displayName);
                audit('category.renamed', 'category', $itemId, 'Folder renamed in File Manager', ['new_name' => $displayName]);
            } elseif ($kind === 'model') {
                $row = db_one('SELECT relative_path FROM models WHERE id = :id AND library_id = :library_id AND missing_at IS NULL', ['id' => $itemId, 'library_id' => $libraryId]);
                if ($row === null) throw new InvalidArgumentException('The model no longer exists.');
                move_model_folder($itemId, relative_parent_path((string) $row['relative_path']), $displayName);
                db_execute('UPDATE models SET name = :name, updated_at = NOW() WHERE id = :id', ['name' => $displayName, 'id' => $itemId]);
                audit('model.renamed', 'model', $itemId, 'Model folder renamed in File Manager', ['new_name' => $newName]);
            } elseif ($kind === 'file') {
                $renamedFile = rename_model_file($itemId, $displayName);
                $displayName = (string) $renamedFile['filename'];
                audit('file.renamed', 'model_file', $itemId, 'File renamed in File Manager', ['new_name' => $newName]);
            } else {
                throw new InvalidArgumentException('Unsupported File Manager item.');
            }
            if (wants_json_response()) {
                json_response(['status' => 'ok', 'message' => 'Item renamed.', 'item_kind' => $kind, 'item_id' => $itemId, 'name' => $displayName]);
            }
            flash('success', 'Item renamed.');
            $params = browser_redirect_params($libraryId, $currentPath);
            if ((int) ($_POST['model_id'] ?? 0) > 0) $params['model_id'] = (int) $_POST['model_id'];
            redirect_to('browser', $params);
        }

        if ($action === 'move_browser_item') {
            $kind = post_string('item_kind');
            $itemId = (int) ($_POST['item_id'] ?? 0);
            $libraryId = (int) ($_POST['library_id'] ?? 0);
            $currentPath = normalize_library_relative_path(post_string('current_path'));
            $destinationPath = normalize_library_relative_path(post_string('destination_path'));
            $destinationModelId = (int) ($_POST['destination_model_id'] ?? 0);
            $conflictMode = post_string('conflict_mode') ?: 'cancel';
            $sourcePath = '';
            $result = [];

            if ($kind === 'model') {
                $source = db_one('SELECT relative_path FROM models WHERE id = :id AND library_id = :library_id AND missing_at IS NULL', ['id' => $itemId, 'library_id' => $libraryId]);
                if ($source === null) throw new InvalidArgumentException('The model folder no longer exists.');
                $sourcePath = relative_parent_path((string) $source['relative_path']);
                $moved = move_model_folder($itemId, $destinationPath, null, $conflictMode);
                $result = ['destination_path' => (string) $moved['relative_path']];
                audit('model.drag_moved', 'model', $itemId, 'Model moved in File Manager', ['destination' => $destinationPath]);
            } elseif ($kind === 'category') {
                $source = db_one('SELECT relative_path FROM categories WHERE id = :id AND library_id = :library_id AND missing_at IS NULL', ['id' => $itemId, 'library_id' => $libraryId]);
                if ($source === null) throw new InvalidArgumentException('The folder no longer exists.');
                $sourcePath = relative_parent_path((string) $source['relative_path']);
                $moved = move_category_folder($itemId, $destinationPath, null, $conflictMode);
                $result = ['destination_path' => (string) $moved['relative_path']];
                audit('category.drag_moved', 'category', $itemId, 'Folder moved in File Manager', ['destination' => $destinationPath]);
            } elseif ($kind === 'file') {
                $source = db_one('SELECT relative_path FROM model_files WHERE id = :id AND missing_at IS NULL', ['id' => $itemId]);
                if ($source === null) throw new InvalidArgumentException('The file no longer exists.');
                $sourcePath = relative_parent_path((string) $source['relative_path']);
                $result = $destinationModelId > 0
                    ? move_model_file($itemId, $destinationPath, $destinationModelId, $conflictMode, (int) $user['id'])
                    : move_standalone_file($itemId, $destinationPath, $conflictMode, (int) $user['id']);
                audit('file.drag_moved', 'model_file', $itemId, 'File moved in File Manager', $result);
            } else {
                throw new InvalidArgumentException('Unsupported File Manager item.');
            }

            $undoToken = '';
            if (empty($result['skipped']) && empty($result['unchanged'])) {
                $undoToken = bin2hex(random_bytes(16));
                $_SESSION['file_manager_move_undo'] = [
                    'token' => $undoToken,
                    'kind' => $kind,
                    'item_id' => $itemId,
                    'library_id' => $libraryId,
                    'source_path' => $sourcePath,
                    'expires_at' => time() + 300,
                ];
            }

            $message = !empty($result['skipped']) ? 'Move skipped.' : (!empty($result['unchanged']) ? 'The item is already in that folder.' : 'Item moved.');
            if (wants_json_response()) {
                json_response([
                    'status' => 'ok',
                    'message' => $message,
                    'item_kind' => $kind,
                    'item_id' => $itemId,
                    'destination_path' => $result['destination_path'] ?? $destinationPath,
                    'undo_token' => $undoToken,
                ]);
            }
            flash('success', $message);
            redirect_to('browser', browser_redirect_params($libraryId, $currentPath));
        }

        if ($action === 'undo_browser_move') {
            $undo = $_SESSION['file_manager_move_undo'] ?? null;
            $token = post_string('undo_token');
            if (!is_array($undo) || !hash_equals((string) ($undo['token'] ?? ''), $token) || (int) ($undo['expires_at'] ?? 0) < time()) {
                throw new RuntimeException('The move can no longer be undone.');
            }
            $kind = (string) $undo['kind'];
            $itemId = (int) $undo['item_id'];
            $libraryId = (int) $undo['library_id'];
            $sourcePath = normalize_library_relative_path((string) $undo['source_path']);
            if ($kind === 'category') move_category_folder($itemId, $sourcePath, null, 'cancel');
            elseif ($kind === 'model') move_model_folder($itemId, $sourcePath, null, 'cancel');
            elseif ($kind === 'file') move_standalone_file($itemId, $sourcePath, 'cancel', (int) $user['id']);
            else throw new RuntimeException('The saved move is invalid.');
            unset($_SESSION['file_manager_move_undo']);
            audit('file_manager.move_undone', $kind, $itemId, 'File Manager move undone', ['destination' => $sourcePath]);
            if (wants_json_response()) json_response(['status' => 'ok', 'message' => 'Move undone.']);
            flash('success', 'Move undone.');
            redirect_to('browser', browser_redirect_params($libraryId, post_string('current_path')));
        }

        if ($action === 'bulk_browser_action') {
            $libraryId = (int) ($_POST['library_id'] ?? 0);
            library_by_id($libraryId, true);
            $operation = post_string('operation');
            if (!in_array($operation, ['move', 'copy', 'trash'], true)) {
                throw new InvalidArgumentException('Choose a valid bulk File Manager action.');
            }
            $sourceLibraryId = (int) ($_POST['source_library_id'] ?? $libraryId);
            if ($sourceLibraryId !== $libraryId && $operation !== 'copy') throw new InvalidArgumentException('Cut and Move must stay within the same library. Use Copy to transfer between libraries.');
            library_by_id($sourceLibraryId);
            $decoded = json_decode((string) ($_POST['selected_items'] ?? '[]'), true);
            if (!is_array($decoded) || $decoded === [] || count($decoded) > 250) {
                throw new InvalidArgumentException('Select between 1 and 250 File Manager items.');
            }

            $selected = [];
            foreach ($decoded as $reference) {
                if (!is_string($reference) || !preg_match('/^(category|model|file):(\d+)$/', $reference, $match)) {
                    throw new InvalidArgumentException('The selected File Manager items are invalid.');
                }
                $selected[$match[1] . ':' . (int) $match[2]] = ['kind' => $match[1], 'id' => (int) $match[2]];
            }

            $categoryPaths = [];
            $selectedModelIds = [];
            foreach ($selected as $item) {
                if ($item['kind'] === 'category') {
                    $row = db_one('SELECT relative_path FROM categories WHERE id = :id AND library_id = :library_id AND missing_at IS NULL', ['id' => $item['id'], 'library_id' => $sourceLibraryId]);
                    if ($row === null) throw new InvalidArgumentException('A selected folder no longer exists.');
                    $categoryPaths[$item['id']] = (string) $row['relative_path'];
                } elseif ($item['kind'] === 'model') {
                    $row = db_one('SELECT id FROM models WHERE id = :id AND library_id = :library_id AND missing_at IS NULL', ['id' => $item['id'], 'library_id' => $sourceLibraryId]);
                    if ($row === null) throw new InvalidArgumentException('A selected model no longer exists.');
                    $selectedModelIds[$item['id']] = true;
                } else {
                    $row = db_one('SELECT mf.id FROM model_files mf JOIN models m ON m.id = mf.model_id WHERE mf.id = :id AND m.library_id = :library_id AND mf.missing_at IS NULL AND m.missing_at IS NULL', ['id' => $item['id'], 'library_id' => $sourceLibraryId]);
                    if ($row === null) throw new InvalidArgumentException('A selected file no longer exists.');
                }
            }

            $effective = [];
            foreach ($selected as $item) {
                if ($item['kind'] === 'category') {
                    $path = $categoryPaths[$item['id']];
                    $nested = false;
                    foreach ($categoryPaths as $otherId => $otherPath) {
                        if ($otherId !== $item['id'] && path_is_same_or_descendant($path, $otherPath)) { $nested = true; break; }
                    }
                    if (!$nested) $effective[] = $item;
                    continue;
                }
                if ($item['kind'] === 'model') {
                    $row = db_one('SELECT relative_path FROM models WHERE id = :id', ['id' => $item['id']]);
                    $nested = false;
                    foreach ($categoryPaths as $categoryPath) if (path_is_same_or_descendant((string) $row['relative_path'], $categoryPath)) { $nested = true; break; }
                    if (!$nested) $effective[] = $item;
                    continue;
                }
                $row = db_one('SELECT mf.relative_path, mf.model_id FROM model_files mf WHERE mf.id = :id', ['id' => $item['id']]);
                if (isset($selectedModelIds[(int) $row['model_id']])) continue;
                $nested = false;
                foreach ($categoryPaths as $categoryPath) if (path_is_same_or_descendant((string) $row['relative_path'], $categoryPath)) { $nested = true; break; }
                if (!$nested) $effective[] = $item;
            }

            $destinationPath = normalize_library_relative_path(post_string('destination_path'));
            $completed = 0;
            $successfulItems = [];
            $errors = [];
            foreach ($effective as $item) {
                try {
                    if ($operation === 'trash') {
                        if ($item['kind'] === 'category') trash_category($item['id'], (int) $user['id']);
                        elseif ($item['kind'] === 'model') trash_model($item['id'], (int) $user['id']);
                        else trash_model_file($item['id'], (int) $user['id']);
                    } elseif ($operation === 'copy') {
                        if ($item['kind'] === 'category') copy_category_folder($item['id'], $destinationPath, $libraryId);
                        elseif ($item['kind'] === 'model') copy_model_folder($item['id'], $destinationPath, $libraryId);
                        else copy_model_file($item['id'], $destinationPath, (int) ($_POST['destination_model_id'] ?? 0) ?: null, post_string('conflict_mode') ?: 'rename', $libraryId);
                    } else {
                        if ($item['kind'] === 'category') move_category_folder($item['id'], $destinationPath);
                        elseif ($item['kind'] === 'model') move_model_folder($item['id'], $destinationPath);
                        else move_model_file($item['id'], $destinationPath, (int) ($_POST['destination_model_id'] ?? 0) ?: null, post_string('conflict_mode') ?: 'rename', (int) $user['id']);
                    }
                    $completed++;
                    $successfulItems[] = $item['kind'] . ':' . $item['id'];
                } catch (Throwable $exception) {
                    $errors[] = ucfirst($item['kind']) . ' ' . $item['id'] . ': ' . $exception->getMessage();
                }
            }
            audit('file_manager.bulk_' . $operation, 'library', $libraryId, 'Bulk File Manager action completed', ['selected' => count($selected), 'effective' => count($effective), 'completed' => $completed, 'errors' => $errors, 'destination' => $destinationPath]);
            if ($operation === 'copy' && $completed > 0) {
                start_library_scan_background($libraryId);
            }
            $message = $completed . ' item' . ($completed === 1 ? '' : 's') . ' ' . ($operation === 'trash' ? 'moved to Trash' : ($operation === 'copy' ? 'copied' : 'moved')) . '.';
            if ($errors !== []) {
                $message .= ' ' . count($errors) . ' item' . (count($errors) === 1 ? '' : 's') . ' could not be processed.';
                log_message('warning', 'Bulk File Manager action completed with errors', ['errors' => $errors]);
            }
            if (wants_json_response()) {
                json_response([
                    'status' => $completed > 0 ? 'ok' : 'error',
                    'message' => $message,
                    'completed' => $completed,
                    'successful_items' => $successfulItems,
                    'errors' => $errors,
                    'destination_path' => $destinationPath,
                ], $completed > 0 ? 200 : 422);
            }
            flash($errors === [] ? 'success' : 'warning', $message);
            $redirect = browser_redirect_params($libraryId, in_array($operation, ['move', 'copy'], true) ? $destinationPath : post_string('current_path'));
            if ($operation === 'trash' && (int) ($_POST['model_id'] ?? 0) > 0) $redirect['model_id'] = (int) $_POST['model_id'];
            redirect_to('browser', $redirect);
        }

        if ($action === 'trash_model') {
            $modelId = (int) ($_POST['model_id'] ?? 0);
            $item = trash_model($modelId, (int) $user['id']);
            audit('model.trashed', 'model', $modelId, 'Model moved to Trash', ['trash_id' => $item['id']]);
            flash('success', 'Model moved to Trash.');
            redirect_to(post_string('return_page') === 'browser' ? 'browser' : 'trash', post_string('return_page') === 'browser' ? browser_redirect_params((int) ($_POST['library_id'] ?? 0), post_string('current_path')) : []);
        }

        if ($action === 'trash_category') {
            $categoryId = (int) ($_POST['category_id'] ?? 0);
            $item = trash_category($categoryId, (int) $user['id']);
            audit('category.trashed', 'category', $categoryId, 'Folder moved to Trash', ['trash_id' => $item['id']]);
            flash('success', 'Folder and its contents were moved to Trash.');
            redirect_to('browser', browser_redirect_params((int) ($_POST['library_id'] ?? 0), post_string('current_path')));
        }

        if ($action === 'trash_file') {
            $fileId = (int) ($_POST['file_id'] ?? 0);
            $item = trash_model_file($fileId, (int) $user['id']);
            audit('file.trashed', 'model_file', $fileId, 'Model file moved to Trash', ['trash_id' => $item['id']]);
            flash('success', 'File moved to Trash.');
            redirect_to('browser', browser_redirect_params((int) ($_POST['library_id'] ?? 0), post_string('current_path')) + ['model_id' => (int) ($_POST['model_id'] ?? 0)]);
        }

        if ($action === 'restore_trash') {
            $trashId = post_string('trash_id');
            $item = restore_trash_item($trashId);
            start_library_scan_background((int) $item['library_id']);
            audit('trash.restored', 'trash_item', null, 'Trash item restored', ['trash_id' => $trashId, 'path' => $item['original_relative_path']]);
            flash('success', 'Item restored to its original location.');
            redirect_to('trash');
        }

        if ($action === 'update_model') {
            $modelId = (int) ($_POST['model_id'] ?? 0);
            $model = db_one('SELECT id FROM models WHERE id = :id', ['id' => $modelId]);
            if ($model === null) {
                throw new InvalidArgumentException('Model not found.');
            }
            $name = post_string('name');
            if ($name === '') {
                throw new InvalidArgumentException('The model name cannot be empty.');
            }
            db_execute(
                'UPDATE models SET name = :name, description = NULLIF(:description, \'\'), notes = NULLIF(:notes, \'\'), creator_name = NULLIF(:creator, \'\'), license_identifier = NULLIF(:license, \'\'), source_url = NULLIF(:source_url, \'\') WHERE id = :id',
                [
                    'name' => $name,
                    'description' => post_string('description'),
                    'notes' => post_string('notes'),
                    'creator' => post_string('creator_name'),
                    'license' => post_string('license_identifier'),
                    'source_url' => post_string('source_url'),
                    'id' => $modelId,
                ]
            );
            set_model_tags($modelId, normalize_tags(post_string('tags')));
            audit('model.updated', 'model', $modelId, 'Model metadata updated');
            flash('success', 'Model details saved.');
            redirect_to('model', ['id' => $modelId]);
        }

        if ($action === 'convert_model_to_3mf') {
            $sourceFileId = (int) ($_POST['file_id'] ?? 0);
            $sourceFile = db_one(
                "SELECT mf.*, m.library_id, m.name AS model_name, l.root_path, l.mode FROM model_files mf JOIN models m ON m.id = mf.model_id JOIN libraries l ON l.id = m.library_id WHERE mf.id = :id AND mf.missing_at IS NULL AND m.missing_at IS NULL",
                ['id' => $sourceFileId]
            );
            if ($sourceFile === null) {
                throw new InvalidArgumentException('Select a valid indexed STL, STEP, or STP file.');
            }
            $sourceExtension = mb_strtolower((string) $sourceFile['extension']);
            if (!in_array($sourceExtension, model_to_3mf_supported_extensions(), true)) {
                throw new InvalidArgumentException('Select a valid indexed STL, STEP, or STP file.');
            }
            if (!in_array((string) $sourceFile['mode'], ['managed', 'imported'], true)) {
                throw new RuntimeException('3MF conversion is unavailable in a read-only library.');
            }

            $outputFilename = sanitize_upload_filename(post_string('output_filename') !== ''
                ? post_string('output_filename')
                : (string) pathinfo((string) $sourceFile['filename'], PATHINFO_FILENAME) . '.3mf');
            if (mb_strtolower((string) pathinfo($outputFilename, PATHINFO_EXTENSION)) !== '3mf') {
                $outputFilename = sanitize_upload_filename((string) pathinfo($outputFilename, PATHINFO_FILENAME) . '.3mf');
            }
            $folderRelative = relative_parent_path((string) $sourceFile['relative_path']);
            $folderAbsolute = library_absolute_path($sourceFile, $folderRelative);
            if (!is_dir($folderAbsolute) || !is_writable($folderAbsolute)) {
                throw new RuntimeException('The destination folder is unavailable or read only.');
            }
            $conflictMode = post_string('conflict_mode');
            if (!in_array($conflictMode, ['replace', 'rename', 'cancel'], true)) $conflictMode = 'rename';
            $destination = $folderAbsolute . DIRECTORY_SEPARATOR . $outputFilename;
            if (file_exists($destination)) {
                if ($conflictMode === 'cancel') {
                    throw new RuntimeException('A 3MF with this filename already exists. Choose Replace or Keep both.');
                }
                if ($conflictMode === 'rename') {
                    $outputFilename = unique_destination_filename($folderAbsolute, $outputFilename);
                    $destination = $folderAbsolute . DIRECTORY_SEPARATOR . $outputFilename;
                }
            }

            $stepDetail = post_string('step_detail');
            if (!in_array($stepDetail, ['standard', 'fine', 'extra'], true)) $stepDetail = 'fine';
            $temporary = $folderAbsolute . DIRECTORY_SEPARATOR . '.printpilot-3mf-' . bin2hex(random_bytes(8)) . '.tmp';
            $backup = '';
            $destinationCommitted = false;
            try {
                set_time_limit(0);
                $conversion = model_conversion_source_to_3mf($sourceFile, $temporary, $stepDetail);
                @chmod($temporary, 0660);
                if (file_exists($destination) && $conflictMode === 'replace') {
                    $backup = $folderAbsolute . DIRECTORY_SEPARATOR . '.printpilot-3mf-backup-' . bin2hex(random_bytes(8));
                    if (!rename($destination, $backup)) {
                        throw new RuntimeException('The existing 3MF could not be prepared for replacement.');
                    }
                }
                if (!rename($temporary, $destination)) {
                    throw new RuntimeException('Unable to finalize the generated 3MF.');
                }
                $destinationCommitted = true;
                $relativePath = normalize_library_relative_path(($folderRelative !== '' ? $folderRelative . '/' : '') . $outputFilename);
                $indexLibrary = library_by_id((int) $sourceFile['library_id'], true);
                $indexed = index_library_file_now($indexLibrary, $relativePath);
                $provenance = [
                    'type' => $sourceExtension . '_to_3mf',
                    'source_filename' => (string) $sourceFile['filename'],
                    'source_sha256' => (string) ($sourceFile['sha256'] ?? ''),
                    'converted_at' => gmdate('c'),
                    'converter' => in_array($sourceExtension, ['step', 'stp'], true) ? 'Gmsh and PrintPilot 3MF writer' : 'PrintPilot 3MF writer',
                    'triangle_count' => (int) $conversion['triangle_count'],
                    'rejected_triangle_count' => (int) $conversion['rejected_triangle_count'],
                    'step_detail' => in_array($sourceExtension, ['step', 'stp'], true) ? $stepDetail : null,
                ];
                db_execute(
                    'UPDATE model_files SET source_file_id = :source_file_id, conversion_metadata = CAST(:metadata AS jsonb), updated_at = NOW() WHERE id = :id',
                    [
                        'source_file_id' => (int) $sourceFile['id'],
                        'metadata' => json_encode($provenance, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                        'id' => (int) $indexed['file_id'],
                    ]
                );
                if ($backup !== '') @unlink($backup);
            } catch (Throwable $exception) {
                @unlink($temporary);
                if ($destinationCommitted) @unlink($destination);
                if ($backup !== '' && is_file($backup)) @rename($backup, $destination);
                throw $exception;
            }

            start_library_scan_background((int) $sourceFile['library_id']);
            audit('model_file.converted_to_3mf', 'model_file', (int) $indexed['file_id'], strtoupper($sourceExtension) . ' converted to 3MF', [
                'source_file_id' => (int) $sourceFile['id'],
                'relative_path' => $relativePath,
                'triangle_count' => (int) $conversion['triangle_count'],
                'rejected_triangle_count' => (int) $conversion['rejected_triangle_count'],
                'step_detail' => in_array($sourceExtension, ['step', 'stp'], true) ? $stepDetail : null,
                'conflict_mode' => $conflictMode,
            ]);
            $message = strtoupper($sourceExtension) . ' converted to 3MF with ' . number_format((int) $conversion['triangle_count']) . ' triangles.';
            if ((int) $conversion['rejected_triangle_count'] > 0) {
                $message .= ' ' . number_format((int) $conversion['rejected_triangle_count']) . ' invalid or degenerate source triangles were skipped.';
            }
            flash('success', $message);
            redirect_to('file', ['id' => (int) $indexed['file_id'], 'converted' => 1]);
        }

        if ($action === 'preview_svg_conversion') {
            $sourceFileId = (int) ($_POST['file_id'] ?? 0);
            $sourceFile = db_one(
                "SELECT mf.*, m.library_id, l.root_path, l.mode FROM model_files mf JOIN models m ON m.id = mf.model_id JOIN libraries l ON l.id = m.library_id WHERE mf.id = :id AND mf.missing_at IS NULL AND m.missing_at IS NULL",
                ['id' => $sourceFileId]
            );
            if ($sourceFile === null || strtolower((string) $sourceFile['extension']) !== 'svg') {
                throw new InvalidArgumentException('Select a valid indexed SVG file.');
            }
            if (!in_array((string) $sourceFile['mode'], ['managed', 'imported'], true)) {
                throw new RuntimeException('SVG conversion is unavailable in a read-only library.');
            }
            $conversion = svg_create_conversion_preview($sourceFile, [
                'height' => $_POST['height'] ?? 3,
                'base_thickness' => $_POST['base_thickness'] ?? 0,
                'scale' => $_POST['scale'] ?? 1,
                'resolution' => $_POST['resolution'] ?? 96,
                'outline_only' => !empty($_POST['outline_only']),
                'wall_thickness' => $_POST['wall_thickness'] ?? 1.2,
                'units' => $_POST['units'] ?? 'svg',
                'center' => !empty($_POST['center']),
                'selected_elements' => (array) ($_POST['selected_elements'] ?? []),
            ], (int) $user['id']);
            audit('svg.conversion_preview_created', 'model_file', $sourceFileId, 'SVG to STL preview generated', [
                'token' => (string) $conversion['token'],
                'options' => $conversion['options'],
                'removed_features' => $conversion['removed_features'],
            ]);
            redirect_to('svg-convert', ['token' => (string) $conversion['token']]);
        }

        if ($action === 'save_svg_conversion') {
            $token = post_string('token');
            $conversion = svg_read_conversion($token, (int) $user['id'], (string) ($user['role'] ?? '') === 'owner');
            $sourceFile = db_one(
                "SELECT mf.*, m.library_id, l.root_path, l.mode FROM model_files mf JOIN models m ON m.id = mf.model_id JOIN libraries l ON l.id = m.library_id WHERE mf.id = :id AND mf.missing_at IS NULL AND m.missing_at IS NULL",
                ['id' => (int) $conversion['source_file_id']]
            );
            if ($sourceFile === null || !in_array((string) $sourceFile['mode'], ['managed', 'imported'], true)) {
                throw new RuntimeException('The source SVG or its writable library is no longer available.');
            }
            $outputFilename = sanitize_upload_filename(post_string('output_filename') !== '' ? post_string('output_filename') : (string) $conversion['suggested_filename']);
            if (strtolower((string) pathinfo($outputFilename, PATHINFO_EXTENSION)) !== 'stl') {
                $outputFilename = sanitize_upload_filename((string) pathinfo($outputFilename, PATHINFO_FILENAME) . '.stl');
            }
            $folderRelative = relative_parent_path((string) $sourceFile['relative_path']);
            $folderAbsolute = library_absolute_path($sourceFile, $folderRelative);
            if (!is_dir($folderAbsolute) || !is_writable($folderAbsolute)) {
                throw new RuntimeException('The destination folder is unavailable or read only.');
            }
            $conflictMode = post_string('conflict_mode');
            if (!in_array($conflictMode, ['replace', 'rename', 'cancel'], true)) $conflictMode = 'rename';
            $destination = $folderAbsolute . DIRECTORY_SEPARATOR . $outputFilename;
            if (file_exists($destination)) {
                if ($conflictMode === 'cancel') {
                    throw new RuntimeException('An STL with this filename already exists. Choose Replace or Keep both.');
                }
                if ($conflictMode === 'rename') {
                    $outputFilename = unique_destination_filename($folderAbsolute, $outputFilename);
                    $destination = $folderAbsolute . DIRECTORY_SEPARATOR . $outputFilename;
                }
            }
            $temporary = $folderAbsolute . DIRECTORY_SEPARATOR . '.printpilot-svg-' . bin2hex(random_bytes(8)) . '.stl';
            if (!copy((string) $conversion['stl_path'], $temporary)) {
                throw new RuntimeException('Unable to copy the generated STL into the destination folder.');
            }
            @chmod($temporary, 0660);
            if (file_exists($destination) && $conflictMode === 'replace' && !@unlink($destination)) {
                @unlink($temporary);
                throw new RuntimeException('The existing STL could not be replaced.');
            }
            if (!rename($temporary, $destination)) {
                @unlink($temporary);
                throw new RuntimeException('Unable to finalize the generated STL.');
            }
            $relativePath = normalize_library_relative_path(($folderRelative !== '' ? $folderRelative . '/' : '') . $outputFilename);
            try {
                $indexLibrary = library_by_id((int) $sourceFile['library_id'], true);
                $indexed = index_library_file_now($indexLibrary, $relativePath);
                db_execute(
                    'UPDATE model_files SET source_file_id = :source_file_id, conversion_metadata = CAST(:metadata AS jsonb), updated_at = NOW() WHERE id = :id',
                    [
                        'source_file_id' => (int) $sourceFile['id'],
                        'metadata' => json_encode([
                            'type' => 'svg_to_stl',
                            'source_filename' => (string) $sourceFile['filename'],
                            'source_sha256' => (string) ($sourceFile['sha256'] ?? ''),
                            'settings' => $conversion['options'],
                            'converted_at' => gmdate('c'),
                            'converter' => 'OpenSCAD',
                        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                        'id' => (int) $indexed['file_id'],
                    ]
                );
            } catch (Throwable $exception) {
                @unlink($destination);
                throw $exception;
            }
            start_library_scan_background((int) $sourceFile['library_id']);
            audit('svg.converted_to_stl', 'model_file', (int) $indexed['file_id'], 'SVG converted to STL', [
                'source_file_id' => (int) $sourceFile['id'],
                'relative_path' => $relativePath,
                'settings' => $conversion['options'],
                'conflict_mode' => $conflictMode,
            ]);
            svg_delete_conversion($token);
            flash('success', 'SVG converted to STL and indexed successfully.');
            redirect_to('file', ['id' => (int) $indexed['file_id']]);
        }

        if ($action === 'cancel_svg_conversion') {
            $token = post_string('token');
            $conversion = svg_read_conversion($token, (int) $user['id'], (string) ($user['role'] ?? '') === 'owner');
            $sourceFileId = (int) $conversion['source_file_id'];
            svg_delete_conversion($token);
            audit('svg.conversion_cancelled', 'model_file', $sourceFileId, 'SVG to STL conversion cancelled');
            redirect_to('file', ['id' => $sourceFileId]);
        }

        if ($action === 'preview_image_vectorization') {
            $sourceFileId = (int) ($_POST['file_id'] ?? 0);
            $sourceFile = db_one(
                "SELECT mf.*, m.library_id, l.root_path, l.mode FROM model_files mf JOIN models m ON m.id = mf.model_id JOIN libraries l ON l.id = m.library_id WHERE mf.id = :id AND mf.missing_at IS NULL AND m.missing_at IS NULL",
                ['id' => $sourceFileId]
            );
            if ($sourceFile === null || !in_array(strtolower((string) $sourceFile['extension']), image_vector_supported_extensions(), true)) {
                throw new InvalidArgumentException('Select a valid indexed PNG, JPG, JPEG, BMP, GIF, or WebP image.');
            }
            if (!in_array((string) $sourceFile['mode'], ['managed', 'imported'], true)) {
                throw new RuntimeException('Image to SVG conversion is unavailable in a read-only library.');
            }
            $conversion = image_vector_create_preview($sourceFile, [
                'mode' => $_POST['mode'] ?? 'silhouette',
                'threshold' => $_POST['threshold'] ?? 55,
                'smoothing' => $_POST['smoothing'] ?? 1,
                'noise_removal' => $_POST['noise_removal'] ?? 8,
                'corner_sharpness' => $_POST['corner_sharpness'] ?? 1.0,
                'path_simplification' => $_POST['path_simplification'] ?? 0.2,
                'remove_background' => !empty($_POST['remove_background']),
                'background_tolerance' => $_POST['background_tolerance'] ?? 12,
                'transparency' => $_POST['transparency'] ?? 'ignore',
                'color_count' => $_POST['color_count'] ?? 6,
                'grayscale_levels' => $_POST['grayscale_levels'] ?? 4,
                'max_dimension' => $_POST['max_dimension'] ?? 2048,
                'invert' => !empty($_POST['invert']),
            ], (int) $user['id']);
            audit('image.vector_preview_created', 'model_file', $sourceFileId, 'Image to SVG preview generated', [
                'token' => (string) $conversion['token'],
                'options' => $conversion['options'],
                'layers' => (int) $conversion['layer_count'],
            ]);
            redirect_to('image-vectorize', ['token' => (string) $conversion['token']]);
        }

        if ($action === 'save_image_vectorization') {
            $token = post_string('token');
            $conversion = image_vector_read_preview($token, (int) $user['id'], (string) ($user['role'] ?? '') === 'owner');
            $sourceFile = db_one(
                "SELECT mf.*, m.library_id, l.root_path, l.mode FROM model_files mf JOIN models m ON m.id = mf.model_id JOIN libraries l ON l.id = m.library_id WHERE mf.id = :id AND mf.missing_at IS NULL AND m.missing_at IS NULL",
                ['id' => (int) $conversion['source_file_id']]
            );
            if ($sourceFile === null || !in_array((string) $sourceFile['mode'], ['managed', 'imported'], true)) {
                throw new RuntimeException('The source image or its writable library is no longer available.');
            }
            $outputFilename = sanitize_upload_filename(post_string('output_filename') !== '' ? post_string('output_filename') : (string) $conversion['suggested_filename']);
            if (strtolower((string) pathinfo($outputFilename, PATHINFO_EXTENSION)) !== 'svg') {
                $outputFilename = sanitize_upload_filename((string) pathinfo($outputFilename, PATHINFO_FILENAME) . '.svg');
            }
            $folderRelative = relative_parent_path((string) $sourceFile['relative_path']);
            $folderAbsolute = library_absolute_path($sourceFile, $folderRelative);
            if (!is_dir($folderAbsolute) || !is_writable($folderAbsolute)) {
                throw new RuntimeException('The destination folder is unavailable or read only.');
            }
            $conflictMode = post_string('conflict_mode');
            if (!in_array($conflictMode, ['replace', 'rename', 'cancel'], true)) $conflictMode = 'rename';
            $destination = $folderAbsolute . DIRECTORY_SEPARATOR . $outputFilename;
            if (file_exists($destination)) {
                if ($conflictMode === 'cancel') {
                    throw new RuntimeException('An SVG with this filename already exists. Choose Replace or Keep both.');
                }
                if ($conflictMode === 'rename') {
                    $outputFilename = unique_destination_filename($folderAbsolute, $outputFilename);
                    $destination = $folderAbsolute . DIRECTORY_SEPARATOR . $outputFilename;
                }
            }
            $temporary = $folderAbsolute . DIRECTORY_SEPARATOR . '.printpilot-vector-' . bin2hex(random_bytes(8)) . '.svg';
            if (!copy((string) $conversion['svg_path'], $temporary)) {
                throw new RuntimeException('Unable to copy the generated SVG into the destination folder.');
            }
            @chmod($temporary, 0660);
            if (file_exists($destination) && $conflictMode === 'replace' && !@unlink($destination)) {
                @unlink($temporary);
                throw new RuntimeException('The existing SVG could not be replaced.');
            }
            if (!rename($temporary, $destination)) {
                @unlink($temporary);
                throw new RuntimeException('Unable to finalize the generated SVG.');
            }
            $relativePath = normalize_library_relative_path(($folderRelative !== '' ? $folderRelative . '/' : '') . $outputFilename);
            try {
                $indexLibrary = library_by_id((int) $sourceFile['library_id'], true);
                $indexed = index_library_file_now($indexLibrary, $relativePath);
                db_execute(
                    'UPDATE model_files SET source_file_id = :source_file_id, conversion_metadata = CAST(:metadata AS jsonb), updated_at = NOW() WHERE id = :id',
                    [
                        'source_file_id' => (int) $sourceFile['id'],
                        'metadata' => json_encode([
                            'type' => 'image_to_svg',
                            'source_filename' => (string) $sourceFile['filename'],
                            'source_sha256' => (string) ($sourceFile['sha256'] ?? ''),
                            'settings' => $conversion['options'],
                            'layer_count' => (int) $conversion['layer_count'],
                            'converted_at' => gmdate('c'),
                            'converter' => 'ImageMagick and Potrace',
                        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                        'id' => (int) $indexed['file_id'],
                    ]
                );
            } catch (Throwable $exception) {
                @unlink($destination);
                throw $exception;
            }
            start_library_scan_background((int) $sourceFile['library_id']);
            audit('image.converted_to_svg', 'model_file', (int) $indexed['file_id'], 'Image converted to SVG', [
                'source_file_id' => (int) $sourceFile['id'],
                'relative_path' => $relativePath,
                'settings' => $conversion['options'],
                'layers' => (int) $conversion['layer_count'],
                'conflict_mode' => $conflictMode,
            ]);
            image_vector_delete_preview($token);
            flash('success', 'Image converted to SVG and indexed successfully.');
            redirect_to('file', ['id' => (int) $indexed['file_id']]);
        }

        if ($action === 'cancel_image_vectorization') {
            $token = post_string('token');
            $conversion = image_vector_read_preview($token, (int) $user['id'], (string) ($user['role'] ?? '') === 'owner');
            $sourceFileId = (int) $conversion['source_file_id'];
            image_vector_delete_preview($token);
            audit('image.vectorization_cancelled', 'model_file', $sourceFileId, 'Image to SVG conversion cancelled');
            redirect_to('file', ['id' => $sourceFileId]);
        }

        if ($action === 'upload_files') {
            $libraryId = (int) ($_POST['library_id'] ?? 0);
            $library = db_one("SELECT * FROM libraries WHERE id = :id AND mode IN ('managed', 'imported')", ['id' => $libraryId]);
            if ($library === null) throw new InvalidArgumentException('Choose a writable managed or imported library.');
            if (!isset($_FILES['model_files']) || !is_array($_FILES['model_files']['name'] ?? null)) {
                throw new InvalidArgumentException('Select or drop at least one file.');
            }
            $categoryPath = normalize_library_relative_path(post_string('category_path'));
            if ($categoryPath !== '' && category_by_path($libraryId, $categoryPath) === null) {
                throw new InvalidArgumentException('The selected folder was not found in this library.');
            }
            $baseDirectory = library_absolute_path($library, $categoryPath);
            if (!is_dir($baseDirectory) || !is_writable($baseDirectory)) throw new RuntimeException('The selected folder is not writable.');
            if ($categoryPath !== '') {
                @file_put_contents($baseDirectory . DIRECTORY_SEPARATOR . '.printpilot-category', "PrintPilot category\n", LOCK_EX);
                @chmod($baseDirectory . DIRECTORY_SEPARATOR . '.printpilot-category', 0660);
            }

            $maxFileBytes = effective_model_upload_limit_mb() * 1024 * 1024;
            $maxBatchBytes = effective_upload_batch_limit_bytes();
            $batchId = uuid_v4();
            $uploadCount = count((array) ($_FILES['model_files']['name'] ?? []));
            if ($uploadCount > effective_max_file_uploads()) {
                throw new RuntimeException('The selection contains more files than the server limit of ' . effective_max_file_uploads() . '. Upload the folder in smaller groups or increase Upload Limits in Settings.');
            }
            $uploadSizes = array_map('intval', (array) ($_FILES['model_files']['size'] ?? []));
            $totalUploadBytes = array_sum($uploadSizes);
            if ($totalUploadBytes <= 0) throw new RuntimeException('The upload is empty.');
            if ($totalUploadBytes > $maxBatchBytes) {
                throw new RuntimeException('The combined upload batch is ' . human_bytes($totalUploadBytes) . ', which exceeds the effective request limit of ' . human_bytes($maxBatchBytes) . '. Upload fewer files at once or increase post_max_size under Settings → Models & Uploads.');
            }
            foreach ($uploadSizes as $index => $sizeBytes) {
                if ($sizeBytes > $maxFileBytes) {
                    $name = (string) (($_FILES['model_files']['name'] ?? [])[$index] ?? 'A selected file');
                    throw new RuntimeException($name . ' exceeds the effective per-file limit of ' . human_bytes($maxFileBytes) . '.');
                }
            }

            $uploadPaths = $_POST['upload_paths'] ?? [];
            if (!is_array($uploadPaths)) $uploadPaths = [];
            $conflictMode = post_string('conflict_mode') ?: 'prompt';
            if (!in_array($conflictMode, ['prompt', 'replace', 'rename', 'skip'], true)) $conflictMode = 'prompt';
            $plans = [];
            $conflicts = [];
            $failures = [];
            $seenDestinations = [];

            foreach ((array) $_FILES['model_files']['name'] as $index => $originalName) {
                try {
                    $error = (int) ($_FILES['model_files']['error'][$index] ?? UPLOAD_ERR_NO_FILE);
                    if ($error !== UPLOAD_ERR_OK) throw new RuntimeException(upload_error_message($error, (string) $originalName));
                    $relativeUploadPath = safe_upload_relative_path((string) ($uploadPaths[$index] ?? ''), (string) $originalName);
                    $parts = explode('/', $relativeUploadPath);
                    $safeParts = [];
                    foreach ($parts as $partIndex => $part) {
                        $safeParts[] = $partIndex === count($parts) - 1 ? sanitize_upload_filename($part) : category_folder_name($part);
                    }
                    $relativeUploadPath = implode('/', $safeParts);
                    $extension = mb_strtolower(pathinfo($relativeUploadPath, PATHINFO_EXTENSION));
                    if (!in_array($extension, allowed_model_extensions(), true)) {
                        throw new InvalidArgumentException('Unsupported file type: ' . basename($relativeUploadPath));
                    }
                    $parentRelative = str_replace('\\', '/', dirname($relativeUploadPath));
                    $safeName = basename($relativeUploadPath);
                    $physicalRelative = normalize_library_relative_path(($categoryPath === '' ? '' : $categoryPath . '/') . ($parentRelative === '.' ? '' : $parentRelative . '/') . $safeName);
                    $destinationDirectory = $baseDirectory . ($parentRelative === '.' ? '' : DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $parentRelative));
                    $destination = $destinationDirectory . DIRECTORY_SEPARATOR . $safeName;
                    $plan = [
                        'index' => $index,
                        'original_name' => (string) $originalName,
                        'safe_name' => $safeName,
                        'parent_relative' => $parentRelative,
                        'physical_relative' => $physicalRelative,
                        'destination_directory' => $destinationDirectory,
                        'destination' => $destination,
                        'temporary' => (string) ($_FILES['model_files']['tmp_name'][$index] ?? ''),
                    ];
                    $plans[] = $plan;
                    $destinationKey = mb_strtolower($physicalRelative);
                    if (file_exists($destination) || isset($seenDestinations[$destinationKey])) {
                        $conflicts[] = ['index' => $index, 'name' => $safeName, 'path' => $physicalRelative];
                    }
                    $seenDestinations[$destinationKey] = true;
                } catch (Throwable $exception) {
                    $failures[] = ['index' => $index, 'name' => (string) $originalName, 'message' => $exception->getMessage()];
                }
            }

            if ($conflicts !== [] && $conflictMode === 'prompt' && wants_json_response()) {
                json_response([
                    'status' => 'conflict',
                    'code' => 'upload_conflict',
                    'message' => count($conflicts) . ' file conflict' . (count($conflicts) === 1 ? '' : 's') . ' found.',
                    'conflicts' => $conflicts,
                    'failures' => $failures,
                ], 409);
            }
            if ($conflicts !== [] && $conflictMode === 'prompt') {
                throw new RuntimeException('One or more destination files already exist.');
            }

            $uploadedPaths = [];
            $uploadedNames = [];
            $results = [];
            $skipped = 0;
            foreach ($plans as $plan) {
                try {
                    $destinationDirectory = (string) $plan['destination_directory'];
                    if (!is_dir($destinationDirectory) && !mkdir($destinationDirectory, 0770, true) && !is_dir($destinationDirectory)) {
                        throw new RuntimeException('Unable to create the dropped folder structure.');
                    }
                    $destination = (string) $plan['destination'];
                    $safeName = (string) $plan['safe_name'];
                    $physicalRelative = (string) $plan['physical_relative'];
                    if (file_exists($destination)) {
                        if ($conflictMode === 'prompt') {
                            throw new RuntimeException('A destination file appeared while the upload was being processed. Retry the upload.');
                        }
                        if ($conflictMode === 'skip') {
                            $skipped++;
                            $results[] = ['index' => $plan['index'], 'name' => $safeName, 'status' => 'skipped', 'message' => 'Skipped because a file with the same name exists.'];
                            continue;
                        }
                        if ($conflictMode === 'rename') {
                            $safeName = unique_destination_filename($destinationDirectory, $safeName);
                            $destination = $destinationDirectory . DIRECTORY_SEPARATOR . $safeName;
                            $physicalRelative = normalize_library_relative_path(($categoryPath === '' ? '' : $categoryPath . '/') . ($plan['parent_relative'] === '.' ? '' : $plan['parent_relative'] . '/') . $safeName);
                        } elseif ($conflictMode === 'replace') {
                            if (is_dir($destination)) throw new RuntimeException('A folder with the same name already exists.');
                            $existing = db_one(
                                'SELECT mf.id, mf.model_id, m.relative_path AS model_path FROM model_files mf JOIN models m ON m.id = mf.model_id WHERE m.library_id = :library_id AND mf.relative_path = :path AND mf.missing_at IS NULL AND m.missing_at IS NULL',
                                ['library_id' => $libraryId, 'path' => $physicalRelative]
                            );
                            if ($existing !== null) {
                                $existingModelId = (int) $existing['model_id'];
                                trash_model_file((int) $existing['id'], (int) $user['id']);
                                if (str_starts_with((string) $existing['model_path'], '@file/')) {
                                    db_execute('DELETE FROM models WHERE id = :id AND NOT EXISTS (SELECT 1 FROM model_files WHERE model_id = :id AND missing_at IS NULL)', ['id' => $existingModelId]);
                                }
                            } elseif (!unlink($destination)) {
                                throw new RuntimeException('Unable to replace the existing file.');
                            }
                        }
                    }
                    $temporary = (string) $plan['temporary'];
                    if (!is_uploaded_file($temporary) || !move_uploaded_file($temporary, $destination)) {
                        throw new RuntimeException('Unable to store ' . $safeName . '.');
                    }
                    @chmod($destination, 0660);
                    clearstatcache(true, $destination);
                    if (!is_file($destination)) {
                        throw new RuntimeException('The uploaded file could not be verified at its final destination.');
                    }
                    $storedSize = filesize($destination);
                    if ($storedSize === false) {
                        throw new RuntimeException('The uploaded file size could not be verified.');
                    }
                    $receipt = db_one(
                        <<<'SQL'
INSERT INTO upload_receipts (
    batch_id, library_id, user_id, original_filename, stored_filename, relative_path,
    size_bytes, status
) VALUES (
    :batch_id, :library_id, :user_id, :original_filename, :stored_filename, :relative_path,
    :size_bytes, 'stored'
) RETURNING id
SQL,
                        [
                            'batch_id' => $batchId,
                            'library_id' => $libraryId,
                            'user_id' => (int) $user['id'],
                            'original_filename' => (string) $plan['original_name'],
                            'stored_filename' => $safeName,
                            'relative_path' => $physicalRelative,
                            'size_bytes' => (int) $storedSize,
                        ]
                    );
                    $uploadedPaths[] = $physicalRelative;
                    $uploadedNames[] = $safeName;
                    $results[] = [
                        'index' => $plan['index'],
                        'name' => $safeName,
                        'path' => $physicalRelative,
                        'status' => 'stored',
                        'receipt_id' => (int) ($receipt['id'] ?? 0),
                    ];
                } catch (Throwable $exception) {
                    $failures[] = ['index' => $plan['index'], 'name' => (string) $plan['original_name'], 'message' => $exception->getMessage()];
                    $results[] = ['index' => $plan['index'], 'name' => (string) $plan['original_name'], 'status' => 'failed', 'message' => $exception->getMessage()];
                }
            }

            if ($uploadedPaths === [] && $skipped === 0) {
                $message = $failures[0]['message'] ?? 'No files were uploaded.';
                if (wants_json_response()) json_response(['status' => 'error', 'message' => $message, 'results' => $results, 'failures' => $failures], 422);
                throw new RuntimeException($message);
            }

            $pendingPaths = [];
            $indexedCount = 0;
            if ($uploadedPaths !== []) {
                foreach ($results as &$result) {
                    if (($result['status'] ?? '') !== 'stored' || empty($result['path'])) continue;
                    $receiptId = (int) ($result['receipt_id'] ?? 0);
                    try {
                        $indexedFile = index_library_file_now($library, (string) $result['path']);
                        $result['status'] = 'uploaded';
                        $result['file_id'] = (int) $indexedFile['file_id'];
                        $result['index_status'] = 'indexed';
                        $indexedCount++;
                        if ($receiptId > 0) {
                            db_execute(
                                "UPDATE upload_receipts SET status = 'indexed', model_file_id = :file_id, sha256 = :sha256, indexed_at = NOW(), updated_at = NOW(), error_message = NULL WHERE id = :id",
                                ['file_id' => (int) $indexedFile['file_id'], 'sha256' => (string) $indexedFile['sha256'], 'id' => $receiptId]
                            );
                        }
                    } catch (Throwable $indexException) {
                        $result['status'] = 'uploaded';
                        $result['index_status'] = 'pending';
                        $result['message'] = 'Stored successfully. Indexing will retry automatically.';
                        $pendingPaths[] = (string) $result['path'];
                        if ($receiptId > 0) {
                            db_execute(
                                "UPDATE upload_receipts SET status = 'pending', error_message = :error, updated_at = NOW() WHERE id = :id",
                                ['error' => substr($indexException->getMessage(), 0, 2000), 'id' => $receiptId]
                            );
                        }
                        log_message('warning', 'Uploaded file is pending indexing', [
                            'library_id' => $libraryId,
                            'path' => (string) $result['path'],
                            'error' => $indexException->getMessage(),
                        ]);
                    }
                }
                unset($result);
                queue_library_scan($libraryId);
                start_library_scan_background($libraryId);
            }
            $indexed = $uploadedPaths !== [] && $pendingPaths === [];
            audit('file.uploaded', 'library', $libraryId, 'Files uploaded directly through File Manager', [
                'category' => $categoryPath,
                'files' => count($uploadedPaths),
                'skipped' => $skipped,
                'failed' => count($failures),
                'paths' => $uploadedPaths,
            ]);
            $messageParts = [];
            if ($uploadedPaths !== []) $messageParts[] = 'Uploaded ' . count($uploadedPaths) . ' file' . (count($uploadedPaths) === 1 ? '' : 's');
            if ($skipped > 0) $messageParts[] = 'skipped ' . $skipped;
            if ($failures !== []) $messageParts[] = count($failures) . ' failed';
            $message = ucfirst(implode(', ', $messageParts)) . '.';
            if (wants_json_response()) {
                json_response([
                    'status' => 'ok',
                    'message' => $message,
                    'indexed' => $indexed,
                    'indexed_count' => $indexedCount,
                    'pending_paths' => $pendingPaths,
                    'uploaded_paths' => $uploadedPaths,
                    'uploaded_names' => $uploadedNames,
                    'results' => $results,
                    'failures' => $failures,
                    'skipped' => $skipped,
                    'redirect' => '?' . http_build_query(array_merge(['page' => 'browser'], browser_redirect_params($libraryId, $categoryPath))),
                ]);
            }
            flash($failures === [] ? 'success' : 'warning', $message);
            redirect_to('browser', browser_redirect_params($libraryId, $categoryPath));
        }

        if ($action === 'upload_model') {
            $libraryId = (int) ($_POST['library_id'] ?? 0);
            $library = db_one("SELECT * FROM libraries WHERE id = :id AND mode IN ('managed', 'imported')", ['id' => $libraryId]);
            if ($library === null) {
                throw new InvalidArgumentException('Choose a writable managed or imported library.');
            }
            $modelName = post_string('model_name');
            if ($modelName === '') {
                throw new InvalidArgumentException('Enter a model name.');
            }
            if (!isset($_FILES['model_files']) || !is_array($_FILES['model_files']['name'] ?? null)) {
                throw new InvalidArgumentException('Select or drop at least one model file.');
            }
            $categoryPath = normalize_library_relative_path(post_string('category_path'));
            if ($categoryPath !== '' && category_by_path($libraryId, $categoryPath) === null) {
                throw new InvalidArgumentException('The selected category was not found in this library.');
            }
            $folderName = sanitize_folder_name($modelName);
            $parentDirectory = library_absolute_path($library, $categoryPath);
            if (!is_dir($parentDirectory) || !is_writable($parentDirectory)) {
                throw new RuntimeException('The selected category is not writable.');
            }
            $conflictMode = post_string('conflict_mode');
            if (!in_array($conflictMode, ['rename', 'cancel'], true)) {
                $conflictMode = 'rename';
            }
            $target = $parentDirectory . DIRECTORY_SEPARATOR . $folderName;
            $renamedForConflict = false;
            if (file_exists($target)) {
                if ($conflictMode === 'cancel') {
                    throw new RuntimeException('A model folder with that name already exists.');
                }
                $renamedForConflict = true;
                $counter = 2;
                $baseTarget = $target;
                while (file_exists($target)) {
                    $target = $baseTarget . ' (' . $counter . ')';
                    $counter++;
                }
            }
            if (!mkdir($target, 0770, true) && !is_dir($target)) {
                throw new RuntimeException('Unable to create the model directory.');
            }

            $maxFileBytes = effective_model_upload_limit_mb() * 1024 * 1024;
            $maxBatchBytes = effective_upload_batch_limit_bytes();
            $batchId = uuid_v4();
            $uploadCount = count((array) ($_FILES['model_files']['name'] ?? []));
            if ($uploadCount > effective_max_file_uploads()) {
                throw new RuntimeException('The model contains more files than the server limit of ' . effective_max_file_uploads() . '. Upload the folder in smaller groups or increase Upload Limits in Settings.');
            }
            $totalUploadBytes = array_sum(array_map('intval', (array) ($_FILES['model_files']['size'] ?? [])));
            if ($totalUploadBytes <= 0 || $totalUploadBytes > $maxBytes) {
                throw new RuntimeException('The combined model upload is empty or exceeds the effective upload limit of ' . effective_model_upload_limit_mb() . ' MB.');
            }
            $uploaded = 0;
            $extracted = 0;
            $zipSkipped = 0;
            $uploadPaths = $_POST['upload_paths'] ?? [];
            if (!is_array($uploadPaths)) {
                $uploadPaths = [];
            }
            $normalizedUploadPaths = [];
            foreach ($_FILES['model_files']['name'] as $index => $originalName) {
                $candidatePath = safe_upload_relative_path((string) ($uploadPaths[$index] ?? ''), (string) $originalName);
                $candidateParts = explode('/', $candidatePath);
                $safeCandidateParts = [];
                foreach ($candidateParts as $partIndex => $candidatePart) {
                    $safeCandidateParts[] = $partIndex === count($candidateParts) - 1 ? sanitize_upload_filename($candidatePart) : category_folder_name($candidatePart);
                }
                $normalizedUploadPaths[$index] = implode('/', $safeCandidateParts);
            }
            $commonTopFolder = null;
            foreach ($normalizedUploadPaths as $relativePath) {
                if (!str_contains($relativePath, '/')) {
                    $commonTopFolder = null;
                    break;
                }
                $topFolder = explode('/', $relativePath, 2)[0];
                if ($commonTopFolder === null) {
                    $commonTopFolder = $topFolder;
                } elseif ($commonTopFolder !== $topFolder) {
                    $commonTopFolder = null;
                    break;
                }
            }
            if ($commonTopFolder !== null) {
                foreach ($normalizedUploadPaths as $index => $relativePath) {
                    $normalizedUploadPaths[$index] = substr($relativePath, strlen($commonTopFolder) + 1);
                }
            }
            try {
                foreach ($_FILES['model_files']['name'] as $index => $originalName) {
                    $error = (int) ($_FILES['model_files']['error'][$index] ?? UPLOAD_ERR_NO_FILE);
                    if ($error === UPLOAD_ERR_NO_FILE) {
                        continue;
                    }
                    if ($error !== UPLOAD_ERR_OK) {
                        throw new RuntimeException(upload_error_message($error, (string) $originalName));
                    }
                    $size = (int) ($_FILES['model_files']['size'][$index] ?? 0);
                    if ($size <= 0 || $size > $maxBytes) {
                        throw new RuntimeException('An uploaded file was empty or exceeded the configured size limit.');
                    }
                    $relativeUploadPath = (string) ($normalizedUploadPaths[$index] ?? basename((string) $originalName));
                    $safeName = basename($relativeUploadPath);
                    $extension = mb_strtolower(pathinfo($safeName, PATHINFO_EXTENSION));
                    if (!in_array($extension, allowed_model_extensions(), true)) {
                        throw new RuntimeException("Unsupported file type: {$extension}");
                    }
                    $destination = $target . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativeUploadPath);
                    $destinationDirectory = dirname($destination);
                    if (!is_dir($destinationDirectory) && !mkdir($destinationDirectory, 0770, true) && !is_dir($destinationDirectory)) {
                        throw new RuntimeException("Unable to create the upload folder for {$safeName}");
                    }
                    if (file_exists($destination)) {
                        $destination = $destinationDirectory . DIRECTORY_SEPARATOR . unique_destination_filename($destinationDirectory, $safeName);
                    }
                    $temporary = (string) ($_FILES['model_files']['tmp_name'][$index] ?? '');
                    if (!is_uploaded_file($temporary) || !move_uploaded_file($temporary, $destination)) {
                        throw new RuntimeException("Unable to store {$safeName}");
                    }
                    @chmod($destination, 0660);
                    $uploaded++;
                    if ($extension === 'zip') {
                        $zipResult = extract_model_zip($destination, $destinationDirectory, $maxBytes, min(4 * 1024 * 1024 * 1024, $maxBytes * 4));
                        $extracted += (int) $zipResult['files'];
                        $zipSkipped += (int) $zipResult['skipped'];
                    }
                }
            } catch (Throwable $exception) {
                if (is_dir($target)) {
                    try { remove_path_recursive($target); } catch (Throwable $cleanupException) { log_message('warning', 'Unable to clean up an incomplete model upload.', ['path' => $target, 'error' => $cleanupException->getMessage()]); }
                }
                throw $exception;
            }
            if ($uploaded === 0) {
                @rmdir($target);
                throw new InvalidArgumentException('No files were uploaded.');
            }
            queue_library_scan($libraryId);
            start_library_scan_background($libraryId);
            $uploadedRelativePath = normalize_library_relative_path(($categoryPath === '' ? '' : $categoryPath . '/') . basename($target));
            $indexed = wants_json_response() ? wait_for_uploaded_model_index($libraryId, $uploadedRelativePath, 5000) : false;
            audit('model.uploaded', 'library', $libraryId, 'New model files uploaded', ['folder' => basename($target), 'category' => $categoryPath, 'files' => $uploaded, 'zip_extracted_files' => $extracted, 'zip_skipped_entries' => $zipSkipped, 'indexed_before_response' => $indexed]);
            $message = "Uploaded {$uploaded} file(s)" . ($extracted > 0 ? " and extracted {$extracted} ZIP file(s)" : '') . ($renamedForConflict ? ' into ' . basename($target) . ' because the original folder name already existed' : '') . '. Indexing and preview generation started.';
            if (wants_json_response()) {
                json_response([
                    'status' => 'ok',
                    'message' => $message,
                    'indexed' => $indexed,
                    'indexed_count' => $indexedCount,
                    'pending_paths' => $pendingPaths,
                    'uploaded_relative_path' => $uploadedRelativePath,
                    'redirect' => post_string('return_page') === 'browser'
                        ? '?' . http_build_query(array_merge(['page' => 'browser'], browser_redirect_params($libraryId, $categoryPath)))
                        : '?page=models',
                ]);
            }
            flash('success', $message);
            if (post_string('return_page') === 'browser') {
                redirect_to('browser', browser_redirect_params($libraryId, $categoryPath));
            }
            redirect_to('models');
        }

        if ($action === 'queue_preview_rebuild') {
            require_permission($user, 'manage_settings');
            $mode = post_string('preview_mode');
            if (!in_array($mode, ['all', 'missing', 'failed'], true)) throw new InvalidArgumentException('Invalid preview rebuild mode.');
            $job = setting_value('previews.rebuild_job', []);
            if (in_array($job['status'] ?? '', ['queued', 'running'], true)) {
                flash('warning', 'A preview rebuild is already queued or running.');
            } else {
                save_setting('previews.rebuild_job', ['status' => 'queued', 'mode' => $mode, 'requested_at' => gmdate('c')]);
                flash('success', 'Thumbnail rebuild queued. The server scanner will process it.');
            }
            redirect_to('settings', ['tab' => 'viewer-previews']);
        }

        if ($action === 'regenerate_preview') {
            $modelId = (int) ($_POST['model_id'] ?? 0);
            $model = db_one('SELECT id FROM models WHERE id = :id', ['id' => $modelId]);
            if ($model === null) {
                throw new InvalidArgumentException('Model not found.');
            }
            $result = generate_mesh_preview($modelId, true);
            audit('model.preview_regenerated', 'model', $modelId, 'Generated model preview refreshed', ['status' => $result['status']]);
            flash('success', 'The model preview was regenerated.');
            redirect_to('model', ['id' => $modelId]);
        }

        if ($action === 'github_save_access') {
            require_permission($user, 'manage_packages');
            $token = trim(post_string('github_token'));
            if (post_string('remove_github_token') === '1') {
                save_setting('updates.github_token', '');
            } elseif ($token !== '') {
                if (strlen($token) > 255 || !preg_match('/^[A-Za-z0-9_]+$/D', $token)) throw new InvalidArgumentException('Enter a valid GitHub access token.');
                save_setting('updates.github_token', encrypt_mfa_secret($token));
            }
            save_setting('updates.github_release', null);
            flash('success', 'GitHub access saved. Check for updates to test the connection.');
            redirect_to('packages');
        }
        if ($action === 'github_check_update') {
            require_permission($user, 'manage_packages');
            save_setting('updates.github_release', null);
            $release = github_check_update();
            save_setting('updates.github_release', $release);
            flash('success', $release['available'] ? 'A new PrintPilot update is available.' : 'PrintPilot is up to date.');
            redirect_to('packages');
        }
        if ($action === 'github_download_update') {
            require_permission($user, 'manage_packages');
            $id = github_download_update($user, post_string('release_version'));
            audit('package.github_downloaded', 'package_upload', null, 'GitHub update downloaded and queued for validation', ['package_id' => $id]);
            flash('success', 'Update downloaded. When validation finishes, choose Install package below.');
            redirect_to('packages', ['watch' => $id]);
        }

        if ($action === 'upload_package') {
            require_permission($user, 'manage_packages');
            if (!isset($_FILES['package_file']) || !is_array($_FILES['package_file'])) {
                throw new InvalidArgumentException('Choose a PrintPilot .tar.gz package.');
            }
            $upload = $_FILES['package_file'];
            if ((int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                throw new RuntimeException(upload_error_message((int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE), (string) ($upload['name'] ?? 'PrintPilot package')));
            }
            $originalName = basename(str_replace('\\', '/', (string) ($upload['name'] ?? 'package.tar.gz')));
            if (!preg_match('/\.tar\.gz$/i', $originalName)) {
                throw new InvalidArgumentException('PrintPilot packages must use the .tar.gz extension.');
            }
            $size = (int) ($upload['size'] ?? 0);
            $maxPackageBytes = effective_package_upload_limit_mb() * 1024 * 1024;
            if ($size <= 0 || $size > $maxPackageBytes) {
                throw new RuntimeException('The package is empty or exceeds the effective package upload limit of ' . effective_package_upload_limit_mb() . ' MB.');
            }
            $id = uuid_v4();
            $incomingDir = app_data_dir() . '/packages/incoming';
            if (!is_dir($incomingDir) && !mkdir($incomingDir, 0770, true) && !is_dir($incomingDir)) {
                throw new RuntimeException('Unable to create the package upload directory.');
            }
            $path = $incomingDir . '/' . $id . '.tar.gz';
            $temporary = (string) ($upload['tmp_name'] ?? '');
            if (!is_uploaded_file($temporary) || !move_uploaded_file($temporary, $path)) {
                throw new RuntimeException('Unable to store the uploaded package.');
            }
            chmod($path, 0660);
            db_execute(
                'INSERT INTO package_uploads (id, original_name, stored_path, size_bytes, sha256, uploaded_by) VALUES (:id, :name, :path, :size, :sha, :user_id)',
                ['id' => $id, 'name' => $originalName, 'path' => $path, 'size' => $size, 'sha' => hash_file('sha256', $path), 'user_id' => (int) $user['id']]
            );
            queue_package_manager_request('validate', $id);
            audit('package.uploaded', 'package_upload', null, 'PrintPilot package uploaded and queued for validation', ['package_id' => $id, 'name' => $originalName]);
            $redirect = '?page=packages&watch=' . rawurlencode($id);
            if (wants_json_response()) {
                json_response(['status' => 'ok', 'message' => 'Package uploaded. Validation is running in the background.', 'package_id' => $id, 'redirect' => $redirect]);
            }
            flash('success', 'Package uploaded. Validation is running in the background.');
            redirect_to('packages', ['watch' => $id]);
        }

        if ($action === 'install_package') {
            require_permission($user, 'manage_packages');
            $id = post_string('package_id');
            if (!preg_match('/^[0-9a-f-]{36}$/i', $id)) {
                throw new InvalidArgumentException('Invalid package identifier.');
            }
            $package = db_one("SELECT id, package_version FROM package_uploads WHERE id = :id AND status = 'validated'", ['id' => $id]);
            if ($package === null) {
                throw new RuntimeException('The package is not ready to install.');
            }
            queue_package_manager_request('queue-install', $id);
            db_execute("UPDATE package_uploads SET status = 'queued', error_message = NULL, updated_at = NOW() WHERE id = :id", ['id' => $id]);
            audit('package.install_queued', 'package_upload', null, 'Package installation queued', ['package_id' => $id, 'version' => $package['package_version']]);
            flash('success', 'Package installation has started. This page will remain available unless Apache reloads during the upgrade.');
            redirect_to('packages', ['watch' => $id]);
        }

        if ($action === 'rollback_release') {
            require_permission($user, 'manage_packages');
            $version = post_string('release_version');
            if (!preg_match('/^[0-9]+\.[0-9]+\.[0-9]+([.+-][A-Za-z0-9.-]+)?$/', $version)) {
                throw new InvalidArgumentException('Invalid release version.');
            }
            queue_package_manager_request('queue-rollback', $version);
            audit('package.rollback_queued', 'release', null, 'Application rollback queued', ['version' => $version]);
            flash('success', "Rollback to {$version} has started.");
            redirect_to('packages');
        }

        if ($action === 'add_printer') {
            $name = post_string('name');
            if ($name === '') {
                throw new InvalidArgumentException('Printer name is required.');
            }
            $row = db_one('INSERT INTO printers (name, manufacturer, model) VALUES (:name, NULLIF(:manufacturer, \'\'), NULLIF(:model, \'\')) RETURNING id', [
                'name' => $name,
                'manufacturer' => post_string('manufacturer'),
                'model' => post_string('model'),
            ]);
            audit('printer.created', 'printer', (int) $row['id'], 'Printer added');
            flash('success', 'Printer added.');
            redirect_to('settings', ['tab' => 'printers']);
        }

        if ($action === 'add_spool') {
            $name = post_string('name');
            if ($name === '') {
                throw new InvalidArgumentException('Spool name is required.');
            }
            $weights = resolve_filament_weight_inputs(
                post_string('initial_weight_g'),
                post_string('initial_total_weight_g'),
                post_string('remaining_weight_g'),
                post_string('spool_weight_g'),
                post_string('measured_total_weight_g'),
                true
            );
            $requestedToken = strtolower(post_string('tag_token'));
            if ($requestedToken !== '' && !valid_uuid_token($requestedToken)) {
                throw new InvalidArgumentException('The scanned tag does not contain a valid PrintPilot spool token.');
            }
            if ($requestedToken !== '' && db_one('SELECT id FROM filament_spools WHERE tag_token = :token', ['token' => $requestedToken]) !== null) {
                throw new RuntimeException('That tag is already assigned to another spool.');
            }
            $row = db_one(
                "INSERT INTO filament_spools (name, manufacturer, material, colour, initial_weight_g, initial_total_weight_g, remaining_weight_g, spool_weight_g, measured_total_weight_g, diameter_mm, purchase_cost, currency, purchased_from, purchase_date, storage_location, notes, tag_token) VALUES (:name, NULLIF(:manufacturer, ''), NULLIF(:material, ''), NULLIF(:colour, ''), NULLIF(:initial, '')::numeric, NULLIF(:initial_total, '')::numeric, NULLIF(:remaining, '')::numeric, NULLIF(:spool_weight, '')::numeric, NULLIF(:measured_total, '')::numeric, COALESCE(NULLIF(:diameter, '')::numeric, 1.75), NULLIF(:cost, '')::numeric, :currency, NULLIF(:purchased_from, ''), NULLIF(:purchase_date, '')::date, NULLIF(:location, ''), NULLIF(:notes, ''), COALESCE(NULLIF(:tag_token, '')::uuid, gen_random_uuid())) RETURNING id, tag_token",
                [
                    'name' => $name,
                    'manufacturer' => post_string('manufacturer'),
                    'material' => post_string('material'),
                    'colour' => post_string('colour'),
                    'initial' => $weights['initial'],
                    'initial_total' => $weights['initial_total'],
                    'remaining' => $weights['remaining'],
                    'spool_weight' => $weights['empty_spool'],
                    'measured_total' => $weights['measured_total'],
                    'diameter' => post_string('diameter_mm'),
                    'cost' => post_string('purchase_cost'),
                    'currency' => strtoupper(post_string('currency') ?: 'CAD'),
                    'purchased_from' => post_string('purchased_from'),
                    'purchase_date' => post_string('purchase_date'),
                    'location' => post_string('storage_location'),
                    'notes' => post_string('notes'),
                    'tag_token' => $requestedToken,
                ]
            );
            $spoolId = (int) $row['id'];
            if ($requestedToken !== '') {
                db_execute("INSERT INTO filament_spool_tags (spool_id, tag_kind, status) VALUES (:spool_id, 'nfc', 'active') ON CONFLICT (spool_id, tag_kind) DO UPDATE SET status = 'active', updated_at = NOW()", ['spool_id' => $spoolId]);
            }
            audit('spool.created', 'filament_spool', $spoolId, 'Filament spool added', ['tag_token' => (string) $row['tag_token'], 'weights' => $weights]);
            flash('success', 'Filament spool added.');
            $params = ['id' => $spoolId];
            if (post_string('post_create') === 'write_nfc') $params['write_nfc'] = 1;
            redirect_to('spool', $params);
        }

        if ($action === 'update_spool') {
            $spoolId = (int) ($_POST['spool_id'] ?? 0);
            $spool = db_one('SELECT id FROM filament_spools WHERE id = :id AND active = TRUE', ['id' => $spoolId]);
            if ($spool === null) throw new InvalidArgumentException('Filament spool not found.');
            $name = post_string('name');
            if ($name === '') throw new InvalidArgumentException('Spool name is required.');
            $weights = resolve_filament_weight_inputs(
                post_string('initial_weight_g'),
                post_string('initial_total_weight_g'),
                post_string('remaining_weight_g'),
                post_string('spool_weight_g'),
                post_string('measured_total_weight_g'),
                false
            );
            db_execute(
                "UPDATE filament_spools SET name = :name, manufacturer = NULLIF(:manufacturer, ''), material = NULLIF(:material, ''), colour = NULLIF(:colour, ''), initial_weight_g = NULLIF(:initial, '')::numeric, initial_total_weight_g = NULLIF(:initial_total, '')::numeric, remaining_weight_g = NULLIF(:remaining, '')::numeric, spool_weight_g = NULLIF(:spool_weight, '')::numeric, measured_total_weight_g = NULLIF(:measured_total, '')::numeric, diameter_mm = COALESCE(NULLIF(:diameter, '')::numeric, diameter_mm), purchase_cost = NULLIF(:cost, '')::numeric, currency = :currency, purchased_from = NULLIF(:purchased_from, ''), purchase_date = NULLIF(:purchase_date, '')::date, storage_location = NULLIF(:location, ''), notes = NULLIF(:notes, '') WHERE id = :id",
                [
                    'id' => $spoolId, 'name' => $name, 'manufacturer' => post_string('manufacturer'),
                    'material' => post_string('material'), 'colour' => post_string('colour'),
                    'initial' => $weights['initial'], 'initial_total' => $weights['initial_total'], 'remaining' => $weights['remaining'],
                    'spool_weight' => $weights['empty_spool'], 'measured_total' => $weights['measured_total'], 'diameter' => post_string('diameter_mm'),
                    'cost' => post_string('purchase_cost'), 'currency' => strtoupper(post_string('currency') ?: 'CAD'),
                    'purchased_from' => post_string('purchased_from'), 'purchase_date' => post_string('purchase_date'),
                    'location' => post_string('storage_location'), 'notes' => post_string('notes'),
                ]
            );
            audit('spool.updated', 'filament_spool', $spoolId, 'Filament spool updated', ['weights' => $weights]);
            flash('success', 'Spool details saved.');
            if (post_string('post_update') === 'print_label') {
                redirect_to('spool-label', ['id' => $spoolId]);
            }
            redirect_to('spool', ['id' => $spoolId]);
        }

        if ($action === 'clone_spool') {
            $sourceSpoolId = (int) ($_POST['spool_id'] ?? 0);
            $source = db_one('SELECT * FROM filament_spools WHERE id = :id AND active = TRUE', ['id' => $sourceSpoolId]);
            if ($source === null) throw new InvalidArgumentException('Filament spool not found.');
            $cloneWithEdits = post_string('clone_with_edits') === '1';
            if ($cloneWithEdits) {
                $name = post_string('name');
                if ($name === '') throw new InvalidArgumentException('Spool name is required.');
                $weights = resolve_filament_weight_inputs(
                    post_string('initial_weight_g'),
                    post_string('initial_total_weight_g'),
                    post_string('remaining_weight_g'),
                    post_string('spool_weight_g'),
                    post_string('measured_total_weight_g'),
                    false
                );
                $cloneRemaining = $weights['initial'] !== '' ? $weights['initial'] : $weights['remaining'];
                $cloneMeasuredTotal = $weights['initial_total'];
                if ($cloneMeasuredTotal === '' && $cloneRemaining !== '' && $weights['empty_spool'] !== '') {
                    $cloneMeasuredTotal = number_format((float) $cloneRemaining + (float) $weights['empty_spool'], 2, '.', '');
                } elseif ($cloneMeasuredTotal === '') {
                    $cloneMeasuredTotal = $weights['measured_total'];
                }
                $clone = db_one(
                    "INSERT INTO filament_spools (name, manufacturer, material, colour, initial_weight_g, initial_total_weight_g, remaining_weight_g, spool_weight_g, measured_total_weight_g, diameter_mm, purchase_cost, currency, purchased_from, purchase_date, storage_location, notes, tag_token) VALUES (:name, NULLIF(:manufacturer, ''), NULLIF(:material, ''), NULLIF(:colour, ''), NULLIF(:initial, '')::numeric, NULLIF(:initial_total, '')::numeric, NULLIF(:remaining, '')::numeric, NULLIF(:spool_weight, '')::numeric, NULLIF(:measured_total, '')::numeric, COALESCE(NULLIF(:diameter, '')::numeric, 1.75), NULLIF(:cost, '')::numeric, :currency, NULLIF(:purchased_from, ''), NULLIF(:purchase_date, '')::date, NULLIF(:location, ''), NULLIF(:notes, ''), gen_random_uuid()) RETURNING id, tag_token",
                    [
                        'name' => $name,
                        'manufacturer' => post_string('manufacturer'),
                        'material' => post_string('material'),
                        'colour' => post_string('colour'),
                        'initial' => $weights['initial'],
                        'initial_total' => $weights['initial_total'],
                        'remaining' => $cloneRemaining,
                        'spool_weight' => $weights['empty_spool'],
                        'measured_total' => $cloneMeasuredTotal,
                        'diameter' => post_string('diameter_mm'),
                        'cost' => post_string('purchase_cost'),
                        'currency' => strtoupper(post_string('currency') ?: 'CAD'),
                        'purchased_from' => post_string('purchased_from'),
                        'purchase_date' => post_string('purchase_date'),
                        'location' => post_string('storage_location'),
                        'notes' => post_string('notes'),
                    ]
                );
            } else {
                $clone = db_one(
                    "INSERT INTO filament_spools (name, manufacturer, material, colour, initial_weight_g, initial_total_weight_g, remaining_weight_g, spool_weight_g, measured_total_weight_g, diameter_mm, purchase_cost, currency, purchased_from, purchase_date, storage_location, notes, tag_token) SELECT name, manufacturer, material, colour, initial_weight_g, initial_total_weight_g, COALESCE(initial_weight_g, remaining_weight_g), spool_weight_g, COALESCE(initial_total_weight_g, CASE WHEN initial_weight_g IS NOT NULL AND spool_weight_g IS NOT NULL THEN initial_weight_g + spool_weight_g ELSE measured_total_weight_g END), diameter_mm, purchase_cost, currency, purchased_from, purchase_date, storage_location, notes, gen_random_uuid() FROM filament_spools WHERE id = :id AND active = TRUE RETURNING id, tag_token",
                    ['id' => $sourceSpoolId]
                );
            }
            if ($clone === null) throw new RuntimeException('Unable to clone the filament spool.');
            $cloneId = (int) $clone['id'];
            audit('spool.cloned', 'filament_spool', $cloneId, 'Filament spool cloned', ['source_spool_id' => $sourceSpoolId, 'used_current_form_values' => $cloneWithEdits, 'tag_token' => (string) $clone['tag_token']]);
            flash('success', 'Spool cloned with a new QR/NFC identity. Review the new spool details below.');
            redirect_to('spool', ['id' => $cloneId]);
        }

        if ($action === 'assign_spool_tag') {
            $spoolId = (int) ($_POST['spool_id'] ?? 0);
            $kind = post_string('tag_kind');
            if (!in_array($kind, ['nfc', 'qr'], true)) throw new InvalidArgumentException('Unsupported tag type.');
            $spool = db_one('SELECT id FROM filament_spools WHERE id = :id AND active = TRUE', ['id' => $spoolId]);
            if ($spool === null) throw new InvalidArgumentException('Filament spool not found.');
            $serial = substr(post_string('hardware_serial'), 0, 255);
            db_execute(
                "INSERT INTO filament_spool_tags (spool_id, tag_kind, hardware_serial, status) VALUES (:spool_id, :kind, NULLIF(:serial, ''), 'active') ON CONFLICT (spool_id, tag_kind) DO UPDATE SET hardware_serial = COALESCE(NULLIF(EXCLUDED.hardware_serial, ''), filament_spool_tags.hardware_serial), status = 'active', updated_at = NOW()",
                ['spool_id' => $spoolId, 'kind' => $kind, 'serial' => $serial]
            );
            audit('spool.tag_assigned', 'filament_spool', $spoolId, strtoupper($kind) . ' tag assigned', ['serial' => $serial]);
            if (wants_json_response()) json_response(['status' => 'ok', 'message' => strtoupper($kind) . ' tag assigned.']);
            flash('success', strtoupper($kind) . ' tag assigned.');
            redirect_to('spool', ['id' => $spoolId]);
        }

        if ($action === 'unassign_spool_tag') {
            $spoolId = (int) ($_POST['spool_id'] ?? 0);
            $kind = post_string('tag_kind');
            if (!in_array($kind, ['nfc', 'qr'], true)) throw new InvalidArgumentException('Unsupported tag type.');
            db_execute("UPDATE filament_spool_tags SET status = CASE WHEN :kind = 'nfc' THEN 'erased' ELSE 'unassigned' END, updated_at = NOW() WHERE spool_id = :spool_id AND tag_kind = :kind", ['spool_id' => $spoolId, 'kind' => $kind]);
            audit('spool.tag_unassigned', 'filament_spool', $spoolId, strtoupper($kind) . ' tag unassigned');
            if (wants_json_response()) json_response(['status' => 'ok', 'message' => strtoupper($kind) . ' tag unassigned.']);
            flash('success', strtoupper($kind) . ' tag unassigned.');
            redirect_to('spool', ['id' => $spoolId]);
        }

        if ($action === 'delete_spool') {
            $spoolId = (int) ($_POST['spool_id'] ?? 0);
            $spool = db_one('SELECT id, name FROM filament_spools WHERE id = :id AND active = TRUE', ['id' => $spoolId]);
            if ($spool === null) throw new InvalidArgumentException('Filament spool not found.');
            db_execute('UPDATE filament_spools SET active = FALSE WHERE id = :id', ['id' => $spoolId]);
            db_execute("UPDATE filament_spool_tags SET status = 'unassigned', updated_at = NOW() WHERE spool_id = :id", ['id' => $spoolId]);
            audit('spool.deleted', 'filament_spool', $spoolId, 'Filament spool removed from active inventory', ['name' => (string) $spool['name']]);
            flash('success', 'Filament spool deleted from active inventory.');
            redirect_to('inventory');
        }

        if ($action === 'update_file_metadata') {
            $fileId = (int) ($_POST['file_id'] ?? 0);
            $fileRow = db_one('SELECT id, extension, filename FROM model_files WHERE id = :id AND missing_at IS NULL', ['id' => $fileId]);
            if ($fileRow === null || !in_array(strtolower((string) $fileRow['extension']), ['stl', '3mf', 'lyl'], true)) {
                throw new InvalidArgumentException('STL, 3MF or LYL file not found.');
            }
            $status = post_string('metadata_status');
            if (!in_array($status, ['ready','needs_review','test_printed','approved','archived'], true)) $status = 'ready';
            $supportsRaw = post_string('supports');
            $supports = $supportsRaw === 'yes' ? '1' : ($supportsRaw === 'no' ? '0' : '');
            $printerId = (int) ($_POST['preferred_printer_id'] ?? 0);
            if ($printerId <= 0) $printerId = null;
            $sourceUrl = validated_optional_http_url(post_string('source_url'), 'Source URL');
            db_execute(
                "INSERT INTO model_file_metadata (model_file_id, display_title, description, creator_name, source_url, license_identifier, tags, project_name, notes, favorite, status, material, nozzle_size_mm, layer_height_mm, infill_percent, supports, orientation, preferred_printer_id, print_profile_notes) VALUES (:file_id, NULLIF(:title, ''), NULLIF(:description, ''), NULLIF(:creator, ''), NULLIF(:source_url, ''), NULLIF(:license, ''), NULLIF(:tags, ''), NULLIF(:project, ''), NULLIF(:notes, ''), CASE WHEN :favorite = '1' THEN TRUE ELSE FALSE END, :status, NULLIF(:material, ''), NULLIF(:nozzle, '')::numeric, NULLIF(:layer, '')::numeric, NULLIF(:infill, '')::numeric, CASE WHEN :supports = '1' THEN TRUE WHEN :supports = '0' THEN FALSE ELSE NULL END, NULLIF(:orientation, ''), :printer_id, NULLIF(:profile_notes, '')) ON CONFLICT (model_file_id) DO UPDATE SET display_title = EXCLUDED.display_title, description = EXCLUDED.description, creator_name = EXCLUDED.creator_name, source_url = EXCLUDED.source_url, license_identifier = EXCLUDED.license_identifier, tags = EXCLUDED.tags, project_name = EXCLUDED.project_name, notes = EXCLUDED.notes, favorite = EXCLUDED.favorite, status = EXCLUDED.status, material = EXCLUDED.material, nozzle_size_mm = EXCLUDED.nozzle_size_mm, layer_height_mm = EXCLUDED.layer_height_mm, infill_percent = EXCLUDED.infill_percent, supports = EXCLUDED.supports, orientation = EXCLUDED.orientation, preferred_printer_id = EXCLUDED.preferred_printer_id, print_profile_notes = EXCLUDED.print_profile_notes",
                [
                    'file_id' => $fileId, 'title' => post_string('display_title'), 'description' => post_string('description'),
                    'creator' => post_string('creator_name'), 'source_url' => $sourceUrl, 'license' => post_string('license_identifier'),
                    'tags' => post_string('tags'), 'project' => post_string('project_name'), 'notes' => post_string('notes'),
                    'favorite' => isset($_POST['favorite']) ? '1' : '0', 'status' => $status, 'material' => post_string('material'),
                    'nozzle' => post_string('nozzle_size_mm'), 'layer' => post_string('layer_height_mm'), 'infill' => post_string('infill_percent'),
                    'supports' => $supports, 'orientation' => post_string('orientation'), 'printer_id' => $printerId,
                    'profile_notes' => post_string('print_profile_notes'),
                ]
            );
            audit('model_file.metadata_updated', 'model_file', $fileId, 'Model file metadata updated', ['filename' => (string) $fileRow['filename'], 'source_url' => $sourceUrl]);
            flash('success', 'File metadata saved.');
            $params = ['id' => $fileId];
            $return = post_string('return_url');
            if ($return !== '') $params['return'] = $return;
            redirect_to('file', $params);
        }

        if ($action === 'add_print_job') {
            $modelId = (int) ($_POST['model_id'] ?? 0) ?: null;
            $printerId = (int) ($_POST['printer_id'] ?? 0) ?: null;
            $spoolId = (int) ($_POST['filament_spool_id'] ?? 0) ?: null;
            $quantity = max(1, (int) ($_POST['quantity'] ?? 1));
            $row = db_one(
                'INSERT INTO print_jobs (model_id, printer_id, filament_spool_id, status, quantity, estimated_minutes, estimated_material_g, notes) VALUES (:model_id, :printer_id, :spool_id, :status, :quantity, NULLIF(:minutes, \'\')::integer, NULLIF(:material, \'\')::numeric, NULLIF(:notes, \'\')) RETURNING id',
                [
                    'model_id' => $modelId,
                    'printer_id' => $printerId,
                    'spool_id' => $spoolId,
                    'status' => in_array(post_string('status'), ['planned', 'queued', 'printing'], true) ? post_string('status') : 'planned',
                    'quantity' => $quantity,
                    'minutes' => post_string('estimated_minutes'),
                    'material' => post_string('estimated_material_g'),
                    'notes' => post_string('notes'),
                ]
            );
            audit('print_job.created', 'print_job', (int) $row['id'], 'Print job created');
            flash('success', 'Print job created.');
            redirect_to('jobs');
        }

        if ($action === 'update_job_status') {
            $jobId = (int) ($_POST['job_id'] ?? 0);
            $status = post_string('status');
            if (!in_array($status, ['planned', 'queued', 'printing', 'completed', 'failed', 'cancelled'], true)) {
                throw new InvalidArgumentException('Invalid print job status.');
            }
            db_execute(
                "UPDATE print_jobs SET status = :status, started_at = CASE WHEN :status = 'printing' THEN COALESCE(started_at, NOW()) ELSE started_at END, completed_at = CASE WHEN :status IN ('completed', 'failed', 'cancelled') THEN NOW() ELSE NULL END WHERE id = :id",
                ['status' => $status, 'id' => $jobId]
            );
            audit('print_job.status_changed', 'print_job', $jobId, 'Print job status changed', ['status' => $status]);
            flash('success', 'Print job status updated.');
            redirect_to('jobs');
        }
    } catch (Throwable $exception) {
        if (wants_json_response()) {
            if ($exception instanceof FileManagerConflictException) {
                json_response([
                    'status' => 'conflict',
                    'code' => 'move_conflict',
                    'message' => $exception->getMessage(),
                    'item_kind' => $exception->itemKind,
                    'destination_path' => $exception->destinationPath,
                    'allowed_modes' => $exception->allowedModes,
                ], 409);
            }
            log_message('error', 'Request failed', ['action' => $action, 'error' => $exception->getMessage(), 'type' => get_class($exception)]);
            json_response(['status' => 'error', 'message' => $exception->getMessage()], 422);
        }
        flash('danger', $exception->getMessage());
        $fallback = match ($action) {
            'setup_owner' => 'setup',
            'login' => 'login',
            'add_library', 'delete_library' => 'libraries',
            'add_advanced_library', 'save_settings' => 'settings',
            'scan_library', 'rescan_current_folder' => post_string('return_page') === 'browser' ? 'browser' : 'libraries',
            'upload_model', 'upload_files' => post_string('return_page') === 'browser' ? 'browser' : 'models',
            'convert_model_to_3mf', 'preview_svg_conversion', 'cancel_svg_conversion' => 'file',
            'save_svg_conversion' => 'svg-convert',
            'preview_image_vectorization', 'cancel_image_vectorization' => 'file',
            'save_image_vectorization' => 'image-vectorize',
            'create_category', 'rename_category', 'move_category', 'delete_category', 'move_browser_item', 'undo_browser_move', 'rename_browser_item', 'trash_category', 'trash_file' => 'browser',
            'trash_model', 'restore_trash' => 'trash',
            'update_model', 'regenerate_preview', 'move_model' => post_string('return_page') === 'browser' ? 'browser' : 'model',
            'update_file_metadata' => 'file',
            'add_printer' => 'settings',
            'add_print_job', 'update_job_status' => 'jobs',
            'add_spool', 'clone_spool', 'update_spool', 'assign_spool_tag', 'unassign_spool_tag', 'delete_spool' => 'inventory',
            'add_empty_spool_preset', 'update_empty_spool_preset', 'toggle_empty_spool_preset', 'delete_empty_spool_preset', 'move_empty_spool_preset' => 'settings',
            'github_save_access', 'github_check_update', 'github_download_update', 'upload_package', 'install_package', 'rollback_release' => 'packages',
            default => 'dashboard',
        };
        if (in_array($action, ['convert_model_to_3mf', 'preview_svg_conversion', 'preview_image_vectorization'], true)) {
            $params = ['id' => (int) ($_POST['file_id'] ?? 0)];
        } elseif (in_array($action, ['cancel_svg_conversion', 'cancel_image_vectorization'], true)) {
            $params = ['id' => (int) ($sourceFileId ?? 0)];
        } elseif ($action === 'save_svg_conversion' || $action === 'save_image_vectorization') {
            $params = ['token' => post_string('token')];
        } elseif (in_array($action, ['update_model', 'regenerate_preview', 'move_model'], true) && post_string('return_page') !== 'browser') {
            $params = ['id' => (int) ($_POST['model_id'] ?? 0)];
        } elseif ($action === 'update_file_metadata') {
            $params = ['id' => (int) ($_POST['file_id'] ?? 0)];
            if (post_string('return_url') !== '') $params['return'] = post_string('return_url');
        } elseif (in_array($action, ['add_empty_spool_preset', 'update_empty_spool_preset', 'toggle_empty_spool_preset', 'delete_empty_spool_preset', 'move_empty_spool_preset'], true)) {
            $params = ['tab' => 'filament'];
        } elseif ($action === 'save_settings') {
            $params = ['tab' => post_string('settings_tab') ?: 'general'];
        } elseif (in_array($action, ['create_category', 'rename_category', 'move_category', 'delete_category', 'move_browser_item', 'undo_browser_move', 'rename_browser_item', 'move_model', 'upload_model', 'upload_files', 'scan_library', 'rescan_current_folder', 'trash_category', 'trash_file'], true) && post_string('return_page') === 'browser') {
            $params = browser_redirect_params((int) ($_POST['library_id'] ?? 0), post_string('current_path'));
        } else {
            $params = [];
        }
        redirect_to($fallback, $params);
    }
}

if (!$ownerExists && $page !== 'setup') {
    redirect_to('setup');
}
if ($ownerExists && $page === 'setup') {
    redirect_to(login_required() ? 'login' : 'dashboard');
}
$adminLoginRequested = $page === 'login' && isset($_GET['admin']);
if ($ownerExists && $page !== 'login') {
    $user = require_authentication();
} else {
    $user = current_user();
}
if ($page === 'login' && $user !== null && !is_anonymous_user($user)) {
    redirect_to('dashboard');
}
if ($page === 'login' && is_anonymous_user($user) && !$adminLoginRequested) {
    redirect_to('dashboard');
}
$sensitivePages = ['packages' => 'manage_packages', 'activity' => 'view_audit', 'trash' => 'manage_models'];
if (isset($sensitivePages[$page])) {
    $user = require_real_user($user);
    require_permission($user, $sensitivePages[$page]);
}
if ($page === 'settings') {
    $user = require_real_user($user);
    $requestedSettingsTab = (string) ($_GET['tab'] ?? 'general');
    $settingsPermission = $requestedSettingsTab === 'users-permissions' ? 'manage_users' : ($requestedSettingsTab === 'package-manager' ? 'manage_packages' : 'manage_settings');
    require_permission($user, $settingsPermission);
}
if ($user !== null && !is_anonymous_user($user) && mfa_policy_requires_enrollment($user) && !($page === 'settings' && (string) ($_GET['tab'] ?? '') === 'authentication')) {
    $_SESSION['mfa_enrollment_required'] = true;
    flash('warning', 'Microsoft Authenticator enrollment is required for this account.');
    redirect_to('settings', ['tab' => 'authentication', 'mfa' => 'required']);
}

$flashes = consume_flashes();
$title = page_title($page);
?><!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light dark">
    <title><?= e($title) ?> · <?= e(app_name()) ?></title>
    <link rel="stylesheet" href="assets/app.css?v=<?= e(app_version()) ?>">
</head>
<body class="<?= $user === null ? 'auth-layout' : 'app-layout' ?>"<?= $user !== null ? ' data-app-shell data-user-id="' . (int) $user['id'] . '"' : '' ?>>
<?php if ($user !== null): ?>
<aside class="sidebar" data-app-sidebar>
    <div class="sidebar-brand-row"><a class="brand" href="?page=dashboard"><span class="brand-mark">P</span><span><?= e(app_name()) ?></span></a><button type="button" class="sidebar-collapse-button" data-toggle-app-sidebar title="Hide navigation" aria-label="Hide navigation sidebar">‹</button></div>
    <nav>
        <?php
        $navigationItems = [
            'dashboard' => ['Dashboard', '⌂'],
            'models' => ['Models', '◫'],
            'browser' => ['File Manager', '▱'],
            'libraries' => ['Libraries', '▤'],
            'inventory' => ['Filament', '◉'],
            'imports' => ['Imports', '⇩'],
        ];
        if (!is_anonymous_user($user) && user_has_permission($user, 'view_audit')) $navigationItems['activity'] = ['Activity', '◷'];
        if (!is_anonymous_user($user) && user_has_permission($user, 'manage_packages')) $navigationItems['packages'] = ['Packages', '⬆'];
        if (!is_anonymous_user($user) && user_has_permission($user, 'manage_settings')) $navigationItems['settings'] = ['Settings', '⚙'];
        foreach ($navigationItems as $navPage => [$label, $icon]): ?>
            <a class="nav-link <?= $page === $navPage || ($page === 'model' && $navPage === 'models') ? 'active' : '' ?>" href="?page=<?= e($navPage) ?>"><span><?= $icon ?></span><?= e($label) ?></a>
        <?php endforeach; ?>
    </nav>
    <div class="sidebar-footer">
        <div class="user-chip"><strong><?= e((string) $user['display_name']) ?></strong><small><?= e(is_anonymous_user($user) ? 'Anonymous access' : (string) $user['role']) ?></small></div>
        <?php if (!empty($user['is_open_access'])): ?><span class="muted">Authentication disabled</span><?php elseif (is_anonymous_user($user)): ?><a class="link-button" href="?page=login&admin=1">Administrator sign in</a><?php else: ?><form method="post"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="logout"><button class="link-button" type="submit">Sign out</button></form><?php endif; ?>
    </div>
</aside>
<button type="button" class="sidebar-backdrop" data-toggle-app-sidebar aria-label="Close navigation" tabindex="-1"></button>
<main class="main<?= $page === 'browser' ? ' file-manager-page' : '' ?>">
    <header class="topbar"><div class="topbar-leading"><button type="button" class="app-sidebar-toggle" data-toggle-app-sidebar title="Hide navigation" aria-label="Hide navigation sidebar">☰</button><div><h1><?= e($title) ?></h1><p><?= e(app_name()) ?> workshop management</p></div></div><div class="version">v<?= e(app_version()) ?></div></header>
<?php else: ?>
<main class="auth-main">
<?php endif; ?>

<?php foreach ($flashes as $message): ?>
    <div class="alert alert-<?= e((string) $message['type']) ?>"><?= e((string) $message['message']) ?></div>
<?php endforeach; ?>

<?php if ($page === 'setup'): ?>
<section class="auth-card">
    <div class="auth-logo">P</div><h1>Welcome to <?= e(app_name()) ?></h1>
    <p>Create the owner account that will administer this installation.</p>
    <form method="post" class="form-stack">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="setup_owner">
        <label>Display name<input name="display_name" required autocomplete="name"></label>
        <label>Email address<input name="email" type="email" required autocomplete="email"></label>
        <label>Password<input name="password" type="password" minlength="10" required autocomplete="new-password"></label>
        <label>Confirm password<input name="password_confirm" type="password" minlength="10" required autocomplete="new-password"></label>
        <button class="button primary" type="submit">Create owner account</button>
    </form>
</section>
<?php elseif ($page === 'login'): ?>
<section class="auth-card">
    <div class="auth-logo">P</div><h1>Sign in to <?= e(app_name()) ?></h1>
    <?php if (!empty($_SESSION['mfa_pending_user_id'])): ?>
    <p>Enter the six-digit Microsoft Authenticator code or one unused recovery code.</p>
    <form method="post" class="form-stack">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="verify_mfa_login">
        <label>Verification code<input name="mfa_code" inputmode="text" autocomplete="one-time-code" required autofocus placeholder="123456 or recovery code"></label>
        <button class="button primary" type="submit">Verify and sign in</button>
        <a class="button secondary" href="?page=login&admin=1&restart=1">Use another account</a>
    </form>
    <?php else: ?>
    <p><?= login_required() ? 'Manage your models, print jobs, filament, and workshop.' : 'Administrator sign-in for protected settings and maintenance.' ?></p>
    <form method="post" class="form-stack">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="login">
        <label>Email address<input name="email" type="email" required autofocus autocomplete="username"></label>
        <label>Password<input name="password" type="password" required autocomplete="current-password"></label>
        <button class="button primary" type="submit">Sign in</button>
        <?php if (!login_required()): ?><a class="button secondary" href="?page=dashboard">Continue as Guest</a><?php endif; ?>
    </form>
    <?php endif; ?>
</section>
<?php elseif ($page === 'dashboard'):
    $stats = [
        'models' => db_one("SELECT COUNT(*) AS count FROM models WHERE missing_at IS NULL AND relative_path NOT LIKE '@file/%'")['count'] ?? 0,
        'files' => db_one('SELECT COUNT(*) AS count FROM model_files WHERE missing_at IS NULL')['count'] ?? 0,
        'libraries' => db_one('SELECT COUNT(*) AS count FROM libraries')['count'] ?? 0,
        'duplicates' => db_one('SELECT COUNT(*) AS count FROM (SELECT sha256 FROM model_files WHERE sha256 IS NOT NULL AND missing_at IS NULL GROUP BY sha256 HAVING COUNT(*) > 1) d')['count'] ?? 0,
        'queued_jobs' => db_one("SELECT COUNT(*) AS count FROM print_jobs WHERE status IN ('planned','queued','printing')")['count'] ?? 0,
        'spools' => db_one('SELECT COUNT(*) AS count FROM filament_spools WHERE active = TRUE')['count'] ?? 0,
    ];
    $recentModels = db_all("SELECT m.id, m.name, m.creator_name, m.updated_at, m.generated_preview_status, m.generated_preview_updated_at, pf.id AS preview_id FROM models m LEFT JOIN model_files pf ON pf.id = m.preview_file_id AND pf.missing_at IS NULL WHERE m.missing_at IS NULL AND m.relative_path NOT LIKE '@file/%' ORDER BY m.updated_at DESC LIMIT 8");
    $recentScans = db_all('SELECT sr.*, l.name AS library_name FROM scan_runs sr JOIN libraries l ON l.id = sr.library_id ORDER BY sr.started_at DESC LIMIT 5');
?>
<div class="metric-grid">
    <?php foreach ([['Models',$stats['models'],'models'],['Files',$stats['files'],'models'],['Libraries',$stats['libraries'],'libraries'],['Duplicate groups',$stats['duplicates'],'models'],['Filament spools',$stats['spools'],'inventory']] as [$label,$value,$target]): ?>
        <a class="metric-card" href="?page=<?= e($target) ?>"><span><?= e($label) ?></span><strong><?= number_format((int) $value) ?></strong></a>
    <?php endforeach; ?>
</div>
<div class="content-grid two-thirds">
    <section class="panel"><div class="panel-header"><div><h2>Recently updated models</h2><p>Your latest scanned and edited projects</p></div><a class="button secondary small" href="?page=models">View all</a></div>
        <?php if ($recentModels === []): ?><div class="empty-state"><strong>No models indexed yet</strong><p>Add a library and PrintPilot will catalogue it without reorganizing your files.</p><a class="button primary" href="?page=libraries">Add a library</a></div>
        <?php else: ?><div class="model-grid compact"><?php foreach ($recentModels as $model): ?><a class="model-card" href="?page=model&id=<?= (int) $model['id'] ?>"><?= model_preview_markup($model) ?><div><strong><?= e((string) $model['name']) ?></strong><small><?= e((string) ($model['creator_name'] ?: 'Unknown creator')) ?></small></div></a><?php endforeach; ?></div><?php endif; ?>
    </section>
    <section class="panel"><div class="panel-header"><div><h2>Recent scans</h2><p>Library indexing status</p></div></div>
        <div class="activity-list"><?php if ($recentScans === []): ?><p class="muted">No scans have run yet.</p><?php else: foreach ($recentScans as $scan): ?><div class="activity-item"><div><strong><?= e((string) $scan['library_name']) ?></strong><small><?= (int) $scan['models_seen'] ?> models · <?= (int) $scan['files_seen'] ?> files</small></div><?= scan_status_badge((int) $scan['id'], (string) $scan['status']) ?></div><?php endforeach; endif; ?></div>
    </section>
</div>
<?php elseif ($page === 'models'):
    $q = trim((string) ($_GET['q'] ?? ''));
    $libraryFilter = (int) ($_GET['library_id'] ?? 0);
    $params = [];
    $where = ["m.missing_at IS NULL"];
    if ($q === '') {
        $where[] = "m.relative_path NOT LIKE '@file/%'";
    } else {
        $where[] = <<<'SQL'
(
    m.name ILIKE :q
    OR COALESCE(m.description, '') ILIKE :q
    OR COALESCE(m.creator_name, '') ILIKE :q
    OR m.relative_path ILIKE :q
    OR COALESCE(c.name, '') ILIKE :q
    OR COALESCE(c.relative_path, '') ILIKE :q
    OR EXISTS (
        SELECT 1
        FROM model_tags mt
        JOIN tags t ON t.id = mt.tag_id
        WHERE mt.model_id = m.id
          AND t.name ILIKE :q
    )
    OR EXISTS (
        SELECT 1
        FROM model_files search_mf
        LEFT JOIN model_file_metadata search_meta ON search_meta.model_file_id = search_mf.id
        WHERE search_mf.model_id = m.id
          AND search_mf.missing_at IS NULL
          AND (
              search_mf.filename ILIKE :q
              OR search_mf.relative_path ILIKE :q
              OR COALESCE(search_meta.display_title, '') ILIKE :q
              OR COALESCE(search_meta.description, '') ILIKE :q
              OR COALESCE(search_meta.creator_name, '') ILIKE :q
              OR COALESCE(search_meta.tags, '') ILIKE :q
              OR COALESCE(search_meta.project_name, '') ILIKE :q
              OR COALESCE(search_meta.notes, '') ILIKE :q
              OR COALESCE(search_meta.material, '') ILIKE :q
          )
    )
)
SQL;
        $params['q'] = '%' . $q . '%';
    }
    if ($libraryFilter > 0) { $where[] = 'm.library_id = :library_id'; $params['library_id'] = $libraryFilter; }
    $models = db_all('SELECT m.*, l.name AS library_name, c.relative_path AS category_path, pf.id AS preview_id, (SELECT mf.id FROM model_files mf WHERE mf.model_id = m.id AND mf.missing_at IS NULL ORDER BY mf.is_primary DESC, mf.is_preview DESC, mf.id LIMIT 1) AS result_file_id, (SELECT COUNT(*) FROM model_files mf WHERE mf.model_id = m.id AND mf.missing_at IS NULL) AS file_count, (SELECT COALESCE(SUM(size_bytes),0) FROM model_files mf WHERE mf.model_id = m.id AND mf.missing_at IS NULL) AS total_size FROM models m JOIN libraries l ON l.id = m.library_id LEFT JOIN categories c ON c.id = m.category_id LEFT JOIN model_files pf ON pf.id = m.preview_file_id WHERE ' . implode(' AND ', $where) . ' ORDER BY m.updated_at DESC LIMIT 500', $params);
    $libraries = db_all('SELECT id, name, mode FROM libraries ORDER BY name');
    $allCategories = db_all('SELECT id, library_id, name, relative_path FROM categories WHERE missing_at IS NULL ORDER BY library_id, relative_path');
    $categoriesByLibrary = [];
    foreach ($allCategories as $category) $categoriesByLibrary[(int) $category['library_id']][] = $category;
?>
<section class="panel"><div class="toolbar"><form method="get" class="filter-form"><input type="hidden" name="page" value="models"><input name="q" value="<?= e($q) ?>" placeholder="Search models, files, folders, creators, tags, or metadata"><select name="library_id"><option value="0">All libraries</option><?php foreach ($libraries as $library): ?><option value="<?= (int) $library['id'] ?>" <?= $libraryFilter === (int) $library['id'] ? 'selected' : '' ?>><?= e((string) $library['name']) ?></option><?php endforeach; ?></select><button class="button secondary" type="submit">Search</button></form><div class="toolbar-actions"><a class="button secondary" href="?page=browser<?= $libraryFilter > 0 ? '&library_id=' . $libraryFilter : '' ?>">File Manager</a><button class="button primary" data-dialog-open="upload-dialog">Add model</button></div></div></section>
<?php if ($models === []): ?><section class="panel empty-state"><strong>No matching models or files</strong><p>Add a library, upload a model, browse a category, or adjust the search.</p></section><?php else: ?><div class="model-grid"><?php foreach ($models as $model):
    $standaloneSearchResult = str_starts_with((string) $model['relative_path'], '@file/');
    $modelResultUrl = $standaloneSearchResult && !empty($model['result_file_id'])
        ? '?page=file&id=' . (int) $model['result_file_id']
        : '?page=model&id=' . (int) $model['id'];
?><a class="model-card" href="<?= e($modelResultUrl) ?>"><?= model_preview_markup($model) ?><div class="model-card-body"><strong><?= e((string) $model['name']) ?></strong><small><?= e((string) $model['library_name']) ?><?= $model['category_path'] ? ' / ' . e((string) $model['category_path']) : '' ?><?= $standaloneSearchResult ? ' · File' : '' ?></small><div class="card-meta"><span><?= (int) $model['file_count'] ?> files</span><span><?= e(human_bytes($model['total_size'])) ?></span></div></div></a><?php endforeach; ?></div><?php endif; ?>
<dialog id="upload-dialog"><form method="post" enctype="multipart/form-data" class="dialog-form ajax-upload-form" data-upload-form data-upload-kind="model" data-max-file-bytes="<?= effective_model_upload_limit_mb() * 1024 * 1024 ?>" data-max-batch-bytes="<?= effective_upload_batch_limit_bytes() ?>" data-max-files="<?= effective_max_file_uploads() ?>"><div class="dialog-header"><h2>Add a model</h2><button type="button" class="icon-button" data-dialog-close>×</button></div><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="upload_model"><label>Model name<input name="model_name" required data-model-name></label><label>Writable library<select name="library_id" required data-library-select><?php foreach ($libraries as $library): if ($library['mode'] === 'read_only') continue; ?><option value="<?= (int) $library['id'] ?>"><?= e((string) $library['name']) ?></option><?php endforeach; ?></select></label><label>Category<select name="category_path" data-category-select><?php foreach ($libraries as $library): if ($library['mode'] === 'read_only') continue; echo category_options_markup($categoriesByLibrary[(int) $library['id']] ?? [], (int) $library['id']); endforeach; ?></select></label><div class="upload-drop-zone" data-upload-drop-zone tabindex="0"><strong>Drop model files or a folder here</strong><span>STL, 3MF, OBJ, PLY, GLB/GLTF, images, PDF, text, JSON, and ZIP</span><div class="drop-zone-actions"><button type="button" class="button secondary small" data-browse-files>Browse files</button><button type="button" class="button secondary small" data-browse-folder>Browse folder</button></div></div><input class="visually-hidden" name="model_files[]" type="file" multiple data-file-input accept=".stl,.3mf,.obj,.ply,.glb,.gltf,.step,.stp,.gcode,.bgcode,.amf,.scad,.fcstd,.jpg,.jpeg,.png,.bmp,.webp,.gif,.pdf,.txt,.md,.json,.dxf,.svg,.zip"><input class="visually-hidden" type="file" multiple webkitdirectory directory data-folder-input><div class="upload-queue" data-upload-queue hidden></div><div class="upload-progress" data-upload-progress hidden><span data-upload-progress-bar></span></div><div class="upload-status-line"><p class="upload-status" data-upload-status></p><button type="button" class="upload-inline-cancel" data-upload-cancel hidden>Cancel</button></div><div class="dialog-actions"><button type="button" class="button secondary" data-dialog-close>Close</button><button class="button primary" type="submit" data-upload-submit>Upload model</button></div></form></dialog>
<?php elseif ($page === 'model'):
    $modelId = (int) ($_GET['id'] ?? 0);
    $model = db_one('SELECT m.*, l.name AS library_name, l.root_path, l.mode, c.relative_path AS category_path, pf.id AS preview_id FROM models m JOIN libraries l ON l.id = m.library_id LEFT JOIN categories c ON c.id = m.category_id LEFT JOIN model_files pf ON pf.id = m.preview_file_id AND pf.missing_at IS NULL WHERE m.id = :id', ['id' => $modelId]);
    if ($model === null): ?><section class="panel empty-state"><strong>Model not found</strong><a class="button secondary" href="?page=models">Back to models</a></section><?php else:
    $files = db_all('SELECT *, CASE WHEN sha256 IS NULL THEN 1 ELSE COUNT(*) OVER (PARTITION BY sha256) END AS duplicate_count FROM model_files WHERE model_id = :id ORDER BY is_preview DESC, is_primary DESC, filename', ['id' => $modelId]);
    $tags = model_tags($modelId);
    $viewerFile = null;
    foreach ($files as $candidate) {
        if (!$candidate['missing_at'] && in_array((string) $candidate['extension'], mesh_supported_extensions(), true)) {
            $viewerFile = $candidate;
            if ($candidate['is_primary']) break;
        }
    }
    $geometryStats = json_decode((string) ($model['geometry_stats'] ?? '{}'), true);
    if (!is_array($geometryStats)) $geometryStats = [];
    $modelPreviewAvailable = !empty($model['preview_id']) || (string) ($model['generated_preview_status'] ?? '') === 'ready';
    $modelCategories = category_select_options((int) $model['library_id']);
    $modelFallbackReturn = browser_query_url((int) $model['library_id'], (string) ($model['category_path'] ?? ''), 'details', '', 'name', 'asc') . '&focus=model:' . $modelId;
    $modelReturnUrl = safe_browser_return_url((string) ($_GET['return'] ?? ''), $modelFallbackReturn);
?>
<div class="property-page-return"><a class="button secondary" href="<?= e($modelReturnUrl) ?>" data-return-to-file-manager>← Back to File Manager</a></div>
<div class="detail-layout">
<section class="panel model-hero viewer-panel">
<?php if ($viewerFile): ?>
<div class="model-preview-switcher" data-preview-switcher>
    <?php if ($modelPreviewAvailable): ?><div class="preview-source-switch"><button type="button" class="button secondary small active" data-preview-source="3d">3D Model</button><button type="button" class="button secondary small" data-preview-source="image">Thumbnail</button></div><?php endif; ?>
    <div data-preview-panel="3d">
        <div id="viewer" class="model-viewer" data-geometry-url="geometry.php?id=<?= (int) $viewerFile['id'] ?>" data-auto-rotate="<?= setting_bool('viewer.auto_rotate', false) ? '1' : '0' ?>">
            <div class="viewer-stage">
                <canvas aria-label="Interactive 3D model viewer"></canvas>
                <div class="viewer-message" data-viewer-message>Loading 3D model…</div>
            </div>
            <div class="viewer-controls" role="toolbar" aria-label="3D preview controls">
                <button type="button" class="button secondary small" data-viewer-fit>Fit to view</button>
                <button type="button" class="button secondary small" data-viewer-reset>Reset view</button>
                <button type="button" class="button secondary small" data-viewer-spin>Auto rotate</button>
                <button type="button" class="button secondary small" data-viewer-two-sided>Two-sided</button>
                <button type="button" class="button secondary small" data-viewer-fullscreen>Full screen</button>
            </div>
        </div>
    </div>
    <?php if ($modelPreviewAvailable): ?><div data-preview-panel="image" hidden><?= model_preview_markup($model, 'hero-image') ?></div><?php endif; ?>
</div>
<?php else: ?><?= model_preview_markup($model, 'hero-image') ?><?php endif; ?>
<div class="model-summary"><span class="eyebrow"><?= e((string) $model['library_name']) ?></span><h2><?= e((string) $model['name']) ?></h2><p><?= e((string) ($model['description'] ?: 'No description has been added.')) ?></p><div class="tag-row"><?php foreach ($tags as $tag): ?><span class="tag"><?= e($tag) ?></span><?php endforeach; ?></div>
<?php if ($geometryStats): ?><div class="geometry-stats"><span><?= number_format((int) ($geometryStats['triangle_count'] ?? 0)) ?> triangles</span><?php if (!empty($geometryStats['dimensions'])): ?><span><?= e(implode(' × ', array_map(static fn($v) => number_format((float) $v, 1), $geometryStats['dimensions']))) ?> units</span><?php endif; ?></div><?php endif; ?>
<div class="model-path-actions"><a class="button secondary small" href="?page=browser&library_id=<?= (int) $model['library_id'] ?>&path=<?= rawurlencode((string) ($model['category_path'] ?? '')) ?>">Browse folder</a><form method="post" class="inline-form"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="regenerate_preview"><input type="hidden" name="model_id" value="<?= $modelId ?>"><button class="button secondary small" type="submit">Regenerate thumbnail</button></form></div></div>
</section>
<section class="panel"><div class="panel-header"><div><h2>Model details</h2><p>Edit descriptive and licence information</p></div></div><form method="post" class="form-grid"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="update_model"><input type="hidden" name="model_id" value="<?= $modelId ?>"><label class="span-2">Name<input name="name" value="<?= e((string) $model['name']) ?>" required></label><label>Creator<input name="creator_name" value="<?= e((string) $model['creator_name']) ?>"></label><label>Licence<input name="license_identifier" value="<?= e((string) $model['license_identifier']) ?>" placeholder="CC-BY-4.0"></label><label class="span-2">Source URL<input name="source_url" type="url" value="<?= e((string) $model['source_url']) ?>"></label><label class="span-2">Tags<input name="tags" value="<?= e(implode(', ', $tags)) ?>" placeholder="functional, bracket, workshop"></label><label class="span-2">Description<textarea name="description" rows="4"><?= e((string) $model['description']) ?></textarea></label><label class="span-2">Private notes<textarea name="notes" rows="4"><?= e((string) $model['notes']) ?></textarea></label><div class="span-2 form-actions"><button class="button primary" type="submit">Save details</button></div></form><?php if (in_array((string) $model['mode'], ['managed','imported'], true) && !str_starts_with((string) $model['relative_path'], '@root/')): ?><hr class="panel-divider"><div class="panel-header compact-header"><div><h2>Folder location</h2><p>Move or rename the physical model folder.</p></div></div><form method="post" class="form-grid"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="move_model"><input type="hidden" name="model_id" value="<?= $modelId ?>"><input type="hidden" name="library_id" value="<?= (int) $model['library_id'] ?>"><input type="hidden" name="return_page" value="model"><label>Folder name<input name="folder_name" value="<?= e(relative_basename((string) $model['relative_path'])) ?>"></label><label>Category<select name="destination_path"><?= category_options_markup($modelCategories, (int) $model['library_id'], (string) ($model['category_path'] ?? '')) ?></select></label><div class="span-2 form-actions"><button class="button secondary">Move / rename folder</button></div></form><?php endif; ?></section></div>
<section class="panel"><div class="panel-header"><div><h2>Files</h2><p><?= count($files) ?> indexed items in <?= e((string) $model['relative_path']) ?></p></div></div><div class="table-wrap"><table><thead><tr><th>File</th><th>Type</th><th>Size</th><th>Hash</th><th>Status</th><th></th></tr></thead><tbody><?php foreach ($files as $file): ?><tr class="<?= $file['missing_at'] ? 'row-muted' : '' ?>"><td><a class="table-file-link" href="?page=file&id=<?= (int) $file['id'] ?>"><strong><?= e((string) $file['filename']) ?></strong><small><?= e((string) $file['relative_path']) ?></small></a></td><td><?= e(strtoupper((string) $file['extension'])) ?></td><td><?= e(human_bytes($file['size_bytes'])) ?></td><td><code><?= e(substr((string) $file['sha256'], 0, 12)) ?></code><?php if ((int) $file['duplicate_count'] > 1): ?><span class="badge badge-warning"><?= (int) $file['duplicate_count'] ?> copies</span><?php endif; ?></td><td><?= $file['missing_at'] ? status_badge('missing') : ($file['is_primary'] ? '<span class="badge badge-info">Primary</span>' : '<span class="badge badge-neutral">Indexed</span>') ?></td><td><div class="inline-actions"><?php if (!$file['missing_at'] && in_array((string) $file['extension'], mesh_supported_extensions(), true)): ?><a class="button secondary small" href="?page=model&id=<?= $modelId ?>#viewer">View</a><?php endif; ?><?php if (!$file['missing_at'] && in_array(mb_strtolower((string) $file['extension']), model_to_3mf_supported_extensions(), true) && user_has_permission($user, 'upload_models')): ?><a class="button secondary small" href="?page=file&id=<?= (int) $file['id'] ?>&convert=1">Convert to 3MF</a><?php endif; ?><?php if (!$file['missing_at'] && mb_strtolower((string) $file['extension']) === '3mf'): ?><a class="button primary small" href="<?= e(bambu_studio_launch_url((int) $file['id'], (string) $file['filename'])) ?>" title="Open this 3MF project in Bambu Studio">Open in Bambu Studio</a><?php endif; ?><?php if (!$file['missing_at']): ?><a class="button secondary small" href="file.php?id=<?= (int) $file['id'] ?>"><?= mb_strtolower((string) $file['extension']) === '3mf' ? 'Download' : 'Download to open' ?></a><?php endif; ?></div></td></tr><?php endforeach; ?></tbody></table></div></section>
<?php endif; ?>
<?php elseif ($page === 'file'):
    $fileId = (int) ($_GET['id'] ?? 0);
    $file = $fileId > 0 ? db_one(
        'SELECT mf.*, m.name AS model_name, m.relative_path AS model_path, m.geometry_stats, m.library_id, l.name AS library_name, l.root_path, l.mode FROM model_files mf JOIN models m ON m.id = mf.model_id JOIN libraries l ON l.id = m.library_id WHERE mf.id = :id AND mf.missing_at IS NULL AND m.missing_at IS NULL',
        ['id' => $fileId]
    ) : null;
?>
<?php if ($file === null): ?>
<section class="panel empty-state"><strong>File not found</strong><p>The selected file may have been moved, deleted, or not indexed yet.</p><a class="button secondary" href="?page=browser">Back to File Manager</a></section>
<?php else:
    $fileMetadata = filesystem_display_metadata($file, (string) $file['relative_path'], (string) ($file['modified_at'] ?? $file['updated_at'] ?? ''));
    $geometryStats = json_decode((string) ($file['geometry_stats'] ?? '{}'), true);
    if (!is_array($geometryStats)) $geometryStats = [];
    $standaloneFile = str_starts_with((string) $file['model_path'], '@file/');
    $folderPath = $standaloneFile ? relative_parent_path((string) $file['relative_path']) : relative_parent_path((string) $file['model_path']);
    $fileAbsolutePath = realpath(safe_join((string) $file['root_path'], (string) $file['relative_path']));
    $pdfPageCount = file_preview_kind($file) === 'pdf' && is_string($fileAbsolutePath) ? pdf_page_count($fileAbsolutePath) : null;
    $svgInfo = null;
    $svgInfoError = '';
    if (file_preview_kind($file) === 'svg' && is_string($fileAbsolutePath)) {
        try { $svgInfo = svg_document_info($fileAbsolutePath); }
        catch (Throwable $svgException) { $svgInfoError = $svgException->getMessage(); }
    }
    $layerlingInfo = [];
    $libraryRoot = realpath((string) $file['root_path']);
    if (file_preview_kind($file) === 'layerling' && is_string($fileAbsolutePath) && is_string($libraryRoot)
        && str_starts_with($fileAbsolutePath, rtrim($libraryRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)
        && is_file($fileAbsolutePath) && is_readable($fileAbsolutePath)) {
        try { $layerlingInfo = layerling_basic_metadata($fileAbsolutePath); }
        catch (Throwable $exception) { $layerlingInfo = []; }
    }
    $conversionMetadata = json_decode((string) ($file['conversion_metadata'] ?? '{}'), true);
    if (!is_array($conversionMetadata)) $conversionMetadata = [];
    $fileFallbackReturn = browser_query_url((int) $file['library_id'], $folderPath, 'details', '', 'name', 'asc') . '&focus=file:' . $fileId;
    $fileReturnUrl = safe_browser_return_url((string) ($_GET['return'] ?? ''), $fileFallbackReturn);
    $bambuLaunchUrl = mb_strtolower((string) $file['extension']) === '3mf'
        ? bambu_studio_launch_url($fileId, (string) $file['filename'])
        : '';
    $convertTo3mfAvailable = in_array(mb_strtolower((string) $file['extension']), model_to_3mf_supported_extensions(), true)
        && in_array((string) $file['mode'], ['managed', 'imported'], true)
        && user_has_permission($user, 'upload_models');
    $filamentUsage = file_filament_usage($file);
    $editableMeshMetadata = in_array(strtolower((string) $file['extension']), ['stl', '3mf', 'lyl'], true);
    $fileUserMetadata = $editableMeshMetadata ? db_one('SELECT * FROM model_file_metadata WHERE model_file_id = :id', ['id' => $fileId]) : null;
    if ($editableMeshMetadata && $fileUserMetadata === null) {
        $fileUserMetadata = [
            'display_title' => '', 'description' => '', 'creator_name' => '', 'source_url' => '', 'license_identifier' => '',
            'tags' => '', 'project_name' => '', 'notes' => '', 'favorite' => false, 'status' => 'ready', 'material' => '',
            'nozzle_size_mm' => '', 'layer_height_mm' => '', 'infill_percent' => '', 'supports' => null, 'orientation' => '',
            'preferred_printer_id' => null, 'print_profile_notes' => '',
        ];
    }
    $metadataPrinters = $editableMeshMetadata ? db_all('SELECT id, name, manufacturer, model FROM printers WHERE active = TRUE ORDER BY name') : [];
?>
<div class="file-preview-page" data-property-page>
<section class="panel file-preview-main"><div class="panel-header"><div><span class="eyebrow"><?= e((string) $file['library_name']) ?><?= $standaloneFile ? ' / Standalone file' : ' / ' . e((string) $file['model_name']) ?></span><h2><?= e((string) $file['filename']) ?></h2><p>Preview the file and inspect its properties without downloading it.</p></div><div class="toolbar-actions"><a class="button secondary" href="<?= e($fileReturnUrl) ?>" data-return-to-file-manager>← Back to File Manager</a><?php if (file_preview_kind($file) === 'svg' && in_array((string) $file['mode'], ['managed','imported'], true) && user_has_permission($user, 'upload_models')): ?><button type="button" class="button secondary" data-open-svg-convert>Convert to STL</button><?php endif; ?><?php if (file_preview_kind($file) === 'image' && in_array(strtolower((string) $file['extension']), image_vector_supported_extensions(), true) && in_array((string) $file['mode'], ['managed','imported'], true) && user_has_permission($user, 'upload_models')): ?><button type="button" class="button secondary" data-open-image-vector>Convert to SVG</button><?php endif; ?><?php if ($convertTo3mfAvailable): ?><button type="button" class="button primary" data-dialog-open="model-to-3mf-dialog">Convert to 3MF</button><?php endif; ?><?php if ($bambuLaunchUrl !== ''): ?><a class="button primary" href="<?= e($bambuLaunchUrl) ?>" title="Your browser may ask for permission to open Bambu Studio">Open in Bambu Studio</a><?php endif; ?><a class="button <?= $bambuLaunchUrl !== '' || $convertTo3mfAvailable ? 'secondary' : 'primary' ?>" href="file.php?id=<?= $fileId ?>"><?= $bambuLaunchUrl !== '' ? 'Download' : 'Download to open' ?></a></div></div><?php if ($bambuLaunchUrl !== ''): ?><div class="callout info"><strong>Desktop app available</strong><p>Open in Bambu Studio sends this 3MF project directly to the installed desktop application. Your browser may ask you to approve the first launch.</p></div><?php elseif ($convertTo3mfAvailable): ?><div class="callout info"><strong>Create a Bambu Studio-ready 3MF</strong><p>The source <?= e(strtoupper((string) $file['extension'])) ?> remains unchanged. Convert it to create an indexed 3MF beside the original file.</p></div><?php elseif (in_array(mb_strtolower((string) $file['extension']), ['stl', 'step', 'stp'], true)): ?><div class="callout info"><strong>Open with your system application</strong><p>Download the file, then open the completed download. Windows will use the application associated with this file type.</p></div><?php endif; ?><div class="file-preview-stage"><?= file_preview_markup($file, 'full-file-preview') ?></div><?php if ($svgInfoError !== ''): ?><div class="callout warning"><strong>SVG inspection warning</strong><p><?= e($svgInfoError) ?></p></div><?php endif; ?></section>
<aside class="panel file-properties-panel"><div class="panel-header"><div><h2>Properties</h2><p>Indexed and filesystem information</p></div></div><section class="filament-usage-panel"><h3>Estimated filament usage</h3><p data-filament-usage-label><?= e(filament_usage_label($filamentUsage)) ?></p><p class="muted">Slicer estimates depend on print settings and material. When slicer data is missing, supported closed meshes get a rough 15% infill estimate using PLA and a 0.8 mm shell, without supports or purge waste. Non-printable files can be left blank.</p><?php if (user_has_permission($user, 'manage_models') && in_array($file['mode'], ['managed','imported'], true)): ?><form class="form-stack" data-filament-usage-form action="filament-usage.php?id=<?= $fileId ?>" method="post"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><label>Manual estimate (grams)<input name="grams" type="number" min="0" max="1000000" step="0.001" value="<?= $filamentUsage['source'] === 'Manual estimate' ? e((string)$filamentUsage['grams']) : '' ?>" placeholder="Use automatic estimate"></label><small>Leave blank and save to use the automatic estimate again. Enter the total for this file, including supports or purge material if needed.</small><p data-filament-save-status role="status"></p><button class="button secondary" type="submit">Save filament estimate</button></form><?php endif; ?></section><dl class="property-list"><div><dt>Name</dt><dd><?= e((string) $file['filename']) ?></dd></div><div><dt>Type</dt><dd><?= e(strtoupper((string) ($file['extension'] ?: 'File'))) ?></dd></div><div><dt>Size</dt><dd><?= e(human_bytes($file['size_bytes'])) ?></dd></div><?php if (!$standaloneFile): ?><div><dt>Model</dt><dd><a href="?page=model&id=<?= (int) $file['model_id'] ?>"><?= e((string) $file['model_name']) ?></a></dd></div><?php endif; ?><div><dt>Folder</dt><dd><?= e($folderPath === '' ? 'Library root' : $folderPath) ?></dd></div><div><dt>Modified</dt><dd><?= e((string) $fileMetadata['modified']) ?> UTC</dd></div><div><dt>Owner</dt><dd><?= e((string) $fileMetadata['owner']) ?></dd></div><div><dt>Permissions</dt><dd><code><?= e((string) $fileMetadata['permissions']) ?></code></dd></div><div><dt>SHA-256</dt><dd><code class="property-hash"><?= e((string) ($file['sha256'] ?: 'Not calculated')) ?></code></dd></div><?php if ($editableMeshMetadata && is_valid_http_url((string) ($fileUserMetadata['source_url'] ?? ''))): ?><div><dt>Source URL</dt><dd class="property-link-row"><a href="<?= e((string) $fileUserMetadata['source_url']) ?>" target="_blank" rel="noopener noreferrer"><?= e((string) $fileUserMetadata['source_url']) ?></a><a class="button secondary small" href="<?= e((string) $fileUserMetadata['source_url']) ?>" target="_blank" rel="noopener noreferrer">Visit</a></dd></div><?php endif; ?><?php if (file_preview_kind($file) === 'layerling'): ?><?php foreach (['design_name'=>'Design name','version'=>'LYL format version','layerling_version'=>'Layerling version','modified_at'=>'Project modified','object_count'=>'Scene objects','triangle_count'=>'Saved mesh triangles','dimensions_label'=>'Estimated dimensions (W × D × H)'] as $key => $label): ?><div><dt><?= e($label) ?></dt><dd><?= isset($layerlingInfo[$key]) ? e((string) $layerlingInfo[$key]) : 'Not available' ?></dd></div><?php endforeach; ?><?php endif; ?><?php if ($pdfPageCount !== null): ?><div><dt>Pages</dt><dd><?= number_format($pdfPageCount) ?></dd></div><?php endif; ?><?php if (is_array($svgInfo)): ?><?php if (!empty($svgInfo['width']) || !empty($svgInfo['height'])): ?><div><dt>SVG dimensions</dt><dd><?= e((string) ($svgInfo['width'] ?? 'auto')) ?> × <?= e((string) ($svgInfo['height'] ?? 'auto')) ?></dd></div><?php endif; ?><?php if (!empty($svgInfo['view_box_label'])): ?><div><dt>ViewBox</dt><dd><code><?= e((string) $svgInfo['view_box_label']) ?></code></dd></div><?php endif; ?><div><dt>Drawable shapes</dt><dd><?= number_format((int) $svgInfo['drawable_count']) ?></dd></div><?php endif; ?><?php if (!empty($conversionMetadata['type'])): ?><div><dt>Generated by</dt><dd><?= e((string) $conversionMetadata['type']) ?></dd></div><?php if (!empty($conversionMetadata['source_filename'])): ?><div><dt>Converted from</dt><dd><?= e((string) $conversionMetadata['source_filename']) ?></dd></div><?php endif; ?><?php endif; ?><?php if (file_preview_kind($file) === 'mesh' && $geometryStats !== []): ?><div><dt>Triangles</dt><dd><?= number_format((int) ($geometryStats['triangle_count'] ?? 0)) ?></dd></div><?php if (!empty($geometryStats['dimensions'])): ?><div><dt>Dimensions</dt><dd><?= e(implode(' × ', array_map(static fn($value) => number_format((float) $value, 2), $geometryStats['dimensions']))) ?> units</dd></div><?php endif; ?><?php endif; ?></dl><div class="stacked-actions"><?php if (!$standaloneFile): ?><a class="button secondary" href="?page=model&id=<?= (int) $file['model_id'] ?>">Open model properties</a><?php endif; ?><?php if ($bambuLaunchUrl !== ''): ?><a class="button primary" href="<?= e($bambuLaunchUrl) ?>">Open in Bambu Studio</a><?php endif; ?><a class="button <?= $bambuLaunchUrl !== '' ? 'secondary' : 'primary' ?>" href="file.php?id=<?= $fileId ?>"><?= $bambuLaunchUrl !== '' ? 'Download file' : 'Download to open' ?></a></div></aside>
</div>
<?php if ($convertTo3mfAvailable): ?>
<dialog class="modal-dialog" id="model-to-3mf-dialog" <?= isset($_GET['convert']) ? 'data-auto-open-dialog' : '' ?>>
<form method="post" class="form-stack" data-model-conversion-form>
<input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
<input type="hidden" name="action" value="convert_model_to_3mf">
<input type="hidden" name="file_id" value="<?= $fileId ?>">
<div class="dialog-header"><div><span class="eyebrow"><?= e(strtoupper((string) $file['extension'])) ?> to 3MF</span><h2>Convert model to 3MF</h2><p>Create a Bambu Studio-ready 3MF beside the original file.</p></div><button type="button" class="icon-button" data-dialog-close aria-label="Close">×</button></div>
<div class="callout info"><strong>The source file remains unchanged</strong><p>The new 3MF contains the model geometry in millimetres. Printer, plate, filament, and slicing profiles are selected after opening it in Bambu Studio.</p></div>
<label>Output filename<input name="output_filename" value="<?= e((string) pathinfo((string) $file['filename'], PATHINFO_FILENAME) . '.3mf') ?>" required></label>
<?php if (in_array(mb_strtolower((string) $file['extension']), ['step', 'stp'], true)): ?>
<label>STEP surface detail<select name="step_detail"><option value="standard">Standard, faster</option><option value="fine" selected>Fine, recommended</option><option value="extra">Extra fine, slower and larger</option></select><small>Curved CAD surfaces are triangulated before they are written to 3MF.</small></label>
<?php else: ?><input type="hidden" name="step_detail" value="fine"><?php endif; ?>
<label>If the filename already exists<select name="conflict_mode"><option value="rename">Keep both with a unique name</option><option value="replace">Replace the existing 3MF</option><option value="cancel">Cancel the conversion</option></select></label>
<div class="dialog-actions"><button type="button" class="button secondary" data-dialog-close>Cancel</button><button type="submit" class="button primary" data-model-conversion-submit>Convert to 3MF</button></div>
</form>
</dialog>
<?php endif; ?>
<?php if ($editableMeshMetadata): ?>
<section class="panel mesh-metadata-panel"><div class="panel-header"><div><h2>PrintPilot metadata</h2><p>Add searchable descriptive and print information without modifying the original <?= e(strtoupper((string) $file['extension'])) ?> file.</p></div><?php if (database_boolean($fileUserMetadata['favorite'] ?? false)): ?><span class="badge badge-warning">★ Favorite</span><?php endif; ?></div>
<form method="post" class="form-stack"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="update_file_metadata"><input type="hidden" name="file_id" value="<?= $fileId ?>"><input type="hidden" name="return_url" value="<?= e($fileReturnUrl) ?>"><div class="form-grid"><label class="span-2">Display title<input name="display_title" value="<?= e((string) ($fileUserMetadata['display_title'] ?? '')) ?>" placeholder="Friendly title for this file"></label><label>Creator / Designer<input name="creator_name" value="<?= e((string) ($fileUserMetadata['creator_name'] ?? '')) ?>"></label><label>License<input name="license_identifier" value="<?= e((string) ($fileUserMetadata['license_identifier'] ?? '')) ?>" placeholder="CC-BY-4.0"></label><label class="span-2">Source URL<div class="input-action-row"><input name="source_url" type="url" inputmode="url" placeholder="https://example.com/model" value="<?= e((string) ($fileUserMetadata['source_url'] ?? '')) ?>"><?php if (is_valid_http_url((string) ($fileUserMetadata['source_url'] ?? ''))): ?><a class="button secondary" href="<?= e((string) $fileUserMetadata['source_url']) ?>" target="_blank" rel="noopener noreferrer">Visit</a><?php endif; ?></div><small>Where this model originally came from. Visit opens the source in a new tab.</small></label><label>Project / Category<input name="project_name" value="<?= e((string) ($fileUserMetadata['project_name'] ?? '')) ?>"></label><label>Status<select name="metadata_status"><?php foreach (['ready'=>'Ready','needs_review'=>'Needs review','test_printed'=>'Test printed','approved'=>'Approved','archived'=>'Archived'] as $value=>$label): ?><option value="<?= e($value) ?>" <?= (string) ($fileUserMetadata['status'] ?? 'ready') === $value ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></label><label class="span-2">Tags<input name="tags" value="<?= e((string) ($fileUserMetadata['tags'] ?? '')) ?>" placeholder="bracket, electronics, workshop"></label><label class="span-2">Description<textarea name="description" rows="3"><?= e((string) ($fileUserMetadata['description'] ?? '')) ?></textarea></label></div>
<div class="panel-header compact-header"><div><h3>Print settings</h3><p>Optional preferred settings for this specific model file.</p></div></div><div class="form-grid"><label>Material<input name="material" value="<?= e((string) ($fileUserMetadata['material'] ?? '')) ?>" placeholder="PLA, PETG, ABS"></label><label>Preferred printer<select name="preferred_printer_id"><option value="">Any printer</option><?php foreach ($metadataPrinters as $printer): ?><option value="<?= (int) $printer['id'] ?>" <?= (int) ($fileUserMetadata['preferred_printer_id'] ?? 0) === (int) $printer['id'] ? 'selected' : '' ?>><?= e((string) $printer['name']) ?></option><?php endforeach; ?></select></label><label>Nozzle size (mm)<input name="nozzle_size_mm" type="number" min="0.1" max="5" step="0.01" value="<?= e((string) ($fileUserMetadata['nozzle_size_mm'] ?? '')) ?>"></label><label>Layer height (mm)<input name="layer_height_mm" type="number" min="0.01" max="5" step="0.01" value="<?= e((string) ($fileUserMetadata['layer_height_mm'] ?? '')) ?>"></label><label>Infill (%)<input name="infill_percent" type="number" min="0" max="100" step="1" value="<?= e((string) ($fileUserMetadata['infill_percent'] ?? '')) ?>"></label><label>Supports<select name="supports"><option value="" <?= ($fileUserMetadata['supports'] ?? null) === null ? 'selected' : '' ?>>Not specified</option><option value="yes" <?= ($fileUserMetadata['supports'] ?? null) !== null && database_boolean($fileUserMetadata['supports']) ? 'selected' : '' ?>>Yes</option><option value="no" <?= ($fileUserMetadata['supports'] ?? null) !== null && !database_boolean($fileUserMetadata['supports']) ? 'selected' : '' ?>>No</option></select></label><label class="span-2">Orientation<input name="orientation" value="<?= e((string) ($fileUserMetadata['orientation'] ?? '')) ?>" placeholder="Flat on back, face down, 45°"></label><label class="span-2">Print profile notes<textarea name="print_profile_notes" rows="3"><?= e((string) ($fileUserMetadata['print_profile_notes'] ?? '')) ?></textarea></label><label class="span-2">Private notes<textarea name="notes" rows="3"><?= e((string) ($fileUserMetadata['notes'] ?? '')) ?></textarea></label></div><label class="checkbox-row"><input type="checkbox" name="favorite" value="1" <?= database_boolean($fileUserMetadata['favorite'] ?? false) ? 'checked' : '' ?>> Mark this file as a favorite</label><div class="form-actions"><button class="button primary" type="submit">Save metadata</button></div></form>
</section>
<?php endif; ?>
<?php if (file_preview_kind($file) === 'svg' && in_array((string) $file['mode'], ['managed','imported'], true) && user_has_permission($user, 'upload_models') && is_array($svgInfo)): ?>
<dialog class="modal-dialog svg-convert-dialog" data-svg-convert-dialog><form method="post" class="form-stack"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="preview_svg_conversion"><input type="hidden" name="file_id" value="<?= $fileId ?>"><div class="dialog-header"><div><h2>Convert SVG to STL</h2><p>Create a printable 3D extrusion while preserving the original SVG.</p></div><button type="button" class="icon-button" data-dialog-close aria-label="Close">×</button></div>
<div class="form-grid"><label>Extrusion height (mm)<input name="height" type="number" min="0.1" max="1000" step="0.1" value="<?= e((string) setting_value('svg.default_extrusion_height_mm','3')) ?>" required></label><label>Base thickness (mm)<input name="base_thickness" type="number" min="0" max="1000" step="0.1" value="0"></label><label>Scale<input name="scale" type="number" min="0.001" max="1000" step="0.01" value="1" required></label><label>Source units<select name="units"><option value="svg">SVG / pixels at 96 DPI</option><option value="mm">1 SVG unit = 1 mm</option><option value="cm">1 SVG unit = 1 cm</option><option value="in">1 SVG unit = 1 inch</option></select></label><label>Curve resolution<input name="resolution" type="number" min="8" max="720" step="1" value="<?= e((string) setting_value('svg.default_curve_resolution','96')) ?>"></label><label>Outline wall thickness (mm)<input name="wall_thickness" type="number" min="0.1" max="100" step="0.1" value="1.2"></label></div>
<label class="checkbox-row"><input type="checkbox" name="center" value="1" checked> Center the result around the origin</label><label class="checkbox-row"><input type="checkbox" name="outline_only" value="1"> Convert outlines instead of filled areas</label>
<?php if (!empty($svgInfo['selection_candidates'])): ?><fieldset class="svg-element-selection"><legend>Paths and layers</legend><p>Leave everything unselected to convert the whole SVG. Select named items to convert only those paths or groups.</p><div class="svg-element-grid"><?php foreach ($svgInfo['selection_candidates'] as $candidate): ?><label class="checkbox-row"><input type="checkbox" name="selected_elements[]" value="<?= e((string) $candidate['id']) ?>"> <?= e((string) $candidate['label']) ?></label><?php endforeach; ?></div></fieldset><?php endif; ?>
<?php if (!empty($svgInfo['warnings'])): ?><div class="callout warning"><strong>Conversion notes</strong><ul><?php foreach ($svgInfo['warnings'] as $warning): ?><li><?= e((string) $warning) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
<div class="dialog-actions"><button type="button" class="button secondary" data-dialog-close>Cancel</button><button class="button primary" type="submit">Generate 3D preview</button></div></form></dialog>
<?php endif; ?>
<?php if (file_preview_kind($file) === 'image' && in_array(strtolower((string) $file['extension']), image_vector_supported_extensions(), true) && in_array((string) $file['mode'], ['managed','imported'], true) && user_has_permission($user, 'upload_models')): ?>
<dialog class="modal-dialog image-vector-dialog" data-image-vector-dialog><form method="post" class="form-stack"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="preview_image_vectorization"><input type="hidden" name="file_id" value="<?= $fileId ?>"><div class="dialog-header"><div><h2>Convert image to SVG</h2><p>Trace the raster image into editable vector paths while preserving the original file.</p></div><button type="button" class="icon-button" data-dialog-close aria-label="Close">×</button></div>
<div class="form-grid"><label>Tracing mode<select name="mode"><option value="silhouette">Black and white silhouette</option><option value="grayscale">Grayscale layers</option><option value="color">Multi-color layers</option></select></label><label>Threshold (%)<input name="threshold" type="number" min="1" max="99" step="1" value="<?= e((string) setting_value('image_vector.default_threshold','55')) ?>"></label><label>Smoothing<input name="smoothing" type="number" min="0" max="5" step="1" value="1"></label><label>Noise removal (pixels)<input name="noise_removal" type="number" min="0" max="10000" step="1" value="8"></label><label>Corner sharpness<input name="corner_sharpness" type="number" min="0" max="1.333" step="0.05" value="1"></label><label>Path simplification<input name="path_simplification" type="number" min="0" max="2" step="0.05" value="0.2"></label><label>Background tolerance (%)<input name="background_tolerance" type="number" min="0" max="100" step="1" value="12"></label><label>Transparency<select name="transparency"><option value="ignore">Ignore transparent pixels</option><option value="white">Fill with white</option><option value="black">Fill with black</option></select></label><label>Color count<input name="color_count" type="number" min="2" max="16" step="1" value="<?= e((string) setting_value('image_vector.default_color_count','6')) ?>"></label><label>Grayscale levels<input name="grayscale_levels" type="number" min="2" max="8" step="1" value="4"></label><label>Maximum trace dimension<input name="max_dimension" type="number" min="128" max="4096" step="128" value="<?= e((string) setting_value('image_vector.default_max_dimension','2048')) ?>"></label></div>
<label class="checkbox-row"><input type="checkbox" name="remove_background" value="1"> Remove the background using the top-left pixel as the sample</label><label class="checkbox-row"><input type="checkbox" name="invert" value="1"> Invert light and dark areas</label>
<div class="callout info"><strong>Best results</strong><p>Logos, line art, icons, and high-contrast silhouettes produce cleaner SVG paths than photographs or gradients.</p></div>
<div class="dialog-actions"><button type="button" class="button secondary" data-dialog-close>Cancel</button><button class="button primary" type="submit">Generate SVG preview</button></div></form></dialog>
<?php endif; ?>
<?php endif; ?>
<?php elseif ($page === 'image-vectorize'):
    $imageVectorToken = trim((string) ($_GET['token'] ?? ''));
    try {
        $imageVector = image_vector_read_preview($imageVectorToken, (int) $user['id'], (string) ($user['role'] ?? '') === 'owner');
    } catch (Throwable $exception) {
        $imageVector = null;
        $imageVectorError = $exception->getMessage();
    }
?>
<?php if (!is_array($imageVector)): ?><section class="panel empty-state"><strong>Image tracing preview unavailable</strong><p><?= e((string) ($imageVectorError ?? 'The preview could not be loaded.')) ?></p><a class="button secondary" href="?page=browser">Return to File Manager</a></section>
<?php else: ?><div class="image-vector-preview-page"><section class="panel"><div class="panel-header"><div><span class="eyebrow">Image to SVG conversion</span><h2><?= e((string) $imageVector['suggested_filename']) ?></h2><p>Compare the source image with the generated vector before saving it.</p></div><a class="button secondary" href="?page=file&id=<?= (int) $imageVector['source_file_id'] ?>&vectorize=1">Adjust settings</a></div><div class="image-vector-comparison"><figure><figcaption>Original image</figcaption><div class="image-vector-stage"><img src="file.php?id=<?= (int) $imageVector['source_file_id'] ?>&inline=1" alt="Original source image"></div></figure><figure><figcaption>Generated SVG</figcaption><div class="image-vector-stage checkerboard"><iframe src="image-vector-preview.php?token=<?= e($imageVectorToken) ?>" title="Generated SVG preview" sandbox></iframe></div></figure></div></section><aside class="panel file-properties-panel"><div class="panel-header"><div><h2>Save SVG</h2><p>The original image remains unchanged.</p></div></div><dl class="property-list"><div><dt>Source</dt><dd><?= e((string) $imageVector['source_filename']) ?></dd></div><div><dt>Mode</dt><dd><?= e(ucfirst((string) $imageVector['options']['mode'])) ?></dd></div><div><dt>Layers</dt><dd><?= number_format((int) $imageVector['layer_count']) ?></dd></div><div><dt>Drawable paths</dt><dd><?= number_format((int) $imageVector['drawable_count']) ?></dd></div><div><dt>Trace size</dt><dd><?= e(implode(' × ', array_map('strval', (array) $imageVector['source_dimensions']))) ?> px</dd></div><div><dt>Background removal</dt><dd><?= !empty($imageVector['options']['remove_background']) ? 'Enabled' : 'Disabled' ?></dd></div></dl><form method="post" class="form-stack"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="save_image_vectorization"><input type="hidden" name="token" value="<?= e($imageVectorToken) ?>"><label>Output filename<input name="output_filename" value="<?= e((string) $imageVector['suggested_filename']) ?>" required></label><label>Existing filename<select name="conflict_mode"><option value="rename">Keep both with a unique name</option><option value="replace">Replace existing SVG</option><option value="cancel">Cancel when a conflict exists</option></select></label><button class="button primary">Save SVG</button></form><form method="post" class="stacked-actions"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="cancel_image_vectorization"><input type="hidden" name="token" value="<?= e($imageVectorToken) ?>"><button class="button secondary">Cancel conversion</button></form></aside></div><?php endif; ?>
<?php elseif ($page === 'svg-convert'):
    $conversionToken = trim((string) ($_GET['token'] ?? ''));
    try {
        $conversion = svg_read_conversion($conversionToken, (int) $user['id'], (string) ($user['role'] ?? '') === 'owner');
        $conversionMesh = load_mesh((string) $conversion['stl_path'], 'stl', 250000);
        $conversionTriangles = count($conversionMesh['triangles']);
        $conversionDimensions = [
            (float) $conversionMesh['bounds']['max'][0] - (float) $conversionMesh['bounds']['min'][0],
            (float) $conversionMesh['bounds']['max'][1] - (float) $conversionMesh['bounds']['min'][1],
            (float) $conversionMesh['bounds']['max'][2] - (float) $conversionMesh['bounds']['min'][2],
        ];
    } catch (Throwable $exception) {
        $conversion = null;
        $conversionError = $exception->getMessage();
    }
?>
<?php if (!is_array($conversion)): ?><section class="panel empty-state"><strong>SVG conversion preview unavailable</strong><p><?= e((string) ($conversionError ?? 'The preview could not be loaded.')) ?></p><a class="button secondary" href="?page=browser">Return to File Manager</a></section>
<?php else: ?><div class="file-preview-page"><section class="panel file-preview-main"><div class="panel-header"><div><span class="eyebrow">SVG to STL conversion</span><h2><?= e((string) $conversion['suggested_filename']) ?></h2><p>Inspect the generated 3D model before saving it beside the original SVG.</p></div></div><div class="file-preview-stage"><div class="model-viewer file-preview-viewer full-file-preview" data-geometry-url="svg-conversion-geometry.php?token=<?= e($conversionToken) ?>"><div class="viewer-stage"><canvas aria-label="Generated STL preview"></canvas><div class="viewer-message" data-viewer-message>Loading generated STL…</div></div><div class="viewer-controls" role="toolbar" aria-label="3D preview controls"><button type="button" class="button secondary small" data-viewer-fit>Fit to view</button><button type="button" class="button secondary small" data-viewer-reset>Reset view</button><button type="button" class="button secondary small" data-viewer-spin>Auto rotate</button><button type="button" class="button secondary small" data-viewer-two-sided>Two-sided</button><button type="button" class="button secondary small" data-viewer-fullscreen>Full screen</button></div></div></div></section><aside class="panel file-properties-panel"><div class="panel-header"><div><h2>Save STL</h2><p>The original SVG remains unchanged.</p></div></div><dl class="property-list"><div><dt>Source</dt><dd><?= e((string) $conversion['source_filename']) ?></dd></div><div><dt>Triangles</dt><dd><?= number_format($conversionTriangles) ?></dd></div><div><dt>Dimensions</dt><dd><?= e(implode(' × ', array_map(static fn(float $v): string => number_format($v, 2), $conversionDimensions))) ?> mm</dd></div><div><dt>Extrusion</dt><dd><?= e((string) $conversion['options']['height']) ?> mm</dd></div><div><dt>Scale</dt><dd><?= e((string) $conversion['options']['scale']) ?></dd></div><div><dt>Mode</dt><dd><?= !empty($conversion['options']['outline_only']) ? 'Outline' : 'Filled shapes' ?></dd></div></dl><form method="post" class="form-stack"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="save_svg_conversion"><input type="hidden" name="token" value="<?= e($conversionToken) ?>"><label>Output filename<input name="output_filename" value="<?= e((string) $conversion['suggested_filename']) ?>" required></label><label>Existing filename<select name="conflict_mode"><option value="rename">Keep both with a unique name</option><option value="replace">Replace existing STL</option><option value="cancel">Cancel when a conflict exists</option></select></label><button class="button primary">Save STL</button></form><form method="post" class="stacked-actions"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="cancel_svg_conversion"><input type="hidden" name="token" value="<?= e($conversionToken) ?>"><button class="button secondary">Cancel conversion</button></form></aside></div><?php endif; ?>
<?php elseif ($page === 'browser'):
    $libraries = db_all('SELECT id, name, root_path, mode FROM libraries ORDER BY name');
    $selectedLibraryId = (int) ($_GET['library_id'] ?? 0);
    if ($selectedLibraryId <= 0 && $libraries !== []) $selectedLibraryId = (int) $libraries[0]['id'];
    $selectedLibrary = null;
    foreach ($libraries as $candidateLibrary) if ((int) $candidateLibrary['id'] === $selectedLibraryId) $selectedLibrary = $candidateLibrary;
    $currentPath = normalize_library_relative_path((string) ($_GET['path'] ?? ''));
    $defaultBrowserView = (string) setting_value('file_manager.default_view', 'details');
    if ($defaultBrowserView === 'list') $defaultBrowserView = 'details';
    $requestedBrowserView = (string) ($_GET['view'] ?? $defaultBrowserView);
    if ($requestedBrowserView === 'list') $requestedBrowserView = 'details';
    $browserView = in_array($requestedBrowserView, ['details', 'grid', 'compact'], true) ? $requestedBrowserView : 'details';
    $browserSearch = trim((string) ($_GET['q'] ?? ''));
    $defaultBrowserSort = (string) setting_value('file_manager.default_sort', 'name');
    $browserSort = in_array((string) ($_GET['sort'] ?? $defaultBrowserSort), ['name', 'size', 'type', 'owner', 'mode', 'modified'], true) ? (string) ($_GET['sort'] ?? $defaultBrowserSort) : 'name';
    $defaultBrowserDirection = (string) setting_value('file_manager.default_direction', 'asc');
    $browserDirection = in_array((string) ($_GET['direction'] ?? $defaultBrowserDirection), ['asc', 'desc'], true) ? (string) ($_GET['direction'] ?? $defaultBrowserDirection) : 'asc';
    $showBrowserOwner = setting_bool('file_manager.show_owner', true);
    $showBrowserPermissions = setting_bool('file_manager.show_permissions', true);
    $previewPaneDefault = setting_bool('file_manager.preview_pane_default', true);
?>
<?php if ($selectedLibrary === null): ?>
<section class="panel empty-state"><strong>No model libraries configured</strong><p>Add a model library before using File Manager.</p><a class="button primary" href="?page=libraries">Add a library</a></section>
<?php else:
    $currentCategory = $currentPath === '' ? null : category_by_path($selectedLibraryId, $currentPath);
    if ($currentPath !== '' && $currentCategory === null) { $currentPath = ''; }
    $allCategories = category_select_options($selectedLibraryId);
    $currentCategoryId = $currentCategory === null ? null : (int) $currentCategory['id'];
    // Model folders are terminal File Manager items. Legacy model_id URLs remain at the parent category.
    $openModelId = 0;
    $openModel = null;
    if ($openModel !== null) {
        $modelParent = relative_parent_path((string) $openModel['relative_path']);
        if ($modelParent !== $currentPath) {
            $currentPath = $modelParent;
            $currentCategory = $currentPath === '' ? null : category_by_path($selectedLibraryId, $currentPath);
            $currentCategoryId = $currentCategory === null ? null : (int) $currentCategory['id'];
        }
    }
    $childCategories = [];
    $folderModels = [];
    $folderFiles = [];
    $standaloneFiles = [];
    $pendingUploads = [];
    if ($openModel !== null) {
        $fileParams = ['model_id' => (int) $openModel['id']];
        $fileWhere = 'model_id = :model_id AND missing_at IS NULL';
        if ($browserSearch !== '') { $fileWhere .= ' AND filename ILIKE :file_q'; $fileParams['file_q'] = '%' . $browserSearch . '%'; }
        $folderFiles = db_all('SELECT * FROM model_files WHERE ' . $fileWhere . ' ORDER BY is_preview DESC, is_primary DESC, filename', $fileParams);
    } else {
        $folderParams = ['library_id' => $selectedLibraryId];
        $folderWhere = $currentCategoryId === null ? 'c.parent_id IS NULL' : 'c.parent_id = :parent_id';
        if ($currentCategoryId !== null) $folderParams['parent_id'] = $currentCategoryId;
        if ($browserSearch !== '') { $folderWhere .= ' AND c.name ILIKE :folder_q'; $folderParams['folder_q'] = '%' . $browserSearch . '%'; }
        $childCategories = db_all("SELECT c.*, (SELECT COUNT(*) FROM categories cc WHERE cc.parent_id = c.id AND cc.missing_at IS NULL) AS category_count, (SELECT COUNT(*) FROM models mm WHERE mm.category_id = c.id AND mm.missing_at IS NULL) AS model_count, (SELECT COUNT(*) FROM model_files mf JOIN models mm ON mm.id = mf.model_id WHERE mm.library_id = c.library_id AND mf.missing_at IS NULL AND (mm.relative_path = c.relative_path OR mm.relative_path LIKE c.relative_path || '/%')) AS file_count, (SELECT COALESCE(SUM(mf.size_bytes),0) FROM model_files mf JOIN models mm ON mm.id = mf.model_id WHERE mm.library_id = c.library_id AND mf.missing_at IS NULL AND (mm.relative_path = c.relative_path OR mm.relative_path LIKE c.relative_path || '/%')) AS total_size FROM categories c WHERE c.library_id = :library_id AND c.missing_at IS NULL AND " . $folderWhere, $folderParams);
        $modelParams = ['library_id' => $selectedLibraryId];
        $modelWhere = $currentCategoryId === null ? 'm.category_id IS NULL' : 'm.category_id = :category_id';
        if ($currentCategoryId !== null) $modelParams['category_id'] = $currentCategoryId;
        if ($browserSearch !== '') { $modelWhere .= ' AND m.name ILIKE :model_q'; $modelParams['model_q'] = '%' . $browserSearch . '%'; }
        $folderModels = db_all("SELECT m.*, pf.id AS preview_id,
            (SELECT COUNT(*) FROM model_files mf WHERE mf.model_id = m.id AND mf.missing_at IS NULL) AS file_count,
            (SELECT COALESCE(SUM(mf.size_bytes),0) FROM model_files mf WHERE mf.model_id = m.id AND mf.missing_at IS NULL) AS total_size,
            (SELECT mf.id FROM model_files mf WHERE mf.model_id = m.id AND mf.missing_at IS NULL AND mf.extension IN ('stl','3mf','obj','ply') ORDER BY mf.is_primary DESC, CASE mf.extension WHEN '3mf' THEN 1 WHEN 'stl' THEN 2 WHEN 'obj' THEN 3 ELSE 4 END, mf.size_bytes ASC LIMIT 1) AS viewer_file_id,
            (SELECT mf.extension FROM model_files mf WHERE mf.model_id = m.id AND mf.missing_at IS NULL AND mf.extension IN ('stl','3mf','obj','ply') ORDER BY mf.is_primary DESC, CASE mf.extension WHEN '3mf' THEN 1 WHEN 'stl' THEN 2 WHEN 'obj' THEN 3 ELSE 4 END, mf.size_bytes ASC LIMIT 1) AS viewer_extension
            FROM models m LEFT JOIN model_files pf ON pf.id = m.preview_file_id AND pf.missing_at IS NULL WHERE m.library_id = :library_id AND m.missing_at IS NULL AND m.relative_path NOT LIKE '@file/%' AND " . $modelWhere, $modelParams);
        $looseParams = ['library_id' => $selectedLibraryId];
        $looseWhere = $currentCategoryId === null ? 'm.category_id IS NULL' : 'm.category_id = :category_id';
        if ($currentCategoryId !== null) $looseParams['category_id'] = $currentCategoryId;
        if ($browserSearch !== '') { $looseWhere .= ' AND mf.filename ILIKE :file_q'; $looseParams['file_q'] = '%' . $browserSearch . '%'; }
        $standaloneFiles = db_all("SELECT mf.*, m.id AS model_id, m.name AS model_name, m.relative_path AS model_path, m.library_id
            FROM model_files mf JOIN models m ON m.id = mf.model_id
            WHERE m.library_id = :library_id AND m.missing_at IS NULL AND mf.missing_at IS NULL
              AND m.relative_path LIKE '@file/%' AND " . $looseWhere . " ORDER BY mf.filename", $looseParams);
        $pendingRows = db_all(
            "SELECT ur.id, ur.stored_filename, ur.relative_path, ur.size_bytes, ur.status, ur.error_message, ur.created_at FROM upload_receipts ur WHERE ur.library_id = :library_id AND ur.status IN ('stored','pending') AND ur.created_at >= NOW() - INTERVAL '14 days' AND NOT EXISTS (SELECT 1 FROM model_files mf JOIN models m ON m.id = mf.model_id WHERE m.library_id = ur.library_id AND mf.relative_path = ur.relative_path AND mf.missing_at IS NULL AND m.missing_at IS NULL) ORDER BY ur.created_at DESC",
            ['library_id' => $selectedLibraryId]
        );
        foreach ($pendingRows as $pendingRow) {
            if (relative_parent_path((string) $pendingRow['relative_path']) !== $currentPath) continue;
            if ($browserSearch !== '' && stripos((string) $pendingRow['stored_filename'], $browserSearch) === false) continue;
            $pendingUploads[] = $pendingRow;
        }
    }
    foreach ($childCategories as &$categoryRow) {
        $metadata = filesystem_display_metadata($selectedLibrary, (string) $categoryRow['relative_path'], (string) ($categoryRow['updated_at'] ?? ''));
        $categoryRow['_owner'] = $metadata['owner'];
        $categoryRow['_permissions'] = $metadata['permissions'];
        $categoryRow['_modified'] = $metadata['modified'];
    }
    unset($categoryRow);
    foreach ($folderModels as &$modelRow) {
        $metadata = filesystem_display_metadata($selectedLibrary, (string) $modelRow['relative_path'], (string) ($modelRow['updated_at'] ?? ''));
        $modelRow['_owner'] = $metadata['owner'];
        $modelRow['_permissions'] = $metadata['permissions'];
        $modelRow['_modified'] = $metadata['modified'];
    }
    unset($modelRow);
    foreach ($folderFiles as &$fileRow) {
        $metadata = filesystem_display_metadata($selectedLibrary, (string) $fileRow['relative_path'], (string) ($fileRow['modified_at'] ?? $fileRow['updated_at'] ?? ''));
        $fileRow['_owner'] = $metadata['owner'];
        $fileRow['_permissions'] = $metadata['permissions'];
        $fileRow['_modified'] = $metadata['modified'];
    }
    unset($fileRow);
    foreach ($standaloneFiles as &$fileRow) {
        $metadata = filesystem_display_metadata($selectedLibrary, (string) $fileRow['relative_path'], (string) ($fileRow['modified_at'] ?? $fileRow['updated_at'] ?? ''));
        $fileRow['_owner'] = $metadata['owner'];
        $fileRow['_permissions'] = $metadata['permissions'];
        $fileRow['_modified'] = $metadata['modified'];
    }
    unset($fileRow);
    sort_browser_rows($childCategories, 'category', $browserSort, $browserDirection);
    sort_browser_rows($folderModels, 'model', $browserSort, $browserDirection);
    sort_browser_rows($folderFiles, 'file', $browserSort, $browserDirection);
    sort_browser_rows($standaloneFiles, 'file', $browserSort, $browserDirection);

    $breadcrumbs = browser_breadcrumbs($selectedLibrary, $currentPath);
    if ($openModel !== null) { $breadcrumbs[] = ['name' => (string) $openModel['name'], 'path' => $currentPath, 'model_id' => (int) $openModel['id']]; }
    $writableLibrary = in_array((string) $selectedLibrary['mode'], ['managed', 'imported'], true);
    $currentModelId = $openModel !== null ? (int) $openModel['id'] : null;
    $browserCurrentUrl = browser_query_url($selectedLibraryId, $currentPath, $browserView, $browserSearch, $browserSort, $browserDirection, $currentModelId);
    $browserParentPath = $openModel !== null ? $currentPath : relative_parent_path($currentPath);
    $browserParentUrl = $openModel !== null
        ? browser_query_url($selectedLibraryId, $currentPath, $browserView, '', $browserSort, $browserDirection)
        : browser_query_url($selectedLibraryId, $browserParentPath, $browserView, '', $browserSort, $browserDirection);
    $browserDirectoryCount = $openModel !== null ? 0 : count($childCategories) + count($folderModels);
    $browserFileCount = $openModel !== null ? count($folderFiles) : count($standaloneFiles);
?>
<?php
    $selectedFileId = (int) ($_GET['file_id'] ?? 0);
    $focusedReference = trim((string) ($_GET['focus'] ?? ''));
    $browserEntries = [];
    if ($openModel !== null) {
        foreach ($folderFiles as $entry) { $entry['_kind'] = 'file'; $browserEntries[] = $entry; }
    } else {
        foreach ($childCategories as $entry) { $entry['_kind'] = 'category'; $browserEntries[] = $entry; }
        foreach ($folderModels as $entry) { $entry['_kind'] = 'model'; $browserEntries[] = $entry; }
        foreach ($standaloneFiles as $entry) { $entry['_kind'] = 'file'; $browserEntries[] = $entry; }
    }
?>
<div class="file-manager-shell <?= $previewPaneDefault ? '' : 'inspector-collapsed' ?>" data-file-manager-shell>
<aside class="folder-pane panel" data-folder-pane>
    <div class="folder-pane-title"><strong>Folders</strong><div class="folder-pane-controls"><button type="button" class="fm-pane-toggle" data-tree-expand-all title="Expand all folders" aria-label="Expand all folders">⊞</button><button type="button" class="fm-pane-toggle" data-tree-collapse-all title="Collapse all folders" aria-label="Collapse all folders">⊟</button><button type="button" class="fm-pane-toggle" data-toggle-folder-pane aria-label="Collapse folder pane">‹</button></div></div>
    <div class="folder-tree-scroll">
        <div class="folder-pane-header"><strong>Libraries</strong></div>
        <div class="library-tree-list"><?php foreach ($libraries as $library): ?><a class="library-tree-link <?= (int) $library['id'] === $selectedLibraryId ? 'active' : '' ?>" href="?page=browser&library_id=<?= (int) $library['id'] ?>"><span class="drive-glyph">▣</span><span><?= e((string) $library['name']) ?></span></a><?php endforeach; ?></div>
        <div class="folder-pane-header"><strong><?= e((string) $selectedLibrary['name']) ?></strong></div>
        <a class="folder-tree-link root-link <?= $currentPath === '' ? 'active' : '' ?>" href="<?= e(browser_query_url($selectedLibraryId, '', $browserView, '', $browserSort, $browserDirection)) ?>" data-drop-library-id="<?= $selectedLibraryId ?>" data-drop-category-path=""><span class="folder-glyph">⌂</span><span>Library root</span></a>
        <?= render_category_tree($allCategories, $selectedLibraryId, $currentPath) ?>
        <a class="folder-tree-link trash-tree-link" href="?page=trash"><span class="folder-glyph">♲</span><span>Trash</span></a>
    </div>
</aside>
<div class="pane-resizer left-resizer" data-pane-resizer="left" role="separator" aria-label="Resize folder pane"></div>
<section class="file-pane panel file-manager-window" data-file-manager data-browser-view="<?= e($browserView) ?>" data-library-id="<?= $selectedLibraryId ?>" data-current-path="<?= e($currentPath) ?>" data-current-model-id="<?= (int) ($currentModelId ?? 0) ?>" data-writable="<?= $writableLibrary ? '1' : '0' ?>">
    <div class="file-manager-commandbar">
        <div class="navigation-buttons" aria-label="Folder navigation">
            <button type="button" class="fm-icon-button folder-pane-restore" data-toggle-folder-pane title="Hide folders" aria-label="Hide folder pane">▣</button>
            <button type="button" class="fm-icon-button inspector-pane-restore" data-toggle-inspector title="Hide preview and properties" aria-label="Hide preview and properties pane">▤</button>
            <button type="button" class="fm-icon-button" data-browser-back title="Back" aria-label="Back">←</button>
            <button type="button" class="fm-icon-button" data-browser-forward title="Forward" aria-label="Forward">→</button>
            <a class="fm-icon-button" href="<?= e($browserParentUrl) ?>" title="Up one folder" aria-label="Up one folder">↑</a>
            <a class="fm-icon-button" href="<?= e(browser_query_url($selectedLibraryId, '', $browserView, '', $browserSort, $browserDirection)) ?>" title="Home" aria-label="Home">⌂</a>
            <a class="fm-icon-button" href="<?= e($browserCurrentUrl) ?>" title="Refresh" aria-label="Refresh">↻</a>
        </div>
        <div class="file-address-bar" data-drop-library-id="<?= $selectedLibraryId ?>" data-drop-category-path="<?= e($currentPath) ?>" <?= $openModel !== null ? 'data-drop-model-id="' . (int) $openModel['id'] . '"' : '' ?>>
            <span class="address-drive-icon">▣</span>
            <div class="breadcrumb"><?php foreach ($breadcrumbs as $index => $crumb): ?><?php if ($index > 0): ?><span class="breadcrumb-separator">›</span><?php endif; ?><a href="<?= e(browser_query_url($selectedLibraryId, (string) $crumb['path'], $browserView, '', $browserSort, $browserDirection, isset($crumb['model_id']) ? (int) $crumb['model_id'] : null)) ?>"><?= e((string) $crumb['name']) ?></a><?php endforeach; ?></div>
        </div>
        <form method="get" class="file-manager-search">
            <input type="hidden" name="page" value="browser"><input type="hidden" name="library_id" value="<?= $selectedLibraryId ?>"><input type="hidden" name="path" value="<?= e($currentPath) ?>"><input type="hidden" name="view" value="<?= e($browserView) ?>"><input type="hidden" name="sort" value="<?= e($browserSort) ?>"><input type="hidden" name="direction" value="<?= e($browserDirection) ?>"><?php if ($openModel !== null): ?><input type="hidden" name="model_id" value="<?= (int) $openModel['id'] ?>"><?php endif; ?><input name="q" value="<?= e($browserSearch) ?>" placeholder="Search this folder" aria-label="Search this folder">
        </form>
    </div>
    <div class="file-manager-ui-alert" data-file-manager-ui-alert role="status"><span>File Manager controls were recovered after an interface error.</span><button type="button" data-reset-file-manager-layout>Reset layout</button></div>
    <div class="file-manager-menubar">
        <div class="desktop-menu-group">
            <details class="desktop-menu"><summary>File</summary><div class="desktop-menu-popover"><?php if ($writableLibrary && $openModel === null): ?><button type="button" data-dialog-open="new-folder-dialog">New folder</button><button type="button" data-dialog-open="browser-upload-dialog">Upload model</button><?php endif; ?><button type="button" data-toolbar-properties disabled>Properties</button><button type="button" data-toolbar-download disabled>Download</button><a href="?page=trash">Open Trash</a></div></details>
            <details class="desktop-menu"><summary>Edit</summary><div class="desktop-menu-popover"><button type="button" data-toolbar-cut disabled>Cut</button><button type="button" data-toolbar-copy disabled>Copy</button><button type="button" data-toolbar-paste>Paste</button><button type="button" data-toolbar-rename disabled>Rename</button><button type="button" data-select-all-items>Select all</button><button type="button" data-clear-selection>Clear selection</button><button type="button" data-bulk-delete disabled>Delete</button></div></details>
            <details class="desktop-menu"><summary>View</summary><div class="desktop-menu-popover"><a href="<?= e(browser_query_url($selectedLibraryId, $currentPath, 'details', $browserSearch, $browserSort, $browserDirection, $currentModelId)) ?>">Details</a><a href="<?= e(browser_query_url($selectedLibraryId, $currentPath, 'grid', $browserSearch, $browserSort, $browserDirection, $currentModelId)) ?>">Grid</a><a href="<?= e(browser_query_url($selectedLibraryId, $currentPath, 'compact', $browserSearch, $browserSort, $browserDirection, $currentModelId)) ?>">Compact</a><button type="button" data-toggle-folder-pane>Folder pane</button><button type="button" data-toggle-inspector>Preview and properties pane</button><button type="button" data-reset-file-manager-layout>Reset layout</button><fieldset class="file-column-picker"><legend>Columns</legend><label><input type="checkbox" checked disabled> Name (always shown)</label><?php foreach (['type'=>'Type','size'=>'Size','filament'=>'Filament','owner'=>'Owner','mode'=>'Mode','modified'=>'Modified'] as $columnKey=>$columnLabel): $columnDefault = $columnKey === 'owner' ? $showBrowserOwner : ($columnKey === 'mode' ? $showBrowserPermissions : true); ?><label><input type="checkbox" data-column-toggle="<?= e($columnKey) ?>" <?= $columnDefault ? 'checked' : '' ?>> <?= e($columnLabel) ?></label><?php endforeach; ?><button type="button" data-reset-columns>Reset columns</button><small data-column-save-status role="status"></small></fieldset></div></details>
            <details class="desktop-menu"><summary>Tools</summary><div class="desktop-menu-popover"><form method="post"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="rescan_current_folder"><input type="hidden" name="library_id" value="<?= $selectedLibraryId ?>"><input type="hidden" name="return_page" value="browser"><input type="hidden" name="current_path" value="<?= e($currentPath) ?>"><button>Rescan current folder</button></form><form method="post"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="scan_library"><input type="hidden" name="library_id" value="<?= $selectedLibraryId ?>"><input type="hidden" name="return_page" value="browser"><input type="hidden" name="current_path" value="<?= e($currentPath) ?>"><button>Scan entire library</button></form><a href="?page=settings&tab=file-manager">File Manager settings</a></div></details>
        </div>
        <div class="file-manager-quick-actions" role="toolbar" aria-label="File Manager actions">
            <?php if ($writableLibrary && $openModel === null): ?><button type="button" class="fm-toolbar-button" data-dialog-open="new-folder-dialog" title="New folder">＋ Folder</button><button type="button" class="fm-toolbar-button primary-action" data-dialog-open="browser-upload-dialog" title="Upload">⇧ Upload</button><?php endif; ?>
            <button type="button" class="fm-toolbar-button" data-toolbar-cut disabled title="Cut (Ctrl+X)">✂ Cut</button><button type="button" class="fm-toolbar-button" data-toolbar-copy disabled title="Copy (Ctrl+C)">⧉ Copy</button><button type="button" class="fm-toolbar-button" data-toolbar-paste title="Paste (Ctrl+V)">▣ Paste</button><button type="button" class="fm-toolbar-button" data-toolbar-rename disabled title="Rename (F2)">Rename</button><button type="button" class="fm-toolbar-button danger-action" data-bulk-delete disabled title="Delete">Delete</button><button type="button" class="fm-toolbar-button" data-toolbar-properties disabled title="Properties">Properties</button>
            <div class="view-switch" role="group" aria-label="File view"><a class="fm-view-button <?= $browserView === 'details' ? 'active' : '' ?>" href="<?= e(browser_query_url($selectedLibraryId, $currentPath, 'details', $browserSearch, $browserSort, $browserDirection, $currentModelId)) ?>" title="Details view">☷</a><a class="fm-view-button <?= $browserView === 'grid' ? 'active' : '' ?>" href="<?= e(browser_query_url($selectedLibraryId, $currentPath, 'grid', $browserSearch, $browserSort, $browserDirection, $currentModelId)) ?>" title="Grid view">▦</a><a class="fm-view-button <?= $browserView === 'compact' ? 'active' : '' ?>" href="<?= e(browser_query_url($selectedLibraryId, $currentPath, 'compact', $browserSearch, $browserSort, $browserDirection, $currentModelId)) ?>" title="Compact view">☰</a></div>
        </div>
    </div>
    <div class="file-manager-content" data-file-content>
        <?php if ($writableLibrary && $openModel === null): ?><div class="file-manager-external-drop-overlay" data-current-folder-drop-overlay hidden><div class="external-drop-card"><span class="external-drop-icon">⇩</span><strong>Upload to <?= e($currentPath === '' ? (string) $selectedLibrary['name'] : relative_basename($currentPath)) ?></strong><p>Drop files or a complete folder here. PrintPilot will preserve the dropped folder structure and start uploading automatically.</p></div></div><?php endif; ?>
        <?php if ($pendingUploads !== []): ?><div class="pending-upload-panel"><div><strong><?= count($pendingUploads) ?> uploaded file<?= count($pendingUploads) === 1 ? '' : 's' ?> pending indexing</strong><p>The files are safely stored on disk and will remain visible here while PrintPilot retries indexing.</p></div><div class="pending-upload-items"><?php foreach ($pendingUploads as $pendingUpload): ?><span><b><?= e((string) ($pendingUpload['stored_filename'] ?: relative_basename((string) $pendingUpload['relative_path']))) ?></b><small><?= e(human_bytes($pendingUpload['size_bytes'])) ?> · Pending indexing</small></span><?php endforeach; ?></div></div><?php endif; ?>
    <?php if ($browserEntries === [] && $pendingUploads === []): ?>
        <div class="empty-state file-empty" data-drop-library-id="<?= $selectedLibraryId ?>" data-drop-category-path="<?= e($currentPath) ?>" <?= $openModel !== null ? 'data-drop-model-id="' . (int) $openModel['id'] . '"' : '' ?>><strong>This folder is empty</strong><p><?= $writableLibrary ? 'Create a folder or upload files here.' : 'No indexed items were found.' ?></p></div>
    <?php elseif ($browserView === 'grid'): ?>
        <div class="file-grid file-grid-desktop">
        <?php foreach ($browserEntries as $entry): $kind = (string) $entry['_kind']; $data = browser_entry_data($entry, $kind, $selectedLibraryId, $currentPath, $browserView, $browserSort, $browserDirection, $currentModelId, $browserSearch); $isInitial = $focusedReference === $kind . ':' . (int) $entry['id'] || ($focusedReference === '' && $kind === 'file' && (int) $entry['id'] === $selectedFileId); ?>
            <article class="file-grid-card selectable-item <?= $isInitial ? 'is-selected' : '' ?>" draggable="<?= $writableLibrary ? 'true' : 'false' ?>" data-drag-kind="<?= e($kind) ?>" data-drag-id="<?= (int) $entry['id'] ?>" data-context-item <?= $isInitial ? 'data-initial-selected="1"' : '' ?><?= browser_item_data_attributes($data) ?> <?php if ($kind === 'category'): ?>data-drop-library-id="<?= $selectedLibraryId ?>" data-drop-category-path="<?= e((string) $entry['relative_path']) ?>"<?php elseif ($kind === 'model'): ?>data-drop-library-id="<?= $selectedLibraryId ?>" data-drop-category-path="<?= e($currentPath) ?>" data-drop-model-id="<?= (int) $entry['id'] ?>"<?php endif; ?>>
                <label class="selection-check"><input type="checkbox" data-browser-select value="<?= e((string) $data['item_reference']) ?>" <?= $isInitial ? 'checked' : '' ?> aria-label="Select <?= e((string) $data['item_name']) ?>"><span></span></label>
                <a class="file-grid-main" href="<?= e((string) $data['item_open_url']) ?>" data-item-link><?php if ($kind === 'category'): ?><span class="large-folder-icon">📁</span><?php elseif ($kind === 'model'): ?><?= model_preview_markup($entry, 'file-grid-preview') ?><?php elseif (($data['item_preview_kind'] ?? '') === 'layerling' && !empty($data['item_preview_url'])): ?><img class="file-grid-preview" src="<?= e((string) $data['item_preview_url']) ?>" alt="Preview of <?= e((string) $data['item_name']) ?>"><?php else: ?><span class="large-file-icon"><?= e((string) $data['item_type']) ?></span><?php endif; ?><strong><?= e((string) $data['item_name']) ?></strong><small><?= e((string) $data['item_type']) ?> · <?= e((string) $data['item_size']) ?></small></a>
                <?= file_manager_context_menu($data, $writableLibrary, $selectedLibraryId, $currentPath, $currentModelId, csrf_token()) ?>
            </article>
        <?php endforeach; ?>
        </div>
    <?php elseif ($browserView === 'compact'): ?>
        <div class="file-compact-list">
        <?php foreach ($browserEntries as $entry): $kind = (string) $entry['_kind']; $data = browser_entry_data($entry, $kind, $selectedLibraryId, $currentPath, $browserView, $browserSort, $browserDirection, $currentModelId, $browserSearch); $isInitial = $focusedReference === $kind . ':' . (int) $entry['id'] || ($focusedReference === '' && $kind === 'file' && (int) $entry['id'] === $selectedFileId); ?>
            <div class="file-compact-item selectable-item <?= $isInitial ? 'is-selected' : '' ?>" draggable="<?= $writableLibrary ? 'true' : 'false' ?>" data-drag-kind="<?= e($kind) ?>" data-drag-id="<?= (int) $entry['id'] ?>" data-context-item <?= $isInitial ? 'data-initial-selected="1"' : '' ?><?= browser_item_data_attributes($data) ?> <?php if ($kind === 'category'): ?>data-drop-library-id="<?= $selectedLibraryId ?>" data-drop-category-path="<?= e((string) $entry['relative_path']) ?>"<?php elseif ($kind === 'model'): ?>data-drop-library-id="<?= $selectedLibraryId ?>" data-drop-category-path="<?= e($currentPath) ?>" data-drop-model-id="<?= (int) $entry['id'] ?>"<?php endif; ?>><label class="selection-check"><input type="checkbox" data-browser-select value="<?= e((string) $data['item_reference']) ?>" <?= $isInitial ? 'checked' : '' ?>><span></span></label><span class="compact-file-icon"><?= $kind === 'category' ? '📁' : e(substr((string) $data['item_type'], 0, 4)) ?></span><a href="<?= e((string) $data['item_open_url']) ?>" data-item-link><strong><?= e((string) $data['item_name']) ?></strong><small><?= e((string) $data['item_size']) ?></small></a><?= file_manager_context_menu($data, $writableLibrary, $selectedLibraryId, $currentPath, $currentModelId, csrf_token()) ?></div>
        <?php endforeach; ?>
        </div>
    <?php else: ?>
        <div class="file-details-table <?= $showBrowserOwner ? 'show-owner' : '' ?> <?= $showBrowserPermissions ? 'show-mode' : '' ?>" data-resizable-columns>
            <div class="file-details-header"><label class="selection-check"><input type="checkbox" data-select-all-checkbox aria-label="Select all"><span></span></label><span class="column-name"><?= browser_sort_link('Name', 'name', $selectedLibraryId, $currentPath, $browserView, $browserSearch, $browserSort, $browserDirection, $currentModelId) ?><i class="column-resize-handle"></i></span><span class="column-type" data-file-column="type"><?= browser_sort_link('Type', 'type', $selectedLibraryId, $currentPath, $browserView, $browserSearch, $browserSort, $browserDirection, $currentModelId) ?><i class="column-resize-handle"></i></span><span class="column-size" data-file-column="size"><?= browser_sort_link('Size', 'size', $selectedLibraryId, $currentPath, $browserView, $browserSearch, $browserSort, $browserDirection, $currentModelId) ?><i class="column-resize-handle"></i></span><span class="column-filament" data-file-column="filament" title="Estimated filament weight; model folders show their primary printable file">Filament</span><span data-file-column="owner"><?= browser_sort_link('Owner', 'owner', $selectedLibraryId, $currentPath, $browserView, $browserSearch, $browserSort, $browserDirection, $currentModelId) ?></span><span data-file-column="mode"><?= browser_sort_link('Mode', 'mode', $selectedLibraryId, $currentPath, $browserView, $browserSearch, $browserSort, $browserDirection, $currentModelId) ?></span><span data-file-column="modified"><?= browser_sort_link('Modified', 'modified', $selectedLibraryId, $currentPath, $browserView, $browserSearch, $browserSort, $browserDirection, $currentModelId) ?></span></div>
        <?php foreach ($browserEntries as $entry): $kind = (string) $entry['_kind']; $data = browser_entry_data($entry, $kind, $selectedLibraryId, $currentPath, $browserView, $browserSort, $browserDirection, $currentModelId, $browserSearch); $isInitial = $focusedReference === $kind . ':' . (int) $entry['id'] || ($focusedReference === '' && $kind === 'file' && (int) $entry['id'] === $selectedFileId); ?>
            <div class="file-details-row selectable-item <?= $isInitial ? 'is-selected' : '' ?>" draggable="<?= $writableLibrary ? 'true' : 'false' ?>" data-drag-kind="<?= e($kind) ?>" data-drag-id="<?= (int) $entry['id'] ?>" data-context-item <?= $isInitial ? 'data-initial-selected="1"' : '' ?><?= browser_item_data_attributes($data) ?> <?php if ($kind === 'category'): ?>data-drop-library-id="<?= $selectedLibraryId ?>" data-drop-category-path="<?= e((string) $entry['relative_path']) ?>"<?php elseif ($kind === 'model'): ?>data-drop-library-id="<?= $selectedLibraryId ?>" data-drop-category-path="<?= e($currentPath) ?>" data-drop-model-id="<?= (int) $entry['id'] ?>"<?php endif; ?>>
                <label class="selection-check"><input type="checkbox" data-browser-select value="<?= e((string) $data['item_reference']) ?>" <?= $isInitial ? 'checked' : '' ?> aria-label="Select <?= e((string) $data['item_name']) ?>"><span></span></label>
                <a class="file-name-cell" href="<?= e((string) $data['item_open_url']) ?>" data-item-link><?php if ($kind === 'category'): ?><span class="file-icon folder-icon">📁</span><?php elseif ($kind === 'model'): ?><span class="file-thumb"><?= model_preview_markup($entry) ?></span><?php elseif (($data['item_preview_kind'] ?? '') === 'layerling' && !empty($data['item_preview_url'])): ?><span class="file-thumb"><img src="<?= e((string) $data['item_preview_url']) ?>" alt="Preview of <?= e((string) $data['item_name']) ?>"></span><?php else: ?><span class="file-icon document-icon"><?= e(substr((string) $data['item_type'], 0, 4)) ?></span><?php endif; ?><span><strong><?= e((string) $data['item_name']) ?></strong><small><?= e((string) ($data['item_role'] ?? ($kind === 'category' ? (($entry['category_count'] ?? 0) . ' folders · ' . ($entry['model_count'] ?? 0) . ' models') : (($entry['file_count'] ?? 0) . ' files')))) ?></small></span></a>
                <span data-file-column="type"><?= e((string) $data['item_type']) ?></span><span data-file-column="size"><?= e((string) $data['item_size']) ?></span><span class="filament-cell" data-file-column="filament" <?php if (in_array($kind, ['file','model'], true)): ?>data-filament-cell data-filament-kind="<?= e($kind) ?>" data-filament-id="<?= (int)$entry['id'] ?>"<?php else: ?>title="Folder totals are not calculated"<?php endif; ?>><?= in_array($kind, ['file','model'], true) ? '…' : '—' ?></span><span data-file-column="owner"><?= e((string) $data['item_owner']) ?></span><span data-file-column="mode"><code><?= e((string) $data['item_permissions']) ?></code></span><span data-file-column="modified"><?= e((string) $data['item_modified']) ?></span><?= file_manager_context_menu($data, $writableLibrary, $selectedLibraryId, $currentPath, $currentModelId, csrf_token()) ?>
            </div>
        <?php endforeach; ?>
        </div>
    <?php endif; ?>
    </div>
    <div class="file-manager-statusbar"><span><?= count($browserEntries) ?> item<?= count($browserEntries) === 1 ? '' : 's' ?></span><span>Selected: <strong data-selection-count>0</strong></span><span data-clipboard-status>No clipboard items</span><?php if ($writableLibrary): ?><div class="bulk-selection-actions" data-bulk-actions hidden><button type="button" class="button secondary small" data-bulk-move>Move selected</button><button type="button" class="button danger small" data-bulk-delete>Delete selected</button></div><?php endif; ?></div>

    <form method="post" id="browser-bulk-form" hidden><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="bulk_browser_action"><input type="hidden" name="library_id" value="<?= $selectedLibraryId ?>"><input type="hidden" name="current_path" value="<?= e($currentPath) ?>"><input type="hidden" name="model_id" value="<?= $currentModelId ?? 0 ?>"><input type="hidden" name="operation"><input type="hidden" name="selected_items"><input type="hidden" name="destination_path"><input type="hidden" name="destination_model_id" value="<?= $currentModelId ?? 0 ?>"><input type="hidden" name="conflict_mode" value="rename"></form>
    <?php if ($writableLibrary): ?><div class="file-context-source" data-context-actions data-background-context-actions hidden><div class="context-menu-links" role="menu" aria-label="Current folder actions"><button type="button" role="menuitem" data-context-paste disabled>Paste here</button><button type="button" role="menuitem" data-background-new-folder>New Folder</button><button type="button" role="menuitem" data-background-upload>Upload files or folder</button><form method="post"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="rescan_current_folder"><input type="hidden" name="library_id" value="<?= $selectedLibraryId ?>"><input type="hidden" name="return_page" value="browser"><input type="hidden" name="current_path" value="<?= e($currentPath) ?>"><button type="submit" role="menuitem">Rescan current folder</button></form></div></div><?php endif; ?>
    <dialog id="browser-bulk-move-dialog"><form method="dialog" class="dialog-form"><div class="dialog-header"><h2>Move selected items</h2><button type="button" class="icon-button" data-dialog-close>×</button></div><p>Choose a destination folder inside this library.</p><label>Destination<select data-bulk-destination><?= category_options_markup($allCategories, $selectedLibraryId, $currentPath) ?></select></label><label>File conflicts<select data-bulk-conflict><option value="rename">Keep both and rename incoming files</option><option value="replace">Replace destination files</option><option value="skip">Skip conflicts</option></select></label><div class="dialog-actions"><button type="button" class="button secondary" data-dialog-close>Cancel</button><button type="button" class="button primary" data-confirm-bulk-move>Move items</button></div></form></dialog>
    <dialog id="browser-rename-dialog"><form method="post" class="dialog-form"><div class="dialog-header"><h2>Rename item</h2><button type="button" class="icon-button" data-dialog-close>×</button></div><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="rename_browser_item"><input type="hidden" name="library_id" value="<?= $selectedLibraryId ?>"><input type="hidden" name="current_path" value="<?= e($currentPath) ?>"><input type="hidden" name="model_id" value="<?= $currentModelId ?? 0 ?>"><input type="hidden" name="item_kind"><input type="hidden" name="item_id"><label>New name<input name="new_name" required data-rename-input aria-describedby="rename-item-error"></label><p id="rename-item-error" class="danger" role="alert" hidden></p><div class="dialog-actions"><button type="button" class="button secondary" data-dialog-close>Cancel</button><button class="button primary">Rename</button></div></form></dialog>
    <?php if ($writableLibrary): ?>
    <dialog id="new-folder-dialog"><form method="post" class="dialog-form" novalidate><div class="dialog-header"><h2>New folder</h2><button type="button" class="icon-button" data-dialog-close>×</button></div><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="create_category"><input type="hidden" name="library_id" value="<?= $selectedLibraryId ?>"><input type="hidden" name="parent_path" value="<?= e($currentPath) ?>"><label>Folder name<input name="name" required autofocus aria-describedby="new-folder-error"></label><p id="new-folder-error" class="danger" role="alert" hidden></p><div class="dialog-actions"><button type="button" class="button secondary" data-dialog-close>Cancel</button><button class="button primary">Create folder</button></div></form></dialog>
    <dialog id="browser-upload-dialog"><form method="post" enctype="multipart/form-data" class="dialog-form ajax-upload-form" data-upload-form data-upload-kind="files" data-max-file-bytes="<?= effective_model_upload_limit_mb() * 1024 * 1024 ?>" data-max-batch-bytes="<?= effective_upload_batch_limit_bytes() ?>" data-max-files="<?= effective_max_file_uploads() ?>"><div class="dialog-header"><h2>Upload files or a model folder</h2><button type="button" class="icon-button" data-dialog-close>×</button></div><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="upload_files"><input type="hidden" name="library_id" value="<?= $selectedLibraryId ?>"><input type="hidden" name="category_path" value="<?= e($currentPath) ?>"><input type="hidden" name="return_page" value="browser"><input type="hidden" name="current_path" value="<?= e($currentPath) ?>"><div class="upload-drop-zone" data-upload-drop-zone tabindex="0"><strong>Drop files or a complete model folder here</strong><span>Standalone PDFs and documents stay as files. Dropped folders keep their structure.</span><div class="drop-zone-actions"><button type="button" class="button secondary small" data-browse-files>Browse files</button><button type="button" class="button secondary small" data-browse-folder>Browse folder</button></div></div><input class="visually-hidden" name="model_files[]" type="file" multiple data-file-input><input class="visually-hidden" type="file" multiple webkitdirectory directory data-folder-input><div class="upload-queue" data-upload-queue hidden></div><div class="upload-progress" data-upload-progress hidden><span data-upload-progress-bar></span></div><div class="upload-status-line"><p class="upload-status" data-upload-status></p><button type="button" class="upload-inline-cancel" data-upload-cancel hidden>Cancel</button></div><div class="dialog-actions"><button type="button" class="button secondary" data-dialog-close>Close</button><button class="button primary" data-upload-submit>Upload files</button></div></form></dialog>
    <form method="post" id="browser-drag-form" hidden><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="move_browser_item"><input type="hidden" name="library_id" value="<?= $selectedLibraryId ?>"><input type="hidden" name="current_path" value="<?= e($currentPath) ?>"><input type="hidden" name="return_page" value="browser"><input type="hidden" name="item_kind"><input type="hidden" name="item_id"><input type="hidden" name="destination_path"><input type="hidden" name="destination_model_id"><input type="hidden" name="conflict_mode" value="cancel"></form>
    <?php endif; ?>
</section>
<div class="pane-resizer right-resizer" data-pane-resizer="right" role="separator" aria-label="Resize preview pane"></div>
<aside class="file-inspector panel" data-file-inspector>
    <div class="file-inspector-header"><div><strong data-inspector-title>Preview and properties</strong><small data-inspector-subtitle>Select an item</small></div><button type="button" class="fm-pane-toggle" data-toggle-inspector aria-label="Close preview pane">×</button></div>
    <div class="file-inspector-preview" data-inspector-preview><div class="inspector-empty"><span>▱</span><strong>Select a file, model, or folder</strong><p>Single-click shows its preview and properties. Double-click opens folders or full model properties.</p></div></div>
    <dl class="property-list compact-properties" data-inspector-properties hidden></dl>
    <div class="file-inspector-actions" data-inspector-actions hidden><a class="button secondary small" data-inspector-properties-link>Full properties</a><a class="button primary small" data-inspector-download>Download</a></div>
</aside>
</div>
<?php endif; ?>
<?php elseif ($page === 'libraries'):
    $defaultScanInterval = setting_int('libraries.default_scan_interval_minutes', 60, 5, 10080);
    $libraries = db_all('SELECT l.*, (SELECT COUNT(*) FROM categories c WHERE c.library_id = l.id AND c.missing_at IS NULL) AS category_count, (SELECT COUNT(*) FROM models m WHERE m.library_id = l.id AND m.missing_at IS NULL) AS model_count, (SELECT COUNT(*) FROM model_files mf JOIN models m ON m.id = mf.model_id WHERE m.library_id = l.id AND mf.missing_at IS NULL) AS file_count, sr.id AS last_scan_id, sr.status AS last_scan_status, sr.started_at AS last_scan_started FROM libraries l LEFT JOIN LATERAL (SELECT id, status, started_at FROM scan_runs WHERE library_id = l.id ORDER BY started_at DESC LIMIT 1) sr ON TRUE ORDER BY l.name');
    $managedStorageError = null;
    try { managed_library_storage_root(); } catch (Throwable $storageException) { $managedStorageError = $storageException->getMessage(); }
?>
<div class="content-grid two-thirds"><section class="panel"><div class="panel-header"><div><h2>Configured libraries</h2><p>Managed libraries are stored and organized automatically by PrintPilot.</p></div></div><?php if ($libraries === []): ?><div class="empty-state"><strong>No libraries configured</strong><p>The installer normally creates the Main Model Library automatically.</p></div><?php else: ?><div class="library-list"><?php foreach ($libraries as $library): $libraryId = (int) $library['id']; $scanEnabled = database_boolean($library['scan_enabled'] ?? false); ?><article class="library-card"><div><div class="library-title"><strong><?= e((string) $library['name']) ?></strong><span class="badge badge-neutral"><?= e(str_replace('_', ' ', (string) $library['mode'])) ?></span><?php if (!$scanEnabled): ?><span class="badge badge-muted">Manual scans</span><?php endif; ?></div><?php if ((string) $library['mode'] === 'managed'): ?><small>Managed by PrintPilot</small><?php else: ?><code><?= e((string) $library['root_path']) ?></code><?php endif; ?><small><?= number_format((int) $library['category_count']) ?> categories · <?= number_format((int) $library['model_count']) ?> models · <?= number_format((int) $library['file_count']) ?> files</small><small><?= e($scanEnabled ? library_scan_interval_label((int) $library['scan_interval_minutes']) : 'Automatic scans disabled') ?> · <?= e(library_next_scan_label($library)) ?></small></div><div class="library-actions"><?= $library['last_scan_status'] ? scan_status_badge((int) $library['last_scan_id'], (string) $library['last_scan_status']) : '<span class="badge badge-muted">Not scanned</span>' ?><a class="button secondary small" href="?page=browser&library_id=<?= $libraryId ?>">Browse</a><button type="button" class="button secondary small" data-dialog-open="rename-library-<?= $libraryId ?>">Rename</button><button type="button" class="button secondary small" data-dialog-open="scan-schedule-<?= $libraryId ?>">Scan schedule</button><form method="post"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="scan_library"><input type="hidden" name="library_id" value="<?= $libraryId ?>"><button class="button secondary small">Scan now</button></form><form method="post" onsubmit="return confirm('Remove this library from PrintPilot? Files on disk will remain untouched.');"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="delete_library"><input type="hidden" name="library_id" value="<?= $libraryId ?>"><button class="button danger small">Remove</button></form></div></article>
<dialog id="rename-library-<?= $libraryId ?>"><form method="post" class="dialog-form"><div class="dialog-header"><h2>Rename library</h2><button type="button" class="icon-button" data-dialog-close>×</button></div><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="rename_library"><input type="hidden" name="library_id" value="<?= $libraryId ?>"><label>Library name<input name="name" required value="<?= e((string) $library['name']) ?>"></label><div class="callout"><strong>Storage is not moved</strong><p>This changes the friendly display name only. The existing files and physical storage path remain unchanged.</p></div><div class="dialog-actions"><button type="button" class="button secondary" data-dialog-close>Cancel</button><button class="button primary">Rename library</button></div></form></dialog>
<dialog id="scan-schedule-<?= $libraryId ?>"><form method="post" class="dialog-form"><div class="dialog-header"><h2><?= e((string) $library['name']) ?> scan schedule</h2><button type="button" class="icon-button" data-dialog-close>×</button></div><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="update_library_scan"><input type="hidden" name="library_id" value="<?= $libraryId ?>"><label class="check-row"><input type="checkbox" name="scan_enabled" value="1" <?= $scanEnabled ? 'checked' : '' ?>><span>Enable automatic scans</span></label><label>Scan interval<select name="scan_interval_minutes"><?php foreach ([5 => 'Every 5 minutes', 15 => 'Every 15 minutes', 30 => 'Every 30 minutes', 60 => 'Every hour', 360 => 'Every 6 hours', 720 => 'Every 12 hours', 1440 => 'Daily', 10080 => 'Weekly'] as $minutes => $label): ?><option value="<?= $minutes ?>" <?= (int) $library['scan_interval_minutes'] === $minutes ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></label><div class="callout"><strong>Current status</strong><p><?= e(library_next_scan_label($library)) ?>. Manual Scan now remains available even when automatic scans are disabled.</p></div><div class="dialog-actions"><button type="button" class="button secondary" data-dialog-close>Cancel</button><button class="button primary">Save scan schedule</button></div></form></dialog>
<?php endforeach; ?></div><?php endif; ?></section>
<section class="panel"><div class="panel-header"><div><h2>Add library</h2><p>Enter a name and PrintPilot creates and secures the storage automatically.</p></div></div><?php if ($managedStorageError !== null): ?><div class="callout danger"><strong>Managed storage requires repair</strong><p><?= e($managedStorageError) ?></p><p>Install PrintPilot 0.11.2 or rerun its installer to apply the self-healing storage repair.</p></div><?php endif; ?><form method="post" class="form-stack"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="add_library"><label>Name<input name="name" required placeholder="Customer Projects"></label><label>Scan interval<select name="scan_interval_minutes"><?php foreach ([15 => 'Every 15 minutes', 30 => 'Every 30 minutes', 60 => 'Every hour', 360 => 'Every 6 hours', 720 => 'Every 12 hours', 1440 => 'Daily', 10080 => 'Weekly'] as $minutes => $label): ?><option value="<?= $minutes ?>" <?= $defaultScanInterval === $minutes ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></label><button class="button primary" type="submit" <?= $managedStorageError !== null ? 'disabled' : '' ?>>Add library</button></form><p class="help">Existing folders, NAS storage, access modes, and import libraries are configured under <a href="?page=settings&tab=libraries">Settings → Libraries</a>.</p></section></div>

<?php elseif ($page === 'jobs'):
    $jobs = db_all('SELECT pj.*, m.name AS model_name, p.name AS printer_name, fs.name AS spool_name FROM print_jobs pj LEFT JOIN models m ON m.id = pj.model_id LEFT JOIN printers p ON p.id = pj.printer_id LEFT JOIN filament_spools fs ON fs.id = pj.filament_spool_id ORDER BY pj.created_at DESC LIMIT 200');
    $printers = db_all('SELECT * FROM printers WHERE active = TRUE ORDER BY name');
    $modelsForJobs = db_all('SELECT id, name FROM models WHERE missing_at IS NULL ORDER BY name LIMIT 1000');
    $spoolsForJobs = db_all('SELECT id, name, material, colour FROM filament_spools WHERE active = TRUE ORDER BY name');
?>
<div class="content-grid two-thirds"><section class="panel"><div class="panel-header"><div><h2>Print queue</h2><p>Track planned, active, completed, and failed prints.</p></div></div><?php if ($jobs === []): ?><div class="empty-state"><strong>No print jobs</strong><p>Create a job to start recording production history.</p></div><?php else: ?><div class="table-wrap"><table><thead><tr><th>Model</th><th>Printer</th><th>Material</th><th>Qty</th><th>Status</th><th>Update</th></tr></thead><tbody><?php foreach ($jobs as $job): ?><tr><td><strong><?= e((string) ($job['model_name'] ?: 'Unassigned model')) ?></strong><small><?= e((string) $job['notes']) ?></small></td><td><?= e((string) ($job['printer_name'] ?: 'Unassigned')) ?></td><td><?= e((string) ($job['spool_name'] ?: 'Unassigned')) ?></td><td><?= (int) $job['quantity'] ?></td><td><?= status_badge((string) $job['status']) ?></td><td><form method="post" class="inline-form"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="update_job_status"><input type="hidden" name="job_id" value="<?= (int) $job['id'] ?>"><select name="status"><?php foreach (['planned','queued','printing','completed','failed','cancelled'] as $status): ?><option value="<?= $status ?>" <?= $job['status'] === $status ? 'selected' : '' ?>><?= ucfirst($status) ?></option><?php endforeach; ?></select><button class="button secondary small">Save</button></form></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
<section class="stack"><section class="panel"><div class="panel-header"><div><h2>New print job</h2></div></div><form method="post" class="form-stack"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="add_print_job"><label>Model<select name="model_id"><option value="">Unassigned</option><?php foreach ($modelsForJobs as $item): ?><option value="<?= (int) $item['id'] ?>"><?= e((string) $item['name']) ?></option><?php endforeach; ?></select></label><label>Printer<select name="printer_id"><option value="">Unassigned</option><?php foreach ($printers as $printer): ?><option value="<?= (int) $printer['id'] ?>"><?= e((string) $printer['name']) ?></option><?php endforeach; ?></select></label><label>Filament<select name="filament_spool_id"><option value="">Unassigned</option><?php foreach ($spoolsForJobs as $spool): ?><option value="<?= (int) $spool['id'] ?>"><?= e((string) $spool['name']) ?> · <?= e((string) $spool['material']) ?></option><?php endforeach; ?></select></label><div class="form-grid"><label>Quantity<input name="quantity" type="number" min="1" value="1"></label><label>Status<select name="status"><option>planned</option><option>queued</option><option>printing</option></select></label><label>Minutes<input name="estimated_minutes" type="number" min="0"></label><label>Material (g)<input name="estimated_material_g" type="number" min="0" step="0.01"></label></div><label>Notes<textarea name="notes" rows="3"></textarea></label><button class="button primary">Create job</button></form></section><section class="panel"><div class="panel-header"><h2>Add printer</h2></div><form method="post" class="form-stack"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="add_printer"><label>Name<input name="name" required placeholder="Workshop Printer 1"></label><label>Manufacturer<input name="manufacturer"></label><label>Model<input name="model"></label><button class="button secondary">Add printer</button></form></section></section></div>
<?php elseif ($page === 'inventory'):
    $unknownToken = strtolower(trim((string) ($_GET['unknown_token'] ?? '')));
    if ($unknownToken !== '' && !valid_uuid_token($unknownToken)) $unknownToken = '';
    $spoolSearch = trim((string) ($_GET['q'] ?? ''));
    $spoolMaterial = trim((string) ($_GET['material'] ?? ''));
    $spoolSort = (string) ($_GET['sort'] ?? 'newest');
    $spoolDirection = strtolower((string) ($_GET['direction'] ?? 'asc')) === 'desc' ? 'desc' : 'asc';
    $spoolSortColumns = [
        'name' => 'fs.name', 'manufacturer' => 'fs.manufacturer', 'material' => 'fs.material',
        'remaining' => 'fs.remaining_weight_g', 'location' => 'fs.storage_location', 'newest' => 'fs.created_at',
    ];
    if (!isset($spoolSortColumns[$spoolSort])) $spoolSort = 'newest';
    if ($spoolSort === 'newest' && !isset($_GET['direction'])) $spoolDirection = 'desc';
    $spoolParams = [];
    $spoolWhere = ['fs.active = TRUE'];
    if ($spoolSearch !== '') {
        $spoolWhere[] = "(fs.name ILIKE :spool_q OR COALESCE(fs.manufacturer,'') ILIKE :spool_q OR COALESCE(fs.material,'') ILIKE :spool_q OR COALESCE(fs.colour,'') ILIKE :spool_q OR COALESCE(fs.storage_location,'') ILIKE :spool_q OR COALESCE(fs.purchased_from,'') ILIKE :spool_q)";
        $spoolParams['spool_q'] = '%' . $spoolSearch . '%';
    }
    if ($spoolMaterial !== '') {
        $spoolWhere[] = 'fs.material = :spool_material';
        $spoolParams['spool_material'] = $spoolMaterial;
    }
    $spoolOrder = $spoolSortColumns[$spoolSort] . ' ' . strtoupper($spoolDirection) . ' NULLS LAST, fs.name ASC';
    $spools = db_all("SELECT fs.*, COALESCE((SELECT SUM(t.scan_count) FROM filament_spool_tags t WHERE t.spool_id = fs.id),0) AS total_scans, (SELECT status FROM filament_spool_tags t WHERE t.spool_id = fs.id AND t.tag_kind = 'nfc') AS nfc_status FROM filament_spools fs WHERE " . implode(' AND ', $spoolWhere) . " ORDER BY {$spoolOrder}", $spoolParams);
    $spoolTotalRow = db_one('SELECT COUNT(*) AS total, COALESCE(SUM(remaining_weight_g), 0) AS remaining_total, COALESCE(SUM(initial_weight_g), 0) AS initial_total FROM filament_spools WHERE active = TRUE');
    $spoolTotal = (int) ($spoolTotalRow['total'] ?? 0);
    $spoolRemainingTotal = (float) ($spoolTotalRow['remaining_total'] ?? 0);
    $spoolInitialTotal = (float) ($spoolTotalRow['initial_total'] ?? 0);
    $spoolVisible = count($spools);
    $spoolMaterials = db_all("SELECT DISTINCT material FROM filament_spools WHERE active = TRUE AND material IS NOT NULL AND BTRIM(material) <> '' ORDER BY material");
    $emptySpoolPresets = db_all('SELECT * FROM filament_empty_spool_presets WHERE enabled = TRUE ORDER BY sort_order, name, id');
?>
<div class="filament-mobile-shell" data-filament-scanner data-csrf-token="<?= e(csrf_token()) ?>" data-new-spool-auto-open="<?= $unknownToken !== '' ? '1' : '0' ?>" data-total-remaining="<?= e((string) $spoolRemainingTotal) ?>" data-total-initial="<?= e((string) $spoolInitialTotal) ?>">
<script type="application/json" data-filament-group-data><?= json_encode(array_map(static fn(array $row): array => ['id' => (int) $row['id'], 'name' => (string) $row['name'], 'manufacturer' => (string) ($row['manufacturer'] ?? ''), 'material' => (string) ($row['material'] ?? ''), 'colour' => (string) ($row['colour'] ?? ''), 'diameter_mm' => $row['diameter_mm'] !== null ? (float) $row['diameter_mm'] : null, 'remaining_weight_g' => $row['remaining_weight_g'] !== null ? (float) $row['remaining_weight_g'] : 0.0, 'initial_weight_g' => $row['initial_weight_g'] !== null ? (float) $row['initial_weight_g'] : null, 'spool_weight_g' => $row['spool_weight_g'] !== null ? (float) $row['spool_weight_g'] : null, 'storage_location' => (string) ($row['storage_location'] ?? ''), 'nfc_assigned' => ($row['nfc_status'] ?? '') === 'active'], $spools), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES) ?: '[]' ?></script>
<script type="application/json" data-filament-inventory-weights><?= json_encode(array_map(static fn(array $row): array => ['id' => (int) $row['id'], 'initial' => $row['initial_weight_g'] !== null ? (float) $row['initial_weight_g'] : null, 'remaining' => $row['remaining_weight_g'] !== null ? (float) $row['remaining_weight_g'] : null], $spools), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES) ?: '[]' ?></script>
<section class="panel filament-scan-panel">
    <div class="filament-inventory-header">
        <div><span class="eyebrow">Filament management</span><h2>Filament</h2><p>Scan a spool tag or manage inventory from a phone, tablet, or desktop.</p></div>
        <div class="spool-count-summary"><strong><?= number_format($spoolTotal) ?></strong><span><?= $spoolTotal === 1 ? 'spool' : 'spools' ?></span><?php if ($spoolVisible !== $spoolTotal): ?><small><?= number_format($spoolVisible) ?> of <?= number_format($spoolTotal) ?> shown</small><?php endif; ?></div>
    </div>
    <div class="filament-scan-actions"><button type="button" class="button primary large-touch" data-new-spool-open>New Spool</button><button type="button" class="button secondary large-touch" data-scan-qr>Scan QR</button><button type="button" class="button secondary large-touch" data-scan-nfc>Scan NFC</button><button type="button" class="button secondary large-touch" data-new-nfc-spool>Create spool + write NFC</button></div>
    <p class="help" data-filament-scan-status>QR works with a supported camera browser. NFC uses Web NFC when the device/browser supports it.</p>
</section>
<?php if ($unknownToken !== ''): ?><section class="callout warning"><strong>Unassigned PrintPilot tag</strong><p>This tag is not assigned to a spool yet. The New Spool window will open so you can create the spool and bind this identifier.</p></section><?php endif; ?>
<section class="panel filament-list-panel">
    <div class="panel-header"><div><h2>Spool inventory</h2><p>All filament information is stored in PrintPilot. NFC and QR contain only the spool identifier.</p></div></div>
    <form method="get" class="filament-list-filters" data-filament-filter-form><input type="hidden" name="page" value="inventory"><label>Search<input type="search" name="q" value="<?= e($spoolSearch) ?>" placeholder="Name, maker, material, colour, location"></label><label>Material<select name="material"><option value="">All materials</option><?php foreach ($spoolMaterials as $materialRow): $materialValue = (string) $materialRow['material']; ?><option value="<?= e($materialValue) ?>" <?= $spoolMaterial === $materialValue ? 'selected' : '' ?>><?= e($materialValue) ?></option><?php endforeach; ?></select></label><label>Sort<select name="sort"><option value="newest" <?= $spoolSort === 'newest' ? 'selected' : '' ?>>Date added</option><option value="name" <?= $spoolSort === 'name' ? 'selected' : '' ?>>Spool name</option><option value="manufacturer" <?= $spoolSort === 'manufacturer' ? 'selected' : '' ?>>Manufacturer</option><option value="material" <?= $spoolSort === 'material' ? 'selected' : '' ?>>Material</option><option value="remaining" <?= $spoolSort === 'remaining' ? 'selected' : '' ?>>Remaining weight</option><option value="location" <?= $spoolSort === 'location' ? 'selected' : '' ?>>Location</option></select></label><label>Direction<select name="direction"><option value="asc" <?= $spoolDirection === 'asc' ? 'selected' : '' ?>>Ascending</option><option value="desc" <?= $spoolDirection === 'desc' ? 'selected' : '' ?>>Descending</option></select></label><div class="filter-actions"><button class="button secondary" type="submit">Apply</button><?php if ($spoolSearch !== '' || $spoolMaterial !== ''): ?><a class="button ghost" href="?page=inventory">Clear</a><?php endif; ?></div></form>
    <?php if ($spools === []): ?><div class="empty-state"><strong><?= $spoolTotal > 0 ? 'No matching spools' : 'No filament recorded' ?></strong><p><?= $spoolTotal > 0 ? 'Change or clear the current filters.' : 'Use New Spool to add the first spool used in your workshop.' ?></p></div><?php else: ?>
    <div class="table-wrap filament-table-wrap"><table class="filament-list-table"><thead><tr><th>Spool</th><th>Manufacturer</th><th>Material</th><th>Colour</th><th>Remaining</th><th>Empty spool</th><th>Location</th><th>Tags</th></tr></thead><tbody><?php foreach ($spools as $spool): ?><tr><td><a class="filament-spool-link" href="?page=spool&id=<?= (int) $spool['id'] ?>"><strong><?= e((string) $spool['name']) ?></strong><?php if ($spool['purchase_cost']): ?><small><?= e((string) $spool['currency']) ?> <?= number_format((float) $spool['purchase_cost'], 2) ?><?php if (!empty($spool['purchased_from'])): ?> · <?= e((string) $spool['purchased_from']) ?><?php endif; ?></small><?php endif; ?></a></td><td><?= e((string) ($spool['manufacturer'] ?? '')) ?></td><td><?= e((string) ($spool['material'] ?? '')) ?></td><td><span class="filament-colour-value"><?= e((string) ($spool['colour'] ?? '')) ?></span></td><td><strong><?= e((string) ($spool['remaining_weight_g'] ?? '0')) ?> g</strong></td><td><?= $spool['spool_weight_g'] !== null ? e((string) $spool['spool_weight_g']) . ' g' : '—' ?></td><td><?= e((string) ($spool['storage_location'] ?? '')) ?></td><td><div class="tag-row"><span class="badge badge-neutral">QR</span><span class="badge <?= ($spool['nfc_status'] ?? '') === 'active' ? 'badge-success' : 'badge-muted' ?>">NFC <?= ($spool['nfc_status'] ?? '') === 'active' ? 'assigned' : 'optional' ?></span><?php if ((int) $spool['total_scans'] > 0): ?><span class="badge badge-info"><?= number_format((int) $spool['total_scans']) ?> scans</span><?php endif; ?></div></td></tr><?php endforeach; ?></tbody></table></div>
    <?php endif; ?>
</section>
<dialog class="modal-dialog filament-spool-dialog" id="new-spool-dialog" data-new-spool-dialog><form method="post" class="dialog-form form-stack" data-new-spool-form data-filament-weight-calculator><div class="dialog-header"><div><h2>New spool</h2><p>Create the PrintPilot record. Tag data remains only an identifier.</p></div><button type="button" class="icon-button" data-new-spool-close aria-label="Close">×</button></div><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="add_spool"><input type="hidden" name="tag_token" value="<?= e($unknownToken) ?>" data-new-spool-tag-token><input type="hidden" name="post_create" value="" data-new-spool-post-create><label>Name<input name="name" required placeholder="Black PLA"></label><div class="form-grid"><label>Manufacturer<input name="manufacturer"></label><label>Material<input name="material" placeholder="PLA"></label><label>Colour<input name="colour"></label><label>Diameter (mm)<input name="diameter_mm" type="number" min="0.5" max="5" step="0.01" value="1.75"></label><label>Initial filament weight (g)<input name="initial_weight_g" type="number" min="0" step="0.01"></label><label>Empty spool preset<select data-empty-spool-preset><option value="">Custom</option><?php foreach ($emptySpoolPresets as $preset): ?><option value="<?= e((string) $preset['weight_g']) ?>"><?= e((string) $preset['name']) ?> · <?= e(rtrim(rtrim(number_format((float) $preset['weight_g'], 2, '.', ''), '0'), '.')) ?> g</option><?php endforeach; ?></select></label><label>Empty spool weight (g)<input name="spool_weight_g" type="number" min="0" step="0.01" data-empty-spool-weight></label><label>Remaining spool weight (g)<input name="measured_total_weight_g" type="number" min="0" step="0.01" data-measured-total-weight placeholder="Current scale reading including spool"></label><label>Calculated filament remaining (g)<input name="remaining_weight_g" type="number" min="0" step="0.01" data-filament-remaining readonly aria-readonly="true"></label><div class="filament-weight-calculation help" data-filament-weight-status>Enter the remaining spool weight from the scale. PrintPilot will subtract the empty spool weight.</div><label>Purchased from<input name="purchased_from" placeholder="Store or supplier"></label><label>Purchase cost<input name="purchase_cost" type="number" min="0" step="0.01"></label><label>Currency<input name="currency" value="CAD" maxlength="3"></label><label>Purchase date<input name="purchase_date" type="date"></label><label>Storage location<input name="storage_location"></label></div><label>Notes<textarea name="notes" rows="3"></textarea></label><div class="dialog-actions"><button type="button" class="button secondary" data-new-spool-close>Cancel</button><button class="button primary large-touch" type="submit">Add spool</button></div></form></dialog>
<dialog class="modal-dialog filament-scan-dialog" data-qr-scan-dialog><div class="dialog-form"><div class="dialog-header"><div><h2>Scan spool QR</h2><p>Point the rear camera at a PrintPilot spool label.</p></div><button type="button" class="icon-button" data-qr-scan-close aria-label="Close">×</button></div><div class="qr-camera-stage"><video data-qr-video playsinline muted></video></div><p class="help" data-qr-status>Starting camera…</p><div class="qr-permission-help" data-qr-permission-help hidden><strong>PrintPilot camera access is blocked</strong><span>Your browser's main Camera setting is on, but this PrintPilot site is blocked.</span><button type="button" class="button primary" data-show-camera-steps>Show permission steps</button><div class="qr-permission-steps" data-camera-steps hidden><ol><li>Close this scanner.</li><li>Tap the <strong>sliders icon</strong> beside the PrintPilot address.</li><li>Tap <strong>Permissions</strong>, then <strong>Camera</strong>.</li><li>Select <strong>Allow</strong>, return here, and tap Try camera again.</li></ol><small>Android does not allow a website to open its own site-permission screen directly.</small></div><button type="button" class="button secondary" data-qr-retry>Try camera again</button></div><div class="dialog-actions"><button type="button" class="button secondary" data-qr-scan-close>Cancel</button></div></div></dialog>
</div>
<?php elseif ($page === 'spool'):
    $spoolId = (int) ($_GET['id'] ?? 0);
    $spoolToken = strtolower(trim((string) ($_GET['token'] ?? '')));
    if ($spoolId > 0) {
        $spool = db_one('SELECT * FROM filament_spools WHERE id = :id AND active = TRUE', ['id' => $spoolId]);
    } elseif (valid_uuid_token($spoolToken)) {
        $spool = db_one('SELECT * FROM filament_spools WHERE tag_token = :token AND active = TRUE', ['token' => $spoolToken]);
        if ($spool === null) redirect_to('inventory', ['unknown_token' => $spoolToken]);
    } else {
        $spool = null;
    }
    if ($spool !== null) {
        $spoolId = (int) $spool['id'];
        $scanKind = (string) ($_GET['tag_kind'] ?? '');
        if (in_array($scanKind, ['nfc','qr'], true) && valid_uuid_token((string) $spool['tag_token'])) {
            $serial = substr(trim((string) ($_GET['serial'] ?? '')), 0, 255);
            db_execute("INSERT INTO filament_spool_tags (spool_id, tag_kind, hardware_serial, status, scan_count, last_scanned_at) VALUES (:spool_id, :kind, NULLIF(:serial, ''), 'active', 1, NOW()) ON CONFLICT (spool_id, tag_kind) DO UPDATE SET hardware_serial = COALESCE(NULLIF(EXCLUDED.hardware_serial, ''), filament_spool_tags.hardware_serial), status = 'active', scan_count = filament_spool_tags.scan_count + 1, last_scanned_at = NOW(), updated_at = NOW()", ['spool_id' => $spoolId, 'kind' => $scanKind, 'serial' => $serial]);
        }
        $spoolTags = db_all('SELECT * FROM filament_spool_tags WHERE spool_id = :id ORDER BY tag_kind', ['id' => $spoolId]);
        $tagByKind = [];
        foreach ($spoolTags as $tagRow) $tagByKind[(string) $tagRow['tag_kind']] = $tagRow;
        $percent = (float) ($spool['initial_weight_g'] ?? 0) > 0 ? min(100, max(0, ((float)($spool['remaining_weight_g'] ?? 0) / (float)$spool['initial_weight_g']) * 100)) : 0;
        $nfcUrl = spool_tag_url((string) $spool['tag_token'], 'nfc');
        $emptySpoolPresets = db_all('SELECT * FROM filament_empty_spool_presets WHERE enabled = TRUE ORDER BY sort_order, name, id');
    }
?>
<?php if ($spool === null): ?><section class="panel empty-state"><strong>Spool not found</strong><p>The tag may have been deleted or the spool is no longer active.</p><a class="button secondary" href="?page=inventory">Back to Filament</a></section><?php else: ?>
<script type="application/json" data-spool-weight-values><?= json_encode([
    'initial_total' => $spool['initial_total_weight_g'] ?? $spool['initial_weight_g'],
    'initial_filament' => $spool['initial_weight_g'],
    'remaining_total' => $spool['measured_total_weight_g'] ?? (($spool['remaining_weight_g'] !== null && $spool['spool_weight_g'] !== null) ? (float) $spool['remaining_weight_g'] + (float) $spool['spool_weight_g'] : null),
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<div class="property-page-return"><a class="button secondary" href="?page=inventory">← Back to Filament</a></div>
<div class="spool-detail-grid" data-spool-page data-csrf-token="<?= e(csrf_token()) ?>" data-spool-id="<?= $spoolId ?>" data-nfc-url="<?= e($nfcUrl) ?>"<?= isset($_GET['write_nfc']) ? ' data-auto-write-nfc="1"' : '' ?>>
<section class="panel"><div class="panel-header"><div><span class="eyebrow">Filament spool</span><h2><?= e((string) $spool['name']) ?></h2><p><?= e(trim((string) ($spool['manufacturer'] ?? '') . ' ' . (string) ($spool['material'] ?? '') . ' ' . (string) ($spool['colour'] ?? ''))) ?></p></div></div><div class="spool-remaining"><strong><?= e((string) ($spool['remaining_weight_g'] ?? '0')) ?> g</strong><span>filament remaining</span><div class="progress"><span style="width: <?= number_format($percent,1,'.','') ?>%"></span></div><?php if ($spool['measured_total_weight_g'] !== null): ?><small>Remaining spool weight: <?= e((string) $spool['measured_total_weight_g']) ?> g<?php if ($spool['spool_weight_g'] !== null): ?> − <?= e((string) $spool['spool_weight_g']) ?> g empty spool<?php endif; ?></small><?php endif; ?></div><div class="filament-scan-actions"><button type="button" class="button primary large-touch" data-write-nfc>Write / replace NFC tag</button><a class="button secondary large-touch" href="?page=spool-label&id=<?= $spoolId ?>">Print QR information tag</a></div><p class="help" data-nfc-status>The NFC tag stores only this spool's PrintPilot URL/token.</p></section>
<section class="panel"><div class="panel-header"><div><h2>Spool details</h2><p>All filament data is stored only in PrintPilot.</p></div></div><form method="post" class="form-stack" data-filament-weight-calculator><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="update_spool"><input type="hidden" name="spool_id" value="<?= $spoolId ?>"><label>Name<input name="name" value="<?= e((string) $spool['name']) ?>" required></label><div class="form-grid"><label>Manufacturer<input name="manufacturer" value="<?= e((string) ($spool['manufacturer'] ?? '')) ?>"></label><label>Material<input name="material" value="<?= e((string) ($spool['material'] ?? '')) ?>"></label><label>Colour<input name="colour" value="<?= e((string) ($spool['colour'] ?? '')) ?>"></label><label>Diameter (mm)<input name="diameter_mm" type="number" min="0.5" max="5" step="0.01" value="<?= e((string) ($spool['diameter_mm'] ?? '1.75')) ?>"></label><label>Initial filament weight (g)<input name="initial_weight_g" type="number" min="0" step="0.01" value="<?= e((string) ($spool['initial_weight_g'] ?? '')) ?>"></label><label>Empty spool preset<select data-empty-spool-preset><option value="">Custom</option><?php foreach ($emptySpoolPresets as $preset): $presetWeight = (string) $preset['weight_g']; ?><option value="<?= e($presetWeight) ?>" <?= $spool['spool_weight_g'] !== null && abs((float) $spool['spool_weight_g'] - (float) $presetWeight) < 0.005 ? 'selected' : '' ?>><?= e((string) $preset['name']) ?> · <?= e(rtrim(rtrim(number_format((float) $presetWeight, 2, '.', ''), '0'), '.')) ?> g</option><?php endforeach; ?></select></label><label>Empty spool weight (g)<input name="spool_weight_g" type="number" min="0" step="0.01" value="<?= e((string) ($spool['spool_weight_g'] ?? '')) ?>" data-empty-spool-weight></label><label>Remaining spool weight (g)<input name="measured_total_weight_g" type="number" min="0" step="0.01" value="<?= e((string) ($spool['measured_total_weight_g'] ?? '')) ?>" data-measured-total-weight placeholder="Current scale reading including spool"></label><label>Calculated filament remaining (g)<input name="remaining_weight_g" type="number" min="0" step="0.01" value="<?= e((string) ($spool['remaining_weight_g'] ?? '')) ?>" data-filament-remaining readonly aria-readonly="true"></label><div class="filament-weight-calculation help" data-filament-weight-status>Enter the remaining spool weight from the scale. PrintPilot will subtract the empty spool weight.</div><label>Purchased from<input name="purchased_from" value="<?= e((string) ($spool['purchased_from'] ?? '')) ?>"></label><label>Purchase cost<input name="purchase_cost" type="number" min="0" step="0.01" value="<?= e((string) ($spool['purchase_cost'] ?? '')) ?>"></label><label>Currency<input name="currency" maxlength="3" value="<?= e((string) ($spool['currency'] ?? 'CAD')) ?>"></label><label>Purchase date<input name="purchase_date" type="date" value="<?= e((string) ($spool['purchase_date'] ?? '')) ?>"></label><label>Storage location<input name="storage_location" value="<?= e((string) ($spool['storage_location'] ?? '')) ?>"></label></div><label>Notes<textarea name="notes" rows="4"><?= e((string) ($spool['notes'] ?? '')) ?></textarea></label><button class="button primary">Save spool</button></form></section>
<aside class="panel"><div class="panel-header"><div><h2>Tag information</h2><p>NFC and QR are identifiers only.</p></div></div><dl class="property-list"><div><dt>Token</dt><dd><code class="property-hash"><?= e((string) $spool['tag_token']) ?></code></dd></div><div><dt>QR</dt><dd><?= isset($tagByKind['qr']) && $tagByKind['qr']['status'] === 'active' ? 'Generated / active' : 'Available to print' ?></dd></div><div><dt>QR scans</dt><dd><?= number_format((int) ($tagByKind['qr']['scan_count'] ?? 0)) ?></dd></div><div><dt>NFC</dt><dd><?= isset($tagByKind['nfc']) && $tagByKind['nfc']['status'] === 'active' ? 'Assigned' : 'Not assigned' ?></dd></div><div><dt>NFC serial</dt><dd><?= e((string) ($tagByKind['nfc']['hardware_serial'] ?? 'Not exposed by device')) ?></dd></div><div><dt>NFC scans</dt><dd><?= number_format((int) ($tagByKind['nfc']['scan_count'] ?? 0)) ?></dd></div><div><dt>Last scanned</dt><dd><?= e((string) (($tagByKind['nfc']['last_scanned_at'] ?? $tagByKind['qr']['last_scanned_at'] ?? '') ?: 'Never')) ?></dd></div></dl><div class="qr-spool-preview"><img src="spool-qr.php?token=<?= e((string) $spool['tag_token']) ?>" alt="Spool QR code"></div><div class="stacked-actions"><button type="button" class="button secondary" data-erase-nfc>Erase / unassign NFC tag</button><a class="button primary" href="?page=spool-label&id=<?= $spoolId ?>">QR label options</a></div><hr class="panel-divider"><form method="post" onsubmit="return confirm('Delete this spool from active inventory? Existing NFC and printed QR tags will stop resolving to an active spool.');"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="delete_spool"><input type="hidden" name="spool_id" value="<?= $spoolId ?>"><button class="button danger">Delete spool</button></form></aside>
</div>
<?php endif; ?>
<?php elseif ($page === 'spool-label'):
    $spoolId = (int) ($_GET['id'] ?? 0);
    $spool = db_one('SELECT * FROM filament_spools WHERE id = :id AND active = TRUE', ['id' => $spoolId]);
    if ($spool !== null) {
        db_execute("INSERT INTO filament_spool_tags (spool_id, tag_kind, status) VALUES (:spool_id, 'qr', 'active') ON CONFLICT (spool_id, tag_kind) DO UPDATE SET status = 'active', updated_at = NOW()", ['spool_id' => $spoolId]);
    }
    $defaultLabelPresets = [
        ['name' => '50 × 30 mm', 'width_mm' => 50, 'height_mm' => 30, 'density' => 6, 'default' => true],
        ['name' => '60 × 40 mm', 'width_mm' => 60, 'height_mm' => 40, 'density' => 6, 'default' => false],
        ['name' => '70 × 50 mm', 'width_mm' => 70, 'height_mm' => 50, 'density' => 6, 'default' => false],
    ];
    $labelPresets = setting_value('label_printers.presets', $defaultLabelPresets);
    if (!is_array($labelPresets) || $labelPresets === []) $labelPresets = $defaultLabelPresets;
    $labelSizes = [];
    $defaultLabelSize = 'preset-0';
    $hasDefaultLabelPreset = false;
    foreach ($labelPresets as $index => $preset) {
        if (!is_array($preset)) continue;
        $labelSizes['preset-' . $index] = [(float) ($preset['width_mm'] ?? 50), (float) ($preset['height_mm'] ?? 30)];
        if (!$hasDefaultLabelPreset && !empty($preset['default'])) { $defaultLabelSize = 'preset-' . $index; $hasDefaultLabelPreset = true; }
    }
    if ($labelSizes === []) { $labelPresets = $defaultLabelPresets; $labelSizes = ['preset-0' => [50, 30], 'preset-1' => [60, 40], 'preset-2' => [70, 50]]; }
    if (!$hasDefaultLabelPreset && isset($labelPresets[0]) && is_array($labelPresets[0])) $labelPresets[0]['default'] = true;
    $requestedLabelSize = (string) ($_GET['size'] ?? $defaultLabelSize);
    if (!array_key_exists($requestedLabelSize, $labelSizes) && preg_match('/^(\d+(?:\.\d+)?)x(\d+(?:\.\d+)?)$/', $requestedLabelSize, $legacySize)) {
        foreach ($labelSizes as $presetKey => [$presetWidth, $presetHeight]) {
            if (abs($presetWidth - (float) $legacySize[1]) < 0.05 && abs($presetHeight - (float) $legacySize[2]) < 0.05) { $requestedLabelSize = $presetKey; break; }
        }
    }
    $labelSize = array_key_exists($requestedLabelSize, $labelSizes) ? $requestedLabelSize : $defaultLabelSize;
    [$labelWidthMm, $labelHeightMm] = $labelSizes[$labelSize];
    $labelWidthMm = round((float) $labelWidthMm, 1);
    $labelHeightMm = round((float) $labelHeightMm, 1);
    $selectedLabelPresetIndex = (int) substr($labelSize, strlen('preset-'));
    $labelDensity = max(1, min(8, (int) ($labelPresets[$selectedLabelPresetIndex]['density'] ?? 6)));
    $copies = max(1, min(20, (int) ($_GET['copies'] ?? 1)));
    $fieldNames = ['manufacturer','material','colour','remaining','purchased_from','cost','purchase_date','location'];
    $selectedFields = isset($_GET['fields']) && is_array($_GET['fields']) ? array_values(array_intersect($fieldNames, array_map('strval', $_GET['fields']))) : $fieldNames;
?>
<?php if ($spool === null): ?><section class="panel empty-state"><strong>Spool not found</strong><a class="button secondary" href="?page=inventory">Back to Filament</a></section><?php else: ?>
<script type="application/json" data-label-size-presets><?= json_encode(array_values(array_map(static fn(array $preset, int $index): array => ['id' => 'preset-' . $index, 'name' => (string) ($preset['name'] ?? ('Preset ' . ($index + 1))), 'width_mm' => (float) ($preset['width_mm'] ?? 50), 'height_mm' => (float) ($preset['height_mm'] ?? 30), 'density' => max(1, min(8, (int) ($preset['density'] ?? 6))), 'default' => !empty($preset['default'])], $labelPresets, array_keys($labelPresets))), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?: '[]' ?></script>
<script type="application/json" data-label-printer-settings><?= json_encode(['density' => setting_int('label_printers.m220_density', 6, 1, 8)], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<div class="label-page-controls no-print"><div class="property-page-return"><a class="button secondary" href="?page=spool&id=<?= $spoolId ?>">← Back to spool</a></div><section class="panel"><div class="panel-header"><div><h2>QR informational tag</h2><p>The QR contains only the PrintPilot spool identifier. The text shown on the label is rendered from the current database record.</p></div><button type="button" class="button secondary" onclick="window.print()">System print</button></div><form method="get" class="form-stack"><input type="hidden" name="page" value="spool-label"><input type="hidden" name="id" value="<?= $spoolId ?>"><div class="form-grid"><label>Label size<select name="size"><option value="50x30" <?= $labelSize==='50x30'?'selected':'' ?>>50 × 30 mm (M220)</option><option value="60x40" <?= $labelSize==='60x40'?'selected':'' ?>>60 × 40 mm (M220)</option><option value="70x50" <?= $labelSize==='70x50'?'selected':'' ?>>70 × 50 mm (M220)</option><option value="2x1" <?= $labelSize==='2x1'?'selected':'' ?>>2 × 1 inch</option><option value="3x2" <?= $labelSize==='3x2'?'selected':'' ?>>3 × 2 inch</option><option value="4x2" <?= $labelSize==='4x2'?'selected':'' ?>>4 × 2 inch (scaled to M220 width)</option></select></label><label>Copies<input type="number" name="copies" min="1" max="20" value="<?= $copies ?>"></label></div><fieldset><legend>Information printed beside the QR</legend><div class="label-field-options"><?php foreach (['manufacturer'=>'Manufacturer','material'=>'Material','colour'=>'Colour','remaining'=>'Remaining weight','purchased_from'=>'Purchased from','cost'=>'Cost','purchase_date'=>'Purchase date','location'=>'Storage location'] as $field=>$label): ?><label class="checkbox-row"><input type="checkbox" name="fields[]" value="<?= e($field) ?>" <?= in_array($field,$selectedFields,true)?'checked':'' ?>> <?= e($label) ?></label><?php endforeach; ?></div></fieldset><button class="button secondary">Update preview</button></form></section></div>
<?php $m220Lines=[(string)$spool['name']]; foreach (['manufacturer','material','colour'] as $field) { if (in_array($field,$selectedFields,true) && !empty($spool[$field])) $m220Lines[]=(string)$spool[$field]; } if (in_array('remaining',$selectedFields,true) && $spool['remaining_weight_g'] !== null) $m220Lines[]=(string)$spool['remaining_weight_g'].' g remaining'; if (in_array('location',$selectedFields,true) && !empty($spool['storage_location'])) $m220Lines[]=(string)$spool['storage_location']; $m220Lines[]='PrintPilot spool #'.$spoolId; ?>
<section class="panel m220-print-panel no-print" data-m220-label data-label-width-mm="<?= e((string)$labelWidthMm) ?>" data-label-height-mm="<?= e((string)$labelHeightMm) ?>" data-copies="<?= $copies ?>" data-density="6" data-qr-url="spool-qr.php?token=<?= e((string)$spool['tag_token']) ?>" data-label-lines="<?= e(json_encode($m220Lines, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '[]') ?>"><div class="panel-header"><div><h2>Print directly to Phomemo M220</h2><p>Use Chrome or Edge on Android from PrintPilot's secure HTTPS address.</p></div><span class="badge badge-info">203 DPI · Bluetooth</span></div><div class="m220-print-actions"><button type="button" class="button secondary large-touch" data-m220-connect>Connect M220</button><button type="button" class="button primary large-touch" data-m220-print disabled>Print <?= $copies === 1 ? 'label' : $copies . ' labels' ?></button></div><progress data-m220-progress max="100" value="0" hidden></progress><p class="help" data-m220-status>Turn on the M220, then connect it. The first connection opens Android's Bluetooth picker.</p></section>
<div class="qr-label-sheet qr-label-size-<?= e($labelSize) ?>"><?php for ($copy=0;$copy<$copies;$copy++): ?><article class="qr-info-label"><img src="spool-qr.php?token=<?= e((string) $spool['tag_token']) ?>" alt="QR"><div class="qr-label-info"><strong><?= e((string) $spool['name']) ?></strong><?php if (in_array('manufacturer',$selectedFields,true) && $spool['manufacturer']): ?><span><?= e((string) $spool['manufacturer']) ?></span><?php endif; ?><?php if (in_array('material',$selectedFields,true) && $spool['material']): ?><span><?= e((string) $spool['material']) ?></span><?php endif; ?><?php if (in_array('colour',$selectedFields,true) && $spool['colour']): ?><span><?= e((string) $spool['colour']) ?></span><?php endif; ?><?php if (in_array('remaining',$selectedFields,true) && $spool['remaining_weight_g'] !== null): ?><span><?= e((string) $spool['remaining_weight_g']) ?> g remaining</span><?php endif; ?><?php if (in_array('purchased_from',$selectedFields,true) && $spool['purchased_from']): ?><span>From: <?= e((string) $spool['purchased_from']) ?></span><?php endif; ?><?php if (in_array('cost',$selectedFields,true) && $spool['purchase_cost']): ?><span><?= e((string) $spool['currency']) ?> <?= number_format((float)$spool['purchase_cost'],2) ?></span><?php endif; ?><?php if (in_array('purchase_date',$selectedFields,true) && $spool['purchase_date']): ?><span><?= e((string) $spool['purchase_date']) ?></span><?php endif; ?><?php if (in_array('location',$selectedFields,true) && $spool['storage_location']): ?><span><?= e((string) $spool['storage_location']) ?></span><?php endif; ?><small>PrintPilot spool #<?= $spoolId ?></small></div></article><?php endfor; ?></div>
<?php endif; ?>
<?php elseif ($page === 'imports'):
    $sidecarCount = db_one("SELECT COUNT(*) AS count FROM models WHERE external_source = 'manyfold-sidecar'")['count'] ?? 0;
?>
<div class="content-grid two-thirds"><section class="panel"><div class="panel-header"><div><h2>Manyfold migration</h2><p>The first migration path is included in this release.</p></div><?= status_badge('active') ?></div><div class="feature-list"><div><span>1</span><div><strong>Mount the Manyfold library</strong><p>Make the existing model directory available to this server by local disk, NFS, or SMB.</p></div></div><div><span>2</span><div><strong>Add it as an imported library</strong><p>Add an imported library under Settings → Libraries.</p></div></div><div><span>3</span><div><strong>Run a scan</strong><p>PrintPilot reads each <code>datapackage.json</code> and imports title, description, creator, licence, source URL, tags, and files.</p></div></div><div><span>4</span><div><strong>Review the migration</strong><p>Original files remain untouched. Exact duplicates are detected by SHA-256.</p></div></div></div><div class="callout success"><strong><?= number_format((int) $sidecarCount) ?> Manyfold sidecar models imported</strong><p>Database/API migration adapters will build on the external source IDs already present in this schema.</p></div></section><section class="panel"><div class="panel-header"><h2>Planned import adapters</h2></div><ul class="roadmap-list"><li><span class="badge badge-success">Available</span> Filesystem plus <code>datapackage.json</code></li><li><span class="badge badge-warning">Next</span> Manyfold PostgreSQL/MySQL/SQLite migration bundle</li><li><span class="badge badge-warning">Next</span> Remote Manyfold REST API import</li><li><span class="badge badge-neutral">Later</span> Incremental two-system synchronization</li></ul></section></div>
<?php elseif ($page === 'activity'):
    $activity = db_all('SELECT a.*, u.display_name FROM audit_log a LEFT JOIN users u ON u.id = a.user_id ORDER BY a.created_at DESC LIMIT 250');
?>
<section class="panel"><div class="panel-header"><div><h2>Audit history</h2><p>Administrative and workshop changes are recorded here.</p></div></div><div class="table-wrap"><table><thead><tr><th>Time</th><th>User</th><th>Action</th><th>Details</th></tr></thead><tbody><?php foreach ($activity as $row): ?><tr><td><?= e(gmdate('Y-m-d H:i', strtotime((string) $row['created_at']))) ?> UTC</td><td><?= e((string) ($row['display_name'] ?: 'System')) ?></td><td><code><?= e((string) $row['action']) ?></code></td><td><?= e((string) $row['details']) ?></td></tr><?php endforeach; ?></tbody></table></div></section>
<?php elseif ($page === 'scan'):
    $scanId = (int) ($_GET['id'] ?? 0);
    $scan = db_one('SELECT sr.*, l.name AS library_name, l.id AS library_id FROM scan_runs sr JOIN libraries l ON l.id = sr.library_id WHERE sr.id = :id', ['id' => $scanId]);
    if ($scan === null): ?><section class="panel empty-state"><strong>Scan not found</strong><a class="button secondary" href="?page=libraries">Back to libraries</a></section><?php else:
        $warnings = json_decode((string) $scan['warnings'], true); if (!is_array($warnings)) $warnings = [];
        $duration = $scan['completed_at'] ? max(0, strtotime((string) $scan['completed_at']) - strtotime((string) $scan['started_at'])) : null;
        $history = db_all('SELECT id, status, files_seen, models_seen, started_at, completed_at FROM scan_runs WHERE library_id = :library_id ORDER BY started_at DESC LIMIT 25', ['library_id' => (int) $scan['library_id']]);
?>
<div class="content-grid two-thirds"><section class="panel"><div class="panel-header"><div><h2><?= e((string) $scan['library_name']) ?> scan</h2><p>Started <?= e(gmdate('Y-m-d H:i:s', strtotime((string) $scan['started_at']))) ?> UTC<?= $duration !== null ? ' · ' . $duration . ' seconds' : '' ?></p></div><?= status_badge((string) $scan['status']) ?></div><div class="scan-metric-grid"><div><span>Models</span><strong><?= number_format((int) $scan['models_seen']) ?></strong></div><div><span>Files</span><strong><?= number_format((int) $scan['files_seen']) ?></strong></div><div><span>Added</span><strong><?= number_format((int) $scan['files_added']) ?></strong></div><div><span>Updated</span><strong><?= number_format((int) $scan['files_updated']) ?></strong></div><div><span>Missing</span><strong><?= number_format((int) $scan['files_missing']) ?></strong></div><div><span>Warnings</span><strong><?= number_format(count($warnings)) ?></strong></div></div><?php if ($warnings !== []): ?><section class="scan-issues"><h3>Warnings</h3><?php foreach ($warnings as $warning): ?><article><span class="badge badge-warning">Warning</span><p><?= e(is_string($warning) ? $warning : json_encode($warning, JSON_UNESCAPED_SLASHES)) ?></p></article><?php endforeach; ?></section><?php else: ?><div class="callout success"><strong>No warnings recorded</strong><p>This scan completed without warning details.</p></div><?php endif; ?><?php if ($scan['error_message']): ?><div class="callout danger"><strong>Scan error</strong><p><?= e((string) $scan['error_message']) ?></p><details><summary>Technical details</summary><pre><?= e((string) $scan['error_message']) ?></pre></details></div><?php endif; ?><div class="toolbar-actions"><a class="button secondary" href="?page=browser&library_id=<?= (int) $scan['library_id'] ?>">Open library</a><form method="post"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="scan_library"><input type="hidden" name="library_id" value="<?= (int) $scan['library_id'] ?>"><button class="button primary">Retry scan</button></form><button type="button" class="button secondary" data-copy-text="<?= e((string) (($scan['error_message'] ?: implode("\n", array_map('strval', $warnings))))) ?>">Copy technical details</button></div></section><section class="panel"><div class="panel-header"><div><h2>Scan history</h2><p>Previous runs for this library</p></div></div><div class="activity-list"><?php foreach ($history as $row): ?><a class="activity-item linked-activity" href="?page=scan&id=<?= (int) $row['id'] ?>"><div><strong><?= e(gmdate('Y-m-d H:i:s', strtotime((string) $row['started_at']))) ?> UTC</strong><small><?= (int) $row['models_seen'] ?> models · <?= (int) $row['files_seen'] ?> files</small></div><?= status_badge((string) $row['status']) ?></a><?php endforeach; ?></div></section></div>
<?php endif; ?>
<?php elseif ($page === 'trash'):
    $trashItems = db_all("SELECT ti.*, l.name AS library_name, u.display_name AS deleted_by_name FROM trash_items ti JOIN libraries l ON l.id = ti.library_id LEFT JOIN users u ON u.id = ti.deleted_by WHERE ti.status = 'active' ORDER BY ti.deleted_at DESC LIMIT 250");
?>
<section class="panel"><div class="panel-header"><div><h2>Trash</h2><p>Deleted models, files, and folders can be restored to their original location.</p></div><a class="button secondary" href="?page=browser">Back to File Manager</a></div><?php if ($trashItems === []): ?><div class="empty-state"><strong>Trash is empty</strong><p>Deleted managed-library items will appear here.</p></div><?php else: ?><div class="trash-list"><?php foreach ($trashItems as $item): $meta = json_decode((string) $item['metadata'], true); if (!is_array($meta)) $meta = []; ?><article class="trash-card"><div><span class="badge badge-muted"><?= e(ucfirst((string) $item['item_type'])) ?></span><strong><?= e((string) $item['original_name']) ?></strong><small><?= e((string) $item['library_name']) ?> / <?= e((string) $item['original_relative_path']) ?></small><small>Deleted <?= e(gmdate('Y-m-d H:i', strtotime((string) $item['deleted_at']))) ?> UTC by <?= e((string) ($item['deleted_by_name'] ?: 'System')) ?><?php if (isset($meta['files'])): ?> · <?= (int) $meta['files'] ?> files<?php endif; ?></small></div><form method="post"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="restore_trash"><input type="hidden" name="trash_id" value="<?= e((string) $item['id']) ?>"><button class="button primary small">Restore</button></form></article><?php endforeach; ?></div><?php endif; ?></section>
<?php elseif ($page === 'packages'):
    require_permission($user, 'manage_packages');
    $packages = db_all('SELECT pu.*, u.display_name AS uploaded_by_name FROM package_uploads pu LEFT JOIN users u ON u.id = pu.uploaded_by ORDER BY pu.uploaded_at DESC LIMIT 10');
    $currentRelease = realpath('/opt/printpilot/current') ?: '';
    $releasePaths = glob('/opt/printpilot/releases/*', GLOB_ONLYDIR) ?: [];
    usort($releasePaths, static fn(string $a, string $b): int => version_compare(basename($b), basename($a)));
    $releasePaths = array_slice($releasePaths, 0, 10);
    $watchPackage = (string) ($_GET['watch'] ?? '');
?>
<?php require __DIR__ . '/../src/github_updates_panel.php'; ?>
<div class="content-grid two-thirds">
<section class="panel"><div class="panel-header"><div><h2>Package history</h2><p>Validate, install, and review cumulative PrintPilot packages.</p></div><span class="badge badge-success">Current v<?= e(app_version()) ?></span></div>
<?php if ($watchPackage !== ''): ?><div class="callout" data-package-watch="<?= e($watchPackage) ?>"><strong>Package operation in progress</strong><p data-package-watch-message>Checking package status…</p></div><?php endif; ?>
<?php if ($packages === []): ?><div class="empty-state"><strong>No packages uploaded</strong><p>Upload the next cumulative release from this page.</p></div><?php else: ?><div class="package-list"><?php foreach ($packages as $package): $metadata = json_decode((string) $package['metadata'], true); if (!is_array($metadata)) $metadata = []; ?><article class="package-card"><div class="package-main"><div><strong><?= e((string) ($package['package_version'] ?: $package['original_name'])) ?></strong><small><?= e((string) $package['original_name']) ?> · <?= e(human_bytes($package['size_bytes'])) ?> · <?= e((string) ($package['uploaded_by_name'] ?: 'System')) ?></small></div><?= status_badge((string) $package['status']) ?></div><?php if (!empty($metadata['features'])): ?><p><?= e(implode(' · ', array_map('strval', array_slice($metadata['features'], 0, 4)))) ?></p><?php endif; ?><?php if ($package['error_message']): ?><div class="callout danger"><strong>Package error</strong><p><?= e((string) $package['error_message']) ?></p></div><?php endif; ?><div class="package-actions"><?php if (in_array((string) $package['status'], ['queued','installing'], true)): ?><span class="muted">Installation is running in the background.</span><?php endif; ?><?php if ((string) $package['status'] === 'validated'): ?><form method="post" class="inline-form confirm-install-form" onsubmit="return confirm('Install PrintPilot <?= e((string) $package['package_version']) ?> now? A backup and health validation will run automatically.');"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="install_package"><input type="hidden" name="package_id" value="<?= e((string) $package['id']) ?>"><button class="button primary small" type="submit">Install package</button></form><?php endif; ?><a class="button secondary small" href="package-download.php?id=<?= e((string) $package['id']) ?>">Download package</a><a class="button secondary small" href="api/package-status.php?id=<?= e((string) $package['id']) ?>">Status JSON</a><a class="button secondary small" href="package-log.php?id=<?= e((string) $package['id']) ?>">Installation log</a></div></article><?php endforeach; ?></div><?php endif; ?>
</section>
<section class="stack"><section class="panel"><div class="panel-header"><div><h2>Upload package</h2><p>Drop the next cumulative PrintPilot release here.</p></div></div><form method="post" enctype="multipart/form-data" class="form-stack ajax-upload-form" data-upload-form data-upload-kind="package" data-max-bytes="<?= effective_package_upload_limit_mb() * 1024 * 1024 ?>" data-max-files="1"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="upload_package"><div class="upload-drop-zone package-drop-zone" data-upload-drop-zone tabindex="0"><strong>Drop a PrintPilot .tar.gz package here</strong><span>The package is validated automatically before installation is enabled.</span><button type="button" class="button secondary small" data-browse-files>Browse package</button></div><input class="visually-hidden" name="package_file" type="file" accept=".tar.gz,.gz,application/gzip" data-file-input><div class="upload-queue" data-upload-queue hidden></div><div class="upload-progress" data-upload-progress hidden><span data-upload-progress-bar></span></div><div class="upload-status-line"><p class="upload-status" data-upload-status></p><button type="button" class="upload-inline-cancel" data-upload-cancel hidden>Cancel</button></div></form><div class="callout"><strong>Automatic safety checks</strong><p>Packages are extracted outside the web root, checked for unsafe paths and links, verified against their SHA-256 manifest, and statically validated before the Install button is enabled.</p></div></section>
<section class="panel"><div class="panel-header"><div><h2>Installed releases</h2><p>Roll back the application symlink without deleting model data.</p></div></div><div class="activity-list"><?php foreach ($releasePaths as $releasePath): $version = basename($releasePath); $active = realpath($releasePath) === $currentRelease; ?><div class="activity-item"><div><strong>PrintPilot <?= e($version) ?></strong><small><?= $active ? 'Currently active' : e($releasePath) ?></small></div><?php if ($active): ?><span class="badge badge-success">Active</span><?php elseif ($user['role'] === 'owner'): ?><form method="post" class="inline-form" onsubmit="return confirm('Roll back the active application to PrintPilot <?= e($version) ?>?');"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="rollback_release"><input type="hidden" name="release_version" value="<?= e($version) ?>"><button class="button danger small">Roll back</button></form><?php endif; ?></div><?php endforeach; ?></div></section></section></div>
<?php elseif ($page === 'settings'):
    $settingsTabs = [
        'general' => 'General', 'libraries' => 'Libraries', 'storage' => 'Storage', 'models-uploads' => 'Models & Uploads',
        'file-manager' => 'File Manager', 'viewer-previews' => '3D Viewer & Previews', 'printers' => 'Printers',
        'label-printers' => 'Label Printers', 'filament' => 'Filament', 'mobile-https' => 'Mobile HTTPS', 'package-manager' => 'Package Manager',
        'users-permissions' => 'Users & Permissions', 'authentication' => 'Authentication', 'notifications' => 'Notifications',
        'backups-restore' => 'Backups & Restore', 'monitoring-health' => 'Monitoring & Health', 'logs-audit' => 'Logs & Audit',
        'integrations' => 'Integrations', 'advanced' => 'Advanced'
    ];
    $settingsTab = (string) ($_GET['tab'] ?? 'general');
    if (!isset($settingsTabs[$settingsTab])) $settingsTab = 'general';
    if ($settingsTab === 'users-permissions') { require_permission($user, 'manage_users'); }
    if ($settingsTab === 'package-manager') { require_permission($user, 'manage_packages'); }
    $migrationRows = db_all('SELECT * FROM schema_migrations ORDER BY applied_at');
    $users = db_all("SELECT id, display_name, email, role, active, last_login_at, permissions, mfa_enabled, mfa_enrolled_at FROM users WHERE is_open_access = FALSE ORDER BY CASE role WHEN 'owner' THEN 1 WHEN 'admin' THEN 2 WHEN 'member' THEN 3 ELSE 4 END, display_name");
    $permissionLabels = available_permission_labels();
    $currentAccount = !is_anonymous_user($user) && empty($user['is_open_access']) ? db_one('SELECT id, email, display_name, role, mfa_enabled, mfa_enrolled_at FROM users WHERE id = :id', ['id' => (int) $user['id']]) : null;
    $mfaEnrollmentSecret = (string) ($_SESSION['mfa_enrollment_secret'] ?? '');
    $mfaRecoveryCodes = $_SESSION['mfa_new_recovery_codes'] ?? [];
    unset($_SESSION['mfa_new_recovery_codes']);
?>
<div class="settings-layout"><nav class="settings-tabs" aria-label="Settings sections"><?php foreach ($settingsTabs as $key => $label): ?><a class="<?= $settingsTab === $key ? 'active' : '' ?>" href="?page=settings&tab=<?= e($key) ?>"><?= e($label) ?></a><?php endforeach; ?></nav><section class="settings-content">
<?php if ($settingsTab === 'general'): ?><section class="panel"><div class="panel-header"><div><h2>General</h2><p>Application identity and installation details.</p></div></div><dl class="definition-list"><div><dt>Application</dt><dd><?= e(app_name()) ?></dd></div><div><dt>Version</dt><dd><?= e(app_version()) ?></dd></div><div><dt>URL</dt><dd><?= e(app_url()) ?></dd></div><div><dt>PHP</dt><dd><?= e(PHP_VERSION) ?></dd></div><div><dt>Database</dt><dd><?= e((string) db()->getAttribute(PDO::ATTR_SERVER_VERSION)) ?></dd></div></dl></section>
<?php elseif ($settingsTab === 'libraries'): ?><div class="content-grid two-thirds"><section class="panel"><div class="panel-header"><div><h2>Library defaults</h2><p>Normal Add Library actions always create managed PrintPilot storage.</p></div></div><form method="post" class="form-stack"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="save_settings"><input type="hidden" name="settings_tab" value="libraries"><label>Default scan interval<input type="number" min="5" max="10080" name="libraries.default_scan_interval_minutes" value="<?= setting_int('libraries.default_scan_interval_minutes', 60, 5, 10080) ?>"><small>Minutes between automatic scans.</small></label><label>Default library type<input value="Managed by PrintPilot" disabled></label><button class="button primary">Save library defaults</button></form></section><section class="panel"><div class="panel-header"><div><h2>Advanced library source</h2><p>Add existing server folders, NAS mounts, or Manyfold import storage.</p></div></div><form method="post" class="form-stack" data-advanced-library-form><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="add_advanced_library"><label>Name<input name="name" required></label><label>Library type<select name="library_type"><option value="existing">Existing server or NAS folder</option><option value="imported">Manyfold import folder</option></select></label><label>Absolute server path<input name="root_path" required placeholder="/mnt/nas/3d-models"></label><label>Access mode<select name="existing_mode"><option value="read_only">Read-only indexing</option><option value="managed">Allow PrintPilot to manage files</option></select></label><label>Scan interval<input type="number" name="scan_interval_minutes" min="5" max="10080" value="60"></label><button class="button primary">Add advanced library</button></form></section></div>
<?php elseif ($settingsTab === 'storage'): ?><section class="panel"><div class="panel-header"><div><h2>Storage</h2><p>Canonical protected storage paths.</p></div></div><dl class="definition-list"><div><dt>Main models</dt><dd><code>/srv/printpilot/models</code></dd></div><div><dt>Managed libraries</dt><dd><code><?= e(env_value('MANAGED_LIBRARY_ROOT', '/srv/printpilot/libraries')) ?></code></dd></div><div><dt>Application data</dt><dd><code><?= e(app_data_dir()) ?></code></dd></div><div><dt>Trash</dt><dd><code><?= e(trash_root_dir()) ?></code></dd></div></dl></section>
<?php elseif ($settingsTab === 'models-uploads'):
    $configuredUploadLimits = configured_php_upload_limits();
    $effectiveUploadLimits = effective_php_upload_limits();
    $expectedEffectiveLimits = [
        'upload_max_filesize' => $configuredUploadLimits['upload_max_filesize_mb'] . 'M',
        'post_max_size' => $configuredUploadLimits['post_max_size_mb'] . 'M',
        'memory_limit' => $configuredUploadLimits['memory_limit_mb'] . 'M',
        'max_execution_time' => (string) $configuredUploadLimits['max_execution_time'],
        'max_input_time' => (string) $configuredUploadLimits['max_input_time'],
        'max_file_uploads' => (string) $configuredUploadLimits['max_file_uploads'],
    ];
    $uploadLimitsApplied = true;
    foreach ($expectedEffectiveLimits as $key => $value) {
        if ((string) ($effectiveUploadLimits[$key] ?? '') !== $value) { $uploadLimitsApplied = false; break; }
    }
?>
<div class="content-grid two-thirds">
<section class="panel"><div class="panel-header"><div><h2>Upload limits</h2><p>Control the PrintPilot application limit and the active Apache PHP upload limits.</p></div><?= $uploadLimitsApplied ? status_badge('active') : status_badge('queued') ?></div>
<form method="post" class="form-stack"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="save_settings"><input type="hidden" name="settings_tab" value="models-uploads">
<div class="form-grid">
<label>PrintPilot model upload limit (MB)<input name="uploads.model_max_mb" type="number" min="1" max="8192" value="<?= setting_int('uploads.model_max_mb', 256, 1, 8192) ?>"><small>Must not exceed PHP upload_max_filesize.</small></label>
<label>upload_max_filesize (MB)<input name="php.upload_max_filesize_mb" type="number" min="1" max="8192" value="<?= (int) $configuredUploadLimits['upload_max_filesize_mb'] ?>"></label>
<label>post_max_size (MB)<input name="php.post_max_size_mb" type="number" min="2" max="16384" value="<?= (int) $configuredUploadLimits['post_max_size_mb'] ?>"><small>Must be larger than upload_max_filesize.</small></label>
<label>memory_limit (MB)<input name="php.memory_limit_mb" type="number" min="128" max="16384" value="<?= (int) $configuredUploadLimits['memory_limit_mb'] ?>"></label>
<label>max_execution_time (seconds)<input name="php.max_execution_time" type="number" min="30" max="3600" value="<?= (int) $configuredUploadLimits['max_execution_time'] ?>"></label>
<label>max_input_time (seconds)<input name="php.max_input_time" type="number" min="30" max="3600" value="<?= (int) $configuredUploadLimits['max_input_time'] ?>"></label>
<label>max_file_uploads<input name="php.max_file_uploads" type="number" min="1" max="1000" value="<?= (int) $configuredUploadLimits['max_file_uploads'] ?>"><small>Maximum number of files in one folder upload.</small></label>
</div>
<div class="dialog-actions"><button class="button secondary" type="submit" name="restore_upload_defaults" value="1">Restore defaults</button><button class="button primary" type="submit">Save and apply</button></div></form>
<div class="callout <?= $uploadLimitsApplied ? 'success' : 'warning' ?>"><strong><?= $uploadLimitsApplied ? 'Server values are active' : 'Server values differ from the configured values' ?></strong><p><?= $uploadLimitsApplied ? 'Apache is using the values shown below.' : 'Select Save and apply. The root worker will validate the configuration and reload Apache automatically.' ?></p></div>
</section>
<section class="panel"><div class="panel-header"><div><h2>Effective server values</h2><p>Values reported by the active Apache PHP process.</p></div></div><dl class="definition-list">
<div><dt>upload_max_filesize</dt><dd><code><?= e((string) $effectiveUploadLimits['upload_max_filesize']) ?></code></dd></div>
<div><dt>post_max_size</dt><dd><code><?= e((string) $effectiveUploadLimits['post_max_size']) ?></code></dd></div>
<div><dt>memory_limit</dt><dd><code><?= e((string) $effectiveUploadLimits['memory_limit']) ?></code></dd></div>
<div><dt>max_execution_time</dt><dd><code><?= e((string) $effectiveUploadLimits['max_execution_time']) ?></code></dd></div>
<div><dt>max_input_time</dt><dd><code><?= e((string) $effectiveUploadLimits['max_input_time']) ?></code></dd></div>
<div><dt>max_file_uploads</dt><dd><code><?= e((string) $effectiveUploadLimits['max_file_uploads']) ?></code></dd></div>
<div><dt>Effective PrintPilot file limit</dt><dd><code><?= effective_model_upload_limit_mb() ?>M</code></dd></div>
</dl><div class="callout"><strong>Default profile</strong><p>256M file, 272M request, 512M memory, 120 second execution/input time, and 50 files per request.</p></div></section>
</div>
<?php elseif ($settingsTab === 'file-manager'): ?><section class="panel"><div class="panel-header"><div><h2>File Manager</h2><p>Configure the desktop-style folder browser, columns, sorting, moves, and Trash.</p></div></div><form method="post" class="form-stack"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="save_settings"><input type="hidden" name="settings_tab" value="file-manager"><div class="form-grid"><label>Default view<select name="file_manager.default_view"><?php $fmView = (string) setting_value('file_manager.default_view', 'details'); if ($fmView === 'list') $fmView = 'details'; ?><option value="details" <?= $fmView === 'details' ? 'selected' : '' ?>>Details</option><option value="grid" <?= $fmView === 'grid' ? 'selected' : '' ?>>Grid</option><option value="compact" <?= $fmView === 'compact' ? 'selected' : '' ?>>Compact</option></select></label><label>Default sort<select name="file_manager.default_sort"><?php $fmSort = (string) setting_value('file_manager.default_sort', 'name'); foreach (['name'=>'Name','size'=>'Size','type'=>'Type','owner'=>'Owner','mode'=>'Mode','modified'=>'Modified'] as $value=>$label): ?><option value="<?= e($value) ?>" <?= $fmSort === $value ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></label><label>Sort direction<select name="file_manager.default_direction"><option value="asc" <?= setting_value('file_manager.default_direction', 'asc') === 'asc' ? 'selected' : '' ?>>Ascending</option><option value="desc" <?= setting_value('file_manager.default_direction', 'asc') === 'desc' ? 'selected' : '' ?>>Descending</option></select></label><label>Trash retention (days)<input type="number" name="trash.retention_days" min="1" max="3650" value="<?= setting_int('trash.retention_days', 30, 1, 3650) ?>"></label></div><input type="hidden" name="file_manager.show_owner" value="0"><label class="checkbox-row"><input type="checkbox" name="file_manager.show_owner" value="1" <?= setting_bool('file_manager.show_owner', true) ? 'checked' : '' ?>> Show Owner column</label><input type="hidden" name="file_manager.show_permissions" value="0"><label class="checkbox-row"><input type="checkbox" name="file_manager.show_permissions" value="1" <?= setting_bool('file_manager.show_permissions', true) ? 'checked' : '' ?>> Show Mode / permissions column</label><input type="hidden" name="file_manager.confirm_moves" value="0"><label class="checkbox-row"><input type="checkbox" name="file_manager.confirm_moves" value="1" <?= setting_bool('file_manager.confirm_moves', true) ? 'checked' : '' ?>> Confirm drag-and-drop moves</label><input type="hidden" name="file_manager.preview_pane_default" value="0"><label class="checkbox-row"><input type="checkbox" name="file_manager.preview_pane_default" value="1" <?= setting_bool('file_manager.preview_pane_default', true) ? 'checked' : '' ?>> Show the Preview and Properties pane by default</label><button class="button primary">Save File Manager settings</button></form></section>
<?php elseif ($settingsTab === 'viewer-previews'): ?><section class="panel"><div class="panel-header"><div><h2>3D Viewer & Previews</h2><p>Interactive viewer and generated model-card images.</p></div></div><form method="post" class="form-stack"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="save_settings"><input type="hidden" name="settings_tab" value="viewer-previews"><input type="hidden" name="viewer.auto_rotate" value="0"><label class="checkbox-row"><input type="checkbox" name="viewer.auto_rotate" value="1" <?= setting_bool('viewer.auto_rotate', false) ? 'checked' : '' ?>> Start 3D models rotating automatically</label><input type="hidden" name="previews.generate_automatically" value="0"><label class="checkbox-row"><input type="checkbox" name="previews.generate_automatically" value="1" <?= setting_bool('previews.generate_automatically', true) ? 'checked' : '' ?>> Generate thumbnails during scans</label><button class="button primary">Save viewer settings</button></form></section>
<section class="panel"><div class="panel-header"><div><h2>Model Manager thumbnails</h2><p>Regenerate cached model-card images without changing original models. Jobs run through the server scanner.</p></div></div>
<?php $previewJob = setting_value('previews.rebuild_job', []); ?>
<p>Status: <strong><?= e((string) ($previewJob['status'] ?? 'idle')) ?></strong> · <?= (int) ($previewJob['done'] ?? 0) ?> / <?= (int) ($previewJob['total'] ?? 0) ?> processed · <?= (int) ($previewJob['failed'] ?? 0) ?> failed</p>
<?php if (!empty($previewJob['total'])): ?><progress max="<?= (int) $previewJob['total'] ?>" value="<?= (int) ($previewJob['done'] ?? 0) ?>"></progress><?php endif; ?>
<?php if (!empty($previewJob['last_error'])): ?><p class="danger"><?= e((string) $previewJob['last_error']) ?></p><?php endif; ?>
<form method="post" class="form-stack"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="queue_preview_rebuild"><div class="inline-actions"><?php foreach (['all'=>'Regenerate all thumbnails','missing'=>'Generate missing thumbnails','failed'=>'Retry failed thumbnails'] as $mode => $label): ?><button class="button secondary" name="preview_mode" value="<?= e($mode) ?>" <?= in_array($previewJob['status'] ?? '', ['queued','running'], true) ? 'disabled' : '' ?>><?= e($label) ?></button><?php endforeach; ?><a class="button secondary" href="?page=settings&amp;tab=viewer-previews">Refresh progress</a></div></form></section>
<?php elseif ($settingsTab === 'printers'):
    $settingsPrinters = db_all('SELECT * FROM printers WHERE active = TRUE ORDER BY name');
?><div class="content-grid two-thirds"><section class="panel"><div class="panel-header"><div><h2>Printers</h2><p>Printer definitions used by STL and 3MF metadata.</p></div></div><?php if ($settingsPrinters === []): ?><div class="empty-state"><strong>No printers configured</strong><p>Add a printer to make it available as a preferred printer on model files.</p></div><?php else: ?><div class="activity-list"><?php foreach ($settingsPrinters as $printer): ?><div class="activity-item"><div><strong><?= e((string) $printer['name']) ?></strong><small><?= e(trim((string) ($printer['manufacturer'] ?? '') . ' ' . (string) ($printer['model'] ?? ''))) ?></small></div><span class="badge badge-neutral">Active</span></div><?php endforeach; ?></div><?php endif; ?></section><section class="panel"><div class="panel-header"><div><h2>Add printer</h2></div></div><form method="post" class="form-stack"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="add_printer"><label>Name<input name="name" required placeholder="Workshop Printer 1"></label><label>Manufacturer<input name="manufacturer"></label><label>Model<input name="model"></label><button class="button primary">Add printer</button></form></section></div>
<?php elseif ($settingsTab === 'label-printers'):
    $labelPrinterPresets = setting_value('label_printers.presets', [
        ['name'=>'50 × 30 mm','width_mm'=>50,'height_mm'=>30,'density'=>6,'default'=>true],
        ['name'=>'60 × 40 mm','width_mm'=>60,'height_mm'=>40,'density'=>6,'default'=>false],
        ['name'=>'70 × 50 mm','width_mm'=>70,'height_mm'=>50,'density'=>6,'default'=>false],
    ]);
    if (!is_array($labelPrinterPresets)) $labelPrinterPresets = [];
    $labelPresetLines = implode("\n", array_map(static fn(array $preset): string => (string)($preset['name'] ?? 'Label') . ' | ' . (string)($preset['width_mm'] ?? 50) . ' | ' . (string)($preset['height_mm'] ?? 30) . ' | ' . (string)($preset['density'] ?? 6) . ' | ' . (!empty($preset['default']) ? '1' : '0'), $labelPrinterPresets));
?>
<div class="content-grid two-thirds"><section class="panel"><div class="panel-header"><div><h2>Label Printers</h2><p>Configure Bluetooth label printers and reusable physical label sizes.</p></div><span class="badge badge-success">Phomemo M220</span></div><dl class="definition-list"><div><dt>Connection</dt><dd>Web Bluetooth through trusted HTTPS</dd></div><div><dt>Resolution</dt><dd>203 DPI</dd></div><div><dt>Maximum width</dt><dd>72 mm</dd></div><div><dt>Device names</dt><dd>M220, Phomemo, and serial-style Q names</dd></div></dl></section><section class="panel"><div class="panel-header"><div><h2>Printer and label presets</h2><p>Enter one preset per line using <code>Name | Width mm | Height mm</code>.</p></div></div><form method="post" class="form-stack"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="save_settings"><input type="hidden" name="settings_tab" value="label-printers"><label>M220 print density<input type="number" name="label_printers.m220_density" min="1" max="8" step="1" value="<?= setting_int('label_printers.m220_density', 6, 1, 8) ?>"><small>1 is lightest and 8 is darkest.</small></label><label>Label-size presets<textarea name="label_presets_text" rows="10" required><?= e($labelPresetLines) ?></textarea><small>Width must be 10–72 mm. Height must be 10–150 mm.</small></label><button class="button primary">Save label printer settings</button></form></section></div>
<?php elseif ($settingsTab === 'filament'):
    $settingsEmptySpoolPresets = db_all('SELECT * FROM filament_empty_spool_presets ORDER BY sort_order, name, id');
?>
<div class="settings-filament-stack">
<section class="panel"><div class="panel-header"><div><h2>Filament</h2><p>Configure spool inventory, NFC and QR identification, purchase details, printable QR labels, and empty-spool tare presets.</p></div><a class="button primary" href="?page=inventory">Open filament inventory</a></div></section>
<section class="panel"><div class="panel-header"><div><h2>Empty Spool Presets</h2><p>Save common empty spool/tare weights in grams. Selecting a preset copies its weight into the spool record, so later preset changes do not alter existing spools.</p></div></div>
<form method="post" enctype="multipart/form-data" class="empty-spool-preset-add"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="add_empty_spool_preset"><label>Preset / spool name<input name="preset_name" required placeholder="Bambu reusable spool"></label><label>Empty weight (g)<input name="weight_g" type="number" min="0" max="10000" step="0.01" required placeholder="250"></label><label>Spool picture<input name="preset_image" type="file" accept="image/jpeg,image/png,image/webp"><small>JPEG, PNG, or WebP. Maximum 5 MB.</small></label><button class="button primary" type="submit">Add preset</button></form>
<?php if ($settingsEmptySpoolPresets === []): ?><div class="empty-state"><strong>No empty spool presets</strong><p>Add the empty weight of the spool types you use, including very light spools such as 20 g.</p></div><?php else: ?><div class="empty-spool-preset-list"><?php foreach ($settingsEmptySpoolPresets as $preset): $presetImage = empty_spool_preset_image_path((int) $preset['id']); ?><form method="post" enctype="multipart/form-data" class="empty-spool-preset-row"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="preset_id" value="<?= (int) $preset['id'] ?>"><div class="empty-spool-picture-preview"><?php if ($presetImage !== null): ?><img src="empty-spool-preset-image.php?id=<?= (int) $preset['id'] ?>&v=<?= (int) filemtime($presetImage) ?>" alt="<?= e((string) $preset['name']) ?> spool"><?php else: ?><span>No picture</span><?php endif; ?></div><label><span>Name</span><input name="preset_name" value="<?= e((string) $preset['name']) ?>" required></label><label><span>Weight (g)</span><input name="weight_g" type="number" min="0" max="10000" step="0.01" value="<?= e((string) $preset['weight_g']) ?>" required></label><label class="empty-spool-picture-control"><span>Replace picture</span><input name="preset_image" type="file" accept="image/jpeg,image/png,image/webp"><?php if ($presetImage !== null): ?><span class="checkbox-row"><input type="checkbox" name="remove_preset_image" value="1"> Remove picture</span><?php endif; ?></label><div class="preset-status"><?= database_boolean($preset['enabled'] ?? false) ? '<span class="badge badge-success">Enabled</span>' : '<span class="badge badge-muted">Disabled</span>' ?></div><div class="preset-actions"><button class="button secondary small" name="action" value="update_empty_spool_preset">Save</button><button class="button ghost small" name="action" value="move_empty_spool_preset" formaction="?page=settings&tab=filament" onclick="this.form.querySelector('[name=direction]').value='up'" title="Move up">↑</button><button class="button ghost small" name="action" value="move_empty_spool_preset" formaction="?page=settings&tab=filament" onclick="this.form.querySelector('[name=direction]').value='down'" title="Move down">↓</button><input type="hidden" name="direction" value=""><button class="button secondary small" name="action" value="toggle_empty_spool_preset"><?= database_boolean($preset['enabled'] ?? false) ? 'Disable' : 'Enable' ?></button><button class="button danger small" name="action" value="delete_empty_spool_preset" onclick="return confirm('Delete this empty spool preset? Existing spool weights will not change.');">Delete</button></div></form><?php endforeach; ?></div><?php endif; ?>
</section>
</div>
<?php elseif ($settingsTab === 'mobile-https'):
    $mobileHttpsStatus = [];
    $mobileHttpsStatusPath = app_data_dir() . '/tailscale-status.json';
    if (is_readable($mobileHttpsStatusPath)) {
        $decodedMobileHttpsStatus = json_decode((string) file_get_contents($mobileHttpsStatusPath), true);
        if (is_array($decodedMobileHttpsStatus)) $mobileHttpsStatus = $decodedMobileHttpsStatus;
    }
    $mobileHttpsEnabled = setting_bool('mobile_https.enabled', true);
    $mobileHttpsPort = setting_int('mobile_https.upstream_port', 80, 1, 65535);
    $mobileHttpsState = (string) ($mobileHttpsStatus['state'] ?? ($mobileHttpsEnabled ? 'pending' : 'disabled'));
    if ($mobileHttpsEnabled && $mobileHttpsState === 'disabled') {
        $mobileHttpsState = 'pending';
        $mobileHttpsStatus['message'] = 'Mobile HTTPS is enabled and waiting for the server to finish applying the configuration.';
    }
    $mobileHttpsUrl = (string) ($mobileHttpsStatus['url'] ?? '');
    $mobileHttpsLoginUrl = (string) ($mobileHttpsStatus['login_url'] ?? '');
    if ($mobileHttpsState === 'pending' && $mobileHttpsLoginUrl === '') {
        $updatedAt = strtotime((string) ($mobileHttpsStatus['updated_at'] ?? ''));
        if ($updatedAt !== false && time() - $updatedAt > 180) {
            $mobileHttpsState = 'failed';
            $mobileHttpsStatus['message'] = 'Mobile HTTPS did not finish within three minutes. Select Set up or repair Mobile HTTPS to retry; the next attempt will report the server state instead of remaining Pending.';
        }
    }
?>
<div class="content-grid two-thirds" data-mobile-https-state="<?= e($mobileHttpsState) ?>"><section class="panel"><div class="panel-header"><div><h2>Mobile HTTPS setup</h2><p>Install, authorize, configure, and repair trusted phone access from this page.</p></div><?= status_badge($mobileHttpsState === 'ready' ? 'active' : ($mobileHttpsState === 'failed' ? 'failed' : ($mobileHttpsState === 'disabled' ? 'disabled' : 'running'))) ?></div>
<form method="post" class="form-stack" data-mobile-https-setup-form><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="save_settings"><input type="hidden" name="settings_tab" value="mobile-https"><input type="hidden" name="mobile_https.enabled" value="0"><input type="hidden" name="mobile_https.recover" value="1"><label class="checkbox-row"><input type="checkbox" name="mobile_https.enabled" value="1" <?= $mobileHttpsEnabled ? 'checked' : '' ?>> Enable PrintPilot-managed Tailscale HTTPS</label><label>PrintPilot local HTTP port<input name="mobile_https.upstream_port" type="number" min="1" max="65535" value="<?= $mobileHttpsPort ?>"><small>Usually 80. Change this only if Apache serves PrintPilot on another local port.</small></label><button class="button primary"><?= $mobileHttpsEnabled ? 'Set up or repair Mobile HTTPS' : 'Save setting' ?></button><p><small>This button installs Tailscale if needed, starts its service, creates authorization, configures HTTPS Serve, and verifies the secure address.</small></p></form>
<div class="callout"><strong>One-time browser approval</strong><p>Tailscale requires you to approve a new server in your account. Everything before and after that approval is handled here.</p><?php if ($mobileHttpsLoginUrl !== ''): ?><a class="button primary small" href="<?= e($mobileHttpsLoginUrl) ?>" target="_blank" rel="noopener" data-mobile-https-authorize>Authorize this server</a><p><a href="<?= e($mobileHttpsLoginUrl) ?>" target="_blank" rel="noopener"><code><?= e($mobileHttpsLoginUrl) ?></code></a></p><p><small>Approve the server in the new tab, then return here. PrintPilot will automatically continue setup.</small></p><?php elseif ($mobileHttpsState !== 'ready'): ?><p><?= $mobileHttpsState === 'pending' ? 'Starting Tailscale authorization. The registration link will appear here automatically.' : 'Select <strong>Set up or repair Mobile HTTPS</strong> to create the approval link.' ?></p><?php endif; ?></div></section>
<section class="panel"><div class="panel-header"><div><h2>Connection status</h2><p>Setup progress and the secure PrintPilot address appear here.</p></div></div><dl class="definition-list"><div><dt>Status</dt><dd><?= e(ucfirst($mobileHttpsState)) ?></dd></div><div><dt>HTTPS address</dt><dd><?= $mobileHttpsUrl !== '' ? '<a href="' . e($mobileHttpsUrl) . '" target="_blank" rel="noopener">' . e($mobileHttpsUrl) . '</a>' : 'Not available yet' ?></dd></div><div><dt>Local target</dt><dd><code>http://127.0.0.1:<?= $mobileHttpsPort ?></code></dd></div><div><dt>Last update</dt><dd><?= e((string) ($mobileHttpsStatus['updated_at'] ?? 'Not recorded')) ?></dd></div></dl><?php if ($mobileHttpsUrl !== ''): ?><a class="button primary" href="<?= e($mobileHttpsUrl) ?>">Open PrintPilot securely</a><?php endif; ?><?php if (!empty($mobileHttpsStatus['message'])): ?><div class="callout <?= $mobileHttpsState === 'failed' ? 'danger' : 'warning' ?>"><p><?= e((string) $mobileHttpsStatus['message']) ?></p></div><?php endif; ?></section></div>
<?php elseif ($settingsTab === 'package-manager'): ?><section class="panel"><div class="panel-header"><div><h2>Package Manager</h2><p>Browser package upload and installation limits.</p></div></div><form method="post" class="form-stack"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="save_settings"><input type="hidden" name="settings_tab" value="package-manager"><label>Maximum package size (MB)<input name="uploads.package_max_mb" type="number" min="64" max="8192" value="<?= setting_int('uploads.package_max_mb', 2048, 64, 8192) ?>"></label><button class="button primary">Save Package Manager settings</button><a class="button secondary" href="?page=packages">Open Package Manager</a></form></section>
<?php elseif ($settingsTab === 'users-permissions'): ?>
<div class="content-grid two-thirds">
<section class="panel"><div class="panel-header"><div><h2>Add user</h2><p>Create a local PrintPilot account and assign its role and permissions.</p></div></div>
<form method="post" class="form-stack"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="create_user">
<label>Display name<input name="display_name" required></label><label>Email address<input name="email" type="email" required></label><label>Temporary password<input name="password" type="password" minlength="10" required></label>
<label>Role<select name="role"><option value="viewer">Viewer</option><option value="member" selected>Member</option><option value="admin">Administrator</option><option value="owner">Owner</option></select></label>
<fieldset class="permission-grid"><legend>Permissions</legend><?php foreach ($permissionLabels as $permission => $label): ?><label class="checkbox-row"><input type="checkbox" name="permissions[<?= e($permission) ?>]" value="1" <?= in_array($permission, ['view_library','upload_models','manage_models','manage_print_jobs','manage_inventory'], true) ? 'checked' : '' ?>> <?= e($label) ?></label><?php endforeach; ?></fieldset>
<button class="button primary">Add user</button></form></section>
<section class="panel"><div class="panel-header"><div><h2>Authentication overview</h2><p>Account and Microsoft Authenticator status.</p></div></div><dl class="definition-list"><div><dt>Login prompt</dt><dd><?= setting_bool('authentication.login_required', true) ? 'Enabled' : 'Disabled' ?></dd></div><div><dt>MFA policy</dt><dd><?= e(ucwords(str_replace('_',' ',(string) setting_value('authentication.mfa_policy','optional')))) ?></dd></div><div><dt>Active users</dt><dd><?= count(array_filter($users, static fn($account) => (bool) $account['active'])) ?></dd></div></dl><a class="button secondary" href="?page=settings&tab=authentication">Open authentication settings</a></section>
</div>
<section class="panel"><div class="panel-header"><div><h2>Users</h2><p>Edit accounts, permissions, login status, passwords, and MFA.</p></div></div><div class="user-admin-list">
<?php foreach ($users as $account): $effectivePermissions = user_permissions($account); ?>
<details class="user-admin-card"><summary><span><strong><?= e((string) $account['display_name']) ?></strong><small><?= e((string) $account['email']) ?></small></span><span><?= e(ucfirst((string) $account['role'])) ?> · <?= $account['active'] ? 'Enabled' : 'Disabled' ?> · MFA <?= $account['mfa_enabled'] ? 'On' : 'Off' ?></span></summary>
<div class="user-admin-body"><form method="post" class="form-stack"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="update_user"><input type="hidden" name="user_id" value="<?= (int) $account['id'] ?>">
<div class="form-grid"><label>Name<input name="display_name" value="<?= e((string) $account['display_name']) ?>" required></label><label>Email<input name="email" type="email" value="<?= e((string) $account['email']) ?>" required></label><label>Role<select name="role"><?php foreach (['viewer'=>'Viewer','member'=>'Member','admin'=>'Administrator','owner'=>'Owner'] as $value=>$label): ?><option value="<?= e($value) ?>" <?= $account['role'] === $value ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></label><label>Last login<input value="<?= e($account['last_login_at'] ? gmdate('Y-m-d H:i', strtotime((string) $account['last_login_at'])) . ' UTC' : 'Never') ?>" disabled></label></div>
<fieldset class="permission-grid"><legend>Permissions</legend><?php foreach ($permissionLabels as $permission => $label): ?><label class="checkbox-row"><input type="checkbox" name="permissions[<?= e($permission) ?>]" value="1" <?= !empty($effectivePermissions[$permission]) ? 'checked' : '' ?>> <?= e($label) ?></label><?php endforeach; ?></fieldset><button class="button primary small">Save account</button></form>
<div class="user-admin-actions"><form method="post"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="toggle_user"><input type="hidden" name="user_id" value="<?= (int) $account['id'] ?>"><input type="hidden" name="enabled" value="<?= $account['active'] ? '0' : '1' ?>"><button class="button secondary small"><?= $account['active'] ? 'Disable login' : 'Enable login' ?></button></form>
<form method="post" class="inline-reset-form"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="reset_user_password"><input type="hidden" name="user_id" value="<?= (int) $account['id'] ?>"><input name="new_password" type="password" minlength="10" required placeholder="New password"><button class="button secondary small">Reset password</button></form>
<?php if ($account['mfa_enabled']): ?><form method="post" onsubmit="return confirm('Reset Microsoft Authenticator for this user?');"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="reset_user_mfa"><input type="hidden" name="user_id" value="<?= (int) $account['id'] ?>"><button class="button secondary small">Reset MFA</button></form><?php endif; ?>
<?php if ((int) $account['id'] !== (int) $user['id']): ?><form method="post" onsubmit="return confirm('Delete this user account?');"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="delete_user"><input type="hidden" name="user_id" value="<?= (int) $account['id'] ?>"><button class="button danger small">Delete user</button></form><?php endif; ?></div></div></details>
<?php endforeach; ?></div></section>
<?php elseif ($settingsTab === 'authentication'): ?>
<div class="content-grid two-thirds"><section class="panel"><div class="panel-header"><div><h2>Login and access</h2><p>Control whether PrintPilot prompts for login and how anonymous access behaves.</p></div></div>
<form method="post" class="form-stack"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="save_settings"><input type="hidden" name="settings_tab" value="authentication"><input type="hidden" name="authentication.login_required" value="0"><label class="checkbox-row"><input type="checkbox" name="authentication.login_required" value="1" <?= setting_bool('authentication.login_required', true) ? 'checked' : '' ?>> Require users to sign in</label><p>When sign-in is disabled, everyone who can reach PrintPilot receives full administrator access.</p><label>MFA policy<select name="authentication.mfa_policy"><?php $mfaPolicy=(string) setting_value('authentication.mfa_policy','optional'); ?><option value="optional" <?= $mfaPolicy==='optional'?'selected':'' ?>>Optional</option><option value="administrators" <?= $mfaPolicy==='administrators'?'selected':'' ?>>Required for Owners and Administrators</option><option value="all" <?= $mfaPolicy==='all'?'selected':'' ?>>Required for all users</option></select></label><button class="button primary">Save authentication settings</button></form><div class="callout warning"><strong>Authentication disabled means full administrator access</strong><p>Turning off sign-in grants access to all administration features, including Package Manager, user management, Settings, and audit history. Turn sign-in back on to require accounts again.</p></div></section>
<section class="panel"><div class="panel-header"><div><h2>Your Microsoft Authenticator</h2><p>Standard TOTP works with Microsoft Authenticator and compatible apps.</p></div><?= !empty($currentAccount['mfa_enabled']) ? status_badge('active') : status_badge('planned') ?></div>
<?php if ($mfaRecoveryCodes !== []): ?><div class="callout success"><strong>Save these recovery codes now</strong><p>Each code can be used once if your phone is unavailable.</p><div class="recovery-code-grid"><?php foreach ($mfaRecoveryCodes as $code): ?><code><?= e((string) $code) ?></code><?php endforeach; ?></div></div><?php endif; ?>
<?php if ($mfaEnrollmentSecret !== '' && empty($currentAccount['mfa_enabled'])): $provisioningUri=mfa_provisioning_uri($currentAccount,$mfaEnrollmentSecret); $qrSvg=mfa_qr_svg($provisioningUri); ?><div class="mfa-enrollment"><div class="mfa-qr"><?= $qrSvg !== '' ? $qrSvg : '<div class="callout warning">QR generator unavailable. Enter the secret manually.</div>' ?></div><div><p>Scan the QR code with Microsoft Authenticator, or enter this secret manually:</p><code class="mfa-secret"><?= e($mfaEnrollmentSecret) ?></code><form method="post" class="form-stack"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="confirm_mfa_enrollment"><label>Six-digit verification code<input name="mfa_code" inputmode="numeric" autocomplete="one-time-code" required></label><button class="button primary">Confirm enrollment</button></form></div></div>
<?php elseif (!empty($currentAccount['mfa_enabled'])): ?><p>Microsoft Authenticator was enrolled <?= e($currentAccount['mfa_enrolled_at'] ? gmdate('Y-m-d H:i', strtotime((string) $currentAccount['mfa_enrolled_at'])) . ' UTC' : '') ?>.</p><form method="post" class="form-stack" onsubmit="return confirm('Disable Microsoft Authenticator for your account?');"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="disable_own_mfa"><label>Confirm your password<input name="password" type="password" required></label><button class="button danger">Disable MFA</button></form>
<?php else: ?><form method="post"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="begin_mfa_enrollment"><button class="button primary">Set up Microsoft Authenticator</button></form><?php endif; ?></section></div>
<?php elseif ($settingsTab === 'notifications'): ?><section class="panel settings-function-card"><h2>Notifications</h2><p>Notification channels and event subscriptions will be configured in this dedicated tab.</p></section>
<?php elseif ($settingsTab === 'backups-restore'): ?><section class="panel"><div class="panel-header"><div><h2>Backups & Restore</h2><p>Daily backups and pre-upgrade recovery data.</p></div></div><dl class="definition-list"><div><dt>Backup directory</dt><dd><code><?= e(env_value('BACKUP_DIR', '/var/backups/printpilot')) ?></code></dd></div><div><dt>Timer</dt><dd><code>printpilot-backup.timer</code></dd></div></dl></section>
<?php elseif ($settingsTab === 'monitoring-health'): ?>
<section class="panel"><div class="panel-header"><div><h2>System overview</h2><p>Server health, memory, storage and scheduled services.</p></div><div class="toolbar-actions"><button type="button" class="button primary" data-system-refresh>Refresh</button><a class="button secondary" href="api/health.php" target="_blank" rel="noopener">Test health endpoint</a></div></div><p data-system-status role="status">Loading system information…</p></section><div data-system-dashboard></div>
<?php elseif ($settingsTab === 'logs-audit'): ?><section class="panel settings-function-card"><h2>Logs & Audit</h2><p>Review user actions in Activity and operational logs under <code><?= e(env_value('LOG_DIR', '/var/log/printpilot')) ?></code>.</p><a class="button primary" href="?page=activity">Open audit history</a></section>
<?php elseif ($settingsTab === 'integrations'): ?><section class="panel settings-function-card"><h2>Integrations</h2><p>Manyfold migration, printer connectors, slicer adapters, and external services are managed here.</p><a class="button primary" href="?page=imports">Open data imports</a></section>
<?php else: ?><section class="panel"><div class="panel-header"><div><h2>Advanced</h2><p>Database migrations and low-level installation information.</p></div></div><div class="activity-list"><?php foreach ($migrationRows as $migration): ?><div class="activity-item"><div><strong><?= e((string) $migration['version']) ?></strong><small><?= e((string) $migration['applied_at']) ?></small></div><span class="badge badge-success">Applied</span></div><?php endforeach; ?></div></section><?php endif; ?>
</section></div>
<?php else: ?><section class="panel empty-state"><strong>Page not found</strong><a class="button secondary" href="?page=dashboard">Return to dashboard</a></section><?php endif; ?>

<?php if ($user !== null): ?></main><?php else: ?></main><?php endif; ?>
<script src="assets/jsQR.js?v=1.4.0"></script>
<script src="assets/file-manager-menus.js?v=<?= e(app_version()) ?>"></script>
<script src="assets/app.js?v=<?= e(app_version()) ?>"></script>
<script src="assets/phomemo-m220.js?v=<?= e(app_version()) ?>"></script>
<script src="assets/ui-recovery.js?v=<?= e(app_version()) ?>"></script>
</body></html>
