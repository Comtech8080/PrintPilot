<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/models.php';
require_once __DIR__ . '/../src/layerling.php';

function assert_true(bool $value, string $message): void { if (!$value) throw new RuntimeException($message); }
assert_true(in_array('lyl', allowed_model_extensions(), true), 'LYL is not an allowed model extension.');
assert_true(mime_for_extension('lyl') === 'application/x-layerling-design', 'LYL MIME type is incorrect.');
$dir = sys_get_temp_dir() . '/printpilot-lyl-' . bin2hex(random_bytes(4));
mkdir($dir, 0770, true); mkdir($dir . '/.thumbnails', 0770, true);
file_put_contents($dir . '/example.lyl', json_encode(['name'=>'Example','version'=>'1','thumbnail'=>'data:image/png;base64,' . base64_encode("\x89PNG\r\n\x1a\nTEST")]));
$embedded = layerling_embedded_preview($dir . '/example.lyl');
assert_true(is_array($embedded) && ($embedded['mime'] ?? '') === 'image/png', 'Embedded LYL preview was not detected.');
file_put_contents($dir . '/.thumbnails/example.png', "\x89PNG\r\n\x1a\nSIDE");
$sidecar = layerling_preview_sidecar($dir . '/example.lyl');
assert_true(is_array($sidecar) && ($sidecar['source'] ?? '') === 'sidecar', 'Layerling sidecar thumbnail was not detected.');
@unlink($dir . '/.thumbnails/example.png');
file_put_contents($dir . '/.thumbnails/Example%20Design.lyl.webp', 'RIFFTESTWEBP');
file_put_contents($dir . '/Example Design.lyl', '{}');
$variant = layerling_preview_sidecar($dir . '/Example Design.lyl');
assert_true(is_array($variant) && ($variant['source'] ?? '') === 'sidecar', 'Layerling encoded thumbnail name was not detected.');
@unlink($dir . '/.thumbnails/Example%20Design.lyl.webp');
@unlink($dir . '/Example Design.lyl');

file_put_contents($dir . '/geometry.lyl', json_encode([
    'name' => 'Geometry Test',
    'objects' => [
        ['type'=>'box','position'=>['x'=>0,'y'=>0,'z'=>5],'size'=>['x'=>40,'y'=>20,'z'=>10]],
        ['type'=>'box','position'=>['x'=>25,'y'=>0,'z'=>10],'dimensions'=>['width'=>10,'depth'=>10,'height'=>20]],
    ],
]));
$generated = layerling_generated_preview($dir . '/geometry.lyl');
assert_true(is_array($generated) && ($generated['source'] ?? '') === 'generated', 'Standalone LYL geometry preview was not generated.');
assert_true(str_contains((string)($generated['bytes'] ?? ''), 'Geometry Test') || str_contains((string)($generated['bytes'] ?? ''), 'geometry'), 'Generated LYL SVG is missing identifying text.');
assert_true(str_contains((string)($generated['bytes'] ?? ''), 'detected objects'), 'Generated LYL SVG is missing object metadata.');

// Modern Layerling container regression: ZIP + project.json + LYLMSH1 mesh.
$meshPositions = [0.0,0.0,0.0, 20.0,0.0,0.0, 0.0,10.0,20.0];
$meshNormals = [0.0,1.0,0.0, 0.0,1.0,0.0, 0.0,1.0,0.0];
$meshBytes = "LYLMSH1\0" . pack('V2', count($meshPositions), count($meshNormals))
    . pack('e*', ...$meshPositions) . pack('e*', ...$meshNormals);
$decoded = layerling_decode_mesh_bytes($meshBytes);
assert_true(is_array($decoded) && ($decoded['triangle_count'] ?? 0) === 1, 'LYLMSH1 mesh payload was not decoded.');
$meshBytesWithoutNormals = "LYLMSH1\0" . pack('V2', count($meshPositions), 0) . pack('e*', ...$meshPositions);
$decodedWithoutNormals = layerling_decode_mesh_bytes($meshBytesWithoutNormals);
assert_true(is_array($decodedWithoutNormals) && ($decodedWithoutNormals['triangle_count'] ?? 0) === 1, 'LYLMSH1 mesh without stored normals was not decoded.');
$containerZip = $dir . '/container.zip';
$containerLyl = $dir . '/container.lyl';
$phar = new PharData($containerZip, 0, null, Phar::ZIP);
$assetPath = 'assets/derived-mesh/test.lylmesh';
$project = [
    'schema'=>'com.layerling.project', 'formatVersion'=>2, 'createdWithVersion'=>'1.125.0',
    'metadata'=>['projectName'=>'Container Test'], 'sceneStateId'=>'state-1',
    'assets'=>[['id'=>'derived-mesh-test','kind'=>'derived-mesh','path'=>$assetPath,'mediaType'=>'application/vnd.layerling.mesh']],
    'states'=>[['id'=>'state-1','nodes'=>[[
        'definition'=>['name'=>'Part','kind'=>'mesh','color'=>'#0ee2a0','x'=>0,'z'=>0,'width'=>20,'depth'=>20,'height'=>10,'rotation'=>0,'rotationX'=>0,'rotationZ'=>0,'elevation'=>0],
        'importedMesh'=>['meshAssetId'=>'derived-mesh-test','baseWidth'=>20,'baseDepth'=>20,'baseHeight'=>10,'triangleCount'=>1],
    ]]]],
];
$phar['project.json'] = json_encode($project, JSON_THROW_ON_ERROR);
$phar[$assetPath] = $meshBytes;
unset($phar);
rename($containerZip, $containerLyl);
$sceneGeometry = layerling_scene_geometry($containerLyl, 10);
assert_true(is_array($sceneGeometry) && ($sceneGeometry['triangle_count'] ?? 0) === 1 && ($sceneGeometry['object_count'] ?? 0) === 1, 'Modern LYL scene geometry was not decoded.');
$containerPreview = layerling_generated_preview($containerLyl);
assert_true(is_array($containerPreview) && ($containerPreview['source'] ?? '') === 'generated', 'Modern LYL container preview was not generated.');
assert_true(str_contains((string)($containerPreview['bytes'] ?? ''), 'Container Test'), 'Modern LYL preview did not use project metadata.');
assert_true(str_contains((string)($containerPreview['bytes'] ?? ''), '1 objects') && str_contains((string)($containerPreview['bytes'] ?? ''), '1 triangles'), 'Modern LYL preview did not render the active mesh scene.');
$containerMeta = layerling_basic_metadata($containerLyl);
assert_true(($containerMeta['design_name'] ?? '') === 'Container Test' && ($containerMeta['object_count'] ?? 0) === 1, 'Modern LYL metadata was not extracted.');
assert_true(($containerMeta['triangle_count'] ?? 0) === 1 && isset($containerMeta['dimensions_label']), 'Modern LYL geometry properties were not extracted.');
$legacyMeta = layerling_basic_metadata($dir . '/geometry.lyl');
assert_true(($legacyMeta['object_count'] ?? 0) === 2 && isset($legacyMeta['dimensions_label']), 'Legacy LYL properties were not extracted.');
@unlink($containerLyl);

// Grouped Layerling scenes contain both a completed parent-group mesh and the
// construction nodes used to create it. Only the top-level solid mesh belongs
// in the final preview; child nodes and standalone hole cutters are omitted.
$groupedZip = $dir . '/grouped.zip';
$groupedLyl = $dir . '/grouped.lyl';
$phar = new PharData($groupedZip, 0, null, Phar::ZIP);
$groupAsset = 'assets/derived-mesh/group.lylmesh';
$childAsset = 'assets/derived-mesh/child.lylmesh';
$holeAsset = 'assets/derived-mesh/hole.lylmesh';
$groupedProject = [
    'schema'=>'com.layerling.project', 'formatVersion'=>2, 'createdWithVersion'=>'1.125.0',
    'metadata'=>['projectName'=>'Grouped Test'], 'sceneStateId'=>'state-g',
    'assets'=>[
        ['id'=>'derived-mesh-group','kind'=>'derived-mesh','path'=>$groupAsset,'mediaType'=>'application/vnd.layerling.mesh'],
        ['id'=>'derived-mesh-child','kind'=>'derived-mesh','path'=>$childAsset,'mediaType'=>'application/vnd.layerling.mesh'],
        ['id'=>'derived-mesh-hole','kind'=>'derived-mesh','path'=>$holeAsset,'mediaType'=>'application/vnd.layerling.mesh'],
    ],
    'states'=>[['id'=>'state-g','nodes'=>[
        [
            'nodeId'=>'state-g/object/group', 'objectType'=>'group',
            'definition'=>['name'=>'Group','kind'=>'mesh','color'=>'#0ee2a0','x'=>0,'z'=>0,'width'=>20,'depth'=>20,'height'=>10,'elevation'=>0],
            'importedMesh'=>['meshAssetId'=>'derived-mesh-group','baseWidth'=>20,'baseDepth'=>20,'baseHeight'=>10,'triangleCount'=>1],
            'groupedShapeNodeIds'=>['state-g/object/group/child'],
        ],
        [
            'nodeId'=>'state-g/object/group/child', 'objectType'=>'imported',
            'definition'=>['name'=>'Child','kind'=>'mesh','color'=>'#ff0000','x'=>0,'z'=>0,'width'=>20,'depth'=>20,'height'=>10,'elevation'=>0],
            'importedMesh'=>['meshAssetId'=>'derived-mesh-child','baseWidth'=>20,'baseDepth'=>20,'baseHeight'=>10,'triangleCount'=>1],
        ],
        [
            'nodeId'=>'state-g/object/hole', 'objectType'=>'imported',
            'definition'=>['name'=>'Hole','kind'=>'mesh','color'=>'#000000','x'=>0,'z'=>0,'width'=>20,'depth'=>20,'height'=>10,'elevation'=>0,'hole'=>true],
            'importedMesh'=>['meshAssetId'=>'derived-mesh-hole','baseWidth'=>20,'baseDepth'=>20,'baseHeight'=>10,'triangleCount'=>1],
        ],
    ]]],
];
$phar['project.json'] = json_encode($groupedProject, JSON_THROW_ON_ERROR);
$phar[$groupAsset] = $meshBytes; $phar[$childAsset] = $meshBytes; $phar[$holeAsset] = $meshBytes;
unset($phar); rename($groupedZip, $groupedLyl);
$groupedGeometry = layerling_scene_geometry($groupedLyl, 10);
assert_true(is_array($groupedGeometry) && ($groupedGeometry['object_count'] ?? 0) === 1 && ($groupedGeometry['triangle_count'] ?? 0) === 1, 'Grouped LYL scene did not exclude child construction and hole nodes.');
@unlink($groupedLyl);

@unlink($dir . '/geometry.lyl');
@unlink($dir . '/.thumbnails/example.png'); @rmdir($dir . '/.thumbnails'); @unlink($dir . '/example.lyl'); @rmdir($dir);
echo "Layerling tests passed.\n";
