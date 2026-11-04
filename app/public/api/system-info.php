<?php
declare(strict_types=1);
require_once __DIR__ . '/../../src/bootstrap.php';
require_once __DIR__ . '/../../src/system_info.php';
$user=require_authentication();
require_real_user($user);
require_permission($user,'manage_settings');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
session_write_close();
try { echo json_encode(['status'=>'ok','system'=>collect_system_info()],JSON_THROW_ON_ERROR); }
catch(Throwable $e) { http_response_code(500);echo json_encode(['status'=>'error','message'=>'Unable to read system information. Check server logs or try again.']); }
