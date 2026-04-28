<?php

namespace ProcessWire;

require_once __DIR__ . '/SiteSyncGitHub.php';

/**
 * SiteSyncDeploy – Deploy engine for SiteSync.
 *
 * Performs a differential sync of a GitHub branch into the live /site/ directory.
 *
 * Phase 1: direct writes, no atomic-tmp+rename layer, no snapshots, no lock.
 *           Path-allowlist/denylist are applied before diff.
 * Phase 2: atomic writes, lock-file, snapshots, switch history.
 */
class SiteSyncDeploy extends Wire {

    /** @var SiteSync */
    protected $module;

    /** @var SiteSyncGitHub */
    protected $github;

    /** @var array Allowlist patterns (already trimmed) */
    protected $allowlist = [];

    /** @var array Denylist patterns (already trimmed) */
    protected $denylist = [];

    public function __construct(SiteSync $module, SiteSyncGitHub $github) {
        $this->module = $module;
        $this->github = $github;
        $this->allowlist = $this->parsePatterns($module->path_allowlist ?? '');
        $this->denylist  = $this->parsePatterns($module->path_denylist ?? '');
    }

    // =========================================================================
    // Public API
    // =========================================================================

    /**
     * Deploy a GitHub branch to /site/.
     *
     * @param string $branch Target branch
     * @param string $source 'manual' | 'webhook' | 'rollback'
     * @return array ['status' => 'synced'|'up_to_date', 'updated' => int, 'deleted' => int, 'sha' => string]
     * @throws SiteSyncException
     */
    public function deploy(string $branch, string $source = 'manual'): array {
        $parsed = $this->module->parseRepoUrl((string)$this->module->repo_url);
        if (!$parsed) {
            throw new SiteSyncException('Repository URL is not configured or invalid.');
        }
        $owner = $parsed['owner'];
        $repo  = $parsed['repo'];

        $siteDir = $this->wire('config')->paths->site;
        $log = $this->wire('log');

        // 1. Fetch branch + remote tree
        $branchData = $this->github->getBranchRaw($owner, $repo, $branch);
        $branchSha = $branchData['commit']['sha'];
        $remoteTree = $this->github->getTree($owner, $repo, $branch, $branchData);

        // 2. Build remote map (path => blob sha), filtered by allowlist+denylist
        $remoteFiles = [];
        foreach ($remoteTree as $entry) {
            if ($entry['type'] !== 'blob') continue;

            $path = $entry['path'];
            if (strpos($path, '..') !== false || $path[0] === '/') {
                throw new SiteSyncException("Suspicious path in remote tree: {$path}");
            }
            if (!$this->isPathAllowed($path)) continue;

            $remoteFiles[$path] = $entry['sha'];
        }

        // 3. Build local map (only files within the allowlist scope)
        $localFiles = $this->buildLocalFileMap($siteDir);

        // 4. Determine diff
        $toUpdate = [];
        $toDelete = [];
        foreach ($remoteFiles as $path => $sha) {
            if (!isset($localFiles[$path]) || $localFiles[$path] !== $sha) {
                $toUpdate[$path] = $sha;
            }
        }
        foreach ($localFiles as $path => $sha) {
            if (!isset($remoteFiles[$path])) {
                $toDelete[] = $path;
            }
        }

        $log->save('sitesync', sprintf(
            '[%s] Deploy branch "%s": %d remote, %d local, %d to update, %d to delete',
            $source, $branch, count($remoteFiles), count($localFiles),
            count($toUpdate), count($toDelete)
        ));

        // 5. Up to date? Persist branch + sha and exit.
        if (empty($toUpdate) && empty($toDelete)) {
            $this->persistDeployState($branch, $branchSha, $source);
            return ['status' => 'up_to_date', 'updated' => 0, 'deleted' => 0, 'sha' => substr($branchSha, 0, 7)];
        }

        // 6. Run pre-deploy hook (if configured)
        $this->runHook((string)$this->module->pre_deploy_hook, 'pre');

        // 7. Write changed files (Phase 1: direct write — Phase 2 adds atomic tmp+rename)
        $updated = 0;
        foreach ($toUpdate as $path => $sha) {
            $filePath = $siteDir . $path;
            $fileDir  = dirname($filePath);

            if (!is_dir($fileDir)) {
                $this->wire('files')->mkdir($fileDir, true);
            }

            $content = $this->github->downloadBlob($owner, $repo, $sha);
            if (file_put_contents($filePath, $content) === false) {
                throw new SiteSyncException("Cannot write file: {$path} – check directory permissions (need 770)");
            }
            $log->save('sitesync', sprintf('  Updated: %s (%d bytes)', $path, strlen($content)));
            $updated++;
        }

        // 8. Delete files that no longer exist remotely (only inside allow- and not in deny-scope)
        $deleted = 0;
        foreach ($toDelete as $path) {
            $filePath = $siteDir . $path;
            if (is_file($filePath) && @unlink($filePath)) {
                $deleted++;
            }
        }

        // 9. Clean up empty directories within the synced scope
        if ($deleted > 0) {
            $this->removeEmptyDirectories($siteDir);
        }

        // 10. Refresh PW caches
        $this->wire('modules')->refresh();

        // 11. Persist state
        $this->persistDeployState($branch, $branchSha, $source);

        // 12. Run post-deploy hook
        $this->runHook((string)$this->module->post_deploy_hook, 'post');

        $log->save('sitesync', sprintf(
            '[%s] Deployed branch "%s" (commit %s) – %d updated, %d deleted',
            $source, $branch, substr($branchSha, 0, 7), $updated, $deleted
        ));

        return [
            'status' => 'synced',
            'updated' => $updated,
            'deleted' => $deleted,
            'sha' => substr($branchSha, 0, 7),
        ];
    }

    // =========================================================================
    // Path filter (allowlist + denylist with glob patterns)
    // =========================================================================

    /**
     * Returns true if a path is in the allowlist AND not in the denylist.
     */
    public function isPathAllowed(string $path): bool {
        if ($this->matchesAny($path, $this->denylist)) return false;
        if (empty($this->allowlist)) return true; // empty allowlist = allow everything (besides denylist)
        return $this->matchesAny($path, $this->allowlist);
    }

    /**
     * Match a path against a list of glob patterns.
     * Supports: *, **, ?, [...]. ** matches across directory separators.
     */
    protected function matchesAny(string $path, array $patterns): bool {
        foreach ($patterns as $pattern) {
            if ($this->matchGlob($path, $pattern)) return true;
        }
        return false;
    }

    /**
     * Glob match: convert pattern to regex, supporting "**" for recursive matches.
     */
    protected function matchGlob(string $path, string $pattern): bool {
        // Translate glob → regex
        // 1. Escape regex special chars except *, ?, [, ]
        $regex = '';
        $len = strlen($pattern);
        for ($i = 0; $i < $len; $i++) {
            $c = $pattern[$i];
            if ($c === '*') {
                if ($i + 1 < $len && $pattern[$i + 1] === '*') {
                    // ** → match anything including /
                    $regex .= '.*';
                    $i++;
                    // Skip a following '/' so "foo/**" matches "foo" itself
                    if ($i + 1 < $len && $pattern[$i + 1] === '/') $i++;
                } else {
                    // * → match anything except /
                    $regex .= '[^/]*';
                }
            } elseif ($c === '?') {
                $regex .= '[^/]';
            } elseif ($c === '[') {
                // pass character class through
                $end = strpos($pattern, ']', $i);
                if ($end === false) {
                    $regex .= '\\[';
                } else {
                    $regex .= substr($pattern, $i, $end - $i + 1);
                    $i = $end;
                }
            } elseif (in_array($c, ['.', '+', '(', ')', '{', '}', '|', '^', '$', '\\'])) {
                $regex .= '\\' . $c;
            } else {
                $regex .= $c;
            }
        }
        return (bool) preg_match('#^' . $regex . '$#', $path);
    }

    /**
     * Split a textarea config value into a clean pattern array.
     */
    protected function parsePatterns(string $raw): array {
        $lines = preg_split('/\r\n|\r|\n/', $raw);
        $out = [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') continue;
            $out[] = $line;
        }
        return $out;
    }

    // =========================================================================
    // Local file map (with path filter applied)
    // =========================================================================

    /**
     * Build a map of local files (in /site/) that fall within the allowlist scope.
     * Returns ['relative/path' => 'git_blob_sha', ...].
     */
    protected function buildLocalFileMap(string $siteDir): array {
        $siteDir = rtrim($siteDir, '/') . '/';
        $map = [];

        if (!is_dir($siteDir)) return $map;

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($siteDir, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY
        );

        foreach ($iterator as $file) {
            if (!$file->isFile()) continue;

            $fullPath = $file->getPathname();
            $rel = substr($fullPath, strlen($siteDir));
            // Normalize Windows separators just in case
            $rel = str_replace(DIRECTORY_SEPARATOR, '/', $rel);

            if (!$this->isPathAllowed($rel)) continue;

            $content = file_get_contents($fullPath);
            $blob = "blob " . strlen($content) . "\0" . $content;
            $map[$rel] = sha1($blob);
        }
        return $map;
    }

    /**
     * Recursively remove empty directories inside the sync scope.
     */
    protected function removeEmptyDirectories(string $dir): void {
        $dir = rtrim($dir, '/');
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            if (!$item->isDir()) continue;
            $path = $item->getPathname();
            $rel = str_replace(DIRECTORY_SEPARATOR, '/', substr($path, strlen($dir) + 1)) . '/';
            // Only purge dirs that fall within our allowlist scope and are empty
            if (!$this->isPathAllowed($rel . '_')) continue;
            if (count(scandir($path)) === 2) {
                @rmdir($path);
            }
        }
    }

    // =========================================================================
    // Hooks (pre/post deploy)
    // =========================================================================

    protected function runHook(string $hookPath, string $label): void {
        if (empty($hookPath)) return;

        $siteDir = $this->wire('config')->paths->site;
        $abs = $siteDir . ltrim($hookPath, '/');

        if (strpos(realpath(dirname($abs)) ?: '', realpath($siteDir) ?: '') !== 0) {
            $this->wire('log')->save('sitesync', "[hook:{$label}] Path traversal blocked: {$hookPath}");
            return;
        }
        if (!is_file($abs)) {
            $this->wire('log')->save('sitesync', "[hook:{$label}] Hook file not found: {$hookPath}");
            return;
        }

        try {
            (function() use ($abs) { include $abs; })();
            $this->wire('log')->save('sitesync', "[hook:{$label}] Executed: {$hookPath}");
        } catch (\Throwable $e) {
            $this->wire('log')->save('sitesync', "[hook:{$label}] FAILED: " . $e->getMessage());
        }
    }

    // =========================================================================
    // State persistence
    // =========================================================================

    protected function persistDeployState(string $branch, string $sha, string $source): void {
        $modules = $this->wire('modules');

        $previousBranch = $this->module->active_branch ?: '';
        $previousSha    = $this->module->last_commit_sha ?: '';

        // Append history entry
        $history = json_decode($this->module->switch_history ?: '[]', true);
        if (!is_array($history)) $history = [];
        $history[] = [
            'timestamp' => date('c'),
            'from_branch' => $previousBranch,
            'from_sha' => $previousSha,
            'to_branch' => $branch,
            'to_sha' => $sha,
            'source' => $source,
            'snapshot' => '',
        ];
        // Keep last 50 entries
        if (count($history) > 50) {
            $history = array_slice($history, -50);
        }

        $modules->saveConfig($this->module, [
            'active_branch' => $branch,
            'last_commit_sha' => $sha,
            'last_synced' => date('c'),
            'webhook_active' => $source === 'webhook' ? 1 : (int)$this->module->webhook_active,
            'switch_history' => json_encode($history),
        ]);

        // Reflect on the live module instance
        $this->module->active_branch   = $branch;
        $this->module->last_commit_sha = $sha;
        $this->module->last_synced     = date('c');
        $this->module->switch_history  = json_encode($history);
    }
}
