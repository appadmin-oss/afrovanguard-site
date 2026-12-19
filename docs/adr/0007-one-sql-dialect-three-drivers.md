# 0007 — Write SQLite DDL; translate for MySQL and Postgres

- **Status:** Accepted. See `docs/db-portability.md`.

## Context

The site runs on SQLite (shared hosting, tests), on MySQL (cPanel) and on Postgres (cloud).

## Decision

- Schema SQL is written once, in SQLite's dialect, and run through `Database::execSchema()`. It translates the DDL per driver (`translateDDL`) and treats "already exists" errors as benign.
- Runtime SQL sticks to the common subset, and uses the helpers where the drivers differ: `Database::insertIgnore`, `nowExpr`, `Migrator::q`.
- CI runs the suite on SQLite and again against a real MySQL.

## Consequences

- No `;` inside a DDL literal or comment, because `execSchema` splits on `;`. The migration dump strips comments for this reason.
- A feature that needs one driver's special syntax needs a branch for each driver and a test on each.
