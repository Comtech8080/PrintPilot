<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/security.php';

function assert_true(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "Authentication test failed: {$message}\n");
        exit(1);
    }
}

$binarySecret = '12345678901234567890';
$encoded = base32_encode($binarySecret);
assert_true(base32_decode($encoded) === $binarySecret, 'Base32 round trip failed.');
assert_true(totp_code($encoded, 59) === '287082', 'RFC 6238 compatible six-digit TOTP vector failed.');

$codes = generate_recovery_codes(5);
assert_true(count($codes) === 5, 'Recovery code count is incorrect.');
assert_true(count(array_unique($codes)) === 5, 'Recovery codes must be unique.');
$hashes = hash_recovery_codes($codes);
assert_true(password_verify($codes[0], $hashes[0]), 'Recovery code hashing failed.');

$permissions = user_permissions(['role' => 'member', 'permissions' => ['upload_models' => false, 'view_audit' => true]]);
assert_true(($permissions['upload_models'] ?? true) === false, 'Explicit permission denial was not applied.');
assert_true(($permissions['view_audit'] ?? false) === true, 'Explicit permission grant was not applied.');

fwrite(STDOUT, "Authentication and MFA tests passed.\n");
