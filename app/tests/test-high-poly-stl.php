#!/usr/bin/env php
<?php
declare(strict_types=1);

$testRoot = dirname(__DIR__);
$geometryPath = is_file($testRoot . '/src/geometry.php') ? $testRoot . '/src/geometry.php' : $testRoot . '/app/src/geometry.php';
require_once $geometryPath;

$temporaryDirectory = sys_get_temp_dir() . '/printpilot-stl-test-' . bin2hex(random_bytes(5));
if (!mkdir($temporaryDirectory, 0700, true) && !is_dir($temporaryDirectory)) {
    throw new RuntimeException('Unable to create the STL test directory.');
}
$binaryPath = $temporaryDirectory . '/high-poly.stl';
$asciiPath = $temporaryDirectory . '/sample-ascii.stl';

try {
    $triangleCount = 24000; // 72,000 non-indexed vertices, above the old 16-bit boundary.
    $handle = fopen($binaryPath, 'wb');
    if ($handle === false) throw new RuntimeException('Unable to create the binary STL fixture.');
    fwrite($handle, str_pad('PrintPilot high-poly binary STL regression fixture', 80, "\0"));
    fwrite($handle, pack('V', $triangleCount));
    for ($index = 0; $index < $triangleCount; $index++) {
        $x = (float) ($index % 200);
        $y = (float) intdiv($index, 200);
        $record = pack('g12v',
            0.0, 0.0, 1.0,
            $x, $y, 0.0,
            $x + 0.8, $y, 0.0,
            $x, $y + 0.8, 0.0,
            0
        );
        fwrite($handle, $record);
    }
    fclose($handle);

    $mesh = load_mesh($binaryPath, 'stl', $triangleCount);
    if ((int) $mesh['source_triangle_count'] !== $triangleCount || (int) $mesh['triangle_count'] !== $triangleCount) {
        throw new RuntimeException('High-poly binary STL triangle count changed unexpectedly.');
    }
    if (count($mesh['triangles']) * 3 <= 65535) {
        throw new RuntimeException('High-poly STL fixture did not cross the 65,535-vertex boundary.');
    }
    foreach (array_slice($mesh['triangles'], 0, 20) as $triangle) {
        foreach (array_slice($triangle, 0, 12) as $value) {
            if (!is_finite((float) $value)) throw new RuntimeException('High-poly STL produced a non-finite value.');
        }
    }

    file_put_contents($asciiPath, <<<'STL'
solid sample
 facet normal 0 0 0
  outer loop
   vertex 0 0 0
   vertex 1 0 0
   vertex 0 1 0
  endloop
 endfacet
endsolid sample
STL);
    $ascii = load_mesh($asciiPath, 'stl', 100);
    if ((int) $ascii['triangle_count'] !== 1) throw new RuntimeException('ASCII STL detection failed.');
    $normal = array_slice($ascii['triangles'][0], 9, 3);
    if (abs((float) $normal[2] - 1.0) > 0.001) throw new RuntimeException('STL normal recalculation failed.');

    $duplicate = mesh_triangle([0,0,0], [1,0,0], [0,1,0]);
    $deduplicated = finalize_mesh([$duplicate, $duplicate], 2, false);
    if ((int) $deduplicated['triangle_count'] !== 1 || (int) $deduplicated['duplicate_triangle_count'] !== 1) {
        throw new RuntimeException('Duplicate triangle suppression failed.');
    }

    fwrite(STDOUT, "High-poly STL integration test passed.\n");
} finally {
    @unlink($binaryPath);
    @unlink($asciiPath);
    @rmdir($temporaryDirectory);
}
