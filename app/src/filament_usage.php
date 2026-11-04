<?php
declare(strict_types=1);

function filament_numeric_total(string $text): ?float
{
    $parts = preg_split('/\s*,\s*/', trim($text));
    $sum = 0.0;
    foreach ($parts as $part) {
        if (!preg_match('/^\d+(?:\.\d+)?$/', trim($part))) return null;
        $sum += (float) $part;
    }
    return is_finite($sum) && $sum <= 1000000 ? $sum : null;
}

function filament_from_gcode(string $text): array
{
    $grams = $meters = null;
    // Prefer an explicit total over per-extruder values to avoid counting twice.
    foreach (['total\\s+filament\\s+(?:used|weight)', 'filament\\s+(?:used|weight)'] as $label) {
        if (preg_match('/^;\s*' . $label . '\s*\[g\]\s*[:=]\s*([0-9., ]+)\s*$/mi', $text, $m)) {
            $grams = filament_numeric_total($m[1]);
            if ($grams !== null) break;
        }
    }
    foreach (['total\\s+filament\\s+used', 'filament\\s+used'] as $label) {
        if (preg_match('/^;\s*' . $label . '\s*\[(mm|m)\]\s*[:=]\s*([0-9., ]+)\s*$/mi', $text, $m)) {
            $value = filament_numeric_total($m[2]);
            if ($value !== null) { $meters = $m[1] === 'mm' ? $value / 1000 : $value; break; }
        }
    }
    if ($meters === null && preg_match('/^;\s*Filament used:\s*(\d+(?:\.\d+)?)m\s*$/mi', $text, $m)) $meters = (float) $m[1];
    return ['grams'=>$grams, 'meters'=>$meters, 'source'=>($grams !== null || $meters !== null) ? 'Slicer estimate' : 'Not available'];
}

function filament_from_slice_info(string $xml): array
{
    $none = ['grams'=>null, 'meters'=>null, 'source'=>'Not available'];
    if (stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) return $none;
    $doc = new DOMDocument();
    if (!@$doc->loadXML($xml, LIBXML_NONET)) return $none;
    $grams = $meters = 0.0; $hasGrams = $hasMeters = false;
    $missingGrams = $missingMeters = false;
    foreach ($doc->getElementsByTagName('filament') as $filament) {
        $g = filament_numeric_total($filament->getAttribute('used_g'));
        $m = filament_numeric_total($filament->getAttribute('used_m'));
        if ($g !== null) { $grams += $g; $hasGrams = true; } else $missingGrams = true;
        if ($m !== null) { $meters += $m; $hasMeters = true; } else $missingMeters = true;
    }
    return ['grams'=>$hasGrams && !$missingGrams && $grams <= 1000000 ? $grams : null,
        'meters'=>$hasMeters && !$missingMeters && $meters <= 1000000 ? $meters : null,
        'source'=>($hasGrams && !$missingGrams) || ($hasMeters && !$missingMeters) ? 'Slicer estimate (all plates)' : 'Not available'];
}

function automatic_filament_usage(string $path, string $extension): array
{
    $none = ['grams'=>null, 'meters'=>null, 'source'=>'Not available'];
    if (!is_file($path) || !is_readable($path)) return $none;
    if (strtolower($extension) === 'gcode') {
        $stream = fopen($path, 'rb');
        if ($stream === false) return $none;
        try {
            $size = filesize($path); $limit = 524288;
            $text = fread($stream, $limit);
            if ($size > $limit) { fseek($stream, max($limit, $size - $limit)); $tail = fread($stream, $limit); $text .= "\n" . preg_replace('/^[^\n]*\n/', '', $tail, 1); }
            return filament_from_gcode($text);
        } finally { fclose($stream); }
    }
    if (strtolower($extension) === '3mf' && class_exists('ZipArchive')) {
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) return $none;
        try {
            $stat = $zip->statName('Metadata/slice_info.config');
            if ($stat !== false && $stat['size'] <= 2097152) {
                $xml = $zip->getFromName('Metadata/slice_info.config', 2097153);
                if (is_string($xml) && strlen($xml) <= 2097152) return filament_from_slice_info($xml);
            }
        } finally { $zip->close(); }
    }
    return $none;
}

function file_filament_usage(array $file): array
{
    $manual = db_one('SELECT grams FROM file_filament_usage WHERE model_file_id = :id', ['id'=>(int)$file['id']]);
    if ($manual !== null) return ['grams'=>(float)$manual['grams'], 'meters'=>null, 'source'=>'Manual estimate'];
    try {
        $path = library_absolute_path($file, (string)$file['relative_path']);
        $usage = automatic_filament_usage($path, (string)$file['extension']);
        if ($usage['grams'] === null && $usage['meters'] === null) {
            require_once __DIR__ . '/filament_estimate.php';
            return generated_filament_usage($file, $path);
        }
        return $usage;
    } catch (Throwable $e) {
        return ['grams'=>null, 'meters'=>null, 'source'=>'Not available'];
    }
}

function filament_usage_label(array $usage): string
{
    $parts = [];
    if ($usage['grams'] !== null) $parts[] = number_format($usage['grams'], 2) . ' g';
    if ($usage['meters'] !== null) $parts[] = number_format($usage['meters'], 2) . ' m';
    return ($parts ? implode(' · ', $parts) . ' — ' . $usage['source'] : 'Not available — slice the model or enter an estimate') . (isset($usage['assumptions']) ? '. ' . $usage['assumptions'] : '');
}
