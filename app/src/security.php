<?php
declare(strict_types=1);

function start_secure_session(): void
{
    if (PHP_SAPI === 'cli' || session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    // Cookie security must follow the transport used for this request. A global
    // secure-cookie override makes direct HTTP recovery impossible because the
    // browser correctly refuses to return the session cookie, which in turn
    // makes every CSRF token fail. Tailscale and conventional TLS proxies set
    // one of the forwarded HTTPS indicators below.
    $forwardedProto = mb_strtolower(trim(explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))[0]));
    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || $forwardedProto === 'https'
        || mb_strtolower((string) ($_SERVER['HTTP_X_FORWARDED_SSL'] ?? '')) === 'on';
    session_name('printpilot_session');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function csrf_token(): string
{
    start_secure_session();
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return (string) $_SESSION['csrf_token'];
}

function verify_csrf(): void
{
    start_secure_session();
    $provided = $_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!is_string($provided) || !hash_equals(csrf_token(), $provided)) {
        http_response_code(419);
        throw new RuntimeException('The form expired or failed CSRF validation. Refresh the page and try again.');
    }
}

function owner_exists(): bool
{
    try {
        $row = db_one("SELECT EXISTS (SELECT 1 FROM users WHERE role = 'owner' AND active = TRUE) AS present");
        return ($row['present'] ?? false) === true || ($row['present'] ?? '') === 't' || ($row['present'] ?? 0) === 1;
    } catch (Throwable) {
        return false;
    }
}

function login_required(): bool
{
    try {
        return setting_bool('authentication.login_required', true);
    } catch (Throwable) {
        return true;
    }
}

function anonymous_user(): array
{
    $role = 'viewer';
    try {
        $configured = (string) setting_value('authentication.anonymous_role', 'viewer');
        if (in_array($configured, ['viewer', 'member'], true)) {
            $role = $configured;
        }
    } catch (Throwable) {
    }
    return [
        'id' => 0,
        'uuid' => '00000000-0000-0000-0000-000000000000',
        'email' => '',
        'display_name' => 'Guest',
        'role' => $role,
        'active' => true,
        'last_login_at' => null,
        'permissions' => '{}',
        'mfa_enabled' => false,
        'is_anonymous' => true,
    ];
}

function open_access_administrator(): array
{
    $user = db_one('SELECT id, uuid, email, display_name, role, active, last_login_at, permissions, mfa_enabled FROM users WHERE is_open_access = TRUE');
    if ($user === null) throw new RuntimeException('Open-access administrator is unavailable. Apply the latest database migrations.');
    $user['role'] = 'admin';
    $user['permissions'] = [];
    $user['is_anonymous'] = false;
    $user['is_open_access'] = true;
    return $user;
}

function current_user(): ?array
{
    start_secure_session();
    if (!login_required()) return open_access_administrator();
    $id = $_SESSION['user_id'] ?? null;
    if (is_int($id) || ctype_digit((string) $id)) {
        $user = db_one('SELECT id, uuid, email, display_name, role, active, last_login_at, permissions, mfa_enabled, mfa_enrolled_at FROM users WHERE id = :id AND active = TRUE', ['id' => (int) $id]);
        if ($user !== null) {
            $user['is_anonymous'] = false;
            return $user;
        }
        unset($_SESSION['user_id']);
    }
    return login_required() ? null : anonymous_user();
}

function is_anonymous_user(?array $user): bool
{
    return $user !== null && !empty($user['is_anonymous']);
}

function require_authentication(): array
{
    $user = current_user();
    if ($user === null) {
        header('Location: ?page=login');
        exit;
    }
    return $user;
}

function require_real_user(?array $user = null): array
{
    $user ??= current_user();
    if ($user === null || is_anonymous_user($user)) {
        start_secure_session();
        $_SESSION['return_after_login'] = $_SERVER['REQUEST_URI'] ?? '?page=dashboard';
        header('Location: ?page=login&admin=1');
        exit;
    }
    return $user;
}

function available_permission_labels(): array
{
    return [
        'view_library' => 'View libraries and previews',
        'upload_models' => 'Upload files and model projects',
        'manage_models' => 'Rename, move, edit, and delete models and files',
        'manage_libraries' => 'Create, scan, and remove libraries',
        'manage_print_jobs' => 'Manage printers and print jobs',
        'manage_inventory' => 'Manage filament inventory',
        'manage_packages' => 'Validate, install, and roll back packages',
        'manage_users' => 'Create and administer users',
        'manage_settings' => 'Change application settings',
        'view_audit' => 'View activity and audit history',
    ];
}

function role_default_permissions(string $role): array
{
    $all = [
        'view_library', 'upload_models', 'manage_models', 'manage_libraries',
        'manage_print_jobs', 'manage_inventory', 'manage_packages',
        'manage_users', 'manage_settings', 'view_audit',
    ];
    return match ($role) {
        'owner' => array_fill_keys($all, true),
        'admin' => array_fill_keys($all, true),
        'member' => array_fill_keys(['view_library', 'upload_models', 'manage_models', 'manage_print_jobs', 'manage_inventory'], true),
        default => ['view_library' => true],
    };
}

function user_permissions(array $user): array
{
    $permissions = role_default_permissions((string) ($user['role'] ?? 'viewer'));
    $custom = $user['permissions'] ?? [];
    if (is_string($custom)) {
        $custom = json_decode($custom, true);
    }
    if (is_array($custom)) {
        foreach ($custom as $permission => $allowed) {
            if (is_string($permission) && array_key_exists($permission, $permissions) || is_string($permission)) {
                $permissions[$permission] = (bool) $allowed;
            }
        }
    }
    return $permissions;
}

function user_has_permission(array $user, string $permission): bool
{
    if (($user['role'] ?? '') === 'owner') {
        return true;
    }
    return (bool) (user_permissions($user)[$permission] ?? false);
}

function require_permission(array $user, string $permission): void
{
    if (!user_has_permission($user, $permission)) {
        http_response_code(403);
        throw new RuntimeException('You do not have permission to perform this action.');
    }
}

function require_role(array $user, array $roles): void
{
    if (is_anonymous_user($user) || !in_array((string) ($user['role'] ?? ''), $roles, true)) {
        http_response_code(403);
        throw new RuntimeException('You do not have permission to perform this action.');
    }
}

function begin_password_login(string $email, string $password): string
{
    $user = db_one('SELECT id, email, display_name, password_hash, role, active, mfa_enabled, mfa_secret FROM users WHERE LOWER(email) = LOWER(:email)', ['email' => trim($email)]);
    if ($user === null || !$user['active'] || !password_verify($password, (string) $user['password_hash'])) {
        usleep(250000);
        return 'failed';
    }

    start_secure_session();
    if (!empty($user['mfa_enabled']) && !empty($user['mfa_secret'])) {
        session_regenerate_id(true);
        unset($_SESSION['user_id']);
        $_SESSION['mfa_pending_user_id'] = (int) $user['id'];
        $_SESSION['mfa_pending_started_at'] = time();
        return 'mfa_required';
    }

    complete_login((int) $user['id']);
    if (mfa_policy_requires_enrollment($user)) {
        $_SESSION['mfa_enrollment_required'] = true;
        return 'mfa_enrollment_required';
    }
    return 'authenticated';
}

function complete_login(int $userId): void
{
    start_secure_session();
    session_regenerate_id(true);
    $_SESSION['user_id'] = $userId;
    unset($_SESSION['mfa_pending_user_id'], $_SESSION['mfa_pending_started_at']);
    db_execute('UPDATE users SET last_login_at = NOW() WHERE id = :id', ['id' => $userId]);
    audit('auth.login', 'user', $userId, 'User signed in');
}

function verify_pending_mfa_login(string $code): bool
{
    start_secure_session();
    $userId = (int) ($_SESSION['mfa_pending_user_id'] ?? 0);
    $started = (int) ($_SESSION['mfa_pending_started_at'] ?? 0);
    if ($userId <= 0 || $started <= 0 || time() - $started > 600) {
        unset($_SESSION['mfa_pending_user_id'], $_SESSION['mfa_pending_started_at']);
        return false;
    }
    $user = db_one('SELECT id, mfa_secret, mfa_recovery_codes FROM users WHERE id = :id AND active = TRUE AND mfa_enabled = TRUE', ['id' => $userId]);
    if ($user === null || !verify_mfa_code_for_user($user, $code, true)) {
        usleep(250000);
        return false;
    }
    complete_login($userId);
    return true;
}

function login_user(string $email, string $password): bool
{
    return begin_password_login($email, $password) === 'authenticated';
}

function logout_user(): void
{
    start_secure_session();
    $userId = $_SESSION['user_id'] ?? null;
    if ($userId !== null) {
        audit('auth.logout', 'user', (int) $userId, 'User signed out');
    }
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'] ?? '', $params['secure'], $params['httponly']);
    }
    session_destroy();
}

function mfa_policy_requires_enrollment(array $user): bool
{
    if (!empty($user['is_open_access']) && !login_required()) return false;
    $policy = (string) setting_value('authentication.mfa_policy', 'optional');
    if ($policy === 'all') {
        return empty($user['mfa_enabled']);
    }
    return $policy === 'administrators' && in_array((string) ($user['role'] ?? ''), ['owner', 'admin'], true) && empty($user['mfa_enabled']);
}

function base32_encode(string $binary): string
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = '';
    foreach (str_split($binary) as $character) {
        $bits .= str_pad(decbin(ord($character)), 8, '0', STR_PAD_LEFT);
    }
    $output = '';
    foreach (str_split($bits, 5) as $chunk) {
        $output .= $alphabet[bindec(str_pad($chunk, 5, '0', STR_PAD_RIGHT))];
    }
    return $output;
}

function base32_decode(string $encoded): string
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $encoded = strtoupper(preg_replace('/[^A-Z2-7]/i', '', $encoded) ?? '');
    $bits = '';
    foreach (str_split($encoded) as $character) {
        $position = strpos($alphabet, $character);
        if ($position === false) {
            throw new InvalidArgumentException('Invalid MFA secret.');
        }
        $bits .= str_pad(decbin($position), 5, '0', STR_PAD_LEFT);
    }
    $output = '';
    foreach (str_split($bits, 8) as $chunk) {
        if (strlen($chunk) === 8) {
            $output .= chr(bindec($chunk));
        }
    }
    return $output;
}

function generate_mfa_secret(): string
{
    return base32_encode(random_bytes(20));
}

function mfa_encryption_key(): string
{
    $secret = env_value('APP_SECRET', env_value('APP_KEY', ''));
    if ($secret === null || strlen($secret) < 32) {
        throw new RuntimeException('APP_KEY is not configured for MFA secret protection.');
    }
    return hash('sha256', $secret, true);
}

function encrypt_mfa_secret(string $secret): string
{
    $iv = random_bytes(12);
    $tag = '';
    $ciphertext = openssl_encrypt($secret, 'aes-256-gcm', mfa_encryption_key(), OPENSSL_RAW_DATA, $iv, $tag);
    if ($ciphertext === false) {
        throw new RuntimeException('Unable to protect the MFA secret.');
    }
    return base64_encode($iv . $tag . $ciphertext);
}

function decrypt_mfa_secret(string $encrypted): string
{
    $payload = base64_decode($encrypted, true);
    if ($payload === false || strlen($payload) < 29) {
        throw new RuntimeException('The stored MFA secret is invalid.');
    }
    $iv = substr($payload, 0, 12);
    $tag = substr($payload, 12, 16);
    $ciphertext = substr($payload, 28);
    $plaintext = openssl_decrypt($ciphertext, 'aes-256-gcm', mfa_encryption_key(), OPENSSL_RAW_DATA, $iv, $tag);
    if ($plaintext === false) {
        throw new RuntimeException('Unable to read the MFA secret.');
    }
    return $plaintext;
}

function totp_code(string $base32Secret, ?int $timestamp = null): string
{
    $counter = intdiv($timestamp ?? time(), 30);
    $binaryCounter = pack('N2', ($counter >> 32) & 0xffffffff, $counter & 0xffffffff);
    $hash = hash_hmac('sha1', $binaryCounter, base32_decode($base32Secret), true);
    $offset = ord($hash[19]) & 0x0f;
    $value = ((ord($hash[$offset]) & 0x7f) << 24)
        | ((ord($hash[$offset + 1]) & 0xff) << 16)
        | ((ord($hash[$offset + 2]) & 0xff) << 8)
        | (ord($hash[$offset + 3]) & 0xff);
    return str_pad((string) ($value % 1000000), 6, '0', STR_PAD_LEFT);
}

function verify_totp(string $secret, string $code, int $window = 1): bool
{
    $code = preg_replace('/\D+/', '', $code) ?? '';
    if (strlen($code) !== 6) {
        return false;
    }
    $now = time();
    for ($offset = -$window; $offset <= $window; $offset++) {
        if (hash_equals(totp_code($secret, $now + ($offset * 30)), $code)) {
            return true;
        }
    }
    return false;
}

function generate_recovery_codes(int $count = 10): array
{
    $codes = [];
    for ($index = 0; $index < $count; $index++) {
        $raw = strtoupper(bin2hex(random_bytes(5)));
        $codes[] = substr($raw, 0, 5) . '-' . substr($raw, 5, 5);
    }
    return $codes;
}

function hash_recovery_codes(array $codes): array
{
    return array_map(static fn(string $code): string => password_hash(strtoupper(trim($code)), PASSWORD_DEFAULT), $codes);
}

function verify_mfa_code_for_user(array $user, string $code, bool $consumeRecoveryCode = false): bool
{
    $code = strtoupper(trim($code));
    if ($code === '') {
        return false;
    }
    $encrypted = (string) ($user['mfa_secret'] ?? '');
    if ($encrypted !== '' && verify_totp(decrypt_mfa_secret($encrypted), $code)) {
        return true;
    }
    $hashes = $user['mfa_recovery_codes'] ?? [];
    if (is_string($hashes)) {
        $hashes = json_decode($hashes, true);
    }
    if (!is_array($hashes)) {
        return false;
    }
    foreach ($hashes as $index => $hash) {
        if (is_string($hash) && password_verify($code, $hash)) {
            if ($consumeRecoveryCode && isset($user['id'])) {
                unset($hashes[$index]);
                db_execute('UPDATE users SET mfa_recovery_codes = CAST(:codes AS jsonb), updated_at = NOW() WHERE id = :id', [
                    'codes' => json_encode(array_values($hashes), JSON_THROW_ON_ERROR),
                    'id' => (int) $user['id'],
                ]);
                audit('auth.mfa_recovery_used', 'user', (int) $user['id'], 'MFA recovery code used');
            }
            return true;
        }
    }
    return false;
}

function mfa_provisioning_uri(array $user, string $secret): string
{
    $issuer = rawurlencode(app_name());
    $label = rawurlencode(app_name() . ':' . (string) $user['email']);
    return "otpauth://totp/{$label}?secret=" . rawurlencode($secret) . "&issuer={$issuer}&algorithm=SHA1&digits=6&period=30";
}

function mfa_qr_svg(string $provisioningUri): string
{
    $binary = trim((string) shell_exec('command -v qrencode 2>/dev/null'));
    if ($binary === '') {
        return '';
    }
    $command = escapeshellarg($binary) . ' -t SVG -m 2 -s 5 -o - ' . escapeshellarg($provisioningUri) . ' 2>/dev/null';
    $svg = shell_exec($command);
    return is_string($svg) ? $svg : '';
}

function audit(string $action, ?string $entityType = null, ?int $entityId = null, ?string $details = null, array $metadata = []): void
{
    $user = null;
    try {
        $user = current_user();
    } catch (Throwable) {
    }

    db_execute(
        'INSERT INTO audit_log (user_id, action, entity_type, entity_id, details, metadata, ip_address, user_agent) VALUES (:user_id, :action, :entity_type, :entity_id, :details, CAST(:metadata AS jsonb), :ip_address, :user_agent)',
        [
            'user_id' => !empty($user['id']) ? (int) $user['id'] : null,
            'action' => $action,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'details' => $details,
            'metadata' => json_encode($metadata, JSON_UNESCAPED_SLASHES),
            'ip_address' => $_SERVER['REMOTE_ADDR'] ?? null,
            'user_agent' => isset($_SERVER['HTTP_USER_AGENT']) ? substr((string) $_SERVER['HTTP_USER_AGENT'], 0, 500) : null,
        ]
    );
}

function e(?string $value): string
{
    return htmlspecialchars($value ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function flash(string $type, string $message): void
{
    start_secure_session();
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

function consume_flashes(): array
{
    start_secure_session();
    $messages = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return is_array($messages) ? $messages : [];
}

function verify_user_password(int $userId, string $password): bool
{
    $row = db_one('SELECT password_hash FROM users WHERE id = :id AND active = TRUE', ['id' => $userId]);
    return $row !== null && password_verify($password, (string) $row['password_hash']);
}
