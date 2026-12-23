# Engineering handbook

How this codebase is put together, the rules it never breaks, and how to add to it without breaking them. For the why behind each rule, see [`docs/adr/`](adr/). For what each batch of work changed, see [`docs/enforcement.md`](enforcement.md).

## Layers

| Layer | Where | What it does |
|---|---|---|
| Pages | `*.php` and `*.html` per section (`portal/`, `academy/`, `academy/ngv/`, `mentorship/`, `admin/` …) | Render, read `$_GET`, post JSON to their own URL. No SQL beyond a call into `lib/`. |
| Studio | `admin/index.php` + `admin/app.js` (SPA) → `admin/api.php` | The staff console. Every action is a named `action` in `api.php`. |
| Domain | `lib/*.php`, one `final class` per area (`NgvLedger`, `MemberRoster`, `Sanctions`, `Approvals` …) | All rules, all SQL. Static methods; each returns `['ok' => bool, 'error' => …]` rather than throwing at the page. |
| Data | `lib/Database.php` (main), `lib/NgvDb.php` (NGV) | PDO for SQLite, MySQL or Postgres. Schema through the ladder ([ADR 0002](adr/0002-forward-only-migrations.md)). |
| Jobs | `tasks/cron.php`, every 5 minutes | Migrations, then the heartbeat, then queues, reminders, sweeps and backups. Each job is wrapped so one failure does not stop the rest. |
| Tools | `tools/*.php` (CLI only), `tools/deploy.sh` | Migrations, builds, deploys. Every PHP tool refuses a web request itself. |
| Static chrome | `partials/avh-chrome.php` → `tools/build-avh-chrome.php` | The header and footer stamped into the static pages. Edit the partial, then rebuild. `--check` is run in tests. |
| Design | `assets/site/tokens.css` (`--afg-*`), `partials/staff-ui.php` | Tokens for everything; one kit for staff screens ([ADR 0003](adr/0003-one-staff-ui-kit.md)). |

`lib/bootstrap.php` is the one entry point. It loads `.env` (existing environment variables win), Composer and the data layer.

## Invariants: never break these

1. **No one person does lasting harm alone** ([ADR 0005](adr/0005-two-people-for-lasting-harm.md)).
   - Nobody acts on their own record.
   - Money above ₦5,000 (`NgvLedger::HOLD_ABOVE`) is held for a second admin.
   - Hard-to-undo changes go through `Approvals`.
   - The last Super Admin stays.
2. **Every admin action is audited** with `AdminAudit::log(...)`, with old and new values where there are any. The log is hash-chained, and nobody edits it ([ADR 0006](adr/0006-tamper-evident-audit.md)).
3. **Every POST checks CSRF** (`av_csrf_require()` / `av_csrf_valid()`). Every staff action checks the capability for that action:
   - `$managementOnly` in `admin/api.php`;
   - `NgvAccess::MAP` for NGV.
4. **Money is recorded, never edited.**
   - A mistake is voided or reversed by a new entry, with a reason.
   - A payment is credited only after its receipt checks out.
5. **A sanction needs a case**: notice, decision and appeal (`Sanctions`). Reverting an import or an edit is not a sanction.
6. **Schema changes only by migration**, and only additive ones ([ADR 0002](adr/0002-forward-only-migrations.md)).
7. **Secrets and personal data never enter git**: `.env`, `config.php`, `.htaccess`, `db/private/`, `uploads/`, MoU scans. See `.gitignore`.
8. **Words follow [`docs/writing-guide.md`](writing-guide.md).** No bare-verb buttons.

## Adding a control (an action that changes something)

1. **Rule in `lib/`.** Write a static method that:
   - validates its input;
   - refuses action on your own record;
   - goes through `Approvals::needsFor()` / `hold()` if it is hard to undo, or `HOLD_ABOVE` if it moves money;
   - does the work;
   - calls `AdminAudit::log(area, action, target, detail, undo, actor, diff)`;
   - returns `['ok' => true, …]` or `['ok' => false, 'error' => 'What happened and what to do']`.
2. **Capability.** Add the action to `$managementOnly` (Studio) or `NgvAccess::MAP` (NGV), and add a held op's case to `Approvals::runHeld`.
3. **Page.** Use a button that names the action, confirm through `StaffUi.confirm` if it is hard to undo (`StaffUi.reason` when the record needs to say why), and show the result through `StaffUi.toast`. Use the kit for the table, filter, form and empty state.
4. **Schema.** If it needs a new table or column, run `php tools/migrate.php new <what>` and also add it to the class's `ensure()`. The drift test checks you did both.
5. **Test.** Write `tests/<area>.test.php` using `ck('area: what must be true', $cond)`. Prove:
   - the happy path;
   - every refusal (own record, missing approval, over the limit, wrong role);
   - the audit row.

   Use random suffixes: the test database is shared across files in one run.
6. **Mutate.** Break each guard in turn and check that a test fails. A guard no test kills is a guard nobody will notice losing. Record the count in the batch note.
7. **Record.** Add a batch entry at the end of `docs/enforcement.md`: what changed, why, the test, and the mutation count. If you made a decision someone might undo, write an ADR.

## Running things

```bash
php tests/run.php                     # the whole suite (SQLite; about 20 minutes)
php tests/run.php ngvfines            # one file (substring match)
php tools/migrate.php status          # schema ladder: pending / edited
php tools/build-avh-chrome.php --check && php tools/stamp-assets.php --check
php -S 127.0.0.1:8000 router.php      # local server (mirrors the host's deny rules)
```

CI (`.github/workflows/ci.yml`) runs:

- `composer audit` and a PHP lint;
- the suite on SQLite, then on MySQL;
- a JavaScript syntax check;
- the accessibility gate.

Deploy and rollback: [`DEPLOY.md`](../DEPLOY.md), "Shipping safely".

## Where to look

| For | Read |
|---|---|
| Config and environment | `docs/configuration.md`, `.env.example`, `lib/Config.php` |
| Databases and drivers | `docs/db-portability.md`, [ADR 0007](adr/0007-one-sql-dialect-three-drivers.md) |
| Design tokens | `docs/design-system.md`, `assets/site/tokens.css` |
| NGV money, fees, reading, courses | `docs/ngv-fees.md`, `docs/ngv-reading.md`, `docs/ngv-courses.md` |
| Enforcement history | `docs/enforcement.md` |
| Audits | `docs/audits/` |
