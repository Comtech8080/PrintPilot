<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/src/files.php';

function setting_int(string $key, int $default, int $minimum, int $maximum): int
{
    return max($minimum, min($maximum, $default));
}

$cases = [
    ['TagLockr Print & Assembly Guide.pdf', 'TagLockr Print Assembly Guide.pdf'],
    ['../../unsafe.PDF', 'unsafe.pdf'],
    ["bad\0name.stl", 'bad name.stl'],
    ['....', 'upload'],
];
foreach ($cases as [$input, $expected]) {
    $actual = sanitize_upload_filename($input);
    if ($actual !== $expected) {
        fwrite(STDERR, "Unexpected sanitized filename for {$input}: {$actual}\n");
        exit(1);
    }
}

if (php_ini_size_to_bytes('256M') !== 268435456) exit(2);
if (php_ini_size_to_bytes('1G') !== 1073741824) exit(3);
if (!str_contains(upload_error_message(UPLOAD_ERR_INI_SIZE, 'large.pdf'), 'configured upload limit')) exit(4);

fwrite(STDOUT, "File utility tests passed.\n");
