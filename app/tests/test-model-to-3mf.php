#!/usr/bin/env php
<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/bootstrap.php';

function assert_model_conversion(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$work = sys_get_temp_dir() . '/printpilot-model-conversion-' . bin2hex(random_bytes(6));
if (!mkdir($work, 0700, true) && !is_dir($work)) {
    throw new RuntimeException('Unable to create the model conversion test workspace.');
}
$binaryStl = $work . '/two-triangles.stl';
$asciiStl = $work . '/one-triangle.stl';
$threeMf = $work . '/two-triangles.3mf';
$asciiThreeMf = $work . '/one-triangle.3mf';
$stepPath = $work . '/fixture.step';
$stepStl = $work . '/step-output.stl';
$fakeGmsh = $work . '/gmsh';

try {
    $handle = fopen($binaryStl, 'wb');
    if (!is_resource($handle)) throw new RuntimeException('Unable to create the binary STL fixture.');
    fwrite($handle, str_pad('PrintPilot exact 3MF conversion fixture', 80, "\0"));
    fwrite($handle, pack('V', 2));
    fwrite($handle, pack('g12v', 0.0, 0.0, 1.0, 0.0, 0.0, 0.0, 1.0, 0.0, 0.0, 0.0, 1.0, 0.0, 0));
    fwrite($handle, pack('g12v', 0.0, 0.0, 1.0, 1.0, 0.0, 0.0, 1.0, 1.0, 0.0, 0.0, 1.0, 0.0, 0));
    fclose($handle);

    file_put_contents($asciiStl, <<<'STL'
solid test
 facet normal 0 0 1
  outer loop
   vertex 0 0 0
   vertex 2 0 0
   vertex 0 2 0
  endloop
 endfacet
endsolid test
STL);

    $binaryStats = model_conversion_stl_to_3mf($binaryStl, $threeMf, 'Two triangles', ['source_filename' => 'two-triangles.stl']);
    assert_model_conversion((int) $binaryStats['triangle_count'] === 2, 'Binary STL triangle count changed during conversion.');
    assert_model_conversion((int) $binaryStats['rejected_triangle_count'] === 0, 'Valid binary STL triangles were rejected.');
    $zip = new ZipArchive();
    assert_model_conversion($zip->open($threeMf, ZipArchive::RDONLY) === true, 'Generated 3MF could not be opened as an OPC package.');
    assert_model_conversion($zip->locateName('[Content_Types].xml') !== false, 'Generated 3MF is missing content types.');
    assert_model_conversion($zip->locateName('_rels/.rels') !== false, 'Generated 3MF is missing package relationships.');
    assert_model_conversion($zip->locateName('3D/3dmodel.model') !== false, 'Generated 3MF is missing its model document.');
    $modelXml = (string) $zip->getFromName('3D/3dmodel.model');
    $zip->close();
    assert_model_conversion(substr_count($modelXml, '<triangle ') === 2, 'Generated 3MF triangle table is incomplete.');
    assert_model_conversion(substr_count($modelXml, '<vertex ') === 6, 'Generated 3MF vertex table is incomplete.');
    $loaded = load_mesh($threeMf, '3mf', 10);
    assert_model_conversion((int) $loaded['triangle_count'] === 2, 'PrintPilot could not read its generated 3MF.');

    $asciiStats = model_conversion_stl_to_3mf($asciiStl, $asciiThreeMf, 'ASCII triangle');
    assert_model_conversion((int) $asciiStats['triangle_count'] === 1, 'ASCII STL was not converted to 3MF.');
    assert_model_conversion((string) $asciiStats['source_encoding'] === 'ascii', 'ASCII STL encoding was not detected.');

    file_put_contents($stepPath, "ISO-10303-21;\nEND-ISO-10303-21;\n");
    file_put_contents($fakeGmsh, <<<'SH'
#!/bin/sh
output=''
while [ "$#" -gt 0 ]; do
  if [ "$1" = '-o' ]; then
    shift
    output="$1"
  fi
  shift
done
[ -n "$output" ] || exit 2
cp "$PRINTPILOT_TEST_STL" "$output"
SH);
    chmod($fakeGmsh, 0700);
    $_ENV['GMSH_BIN'] = $fakeGmsh;
    $_ENV['PRINTPILOT_TEST_STL'] = $binaryStl;
    $stepResult = model_conversion_step_to_stl($stepPath, $stepStl, 'fine', 30);
    assert_model_conversion(is_file($stepStl), 'STEP triangulation did not create an STL.');
    assert_model_conversion((float) $stepResult['mesh_size_scale'] === 0.5, 'Fine STEP detail scale is incorrect.');

    fwrite(STDOUT, "STL and STEP to 3MF conversion tests passed.\n");
} finally {
    try { remove_path_recursive($work); } catch (Throwable) {}
}
