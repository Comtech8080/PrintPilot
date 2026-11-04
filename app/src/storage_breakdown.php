<?php
declare(strict_types=1);

// Bound each refresh; anything not measured remains in the residual category.
function storage_breakdown(array $locations, float $used, int $maxEntries = 100000, float $maxSeconds = 2): array
{
    $roots=[]; $segments=[]; $seen=[]; $partial=false; $entries=0; $started=microtime(true);
    foreach ($locations as $location) {
        if ($location['label']==='System filesystem') continue;
        $path=realpath($location['path']);
        if ($path!==false) $roots[]=['label'=>$location['label'],'path'=>$path];
        else $partial=true;
    }
    // The most specific location owns overlapping paths and shared hard links.
    usort($roots, fn($a,$b)=>strlen($b['path'])<=>strlen($a['path']));
    $claimed=[]; $remaining=max(0,$used);
    foreach ($roots as $root) {
        $bytes=0; $pending=[$root['path']]; $device=@stat($root['path']);
        while ($pending) {
            if (++$entries>$maxEntries || microtime(true)-$started>$maxSeconds) { $partial=true; break; }
            $path=array_pop($pending);
            if (is_link($path)) continue;
            foreach ($claimed as $prior) if ($path===$prior || str_starts_with($path,$prior.DIRECTORY_SEPARATOR)) continue 2;
            $stat=@lstat($path);
            if ($stat===false) { $partial=true; continue; }
            if ($device!==false && $stat['dev']!==$device['dev']) continue;
            $key=$stat['dev'].':'.$stat['ino'];
            if (isset($seen[$key])) continue;
            $seen[$key]=true;
            if (!isset($stat['blocks']) || $stat['blocks']<0) { $partial=true; }
            else $bytes+=$stat['blocks']*512;
            if (is_dir($path)) {
                try { foreach (new FilesystemIterator($path,FilesystemIterator::SKIP_DOTS) as $item) {
                    if (count($pending)+$entries>$maxEntries || microtime(true)-$started>$maxSeconds) { $partial=true; break; }
                    $pending[]=$item->getPathname();
                } }
                catch (UnexpectedValueException $e) { $partial=true; }
            }
        }
        $claimed[]=$root['path'];
        if ($bytes>$remaining) $partial=true;
        $bytes=min($remaining,$bytes); $remaining-=$bytes;
        $segments[]=['label'=>$root['label'],'bytes'=>$bytes];
    }
    $segments[]=['label'=>'Other system / unmeasured usage','bytes'=>$remaining];
    return ['segments'=>$segments,'partial'=>$partial];
}
