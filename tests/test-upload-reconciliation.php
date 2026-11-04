<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/models.php';
require_once __DIR__ . '/../src/files.php';

$directory = sys_get_temp_dir() . '/printpilot-upload-reconciliation-' . bin2hex(random_bytes(6));
if (!mkdir($directory, 0700, true) && !is_dir($directory)) {
    throw new RuntimeException('Unable to create upload reconciliation test directory.');
}
try {
    file_put_contents($directory . '/notes.pdf', '%PDF-1.4');
    if (upload_directory_has_printable_file($directory)) {
        throw new RuntimeException('A PDF-only directory was incorrectly classified as a model folder.');
    }
    file_put_contents($directory . '/part.stl', "solid part\nendsolid part\n");
    if (!upload_directory_has_printable_file($directory)) {
        throw new RuntimeException('A directory containing an STL was not classified as a model folder.');
    }
    if (upload_index_slugify('PCB Standoff v30') !== 'pcb-standoff-v30') {
        throw new RuntimeException('Upload index slug normalization failed.');
    }
    if (sanitize_upload_filename(' Project / Part.PDF ') !== 'Part.pdf') {
        throw new RuntimeException('Upload filename sanitization regression detected.');
    }
} finally {
    foreach (glob($directory . '/*') ?: [] as $file) {
        @unlink($file);
    }
    @rmdir($directory);
}

echo "Upload reconciliation tests passed.\n";
