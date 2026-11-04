<?php
declare(strict_types=1);

$_ENV['APP_KEY'] = str_repeat('a', 64);
$_ENV['APP_URL'] = 'https://printpilot.example.test';
require_once __DIR__ . '/../src/bootstrap.php';

function assert_model_launch(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$fileId = 42;
$expiresAt = time() + 300;
$signature = model_launch_signature($fileId, $expiresAt);
assert_model_launch(strlen($signature) === 64, 'Signature must be a SHA-256 hex digest.');
assert_model_launch(model_launch_signature_is_valid($fileId, $expiresAt, $signature), 'Fresh signature was rejected.');
assert_model_launch(!model_launch_signature_is_valid($fileId + 1, $expiresAt, $signature), 'Signature was not bound to the file ID.');
assert_model_launch(!model_launch_signature_is_valid($fileId, time() - 1, $signature), 'Expired signature was accepted.');

$downloadUrl = external_model_download_url($fileId, 'Project test.3mf', 300);
assert_model_launch(str_starts_with($downloadUrl, 'https://printpilot.example.test/external-model.php/Project%20test.3mf?'), 'External URL did not preserve the 3MF filename in PATH_INFO.');

$launchUrl = bambu_studio_launch_url($fileId, 'Project test.3mf');
assert_model_launch(str_starts_with($launchUrl, 'bambustudio://open?file=https%3A%2F%2Fprintpilot.example.test%2Fexternal-model.php%2FProject%2520test.3mf%3F'), 'Bambu Studio protocol URL is invalid.');

echo "Model launch tests passed.\n";
