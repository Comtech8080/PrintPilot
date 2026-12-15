<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/geometry.php';
if (!extension_loaded('gd')) { echo "GD unavailable; skipping preview pixel test.\n"; exit(0); }
$image = imagecreatetruecolor(16, 16);
$front = [[1,1,1],[14,1,1],[1,14,1]];
$back = [[1,1,5],[14,1,5],[1,14,5]];
foreach ([false,true] as $reverse) {
    $depth = array_fill(0,256,INF);
    imagefill($image,0,0,0);
    if ($reverse) {
        rasterize_preview_triangle($image,$depth,16,16,$front,0x123456);
        rasterize_preview_triangle($image,$depth,16,16,$back,0xabcdef);
    } else {
        rasterize_preview_triangle($image,$depth,16,16,$back,0xabcdef);
        rasterize_preview_triangle($image,$depth,16,16,$front,0x123456);
    }
    if (imagecolorat($image,3,3)!==0x123456 || imagecolorat($image,15,15)!==0) throw new RuntimeException('Thumbnail depth test failed');
}
echo "Thumbnail depth occlusion passed.\n";
