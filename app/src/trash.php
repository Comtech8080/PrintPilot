<?php
declare(strict_types=1);

function trash_root_dir(): string
{
    $path = app_data_dir() . '/trash';
    if (!is_dir($path) && !mkdir($path, 0770, true) && !is_dir($path)) {
        throw new RuntimeException('Unable to create the PrintPilot Trash directory.');
    }
    return $path;
}

function copy_path_recursive(string $source, string $destination): void
{
    if (file_exists($destination) || is_link($destination)) throw new RuntimeException('The copy destination already exists.');
    try {
        copy_path_recursive_contents($source, $destination);
    } catch (Throwable $e) {
        // Only clean the newly created destination, never the source.
        if (file_exists($destination) || is_link($destination)) remove_path_recursive($destination);
        throw $e;
    }
}

function copy_path_recursive_contents(string $source, string $destination): void
{
    $sourceReal = realpath($source);
    $parentReal = realpath(dirname($destination));
    if ($sourceReal === false || $parentReal === false) throw new RuntimeException('The source or destination folder is unavailable.');
    if (is_link($source)) throw new RuntimeException('Copying symbolic links is not supported.');
    if (file_exists($destination) || is_link($destination)) throw new RuntimeException('The copy destination already exists.');
    if (is_dir($source) && ($parentReal === $sourceReal || str_starts_with($parentReal, $sourceReal . DIRECTORY_SEPARATOR))) {
        throw new RuntimeException('A folder cannot be copied inside itself.');
    }

    if (is_file($source)) {
        if (!is_dir(dirname($destination)) && !mkdir(dirname($destination), 0770, true) && !is_dir(dirname($destination))) {
            throw new RuntimeException('Unable to create the Trash destination directory.');
        }
        if (!copy($source, $destination)) {
            throw new RuntimeException('Unable to copy an item into Trash.');
        }
        return;
    }
    if (!is_dir($source)) {
        throw new RuntimeException('The item no longer exists on disk.');
    }
    if (!mkdir($destination, 0770, true) && !is_dir($destination)) {
        throw new RuntimeException('Unable to create the Trash destination folder.');
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($iterator as $item) {
        if ($item->isLink()) throw new RuntimeException('Copying folders containing symbolic links is not supported.');
        $relative = substr($item->getPathname(), strlen($source) + 1);
        $target = $destination . DIRECTORY_SEPARATOR . $relative;
        if ($item->isDir()) {
            if (!mkdir($target, 0770, true) && !is_dir($target)) {
                throw new RuntimeException('Unable to create a folder while moving an item to Trash.');
            }
        } elseif (!copy($item->getPathname(), $target)) {
            throw new RuntimeException('Unable to copy a file while moving an item to Trash.');
        }
    }

}

function remove_path_recursive(string $path): void
{
    if (is_file($path) || is_link($path)) {
        if (!@unlink($path) && file_exists($path)) {
            throw new RuntimeException('Unable to remove a file from an incomplete operation.');
        }
        return;
    }
    if (!is_dir($path)) {
        return;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $item) {
        if ($item->isDir() && !$item->isLink()) {
            if (!@rmdir($item->getPathname()) && is_dir($item->getPathname())) {
                throw new RuntimeException('Unable to remove a folder from an incomplete operation.');
            }
        } elseif (!@unlink($item->getPathname()) && file_exists($item->getPathname())) {
            throw new RuntimeException('Unable to remove a file from an incomplete operation.');
        }
    }
    if (!@rmdir($path) && is_dir($path)) {
        throw new RuntimeException('Unable to remove an incomplete operation folder.');
    }
}

function move_path_atomic_or_copy(string $source, string $destination): void
{
    if (!is_dir(dirname($destination)) && !mkdir(dirname($destination), 0770, true) && !is_dir(dirname($destination))) {
        throw new RuntimeException('Unable to create the destination directory.');
    }
    if (@rename($source, $destination)) {
        return;
    }
    copy_path_recursive($source, $destination);
    remove_path_recursive($source);
}

function create_trash_record(array $values): array
{
    return (array) db_one(
        <<<'SQL'
INSERT INTO trash_items (
    library_id, item_type, model_id, category_id, model_file_id,
    original_relative_path, original_name, metadata, deleted_by
) VALUES (
    :library_id, :item_type, :model_id, :category_id, :model_file_id,
    :original_relative_path, :original_name, CAST(:metadata AS jsonb), :deleted_by
)
RETURNING *
SQL,
        [
            'library_id' => $values['library_id'],
            'item_type' => $values['item_type'],
            'model_id' => $values['model_id'] ?? null,
            'category_id' => $values['category_id'] ?? null,
            'model_file_id' => $values['model_file_id'] ?? null,
            'original_relative_path' => $values['original_relative_path'],
            'original_name' => $values['original_name'],
            'metadata' => json_encode($values['metadata'] ?? [], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'deleted_by' => $values['deleted_by'] ?? null,
        ]
    );
}

function trash_payload_path(string $id): string
{
    return trash_root_dir() . '/' . $id . '/payload';
}

function trash_model(int $modelId, int $userId): array
{
    $model = db_one('SELECT m.*, l.mode, l.root_path FROM models m JOIN libraries l ON l.id = m.library_id WHERE m.id = :id AND m.missing_at IS NULL', ['id' => $modelId]);
    if ($model === null || !in_array((string) $model['mode'], ['managed', 'imported'], true)) {
        throw new InvalidArgumentException('The model was not found in a writable library.');
    }
    if (str_starts_with((string) $model['relative_path'], '@root/')) {
        throw new RuntimeException('This root-level model must be placed in a model folder before it can be moved to Trash.');
    }
    $fileCount = (int) (db_one('SELECT COUNT(*) AS count FROM model_files WHERE model_id = :id AND missing_at IS NULL', ['id' => $modelId])['count'] ?? 0);
    $size = (int) (db_one('SELECT COALESCE(SUM(size_bytes),0) AS size FROM model_files WHERE model_id = :id AND missing_at IS NULL', ['id' => $modelId])['size'] ?? 0);
    $record = create_trash_record([
        'library_id' => (int) $model['library_id'],
        'item_type' => 'model',
        'model_id' => $modelId,
        'original_relative_path' => (string) $model['relative_path'],
        'original_name' => (string) $model['name'],
        'deleted_by' => $userId,
        'metadata' => ['files' => $fileCount, 'size_bytes' => $size],
    ]);
    $library = library_by_id((int) $model['library_id'], true);
    $source = library_absolute_path($library, (string) $model['relative_path']);
    $destination = trash_payload_path((string) $record['id']);
    try {
        move_path_atomic_or_copy($source, $destination);
        db_transaction(static function () use ($record, $modelId, $destination): void {
            db_execute('UPDATE trash_items SET trash_path = :path WHERE id = :id', ['path' => $destination, 'id' => $record['id']]);
            db_execute('UPDATE model_files SET missing_at = COALESCE(missing_at, NOW()) WHERE model_id = :id', ['id' => $modelId]);
            db_execute('UPDATE models SET missing_at = COALESCE(missing_at, NOW()), preview_file_id = NULL WHERE id = :id', ['id' => $modelId]);
        });
    } catch (Throwable $exception) {
        db_execute("UPDATE trash_items SET status = 'failed', metadata = metadata || CAST(:error AS jsonb) WHERE id = :id", ['error' => json_encode(['error' => $exception->getMessage()]), 'id' => $record['id']]);
        throw $exception;
    }
    queue_library_scan((int) $model['library_id']);
    return $record;
}

function trash_category(int $categoryId, int $userId): array
{
    $category = db_one('SELECT c.*, l.mode, l.root_path FROM categories c JOIN libraries l ON l.id = c.library_id WHERE c.id = :id AND c.missing_at IS NULL', ['id' => $categoryId]);
    if ($category === null || !in_array((string) $category['mode'], ['managed', 'imported'], true)) {
        throw new InvalidArgumentException('The folder was not found in a writable library.');
    }
    $prefix = addcslashes((string) $category['relative_path'], '\\%_') . '/%';
    $counts = db_one(
        <<<'SQL'
SELECT
  (SELECT COUNT(*) FROM categories WHERE library_id = :library_id AND missing_at IS NULL AND (relative_path = :path OR relative_path LIKE :prefix ESCAPE '\')) AS folders,
  (SELECT COUNT(*) FROM models WHERE library_id = :library_id AND missing_at IS NULL AND (relative_path = :path OR relative_path LIKE :prefix ESCAPE '\')) AS models,
  (SELECT COUNT(*) FROM model_files mf JOIN models m ON m.id = mf.model_id WHERE m.library_id = :library_id AND mf.missing_at IS NULL AND (m.relative_path = :path OR m.relative_path LIKE :prefix ESCAPE '\')) AS files
SQL,
        ['library_id' => (int) $category['library_id'], 'path' => $category['relative_path'], 'prefix' => $prefix]
    ) ?? [];
    $record = create_trash_record([
        'library_id' => (int) $category['library_id'],
        'item_type' => 'category',
        'category_id' => $categoryId,
        'original_relative_path' => (string) $category['relative_path'],
        'original_name' => (string) $category['name'],
        'deleted_by' => $userId,
        'metadata' => $counts,
    ]);
    $library = library_by_id((int) $category['library_id'], true);
    $source = library_absolute_path($library, (string) $category['relative_path']);
    $destination = trash_payload_path((string) $record['id']);
    move_path_atomic_or_copy($source, $destination);
    db_transaction(static function () use ($record, $category, $prefix, $destination): void {
        $params = ['library_id' => (int) $category['library_id'], 'path' => $category['relative_path'], 'prefix' => $prefix];
        db_execute('UPDATE trash_items SET trash_path = :trash_path WHERE id = :id', ['trash_path' => $destination, 'id' => $record['id']]);
        db_execute("UPDATE categories SET missing_at = COALESCE(missing_at, NOW()) WHERE library_id = :library_id AND (relative_path = :path OR relative_path LIKE :prefix ESCAPE '\\')", $params);
        db_execute("UPDATE model_files mf SET missing_at = COALESCE(mf.missing_at, NOW()) FROM models m WHERE mf.model_id = m.id AND m.library_id = :library_id AND (m.relative_path = :path OR m.relative_path LIKE :prefix ESCAPE '\\')", $params);
        db_execute("UPDATE models SET missing_at = COALESCE(missing_at, NOW()), preview_file_id = NULL WHERE library_id = :library_id AND (relative_path = :path OR relative_path LIKE :prefix ESCAPE '\\')", $params);
    });
    queue_library_scan((int) $category['library_id']);
    return $record;
}

function trash_model_file(int $fileId, int $userId): array
{
    $file = db_one('SELECT mf.*, m.library_id, m.relative_path AS model_path, m.name AS model_name, l.mode FROM model_files mf JOIN models m ON m.id = mf.model_id JOIN libraries l ON l.id = m.library_id WHERE mf.id = :id AND mf.missing_at IS NULL', ['id' => $fileId]);
    if ($file === null || !in_array((string) $file['mode'], ['managed', 'imported'], true)) {
        throw new InvalidArgumentException('The file was not found in a writable library.');
    }
    $record = create_trash_record([
        'library_id' => (int) $file['library_id'],
        'item_type' => 'file',
        'model_id' => (int) $file['model_id'],
        'model_file_id' => $fileId,
        'original_relative_path' => (string) $file['relative_path'],
        'original_name' => (string) $file['filename'],
        'deleted_by' => $userId,
        'metadata' => ['model_name' => $file['model_name'], 'size_bytes' => (int) $file['size_bytes']],
    ]);
    $library = library_by_id((int) $file['library_id'], true);
    $source = library_absolute_path($library, (string) $file['relative_path']);
    $destination = trash_payload_path((string) $record['id']);
    move_path_atomic_or_copy($source, $destination);
    db_transaction(static function () use ($record, $file, $fileId, $destination): void {
        db_execute('UPDATE trash_items SET trash_path = :path WHERE id = :id', ['path' => $destination, 'id' => $record['id']]);
        db_execute('UPDATE model_files SET missing_at = COALESCE(missing_at, NOW()) WHERE id = :id', ['id' => $fileId]);
        db_execute('UPDATE models SET preview_file_id = NULL WHERE id = :model_id AND preview_file_id = :file_id', ['model_id' => (int) $file['model_id'], 'file_id' => $fileId]);
    });
    queue_library_scan((int) $file['library_id']);
    return $record;
}

function restore_trash_item(string $trashId): array
{
    if (!preg_match('/^[0-9a-f-]{36}$/i', $trashId)) {
        throw new InvalidArgumentException('Invalid Trash item.');
    }
    $item = db_one("SELECT ti.*, l.root_path, l.mode FROM trash_items ti JOIN libraries l ON l.id = ti.library_id WHERE ti.id = :id AND ti.status = 'active'", ['id' => $trashId]);
    if ($item === null || !in_array((string) $item['mode'], ['managed', 'imported'], true)) {
        throw new InvalidArgumentException('The Trash item was not found or its library is not writable.');
    }
    $source = (string) $item['trash_path'];
    if (!file_exists($source)) {
        throw new RuntimeException('The Trash payload is missing.');
    }
    $library = library_by_id((int) $item['library_id'], true);
    $destination = library_absolute_path($library, (string) $item['original_relative_path']);
    if (file_exists($destination)) {
        throw new RuntimeException('The original location already contains an item with the same name. Move or rename it before restoring.');
    }
    move_path_atomic_or_copy($source, $destination);
    db_execute("UPDATE trash_items SET status = 'restored', restored_at = NOW() WHERE id = :id", ['id' => $trashId]);
    queue_library_scan((int) $item['library_id']);
    return $item;
}
