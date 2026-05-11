# CLAUDE.md – ProcessWire Development

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project context

ProcessWire 3.0.247+ site/module. PHP 8.x. Bootstrap 5. No WordPress, no page builders other than RepeaterMatrix-based custom solutions.

Run `php index.php --at-eval '...'` (or via DDEV: `ddev exec php index.php --at-eval '...'`) for live API access if AgentTools is installed.

## Workflow rules

- **Ask before you build.** If the request is ambiguous (which side, which behavior, which template, which field type), ask one focused clarifying question. Do not guess. Do not pick a "reasonable default" silently.
- **Plan first for any non-trivial task** (3+ files, schema changes, hooks, migrations). Write the plan, get approval, then execute.
- **Make changes minimal.** Touch only what's required. Prefer deleting lines over adding them. No drive-by refactors.
- **Root cause over band-aid.** If a fix only masks the symptom, say so and propose the real fix.

## Language & style

- All code, docblocks, and inline comments in **English**.
- User-facing strings (admin labels, frontend output) follow the project's language – do not translate without asking.
- No em dash (—). Use en dash (–) for parenthetical breaks.

## ProcessWire conventions

- **Namespace:** every PHP file starts with `namespace ProcessWire;`.
- **API access by scope:**
  - Functions API in template files: `pages()`, `page()`, `config()`, `user()`, `session()`.
  - Inside classes/modules: `$this->wire()->pages`, never bare `$pages`.
  - Inside hooks: `$event->wire()->pages`.
- **No hardcoded admin paths.** Use `$config->urls->admin`, never `/processwire/` or similar literal strings.
- **Explicit output formatting:** prefer `$page->getUnformatted('field')` / `getFormatted('field')` over `$page->field` when the formatting state matters (especially for referenced pages or fields rendered through Latte/templating).
- **Selectors:** use ProcessWire selector syntax (`$pages->find("template=foo, parent=/bar/")`), not raw SQL. Only drop to `$database` when there's no API equivalent.
- **Images:** always run through `size()`, `width()`, or `height()` – never reference originals in frontend output. Respect `$config->imageSizerOptions`.
- **Hooks:** prefer `addHookAfter()` / `addHookBefore()` in `ready.php` or a dedicated autoload module. Document the hook target and intent.
- **PHPDoc for IDE/agent context:** `/** @var Page $page */` inside template/include files where the variable origin is not obvious.

## Module development

- Module class names match the filename: `MyModule.module.php` → `class MyModule`.
- `getModuleInfo()` returns `version`, `summary`, `requires`, `autoload`, `singular` as needed.
- Config schema via `ModuleConfig` class extending `ModuleConfig`, not legacy arrays.
- Install/uninstall logic in `___install()` / `___uninstall()` – clean up fields, templates, pages, and cache on uninstall.
- Module files outside the module dir are forbidden – everything under `/site/modules/MyModule/`.

## Security

- Never bypass `$session->CSRF` checks on POST endpoints.
- Never expose `$config`, raw `$input`, or unsanitized GET/POST to templates.
- Use `$sanitizer` for every external input. Pick the narrowest sanitizer that fits (`pageName`, `int`, `email`, `text`, `textarea`, `selectorValue`).
- Permissions are checked with `$page->editable()`, `$page->viewable()`, or `$user->hasPermission('name')` – never roll your own role checks.

## Things not to do

- Do not introduce npm/webpack/Vite build steps unless explicitly requested. ProcessWire sites here are server-rendered.
- Do not invent fields, templates, or pages that don't exist – verify with `$fields->get()`, `$templates->get()`, `$pages->get()` first.
- Do not refactor code that wasn't part of the request.
- Do not produce code with `TODO` placeholders or `// implement later`. Either finish it or stop and ask.

## When unsure

Ask. One question is cheaper than a wrong implementation.

## What this is

A ProcessWire **Process module** that deploys `/site/` from a GitHub branch. One PW installation maps to one GitHub repo (1:1). Companion to — but independent of — [GitSync](https://github.com/frameless-at/gitsync) (which is n:n for module repos). No build step, no test suite, no Composer dependencies; everything is plain PHP that PW autoloads when the module is installed under `/site/modules/SiteSync/`.

`SITESYNC_CONCEPT.md` (in German) is the authoritative design document, including the rationale for tracked-sync, the deploy algorithm, the webhook hold-back behaviour, and the resilience decisions in Phase 5. Read it before changing deploy semantics.

## Files (the only four that matter)

- **`SiteSync.module.php`** — the `Process` class. Owns the admin UI (`___execute`, `___executeSwitch`, `___executeRollback`, `___executeRestore`), the webhook HTTP handler (`init()` → `checkWebhookRequest()` → `handleWebhookRequest()`), token resolution, and the held-back-webhook banner state. Renders directly to HTML strings — no template files, no JS bundle.
- **`SiteSyncDeploy.php`** — the deploy engine. `deploy()`, `previewDeploy()`, `restoreSnapshot()`. Everything that mutates `/site/` lives here. Holds the lock file, the path filter, the hardcoded protection list, and the managed-files tracker.
- **`SiteSyncGitHub.php`** — REST-only GitHub client. No `git` binary, no working copy on the server. Methods of note: `getBranchRaw`, `getTree`, `getTreeByCommit` (the rollback / SHA-pinning path), `downloadBlob`, `apiRequest` (the auth-error-message logic for HTTP 401 vs 403 lives here).
- **`SiteSyncConfig.php`** — `ModuleConfig` subclass. Source of truth for defaults; also wires the `use_gitsync_token` checkbox + the inline-JS bidirectional toggle that hides the token field when the fallback is active.

## Architecture invariants

These are not stylistic preferences; the module relies on them:

1. **Tracked sync, not mirror.** `site/assets/cache/SiteSync/managed-files.json` maps every path SiteSync has ever written → the blob SHA it wrote. Deletion is only allowed for `managed ∩ local − remote`. Hand-installed modules, hand-written templates, files created by third-party modules stay untouched indefinitely. When changing diff logic in `SiteSyncDeploy::deploy()`, do not bypass this set.

2. **Hardcoded protected paths cannot be disabled by user config.** Defined as class constants on `SiteSyncDeploy` (`HARDCODED_PROTECTED`, `HARDCODED_PROTECTED_FILE_PREFIXES`, `HARDCODED_PROTECTED_PREFIXES`). Covers PW bootstrap (`templates/admin.php`, `config.php`, …), secret-bearing files (`.env`, `.env.*`, `.htpasswd`), and `modules/SiteSync/` itself — without the self-preservation rule a deploy of a branch lacking SiteSync would delete the running module mid-flight. Any new "always-protected" rule belongs in those constants, never in user-editable config.

3. **Atomic write = tmp + rename, in two passes.** Pass 1 downloads every blob to `<final>.sitesync-tmp` (failure here cleans up everything, no `/site/` mutation). Pass 2 renames each tmp → final (POSIX-atomic). Pre-deploy hook runs *between* the diff and pass 1, so a hook failure aborts before any mutation. Post-deploy hook runs after pass 2; its failure is logged but does not fail the deploy. Don't reorder these phases.

4. **Lock file gates concurrency.** `site/assets/cache/SiteSync/.lock`, exclusive non-blocking `flock()`. The webhook rate-limiter (30s/branch in `SiteSync::acquireWebhookRateLimit`) is an *additional* suppressor for push storms — not a substitute for the lock.

5. **Repo subpath auto-detection.** `detectRepoSubpath()` strips a `site/` prefix when the repo root is the PW installation root rather than `/site/` contents. Both layouts are supported transparently; don't hard-code one.

6. **SHA pinning for preview → confirm.** The preview page emits a hidden `preview_sha` (40-hex). `___executeSwitch` passes it as the third arg to `deploy()`, which resolves the tree via `getTreeByCommit()` instead of refetching branch HEAD. Same mechanism powers rollback.

7. **Webhook hold-back on local conflicts.** Before a webhook auto-deploy, the handler runs `previewDeploy()` and refuses with HTTP 409 if any tracked file has a local-only change (`conflicts` set non-empty). The held-back state persists in `webhook_held_back` and is rendered as a red banner until a manual switch / sync-now succeeds, which calls `clearHeldBackWebhook()`. Don't add code paths that silently overwrite a held-back conflict.

8. **Symlinks are skipped at both ends.** `buildLocalFileMap` skips `is_link()`; `deploy()`/`previewDeploy()` skip remote tree entries with `mode === "120000"`. The atomic-write loop additionally refuses to rename over a symlink. Writing a git symlink as a regular file would silently turn an indirection into a text file containing the target path — never reintroduce that behaviour.

9. **`guardDestructiveDeploy` is the seatbelt.** Aborts when a deploy has 0 updates + ≥5 deletes, or would delete >50% of local files. Catches misconfigured `repo_url`, wrong path filters, etc. Don't add bypasses to it for "expected" mass-delete scenarios; investigate the diff instead.

10. **Token resolution: own > GitSync fallback > anonymous.** `SiteSync::resolveGitHubToken()`. Own `github_token` always wins when non-empty. The `use_gitsync_token` fallback only fires when GitSync is installed and the own token is empty. Unauthenticated requests still work but hit GitHub's 60 req/h limit.

## Branch discipline (hard rule for any code change in this repo)

The module is built to deploy itself — `modules/SiteSync/` lives inside `/site/`. Pushes from automation (including any code change you make here) go to **feature branches** (`claude/<task>`, `feature/<name>`), **never** directly to `live-stable` or `main`. GitHub branch protection on those names is assumed. Violating this means the deployed site auto-pulls unreviewed code on the next webhook delivery.

## Running / iterating

- No build, no tests. To exercise changes: install the module in a real ProcessWire 3.0+ site (copy or symlink into `/site/modules/SiteSync/`, then Modules → Refresh → Install). The admin lives at **Setup → SiteSync**.
- Logs land in PW's `sitesync.txt` log channel (`$this->wire('log')->save('sitesync', …)` throughout). The webhook handler writes every decision branch there — when debugging an unexpected hold-back / rate-limit / mismatch, that file is the first stop.
- Module state (active branch, last commit SHA, switch history, held-back webhook) is persisted in PW's modules config — same store as user-editable settings, see `SiteSyncConfig::getDefaults()` for the full list. The "hidden state fields" block at the bottom of `getInputfields()` keeps them round-tripping through the config form.
- Snapshots and the managed-files tracker live in `site/assets/cache/SiteSync/`. Deleting that directory resets SiteSync's view of the world (clean-slate behaviour) without uninstalling the module — useful when iterating on tracked-sync logic on a dev box.
