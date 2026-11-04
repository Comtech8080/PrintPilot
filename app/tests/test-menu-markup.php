<?php
declare(strict_types=1);
$source=file_get_contents(__DIR__.'/../public/index.php');
$start=strpos($source,'<summary>View</summary>');$end=strpos($source,'</details>',$start);
if(!str_contains(substr($source,$start,$end-$start),'file-column-picker')) throw new RuntimeException('Column picker is not inside View.');
$start=strpos($source,'data-file-manager-ui-alert');$end=strpos($source,'</div>',$start);
if(str_contains(substr($source,$start,$end-$start),'file-column-picker')) throw new RuntimeException('Column picker is hidden in the recovery banner.');
if(!str_contains($source,'assets/file-manager-menus.js')) throw new RuntimeException('Menu controller is not loaded.');
echo "Production menu markup checks passed.\n";
