<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/system_info.php';
function expect(bool $value,string $message):void{if(!$value)throw new RuntimeException($message);}
$memory=system_memory_info("MemTotal: 1000 kB\nMemAvailable: 400 kB\nMemFree: 100 kB\nSwapTotal: 200 kB\nSwapFree: 150 kB\n");
expect($memory['total']===1024000 && $memory['used']===614400 && $memory['available']===409600,'Memory accounting failed');
expect($memory['swap_total']===204800 && $memory['swap_free']===153600,'Swap accounting failed');
$missing=system_memory_info('');expect($missing['used']===null && $missing['total']===null,'Missing memory was treated as zero');
$drives=system_drive_info(['Present'=>__DIR__,'Missing'=>__DIR__.'/not-a-real-disk-'.bin2hex(random_bytes(4))]);
expect(count($drives)===2 && $drives[0]['available'] && !$drives[1]['available'],'Drive availability failed');
expect($drives[1]['free']===null && $drives[1]['total']===null,'Missing drive totals were invented');
expect(abs($drives[0]['total']-$drives[0]['used']-$drives[0]['free'])<1,'Drive accounting failed');
if(PHP_OS_FAMILY==='Linux')expect(count(system_drive_info(['A'=>__DIR__,'B'=>dirname(__DIR__)]))===1,'Same filesystem not grouped');
echo "System information tests passed: memory, swap, unavailable metrics and drive accounting.\n";
