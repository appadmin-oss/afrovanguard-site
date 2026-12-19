# Afrovanguard

The Afrovanguard website, member portal, Academy and NextGen Vanguard (NGV) programme. Everything runs on one PHP codebase on shared hosting.

- **Public site:** static pages with shared chrome (`index.html`, `ethos/`, `events/`, `give/` …).
- **Portal** (`portal/`): members' accounts, dues, celebrations, communities and their data.
- **Academy** (`academy/`): courses, the Studio staff console (`admin/`) and the NGV programme (`academy/ngv/`): registration, guardians and guarantors, references, attendance, fees and fines, reading, and the programme clock.
- **Mentorship** (`mentorship/`) and **jobs** (`tasks/cron.php`): reminders, escalations, sweeps and backups, every five minutes.

## Quick start

Requires PHP 8.1+ (8.2 or newer recommended) with pdo_sqlite and mbstring. `vendor/` is committed and pinned to PHP 8.1 (`composer.json` → `config.platform.php`): update dependencies only with that pin in place.

```bash
cp .env.example .env              # set APP_KEY at least; SQLite needs nothing else
php tools/migrate.php up          # build the schema
php -S 127.0.0.1:8000 router.php  # http://127.0.0.1:8000
php tests/run.php                 # the suite
```

## Read next

- [`docs/HANDBOOK.md`](docs/HANDBOOK.md): layers, invariants, how to add a control.
- [`docs/writing-guide.md`](docs/writing-guide.md): button verbs, and formulas for errors, empty states and confirmations.
- [`docs/adr/`](docs/adr/): the decisions behind the code's shape.
- [`DEPLOY.md`](DEPLOY.md): hosting, configuration, deploy and rollback, uptime and cron alerts.
- [`docs/enforcement.md`](docs/enforcement.md): what each batch of work changed, and its tests.

## Contributing

Work on a branch and open a pull request. CI must pass: dependency audit, lint, tests on SQLite and on MySQL, JavaScript, and accessibility. Follow the handbook's "Adding a control" and the writing guide. Never commit `.env`, databases or uploads.
