<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/geometry.php';

function viewer_assert(bool $value, string $message): void { if (!$value) throw new RuntimeException($message); }

// A mesh below the new 500k viewer ceiling must remain complete.
$tmp = tempnam(sys_get_temp_dir(), 'pp-viewer-');
if ($tmp === false) throw new RuntimeException('Unable to create temporary STL.');
$triangleCount = 120001;
$handle = fopen($tmp, 'wb');
fwrite($handle, str_repeat("\0", 80));
fwrite($handle, pack('V', $triangleCount));
$record = pack('g12v', 0.0,0.0,1.0, 0.0,0.0,0.0, 1.0,0.0,0.0, 0.0,1.0,0.0, 0);
for ($i = 0; $i < $triangleCount; $i++) fwrite($handle, $record);
fclose($handle);
$mesh = load_mesh_for_viewer($tmp, 'stl', 500000);
viewer_assert(($mesh['source_triangle_count'] ?? 0) === $triangleCount, 'Viewer did not preserve the source triangle count.');
viewer_assert(($mesh['triangle_count'] ?? 0) === 1, 'Duplicate cleanup expectation changed unexpectedly.');
// Above the configured ceiling, the viewer must refuse rather than return sampled geometry.
$failed = false;
try { load_mesh_for_viewer($tmp, 'stl', 100000); } catch (RuntimeException $e) { $failed = str_contains($e->getMessage(), 'interactive viewer limit'); }
viewer_assert($failed, 'Viewer did not reject over-limit geometry safely.');
$matrix = matrix_from_3mf_transform('1 0 0 0 1 0 0 0 1 10 20 30');
$webgl = matrix_to_webgl_columns($matrix);
viewer_assert(count($webgl) === 16 && abs((float)$webgl[12] - 10.0) < 0.001 && abs((float)$webgl[13] - 20.0) < 0.001 && abs((float)$webgl[14] - 30.0) < 0.001, '3MF instance matrix was not converted to WebGL column-major layout.');
@unlink($tmp);
echo "Viewer triangle-limit tests passed.\n";
