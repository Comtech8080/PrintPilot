<?php
declare(strict_types=1);

/**
 * Locate a Layerling thumbnail without modifying the .lyl design.
 * Layerling shared/server storage keeps thumbnails beside designs in a hidden
 * .thumbnails directory. We also support embedded preview images in ZIP-based
 * or JSON-based LYL variants for forward compatibility.
 */
function layerling_thumbnail_directories(string $path): array
{
    $dirs = [];
    $add = static function (string $candidate) use (&$dirs): void {
        $candidate = rtrim($candidate, DIRECTORY_SEPARATOR);
        if ($candidate !== '' && is_dir($candidate) && is_readable($candidate) && !in_array($candidate, $dirs, true)) {
            $dirs[] = $candidate;
        }
    };

    $directory = dirname($path);
    // Layerling shared/server projects keep card previews beside each design in
    // a hidden .thumbnails folder. Walk a few parents too because PrintPilot
    // libraries are often mounted one directory above the Layerling store.
    $cursor = $directory;
    for ($i = 0; $i < 4; $i++) {
        $add($cursor . DIRECTORY_SEPARATOR . '.thumbnails');
        $add($cursor . DIRECTORY_SEPARATOR . '.codex' . DIRECTORY_SEPARATOR . 'project-thumbnails');
        $parent = dirname($cursor);
        if ($parent === $cursor) break;
        $cursor = $parent;
    }

    // Docker Layerling stores browser/start-page previews here when the
    // documented persistence volume is mounted. An administrator can also
    // point PrintPilot at a custom location without changing application code.
    $configured = getenv('PRINTPILOT_LAYERLING_THUMBNAILS_DIR');
    if (is_string($configured) && trim($configured) !== '') $add(trim($configured));
    foreach (['/app/.codex/project-thumbnails', '/var/lib/layerling/.codex/project-thumbnails'] as $candidate) $add($candidate);
    return $dirs;
}

function layerling_normalized_name(string $value): string
{
    $value = rawurldecode($value);
    $value = preg_replace('/\.(?:lyl|png|webp|jpe?g)$/i', '', $value) ?? $value;
    return strtolower((string) preg_replace('/[^a-z0-9]+/i', '', $value));
}

function layerling_preview_sidecar(string $path): ?array
{
    $filename = basename($path);
    $stem = pathinfo($filename, PATHINFO_FILENAME);
    $needle = layerling_normalized_name($stem);
    $exactNames = [];
    foreach ([$filename, $stem, rawurlencode($filename), rawurlencode($stem)] as $base) {
        foreach (['png', 'webp', 'jpg', 'jpeg'] as $ext) {
            $exactNames[] = $base . '.' . $ext;
        }
    }

    foreach (layerling_thumbnail_directories($path) as $thumbnailDir) {
        foreach (array_unique($exactNames) as $name) {
            $candidate = $thumbnailDir . DIRECTORY_SEPARATOR . $name;
            if (is_file($candidate) && is_readable($candidate)) {
                $ext = strtolower((string) pathinfo($candidate, PATHINFO_EXTENSION));
                return ['path' => $candidate, 'mime' => mime_for_extension($ext), 'source' => 'sidecar'];
            }
        }

        // Layerling has changed preview storage across releases. Match by a
        // normalized project name so spaces, punctuation, URL encoding and a
        // retained .lyl suffix do not stop PrintPilot from finding the image.
        $best = null;
        $bestScore = -1;
        $seen = 0;
        $iterator = @new DirectoryIterator($thumbnailDir);
        if ($iterator instanceof DirectoryIterator) {
            foreach ($iterator as $item) {
                if ($item->isDot() || !$item->isFile()) continue;
                if (++$seen > 2500) break;
                $ext = strtolower($item->getExtension());
                if (!in_array($ext, ['png', 'webp', 'jpg', 'jpeg'], true)) continue;
                $candidateStem = pathinfo($item->getFilename(), PATHINFO_FILENAME);
                $normalized = layerling_normalized_name($candidateStem);
                if ($normalized === '' || $needle === '') continue;
                $score = 0;
                if ($normalized === $needle) $score = 100;
                elseif (str_starts_with($normalized, $needle) || str_starts_with($needle, $normalized)) $score = 80;
                elseif (str_contains($normalized, $needle) || str_contains($needle, $normalized)) $score = 60;
                if ($score > $bestScore) { $bestScore = $score; $best = $item->getPathname(); }
            }
        }
        if (is_string($best) && $bestScore >= 60 && is_readable($best)) {
            $ext = strtolower((string) pathinfo($best, PATHINFO_EXTENSION));
            return ['path' => $best, 'mime' => mime_for_extension($ext), 'source' => 'sidecar'];
        }
    }
    return null;
}

function layerling_data_image(string $value): ?array
{
    if (preg_match('#^data:image/(png|webp|jpeg|jpg);base64,([A-Za-z0-9+/=\r\n]+)$#i', trim($value), $matches) !== 1) {
        return null;
    }
    $bytes = base64_decode(preg_replace('/\s+/', '', $matches[2]) ?? '', true);
    if (!is_string($bytes) || $bytes === '' || strlen($bytes) > 16 * 1024 * 1024) {
        return null;
    }
    $kind = strtolower($matches[1]);
    return ['bytes' => $bytes, 'mime' => $kind === 'png' ? 'image/png' : ($kind === 'webp' ? 'image/webp' : 'image/jpeg'), 'source' => 'embedded'];
}

function layerling_find_preview_value(mixed $value, string $key = '', int $depth = 0): ?array
{
    if ($depth > 12) return null;
    if (is_string($value) && preg_match('/(preview|thumbnail|thumb|snapshot|image)/i', $key)) {
        return layerling_data_image($value);
    }
    if (!is_array($value)) return null;
    foreach ($value as $childKey => $childValue) {
        $found = layerling_find_preview_value($childValue, (string) $childKey, $depth + 1);
        if ($found !== null) return $found;
    }
    return null;
}

function layerling_embedded_preview(string $path): ?array
{
    $size = @filesize($path);
    if ($size === false || $size <= 0) return null;

    $handle = @fopen($path, 'rb');
    if (!is_resource($handle)) return null;
    $prefix = fread($handle, 4);
    fclose($handle);

    // Future/newer LYL containers may be ZIP based. Only accept explicitly
    // preview-like image entries, never arbitrary attachments.
    if ($prefix === "PK\x03\x04" && class_exists(ZipArchive::class)) {
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::RDONLY) === true) {
            try {
                for ($i = 0; $i < min($zip->numFiles, 2048); $i++) {
                    $stat = $zip->statIndex($i);
                    $name = is_array($stat) ? (string) ($stat['name'] ?? '') : '';
                    $entrySize = is_array($stat) ? (int) ($stat['size'] ?? 0) : 0;
                    if ($name === '' || $entrySize <= 0 || $entrySize > 16 * 1024 * 1024) continue;
                    if (preg_match('#(?:^|/)(?:preview|thumbnail|thumb|snapshot)[^/]*\.(png|webp|jpe?g)$#i', $name, $m) !== 1) continue;
                    $bytes = $zip->getFromIndex($i);
                    if (!is_string($bytes) || $bytes === '') continue;
                    $ext = strtolower($m[1]);
                    return ['bytes' => $bytes, 'mime' => $ext === 'png' ? 'image/png' : ($ext === 'webp' ? 'image/webp' : 'image/jpeg'), 'source' => 'embedded'];
                }
            } finally {
                $zip->close();
            }
        }
    }

    // Classic LYL designs are compact enough to inspect as JSON. Keep a hard
    // read limit so a design with large attachments cannot exhaust PHP memory.
    if ($size <= 32 * 1024 * 1024) {
        $raw = @file_get_contents($path, false, null, 0, 32 * 1024 * 1024);
        if (is_string($raw)) {
            $trimmed = ltrim($raw);
            if ($trimmed !== '' && ($trimmed[0] === '{' || $trimmed[0] === '[')) {
                $json = json_decode($raw, true, 128);
                if (is_array($json)) return layerling_find_preview_value($json);
            }
        }
    }
    return null;
}

function layerling_preview_for_path(string $path): ?array
{
    return layerling_preview_sidecar($path) ?? layerling_embedded_preview($path) ?? layerling_generated_preview($path);
}



/**
 * Build an approximate visual for standalone LYL files that do not carry a
 * saved screenshot. Layerling project files are JSON and retain object
 * transforms/dimensions. PrintPilot deliberately does not try to reproduce the
 * CAD kernel here; it projects the saved object bounds into a clean isometric
 * diagram so a user can recognize the design instead of seeing a generic icon.
 */
function layerling_number(mixed $value): ?float
{
    if (is_int($value) || is_float($value)) return is_finite((float) $value) ? (float) $value : null;
    if (is_string($value) && is_numeric(trim($value))) {
        $n = (float) $value;
        return is_finite($n) ? $n : null;
    }
    return null;
}

function layerling_vec3(mixed $value): ?array
{
    if (!is_array($value)) return null;
    $x = layerling_number($value['x'] ?? $value[0] ?? null);
    $y = layerling_number($value['y'] ?? $value[1] ?? null);
    $z = layerling_number($value['z'] ?? $value[2] ?? null);
    return ($x !== null && $y !== null && $z !== null) ? [$x, $y, $z] : null;
}

function layerling_bounds_from_node(array $node): ?array
{
    // Explicit min/max or bounding-box records are the most trustworthy.
    foreach (['bounds', 'boundingBox', 'bbox', 'box'] as $key) {
        $box = $node[$key] ?? null;
        if (!is_array($box)) continue;
        $min = layerling_vec3($box['min'] ?? $box['minimum'] ?? null);
        $max = layerling_vec3($box['max'] ?? $box['maximum'] ?? null);
        if ($min !== null && $max !== null) {
            return ['min'=>$min, 'max'=>$max, 'hole'=>(bool)($node['hole'] ?? $node['isHole'] ?? false)];
        }
    }
    $min = layerling_vec3($node['min'] ?? null);
    $max = layerling_vec3($node['max'] ?? null);
    if ($min !== null && $max !== null) {
        return ['min'=>$min, 'max'=>$max, 'hole'=>(bool)($node['hole'] ?? $node['isHole'] ?? false)];
    }

    $position = null;
    foreach (['position', 'translation', 'center', 'location', 'origin'] as $key) {
        $position = layerling_vec3($node[$key] ?? null);
        if ($position !== null) break;
    }
    if ($position === null) {
        $x = layerling_number($node['x'] ?? null);
        $y = layerling_number($node['y'] ?? null);
        $z = layerling_number($node['z'] ?? null);
        if ($x !== null && $y !== null && $z !== null) $position = [$x,$y,$z];
    }

    $size = null;
    foreach (['size', 'dimensions', 'dimension', 'extent', 'extents'] as $key) {
        $candidate = $node[$key] ?? null;
        if (!is_array($candidate)) continue;
        $size = layerling_vec3($candidate);
        if ($size === null) {
            $w = layerling_number($candidate['width'] ?? null);
            $d = layerling_number($candidate['depth'] ?? $candidate['length'] ?? null);
            $h = layerling_number($candidate['height'] ?? null);
            if ($w !== null && $d !== null && $h !== null) $size = [$w,$d,$h];
        }
        if ($size !== null) break;
    }
    if ($size === null) {
        $w = layerling_number($node['width'] ?? $node['w'] ?? null);
        $d = layerling_number($node['depth'] ?? $node['length'] ?? $node['d'] ?? null);
        $h = layerling_number($node['height'] ?? $node['h'] ?? null);
        if ($w !== null && $d !== null && $h !== null) $size = [$w,$d,$h];
    }
    if ($size === null) {
        $radius = layerling_number($node['radius'] ?? null);
        $height = layerling_number($node['height'] ?? $node['length'] ?? null);
        if ($radius !== null) $size = [$radius*2, $radius*2, $height ?? $radius*2];
    }
    if ($position === null || $size === null) return null;
    if ($size[0] <= 0 || $size[1] <= 0 || $size[2] <= 0) return null;

    // Layerling object positions are normally centres, but some imported
    // records use lower-left origins. A centre projection is still recognizable
    // and avoids format-version coupling.
    return [
        'min'=>[$position[0]-$size[0]/2, $position[1]-$size[1]/2, $position[2]-$size[2]/2],
        'max'=>[$position[0]+$size[0]/2, $position[1]+$size[1]/2, $position[2]+$size[2]/2],
        'hole'=>(bool)($node['hole'] ?? $node['isHole'] ?? (($node['mode'] ?? '') === 'hole')),
    ];
}

function layerling_collect_bounds(mixed $value, array &$out, int $depth = 0): void
{
    if ($depth > 32 || count($out) >= 600 || !is_array($value)) return;
    $isAssoc = array_keys($value) !== range(0, count($value) - 1);
    if ($isAssoc) {
        $bounds = layerling_bounds_from_node($value);
        if ($bounds !== null) $out[] = $bounds;
    }
    foreach ($value as $key => $child) {
        if (!is_array($child)) continue;
        if (is_string($key) && preg_match('/^(history|undo|redo|attachments?|files?|thumbnail|preview|snapshot)$/i', $key)) continue;
        layerling_collect_bounds($child, $out, $depth + 1);
    }
}

function layerling_json_project(string $path): ?array
{
    $size = @filesize($path);
    if ($size === false || $size <= 0 || $size > 64 * 1024 * 1024) return null;
    $raw = @file_get_contents($path);
    if (!is_string($raw) || $raw === '') return null;
    $trimmed = ltrim($raw);
    if ($trimmed === '' || ($trimmed[0] !== '{' && $trimmed[0] !== '[')) return null;
    $json = json_decode($raw, true, 256);
    return is_array($json) ? $json : null;
}

function layerling_project_bounds(string $path): array
{
    $json = layerling_json_project($path);
    if ($json === null) return [];
    $bounds = [];
    layerling_collect_bounds($json, $bounds);

    // Remove duplicate records that arise when a node exposes both dimensions
    // and a nested cached bounding box.
    $unique = [];
    foreach ($bounds as $b) {
        $key = implode(':', array_map(static fn($n) => sprintf('%.4f', (float)$n), array_merge($b['min'],$b['max']))) . ':' . ((int)$b['hole']);
        $unique[$key] = $b;
    }
    return array_values($unique);
}

function layerling_geometry_preview_svg(string $path, string $displayName = ''): ?string
{
    $objects = layerling_project_bounds($path);
    if ($objects === []) return null;

    $mins = [INF, INF, INF]; $maxs = [-INF, -INF, -INF];
    foreach ($objects as $b) {
        for ($i=0; $i<3; $i++) { $mins[$i] = min($mins[$i], $b['min'][$i]); $maxs[$i] = max($maxs[$i], $b['max'][$i]); }
    }
    $span = [max(0.001,$maxs[0]-$mins[0]), max(0.001,$maxs[1]-$mins[1]), max(0.001,$maxs[2]-$mins[2])];
    $cx=($mins[0]+$maxs[0])/2; $cy=($mins[1]+$maxs[1])/2; $cz=($mins[2]+$maxs[2])/2;

    // Isometric projection: x and y spread horizontally, z rises vertically.
    $project = static function(float $x,float $y,float $z) use ($cx,$cy,$cz): array {
        $x-=$cx; $y-=$cy; $z-=$cz;
        return [($x-$y)*0.8660254038, ($x+$y)*0.5-$z];
    };
    $all = [];
    foreach ([[$mins[0],$mins[1],$mins[2]],[$mins[0],$mins[1],$maxs[2]],[$mins[0],$maxs[1],$mins[2]],[$mins[0],$maxs[1],$maxs[2]],[$maxs[0],$mins[1],$mins[2]],[$maxs[0],$mins[1],$maxs[2]],[$maxs[0],$maxs[1],$mins[2]],[$maxs[0],$maxs[1],$maxs[2]]] as $c) $all[]=$project(...$c);
    $pxs=array_column($all,0); $pys=array_column($all,1);
    $pw=max(0.001,max($pxs)-min($pxs)); $ph=max(0.001,max($pys)-min($pys));
    $scale=min(760/$pw, 430/$ph);
    $ox=480; $oy=305;
    $p2 = static function(array $p) use ($scale,$ox,$oy): string { return sprintf('%.1f,%.1f',$ox+$p[0]*$scale,$oy+$p[1]*$scale); };

    $parts=[];
    // Draw back-to-front by object centre so overlaps read naturally.
    usort($objects, static function(array $a,array $b): int {
        $da=($a['min'][0]+$a['max'][0]+$a['min'][1]+$a['max'][1])/2;
        $db=($b['min'][0]+$b['max'][0]+$b['min'][1]+$b['max'][1])/2;
        return $da <=> $db;
    });
    foreach ($objects as $b) {
        $x0=$b['min'][0]; $y0=$b['min'][1]; $z0=$b['min'][2]; $x1=$b['max'][0]; $y1=$b['max'][1]; $z1=$b['max'][2];
        $c=[
            '000'=>$project($x0,$y0,$z0),'100'=>$project($x1,$y0,$z0),'010'=>$project($x0,$y1,$z0),'110'=>$project($x1,$y1,$z0),
            '001'=>$project($x0,$y0,$z1),'101'=>$project($x1,$y0,$z1),'011'=>$project($x0,$y1,$z1),'111'=>$project($x1,$y1,$z1),
        ];
        $hole = !empty($b['hole']);
        $stroke = $hole ? '#f59e0b' : '#a78bfa';
        $fillTop = $hole ? 'rgba(245,158,11,.08)' : 'rgba(167,139,250,.34)';
        $fillLeft = $hole ? 'rgba(245,158,11,.04)' : 'rgba(124,58,237,.23)';
        $fillRight = $hole ? 'rgba(245,158,11,.04)' : 'rgba(139,92,246,.17)';
        $dash = $hole ? ' stroke-dasharray="10 8"' : '';
        $parts[]='<polygon points="'.$p2($c['001']).' '.$p2($c['101']).' '.$p2($c['111']).' '.$p2($c['011']).'" fill="'.$fillTop.'" stroke="'.$stroke.'" stroke-width="2"'.$dash.'/>';
        $parts[]='<polygon points="'.$p2($c['001']).' '.$p2($c['011']).' '.$p2($c['010']).' '.$p2($c['000']).'" fill="'.$fillLeft.'" stroke="'.$stroke.'" stroke-width="2"'.$dash.'/>';
        $parts[]='<polygon points="'.$p2($c['101']).' '.$p2($c['111']).' '.$p2($c['110']).' '.$p2($c['100']).'" fill="'.$fillRight.'" stroke="'.$stroke.'" stroke-width="2"'.$dash.'/>';
    }

    $name = htmlspecialchars($displayName !== '' ? $displayName : pathinfo($path, PATHINFO_FILENAME), ENT_QUOTES | ENT_XML1, 'UTF-8');
    $dims = sprintf('%.1f × %.1f × %.1f mm', $span[0], $span[1], $span[2]);
    $objectText = count($objects) === 1 ? '1 detected object' : count($objects) . ' detected objects';
    return '<svg xmlns="http://www.w3.org/2000/svg" width="960" height="640" viewBox="0 0 960 640">'
        .'<rect width="960" height="640" rx="28" fill="#111827"/>'
        .'<g>'.implode('', $parts).'</g>'
        .'<rect x="30" y="548" width="900" height="64" rx="16" fill="#0b1220" stroke="#273244"/>'
        .'<text x="52" y="575" fill="#f9fafb" font-family="system-ui,sans-serif" font-size="21" font-weight="700">'.$name.'</text>'
        .'<text x="52" y="599" fill="#c4b5fd" font-family="system-ui,sans-serif" font-size="16">Layerling · '.$dims.' · '.$objectText.'</text>'
        .'</svg>';
}

/** Read one entry from a modern Layerling ZIP container with a hard cap. */
function layerling_container_entry(string $path, string $entry, int $maxBytes): ?string
{
    if ($entry === '' || str_contains($entry, '..') || str_starts_with($entry, '/') || $maxBytes <= 0) return null;
    if (class_exists(ZipArchive::class)) {
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::RDONLY) === true) {
            try {
                $stat = $zip->statName($entry);
                $size = is_array($stat) ? (int)($stat['size'] ?? 0) : 0;
                if ($size <= 0 || $size > $maxBytes) return null;
                $bytes = $zip->getFromName($entry);
                return is_string($bytes) && strlen($bytes) === $size ? $bytes : null;
            } finally { $zip->close(); }
        }
    }
    if (class_exists(PharData::class)) {
        try {
            $phar = new PharData($path);
            if (!isset($phar[$entry])) return null;
            $file = $phar[$entry];
            $size = (int)$file->getSize();
            if ($size <= 0 || $size > $maxBytes) return null;
            $bytes = $file->getContent();
            return is_string($bytes) && strlen($bytes) === $size ? $bytes : null;
        } catch (Throwable) { return null; }
    }
    return null;
}

/** Read the canonical project.json from a modern Layerling .LYL container. */
function layerling_container_project(string $path): ?array
{
    $raw = layerling_container_entry($path, 'project.json', 8 * 1024 * 1024);
    if (!is_string($raw) || $raw === '') return null;
    $project = json_decode($raw, true, 256);
    if (!is_array($project) || ($project['schema'] ?? '') !== 'com.layerling.project') return null;
    return $project;
}

function layerling_active_scene(array $project): ?array
{
    $states = $project['states'] ?? null;
    if (!is_array($states) || $states === []) return null;
    $wanted = isset($project['sceneStateId']) && is_string($project['sceneStateId']) ? $project['sceneStateId'] : '';
    if ($wanted !== '') {
        foreach ($states as $state) {
            if (is_array($state) && (string)($state['id'] ?? '') === $wanted) return $state;
        }
    }
    $historyIndex = $project['history']['index'] ?? null;
    $entries = $project['history']['entries'] ?? null;
    if (is_int($historyIndex) && is_array($entries) && isset($entries[$historyIndex]['stateId'])) {
        $historyState = (string)$entries[$historyIndex]['stateId'];
        foreach ($states as $state) {
            if (is_array($state) && (string)($state['id'] ?? '') === $historyState) return $state;
        }
    }
    $last = end($states);
    return is_array($last) ? $last : null;
}

function layerling_asset_map(array $project): array
{
    $map = [];
    foreach (($project['assets'] ?? []) as $asset) {
        if (!is_array($asset)) continue;
        $id = (string)($asset['id'] ?? '');
        $path = (string)($asset['path'] ?? '');
        if ($id === '' || $path === '' || !str_starts_with($path, 'assets/derived-mesh/')) continue;
        if (str_contains($path, '..') || str_starts_with($path, '/')) continue;
        $map[$id] = $path;
    }
    return $map;
}

/** Decode Layerling's LYLMSH1 payload into XYZ triangles. */
function layerling_decode_mesh_bytes(string $bytes, int $maxTriangles = 250000): ?array
{
    $length = strlen($bytes);
    if ($length < 16 || substr($bytes, 0, 8) !== "LYLMSH1\0") return null;
    $counts = unpack('Vpositions/Vnormals', substr($bytes, 8, 8));
    if (!is_array($counts)) return null;
    $positionCount = (int)($counts['positions'] ?? 0);
    $normalCount = (int)($counts['normals'] ?? 0);
    if ($positionCount <= 0 || $positionCount % 9 !== 0 || !in_array($normalCount, [0, $positionCount], true)) return null;
    $triangleCount = intdiv($positionCount, 9);
    if ($triangleCount <= 0 || $triangleCount > $maxTriangles) return null;
    $positionBytes = $positionCount * 8;
    $normalBytes = $normalCount * 8;
    if (16 + $positionBytes + $normalBytes !== $length) return null;
    $positions = unpack('e*', substr($bytes, 16, $positionBytes));
    if (!is_array($positions) || count($positions) !== $positionCount) return null;
    return ['positions' => array_values($positions), 'triangle_count' => $triangleCount];
}

function layerling_rotation_radians(mixed $value): float
{
    $n = layerling_number($value) ?? 0.0;
    // Layerling currently stores editor rotations in degrees. Accept already-
    // radian values too for forward compatibility when they are very small.
    return abs($n) > 6.283185307179586 ? deg2rad($n) : $n;
}

function layerling_transform_vertex(array $v, array $definition, ?array $meshInfo): array
{
    $baseW = layerling_number($meshInfo['baseWidth'] ?? null) ?? layerling_number($definition['width'] ?? null) ?? 1.0;
    $baseD = layerling_number($meshInfo['baseDepth'] ?? null) ?? layerling_number($definition['depth'] ?? null) ?? 1.0;
    $baseH = layerling_number($meshInfo['baseHeight'] ?? null) ?? layerling_number($definition['height'] ?? null) ?? 1.0;
    $w = layerling_number($definition['width'] ?? null) ?? $baseW;
    $d = layerling_number($definition['depth'] ?? null) ?? $baseD;
    $h = layerling_number($definition['height'] ?? null) ?? $baseH;
    $x = $v[0] * ($baseW != 0.0 ? $w / $baseW : 1.0);
    $y = $v[1] * ($baseH != 0.0 ? $h / $baseH : 1.0);
    $z = $v[2] * ($baseD != 0.0 ? $d / $baseD : 1.0);

    $rx = layerling_rotation_radians($definition['rotationX'] ?? 0);
    $ry = layerling_rotation_radians($definition['rotation'] ?? $definition['rotationY'] ?? 0);
    $rz = layerling_rotation_radians($definition['rotationZ'] ?? 0);
    if ($rx != 0.0) { $c=cos($rx); $s=sin($rx); [$y,$z]=[$y*$c-$z*$s,$y*$s+$z*$c]; }
    if ($ry != 0.0) { $c=cos($ry); $s=sin($ry); [$x,$z]=[$x*$c+$z*$s,-$x*$s+$z*$c]; }
    if ($rz != 0.0) { $c=cos($rz); $s=sin($rz); [$x,$y]=[$x*$c-$y*$s,$x*$s+$y*$c]; }

    $x += layerling_number($definition['x'] ?? null) ?? 0.0;
    $y += layerling_number($definition['elevation'] ?? $definition['y'] ?? null) ?? 0.0;
    $z += layerling_number($definition['z'] ?? null) ?? 0.0;
    return [$x,$y,$z];
}

function layerling_hex_rgb(string $hex): array
{
    $hex = ltrim(trim($hex), '#');
    if (strlen($hex) === 3) $hex = $hex[0].$hex[0].$hex[1].$hex[1].$hex[2].$hex[2];
    if (preg_match('/^[0-9a-f]{6}$/i', $hex) !== 1) return [167,139,250];
    return [hexdec(substr($hex,0,2)), hexdec(substr($hex,2,2)), hexdec(substr($hex,4,2))];
}

function layerling_triangle_normal(array $a, array $b, array $c): array
{
    $u = [$b[0] - $a[0], $b[1] - $a[1], $b[2] - $a[2]];
    $v = [$c[0] - $a[0], $c[1] - $a[1], $c[2] - $a[2]];
    $normal = [
        $u[1] * $v[2] - $u[2] * $v[1],
        $u[2] * $v[0] - $u[0] * $v[2],
        $u[0] * $v[1] - $u[1] * $v[0],
    ];
    $length = sqrt($normal[0] ** 2 + $normal[1] ** 2 + $normal[2] ** 2);
    if ($length < 1.0e-9) return [0.0, 1.0, 0.0];
    return [$normal[0] / $length, $normal[1] / $length, $normal[2] / $length];
}

function layerling_scene_geometry(string $path, int $maxTriangles = 150000): ?array
{
    $project = layerling_container_project($path);
    if (!is_array($project)) return null;
    $scene = layerling_active_scene($project);
    if ($scene === null) return null;
    $assets = layerling_asset_map($project);
    $sceneNodes = is_array($scene['nodes'] ?? null) ? $scene['nodes'] : [];
    $groupChildren = [];
    foreach ($sceneNodes as $candidate) {
        if (!is_array($candidate)) continue;
        foreach (($candidate['groupedShapeNodeIds'] ?? []) as $childNodeId) {
            if (is_string($childNodeId) && $childNodeId !== '') $groupChildren[$childNodeId] = true;
        }
    }
    $nodes = [];
    foreach ($sceneNodes as $node) {
        if (!is_array($node) || !empty($node['definition']['hidden'])) continue;
        $nodeId = (string) ($node['nodeId'] ?? '');
        if ($nodeId !== '' && isset($groupChildren[$nodeId])) continue;
        if (!empty($node['definition']['hole'])) continue;
        $assetId = (string) ($node['importedMesh']['meshAssetId'] ?? '');
        if ($assetId === '' || !isset($assets[$assetId])) continue;
        $nodes[] = [$node, $assets[$assetId]];
    }
    if ($nodes === []) return null;

    $triangles = [];
    $mins = [INF, INF, INF];
    $maxs = [-INF, -INF, -INF];
    $totalTriangles = 0;
    foreach ($nodes as [$node, $entry]) {
        $meshBytes = layerling_container_entry($path, $entry, 64 * 1024 * 1024);
        if (!is_string($meshBytes)) continue;
        $mesh = layerling_decode_mesh_bytes($meshBytes, $maxTriangles);
        if ($mesh === null) continue;
        if ($totalTriangles + $mesh['triangle_count'] > $maxTriangles) return null;
        $positions = $mesh['positions'];
        $definition = is_array($node['definition'] ?? null) ? $node['definition'] : [];
        $meshInfo = is_array($node['importedMesh'] ?? null) ? $node['importedMesh'] : [];
        $rgb = layerling_hex_rgb((string) ($definition['color'] ?? '#a78bfa'));
        for ($i = 0, $n = count($positions); $i < $n; $i += 9) {
            $a = layerling_transform_vertex([$positions[$i], $positions[$i + 1], $positions[$i + 2]], $definition, $meshInfo);
            $b = layerling_transform_vertex([$positions[$i + 3], $positions[$i + 4], $positions[$i + 5]], $definition, $meshInfo);
            $c = layerling_transform_vertex([$positions[$i + 6], $positions[$i + 7], $positions[$i + 8]], $definition, $meshInfo);
            foreach ([$a, $b, $c] as $vv) {
                for ($k = 0; $k < 3; $k++) {
                    $mins[$k] = min($mins[$k], $vv[$k]);
                    $maxs[$k] = max($maxs[$k], $vv[$k]);
                }
            }
            $triangles[] = ['v' => [$a, $b, $c], 'rgb' => $rgb, 'normal' => layerling_triangle_normal($a, $b, $c)];
            $totalTriangles++;
        }
    }
    if ($triangles === []) return null;
    $meta = is_array($project['metadata'] ?? null) ? $project['metadata'] : [];
    return [
        'project' => $project,
        'scene' => $scene,
        'name' => (string) ($meta['projectName'] ?? pathinfo($path, PATHINFO_FILENAME)),
        'object_count' => count($nodes),
        'triangle_count' => count($triangles),
        'bounds' => ['min' => $mins, 'max' => $maxs],
        'triangles' => $triangles,
    ];
}

function layerling_mesh_preview_svg(string $path): ?string
{
    $sceneGeometry = layerling_scene_geometry($path, 150000);
    if ($sceneGeometry === null) return null;
    $triangles = $sceneGeometry['triangles'];
    $mins = $sceneGeometry['bounds']['min'];
    $maxs = $sceneGeometry['bounds']['max'];

    $cx = ($mins[0] + $maxs[0]) / 2; $cy = ($mins[1] + $maxs[1]) / 2; $cz = ($mins[2] + $maxs[2]) / 2;
    $projectPoint = static function(array $vv) use ($cx, $cy, $cz): array {
        $x = $vv[0] - $cx; $y = $vv[1] - $cy; $z = $vv[2] - $cz;
        return [($x - $z) * 0.866025403784, ($x + $z) * 0.5 - $y];
    };
    $projMin = [INF, INF]; $projMax = [-INF, -INF];
    foreach ($triangles as &$t) {
        $p = [];
        foreach ($t['v'] as $vv) {
            $q = $projectPoint($vv); $p[] = $q;
            $projMin[0] = min($projMin[0], $q[0]); $projMin[1] = min($projMin[1], $q[1]);
            $projMax[0] = max($projMax[0], $q[0]); $projMax[1] = max($projMax[1], $q[1]);
        }
        $t['p'] = $p;
        $t['depth'] = array_sum(array_map(static fn($vv) => $vv[0] + $vv[2] + $vv[1] * 0.25, $t['v'])) / 3;
        $normal = is_array($t['normal'] ?? null) ? $t['normal'] : [0.0, 1.0, 0.0];
        $dot = abs($normal[0] * 0.35 + $normal[1] * 0.82 + $normal[2] * 0.45);
        $t['light'] = 0.42 + 0.58 * max(0.0, min(1.0, $dot));
    }
    unset($t);
    usort($triangles, static fn(array $a, array $b): int => $a['depth'] <=> $b['depth']);
    $pw = max(0.001, $projMax[0] - $projMin[0]); $ph = max(0.001, $projMax[1] - $projMin[1]);
    $scale = min(820 / $pw, 450 / $ph); $ox = 480 - ($projMin[0] + $projMax[0]) * $scale / 2; $oy = 285 - ($projMin[1] + $projMax[1]) * $scale / 2;
    $parts = [];
    foreach ($triangles as $t) {
        $pts = []; foreach ($t['p'] as $q) $pts[] = sprintf('%.1f,%.1f', $ox + $q[0] * $scale, $oy + $q[1] * $scale);
        [$r, $g, $b] = $t['rgb']; $l = $t['light'];
        $r = (int) max(0, min(255, round($r * $l))); $g = (int) max(0, min(255, round($g * $l))); $b = (int) max(0, min(255, round($b * $l)));
        $fill = sprintf('#%02x%02x%02x', $r, $g, $b);
        $parts[] = '<polygon points="' . implode(' ', $pts) . '" fill="' . $fill . '" stroke="rgba(15,23,42,.24)" stroke-width=".35"/>';
    }
    $name = htmlspecialchars((string) $sceneGeometry['name'], ENT_QUOTES | ENT_XML1, 'UTF-8');
    $dims = sprintf('%.1f × %.1f × %.1f mm', $maxs[0] - $mins[0], $maxs[2] - $mins[2], $maxs[1] - $mins[1]);
    $objectCount = (int) $sceneGeometry['object_count']; $triCount = (int) $sceneGeometry['triangle_count'];
    return '<svg xmlns="http://www.w3.org/2000/svg" width="960" height="640" viewBox="0 0 960 640">'
        . '<rect width="960" height="640" rx="28" fill="#111827"/>'
        . '<g>' . implode('', $parts) . '</g>'
        . '<rect x="30" y="548" width="900" height="64" rx="16" fill="#0b1220" stroke="#273244"/>'
        . '<text x="52" y="575" fill="#f9fafb" font-family="system-ui,sans-serif" font-size="21" font-weight="700">' . $name . '</text>'
        . '<text x="52" y="599" fill="#c4b5fd" font-family="system-ui,sans-serif" font-size="16">Layerling · ' . $dims . ' · ' . $objectCount . ' objects · ' . number_format($triCount) . ' triangles</text>'
        . '</svg>';
}

function layerling_generated_preview(string $path): ?array
{
    $svg = layerling_mesh_preview_svg($path) ?? layerling_geometry_preview_svg($path);
    return is_string($svg) ? ['bytes'=>$svg, 'mime'=>'image/svg+xml; charset=utf-8', 'source'=>'generated'] : null;
}

function layerling_basic_metadata(string $path): array
{
    $result = ['format' => 'Layerling design'];
    $size = @filesize($path);
    if ($size !== false) $result['size_bytes'] = (int)$size;

    $project = layerling_container_project($path);
    if (is_array($project)) {
        $meta = is_array($project['metadata'] ?? null) ? $project['metadata'] : [];
        if (isset($meta['projectName']) && is_string($meta['projectName']) && trim($meta['projectName']) !== '') $result['design_name']=trim($meta['projectName']);
        if (isset($project['formatVersion'])) $result['version']=(string)$project['formatVersion'];
        if (isset($meta['modifiedAt'])) $result['modified_at']=(string)$meta['modifiedAt'];
        if (isset($project['createdWithVersion'])) $result['layerling_version']=(string)$project['createdWithVersion'];
        $scene=layerling_active_scene($project);
        if (is_array($scene)) {
            $nodes = is_array($scene['nodes'] ?? null) ? $scene['nodes'] : [];
            $result['object_count'] = count($nodes);
            $children = [];
            foreach ($nodes as $node) {
                if (!is_array($node)) continue;
                foreach (($node['groupedShapeNodeIds'] ?? []) as $id) if (is_string($id)) $children[$id] = true;
            }
            $total = 0; $complete = true; $solids = 0;
            foreach ($nodes as $node) {
                if (!is_array($node)) continue;
                if (!empty($node['definition']['hidden']) || !empty($node['definition']['hole']) || isset($children[(string)($node['nodeId'] ?? '')])) continue;
                $solids++;
                $count = filter_var($node['importedMesh']['triangleCount'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
                if ($count === false || $count > PHP_INT_MAX - $total) { $complete = false; continue; }
                $total += $count;
            }
            if ($complete && $solids > 0) $result['triangle_count'] = $total;
            if ($complete && $total > 0 && $total <= 10000) {
                $geometry = layerling_scene_geometry($path, 10000);
                if (is_array($geometry) && $geometry['object_count'] === $solids && $geometry['triangle_count'] === $total) {
                    $min = $geometry['bounds']['min']; $max = $geometry['bounds']['max'];
                    $result['dimensions_label'] = implode(' × ', array_map(static fn($i) => number_format($max[$i] - $min[$i], 2), [0,2,1])) . ' mm';
                }
            }
        }
        return $result;
    }

    $raw = ($size !== false && $size <= 8 * 1024 * 1024) ? @file_get_contents($path) : false;
    if (!is_string($raw)) return $result;
    $trimmed = ltrim($raw);
    if ($trimmed === '' || ($trimmed[0] !== '{' && $trimmed[0] !== '[')) return $result;
    $json = json_decode($raw, true, 64);
    if (!is_array($json)) return $result;
    foreach (['name','title','designName'] as $key) if(isset($json[$key])&&is_string($json[$key])&&trim($json[$key])!==''){ $result['design_name']=trim($json[$key]); break; }
    foreach (['version','fileVersion','schemaVersion','appVersion'] as $key) if(isset($json[$key])&&(is_string($json[$key])||is_numeric($json[$key]))){ $result['version']=(string)$json[$key]; break; }
    if (is_array($json['objects'] ?? null)) $result['object_count'] = count($json['objects']);
    $bounds = [];
    layerling_collect_bounds($json, $bounds);
    if ($bounds !== []) {
        $min = [INF, INF, INF]; $max = [-INF, -INF, -INF];
        foreach ($bounds as $b) {
            if (!empty($b['hole'])) continue;
            for ($i=0; $i<3; $i++) { $min[$i]=min($min[$i],$b['min'][$i]); $max[$i]=max($max[$i],$b['max'][$i]); }
        }
        if (is_finite($min[0])) $result['dimensions_label'] = implode(' × ', array_map(static fn($i) => number_format($max[$i]-$min[$i],2), [0,1,2])) . ' units';
    }
    return $result;
}
