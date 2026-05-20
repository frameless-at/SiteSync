<?php

namespace ProcessWire;

require_once __DIR__ . '/SiteSyncGitHub.php';
require_once __DIR__ . '/SiteSyncDeploy.php';

/**
 * SiteSync – Branch-based deployment of /site/ via GitHub.
 *
 * Single-target: deploys the whole /site/ from the configured GitHub
 * repository at any given time. The binding is a config setting,
 * not a permanent pairing.
 * Deploy = atomic switch of /site/ to the chosen branch.
 *
 * @property string $github_token
 * @property int    $use_gitsync_token
 * @property string $repo_url
 * @property string $active_branch
 * @property string $last_commit_sha
 * @property string $last_synced
 * @property int    $webhook_active
 * @property string $webhook_secret
 * @property string $webhook_held_back
 * @property string $last_refresh_error
 * @property int    $auto_deploy_on_push
 * @property string $protected_branches
 * @property string $path_allowlist
 * @property string $path_denylist
 * @property string $pre_deploy_hook
 * @property string $post_deploy_hook
 * @property int    $enable_snapshots
 * @property int    $snapshot_retention
 * @property string $switch_history
 */
class SiteSync extends Process {

    public static function getModuleInfo() {
        return [
            'title' => 'SiteSync',
            'summary' => 'Branch-based deployment of /site/ via GitHub. Sister module to GitSync.',
            'version' => '1.0.0',
            'author' => 'frameless Media',
            'href' => 'https://github.com/frameless-at/SiteSync',
            'requires' => 'ProcessWire>=3.0.0',
            'icon' => 'github',
            'permission' => 'sitesync',
            'permissions' => [
                'sitesync' => 'Access the SiteSync admin page',
            ],
            'page' => [
                'name' => 'sitesync',
                'parent' => 'setup',
                'title' => 'SiteSync',
            ],
            // Preloaded ahead of regular autoload init phase. ProcessWire's
            // ModulesLoader::preloadModules instantiates modules whose
            // autoload value is >= 10000 before the normal triggerInit loop
            // and inserts them at the head of $this->modules. triggerInit
            // then iterates that list in storage order, so SiteSync's init()
            // runs before every other autoload module's init() — which we
            // need so the webhook-context user-elevation (see init()
            // comment) is in place by the time third-party modules build
            // their per-request state.
            'autoload' => 10000,
            'singular' => true,
        ];
    }

    /** @var SiteSyncGitHub|null */
    protected $github = null;

    // =========================================================================
    // GitHub client
    // =========================================================================

    protected function getGitHub(): SiteSyncGitHub {
        if ($this->github === null) {
            $this->github = new SiteSyncGitHub($this->resolveGitHubToken());
        }
        return $this->github;
    }

    /**
     * Resolve the GitHub token to use for API calls.
     *
     * Own token wins. If empty and use_gitsync_token is enabled and the GitSync
     * sister module is installed, fall back to its github_token. Returns '' if
     * neither is available — the client then runs unauthenticated (60 req/h).
     */
    public function resolveGitHubToken(): string {
        $own = (string)$this->github_token;
        if ($own !== '') return $own;

        if (!$this->use_gitsync_token) return '';

        $modules = $this->wire('modules');
        if (!$modules->isInstalled('GitSync')) return '';

        $cfg = $modules->getConfig('GitSync');
        return isset($cfg['github_token']) ? (string)$cfg['github_token'] : '';
    }

    /**
     * Parse "https://github.com/owner/repo" into ['owner' => ..., 'repo' => ...].
     */
    public function parseRepoUrl(string $url): ?array {
        $url = trim($url);
        if (empty($url)) return null;
        if (preg_match('~github\.com/([^/]+)/([^/\s?#]+)~i', $url, $m)) {
            return [
                'owner' => $m[1],
                'repo' => preg_replace('/\.git$/', '', $m[2]),
            ];
        }
        return null;
    }

    /**
     * Sanitize a git branch name – allows a-z, 0-9, /, -, _, .
     */
    protected function sanitizeBranchName($name): string {
        return preg_replace('/[^a-zA-Z0-9\/\-_.]/', '', (string)$name);
    }

    // =========================================================================
    // Webhook
    // =========================================================================

    /**
     * Detect a webhook URL on every request and, if matched, elevate the
     * request to a superuser identity before any other autoload module's
     * init() runs.
     *
     * Background: PW's bootstrap calls init() on every autoload module in
     * sequence, then ready() on each. Modules that build per-request state
     * conditionally on $user->isSuperuser() do so in their own init().
     * RockMigrations is the practical example: its watchEnabled() gate
     * checks for superuser, and if it returns false (which it does for the
     * anonymous user a GitHub webhook arrives as), watchFiles() adds
     * nothing to the migration watchlist. Later, when SiteSync's deploy
     * triggers Modules::refresh, RockMigrations' triggerMigrations hook
     * iterates an empty watchlist and silently does nothing — exactly the
     * "webhook deployed files but migrations didn't run" symptom seen on
     * live installations.
     *
     * The fix is to escalate to a superuser identity early enough that
     * every subsequent autoload module's init() sees the elevated context.
     * SiteSync declares autoload=10000 in getModuleInfo, which puts it in
     * ProcessWire's preloadModules path; preloaded modules are instantiated
     * before the normal autoload init loop and are stored at the head of
     * $this->modules. triggerInit then iterates that array in storage
     * order, so this init() runs first.
     *
     * The signature check stays in handleWebhookRequest() below — a
     * non-webhook hit or a missing-signature request still elevates here,
     * but ready() then rejects it with 403 before any deploy work runs,
     * and the elevation itself produces no output that could leak to the
     * caller. The trade-off: any module whose init()-time behaviour is
     * looser for superusers (verbose logging in some dev tools, etc.) is
     * affected for an unauthenticated webhook URL hit. Acceptable in
     * exchange for the generic, RM-agnostic fix.
     */
    public function init() {
        parent::init();
        if (empty($this->webhook_secret)) return;
        if (!$this->isWebhookUrl()) return;

        $users = $this->wire('users');
        $superuser = $users->get('sort=id, roles=superuser');
        if (!$superuser || !$superuser->id) {
            $this->wire('log')->save('sitesync',
                '[webhook] No superuser account available to elevate the request; '
                . 'autoload modules that gate init on isSuperuser() (e.g. migration '
                . 'engines that build a watchlist) will skip their setup, and any '
                . 'cache-refresh that depends on them will be a no-op until a logged-in '
                . 'superuser triggers a manual Modules → Refresh.'
            );
            return;
        }
        $users->setCurrentUser($superuser);
    }

    /**
     * Hand off to the webhook payload handler. Runs in ready() — i.e. after
     * every autoload module's init() has completed — so $modules->refresh()
     * fires the full hook chain on per-request state that's already been
     * built (see init() comment for why that matters).
     */
    public function ready() {
        if (empty($this->webhook_secret)) return;
        if (!$this->isWebhookUrl()) return;
        $this->handleWebhookRequest();
        exit;
    }

    /**
     * Cheap exact-match check for the webhook URL. Used twice — in init()
     * to gate the user elevation, and in ready() to gate the deploy.
     */
    protected function isWebhookUrl(): bool {
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
        if ($path === null) return false;
        $path = rtrim($path, '/') . '/';
        $expected = rtrim($this->wire('config')->urls->root, '/') . '/sitesync-webhook/';
        return $path === $expected;
    }

    /**
     * Verify the GitHub webhook payload, decide whether it concerns the
     * configured repo + active branch, and (if so) trigger an auto-deploy.
     *
     * Always responds with JSON. Never throws – failures are logged.
     */
    protected function handleWebhookRequest(): void {
        $log = $this->wire('log');

        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            http_response_code(405);
            header('Allow: POST');
            header('Content-Type: application/json');
            echo json_encode(['error' => 'Method Not Allowed']);
            return;
        }

        $signatureHeader = $_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? '';
        if (empty($signatureHeader)) {
            http_response_code(403);
            header('Content-Type: application/json');
            $log->save('sitesync', '[webhook] Rejected: missing X-Hub-Signature-256 header');
            echo json_encode(['error' => 'Missing signature']);
            return;
        }

        $payload = file_get_contents('php://input');
        if (empty($payload)) {
            http_response_code(400);
            header('Content-Type: application/json');
            echo json_encode(['error' => 'Empty payload']);
            return;
        }

        $expectedSig = 'sha256=' . hash_hmac('sha256', $payload, $this->webhook_secret);
        if (!hash_equals($expectedSig, $signatureHeader)) {
            http_response_code(403);
            header('Content-Type: application/json');
            $log->save('sitesync', '[webhook] Rejected: invalid HMAC signature');
            echo json_encode(['error' => 'Invalid signature']);
            return;
        }

        $data = json_decode($payload, true);
        if (!is_array($data)) {
            http_response_code(400);
            header('Content-Type: application/json');
            echo json_encode(['error' => 'Invalid JSON']);
            return;
        }

        header('Content-Type: application/json');

        $event = $_SERVER['HTTP_X_GITHUB_EVENT'] ?? '';
        if ($event === 'ping') {
            http_response_code(200);
            echo json_encode(['ok' => true, 'message' => 'pong']);
            return;
        }
        if ($event !== 'push') {
            http_response_code(200);
            echo json_encode(['ok' => true, 'message' => "Ignored event: {$event}"]);
            return;
        }

        // Match the currently configured repo – webhook deliveries from any
        // other repository are ignored.
        $configured = $this->parseRepoUrl((string)$this->repo_url);
        if (!$configured) {
            http_response_code(200);
            $log->save('sitesync', '[webhook] No repository configured – payload ignored');
            echo json_encode(['ok' => true, 'message' => 'No repository configured']);
            return;
        }

        $repoFullName = $data['repository']['full_name'] ?? '';
        $ref = $data['ref'] ?? '';
        if (empty($repoFullName) || empty($ref)) {
            http_response_code(400);
            echo json_encode(['error' => 'Missing repository or ref']);
            return;
        }

        $branch = preg_replace('#^refs/heads/#', '', $ref);
        if (empty($branch) || $branch === $ref) {
            http_response_code(200);
            echo json_encode(['ok' => true, 'message' => 'Not a branch push, ignored']);
            return;
        }

        $expectedFullName = $configured['owner'] . '/' . $configured['repo'];
        if (strcasecmp($repoFullName, $expectedFullName) !== 0) {
            http_response_code(200);
            $log->save('sitesync', "[webhook] Push from {$repoFullName} ignored (configured: {$expectedFullName})");
            echo json_encode(['ok' => true, 'message' => "Repository mismatch: expected {$expectedFullName}, got {$repoFullName}"]);
            return;
        }

        $branch = $this->sanitizeBranchName($branch);
        $activeBranch = (string)$this->active_branch;

        // Push hits a non-active branch: notification only.
        if ($branch !== $activeBranch) {
            http_response_code(200);
            $log->save('sitesync', "[webhook] Push to {$repoFullName}:{$branch} – not the active branch ({$activeBranch})");
            echo json_encode([
                'ok' => true,
                'message' => "Branch {$branch} is not the active branch ({$activeBranch}); no deploy triggered",
            ]);
            return;
        }

        if (empty($this->auto_deploy_on_push)) {
            http_response_code(200);
            $log->save('sitesync', "[webhook] Push to active branch {$branch} – auto-deploy disabled");
            echo json_encode(['ok' => true, 'message' => 'Auto-deploy is disabled; manual switch required']);
            return;
        }

        // Rate-limit: max 1 deploy / 30s per branch (push storms).
        if (!$this->acquireWebhookRateLimit($branch)) {
            http_response_code(429);
            $log->save('sitesync', "[webhook] Rate-limited push to {$branch} (within 30s of previous deploy)");
            echo json_encode(['ok' => true, 'message' => 'Rate-limited (30s window)']);
            return;
        }

        try {
            $deployer = new SiteSyncDeploy($this, $this->getGitHub());

            // Pre-flight: refuse the deploy if it would overwrite tracked
            // files that have local modifications (someone edited the file
            // directly on the server and never pushed the change back).
            // Persist the held-back state so the next admin page render
            // surfaces it; manual switch / sync-now clears it again.
            $preview = $deployer->previewDeploy($branch);
            if (!empty($preview['conflicts'])) {
                $this->recordHeldBackWebhook($branch, $preview);
                http_response_code(409);
                $log->save('sitesync', sprintf(
                    '[webhook] Held back %s @ %s: %d tracked file(s) modified locally',
                    $branch, $preview['short_sha'], $preview['conflict_count']
                ));
                echo json_encode([
                    'ok' => false,
                    'error' => 'local_conflicts',
                    'message' => sprintf('Auto-deploy held back: %d tracked file(s) have local modifications.', $preview['conflict_count']),
                    'conflicts' => $preview['conflicts'],
                    'commit' => $preview['short_sha'],
                ]);
                return;
            }

            $result = $deployer->deploy($branch, 'webhook');

            // Successful webhook delivery also resolves any prior hold-back
            // banner: the operator must have pushed their local change (or
            // accepted losing it) for this commit to be conflict-free now.
            $this->clearHeldBackWebhook();

            // First successful webhook delivery flips the bolt badge on.
            if (empty($this->webhook_active)) {
                $this->wire('modules')->saveConfig($this, 'webhook_active', 1);
            }

            http_response_code(200);
            echo json_encode([
                'ok' => true,
                'branch' => $branch,
                'sha' => $result['sha'] ?? null,
                'updated' => $result['updated'] ?? 0,
                'deleted' => $result['deleted'] ?? 0,
                'status' => $result['status'] ?? 'ok',
            ]);
        } catch (\Throwable $e) {
            http_response_code(500);
            $log->save('sitesync', "[webhook] Deploy FAILED for {$branch}: " . $e->getMessage());
            echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Persist the fact that a webhook delivery was held back because of
     * local modifications, so the admin page can surface a prominent
     * warning until somebody acts on it (manual switch / sync-now).
     */
    protected function recordHeldBackWebhook(string $branch, array $preview): void {
        $modules = $this->wire('modules');
        $current = $modules->getConfig($this);
        $modules->saveConfig($this, array_merge($current, [
            'webhook_held_back' => json_encode([
                'timestamp' => date('c'),
                'branch'    => $branch,
                'sha'       => $preview['sha'],
                'short_sha' => $preview['short_sha'],
                'conflicts' => $preview['conflicts'],
            ]),
        ]));
    }

    /**
     * Clear the held-back marker. Called after a successful manual deploy
     * — at that point either the user pushed the local change first or
     * decided to drop it; either way the previous warning is stale.
     */
    protected function clearHeldBackWebhook(): void {
        if ((string)$this->webhook_held_back === '') return;
        $modules = $this->wire('modules');
        $current = $modules->getConfig($this);
        $modules->saveConfig($this, array_merge($current, ['webhook_held_back' => '']));
    }

    /**
     * Per-branch 30-second rate limit. Touches a marker file in the SiteSync
     * cache dir; returns false if the previous touch was less than 30s ago.
     * The lock-file inside SiteSyncDeploy still protects against true
     * concurrency; this guard only suppresses redundant rapid-fire pushes.
     */
    protected function acquireWebhookRateLimit(string $branch): bool {
        $cacheDir = $this->wire('config')->paths->assets . 'cache/SiteSync/';
        if (!is_dir($cacheDir)) {
            $this->wire('files')->mkdir($cacheDir, true);
        }
        $marker = $cacheDir . '.webhook-' . md5($branch);
        if (is_file($marker) && (time() - filemtime($marker)) < 30) {
            return false;
        }
        @touch($marker);
        return true;
    }

    // =========================================================================
    // Admin: main page (Status + Branches + Switch history)
    // =========================================================================

    public function ___execute(): string {
        $modules = $this->wire('modules');

        // Token warning – considers the optional GitSync-token fallback.
        $token = $this->resolveGitHubToken();
        if ($token === '') {
            $this->warning(
                $this->_('No GitHub token configured.') . ' ' .
                $this->_('Only public repositories will work, with a limit of 60 API requests per hour.') . ' ' .
                sprintf('<a href="%s">%s</a>',
                    $modules->getModuleEditUrl($this),
                    $this->_('Configure token')
                ),
                Notice::allowMarkup
            );
        } elseif (empty($this->github_token) && $this->use_gitsync_token) {
            $this->message(
                $this->_('Using GitHub token from GitSync module (fallback).')
            );
        }

        // Repo URL not configured?
        $parsed = $this->parseRepoUrl((string)$this->repo_url);
        if (!$parsed) {
            $this->warning(
                $this->_('No repository configured.') . ' ' .
                sprintf('<a href="%s">%s</a>',
                    $modules->getModuleEditUrl($this),
                    $this->_('Configure repository URL')
                ),
                Notice::allowMarkup
            );
            return $this->renderHeaderActions();
        }

        // Site dir writable?
        if (!$this->isSiteWritable()) {
            $siteDir = $this->wire('config')->paths->site;
            $this->error(sprintf(
                $this->_('SiteSync cannot write to /site/ (owner: %1$s, permissions: %2$s, PHP user: %3$s). Set permissions to 770 on the directories you want to sync.'),
                $this->getFileOwner($siteDir),
                substr(sprintf('%o', fileperms($siteDir)), -4),
                $this->getSystemUser()
            ));
        }

        $out  = $this->renderHeldBackBanner();
        $out .= $this->renderRefreshErrorBanner();
        $out .= $this->renderBranchesTable($parsed);
        $out .= $this->renderHeaderActions($parsed);
        $out .= $this->renderSwitchHistory($parsed);
        $out .= $this->renderRateLimit();

        return $out;
    }

    /**
     * Render a prominent warning at the very top of the main page when a
     * webhook delivery was held back because of local conflicts. The
     * banner shows when, which commit, and the affected files; it stays
     * visible until the operator runs a manual sync that succeeds, at
     * which point ___executeSwitch clears webhook_held_back.
     */
    protected function renderHeldBackBanner(): string {
        $raw = (string)$this->webhook_held_back;
        if ($raw === '') return '';
        $entry = json_decode($raw, true);
        if (!is_array($entry) || empty($entry['conflicts'])) return '';

        $sanitizer = $this->wire('sanitizer');
        $count = count($entry['conflicts']);
        $branch = isset($entry['branch']) ? $sanitizer->entities($entry['branch']) : '';
        $sha    = isset($entry['short_sha'])
            ? $entry['short_sha']
            : substr((string)($entry['sha'] ?? ''), 0, 7);
        $when   = !empty($entry['timestamp']) ? wireRelativeTimeStr($entry['timestamp']) : $this->_('recently');

        $out  = '<div class="uk-alert uk-alert-danger" style="margin:1em 0">';
        $out .= '<strong><i class="fa fa-exclamation-circle"></i> '
              . sprintf($this->_('Webhook auto-deploy was held back %s.'), $sanitizer->entities($when))
              . '</strong> ';
        $out .= sprintf(
            $this->_('Commit %s on branch %s would overwrite %d locally-modified tracked file(s).'),
            '<code>' . $sanitizer->entities($sha) . '</code>',
            '<code>' . $branch . '</code>',
            $count
        );
        $out .= '<br>' . $this->_('Push your local changes to the branch (or accept losing them), then click Sync now to apply the new commit. The next successful sync clears this notice.');
        $out .= '<details style="margin-top:.5em"><summary style="cursor:pointer">' . $this->_('Show affected files') . '</summary>';
        $out .= '<div style="max-height:18em;overflow:auto;font-size:11px;background:#fafafa;padding:.5em;font-family:monospace;margin-top:.5em">'
              . $this->renderCompactedPaths($entry['conflicts'])
              . '</div></details>';
        $out .= '</div>';
        return $out;
    }

    /**
     * Banner shown when the most recent deploy's modules->refresh() call
     * threw — the files are on disk but downstream cache-refresh hooks
     * (notably RockMigrations' triggerMigrations) may have aborted
     * mid-iteration. Cleared automatically by the next clean refresh.
     */
    protected function renderRefreshErrorBanner(): string {
        $raw = (string)$this->last_refresh_error;
        if ($raw === '') return '';
        $entry = json_decode($raw, true);
        if (!is_array($entry) || empty($entry['message'])) return '';

        $sanitizer = $this->wire('sanitizer');
        $branch    = isset($entry['branch'])    ? $sanitizer->entities($entry['branch'])    : '';
        $sha       = isset($entry['short_sha']) ? $sanitizer->entities($entry['short_sha']) : '';
        $when      = !empty($entry['timestamp']) ? wireRelativeTimeStr($entry['timestamp']) : $this->_('recently');
        $class     = isset($entry['class'])     ? $sanitizer->entities($entry['class'])     : 'Throwable';
        $message   = isset($entry['message'])   ? $sanitizer->entities($entry['message'])   : '';
        $file      = isset($entry['file'])      ? $sanitizer->entities($entry['file'])      : '';
        $line      = isset($entry['line'])      ? (int)$entry['line']                       : 0;

        $out  = '<div class="uk-alert uk-alert-warning" style="margin:1em 0">';
        $out .= '<strong><i class="fa fa-exclamation-triangle"></i> '
              . sprintf($this->_('Deploy succeeded %s, but Modules::refresh threw.'), $sanitizer->entities($when))
              . '</strong> ';
        $out .= sprintf(
            $this->_('Files for commit %s on branch %s are on disk, but cache-refresh hooks (e.g. RockMigrations migrations) may not have finished.'),
            '<code>' . $sha . '</code>',
            '<code>' . $branch . '</code>'
        );
        $out .= '<br>' . $this->_('Resolve the underlying issue, then run Modules → Refresh manually. The banner clears on the next clean refresh.');
        $out .= '<details style="margin-top:.5em"><summary style="cursor:pointer">' . $this->_('Show error') . '</summary>';
        $out .= '<div style="margin-top:.5em;font-family:monospace;font-size:11px;background:#fafafa;padding:.5em">'
              . '<strong>' . $class . ':</strong> ' . $message
              . ($file !== '' ? '<br><span class="uk-text-muted">' . $file . ':' . $line . '</span>' : '')
              . '</div>';
        $out .= '<div class="uk-text-small uk-text-muted" style="margin-top:.5em">'
              . $this->_('Full stack trace in Setup → Logs → sitesync.')
              . '</div>';
        $out .= '</details>';
        $out .= '</div>';
        return $out;
    }

    /**
     * Single header bar above the branches table: repository link on the
     * left (the only repo-level fact that isn't visible elsewhere on the
     * page; active branch, last commit, and last deploy are all in the
     * branches table or the recent-deploys table below), and the action
     * group on the right (Settings + Webhook Credentials modal trigger).
     *
     * Called both from the main page (with a $parsed repo array) and from
     * the "no repo configured" early-return path (with $parsed = null); in
     * the latter case the left side is empty and only the actions show.
     */
    protected function renderHeaderActions(?array $parsed = null): string {
        $modules   = $this->wire('modules');
        $sanitizer = $this->wire('sanitizer');
        $configUrl = $modules->getModuleEditUrl($this);

        $webhookUrl = rtrim($this->wire('config')->urls->httpRoot, '/') . '/sitesync-webhook/';

        $modalContent = '';
        if (empty($this->webhook_secret)) {
            $modalContent .= '<div class="uk-alert uk-alert-warning">'
                . '<i class="fa fa-exclamation-triangle"></i> '
                . sprintf(
                    $this->_('No webhook secret configured. %sSet one in the module settings%s first.'),
                    "<a href='{$configUrl}'>", '</a>'
                )
                . '</div>';
        }

        $modalContent .= '<div class="uk-margin">';
        $modalContent .= '<label class="uk-form-label">' . $this->_('Payload URL') . '</label>';
        $modalContent .= '<input type="text" class="uk-input uk-form-width-1-1" readonly value="' . $sanitizer->entities($webhookUrl) . '" onclick="this.select()" style="font-family:monospace">';
        $modalContent .= '</div>';

        if (!empty($this->webhook_secret)) {
            $modalContent .= '<div class="uk-margin">';
            $modalContent .= '<label class="uk-form-label">' . $this->_('Secret') . '</label>';
            $modalContent .= '<input type="text" class="uk-input uk-form-width-1-1" readonly value="' . $sanitizer->entities($this->webhook_secret) . '" onclick="this.select()" style="font-family:monospace">';
            $modalContent .= '</div>';
        }

        $modalContent .= '<div class="uk-margin uk-text-small uk-text-muted">';
        $modalContent .= $this->_('Repository → Settings → Webhooks → Add webhook') . '<br>';
        $modalContent .= $this->_('Content type: application/json — Events: Just the push event');
        $modalContent .= '</div>';

        // Left: repo link (when known) so the operator can confirm at a
        // glance which GitHub repo this installation tracks. Right: action
        // group. space-between handles the layout when only one side is
        // populated (the empty <span/> keeps the actions right-aligned in
        // the no-repo case).
        $repoLink = '';
        if ($parsed !== null) {
            $owner = $sanitizer->entities($parsed['owner']);
            $repo  = $sanitizer->entities($parsed['repo']);
            $repoUrl = "https://github.com/{$owner}/{$repo}";
            $repoLink = sprintf(
                '<a href="%s" target="_blank"><i class="fa fa-github"></i> %s/%s</a>',
                $repoUrl, $owner, $repo
            );
        }

        $out  = '<div style="display:flex;align-items:center;justify-content:space-between;gap:1.5em;margin:1em 0;flex-wrap:wrap">';
        $out .= '<span>' . $repoLink . '</span>';
        $out .= '<span style="display:inline-flex;gap:1.5em">';
        $out .= sprintf('<a href="%s"><i class="fa fa-cog"></i> %s</a>', $configUrl, $this->_('Settings'));
        $out .= '<a href="#sitesync-webhook-modal" uk-toggle><i class="fa fa-bolt"></i> ' . $this->_('Webhook Credentials') . '</a>';
        $out .= '</span>';
        $out .= '</div>';

        $out .= '<div id="sitesync-webhook-modal" uk-modal>';
        $out .= '<div class="uk-modal-dialog uk-modal-body">';
        $out .= '<h2 class="uk-modal-title">' . $this->_('Webhook Credentials') . '</h2>';
        $out .= $modalContent;
        $out .= '<p class="uk-text-right"><button class="uk-button uk-button-default uk-modal-close" type="button">' . $this->_('Close') . '</button></p>';
        $out .= '</div></div>';

        return $out;
    }

    /**
     * Branches table – mirrors GitSync's layout, but the row action is "Switch"
     */
    protected function renderBranchesTable(array $parsed): string {
        $modules = $this->wire('modules');
        $sanitizer = $this->wire('sanitizer');

        try {
            $branches = $this->getGitHub()->listBranches($parsed['owner'], $parsed['repo'], true);
        } catch (SiteSyncException $e) {
            $this->error($e->getMessage());
            return '<p>' . $this->_('Could not load branches from GitHub.') . '</p>';
        }

        $csrfName = $this->wire('session')->CSRF->getTokenName();
        $csrfValue = $this->wire('session')->CSRF->getTokenValue();
        $protectedBranches = $this->getProtectedBranches();

        /** @var MarkupAdminDataTable $table */
        $table = $modules->get('MarkupAdminDataTable');
        $table->setEncodeEntities(false);
        $table->headerRow([
            $this->_('Branch'),
            $this->_('Last Commit'),
            $this->_('Date'),
            $this->_('Status'),
            $this->_('Action'),
        ]);

        foreach ($branches as $branch) {
            $isCurrent  = ($branch['name'] === $this->active_branch);
            $shortSha   = substr($branch['sha'], 0, 7);
            $hasUpdates = $isCurrent && $branch['sha'] !== $this->last_commit_sha;

            // Status badge. Webhook indicator is part of the status (the
            // bolt icon shows the auto-deploy channel is wired up); it is
            // no longer duplicated in the action column.
            $bolt = !empty($this->webhook_active) && $isCurrent
                ? ' <i class="fa fa-bolt" title="' . $this->_('webhook auto-deploy active') . '"></i>'
                : '';
            if ($isCurrent && !$hasUpdates) {
                $status = '<span class="pw-badge" style="background:#4CAF50;color:#fff;padding:2px 8px">' . $this->_('active') . $bolt . '</span>';
            } elseif ($isCurrent) {
                $status = '<span class="pw-badge" style="background:#FF9800;color:#fff;padding:2px 8px">' . $this->_('updates available') . $bolt . '</span>';
            } else {
                $status = '<span class="pw-badge" style="background:#FF9800;color:#fff;padding:2px 8px">' . $this->_('not deployed') . '</span>';
            }

            $dateStr = !empty($branch['date'])
                ? wireDate('Y-m-d H:i', strtotime($branch['date']))
                : '';

            // Action precedence:
            //  1. Pending updates on the active branch -> "Sync now" (works
            //     with or without webhook, useful if the webhook has been
            //     missed, throttled by the rate-limit, or never set up).
            //  2. Active branch already up to date -> "(current)".
            //  3. Inactive branch -> "Switch".
            if ($isCurrent && $hasUpdates) {
                $previewUrl = './switch/?branch=' . urlencode($branch['name']);
                $actionBtn  = sprintf(
                    '<a href="%s"><i class="fa fa-refresh"></i> %s</a>',
                    $sanitizer->entities($previewUrl),
                    $this->_('Sync now')
                );
            } elseif ($isCurrent) {
                $actionBtn = '<span class="uk-text-muted">' . $this->_('(current)') . '</span>';
            } else {
                $previewUrl = './switch/?branch=' . urlencode($branch['name']);
                $actionBtn  = sprintf(
                    '<a href="%s"><i class="fa fa-download"></i> %s</a>',
                    $sanitizer->entities($previewUrl),
                    $this->_('Switch')
                );
            }

            // Branch label – include the commit subject below the SHA so the
            // "what is this branch about" question can be answered without a
            // round-trip to GitHub.
            $branchLabel = $sanitizer->entities($branch['name']);
            if ($isCurrent) {
                $branchLabel = "<strong>{$branchLabel}</strong> <i class='fa fa-check'></i>";
            }

            $commitUrl = "https://github.com/{$parsed['owner']}/{$parsed['repo']}/commit/{$branch['sha']}";
            $shaCell   = "<a href='{$commitUrl}' target='_blank' title='{$branch['sha']}'><code>{$shortSha}</code></a>";
            if (!empty($branch['message'])) {
                $subject = strtok($branch['message'], "\n"); // first line only
                $shaCell .= ' - <span class="uk-text-small uk-text-muted">' . $sanitizer->entities($subject) . '</span>';
            }

            $table->row([
                $branchLabel,
                $shaCell,
                $dateStr,
                $status,
                $actionBtn,
            ]);
        }

        return $table->render();
    }

    /**
     * Last 10 deploys (Switch History)
     */
    protected function renderSwitchHistory(array $parsed): string {
        $history = json_decode($this->switch_history ?: '[]', true);
        if (!is_array($history) || empty($history)) return '';

        $modules = $this->wire('modules');
        $sanitizer = $this->wire('sanitizer');

        $csrfName = $this->wire('session')->CSRF->getTokenName();
        $csrfValue = $this->wire('session')->CSRF->getTokenValue();

        // Total entries — needed to translate the displayed (reversed) index
        // back to the absolute index in the persisted history array.
        $total = count($history);
        $recent = array_reverse(array_slice($history, -10));

        /** @var MarkupAdminDataTable $table */
        $table = $modules->get('MarkupAdminDataTable');
        $table->setEncodeEntities(false);
        $table->headerRow([
            $this->_('When'),
            $this->_('Commit'),
            $this->_('Source'),
            $this->_('Snapshot'),
            $this->_('Action'),
        ]);

        $emptyMuted = '<span class="uk-text-muted">–</span>';
        $snapDir    = $this->wire('config')->paths->assets . 'cache/SiteSync/snapshots/';

        foreach ($recent as $i => $entry) {
            // Absolute index in the persisted history (rollback handler uses it)
            $absIdx = $total - 1 - $i;

            // timestamp is stored as ISO-8601 (date('c')); convert once here
            // for the human-readable hover title.
            $tsUnix = !empty($entry['timestamp']) ? strtotime($entry['timestamp']) : 0;
            $when = $tsUnix
                ? sprintf('<time datetime="%s" title="%s">%s</time>',
                    $sanitizer->entities((string)$entry['timestamp']),
                    wireDate('Y-m-d H:i', $tsUnix),
                    wireRelativeTimeStr($entry['timestamp']))
                : $emptyMuted;
            if (!empty($entry['to_sha'])) {
                $shortSha  = substr($entry['to_sha'], 0, 7);
                $commitUrl = "https://github.com/{$parsed['owner']}/{$parsed['repo']}/commit/{$entry['to_sha']}";
                $sha = "<a href='{$commitUrl}' target='_blank' title='{$entry['to_sha']}'><code>{$shortSha}</code></a>";
                if (!empty($entry['to_commit_title'])) {
                    $sha .= ' - <span class="uk-text-small uk-text-muted">' . $sanitizer->entities($entry['to_commit_title']) . '</span>';
                }
            } else {
                $sha = $emptyMuted;
            }
            $src  = $sanitizer->entities($entry['source'] ?? '');
            $snap = !empty($entry['snapshot'])
                ? '<code style="font-size:11px">' . $sanitizer->entities(basename($entry['snapshot'])) . '</code>'
                : $emptyMuted;

            $isCurrent = ($entry['to_branch'] === $this->active_branch
                && $entry['to_sha']    === $this->last_commit_sha);

            // Action precedence:
            //   1. Current row -> no rollback (already there). The (initial)
            //      entry, which has no prior deploy state, gets a snapshot
            //      restore link instead so the user can go back to what
            //      /site/ looked like before SiteSync ever touched it.
            //   2. Any other row -> rollback to THAT row's to_branch/to_sha,
            //      i.e. "bring /site/ back to the state this entry records".
            $action = $emptyMuted;
            if ($isCurrent) {
                if (empty($entry['from_branch']) && !empty($entry['snapshot']) && is_file($snapDir . $entry['snapshot'])) {
                    $confirmMsg = $this->_('Extract pre-deploy snapshot back into /site/? Existing files will be overwritten.');
                    $formId = 'sitesync-restore-' . $absIdx;
                    $action = sprintf(
                        '<form method="post" action="./restore/" style="display:none" id="%s">' .
                        '<input type="hidden" name="%s" value="%s">' .
                        '<input type="hidden" name="entry" value="%d">' .
                        '</form>' .
                        '<a href="#" onclick="if(confirm(\'%s\')){document.getElementById(\'%s\').submit()};return false">' .
                        '<i class="fa fa-history"></i> %s</a>',
                        $formId,
                        $sanitizer->entities($csrfName),
                        $sanitizer->entities($csrfValue),
                        $absIdx,
                        $sanitizer->entities($confirmMsg),
                        $formId,
                        $this->_('Restore snapshot')
                    );
                }
            } elseif (!empty($entry['to_branch']) && !empty($entry['to_sha'])) {
                $confirmMsg = sprintf(
                    $this->_('Rollback /site/ to %s (commit %s)?'),
                    $entry['to_branch'],
                    substr($entry['to_sha'], 0, 7)
                );
                $formId = 'sitesync-rollback-' . $absIdx;
                $action = sprintf(
                    '<form method="post" action="./rollback/" style="display:none" id="%s">' .
                    '<input type="hidden" name="%s" value="%s">' .
                    '<input type="hidden" name="entry" value="%d">' .
                    '</form>' .
                    '<a href="#" onclick="if(confirm(\'%s\')){document.getElementById(\'%s\').submit()};return false">' .
                    '<i class="fa fa-undo"></i> %s</a>',
                    $formId,
                    $sanitizer->entities($csrfName),
                    $sanitizer->entities($csrfValue),
                    $absIdx,
                    $sanitizer->entities($confirmMsg),
                    $formId,
                    $this->_('Rollback')
                );
            }

            $table->row([$when, $sha, $src, $snap, $action]);
        }

        return '<h3 style="margin-top:2em">' . $this->_('Recent deploys') . '</h3>' . $table->render();
    }

    protected function renderRateLimit(): string {
        $rate = $this->getGitHub()->getRateLimit();
        if ($rate['remaining'] === null) return '';
        return "<p class='uk-text-small uk-text-muted' style='margin-top:1em'>" . sprintf(
            $this->_('GitHub API: %d requests remaining (resets %s)'),
            $rate['remaining'],
            $rate['reset'] ? wireRelativeTimeStr($rate['reset']) : '-'
        ) . $this->renderLastDeploySuffix() . '</p>';
    }

    /**
     * Stash the duration of the most recent admin-initiated deploy / restore in
     * the session so the next page render can show it next to the API rate
     * limit. Skipped for webhook deploys — no UI session.
     */
    protected function recordDeployDuration(string $action, float $seconds): void {
        $this->wire('session')->set('SiteSync_lastDeploy', [
            'action' => $action,
            'duration' => $seconds,
        ]);
    }

    protected function formatDuration(float $seconds): string {
        if ($seconds < 60) return number_format($seconds, 1) . 's';
        $m = (int) floor($seconds / 60);
        $s = (int) round($seconds - $m * 60);
        return "{$m}m {$s}s";
    }

    protected function renderLastDeploySuffix(): string {
        $last = $this->wire('session')->get('SiteSync_lastDeploy');
        if (!is_array($last) || !isset($last['duration'])) return '';
        $action = (string)($last['action'] ?? 'deploy');
        return ' &middot; ' . sprintf(
            $this->_('last %s: %s'),
            $action,
            $this->formatDuration((float)$last['duration'])
        );
    }

    // =========================================================================
    // Admin: Switch action (POST only)
    // =========================================================================

    public function ___executeSwitch(): string {
        $session = $this->wire('session');
        $input   = $this->wire('input');

        $branch = $this->sanitizeBranchName(
            $input->requestMethod() === 'POST'
                ? ($input->post('branch') ?? '')
                : ($input->get('branch') ?? '')
        );

        if (empty($branch)) {
            $this->error($this->_('No branch specified.'));
            $session->redirect('../');
            return '';
        }

        $parsed = $this->parseRepoUrl((string)$this->repo_url);
        if (!$parsed) {
            $this->error($this->_('Repository URL is not configured.'));
            $session->redirect('../');
            return '';
        }

        // POST: execute deploy. GET: render preview with diff statistics.
        if ($input->requestMethod() === 'POST') {
            $session->CSRF->validate();
            // SHA pinning: the preview captured a specific commit and the
            // user agreed to deploy *that*. If a fresh push has moved the
            // branch HEAD between preview render and confirm, deploy()
            // still resolves the tree by the pinned SHA instead of the
            // new HEAD. Limited to a 40-char hex string for safety.
            $pinnedSha = (string)$input->post('preview_sha');
            if (!preg_match('/^[0-9a-f]{40}$/', $pinnedSha)) $pinnedSha = '';

            // The preview form's snapshot checkbox is the per-switch override.
            // Checked → field present with value "on", create the snapshot.
            // Unchecked → field absent, skip the snapshot for this run only.
            // Either way the operator made an explicit decision in the preview
            // form, so we pass a hard boolean down to the deploy engine and
            // bypass the module-level enable_snapshots default.
            $snapshotOverride = ((string)$input->post('snapshot_mode') === 'on');

            try {
                $deployer = new SiteSyncDeploy($this, $this->getGitHub());
                $deployer->setSnapshotOverride($snapshotOverride);
                $startedAt = microtime(true);
                $result = $deployer->deploy($branch, 'manual', $pinnedSha);
                $this->recordDeployDuration('switch', microtime(true) - $startedAt);

                // A successful manual deploy has resolved whatever the
                // webhook was holding back: either the user pushed the
                // local change, or they accepted losing it. Clear the
                // banner either way.
                $this->clearHeldBackWebhook();

                if ($result['status'] === 'up_to_date') {
                    $this->message(sprintf(
                        $this->_('"%s" is already up to date (commit %s).'),
                        $branch, $result['sha']
                    ));
                } else {
                    $this->message(sprintf(
                        $this->_('Switched /site/ to branch "%s" (commit %s) – %d file(s) updated, %d file(s) deleted.'),
                        $branch, $result['sha'], $result['updated'], $result['deleted']
                    ));
                }
            } catch (\Throwable $e) {
                $this->error($this->_('Switch failed: ') . $e->getMessage());
                $this->wire('log')->save('sitesync', "Switch FAILED for branch {$branch}: " . $e->getMessage());
            }
            $session->redirect('../');
            return '';
        }

        return $this->renderSwitchPreview($branch);
    }

    /**
     * Render a pre-flight summary for a target branch: change counts, the
     * detected repository subpath, and either a Confirm form or an inline
     * blocker if the destructive-deploy guard would refuse the operation.
     */
    protected function renderSwitchPreview(string $branch): string {
        $sanitizer = $this->wire('sanitizer');
        $session   = $this->wire('session');
        $isProtected = in_array($branch, $this->getProtectedBranches(), true);

        try {
            $deployer = new SiteSyncDeploy($this, $this->getGitHub());
            $preview  = $deployer->previewDeploy($branch);
        } catch (\Throwable $e) {
            $this->error(sprintf($this->_('Could not compute preview for "%s": %s'), $branch, $e->getMessage()));
            $session->redirect('../');
            return '';
        }

        $csrfName  = $session->CSRF->getTokenName();
        $csrfValue = $session->CSRF->getTokenValue();

        $out  = '<h2>' . sprintf($this->_('Switch to branch %s'), '<code>' . $sanitizer->entities($branch) . '</code>') . '</h2>';

        if ($isProtected) {
            $out .= '<div class="uk-alert uk-alert-warning"><i class="fa fa-shield"></i> '
                  . $this->_('This is a protected branch. Confirm the switch only after verifying the change list below.')
                  . '</div>';
        }

        // Summary block. "Files preserved" makes the tracked-sync behaviour
        // visible: local files inside the path-filter scope that SiteSync
        // has never written and that don't appear in the branch — typical
        // case is a module the operator installed by hand. The deploy
        // leaves them alone.
        $preservedCount = $preview['protected_count'];
        $preservedLabel = '<strong>' . $preservedCount . '</strong>';
        if ($preservedCount > 0) {
            $preservedLabel .= ' <span class="uk-text-small uk-text-muted">'
                . $this->_('(local files SiteSync does not own — kept untouched)')
                . '</span>';
        }

        // Local-modification conflicts: tracked files that have drifted
        // since the last deploy. Surface them in the summary with the
        // same hint colour so they read as a warning at first glance.
        $conflictCount = $preview['conflict_count'];
        $conflictLabel = '<strong>' . $conflictCount . '</strong>';
        if ($conflictCount > 0) {
            $conflictLabel = '<strong style="color:#c00">' . $conflictCount . '</strong>'
                . ' <span class="uk-text-small" style="color:#c00">'
                . $this->_('(tracked files changed locally since last deploy — will be overwritten)')
                . '</span>';
        }

        $rows = [
            $this->_('Target commit')         => '<code>' . substr($preview['sha'], 0, 7) . '</code>',
            $this->_('Repository subpath')    => $preview['subpath'] !== '' ? '<code>' . $sanitizer->entities($preview['subpath']) . '</code>' : '<span class="uk-text-muted">' . $this->_('(repository root)') . '</span>',
            $this->_('Files to update')       => '<strong>' . $preview['update_count'] . '</strong>',
            $this->_('Files to delete')       => '<strong>' . $preview['delete_count'] . '</strong>',
            $this->_('Files preserved')       => $preservedLabel,
            $this->_('Local changes at risk') => $conflictLabel,
        ];
        $out .= '<dl style="display:grid;grid-template-columns:max-content 1fr;column-gap:2em;row-gap:.4em;margin:1em 0;padding:1em 1.25em;background:#f5f5f5;border-radius:3px">';
        foreach ($rows as $label => $value) {
            $out .= '<dt style="font-weight:600;color:#555">' . $label . '</dt><dd style="margin:0">' . $value . '</dd>';
        }
        $out .= '</dl>';

        // Inline warning panel with the actual paths so the user can react
        // before clicking Confirm.
        if ($conflictCount > 0) {
            $out .= '<div class="uk-alert uk-alert-warning" style="margin:1em 0">';
            $out .= '<strong><i class="fa fa-exclamation-triangle"></i> '
                  . sprintf($this->_('%d tracked file(s) have local modifications.'), $conflictCount)
                  . '</strong> '
                  . $this->_('The deploy will overwrite the local versions with the branch state. '
                           . 'If you want to keep these changes, push them to the branch first, then re-run the switch.');
            $out .= '<details style="margin-top:.5em"><summary style="cursor:pointer">'
                  . $this->_('Show affected files') . '</summary>';
            $out .= '<div style="max-height:18em;overflow:auto;font-size:11px;background:#fafafa;padding:.5em;font-family:monospace;margin-top:.5em">'
                  . $this->renderCompactedPaths($preview['conflicts'])
                  . '</div></details>';
            $out .= '</div>';
        }

        // Blocked? Render explanation, no Confirm button.
        if ($preview['blocked'] !== null) {
            $out .= '<div class="uk-alert uk-alert-danger"><strong>' . $this->_('Switch refused:') . '</strong> '
                  . $sanitizer->entities($preview['blocked'])
                  . '<br>' . $this->_('Adjust path_allowlist / path_denylist or correct the repository URL, then try again.')
                  . '</div>';
            $out .= '<p><a class="ui-button" href="../"><i class="fa fa-angle-left"></i> ' . $this->_('Back') . '</a></p>';
            return $out;
        }

        // Up-to-date short-circuit
        if ($preview['up_to_date']) {
            $out .= '<div class="uk-alert"><i class="fa fa-check"></i> '
                  . sprintf($this->_('Branch %s is already deployed at the same commit; running the switch will simply re-record the active state.'), '<code>' . $sanitizer->entities($branch) . '</code>')
                  . '</div>';
        }

        // Optional change lists (collapsed) + snapshot override on the same
        // horizontal line. Three columns: what changes, what disappears, what
        // stays — so the user can audit each category before confirming.
        // Paths under modules/<Foo>/ are collapsed into a single <details>
        // row per module so a manually installed module that contributes
        // hundreds of preserved files doesn't drown the view
        // (renderCompactedPaths handles that). The snapshot checkbox sits
        // to the right of "Show file list" so it never gets lost between
        // the summary block and the Confirm button — and submits via the
        // HTML5 form="sitesync-switch-form" attribute since the checkbox
        // visually lives outside the form element below.
        $hasFileList = !empty($preview['updates']) || !empty($preview['deletes']) || !empty($preview['protected']);
        $showOverride = $preview['blocked'] === null;

        if ($hasFileList || $showOverride) {
            $out .= '<div style="display:flex;justify-content:space-between;align-items:flex-start;gap:2em;margin:1em 0;flex-wrap:wrap">';

            if ($hasFileList) {
                $listStyle = 'max-height:24em;overflow:auto;font-size:11px;background:#fafafa;padding:.5em;font-family:monospace';
                $out .= '<details style="flex:1 1 auto;min-width:0"><summary style="cursor:pointer">' . $this->_('Show file list') . '</summary>';
                $out .= '<div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:1.5em;margin-top:1em">';
                $out .= '<div><strong>' . $this->_('Updated') . ' (' . $preview['update_count'] . ')</strong>';
                $out .= '<div style="' . $listStyle . '">' . $this->renderCompactedPaths($preview['updates']) . '</div></div>';
                $out .= '<div><strong>' . $this->_('Deleted') . ' (' . $preview['delete_count'] . ')</strong>';
                $out .= '<div style="' . $listStyle . '">' . $this->renderCompactedPaths($preview['deletes']) . '</div></div>';
                $out .= '<div><strong>' . $this->_('Preserved') . ' (' . $preview['protected_count'] . ')</strong>';
                $out .= '<div style="' . $listStyle . '">' . $this->renderCompactedPaths($preview['protected']) . '</div></div>';
                $out .= '</div></details>';
            } else {
                $out .= '<span></span>';
            }

            if ($showOverride) {
                $defaultSnapshot = !empty($this->enable_snapshots);
                $defaultNote = $defaultSnapshot
                    ? $this->_('Module default: on – uncheck to skip the tar.gz for this switch only.')
                    : $this->_('Module default: off – check to create a tar.gz for this switch only.');
                $out .= '<label style="display:inline-flex;align-items:center;gap:.5em;flex-shrink:0" title="' . $sanitizer->entities($defaultNote) . '">';
                $out .= sprintf(
                    '<input type="checkbox" name="snapshot_mode" value="on" form="sitesync-switch-form"%s>',
                    $defaultSnapshot ? ' checked' : ''
                );
                $out .= $this->_('Create snapshot before switch');
                $out .= '</label>';
            }

            $out .= '</div>';
        }

        // Confirm form. The snapshot checkbox is rendered inside the summary
        // table above and submits here via its form="sitesync-switch-form"
        // attribute, so the table layout stays clean.
        $out .= '<form id="sitesync-switch-form" method="post" action="./" style="margin-top:1em">';
        $out .= sprintf('<input type="hidden" name="%s" value="%s">', $sanitizer->entities($csrfName), $sanitizer->entities($csrfValue));
        $out .= sprintf('<input type="hidden" name="branch" value="%s">', $sanitizer->entities($branch));
        $out .= sprintf('<input type="hidden" name="preview_sha" value="%s">', $sanitizer->entities($preview['sha']));
        $out .= '<button type="submit" class="ui-button ui-priority-primary"><i class="fa fa-download"></i> ' . $this->_('Confirm switch') . '</button> ';
        $out .= '<a class="ui-button" href="../"><i class="fa fa-times"></i> ' . $this->_('Cancel') . '</a>';
        $out .= '</form>';

        return $out;
    }

    // =========================================================================
    // Admin: Rollback action (POST only)
    // =========================================================================

    public function ___executeRollback(): string {
        $session = $this->wire('session');

        if ($this->wire('input')->requestMethod() !== 'POST') {
            $session->redirect('../');
            return '';
        }

        $session->CSRF->validate();

        $entryIdx = (int)$this->wire('input')->post('entry');
        $history = json_decode($this->switch_history ?: '[]', true);

        if (!is_array($history) || !isset($history[$entryIdx])) {
            $this->error($this->_('Rollback target not found in history.'));
            $session->redirect('../');
            return '';
        }

        $entry        = $history[$entryIdx];
        $targetBranch = $entry['to_branch'] ?? '';
        $targetSha    = $entry['to_sha'] ?? '';

        if (empty($targetBranch) || empty($targetSha)) {
            $this->error($this->_('Selected history entry does not record a deploy target.'));
            $session->redirect('../');
            return '';
        }

        try {
            $deployer = new SiteSyncDeploy($this, $this->getGitHub());
            $startedAt = microtime(true);
            $result = $deployer->deploy($targetBranch, 'rollback', $targetSha);
            $this->recordDeployDuration('rollback', microtime(true) - $startedAt);

            $this->message(sprintf(
                $this->_('Rolled back to "%s" @ %s – %d file(s) updated, %d file(s) deleted.'),
                $targetBranch, $result['sha'], $result['updated'], $result['deleted']
            ));
        } catch (\Throwable $e) {
            $this->error($this->_('Rollback failed: ') . $e->getMessage());
            $this->wire('log')->save('sitesync', "Rollback FAILED to {$targetBranch}@{$targetSha}: " . $e->getMessage());
        }

        $session->redirect('../');
        return '';
    }

    // =========================================================================
    // Admin: Restore from snapshot (POST only)
    // =========================================================================

    public function ___executeRestore(): string {
        $session = $this->wire('session');

        if ($this->wire('input')->requestMethod() !== 'POST') {
            $session->redirect('../');
            return '';
        }

        $session->CSRF->validate();

        $entryIdx = (int)$this->wire('input')->post('entry');
        $history  = json_decode($this->switch_history ?: '[]', true);

        if (!is_array($history) || !isset($history[$entryIdx])) {
            $this->error($this->_('Snapshot entry not found in history.'));
            $session->redirect('../');
            return '';
        }

        $entry        = $history[$entryIdx];
        $snapshotName = $entry['snapshot'] ?? '';

        // History stores the basename only; reconstruct the absolute path
        // against the SiteSync snapshots cache directory before handing it
        // to the deploy engine.
        $snapDir      = $this->wire('config')->paths->assets . 'cache/SiteSync/snapshots/';
        $snapshotPath = $snapshotName !== '' ? $snapDir . basename($snapshotName) : '';

        if ($snapshotPath === '' || !is_file($snapshotPath)) {
            $this->error($this->_('Snapshot file is no longer available on disk.'));
            $session->redirect('../');
            return '';
        }

        try {
            $deployer = new SiteSyncDeploy($this, $this->getGitHub());
            $startedAt = microtime(true);
            $result   = $deployer->restoreSnapshot($snapshotPath);
            $this->recordDeployDuration('restore', microtime(true) - $startedAt);

            $this->message(sprintf(
                $this->_('Restored %d file(s) from snapshot %s.'),
                $result['restored'], $result['snapshot']
            ));
        } catch (\Throwable $e) {
            $this->error($this->_('Snapshot restore failed: ') . $e->getMessage());
            $this->wire('log')->save('sitesync', 'Snapshot restore FAILED: ' . $e->getMessage());
        }

        $session->redirect('../');
        return '';
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * Render a list of /site/-relative paths as a recursively collapsible
     * directory tree. Each level shows only the basename of the entries
     * at that depth — sub-directories as a "<name> (N files)" summary
     * inside a <details>, direct files as plain rows. Hierarchy is
     * conveyed by indentation (1.5em per level) instead of repeating
     * the full path in every line.
     *
     * Example (preserved column with two preserved modules):
     *
     *   ▶ modules (953 files)
     *       ▶ GitSync (4 files)
     *       ▶ StripePaymentLinks (949 files)
     *           README.md
     *           StripePaymentLinks.module.php
     *           StripePaymentLinksConfig.php
     *           ▶ includes (5 files)
     *           …
     *
     * Native browser <details> handles the expand/collapse with no JS.
     * The full path information is reconstructable from the nesting if
     * a user needs it for copy-paste; ctrl-F still matches against the
     * rendered names because the entire tree is in the DOM.
     *
     * Returns "–" for an empty list. Output is HTML-escaped.
     */
    protected function renderCompactedPaths(array $paths, string $prefix = ''): string {
        if (empty($paths)) return '–';
        $sanitizer = $this->wire('sanitizer');

        $prefixLen = strlen($prefix);
        $files = [];   // basenames of direct files at this level
        $subdirs = []; // sub-name => list of full paths under it
        foreach ($paths as $p) {
            $rel = $prefixLen === 0 ? $p : substr($p, $prefixLen);
            $slashPos = strpos($rel, '/');
            if ($slashPos === false) {
                $files[] = $rel;
            } else {
                $sub = substr($rel, 0, $slashPos);
                $subdirs[$sub][] = $p;
            }
        }
        sort($files);
        ksort($subdirs);

        $out = '';
        if (!empty($files)) {
            $out .= '<pre style="margin:0;background:transparent;font-size:inherit">'
                  . $sanitizer->entities(implode("\n", $files))
                  . '</pre>';
        }
        foreach ($subdirs as $subname => $subpaths) {
            $count = count($subpaths);
            $label = sprintf('%s (%d %s)', $subname, $count, $count === 1 ? 'file' : 'files');
            $out .= '<details style="margin:.25em 0">'
                  . '<summary style="cursor:pointer">' . $sanitizer->entities($label) . '</summary>'
                  . '<div style="margin-left:1.5em">'
                  . $this->renderCompactedPaths($subpaths, $prefix . $subname . '/')
                  . '</div></details>';
        }
        return $out;
    }

    protected function getProtectedBranches(): array {
        $raw = (string)$this->protected_branches;
        $list = preg_split('/\r\n|\r|\n/', $raw);
        $out = [];
        foreach ($list as $line) {
            $line = trim($line);
            if ($line !== '') $out[] = $line;
        }
        return $out;
    }

    protected function isSiteWritable(): bool {
        $siteDir = $this->wire('config')->paths->site;
        $testFile = $siteDir . '.sitesync_perm_test_' . mt_rand();
        $canWrite = @file_put_contents($testFile, 'test');
        if ($canWrite !== false) {
            @unlink($testFile);
            return true;
        }
        return false;
    }

    protected function getSystemUser(): string {
        if (function_exists('posix_geteuid') && function_exists('posix_getpwuid')) {
            $info = @posix_getpwuid(posix_geteuid());
            if ($info && !empty($info['name'])) return $info['name'];
        }
        $scriptOwner = get_current_user();
        if ($scriptOwner) return $scriptOwner;
        $whoami = @exec('whoami 2>/dev/null');
        if ($whoami) return trim($whoami);
        return (string)(function_exists('posix_geteuid') ? posix_geteuid() : getmyuid());
    }

    protected function getFileOwner(string $path): string {
        if (!file_exists($path)) return '?';
        $uid = fileowner($path);
        if ($uid === false) return '?';
        if (function_exists('posix_getpwuid')) {
            $info = @posix_getpwuid($uid);
            if ($info && !empty($info['name'])) return $info['name'];
        }
        return (string)$uid;
    }

    // =========================================================================
    // Install / uninstall
    // =========================================================================

    public function ___install() {
        parent::___install();

        // Generate webhook secret on install
        if (empty($this->webhook_secret)) {
            $this->wire('modules')->saveConfig($this, 'webhook_secret', bin2hex(random_bytes(32)));
        }

        if (!$this->isSiteWritable()) {
            $siteDir = $this->wire('config')->paths->site;
            $this->warning(sprintf(
                $this->_('SiteSync needs write access to /site/. Currently: owner="%1$s", permissions=%2$s, PHP user="%3$s". Please set permissions to 770 on the directories you want to sync (typically templates/, modules/, classes/).'),
                $this->getFileOwner($siteDir),
                substr(sprintf('%o', fileperms($siteDir)), -4),
                $this->getSystemUser()
            ), Notice::allowMarkup);
        }

        $this->scaffoldContentSeedDir();
        $this->scaffoldRockMigrationsDir();
        $this->scaffoldAgentDocs();
    }

    /**
     * Best-effort scaffold of the editorial-content seed convention used
     * downstream of the deploy: a `site/content/` directory plus a thin
     * dispatcher at `site/migrate.php` that requires every PHP file under
     * `site/content/`. The dispatcher is pure PW API — no module name is
     * referenced — but the path `site/migrate.php` is what migration
     * engines such as RockMigrations watch by default, so a site that has
     * one of those installed picks the seeds up automatically; a site
     * without one just has an unused starter file.
     *
     * Both writes are skipped if the target already exists, so this is
     * safe to call from ___install() repeatedly without overwriting an
     * operator's pre-existing migrate.php or content/ directory.
     */
    protected function scaffoldContentSeedDir(): void {
        $sitePath  = $this->wire('config')->paths->site;
        $files     = $this->wire('files');
        $contents  = $sitePath . 'content/';
        $dispatch  = $sitePath . 'migrate.php';

        if (!is_dir($contents)) {
            if (@$files->mkdir($contents, true)) {
                @$files->filePutContents($contents . '.gitkeep', '');
                $this->message(sprintf($this->_('Created %s for editorial content seeds.'), 'site/content/'));
            }
        }

        if (!is_file($dispatch)) {
            $body = "<?php namespace ProcessWire;\n"
                  . "\n"
                  . "// Dispatcher for editorial-content seeds.\n"
                  . "// Each seed file in /site/content/ is responsible for its own\n"
                  . "// idempotency (e.g. skip-if-page-exists checks). The file lives\n"
                  . "// at /site/migrate.php because that path is watched by typical\n"
                  . "// PW migration engines after the schema-migration phase runs,\n"
                  . "// so fields and templates are guaranteed in place by the time\n"
                  . "// the seeds fire here. Without a migration engine installed,\n"
                  . "// this file is dormant — nothing invokes it.\n"
                  . "//\n"
                  . "// Auto-created by SiteSync on install. Safe to edit or delete.\n"
                  . "\n"
                  . "foreach (glob(__DIR__ . '/content/*.php') as \$seed) {\n"
                  . "    require_once \$seed;\n"
                  . "}\n";
            if (@$files->filePutContents($dispatch, $body)) {
                $this->message(sprintf($this->_('Created %s as the content-seed dispatcher.'), 'site/migrate.php'));
            }
        }
    }

    /**
     * Best-effort scaffold of the RockMigrations schema-as-config layout.
     * RockMigrations itself reads from these paths but does not create them
     * (verified against the upstream module source), so the operator would
     * otherwise need to mkdir them by hand before saving the first field
     * or template config file. The empty .gitkeep files commit the
     * structure to the deployment repo so a coding agent picking up the
     * site repository sees where each kind of config file is expected.
     *
     * Idempotent: skips any directory that already exists; skips
     * .gitkeep creation if the file exists or the parent already contains
     * other files.
     */
    protected function scaffoldRockMigrationsDir(): void {
        $sitePath = $this->wire('config')->paths->site;
        $files    = $this->wire('files');
        $rmRoot   = $sitePath . 'RockMigrations/';
        $subdirs  = ['fields', 'templates', 'roles', 'permissions'];

        $created = false;
        foreach ($subdirs as $sub) {
            $dir = $rmRoot . $sub . '/';
            if (is_dir($dir)) continue;
            if (@$files->mkdir($dir, true)) {
                @$files->filePutContents($dir . '.gitkeep', '');
                $created = true;
            }
        }
        if ($created) {
            $this->message(sprintf(
                $this->_('Created %s with empty fields/, templates/, roles/, permissions/ subdirectories for RockMigrations config files.'),
                'site/RockMigrations/'
            ));
        }
    }

    /**
     * Best-effort scaffold of agent instruction files at the PW installation
     * root. Copies `agent-templates/AGENTS.md` and `agent-templates/CLAUDE.md`
     * (shipped with this module) to `<root>/AGENTS.md` and `<root>/CLAUDE.md`
     * so coding agents picking up the consuming site's repository find them
     * automatically. Both writes are skipped if the target already exists, so
     * an operator's hand-written instructions (or an earlier scaffold the
     * operator has since customised) are never overwritten.
     */
    protected function scaffoldAgentDocs(): void {
        $rootPath = $this->wire('config')->paths->root;
        $sources  = [
            __DIR__ . '/agent-templates/AGENTS.md' => $rootPath . 'AGENTS.md',
            __DIR__ . '/agent-templates/CLAUDE.md' => $rootPath . 'CLAUDE.md',
        ];

        foreach ($sources as $source => $target) {
            if (!is_file($source) || is_file($target)) continue;
            if (@copy($source, $target)) {
                $this->message(sprintf(
                    $this->_('Created %s with agent instructions for this site (template from SiteSync).'),
                    basename($target)
                ));
            }
        }
    }

    public function ___uninstall() {
        $cacheDir = $this->wire('config')->paths->assets . 'cache/SiteSync/';
        if (is_dir($cacheDir)) {
            $this->wire('files')->rmdir($cacheDir, true);
        }
        parent::___uninstall();
    }
}
