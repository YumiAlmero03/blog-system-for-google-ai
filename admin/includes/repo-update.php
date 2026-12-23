<?php
declare(strict_types=1);

require_once __DIR__ . '/blog-storage.php';

function repo_root_dir(): string
{
    return dirname(__DIR__, 2);
}

function repo_function_available(string $functionName): bool
{
    if (!function_exists($functionName)) {
        return false;
    }

    $disabled = (string) ini_get('disable_functions');
    if ($disabled === '') {
        return true;
    }

    $list = array_map('trim', explode(',', strtolower($disabled)));
    return !in_array(strtolower($functionName), $list, true);
}

function repo_normalize_path(string $path): string
{
    $normalized = str_replace('\\', '/', $path);
    $isAbsolute = str_starts_with($normalized, '/');
    $parts = [];
    foreach (explode('/', $normalized) as $segment) {
        if ($segment === '' || $segment === '.') {
            continue;
        }
        if ($segment === '..') {
            if ($parts !== [] && end($parts) !== '..') {
                array_pop($parts);
            } elseif (!$isAbsolute) {
                $parts[] = '..';
            }
            continue;
        }
        $parts[] = $segment;
    }
    return ($isAbsolute ? '/' : '') . implode('/', $parts);
}

function repo_path_allowed_by_open_basedir(string $path): bool
{
    $openBasedir = (string) ini_get('open_basedir');
    if (trim($openBasedir) === '') {
        return true;
    }

    $normalizedTarget = repo_normalize_path($path);
    $bases = explode(PATH_SEPARATOR, $openBasedir);
    foreach ($bases as $base) {
        $base = trim($base);
        if ($base === '') {
            continue;
        }
        $normalizedBase = rtrim(repo_normalize_path($base), '/');
        if ($normalizedBase === '') {
            return true;
        }
        if ($normalizedTarget === $normalizedBase || str_starts_with($normalizedTarget, $normalizedBase . '/')) {
            return true;
        }
    }

    return false;
}

function repo_is_executable_safe(string $path): bool
{
    if ($path === '' || !repo_path_allowed_by_open_basedir($path)) {
        return false;
    }

    return @is_executable($path);
}

function repo_can_exec(): bool
{
    return repo_function_available('proc_open');
}

function repo_probe_git_via_proc_open(string $candidate): bool
{
    if (!repo_can_exec()) {
        return false;
    }

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];

    $process = @proc_open([$candidate, '--version'], $descriptors, $pipes, repo_root_dir());
    if (!is_resource($process)) {
        return false;
    }

    fclose($pipes[0]);
    stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return proc_close($process) === 0;
}

function repo_git_binary(): ?string
{
    static $binary = null;
    if ($binary !== null) {
        return $binary !== '' ? $binary : null;
    }

    if (!repo_can_exec()) {
        $binary = '';
        return null;
    }

    $candidates = ['/usr/bin/git', '/usr/local/bin/git', '/opt/homebrew/bin/git'];
    foreach ($candidates as $candidate) {
        if (repo_is_executable_safe($candidate)) {
            $binary = $candidate;
            return $binary;
        }
    }

    if (repo_function_available('shell_exec')) {
        $check = @shell_exec('command -v git 2>/dev/null');
        $path = is_string($check) ? trim($check) : '';
        if ($path !== '' && (repo_is_executable_safe($path) || repo_probe_git_via_proc_open($path))) {
            $binary = $path;
            return $binary;
        }
    }

    // When open_basedir restricts PHP's is_executable() checks outside the webroot,
    // proc_open() can still launch git directly if proc_open is permitted.
    foreach (array_merge(['git'], $candidates) as $candidate) {
        if (repo_probe_git_via_proc_open($candidate)) {
            $binary = $candidate;
            return $binary;
        }
    }

    $binary = '';
    return null;
}

function repo_has_git_dir(): bool
{
    $gitPath = repo_root_dir() . '/.git';
    return is_dir($gitPath) || is_file($gitPath);
}

function repo_read_git_metadata_fallback(): array
{
    $root = repo_root_dir();
    $gitDir = $root . '/.git';
    if (is_file($gitDir)) {
        $pointer = trim((string) @file_get_contents($gitDir));
        if (preg_match('/^gitdir:\s*(.+)$/i', $pointer, $m)) {
            $resolved = trim($m[1]);
            if (!str_starts_with($resolved, '/')) {
                $resolved = $root . '/' . $resolved;
            }
            if (repo_path_allowed_by_open_basedir($resolved) && is_dir($resolved)) {
                $gitDir = $resolved;
            }
        }
    }

    $branch = 'v2';
    $headHash = '';
    $remote = 'origin';
    $remoteBranch = 'v2';
    $remoteUrl = '';

    if (is_dir($gitDir) && is_file($gitDir . '/HEAD')) {
        $head = trim((string) @file_get_contents($gitDir . '/HEAD'));
        if (str_starts_with($head, 'ref: ')) {
            $ref = trim(substr($head, 5));
            if (str_starts_with($ref, 'refs/heads/')) {
                $branch = substr($ref, strlen('refs/heads/'));
                $remoteBranch = $branch;
            }
            $refFile = $gitDir . '/' . $ref;
            if (is_file($refFile)) {
                $headHash = trim((string) @file_get_contents($refFile));
            } elseif (is_file($gitDir . '/packed-refs')) {
                $packed = @file($gitDir . '/packed-refs', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
                foreach ($packed as $line) {
                    if (str_starts_with($line, '#') || str_starts_with($line, '^')) {
                        continue;
                    }
                    $parts = preg_split('/\s+/', trim($line), 2);
                    if (isset($parts[0], $parts[1]) && $parts[1] === $ref) {
                        $headHash = $parts[0];
                        break;
                    }
                }
            }
        } elseif (preg_match('/^[0-9a-f]{7,40}$/i', $head)) {
            $headHash = $head;
            $branch = 'detached';
        }
    }

    if (is_dir($gitDir) && is_file($gitDir . '/config')) {
        $config = (string) @file_get_contents($gitDir . '/config');
        $branchPattern = '/\[branch\s+"' . preg_quote($branch, '/') . '"\]\s*(.*?)(?=\n\[|\z)/s';
        if (preg_match($branchPattern, $config, $bm)) {
            if (preg_match('/^\s*remote\s*=\s*(\S+)/m', $bm[1], $rm)) {
                $remote = trim($rm[1]);
            }
            if (preg_match('/^\s*merge\s*=\s*(?:refs\/heads\/)?(\S+)/m', $bm[1], $mm)) {
                $remoteBranch = trim($mm[1]);
            }
        }
        $remotePattern = '/\[remote\s+"' . preg_quote($remote, '/') . '"\]\s*(.*?)(?=\n\[|\z)/s';
        if (preg_match($remotePattern, $config, $um) && preg_match('/^\s*url\s*=\s*(\S+)/m', $um[1], $urlMatch)) {
            $remoteUrl = trim($urlMatch[1]);
        }
    }

    return [
        'branch' => $branch,
        'head' => [
            'hash' => $headHash,
            'short' => $headHash !== '' ? substr($headHash, 0, 7) : 'Unknown',
            'date' => '',
            'message' => '',
        ],
        'remote' => $remote,
        'remote_branch' => $remoteBranch,
        'remote_url' => $remoteUrl,
        'upstream' => $remote . '/' . $remoteBranch,
    ];
}

function repo_is_git(): bool
{
    if (!repo_has_git_dir()) {
        return false;
    }
    return repo_git_binary() !== null;
}

function repo_git_run(array $args, int $timeoutSeconds = 15): array
{
    if (!repo_can_exec()) {
        return ['ok' => false, 'code' => 126, 'stdout' => '', 'stderr' => 'PHP proc_open() is disabled on this server.'];
    }

    $git = repo_git_binary();
    if ($git === null) {
        return ['ok' => false, 'code' => 127, 'stdout' => '', 'stderr' => 'git executable not found.'];
    }

    $cwd = repo_root_dir();
    $cmd = array_merge([$git, '-c', 'safe.directory=*'], $args);
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];

    $process = @proc_open($cmd, $descriptors, $pipes, $cwd);
    if (!is_resource($process)) {
        return ['ok' => false, 'code' => -1, 'stdout' => '', 'stderr' => 'Could not start git process.'];
    }

    fclose($pipes[0]);
    stream_set_blocking($pipes[1], true);
    stream_set_blocking($pipes[2], true);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($process);

    return [
        'ok' => ($code === 0),
        'code' => $code,
        'stdout' => is_string($stdout) ? trim($stdout) : '',
        'stderr' => is_string($stderr) ? trim($stderr) : '',
    ];
}

function repo_cache_path(): string
{
    return blog_storage_dir() . '/repo-update-status.json';
}

function repo_current_status(bool $forceFetch = false): array
{
    if (!repo_has_git_dir()) {
        return [
            'ok' => true,
            'is_git' => false,
            'can_update' => false,
            'exec_disabled' => !repo_can_exec(),
            'error' => 'Git repository not found (.git directory is missing).',
        ];
    }

    if (!repo_can_exec() || repo_git_binary() === null) {
        $meta = repo_read_git_metadata_fallback();
        $execDisabled = !repo_can_exec();
        $reason = $execDisabled
            ? 'PHP proc_open() is disabled on this server (aaPanel PHP Disabled Functions). Enable proc_open to run web Git checks/updates, or run ./admin/update.sh in aaPanel Terminal.'
            : 'Git executable was not found on this server. Install git or deploy updates with updater.py / site-update.zip.';

        return [
            'ok' => true,
            'is_git' => true,
            'can_update' => false,
            'exec_disabled' => $execDisabled,
            'branch' => $meta['branch'],
            'head' => $meta['head'],
            'remote' => $meta['remote'],
            'remote_branch' => $meta['remote_branch'],
            'remote_url' => $meta['remote_url'],
            'upstream' => $meta['upstream'],
            'has_update' => false,
            'behind_count' => 0,
            'ahead_count' => 0,
            'new_commits' => [],
            'has_uncommitted' => false,
            'uncommitted_files' => [],
            'fetch_error' => $reason,
            'error' => $reason,
            'checked_at' => date('Y-m-d H:i:s'),
            'from_cache' => false,
        ];
    }

    $cacheFile = repo_cache_path();
    if (!$forceFetch && is_file($cacheFile) && is_readable($cacheFile)) {
        $age = time() - (int) filemtime($cacheFile);
        if ($age < 60) {
            $cached = json_decode((string) file_get_contents($cacheFile), true);
            if (is_array($cached) && !empty($cached['is_git']) && array_key_exists('can_update', $cached)) {
                $cached['from_cache'] = true;
                $cached['cache_age'] = $age;
                return $cached;
            }
        }
    }

    // Branch
    $branchRes = repo_git_run(['branch', '--show-current']);
    $branch = ($branchRes['ok'] && $branchRes['stdout'] !== '') ? $branchRes['stdout'] : 'v2';

    // HEAD commit info
    $headRes = repo_git_run(['log', '-1', '--format=%H%x1f%h%x1f%cd%x1f%s']);
    $headHash = '';
    $headShort = '';
    $headDate = '';
    $headMessage = '';
    if ($headRes['ok'] && $headRes['stdout'] !== '') {
        $parts = explode("\x1f", $headRes['stdout']);
        $headHash = $parts[0] ?? '';
        $headShort = $parts[1] ?? '';
        $headDate = $parts[2] ?? '';
        $headMessage = $parts[3] ?? '';
    }

    // Tracking upstream
    $upstreamRes = repo_git_run(['rev-parse', '--abbrev-ref', '--symbolic-full-name', '@{u}']);
    if ($upstreamRes['ok'] && $upstreamRes['stdout'] !== '') {
        $upstream = $upstreamRes['stdout'];
        $upstreamParts = explode('/', $upstream, 2);
        $remote = $upstreamParts[0] ?? 'origin';
        $remoteBranch = $upstreamParts[1] ?? $branch;
    } else {
        $remote = 'origin';
        $remoteBranch = $branch;
        $upstream = "$remote/$remoteBranch";
    }

    // Remote URL
    $urlRes = repo_git_run(['config', '--get', "remote.{$remote}.url"]);
    $remoteUrl = $urlRes['stdout'] ?? '';

    // Uncommitted tracked code changes
    $statusRes = repo_git_run(['status', '--porcelain', '--untracked-files=no', '--', '.', ':!admin/storage/**', ':!admin/uploads/**']);
    $uncommittedLines = array_values(array_filter(explode("\n", $statusRes['stdout'] ?? '')));
    $hasUncommitted = !empty($uncommittedLines);

    // Fetch from remote
    $fetchError = null;
    $fetchRes = repo_git_run(['fetch', $remote, $remoteBranch], 15);
    if (!$fetchRes['ok']) {
        $fetchError = $fetchRes['stderr'] !== '' ? $fetchRes['stderr'] : 'Failed to fetch from remote.';
    }

    // Compare commits
    $behindRes = repo_git_run(['rev-list', '--count', "HEAD..{$upstream}"]);
    $behindCount = ($behindRes['ok'] && ctype_digit(trim($behindRes['stdout']))) ? (int) trim($behindRes['stdout']) : 0;

    $aheadRes = repo_git_run(['rev-list', '--count', "{$upstream}..HEAD"]);
    $aheadCount = ($aheadRes['ok'] && ctype_digit(trim($aheadRes['stdout']))) ? (int) trim($aheadRes['stdout']) : 0;

    $hasUpdate = $behindCount > 0;
    $newCommits = [];
    if ($hasUpdate) {
        $logRes = repo_git_run(['log', '-n', '10', '--format=%H%x1f%h%x1f%an%x1f%cr%x1f%s', "HEAD..{$upstream}"]);
        if ($logRes['ok'] && $logRes['stdout'] !== '') {
            $lines = explode("\n", $logRes['stdout']);
            foreach ($lines as $line) {
                if (trim($line) === '') continue;
                $cParts = explode("\x1f", $line);
                $newCommits[] = [
                    'hash' => $cParts[0] ?? '',
                    'short' => $cParts[1] ?? '',
                    'author' => $cParts[2] ?? '',
                    'time' => $cParts[3] ?? '',
                    'message' => $cParts[4] ?? '',
                ];
            }
        }
    }

    $result = [
        'ok' => true,
        'is_git' => true,
        'can_update' => true,
        'exec_disabled' => false,
        'branch' => $branch,
        'head' => [
            'hash' => $headHash,
            'short' => $headShort,
            'date' => $headDate,
            'message' => $headMessage,
        ],
        'remote' => $remote,
        'remote_branch' => $remoteBranch,
        'remote_url' => $remoteUrl,
        'upstream' => $upstream,
        'has_update' => $hasUpdate,
        'behind_count' => $behindCount,
        'ahead_count' => $aheadCount,
        'new_commits' => $newCommits,
        'has_uncommitted' => $hasUncommitted,
        'uncommitted_files' => $uncommittedLines,
        'fetch_error' => $fetchError,
        'checked_at' => date('Y-m-d H:i:s'),
        'from_cache' => false,
    ];

    $storageDir = dirname($cacheFile);
    if (!is_dir($storageDir)) {
        @mkdir($storageDir, 0700, true);
    }
    @file_put_contents($cacheFile, json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

    return $result;
}

function repo_run_update(): array
{
    if (!repo_has_git_dir()) {
        return [
            'ok' => false,
            'error' => 'Cannot update: Git repository not detected on this server.',
        ];
    }

    if (!repo_can_exec()) {
        return [
            'ok' => false,
            'error' => 'Cannot update from web UI: PHP proc_open() is disabled on this server. Enable proc_open in PHP settings or run ./admin/update.sh via aaPanel Terminal.',
        ];
    }

    if (repo_git_binary() === null) {
        return [
            'ok' => false,
            'error' => 'Cannot update: Git executable not found on this server.',
        ];
    }

    // Check for uncommitted changes
    $status = repo_current_status(false);
    if (!empty($status['has_uncommitted'])) {
        $files = implode(', ', array_slice($status['uncommitted_files'] ?? [], 0, 5));
        return [
            'ok' => false,
            'error' => 'Cannot update: Local tracked code changes detected (' . $files . '). Commit or discard them first to prevent conflicts.',
        ];
    }

    $root = repo_root_dir();
    $script = $root . '/admin/update.sh';

    if (is_file($script)) {
        $bash = repo_is_executable_safe('/bin/bash') ? '/bin/bash' : 'bash';
        $cmd = [$bash, $script];
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = @proc_open($cmd, $descriptors, $pipes, $root);
        if (!is_resource($process)) {
            return [
                'ok' => false,
                'error' => 'Could not start the update process.',
            ];
        }

        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);

        $combined = (is_string($stdout) ? $stdout : '') . "\n" . (is_string($stderr) ? $stderr : '');
        preg_match('/Backup:\s*([^\r\n]+)/', $combined, $backupMatches);
        $backupPath = isset($backupMatches[1]) ? trim($backupMatches[1]) : null;

        // Clear cached status
        $cacheFile = repo_cache_path();
        if (is_file($cacheFile)) {
            @unlink($cacheFile);
        }

        if ($code === 0) {
            return [
                'ok' => true,
                'output' => is_string($stdout) ? trim($stdout) : '',
                'backup' => $backupPath,
                'message' => 'Pulled latest updates from repository successfully.',
            ];
        }

        $errorMsg = is_string($stderr) && trim($stderr) !== '' ? trim($stderr) : (is_string($stdout) ? trim($stdout) : 'Update script exited with code ' . $code);
        return [
            'ok' => false,
            'error' => $errorMsg,
            'output' => is_string($stdout) ? trim($stdout) : '',
            'backup' => $backupPath,
        ];
    }

    // Fallback: direct git pull if update.sh is absent
    $remote = $status['remote'] ?? 'origin';
    $remoteBranch = $status['remote_branch'] ?? 'v2';
    $pullRes = repo_git_run(['pull', '--ff-only', $remote, $remoteBranch], 30);

    $cacheFile = repo_cache_path();
    if (is_file($cacheFile)) {
        @unlink($cacheFile);
    }

    if ($pullRes['ok']) {
        return [
            'ok' => true,
            'output' => $pullRes['stdout'],
            'message' => 'Git pull succeeded.',
        ];
    }

    return [
        'ok' => false,
        'error' => $pullRes['stderr'] !== '' ? $pullRes['stderr'] : $pullRes['stdout'],
    ];
}
