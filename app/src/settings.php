<?php
declare(strict_types=1);

function setting_value(string $key, mixed $default = null): mixed
{
    $row = db_one('SELECT value FROM settings WHERE key = :key', ['key' => $key]);
    if ($row === null) {
        return $default;
    }
    $decoded = json_decode((string) $row['value'], true);
    return json_last_error() === JSON_ERROR_NONE ? $decoded : $default;
}

function save_setting(string $key, mixed $value): void
{
    $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    db_execute(
        <<<'SQL'
INSERT INTO settings (key, value, updated_at)
VALUES (:key, CAST(:value AS jsonb), NOW())
ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_at = NOW()
SQL,
        ['key' => $key, 'value' => $json]
    );
}

function setting_bool(string $key, bool $default = false): bool
{
    return (bool) setting_value($key, $default);
}

function save_submitted_settings(array $allowed, array $post): void
{
    foreach ($allowed as $key => $rule) {
        // PHP normalizes dots in HTML form field names to underscores.
        $field = array_key_exists($key, $post) ? $key : str_replace('.', '_', $key);
        if (!array_key_exists($field, $post)) continue;
        $raw = $post[$field];
        if (!is_scalar($raw)) throw new InvalidArgumentException('Invalid setting value for ' . $key . '.');
        if ($rule[0] === 'int') {
            save_setting($key, max($rule[1], min($rule[2], (int) $raw)));
        } elseif ($rule[0] === 'enum' && in_array((string) $raw, $rule[1], true)) {
            save_setting($key, (string) $raw);
        } elseif ($rule[0] === 'bool') {
            save_setting($key, (string) $raw === '1');
        }
    }
}

function setting_int(string $key, int $default, int $minimum, int $maximum): int
{
    return max($minimum, min($maximum, (int) setting_value($key, $default)));
}
