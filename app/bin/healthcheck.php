#!/usr/bin/env php
<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/bootstrap.php';

$failures = [];
try {
    $check = db_one('SELECT NOW() AS current_time');
    if ($check === null) {
        $failures[] = 'Database returned no result.';
    }
    $schema = db_one("SELECT to_regclass('public.categories') AS categories_table, to_regclass('public.trash_items') AS trash_table, EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'models' AND column_name = 'category_id') AS model_category_column");
    if (($schema['categories_table'] ?? null) !== 'categories' || !(($schema['model_category_column'] ?? false) === true || ($schema['model_category_column'] ?? '') === 't')) {
        $failures[] = 'Category and File Manager database schema is incomplete.';
    }
    if (($schema['trash_table'] ?? null) !== 'trash_items') {
        $failures[] = 'Trash database schema is incomplete.';
    }
    $fileManagerSettings = db_one("SELECT COUNT(*) AS count FROM settings WHERE key IN ('file_manager.default_sort','file_manager.default_direction','file_manager.show_owner','file_manager.show_permissions')");
    if ((int) ($fileManagerSettings['count'] ?? 0) !== 4) {
        $failures[] = 'Desktop File Manager settings migration is incomplete.';
    }
} catch (Throwable $exception) {
    $failures[] = 'Database: ' . $exception->getMessage();
}

foreach ([app_data_dir(), app_data_dir() . '/previews', app_data_dir() . '/geometry-cache', app_data_dir() . '/trash', app_data_dir() . '/packages/incoming', app_data_dir() . '/packages/requests', env_value('LOG_DIR', '/var/log/printpilot')] as $directory) {
    if (!is_string($directory) || !is_dir($directory) || !is_writable($directory)) {
        $failures[] = "Directory is not writable: {$directory}";
    }
}

if (!is_dir('/srv/printpilot/models') || !is_readable('/srv/printpilot/models') || !is_writable('/srv/printpilot/models')) {
    $failures[] = 'Default managed library is not readable and writable: /srv/printpilot/models';
}

$unreadableLibraries = db_all('SELECT name, root_path FROM libraries WHERE scan_enabled = TRUE');
foreach ($unreadableLibraries as $library) {
    if (!is_dir((string) $library['root_path']) || !is_readable((string) $library['root_path'])) {
        $failures[] = "Library is not readable: {$library['name']} ({$library['root_path']})";
    }
}

if ($failures !== []) {
    foreach ($failures as $failure) {
        fwrite(STDERR, "FAILED: {$failure}\n");
    }
    exit(1);
}

fwrite(STDOUT, 'PrintPilot health check passed for version ' . app_version() . PHP_EOL);
