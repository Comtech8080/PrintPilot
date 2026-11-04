<?php
declare(strict_types=1);

const MODEL_LAUNCH_TOKEN_TTL_SECONDS = 900;
const MODEL_LAUNCH_MAX_TOKEN_AGE_SECONDS = 1800;

function model_launch_secret(): string
{
    $appKey = trim((string) env_value('APP_SECRET', env_value('APP_KEY', '')));
    if ($appKey === '') {
        throw new RuntimeException('APP_KEY is not configured for external model launching.');
    }

    return hash('sha256', 'printpilot:external-model:v1:' . $appKey, true);
}

function model_launch_signature(int $fileId, int $expiresAt): string
{
    return hash_hmac('sha256', $fileId . ':' . $expiresAt, model_launch_secret());
}

function model_launch_signature_is_valid(int $fileId, int $expiresAt, string $signature): bool
{
    $now = time();
    if ($fileId < 1 || $expiresAt < $now || $expiresAt > $now + MODEL_LAUNCH_MAX_TOKEN_AGE_SECONDS) {
        return false;
    }

    return preg_match('/^[a-f0-9]{64}$/i', $signature) === 1
        && hash_equals(model_launch_signature($fileId, $expiresAt), mb_strtolower($signature));
}

function external_model_download_url(int $fileId, string $filename, int $ttlSeconds = MODEL_LAUNCH_TOKEN_TTL_SECONDS): string
{
    $ttlSeconds = max(60, min(MODEL_LAUNCH_MAX_TOKEN_AGE_SECONDS, $ttlSeconds));
    $expiresAt = time() + $ttlSeconds;
    $query = http_build_query([
        'id' => $fileId,
        'expires' => $expiresAt,
        'signature' => model_launch_signature($fileId, $expiresAt),
    ], '', '&', PHP_QUERY_RFC3986);

    // Bambu Studio validates the remote URL's filename before downloading it.
    // PATH_INFO keeps the real PHP endpoint while making the URL end in .3mf.
    $filename = sanitize_upload_filename($filename);

    return app_url() . '/external-model.php/' . rawurlencode($filename) . '?' . $query;
}

function bambu_studio_launch_url(int $fileId, string $filename): string
{
    return 'bambustudio://open?file=' . rawurlencode(external_model_download_url($fileId, $filename));
}
