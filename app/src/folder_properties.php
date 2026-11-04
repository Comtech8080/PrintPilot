<?php
declare(strict_types=1);

function folder_properties(string $directory, int $maxEntries = 100000, float $maxSeconds = 10): array
{
    if (!is_dir($directory) || !is_readable($directory)) throw new RuntimeException('The folder is unavailable or unreadable.');
    $result = ['direct_files' => 0, 'direct_size' => 0, 'files' => 0, 'folders' => 0, 'size' => 0, 'allocated' => 0, 'partial' => false, 'links_skipped' => 0];
    $pending = [$directory];
    $started = microtime(true);
    $entries = 0;
    $allocatedSeen = [];
    while ($pending !== []) {
        $path = array_pop($pending);
        try {
            $iterator = new FilesystemIterator($path, FilesystemIterator::SKIP_DOTS);
            foreach ($iterator as $entry) {
                if (++$entries > $maxEntries || microtime(true) - $started > $maxSeconds) {
                    $result['partial'] = true;
                    break 2;
                }
                if ($entry->isLink()) { $result['links_skipped']++; continue; }
                $stat = @lstat($entry->getPathname());
                if ($stat === false) { $result['partial'] = true; continue; }
                if ($entry->isDir()) { $result['folders']++; $pending[] = $entry->getPathname(); }
                elseif ($entry->isFile()) { $result['files']++; $result['size'] += $stat['size']; if ($path === $directory) { $result['direct_files']++; $result['direct_size'] += $stat['size']; } }
                if (!isset($stat['blocks']) || $stat['blocks'] < 0) $result['allocated'] = null;
                elseif ($result['allocated'] !== null) {
                    $identity = $stat['dev'] . ':' . $stat['ino'];
                    if (!isset($allocatedSeen[$identity])) $result['allocated'] += $stat['blocks'] * 512;
                    $allocatedSeen[$identity] = true;
                }
            }
        } catch (UnexpectedValueException $e) { $result['partial'] = true; }
    }
    $total = @disk_total_space($directory);
    $free = @disk_free_space($directory);
    $result['disk_total'] = $total === false ? null : $total;
    $result['disk_free'] = $free === false ? null : $free;
    $result['disk_used'] = $total === false || $free === false ? null : $total - $free;
    $modified = @filemtime($directory);
    $result['modified'] = $modified === false ? null : gmdate('Y-m-d H:i:s', $modified) . ' UTC';
    return $result;
}
