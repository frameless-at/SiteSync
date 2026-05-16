# CLAUDE.md

Claude Code-specific addendum. **Read `AGENTS.md` first** – it holds the project conventions, branch discipline, schema/content patterns, and ProcessWire idioms that apply to every agent working on this site.

## Tool use

- Prefer the dedicated tools (`Read`, `Edit`, `Write`) over `cat`/`sed`/`echo` via `Bash`. They produce cleaner diffs and require fewer permission prompts.
- For broad codebase exploration use the `Agent` tool with the `Explore` subagent – faster and keeps the main context lean.
- Run any destructive `Bash` (delete, force-push, `reset --hard`) only after explicit user confirmation.

## State you have available

- *Setup → SiteSync* in the PW admin surfaces the currently active branch, last commit SHA, and the recent deploys table. When the user references "current state" or "what's live", reach for that first.
- The SiteSync log channel (`sitesync.txt` in `site/assets/logs/`) records every deploy decision and is the first stop for unexplained held-back webhooks or rate-limit refusals.
- `site/assets/cache/SiteSync/managed-files.json` is SiteSync's record of which paths it has previously written. A path missing from this file is considered unmanaged and won't be deleted by a deploy.
