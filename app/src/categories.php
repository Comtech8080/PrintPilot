<?php
declare(strict_types=1);

final class FileManagerConflictException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $itemKind,
        public readonly string $destinationPath,
        public readonly array $allowedModes = ['rename', 'skip'],
    ) {
        parent::__construct($message);
    }
}

function normalize_library_relative_path(string $path, bool $allowEmpty = true): string
{
    if (str_contains($path, "\0")) {
        throw new InvalidArgumentException('The folder path contains an invalid character.');
    }
    $path = trim(str_replace('\\', '/', $path), '/');
    if ($path === '') {
        if ($allowEmpty) {
            return '';
        }
        throw new InvalidArgumentException('A folder path is required.');
    }
    $parts = [];
    foreach (explode('/', $path) as $part) {
        if ($part === '' || $part === '.' || $part === '..') {
            throw new InvalidArgumentException('The folder path is invalid.');
        }
        $parts[] = $part;
    }
    return implode('/', $parts);
}

function relative_parent_path(string $path): string
{
    $path = normalize_library_relative_path($path);
    if ($path === '' || !str_contains($path, '/')) {
        return '';
    }
    return substr($path, 0, (int) strrpos($path, '/'));
}

function relative_basename(string $path): string
{
    $path = normalize_library_relative_path($path, false);
    return basename(str_replace('\\', '/', $path));
}

function category_folder_name(string $name): string
{
    if (trim($name) === '') {
        throw new InvalidArgumentException('Please enter a folder name.');
    }
    foreach (['\\', '/', ':', '*', '?', '"', '<', '>', '|'] as $character) {
        if (str_contains($name, $character)) {
            throw new InvalidArgumentException($character === '"'
                ? 'Folder names cannot contain quotation marks.'
                : 'Folder names cannot contain ' . $character . '.');
        }
    }
    if (preg_match('/[\x00-\x1f\x7f]/', $name)) {
        throw new InvalidArgumentException('Folder names cannot contain control characters.');
    }
    if (str_ends_with($name, '.') || str_ends_with($name, ' ')) {
        throw new InvalidArgumentException('Folder names cannot end with a period or space.');
    }
    if (preg_match('/^(CON|PRN|AUX|NUL|COM[1-9¹²³]|LPT[1-9¹²³])(?:\.|$)/iu', $name)) {
        throw new InvalidArgumentException('This folder name is reserved and cannot be used.');
    }
    return $name;
}

function path_is_same_or_descendant(string $path, string $parent): bool
{
    $path = normalize_library_relative_path($path);
    $parent = normalize_library_relative_path($parent);
    if ($parent === '') {
        return true;
    }
    return $path === $parent || str_starts_with($path, $parent . '/');
}

function library_by_id(int $libraryId, bool $requireWritable = false): array
{
    $sql = 'SELECT * FROM libraries WHERE id = :id';
    if ($requireWritable) {
        $sql .= " AND mode IN ('managed','imported')";
    }
    $library = db_one($sql, ['id' => $libraryId]);
    if ($library === null) {
        throw new InvalidArgumentException($requireWritable ? 'Choose a writable library.' : 'Library not found.');
    }
    return $library;
}

function library_absolute_path(array $library, string $relativePath = ''): string
{
    $root = rtrim((string) $library['root_path'], DIRECTORY_SEPARATOR);
    $relativePath = normalize_library_relative_path($relativePath);
    $rootReal = realpath($root);
    if ($rootReal === false || !is_dir($rootReal)) {
        throw new RuntimeException('The library root is not available.');
    }
    if ($relativePath === '') {
        return $rootReal;
    }

    $target = $rootReal . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
    $existing = realpath($target);
    if ($existing !== false) {
        if ($existing !== $rootReal && !str_starts_with($existing, $rootReal . DIRECTORY_SEPARATOR)) {
            throw new RuntimeException('The selected path escaped the library root.');
        }
        return $existing;
    }

    $parent = realpath(dirname($target));
    if ($parent === false || ($parent !== $rootReal && !str_starts_with($parent, $rootReal . DIRECTORY_SEPARATOR))) {
        throw new RuntimeException('The selected parent folder is not available inside the library.');
    }
    return $target;
}

function category_by_path(int $libraryId, string $relativePath): ?array
{
    $relativePath = normalize_library_relative_path($relativePath);
    if ($relativePath === '') {
        return null;
    }
    return db_one(
        'SELECT * FROM categories WHERE library_id = :library_id AND relative_path = :path AND missing_at IS NULL',
        ['library_id' => $libraryId, 'path' => $relativePath]
    );
}

function ensure_category_path(int $libraryId, string $relativePath, ?int $scanId = null): ?array
{
    $relativePath = normalize_library_relative_path($relativePath);
    if ($relativePath === '') {
        return null;
    }
    $parentId = null;
    $current = '';
    $row = null;
    foreach (explode('/', $relativePath) as $part) {
        $current = $current === '' ? $part : $current . '/' . $part;
        $row = db_one(
            <<<'SQL'
INSERT INTO categories (library_id, parent_id, name, relative_path, missing_at, last_seen_scan_id)
VALUES (:library_id, :parent_id, :name, :relative_path, NULL, :scan_id)
ON CONFLICT (library_id, relative_path) DO UPDATE SET
    parent_id = EXCLUDED.parent_id,
    name = EXCLUDED.name,
    missing_at = NULL,
    last_seen_scan_id = COALESCE(EXCLUDED.last_seen_scan_id, categories.last_seen_scan_id)
RETURNING *
SQL,
            [
                'library_id' => $libraryId,
                'parent_id' => $parentId,
                'name' => $part,
                'relative_path' => $current,
                'scan_id' => $scanId,
            ]
        );
        $parentId = (int) $row['id'];
    }
    return $row;
}

function category_select_options(int $libraryId): array
{
    return db_all(
        'SELECT id, parent_id, name, relative_path FROM categories WHERE library_id = :library_id AND missing_at IS NULL ORDER BY relative_path',
        ['library_id' => $libraryId]
    );
}

function categories_grouped_by_parent(array $categories): array
{
    $grouped = [];
    foreach ($categories as $category) {
        $parent = $category['parent_id'] === null ? 0 : (int) $category['parent_id'];
        $grouped[$parent][] = $category;
    }
    foreach ($grouped as &$children) {
        usort($children, static fn(array $a, array $b): int => strnatcasecmp((string) $a['name'], (string) $b['name']));
    }
    unset($children);
    return $grouped;
}

function render_category_tree(array $categories, int $libraryId, string $currentPath = ''): string
{
    $grouped = categories_grouped_by_parent($categories);
    $render = static function (int $parentId, int $depth) use (&$render, $grouped, $libraryId, $currentPath): string {
        if (empty($grouped[$parentId])) {
            return '';
        }
        $html = '<ul class="folder-tree-level" data-folder-tree-branch>';
        foreach ($grouped[$parentId] as $category) {
            $categoryId = (int) $category['id'];
            $path = (string) $category['relative_path'];
            $active = $path === $currentPath;
            $onActivePath = $active || ($currentPath !== '' && str_starts_with($currentPath . '/', $path . '/'));
            $hasChildren = !empty($grouped[$categoryId]);
            $defaultExpanded = $hasChildren && ($depth === 0 || $onActivePath);
            $url = '?' . http_build_query(['page' => 'browser', 'library_id' => $libraryId, 'path' => $path]);
            $html .= '<li class="folder-tree-node' . ($hasChildren ? ' has-children' : '') . ($defaultExpanded ? ' is-expanded' : '') . '" data-folder-tree-node data-folder-tree-path="' . e($path) . '" data-default-expanded="' . ($defaultExpanded ? '1' : '0') . '" draggable="true" data-drag-kind="category" data-drag-id="' . $categoryId . '" data-drag-path="' . e($path) . '">';
            $html .= '<div class="folder-tree-row">';
            if ($hasChildren) {
                $html .= '<button type="button" class="folder-tree-expander" data-folder-tree-toggle aria-label="' . ($defaultExpanded ? 'Collapse' : 'Expand') . ' ' . e((string) $category['name']) . '" aria-expanded="' . ($defaultExpanded ? 'true' : 'false') . '"><span aria-hidden="true">' . ($defaultExpanded ? '▾' : '▸') . '</span></button>';
            } else {
                $html .= '<span class="folder-tree-expander-spacer" aria-hidden="true"></span>';
            }
            $html .= '<a class="folder-tree-link' . ($active ? ' active' : '') . '" href="' . e($url) . '" data-drop-library-id="' . $libraryId . '" data-drop-category-path="' . e($path) . '"><span class="folder-glyph">▱</span><span>' . e((string) $category['name']) . '</span></a>';
            $html .= '</div>';
            if ($hasChildren) {
                $children = $render($categoryId, $depth + 1);
                if (!$defaultExpanded) {
                    $children = preg_replace('/^<ul /', '<ul hidden ', $children, 1) ?? $children;
                }
                $html .= $children;
            }
            $html .= '</li>';
        }
        return $html . '</ul>';
    };
    return $render(0, 0);
}

function create_category_folder(int $libraryId, string $parentPath, string $name): array
{
    $library = library_by_id($libraryId, true);
    $parentPath = normalize_library_relative_path($parentPath);
    if ($parentPath !== '' && category_by_path($libraryId, $parentPath) === null) {
        throw new InvalidArgumentException('The parent category was not found.');
    }
    $folderName = category_folder_name($name);
    $relativePath = $parentPath === '' ? $folderName : $parentPath . '/' . $folderName;
    $parentAbsolute = library_absolute_path($library, $parentPath);
    if (!is_dir($parentAbsolute) || !is_writable($parentAbsolute)) {
        throw new RuntimeException('The destination folder is not writable.');
    }
    $absolute = $parentAbsolute . DIRECTORY_SEPARATOR . $folderName;
    foreach (scandir($parentAbsolute) ?: [] as $entry) {
        if (mb_strtolower($entry) === mb_strtolower($folderName)) {
            throw new InvalidArgumentException('A folder with this name already exists.');
        }
    }
    if (!mkdir($absolute, 0770, false)) {
        throw new RuntimeException('Unable to create the category folder.');
    }
    @file_put_contents($absolute . DIRECTORY_SEPARATOR . '.printpilot-category', "PrintPilot category
", LOCK_EX);
    @chmod($absolute . DIRECTORY_SEPARATOR . '.printpilot-category', 0660);
    try {
        $category = ensure_category_path($libraryId, $relativePath);
        if ($category === null) {
            throw new RuntimeException('Unable to create the category record.');
        }
        return $category;
    } catch (Throwable $exception) {
        @rmdir($absolute);
        throw $exception;
    }
}

function rewrite_library_path_prefix(int $libraryId, string $oldPath, string $newPath): void
{
    $oldPath = normalize_library_relative_path($oldPath, false);
    $newPath = normalize_library_relative_path($newPath, false);
    $oldLike = addcslashes($oldPath, '\\%_') . '/%';

    db_execute(
        <<<'SQL'
UPDATE categories
SET relative_path = CASE
    WHEN relative_path = :old_path THEN :new_path
    ELSE :new_path || SUBSTRING(relative_path FROM LENGTH(:old_path) + 1)
END
WHERE library_id = :library_id
  AND (relative_path = :old_path OR relative_path LIKE :old_like ESCAPE '\')
SQL,
        ['old_path' => $oldPath, 'new_path' => $newPath, 'library_id' => $libraryId, 'old_like' => $oldLike]
    );
    db_execute(
        <<<'SQL'
UPDATE models
SET relative_path = CASE
    WHEN relative_path = :old_path THEN :new_path
    ELSE :new_path || SUBSTRING(relative_path FROM LENGTH(:old_path) + 1)
END
WHERE library_id = :library_id
  AND (relative_path = :old_path OR relative_path LIKE :old_like ESCAPE '\')
SQL,
        ['old_path' => $oldPath, 'new_path' => $newPath, 'library_id' => $libraryId, 'old_like' => $oldLike]
    );
    db_execute(
        <<<'SQL'
UPDATE model_files mf
SET relative_path = CASE
    WHEN mf.relative_path = :old_path THEN :new_path
    ELSE :new_path || SUBSTRING(mf.relative_path FROM LENGTH(:old_path) + 1)
END
FROM models m
WHERE mf.model_id = m.id
  AND m.library_id = :library_id
  AND (mf.relative_path = :old_path OR mf.relative_path LIKE :old_like ESCAPE '\')
SQL,
        ['old_path' => $oldPath, 'new_path' => $newPath, 'library_id' => $libraryId, 'old_like' => $oldLike]
    );
}

function move_category_folder(int $categoryId, string $destinationParentPath, ?string $newName = null, string $conflictMode = 'cancel'): array
{
    $category = db_one('SELECT c.*, l.root_path, l.mode FROM categories c JOIN libraries l ON l.id = c.library_id WHERE c.id = :id AND c.missing_at IS NULL', ['id' => $categoryId]);
    if ($category === null || !in_array((string) $category['mode'], ['managed', 'imported'], true)) {
        throw new InvalidArgumentException('The category was not found in a writable library.');
    }
    $libraryId = (int) $category['library_id'];
    $library = library_by_id($libraryId, true);
    $oldPath = normalize_library_relative_path((string) $category['relative_path'], false);
    $destinationParentPath = normalize_library_relative_path($destinationParentPath);
    if ($destinationParentPath !== '' && category_by_path($libraryId, $destinationParentPath) === null) {
        throw new InvalidArgumentException('The destination category was not found.');
    }
    if ($destinationParentPath !== '' && path_is_same_or_descendant($destinationParentPath, $oldPath)) {
        throw new InvalidArgumentException('A folder cannot be moved inside itself.');
    }
    $conflictMode = in_array($conflictMode, ['cancel', 'rename'], true) ? $conflictMode : 'cancel';
    $folderName = $newName === null || trim($newName) === '' ? (string) $category['name'] : category_folder_name($newName);
    $newPath = $destinationParentPath === '' ? $folderName : $destinationParentPath . '/' . $folderName;
    if ($newPath === $oldPath) {
        return $category;
    }
    $source = library_absolute_path($library, $oldPath);
    $destinationParent = library_absolute_path($library, $destinationParentPath);
    $destination = $destinationParent . DIRECTORY_SEPARATOR . $folderName;
    if (!is_dir($source)) {
        throw new RuntimeException('The source category folder no longer exists.');
    }
    if (!is_dir($destinationParent) || !is_writable($destinationParent)) {
        throw new RuntimeException('The destination category is not writable.');
    }
    if (file_exists($destination) || category_by_path($libraryId, $newPath) !== null) {
        if ($conflictMode === 'rename') {
            $folderName = unique_destination_folder_name($destinationParent, $folderName);
            $newPath = $destinationParentPath === '' ? $folderName : $destinationParentPath . '/' . $folderName;
            $destination = $destinationParent . DIRECTORY_SEPARATOR . $folderName;
        } else {
            throw new FileManagerConflictException(
                'The destination already contains a folder with that name.',
                'category',
                $destinationParentPath,
                ['rename', 'cancel'],
            );
        }
    }
    if (!rename($source, $destination)) {
        throw new RuntimeException('Unable to move the category folder.');
    }
    try {
        db_transaction(static function () use ($libraryId, $oldPath, $newPath, $categoryId, $destinationParentPath, $folderName): void {
            rewrite_library_path_prefix($libraryId, $oldPath, $newPath);
            $parent = category_by_path($libraryId, $destinationParentPath);
            db_execute(
                'UPDATE categories SET name = :name, parent_id = :parent_id WHERE id = :id',
                ['name' => $folderName, 'parent_id' => $parent['id'] ?? null, 'id' => $categoryId]
            );
        });
    } catch (Throwable $exception) {
        @rename($destination, $source);
        throw $exception;
    }
    queue_library_scan($libraryId);
    return (array) db_one('SELECT * FROM categories WHERE id = :id', ['id' => $categoryId]);
}

function delete_empty_category_folder(int $categoryId): void
{
    $category = db_one('SELECT c.*, l.root_path, l.mode FROM categories c JOIN libraries l ON l.id = c.library_id WHERE c.id = :id AND c.missing_at IS NULL', ['id' => $categoryId]);
    if ($category === null || !in_array((string) $category['mode'], ['managed', 'imported'], true)) {
        throw new InvalidArgumentException('The category was not found in a writable library.');
    }
    $children = (int) (db_one('SELECT COUNT(*) AS count FROM categories WHERE parent_id = :id AND missing_at IS NULL', ['id' => $categoryId])['count'] ?? 0);
    $models = (int) (db_one('SELECT COUNT(*) AS count FROM models WHERE category_id = :id AND missing_at IS NULL', ['id' => $categoryId])['count'] ?? 0);
    if ($children > 0 || $models > 0) {
        throw new RuntimeException('Only empty categories can be deleted. Move their folders and models first.');
    }
    $library = library_by_id((int) $category['library_id'], true);
    $absolute = library_absolute_path($library, (string) $category['relative_path']);
    $iterator = new FilesystemIterator($absolute, FilesystemIterator::SKIP_DOTS);
    if ($iterator->valid()) {
        throw new RuntimeException('The category contains files that are not indexed. It was not deleted.');
    }
    if (!rmdir($absolute)) {
        throw new RuntimeException('Unable to delete the empty category folder.');
    }
    db_execute('DELETE FROM categories WHERE id = :id', ['id' => $categoryId]);
    queue_library_scan((int) $category['library_id']);
}

function move_model_folder(int $modelId, string $destinationCategoryPath, ?string $newFolderName = null, string $conflictMode = 'cancel'): array
{
    $model = db_one('SELECT m.*, l.root_path, l.mode FROM models m JOIN libraries l ON l.id = m.library_id WHERE m.id = :id AND m.missing_at IS NULL', ['id' => $modelId]);
    if ($model === null || !in_array((string) $model['mode'], ['managed', 'imported'], true)) {
        throw new InvalidArgumentException('The model was not found in a writable library.');
    }
    $relativePath = (string) $model['relative_path'];
    if (str_starts_with($relativePath, '@root/')) {
        throw new RuntimeException('Root-level single-file models cannot be moved until they are placed in a model folder.');
    }
    $libraryId = (int) $model['library_id'];
    $library = library_by_id($libraryId, true);
    $oldPath = normalize_library_relative_path($relativePath, false);
    $destinationCategoryPath = normalize_library_relative_path($destinationCategoryPath);
    if ($destinationCategoryPath !== '' && category_by_path($libraryId, $destinationCategoryPath) === null) {
        throw new InvalidArgumentException('The destination category was not found.');
    }
    $conflictMode = in_array($conflictMode, ['cancel', 'rename'], true) ? $conflictMode : 'cancel';
    $folderName = $newFolderName === null || trim($newFolderName) === '' ? relative_basename($oldPath) : category_folder_name($newFolderName);
    $newPath = $destinationCategoryPath === '' ? $folderName : $destinationCategoryPath . '/' . $folderName;
    if ($newPath === $oldPath) {
        return $model;
    }
    $source = library_absolute_path($library, $oldPath);
    $destinationParent = library_absolute_path($library, $destinationCategoryPath);
    $destination = $destinationParent . DIRECTORY_SEPARATOR . $folderName;
    if (!is_dir($source)) {
        throw new RuntimeException('The model folder no longer exists.');
    }
    if (!is_dir($destinationParent) || !is_writable($destinationParent)) {
        throw new RuntimeException('The destination category is not writable.');
    }
    if (file_exists($destination)) {
        if ($conflictMode === 'rename') {
            $folderName = unique_destination_folder_name($destinationParent, $folderName);
            $newPath = $destinationCategoryPath === '' ? $folderName : $destinationCategoryPath . '/' . $folderName;
            $destination = $destinationParent . DIRECTORY_SEPARATOR . $folderName;
        } else {
            throw new FileManagerConflictException(
                'The destination already contains a model folder with that name.',
                'model',
                $destinationCategoryPath,
                ['rename', 'cancel'],
            );
        }
    }
    if (!rename($source, $destination)) {
        throw new RuntimeException('Unable to move the model folder.');
    }
    try {
        db_transaction(static function () use ($libraryId, $modelId, $oldPath, $newPath, $destinationCategoryPath): void {
            $oldLike = addcslashes($oldPath, '\\%_') . '/%';
            db_execute(
                <<<'SQL'
UPDATE model_files
SET relative_path = CASE
    WHEN relative_path = :old_path THEN :new_path
    ELSE :new_path || SUBSTRING(relative_path FROM LENGTH(:old_path) + 1)
END
WHERE model_id = :model_id
  AND (relative_path = :old_path OR relative_path LIKE :old_like ESCAPE '\')
SQL,
                ['old_path' => $oldPath, 'new_path' => $newPath, 'model_id' => $modelId, 'old_like' => $oldLike]
            );
            $category = category_by_path($libraryId, $destinationCategoryPath);
            db_execute(
                'UPDATE models SET relative_path = :new_path, category_id = :category_id WHERE id = :id',
                ['new_path' => $newPath, 'category_id' => $category['id'] ?? null, 'id' => $modelId]
            );
        });
    } catch (Throwable $exception) {
        @rename($destination, $source);
        throw $exception;
    }
    queue_library_scan($libraryId);
    return (array) db_one('SELECT * FROM models WHERE id = :id', ['id' => $modelId]);
}

function browser_breadcrumbs(array $library, string $path): array
{
    $path = normalize_library_relative_path($path);
    $crumbs = [['name' => (string) $library['name'], 'path' => '']];
    if ($path === '') {
        return $crumbs;
    }
    $current = '';
    foreach (explode('/', $path) as $part) {
        $current = $current === '' ? $part : $current . '/' . $part;
        $crumbs[] = ['name' => $part, 'path' => $current];
    }
    return $crumbs;
}

function unique_destination_folder_name(string $parentAbsolute, string $folderName): string
{
    $candidate = $folderName;
    $suffix = 2;
    while (file_exists($parentAbsolute . DIRECTORY_SEPARATOR . $candidate)) {
        $candidate = $folderName . ' (' . $suffix . ')';
        $suffix++;
    }
    return $candidate;
}

function unique_destination_filename(string $directory, string $filename): string
{
    if (!file_exists($directory . DIRECTORY_SEPARATOR . $filename)) {
        return $filename;
    }
    $extension = pathinfo($filename, PATHINFO_EXTENSION);
    $stem = pathinfo($filename, PATHINFO_FILENAME);
    $suffix = 2;
    do {
        $candidate = $stem . ' (' . $suffix . ')' . ($extension !== '' ? '.' . $extension : '');
        $suffix++;
    } while (file_exists($directory . DIRECTORY_SEPARATOR . $candidate));
    return $candidate;
}

function move_standalone_file(int $fileId, string $destinationCategoryPath, string $conflictMode, int $userId): array
{
    $file = db_one(
        'SELECT mf.*, m.library_id, m.relative_path AS model_path, m.name AS model_name, l.mode FROM model_files mf JOIN models m ON m.id = mf.model_id JOIN libraries l ON l.id = m.library_id WHERE mf.id = :id AND mf.missing_at IS NULL AND m.missing_at IS NULL',
        ['id' => $fileId]
    );
    if ($file === null || !in_array((string) $file['mode'], ['managed', 'imported'], true)) {
        throw new InvalidArgumentException('The file was not found in a writable library.');
    }
    if (!str_starts_with((string) $file['model_path'], '@file/')) {
        return move_model_file($fileId, $destinationCategoryPath, null, $conflictMode, $userId);
    }

    $conflictMode = in_array($conflictMode, ['cancel', 'rename', 'replace', 'skip'], true) ? $conflictMode : 'cancel';
    $libraryId = (int) $file['library_id'];
    $library = library_by_id($libraryId, true);
    $destinationCategoryPath = normalize_library_relative_path($destinationCategoryPath);
    if ($destinationCategoryPath !== '' && category_by_path($libraryId, $destinationCategoryPath) === null) {
        throw new InvalidArgumentException('The destination folder was not found.');
    }

    $sourceRelative = normalize_library_relative_path((string) $file['relative_path'], false);
    $sourceAbsolute = library_absolute_path($library, $sourceRelative);
    if (!is_file($sourceAbsolute)) {
        throw new RuntimeException('The source file no longer exists.');
    }

    $destinationDirectory = library_absolute_path($library, $destinationCategoryPath);
    if (!is_dir($destinationDirectory) || !is_writable($destinationDirectory)) {
        throw new RuntimeException('The destination folder is not writable.');
    }

    $filename = sanitize_upload_filename((string) $file['filename']);
    $destinationRelative = normalize_library_relative_path(($destinationCategoryPath === '' ? '' : $destinationCategoryPath . '/') . $filename, false);
    $destinationAbsolute = $destinationDirectory . DIRECTORY_SEPARATOR . $filename;
    if ($destinationRelative === $sourceRelative) {
        return ['file_id' => $fileId, 'destination_path' => $destinationRelative, 'filename' => $filename, 'unchanged' => true];
    }

    $existing = db_one(
        'SELECT mf.id, mf.model_id, m.relative_path AS model_path FROM model_files mf JOIN models m ON m.id = mf.model_id WHERE m.library_id = :library_id AND mf.relative_path = :path AND mf.missing_at IS NULL AND m.missing_at IS NULL',
        ['library_id' => $libraryId, 'path' => $destinationRelative]
    );
    if (file_exists($destinationAbsolute) || $existing !== null) {
        if ($conflictMode === 'rename') {
            $filename = unique_destination_filename($destinationDirectory, $filename);
            $destinationRelative = normalize_library_relative_path(($destinationCategoryPath === '' ? '' : $destinationCategoryPath . '/') . $filename, false);
            $destinationAbsolute = $destinationDirectory . DIRECTORY_SEPARATOR . $filename;
        } elseif ($conflictMode === 'replace') {
            if (is_dir($destinationAbsolute)) {
                throw new RuntimeException('A folder with the same name already exists at the destination.');
            }
            if ($existing !== null) {
                $existingModelId = (int) $existing['model_id'];
                trash_model_file((int) $existing['id'], $userId);
                if (str_starts_with((string) $existing['model_path'], '@file/')) {
                    db_execute('DELETE FROM models WHERE id = :id AND NOT EXISTS (SELECT 1 FROM model_files WHERE model_id = :id AND missing_at IS NULL)', ['id' => $existingModelId]);
                }
            } elseif (is_file($destinationAbsolute) && !unlink($destinationAbsolute)) {
                throw new RuntimeException('Unable to replace the existing destination file.');
            }
        } elseif ($conflictMode === 'skip') {
            return ['file_id' => $fileId, 'destination_path' => $sourceRelative, 'filename' => (string) $file['filename'], 'skipped' => true];
        } else {
            throw new FileManagerConflictException(
                'The destination already contains a file with that name.',
                'file',
                $destinationCategoryPath,
                ['replace', 'rename', 'skip', 'cancel'],
            );
        }
    }

    if (!@rename($sourceAbsolute, $destinationAbsolute)) {
        copy_path_recursive($sourceAbsolute, $destinationAbsolute);
        if (!@unlink($sourceAbsolute)) {
            @unlink($destinationAbsolute);
            throw new RuntimeException('The source file could not be removed after copying.');
        }
    }
    @chmod($destinationAbsolute, 0660);

    $newModelPath = '@file/' . $destinationRelative;
    $category = category_by_path($libraryId, $destinationCategoryPath);
    try {
        db_transaction(static function () use ($file, $fileId, $filename, $destinationRelative, $newModelPath, $category): void {
            db_execute(
                'UPDATE model_files SET relative_path = :path, filename = :filename, extension = :extension, missing_at = NULL, updated_at = NOW() WHERE id = :id',
                [
                    'path' => $destinationRelative,
                    'filename' => $filename,
                    'extension' => mb_strtolower(pathinfo($filename, PATHINFO_EXTENSION)),
                    'id' => $fileId,
                ]
            );
            db_execute(
                'UPDATE models SET relative_path = :model_path, category_id = :category_id, name = :name, slug = :slug, missing_at = NULL, updated_at = NOW() WHERE id = :id',
                [
                    'model_path' => $newModelPath,
                    'category_id' => $category['id'] ?? null,
                    'name' => $filename,
                    'slug' => mb_strtolower(trim(preg_replace('/[^A-Za-z0-9]+/', '-', pathinfo($filename, PATHINFO_FILENAME)) ?? 'file', '-')),
                    'id' => (int) $file['model_id'],
                ]
            );
        });
    } catch (Throwable $exception) {
        @rename($destinationAbsolute, $sourceAbsolute);
        throw $exception;
    }

    queue_library_scan($libraryId);
    return ['file_id' => $fileId, 'destination_path' => $destinationRelative, 'filename' => $filename];
}

function move_model_file(int $fileId, string $destinationCategoryPath, ?int $destinationModelId, string $conflictMode, int $userId): array
{
    $file = db_one(
        'SELECT mf.*, m.library_id, m.relative_path AS source_model_path, m.name AS source_model_name, l.mode FROM model_files mf JOIN models m ON m.id = mf.model_id JOIN libraries l ON l.id = m.library_id WHERE mf.id = :id AND mf.missing_at IS NULL AND m.missing_at IS NULL',
        ['id' => $fileId]
    );
    if ($file === null || !in_array((string) $file['mode'], ['managed', 'imported'], true)) {
        throw new InvalidArgumentException('The file was not found in a writable library.');
    }
    if (!in_array($conflictMode, ['rename', 'replace', 'skip'], true)) {
        $conflictMode = 'rename';
    }
    $libraryId = (int) $file['library_id'];
    $library = library_by_id($libraryId, true);
    $sourceAbsolute = library_absolute_path($library, (string) $file['relative_path']);
    if (!is_file($sourceAbsolute)) {
        throw new RuntimeException('The source file no longer exists.');
    }

    $destinationModel = null;
    $newModelId = null;
    $destinationCategoryPath = normalize_library_relative_path($destinationCategoryPath);
    if ($destinationModelId !== null && $destinationModelId > 0) {
        $destinationModel = db_one('SELECT * FROM models WHERE id = :id AND library_id = :library_id AND missing_at IS NULL', ['id' => $destinationModelId, 'library_id' => $libraryId]);
        if ($destinationModel === null) {
            throw new InvalidArgumentException('The destination model folder was not found in this library.');
        }
        if ((int) $destinationModel['id'] === (int) $file['model_id']) {
            throw new RuntimeException('The file is already in that model folder.');
        }
        $destinationModelPath = normalize_library_relative_path((string) $destinationModel['relative_path'], false);
        $destinationDirectory = library_absolute_path($library, $destinationModelPath);
    } else {
        if ($destinationCategoryPath !== '' && category_by_path($libraryId, $destinationCategoryPath) === null) {
            throw new InvalidArgumentException('The destination category was not found.');
        }
        $destinationParent = library_absolute_path($library, $destinationCategoryPath);
        $baseFolder = category_folder_name(pathinfo((string) $file['filename'], PATHINFO_FILENAME));
        $folderName = $baseFolder;
        $suffix = 2;
        while (file_exists($destinationParent . DIRECTORY_SEPARATOR . $folderName)) {
            $folderName = $baseFolder . ' (' . $suffix . ')';
            $suffix++;
        }
        $destinationDirectory = $destinationParent . DIRECTORY_SEPARATOR . $folderName;
        if (!mkdir($destinationDirectory, 0770, false)) {
            throw new RuntimeException('Unable to create a destination model folder.');
        }
        $destinationModelPath = $destinationCategoryPath === '' ? $folderName : $destinationCategoryPath . '/' . $folderName;
        $category = category_by_path($libraryId, $destinationCategoryPath);
        $modelName = pathinfo((string) $file['filename'], PATHINFO_FILENAME);
        $created = db_one(
            'INSERT INTO models (library_id, category_id, name, slug, relative_path) VALUES (:library_id, :category_id, :name, :slug, :path) RETURNING id',
            [
                'library_id' => $libraryId,
                'category_id' => $category['id'] ?? null,
                'name' => $modelName,
                'slug' => mb_strtolower(preg_replace('/[^A-Za-z0-9]+/', '-', $modelName) ?? 'model'),
                'path' => $destinationModelPath,
            ]
        );
        $newModelId = (int) $created['id'];
        $destinationModelId = $newModelId;
    }

    $filename = (string) $file['filename'];
    $destinationAbsolute = $destinationDirectory . DIRECTORY_SEPARATOR . $filename;
    $destinationRelative = $destinationModelPath . '/' . $filename;
    $existingTargetFile = db_one('SELECT id FROM model_files WHERE model_id = :model_id AND filename = :filename AND missing_at IS NULL', ['model_id' => $destinationModelId, 'filename' => $filename]);
    if (file_exists($destinationAbsolute) || $existingTargetFile !== null) {
        if ($conflictMode === 'skip') {
            if ($newModelId !== null) {
                @rmdir($destinationDirectory);
                db_execute('DELETE FROM models WHERE id = :id', ['id' => $newModelId]);
            }
            throw new RuntimeException('The destination already contains a file with that name. The move was skipped.');
        }
        if ($conflictMode === 'replace') {
            if ($existingTargetFile !== null) {
                trash_model_file((int) $existingTargetFile['id'], $userId);
            } elseif (is_file($destinationAbsolute) && !unlink($destinationAbsolute)) {
                throw new RuntimeException('Unable to replace the existing destination file.');
            }
        } else {
            $filename = unique_destination_filename($destinationDirectory, $filename);
            $destinationAbsolute = $destinationDirectory . DIRECTORY_SEPARATOR . $filename;
            $destinationRelative = $destinationModelPath . '/' . $filename;
        }
    }

    if (!@rename($sourceAbsolute, $destinationAbsolute)) {
        copy_path_recursive($sourceAbsolute, $destinationAbsolute);
    }
    try {
        db_transaction(static function () use ($file, $fileId, $destinationModelId, $destinationRelative, $filename): void {
            db_execute(
                'UPDATE model_files SET model_id = :model_id, relative_path = :path, filename = :filename, is_preview = FALSE, is_primary = FALSE, missing_at = NULL WHERE id = :id',
                ['model_id' => $destinationModelId, 'path' => $destinationRelative, 'filename' => $filename, 'id' => $fileId]
            );
            db_execute('UPDATE models SET preview_file_id = NULL WHERE id = :source_model_id AND preview_file_id = :file_id', ['source_model_id' => (int) $file['model_id'], 'file_id' => $fileId]);
            if (in_array(mb_strtolower((string) $file['extension']), image_extensions(), true)) {
                db_execute('UPDATE models SET preview_file_id = COALESCE(preview_file_id, :file_id) WHERE id = :model_id', ['file_id' => $fileId, 'model_id' => $destinationModelId]);
            }
        });
    } catch (Throwable $exception) {
        @rename($destinationAbsolute, $sourceAbsolute);
        if ($newModelId !== null) {
            @rmdir($destinationDirectory);
            db_execute('DELETE FROM models WHERE id = :id', ['id' => $newModelId]);
        }
        throw $exception;
    }

    $sourceDirectory = dirname($sourceAbsolute);
    if (is_dir($sourceDirectory)) {
        $iterator = new FilesystemIterator($sourceDirectory, FilesystemIterator::SKIP_DOTS);
        if (!$iterator->valid()) {
            @rmdir($sourceDirectory);
            db_execute('UPDATE models SET missing_at = COALESCE(missing_at, NOW()), preview_file_id = NULL WHERE id = :id', ['id' => (int) $file['model_id']]);
        }
    }
    queue_library_scan($libraryId);
    return ['file_id' => $fileId, 'destination_model_id' => $destinationModelId, 'destination_path' => $destinationRelative, 'filename' => $filename];
}

function database_json_text(mixed $value): string
{
    if (is_string($value)) {
        json_decode($value, true);
        if (json_last_error() === JSON_ERROR_NONE) {
            return $value;
        }
    }
    return json_encode($value ?? [], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
}

function unique_copy_folder_name(string $parentAbsolute, string $originalName): string
{
    $candidate = $originalName;
    if (!file_exists($parentAbsolute . DIRECTORY_SEPARATOR . $candidate)) {
        return $candidate;
    }
    $candidate = $originalName . ' - Copy';
    $suffix = 2;
    while (file_exists($parentAbsolute . DIRECTORY_SEPARATOR . $candidate)) {
        $candidate = $originalName . ' - Copy (' . $suffix . ')';
        $suffix++;
    }
    return $candidate;
}

function rename_model_file(int $fileId, string $newName): array
{
    $file = db_one(
        'SELECT mf.*, m.library_id, m.relative_path AS model_path, l.mode FROM model_files mf JOIN models m ON m.id = mf.model_id JOIN libraries l ON l.id = m.library_id WHERE mf.id = :id AND mf.missing_at IS NULL AND m.missing_at IS NULL',
        ['id' => $fileId]
    );
    if ($file === null || !in_array((string) $file['mode'], ['managed', 'imported'], true)) {
        throw new InvalidArgumentException('The file was not found in a writable library.');
    }
    $newName = trim(basename(str_replace('\\', '/', $newName)));
    if ($newName === '' || $newName === '.' || $newName === '..' || str_contains($newName, "\0")) {
        throw new InvalidArgumentException('Enter a valid filename.');
    }
    $newName = preg_replace('/[^A-Za-z0-9._ ()\[\]-]+/u', '_', $newName) ?? '';
    $newName = trim($newName, ' .');
    if ($newName === '') {
        throw new InvalidArgumentException('Enter a valid filename.');
    }
    if ($newName === (string) $file['filename']) {
        return $file;
    }
    $library = library_by_id((int) $file['library_id'], true);
    $source = library_absolute_path($library, (string) $file['relative_path']);
    if (!is_file($source)) {
        throw new RuntimeException('The source file no longer exists.');
    }
    $parent = relative_parent_path((string) $file['relative_path']);
    $destinationRelative = ($parent === '' ? '' : $parent . '/') . $newName;
    $destination = library_absolute_path($library, $parent) . DIRECTORY_SEPARATOR . $newName;
    $caseOnly = strcasecmp($newName, (string) $file['filename']) === 0;
    $sameEntry = $caseOnly && !in_array($newName, scandir(dirname($source)) ?: [], true) && realpath($destination) === $source;
    if ((file_exists($destination) || is_link($destination)) && !$sameEntry) {
        throw new RuntimeException('A file with that name already exists in this folder.');
    }
    if (!@rename($source, $destination)) {
        throw new RuntimeException('Unable to rename the file on disk.');
    }
    try {
        db_transaction(static function () use ($file, $fileId, $newName, $destinationRelative, $destination): void {
        db_execute(
            'UPDATE model_files SET filename = :filename, relative_path = :path, extension = :extension, media_type = :media_type, updated_at = NOW() WHERE id = :id',
            [
                'filename' => $newName,
                'path' => $destinationRelative,
                'extension' => mb_strtolower((string) pathinfo($newName, PATHINFO_EXTENSION)),
                'media_type' => mime_content_type($destination) ?: 'application/octet-stream',
                'id' => $fileId,
            ]
        );
        $modelPath = (string) $file['model_path'];
        if (str_starts_with($modelPath, '@file/') || (str_starts_with($modelPath, '@root/') && (int) (db_one('SELECT COUNT(*) AS total FROM model_files WHERE model_id = :id AND missing_at IS NULL', ['id' => (int) $file['model_id']])['total'] ?? 0) === 1)) {
            $rootModel = str_starts_with($modelPath, '@root/');
            $name = $rootModel ? pathinfo($newName, PATHINFO_FILENAME) : $newName;
            $newModelPath = $rootModel ? '@root/' . $name : '@file/' . $destinationRelative;
            db_execute('UPDATE models SET relative_path = :path, name = :name, slug = :slug, updated_at = NOW() WHERE id = :id', [
                'path' => $newModelPath, 'name' => $name, 'slug' => (trim(preg_replace('/[^a-z0-9]+/u', '-', mb_strtolower($name)) ?? '', '-') ?: 'model'), 'id' => (int) $file['model_id'],
            ]);
        }
        });
    } catch (Throwable $exception) {
        @rename($destination, $source);
        throw $exception;
    }
    queue_library_scan((int) $file['library_id']);
    return (array) db_one('SELECT * FROM model_files WHERE id = :id', ['id' => $fileId]);
}

function copy_model_folder(int $modelId, string $destinationCategoryPath, ?int $destinationLibraryId = null): array
{
    $model = db_one('SELECT m.*, l.mode FROM models m JOIN libraries l ON l.id = m.library_id WHERE m.id = :id AND m.missing_at IS NULL', ['id' => $modelId]);
    if ($model === null) {
        throw new InvalidArgumentException('The model was not found in a writable library.');
    }
    if (str_starts_with((string) $model['relative_path'], '@root/')) {
        throw new RuntimeException('Root-level models must be placed in a model folder before copying.');
    }
    $sourceLibrary = library_by_id((int) $model['library_id']);
    $libraryId = $destinationLibraryId ?? (int) $model['library_id'];
    $library = library_by_id($libraryId, true);
    $destinationCategoryPath = normalize_library_relative_path($destinationCategoryPath);
    if ($destinationCategoryPath !== '' && category_by_path($libraryId, $destinationCategoryPath) === null) {
        throw new InvalidArgumentException('The destination folder was not found.');
    }
    $source = library_absolute_path($sourceLibrary, (string) $model['relative_path']);
    $destinationParent = library_absolute_path($library, $destinationCategoryPath);
    $folderName = unique_copy_folder_name($destinationParent, relative_basename((string) $model['relative_path']));
    $destinationRelative = $destinationCategoryPath === '' ? $folderName : $destinationCategoryPath . '/' . $folderName;
    $destination = $destinationParent . DIRECTORY_SEPARATOR . $folderName;
    copy_path_recursive($source, $destination);

    try {
        $newModelId = db_transaction(static function () use ($model, $libraryId, $destinationCategoryPath, $destinationRelative, $folderName): int {
            $category = category_by_path($libraryId, $destinationCategoryPath);
            $created = db_one(
                <<<'SQL'
INSERT INTO models (
    library_id, category_id, name, slug, relative_path, description, notes,
    creator_name, license_identifier, source_url, external_metadata,
    generated_preview_status, geometry_stats
) VALUES (
    :library_id, :category_id, :name, :slug, :relative_path, :description, :notes,
    :creator_name, :license_identifier, :source_url, CAST(:external_metadata AS jsonb),
    'pending', CAST(:geometry_stats AS jsonb)
) RETURNING id
SQL,
                [
                    'library_id' => $libraryId,
                    'category_id' => $category['id'] ?? null,
                    'name' => $folderName,
                    'slug' => mb_strtolower(preg_replace('/[^A-Za-z0-9]+/', '-', $folderName) ?? 'model'),
                    'relative_path' => $destinationRelative,
                    'description' => $model['description'],
                    'notes' => $model['notes'],
                    'creator_name' => $model['creator_name'],
                    'license_identifier' => $model['license_identifier'],
                    'source_url' => $model['source_url'],
                    'external_metadata' => database_json_text($model['external_metadata'] ?? []),
                    'geometry_stats' => database_json_text($model['geometry_stats'] ?? []),
                ]
            );
            $newModelId = (int) $created['id'];
            $files = db_all('SELECT * FROM model_files WHERE model_id = :id AND missing_at IS NULL ORDER BY id', ['id' => (int) $model['id']]);
            $previewId = null;
            foreach ($files as $sourceFile) {
                $suffix = substr((string) $sourceFile['relative_path'], strlen((string) $model['relative_path']));
                $newRelative = $destinationRelative . $suffix;
                $inserted = db_one(
                    <<<'SQL'
INSERT INTO model_files (
    model_id, relative_path, filename, extension, media_type, size_bytes,
    sha256, source_sha512, modified_at, is_preview, is_primary, external_metadata
) VALUES (
    :model_id, :relative_path, :filename, :extension, :media_type, :size_bytes,
    :sha256, :source_sha512, :modified_at, :is_preview, :is_primary, CAST(:external_metadata AS jsonb)
) RETURNING id
SQL,
                    [
                        'model_id' => $newModelId,
                        'relative_path' => $newRelative,
                        'filename' => $sourceFile['filename'],
                        'extension' => $sourceFile['extension'],
                        'media_type' => $sourceFile['media_type'],
                        'size_bytes' => $sourceFile['size_bytes'],
                        'sha256' => $sourceFile['sha256'],
                        'source_sha512' => $sourceFile['source_sha512'],
                        'modified_at' => $sourceFile['modified_at'],
                        'is_preview' => $sourceFile['is_preview'],
                        'is_primary' => $sourceFile['is_primary'],
                        'external_metadata' => database_json_text($sourceFile['external_metadata'] ?? []),
                    ]
                );
                db_execute('INSERT INTO file_filament_usage (model_file_id, grams) SELECT :new_id, grams FROM file_filament_usage WHERE model_file_id = :source_id', ['new_id'=>(int)$inserted['id'], 'source_id'=>(int)$sourceFile['id']]);
                if ((int) ($model['preview_file_id'] ?? 0) === (int) $sourceFile['id']) {
                    $previewId = (int) $inserted['id'];
                }
            }
            if ($previewId !== null) {
                db_execute('UPDATE models SET preview_file_id = :preview_id WHERE id = :id', ['preview_id' => $previewId, 'id' => $newModelId]);
            }
            db_execute('INSERT INTO model_tags (model_id, tag_id) SELECT :new_id, tag_id FROM model_tags WHERE model_id = :source_id ON CONFLICT DO NOTHING', ['new_id' => $newModelId, 'source_id' => (int) $model['id']]);
            return $newModelId;
        });
    } catch (Throwable $exception) {
        remove_path_recursive($destination);
        throw $exception;
    }
    queue_library_scan($libraryId);
    return ['model_id' => $newModelId, 'destination_path' => $destinationRelative];
}

function copy_category_folder(int $categoryId, string $destinationParentPath, ?int $destinationLibraryId = null): array
{
    $category = db_one('SELECT c.*, l.mode FROM categories c JOIN libraries l ON l.id = c.library_id WHERE c.id = :id AND c.missing_at IS NULL', ['id' => $categoryId]);
    if ($category === null) {
        throw new InvalidArgumentException('The folder was not found in a writable library.');
    }
    $sourceLibrary = library_by_id((int) $category['library_id']);
    $libraryId = $destinationLibraryId ?? (int) $category['library_id'];
    $library = library_by_id($libraryId, true);
    $destinationParentPath = normalize_library_relative_path($destinationParentPath);
    if ($destinationParentPath !== '' && category_by_path($libraryId, $destinationParentPath) === null) {
        throw new InvalidArgumentException('The destination folder was not found.');
    }
    if ($libraryId === (int) $category['library_id'] && $destinationParentPath !== '' && path_is_same_or_descendant($destinationParentPath, (string) $category['relative_path'])) {
        throw new RuntimeException('A folder cannot be copied inside itself.');
    }
    $source = library_absolute_path($sourceLibrary, (string) $category['relative_path']);
    $destinationParent = library_absolute_path($library, $destinationParentPath);
    $folderName = unique_copy_folder_name($destinationParent, (string) $category['name']);
    $destinationRelative = $destinationParentPath === '' ? $folderName : $destinationParentPath . '/' . $folderName;
    $destination = $destinationParent . DIRECTORY_SEPARATOR . $folderName;
    copy_path_recursive($source, $destination);
    try {
        $created = ensure_category_path($libraryId, $destinationRelative);
        if ($created === null) {
            throw new RuntimeException('Unable to create the copied folder record.');
        }
    } catch (Throwable $exception) {
        remove_path_recursive($destination);
        throw $exception;
    }
    queue_library_scan($libraryId);
    return ['category_id' => (int) $created['id'], 'destination_path' => $destinationRelative];
}

function copy_model_file(int $fileId, string $destinationCategoryPath, ?int $destinationModelId, string $conflictMode, ?int $destinationLibraryId = null): array
{
    $file = db_one(
        'SELECT mf.*, m.library_id, m.relative_path AS source_model_path, l.mode FROM model_files mf JOIN models m ON m.id = mf.model_id JOIN libraries l ON l.id = m.library_id WHERE mf.id = :id AND mf.missing_at IS NULL AND m.missing_at IS NULL',
        ['id' => $fileId]
    );
    if ($file === null) {
        throw new InvalidArgumentException('The file was not found in a writable library.');
    }
    if (!in_array($conflictMode, ['rename', 'replace', 'skip'], true)) {
        $conflictMode = 'rename';
    }
    $sourceLibrary = library_by_id((int) $file['library_id']);
    $libraryId = $destinationLibraryId ?? (int) $file['library_id'];
    $library = library_by_id($libraryId, true);
    $source = library_absolute_path($sourceLibrary, (string) $file['relative_path']);
    $destinationCategoryPath = normalize_library_relative_path($destinationCategoryPath);
    $newModelId = null;
    if ($destinationModelId !== null && $destinationModelId > 0) {
        $destinationModel = db_one('SELECT * FROM models WHERE id = :id AND library_id = :library_id AND missing_at IS NULL', ['id' => $destinationModelId, 'library_id' => $libraryId]);
        if ($destinationModel === null) {
            throw new InvalidArgumentException('The destination model folder was not found.');
        }
        $destinationModelPath = (string) $destinationModel['relative_path'];
        $destinationDirectory = library_absolute_path($library, $destinationModelPath);
    } else {
        if ($destinationCategoryPath !== '' && category_by_path($libraryId, $destinationCategoryPath) === null) {
            throw new InvalidArgumentException('The destination folder was not found.');
        }
        $destinationParent = library_absolute_path($library, $destinationCategoryPath);
        $folderName = unique_copy_folder_name($destinationParent, pathinfo((string) $file['filename'], PATHINFO_FILENAME));
        $destinationDirectory = $destinationParent . DIRECTORY_SEPARATOR . $folderName;
        if (!mkdir($destinationDirectory, 0770, false)) {
            throw new RuntimeException('Unable to create the destination model folder.');
        }
        $destinationModelPath = $destinationCategoryPath === '' ? $folderName : $destinationCategoryPath . '/' . $folderName;
        $category = category_by_path($libraryId, $destinationCategoryPath);
        $created = db_one('INSERT INTO models (library_id, category_id, name, slug, relative_path) VALUES (:library_id, :category_id, :name, :slug, :path) RETURNING id', [
            'library_id' => $libraryId,
            'category_id' => $category['id'] ?? null,
            'name' => $folderName,
            'slug' => mb_strtolower(preg_replace('/[^A-Za-z0-9]+/', '-', $folderName) ?? 'model'),
            'path' => $destinationModelPath,
        ]);
        $destinationModelId = $newModelId = (int) $created['id'];
    }

    $filename = (string) $file['filename'];
    $destination = $destinationDirectory . DIRECTORY_SEPARATOR . $filename;
    if (file_exists($destination)) {
        if ($conflictMode === 'skip') {
            throw new RuntimeException('The destination already contains a file with that name.');
        }
        if ($conflictMode === 'rename') {
            $filename = unique_destination_filename($destinationDirectory, $filename);
            $destination = $destinationDirectory . DIRECTORY_SEPARATOR . $filename;
        } else {
            if (!unlink($destination)) {
                throw new RuntimeException('Unable to replace the destination file.');
            }
            db_execute('UPDATE model_files SET missing_at = COALESCE(missing_at, NOW()) WHERE model_id = :model_id AND filename = :filename AND missing_at IS NULL', ['model_id' => $destinationModelId, 'filename' => $filename]);
        }
    }
    copy_path_recursive($source, $destination);
    $destinationRelative = $destinationModelPath . '/' . $filename;
    try {
        $inserted = db_one(
            <<<'SQL'
INSERT INTO model_files (
    model_id, relative_path, filename, extension, media_type, size_bytes,
    sha256, source_sha512, modified_at, is_preview, is_primary, external_metadata
) VALUES (
    :model_id, :relative_path, :filename, :extension, :media_type, :size_bytes,
    :sha256, :source_sha512, :modified_at, FALSE, FALSE, CAST(:external_metadata AS jsonb)
) RETURNING id
SQL,
            [
                'model_id' => $destinationModelId,
                'relative_path' => $destinationRelative,
                'filename' => $filename,
                'extension' => mb_strtolower((string) pathinfo($filename, PATHINFO_EXTENSION)),
                'media_type' => mime_content_type($destination) ?: $file['media_type'],
                'size_bytes' => filesize($destination),
                'sha256' => hash_file('sha256', $destination),
                'source_sha512' => $file['source_sha512'],
                'modified_at' => gmdate('c', filemtime($destination) ?: time()),
                'external_metadata' => database_json_text($file['external_metadata'] ?? []),
            ]
        );
        db_execute('INSERT INTO file_filament_usage (model_file_id, grams) SELECT :new_id, grams FROM file_filament_usage WHERE model_file_id = :source_id', ['new_id'=>(int)$inserted['id'], 'source_id'=>$fileId]);
        if (in_array(mb_strtolower((string) pathinfo($filename, PATHINFO_EXTENSION)), image_extensions(), true)) {
            db_execute('UPDATE models SET preview_file_id = COALESCE(preview_file_id, :file_id) WHERE id = :model_id', ['file_id' => (int) $inserted['id'], 'model_id' => $destinationModelId]);
        }
    } catch (Throwable $exception) {
        @unlink($destination);
        if ($newModelId !== null) {
            @rmdir($destinationDirectory);
            db_execute('DELETE FROM models WHERE id = :id', ['id' => $newModelId]);
        }
        throw $exception;
    }
    queue_library_scan($libraryId);
    return ['file_id' => (int) $inserted['id'], 'destination_model_id' => $destinationModelId, 'destination_path' => $destinationRelative];
}
