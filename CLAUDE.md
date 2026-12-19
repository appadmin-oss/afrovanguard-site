# Notes for AI assistants

Read `docs/HANDBOOK.md` first. Its invariants are not optional. In short:

- **Domain rules and SQL live in `lib/`.** Pages only render and call `lib/`.
- **Every staff action needs four things:**
  - a CSRF check;
  - a capability (`$managementOnly` in `admin/api.php`, or `NgvAccess::MAP`);
  - an own-record refusal;
  - `Approvals` or `HOLD_ABOVE` where it is hard to undo or moves money;
  - plus `AdminAudit::log`.
- **Schema:** add a migration (`php tools/migrate.php new …`) and the class's `ensure()`. Never edit a migration that has run.
- **Labels:** buttons say verb + object (`docs/writing-guide.md`). Staff screens use `partials/staff-ui.php`.
- **Tests:** `php tests/run.php <name>`. The database is shared across files, so use random suffixes. Prove every refusal, then break each guard to check a test catches it.
- **Static pages:** edit `partials/avh-chrome.php`, then run `php tools/build-avh-chrome.php`. Also run `php tools/stamp-assets.php`.
- **Finishing a batch:** add an entry to the end of `docs/enforcement.md`. Write an ADR in `docs/adr/` for any decision someone might undo.
- **Never commit** `.env`, `config.php`, `.htaccess`, databases, `uploads/` or `db/private/`.
