<?php
declare(strict_types=1);

function svg_maximum_source_bytes(): int
{
    return max(1, (int) (env_value('SVG_MAX_FILE_MB', '32') ?? '32')) * 1024 * 1024;
}

function svg_open_document(string $path): DOMDocument
{
    if (!is_file($path) || !is_readable($path)) {
        throw new RuntimeException('The SVG file is unavailable.');
    }
    $size = filesize($path);
    if ($size === false || $size <= 0) {
        throw new RuntimeException('The SVG file is empty.');
    }
    if ($size > svg_maximum_source_bytes()) {
        throw new RuntimeException('The SVG exceeds the configured SVG processing limit.');
    }

    $document = new DOMDocument();
    $document->preserveWhiteSpace = false;
    $document->formatOutput = false;
    $previous = libxml_use_internal_errors(true);
    try {
        $loaded = $document->load($path, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT);
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
    if (!$loaded || !$document->documentElement instanceof DOMElement || strtolower($document->documentElement->localName) !== 'svg') {
        throw new RuntimeException('The file is not a valid SVG document.');
    }
    return $document;
}

function svg_is_safe_local_reference(string $value): bool
{
    $value = trim($value);
    if ($value === '' || str_starts_with($value, '#')) {
        return true;
    }
    return preg_match('#^data:image/(?:png|jpeg|jpg|gif|webp);base64,[A-Za-z0-9+/=\s]+$#i', $value) === 1;
}

function svg_sanitize_style_value(string $value): string
{
    $value = preg_replace('/expression\s*\([^)]*\)/i', '', $value) ?? '';
    $value = preg_replace('/@import[^;]+;?/i', '', $value) ?? '';
    $value = preg_replace_callback('/url\s*\(([^)]*)\)/i', static function (array $matches): string {
        $reference = trim((string) $matches[1], " \t\n\r\0\x0B\"'");
        return str_starts_with($reference, '#') ? 'url(#' . ltrim($reference, '#') . ')' : 'none';
    }, $value) ?? '';
    if (preg_match('/javascript\s*:/i', $value) === 1) {
        return '';
    }
    return trim($value);
}

function svg_sanitize_document(DOMDocument $document): array
{
    $removed = [];
    $dangerousElements = [
        'script', 'foreignobject', 'iframe', 'object', 'embed', 'applet',
        'audio', 'video', 'canvas', 'form', 'input', 'button', 'textarea',
        'select', 'option', 'link', 'meta', 'base', 'animate', 'animatemotion',
        'animatetransform', 'set',
    ];
    $allowedElements = [
        'svg', 'g', 'defs', 'path', 'rect', 'circle', 'ellipse', 'line', 'polyline',
        'polygon', 'text', 'tspan', 'lineargradient', 'radialgradient', 'stop',
        'clippath', 'mask', 'pattern', 'image', 'use', 'title', 'desc', 'symbol',
        'marker',
    ];

    $all = [];
    foreach ($document->getElementsByTagName('*') as $element) {
        if ($element instanceof DOMElement) {
            $all[] = $element;
        }
    }
    foreach (array_reverse($all) as $element) {
        $name = strtolower($element->localName);
        if (in_array($name, $dangerousElements, true) || !in_array($name, $allowedElements, true)) {
            $removed[] = $name;
            $element->parentNode?->removeChild($element);
            continue;
        }

        $attributes = [];
        foreach ($element->attributes as $attribute) {
            if ($attribute instanceof DOMAttr) {
                $attributes[] = $attribute;
            }
        }
        foreach ($attributes as $attribute) {
            $attributeName = strtolower($attribute->localName);
            $qualifiedName = strtolower($attribute->nodeName);
            $value = trim($attribute->value);
            if (str_starts_with($attributeName, 'on') || str_starts_with($qualifiedName, 'on')) {
                $element->removeAttributeNode($attribute);
                $removed[] = 'event-handler';
                continue;
            }
            if (in_array($attributeName, ['href'], true) || in_array($qualifiedName, ['xlink:href'], true)) {
                if (!svg_is_safe_local_reference($value)) {
                    $element->removeAttributeNode($attribute);
                    $removed[] = 'external-reference';
                }
                continue;
            }
            if ($attributeName === 'style') {
                $safe = svg_sanitize_style_value($value);
                if ($safe === '') {
                    $element->removeAttributeNode($attribute);
                } else {
                    $attribute->value = $safe;
                }
                continue;
            }
            if (preg_match('/(?:javascript|vbscript|data:text\/html)\s*:/i', $value) === 1) {
                $element->removeAttributeNode($attribute);
                $removed[] = 'unsafe-url';
                continue;
            }
            if (preg_match('/url\s*\(/i', $value) === 1) {
                $safe = svg_sanitize_style_value($value);
                if ($safe === '') {
                    $element->removeAttributeNode($attribute);
                } else {
                    $attribute->value = $safe;
                }
            }
        }
    }

    foreach (iterator_to_array($document->childNodes) as $child) {
        if ($child instanceof DOMDocumentType || $child instanceof DOMProcessingInstruction) {
            $document->removeChild($child);
        }
    }

    return array_values(array_unique($removed));
}

function svg_drawable_names(): array
{
    return ['path', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon', 'text', 'image', 'use'];
}

function svg_node_has_selected_ancestor(DOMElement $element, array $selected): bool
{
    $node = $element->parentNode;
    while ($node instanceof DOMElement) {
        $id = trim($node->getAttribute('id'));
        if ($id !== '' && isset($selected[$id])) {
            return true;
        }
        $node = $node->parentNode;
    }
    return false;
}

function svg_filter_selected_elements(DOMDocument $document, array $selectedIds): void
{
    $selected = [];
    foreach ($selectedIds as $id) {
        $id = trim((string) $id);
        if ($id !== '' && preg_match('/^[A-Za-z_][A-Za-z0-9_.:-]{0,127}$/', $id) === 1) {
            $selected[$id] = true;
        }
    }
    if ($selected === []) {
        return;
    }

    $drawables = [];
    foreach ($document->getElementsByTagName('*') as $element) {
        if ($element instanceof DOMElement && in_array(strtolower($element->localName), svg_drawable_names(), true)) {
            $drawables[] = $element;
        }
    }
    foreach ($drawables as $element) {
        $id = trim($element->getAttribute('id'));
        if (($id !== '' && isset($selected[$id])) || svg_node_has_selected_ancestor($element, $selected)) {
            continue;
        }
        $element->parentNode?->removeChild($element);
    }

    $groups = [];
    foreach ($document->getElementsByTagName('*') as $element) {
        if ($element instanceof DOMElement && in_array(strtolower($element->localName), ['g', 'symbol'], true)) {
            $groups[] = $element;
        }
    }
    foreach (array_reverse($groups) as $group) {
        $id = trim($group->getAttribute('id'));
        if ($id !== '' && isset($selected[$id])) {
            continue;
        }
        $hasDrawable = false;
        foreach ($group->getElementsByTagName('*') as $descendant) {
            if ($descendant instanceof DOMElement && in_array(strtolower($descendant->localName), svg_drawable_names(), true)) {
                $hasDrawable = true;
                break;
            }
        }
        if (!$hasDrawable) {
            $group->parentNode?->removeChild($group);
        }
    }
}

function svg_sanitized_markup(string $path, array $selectedIds = []): array
{
    $document = svg_open_document($path);
    $removed = svg_sanitize_document($document);
    svg_filter_selected_elements($document, $selectedIds);

    $drawableCount = 0;
    foreach ($document->getElementsByTagName('*') as $element) {
        if ($element instanceof DOMElement && in_array(strtolower($element->localName), svg_drawable_names(), true)) {
            $drawableCount++;
        }
    }
    if ($drawableCount === 0) {
        throw new RuntimeException('The selected SVG paths or layers do not contain any drawable shapes.');
    }

    $markup = $document->saveXML($document->documentElement);
    if (!is_string($markup) || trim($markup) === '') {
        throw new RuntimeException('Unable to produce a safe SVG preview.');
    }
    return ['markup' => $markup, 'removed' => $removed, 'drawable_count' => $drawableCount];
}

function svg_numeric_dimension(string $value): ?float
{
    $value = trim($value);
    if (preg_match('/^([0-9]+(?:\.[0-9]+)?)(?:px|pt|pc|mm|cm|in|em|ex|%)?$/i', $value, $matches) !== 1) {
        return null;
    }
    return (float) $matches[1];
}

function svg_document_info(string $path): array
{
    $document = svg_open_document($path);
    $root = $document->documentElement;
    $widthRaw = $root->getAttribute('width');
    $heightRaw = $root->getAttribute('height');
    $viewBoxRaw = trim($root->getAttribute('viewBox'));
    $viewBox = [];
    if ($viewBoxRaw !== '') {
        $parts = preg_split('/[\s,]+/', $viewBoxRaw) ?: [];
        if (count($parts) === 4 && count(array_filter($parts, static fn(string $part): bool => is_numeric($part))) === 4) {
            $viewBox = array_map('floatval', $parts);
        }
    }

    $candidates = [];
    $drawableCount = 0;
    $openPathCount = 0;
    $featureWarnings = [];
    foreach ($document->getElementsByTagName('*') as $element) {
        if (!$element instanceof DOMElement) {
            continue;
        }
        $name = strtolower($element->localName);
        if (in_array($name, svg_drawable_names(), true)) {
            $drawableCount++;
            if (($name === 'path' && !preg_match('/[zZ]\s*$/', trim($element->getAttribute('d')))) || in_array($name, ['line', 'polyline'], true)) {
                $openPathCount++;
            }
        }
        $id = trim($element->getAttribute('id'));
        if ($id !== '' && preg_match('/^[A-Za-z_][A-Za-z0-9_.:-]{0,127}$/', $id) === 1 && (in_array($name, svg_drawable_names(), true) || in_array($name, ['g', 'symbol'], true))) {
            $candidates[$id] = [
                'id' => $id,
                'label' => ucfirst($name) . ': ' . $id,
                'kind' => $name,
            ];
        }
        if (in_array($name, ['filter', 'foreignobject', 'script'], true)) {
            $featureWarnings[] = ucfirst($name) . ' content will be ignored for safe preview and conversion.';
        }
        if ($name === 'text') {
            $featureWarnings[] = 'Text conversion depends on the fonts installed on the PrintPilot server.';
        }
        foreach ($element->attributes as $attribute) {
            if (!$attribute instanceof DOMAttr) continue;
            if (in_array(strtolower($attribute->localName), ['href'], true) && !svg_is_safe_local_reference($attribute->value)) {
                $featureWarnings[] = 'External resources will be removed.';
            }
        }
    }
    if ($openPathCount > 0) {
        $featureWarnings[] = 'Open lines and unclosed paths may not create printable solids unless Outline only is enabled.';
    }

    return [
        'width' => $widthRaw !== '' ? $widthRaw : null,
        'height' => $heightRaw !== '' ? $heightRaw : null,
        'width_numeric' => svg_numeric_dimension($widthRaw),
        'height_numeric' => svg_numeric_dimension($heightRaw),
        'view_box' => $viewBox,
        'view_box_label' => $viewBox !== [] ? implode(' ', array_map(static fn(float $value): string => rtrim(rtrim(number_format($value, 4, '.', ''), '0'), '.'), $viewBox)) : null,
        'drawable_count' => $drawableCount,
        'selection_candidates' => array_slice(array_values($candidates), 0, 100),
        'warnings' => array_values(array_unique($featureWarnings)),
    ];
}

function svg_conversion_directory(): string
{
    $directory = app_data_dir() . '/svg-conversions';
    if (!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) {
        throw new RuntimeException('Unable to create the SVG conversion workspace.');
    }
    @chmod($directory, 0770);
    return $directory;
}

function svg_conversion_token(): string
{
    return bin2hex(random_bytes(24));
}

function svg_conversion_validate_options(array $input): array
{
    $height = max(0.1, min(1000.0, (float) ($input['height'] ?? 3.0)));
    $base = max(0.0, min(1000.0, (float) ($input['base_thickness'] ?? 0.0)));
    $scale = max(0.001, min(1000.0, (float) ($input['scale'] ?? 1.0)));
    $resolution = max(8, min(720, (int) ($input['resolution'] ?? 96)));
    $outlineOnly = !empty($input['outline_only']);
    $wall = max(0.1, min(100.0, (float) ($input['wall_thickness'] ?? 1.2)));
    $units = (string) ($input['units'] ?? 'svg');
    if (!in_array($units, ['svg', 'mm', 'cm', 'in'], true)) {
        $units = 'svg';
    }
    $selected = [];
    foreach ((array) ($input['selected_elements'] ?? []) as $id) {
        $id = trim((string) $id);
        if ($id !== '' && preg_match('/^[A-Za-z_][A-Za-z0-9_.:-]{0,127}$/', $id) === 1) {
            $selected[$id] = true;
        }
    }
    return [
        'height' => $height,
        'base_thickness' => $base,
        'scale' => $scale,
        'resolution' => $resolution,
        'outline_only' => $outlineOnly,
        'wall_thickness' => $wall,
        'units' => $units,
        'center' => !isset($input['center']) || !empty($input['center']),
        'selected_elements' => array_keys($selected),
    ];
}

function svg_scad_number(float $value): string
{
    return rtrim(rtrim(number_format($value, 6, '.', ''), '0'), '.') ?: '0';
}

function svg_scad_string(string $value): string
{
    return '"' . str_replace(['\\', '"', "\n", "\r"], ['\\\\', '\\"', '', ''], $value) . '"';
}

function svg_conversion_scad(string $svgPath, array $options): string
{
    $dpi = match ($options['units']) {
        'mm' => 25.4,
        'cm' => 2.54,
        'in' => 1.0,
        default => 96.0,
    };
    $height = svg_scad_number((float) $options['height']);
    $base = svg_scad_number((float) $options['base_thickness']);
    $scale = svg_scad_number((float) $options['scale']);
    $wall = svg_scad_number((float) $options['wall_thickness']);
    $resolution = (int) $options['resolution'];
    $center = !empty($options['center']) ? 'true' : 'false';
    $outline = !empty($options['outline_only']);
    $source = svg_scad_string($svgPath);

    $shape = "module source_shape() {\n  scale([{$scale}, {$scale}, 1]) import(file={$source}, center={$center}, dpi=" . svg_scad_number($dpi) . ");\n}\n";
    if ($outline) {
        $shape .= "module converted_shape() {\n  difference() {\n    offset(delta=" . svg_scad_number(((float) $options['wall_thickness']) / 2) . ") source_shape();\n    offset(delta=-" . svg_scad_number(((float) $options['wall_thickness']) / 2) . ") source_shape();\n  }\n}\n";
    } else {
        $shape .= "module converted_shape() { source_shape(); }\n";
    }

    $body = "\$fn={$resolution};\n" . $shape . "render(convexity=10) union() {\n";
    if ((float) $options['base_thickness'] > 0) {
        $body .= "  linear_extrude(height={$base}, convexity=10) source_shape();\n";
    }
    $body .= "  translate([0,0,{$base}]) linear_extrude(height={$height}, convexity=10) converted_shape();\n";
    $body .= "}\n";
    return $body;
}

function svg_openscad_binary(): string
{
    return env_value('OPENSCAD_BIN', '/usr/bin/openscad') ?? '/usr/bin/openscad';
}

function svg_run_openscad(string $scadPath, string $outputPath, int $timeoutSeconds = 120): array
{
    $binary = svg_openscad_binary();
    if (!is_file($binary) || !is_executable($binary)) {
        throw new RuntimeException('SVG to STL conversion requires OpenSCAD. Install the latest PrintPilot package dependencies and retry.');
    }
    $command = [$binary, '-o', $outputPath, $scadPath];
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $environment = array_merge($_ENV, [
        'HOME' => '/tmp',
        'QT_QPA_PLATFORM' => 'offscreen',
        'OPENSCADPATH' => dirname($scadPath),
    ]);
    $process = proc_open($command, $descriptors, $pipes, dirname($scadPath), $environment, ['bypass_shell' => true]);
    if (!is_resource($process)) {
        throw new RuntimeException('Unable to start OpenSCAD conversion.');
    }
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $stdout = '';
    $stderr = '';
    $deadline = microtime(true) + max(10, $timeoutSeconds);
    $exitCode = null;
    while (true) {
        $stdout .= (string) stream_get_contents($pipes[1]);
        $stderr .= (string) stream_get_contents($pipes[2]);
        $status = proc_get_status($process);
        if (!$status['running']) {
            $exitCode = (int) $status['exitcode'];
            break;
        }
        if (microtime(true) >= $deadline) {
            proc_terminate($process, 9);
            $stderr .= "\nConversion exceeded the time limit.";
            $exitCode = 124;
            break;
        }
        usleep(100000);
    }
    $stdout .= (string) stream_get_contents($pipes[1]);
    $stderr .= (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $closed = proc_close($process);
    if ($exitCode === null || $exitCode === -1) {
        $exitCode = $closed;
    }

    clearstatcache(true, $outputPath);
    if ($exitCode !== 0 || !is_file($outputPath) || (filesize($outputPath) ?: 0) < 84) {
        @unlink($outputPath);
        $detail = trim($stderr !== '' ? $stderr : $stdout);
        $detail = preg_replace('/\s+/', ' ', $detail) ?? '';
        if (strlen($detail) > 1200) {
            $detail = substr($detail, 0, 1200) . '…';
        }
        throw new RuntimeException('OpenSCAD could not create a printable STL.' . ($detail !== '' ? ' ' . $detail : ''));
    }
    return ['stdout' => trim($stdout), 'stderr' => trim($stderr), 'exit_code' => $exitCode];
}

function svg_create_conversion_preview(array $sourceFile, array $options, int $userId): array
{
    if (strtolower((string) ($sourceFile['extension'] ?? '')) !== 'svg') {
        throw new InvalidArgumentException('Only SVG files can be converted with this workflow.');
    }
    $sourcePath = model_file_absolute_path($sourceFile);
    $options = svg_conversion_validate_options($options);
    $safe = svg_sanitized_markup($sourcePath, $options['selected_elements']);
    $token = svg_conversion_token();
    $directory = svg_conversion_directory() . '/' . $token;
    if (!mkdir($directory, 0770, true) && !is_dir($directory)) {
        throw new RuntimeException('Unable to create the SVG conversion workspace.');
    }
    @chmod($directory, 0770);
    $safeSvg = $directory . '/source.svg';
    $scad = $directory . '/conversion.scad';
    $stl = $directory . '/preview.stl';
    if (file_put_contents($safeSvg, $safe['markup'], LOCK_EX) === false) {
        throw new RuntimeException('Unable to prepare the safe SVG conversion source.');
    }
    if (file_put_contents($scad, svg_conversion_scad($safeSvg, $options), LOCK_EX) === false) {
        throw new RuntimeException('Unable to prepare the OpenSCAD conversion job.');
    }
    @chmod($safeSvg, 0660);
    @chmod($scad, 0660);
    $result = svg_run_openscad($scad, $stl);
    @chmod($stl, 0660);

    $metadata = [
        'token' => $token,
        'user_id' => $userId,
        'source_file_id' => (int) $sourceFile['id'],
        'library_id' => (int) $sourceFile['library_id'],
        'source_relative_path' => (string) $sourceFile['relative_path'],
        'source_filename' => (string) $sourceFile['filename'],
        'suggested_filename' => sanitize_upload_filename((string) pathinfo((string) $sourceFile['filename'], PATHINFO_FILENAME) . '.stl'),
        'options' => $options,
        'removed_features' => $safe['removed'],
        'drawable_count' => $safe['drawable_count'],
        'created_at' => gmdate('c'),
        'expires_at' => gmdate('c', time() + 86400),
        'converter_output' => $result,
    ];
    if (file_put_contents($directory . '/metadata.json', json_encode($metadata, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), LOCK_EX) === false) {
        throw new RuntimeException('Unable to save SVG conversion metadata.');
    }
    @chmod($directory . '/metadata.json', 0660);
    return $metadata;
}

function svg_read_conversion(string $token, int $userId, bool $allowOwner = false): array
{
    if (preg_match('/^[a-f0-9]{48}$/', $token) !== 1) {
        throw new InvalidArgumentException('The SVG conversion token is invalid.');
    }
    $directory = svg_conversion_directory() . '/' . $token;
    $metadataPath = $directory . '/metadata.json';
    if (!is_readable($metadataPath)) {
        throw new RuntimeException('The SVG conversion preview is no longer available.');
    }
    $metadata = json_decode((string) file_get_contents($metadataPath), true, 64, JSON_THROW_ON_ERROR);
    if (!is_array($metadata) || (string) ($metadata['token'] ?? '') !== $token) {
        throw new RuntimeException('The SVG conversion metadata is invalid.');
    }
    if ((int) ($metadata['user_id'] ?? 0) !== $userId && !$allowOwner) {
        throw new RuntimeException('This SVG conversion belongs to another user.');
    }
    if (strtotime((string) ($metadata['expires_at'] ?? '')) < time()) {
        svg_delete_conversion($token);
        throw new RuntimeException('The SVG conversion preview has expired.');
    }
    $metadata['directory'] = $directory;
    $metadata['stl_path'] = $directory . '/preview.stl';
    if (!is_file($metadata['stl_path']) || !is_readable($metadata['stl_path'])) {
        throw new RuntimeException('The generated STL preview is unavailable.');
    }
    return $metadata;
}

function svg_delete_conversion(string $token): void
{
    if (preg_match('/^[a-f0-9]{48}$/', $token) !== 1) return;
    $directory = svg_conversion_directory() . '/' . $token;
    if (!is_dir($directory)) return;
    $entries = scandir($directory);
    if (is_array($entries)) {
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') continue;
            $path = $directory . '/' . $entry;
            if (is_file($path)) @unlink($path);
        }
    }
    @rmdir($directory);
}

function svg_conversion_geometry_path(string $token, int $userId, bool $allowOwner = false): string
{
    $metadata = svg_read_conversion($token, $userId, $allowOwner);
    return (string) $metadata['stl_path'];
}


function svg_cleanup_expired_conversions(int $maximumAgeSeconds = 86400): int
{
    $root = svg_conversion_directory();
    $removed = 0;
    $entries = scandir($root);
    if (!is_array($entries)) return 0;
    foreach ($entries as $entry) {
        if (!preg_match('/^[a-f0-9]{48}$/', $entry)) continue;
        $directory = $root . '/' . $entry;
        if (!is_dir($directory)) continue;
        $metadataPath = $directory . '/metadata.json';
        $expired = (filemtime($directory) ?: 0) < (time() - max(3600, $maximumAgeSeconds));
        if (is_readable($metadataPath)) {
            try {
                $metadata = json_decode((string) file_get_contents($metadataPath), true, 32, JSON_THROW_ON_ERROR);
                $expiresAt = strtotime((string) ($metadata['expires_at'] ?? ''));
                if ($expiresAt !== false) $expired = $expiresAt < time();
            } catch (Throwable) {
                // Invalid metadata is removed after the age threshold.
            }
        }
        if ($expired) {
            svg_delete_conversion($entry);
            $removed++;
        }
    }
    return $removed;
}
