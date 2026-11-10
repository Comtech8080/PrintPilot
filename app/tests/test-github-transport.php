<?php
declare(strict_types=1);
// Run with php -n: simulate GitHub responses without contacting a network.
if (extension_loaded('curl')) { fwrite(STDERR, "Run this isolated transport test with php -n.\n"); exit(1); }
foreach (['CURLOPT_HTTPHEADER','CURLOPT_FOLLOWLOCATION','CURLOPT_CONNECTTIMEOUT','CURLOPT_TIMEOUT','CURLOPT_PROTOCOLS','CURLPROTO_HTTPS','CURLOPT_SSL_VERIFYPEER','CURLOPT_SSL_VERIFYHOST','CURLOPT_HEADERFUNCTION','CURLOPT_WRITEFUNCTION','CURLINFO_RESPONSE_CODE'] as $index => $name) define($name, $index + 1);
$responses = []; $requests = [];
if (!extension_loaded('curl')) {
function curl_init(string $url): object { return (object) ['url' => $url, 'options' => []]; }
function curl_setopt_array(object $handle, array $options): void { $handle->options = $options; }
function curl_exec(object $handle): bool {
    global $responses, $requests;
    $requests[] = $handle;
    $reply = array_shift($responses);
    if ($reply === null) throw new LogicException('Unexpected request');
    $handle->code = $reply['code'];
    $header = $handle->options[CURLOPT_HEADERFUNCTION];
    $header($handle, 'HTTP/2 ' . $reply['code'] . "\r\n");
    if (isset($reply['location'])) $header($handle, 'Location: ' . $reply['location'] . "\r\n");
    return ($handle->options[CURLOPT_WRITEFUNCTION])($handle, $reply['body'] ?? '') === strlen($reply['body'] ?? '');
}
function curl_getinfo(object $handle, int $option): int { return $handle->code; }
function curl_close(object $handle): void {}
}
require_once __DIR__ . '/../src/github_updates.php';
function check(bool $value, string $message): void { if (!$value) throw new RuntimeException($message); }
function failure(callable $call, string $text): void { try { $call(); } catch (RuntimeException $e) { check(str_contains($e->getMessage(), $text), $e->getMessage()); return; } throw new LogicException('Expected failure'); }
$responses = [['code'=>302,'location'=>'https://release-assets.githubusercontent.com/file','body'=>'redirect'], ['code'=>200,'body'=>'package']];
check(github_update_read('https://api.github.com/repos/a/b/releases/assets/1', 'test-token', 100, true) === 'package', 'Redirect body contaminated file');
check(in_array('Authorization: Bearer test-token', $requests[0]->options[CURLOPT_HTTPHEADER]), 'Missing API token');
check(!in_array('Authorization: Bearer test-token', $requests[1]->options[CURLOPT_HTTPHEADER]), 'Token leaked to download host');
foreach ([401,403,404,500] as $code) { $responses = [['code'=>$code,'body'=>'private error']]; failure(fn() => github_update_read('https://api.github.com/a','',100), $code === 401 || $code === 403 ? 'denied' : ($code === 404 ? 'No published' : 'HTTP 500')); }
$responses = [['code'=>200,'body'=>str_repeat('a',101)]]; failure(fn() => github_update_read('https://api.github.com/a','',100), 'exceeds');
$responses = [['code'=>302,'location'=>'https://evil.test/file']]; failure(fn() => github_update_read('https://api.github.com/a','test-token',100), 'unsupported');
echo "GitHub transport tests passed: redirects, token isolation, HTTP errors, size limits, and unsafe targets.\n";

$testRoot = sys_get_temp_dir() . '/printpilot-github-' . bin2hex(random_bytes(8));
$writes = []; $queued = [];
function setting_value(string $key, mixed $default = null): mixed { return ''; }
function app_version(): string { return '0.12.76'; }
function app_data_dir(): string { global $testRoot; return $testRoot; }
function effective_package_upload_limit_mb(): int { return 1; }
function uuid_v4(): string { return bin2hex(random_bytes(16)); }
function db_execute(string $sql, array $params): void { global $writes; $writes[] = $params; }
function queue_package_manager_request(string $action, string $id): void { global $queued; $queued[] = [$action, $id]; }
$package = 'simulated release bytes';
$release = ['tag_name'=>'v0.12.77','assets'=>[
    ['id'=>1,'name'=>'printpilot-0.12.77.tar.gz','size'=>strlen($package),'state'=>'uploaded'],
    ['id'=>2,'name'=>'printpilot-0.12.77.tar.gz.sha256','size'=>100,'state'=>'uploaded'],
]];
try {
    $responses = [['code'=>200,'body'=>json_encode($release)], ['code'=>200,'body'=>hash('sha256',$package) . '  printpilot-0.12.77.tar.gz'], ['code'=>200,'body'=>$package]];
    $id = github_download_update(['id'=>1], '0.12.77');
    check(count($writes) === 1 && $queued === [['validate', $id]], 'Download did not enter validation-only flow');
    check(file_get_contents($writes[0]['path']) === $package, 'Stored download differs');
    unlink($writes[0]['path']);
    $responses = [['code'=>200,'body'=>json_encode($release)], ['code'=>200,'body'=>str_repeat('0',64) . '  printpilot-0.12.77.tar.gz'], ['code'=>200,'body'=>$package]];
    failure(fn() => github_download_update(['id'=>1], '0.12.77'), 'checksum');
    check(count($writes) === 1 && count($queued) === 1 && glob($testRoot . '/packages/incoming/*') === [], 'Corrupt download was retained or queued');
    $responses = [['code'=>200,'body'=>json_encode($release)]];
    failure(fn() => github_download_update(['id'=>1], '0.12.78'), 'latest release changed');
    echo "GitHub download integration passed: validation-only queue, integrity rejection, cleanup, and changed-release guard.\n";
} finally {
    foreach (glob($testRoot . '/packages/incoming/*') ?: [] as $file) unlink($file);
    @rmdir($testRoot . '/packages/incoming'); @rmdir($testRoot . '/packages'); @rmdir($testRoot);
}
