<?php
declare(strict_types=1);

function env_value(string $key, ?string $default = null): ?string
{
    $value = getenv($key);
    return $value === false ? $default : $value;
}
function app_data_dir(): string
{
    return sys_get_temp_dir() . '/printpilot-image-vector-test-data';
}

require_once __DIR__ . '/../src/image_vector.php';

$options = image_vector_validate_options([
    'mode' => 'color',
    'threshold' => 150,
    'smoothing' => -2,
    'noise_removal' => 15,
    'corner_sharpness' => 4,
    'path_simplification' => 3,
    'remove_background' => true,
    'background_tolerance' => 18,
    'transparency' => 'black',
    'color_count' => 20,
    'grayscale_levels' => 1,
    'max_dimension' => 9000,
    'invert' => true,
]);
if ($options['mode'] !== 'color' || $options['threshold'] !== 99 || $options['smoothing'] !== 0) {
    throw new RuntimeException('Image tracing option validation failed.');
}
if ($options['corner_sharpness'] !== 1.333 || $options['path_simplification'] !== 2.0) {
    throw new RuntimeException('Potrace option bounds were not enforced.');
}
if ($options['color_count'] !== 16 || $options['grayscale_levels'] !== 2 || $options['max_dimension'] !== 4096) {
    throw new RuntimeException('Image tracing size and layer bounds were not enforced.');
}
foreach (['png', 'jpg', 'jpeg', 'bmp', 'gif', 'webp'] as $extension) {
    if (!in_array($extension, image_vector_supported_extensions(), true)) {
        throw new RuntimeException('Missing supported image extension: ' . $extension);
    }
}

$histogram = <<<'TXT'
    1200: (255,255,255) #FFFFFF white
     300: (255,0,0) #FF0000 red
      25: (0,0,0,255) #000000FF black
TXT;
$colors = image_vector_parse_histogram($histogram);
if (array_keys($colors) !== ['#FFFFFF', '#FF0000', '#000000']) {
    throw new RuntimeException('ImageMagick histogram parsing failed.');
}

$work = sys_get_temp_dir() . '/printpilot-image-vector-test-' . bin2hex(random_bytes(5));
if (!mkdir($work, 0770, true) && !is_dir($work)) {
    throw new RuntimeException('Unable to create image tracing test directory.');
}
$fake = $work . '/fake-tool';
file_put_contents($fake, <<<'SH'
#!/usr/bin/env bash
set -Eeuo pipefail
printf 'fake image tool output'
SH);
chmod($fake, 0755);
$result = image_vector_run_command([$fake], 10, 1024);
if (($result['exit_code'] ?? -1) !== 0 || ($result['stdout'] ?? '') !== 'fake image tool output') {
    throw new RuntimeException('Image conversion process wrapper test failed.');
}

$token = image_vector_token();
if (preg_match('/^[a-f0-9]{48}$/', $token) !== 1) {
    throw new RuntimeException('Image tracing token generation failed.');
}

@unlink($fake);
@rmdir($work);
echo "Image to SVG workflow tests passed.\n";
