#!/usr/bin/env php
<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/bootstrap.php';

$options = getopt('', ['id:', 'status:', 'version::', 'path::', 'sha256::', 'error::', 'metadata::']);
$id = (string) ($options['id'] ?? '');
$status = (string) ($options['status'] ?? '');
if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $id)) {
    throw new InvalidArgumentException('Invalid package ID.');
}
if (!in_array($status, ['uploaded','validating','validated','queued','installing','installed','failed','rejected'], true)) {
    throw new InvalidArgumentException('Invalid package status.');
}
$metadata = (string) ($options['metadata'] ?? '');
$storedPath = str_replace('/var/lib/printory', '/var/lib/printpilot', (string) ($options['path'] ?? ''));
$metadata = str_replace(['Printory', 'printory'], ['PrintPilot', 'printpilot'], $metadata);
if ($metadata !== '') {
    $decoded = json_decode($metadata, true);
    if (!is_array($decoded)) {
        throw new InvalidArgumentException('Invalid package metadata JSON.');
    }
}
$sql = <<<'SQL'
UPDATE package_uploads SET
    status = :status,
    package_version = COALESCE(NULLIF(:version, ''), package_version),
    stored_path = COALESCE(NULLIF(:path, ''), stored_path),
    sha256 = COALESCE(NULLIF(:sha256, ''), sha256),
    error_message = NULLIF(:error, ''),
    metadata = CASE WHEN :metadata_check = '' THEN metadata ELSE CAST(:metadata_value AS jsonb) END,
    validated_at = CASE WHEN :validated_status = 'validated' THEN NOW() ELSE validated_at END,
    installed_at = CASE WHEN :installed_status = 'installed' THEN NOW() ELSE installed_at END,
    updated_at = NOW()
WHERE id = :id
SQL;
$count = db_execute($sql, [
    'status' => $status,
    'version' => (string) ($options['version'] ?? ''),
    'path' => $storedPath,
    'sha256' => (string) ($options['sha256'] ?? ''),
    'error' => (string) ($options['error'] ?? ''),
    'metadata_check' => $metadata,
    'metadata_value' => $metadata === '' ? '{}' : $metadata,
    'validated_status' => $status,
    'installed_status' => $status,
    'id' => $id,
]);
if ($count === 0) {
    throw new RuntimeException('Package record was not found.');
}
