# 0002 — Schema changes go through a numbered, forward-only ladder

- **Status:** Accepted (2026-12-06). Audit 2026-12-05, finding 17.

## Context

Every class created its own tables at runtime with `CREATE TABLE IF NOT EXISTS` and `ALTER TABLE ADD COLUMN` inside an `ensure()` method. Nothing listed the schema as a whole, so two deployments could differ silently, and the schema could not be reviewed in a pull request.

## Decision

- `db/migrations/NNNN_what_it_does.php` files return `['up' => fn (PDO $main, PDO $ngv, string $driver)]`.
- Each one is applied once, in order. `schema_migrations` records each migration with its checksum.
- `0001_baseline` is the schema as it stood on 2026-12-06.
- Migrations only add: tables, columns, indexes. A migration never drops or renames anything in the release that stops using it. Removal comes in a later release, once no kept release (see 0004) reads it.
- Migrations run in two places:
  - at deploy (`tools/deploy.sh` runs `php tools/migrate.php up` before switching);
  - on every cron tick, as a catch-up.
- `ensure()` methods stay as the safety net for older installs. The drift test (`tests/migrations.test.php`) builds a database from the ladder, runs every `ensure()` on top, and fails, naming the item, if any table or column appears that the ladder lacks.

## Consequences

- **Rollback is code-only.** It works because an older release ignores columns it does not know about. A migration that drops or renames something breaks rollback; that is why it is not allowed.
- **A migration that has run is never edited.** The checksum stops the ladder, and `health.php` reports `needs_attention`. Fix forward with a new number.
- **Adding a column means two edits:** the migration, and the class's `ensure()`, which stays the safety net. The drift test fails if you add only the `ensure()`.
