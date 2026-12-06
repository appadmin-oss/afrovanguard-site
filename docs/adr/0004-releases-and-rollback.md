# 0004 — Deploy as kept releases behind an atomic symlink; health-gated

- **Status:** Accepted (2026-12-06). Audit 2026-12-05, finding 19.

## Context

Deploys were a `git pull` in the live folder. A bad pull left the site half-updated, and the only way back was another pull.

## Decision

- `tools/deploy.sh` builds each release in its own folder, `releases/<time>-<sha>`.
- Everything that must outlive a release is linked in from `shared/`: secrets, SQLite files, uploads and private data.
- Before switching, it runs a boot check and the migrations. It then swaps `current` atomically (a rename) and runs a health check. If the health check fails, it switches straight back.
- It keeps the newest `AV_DEPLOY_KEEP` releases (at least 2).
- `tools/deploy.sh rollback` is one command.
- `health.php` is the single signal used by the deploy, the outside monitor and GitHub's scheduled check. It reports `ok`, `schema` and `cron`.

## Consequences

- The document root must point at `current/`. Setting this up is a one-time job on the host (`DEPLOY.md`).
- Rollback depends on forward-only migrations (0002).
- Anything written inside a release folder is lost at the next deploy. Writable paths belong in `shared/`, so add any new one to `SHARED=(…)` in the script.
