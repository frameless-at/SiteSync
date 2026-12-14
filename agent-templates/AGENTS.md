# AGENTS.md

Instructions for AI coding agents (Claude Code, Cursor, OpenAI Codex, etc.) working on a ProcessWire site whose `/site/` directory is deployed via [SiteSync](https://github.com/frameless-at/SiteSync).

This file is a template shipped with SiteSync. On install, SiteSync copies it to the ProcessWire installation root as `AGENTS.md` (only if no file with that name exists there yet, so a hand-written version is never overwritten). Commit the resulting file with the rest of the site repository and agents will pick it up automatically.

## What this site is

A ProcessWire 3.x site (PHP 8.x) whose `/site/` directory is **deployed from a GitHub branch by SiteSync**. SiteSync writes files into `/site/` on every Switch / Sync now action in the admin and on matching webhook deliveries. See *Setup → SiteSync* in the PW admin for the currently active branch.

Schema (fields, templates, roles, permissions) and bootstrap content come into the database via [RockMigrations](https://github.com/baumrock/RockMigrations), which reads from `site/RockMigrations/` and `site/content/`. SiteSync is the file transport; RockMigrations applies the schema and the seeds after every deploy. SiteSync scaffolds both directories on install.

## Branch discipline (hard rule)

**The actively deployed branch is a protection zone. Never push to it directly.**

- All work goes on **feature branches**: `claude/<task>`, `feature/<name>`, or a name the user specifies.
- **The history is one chain.** A new branch starts from the branch that is currently
  active, unless the operator names a different base. Branches continue one another;
  they are not parallel lines of work that later converge.
- **Nothing has to be merged anywhere to go live.** The active branch's tree *is* the
  deployed site, so there is no target branch to reach and no merge step. Never report
  "not merged into `main`" as an open item or a risk - on a single-operator repo `main`
  may hold nothing but the initial commit. Git here is the tool SiteSync uses as a
  backup and rollback store.
- **Open a pull request only when the operator asks for one.** On a repo other people
  review, a PR is a useful place to read the diff; on a private single-operator repo it
  has no reader. Either way it is never a step the deploy needs. Ask before assuming.
- A pushed feature branch surfaces in SiteSync's Branches list as *"updates available"* / *"not deployed"*. The operator decides when (and whether) to Switch.
- Webhook auto-deploy fires **only** when the push goes to the active branch and `auto_deploy_on_push` is enabled. Until the operator switches to your branch, your work has no production effect.

Pushing automation commits to the active or protected branch is a deploy event in disguise. Even with GitHub branch protection in place, agents must not attempt it.

## Workflow rules

- **Ask before you build.** If the request is ambiguous (which template, which field type, which side, which behaviour), ask one focused clarifying question. Do not silently pick a "reasonable default".
- **Plan first for non-trivial work.** 3+ files, schema changes, new hooks, content migrations — write a short plan, get approval, then execute.
- **Make changes minimal.** Touch only what the task requires. No drive-by refactors. Prefer deletions over additions.
- **Root cause over band-aid.** If a fix only masks the symptom, say so and propose the real fix.

## Language and style for code

- Code, identifiers, commit messages, and inline comments: **English**.
- User-facing strings (admin labels, frontend output) follow the site's locale – do not translate without asking.
- Default to no comments. Add one only when the WHY is non-obvious – a hidden constraint, a workaround for a known PW or library quirk. Never describe WHAT the code does; let identifiers carry that.
- No em dash (—). Use en dash (–) for parenthetical breaks.

## ProcessWire conventions

- **Namespace.** Every PHP file under `/site/` starts with `namespace ProcessWire;`.
- **API access by scope:**
  - In template files (`/site/templates/*.php`): the Functions API – `pages()`, `page()`, `config()`, `user()`, `session()`, `wire()`, `urls()`.
  - In classes and modules: `$this->wire()->pages`, `$this->wire()->config`, etc. Never bare `$pages`.
  - In hooks: `$event->wire()->pages`.
- **No hardcoded admin paths.** Use `$config->urls->admin`, never `/processwire/` or other literals.
- **Explicit output formatting.** Prefer `$page->getUnformatted('field')` / `getFormatted('field')` over `$page->field` when formatting state matters – referenced pages, fields rendered through a templating layer.
- **Selectors.** Use ProcessWire selector syntax (`$pages->find("template=foo, parent=/bar/, sort=-created")`), not raw SQL. Drop to `$database` only when there's no API equivalent.
- **Images.** Always render through `size()`, `width()`, or `height()`. Never reference an original in frontend output. Respect `$config->imageSizerOptions`.
- **`Pageimage` vs `Pageimages`.** An image field with `maxFiles = 1` returns a `Pageimage` (or null) directly, not a `Pageimages` collection. Guard defensively when either shape is possible:
  ```php
  $img = $page->blog_image;
  if ($img instanceof Pageimages) $img = $img->first();
  $thumb = $img instanceof Pageimage ? $img->size(800, 450) : null;
  ```
- **Hooks.** Prefer `addHookAfter()` / `addHookBefore()` registered in `/site/ready.php` or a dedicated autoload module. Document the hook target and intent.
- **PHPDoc for variables.** `/** @var Page $page */` inside template / include files where the variable origin is not obvious – helps both IDE and agent.

## Schema via RockMigrations

Fields, templates, roles, and permissions are declared as config files under `site/RockMigrations/`. RockMigrations applies them after every SiteSync deploy.

```
site/RockMigrations/
├── fields/<field_name>.php
├── templates/<template_name>.php
├── roles/<role_name>.php          (optional)
└── permissions/<perm_name>.php    (optional)
```

Hard rules:

- **File format.** Each file is `<?php namespace ProcessWire; return [ ... ];` – a config array, nothing else.
- **Names are `snake_case`.** Filename matches the resulting field / template / role / permission name.
- **Field arrays must include `'type'`.** Everything else is type-specific (`label`, `rows`, `inputfieldClass`, `maxFiles`, `dateOutputFormat`, …).
- **Template arrays** can declare: `fields`, `parentTemplates`, `childTemplates`, `noChildren`, `noParents`, `tags`, `icon`, `sortfield`, `noSettings`, `pageClass`.
- **No imperative API.** Don't call `$rm->createField(...)` or `$modules->get(...)->save(...)` from `ready.php` or anywhere else. Config files are the only source of truth – RockMigrations applies them.

### Field reuse (hard rule)

Before adding a new field, list `site/RockMigrations/fields/` and reuse what's already there. `title`, `images`, existing custom fields – bring them along on new templates instead of minting parallel duplicates. A new field is justified only when the requirement genuinely can't be served by what's already there.

## Content seeds and editorial patches

`site/content/*.php` holds idempotent page seeds and versioned content patches. The `site/migrate.php` dispatcher `require_once`s them in alphabetical order; RockMigrations watches that path so changes apply after each deploy.

Conventions:

- **`00-*` – bootstrap pages.** Index pages, parent structures the site needs to exist. Idempotency guard at the top:
  ```php
  $existing = pages()->get("template=blog_index, parent=/, include=all");
  if ($existing && $existing->id) return;
  ```
- **Regular seeds** – first articles or structural content. Same idempotency guard.
- **`99-patch-<name>-v<n>.php` – editorial patches.** Gated on a cache key so they run exactly once:
  ```php
  <?php namespace ProcessWire;

  $cache = wire()->cache;
  $key   = 'patch_blog_title_v1';
  if ($cache->get($key)) return;

  $blog = wire()->pages->get("template=blog_index, name=blog, include=all");
  if (!$blog->id) return;

  $blog->of(false);
  $blog->title = 'Overview';
  $blog->save();

  $cache->save($key, 'done', WireCache::expireNever);
  ```
  Bump the `_v1` suffix to `_v2` if the patch needs to re-run.

### Content lifecycle

- **Schema → repo** (RockMigrations config files).
- **Bootstrap content → repo** as idempotent seeds in `site/content/`.
- **Ongoing editorial work → PW admin.** The database is the source of truth. Idempotent seeds skip on subsequent deploys, so admin edits are never overwritten by a redeploy.
- **Versioned content patches** only when a textual change really needs to travel with the repo.

## Security

- **CSRF.** Never bypass `$session->CSRF` on POST endpoints.
- **Never** expose `$config`, raw `$input`, or unsanitized GET/POST to templates.
- **Sanitize every external input.** Pick the narrowest sanitizer: `pageName`, `int`, `email`, `text`, `textarea`, `selectorValue`, etc.
- **Permissions.** Check with `$page->editable()`, `$page->viewable()`, or `$user->hasPermission('name')`. Never roll your own role check.

## Things not to do

- Don't introduce npm/webpack/Vite or other build steps unless the user explicitly asks. ProcessWire sites are server-rendered.
- Don't invent fields, templates, or pages that don't exist. Verify with the matching RockMigrations config file or with `$fields->get()` / `$templates->get()` / `$pages->get()`.
- Don't refactor code that wasn't part of the request.
- Don't produce code with `TODO` placeholders or `// implement later`. Finish it or stop and ask.
- Don't push to the active SiteSync branch (see branch discipline above).
- Don't modify `/site/config.php`, `/site/.htaccess`, secret-bearing files (`.env`, `.env.*`, `.htpasswd`), or `/site/modules/SiteSync/`. SiteSync hard-protects these – a deploy will skip them silently regardless of any path filter.
- Don't bypass RockMigrations with imperative migration code. Config files only.

## Per-task loop

1. **Understand.** Re-read the request. Clarify if ambiguous.
2. **Plan.** For non-trivial work, draft and get approval.
3. **Edit.** Touch only what the task needs.
4. **Commit.** English, focused on the WHY.
5. **Push** to your feature branch. No PR and no merge unless the operator asked for one.
6. **Report.** Short – commit SHA, paths touched, 1–3 sentences on what conceptually changed.

## Reference

- This file (`AGENTS.md`) – agent instructions.
- `CLAUDE.md` – Claude Code-specific addendum (defers to this file for project conventions).
- `site/RockMigrations/` – schema config files.
- `site/content/` – page seeds and editorial patches.
- `site/migrate.php` – content-seed dispatcher (scaffolded by SiteSync on install).
- SiteSync admin (*Setup → SiteSync*) – active branch, recent deploys, path filters, webhook status.
- SiteSync repository: https://github.com/frameless-at/SiteSync – architecture in `SITESYNC_CONCEPT.md`.
