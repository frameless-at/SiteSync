<?php

namespace ProcessWire;

require_once __DIR__ . '/SiteSyncGitHub.php';
require_once __DIR__ . '/SiteSyncDeploy.php';

/**
 * SiteSync – Branch-based deployment of /site/ via GitHub.
 *
 * Maps one ProcessWire installation to one GitHub repository (1:1).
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
            'version' => '0.1.0',
            'author' => 'frameless Media',
            'href' => 'https://github.com/frameless-at/sitesync',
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
            'autoload' => true,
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
     * Hook the webhook URL on every request. The check itself is a single
     * cheap path comparison – no measurable overhead for non-webhook traffic.
     */
    public function init() {
        parent::init();
        if (!empty($this->webhook_secret)) {
            $this->checkWebhookRequest();
        }
    }

    /**
     * Match the request path against /sitesync-webhook/ and hand off to the
     * payload handler. Runs before PW page routing so we can reply with raw
     * JSON and exit cleanly.
     */
    protected function checkWebhookRequest(): void {
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
        if ($path === null) return;
        $path = rtrim($path, '/') . '/';
        $expected = rtrim($this->wire('config')->urls->root, '/') . '/sitesync-webhook/';
        if ($path !== $expected) return;

        $this->handleWebhookRequest();
        exit;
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

        // Match configured repo (1:1 mapping for SiteSync).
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
            $result = $deployer->deploy($branch, 'webhook');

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
            return $this->renderHeaderActions(false);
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

        $out = $this->renderRepoStatus($parsed);
        $out .= $this->renderHeaderActions(true);
        $out .= $this->renderBranchesTable($parsed);
        $out .= $this->renderSwitchHistory($parsed);
        $out .= $this->renderRateLimit();

        return $out;
    }

    /**
     * Render the connected-repository summary block at the top of the page.
     */
    protected function renderRepoStatus(array $parsed): string {
        $sanitizer = $this->wire('sanitizer');
        $owner = $sanitizer->entities($parsed['owner']);
        $repo  = $sanitizer->entities($parsed['repo']);
        $repoUrl = "https://github.com/{$owner}/{$repo}";

        $activeBranch = $this->active_branch ?: '<em>' . $this->_('not deployed yet') . '</em>';
        $lastSha = $this->last_commit_sha ? '<code>' . substr($this->last_commit_sha, 0, 7) . '</code>' : '–';
        $lastSynced = $this->last_synced ? wireRelativeTimeStr($this->last_synced) : $this->_('never');

        $webhookBadge = '';
        if (!empty($this->webhook_active)) {
            $webhookBadge = ' <span style="background:#1565C0;color:#fff;padding:2px 6px;border-radius:3px;font-size:11px"><i class="fa fa-bolt"></i> webhook</span>';
        }

        $modules = $this->wire('modules');

        /** @var MarkupAdminDataTable $table */
        $table = $modules->get('MarkupAdminDataTable');
        $table->setEncodeEntities(false);
        $table->headerRow([
            $this->_('Repository'),
            $this->_('Active Branch'),
            $this->_('Commit'),
            $this->_('Last Deploy'),
        ]);
        $table->row([
            "<a href='{$repoUrl}' target='_blank'><i class='fa fa-github'></i> {$owner}/{$repo}</a>",
            $sanitizer->entities($this->active_branch ?: '') . $webhookBadge,
            $lastSha,
            $sanitizer->entities($lastSynced),
        ]);

        return $table->render();
    }

    /**
     * Top action row: webhook credentials modal (the only contextual action on the main page).
     */
    protected function renderHeaderActions(bool $repoConfigured): string {
        $modules = $this->wire('modules');
        $sanitizer = $this->wire('sanitizer');

        $out = '<div style="display:flex;align-items:center;justify-content:flex-end;margin:1em 0">';

        // Webhook Credentials modal (1:1 GitSync pattern)
        $webhookUrl = rtrim($this->wire('config')->urls->httpRoot, '/') . '/sitesync-webhook/';

        $modalContent = '';
        if (empty($this->webhook_secret)) {
            $configUrl = $modules->getModuleEditUrl($this);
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

        $out .= '<a href="#sitesync-webhook-modal" uk-toggle><i class="fa fa-bolt"></i> ' . $this->_('Webhook Credentials') . '</a>';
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
     * Branches table (1:1 GitSync, but action = "Switch")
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
            $isCurrent = ($branch['name'] === $this->active_branch);
            $shortSha = substr($branch['sha'], 0, 7);

            // Status badge
            if ($isCurrent) {
                if ($branch['sha'] === $this->last_commit_sha) {
                    $status = '<span class="pw-badge" style="background:#4CAF50;color:#fff;padding:2px 8px">' . $this->_('up to date') . '</span>';
                } else {
                    $status = '<span class="pw-badge" style="background:#FF9800;color:#fff;padding:2px 8px">' . $this->_('updates available') . '</span>';
                }
            } else {
                $status = '<span class="pw-badge" style="background:#FF9800;color:#fff;padding:2px 8px">' . $this->_('not deployed') . '</span>';
            }

            // Date
            $dateStr = '';
            if (!empty($branch['date'])) {
                $dateStr = wireDate('Y.m.d H:i', strtotime($branch['date']));
            }

            // Action button: webhook badge for active branch, otherwise "Switch"
            if ($isCurrent && !empty($this->webhook_active)) {
                $actionBtn = '<span class="pw-badge" style="background:#1565C0;color:#fff;padding:2px 8px"><i class="fa fa-bolt"></i> webhook</span>';
            } elseif ($isCurrent) {
                $actionBtn = '<span class="uk-text-muted">' . $this->_('(current)') . '</span>';
            } else {
                $isProtected = in_array($branch['name'], $protectedBranches, true);
                $confirmMsg = $isProtected
                    ? sprintf($this->_('Switch to PROTECTED branch "%s"?'), $branch['name'])
                    : sprintf($this->_('Switch /site/ to branch "%s"?'), $branch['name']);

                $formId = 'sitesync-switch-' . $sanitizer->pageName($branch['name']);
                $actionBtn = sprintf(
                    '<form method="post" action="./switch/" style="display:none" id="%s">' .
                    '<input type="hidden" name="%s" value="%s">' .
                    '<input type="hidden" name="branch" value="%s">' .
                    '</form>' .
                    '<a href="#" onclick="if(confirm(\'%s\')){document.getElementById(\'%s\').submit()};return false">' .
                    '<i class="fa fa-download"></i> %s</a>',
                    $formId,
                    $sanitizer->entities($csrfName),
                    $sanitizer->entities($csrfValue),
                    $sanitizer->entities($branch['name']),
                    $sanitizer->entities($confirmMsg),
                    $formId,
                    $this->_('Switch')
                );
            }

            $branchLabel = $sanitizer->entities($branch['name']);
            if ($isCurrent) {
                $branchLabel = "<strong>{$branchLabel}</strong> <i class='fa fa-check'></i>";
            }

            $commitUrl = "https://github.com/{$parsed['owner']}/{$parsed['repo']}/commit/{$branch['sha']}";

            $table->row([
                $branchLabel,
                "<a href='{$commitUrl}' target='_blank' title='{$branch['sha']}'><code>{$shortSha}</code></a>",
                $dateStr,
                $status,
                $actionBtn,
            ]);
        }

        return '<h3>' . $this->_('Branches') . '</h3>' . $table->render();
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
            $this->_('From'),
            $this->_('To'),
            $this->_('Commit'),
            $this->_('Source'),
            $this->_('Snapshot'),
            $this->_('Action'),
        ]);

        foreach ($recent as $i => $entry) {
            // Absolute index in the persisted history (rollback handler uses it)
            $absIdx = $total - 1 - $i;

            $when = !empty($entry['timestamp']) ? wireRelativeTimeStr($entry['timestamp']) : '–';
            $from = !empty($entry['from_branch']) ? $sanitizer->entities($entry['from_branch']) : '–';
            $to   = !empty($entry['to_branch'])   ? $sanitizer->entities($entry['to_branch'])   : '–';
            $sha  = !empty($entry['to_sha'])      ? '<code>' . substr($entry['to_sha'], 0, 7) . '</code>' : '–';
            $src  = $sanitizer->entities($entry['source'] ?? '');
            $snap = !empty($entry['snapshot'])
                ? '<code style="font-size:11px">' . $sanitizer->entities($entry['snapshot']) . '</code>'
                : '–';

            // Rollback only available when there's a previous branch to go back to,
            // and we're not currently on it (avoids redeploying the live state).
            $rollback = '–';
            $isCurrent = ($entry['to_branch'] === $this->active_branch
                && $entry['to_sha']    === $this->last_commit_sha);

            if (!empty($entry['from_branch']) && $isCurrent) {
                $confirmMsg = sprintf(
                    $this->_('Rollback /site/ to "%s" (commit %s)?'),
                    $entry['from_branch'],
                    substr($entry['from_sha'] ?? '', 0, 7)
                );
                $formId = 'sitesync-rollback-' . $absIdx;
                $rollback = sprintf(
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

            $table->row([$when, $from, $to, $sha, $src, $snap, $rollback]);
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
        ) . '</p>';
    }

    // =========================================================================
    // Admin: Switch action (POST only)
    // =========================================================================

    public function ___executeSwitch(): string {
        $session = $this->wire('session');

        if ($this->wire('input')->requestMethod() !== 'POST') {
            $session->redirect('../');
            return '';
        }

        $session->CSRF->validate();

        $branch = $this->sanitizeBranchName($this->wire('input')->post('branch') ?? '');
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

        try {
            $deployer = new SiteSyncDeploy($this, $this->getGitHub());
            $result = $deployer->deploy($branch, 'manual');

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

        $entry = $history[$entryIdx];
        $targetBranch = $entry['from_branch'] ?? '';
        $targetSha    = $entry['from_sha'] ?? '';

        if (empty($targetBranch) || empty($targetSha)) {
            $this->error($this->_('No previous deploy to roll back to.'));
            $session->redirect('../');
            return '';
        }

        try {
            $deployer = new SiteSyncDeploy($this, $this->getGitHub());
            $result = $deployer->deploy($targetBranch, 'rollback', $targetSha);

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
    // Helpers
    // =========================================================================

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
    }

    public function ___uninstall() {
        $cacheDir = $this->wire('config')->paths->assets . 'cache/SiteSync/';
        if (is_dir($cacheDir)) {
            $this->wire('files')->rmdir($cacheDir, true);
        }
        parent::___uninstall();
    }
}
