<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/categories.php';
require_once __DIR__ . '/../src/models.php';
function expect(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
function slugify(string $name): string { return strtolower($name); }
function db_one(string $sql, array $params): ?array {
    global $base, $row;
    if (str_contains($sql, 'FROM libraries')) return ['root_path'=>$base];
    if (str_contains($sql, 'COUNT(*)')) return ['total'=>1];
    return $row;
}
function db_execute(string $sql, array $params): int {
    global $row;
    if (str_contains($sql, 'UPDATE model_files')) {
        $row['filename']=$params['filename']; $row['relative_path']=$params['path'];
    } elseif (str_contains($sql, 'UPDATE models')) {
        $row['model_path']=$params['path'];
    }
    return 1;
}
function db_transaction(callable $callback): mixed { return $callback(); }
$base=sys_get_temp_dir().'/pp-rename-'.bin2hex(random_bytes(6));
mkdir($base); mkdir($base.'/Folder!'); mkdir($base.'/Folder!/Nested');
try {
    foreach ([
        ['Folder!/Old.stl','@file/Folder!/Old.stl','New.stl','Folder!/New.stl','@file/Folder!/New.stl'],
        ['Root.stl','@root/Root','root.stl','root.stl','@root/root'],
        ['Folder!/Nested/Part.stl','Folder!','Other.stl','Folder!/Nested/Other.stl','Folder!'],
    ] as [$source,$model,$name,$target,$expectedModel]) {
        file_put_contents($base.'/'.$source,'contents');
        $row=['id'=>7,'model_id'=>8,'library_id'=>1,'mode'=>'managed','filename'=>basename($source),'relative_path'=>$source,'model_path'=>$model];
        rename_model_file(7,$name);
        expect(!file_exists($base.'/'.$source) && file_get_contents($base.'/'.$target)==='contents','Disk rename failed');
        expect($row['relative_path']===$target && $row['model_path']===$expectedModel && $row['id']===7,'Index mismatch');
    }
    echo "File rename tests passed.\n";
} finally {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
        if ($entry->isDir()) rmdir($entry->getPathname()); else unlink($entry->getPathname());
    }
    rmdir($base);
}
