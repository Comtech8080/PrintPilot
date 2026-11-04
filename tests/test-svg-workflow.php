<?php
declare(strict_types=1);

function env_value(string $key, ?string $default = null): ?string
{
    $value = getenv($key);
    return $value === false ? $default : $value;
}
function app_data_dir(): string
{
    return sys_get_temp_dir() . '/printpilot-svg-test-data';
}

require_once __DIR__ . '/../app/src/svg.php';

$work = sys_get_temp_dir() . '/printpilot-svg-test-' . bin2hex(random_bytes(5));
if (!mkdir($work, 0770, true) && !is_dir($work)) {
    throw new RuntimeException('Unable to create SVG test directory.');
}

$svg = <<<'SVG'
<svg xmlns="http://www.w3.org/2000/svg" width="100" height="50" viewBox="0 0 100 50" onload="alert(1)">
  <script>alert(1)</script>
  <g id="layer-one"><rect id="body" x="5" y="5" width="90" height="40" fill="url(#grad)"/></g>
  <g id="layer-two"><circle id="hole" cx="50" cy="25" r="10"/></g>
  <defs><linearGradient id="grad"><stop offset="0" stop-color="#000"/><stop offset="1" stop-color="#fff"/></linearGradient></defs>
  <image href="https://example.invalid/tracker.png"/>
</svg>
SVG;
$source = $work . '/sample.svg';
file_put_contents($source, $svg);

if (class_exists(DOMDocument::class)) {
    $info = svg_document_info($source);
    if (($info['width'] ?? null) !== '100' || ($info['height'] ?? null) !== '50') {
        throw new RuntimeException('SVG dimensions were not detected.');
    }
    if (($info['view_box_label'] ?? null) !== '0 0 100 50') {
        throw new RuntimeException('SVG viewBox was not detected.');
    }
    $ids = array_column((array) $info['selection_candidates'], 'id');
    foreach (['layer-one', 'body', 'layer-two', 'hole'] as $expected) {
        if (!in_array($expected, $ids, true)) {
            throw new RuntimeException('SVG selection candidate is missing: ' . $expected);
        }
    }

    $safe = svg_sanitized_markup($source);
    if (stripos($safe['markup'], '<script') !== false || stripos($safe['markup'], 'onload=') !== false || stripos($safe['markup'], 'example.invalid') !== false) {
        throw new RuntimeException('Unsafe SVG content was not removed.');
    }
    if (strpos($safe['markup'], 'url(#grad)') === false) {
        throw new RuntimeException('Safe local SVG gradient references were not preserved.');
    }

    $selected = svg_sanitized_markup($source, ['layer-one']);
    if (strpos($selected['markup'], 'id="body"') === false || strpos($selected['markup'], 'id="hole"') !== false) {
        throw new RuntimeException('SVG layer selection filtering failed.');
    }

} else {
    fwrite(STDERR, "DOM extension unavailable in build container; runtime installer requires php-xml. Sanitizer test skipped.\n");
}

$options = svg_conversion_validate_options([
    'height' => 4.5,
    'base_thickness' => 0.8,
    'scale' => 1.25,
    'resolution' => 128,
    'outline_only' => true,
    'wall_thickness' => 1.4,
    'units' => 'mm',
    'center' => true,
    'selected_elements' => ['layer-one'],
]);
$scad = svg_conversion_scad('/tmp/source.svg', $options);
foreach (['linear_extrude', 'offset(delta=', 'import(file=', '$fn=128'] as $needle) {
    if (strpos($scad, $needle) === false) {
        throw new RuntimeException('Generated OpenSCAD source is missing: ' . $needle);
    }
}

$fake = $work . '/openscad';
$fakeScript = <<<'SH'
#!/usr/bin/env bash
set -Eeuo pipefail
[[ "$1" == "-o" ]]
out="$2"
cat > "$out" <<'STL'
solid preview
  facet normal 0 0 1
    outer loop
      vertex 0 0 0
      vertex 10 0 0
      vertex 0 10 0
    endloop
  endfacet
endsolid preview
STL
SH;
file_put_contents($fake, $fakeScript);
chmod($fake, 0755);
putenv('OPENSCAD_BIN=' . $fake);
$output = $work . '/preview.stl';
$result = svg_run_openscad($work . '/conversion.scad', $output, 10);
if (($result['exit_code'] ?? -1) !== 0 || !is_file($output) || filesize($output) < 84) {
    throw new RuntimeException('OpenSCAD execution wrapper test failed.');
}

foreach (glob($work . '/*') ?: [] as $file) {
    @unlink($file);
}
@rmdir($work);
echo "SVG preview and conversion tests passed.\n";
