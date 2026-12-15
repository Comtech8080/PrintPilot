<?php
declare(strict_types=1);

/**
 * Load a triangle mesh from a supported model file.
 *
 * The return value contains a flat triangle list. Each triangle is represented
 * by 18 floats: three XYZ vertices followed by one XYZ normal repeated per
 * vertex when serialized. Keeping parsing in PHP lets the browser viewer stay
 * dependency-free and allows the same geometry to power generated thumbnails.
 */
function load_mesh(string $path, string $extension, int $maxTriangles = 500000): array
{
    if (!is_file($path) || !is_readable($path)) {
        throw new RuntimeException('The model file is unavailable.');
    }
    $maxTriangles = max(1, min(500000, $maxTriangles));
    return match (strtolower($extension)) {
        'stl' => load_stl_mesh($path, $maxTriangles),
        'obj' => load_obj_mesh($path, $maxTriangles),
        '3mf' => load_3mf_mesh($path, $maxTriangles),
        'ply' => load_ply_mesh($path, $maxTriangles),
        default => throw new RuntimeException('Interactive geometry is not available for this file type yet.'),
    };
}

function mesh_supported_extensions(): array
{
    return ['stl', 'obj', '3mf', 'ply'];
}

function geometry_pipeline_version(): string
{
    return '6';
}

/** Write an entire binary buffer, handling short fwrite() results safely. */
function geometry_write_all($handle, string $bytes): void
{
    if (!is_resource($handle)) throw new RuntimeException('Geometry cache handle is invalid.');
    $length = strlen($bytes);
    $offset = 0;
    $chunkSize = 1024 * 1024;
    while ($offset < $length) {
        $chunk = substr($bytes, $offset, min($chunkSize, $length - $offset));
        $written = fwrite($handle, $chunk);
        if ($written === false || $written <= 0) {
            throw new RuntimeException('Unable to finish writing the geometry cache.');
        }
        $offset += $written;
    }
}

function geometry_cache_size_matches(string $path, int $expectedBytes): bool
{
    clearstatcache(true, $path);
    $size = @filesize($path);
    return $expectedBytes > 0 && $size !== false && (int) $size === $expectedBytes;
}

/**
 * Load geometry for the browser viewer without destructive triangle sampling.
 * Parsers may still sample for lightweight generated thumbnails, but the
 * interactive viewer either receives the complete source surface or a clear
 * complexity error.
 */
function load_mesh_for_viewer(string $path, string $extension, int $maxTriangles = 500000): array
{
    $maxTriangles = max(1000, min(500000, $maxTriangles));
    $mesh = load_mesh($path, $extension, $maxTriangles);
    $sourceCount = (int) ($mesh['source_triangle_count'] ?? $mesh['triangle_count'] ?? 0);
    if ($sourceCount > $maxTriangles) {
        throw new RuntimeException('This model has ' . number_format($sourceCount) . ' triangles, above the interactive viewer limit of ' . number_format($maxTriangles) . '. The full file is unchanged and can still be downloaded.');
    }
    return $mesh;
}

function mesh_point_is_finite(array $point): bool
{
    return isset($point[0], $point[1], $point[2])
        && is_finite((float) $point[0])
        && is_finite((float) $point[1])
        && is_finite((float) $point[2])
        && abs((float) $point[0]) <= 1.0e12
        && abs((float) $point[1]) <= 1.0e12
        && abs((float) $point[2]) <= 1.0e12;
}

function mesh_triangle_longest_edge(array $triangle): float
{
    $a = [(float) $triangle[0], (float) $triangle[1], (float) $triangle[2]];
    $b = [(float) $triangle[3], (float) $triangle[4], (float) $triangle[5]];
    $c = [(float) $triangle[6], (float) $triangle[7], (float) $triangle[8]];
    return max(vector_length(vector_subtract($b, $a)), vector_length(vector_subtract($c, $b)), vector_length(vector_subtract($a, $c)));
}

function mesh_triangle_canonical_key(array $triangle): string
{
    $vertices = [];
    for ($offset = 0; $offset < 9; $offset += 3) {
        $vertices[] = sprintf('%.7F,%.7F,%.7F', (float) $triangle[$offset], (float) $triangle[$offset + 1], (float) $triangle[$offset + 2]);
    }
    sort($vertices, SORT_STRING);
    return implode('|', $vertices);
}

function model_file_absolute_path(array $file): string
{
    $root = realpath((string) ($file['root_path'] ?? ''));
    $path = realpath(safe_join((string) ($file['root_path'] ?? ''), (string) ($file['relative_path'] ?? '')));
    if ($root === false || $path === false || (!str_starts_with($path, $root . DIRECTORY_SEPARATOR) && $path !== $root) || !is_file($path) || !is_readable($path)) {
        throw new RuntimeException('The model file is unavailable.');
    }
    return $path;
}

function mesh_triangle(array $a, array $b, array $c, ?array $normal = null): array
{
    if ($normal === null || vector_length($normal) < 0.000001) {
        $normal = vector_normalize(vector_cross(vector_subtract($b, $a), vector_subtract($c, $a)));
    } else {
        $normal = vector_normalize($normal);
    }
    return [
        (float) $a[0], (float) $a[1], (float) $a[2],
        (float) $b[0], (float) $b[1], (float) $b[2],
        (float) $c[0], (float) $c[1], (float) $c[2],
        (float) $normal[0], (float) $normal[1], (float) $normal[2],
    ];
}

function vector_subtract(array $a, array $b): array
{
    return [(float) $a[0] - (float) $b[0], (float) $a[1] - (float) $b[1], (float) $a[2] - (float) $b[2]];
}

function vector_cross(array $a, array $b): array
{
    return [
        (float) $a[1] * (float) $b[2] - (float) $a[2] * (float) $b[1],
        (float) $a[2] * (float) $b[0] - (float) $a[0] * (float) $b[2],
        (float) $a[0] * (float) $b[1] - (float) $a[1] * (float) $b[0],
    ];
}

function vector_length(array $v): float
{
    return sqrt((float) $v[0] ** 2 + (float) $v[1] ** 2 + (float) $v[2] ** 2);
}

function vector_normalize(array $v): array
{
    $length = vector_length($v);
    if ($length < 0.000001) {
        return [0.0, 0.0, 1.0];
    }
    return [(float) $v[0] / $length, (float) $v[1] / $length, (float) $v[2] / $length];
}

function finalize_mesh(array $triangles, int $sourceTriangleCount, bool $decimated): array
{
    $valid = [];
    $seen = [];
    $rejected = 0;
    $duplicates = 0;
    foreach ($triangles as $triangle) {
        if (!is_array($triangle) || count($triangle) < 12) {
            $rejected++;
            continue;
        }
        $a = [(float) $triangle[0], (float) $triangle[1], (float) $triangle[2]];
        $b = [(float) $triangle[3], (float) $triangle[4], (float) $triangle[5]];
        $c = [(float) $triangle[6], (float) $triangle[7], (float) $triangle[8]];
        if (!mesh_point_is_finite($a) || !mesh_point_is_finite($b) || !mesh_point_is_finite($c)) {
            $rejected++;
            continue;
        }
        $cross = vector_cross(vector_subtract($b, $a), vector_subtract($c, $a));
        if (vector_length($cross) < 1.0e-10) {
            $rejected++;
            continue;
        }
        $clean = mesh_triangle($a, $b, $c);
        $key = mesh_triangle_canonical_key($clean);
        if (isset($seen[$key])) {
            $duplicates++;
            continue;
        }
        $seen[$key] = true;
        $valid[] = $clean;
    }
    if ($valid === []) {
        throw new RuntimeException('No renderable triangles were found in the model file.');
    }

    $roughMin = [INF, INF, INF];
    $roughMax = [-INF, -INF, -INF];
    $edgeSample = [];
    $sampleStep = max(1, (int) floor(count($valid) / 4096));
    foreach ($valid as $index => $triangle) {
        for ($offset = 0; $offset < 9; $offset += 3) {
            for ($axis = 0; $axis < 3; $axis++) {
                $value = (float) $triangle[$offset + $axis];
                $roughMin[$axis] = min($roughMin[$axis], $value);
                $roughMax[$axis] = max($roughMax[$axis], $value);
            }
        }
        if (($index % $sampleStep) === 0 && count($edgeSample) < 4096) {
            $edgeSample[] = mesh_triangle_longest_edge($triangle);
        }
    }
    sort($edgeSample, SORT_NUMERIC);
    $medianEdge = $edgeSample === [] ? 0.0 : (float) $edgeSample[(int) floor((count($edgeSample) - 1) / 2)];
    $roughDiagonal = vector_length(vector_subtract($roughMax, $roughMin));

    // Dense meshes should not contain isolated triangles whose edges bridge a
    // substantial fraction of the entire model while being hundreds of times
    // larger than a typical facet. Those triangles are characteristic of a
    // malformed face index or record-stride decode and create the familiar
    // long spikes across an otherwise valid model.
    if (count($valid) > 10000 && $medianEdge > 0.0 && $roughDiagonal > 0.0) {
        $filtered = [];
        foreach ($valid as $triangle) {
            $longest = mesh_triangle_longest_edge($triangle);
            if ($longest > $medianEdge * 500.0 && $longest > $roughDiagonal * 0.20) {
                $rejected++;
                continue;
            }
            $filtered[] = $triangle;
        }
        if ($filtered !== []) {
            $valid = $filtered;
        }
    }

    $min = [INF, INF, INF];
    $max = [-INF, -INF, -INF];
    foreach ($valid as $triangle) {
        for ($offset = 0; $offset < 9; $offset += 3) {
            for ($axis = 0; $axis < 3; $axis++) {
                $value = (float) $triangle[$offset + $axis];
                $min[$axis] = min($min[$axis], $value);
                $max[$axis] = max($max[$axis], $value);
            }
        }
    }
    return [
        'triangles' => $valid,
        'triangle_count' => count($valid),
        'source_triangle_count' => $sourceTriangleCount,
        'rejected_triangle_count' => $rejected,
        'duplicate_triangle_count' => $duplicates,
        'decimated' => $decimated || $rejected > 0 || $duplicates > 0,
        'bounds' => ['min' => $min, 'max' => $max],
        'dimensions' => [$max[0] - $min[0], $max[1] - $min[1], $max[2] - $min[2]],
    ];
}

function load_stl_mesh(string $path, int $maxTriangles): array
{
    $size = filesize($path);
    if ($size === false || $size < 15) {
        throw new RuntimeException('The STL file is empty or invalid.');
    }
    $handle = fopen($path, 'rb');
    if ($handle === false) {
        throw new RuntimeException('Unable to open the STL file.');
    }
    $header = fread($handle, 84);
    if ($header === false || strlen($header) < 84) {
        fclose($handle);
        return load_ascii_stl_mesh($path, $maxTriangles);
    }
    $countData = unpack('Vcount', substr($header, 80, 4));
    $count = (int) ($countData['count'] ?? 0);
    $expected = 84 + ($count * 50);
    $startsWithSolid = str_starts_with(strtolower(ltrim(substr($header, 0, 80))), 'solid');
    $hasBinaryBytes = str_contains(substr($header, 0, 80), " ");
    $trailing = $size - $expected;
    $binary = $count > 0 && $expected <= $size && $trailing >= 0 && $trailing <= 4096;
    if ($startsWithSolid && !$hasBinaryBytes && $expected !== $size) {
        $binary = false;
    }
    if (!$binary) {
        fclose($handle);
        return load_ascii_stl_mesh($path, $maxTriangles);
    }

    $step = max(1, (int) ceil($count / $maxTriangles));
    $triangles = [];
    $recordsRead = 0;
    for ($index = 0; $index < $count; $index++) {
        $record = fread($handle, 50);
        if ($record === false || strlen($record) !== 50) {
            break;
        }
        $recordsRead++;
        if (($index % $step) !== 0) {
            continue;
        }
        $values = unpack('gnx/gny/gnz/gax/gay/gaz/gbx/gby/gbz/gcx/gcy/gcz/vattr', $record);
        if (!is_array($values)) {
            continue;
        }
        $a = [(float) $values['ax'], (float) $values['ay'], (float) $values['az']];
        $b = [(float) $values['bx'], (float) $values['by'], (float) $values['bz']];
        $c = [(float) $values['cx'], (float) $values['cy'], (float) $values['cz']];
        if (!mesh_point_is_finite($a) || !mesh_point_is_finite($b) || !mesh_point_is_finite($c)) {
            continue;
        }
        // Recalculate the face normal. A surprising number of STL exporters
        // write zero, stale, or inconsistent normal vectors.
        $triangles[] = mesh_triangle($a, $b, $c);
        if (count($triangles) >= $maxTriangles) {
            break;
        }
    }
    fclose($handle);
    if ($recordsRead !== $count && $recordsRead < min($count, $maxTriangles * $step)) {
        throw new RuntimeException('The binary STL facet table is truncated.');
    }
    return finalize_mesh($triangles, $count, $step > 1 || count($triangles) < $count);
}

function load_ascii_stl_mesh(string $path, int $maxTriangles): array
{
    $contents = file_get_contents($path);
    if ($contents === false) {
        throw new RuntimeException('Unable to read the ASCII STL file.');
    }
    preg_match_all(
        '/facet\s+normal\s+([+\-0-9.eE]+)\s+([+\-0-9.eE]+)\s+([+\-0-9.eE]+).*?vertex\s+([+\-0-9.eE]+)\s+([+\-0-9.eE]+)\s+([+\-0-9.eE]+).*?vertex\s+([+\-0-9.eE]+)\s+([+\-0-9.eE]+)\s+([+\-0-9.eE]+).*?vertex\s+([+\-0-9.eE]+)\s+([+\-0-9.eE]+)\s+([+\-0-9.eE]+)/is',
        $contents,
        $matches,
        PREG_SET_ORDER
    );
    $sourceCount = count($matches);
    $step = max(1, (int) ceil(max(1, $sourceCount) / $maxTriangles));
    $triangles = [];
    foreach ($matches as $index => $m) {
        if (($index % $step) !== 0) {
            continue;
        }
        $triangles[] = mesh_triangle(
            [(float) $m[4], (float) $m[5], (float) $m[6]],
            [(float) $m[7], (float) $m[8], (float) $m[9]],
            [(float) $m[10], (float) $m[11], (float) $m[12]]
        );
        if (count($triangles) >= $maxTriangles) {
            break;
        }
    }
    return finalize_mesh($triangles, $sourceCount, $step > 1);
}

function load_obj_mesh(string $path, int $maxTriangles): array
{
    $handle = fopen($path, 'rb');
    if ($handle === false) {
        throw new RuntimeException('Unable to open the OBJ file.');
    }
    $vertices = [];
    $faces = [];
    while (($line = fgets($handle)) !== false) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }
        if (str_starts_with($line, 'v ')) {
            $parts = preg_split('/\s+/', $line);
            if (count($parts) >= 4) {
                $vertices[] = [(float) $parts[1], (float) $parts[2], (float) $parts[3]];
            }
        } elseif (str_starts_with($line, 'f ')) {
            $parts = preg_split('/\s+/', substr($line, 2));
            $indices = [];
            foreach ($parts as $part) {
                $raw = explode('/', $part)[0] ?? '';
                if ($raw === '' || !is_numeric($raw)) {
                    continue;
                }
                $index = (int) $raw;
                $indices[] = $index < 0 ? count($vertices) + $index : $index - 1;
            }
            if (count($indices) >= 3) {
                for ($i = 1; $i < count($indices) - 1; $i++) {
                    $faces[] = [$indices[0], $indices[$i], $indices[$i + 1]];
                }
            }
        }
    }
    fclose($handle);
    $sourceCount = count($faces);
    $step = max(1, (int) ceil(max(1, $sourceCount) / $maxTriangles));
    $triangles = [];
    foreach ($faces as $index => $face) {
        if (($index % $step) !== 0) {
            continue;
        }
        if (!isset($vertices[$face[0]], $vertices[$face[1]], $vertices[$face[2]])) {
            continue;
        }
        $triangles[] = mesh_triangle($vertices[$face[0]], $vertices[$face[1]], $vertices[$face[2]]);
        if (count($triangles) >= $maxTriangles) {
            break;
        }
    }
    return finalize_mesh($triangles, $sourceCount, $step > 1);
}

function matrix_identity(): array
{
    return [
        1.0, 0.0, 0.0, 0.0,
        0.0, 1.0, 0.0, 0.0,
        0.0, 0.0, 1.0, 0.0,
        0.0, 0.0, 0.0, 1.0,
    ];
}

function matrix_multiply(array $left, array $right): array
{
    $result = array_fill(0, 16, 0.0);
    for ($row = 0; $row < 4; $row++) {
        for ($column = 0; $column < 4; $column++) {
            $value = 0.0;
            for ($index = 0; $index < 4; $index++) {
                $value += (float) $left[$row * 4 + $index] * (float) $right[$index * 4 + $column];
            }
            $result[$row * 4 + $column] = $value;
        }
    }
    return $result;
}

function matrix_transform_point(array $matrix, array $point): array
{
    $x = (float) $point[0];
    $y = (float) $point[1];
    $z = (float) $point[2];
    return [
        $matrix[0] * $x + $matrix[1] * $y + $matrix[2] * $z + $matrix[3],
        $matrix[4] * $x + $matrix[5] * $y + $matrix[6] * $z + $matrix[7],
        $matrix[8] * $x + $matrix[9] * $y + $matrix[10] * $z + $matrix[11],
    ];
}

function matrix_from_3mf_transform(?string $transform, float $translationScale = 1.0): array
{
    if ($transform === null || trim($transform) === '') {
        return matrix_identity();
    }
    $parts = preg_split('/[\s,]+/', trim($transform)) ?: [];
    if (count($parts) !== 12) {
        throw new RuntimeException('A 3MF component contains an invalid transformation matrix.');
    }
    $values = array_map('floatval', $parts);
    // 3MF stores a row-vector 4x3 affine matrix. Convert it to a
    // conventional 4x4 column-vector matrix used by the parser.
    return [
        $values[0], $values[3], $values[6], $values[9] * $translationScale,
        $values[1], $values[4], $values[7], $values[10] * $translationScale,
        $values[2], $values[5], $values[8], $values[11] * $translationScale,
        0.0, 0.0, 0.0, 1.0,
    ];
}

function threemf_unit_scale(string $unit): float
{
    return match (mb_strtolower(trim($unit))) {
        'micron' => 0.001,
        'centimeter' => 10.0,
        'inch' => 25.4,
        'foot' => 304.8,
        'meter' => 1000.0,
        default => 1.0,
    };
}

function threemf_attribute(DOMElement $element, string $localName): ?string
{
    $localName = mb_strtolower($localName);
    foreach ($element->attributes as $attribute) {
        if (mb_strtolower((string) ($attribute->localName ?: $attribute->nodeName)) === $localName) {
            return (string) $attribute->nodeValue;
        }
    }
    return null;
}

function threemf_relationship_id(DOMElement $element): ?string
{
    foreach ($element->attributes as $attribute) {
        $local = mb_strtolower((string) ($attribute->localName ?: $attribute->nodeName));
        $namespace = mb_strtolower((string) ($attribute->namespaceURI ?? ''));
        if (($local === 'id' || $local === 'relationshipid' || $local === 'relid') && str_contains($namespace, 'relationship')) {
            return (string) $attribute->nodeValue;
        }
    }
    return null;
}

function threemf_normalize_entry(string $baseEntry, string $target): string
{
    $target = rawurldecode(str_replace('\\', '/', trim($target)));
    if ($target === '') {
        return $baseEntry;
    }
    $rootRelative = preg_match('~^(3d|metadata|auxiliaries|_rels)/~i', ltrim($target, '/')) === 1;
    $combined = str_starts_with($target, '/') || $rootRelative
        ? ltrim($target, '/')
        : trim(dirname($baseEntry), './') . '/' . $target;
    $parts = [];
    foreach (explode('/', $combined) as $part) {
        if ($part === '' || $part === '.') {
            continue;
        }
        if ($part === '..') {
            array_pop($parts);
            continue;
        }
        $parts[] = $part;
    }
    return implode('/', $parts);
}

function threemf_zip_entry_map(ZipArchive $zip): array
{
    $entries = [];
    for ($index = 0; $index < $zip->numFiles; $index++) {
        $name = (string) $zip->getNameIndex($index);
        if ($name !== '') {
            $entries[mb_strtolower($name)] = $name;
        }
    }
    return $entries;
}

function threemf_actual_entry(array $entryMap, string $entry): ?string
{
    return $entryMap[mb_strtolower(ltrim($entry, '/'))] ?? null;
}

function threemf_load_xml(ZipArchive $zip, array $entryMap, string $entry): DOMDocument
{
    $actual = threemf_actual_entry($entryMap, $entry);
    if ($actual === null) {
        throw new RuntimeException("A referenced 3MF resource is missing: {$entry}");
    }
    $metadata = $zip->statName($actual);
    $maximumXmlBytes = 64 * 1024 * 1024;
    if (is_array($metadata) && (int) ($metadata['size'] ?? 0) > $maximumXmlBytes) {
        throw new RuntimeException("The 3MF XML resource is too large to preview safely: {$actual}");
    }
    $xmlText = $zip->getFromName($actual, $maximumXmlBytes + 1);
    if (!is_string($xmlText) || $xmlText === '') {
        throw new RuntimeException("Unable to read the 3MF resource: {$actual}");
    }
    if (strlen($xmlText) > $maximumXmlBytes) {
        throw new RuntimeException("The 3MF XML resource is too large to preview safely: {$actual}");
    }
    $document = new DOMDocument();
    libxml_use_internal_errors(true);
    if (!$document->loadXML($xmlText, LIBXML_NONET | LIBXML_COMPACT | LIBXML_NOBLANKS)) {
        throw new RuntimeException("The 3MF XML is invalid: {$actual}");
    }
    return $document;
}

function threemf_relationships_for_entry(ZipArchive $zip, array $entryMap, string $entry): array
{
    $relationshipEntry = trim(dirname($entry), './');
    $relationshipEntry = ($relationshipEntry === '' ? '' : $relationshipEntry . '/') . '_rels/' . basename($entry) . '.rels';
    $actual = threemf_actual_entry($entryMap, $relationshipEntry);
    if ($actual === null) {
        return [];
    }
    $document = threemf_load_xml($zip, $entryMap, $actual);
    $xpath = new DOMXPath($document);
    $relationships = [];
    foreach ($xpath->query('//*[local-name()="Relationship"]') ?: [] as $node) {
        if (!$node instanceof DOMElement) {
            continue;
        }
        $id = $node->getAttribute('Id');
        $target = $node->getAttribute('Target');
        if ($id !== '' && $target !== '') {
            $relationships[$id] = threemf_normalize_entry($entry, $target);
        }
    }
    return $relationships;
}

function threemf_root_model_entry(ZipArchive $zip, array $entryMap): string
{
    $rootRelationships = threemf_actual_entry($entryMap, '_rels/.rels');
    if ($rootRelationships !== null) {
        $document = threemf_load_xml($zip, $entryMap, $rootRelationships);
        $xpath = new DOMXPath($document);
        foreach ($xpath->query('//*[local-name()="Relationship"]') ?: [] as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }
            $type = mb_strtolower($node->getAttribute('Type'));
            $target = $node->getAttribute('Target');
            if ($target !== '' && (str_contains($type, '3dmodel') || str_ends_with(mb_strtolower($target), '.model'))) {
                $candidate = threemf_normalize_entry('_rels/.rels', '/' . ltrim($target, '/'));
                $actual = threemf_actual_entry($entryMap, $candidate);
                if ($actual !== null) {
                    return $actual;
                }
            }
        }
    }
    foreach (['3D/3dmodel.model', '3d/3dmodel.model'] as $candidate) {
        $actual = threemf_actual_entry($entryMap, $candidate);
        if ($actual !== null) {
            return $actual;
        }
    }
    foreach ($entryMap as $entry) {
        if (str_ends_with(mb_strtolower($entry), '.model')) {
            return $entry;
        }
    }
    throw new RuntimeException('The 3MF package does not contain a 3D model resource.');
}

function threemf_resolve_reference(DOMElement $element, array $resource, string $currentEntry): ?string
{
    $path = threemf_attribute($element, 'path');
    if ($path !== null && trim($path) !== '') {
        return threemf_normalize_entry($currentEntry, $path);
    }
    $relationshipId = threemf_relationship_id($element);
    if ($relationshipId !== null && isset($resource['relationships'][$relationshipId])) {
        return (string) $resource['relationships'][$relationshipId];
    }
    return null;
}

function threemf_parse_resource(ZipArchive $zip, array $entryMap, string $entry, array &$cache): array
{
    $actual = threemf_actual_entry($entryMap, $entry);
    if ($actual === null) {
        throw new RuntimeException("A referenced 3MF model resource is missing: {$entry}");
    }
    $cacheKey = mb_strtolower($actual);
    if (isset($cache[$cacheKey])) {
        return $cache[$cacheKey];
    }
    if (count($cache) >= 128) {
        throw new RuntimeException('The 3MF package contains too many linked model resources to preview safely.');
    }

    $document = threemf_load_xml($zip, $entryMap, $actual);
    $xpath = new DOMXPath($document);
    $modelNode = $xpath->query('/*[local-name()="model"]')->item(0);
    if (!$modelNode instanceof DOMElement) {
        throw new RuntimeException("The 3MF model root is missing: {$actual}");
    }
    $unitScale = threemf_unit_scale($modelNode->getAttribute('unit') ?: 'millimeter');
    $resource = [
        'entry' => $actual,
        'unit_scale' => $unitScale,
        'relationships' => threemf_relationships_for_entry($zip, $entryMap, $actual),
        'objects' => [],
        'build' => [],
    ];

    foreach ($xpath->query('/*[local-name()="model"]/*[local-name()="resources"]/*[local-name()="object"]') ?: [] as $objectNode) {
        if (!$objectNode instanceof DOMElement) {
            continue;
        }
        $objectId = (int) (threemf_attribute($objectNode, 'id') ?? 0);
        if ($objectId <= 0) {
            continue;
        }
        $object = [
            'id' => $objectId,
            'external_path' => threemf_resolve_reference($objectNode, $resource, $actual),
            'vertices' => [],
            'faces' => [],
            'components' => [],
        ];
        $meshNode = $xpath->query('./*[local-name()="mesh"]', $objectNode)->item(0);
        if ($meshNode instanceof DOMElement) {
            foreach ($xpath->query('./*[local-name()="vertices"]/*[local-name()="vertex"]', $meshNode) ?: [] as $vertexNode) {
                if (!$vertexNode instanceof DOMElement) {
                    continue;
                }
                $object['vertices'][] = [
                    (float) (threemf_attribute($vertexNode, 'x') ?? 0.0) * $unitScale,
                    (float) (threemf_attribute($vertexNode, 'y') ?? 0.0) * $unitScale,
                    (float) (threemf_attribute($vertexNode, 'z') ?? 0.0) * $unitScale,
                ];
            }
            foreach ($xpath->query('./*[local-name()="triangles"]/*[local-name()="triangle"]', $meshNode) ?: [] as $triangleNode) {
                if (!$triangleNode instanceof DOMElement) {
                    continue;
                }
                $object['faces'][] = [
                    (int) (threemf_attribute($triangleNode, 'v1') ?? -1),
                    (int) (threemf_attribute($triangleNode, 'v2') ?? -1),
                    (int) (threemf_attribute($triangleNode, 'v3') ?? -1),
                ];
            }
        }
        foreach ($xpath->query('./*[local-name()="components"]/*[local-name()="component"]', $objectNode) ?: [] as $componentNode) {
            if (!$componentNode instanceof DOMElement) {
                continue;
            }
            $componentObjectId = (int) (threemf_attribute($componentNode, 'objectid') ?? 0);
            if ($componentObjectId <= 0) {
                continue;
            }
            $object['components'][] = [
                'object_id' => $componentObjectId,
                'path' => threemf_resolve_reference($componentNode, $resource, $actual),
                'transform' => matrix_from_3mf_transform(threemf_attribute($componentNode, 'transform'), $unitScale),
            ];
        }
        $resource['objects'][$objectId] = $object;
    }

    foreach ($xpath->query('/*[local-name()="model"]/*[local-name()="build"]/*[local-name()="item"]') ?: [] as $itemNode) {
        if (!$itemNode instanceof DOMElement) {
            continue;
        }
        $objectId = (int) (threemf_attribute($itemNode, 'objectid') ?? 0);
        if ($objectId <= 0) {
            continue;
        }
        $resource['build'][] = [
            'object_id' => $objectId,
            'path' => threemf_resolve_reference($itemNode, $resource, $actual),
            'transform' => matrix_from_3mf_transform(threemf_attribute($itemNode, 'transform'), $unitScale),
        ];
    }

    $cache[$cacheKey] = $resource;
    return $resource;
}

function threemf_lookup_object(array $resource, int $objectId): array
{
    if (isset($resource['objects'][$objectId])) {
        return $resource['objects'][$objectId];
    }
    if (count($resource['objects']) === 1) {
        return reset($resource['objects']);
    }
    throw new RuntimeException("A 3MF object reference could not be resolved: {$objectId}");
}

function threemf_count_object_triangles(
    ZipArchive $zip,
    array $entryMap,
    string $entry,
    int $objectId,
    array &$cache,
    array &$stack,
    int $depth = 0
): int {
    if ($depth > 64) {
        throw new RuntimeException('The 3MF component hierarchy is too deeply nested.');
    }
    $key = mb_strtolower($entry) . '#' . $objectId;
    if (isset($stack[$key])) {
        throw new RuntimeException('The 3MF component hierarchy contains a cycle.');
    }
    $stack[$key] = true;
    try {
        $resource = threemf_parse_resource($zip, $entryMap, $entry, $cache);
        $object = threemf_lookup_object($resource, $objectId);
        $count = count($object['faces']);
        if ($object['external_path'] !== null && $object['faces'] === [] && $object['components'] === []) {
            $external = threemf_parse_resource($zip, $entryMap, (string) $object['external_path'], $cache);
            $externalObject = isset($external['objects'][$objectId]) ? $objectId : (int) array_key_first($external['objects']);
            $count += threemf_count_object_triangles($zip, $entryMap, (string) $object['external_path'], $externalObject, $cache, $stack, $depth + 1);
        }
        foreach ($object['components'] as $component) {
            $componentEntry = (string) ($component['path'] ?: $entry);
            $count += threemf_count_object_triangles($zip, $entryMap, $componentEntry, (int) $component['object_id'], $cache, $stack, $depth + 1);
        }
        return $count;
    } finally {
        unset($stack[$key]);
    }
}

function threemf_emit_object_triangles(
    ZipArchive $zip,
    array $entryMap,
    string $entry,
    int $objectId,
    array $matrix,
    int $step,
    int $maxTriangles,
    array &$cache,
    array &$state,
    array &$stack,
    int $depth = 0
): void {
    if ($depth > 64 || count($state['triangles']) >= $maxTriangles) {
        return;
    }
    $key = mb_strtolower($entry) . '#' . $objectId;
    if (isset($stack[$key])) {
        throw new RuntimeException('The 3MF component hierarchy contains a cycle.');
    }
    $stack[$key] = true;
    try {
        $resource = threemf_parse_resource($zip, $entryMap, $entry, $cache);
        $object = threemf_lookup_object($resource, $objectId);
        if ($object['faces'] !== []) {
            $state['part_count']++;
            foreach ($object['faces'] as $face) {
                $sourceIndex = $state['source_index']++;
                if (($sourceIndex % $step) !== 0 || count($state['triangles']) >= $maxTriangles) {
                    continue;
                }
                if (!isset($object['vertices'][$face[0]], $object['vertices'][$face[1]], $object['vertices'][$face[2]])) {
                    continue;
                }
                $state['triangles'][] = mesh_triangle(
                    matrix_transform_point($matrix, $object['vertices'][$face[0]]),
                    matrix_transform_point($matrix, $object['vertices'][$face[1]]),
                    matrix_transform_point($matrix, $object['vertices'][$face[2]])
                );
            }
        }
        if ($object['external_path'] !== null && $object['faces'] === [] && $object['components'] === []) {
            $externalEntry = (string) $object['external_path'];
            $external = threemf_parse_resource($zip, $entryMap, $externalEntry, $cache);
            $externalObject = isset($external['objects'][$objectId]) ? $objectId : (int) array_key_first($external['objects']);
            threemf_emit_object_triangles($zip, $entryMap, $externalEntry, $externalObject, $matrix, $step, $maxTriangles, $cache, $state, $stack, $depth + 1);
        }
        foreach ($object['components'] as $component) {
            $componentEntry = (string) ($component['path'] ?: $entry);
            $componentMatrix = matrix_multiply($matrix, $component['transform']);
            threemf_emit_object_triangles(
                $zip,
                $entryMap,
                $componentEntry,
                (int) $component['object_id'],
                $componentMatrix,
                $step,
                $maxTriangles,
                $cache,
                $state,
                $stack,
                $depth + 1
            );
        }
    } finally {
        unset($stack[$key]);
    }
}


/**
 * Convert PrintPilot's internal row-major affine matrix into the column-major
 * layout expected by WebGL/JavaScript matrices.
 */
function matrix_to_webgl_columns(array $matrix): array
{
    return [
        (float) $matrix[0], (float) $matrix[4], (float) $matrix[8], (float) $matrix[12],
        (float) $matrix[1], (float) $matrix[5], (float) $matrix[9], (float) $matrix[13],
        (float) $matrix[2], (float) $matrix[6], (float) $matrix[10], (float) $matrix[14],
        (float) $matrix[3], (float) $matrix[7], (float) $matrix[11], (float) $matrix[15],
    ];
}

function threemf_compact_vertex(array $vertices, int $index): ?array
{
    $offset = $index * 3;
    if ($index < 0 || !isset($vertices[$offset], $vertices[$offset + 1], $vertices[$offset + 2])) return null;
    return [(float) $vertices[$offset], (float) $vertices[$offset + 1], (float) $vertices[$offset + 2]];
}

/**
 * Stream one external 3MF mesh with XMLReader. This avoids DOM + nested PHP
 * arrays for hundreds of thousands of triangles. Geometry is packed directly
 * into the same interleaved position/normal layout used by the browser.
 */
function threemf_read_compact_external_mesh(
    ZipArchive $zip,
    array $entryMap,
    string $entry,
    int $objectId,
    int $maxBaseTriangles = 500000
): ?array {
    if (!class_exists('XMLReader') || !method_exists($zip, 'getStream')) return null;
    $actual = threemf_actual_entry($entryMap, $entry);
    if ($actual === null) return null;
    $source = $zip->getStream($actual);
    if (!is_resource($source)) return null;
    $temporary = tempnam(sys_get_temp_dir(), 'printpilot-3mf-xml-');
    if ($temporary === false) { fclose($source); return null; }
    $target = fopen($temporary, 'wb');
    if (!is_resource($target)) { fclose($source); @unlink($temporary); return null; }
    stream_copy_to_stream($source, $target);
    fclose($source); fclose($target);

    $reader = new XMLReader();
    if (!$reader->open($temporary, null, LIBXML_NONET | LIBXML_COMPACT)) { @unlink($temporary); return null; }
    $vertices = [];
    $geometry = '';
    $triangleCount = 0;
    $unitScale = 1.0;
    $insideObject = false;
    $objectDepth = -1;
    $foundObject = false;
    $mins = [INF, INF, INF];
    $maxs = [-INF, -INF, -INF];
    try {
        while ($reader->read()) {
            if ($reader->nodeType === XMLReader::ELEMENT) {
                $local = strtolower($reader->localName);
                if ($local === 'model') {
                    $unit = $reader->getAttribute('unit');
                    if (is_string($unit) && $unit !== '') $unitScale = threemf_unit_scale($unit);
                    continue;
                }
                if ($local === 'object') {
                    $id = (int) ($reader->getAttribute('id') ?: 0);
                    if ($id === $objectId) {
                        $insideObject = true;
                        $objectDepth = $reader->depth;
                        $foundObject = true;
                    }
                    continue;
                }
                if (!$insideObject) continue;
                if ($local === 'vertex') {
                    $x = (float) ($reader->getAttribute('x') ?: 0.0) * $unitScale;
                    $y = (float) ($reader->getAttribute('y') ?: 0.0) * $unitScale;
                    $z = (float) ($reader->getAttribute('z') ?: 0.0) * $unitScale;
                    if (!is_finite($x) || !is_finite($y) || !is_finite($z)) return null;
                    $vertices[] = $x; $vertices[] = $y; $vertices[] = $z;
                    $mins[0] = min($mins[0], $x); $mins[1] = min($mins[1], $y); $mins[2] = min($mins[2], $z);
                    $maxs[0] = max($maxs[0], $x); $maxs[1] = max($maxs[1], $y); $maxs[2] = max($maxs[2], $z);
                    continue;
                }
                if ($local === 'triangle') {
                    $v1 = $reader->getAttribute('v1');
                    $v2 = $reader->getAttribute('v2');
                    $v3 = $reader->getAttribute('v3');
                    // XMLReader returns vertex indices as strings. The string
                    // "0" is falsey in PHP, so never use ?: when reading an
                    // index or valid references to the first vertex disappear.
                    if ($v1 === null || $v2 === null || $v3 === null) continue;
                    $a = threemf_compact_vertex($vertices, (int) $v1);
                    $b = threemf_compact_vertex($vertices, (int) $v2);
                    $c = threemf_compact_vertex($vertices, (int) $v3);
                    if ($a === null || $b === null || $c === null) continue;
                    if ($triangleCount >= $maxBaseTriangles) return null;
                    $normal = vector_normalize(vector_cross(vector_subtract($b, $a), vector_subtract($c, $a)));
                    foreach ([$a, $b, $c] as $vertex) {
                        $geometry .= pack('g6', $vertex[0], $vertex[1], $vertex[2], $normal[0], $normal[1], $normal[2]);
                    }
                    $triangleCount++;
                }
            } elseif ($reader->nodeType === XMLReader::END_ELEMENT && $insideObject && strtolower($reader->localName) === 'object' && $reader->depth === $objectDepth) {
                $insideObject = false;
                break;
            }
        }
    } finally {
        $reader->close();
        @unlink($temporary);
    }
    if (!$foundObject || $triangleCount <= 0 || $geometry === '' || !is_finite($mins[0])) return null;
    return [
        'geometry' => $geometry,
        'vertex_count' => $triangleCount * 3,
        'triangle_count' => $triangleCount,
        'bounds' => ['min' => $mins, 'max' => $maxs],
        'entry' => $actual,
        'object_id' => $objectId,
    ];
}

function threemf_xmlreader_attribute_local(XMLReader $reader, string $localName): ?string
{
    $wanted = strtolower($localName);
    if (!$reader->hasAttributes || !$reader->moveToFirstAttribute()) return null;
    $value = null;
    do {
        if (strtolower($reader->localName ?: $reader->name) === $wanted) {
            $value = $reader->value;
            break;
        }
    } while ($reader->moveToNextAttribute());
    $reader->moveToElement();
    return $value;
}

function threemf_fast_root_entry(array $entryMap): ?string
{
    foreach (['3d/3dmodel.model', '3dmodel.model'] as $key) {
        if (isset($entryMap[$key])) return $entryMap[$key];
    }
    foreach ($entryMap as $lower => $entry) {
        if (str_ends_with($lower, '.model') && !str_contains($lower, '/objects/')) return $entry;
    }
    return null;
}

/**
 * Read only the small root 3MF scene graph with XMLReader. This path is used
 * before the generic DOM parser so large Bambu plates can be identified as
 * repeated instances without building large XML/PHP trees in memory.
 */
function threemf_streaming_instanced_scene(string $path, int $maxExpandedTriangles = 2000000, int $maxBaseTriangles = 500000): ?array
{
    if (!class_exists('ZipArchive') || !class_exists('XMLReader')) return null;
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) return null;
    try {
        $entryMap = threemf_zip_entry_map($zip);
        $rootEntry = threemf_fast_root_entry($entryMap);
        if ($rootEntry === null) return null;
        $source = $zip->getStream($rootEntry);
        if (!is_resource($source)) return null;
        $temporary = tempnam(sys_get_temp_dir(), 'printpilot-3mf-root-');
        if ($temporary === false) { fclose($source); return null; }
        $target = fopen($temporary, 'wb');
        if (!is_resource($target)) { fclose($source); @unlink($temporary); return null; }
        stream_copy_to_stream($source, $target); fclose($source); fclose($target);
        $reader = new XMLReader();
        if (!$reader->open($temporary, null, LIBXML_NONET | LIBXML_COMPACT)) { @unlink($temporary); return null; }
        $unitScale = 1.0;
        $objects = [];
        $build = [];
        $currentObject = null;
        $objectDepth = -1;
        try {
            while ($reader->read()) {
                if ($reader->nodeType === XMLReader::ELEMENT) {
                    $local = strtolower($reader->localName);
                    if ($local === 'model') {
                        $unit = $reader->getAttribute('unit');
                        if (is_string($unit) && $unit !== '') $unitScale = threemf_unit_scale($unit);
                    } elseif ($local === 'object') {
                        $id = (int) (threemf_xmlreader_attribute_local($reader, 'id') ?? 0);
                        if ($id > 0) {
                            $currentObject = $id; $objectDepth = $reader->depth;
                            $objects[$id] = ['components' => [], 'has_mesh' => false];
                        }
                    } elseif ($currentObject !== null && $local === 'mesh') {
                        $objects[$currentObject]['has_mesh'] = true;
                    } elseif ($currentObject !== null && $local === 'component') {
                        $objectId = (int) (threemf_xmlreader_attribute_local($reader, 'objectid') ?? 0);
                        $targetPath = threemf_xmlreader_attribute_local($reader, 'path');
                        if ($objectId > 0 && is_string($targetPath) && trim($targetPath) !== '') {
                            $objects[$currentObject]['components'][] = [
                                'object_id' => $objectId,
                                'path' => threemf_normalize_entry($rootEntry, $targetPath),
                                'transform' => matrix_from_3mf_transform(threemf_xmlreader_attribute_local($reader, 'transform'), $unitScale),
                            ];
                        }
                    } elseif ($local === 'item') {
                        $objectId = (int) (threemf_xmlreader_attribute_local($reader, 'objectid') ?? 0);
                        if ($objectId > 0) {
                            $build[] = [
                                'object_id' => $objectId,
                                'transform' => matrix_from_3mf_transform(threemf_xmlreader_attribute_local($reader, 'transform'), $unitScale),
                            ];
                        }
                    }
                } elseif ($reader->nodeType === XMLReader::END_ELEMENT && $currentObject !== null && strtolower($reader->localName) === 'object' && $reader->depth === $objectDepth) {
                    $currentObject = null; $objectDepth = -1;
                }
            }
        } finally {
            $reader->close(); @unlink($temporary);
        }
        if ($build === []) return null;
        $leaves = [];
        foreach ($build as $instance) {
            $wrapper = $objects[$instance['object_id']] ?? null;
            if (!is_array($wrapper) || !empty($wrapper['has_mesh']) || count($wrapper['components']) !== 1) return null;
            $component = $wrapper['components'][0];
            $leaves[] = [
                'entry' => $component['path'],
                'object_id' => $component['object_id'],
                'transform' => matrix_multiply($instance['transform'], $component['transform']),
            ];
        }
        $first = $leaves[0];
        foreach ($leaves as $leaf) {
            if (strtolower($leaf['entry']) !== strtolower($first['entry']) || $leaf['object_id'] !== $first['object_id']) return null;
        }
        $base = threemf_read_compact_external_mesh($zip, $entryMap, $first['entry'], $first['object_id'], $maxBaseTriangles);
        if ($base === null) return null;
        $expandedTriangles = $base['triangle_count'] * count($leaves);
        if ($expandedTriangles > $maxExpandedTriangles) {
            throw new RuntimeException('This 3MF build expands to ' . number_format($expandedTriangles) . ' triangles, above the instanced viewer limit of ' . number_format($maxExpandedTriangles) . '.');
        }
        $mins = [INF, INF, INF]; $maxs = [-INF, -INF, -INF];
        $bmin = $base['bounds']['min']; $bmax = $base['bounds']['max'];
        $corners = [];
        foreach ([$bmin[0], $bmax[0]] as $x) foreach ([$bmin[1], $bmax[1]] as $y) foreach ([$bmin[2], $bmax[2]] as $z) $corners[] = [$x, $y, $z];
        foreach ($leaves as $leaf) {
            foreach ($corners as $corner) {
                $point = matrix_transform_point($leaf['transform'], $corner);
                for ($axis = 0; $axis < 3; $axis++) { $mins[$axis] = min($mins[$axis], $point[$axis]); $maxs[$axis] = max($maxs[$axis], $point[$axis]); }
            }
        }
        return [
            'geometry' => $base['geometry'],
            'vertex_count' => $base['vertex_count'],
            'base_triangle_count' => $base['triangle_count'],
            'expanded_triangle_count' => $expandedTriangles,
            'instances' => array_map(static fn(array $leaf): array => matrix_to_webgl_columns($leaf['transform']), $leaves),
            'bounds' => ['min' => $mins, 'max' => $maxs],
        ];
    } finally {
        $zip->close();
    }
}

/**
 * Resolve a common Bambu/Prusa pattern where build items point to lightweight
 * root component wrappers and every wrapper references the same external mesh.
 * Returning one base mesh + many transforms lets WebGL instance the plate.
 */
function threemf_instanced_scene(string $path, int $maxExpandedTriangles = 2000000, int $maxBaseTriangles = 500000): ?array
{
    $streamed = threemf_streaming_instanced_scene($path, $maxExpandedTriangles, $maxBaseTriangles);
    if (is_array($streamed)) return $streamed;
    if (!class_exists('ZipArchive') || !class_exists('DOMDocument') || !class_exists('XMLReader')) return null;
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) return null;
    try {
        $entryMap = threemf_zip_entry_map($zip);
        $rootEntry = threemf_root_model_entry($zip, $entryMap);
        $cache = [];
        $root = threemf_parse_resource($zip, $entryMap, $rootEntry, $cache);
        $build = $root['build'];
        if ($build === []) return null;
        $leaves = [];
        foreach ($build as $instance) {
            $object = threemf_lookup_object($root, (int) $instance['object_id']);
            if ($object['faces'] !== [] || count($object['components']) !== 1) return null;
            $component = $object['components'][0];
            $leafEntry = (string) ($component['path'] ?: $rootEntry);
            if ($leafEntry === $rootEntry) return null;
            $leaves[] = [
                'entry' => $leafEntry,
                'object_id' => (int) $component['object_id'],
                'transform' => matrix_multiply($instance['transform'], $component['transform']),
            ];
        }
        if ($leaves === []) return null;
        $first = $leaves[0];
        foreach ($leaves as $leaf) {
            if (mb_strtolower($leaf['entry']) !== mb_strtolower($first['entry']) || $leaf['object_id'] !== $first['object_id']) return null;
        }
        $base = threemf_read_compact_external_mesh($zip, $entryMap, $first['entry'], $first['object_id'], $maxBaseTriangles);
        if ($base === null) return null;
        $expandedTriangles = $base['triangle_count'] * count($leaves);
        if ($expandedTriangles > $maxExpandedTriangles) {
            throw new RuntimeException('This 3MF build expands to ' . number_format($expandedTriangles) . ' triangles, above the instanced viewer limit of ' . number_format($maxExpandedTriangles) . '.');
        }
        $mins = [INF, INF, INF]; $maxs = [-INF, -INF, -INF];
        $bmin = $base['bounds']['min']; $bmax = $base['bounds']['max'];
        $corners = [];
        foreach ([$bmin[0], $bmax[0]] as $x) foreach ([$bmin[1], $bmax[1]] as $y) foreach ([$bmin[2], $bmax[2]] as $z) $corners[] = [$x, $y, $z];
        foreach ($leaves as $leaf) {
            foreach ($corners as $corner) {
                $point = matrix_transform_point($leaf['transform'], $corner);
                for ($axis = 0; $axis < 3; $axis++) { $mins[$axis] = min($mins[$axis], $point[$axis]); $maxs[$axis] = max($maxs[$axis], $point[$axis]); }
            }
        }
        return [
            'geometry' => $base['geometry'],
            'vertex_count' => $base['vertex_count'],
            'base_triangle_count' => $base['triangle_count'],
            'expanded_triangle_count' => $expandedTriangles,
            'instances' => array_map(static fn(array $leaf): array => matrix_to_webgl_columns($leaf['transform']), $leaves),
            'bounds' => ['min' => $mins, 'max' => $maxs],
        ];
    } finally {
        $zip->close();
    }
}

function load_3mf_mesh(string $path, int $maxTriangles): array
{
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('The PHP ZIP extension is required to read 3MF files.');
    }
    if (!class_exists('DOMDocument')) {
        throw new RuntimeException('The PHP XML extension is required to read 3MF files.');
    }
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) {
        throw new RuntimeException('Unable to open the 3MF package.');
    }
    try {
        $entryMap = threemf_zip_entry_map($zip);
        $rootEntry = threemf_root_model_entry($zip, $entryMap);
        $cache = [];
        $root = threemf_parse_resource($zip, $entryMap, $rootEntry, $cache);
        $instances = $root['build'];
        if ($instances === []) {
            foreach (array_keys($root['objects']) as $objectId) {
                $instances[] = ['object_id' => (int) $objectId, 'path' => null, 'transform' => matrix_identity()];
            }
        }
        $uniqueInstances = [];
        foreach ($instances as $instance) {
            $instanceKey = mb_strtolower((string) ($instance['path'] ?: $rootEntry)) . '#'
                . (int) $instance['object_id'] . '#'
                . implode(',', array_map(static fn($value): string => sprintf('%.9F', (float) $value), $instance['transform']));
            $uniqueInstances[$instanceKey] = $instance;
        }
        $instances = array_values($uniqueInstances);
        $sourceCount = 0;
        foreach ($instances as $instance) {
            $stack = [];
            $sourceCount += threemf_count_object_triangles(
                $zip,
                $entryMap,
                (string) ($instance['path'] ?: $rootEntry),
                (int) $instance['object_id'],
                $cache,
                $stack
            );
        }
        if ($sourceCount <= 0) {
            throw new RuntimeException('No renderable triangles were found in the 3MF component assembly.');
        }
        $step = max(1, (int) ceil($sourceCount / $maxTriangles));
        $state = ['source_index' => 0, 'part_count' => 0, 'triangles' => []];
        foreach ($instances as $instance) {
            $stack = [];
            threemf_emit_object_triangles(
                $zip,
                $entryMap,
                (string) ($instance['path'] ?: $rootEntry),
                (int) $instance['object_id'],
                $instance['transform'],
                $step,
                $maxTriangles,
                $cache,
                $state,
                $stack
            );
        }
        $mesh = finalize_mesh($state['triangles'], $sourceCount, $step > 1 || count($state['triangles']) < $sourceCount);
        $mesh['format'] = '3mf';
        $mesh['multipart'] = $state['part_count'] > 1 || count($cache) > 1 || count($instances) > 1;
        $mesh['part_count'] = $state['part_count'];
        $mesh['resource_count'] = count($cache);
        $mesh['build_item_count'] = count($instances);
        return $mesh;
    } finally {
        $zip->close();
    }
}

function extract_3mf_embedded_thumbnail(string $path, string $destination): ?array
{
    if (!class_exists('ZipArchive') || !extension_loaded('gd')) {
        return null;
    }
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) {
        return null;
    }
    try {
        $candidates = [];
        $preferred = [
            'auxiliaries/.thumbnails/thumbnail_3mf.png' => 1000,
            'metadata/thumbnail.png' => 950,
            '3d/thumbnail.png' => 900,
            'thumbnail.png' => 850,
        ];
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $name = (string) $zip->getNameIndex($index);
            $lower = mb_strtolower($name);
            $extension = mb_strtolower(pathinfo($lower, PATHINFO_EXTENSION));
            if (!in_array($extension, ['png', 'jpg', 'jpeg', 'webp'], true)) {
                continue;
            }
            $score = $preferred[$lower] ?? 0;
            if (str_contains($lower, 'thumbnail_3mf')) $score += 500;
            elseif (str_contains($lower, 'thumbnail')) $score += 300;
            elseif (str_contains($lower, 'plate_no_light')) $score += 150;
            elseif (str_contains($lower, 'plate_')) $score += 100;
            if ($score <= 0) {
                continue;
            }
            $stat = $zip->statIndex($index);
            $size = is_array($stat) ? (int) ($stat['size'] ?? 0) : 0;
            if ($size <= 0 || $size > 25 * 1024 * 1024) {
                continue;
            }
            $candidates[] = ['name' => $name, 'score' => $score, 'size' => $size];
        }
        usort($candidates, static fn(array $a, array $b): int => ($b['score'] <=> $a['score']) ?: ($b['size'] <=> $a['size']));
        foreach ($candidates as $candidate) {
            $data = $zip->getFromName((string) $candidate['name']);
            if (!is_string($data) || $data === '') {
                continue;
            }
            $image = @imagecreatefromstring($data);
            if ($image === false) {
                continue;
            }
            $directory = dirname($destination);
            if (!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) {
                imagedestroy($image);
                return null;
            }
            imagealphablending($image, false);
            imagesavealpha($image, true);
            $temporary = $destination . '.tmp.' . getmypid();
            if (!imagepng($image, $temporary, 6)) {
                imagedestroy($image);
                @unlink($temporary);
                continue;
            }
            $width = imagesx($image);
            $height = imagesy($image);
            imagedestroy($image);
            chmod($temporary, 0660);
            rename($temporary, $destination);
            return ['entry' => (string) $candidate['name'], 'width' => $width, 'height' => $height];
        }
        return null;
    } finally {
        $zip->close();
    }
}

function load_ply_mesh(string $path, int $maxTriangles): array
{
    $handle = fopen($path, 'rb');
    if ($handle === false) {
        throw new RuntimeException('Unable to open the PLY file.');
    }
    $format = '';
    $vertexCount = 0;
    $faceCount = 0;
    while (($line = fgets($handle)) !== false) {
        $trimmed = trim($line);
        if (str_starts_with($trimmed, 'format ')) {
            $format = $trimmed;
        } elseif (preg_match('/^element vertex (\d+)$/', $trimmed, $m)) {
            $vertexCount = (int) $m[1];
        } elseif (preg_match('/^element face (\d+)$/', $trimmed, $m)) {
            $faceCount = (int) $m[1];
        } elseif ($trimmed === 'end_header') {
            break;
        }
    }
    if (!str_contains($format, 'ascii')) {
        fclose($handle);
        throw new RuntimeException('Only ASCII PLY files are supported in this release.');
    }
    $vertices = [];
    for ($i = 0; $i < $vertexCount; $i++) {
        $line = fgets($handle);
        if ($line === false) {
            break;
        }
        $parts = preg_split('/\s+/', trim($line));
        if (count($parts) >= 3) {
            $vertices[] = [(float) $parts[0], (float) $parts[1], (float) $parts[2]];
        }
    }
    $faces = [];
    for ($i = 0; $i < $faceCount; $i++) {
        $line = fgets($handle);
        if ($line === false) {
            break;
        }
        $parts = preg_split('/\s+/', trim($line));
        $count = (int) ($parts[0] ?? 0);
        if ($count < 3 || count($parts) < $count + 1) {
            continue;
        }
        $indices = array_map('intval', array_slice($parts, 1, $count));
        for ($j = 1; $j < count($indices) - 1; $j++) {
            $faces[] = [$indices[0], $indices[$j], $indices[$j + 1]];
        }
    }
    fclose($handle);
    $sourceCount = count($faces);
    $step = max(1, (int) ceil(max(1, $sourceCount) / $maxTriangles));
    $triangles = [];
    foreach ($faces as $index => $face) {
        if (($index % $step) !== 0 || !isset($vertices[$face[0]], $vertices[$face[1]], $vertices[$face[2]])) {
            continue;
        }
        $triangles[] = mesh_triangle($vertices[$face[0]], $vertices[$face[1]], $vertices[$face[2]]);
        if (count($triangles) >= $maxTriangles) {
            break;
        }
    }
    return finalize_mesh($triangles, $sourceCount, $step > 1);
}

function rasterize_preview_triangle($image, array &$depthBuffer, int $width, int $height, array $points, int $color): void
{
    [[$ax, $ay, $az], [$bx, $by, $bz], [$cx, $cy, $cz]] = $points;
    $denom = ($by - $cy) * ($ax - $cx) + ($cx - $bx) * ($ay - $cy);
    if (abs($denom) < 1.0e-10) return;
    $minX = max(0, (int) floor(min($ax, $bx, $cx)));
    $maxX = min($width - 1, (int) ceil(max($ax, $bx, $cx)));
    $minY = max(0, (int) floor(min($ay, $by, $cy)));
    $maxY = min($height - 1, (int) ceil(max($ay, $by, $cy)));
    for ($y = $minY; $y <= $maxY; $y++) {
        for ($x = $minX; $x <= $maxX; $x++) {
            $px = $x + 0.5; $py = $y + 0.5;
            $u = (($by - $cy) * ($px - $cx) + ($cx - $bx) * ($py - $cy)) / $denom;
            $v = (($cy - $ay) * ($px - $cx) + ($ax - $cx) * ($py - $cy)) / $denom;
            $w = 1.0 - $u - $v;
            if (min($u, $v, $w) < -1.0e-8) continue;
            $depth = $u * $az + $v * $bz + $w * $cz;
            $index = $y * $width + $x;
            if ($depth >= $depthBuffer[$index]) continue;
            $depthBuffer[$index] = $depth;
            imagesetpixel($image, $x, $y, $color);
        }
    }
}

function generate_mesh_preview(int $modelId, bool $force = false): array
{
    $model = db_one(
        "SELECT m.*, l.root_path, pf.id AS uploaded_preview_id FROM models m JOIN libraries l ON l.id = m.library_id LEFT JOIN model_files pf ON pf.id = m.preview_file_id AND pf.missing_at IS NULL WHERE m.id = :id",
        ['id' => $modelId]
    );
    if ($model === null) {
        throw new RuntimeException('Model not found.');
    }
    $file = db_one(
        "SELECT mf.*, l.root_path FROM model_files mf JOIN models m ON m.id = mf.model_id JOIN libraries l ON l.id = m.library_id WHERE mf.model_id = :id AND mf.missing_at IS NULL AND mf.extension IN ('stl','obj','3mf','ply') ORDER BY mf.is_primary DESC, CASE mf.extension WHEN '3mf' THEN 1 WHEN 'stl' THEN 2 WHEN 'obj' THEN 3 ELSE 4 END, mf.size_bytes ASC LIMIT 1",
        ['id' => $modelId]
    );
    if ($file === null) {
        db_execute("UPDATE models SET generated_preview_status = 'unsupported', generated_preview_error = NULL WHERE id = :id", ['id' => $modelId]);
        return ['status' => 'unsupported'];
    }
    $sourceHash = (string) ($file['sha256'] ?? '');
    $previewDir = app_data_dir() . '/previews';
    $previewPath = $previewDir . '/' . $modelId . '.png';
    if (!$force && $sourceHash !== '' && $sourceHash === (string) ($model['generated_preview_source_sha256'] ?? '') && is_readable($previewPath)) {
        return ['status' => 'ready', 'path' => $previewPath];
    }

    // 3MF files commonly include a slicer-authored plate/thumbnail image that
    // represents the complete build much better than reducing the triangle
    // mesh for a small library card. Prefer that image when available.
    if ((string) $file['extension'] === '3mf') {
        $embedded = extract_3mf_embedded_thumbnail(model_file_absolute_path($file), $previewPath);
        if ($embedded !== null) {
            $stats = [
                'triangle_count' => 0,
                'preview_triangles' => 0,
                'decimated' => false,
                'dimensions' => [],
                'source_file_id' => (int) $file['id'],
                'source_filename' => (string) $file['filename'],
                'source_format' => '3mf',
                'preview_source' => 'embedded_thumbnail',
                'embedded_thumbnail_entry' => (string) $embedded['entry'],
                'embedded_thumbnail_dimensions' => [(int) $embedded['width'], (int) $embedded['height']],
            ];
            db_execute(
                "UPDATE models SET generated_preview_status = 'ready', generated_preview_error = NULL, generated_preview_source_sha256 = NULLIF(:hash, ''), generated_preview_updated_at = NOW(), geometry_stats = CAST(:stats AS jsonb) WHERE id = :id",
                ['hash' => $sourceHash, 'stats' => json_encode($stats, JSON_UNESCAPED_SLASHES), 'id' => $modelId]
            );
            return ['status' => 'embedded_thumbnail', 'path' => $previewPath, 'stats' => $stats];
        }
    }

    db_execute("UPDATE models SET generated_preview_status = 'generating', generated_preview_error = NULL WHERE id = :id", ['id' => $modelId]);
    try {
        $mesh = load_mesh(model_file_absolute_path($file), (string) $file['extension'], 250000);
        if (!extension_loaded('gd')) {
            throw new RuntimeException('The PHP GD extension is required for generated previews.');
        }
        if (!is_dir($previewDir) && !mkdir($previewDir, 0770, true) && !is_dir($previewDir)) {
            throw new RuntimeException('Unable to create the preview cache directory.');
        }
        $width = 720;
        $height = 540;
        $image = imagecreatetruecolor($width, $height);
        if ($image === false) {
            throw new RuntimeException('Unable to allocate preview image.');
        }
        imageantialias($image, true);
        $background = imagecolorallocate($image, 244, 245, 250);
        $grid = imagecolorallocate($image, 224, 227, 237);
        imagefill($image, 0, 0, $background);
        for ($x = 0; $x < $width; $x += 48) {
            imageline($image, $x, 0, $x, $height, $grid);
        }
        for ($y = 0; $y < $height; $y += 48) {
            imageline($image, 0, $y, $width, $y, $grid);
        }

        $min = $mesh['bounds']['min'];
        $max = $mesh['bounds']['max'];
        $center = [($min[0] + $max[0]) / 2, ($min[1] + $max[1]) / 2, ($min[2] + $max[2]) / 2];
        $angleZ = deg2rad(42);
        $angleX = deg2rad(58);
        $cosZ = cos($angleZ); $sinZ = sin($angleZ);
        $cosX = cos($angleX); $sinX = sin($angleX);
        $screenMin = [INF, INF];
        $screenMax = [-INF, -INF];
        $project = static function (array $triangle) use ($center, $cosZ, $sinZ, $cosX, $sinX): array {
            $points = [];
            $depth = 0.0;
            for ($offset = 0; $offset < 9; $offset += 3) {
                $x = (float) $triangle[$offset] - $center[0];
                $y = (float) $triangle[$offset + 1] - $center[1];
                $z = (float) $triangle[$offset + 2] - $center[2];
                $rx = $x * $cosZ - $y * $sinZ;
                $ry = $x * $sinZ + $y * $cosZ;
                $rz = $z;
                $py = $ry * $cosX - $rz * $sinX;
                $pz = $ry * $sinX + $rz * $cosX;
                $points[] = [$rx, -$pz, $py];
                $depth += $py;
            }
            $normal = [(float) $triangle[9], (float) $triangle[10], (float) $triangle[11]];
            $nx = $normal[0] * $cosZ - $normal[1] * $sinZ;
            $ny = $normal[0] * $sinZ + $normal[1] * $cosZ;
            $nz = $normal[2];
            $npy = $ny * $cosX - $nz * $sinX;
            $npz = $ny * $sinX + $nz * $cosX;
            $shade = max(0.18, min(1.0, 0.35 + 0.65 * (($nx * -0.3) + ($npy * -0.4) + ($npz * 0.85))));
            return ['points' => $points, 'shade' => $shade];
        };
        foreach ($mesh['triangles'] as $triangle) {
            foreach ($project($triangle)['points'] as [$x, $y]) {
                $screenMin[0] = min($screenMin[0], $x); $screenMax[0] = max($screenMax[0], $x);
                $screenMin[1] = min($screenMin[1], $y); $screenMax[1] = max($screenMax[1], $y);
            }
        }
        $spanX = max(0.00001, $screenMax[0] - $screenMin[0]);
        $spanY = max(0.00001, $screenMax[1] - $screenMin[1]);
        $scale = min(($width - 90) / $spanX, ($height - 90) / $spanY);
        $offsetX = ($width - ($spanX * $scale)) / 2 - ($screenMin[0] * $scale);
        $offsetY = ($height - ($spanY * $scale)) / 2 - ($screenMin[1] * $scale);
        // A per-pixel depth buffer avoids showing rear faces through the front.
        // Do not draw triangle outlines: tessellation edges are not physical edges.
        $depthBuffer = array_fill(0, $width * $height, INF);
        foreach ($mesh['triangles'] as $facet) {
            $triangle = $project($facet);
            $shade = (float) $triangle['shade'];
            $color = ((int) round(88 + 72 * $shade) << 16)
                | ((int) round(82 + 68 * $shade) << 8)
                | (int) round(178 + 60 * $shade);
            $points = [];
            foreach ($triangle['points'] as [$x, $y, $z]) {
                $points[] = [$x * $scale + $offsetX, $y * $scale + $offsetY, $z];
            }
            rasterize_preview_triangle($image, $depthBuffer, $width, $height, $points, $color);
        }
        unset($depthBuffer);
        $temporary = $previewPath . '.tmp.' . getmypid();
        if (!imagepng($image, $temporary, 6)) {
            imagedestroy($image);
            throw new RuntimeException('Unable to write the generated preview.');
        }
        imagedestroy($image);
        chmod($temporary, 0660);
        rename($temporary, $previewPath);
        $stats = [
            'triangle_count' => $mesh['source_triangle_count'],
            'preview_triangles' => $mesh['triangle_count'],
            'decimated' => $mesh['decimated'],
            'dimensions' => $mesh['dimensions'],
            'source_file_id' => (int) $file['id'],
            'source_filename' => (string) $file['filename'],
            'source_format' => (string) ($mesh['format'] ?? $file['extension']),
            'preview_source' => 'generated_3d',
            'preview_renderer' => 'depth-v2',
            'multipart' => (bool) ($mesh['multipart'] ?? false),
            'part_count' => (int) ($mesh['part_count'] ?? 1),
            'resource_count' => (int) ($mesh['resource_count'] ?? 1),
            'build_item_count' => (int) ($mesh['build_item_count'] ?? 1),
        ];
        db_execute(
            "UPDATE models SET generated_preview_status = 'ready', generated_preview_error = NULL, generated_preview_source_sha256 = NULLIF(:hash, ''), generated_preview_updated_at = NOW(), geometry_stats = CAST(:stats AS jsonb) WHERE id = :id",
            ['hash' => $sourceHash, 'stats' => json_encode($stats, JSON_UNESCAPED_SLASHES), 'id' => $modelId]
        );
        return ['status' => 'ready', 'path' => $previewPath, 'stats' => $stats];
    } catch (Throwable $exception) {
        $message = substr($exception->getMessage(), 0, 1000);
        if ((string) $file['extension'] === '3mf') {
            $embedded = extract_3mf_embedded_thumbnail(model_file_absolute_path($file), $previewPath);
            if ($embedded !== null) {
                $stats = [
                    'triangle_count' => 0,
                    'preview_triangles' => 0,
                    'decimated' => false,
                    'dimensions' => [],
                    'source_file_id' => (int) $file['id'],
                    'source_filename' => (string) $file['filename'],
                    'source_format' => '3mf',
                    'preview_source' => 'embedded_thumbnail',
                    'embedded_thumbnail_entry' => (string) $embedded['entry'],
                    'embedded_thumbnail_dimensions' => [(int) $embedded['width'], (int) $embedded['height']],
                    'geometry_error' => $message,
                ];
                db_execute(
                    "UPDATE models SET generated_preview_status = 'ready', generated_preview_error = :error, generated_preview_source_sha256 = NULLIF(:hash, ''), generated_preview_updated_at = NOW(), geometry_stats = CAST(:stats AS jsonb) WHERE id = :id",
                    ['error' => $message, 'hash' => $sourceHash, 'stats' => json_encode($stats, JSON_UNESCAPED_SLASHES), 'id' => $modelId]
                );
                return ['status' => 'embedded_thumbnail', 'path' => $previewPath, 'stats' => $stats];
            }
        }
        db_execute(
            "UPDATE models SET generated_preview_status = 'failed', generated_preview_error = :error WHERE id = :id",
            ['error' => $message, 'id' => $modelId]
        );
        throw $exception;
    }
}
