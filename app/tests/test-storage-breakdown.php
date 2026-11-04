<?php
declare(strict_types=1);
require_once __DIR__.'/../src/storage_breakdown.php';
function verify(bool $ok,string $message):void { if(!$ok)throw new RuntimeException($message); }
$base=sys_get_temp_dir().'/printpilot-breakdown-'.bin2hex(random_bytes(5));
mkdir($base);mkdir($base.'/nested');file_put_contents($base.'/nested/file',str_repeat('x',10000));
try {
    $locations=[['label'=>'Data','path'=>$base],['label'=>'Library','path'=>$base.'/nested']];
    $result=storage_breakdown($locations,1000000);
    verify(array_sum(array_column($result['segments'],'bytes'))===1000000.0,'Totals must reconcile');
    verify($result['segments'][0]['label']==='Library','Nested library should own its files');
    $single=storage_breakdown([['label'=>'Data','path'=>$base]],1000000);
    verify($single['segments'][0]['bytes']===$result['segments'][0]['bytes']+$result['segments'][1]['bytes'],'Overlapping roots counted twice');
    $limited=storage_breakdown($locations,1000000,0);
    verify($limited['partial'] && array_sum(array_column($limited['segments'],'bytes'))===1000000.0,'Partial totals must reconcile');
    $small=storage_breakdown($locations,1);
    verify(array_sum(array_column($small['segments'],'bytes'))===1.0,'Cannot exceed filesystem usage');
    echo "Storage breakdown tests passed: overlapping paths, residual totals, limits and capacity bounds.\n";
} finally { unlink($base.'/nested/file');rmdir($base.'/nested');rmdir($base); }
