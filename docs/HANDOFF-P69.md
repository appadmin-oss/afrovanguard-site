# Handoff: Afrovanguard site (written at P69, December 2026)

Read `CLAUDE.md` and `docs/HANDBOOK.md` first. Their rules are not optional. This file gives
the state of the work and what to do next, most urgent first.

## How we work

- Logic and SQL live in `lib/`; pages only render.
- **Every staff action needs:**
  - a CSRF check (central for POST in `admin/api.php`);
  - a capability (`$managementOnly` near line 154 of `admin/api.php`, or `NgvAccess::MAP`);
  - an own-record refusal;
  - `AdminAudit::log`.
- **Schema:** a migration in `db/migrations/NNNN_x.php` plus `.main.sql`, and the class's
  `ensure()`. The latest migration is 0038 (`work_project_cover`).
- **Tests:**
  - One file: `php tests/run.php <name>`.
  - Full suite: `timeout 900 php tests/run.php` (about 16,500 assertions, roughly 8 minutes).
    Don't run `php tools/stamp-assets.php` while the suite is running: the asset-hash tests will
    fail.
  - Every new check needs a test that fails without it. Break the code, run the test, restore.
- **Ending a batch:**
  - add an ADR in `docs/adr/` and a row in its README if someone might undo the decision;
  - add an entry at the end of `docs/enforcement.md`;
  - run `php tools/stamp-assets.php`;
  - if you edited `partials/avh-chrome.php`, also run `php tools/build-avh-chrome.php`.
- **Never commit** `.env`, `config.php`, `.htaccess`, databases, `uploads/` or `db/private/`.
  `.htaccess` is tracked, so stage with `git add -A -- . ':!.htaccess'`.
- **Never read** `.env` or secrets. Reading `admin/api.php` lines 40–70 for the admin token was
  refused once; don't retry it.
- **Users never see raw technical errors.** Labels are a verb plus an object
  (`docs/writing-guide.md`).
- **Wording:** the seven are "Expressions" (ADR 0075). "Project" means one piece of work
  under an expression, for example LCASP 2027. The URLs stay `/projects/<slug>/`.
- **Commits:** work on branch `claude/peaceful-darwin-om08qu`, push there, and open no PR.
  Commit messages carry the session trailers. Never put a model name in commits or code.
- **Local server:**
  ```bash
  AV_ADMIN_TOKEN=$(openssl rand -hex 16) AV_MAIL_DISABLED=1 php -S 127.0.0.1:8000 router.php
  ```
  Use Playwright for screenshots at 1366px and 390px, and check that the page doesn't scroll
  sideways.
- **HawkScan** can't run here (no `HAWK_API_KEY`). Say so in the handoff.

## To do now (the user's latest requests)

### 1. "Please fix the nav"

The user didn't say what is wrong with it. Before you change anything, ask them for a
screenshot or which part is wrong (desktop or phone, which menu).

Where the nav lives:

- Markup: `partials/avh-chrome.php`. After any edit, run `php tools/build-avh-chrome.php`,
  which bakes it into the static pages.
- Styles: `assets/site/avh.css`.
- Behaviour: `assets/site/avh.js`.
- Tests: grep `tests/` for `avh-chrome` and `nav`.

Menus as of P69 (desktop, from a screenshot): About, Academy, Expressions, Get involved, Diary,
Search, Language (EN), Sign in, Join the Movement, Donate.

Things to look at first:

- At 1366px, "Get involved" and "Sign in" wrap onto two lines, which looks cramped. Give the
  items `white-space:nowrap`, tighten the gaps, or collapse earlier.
- Check the phone menu at 390px.

### 2. Every expression page has the same hero, and staff should be able to change it

All seven pages render one template:

- Each `projects/<slug>/index.php` sets `$PROJECT_SLUG` and requires `projects/_detail.php`.
- The hero is `<header class="avpj-hero">` near line 143 of `projects/_detail.php`.
- The hero takes its image and text from `lib/projects_content.php` (through `lib/avpj.php`).
- Styles are in `assets/site/avpj.css`.

The user wants each page to look distinct, and wants to be able to change the hero. A sensible
plan:

- **Store the hero.** Add a migration (0039) for an `expression_hero` table: slug, image URL,
  headline, intro, layout or style variant, accent colour token, set_by, set_at.
- **Domain class.** Write it in `lib/`, following `ProjectCalendar::setCover`:
  - validate URLs with `av_safe_asset_url` and the same pattern;
  - make setting the same value idempotent;
  - an empty value resets to the default from `projects_content.php`;
  - log changes with `AdminAudit::log`.
- **Studio screen.** Add a management-only action, "Change hero", which uploads with the
  existing `uploadFile` in `admin/app.js`. Add it to `$managementOnly`.
- **Look.** Offer two or three hero layouts so the pages differ: full-bleed photo, split
  photo and text, and a solid accent panel. Give each expression an accent colour by default,
  so they differ even before staff change anything.
- **Write an ADR (0077)**, add tests for every refusal, mutation-check them, and take
  screenshots of all seven pages.

### 3. Still waiting on the user: members' onboarding dropdowns

The join step takes free text for profession, location and about. I asked the user two
questions and they haven't answered:

1. Should profession be a fixed list they send us, plus "Other (type it)"?
2. Should members pick a role they're interested in from the roles directory, for staff to
   confirm?

Don't build this until they answer.

### 4. Deployer note

P69 added `/project/…` redirect rules to `.htaccess`, which is never committed. Someone has to
copy that block into the live `.htaccess`. Until then, `404.html` (built from `lib/errors.php` by `php tools/build-error-pages.php`) sends people to the right page
in the browser.

## Done recently, with commits on the branch

| Batch | What | ADR |
|---|---|---|
| P63 `f48f1d4` | Events calendar | |
| P64 `030581f` | Calendar layers | |
| P65 `1c9769f` | Programme structure | |
| P66 `a246d28` | Projects on the calendar | 0074 |
| P67 `c9f7170` | The seven are now "Expressions" | 0075 |
| P68 `27cebce` | One calendar: events and projects from one list (`SiteEvents::listFor` merges `ProjectCalendar::listFor`); one .ics | 0076 |
| P68b `629eac0` | Project cards on /events/: a date panel and staff-set cover photos | |
| P69 (this commit) | Calendar page cleanup and the `/project/` redirects; details below | |

The user approved the P68b project cards: "maintain the old card look". Don't restyle them.

P69 in detail:

- The programme week is a label in a left gutter, and projects show as bars.
- Each week row has its own week number.
- Programme and Projects are listed at the top of the month.
- On a phone the colour key is hidden.
- `/project/sts` and the long expression names redirect with a 301
  (`router.php` `av_project_alias`, `404.html`, `.htaccess`).
- Test: `tests/calendarlayout.test.php`.
