# SiteSync – Concept

ProcessWire module for branch-based deployment of entire `/site/` directories from GitHub. Companion to (but independent of) [GitSync](https://github.com/frameless-at/gitsync).

---

## Vision

A developer is on the road and tells Claude Code from their phone: *"change the button colour to #aa22c7"*. Claude edits `site/templates/styles/main.css`, commits, and pushes **to a feature branch** (`claude/buttons-purple`). Never directly to the deployed branch.

The new commit shows up in the SiteSync admin's Branches list as *"updates available"*. The developer reviews the diff on GitHub. If it looks right: one click – *Switch to claude/buttons-purple* – and SiteSync atomically deploys that branch into `/site/`. The next page refresh shows the new colour.

If something breaks: Switch back to `live-stable`. The site is fine again.

**Core idea: push ≠ deploy.** Claude produces proposals; the branch switch is the conscious deploy step. Branch protection on `live-stable`/`main` (configured in GitHub) prevents direct pushes to the deployed line.

---

## Scope

### What the module does
- Deploys the **whole `/site/`** from a **single configured GitHub repository** at any given time. In contrast to GitSync, which manages many per-module repo bindings on the same installation concurrently, SiteSync holds one active repo binding for `/site/` as a whole. The binding is a config setting – pointing the installation at a different repository (and resetting the DB if needed) is a regular operation, not a one-shot pairing.
- Lists every branch of the repo in the admin – with status (active / updates available / not deployed).
- **Branch switch** = atomic deploy: the currently active branch's files are replaced by the chosen branch's files.
- Differential sync via git blob-SHA comparison.
- Webhook for auto-deploy on push to the **active** branch.
- Pre/post-deploy hooks (cache clears, modules refresh, optional migrations).
- Tracked-sync managed-files set, so files SiteSync never wrote (hand-installed modules, third-party helpers, operator-edited templates) stay untouched across deploys.

### What the module does NOT do
- No DB migrations. PW fields, templates, and the page tree live in the database, not the filesystem. Recommendation: pair with [RockMigrations](https://github.com/baumrock/RockMigrations), let SiteSync sync the migration files, RockMigrations applies them after the deploy.
- No sync of `site/assets/` (uploads, cache, sessions, logs) – excluded by the default denylist.
- No sync of `site/config.php` or secret-bearing files (`.env`, `.env.*`, `.htpasswd`). Hard-coded protection.
- No git binary required on the server. Everything happens over GitHub's REST API.

---

## Branch discipline (mandatory)

- The actively deployed branch (typically `live-stable`) is a protection zone. Only manual Switch / merge-via-PR mutates it.
- Automation (Claude and other coding agents) **always** pushes to feature branches (`claude/*`, `feature/*`, `staging`).
- **GitHub branch protection** on `live-stable` and `main` is a precondition – no direct push, PR + review required. SiteSync trusts that.

### Recommended repo layout
```
main           ← canonical development branch (PR target)
live-stable    ← currently deployed, protected
staging        ← optional pre-prod test branch (own SiteSync setup if needed)
claude/*       ← agent-generated proposals
feature/*      ← manual feature branches
```

### Rollback strategy
- Every successful deploy records `branch + commit SHA + commit title` in the switch history.
- *"Rollback"* in the Recent deploys table = one-click switch back to that exact branch + commit (the deploy resolves the tree via `getTreeByCommit`, not branch HEAD).
- Optional: pre-deploy snapshot (tar.gz of `/site/`) for disaster recovery. The first deploy ever recorded (the `(initial)` row) gets a *Restore snapshot* action when its snapshot is still on disk – useful for reverting to whatever `/site/` looked like before SiteSync first touched it.

---

## Architecture

### Standalone, with optional GitSync token fallback
- `'requires' => 'ProcessWire>=3.0.0'` – no hard dependency on GitSync.
- Both modules install side by side without conflicts.
- Own webhook endpoint (`/sitesync-webhook/`), own permission (`sitesync`), own config.

When GitSync is installed and has a token configured, an opt-in `use_gitsync_token` flag lets SiteSync fall back to that token when its own field is empty. The config form's bidirectional toggle hides the token field once the fallback is active. Token precedence: own token > GitSync fallback > anonymous (subject to GitHub's 60 req/h unauthenticated limit).

### File layout
```
SiteSync/
├── SiteSync.module.php       Process class – admin UI, webhook handler, install scaffold
├── SiteSyncConfig.php        ModuleConfig – defaults, inputfields, GitSync-toggle JS
├── SiteSyncGitHub.php        REST-only GitHub client (~750 lines)
├── SiteSyncDeploy.php        Deploy engine – deploy(), previewDeploy(), restoreSnapshot()
├── README.md
├── SITESYNC_CONCEPT.md       this file
├── CLAUDE.md                 dev-time instructions for working on the module
├── agent-templates/          AGENTS.md / CLAUDE.md templates to ship to consuming PW sites
└── LICENSE                   MIT
```

### Admin UX
- *Setup → SiteSync* – main page.
- **Branches table** – branch name, last commit (linked, short SHA + subject), date, status badge, action (*Switch* / *Sync now* / *(current)*).
- **Recent deploys table** – when, commit (short SHA + subject), source (manual / webhook / rollback), snapshot, action (Rollback / Restore snapshot for the initial row).
- **Webhook credentials modal** – payload URL + auto-generated secret, copy-on-click.
- **Status badges** – active (green), updates available (orange), not deployed (orange). Lightning-bolt icon when webhook auto-deploy is wired up.
- **Banners** – red banner when a webhook delivery was held back due to local conflicts; warning banner when the post-deploy `modules->refresh()` raised. Both clear on the next successful deploy.
- **Path-filter editor** under *Settings → Path Filters*.

---

## Config fields (`SiteSyncConfig.php`)

| Field | Type | Default | Purpose |
|---|---|---|---|
| `github_token` | text | `''` | GitHub Personal Access Token (fine-grained, Contents: read). |
| `use_gitsync_token` | bool | `false` | When enabled and GitSync is installed: use GitSync's `github_token` as fallback if our own is empty. |
| `repo_url` | text | `''` | GitHub repo URL (`https://github.com/owner/repo`). |
| `active_branch` | text | `''` | Currently deployed branch. Set by Switch actions. |
| `webhook_secret` | text | `''` | HMAC secret for the webhook (auto-generated at install). |
| `auto_deploy_on_push` | bool | `true` | When `false`, the webhook is notification-only – every deploy is a manual Switch. |
| `protected_branches` | textarea | `live-stable\nmain\nproduction` | Branches whose Switch requires an extra confirmation. |
| `path_allowlist` | textarea | (see below) | Glob patterns relative to `/site/`. Only matching paths are synced. |
| `path_denylist` | textarea | (see below) | Glob patterns. Always excluded, even if the allowlist matches. |
| `pre_deploy_hook` | text | `''` | Optional: PHP file (relative to `/site/`) run before the mutation phase. |
| `post_deploy_hook` | text | `''` | Optional: PHP file run after writes (typical use: trigger RockMigrations, clear external caches). |
| `enable_snapshots` | bool | `true` | Create tar.gz of templates / modules / classes before each Switch. |
| `snapshot_retention` | int | `5` | Number of snapshots to keep. |

### Default allowlist
```
templates/**
modules/**
classes/**
content/**
RockMigrations/**
ready.php
init.php
finished.php
*.php
```

`content/**` covers the editorial-content seed convention; `RockMigrations/**` covers the schema migration files. Both directories are scaffolded by SiteSync on install (see *Install scaffolding* below).

### Default denylist (always active)
```
assets/**
config.php
config-*.php
install.php
.htaccess
sessions/**
logs/**
cache/**
backups/**
```

---

## Deploy engine (`SiteSyncDeploy.php`)

### Tracked sync (not a mirror)

SiteSync is **not** a plain mirror. It maintains a per-installation persisted set of "managed paths" (`site/assets/cache/SiteSync/managed-files.json`), an associative mapping `{"path": "blob-sha", ...}`. A file counts as managed once SiteSync has actively written it (a `toUpdate` step) **and** it's still present in the deployed branch. The stored SHA is the blob SHA SiteSync last wrote.

Consequences for the diff:

- `toUpdate` – branch paths that are missing locally or whose blob SHA differs.
- `toDelete` – only paths that (a) are in the managed set, (b) exist locally, and (c) are no longer in the branch. Files SiteSync never wrote – hand-installed modules, operator-edited templates, helpers created by third-party modules – stay untouched.
- `conflicts` (preview only) – paths in `toUpdate` whose local SHA matches neither the branch SHA nor the SHA stored in the managed set. This signals a local edit to a tracked file that the deploy would overwrite. The preview page renders these in a yellow warning panel asking the operator to push the local change first.
- After every successful deploy, the managed set is rewritten as `(previously_managed ∩ remote_files) ∪ paths(toUpdate)`, each entry carrying the current branch SHA. Paths removed from the branch drop out as well.

Migration behaviour: when there's no `managed-files.json` yet (fresh install or after deleting `site/assets/cache/SiteSync/`), the set starts empty – clean slate. The first deploy after that point deletes nothing; everything pre-existing is treated as unmanaged. Only files SiteSync actively writes from that deploy on become managed.

### Atomic deploy algorithm

```
1. Acquire lock (flock on /site/assets/cache/SiteSync/.lock)
   → if held: bail out ("deploy in progress")
2. Fetch remote tree (by branch HEAD, or by exact commit SHA for SHA-pinned
   switches and rollbacks). Capture the commit message for history.
3. Build filtered remote file map (allowlist + denylist + hardcoded protected;
   strip an auto-detected `site/` subpath when the repo root is the PW install
   root rather than /site/ contents).
4. Build local file map (same SHA algorithm as GitHub – git blob hash).
5. Diff: toUpdate = remote-vs-local, toDelete = managed ∩ local − remote.
6. guardDestructiveDeploy: abort if 0 updates and ≥5 deletes, or if >50 % of
   local files would be deleted (catches misconfigured repo_url / path filters).
7. Create snapshot (tar.gz of all currently allowlisted paths) – if enabled.
8. Run pre-deploy hook (if configured).
   Failure here aborts the deploy BEFORE any mutation. Snapshot is preserved.
9. Atomic write – pass 1: download every blob to <final>.sitesync-tmp.
   Any failure cleans up all tmp files; no /site/ mutation has happened.
10. Atomic write – pass 2: rename each tmp → final (POSIX-atomic).
    Refuse to rename over a symlink (would silently replace it with a regular
    file).
11. Apply deletions (only paths in toDelete; filters were already enforced
    upstream).
12. Remove empty directories (only within deleted paths).
13. Persist deploy state – active_branch, last_commit_sha, switch history with
    commit title, managed-files set. Done before the next DB call so a
    connection drop during a long deploy doesn't leave files mutated but state
    stale.
14. Run modules->refresh(). Failures here (third-party hooks raising on missing
    files) are logged but do NOT roll back the deploy – file state is final.
15. Run post-deploy hook (if configured). Same: logged on failure, does not
    fail the deploy.
16. Release lock.
```

### Hard-coded protected paths

Defined as class constants on `SiteSyncDeploy`:

- **PW bootstrap** – `templates/admin.php`, `config.php`, `config-*.php`, `install.php`, `.htaccess`.
- **Secret-bearing files** – `.env`, `.env.*` (e.g. `.env.local`, `.env.production`), `.htpasswd`.
- **SiteSync itself** – `modules/SiteSync/`. Without this self-preservation rule a deploy of a branch lacking SiteSync would delete the running module mid-flight.

These rules apply regardless of user config; no admin field can disable them.

### Symlinks

Skipped at both ends:
- `buildLocalFileMap` skips `is_link()`.
- `deploy()` / `previewDeploy()` skip remote tree entries with `mode === "120000"` (git symlinks).
- The atomic-write loop additionally refuses to rename over an existing symlink, with a clear error message.

Writing a git symlink as a regular file would silently turn an indirection into a text file containing the target path.

### Rollback and SHA pinning

The Recent deploys table renders a *Rollback* action per past deploy. The same SHA-pinning mechanism drives the preview → confirm step of a normal switch: the preview page emits a hidden `preview_sha` (40-hex) input, which `___executeSwitch` validates and passes as the third argument to `deploy()`. That resolves the tree via `getTreeByCommit()` rather than refetching branch HEAD, so a push between preview and confirm cannot silently deploy a different commit than the one the operator reviewed.

`restoreSnapshot()` (triggered by the *Restore snapshot* action on the initial deploy row) extracts the tar.gz back into `/site/` and rebuilds the managed-files set from the restored contents, so the next preview shows clean state instead of flagging every restored path as a local conflict.

---

## Webhook flow

### Endpoint: `/sitesync-webhook/`

- Reacts only to pushes on the **configured** repo.
- Auto-deploys **only** when `ref` == `active_branch` AND `auto_deploy_on_push == true`.
- Pushes to other branches: HTTP 200 + log entry, no deploy.

### Hold-back on local conflicts

Before any auto-deploy the handler runs `previewDeploy()` and inspects the `conflicts` set. If at least one tracked file on the server changed locally between the previous deploy and now, the auto-deploy is **refused**:

- HTTP 409 to GitHub, JSON body lists the conflict paths.
- Log entry: *"Held back …: N tracked file(s) modified locally"*.
- Persistent state in `webhook_held_back` (timestamp, branch, commit SHA, paths).
- Red banner in the admin pinpointing the commit, branch, affected paths (collapsible), and the action: *"Push your local changes to the branch, then click Sync now"*.
- `webhook_held_back` clears automatically when either (a) a manual deploy succeeds, or (b) the next webhook push passes the conflict check and mutates successfully.

A hotfix applied directly on the server can't be silently overwritten by a later push.

### Security

- HMAC-SHA256 verification via `X-Hub-Signature-256`. Missing or invalid signature: HTTP 403.
- Module-level rate limit – at most one deploy per 30 seconds per branch – absorbs push storms.
- Pre-flight conflict check (see hold-back above) gates every auto-deploy.

---

## Install scaffolding

`___install()` performs five best-effort writes:

1. **Webhook secret.** Auto-generated 32-byte hex string written to `webhook_secret` if empty.
2. **`site/content/` directory.** Created with a `.gitkeep` if absent.
3. **`site/migrate.php`.** Created with a thin dispatcher that `require_once`s every PHP file under `site/content/`. The path is what typical PW migration engines (notably RockMigrations) watch by default, so a site that has one of those installed picks the seeds up automatically; without one, the file is dormant.
4. **`site/RockMigrations/` directory.** Created with `fields/`, `templates/`, `roles/`, and `permissions/` subdirectories, each holding a `.gitkeep`. RockMigrations itself reads from these paths but does not create them, so without this scaffold the operator would need to mkdir them by hand before saving the first config file.
5. **`AGENTS.md` and `CLAUDE.md` at the PW installation root.** Copied from `agent-templates/`, only if no file with that name already exists.

All writes are idempotent – pre-existing files / directories are left untouched, so re-installing the module on a populated site doesn't overwrite operator content.

---

## Logging and state

- Every deploy decision lands in PW's `sitesync` log channel (`sitesync.txt`). When debugging an unexpected hold-back, rate-limit refusal, or path mismatch, that file is the first stop.
- Module state – `active_branch`, `last_commit_sha`, `last_synced`, `switch_history`, `webhook_held_back`, `last_refresh_error` – lives in PW's modules config alongside the user-editable settings. The hidden state inputfields at the bottom of the config form keep them round-tripping.
- The deploy cache lives in `site/assets/cache/SiteSync/`: the `.lock` file, snapshots, and `managed-files.json`. Deleting the directory resets SiteSync's view of the world without uninstalling the module – useful during dev iteration on tracked-sync logic.

---

## Known limitations

- **File ≠ database.** PW fields, templates, and the page tree live in the DB. SiteSync only syncs files. Combine with RockMigrations for end-to-end schema deploys.
- **GitHub tree-API limit** (100k entries). Beyond that the API truncates and `getTree` raises with a hint to tighten the allowlist or move heavy directories out of the deploy repo.
- **Concurrent pushes** during an active deploy are blocked by the lock; the second invocation bails with *"deploy in progress"* – no queueing.
- **`assets/`** diverges between dev and production (uploads, sessions, cache). Excluded by design.
- **Self-update** (SiteSync deploying itself when it lives under `site/modules/`) works thanks to the hard-protected self-preservation rule, but the operator may need a page reload after the deploy.

---

## License

MIT.
