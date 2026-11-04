#!/usr/bin/env php
<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/bootstrap.php';
$options = getopt('', ['model:', 'all', 'force']);
$force = isset($options['force']);
if (isset($options['model'])) {
    $ids = [(int) $options['model']];
} elseif (isset($options['all'])) {
    $ids = array_map('intval', array_column(db_all('SELECT id FROM models WHERE missing_at IS NULL ORDER BY id'), 'id'));
} else {
    fwrite(STDERR, "Usage: generate-preview.php --model=ID [--force] | --all [--force]\n");
    exit(2);
}
$failures = 0;
foreach ($ids as $id) {
    try {
        $result = generate_mesh_preview($id, $force);
        fwrite(STDOUT, "Model {$id}: {$result['status']}\n");
    } catch (Throwable $exception) {
        $failures++;
        fwrite(STDERR, "Model {$id}: {$exception->getMessage()}\n");
    }
}
exit($failures > 0 ? 1 : 0);
