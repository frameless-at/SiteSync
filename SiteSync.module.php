<?php

namespace ProcessWire;

require_once __DIR__ . '/SiteSyncGitHub.php';
require_once __DIR__ . '/SiteSyncDeploy.php';
require_once __DIR__ . '/SiteSyncApi.php';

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
 * @property string $api_secret
 * @property string $api_history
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
        if (!empty($this->api_secret)) {
            $this->checkApiRequest();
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
    // Schema-API endpoint
    // =========================================================================

    /**
     * Match the request path against /sitesync-api/ and hand off to the
     * payload handler. Runs before PW page routing so we can answer with
     * raw JSON and exit cleanly. Mirrors checkWebhookRequest().
     */
    protected function checkApiRequest(): void {
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
        if ($path === null) return;
        $path = rtrim($path, '/') . '/';
        $expected = rtrim($this->wire('config')->urls->root, '/') . '/sitesync-api/';
        if ($path !== $expected) return;

        $this->handleApiRequest();
        exit;
    }

    /**
     * Verify the API request, dispatch to SiteSyncApi, persist a history
     * entry on success. Always replies with JSON. Never throws – validation
     * issues become HTTP 422, internal failures HTTP 500.
     */
    protected function handleApiRequest(): void {
        $log = $this->wire('log');
        header('Content-Type: application/json');

        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            http_response_code(405);
            header('Allow: POST');
            echo json_encode(['ok' => false, 'error' => ['code' => 'method_not_allowed', 'message' => 'POST required']]);
            return;
        }

        $signatureHeader = $_SERVER['HTTP_X_SITESYNC_SIGNATURE_256'] ?? '';
        if (empty($signatureHeader)) {
            http_response_code(403);
            $log->save('sitesync', '[api] Rejected: missing X-SiteSync-Signature-256 header');
            echo json_encode(['ok' => false, 'error' => ['code' => 'missing_signature', 'message' => 'X-SiteSync-Signature-256 header required']]);
            return;
        }

        $payload = file_get_contents('php://input');
        if (empty($payload)) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => ['code' => 'empty_payload', 'message' => 'Empty body']]);
            return;
        }

        $expectedSig = 'sha256=' . hash_hmac('sha256', $payload, $this->api_secret);
        if (!hash_equals($expectedSig, $signatureHeader)) {
            http_response_code(403);
            $log->save('sitesync', '[api] Rejected: invalid HMAC signature');
            echo json_encode(['ok' => false, 'error' => ['code' => 'invalid_signature', 'message' => 'HMAC verification failed']]);
            return;
        }

        $data = json_decode($payload, true);
        if (!is_array($data)) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => ['code' => 'invalid_json', 'message' => 'Body must be a JSON object']]);
            return;
        }

        $action = isset($data['action']) ? (string)$data['action'] : '';
        $params = isset($data['params']) && is_array($data['params']) ? $data['params'] : [];
        if ($action === '') {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => ['code' => 'missing_action', 'message' => '"action" is required']]);
            return;
        }

        try {
            $api = new SiteSyncApi($this);
            $result = $api->dispatch($action, $params);
            $this->recordApiHistory($action, $params, $result, 'ok');
            $log->save('sitesync', "[api] {$action} OK");
            http_response_code(200);
            echo json_encode(['ok' => true, 'result' => $result]);
        } catch (SiteSyncException $e) {
            $this->recordApiHistory($action, $params, ['error' => $e->getMessage()], 'invalid');
            http_response_code(422);
            $log->save('sitesync', "[api] {$action} REFUSED: " . $e->getMessage());
            echo json_encode(['ok' => false, 'error' => ['code' => 'invalid', 'message' => $e->getMessage()]]);
        } catch (\Throwable $e) {
            $this->recordApiHistory($action, $params, ['error' => $e->getMessage()], 'error');
            http_response_code(500);
            $log->save('sitesync', "[api] {$action} EXCEPTION: " . $e->getMessage());
            echo json_encode(['ok' => false, 'error' => ['code' => 'internal', 'message' => $e->getMessage()]]);
        }
    }

    /**
     * Append a row to the rolling api_history list (last 100 entries kept).
     * Re-uses the merge-then-save pattern so the rest of the module config
     * survives the write.
     */
    protected function recordApiHistory(string $action, array $params, array $result, string $status): void {
        $modules = $this->wire('modules');
        $history = json_decode($this->api_history ?: '[]', true);
        if (!is_array($history)) $history = [];

        $history[] = [
            'timestamp' => date('c'),
            'action'    => $action,
            'params'    => $this->compactApiParams($params),
            'status'    => $status,
            'result'    => $result,
        ];
        if (count($history) > 100) {
            $history = array_slice($history, -100);
        }

        $current = $modules->getConfig($this);
        $modules->saveConfig($this, array_merge($current, [
            'api_history' => json_encode($history),
        ]));
    }

    /**
     * Trim oversized values inside params before persisting them so the
     * api_history record does not balloon when an action moves a long
     * markup or RTE payload through page.update.
     */
    protected function compactApiParams(array $params): array {
        $out = [];
        foreach ($params as $k => $v) {
            if (is_string($v) && strlen($v) > 200) {
                $out[$k] = substr($v, 0, 200) . '…(truncated)';
            } elseif (is_array($v)) {
                $out[$k] = $this->compactApiParams($v);
            } else {
                $out[$k] = $v;
            }
        }
        return $out;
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

        $out = $this->renderRepoStatus($parsed);
        $out .= $this->renderBranchesTable($parsed);
        $out .= $this->renderSwitchHistory($parsed);
        $out .= $this->renderRateLimit();

        return $out;
    }

    /**
     * Top of the main page: a definition-list summary of the connected
     * repository, plus a single right-aligned action bar (Settings + Webhook
     * Credentials). Replaces the previous one-row table that wasted space
     * with sortable headers on a single record.
     */
    protected function renderRepoStatus(array $parsed): string {
        $sanitizer = $this->wire('sanitizer');
        $owner = $sanitizer->entities($parsed['owner']);
        $repo  = $sanitizer->entities($parsed['repo']);
        $repoUrl = "https://github.com/{$owner}/{$repo}";

        $activeBranch = $this->active_branch
            ? $sanitizer->entities($this->active_branch)
            : '<em class="uk-text-muted">' . $this->_('not deployed yet') . '</em>';
        $lastSha = $this->last_commit_sha
            ? sprintf('<a href="https://github.com/%s/%s/commit/%s" target="_blank"><code>%s</code></a>',
                $owner, $repo,
                $sanitizer->entities($this->last_commit_sha),
                substr($this->last_commit_sha, 0, 7))
            : '<span class="uk-text-muted">–</span>';
        // last_synced is persisted as an ISO-8601 string (date('c')). Pass it
        // through unchanged for the <time datetime> attribute and let
        // wireRelativeTimeStr() parse it for the visible label.
        $lastSynced = $this->last_synced
            ? sprintf('<time datetime="%s">%s</time>',
                $sanitizer->entities((string)$this->last_synced),
                wireRelativeTimeStr($this->last_synced))
            : '<span class="uk-text-muted">' . $this->_('never') . '</span>';

        $webhookBadge = !empty($this->webhook_active)
            ? ' <span style="background:#1565C0;color:#fff;padding:2px 6px;border-radius:3px;font-size:11px"><i class="fa fa-bolt"></i> webhook</span>'
            : '';

        $rows = [
            $this->_('Repository')      => "<a href='{$repoUrl}' target='_blank'><i class='fa fa-github'></i> {$owner}/{$repo}</a>",
            $this->_('Active branch')   => $activeBranch . $webhookBadge,
            $this->_('Commit')          => $lastSha,
            $this->_('Last deploy')     => $lastSynced,
        ];

        $out = '<dl class="sitesync-summary" style="display:grid;grid-template-columns:max-content 1fr;column-gap:2em;row-gap:.4em;margin:1em 0;padding:1em 1.25em;background:#f5f5f5;border-radius:3px">';
        foreach ($rows as $label => $value) {
            $out .= '<dt style="font-weight:600;color:#555">' . $label . '</dt>';
            $out .= '<dd style="margin:0">' . $value . '</dd>';
        }
        $out .= '</dl>';

        $out .= $this->renderHeaderActions();

        return $out;
    }

    /**
     * Right-aligned action bar above the branches table: Settings link to
     * jump to the module configuration, plus the Webhook Credentials modal
     * trigger. Both grouped so they read as a coherent header.
     */
    protected function renderHeaderActions(): string {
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

        // Schema-API credentials modal content
        $apiUrl = rtrim($this->wire('config')->urls->httpRoot, '/') . '/sitesync-api/';
        $apiModalContent  = '';
        if (empty($this->api_secret)) {
            $apiModalContent .= '<div class="uk-alert uk-alert-warning">'
                . '<i class="fa fa-exclamation-triangle"></i> '
                . sprintf(
                    $this->_('No API secret configured. %sSet one in the module settings%s first – the endpoint is disabled until then.'),
                    "<a href='{$configUrl}'>", '</a>'
                )
                . '</div>';
        }
        $apiModalContent .= '<div class="uk-margin">';
        $apiModalContent .= '<label class="uk-form-label">' . $this->_('Endpoint URL') . '</label>';
        $apiModalContent .= '<input type="text" class="uk-input uk-form-width-1-1" readonly value="' . $sanitizer->entities($apiUrl) . '" onclick="this.select()" style="font-family:monospace">';
        $apiModalContent .= '</div>';
        if (!empty($this->api_secret)) {
            $apiModalContent .= '<div class="uk-margin">';
            $apiModalContent .= '<label class="uk-form-label">' . $this->_('Secret') . '</label>';
            $apiModalContent .= '<input type="text" class="uk-input uk-form-width-1-1" readonly value="' . $sanitizer->entities($this->api_secret) . '" onclick="this.select()" style="font-family:monospace">';
            $apiModalContent .= '</div>';
        }
        $apiModalContent .= '<div class="uk-margin uk-text-small uk-text-muted">';
        $apiModalContent .= $this->_('POST JSON to the endpoint with header')
            . ' <code>X-SiteSync-Signature-256: sha256=&lt;hmac&gt;</code>'
            . '<br>' . $this->_('Body shape:') . ' <code>{"action":"&lt;name&gt;","params":{...}}</code>'
            . '<br>' . $this->_('Action set: field.create / .update / .delete / .assign / .unassign, template.create / .update / .delete, page.create / .update');
        $apiModalContent .= '</div>';

        $out  = '<div style="display:flex;align-items:center;justify-content:flex-end;gap:1.5em;margin:1em 0">';
        $out .= sprintf('<a href="%s"><i class="fa fa-cog"></i> %s</a>', $configUrl, $this->_('Settings'));
        $out .= '<a href="#sitesync-webhook-modal" uk-toggle><i class="fa fa-bolt"></i> ' . $this->_('Webhook Credentials') . '</a>';
        $out .= '<a href="#sitesync-api-modal" uk-toggle><i class="fa fa-plug"></i> ' . $this->_('API Credentials') . '</a>';
        $out .= '</div>';

        $out .= '<div id="sitesync-webhook-modal" uk-modal>';
        $out .= '<div class="uk-modal-dialog uk-modal-body">';
        $out .= '<h2 class="uk-modal-title">' . $this->_('Webhook Credentials') . '</h2>';
        $out .= $modalContent;
        $out .= '<p class="uk-text-right"><button class="uk-button uk-button-default uk-modal-close" type="button">' . $this->_('Close') . '</button></p>';
        $out .= '</div></div>';

        $out .= '<div id="sitesync-api-modal" uk-modal>';
        $out .= '<div class="uk-modal-dialog uk-modal-body">';
        $out .= '<h2 class="uk-modal-title">' . $this->_('Schema API Credentials') . '</h2>';
        $out .= $apiModalContent;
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
                $shaCell .= '<br><span class="uk-text-small uk-text-muted">' . $sanitizer->entities($subject) . '</span>';
            }

            $table->row([
                $branchLabel,
                $shaCell,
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
            $from = !empty($entry['from_branch'])
                ? $sanitizer->entities($entry['from_branch'])
                : '<span class="uk-text-muted">' . $this->_('(initial)') . '</span>';
            $to   = !empty($entry['to_branch']) ? $sanitizer->entities($entry['to_branch']) : $emptyMuted;
            $sha  = !empty($entry['to_sha'])    ? '<code>' . substr($entry['to_sha'], 0, 7) . '</code>' : $emptyMuted;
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

            $table->row([$when, $from, $to, $sha, $src, $snap, $action]);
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

        // Summary block
        $rows = [
            $this->_('Target commit')  => '<code>' . substr($preview['sha'], 0, 7) . '</code>',
            $this->_('Repository subpath') => $preview['subpath'] !== '' ? '<code>' . $sanitizer->entities($preview['subpath']) . '</code>' : '<span class="uk-text-muted">' . $this->_('(repository root)') . '</span>',
            $this->_('Files to update') => '<strong>' . $preview['update_count'] . '</strong>',
            $this->_('Files to delete') => '<strong>' . $preview['delete_count'] . '</strong>',
            $this->_('Snapshot')        => !empty($this->enable_snapshots)
                ? '<i class="fa fa-archive"></i> ' . $this->_('a tar.gz snapshot will be created before mutation')
                : '<span class="uk-text-muted">' . $this->_('(disabled in module settings)') . '</span>',
        ];
        $out .= '<dl style="display:grid;grid-template-columns:max-content 1fr;column-gap:2em;row-gap:.4em;margin:1em 0;padding:1em 1.25em;background:#f5f5f5;border-radius:3px">';
        foreach ($rows as $label => $value) {
            $out .= '<dt style="font-weight:600;color:#555">' . $label . '</dt><dd style="margin:0">' . $value . '</dd>';
        }
        $out .= '</dl>';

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

        // Optional change lists (collapsed)
        if (!empty($preview['updates']) || !empty($preview['deletes'])) {
            $out .= '<details style="margin:1em 0"><summary>' . $this->_('Show file list') . '</summary>';
            $out .= '<div style="display:grid;grid-template-columns:1fr 1fr;gap:1.5em;margin-top:1em">';
            $out .= '<div><strong>' . $this->_('Updated') . ' (' . $preview['update_count'] . ')</strong>';
            $out .= '<pre style="max-height:18em;overflow:auto;font-size:11px;background:#fafafa;padding:.5em">' . ($preview['update_count'] === 0 ? '–' : $sanitizer->entities(implode("\n", $preview['updates']))) . '</pre></div>';
            $out .= '<div><strong>' . $this->_('Deleted') . ' (' . $preview['delete_count'] . ')</strong>';
            $out .= '<pre style="max-height:18em;overflow:auto;font-size:11px;background:#fafafa;padding:.5em">' . ($preview['delete_count'] === 0 ? '–' : $sanitizer->entities(implode("\n", $preview['deletes']))) . '</pre></div>';
            $out .= '</div></details>';
        }

        // Confirm form
        $out .= '<form method="post" action="./" style="margin-top:1em">';
        $out .= sprintf('<input type="hidden" name="%s" value="%s">', $sanitizer->entities($csrfName), $sanitizer->entities($csrfValue));
        $out .= sprintf('<input type="hidden" name="branch" value="%s">', $sanitizer->entities($branch));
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
            $result   = $deployer->restoreSnapshot($snapshotPath);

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

        // Generate Schema-API secret on install
        if (empty($this->api_secret)) {
            $this->wire('modules')->saveConfig($this, 'api_secret', bin2hex(random_bytes(32)));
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
