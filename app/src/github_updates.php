<?php
declare(strict_types=1);

const PRINTPILOT_GITHUB_REPOSITORY = 'Comtech8080/PrintPilot';

function github_update_token(): string
{
    $stored = (string) setting_value('updates.github_token', '');
    return $stored === '' ? '' : decrypt_mfa_secret($stored);
}

function github_update_url_allowed(string $url): bool
{
    $parts = parse_url($url);
    return is_array($parts) && ($parts['scheme'] ?? '') === 'https'
        && !isset($parts['user']) && !isset($parts['pass'])
        && (!isset($parts['port']) || $parts['port'] === 443)
        && in_array($parts['host'] ?? '', ['api.github.com', 'release-assets.githubusercontent.com', 'objects.githubusercontent.com'], true);
}

/** Stream bounded responses; credentials are sent only to the GitHub API. */
function github_update_fetch(string $url, string $token, int $limit, $output, bool $binary = false): void
{
    if (!function_exists('curl_init')) throw new RuntimeException('GitHub updates require the PHP cURL extension.');
    for ($hop = 0; $hop < 4; $hop++) {
        if (!github_update_url_allowed($url)) throw new RuntimeException('GitHub returned an unsupported download address.');
        $headers = ['User-Agent: PrintPilot-Updater', 'Accept: ' . ($binary ? 'application/octet-stream' : 'application/vnd.github+json'), 'X-GitHub-Api-Version: 2022-11-28'];
        if (parse_url($url, PHP_URL_HOST) === 'api.github.com' && $token !== '') $headers[] = 'Authorization: Bearer ' . $token;
        $location = ''; $status = 0; $received = 0; $tooLarge = false;
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_HTTPHEADER => $headers, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_TIMEOUT => 120,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$location, &$status): int {
                if (preg_match('/^HTTP\/\S+\s+(\d+)/i', $line, $matches)) { $status = (int) $matches[1]; $location = ''; }
                if (stripos($line, 'Location:') === 0) $location = trim(substr($line, 9));
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($handle, string $data) use ($output, $limit, &$received, &$tooLarge, &$status): int {
                $length = strlen($data); $received += $length;
                if ($received > $limit) { $tooLarge = true; return 0; }
                if ($status !== 200) return $length;
                return fwrite($output, $data);
            },
        ]);
        $ok = curl_exec($curl);
        $code = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);
        if ($tooLarge) throw new RuntimeException('The GitHub download exceeds the allowed size.');
        if ($ok === false) throw new RuntimeException('Unable to download from GitHub. Check the server Internet connection and try again.');
        if (in_array($code, [301, 302, 303, 307, 308], true) && $location !== '') { $url = $location; continue; }
        if ($code === 401 || $code === 403) throw new RuntimeException('GitHub denied access or rate-limited this request. Check the token permissions or try again later.');
        if ($code === 404) throw new RuntimeException('No published release is available, or the token cannot read this private repository.');
        if ($code !== 200) throw new RuntimeException('GitHub returned HTTP ' . $code . '. Try again later.');
        return;
    }
    throw new RuntimeException('GitHub returned too many redirects.');
}

function github_update_read(string $url, string $token, int $limit, bool $binary = false): string
{
    $stream = fopen('php://temp', 'w+b');
    if ($stream === false) throw new RuntimeException('Unable to prepare the GitHub response.');
    try { github_update_fetch($url, $token, $limit, $stream, $binary); rewind($stream); return (string) stream_get_contents($stream); }
    finally { fclose($stream); }
}

function github_update_release(array $release, string $currentVersion): array
{
    if (!empty($release['draft']) || !empty($release['prerelease'])) throw new RuntimeException('Only published stable releases can be installed.');
    $version = preg_replace('/^v/', '', (string) ($release['tag_name'] ?? ''));
    if (!preg_match('/^\d+\.\d+\.\d+$/D', $version)) throw new RuntimeException('The GitHub release has an unsupported version.');
    $name = 'printpilot-' . $version . '.tar.gz';
    $assets = [];
    foreach (($release['assets'] ?? []) as $asset) {
        if (in_array($asset['name'] ?? '', [$name, $name . '.sha256'], true) && ($asset['state'] ?? '') === 'uploaded' && (int) ($asset['id'] ?? 0) > 0) $assets[$asset['name']] = $asset;
    }
    if (!isset($assets[$name], $assets[$name . '.sha256'])) throw new RuntimeException('This release does not include a PrintPilot installer and checksum. Publish both release assets first.');
    return ['version' => $version, 'tag' => (string) $release['tag_name'], 'name' => $name,
        'asset_id' => (int) $assets[$name]['id'], 'checksum_id' => (int) $assets[$name . '.sha256']['id'],
        'size' => (int) $assets[$name]['size'], 'available' => version_compare($version, $currentVersion, '>'),
        'notes' => substr((string) ($release['body'] ?? ''), 0, 12000), 'checked_at' => gmdate('Y-m-d H:i')];
}

function github_check_update(): array
{
    $json = github_update_read('https://api.github.com/repos/' . PRINTPILOT_GITHUB_REPOSITORY . '/releases/latest', github_update_token(), 2 * 1024 * 1024);
    $release = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
    if (!is_array($release)) throw new RuntimeException('GitHub returned an invalid release.');
    return github_update_release($release, app_version());
}

function github_update_checksum(string $contents, string $name): string
{
    if (!preg_match('/^([a-fA-F0-9]{64})\s+\*?' . preg_quote($name, '/') . '\s*$/D', trim($contents), $match)) throw new RuntimeException('The GitHub release checksum is invalid.');
    return strtolower($match[1]);
}

function github_download_update(array $user, string $expectedVersion): string
{
    @set_time_limit(180);
    $release = github_check_update();
    if (!$release['available']) throw new RuntimeException('PrintPilot is already up to date.');
    if ($release['version'] !== $expectedVersion) throw new RuntimeException('The latest release changed. Check for updates again before downloading.');
    $limit = effective_package_upload_limit_mb() * 1024 * 1024;
    if ($release['size'] <= 0 || $release['size'] > $limit) throw new RuntimeException('The release exceeds your Package Manager size limit.');
    $token = github_update_token();
    $base = 'https://api.github.com/repos/' . PRINTPILOT_GITHUB_REPOSITORY . '/releases/assets/';
    $digest = github_update_checksum(github_update_read($base . $release['checksum_id'], $token, 4096, true), $release['name']);
    $id = uuid_v4(); $directory = app_data_dir() . '/packages/incoming';
    if (!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) throw new RuntimeException('Unable to create the package directory.');
    $path = $directory . '/' . $id . '.tar.gz';
    $stream = fopen($path, 'xb');
    if ($stream === false) throw new RuntimeException('Unable to create the download file.');
    try {
        try { github_update_fetch($base . $release['asset_id'], $token, $limit, $stream, true); }
        finally { fclose($stream); }
        if (filesize($path) !== $release['size'] || !hash_equals($digest, (string) hash_file('sha256', $path))) throw new RuntimeException('The downloaded package failed its checksum or size check. Nothing was installed.');
        chmod($path, 0660);
        db_execute('INSERT INTO package_uploads (id, original_name, stored_path, size_bytes, sha256, uploaded_by) VALUES (:id, :name, :path, :size, :sha, :user_id)',
            ['id' => $id, 'name' => $release['name'], 'path' => $path, 'size' => $release['size'], 'sha' => $digest, 'user_id' => (int) $user['id'] ?: null]);
        try { queue_package_manager_request('validate', $id); }
        catch (Throwable $error) { db_execute("UPDATE package_uploads SET status = 'failed', error_message = :error WHERE id = :id", ['id' => $id, 'error' => 'Validation could not be queued. Download the update again.']); throw $error; }
    } catch (Throwable $error) { @unlink($path); throw $error; }
    return $id;
}
