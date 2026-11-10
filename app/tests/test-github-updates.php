<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/github_updates.php';
function check(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
function rejects(callable $call): void { try { $call(); } catch (RuntimeException $e) { return; } throw new LogicException('Expected rejection'); }
$release = ['tag_name' => 'v0.12.77', 'draft' => false, 'prerelease' => false, 'body' => '<script>untrusted</script>', 'assets' => [
    ['name' => 'printpilot-0.12.77.tar.gz', 'id' => 1, 'size' => 100, 'state' => 'uploaded'],
    ['name' => 'printpilot-0.12.77.tar.gz.sha256', 'id' => 2, 'size' => 100, 'state' => 'uploaded'],
]];
check(github_update_release($release, '0.12.76')['available'], 'Missed newer version');
check(!github_update_release($release, '0.12.77')['available'], 'Offered current version');
check(!github_update_release($release, '0.12.78')['available'], 'Offered downgrade');
foreach (['draft', 'prerelease'] as $flag) { $bad = $release; $bad[$flag] = true; rejects(fn() => github_update_release($bad, '0.12.76')); }
$bad = $release; $bad['assets'] = []; rejects(fn() => github_update_release($bad, '0.12.76'));
$bad = $release; $bad['tag_name'] = '../../bad'; rejects(fn() => github_update_release($bad, '0.12.76'));
foreach (['https://api.github.com/repos/a/b', 'https://release-assets.githubusercontent.com/a?sig=123', 'https://objects.githubusercontent.com/a'] as $url) check(github_update_url_allowed($url), 'Rejected GitHub URL');
foreach (['http://api.github.com/a', 'https://api.github.com.evil.test/a', 'https://user:pass@api.github.com/a', 'https://api.github.com:444/a', 'file:///etc/passwd', 'https://127.0.0.1/a'] as $url) check(!github_update_url_allowed($url), 'Accepted unsafe URL');
$hash = hash('sha256', 'package');
check(github_update_checksum($hash . '  printpilot-0.12.77.tar.gz' . "\n", 'printpilot-0.12.77.tar.gz') === $hash, 'Checksum parsing failed');
rejects(fn() => github_update_checksum($hash . '  different.tar.gz', 'printpilot-0.12.77.tar.gz'));
rejects(fn() => github_update_checksum('<html>denied</html>', 'printpilot-0.12.77.tar.gz'));
echo "GitHub release selection, version checks, asset requirements, URL restrictions, and checksum tests passed.\n";
