<?php
declare(strict_types=1);

const PRINTPILOT_ROOT = __DIR__ . '/..';
const PRINTPILOT_ENV_FILE = '/etc/printpilot/printpilot.env';

function load_printpilot_env(): array
{
    static $env = null;
    if (is_array($env)) {
        return $env;
    }

    $env = [];
    if (is_readable(PRINTPILOT_ENV_FILE)) {
        $parsed = parse_ini_file(PRINTPILOT_ENV_FILE, false, INI_SCANNER_RAW);
        if (is_array($parsed)) {
            $env = $parsed;
        }
    }

    foreach ($_ENV as $key => $value) {
        if (is_string($key) && (is_string($value) || is_numeric($value))) {
            $env[$key] = (string) $value;
        }
    }

    return $env;
}

function env_value(string $key, ?string $default = null): ?string
{
    $env = load_printpilot_env();
    return array_key_exists($key, $env) ? (string) $env[$key] : $default;
}

function env_bool(string $key, bool $default = false): bool
{
    $value = env_value($key);
    if ($value === null) {
        return $default;
    }
    return filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? $default;
}

function app_version(): string
{
    $root = realpath(PRINTPILOT_ROOT) ?: PRINTPILOT_ROOT;
    foreach ([$root . '/VERSION', dirname($root) . '/VERSION'] as $versionFile) {
        if (is_readable($versionFile)) {
            return trim((string) file_get_contents($versionFile));
        }
    }
    return 'development';
}

function app_name(): string
{
    return env_value('APP_NAME', 'PrintPilot') ?? 'PrintPilot';
}

function app_url(): string
{
    return rtrim(env_value('APP_URL', 'http://localhost') ?? 'http://localhost', '/');
}

function app_data_dir(): string
{
    return rtrim(env_value('DATA_DIR', '/var/lib/printpilot') ?? '/var/lib/printpilot', '/');
}

function log_message(string $level, string $message, array $context = []): void
{
    $logDir = env_value('LOG_DIR', '/var/log/printpilot') ?? '/var/log/printpilot';
    if (!is_dir($logDir)) {
        @mkdir($logDir, 0770, true);
    }
    $record = [
        'timestamp' => gmdate('c'),
        'level' => strtoupper($level),
        'message' => $message,
        'context' => $context,
    ];
    @file_put_contents($logDir . '/application.log', json_encode($record, JSON_UNESCAPED_SLASHES) . PHP_EOL, FILE_APPEND | LOCK_EX);
}

set_exception_handler(static function (Throwable $exception): void {
    log_message('error', $exception->getMessage(), [
        'type' => get_class($exception),
        'file' => $exception->getFile(),
        'line' => $exception->getLine(),
        'trace' => $exception->getTraceAsString(),
    ]);

    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, 'ERROR: ' . $exception->getMessage() . PHP_EOL);
        exit(1);
    }

    // A stale form must never strand the user on the generic fatal-error page.
    // The failed POST is redirected to the same local page so it can issue a
    // fresh session-bound token. Use 303 to ensure the browser follows with GET.
    if (http_response_code() === 419) {
        if (session_status() === PHP_SESSION_ACTIVE) {
            unset($_SESSION['csrf_token']);
        }
        $requestUri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        if ($requestUri === '' || $requestUri[0] !== '/') {
            $requestUri = '/';
        }
        header('Location: ' . $requestUri, true, 303);
        exit;
    }

    http_response_code(500);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html><body><h1>PrintPilot encountered an error</h1><p>Check the application log for details.</p></body></html>';
});

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/security.php';
require_once __DIR__ . '/models.php';
require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/files.php';
require_once __DIR__ . '/model_launch.php';
require_once __DIR__ . '/svg.php';
require_once __DIR__ . '/image_vector.php';
require_once __DIR__ . '/categories.php';
require_once __DIR__ . '/trash.php';
require_once __DIR__ . '/geometry.php';
require_once __DIR__ . '/model_conversion.php';
require_once __DIR__ . '/layerling.php';

require_once __DIR__ . '/filament_usage.php';
