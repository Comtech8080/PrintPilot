<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/categories.php';
function check(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
foreach (['!', '! To Print', 'Favorites!', 'a!b', 'New Folder', ' leading', 'Café'] as $name) {
    check(category_folder_name($name) === $name, 'Name changed: ' . $name);
    check(normalize_library_relative_path('Models/' . $name) === 'Models/' . $name, 'Path changed');
}
$cases = [['', 'Please enter'], ['   ', 'Please enter'], ['bad.', 'period or space'], ['bad ', 'period or space']];
foreach (['\\', '/', ':', '*', '?', '"', '<', '>', '|', "\0", "\n"] as $char) $cases[] = ['a' . $char . 'b', 'cannot contain'];
foreach (['CON', 'prn', 'AUX', 'NUL.txt', 'COM1', 'com9.ext', 'LPT1', 'LPT9', 'COM¹'] as $name) $cases[] = [$name, 'reserved'];
foreach ($cases as [$name, $message]) {
    try { category_folder_name($name); throw new RuntimeException('Accepted invalid name: ' . $name); }
    catch (InvalidArgumentException $e) { check(str_contains($e->getMessage(), $message), $e->getMessage()); }
}
$root = sys_get_temp_dir() . '/printpilot-folders-' . bin2hex(random_bytes(5));
mkdir($root);
function db_one(string $sql, array $params): ?array {
    global $root;
    if (str_contains($sql, 'FROM libraries')) return ['id' => 1, 'root_path' => $root];
    if (str_contains($sql, 'INSERT INTO categories')) return ['id' => 1, 'relative_path' => $params['relative_path']];
    return null;
}
try {
    $folder = create_category_folder(1, '', '! To Print');
    check($folder['relative_path'] === '! To Print' && is_dir($root . '/! To Print'), 'Folder creation changed name');
    foreach (['! To Print', '! to print'] as $duplicate) {
        try { create_category_folder(1, '', $duplicate); throw new RuntimeException('Accepted duplicate'); }
        catch (InvalidArgumentException $e) { check(str_contains($e->getMessage(), 'already exists'), 'Wrong duplicate error'); }
    }
} finally {
    unlink($root . '/! To Print/.printpilot-category');
    rmdir($root . '/! To Print');
    rmdir($root);
}
echo "Folder name tests passed.\n";
