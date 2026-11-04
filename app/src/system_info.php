<?php
declare(strict_types=1);
require_once __DIR__ . '/storage_breakdown.php';

function system_memory_info(string $text): array
{
    $values=[];
    foreach (explode("\n",$text) as $line) if(preg_match('/^(\w+):\s+(\d+)\s+kB/', $line,$m)) $values[$m[1]]=(int)$m[2]*1024;
    $total=$values['MemTotal']??null; $available=$values['MemAvailable']??null;
    return ['total'=>$total,'available'=>$available,'used'=>$total!==null && $available!==null ? max(0,$total-$available):null,
        'swap_total'=>$values['SwapTotal']??null,'swap_free'=>$values['SwapFree']??null];
}

function system_drive_info(array $locations): array
{
    $drives=[];
    foreach($locations as $label=>$path) {
        $real=realpath($path);
        $stat=$real!==false ? @stat($real):false;
        $key=$stat!==false && PHP_OS_FAMILY==='Linux' ? 'device:'.$stat['dev'] : 'path:'.$path;
        if(isset($drives[$key])) { $drives[$key]['locations'][]=['label'=>$label,'path'=>$path]; continue; }
        $total=$real!==false ? @disk_total_space($real):false;
        $free=$real!==false ? @disk_free_space($real):false;
        $drives[$key]=['name'=>$label,'locations'=>[['label'=>$label,'path'=>$path]],'total'=>$total===false?null:$total,
            'free'=>$free===false?null:$free,'used'=>$total===false || $free===false ? null:max(0,$total-$free),
            'writable'=>$real!==false && is_writable($real),'available'=>$real!==false && $total!==false && $free!==false];
    }
    foreach ($drives as &$drive) if ($drive['available']) $drive['breakdown']=storage_breakdown($drive['locations'],(float)$drive['used']);
    unset($drive);
    return array_values($drives);
}

function system_timer_info(): array
{
    $names=['printpilot-health.timer','printpilot-scanner.timer','printpilot-backup.timer'];
    $states=array_fill_keys($names,'Unavailable');
    if(!is_executable('/usr/bin/systemctl') || !function_exists('proc_open')) return $states;
    $process=@proc_open(['/usr/bin/systemctl','show','--no-pager','--property=Id,ActiveState,SubState',...$names],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if(!is_resource($process)) return $states;
    fclose($pipes[0]);stream_set_blocking($pipes[1],false);stream_set_blocking($pipes[2],false);
    $output='';$start=microtime(true);
    do {
        $output.=stream_get_contents($pipes[1]); stream_get_contents($pipes[2]);
        $running=proc_get_status($process)['running'];
        if(!$running) break;
        usleep(10000);
    } while(microtime(true)-$start<1.5);
    if($running) proc_terminate($process);
    $output.=stream_get_contents($pipes[1]);fclose($pipes[1]);fclose($pipes[2]);proc_close($process);
    if($running) return $states;
    foreach(preg_split('/\n\s*\n/',trim($output)) as $block) {
        $fields=[];foreach(explode("\n",$block) as $line) { $pair=explode('=',$line,2);if(count($pair)===2)$fields[$pair[0]]=$pair[1]; }
        if(isset($states[$fields['Id']??'']) && isset($fields['ActiveState'])) $states[$fields['Id']]=$fields['ActiveState'].(isset($fields['SubState'])?' · '.$fields['SubState']:'');
    }
    return $states;
}

function collect_system_info(): array
{
    $memory=system_memory_info((string)@file_get_contents('/proc/meminfo'));
    $uptimeText=(string)@file_get_contents('/proc/uptime');
    $uptime=preg_match('/^([0-9.]+)/',$uptimeText,$m)?(int)(float)$m[1]:null;
    $cpuText=(string)@file_get_contents('/proc/cpuinfo');
    $cores=preg_match_all('/^processor\s*:/m',$cpuText) ?: null;
    $cpu=preg_match('/^model name\s*:\s*(.+)$/m',$cpuText,$m)?trim($m[1]):null;
    $osText=(string)@file_get_contents('/etc/os-release');
    $os=preg_match('/^PRETTY_NAME=(.+)$/m',$osText,$m)?trim($m[1],"\"'\r "):php_uname('s');
    $db=['status'=>'Unavailable','version'=>null,'size'=>null,'latency_ms'=>null];
    try {
        $start=microtime(true);$row=db_one("SELECT current_setting('server_version') AS version, pg_database_size(current_database()) AS size");
        $db=['status'=>'Connected','version'=>$row['version'],'size'=>(int)$row['size'],'latency_ms'=>round((microtime(true)-$start)*1000,1)];
    } catch(Throwable $e) { $db['status']='Check failed'; }
    $locations=['System filesystem'=>DIRECTORY_SEPARATOR,'PrintPilot data'=>app_data_dir(), 'Backups'=>env_value('BACKUP_DIR','/var/backups/printpilot') ?: '/var/backups/printpilot'];
    $counts=null;
    try {
        foreach(db_all('SELECT id, name, root_path FROM libraries ORDER BY id') as $library) $locations['Library: '.$library['name'].' (#'.$library['id'].')']=$library['root_path'];
        $counts=db_one('SELECT (SELECT COUNT(*) FROM libraries) AS libraries, (SELECT COUNT(*) FROM models WHERE missing_at IS NULL) AS models, (SELECT COUNT(*) FROM model_files WHERE missing_at IS NULL) AS files');
    } catch(Throwable $e) {}
    $load=function_exists('sys_getloadavg')?sys_getloadavg():false;
    return ['version'=>app_version(),'hostname'=>gethostname()?:'Unavailable','os'=>$os,'kernel'=>php_uname('r'),'architecture'=>php_uname('m'),
        'php_version'=>PHP_VERSION,'cpu'=>$cpu,'cores'=>$cores,'load'=>$load===false?null:$load,'uptime_seconds'=>$uptime,
        'memory'=>$memory,'database'=>$db,'drives'=>system_drive_info($locations),'timers'=>system_timer_info(),'counts'=>$counts,
        'data_writable'=>is_dir(app_data_dir()) && is_writable(app_data_dir()),'checked_at'=>gmdate('c')];
}
