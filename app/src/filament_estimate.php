<?php
declare(strict_types=1);

function estimate_mesh_filament(array $mesh): array
{
    $none = ['grams'=>null, 'meters'=>null, 'source'=>'Not available'];
    $triangles = $mesh['triangles'] ?? [];
    if (!$triangles || !empty($mesh['decimated']) || count($triangles) > 50000) return $none;
    $edges = []; $parents = []; $volumes = []; $area = 0.0;
    $origin = array_slice($triangles[0], 0, 3);
    $find = static function (int $id) use (&$parents): int {
        while ($parents[$id] !== $id) { $parents[$id] = $parents[$parents[$id]]; $id = $parents[$id]; }
        return $id;
    };
    foreach ($triangles as $i => $t) {
        $parents[$i] = $i;
        $a = array_slice($t, 0, 3); $b = array_slice($t, 3, 3); $c = array_slice($t, 6, 3);
        foreach (array_merge($a,$b,$c) as $coordinate) if (!is_finite((float)$coordinate)) return $none;
        $area += vector_length(vector_cross(vector_subtract($b,$a),vector_subtract($c,$a))) / 2;
        $x = vector_subtract($a,$origin); $cross = vector_cross(vector_subtract($b,$origin),vector_subtract($c,$origin));
        $volumes[$i] = ($x[0]*$cross[0]+$x[1]*$cross[1]+$x[2]*$cross[2])/6;
        $keys = array_map(static fn($v) => implode(',',array_map(static fn($n)=>sprintf('%.6F', abs($n)<0.0000005?0:$n),$v)),[$a,$b,$c]);
        foreach ([[0,1],[1,2],[2,0]] as [$u,$v]) {
            if ($keys[$u] === $keys[$v]) return $none;
            $forward = strcmp($keys[$u],$keys[$v]) < 0;
            $key = $forward ? $keys[$u].'|'.$keys[$v] : $keys[$v].'|'.$keys[$u];
            if (!isset($edges[$key])) $edges[$key] = [$i,1,$forward?1:-1];
            else {
                $edges[$key][1]++; $edges[$key][2] += $forward?1:-1;
                $parents[$find($i)] = $find($edges[$key][0]);
            }
        }
    }
    foreach ($edges as $edge) if ($edge[1] !== 2 || $edge[2] !== 0) return $none;
    $components = [];
    foreach ($volumes as $i=>$value) { $root=$find($i); $components[$root]=($components[$root]??0)+$value; }
    $positive = $negative = false;
    foreach ($components as $value) { if ($value>0.000001) $positive=true; if ($value< -0.000001) $negative=true; }
    // Opposite-wound shells may be cavities or inconsistent solids; do not guess.
    if ($positive && $negative) return $none;
    $volume = abs(array_sum($components));
    if (!is_finite($volume) || $volume <= 0.000001 || !is_finite($area)) return $none;
    $shell = min($volume, $area * 0.8);
    $grams = ($shell + ($volume-$shell)*0.15) / 1000 * 1.24;
    if (!is_finite($grams) || $grams > 1000000) return $none;
    return ['grams'=>$grams,'meters'=>null,'source'=>'Approximate · 15% infill, PLA',
        'assumptions'=>'15% infill; assumed PLA density 1.24 g/cm³; approximate 0.8 mm shell; millimetres for STL/OBJ/PLY. Excludes supports, brim and purge waste. Not a slicer calculation.',
        'volume_mm3'=>$volume];
}

function generated_filament_usage(array $file, string $path): array
{
    $none=['grams'=>null,'meters'=>null,'source'=>'Not available'];
    if (!in_array(strtolower($file['extension']),['stl','obj','3mf','ply'],true)) return $none;
    if (!is_file($path) || filesize($path)>33554432) return $none;
    $fingerprint = '15pla-v1:' . ($file['sha256']??'') . ':' . filesize($path) . ':' . filemtime($path);
    $cached=db_one('SELECT estimate FROM filament_estimate_cache WHERE model_file_id = :id AND fingerprint = :fingerprint',['id'=>(int)$file['id'],'fingerprint'=>$fingerprint]);
    if ($cached !== null) { $value=json_decode((string)$cached['estimate'],true); if(is_array($value)) return $value; }
    try { $result=estimate_mesh_filament(load_mesh_for_viewer($path,strtolower($file['extension']),50000)); }
    catch (Throwable $e) { $result=$none; }
    if ($result['grams'] === null) $result['assumptions']='Could not safely estimate this model: it may be open, inconsistently wound, unsupported, or above the 50,000-triangle / 32 MB quick-estimate limit. Slice it or enter grams manually.';
    db_execute('INSERT INTO filament_estimate_cache (model_file_id,fingerprint,estimate) VALUES (:id,:fingerprint,CAST(:estimate AS jsonb)) ON CONFLICT (model_file_id) DO UPDATE SET fingerprint=EXCLUDED.fingerprint,estimate=EXCLUDED.estimate,updated_at=NOW()', ['id'=>(int)$file['id'],'fingerprint'=>$fingerprint,'estimate'=>json_encode($result,JSON_THROW_ON_ERROR)]);
    return $result;
}
