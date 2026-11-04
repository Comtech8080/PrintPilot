<?php
declare(strict_types=1);

function image_vector_supported_extensions(): array
{
    return ['png', 'jpg', 'jpeg', 'bmp', 'gif', 'webp'];
}

function image_vector_maximum_source_bytes(): int
{
    return max(1, (int) (env_value('IMAGE_VECTOR_MAX_FILE_MB', '64') ?? '64')) * 1024 * 1024;
}

function image_vector_workspace_root(): string
{
    $directory = app_data_dir() . '/image-vector-conversions';
    if (!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) {
        throw new RuntimeException('Unable to create the image tracing workspace.');
    }
    @chmod($directory, 0770);
    return $directory;
}

function image_vector_token(): string
{
    return bin2hex(random_bytes(24));
}

function image_vector_validate_options(array $input): array
{
    $mode = strtolower(trim((string) ($input['mode'] ?? 'silhouette')));
    if (!in_array($mode, ['silhouette', 'grayscale', 'color'], true)) {
        $mode = 'silhouette';
    }
    $transparency = strtolower(trim((string) ($input['transparency'] ?? 'ignore')));
    if (!in_array($transparency, ['ignore', 'white', 'black'], true)) {
        $transparency = 'ignore';
    }
    return [
        'mode' => $mode,
        'threshold' => max(1, min(99, (int) ($input['threshold'] ?? 55))),
        'smoothing' => max(0, min(5, (int) ($input['smoothing'] ?? 1))),
        'noise_removal' => max(0, min(10000, (int) ($input['noise_removal'] ?? 8))),
        'corner_sharpness' => max(0.0, min(1.333, (float) ($input['corner_sharpness'] ?? 1.0))),
        'path_simplification' => max(0.0, min(2.0, (float) ($input['path_simplification'] ?? 0.2))),
        'remove_background' => !empty($input['remove_background']),
        'background_tolerance' => max(0, min(100, (int) ($input['background_tolerance'] ?? 12))),
        'transparency' => $transparency,
        'color_count' => max(2, min(16, (int) ($input['color_count'] ?? 6))),
        'grayscale_levels' => max(2, min(8, (int) ($input['grayscale_levels'] ?? 4))),
        'max_dimension' => max(128, min(4096, (int) ($input['max_dimension'] ?? 2048))),
        'invert' => !empty($input['invert']),
    ];
}

function image_vector_magick_binary(): string
{
    $configured = env_value('IMAGEMAGICK_BIN');
    if (is_string($configured) && $configured !== '') {
        return $configured;
    }
    foreach (['/usr/bin/magick', '/usr/local/bin/magick', '/opt/imagemagick/bin/magick', '/usr/bin/convert'] as $candidate) {
        if (is_file($candidate) && is_executable($candidate)) {
            return $candidate;
        }
    }
    return '/usr/bin/magick';
}

function image_vector_potrace_binary(): string
{
    return env_value('POTRACE_BIN', '/usr/bin/potrace') ?? '/usr/bin/potrace';
}

function image_vector_run_command(array $command, int $timeoutSeconds = 180, int $maximumOutputBytes = 1048576): array
{
    if ($command === [] || !is_string($command[0]) || !is_file($command[0]) || !is_executable($command[0])) {
        throw new RuntimeException('A required image conversion dependency is unavailable. Reinstall the latest PrintPilot package dependencies.');
    }
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $process = proc_open($command, $descriptors, $pipes, null, array_merge($_ENV, ['HOME' => '/tmp']), ['bypass_shell' => true]);
    if (!is_resource($process)) {
        throw new RuntimeException('Unable to start the image conversion process.');
    }
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $stdout = '';
    $stderr = '';
    $deadline = microtime(true) + max(10, $timeoutSeconds);
    $exitCode = null;
    while (true) {
        $stdout .= (string) stream_get_contents($pipes[1], max(0, $maximumOutputBytes - strlen($stdout)));
        $stderr .= (string) stream_get_contents($pipes[2], max(0, $maximumOutputBytes - strlen($stderr)));
        $status = proc_get_status($process);
        if (!$status['running']) {
            $exitCode = (int) $status['exitcode'];
            break;
        }
        if (microtime(true) >= $deadline) {
            proc_terminate($process, 9);
            $exitCode = 124;
            $stderr .= "\nConversion exceeded the time limit.";
            break;
        }
        usleep(100000);
    }
    $stdout .= (string) stream_get_contents($pipes[1], max(0, $maximumOutputBytes - strlen($stdout)));
    $stderr .= (string) stream_get_contents($pipes[2], max(0, $maximumOutputBytes - strlen($stderr)));
    fclose($pipes[1]);
    fclose($pipes[2]);
    $closed = proc_close($process);
    if ($exitCode === null || $exitCode === -1) {
        $exitCode = $closed;
    }
    if ($exitCode !== 0) {
        $detail = trim($stderr !== '' ? $stderr : $stdout);
        $detail = preg_replace('/\s+/', ' ', $detail) ?? '';
        if (strlen($detail) > 1200) {
            $detail = substr($detail, 0, 1200) . '…';
        }
        throw new RuntimeException('Image conversion failed.' . ($detail !== '' ? ' ' . $detail : ''));
    }
    return ['stdout' => trim($stdout), 'stderr' => trim($stderr), 'exit_code' => $exitCode];
}

function image_vector_prepare_source(string $sourcePath, string $directory, array $options): array
{
    if (!is_file($sourcePath) || !is_readable($sourcePath)) {
        throw new RuntimeException('The source image is unavailable.');
    }
    $size = filesize($sourcePath);
    if ($size === false || $size <= 0) {
        throw new RuntimeException('The source image is empty.');
    }
    if ($size > image_vector_maximum_source_bytes()) {
        throw new RuntimeException('The source image exceeds the configured image tracing limit.');
    }

    $magick = image_vector_magick_binary();
    $input = strtolower((string) pathinfo($sourcePath, PATHINFO_EXTENSION)) === 'gif' ? $sourcePath . '[0]' : $sourcePath;
    $prepared = $directory . '/prepared.png';
    $normalized = $directory . '/normalized.png';
    $resize = (int) $options['max_dimension'] . 'x' . (int) $options['max_dimension'] . '>';
    $command = [$magick, $input, '-auto-orient', '-alpha', 'on', '-resize', $resize, '-strip', $prepared];
    image_vector_run_command($command, 180);
    if (!is_file($prepared) || (filesize($prepared) ?: 0) <= 0) {
        throw new RuntimeException('ImageMagick could not prepare the source image.');
    }

    $cornerColor = '';
    if (!empty($options['remove_background'])) {
        $sample = image_vector_run_command([$magick, $prepared, '-format', '%[pixel:p{0,0}]', 'info:'], 30, 65536);
        $cornerColor = trim((string) $sample['stdout']);
    }

    $command = [$magick, $prepared];
    if (!empty($options['remove_background']) && $cornerColor !== '') {
        $command[] = '-fuzz';
        $command[] = (int) $options['background_tolerance'] . '%';
        $command[] = '-transparent';
        $command[] = $cornerColor;
    }
    if ((int) $options['smoothing'] > 0) {
        $command[] = '-blur';
        $command[] = '0x' . (int) $options['smoothing'];
    }
    $background = $options['transparency'] === 'black' ? 'black' : 'white';
    $command[] = '-background';
    $command[] = $background;
    $command[] = '-alpha';
    $command[] = 'remove';
    $command[] = '-alpha';
    $command[] = 'off';
    if (in_array($options['mode'], ['silhouette', 'grayscale'], true)) {
        $command[] = '-colorspace';
        $command[] = 'Gray';
    }
    if (!empty($options['invert'])) {
        $command[] = '-negate';
    }
    $command[] = '-strip';
    $command[] = $normalized;
    image_vector_run_command($command, 180);

    $identify = image_vector_run_command([$magick, $normalized, '-format', '%w %h', 'info:'], 30, 65536);
    $parts = preg_split('/\s+/', trim((string) $identify['stdout'])) ?: [];
    $width = isset($parts[0]) ? max(1, (int) $parts[0]) : 1;
    $height = isset($parts[1]) ? max(1, (int) $parts[1]) : 1;
    return ['path' => $normalized, 'width' => $width, 'height' => $height, 'corner_color' => $cornerColor];
}

function image_vector_trace_mask(string $maskPath, string $outputPath, array $options): void
{
    $command = [
        image_vector_potrace_binary(),
        '--svg',
        '--tight',
        '--turdsize', (string) (int) $options['noise_removal'],
        '--alphamax', rtrim(rtrim(number_format((float) $options['corner_sharpness'], 3, '.', ''), '0'), '.'),
        '--opttolerance', rtrim(rtrim(number_format((float) $options['path_simplification'], 3, '.', ''), '0'), '.'),
        '--output', $outputPath,
        $maskPath,
    ];
    image_vector_run_command($command, 120);
    if (!is_file($outputPath) || (filesize($outputPath) ?: 0) < 100) {
        throw new RuntimeException('Potrace did not produce an SVG path.');
    }
}

function image_vector_layer_from_svg(string $path, string $fill, string $label): array
{
    if (!class_exists(DOMDocument::class)) {
        throw new RuntimeException('SVG tracing requires the PHP XML extension.');
    }
    $document = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    try {
        $loaded = $document->load($path, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT);
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
    if (!$loaded || !$document->documentElement instanceof DOMElement) {
        throw new RuntimeException('The traced SVG layer is invalid.');
    }
    $root = $document->documentElement;
    $group = null;
    foreach ($root->childNodes as $child) {
        if ($child instanceof DOMElement && strtolower($child->localName) === 'g') {
            $group = $child;
            break;
        }
    }
    if (!$group instanceof DOMElement) {
        throw new RuntimeException('The traced SVG layer contains no drawable paths.');
    }
    return [
        'document' => $document,
        'group' => $group,
        'fill' => $fill,
        'label' => $label,
        'width' => $root->getAttribute('width'),
        'height' => $root->getAttribute('height'),
        'view_box' => $root->getAttribute('viewBox'),
    ];
}

function image_vector_combine_layers(array $layers, string $outputPath, int $pixelWidth, int $pixelHeight): array
{
    if ($layers === []) {
        throw new RuntimeException('The image did not contain any traceable shapes. Adjust the threshold or tracing settings.');
    }
    if (!class_exists(DOMDocument::class)) {
        throw new RuntimeException('SVG tracing requires the PHP XML extension.');
    }
    $document = new DOMDocument('1.0', 'UTF-8');
    $document->formatOutput = false;
    $root = $document->createElementNS('http://www.w3.org/2000/svg', 'svg');
    $document->appendChild($root);
    $first = $layers[0];
    $root->setAttribute('width', $first['width'] !== '' ? (string) $first['width'] : (string) $pixelWidth);
    $root->setAttribute('height', $first['height'] !== '' ? (string) $first['height'] : (string) $pixelHeight);
    $root->setAttribute('viewBox', $first['view_box'] !== '' ? (string) $first['view_box'] : '0 0 ' . $pixelWidth . ' ' . $pixelHeight);
    $root->setAttribute('role', 'img');
    $root->setAttribute('aria-label', 'Vectorized image generated by PrintPilot');
    $title = $document->createElement('title', 'Vectorized image generated by PrintPilot');
    $root->appendChild($title);
    foreach ($layers as $index => $layer) {
        $imported = $document->importNode($layer['group'], true);
        if (!$imported instanceof DOMElement) {
            continue;
        }
        $imported->setAttribute('fill', (string) $layer['fill']);
        $imported->setAttribute('stroke', 'none');
        $imported->setAttribute('data-printpilot-layer', (string) ($index + 1));
        $imported->setAttribute('aria-label', (string) $layer['label']);
        $root->appendChild($imported);
    }
    $markup = $document->saveXML($root);
    if (!is_string($markup) || trim($markup) === '') {
        throw new RuntimeException('Unable to assemble the traced SVG.');
    }
    if (file_put_contents($outputPath, $markup, LOCK_EX) === false) {
        throw new RuntimeException('Unable to save the traced SVG preview.');
    }
    $safe = svg_sanitized_markup($outputPath);
    if (file_put_contents($outputPath, $safe['markup'], LOCK_EX) === false) {
        throw new RuntimeException('Unable to finalize the sanitized SVG preview.');
    }
    @chmod($outputPath, 0660);
    return ['layer_count' => count($layers), 'drawable_count' => (int) $safe['drawable_count']];
}

function image_vector_create_mask(string $sourcePath, string $maskPath, array $arguments): void
{
    $command = array_merge([image_vector_magick_binary(), $sourcePath], $arguments, ['-compress', 'none', $maskPath]);
    image_vector_run_command($command, 120);
    if (!is_file($maskPath) || (filesize($maskPath) ?: 0) < 16) {
        throw new RuntimeException('Unable to create a tracing mask.');
    }
}

function image_vector_parse_histogram(string $histogram): array
{
    $colors = [];
    foreach (preg_split('/\R/', $histogram) ?: [] as $line) {
        if (preg_match('/^\s*([0-9]+):.*#([0-9A-Fa-f]{6})(?:[0-9A-Fa-f]{2})?\b/', $line, $matches) !== 1) {
            continue;
        }
        $hex = '#' . strtoupper($matches[2]);
        $colors[$hex] = ($colors[$hex] ?? 0) + (int) $matches[1];
    }
    arsort($colors, SORT_NUMERIC);
    return $colors;
}

function image_vector_generate_svg(string $normalizedPath, string $directory, array $options, int $width, int $height): array
{
    $magick = image_vector_magick_binary();
    $layers = [];
    $layerFiles = [];

    if ($options['mode'] === 'silhouette') {
        $mask = $directory . '/mask-1.pbm';
        $trace = $directory . '/trace-1.svg';
        image_vector_create_mask($normalizedPath, $mask, ['-colorspace', 'Gray', '-threshold', (int) $options['threshold'] . '%']);
        image_vector_trace_mask($mask, $trace, $options);
        $layers[] = image_vector_layer_from_svg($trace, '#000000', 'Silhouette');
        $layerFiles[] = ['mask' => $mask, 'trace' => $trace];
    } elseif ($options['mode'] === 'grayscale') {
        $levels = (int) $options['grayscale_levels'];
        for ($layer = 1; $layer <= $levels; $layer++) {
            $threshold = (int) round(100 - (($layer * 100) / ($levels + 1)));
            $shade = max(0, min(255, (int) round(255 - (($layer * 255) / ($levels + 1)))));
            $fill = sprintf('#%02X%02X%02X', $shade, $shade, $shade);
            $mask = $directory . '/mask-' . $layer . '.pbm';
            $trace = $directory . '/trace-' . $layer . '.svg';
            image_vector_create_mask($normalizedPath, $mask, ['-colorspace', 'Gray', '-threshold', $threshold . '%']);
            try {
                image_vector_trace_mask($mask, $trace, $options);
                $layers[] = image_vector_layer_from_svg($trace, $fill, 'Grayscale level ' . $layer);
                $layerFiles[] = ['mask' => $mask, 'trace' => $trace];
            } catch (Throwable $exception) {
                @unlink($trace);
                if ($layer === $levels && $layers === []) {
                    throw $exception;
                }
            }
        }
    } else {
        $quantized = $directory . '/quantized.png';
        image_vector_run_command([$magick, $normalizedPath, '-dither', 'None', '-colors', (string) (int) $options['color_count'], '-strip', $quantized], 180);
        $histogram = image_vector_run_command([$magick, $quantized, '-format', '%c', 'histogram:info:-'], 60, 2 * 1024 * 1024);
        $colors = image_vector_parse_histogram((string) $histogram['stdout']);
        if ($colors === []) {
            throw new RuntimeException('Unable to determine the image color palette.');
        }
        $skipBackground = !empty($options['remove_background']);
        $index = 0;
        foreach ($colors as $hex => $count) {
            if ($skipBackground && $index === 0) {
                $index++;
                continue;
            }
            $layerNumber = count($layers) + 1;
            $mask = $directory . '/mask-' . $layerNumber . '.pbm';
            $trace = $directory . '/trace-' . $layerNumber . '.svg';
            image_vector_create_mask($quantized, $mask, ['-fill', 'white', '+opaque', $hex, '-fill', 'black', '-opaque', $hex, '-threshold', '50%']);
            try {
                image_vector_trace_mask($mask, $trace, $options);
                $layers[] = image_vector_layer_from_svg($trace, $hex, 'Color ' . $hex);
                $layerFiles[] = ['mask' => $mask, 'trace' => $trace, 'color' => $hex, 'pixels' => $count];
            } catch (Throwable) {
                @unlink($trace);
            }
            $index++;
            if (count($layers) >= (int) $options['color_count']) {
                break;
            }
        }
    }

    $output = $directory . '/preview.svg';
    $combined = image_vector_combine_layers($layers, $output, $width, $height);
    return [
        'svg_path' => $output,
        'layer_count' => (int) $combined['layer_count'],
        'drawable_count' => (int) $combined['drawable_count'],
        'layers' => $layerFiles,
    ];
}

function image_vector_create_preview(array $sourceFile, array $inputOptions, int $userId): array
{
    $extension = strtolower((string) ($sourceFile['extension'] ?? ''));
    if (!in_array($extension, image_vector_supported_extensions(), true)) {
        throw new InvalidArgumentException('Only PNG, JPG, JPEG, BMP, GIF, and WebP images can be converted to SVG.');
    }
    $sourcePath = model_file_absolute_path($sourceFile);
    $options = image_vector_validate_options($inputOptions);
    $token = image_vector_token();
    $directory = image_vector_workspace_root() . '/' . $token;
    if (!mkdir($directory, 0770, true) && !is_dir($directory)) {
        throw new RuntimeException('Unable to create the image tracing workspace.');
    }
    @chmod($directory, 0770);
    try {
        $prepared = image_vector_prepare_source($sourcePath, $directory, $options);
        $generated = image_vector_generate_svg((string) $prepared['path'], $directory, $options, (int) $prepared['width'], (int) $prepared['height']);
        $svgInfo = svg_document_info((string) $generated['svg_path']);
        $metadata = [
            'token' => $token,
            'user_id' => $userId,
            'source_file_id' => (int) $sourceFile['id'],
            'library_id' => (int) $sourceFile['library_id'],
            'source_relative_path' => (string) $sourceFile['relative_path'],
            'source_filename' => (string) $sourceFile['filename'],
            'suggested_filename' => sanitize_upload_filename((string) pathinfo((string) $sourceFile['filename'], PATHINFO_FILENAME) . '.svg'),
            'options' => $options,
            'source_dimensions' => [(int) $prepared['width'], (int) $prepared['height']],
            'svg_dimensions' => [$svgInfo['width'] ?? null, $svgInfo['height'] ?? null],
            'view_box' => $svgInfo['view_box_label'] ?? null,
            'layer_count' => (int) $generated['layer_count'],
            'drawable_count' => (int) $generated['drawable_count'],
            'created_at' => gmdate('c'),
            'expires_at' => gmdate('c', time() + 86400),
        ];
        if (file_put_contents($directory . '/metadata.json', json_encode($metadata, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), LOCK_EX) === false) {
            throw new RuntimeException('Unable to save image tracing metadata.');
        }
        @chmod($directory . '/metadata.json', 0660);
        return $metadata;
    } catch (Throwable $exception) {
        image_vector_delete_preview($token);
        throw $exception;
    }
}

function image_vector_read_preview(string $token, int $userId, bool $allowOwner = false): array
{
    if (preg_match('/^[a-f0-9]{48}$/', $token) !== 1) {
        throw new InvalidArgumentException('The image tracing token is invalid.');
    }
    $directory = image_vector_workspace_root() . '/' . $token;
    $metadataPath = $directory . '/metadata.json';
    if (!is_readable($metadataPath)) {
        throw new RuntimeException('The image tracing preview is no longer available.');
    }
    $metadata = json_decode((string) file_get_contents($metadataPath), true, 64, JSON_THROW_ON_ERROR);
    if (!is_array($metadata) || (string) ($metadata['token'] ?? '') !== $token) {
        throw new RuntimeException('The image tracing metadata is invalid.');
    }
    if ((int) ($metadata['user_id'] ?? 0) !== $userId && !$allowOwner) {
        throw new RuntimeException('This image tracing preview belongs to another user.');
    }
    if ((strtotime((string) ($metadata['expires_at'] ?? '')) ?: 0) < time()) {
        image_vector_delete_preview($token);
        throw new RuntimeException('The image tracing preview has expired.');
    }
    $metadata['directory'] = $directory;
    $metadata['svg_path'] = $directory . '/preview.svg';
    if (!is_file($metadata['svg_path']) || !is_readable($metadata['svg_path'])) {
        throw new RuntimeException('The generated SVG preview is unavailable.');
    }
    return $metadata;
}

function image_vector_delete_preview(string $token): void
{
    if (preg_match('/^[a-f0-9]{48}$/', $token) !== 1) {
        return;
    }
    $directory = image_vector_workspace_root() . '/' . $token;
    if (!is_dir($directory)) {
        return;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $entry) {
        if ($entry->isDir()) {
            @rmdir($entry->getPathname());
        } else {
            @unlink($entry->getPathname());
        }
    }
    @rmdir($directory);
}

function image_vector_preview_path(string $token, int $userId, bool $allowOwner = false): string
{
    $metadata = image_vector_read_preview($token, $userId, $allowOwner);
    return (string) $metadata['svg_path'];
}

function image_vector_cleanup_expired_previews(int $maximumAgeSeconds = 86400): int
{
    $root = image_vector_workspace_root();
    $removed = 0;
    foreach (scandir($root) ?: [] as $entry) {
        if (preg_match('/^[a-f0-9]{48}$/', $entry) !== 1) {
            continue;
        }
        $directory = $root . '/' . $entry;
        if (!is_dir($directory)) {
            continue;
        }
        $expired = (filemtime($directory) ?: 0) < (time() - max(3600, $maximumAgeSeconds));
        $metadataPath = $directory . '/metadata.json';
        if (is_readable($metadataPath)) {
            try {
                $metadata = json_decode((string) file_get_contents($metadataPath), true, 32, JSON_THROW_ON_ERROR);
                $expiresAt = strtotime((string) ($metadata['expires_at'] ?? ''));
                if ($expiresAt !== false) {
                    $expired = $expiresAt < time();
                }
            } catch (Throwable) {
                // Invalid metadata is removed after the age threshold.
            }
        }
        if ($expired) {
            image_vector_delete_preview($entry);
            $removed++;
        }
    }
    return $removed;
}
