<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/bootstrap.php';
require_authentication();

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$id) { http_response_code(400); exit('Invalid file ID.'); }
$file = db_one(
    "SELECT mf.*, l.root_path FROM model_files mf JOIN models m ON m.id = mf.model_id JOIN libraries l ON l.id = m.library_id WHERE mf.id = :id AND mf.missing_at IS NULL AND lower(mf.extension) = 'lyl'",
    ['id' => $id]
);
if ($file === null) { http_response_code(404); exit('Layerling file not found.'); }
try {
    $path = model_file_absolute_path($file);
} catch (Throwable) {
    http_response_code(404); exit('Layerling file is unavailable.');
}
$preview = layerling_preview_for_path($path);
header('Cache-Control: private, max-age=3600');
header('X-Content-Type-Options: nosniff');
header('Cross-Origin-Resource-Policy: same-origin');
if ($preview !== null) {
    $bytes = isset($preview['bytes']) && is_string($preview['bytes']) ? $preview['bytes'] : null;
    if ($bytes === null && isset($preview['path']) && is_readable((string) $preview['path'])) {
        $bytes = file_get_contents((string) $preview['path']) ?: null;
    }
    if (is_string($bytes) && $bytes !== '') {
        header('Content-Type: ' . (string) ($preview['mime'] ?? 'image/png'));
        header('Content-Length: ' . strlen($bytes));
        echo $bytes;
        exit;
    }
}

// Always provide a useful visual rather than a broken thumbnail when a .lyl
// was exported without a thumbnail beside or inside it.
$name = htmlspecialchars((string) pathinfo((string) $file['filename'], PATHINFO_FILENAME), ENT_QUOTES | ENT_XML1, 'UTF-8');
header('Content-Type: image/svg+xml; charset=utf-8');
$svg = '<svg xmlns="http://www.w3.org/2000/svg" width="960" height="640" viewBox="0 0 960 640">'
    . '<rect width="960" height="640" rx="32" fill="#111827"/>'
    . '<g transform="translate(480 252)" fill="none" stroke="#a78bfa" stroke-width="18" stroke-linejoin="round">'
    . '<path d="M0-126 132-50 132 102 0 178-132 102-132-50Z"/><path d="M0-126V26M132-50 0 26-132-50M0 26v152"/>'
    . '</g><text x="480" y="496" text-anchor="middle" fill="#f9fafb" font-family="system-ui,sans-serif" font-size="42" font-weight="700">' . $name . '</text>'
    . '<text x="480" y="552" text-anchor="middle" fill="#c4b5fd" font-family="system-ui,sans-serif" font-size="28">Layerling .LYL design</text>'
    . '</svg>';
header('Content-Length: ' . strlen($svg));
echo $svg;
