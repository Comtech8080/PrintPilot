<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/geometry.php';
require_once __DIR__ . '/../src/filament_estimate.php';
function expect(bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); }
$v=[[0,0,0],[20,0,0],[20,20,0],[0,20,0],[0,0,20],[20,0,20],[20,20,20],[0,20,20]];
$faces=[[0,2,1],[0,3,2],[4,5,6],[4,6,7],[0,1,5],[0,5,4],[3,7,6],[3,6,2],[0,4,7],[0,7,3],[1,2,6],[1,6,5]];
$triangles=array_map(static fn($f)=>mesh_triangle($v[$f[0]],$v[$f[1]],$v[$f[2]]),$faces);
$result=estimate_mesh_filament(['triangles'=>$triangles]);
expect(abs($result['volume_mm3']-8000)<0.00001,'Cube volume failed');
expect(abs($result['grams']-3.51168)<0.00001,'15% infill and shell calculation failed');
$moved=$triangles; foreach($moved as &$t) for($i=0;$i<9;$i++) $t[$i]+=100000; unset($t);
expect(abs(estimate_mesh_filament(['triangles'=>$moved])['grams']-$result['grams'])<0.00001,'Translation changed estimate');
$reversed=array_map(static fn($t)=>mesh_triangle(array_slice($t,0,3),array_slice($t,6,3),array_slice($t,3,3)),$triangles);
expect(abs(estimate_mesh_filament(['triangles'=>$reversed])['grams']-$result['grams'])<0.00001,'Reversed winding changed estimate');
expect(estimate_mesh_filament(['triangles'=>array_slice($triangles,1)])['grams']===null,'Open mesh estimated');
expect(estimate_mesh_filament(['triangles'=>$triangles,'decimated'=>true])['grams']===null,'Sampled mesh estimated');
$invalid=$triangles;$invalid[0]=$reversed[0];
expect(estimate_mesh_filament(['triangles'=>$invalid])['grams']===null,'Inconsistent winding estimated');
$cache = null; $writes = 0;
function db_one(string $sql, array $params): ?array { global $cache; return $cache !== null && $cache['fingerprint'] === $params['fingerprint'] ? ['estimate'=>$cache['estimate']] : null; }
function db_execute(string $sql, array $params): void { global $cache,$writes; $cache=$params; $writes++; }
$path = tempnam(sys_get_temp_dir(), 'pp-estimate-');
try {
    $stl="solid cube\n";
    foreach ($triangles as $t) { $stl.="facet normal 0 0 0\nouter loop\n"; for($i=0;$i<9;$i+=3) $stl.="vertex {$t[$i]} {$t[$i+1]} {$t[$i+2]}\n"; $stl.="endloop\nendfacet\n"; }
    file_put_contents($path,$stl."endsolid cube\n");
    $file=['id'=>1,'extension'=>'stl'];
    expect(abs(generated_filament_usage($file,$path)['grams']-3.51168)<0.00001,'STL fallback failed');
    generated_filament_usage($file,$path); expect($writes===1,'Cache not reused');
    file_put_contents($path,"\n",FILE_APPEND); clearstatcache(true,$path);
    generated_filament_usage($file,$path); expect($writes===2,'Changed file did not invalidate cache');
} finally { unlink($path); }
echo "15% filament estimate tests passed: cube volume/weight, translation, winding, open and sampled meshes.\n";
