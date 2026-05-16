<?php

namespace ProcessWire;

require_once __DIR__ . '/SiteSyncGitHub.php';

/**
 * SiteSyncDeploy – Deploy engine for SiteSync.
 *
 * Performs a differential sync of a GitHub branch into the live /site/ directory.
 *
 * Phase 2: lock-file, atomic writes (tmp+rename), snapshots with retention,
 *          rollback to exact branch+commit via getTreeByCommit().
 */
class SiteSyncDeploy extends Wire {

    const LOCK_FILE      = '.lock';
    const TMP_SUFFIX     = '.sitesync-tmp';
    const SNAPSHOT_DIRS  = ['templates', 'modules', 'classes'];
    const MANAGED_FILES  = 'managed-files.json';

    /** @var SiteSync */
    protected $module;

    /** @var SiteSyncGitHub */
    protected $github;

    /** @var array Allowlist patterns (already trimmed) */
    protected $allowlist = [];

    /** @var array Denylist patterns (already trimmed) */
    protected $denylist = [];

    /**
     * Files that are NEVER touched by the deploy, regardless of user config.
     *
     * Two categories live here:
     *   1) PW-bootstrap paths whose deletion would lock the user out of the
     *      admin (and therefore out of the recovery UI).
     *   2) Secret-bearing files that must never be checked in and must not
     *      be overwritten/removed by a deploy (.env, .htpasswd).
     */
    const HARDCODED_PROTECTED = [
        'templates/admin.php',
        'config.php',
        'config-dev.php',
        '.htaccess',
        'install.php',
        '.env',
        '.htpasswd',
    ];

    /**
     * Filename prefixes that are NEVER touched. Same intent as
     * HARDCODED_PROTECTED but covers families of files that share a prefix
     * (".env" plus ".env.local", ".env.production", etc.).
     */
    const HARDCODED_PROTECTED_FILE_PREFIXES = [
        '.env.',
    ];

    /**
     * Path prefixes that are NEVER touched. Used for the self-preservation
     * rule: SiteSync must not delete or overwrite its own module directory,
     * otherwise a deploy whose target branch lacks /site/modules/SiteSync/
     * removes SiteSync mid-flight and PW responds with "Process does not
     * exist" on the next request.
     */
    const HARDCODED_PROTECTED_PREFIXES = [
        'modules/SiteSync/',
    ];

    /** @var resource|null File handle for the active lock */
    protected $lockHandle = null;

    /**
     * Per-deploy snapshot override. null = honour the module's enable_snapshots
     * setting. true / false = force creation / skipping for the next deploy()
     * call, regardless of the module setting. Reset by the caller between runs.
     *
     * @var bool|null
     */
    protected $snapshotOverride = null;

    public function __construct(SiteSync $module, SiteSyncGitHub $github) {
        $this->module = $module;
        $this->github = $github;
        $this->allowlist = $this->parsePatterns($module->path_allowlist ?? '');
        $this->denylist  = $this->parsePatterns($module->path_denylist ?? '');
    }

    /**
     * Override the module-level enable_snapshots setting for the next deploy.
     * Pass null to fall back to the module setting again.
     */
    public function setSnapshotOverride(?bool $enabled): void {
        $this->snapshotOverride = $enabled;
    }

    // =========================================================================
    // Public API
    // =========================================================================

    /**
     * Deploy a GitHub branch (or a specific commit on it) to /site/.
     *
     * When $commitSha is given (rollback case), the tree is resolved by that
     * exact commit — even if the branch HEAD has moved on since.
     *
     * @param string $branch    Target branch name (used for state + display)
     * @param string $source    'manual' | 'webhook' | 'rollback'
     * @param string $commitSha Optional commit SHA for exact-commit deploys
     * @return array ['status' => 'synced'|'up_to_date', 'updated' => int, 'deleted' => int, 'sha' => string, 'snapshot' => string]
     * @throws SiteSyncException
     */
    public function deploy(string $branch, string $source = 'manual', string $commitSha = ''): array {
        // A real deploy can run a long time: tree fetch, hundreds of blob
        // downloads, snapshot tar.gz, atomic-write rename loop. Shared hosting
        // typically caps PHP at 30–60s, which would tear the deploy in half
        // mid-rename and leave tmp files behind. ignore_user_abort keeps PHP
        // running if the operator closes the browser tab so the lock and
        // managed-files state still get cleaned up by the finally block.
        @set_time_limit(0);
        @ignore_user_abort(true);

        $parsed = $this->module->parseRepoUrl((string)$this->module->repo_url);
        if (!$parsed) {
            throw new SiteSyncException('Repository URL is not configured or invalid.');
        }
        $owner = $parsed['owner'];
        $repo  = $parsed['repo'];

        $siteDir = $this->wire('config')->paths->site;
        $log = $this->wire('log');

        // ── 1. Acquire lock (released in finally) ─────────────────────────
        $this->acquireLock();

        try {
            // ── 2. Fetch remote tree (by commit SHA for rollback, else by branch HEAD)
            $commitMessage = '';
            if ($commitSha !== '') {
                $remoteTree = $this->github->getTreeByCommit($owner, $repo, $commitSha, $commitMessage);
                $resolvedSha = $commitSha;
            } else {
                $branchData = $this->github->getBranchRaw($owner, $repo, $branch);
                $resolvedSha = $branchData['commit']['sha'];
                $commitMessage = $branchData['commit']['commit']['message'] ?? '';
                $remoteTree = $this->github->getTree($owner, $repo, $branch, $branchData);
            }

            // ── 2b. Detect repository layout ──────────────────────────────
            // GitHub returns tree paths relative to the repository root. Two
            // common layouts exist: (a) repo root is the PW /site/ contents
            // (paths look like "templates/foo.php"), (b) repo root is the PW
            // installation root with a top-level site/ folder (paths look
            // like "site/templates/foo.php"). The local file map is always
            // built relative to /site/, so we strip a "site/" prefix when
            // the tree clearly follows layout (b).
            $subpath = $this->detectRepoSubpath($remoteTree);
            if ($subpath !== '') {
                $log->save('sitesync', "[{$source}] Detected repo subpath: \"{$subpath}\" – stripping from remote tree");
            }

            // ── 3. Build filtered remote map ──────────────────────────────
            $remoteFiles = [];
            foreach ($remoteTree as $entry) {
                if ($entry['type'] !== 'blob') continue;

                // git symlinks have mode 120000 — the blob content is the
                // target path, not file content. Writing them as a regular
                // file would lose the indirection and leave a literal
                // "../some/path" text file behind. Skip + log.
                if (($entry['mode'] ?? '') === '120000') {
                    $log->save('sitesync', "Skipped symlink in remote tree: {$entry['path']}");
                    continue;
                }

                $path = $entry['path'];
                if (strpos($path, '..') !== false || $path[0] === '/') {
                    throw new SiteSyncException("Suspicious path in remote tree: {$path}");
                }

                // Strip the detected subpath. Drop files that live outside
                // it (e.g. "/README.md" when /site/ is the deploy source).
                if ($subpath !== '') {
                    if (strpos($path, $subpath) !== 0) continue;
                    $path = substr($path, strlen($subpath));
                    if ($path === '') continue;
                }

                if (!$this->isPathAllowed($path)) continue;

                $remoteFiles[$path] = $entry['sha'];
            }

            // ── 4. Build local map ────────────────────────────────────────
            $localFiles = $this->buildLocalFileMap($siteDir);

            // ── 4b. Load the "what SiteSync has written before" set ───────
            $managed = $this->loadManagedFiles();

            // ── 5. Diff ───────────────────────────────────────────────────
            // toUpdate: every remote path that is new locally or differs in
            //           blob SHA.
            // toDelete: ONLY paths that SiteSync wrote in a previous deploy
            //           (still in the managed set) and are not in the remote
            //           anymore. User-installed files / modules that never
            //           went through SiteSync stay untouched.
            $toUpdate = [];
            $toDelete = [];
            foreach ($remoteFiles as $path => $sha) {
                if (!isset($localFiles[$path]) || $localFiles[$path] !== $sha) {
                    $toUpdate[$path] = $sha;
                }
            }
            foreach ($localFiles as $path => $_sha) {
                if (!isset($managed[$path])) continue;
                if (!isset($remoteFiles[$path])) $toDelete[] = $path;
            }

            $log->save('sitesync', sprintf(
                '[%s] Deploy branch "%s"%s: %d remote, %d local, %d to update, %d to delete',
                $source, $branch,
                $commitSha !== '' ? " @ {$commitSha}" : '',
                count($remoteFiles), count($localFiles),
                count($toUpdate), count($toDelete)
            ));

            // ── 5b. Sanity check: refuse a deploy that only destroys ──────
            // A target branch that has no overlap with /site/ at all almost
            // always means the path filter or repository content is wrong.
            // Refusing here protects against the "0 updated, N deleted" mode
            // that wipes templates/, modules/ and classes/ in one go.
            $this->guardDestructiveDeploy($branch, $localFiles, $toUpdate, $toDelete);

            // ── 6. Up-to-date short-circuit (still records state) ─────────
            if (empty($toUpdate) && empty($toDelete)) {
                $this->persistDeployState($branch, $resolvedSha, $source, '', $commitMessage);
                // Trim the managed set against the current remote: a no-op
                // deploy still has the right to drop paths that have been
                // removed from the branch and from disk in parallel, so a
                // later deploy doesn't keep them around as ghost entries.
                $this->saveManagedFiles($managed, $remoteFiles, []);
                return [
                    'status' => 'up_to_date',
                    'updated' => 0,
                    'deleted' => 0,
                    'sha' => substr($resolvedSha, 0, 7),
                    'snapshot' => '',
                ];
            }

            // ── 7. Snapshot current state BEFORE any mutation ─────────────
            $snapshotPath = $this->createSnapshot($branch);

            // ── 8. Pre-deploy hook ────────────────────────────────────────
            $this->runHook((string)$this->module->pre_deploy_hook, 'pre');

            // ── 9. Pre-flight: every target directory must be writable ────
            // Fail fast with the FULL list of unwritable dirs (and their
            // owner/mode) instead of bailing on whichever one happens to be
            // first. Cheap to do once before any blob downloads.
            $this->ensureTargetsWritable($siteDir, $toUpdate);

            // ── 9. Atomic writes: pass 1 download all to .sitesync-tmp ────
            $tmpEntries = [];
            try {
                foreach ($toUpdate as $path => $sha) {
                    $finalPath = $siteDir . $path;
                    $fileDir   = dirname($finalPath);

                    // Preserve permissions of the file we're about to replace.
                    // file_put_contents writes with current umask, which on a
                    // typical PHP-FPM shared-host setup yields 0600 — the web
                    // server (running as a different user) then can't read the
                    // renamed file. Fall back to PW's default file mode for
                    // brand-new files.
                    $preservePerms = is_file($finalPath)
                        ? (fileperms($finalPath) & 0777)
                        : ($this->wire('config')->chmodFile ? intval($this->wire('config')->chmodFile, 8) : 0644);

                    $tmpPath = $finalPath . self::TMP_SUFFIX;

                    // A previous deploy that aborted between pass-1 and pass-2
                    // may have left a stale .sitesync-tmp behind. If its perms
                    // exclude the current PHP user it would also block the new
                    // file_put_contents below. Drop it first so the path is
                    // free; buildLocalFileMap already ignores the suffix so
                    // there's no diff impact.
                    if (is_file($tmpPath)) @unlink($tmpPath);

                    $content = $this->github->downloadBlob($owner, $repo, $sha);
                    if (@file_put_contents($tmpPath, $content) === false) {
                        $err = error_get_last();
                        $why = $err && !empty($err['message']) ? $err['message'] : 'unknown error';
                        throw new SiteSyncException(sprintf(
                            'Cannot write tmp file: %s – %s. Directory writable by %s: %s. '
                            . 'Recovery: remove stale "*.sitesync-tmp" files and verify the directory is writable by the PHP user.',
                            $tmpPath, $why, $this->getDeployUser(),
                            is_writable($fileDir) ? 'yes' : 'no'
                        ));
                    }
                    @chmod($tmpPath, $preservePerms);
                    $tmpEntries[] = [
                        'tmp' => $tmpPath,
                        'final' => $finalPath,
                        'rel' => $path,
                        'size' => strlen($content),
                    ];
                }
            } catch (\Throwable $e) {
                // Pass-1 failure: nothing has been renamed yet — clean up all tmps.
                $this->cleanupTmps($tmpEntries);
                throw $e;
            }

            // ── 10. Atomic writes: pass 2 rename each tmp -> final ────────
            $updated = 0;
            foreach ($tmpEntries as $i => $entry) {
                // Refuse to silently replace a symlink with a regular file.
                // buildLocalFileMap already skips symlinks, so they never
                // end up in toUpdate via a SHA mismatch — but a brand-new
                // path in the branch can still collide with a symlink the
                // operator placed under that name. Better to abort with a
                // clear error than to lose the indirection.
                if (is_link($entry['final'])) {
                    $log->save('sitesync', "REFUSED: {$entry['final']} is a symlink, won't replace with regular file");
                    $this->cleanupTmps(array_slice($tmpEntries, $i));
                    throw new SiteSyncException(sprintf(
                        'Refusing to overwrite symlink %s with a regular file. Remove the symlink manually if you want SiteSync to take over this path.',
                        $entry['final']
                    ));
                }
                if (!@rename($entry['tmp'], $entry['final'])) {
                    // Rename only fails on POSIX in pathological cases (cross-device,
                    // out of inodes, perms changed mid-deploy). No clean recovery —
                    // log, clean up the not-yet-renamed tmps, and abort.
                    $log->save('sitesync', "FAILED rename: {$entry['tmp']} -> {$entry['final']}");
                    $this->cleanupTmps(array_slice($tmpEntries, $i));
                    throw new SiteSyncException("Atomic rename failed for {$entry['final']}");
                }
                $log->save('sitesync', sprintf('  Updated: %s (%d bytes)', $entry['rel'], $entry['size']));
                $updated++;
            }

            // ── 11. Deletions (only within allow-/not-deny scope) ─────────
            $deleted = 0;
            foreach ($toDelete as $path) {
                $filePath = $siteDir . $path;
                if (is_file($filePath) && @unlink($filePath)) $deleted++;
            }
            if ($deleted > 0) {
                $this->removeEmptyDirectories($siteDir);
            }

            // ── 12. Persist state + history ───────────────────────────────
            // Must run before any further DB-bound step (modules->refresh,
            // post-deploy hook). A long-running deploy with many blob
            // downloads / a large snapshot can pass MySQL's wait_timeout
            // during the file phase; PDO does not auto-reconnect, so the
            // first DB query after the dead connection throws. If that
            // happened in refresh() before persistDeployState ran, the
            // files would be committed on disk but last_commit_sha would
            // stay on the previous SHA – UI shows "updates available"
            // forever. ensureDbConnection() reanimates the link before the
            // critical write.
            $this->ensureDbConnection();
            $this->persistDeployState($branch, $resolvedSha, $source, $snapshotPath, $commitMessage);

            // ── 12b. Update the managed-files set ─────────────────────────
            // From now on these paths count as "SiteSync-managed" – the
            // next deploy may delete them if they vanish from the branch.
            // Paths that existed locally but weren't in toUpdate / didn't
            // need to be written (already matched the branch byte for byte)
            // stay unmanaged so SiteSync doesn't silently claim ownership
            // of files it never actually touched.
            $this->saveManagedFiles($managed, $remoteFiles, $toUpdate);

            // ── 13. Refresh PW caches ─────────────────────────────────────
            // Same connection caveat as above; failure here is only
            // cosmetic (state is persisted), but a fresh connection keeps
            // the post-deploy hook and the final log line from blowing up.
            //
            // refresh() runs every PW hook attached to Modules::refresh.
            // Third-party modules (notably RockMigrations::triggerMigrations)
            // re-read their cached watch-file list at that point and throw
            // WireException if a file they expect was deleted by this deploy
            // — exactly the situation a branch switch produces by design.
            // The files are already on disk and managed-state is persisted,
            // so a refresh failure must not roll back what we've done.
            // Treat it like a post-hook failure: log, continue, and let the
            // user resolve the third-party module's state separately.
            $this->ensureDbConnection();
            try {
                $this->wire('modules')->refresh();
                // Refresh succeeded → previous error (if any) is no longer
                // relevant. Clear the banner state so an old error message
                // doesn't keep nagging after the operator already resolved
                // the underlying issue.
                $this->clearRefreshError();
            } catch (\Throwable $refreshErr) {
                $log->save('sitesync', sprintf(
                    '[refresh] FAILED (deploy itself succeeded): [%s] %s @ %s:%d',
                    get_class($refreshErr),
                    $refreshErr->getMessage(),
                    $refreshErr->getFile(),
                    $refreshErr->getLine()
                ));
                // Persist a compact summary so the admin can show a banner
                // until the next clean refresh resolves it. Stack trace is
                // logged above and not duplicated into the config.
                $this->recordRefreshError($refreshErr, $branch, $resolvedSha);
            }

            // ── 14. Post-deploy hook ──────────────────────────────────────
            // All mutations are done; if the hook fails we still consider
            // the deploy successful and only log the hook problem. The
            // pre-deploy hook above is the opposite: its failure propagates
            // out of deploy() and aborts before any mutation runs.
            try {
                $this->runHook((string)$this->module->post_deploy_hook, 'post');
            } catch (\Throwable $hookErr) {
                $log->save('sitesync', '[hook:post] FAILED (deploy itself succeeded): ' . $hookErr->getMessage());
            }

            $log->save('sitesync', sprintf(
                '[%s] Deployed "%s" (commit %s) – %d updated, %d deleted, snapshot=%s',
                $source, $branch, substr($resolvedSha, 0, 7), $updated, $deleted,
                $snapshotPath ? basename($snapshotPath) : '-'
            ));

            return [
                'status' => 'synced',
                'updated' => $updated,
                'deleted' => $deleted,
                'sha' => substr($resolvedSha, 0, 7),
                'snapshot' => $snapshotPath,
            ];
        } finally {
            $this->releaseLock();
        }
    }

    // =========================================================================
    // Lock file
    // =========================================================================

    /**
     * Acquire an exclusive non-blocking lock.
     * Throws if another deploy is currently running.
     */
    protected function acquireLock(): void {
        $lockPath = $this->cacheDir() . self::LOCK_FILE;

        $handle = @fopen($lockPath, 'c');
        if (!$handle) {
            throw new SiteSyncException("Cannot create lock file at {$lockPath}");
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            throw new SiteSyncException('Another deploy is in progress. Try again in a moment.');
        }
        // Record PID for diagnostics
        ftruncate($handle, 0);
        fwrite($handle, (string)getmypid() . "\n" . date('c'));
        fflush($handle);
        $this->lockHandle = $handle;
    }

    protected function releaseLock(): void {
        if (!$this->lockHandle) return;
        @flock($this->lockHandle, LOCK_UN);
        @fclose($this->lockHandle);
        $this->lockHandle = null;
    }

    // =========================================================================
    // Snapshots
    // =========================================================================

    /**
     * Create a tar.gz of templates/, modules/, classes/ before mutation.
     * Returns absolute path to the snapshot, or '' if disabled / unsupported / failed.
     */
    protected function createSnapshot(string $targetBranch): string {
        $enabled = $this->snapshotOverride !== null
            ? $this->snapshotOverride
            : !empty($this->module->enable_snapshots);
        if (!$enabled) return '';
        if (!class_exists('\\PharData')) {
            $this->wire('log')->save('sitesync', 'Snapshot skipped: PharData (phar extension) not available');
            return '';
        }

        $snapDir = $this->cacheDir() . 'snapshots/';
        if (!is_dir($snapDir)) {
            $this->wire('files')->mkdir($snapDir, true);
        }

        $siteDir = rtrim($this->wire('config')->paths->site, '/') . '/';
        $fromBranch = $this->module->active_branch ?: 'init';
        $stamp = date('Ymd-His');
        $base = 'snap-'
            . preg_replace('/[^a-zA-Z0-9_-]/', '_', $fromBranch)
            . '-' . $stamp;

        $tarPath = $snapDir . $base . '.tar';

        try {
            // PharData throws when given an existing file
            if (is_file($tarPath))      @unlink($tarPath);
            if (is_file($tarPath . '.gz')) @unlink($tarPath . '.gz');

            $phar = new \PharData($tarPath);

            foreach (self::SNAPSHOT_DIRS as $sub) {
                $absSub = $siteDir . $sub;
                if (!is_dir($absSub)) continue;

                $iter = new \RecursiveIteratorIterator(
                    new \RecursiveDirectoryIterator($absSub, \RecursiveDirectoryIterator::SKIP_DOTS),
                    \RecursiveIteratorIterator::LEAVES_ONLY
                );
                foreach ($iter as $file) {
                    if (!$file->isFile()) continue;
                    $rel = substr($file->getPathname(), strlen($siteDir));
                    $rel = str_replace(DIRECTORY_SEPARATOR, '/', $rel);
                    $phar->addFile($file->getPathname(), $rel);
                }
            }

            $phar->compress(\Phar::GZ);
            unset($phar);
            @unlink($tarPath); // remove the uncompressed tar once .tar.gz exists

            $finalPath = $tarPath . '.gz';
            $this->pruneSnapshots($snapDir);
            return $finalPath;
        } catch (\Throwable $e) {
            $this->wire('log')->save('sitesync', "Snapshot failed (continuing deploy without snapshot): " . $e->getMessage());
            // Best-effort cleanup of partials
            if (is_file($tarPath)) @unlink($tarPath);
            return '';
        }
    }

    /**
     * Keep only the N newest snapshots (by mtime), delete the rest.
     */
    protected function pruneSnapshots(string $snapDir): void {
        $retain = max(1, (int)$this->module->snapshot_retention);
        $files = glob($snapDir . 'snap-*.tar.gz') ?: [];
        if (count($files) <= $retain) return;

        usort($files, function ($a, $b) {
            return filemtime($b) - filemtime($a);
        });
        foreach (array_slice($files, $retain) as $old) {
            @unlink($old);
        }
    }

    /**
     * Cache dir under site/assets/ — created on demand.
     */
    protected function cacheDir(): string {
        $dir = $this->wire('config')->paths->assets . 'cache/SiteSync/';
        if (!is_dir($dir)) {
            $this->wire('files')->mkdir($dir, true);
        }
        return $dir;
    }

    /**
     * Load the set of file paths SiteSync currently considers "under its
     * own management" — i.e. paths that an earlier deploy actively wrote.
     *
     * Returned as an associative array (path => sha) for O(1) lookups and
     * for the conflict check in previewDeploy: a deploy can compare the
     * stored SHA against the current local SHA and detect the case where
     * someone edited a tracked file directly on the server without
     * pushing the change back to git.
     *
     * Missing file → empty set: SiteSync starts with a clean slate.
     * Legacy format (a JSON array of paths without SHAs) is read and
     * silently upgraded on the next deploy; the SHA stays empty so the
     * conflict check skips it instead of producing false positives.
     */
    protected function loadManagedFiles(): array {
        $path = $this->cacheDir() . self::MANAGED_FILES;
        if (!is_file($path)) return [];
        $raw = @file_get_contents($path);
        if ($raw === false || $raw === '') return [];
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) return [];
        $set = [];
        foreach ($decoded as $key => $value) {
            if (is_string($key) && is_string($value)) {
                // New format: {"path": "sha", ...}
                if ($key !== '') $set[$key] = $value;
            } elseif (is_int($key) && is_string($value) && $value !== '') {
                // Legacy format: ["path1", "path2", ...]
                $set[$value] = '';
            }
        }
        return $set;
    }

    /**
     * Persist the new managed-files set after a successful deploy.
     *
     * New set = (previous_managed ∩ remoteFiles) ∪ paths(toUpdate). Paths
     * that the deploy just deleted naturally drop out (they were managed
     * before, but no longer present in remoteFiles or on disk). Paths that
     * exist locally and in the remote with identical SHA but were never
     * written by SiteSync stay unmanaged.
     *
     * For each kept / added path the SHA is the current remote SHA: that
     * matches what is now on disk after the deploy. Subsequent preview
     * runs use the stored SHA to tell apart "branch moved on while disk
     * stayed where SiteSync left it" (normal update) from "disk drifted
     * away from what SiteSync wrote last time" (local edit, possibly
     * unpushed).
     */
    protected function saveManagedFiles(array $previousManaged, array $remoteFiles, array $toUpdate): void {
        $newSet = [];
        foreach ($previousManaged as $path => $_sha) {
            if (isset($remoteFiles[$path])) $newSet[$path] = $remoteFiles[$path];
        }
        foreach ($toUpdate as $path => $sha) {
            $newSet[$path] = $sha;
        }
        ksort($newSet);
        $json = json_encode($newSet, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        $target = $this->cacheDir() . self::MANAGED_FILES;
        $tmp    = $target . '.tmp';
        if (@file_put_contents($tmp, $json) === false) {
            // Don't abort the deploy on this — log and continue. The set
            // simply lags one deploy behind on the next run, which at worst
            // delays a deletion by a cycle.
            $this->wire('log')->save('sitesync', 'Could not write managed-files.json (continuing): ' . $target);
            return;
        }
        @rename($tmp, $target);
    }

    /**
     * Delete a list of tmp files (used on failure).
     */
    protected function cleanupTmps(array $tmpEntries): void {
        foreach ($tmpEntries as $entry) {
            if (!empty($entry['tmp']) && is_file($entry['tmp'])) {
                @unlink($entry['tmp']);
            }
        }
    }

    // =========================================================================
    // Path filter (allowlist + denylist with glob patterns)
    // =========================================================================

    /**
     * Returns true if a path is in the allowlist AND not in the denylist.
     */
    /**
     * Extract a snapshot tar.gz back into /site/. Used as a recovery action
     * for the very first deploy, where there is no prior deploy state to
     * roll back to but the pre-deploy snapshot still captures what /site/
     * looked like before the switch. Operates under the same lock as a
     * regular deploy and preserves the existing-file permissions per entry.
     */
    public function restoreSnapshot(string $snapshotPath): array {
        // Same rationale as deploy(): extraction can be long, mid-PHP-timeout
        // termination would leave /site/ half-restored.
        @set_time_limit(0);
        @ignore_user_abort(true);

        if (!class_exists('\\PharData')) {
            throw new SiteSyncException('PharData (phar extension) is not available; cannot restore snapshot.');
        }
        if (!is_file($snapshotPath)) {
            throw new SiteSyncException('Snapshot file not found: ' . basename($snapshotPath));
        }

        // Path safety: snapshot must live inside our own cache directory.
        $snapDir   = realpath($this->cacheDir() . 'snapshots/');
        $realSnap  = realpath($snapshotPath);
        if ($snapDir === false || $realSnap === false || strpos($realSnap, $snapDir) !== 0) {
            throw new SiteSyncException('Snapshot path is outside the SiteSync cache directory.');
        }

        $this->acquireLock();
        try {
            $siteDir = $this->wire('config')->paths->site;
            $log     = $this->wire('log');

            $phar = new \PharData($snapshotPath);
            $base = 'phar://' . $snapshotPath . '/';

            $restored = 0;
            // We rebuild the managed-files set from the snapshot contents
            // so a subsequent preview doesn't flag every restored path as
            // a "local conflict" (which it would if managed-files.json
            // still reflected the post-deploy state the restore just
            // reverted).
            $newManaged = [];
            $iter = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($base, \RecursiveDirectoryIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::LEAVES_ONLY
            );

            foreach ($iter as $file) {
                if (!$file->isFile()) continue;

                $rel = ltrim(substr($file->getPathname(), strlen($base)), '/');
                $rel = str_replace(DIRECTORY_SEPARATOR, '/', $rel);
                if ($rel === '' || strpos($rel, '..') !== false) continue;

                $content = file_get_contents($file->getPathname());
                if ($content === false) {
                    throw new SiteSyncException("Cannot read snapshot entry: {$rel}");
                }

                $finalPath = $siteDir . $rel;
                $fileDir   = dirname($finalPath);
                if (!is_dir($fileDir)) {
                    $this->wire('files')->mkdir($fileDir, true);
                }

                $perms = is_file($finalPath)
                    ? (fileperms($finalPath) & 0777)
                    : ($this->wire('config')->chmodFile ? intval($this->wire('config')->chmodFile, 8) : 0644);

                $tmpPath = $finalPath . self::TMP_SUFFIX;
                if (file_put_contents($tmpPath, $content) === false) {
                    throw new SiteSyncException("Cannot write tmp file: {$tmpPath}");
                }
                @chmod($tmpPath, $perms);
                if (!@rename($tmpPath, $finalPath)) {
                    @unlink($tmpPath);
                    throw new SiteSyncException("Atomic rename failed for {$finalPath}");
                }

                // Record the git blob-SHA of the restored content; this is
                // the SHA the preview compares against when looking for
                // local modifications, so storing it here keeps the
                // restored state classified as "clean tracked file".
                $blob = "blob " . strlen($content) . "\0" . $content;
                $newManaged[$rel] = sha1($blob);
                $restored++;
            }

            // Overwrite managed-files.json with the restored set. Path is
            // saveManagedFiles' standard target, so we re-use it with an
            // empty "previous" map and the new set as "toUpdate".
            $this->saveManagedFiles([], $newManaged, $newManaged);

            $this->wire('modules')->refresh();
            $log->save('sitesync', sprintf('Restored %d files from snapshot %s', $restored, basename($snapshotPath)));

            return ['restored' => $restored, 'snapshot' => basename($snapshotPath)];
        } finally {
            $this->releaseLock();
        }
    }

    /**
     * Compute what a deploy of the given branch (or commit) would do, without
     * mutating /site/. Returns the same shape regardless of whether the
     * resulting deploy would be a clean update, a no-op, or get blocked by
     * the destructive-deploy guard. The caller can render those cases
     * inline – the UI uses this to show a pre-flight summary.
     *
     * @return array{
     *     sha:string, short_sha:string, subpath:string,
     *     remote_count:int, local_count:int,
     *     updates:string[], deletes:string[],
     *     update_count:int, delete_count:int,
     *     up_to_date:bool, blocked:?string
     * }
     */
    public function previewDeploy(string $branch, string $commitSha = ''): array {
        $parsed = $this->module->parseRepoUrl((string)$this->module->repo_url);
        if (!$parsed) {
            throw new SiteSyncException('Repository URL is not configured or invalid.');
        }
        $owner = $parsed['owner'];
        $repo  = $parsed['repo'];
        $siteDir = $this->wire('config')->paths->site;

        if ($commitSha !== '') {
            $remoteTree = $this->github->getTreeByCommit($owner, $repo, $commitSha);
            $resolvedSha = $commitSha;
        } else {
            $branchData  = $this->github->getBranchRaw($owner, $repo, $branch);
            $resolvedSha = $branchData['commit']['sha'];
            $remoteTree  = $this->github->getTree($owner, $repo, $branch, $branchData);
        }

        $subpath = $this->detectRepoSubpath($remoteTree);

        $remoteFiles = [];
        foreach ($remoteTree as $entry) {
            if ($entry['type'] !== 'blob') continue;
            // Match deploy(): skip git-symlink entries silently in preview too.
            if (($entry['mode'] ?? '') === '120000') continue;
            $path = $entry['path'];
            if (strpos($path, '..') !== false || $path === '' || $path[0] === '/') continue;
            if ($subpath !== '') {
                if (strpos($path, $subpath) !== 0) continue;
                $path = substr($path, strlen($subpath));
                if ($path === '') continue;
            }
            if (!$this->isPathAllowed($path)) continue;
            $remoteFiles[$path] = $entry['sha'];
        }

        $localFiles = $this->buildLocalFileMap($siteDir);
        $managed    = $this->loadManagedFiles();

        // Same diff rules as deploy() — only managed paths are eligible for
        // deletion. Preview must mirror that so the file lists in the UI
        // match the actual deploy's behaviour.
        $toUpdate = [];
        $toDelete = [];
        foreach ($remoteFiles as $path => $sha) {
            if (!isset($localFiles[$path]) || $localFiles[$path] !== $sha) {
                $toUpdate[$path] = $sha;
            }
        }
        foreach ($localFiles as $path => $_sha) {
            if (!isset($managed[$path])) continue;
            if (!isset($remoteFiles[$path])) $toDelete[] = $path;
        }

        $updateCount = count($toUpdate);
        $deleteCount = count($toDelete);
        $localCount  = count($localFiles);

        // Files SiteSync deliberately leaves alone: local + path-filter
        // accepts them, but neither managed (= never written by SiteSync)
        // nor present in the remote branch. The Mirror-mode would delete
        // these; tracked-sync preserves them. Surface them in the preview
        // so the user can see what survives the deploy.
        $protected = [];
        foreach ($localFiles as $path => $_sha) {
            if (isset($managed[$path])) continue;
            if (isset($remoteFiles[$path])) continue;
            $protected[] = $path;
        }
        sort($protected);

        // Local-modification conflicts: paths that toUpdate would overwrite
        // even though their local content is neither the branch SHA nor the
        // SHA SiteSync wrote last time. Most common cause is a direct edit
        // on the server (hotfix, manual tweak) that never made it back into
        // git — the deploy WILL replace the local version. We surface it so
        // the user can decide whether to abort and push the change first.
        // Legacy managed entries without a stored SHA cannot be checked and
        // are skipped (no false positives during the format migration).
        $conflicts = [];
        foreach ($toUpdate as $path => $_remoteSha) {
            if (!isset($managed[$path])) continue;
            $managedSha = $managed[$path];
            if ($managedSha === '') continue;
            $localSha = $localFiles[$path] ?? '';
            if ($localSha === '' || $localSha === $managedSha) continue;
            $conflicts[] = $path;
        }
        sort($conflicts);

        // Mirror the same predicates the runtime guard enforces, but report
        // them as a "blocked" reason instead of throwing.
        $blocked = null;
        if ($updateCount === 0 && $deleteCount >= 5) {
            $blocked = sprintf(
                '0 files would be updated and %d would be deleted. The branch shares no files with /site/.',
                $deleteCount
            );
        } elseif ($localCount > 0 && $deleteCount / $localCount > 0.5) {
            $blocked = sprintf(
                '%d of %d local files (%.0f%%) would be deleted – likely a misconfigured path filter.',
                $deleteCount, $localCount, ($deleteCount / $localCount) * 100
            );
        }

        return [
            'sha'             => $resolvedSha,
            'short_sha'       => substr($resolvedSha, 0, 7),
            'subpath'         => $subpath,
            'remote_count'    => count($remoteFiles),
            'local_count'     => $localCount,
            'updates'         => array_keys($toUpdate),
            'deletes'         => $toDelete,
            'protected'       => $protected,
            'conflicts'       => $conflicts,
            'update_count'    => $updateCount,
            'delete_count'    => $deleteCount,
            'protected_count' => count($protected),
            'conflict_count'  => count($conflicts),
            'up_to_date'      => $updateCount === 0 && $deleteCount === 0,
            'blocked'         => $blocked,
        ];
    }

    /**
     * Ensure every directory we'd need to write into during pass-1 of the
     * deploy is writable by the PHP user. Creates missing parents (with the
     * standard PW mkdir helper); if a directory cannot be created or an
     * existing one is read-only it is collected into a single combined
     * exception that names the deploy user, the offending paths, and the
     * mode/owner of each so the operator can fix the source of the problem
     * in one round-trip.
     */
    protected function ensureTargetsWritable(string $siteDir, array $toUpdate): void {
        $bad = [];
        $checked = [];
        $deployUser = $this->getDeployUser();

        foreach ($toUpdate as $path => $_sha) {
            $fileDir = dirname($siteDir . $path);
            if (isset($checked[$fileDir])) continue;
            $checked[$fileDir] = true;

            if (!is_dir($fileDir)) {
                if (!$this->wire('files')->mkdir($fileDir, true)) {
                    $parent = dirname($fileDir);
                    $bad[] = $fileDir . ' (mkdir failed; parent: ' . $this->describeDirPermissions($parent) . ')';
                }
                continue;
            }
            if (!is_writable($fileDir)) {
                $bad[] = $fileDir . ' (' . $this->describeDirPermissions($fileDir) . ')';
            }
        }

        if (empty($bad)) return;

        throw new SiteSyncException(sprintf(
            "Refusing to deploy: %d directory/directories are not writable by the PHP user (%s):\n%s\n\n"
            . 'Fix on the server: chmod the listed paths to 770 (or grant the PHP user write access via group membership / ACLs), '
            . 'then retry the switch. SiteSync does not adjust permissions itself.',
            count($bad), $deployUser, '  ' . implode("\n  ", $bad)
        ));
    }

    /**
     * Username running this PHP process – inlined here so error messages
     * can name the actor that lacks the required permissions, without a
     * round-trip to SiteSync.module.php's similar helper.
     */
    protected function getDeployUser(): string {
        if (function_exists('posix_geteuid') && function_exists('posix_getpwuid')) {
            $info = @posix_getpwuid(posix_geteuid());
            if (!empty($info['name'])) return $info['name'];
            if (function_exists('posix_geteuid')) return 'uid=' . posix_geteuid();
        }
        $user = get_current_user();
        return $user !== '' ? $user : 'unknown PHP user';
    }

    /**
     * Resolve owner + permission bits of a directory into a human-readable
     * one-liner ("rwxr-x--- owned by user1234:www-data"). Used to make the
     * "directory not writable" diagnostic concrete enough that the operator
     * can fix it without further investigation.
     */
    protected function describeDirPermissions(string $dir): string {
        if (!is_dir($dir)) return 'does not exist';
        $mode  = fileperms($dir);
        $modeOctal = substr(sprintf('%o', $mode), -4);
        $ownerUid = @fileowner($dir);
        $groupGid = @filegroup($dir);
        $ownerName = $groupName = '';
        if (function_exists('posix_getpwuid') && $ownerUid !== false) {
            $info = @posix_getpwuid($ownerUid);
            $ownerName = $info['name'] ?? ('uid=' . $ownerUid);
        }
        if (function_exists('posix_getgrgid') && $groupGid !== false) {
            $info = @posix_getgrgid($groupGid);
            $groupName = $info['name'] ?? ('gid=' . $groupGid);
        }
        $owner = ($ownerName !== '' ? $ownerName : (string)$ownerUid);
        $group = ($groupName !== '' ? $groupName : (string)$groupGid);
        return sprintf('mode=%s, owner=%s:%s', $modeOctal, $owner, $group);
    }

    /**
     * Detect which repository sub-directory contains the PW /site/ payload.
     *
     * Two repository layouts are common:
     *   (a) Repo root *is* the /site/ content (paths: templates/foo.php).
     *   (b) Repo root is the PW install root with /site/ as a sub-directory
     *       (paths: site/templates/foo.php).
     *
     * Returns "site/" when the tree carries one of the canonical PW sub-
     * directories under that prefix, otherwise "" (layout a).
     */
    protected function detectRepoSubpath(array $remoteTree): string {
        $markers = ['site/templates', 'site/modules', 'site/classes'];
        foreach ($remoteTree as $entry) {
            if ($entry['type'] !== 'tree') continue;
            if (in_array($entry['path'], $markers, true)) return 'site/';
        }
        return '';
    }

    /**
     * Refuse a deploy whose effect on /site/ is overwhelmingly destructive.
     * Two heuristics:
     *  1. No updates at all but a non-trivial number of deletions — the
     *     branch shares no files with the local tree, so the user almost
     *     certainly pointed SiteSync at the wrong repository or has an
     *     allowlist that matches files the branch never had.
     *  2. The proportion of files scheduled for deletion exceeds half of
     *     the current /site/ — even with some updates this signals a
     *     misconfiguration far more often than an intended large rewrite.
     */
    protected function guardDestructiveDeploy(string $branch, array $localFiles, array $toUpdate, array $toDelete): void {
        $deleteCount = count($toDelete);
        $updateCount = count($toUpdate);
        $localCount  = count($localFiles);

        if ($updateCount === 0 && $deleteCount >= 5) {
            throw new SiteSyncException(sprintf(
                'Refusing to deploy branch "%s": 0 files would be updated and %d would be deleted. '
                . 'The branch has no files in common with /site/. Verify the repository URL and the path_allowlist '
                . '(currently the deploy would match files the target branch does not contain).',
                $branch, $deleteCount
            ));
        }

        if ($localCount > 0 && $deleteCount / $localCount > 0.5) {
            throw new SiteSyncException(sprintf(
                'Refusing to deploy branch "%s": %d of %d local files (%.0f%%) would be deleted. '
                . 'This is almost always a misconfigured path_allowlist. Aborting before destructive changes.',
                $branch, $deleteCount, $localCount, ($deleteCount / $localCount) * 100
            ));
        }
    }

    public function isPathAllowed(string $path): bool {
        if (in_array($path, self::HARDCODED_PROTECTED, true)) return false;
        foreach (self::HARDCODED_PROTECTED_PREFIXES as $prefix) {
            if (strpos($path, $prefix) === 0) return false;
        }
        $basename = basename($path);
        foreach (self::HARDCODED_PROTECTED_FILE_PREFIXES as $prefix) {
            if (strpos($basename, $prefix) === 0) return false;
        }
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

            // Ignore tmp files left behind by a crashed deploy
            if (substr($rel, -strlen(self::TMP_SUFFIX)) === self::TMP_SUFFIX) continue;

            // Symlinks are user-managed indirection (typically used to share
            // a vendored module across sites). is_file() returns true for a
            // symlink pointing at a regular file, so SplFileInfo::isFile()
            // doesn't exclude them — we check is_link() explicitly. A
            // skipped symlink stays unmanaged: SiteSync neither hashes the
            // pointed-to content nor would it ever schedule the symlink
            // itself for delete.
            if (is_link($fullPath)) continue;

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

    /**
     * Run a configured pre/post-deploy hook. Empty config = no-op.
     *
     * Errors propagate to the caller as SiteSyncException. Behaviour
     * difference vs. earlier:
     *  - missing file / path-traversal now throw instead of being logged
     *    and silently ignored. A configured hook that cannot run is a
     *    misconfiguration the operator needs to see.
     *  - exceptions thrown from inside the hook script also propagate. The
     *    caller (deploy) decides whether that should abort the deploy
     *    (pre-hook → yes, the mutation must not run if its preparation
     *    failed) or only be logged (post-hook → no, the deploy itself has
     *    already succeeded).
     */
    protected function runHook(string $hookPath, string $label): void {
        if (empty($hookPath)) return;

        $siteDir = $this->wire('config')->paths->site;
        $abs = $siteDir . ltrim($hookPath, '/');

        if (strpos(realpath(dirname($abs)) ?: '', realpath($siteDir) ?: '') !== 0) {
            throw new SiteSyncException("[hook:{$label}] Path traversal blocked: {$hookPath}");
        }
        if (!is_file($abs)) {
            throw new SiteSyncException("[hook:{$label}] Hook file not found: {$hookPath}");
        }

        (function() use ($abs) { include $abs; })();
        $this->wire('log')->save('sitesync', "[hook:{$label}] Executed: {$hookPath}");
    }

    // =========================================================================
    // State persistence
    // =========================================================================

    /**
     * Reanimate the PDO connection if MySQL closed it during the file phase
     * of the deploy (typical cause: wait_timeout exceeded while downloading
     * many blobs or compressing a large snapshot). PHP's PDO does not
     * auto-reconnect; the first query after a dropped link throws
     * "MySQL server has gone away" and aborts whatever DB write follows.
     *
     * Cheap when the connection is fine (one SELECT 1). When it is dead,
     * close the dead handle and let PDO lazily build a fresh one on the
     * retry query.
     */
    protected function ensureDbConnection(): void {
        $db = $this->wire('database');
        try {
            $db->query('SELECT 1')->execute();
            return;
        } catch (\Throwable $e) {
            // fall through to reconnect
        }
        if (method_exists($db, 'closeConnection')) {
            $db->closeConnection();
        }
        $db->query('SELECT 1')->execute();
    }

    protected function persistDeployState(string $branch, string $sha, string $source, string $snapshotPath = '', string $commitMessage = ''): void {
        $modules = $this->wire('modules');

        $previousBranch = $this->module->active_branch ?: '';
        $previousSha    = $this->module->last_commit_sha ?: '';

        // First line of the commit message – used in the Recent deploys table.
        $commitTitle = '';
        if ($commitMessage !== '') {
            $firstLine = strtok($commitMessage, "\n");
            $commitTitle = $firstLine === false ? '' : trim($firstLine);
        }

        // Append history entry
        $history = json_decode($this->module->switch_history ?: '[]', true);
        if (!is_array($history)) $history = [];
        $history[] = [
            'timestamp' => date('c'),
            'from_branch' => $previousBranch,
            'from_sha' => $previousSha,
            'to_branch' => $branch,
            'to_sha' => $sha,
            'to_commit_title' => $commitTitle,
            'source' => $source,
            'snapshot' => $snapshotPath ? basename($snapshotPath) : '',
        ];
        // Keep last 50 entries
        if (count($history) > 50) {
            $history = array_slice($history, -50);
        }

        // PW's Modules::saveConfig($module, array) REPLACES the whole config
        // record with the keys passed in. Persisting only the deploy-state
        // fields here would wipe github_token, webhook_secret, repo_url,
        // path filters and every other module setting. Load the existing
        // config first and merge the new values on top so unrelated fields
        // survive each deploy.
        $current = $modules->getConfig($this->module);
        $modules->saveConfig($this->module, array_merge($current, [
            'active_branch'   => $branch,
            'last_commit_sha' => $sha,
            'last_synced'     => date('c'),
            'webhook_active'  => $source === 'webhook' ? 1 : (int)$this->module->webhook_active,
            'switch_history'  => json_encode($history),
        ]));

        // Reflect on the live module instance
        $this->module->active_branch   = $branch;
        $this->module->last_commit_sha = $sha;
        $this->module->last_synced     = date('c');
        $this->module->switch_history  = json_encode($history);
    }

    /**
     * Persist a compact summary of a Modules::refresh failure so the admin can
     * render a warning banner until the next successful refresh clears it.
     * The full stack trace is in sitesync.txt — not duplicated here to keep
     * the config compact.
     */
    protected function recordRefreshError(\Throwable $e, string $branch, string $sha): void {
        $modules = $this->wire('modules');
        $current = $modules->getConfig($this->module);
        $payload = json_encode([
            'timestamp' => date('c'),
            'branch'    => $branch,
            'short_sha' => substr($sha, 0, 7),
            'class'     => get_class($e),
            'message'   => $e->getMessage(),
            'file'      => $e->getFile(),
            'line'      => $e->getLine(),
        ]);
        $modules->saveConfig($this->module, array_merge($current, [
            'last_refresh_error' => $payload,
        ]));
        $this->module->last_refresh_error = $payload;
    }

    protected function clearRefreshError(): void {
        if ((string)$this->module->last_refresh_error === '') return;
        $modules = $this->wire('modules');
        $current = $modules->getConfig($this->module);
        $modules->saveConfig($this->module, array_merge($current, [
            'last_refresh_error' => '',
        ]));
        $this->module->last_refresh_error = '';
    }
}
