# 0090 — A renumbered migration keeps its ledger row

**Status:** Accepted · 2026-12-19

## Context

On 2026-12-19, `claude/gracious-maxwell-qkwzg1` was merged into this branch (P86). Its migrations 0039–0042 clashed with ours. They were renumbered to 0046–0049 (`expression_hero`, `member_picks`, `goal_steps`, `cac_onsite`), and comments in them were updated.

Any server that ran that branch before the merge has these migrations recorded in `schema_migrations` under 0039–0042. Our 0039–0042 (`course_schedule`, `past_work`, `evidence_default`, `past_work_partners`) then look like migrations that were edited after they ran. `Migrations::up()` refuses an edited ladder, so nothing after 0038 runs. One effect: the past-work records (0040, 0043) never reach the publishing queue. The owner reported they could not find them in "Waiting for review".

## Decision

`Migrations::reconcile()` runs at the start of `up()`, so on every deploy and every cron tick. It moves a ledger row to its migration's new number when all of these hold:

- the row's name differs from the file now at its number;
- a file with the row's name exists under another number;
- that number has not run.

The row takes the file's current checksum, and the move is audited (`migrations_renumbered`). The migration now at the old number becomes pending and runs.

A changed migration that kept its name is still refused. A row is never moved onto a number that has already run.

## Consequences

- A merge that renumbers migrations no longer stops the ladder on servers that ran the other branch.
- The match is by name only, so a migration must never reuse a name that another migration had. Names already have to be unique, because `files()` keys on them.
- Tests: `migrations` (renumbered row moves and the ladder runs on; a second run moves nothing; an edited migration is still refused; a row is never moved onto a number that has run).

## Amended 2026-12-20: MySQL, and hosts with no cron

Running the whole ladder against MariaDB 10.11 found the real stop. `0040_past_work` failed with "There is no active transaction". `PastWork::seed()` writes the audit log inside its transaction, and `AdminAudit::ensure()` ran `CREATE TABLE IF NOT EXISTS lms_audit` the first time. MySQL commits any open transaction on every `CREATE`, even one that changes nothing. The seed's own `commit()` then failed, and every later migration stopped. SQLite, which the tests use, does not do this.

- `AdminAudit::ensure()` now creates the table only when it is missing.
- `PastWork` commits or rolls back only a transaction that is still open.
- `Migrations::upIfDue()` runs the ladder on a staff read in the Studio, at most every ten minutes. A host whose deploy skips `tools/migrate.php up` and has no cron still gets its migrations.

Checked on MariaDB:

- From empty, all 51 migrations apply, and the 43 past-work records land in "Waiting for review".
- With the other branch's rows at 0039–0042, reconcile moves them, and the rest apply.
- A second run changes nothing.

**Amended (tests).** The test runner sets `AV_MIGRATE_ON_READ=0`, and `upIfDue()` then does nothing. Without it, a Studio read in one test file ran the real ladder on the shared test database and changed the fixtures of later files. Production leaves the variable unset.
