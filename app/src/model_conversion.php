<?php
declare(strict_types=1);

function model_to_3mf_supported_extensions(): array
{
    return ['stl', 'step', 'stp'];
}

function model_conversion_xml(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_XML1, 'UTF-8');
}

function model_conversion_number(float $value): string
{
    if (!is_finite($value) || abs($value) > 1.0e12) {
        throw new RuntimeException('The source model contains an invalid coordinate.');
    }
    if (abs($value) < 0.000000000001) {
        $value = 0.0;
    }
    return str_replace(',', '.', sprintf('%.10g', $value));
}

function model_conversion_triangle_is_valid(array $vertices): bool
{
    if (count($vertices) !== 3) {
        return false;
    }
    foreach ($vertices as $vertex) {
        if (!mesh_point_is_finite($vertex)) {
            return false;
        }
    }
    return vector_length(vector_cross(
        vector_subtract($vertices[1], $vertices[0]),
        vector_subtract($vertices[2], $vertices[0])
    )) >= 1.0e-10;
}

/**
 * Visit every source STL triangle without applying the preview decimation limit.
 */
function model_conversion_each_stl_triangle(string $path, callable $visitor): array
{
    $size = filesize($path);
    if ($size === false || $size < 15) {
        throw new RuntimeException('The STL file is empty or invalid.');
    }
    $handle = fopen($path, 'rb');
    if (!is_resource($handle)) {
        throw new RuntimeException('Unable to open the STL file.');
    }

    $header = fread($handle, 84);
    $binary = false;
    $declaredCount = 0;
    if (is_string($header) && strlen($header) === 84) {
        $unpacked = unpack('Vcount', substr($header, 80, 4));
        $declaredCount = (int) ($unpacked['count'] ?? 0);
        $expected = 84 + ($declaredCount * 50);
        $startsWithSolid = str_starts_with(strtolower(ltrim(substr($header, 0, 80))), 'solid');
        $hasBinaryBytes = str_contains(substr($header, 0, 80), "\0");
        $trailing = $size - $expected;
        $binary = $declaredCount > 0 && $expected <= $size && $trailing >= 0 && $trailing <= 4096;
        if ($startsWithSolid && !$hasBinaryBytes && $expected !== $size) {
            $binary = false;
        }
    }

    $written = 0;
    $rejected = 0;
    if ($binary) {
        for ($index = 0; $index < $declaredCount; $index++) {
            $record = fread($handle, 50);
            if (!is_string($record) || strlen($record) !== 50) {
                fclose($handle);
                throw new RuntimeException('The binary STL facet table is truncated.');
            }
            $values = unpack('gnx/gny/gnz/gax/gay/gaz/gbx/gby/gbz/gcx/gcy/gcz/vattr', $record);
            $vertices = is_array($values) ? [
                [(float) $values['ax'], (float) $values['ay'], (float) $values['az']],
                [(float) $values['bx'], (float) $values['by'], (float) $values['bz']],
                [(float) $values['cx'], (float) $values['cy'], (float) $values['cz']],
            ] : [];
            if (!model_conversion_triangle_is_valid($vertices)) {
                $rejected++;
                continue;
            }
            $visitor($vertices, $written);
            $written++;
        }
        fclose($handle);
    } else {
        rewind($handle);
        $pending = [];
        $number = '[+\-]?(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)(?:[eE][+\-]?[0-9]+)?';
        while (($line = fgets($handle)) !== false) {
            if (stripos($line, 'vertex') === false) {
                continue;
            }
            preg_match_all('/\bvertex\s+(' . $number . ')\s+(' . $number . ')\s+(' . $number . ')/i', $line, $matches, PREG_SET_ORDER);
            foreach ($matches as $match) {
                $pending[] = [(float) $match[1], (float) $match[2], (float) $match[3]];
                if (count($pending) === 3) {
                    if (model_conversion_triangle_is_valid($pending)) {
                        $visitor($pending, $written);
                        $written++;
                    } else {
                        $rejected++;
                    }
                    $pending = [];
                }
            }
        }
        fclose($handle);
        if ($pending !== []) {
            throw new RuntimeException('The ASCII STL ended with an incomplete triangle.');
        }
    }

    if ($written < 1) {
        throw new RuntimeException('No valid triangles were found in the source STL.');
    }
    return [
        'triangle_count' => $written,
        'rejected_triangle_count' => $rejected,
        'source_triangle_count' => $binary ? $declaredCount : $written + $rejected,
        'source_encoding' => $binary ? 'binary' : 'ascii',
    ];
}

function model_conversion_copy_stream(string $source, mixed $destination): void
{
    $input = fopen($source, 'rb');
    if (!is_resource($input)) {
        throw new RuntimeException('Unable to assemble the 3MF model document.');
    }
    if (stream_copy_to_stream($input, $destination) === false) {
        fclose($input);
        throw new RuntimeException('Unable to write the 3MF model document.');
    }
    fclose($input);
}

function model_conversion_stl_to_3mf(string $stlPath, string $outputPath, string $title, array $metadata = []): array
{
    if (!class_exists(ZipArchive::class)) {
        throw new RuntimeException('STL to 3MF conversion requires the PHP ZIP extension.');
    }
    $workspace = sys_get_temp_dir() . '/printpilot-3mf-' . bin2hex(random_bytes(10));
    if (!mkdir($workspace, 0700, true) && !is_dir($workspace)) {
        throw new RuntimeException('Unable to create the 3MF conversion workspace.');
    }
    $verticesPath = $workspace . '/vertices.xml';
    $trianglesPath = $workspace . '/triangles.xml';
    $modelPath = $workspace . '/3dmodel.model';
    $vertices = fopen($verticesPath, 'wb');
    $triangles = fopen($trianglesPath, 'wb');
    $model = null;
    if (!is_resource($vertices) || !is_resource($triangles)) {
        if (is_resource($vertices)) fclose($vertices);
        if (is_resource($triangles)) fclose($triangles);
        remove_path_recursive($workspace);
        throw new RuntimeException('Unable to prepare the 3MF conversion workspace.');
    }

    try {
        $stats = model_conversion_each_stl_triangle($stlPath, static function (array $points, int $triangleIndex) use ($vertices, $triangles): void {
            foreach ($points as $point) {
                $line = '<vertex x="' . model_conversion_number((float) $point[0])
                    . '" y="' . model_conversion_number((float) $point[1])
                    . '" z="' . model_conversion_number((float) $point[2]) . '"/>' . "\n";
                if (fwrite($vertices, $line) === false) {
                    throw new RuntimeException('Unable to write 3MF vertices.');
                }
            }
            $first = $triangleIndex * 3;
            if (fwrite($triangles, '<triangle v1="' . $first . '" v2="' . ($first + 1) . '" v3="' . ($first + 2) . '"/>' . "\n") === false) {
                throw new RuntimeException('Unable to write 3MF triangles.');
            }
        });
        fclose($vertices);
        fclose($triangles);
        $vertices = null;
        $triangles = null;

        $model = fopen($modelPath, 'wb');
        if (!is_resource($model)) {
            throw new RuntimeException('Unable to create the 3MF model document.');
        }
        $safeTitle = model_conversion_xml(trim($title) !== '' ? trim($title) : 'PrintPilot model');
        $sourceName = model_conversion_xml((string) ($metadata['source_filename'] ?? basename($stlPath)));
        fwrite($model, '<?xml version="1.0" encoding="UTF-8"?>' . "\n");
        fwrite($model, '<model unit="millimeter" xml:lang="en-US" xmlns="http://schemas.microsoft.com/3dmanufacturing/core/2015/02">' . "\n");
        fwrite($model, '<metadata name="Title">' . $safeTitle . '</metadata>' . "\n");
        fwrite($model, '<metadata name="Application">PrintPilot ' . model_conversion_xml(app_version()) . '</metadata>' . "\n");
        fwrite($model, '<metadata name="Description">Converted from ' . $sourceName . '</metadata>' . "\n");
        fwrite($model, '<resources><object id="1" type="model" name="' . $safeTitle . '"><mesh><vertices>' . "\n");
        model_conversion_copy_stream($verticesPath, $model);
        fwrite($model, '</vertices><triangles>' . "\n");
        model_conversion_copy_stream($trianglesPath, $model);
        fwrite($model, '</triangles></mesh></object></resources><build><item objectid="1"/></build></model>' . "\n");
        fclose($model);
        $model = null;

        $zip = new ZipArchive();
        if ($zip->open($outputPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Unable to create the 3MF package.');
        }
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="model" ContentType="application/vnd.ms-package.3dmanufacturing-3dmodel+xml"/></Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Target="/3D/3dmodel.model" Id="rel-1" Type="http://schemas.microsoft.com/3dmanufacturing/2013/01/3dmodel"/></Relationships>');
        if (!$zip->addFile($modelPath, '3D/3dmodel.model')) {
            $zip->close();
            throw new RuntimeException('Unable to add the model geometry to the 3MF package.');
        }
        if (!$zip->close()) {
            throw new RuntimeException('Unable to finalize the 3MF package.');
        }
        clearstatcache(true, $outputPath);
        if (!is_file($outputPath) || (filesize($outputPath) ?: 0) < 300) {
            throw new RuntimeException('The generated 3MF package is empty or invalid.');
        }
        return $stats;
    } catch (Throwable $exception) {
        if (is_resource($vertices)) fclose($vertices);
        if (is_resource($triangles)) fclose($triangles);
        if (is_resource($model)) fclose($model);
        @unlink($outputPath);
        throw $exception;
    } finally {
        try { remove_path_recursive($workspace); } catch (Throwable) {}
    }
}

function model_conversion_gmsh_binary(): string
{
    return env_value('GMSH_BIN', '/usr/bin/gmsh') ?? '/usr/bin/gmsh';
}

function model_conversion_step_detail_scale(string $detail): float
{
    return match ($detail) {
        'standard' => 1.0,
        'extra' => 0.25,
        default => 0.5,
    };
}

function model_conversion_step_to_stl(string $stepPath, string $stlPath, string $detail = 'fine', int $timeoutSeconds = 600): array
{
    $binary = model_conversion_gmsh_binary();
    if (!is_file($binary) || !is_executable($binary)) {
        throw new RuntimeException('STEP to 3MF conversion requires Gmsh. Install the latest PrintPilot package dependencies and retry.');
    }
    $scale = model_conversion_step_detail_scale($detail);
    $command = [
        $binary, $stepPath, '-2', '-format', 'stl', '-bin', '-o', $stlPath,
        '-clscale', (string) $scale, '-clcurv', '24', '-save_all', '-nopopup', '-v', '2',
    ];
    $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $environment = array_merge($_ENV, ['HOME' => '/tmp', 'QT_QPA_PLATFORM' => 'offscreen']);
    $process = proc_open($command, $descriptors, $pipes, dirname($stepPath), $environment, ['bypass_shell' => true]);
    if (!is_resource($process)) {
        throw new RuntimeException('Unable to start the STEP triangulation process.');
    }
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $stdout = '';
    $stderr = '';
    $deadline = microtime(true) + max(30, $timeoutSeconds);
    $exitCode = null;
    while (true) {
        $stdout .= (string) stream_get_contents($pipes[1], 65536);
        $stderr .= (string) stream_get_contents($pipes[2], 65536);
        if (strlen($stdout) > 262144) $stdout = substr($stdout, -262144);
        if (strlen($stderr) > 262144) $stderr = substr($stderr, -262144);
        $status = proc_get_status($process);
        if (!$status['running']) {
            $exitCode = (int) $status['exitcode'];
            break;
        }
        if (microtime(true) >= $deadline) {
            proc_terminate($process, 9);
            $stderr .= "\nSTEP triangulation exceeded the time limit.";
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
    if ($exitCode === null || $exitCode === -1) $exitCode = $closed;

    clearstatcache(true, $stlPath);
    if ($exitCode !== 0 || !is_file($stlPath) || (filesize($stlPath) ?: 0) < 84) {
        @unlink($stlPath);
        $detailText = trim($stderr !== '' ? $stderr : $stdout);
        $detailText = preg_replace('/\s+/', ' ', $detailText) ?? '';
        if (strlen($detailText) > 1200) $detailText = substr($detailText, 0, 1200) . '…';
        throw new RuntimeException('Gmsh could not triangulate the STEP model.' . ($detailText !== '' ? ' ' . $detailText : ''));
    }
    return [
        'detail' => in_array($detail, ['standard', 'fine', 'extra'], true) ? $detail : 'fine',
        'mesh_size_scale' => $scale,
        'stdout' => trim($stdout),
        'stderr' => trim($stderr),
    ];
}

function model_conversion_source_to_3mf(array $sourceFile, string $outputPath, string $stepDetail = 'fine'): array
{
    $extension = mb_strtolower((string) ($sourceFile['extension'] ?? ''));
    if (!in_array($extension, model_to_3mf_supported_extensions(), true)) {
        throw new InvalidArgumentException('Only STL, STEP, and STP files can be converted to 3MF.');
    }
    $sourcePath = model_file_absolute_path($sourceFile);
    $title = (string) pathinfo((string) ($sourceFile['filename'] ?? 'model'), PATHINFO_FILENAME);
    $temporaryStl = '';
    $triangulation = null;
    try {
        $stlPath = $sourcePath;
        if (in_array($extension, ['step', 'stp'], true)) {
            $temporaryStl = sys_get_temp_dir() . '/printpilot-step-' . bin2hex(random_bytes(10)) . '.stl';
            $triangulation = model_conversion_step_to_stl($sourcePath, $temporaryStl, $stepDetail);
            $stlPath = $temporaryStl;
        }
        $stats = model_conversion_stl_to_3mf($stlPath, $outputPath, $title, [
            'source_filename' => (string) ($sourceFile['filename'] ?? basename($sourcePath)),
        ]);
        return [
            'source_extension' => $extension,
            'triangle_count' => (int) $stats['triangle_count'],
            'rejected_triangle_count' => (int) $stats['rejected_triangle_count'],
            'source_triangle_count' => (int) $stats['source_triangle_count'],
            'source_encoding' => (string) $stats['source_encoding'],
            'step_triangulation' => $triangulation,
        ];
    } finally {
        if ($temporaryStl !== '') @unlink($temporaryStl);
    }
}
