<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/filament_usage.php';
function expect(bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); }
$usage = filament_from_gcode("; filament used [g] = 4.5, 2.5\n; total filament used [g] = 8.25\n; filament used [mm] = 1000, 500\n");
expect($usage['grams'] === 8.25 && $usage['meters'] === 1.5, 'Totals or unit conversion failed');
expect(filament_from_gcode('; filament used [g] = 4.5, 2.5')['grams'] === 7.0, 'Multi-extruder sum failed');
expect(filament_from_gcode('; total filament weight [g] : 3.73,8.77')['grams'] === 12.5, 'Bambu weight failed');
expect(filament_from_gcode(';Filament used: 1.25m')['meters'] === 1.25, 'Length-only failed');
expect(filament_from_gcode(';Filament used: 1.25m')['grams'] === null, 'Invented weight from length');
expect(filament_from_gcode('; filament used [g] = -3')['grams'] === null, 'Negative accepted');
expect(filament_from_gcode('; filament used [g] = 0')['grams'] === 0.0, 'Zero lost');
$xml = '<config><plate><filament used_g="10" used_m="3"/><filament used_g="2.5" used_m="1"/></plate><plate><filament used_g="5" used_m="2"/></plate></config>';
$usage = filament_from_slice_info($xml);
expect($usage['grams'] === 17.5 && $usage['meters'] === 6.0, 'All-plate totals failed');
expect(filament_from_slice_info('<config><filament used_g="2"/><filament/></config>')['grams'] === null, 'Partial estimate shown as complete');
expect(filament_from_slice_info('<!DOCTYPE test [<!ENTITY x "99">]><config/>')['grams'] === null, 'DTD accepted');
$dir = sys_get_temp_dir() . '/printpilot-filament-' . bin2hex(random_bytes(5)); mkdir($dir);
try {
    file_put_contents($dir.'/test.gcode', str_repeat("G1 X1 Y1\n",100000) . "; filament used [g] = 23.5\n");
    expect(automatic_filament_usage($dir.'/test.gcode','gcode')['grams'] === 23.5, 'Bounded footer read failed');
    expect(automatic_filament_usage($dir.'/test.gcode','stl')['grams'] === null, 'Unsliced model invented usage');
    $zip = new ZipArchive(); $zip->open($dir.'/test.3mf', ZipArchive::CREATE); $zip->addFromString('Metadata/slice_info.config',$xml); $zip->close();
    expect(automatic_filament_usage($dir.'/test.3mf','3mf')['grams'] === 17.5, '3MF detection failed');
} finally { foreach (glob($dir.'/*') as $file) unlink($file); rmdir($dir); }
function db_one(string $sql, array $params): ?array { return ['grams'=>'42.125']; }
expect(file_filament_usage(['id'=>1]) === ['grams'=>42.125,'meters'=>null,'source'=>'Manual estimate'], 'Manual override did not take precedence');
echo "Filament tests passed: totals, multiple extruders/plates, units, zero, unknowns, bounded reads, 3MF and manual override.\n";
