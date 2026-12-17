<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$index = (string) file_get_contents($root . '/public/index.php');
$js = (string) file_get_contents($root . '/public/assets/app.js');
$css = (string) file_get_contents($root . '/public/assets/app.css');
$m16 = (string) file_get_contents($root . '/database/migrations/016_model_file_metadata.sql');
$m17 = (string) file_get_contents($root . '/database/migrations/017_filament_tags_and_labels.sql');
$m18 = (string) file_get_contents($root . '/database/migrations/018_empty_spool_presets.sql');
$m19 = (string) file_get_contents($root . '/database/migrations/019_filament_measured_total_weight.sql');
$m20 = (string) file_get_contents($root . '/database/migrations/020_filament_initial_total_weight.sql');
$qr = (string) file_get_contents($root . '/public/spool-qr.php');

$failures = [];
$expect = static function (bool $condition, string $message) use (&$failures): void {
    if (!$condition) $failures[] = $message;
};

$expect(!str_contains($index, "'jobs' => ['Print jobs', '▷']"), 'Print Jobs is still visible in the main navigation.');
$expect(!str_contains($index, "'print-jobs' => 'Print Jobs'"), 'Print Jobs is still visible in Settings.');
$expect(substr_count($index, "['stl', '3mf', 'lyl'], true)") >= 2, 'LYL metadata must be enabled in both the properties UI and save action.');
$expect(str_contains($index, 'layerling_basic_metadata($fileAbsolutePath)'), 'LYL embedded properties are missing.');
$expect(str_contains($index, "update_file_metadata"), 'STL/3MF metadata update action is missing.');
$expect(str_contains($index, "model_file_metadata"), 'STL/3MF metadata storage integration is missing.');
$expect(str_contains($index, 'validated_optional_http_url'), 'HTTP/HTTPS Source URL validation is missing.');
$expect(str_contains($index, 'rel="noopener noreferrer">Visit</a>'), 'Safe Source URL Visit button is missing.');
$expect(str_contains($index, "target=\"_blank\""), 'Source URL does not open in a new tab.');
$expect(str_contains($index, "Print QR information tag"), 'QR information label action is missing.');
$expect(str_contains($index, "The NFC tag stores only this spool's PrintPilot URL/token."), 'Identifier-only NFC design is not visible in the UI.');
$expect(str_contains($index, 'Purchased from'), 'Filament purchase source field is missing.');
$expect(str_contains($index, 'class="filament-list-table"'), 'List/table Filament Management UI is missing.');
$expect(!str_contains($index, 'class="spool-grid"'), 'Filament Management still renders spool cards.');
$expect(str_contains($index, 'data-new-spool-dialog'), 'New Spool modal is missing.');
$expect(str_contains($index, 'data-new-spool-open'), 'Top New Spool button is missing.');
$expect(str_contains($index, 'spool-count-summary'), 'Filament spool total is missing.');
$expect(str_contains($index, 'data-filament-inventory-weights'), 'Filament inventory progress data is missing.');
$expect(str_contains($index, 'of <?= number_format($spoolTotal) ?> shown'), 'Filtered spool count is missing.');
$expect(str_contains($index, 'data-empty-spool-preset'), 'Empty spool preset selector is missing from spool forms.');
$expect(str_contains($index, 'Remaining spool weight (g)'), 'Remaining spool weight field is missing.');
$expect(str_contains($index, "'initial_total' => \$spool['initial_total_weight_g']"), 'Initial full-spool source value is not exposed to the calculator.');
$expect(str_contains($index, 'resolve_filament_weight_inputs'), 'Server-side filament weight calculation helper is missing.');
$expect(str_contains($index, '$calculatedRemaining = (float) $measuredTotal - (float) $emptySpool'), 'Server-side tare subtraction is missing.');
$expect(str_contains($index, 'Remaining filament cannot be greater than the initial filament weight.'), 'Server-side remaining-versus-initial validation is missing.');
$expect(str_contains($index, 'measured_total_weight_g = NULLIF(:measured_total'), 'Measured total spool weight is not persisted on update.');
$expect(str_contains($index, 'Empty Spool Presets'), 'Empty spool preset Settings UI is missing.');
$expect(str_contains($index, 'add_empty_spool_preset'), 'Empty spool preset create action is missing.');
$expect(str_contains($index, 'update_empty_spool_preset'), 'Empty spool preset update action is missing.');
$expect(str_contains($index, 'delete_empty_spool_preset'), 'Empty spool preset delete action is missing.');
$expect(str_contains($js, "'NDEFReader' in window"), 'Web NFC workflow is missing.');
$expect(str_contains($js, "'BarcodeDetector' in window"), 'Mobile QR camera workflow is missing.');
$expect(str_contains($js, "recordType: 'url'"), 'NFC does not write the PrintPilot URL identifier.');
$expect(str_contains($js, "[data-empty-spool-preset]"), 'Empty spool preset client behavior is missing.');
$expect(str_contains($js, "[data-filament-weight-calculator]"), 'Live spool weight calculator is missing.');
$expect(str_contains($js, 'const calculated = measured - empty;'), 'Client-side tare subtraction is missing.');
$expect(str_contains($js, "initialTotal.name = 'initial_total_weight_g'"), 'Initial full-spool scale input is missing.');
$expect(str_contains($js, "initial.name = 'initial_weight_g'"), 'Calculated initial filament field is missing.');
$expect(str_contains($js, 'remaining.readOnly = false;'), 'Remaining filament must be directly editable.');
$expect(str_contains($js, "initial.addEventListener('input'"), 'Initial filament must update the full-spool weight.');
$expect(str_contains($js, "remaining.addEventListener('input'"), 'Remaining filament must update the remaining spool weight.');
$expect(str_contains($js, 'initialTotal.value = (filament + empty).toFixed(2);'), 'Reverse initial-weight calculation is missing.');
$expect(str_contains($js, 'measuredTotal.value = (filament + empty).toFixed(2);'), 'Reverse remaining-weight calculation is missing.');
$expect(str_contains($js, "remaining.setCustomValidity('Calculated remaining filament exceeds the initial filament weight."), 'Client-side calculated remaining-versus-initial validation is missing.');
$expect(str_contains($js, "fields.clone_with_edits = '1'"), 'Cloning does not submit the current spool form values.');
$expect(str_contains($index, "post_string('clone_with_edits') === '1'"), 'Server-side cloning does not recognize edited form values.');
$expect(str_contains($js, "postUpdate.value = 'print_label'"), 'Pending spool edits are not saved before opening a label.');
$expect(str_contains($index, "post_string('post_update') === 'print_label'"), 'Saved spool edits do not continue to the label page.');
$expect(str_contains($js, 'filament-list-progress'), 'Filament inventory remaining bars are missing.');
$expect(str_contains($js, 'g filament remaining.'), 'Live remaining-filament calculation status is missing.');
$expect(str_contains($css, '.qr-info-label'), 'Printable QR label styling is missing.');
$expect(str_contains($css, '.filament-list-table'), 'Filament list styling is missing.');
$expect(str_contains($css, '.filament-spool-dialog'), 'New Spool modal styling is missing.');
$expect(str_contains($m16, 'CREATE TABLE IF NOT EXISTS model_file_metadata'), 'File metadata migration is missing.');
$expect(str_contains($m17, 'tag_token UUID'), 'Filament tag token migration is missing.');
$expect(str_contains($m17, "tag_kind IN ('nfc','qr')"), 'NFC/QR tag registry migration is missing.');
$expect(str_contains($m18, 'CREATE TABLE IF NOT EXISTS filament_empty_spool_presets'), 'Empty spool preset migration is missing.');
$expect(str_contains($m18, 'weight_g NUMERIC'), 'Empty spool preset gram weight is missing.');
$expect(str_contains($m19, 'measured_total_weight_g NUMERIC'), 'Measured total spool weight migration is missing.');
$expect(str_contains($m20, 'initial_total_weight_g NUMERIC'), 'Initial total spool weight migration is missing.');
$expect(str_contains($m20, 'remaining_weight_g + spool_weight_g'), 'Legacy remaining gross-weight backfill is missing.');
$expect(str_contains($qr, 'qrencode'), 'Server-side QR rendering endpoint is missing.');
$expect(str_contains($qr, "&tag_kind=qr"), 'Printed QR does not identify itself as a QR scan.');

if ($failures !== []) {
    foreach ($failures as $failure) fwrite(STDERR, "FAIL: {$failure}\n");
    exit(1);
}

echo "Filament list, NFC/QR, tare calculation, presets, and STL/3MF metadata tests passed.\n";
