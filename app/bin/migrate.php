#!/usr/bin/env php
<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/bootstrap.php';

$directory = realpath(__DIR__ . '/../database/migrations');
if ($directory === false) {
    throw new RuntimeException('Migration directory is missing.');
}

$pdo = db();
$pdo->exec('CREATE TABLE IF NOT EXISTS schema_migrations (version VARCHAR(64) PRIMARY KEY, applied_at TIMESTAMPTZ NOT NULL DEFAULT NOW())');
$files = glob($directory . '/*.sql') ?: [];
sort($files, SORT_NATURAL);

foreach ($files as $file) {
    $version = basename($file, '.sql');
    $exists = db_one('SELECT version FROM schema_migrations WHERE version = :version', ['version' => $version]);
    if ($exists !== null) {
        fwrite(STDOUT, "Already applied: {$version}\n");
        continue;
    }

    $sql = file_get_contents($file);
    if ($sql === false) {
        throw new RuntimeException("Unable to read migration {$version}");
    }

    fwrite(STDOUT, "Applying: {$version}\n");
    $pdo->beginTransaction();
    try {
        $pdo->exec($sql);
        $statement = $pdo->prepare('INSERT INTO schema_migrations (version) VALUES (:version)');
        $statement->execute(['version' => $version]);
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

fwrite(STDOUT, "Database migrations complete.\n");
