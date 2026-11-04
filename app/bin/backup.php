#!/usr/bin/env php
<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/bootstrap.php';

$backupRoot = rtrim(env_value('BACKUP_DIR', '/var/backups/printpilot') ?? '/var/backups/printpilot', '/');
$retentionDays = max(1, (int) (env_value('BACKUP_RETENTION_DAYS', '14') ?? '14'));
$timestamp = gmdate('Ymd-His');
$targetDir = $backupRoot . '/' . $timestamp;
if (!mkdir($targetDir, 0750, true) && !is_dir($targetDir)) {
    throw new RuntimeException("Unable to create backup directory: {$targetDir}");
}

$dbHost = env_value('DB_HOST', '127.0.0.1') ?? '127.0.0.1';
$dbPort = env_value('DB_PORT', '5432') ?? '5432';
$dbName = env_value('DB_NAME', 'printpilot') ?? 'printpilot';
$dbUser = env_value('DB_USER', 'printpilot') ?? 'printpilot';
$dbPassword = env_value('DB_PASSWORD', '') ?? '';
$dumpPath = $targetDir . '/database.dump';

$command = sprintf(
    'PGPASSWORD=%s pg_dump --format=custom --no-owner --no-privileges --host=%s --port=%s --username=%s --file=%s %s 2>&1',
    escapeshellarg($dbPassword),
    escapeshellarg($dbHost),
    escapeshellarg($dbPort),
    escapeshellarg($dbUser),
    escapeshellarg($dumpPath),
    escapeshellarg($dbName)
);
exec($command, $output, $exitCode);
if ($exitCode !== 0) {
    throw new RuntimeException('Database backup failed: ' . implode("\n", $output));
}

$configArchive = $targetDir . '/configuration.tar.gz';
$tarCommand = sprintf(
    'tar -czf %s --ignore-failed-read %s %s 2>&1',
    escapeshellarg($configArchive),
    escapeshellarg('/etc/printpilot'),
    escapeshellarg('/opt/printpilot/current/VERSION')
);
exec($tarCommand, $tarOutput, $tarExit);
if ($tarExit !== 0) {
    throw new RuntimeException('Configuration backup failed: ' . implode("\n", $tarOutput));
}

$manifest = [
    'application' => app_name(),
    'version' => app_version(),
    'created_at' => gmdate('c'),
    'database' => basename($dumpPath),
    'configuration' => basename($configArchive),
    'database_sha256' => hash_file('sha256', $dumpPath),
    'configuration_sha256' => hash_file('sha256', $configArchive),
    'note' => 'Model library files are not copied by the metadata backup. Back up library storage separately.',
];
file_put_contents($targetDir . '/manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

$cutoff = time() - ($retentionDays * 86400);
foreach (glob($backupRoot . '/*', GLOB_ONLYDIR) ?: [] as $directory) {
    if ($directory === $targetDir || filemtime($directory) >= $cutoff) {
        continue;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($directory);
}

fwrite(STDOUT, "Backup created: {$targetDir}\n");
