<?php

namespace ProcessWire;

/**
 * GitHub API client for SiteSync module.
 * Handles all communication with the GitHub REST API.
 */

class SiteSyncException extends \Exception {}

class SiteSyncGitHub {

    /** @var string GitHub personal access token */
    protected $token = '';

    /** @var int Remaining API rate limit */
    protected $rateLimitRemaining = null;

    /** @var int Unix timestamp when rate limit resets */
    protected $rateLimitReset = null;

    /** @var resource|\CurlHandle|null Persistent cURL handle reused across api.github.com calls */
    protected $apiHandle = null;

    /**
     * @param string $token GitHub personal access token (optional, required for private repos)
     */
    public function __construct(string $token = '') {
        $this->token = $token;
    }

    public function __destruct() {
        if ($this->apiHandle !== null) {
            curl_close($this->apiHandle);
            $this->apiHandle = null;
        }
    }

    // =========================================================================
    // Shared HTTP helpers
    // =========================================================================

    /**
     * Build HTTP headers for API requests
     */
    protected function buildHeaders(): array {
        $headers = [
            'Accept: application/vnd.github+json',
            'X-GitHub-Api-Version: 2022-11-28',
        ];

        if ($this->token) {
            $headers[] = "Authorization: Bearer {$this->token}";
        }

        return $headers;
    }

    /**
     * Parse rate-limit values from a single HTTP response header line
     */
    protected function parseRateLimitHeader(string $header): void {
        $parts = explode(':', $header, 2);
        if (count($parts) !== 2) return;

        $name = strtolower(trim($parts[0]));
        $value = trim($parts[1]);

        if ($name === 'x-ratelimit-remaining') {
            $this->rateLimitRemaining = (int)$value;
        } elseif ($name === 'x-ratelimit-reset') {
            $this->rateLimitReset = (int)$value;
        }
    }

    /**
     * Lazily build a single persistent cURL handle for api.github.com calls and
     * reuse it across requests. With CURLOPT_TCP_KEEPALIVE and HTTP/2 set once,
     * the TLS handshake is amortised over the whole deploy — a 200-blob deploy
     * goes from 200 handshakes to one.
     *
     * Headers vary per call (e.g. downloadBlob needs Accept: raw+json instead
     * of the default Accept: vnd.github+json), so HTTPHEADER is set inside
     * execApi(), not here.
     */
    protected function getApiHandle() {
        if ($this->apiHandle === null) {
            $this->apiHandle = curl_init();
            curl_setopt_array($this->apiHandle, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_USERAGENT => 'SiteSync-ProcessWire/1.0',
                CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_2_0,
                CURLOPT_TCP_KEEPALIVE => 1,
                CURLOPT_HEADERFUNCTION => function ($ch, $header) {
                    $this->parseRateLimitHeader($header);
                    return strlen($header);
                },
            ]);
        }
        return $this->apiHandle;
    }

    /**
     * Execute a single request on the shared persistent handle.
     *
     * @param string $url Full URL
     * @param array $headers Header lines (default: buildHeaders())
     * @return array ['response' => string|false, 'httpCode' => int, 'error' => string]
     */
    protected function execApi(string $url, array $headers = []): array {
        $ch = $this->getApiHandle();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers ?: $this->buildHeaders());

        $response = curl_exec($ch);
        return [
            'response' => $response,
            'httpCode' => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE),
            'error' => curl_error($ch),
        ];
    }

    // =========================================================================
    // Core API methods
    // =========================================================================

    /**
     * Make an API request to GitHub
     *
     * @param string $url Full API URL
     * @return array Decoded JSON response
     * @throws SiteSyncException
     */
    protected function apiRequest(string $url): array {
        $result = $this->execApi($url);
        $response = $result['response'];
        $httpCode = $result['httpCode'];
        $error = $result['error'];

        if ($response === false) {
            throw new SiteSyncException("GitHub API request failed: {$error}");
        }

        $data = json_decode($response, true);

        if ($httpCode === 404) {
            throw new SiteSyncException("Repository not found or not accessible. Check the owner/repo name and your access token.");
        }

        if ($httpCode === 403 && $this->rateLimitRemaining === 0) {
            $resetTime = date('H:i:s', $this->rateLimitReset);
            throw new SiteSyncException("GitHub API rate limit exceeded. Resets at {$resetTime}. Add a GitHub token in the module settings to increase the limit.");
        }

        if ($httpCode === 401) {
            // Spell out the two likely causes so the operator doesn't have
            // to dig through GitHub docs or the raw response: the token is
            // either invalid/expired/revoked, or it never had access to
            // the configured repository in the first place.
            throw new SiteSyncException(
                'GitHub authentication failed (HTTP 401). The Personal Access Token in '
                . 'Setup → SiteSync → Settings is invalid, expired, or revoked. '
                . 'Generate a fresh fine-grained token with "Contents: read" access '
                . 'to the configured repository and paste it into the token field.'
            );
        }

        if ($httpCode === 403) {
            // Not rate-limit (handled above). Most common cause is a token
            // that lacks the scope for the requested operation, e.g. a
            // fine-grained token that doesn't include this repository or
            // doesn't grant "Contents: read".
            $apiMessage = $data['message'] ?? '';
            throw new SiteSyncException(
                'GitHub returned 403 Forbidden. The configured token does not have permission for this operation. '
                . 'Check that the token in Setup → SiteSync → Settings grants "Contents: read" access to the '
                . 'configured repository.'
                . ($apiMessage !== '' ? ' API message: ' . $apiMessage : '')
            );
        }

        if ($httpCode < 200 || $httpCode >= 300) {
            $message = $data['message'] ?? 'Unknown error';
            throw new SiteSyncException("GitHub API error (HTTP {$httpCode}): {$message}");
        }

        if ($data === null && json_last_error() !== JSON_ERROR_NONE) {
            throw new SiteSyncException("Failed to parse GitHub API response: " . json_last_error_msg());
        }

        return $data;
    }

    /**
     * Make an API request and return both HTTP status and data (does not throw on 404)
     *
     * @param string $url Full API URL
     * @return array ['status' => int, 'data' => array|null]
     */
    public function apiRequestRaw(string $url): array {
        $result = $this->execApi($url);

        return [
            'status' => $result['httpCode'],
            'data' => ($result['response'] !== false) ? json_decode($result['response'], true) : null,
        ];
    }

    // =========================================================================
    // Repository & Branch operations
    // =========================================================================

    /**
     * Verify that a repository exists and is accessible
     *
     * @param string $owner Repository owner
     * @param string $repo Repository name
     * @return array Repository info
     * @throws SiteSyncException
     */
    public function getRepository(string $owner, string $repo): array {
        return $this->apiRequest("https://api.github.com/repos/{$owner}/{$repo}");
    }

    /**
     * List all branches for a repository
     *
     * @param string $owner Repository owner
     * @param string $repo Repository name
     * @param bool $withDates Fetch commit dates (costs one API call per branch)
     * @return array Array of ['name' => string, 'sha' => string, 'date' => string]
     * @throws SiteSyncException
     */
    public function listBranches(string $owner, string $repo, bool $withDates = false): array {
        $branches = [];
        $page = 1;
        $perPage = 100;

        do {
            $url = "https://api.github.com/repos/{$owner}/{$repo}/branches?per_page={$perPage}&page={$page}";
            $response = $this->apiRequest($url);

            foreach ($response as $branch) {
                $entry = [
                    'name' => $branch['name'],
                    'sha' => $branch['commit']['sha'],
                    'date' => '',
                    'message' => '',
                ];

                if ($withDates) {
                    $commitUrl = "https://api.github.com/repos/{$owner}/{$repo}/commits/" . $branch['commit']['sha'];
                    try {
                        $commitData = $this->apiRequest($commitUrl);
                        $entry['date']    = $commitData['commit']['committer']['date'] ?? '';
                        $entry['message'] = $commitData['commit']['message'] ?? '';
                    } catch (\Exception $e) {
                        // Ignore – metadata stays empty
                    }
                }

                $branches[] = $entry;
            }

            $page++;
        } while (count($response) === $perPage);

        if ($withDates) {
            usort($branches, function ($a, $b) {
                return strcmp($b['date'], $a['date']);
            });
        }

        return $branches;
    }

    /**
     * Get details for a specific branch
     *
     * @param string $owner Repository owner
     * @param string $repo Repository name
     * @param string $branch Branch name
     * @return array Branch details including latest commit
     * @throws SiteSyncException
     */
    public function getBranch(string $owner, string $repo, string $branch): array {
        $response = $this->getBranchRaw($owner, $repo, $branch);

        return [
            'name' => $response['name'],
            'sha' => $response['commit']['sha'],
            'commit_message' => $response['commit']['commit']['message'] ?? '',
            'commit_date' => $response['commit']['commit']['committer']['date'] ?? '',
            'commit_author' => $response['commit']['commit']['author']['name'] ?? '',
        ];
    }

    /**
     * Get raw branch API response (includes tree SHA needed by getTree)
     */
    public function getBranchRaw(string $owner, string $repo, string $branch): array {
        $url = "https://api.github.com/repos/{$owner}/{$repo}/branches/" . urlencode($branch);
        return $this->apiRequest($url);
    }

    // =========================================================================
    // File tree & blob operations
    // =========================================================================

    /**
     * Get the full file tree for a branch (recursive)
     *
     * Returns all files with their paths and git blob SHAs.
     * The blob SHA is a content hash – if it matches, the file is identical.
     *
     * @param string $owner Repository owner
     * @param string $repo Repository name
     * @param string $branch Branch name
     * @param array $branchData Pre-fetched branch data (optional, saves one API call)
     * @return array Array of ['path' => string, 'sha' => string, 'size' => int, 'type' => 'blob'|'tree']
     * @throws SiteSyncException
     */
    public function getTree(string $owner, string $repo, string $branch, array $branchData = []): array {
        if (empty($branchData)) {
            $branchData = $this->apiRequest(
                "https://api.github.com/repos/{$owner}/{$repo}/branches/" . urlencode($branch)
            );
        }
        $treeSha = $branchData['commit']['commit']['tree']['sha'];

        $url = "https://api.github.com/repos/{$owner}/{$repo}/git/trees/{$treeSha}?recursive=1";
        $response = $this->apiRequest($url);

        if (!empty($response['truncated'])) {
            throw new SiteSyncException(
                'Repository tree truncated by GitHub (>100k entries). SiteSync cannot deploy '
                . 'on a partial tree. Reduce the repository size by tightening path_allowlist, '
                . 'or by moving large directories (uploads, build artefacts, vendored assets, '
                . 'generated files) out of the deploy repo and into .gitignore.'
            );
        }

        $files = [];
        foreach ($response['tree'] as $entry) {
            $files[] = [
                'path' => $entry['path'],
                'sha' => $entry['sha'],
                'size' => $entry['size'] ?? 0,
                'type' => $entry['type'],
                'mode' => $entry['mode'] ?? '',
            ];
        }

        return $files;
    }

    /**
     * Get the file tree for a specific commit SHA (used by rollback).
     *
     * Unlike getTree() which resolves a branch HEAD, this resolves an
     * exact commit — even if the branch has moved on since.
     *
     * @return array Same shape as getTree()
     * @throws SiteSyncException
     */
    public function getTreeByCommit(string $owner, string $repo, string $commitSha, ?string &$commitMessage = null): array {
        $commit = $this->apiRequest(
            "https://api.github.com/repos/{$owner}/{$repo}/commits/" . urlencode($commitSha)
        );
        $commitMessage = $commit['commit']['message'] ?? '';
        $treeSha = $commit['commit']['tree']['sha'] ?? '';
        if (empty($treeSha)) {
            throw new SiteSyncException("Could not resolve tree SHA for commit {$commitSha}");
        }

        $url = "https://api.github.com/repos/{$owner}/{$repo}/git/trees/{$treeSha}?recursive=1";
        $response = $this->apiRequest($url);

        if (!empty($response['truncated'])) {
            throw new SiteSyncException(
                'Repository tree truncated by GitHub (>100k entries). SiteSync cannot deploy '
                . 'on a partial tree. Reduce the repository size by tightening path_allowlist, '
                . 'or by moving large directories (uploads, build artefacts, vendored assets, '
                . 'generated files) out of the deploy repo and into .gitignore.'
            );
        }

        $files = [];
        foreach ($response['tree'] as $entry) {
            $files[] = [
                'path' => $entry['path'],
                'sha' => $entry['sha'],
                'size' => $entry['size'] ?? 0,
                'type' => $entry['type'],
                'mode' => $entry['mode'] ?? '',
            ];
        }
        return $files;
    }

    /**
     * Download a single file's content by its blob SHA
     *
     * @param string $owner Repository owner
     * @param string $repo Repository name
     * @param string $sha Blob SHA
     * @return string Raw file content
     * @throws SiteSyncException
     */
    public function downloadBlob(string $owner, string $repo, string $sha): string {
        $url = "https://api.github.com/repos/{$owner}/{$repo}/git/blobs/{$sha}";

        // Custom headers – we need raw content instead of JSON
        $headers = [
            'Accept: application/vnd.github.raw+json',
            'X-GitHub-Api-Version: 2022-11-28',
        ];
        if ($this->token) {
            $headers[] = "Authorization: Bearer {$this->token}";
        }

        $result = $this->execApi($url, $headers);
        $response = $result['response'];
        $httpCode = $result['httpCode'];
        $error = $result['error'];

        if ($response === false) {
            throw new SiteSyncException("Failed to download blob {$sha}: {$error}");
        }

        if ($httpCode < 200 || $httpCode >= 300) {
            throw new SiteSyncException("GitHub returned HTTP {$httpCode} when downloading blob {$sha}");
        }

        return $response;
    }

    // =========================================================================
    // Repository discovery & resolution
    // =========================================================================

    /**
     * Search the authenticated user's repo list for a specific repo.
     * Used by findRepoViaAuth() and resolveDefaultBranch().
     *
     * @param string $owner Repository owner
     * @param string $repo Repository name
     * @param int $maxPages Maximum pages to scan
     * @return array|null Raw repo item from GitHub API, or null if not found
     */
    protected function searchAuthenticatedRepos(string $owner, string $repo, int $maxPages = 10): ?array {
        $page = 1;
        while ($page <= $maxPages) {
            $r = $this->apiRequestRaw(
                "https://api.github.com/user/repos?per_page=100&page={$page}&sort=updated&type=all"
            );
            if ($r['status'] !== 200 || empty($r['data'])) break;

            foreach ($r['data'] as $item) {
                if (strcasecmp($item['full_name'] ?? '', "{$owner}/{$repo}") === 0) {
                    return $item;
                }
            }

            if (count($r['data']) < 100) break;
            $page++;
        }
        return null;
    }

    /**
     * Find a repo via the authenticated user's repo list (/user/repos).
     * This endpoint returns ALL repos the token can access, including private ones,
     * even when /repos/{owner}/{repo} returns 404.
     *
     * @return array|null Repo data with 'default_branch', 'full_name', etc. or null
     */
    public function findRepoViaAuth(string $owner, string $repo): ?array {
        $item = $this->searchAuthenticatedRepos($owner, $repo);
        if (!$item) return null;

        return [
            'full_name' => $item['full_name'],
            'owner' => $item['owner']['login'] ?? $owner,
            'repo' => $item['name'] ?? $repo,
            'default_branch' => $item['default_branch'] ?? 'main',
            'private' => $item['private'] ?? false,
            'clone_url' => $item['clone_url'] ?? '',
            'description' => $item['description'] ?? '',
        ];
    }

    /**
     * Resolve the default branch for a repo.
     *
     * Tries multiple strategies since fine-grained tokens may 404 on
     * /repos/{owner}/{repo} endpoints.
     *
     * @param string $owner Repository owner
     * @param string $repo Repository name
     * @return string Branch name (e.g. 'main' or 'master')
     * @throws SiteSyncException when the repo is truly unreachable
     */
    public function resolveDefaultBranch(string $owner, string $repo): string {
        // 1. Fast path: getRepository
        try {
            $info = $this->getRepository($owner, $repo);
            return $info['default_branch'] ?? 'main';
        } catch (\Throwable $e) {}

        // 2. Probe branches endpoint
        foreach (['main', 'master'] as $candidate) {
            try {
                $this->apiRequest(
                    "https://api.github.com/repos/{$owner}/{$repo}/branches/" . urlencode($candidate)
                );
                return $candidate;
            } catch (\Throwable $ignored) {}
        }

        // 3. List all branches
        try {
            $branches = $this->listBranches($owner, $repo);
            if (!empty($branches)) {
                return $branches[0]['name'];
            }
        } catch (\Throwable $ignored) {}

        // 4. Find via /user/repos (authenticated user's full repo list)
        $found = $this->findRepoViaAuth($owner, $repo);
        if ($found) {
            return $found['default_branch'];
        }

        // 5. Find via /users/ or /orgs/ listing
        try {
            foreach ($this->listUserRepos($owner, 200) as $r) {
                if (strcasecmp($r['repo'], $repo) === 0) {
                    return $r['default_branch'] ?? 'main';
                }
            }
        } catch (\Throwable $ignored) {}

        throw new SiteSyncException(
            "Cannot access repository {$owner}/{$repo}. "
            . "The token does not appear to have access to this repository."
        );
    }

    /**
     * Check whether a repository is accessible (without throwing)
     *
     * @param string $owner Repository owner
     * @param string $repo Repository name
     * @return bool
     */
    public function isRepoAccessible(string $owner, string $repo): bool {
        try {
            $this->getRepository($owner, $repo);
            return true;
        } catch (\Throwable $e) {}

        foreach (['main', 'master'] as $branch) {
            try {
                $this->apiRequest(
                    "https://api.github.com/repos/{$owner}/{$repo}/branches/" . urlencode($branch)
                );
                return true;
            } catch (\Throwable $e) {}
        }

        return false;
    }

    /**
     * Get the current rate limit status
     *
     * @return array ['remaining' => int, 'reset' => int]
     */
    public function getRateLimit(): array {
        return [
            'remaining' => $this->rateLimitRemaining,
            'reset' => $this->rateLimitReset,
        ];
    }

    // =========================================================================
    // Search & discovery
    // =========================================================================

    /**
     * Search for repositories by name
     *
     * @param string $query Search query (e.g. module class name)
     * @param int $limit Max results
     * @return array Array of ['full_name' => 'owner/repo', 'description' => string, 'url' => string]
     * @throws SiteSyncException
     */
    public function searchRepositories(string $query, int $limit = 10): array {
        $url = 'https://api.github.com/search/repositories?q=' . urlencode($query) . '&per_page=' . $limit;
        $response = $this->apiRequest($url);

        $results = [];
        foreach ($response['items'] ?? [] as $item) {
            $results[] = [
                'full_name' => $item['full_name'],
                'owner' => $item['owner']['login'] ?? '',
                'repo' => $item['name'] ?? '',
                'description' => $item['description'] ?? '',
                'url' => $item['html_url'] ?? '',
            ];
        }

        return $results;
    }

    /**
     * List repositories of a user or organization
     *
     * @param string $username GitHub username or organization
     * @param int $limit Max results
     * @return array Same format as searchRepositories()
     * @throws SiteSyncException
     */
    public function listUserRepos(string $username, int $limit = 30): array {
        $endpoints = [
            "https://api.github.com/users/{$username}/repos?per_page={$limit}&sort=updated",
            "https://api.github.com/orgs/{$username}/repos?per_page={$limit}&sort=updated&type=all",
        ];

        $results = [];
        foreach ($endpoints as $url) {
            try {
                $response = $this->apiRequest($url);
                foreach ($response as $item) {
                    $fullName = $item['full_name'] ?? '';
                    if (empty($fullName) || isset($results[$fullName])) continue;
                    $results[$fullName] = [
                        'full_name' => $fullName,
                        'owner' => $item['owner']['login'] ?? '',
                        'repo' => $item['name'] ?? '',
                        'description' => $item['description'] ?? '',
                        'url' => $item['html_url'] ?? '',
                        'default_branch' => $item['default_branch'] ?? 'main',
                        'private' => $item['private'] ?? false,
                    ];
                }
            } catch (\Throwable $e) {
                continue;
            }
        }

        return array_values($results);
    }

    /**
     * Check if a repository contains a ProcessWire module (.module.php file in root)
     *
     * @param string $owner Repository owner
     * @param string $repo Repository name
     * @param string $branch Branch name (default: repo default branch)
     * @return string|null Module class name if found, null otherwise
     * @throws SiteSyncException
     */
    public function detectModuleClass(string $owner, string $repo, string $branch = ''): ?string {
        if (empty($branch)) {
            $branch = $this->resolveDefaultBranch($owner, $repo);
        }

        $branchData = $this->apiRequest(
            "https://api.github.com/repos/{$owner}/{$repo}/branches/" . urlencode($branch)
        );
        $treeSha = $branchData['commit']['commit']['tree']['sha'];

        // Get only the root level tree (not recursive)
        $url = "https://api.github.com/repos/{$owner}/{$repo}/git/trees/{$treeSha}";
        $response = $this->apiRequest($url);

        foreach ($response['tree'] as $entry) {
            if ($entry['type'] === 'blob' && preg_match('/^(\w+)\.module(?:\.php)?$/', $entry['path'], $m)) {
                return $m[1];
            }
        }

        return null;
    }

    /**
     * Find which repo of a given user contains a specific module class (by filename)
     *
     * Uses the Code Search API — single call instead of scanning each repo's tree.
     *
     * @param string $owner GitHub username or organization
     * @param string $moduleClass Module class name (e.g. "ThreeColoredButtons")
     * @return array|null Repo info ['full_name', 'owner', 'repo', 'description', 'url'] or null
     */
    public function findRepoByModuleClass(string $owner, string $moduleClass): ?array {
        $q = "filename:{$moduleClass}.module user:{$owner}";
        $url = 'https://api.github.com/search/code?q=' . urlencode($q) . '&per_page=5';
        $response = $this->apiRequest($url);

        foreach ($response['items'] ?? [] as $item) {
            $name = $item['name'] ?? '';
            if ($name !== "{$moduleClass}.module" && $name !== "{$moduleClass}.module.php") {
                continue;
            }
            $repo = $item['repository'] ?? [];
            if (!empty($repo['full_name'])) {
                return [
                    'full_name' => $repo['full_name'],
                    'owner' => $repo['owner']['login'] ?? $owner,
                    'repo' => $repo['name'] ?? '',
                    'description' => $repo['description'] ?? '',
                    'url' => $repo['html_url'] ?? '',
                ];
            }
        }

        return null;
    }

    /**
     * Public Code Search for a PW module by its exact filename.
     *
     * Finds repos where the repo name differs from the module class name
     * (e.g. repo "VideoOrSocialPostEmbed" containing
     * "TextformatterVideoOrSocialPostEmbed.module").
     *
     * @param string $moduleClass Module class name
     * @param int $limit Max results from API
     * @return array Array of repo info arrays
     * @throws SiteSyncException
     */
    public function findPublicReposByModuleClass(string $moduleClass, int $limit = 5): array {
        $q = "filename:{$moduleClass}.module";
        $url = 'https://api.github.com/search/code?q=' . urlencode($q) . '&per_page=' . $limit;
        $response = $this->apiRequest($url);

        $results = [];
        $seen = [];
        foreach ($response['items'] ?? [] as $item) {
            $name = $item['name'] ?? '';
            if ($name !== "{$moduleClass}.module" && $name !== "{$moduleClass}.module.php") {
                continue;
            }
            // Skip bundled copies in subdirectories (e.g. site/modules/...).
            // In a proper module repo the .module file is at root level.
            if (($item['path'] ?? '') !== $name) {
                continue;
            }
            $repo = $item['repository'] ?? [];
            $fullName = $repo['full_name'] ?? '';
            if (!empty($fullName) && !isset($seen[$fullName])) {
                $seen[$fullName] = true;
                $results[] = [
                    'full_name' => $fullName,
                    'owner' => $repo['owner']['login'] ?? '',
                    'repo' => $repo['name'] ?? '',
                    'description' => $repo['description'] ?? '',
                    'url' => $repo['html_url'] ?? '',
                ];
            }
        }

        return $results;
    }

    /**
     * Check whether a repository contains a ProcessWire module file.
     *
     * @param string $owner Repository owner
     * @param string $repo Repository name
     * @param string $moduleClass Module class name
     * @return bool
     */
    public function repoHasModuleFile(string $owner, string $repo, string $moduleClass): bool {
        $url = "https://api.github.com/repos/{$owner}/{$repo}/contents/{$moduleClass}.module.php";
        $result = $this->apiRequestRaw($url);
        if ($result['status'] === 200) return true;

        $url = "https://api.github.com/repos/{$owner}/{$repo}/contents/{$moduleClass}.module";
        $result = $this->apiRequestRaw($url);
        return $result['status'] === 200;
    }

    /**
     * Find all PW modules in a user's repositories (by .module.php filenames)
     *
     * Uses the Code Search API — single call instead of scanning each repo's tree.
     *
     * @param string $owner GitHub username or organization
     * @return array Array of ['full_name', 'owner', 'repo', 'description', 'url', 'module_class']
     */
    public function findUserModules(string $owner): array {
        $q = "filename:.module user:{$owner}";
        $url = 'https://api.github.com/search/code?q=' . urlencode($q) . '&per_page=100';
        $response = $this->apiRequest($url);

        $results = [];
        $seen = [];
        foreach ($response['items'] ?? [] as $item) {
            if (preg_match('/^(\w+)\.module(?:\.php)?$/', $item['name'] ?? '', $m)) {
                $moduleClass = $m[1];
                if (isset($seen[$moduleClass])) continue;
                $seen[$moduleClass] = true;

                $repo = $item['repository'] ?? [];
                $results[] = [
                    'full_name' => $repo['full_name'] ?? '',
                    'owner' => $repo['owner']['login'] ?? $owner,
                    'repo' => $repo['name'] ?? '',
                    'description' => $repo['description'] ?? '',
                    'url' => $repo['html_url'] ?? '',
                    'module_class' => $moduleClass,
                ];
            }
        }

        return $results;
    }
}
