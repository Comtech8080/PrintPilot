<?php
declare(strict_types=1);

$indexPath = dirname(__DIR__) . '/public/index.php';
$source = file_get_contents($indexPath);
if ($source === false) {
    fwrite(STDERR, "Unable to read Models page source.\n");
    exit(1);
}

$required = [
    "search_mf.filename ILIKE :q" => 'Models search must include indexed filenames.',
    "search_mf.relative_path ILIKE :q" => 'Models search must include indexed file paths.',
    "LEFT JOIN model_file_metadata search_meta" => 'Models search must include file metadata.',
    "COALESCE(c.relative_path, '') ILIKE :q" => 'Models search must include category paths.',
    "\$q === ''" => 'Standalone files must only be hidden when the search is empty.',
    "\$standaloneSearchResult" => 'Standalone search results must link to file details.',
    "Search models, files, folders, creators, tags, or metadata" => 'The Models search hint must describe the expanded scope.',
];

foreach ($required as $needle => $message) {
    if (!str_contains($source, $needle)) {
        fwrite(STDERR, $message . "\n");
        exit(1);
    }
}

echo "Models search coverage OK.\n";
