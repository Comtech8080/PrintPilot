<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/filament_usage.php';
$user = require_authentication();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
try {
    require_permission($user, 'view_library');
    $id = (int) ($_GET['id'] ?? 0);
    $modelId = $_SERVER['REQUEST_METHOD'] === 'GET' ? (int) ($_GET['model_id'] ?? 0) : 0;
    $file = $modelId > 0
        ? db_one("SELECT mf.*, l.root_path, l.mode FROM model_files mf JOIN models m ON m.id = mf.model_id JOIN libraries l ON l.id = m.library_id WHERE m.id = :id AND mf.missing_at IS NULL AND m.missing_at IS NULL AND mf.extension IN ('stl','obj','3mf','ply','gcode','bgcode') ORDER BY mf.is_primary DESC, mf.id LIMIT 1", ['id'=>$modelId])
        : db_one('SELECT mf.*, l.root_path, l.mode FROM model_files mf JOIN models m ON m.id = mf.model_id JOIN libraries l ON l.id = m.library_id WHERE mf.id = :id AND mf.missing_at IS NULL AND m.missing_at IS NULL', ['id'=>$id]);
    if ($file === null) throw new InvalidArgumentException('File not found.');
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        verify_csrf(); require_permission($user, 'manage_models');
        if (!in_array($file['mode'], ['managed','imported'], true)) throw new RuntimeException('This library is read-only.');
        $raw = trim((string)($_POST['grams'] ?? ''));
        if ($raw === '') db_execute('DELETE FROM file_filament_usage WHERE model_file_id = :id', ['id'=>$id]);
        else {
            if (!preg_match('/^\d+(?:\.\d{1,3})?$/', $raw) || (float)$raw > 1000000) throw new InvalidArgumentException('Enter a weight from 0 to 1,000,000 grams, with up to three decimal places.');
            db_execute('INSERT INTO file_filament_usage (model_file_id, grams) VALUES (:id, :grams) ON CONFLICT (model_file_id) DO UPDATE SET grams = EXCLUDED.grams, updated_at = NOW()', ['id'=>$id,'grams'=>$raw]);
        }
        audit('file.filament_usage_updated','model_file',$id,'Filament estimate updated');
    }
    session_write_close();
    $usage = file_filament_usage($file);
    echo json_encode(['status'=>'ok','usage'=>$usage,'label'=>filament_usage_label($usage)],JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    http_response_code(422);
    echo json_encode(['status'=>'error','message'=>$e->getMessage()],JSON_THROW_ON_ERROR);
}
