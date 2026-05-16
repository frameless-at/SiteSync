# CLAUDE.md

Instructions for agents and humans **editing the SiteSync module itself**. For agents working on PW sites that use SiteSync as their deploy mechanism, see `agent-templates/AGENTS.md` instead.

Read `SITESYNC_CONCEPT.md` first for the architectural rationale (tracked sync, hold-back, install scaffolding). This file distills what must be preserved when changing the code.

## What this is

A ProcessWire **Process module** that deploys `/site/` from a GitHub branch. Single-target: one active repository per installation at a time, deploying the whole `/site/`. Companion to – but independent of – [GitSync](https://github.com/frameless-at/gitsync), which holds many per-module repo bindings concurrently. No build step, no test suite, no Composer dependencies; everything is plain PHP that PW autoloads when the module is installed under `/site/modules/SiteSync/`.

## Files (the only four that matter)

- **`SiteSync.module.php`** – the `Process` class. Owns the admin UI (`___execute`, `___executeSwitch`, `___executeRollback`, `___executeRestore`), the webhook HTTP handler (`init()` → `checkWebhookRequest()` → `handleWebhookRequest()`), token resolution, and the held-back-webhook banner state. Renders directly to HTML strings – no template files, no JS bundle.
- **`SiteSyncDeploy.php`** – the deploy engine. `deploy()`, `previewDeploy()`, `restoreSnapshot()`. Everything that mutates `/site/` lives here. Holds the lock file, the path filter, the hardcoded protection list, and the managed-files tracker.
- **`SiteSyncGitHub.php`** – REST-only GitHub client. No `git` binary, no working copy on the server. Methods of note: `getBranchRaw`, `getTree`, `getTreeByCommit` (the rollback / SHA-pinning path), `downloadBlob`, `apiRequest` (the auth-error-message logic for HTTP 401 vs 403 lives here).
- **`SiteSyncConfig.php`** – `ModuleConfig` subclass. Source of truth for defaults; also wires the `use_gitsync_token` checkbox + the inline-JS bidirectional toggle that hides the token field when the fallback is active.

## Architecture invariants

These are not stylistic preferences; the module relies on them. Don't bypass.

1. **Tracked sync, not mirror.** `site/assets/cache/SiteSync/managed-files.json` maps every path SiteSync has ever written → the blob SHA it wrote. Deletion is only allowed for `managed ∩ local − remote`. Hand-installed modules, hand-written templates, files created by third-party modules stay untouched indefinitely.

2. **Hardcoded protected paths cannot be disabled by user config.** Defined as class constants on `SiteSyncDeploy` (`HARDCODED_PROTECTED`, `HARDCODED_PROTECTED_FILE_PREFIXES`, `HARDCODED_PROTECTED_PREFIXES`). Covers PW bootstrap (`templates/admin.php`, `config.php`, …), secret-bearing files (`.env`, `.env.*`, `.htpasswd`), and `modules/SiteSync/` itself.

3. **Atomic write = tmp + rename, in two passes.** Pass 1 downloads every blob to `<final>.sitesync-tmp` (failure here cleans up everything, no `/site/` mutation). Pass 2 renames each tmp → final (POSIX-atomic). Pre-deploy hook runs *between* the diff and pass 1, so a hook failure aborts before any mutation. Post-deploy hook runs after pass 2; its failure is logged but does not fail the deploy.

4. **Lock file gates concurrency.** `site/assets/cache/SiteSync/.lock`, exclusive non-blocking `flock()`. The webhook rate-limiter (30s/branch in `SiteSync::acquireWebhookRateLimit`) is an *additional* suppressor for push storms – not a substitute for the lock.

5. **Repo subpath auto-detection.** `detectRepoSubpath()` strips a `site/` prefix when the repo root is the PW installation root rather than `/site/` contents. Both layouts are supported transparently.

6. **SHA pinning for preview → confirm.** The preview page emits a hidden `preview_sha` (40-hex). `___executeSwitch` passes it as the third arg to `deploy()`, which resolves the tree via `getTreeByCommit()` instead of refetching branch HEAD. Same mechanism powers rollback.

7. **Webhook hold-back on local conflicts.** Before a webhook auto-deploy, the handler runs `previewDeploy()` and refuses with HTTP 409 if any tracked file has a local-only change. The held-back state persists in `webhook_held_back` and is rendered as a red banner until a manual switch / sync-now succeeds, which calls `clearHeldBackWebhook()`.

8. **Symlinks are skipped at both ends.** `buildLocalFileMap` skips `is_link()`; `deploy()`/`previewDeploy()` skip remote tree entries with `mode === "120000"`. The atomic-write loop refuses to rename over a symlink.

9. **`guardDestructiveDeploy` is the seatbelt.** Aborts when a deploy has 0 updates + ≥5 deletes, or would delete >50% of local files. Catches misconfigured `repo_url`, wrong path filters, etc. Don't add bypasses for "expected" mass-delete scenarios; investigate the diff instead.

10. **Token resolution: own > GitSync fallback > anonymous.** `SiteSync::resolveGitHubToken()`. Own `github_token` always wins when non-empty. The `use_gitsync_token` fallback only fires when GitSync is installed and the own token is empty.

## Module development conventions

- Module class name matches the filename: `SiteSync.module.php` → `class SiteSync`.
- `getModuleInfo()` returns `version`, `summary`, `requires`, `autoload`, `singular` as needed.
- Config schema via `ModuleConfig` subclass, not legacy arrays.
- Install/uninstall logic in `___install()` / `___uninstall()` – clean up cache on uninstall.
- Inside the module class, use `$this->wire()->...`, never bare `$pages`. Inside hooks, `$event->wire()->...`.

For broader PW conventions (namespacing, sanitizer, image sizing, hooks, Pageimage vs Pageimages, security, workflow rules), see `agent-templates/AGENTS.md` – the same idioms apply to module code.

## Branch discipline (hard rule for any code change in this repo)

The module is built to deploy itself – `modules/SiteSync/` lives inside `/site/`. Pushes from automation (including any code change you make here) go to **feature branches** (`claude/<task>`, `feature/<name>`), **never** directly to `live-stable` or `main`. GitHub branch protection on those names is assumed. Violating this means the deployed site auto-pulls unreviewed code on the next webhook delivery.

## Running / iterating

- No build, no tests. To exercise changes: install the module in a real ProcessWire 3.0+ site (copy or symlink into `/site/modules/SiteSync/`, then Modules → Refresh → Install). The admin lives at **Setup → SiteSync**.
- Logs land in PW's `sitesync.txt` log channel (`$this->wire('log')->save('sitesync', …)` throughout). The webhook handler writes every decision branch there – when debugging an unexpected hold-back / rate-limit / mismatch, that file is the first stop.
- Module state (active branch, last commit SHA, switch history, held-back webhook) is persisted in PW's modules config – same store as user-editable settings, see `SiteSyncConfig::getDefaults()` for the full list. The "hidden state fields" block at the bottom of `getInputfields()` keeps them round-tripping through the config form.
- Snapshots and the managed-files tracker live in `site/assets/cache/SiteSync/`. Deleting that directory resets SiteSync's view of the world (clean-slate behaviour) without uninstalling the module – useful when iterating on tracked-sync logic on a dev box.
