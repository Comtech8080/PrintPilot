<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/trash.php';
require_once __DIR__ . '/../src/categories.php';
require_once __DIR__ . '/../src/folder_properties.php';
function expect(bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); }
$base = sys_get_temp_dir() . '/printpilot-copy-' . bin2hex(random_bytes(6));
mkdir($base); mkdir($base . '/source'); mkdir($base . '/target');
mkdir($base . '/source/Folder!'); mkdir($base . '/source/Folder!/Nested');
file_put_contents($base . '/source/Folder!/one.txt', 'one');
file_put_contents($base . '/source/Folder!/Nested/two.txt', 'second');
function db_one(string $sql, array $params): ?array {
    global $base;
    if (str_contains($sql, 'SELECT mf.*, m.library_id')) return ['id'=>10,'library_id'=>1,'relative_path'=>'Folder!/one.txt','filename'=>'one.txt','mode'=>'managed','source_sha512'=>null,'media_type'=>'text/plain','external_metadata'=>[]];
    if (str_contains($sql, 'SELECT * FROM models')) { expect($params['library_id']===2,'File target library mismatch'); return ['id'=>20,'relative_path'=>'Folder!']; }
    if (str_contains($sql, 'INSERT INTO model_files')) { expect($params['model_id']===20,'Wrong destination model'); return ['id'=>30]; }
    if (str_contains($sql, 'SELECT c.*, l.mode')) return ['id'=>1, 'library_id'=>1, 'relative_path'=>'Folder!', 'name'=>'Folder!', 'mode'=>'managed'];
    if (str_contains($sql, 'FROM libraries')) return ['id'=>$params['id'], 'root_path'=>$base . ($params['id'] === 1 ? '/source' : '/target')];
    if (str_contains($sql, 'INSERT INTO categories')) { expect($params['library_id']===2, 'Wrong destination library'); return ['id'=>2]; }
    return null;
}
function image_extensions(): array { return ['png']; }
function db_execute(string $sql, array $params): void { expect(str_contains($sql, 'file_filament_usage'), 'Unexpected metadata write'); }
function queue_library_scan(int $id): void { expect($id===2, 'Wrong library queued'); }
try {
    $result=copy_category_folder(1, '', 2);
    expect($result['destination_path']==='Folder!', 'Wrong target path');
    foreach (['one.txt'=>'one','Nested/two.txt'=>'second'] as $file=>$value) {
        expect(file_get_contents($base.'/source/Folder!/'.$file)===$value, 'Copy removed source');
        expect(file_get_contents($base.'/target/Folder!/'.$file)===$value, 'Copy changed content');
    }
    $properties=folder_properties($base.'/target/Folder!');
    expect($properties['files']===2 && $properties['folders']===1 && $properties['size']===9, 'Wrong recursive totals');
    expect($properties['direct_files']===1 && $properties['direct_size']===3, 'Wrong direct folder totals');
    expect(!$properties['partial'], 'Unexpected partial totals');
    $fileCopy=copy_model_file(10, '', 20, 'rename', 2);
    expect($fileCopy['destination_model_id']===20 && file_get_contents($base.'/target/'.$fileCopy['destination_path'])==='one', 'Cross-library file copy failed');
    expect(file_get_contents($base.'/source/Folder!/one.txt')==='one', 'Cross-library file source changed');
    expect(folder_properties($base.'/target/Folder!',1)['partial'], 'Unmarked scan limit');
    copy_path_recursive($base.'/source/Folder!/one.txt', $base.'/target/single.txt');
    expect(is_file($base.'/source/Folder!/one.txt'), 'Single file copy removed source');
    try { copy_path_recursive($base.'/source/Folder!', $base.'/source/Folder!/Nested/Bad'); throw new LogicException('Allowed self-copy'); }
    catch (RuntimeException $e) { expect(!($e instanceof LogicException), 'Self copy guard failed'); }
    move_path_atomic_or_copy($base.'/target/single.txt', $base.'/target/moved.txt');
    expect(!file_exists($base.'/target/single.txt') && file_get_contents($base.'/target/moved.txt')==='one', 'Move failed');
    echo "Cross-library folder copy, source preservation, nested content, properties, limits, self-copy guard and move tests passed.\n";
} finally { remove_path_recursive($base); }
