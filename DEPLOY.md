# Deploying / migrating the Afrovanguard site

The app is deliberately host-agnostic: **plain PHP + Apache**, all configuration
via **environment variables**, and a database layer that speaks **SQLite, MySQL,
or PostgreSQL** with the same code. That means you can run it on cPanel today and
move to Google Cloud, AWS, Azure, Render, Fly.io, or a bare VM tomorrow with **no
code changes** — only config. This guide covers the moves.

There is a `Dockerfile`, `docker-compose.yml`, a `deploy/docker-entrypoint.sh`,
and a `/health.php` probe to make that portable.

---

## 1. How configuration works (read this first)

Nothing is hard-coded. On boot, `lib/bootstrap.php`:

- loads `config.php` **only if** its payment/SMTP secrets are present, otherwise
- falls back to **environment variables** for everything.

So on a cloud host you set env vars and never ship `config.php`. The important
ones (full list in `config.example.php`):

| Purpose | Env vars |
|---|---|
| App | `SITE_URL`, `APP_KEY` (32+ random chars), `AV_ORG_DOMAIN` |
| Email | `SMTP_HOST`, `SMTP_USERNAME`, `AV_SMTP_PASSWORD`, `SMTP_SECURE`, `AV_RESEND_KEY` (HTTPS fallback) |
| AI (task planner + "Catch me up") | `ANTHROPIC_API_KEY` **or** `AV_GEMINI_API_KEY` |
| Payments | `AV_PAYSTACK_PK`, `AV_PAYSTACK_SK` |
| Web-cron | `AV_CRON_KEY` |
| CACENTRE handoff | `AV_SSO_SECRET`, `CAC_SITE_URL` |
| CACENTRE person directory | `DIR_PUSH_SECRET_AVG` (optional — see below) |
| Database | see below |

### Database — the same code, any engine

`lib/Database.php` auto-selects a driver and **provisions + migrates the schema
on first request** (idempotent, from `db/schema.sql`) — no manual migration step.

| You want | Set |
|---|---|
| SQLite (default; single instance + a persistent disk) | nothing — a file is created at `AV_DB_PATH` (default `db/diary.sqlite`) |
| MySQL | `AV_DB_HOST`, `AV_DB_NAME`, `AV_DB_USER`, `AV_DB_PASS` (+ `AV_DB_PORT`) |
| PostgreSQL | `AV_DB_DRIVER=pgsql` + the same `AV_DB_*` vars, or `AV_DB_DSN=pgsql:host=…` |
| A full DSN | `AV_DB_DSN=mysql:host=…;dbname=…` |
| Refuse to silently fall back to SQLite | `AV_DB_STRICT=1` (recommended in the cloud) |

> **Serverless note:** Cloud Run / App Runner / App Engine have an ephemeral,
> often read-only filesystem, so **SQLite won't persist** there — use a managed
> MySQL/Postgres (Cloud SQL, RDS) and set `AV_DB_*` + `AV_DB_STRICT=1`.

### File uploads

Images already go to **Cloudinary** and documents to **Google Drive** when
configured (`CLOUDINARY_*`, `AV_GDRIVE_*`) — the right choice on stateless hosts,
since the local `uploads/` folder doesn't persist there. On a VM, the local
folder is fine.

---

## 2. Local / any VM (Docker)

```bash
docker compose up --build         # → http://localhost:8080
```

Set real secrets via env (compose reads `APP_KEY` etc. from your shell or a
`.env` file). To run against MySQL locally, uncomment the `db` service and the
`AV_DB_*` vars in `docker-compose.yml`.

On a plain VM without Docker: it's a normal PHP app — point Apache/nginx+php-fpm
at the repo root, ensure `mod_rewrite`/`.htaccess` is honoured, make `db/` and
`uploads/` writable, and set the env vars.

Docker keeps its data on volumes, never on `db/`: the SQLite files on
`/var/lib/afrovanguard` (`AV_DB_PATH`, `AV_NGV_DB_PATH`), and `db/private` and
`db/cache` on their own volumes. `db/` itself holds the schema and seed files
each new image brings, so a volume over it hid every schema change behind the
first deploy's copy. An install that used the old `app-db` volume: mount it at
`/var/www/html/db-legacy` once (the line is in `docker-compose.yml`) and the
entrypoint copies its databases across. `APP_KEY` is required; the container
refuses to start without 32+ characters.

### nginx

nginx does not read `.htaccess`, so its rules have to be written out. These
mirror the Apache ones: without them `db/` (the SQLite databases, the schema
and the donor records in `db/private`), `lib/`, `data/` and every dotfile are
downloadable.

```nginx
location ~ /\.(?!well-known/) { deny all; }
location ~ ^/(lib|db|data|tools|scripts|bin|tests|deploy|docs|vendor|partials)(/|$) { deny all; }
location ~ ^/projects/sts/ceo/api/data(/|$) { deny all; }
location ~* \.(env|ini|sqlite|sqlite-wal|sqlite-shm|sql|log|lock|bak|dist|sh|md|yml|yaml|example)$ { deny all; }
location ~* /(config|composer)\.[^/]*$ { deny all; }
location ~* /(contacts|donations)\.json$ { deny all; }

location / { try_files $uri $uri/ $uri.php?$query_string =404; }   # the pretty-URL rewrites in .htaccess need translating too
location ~ \.php$ { include fastcgi_params; fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name; fastcgi_pass unix:/run/php/php8.4-fpm.sock; }
```

Check it: `curl -I https://YOUR_DOMAIN/db/diary.sqlite` must answer 403 or 404.

---

## 3. Google Cloud

### Cloud Run (recommended — serverless containers)

```bash
gcloud run deploy afrovanguard \
  --source . \
  --region europe-west1 \
  --allow-unauthenticated \
  --set-env-vars "SITE_URL=https://YOUR_DOMAIN,APP_KEY=xxxxx,AV_ORG_DOMAIN=afrovanguard.org.ng,AV_DB_STRICT=1" \
  --set-env-vars "AV_DB_HOST=/cloudsql/PROJECT:REGION:INSTANCE,AV_DB_NAME=afrovanguard,AV_DB_USER=afro,AV_DB_PASS=…" \
  --add-cloudsql-instances PROJECT:REGION:INSTANCE
```

- Cloud Run injects `$PORT`; the entrypoint binds Apache to it automatically.
- Use **Cloud SQL (MySQL/Postgres)** for the DB — put secrets in **Secret
  Manager** and reference them with `--set-secrets` instead of `--set-env-vars`.
- **Cron:** create a **Cloud Scheduler** job hitting
  `https://YOUR_DOMAIN/tasks/cron.php?key=$AV_CRON_KEY` every 5 minutes.
- Health check: `/health.php` (Cloud Run uses the container `HEALTHCHECK`).

### App Engine Flex

Works too (it's a container). Provide an `app.yaml` with `env: flex`,
`runtime: custom`, your env vars, and a `manual_scaling`/`automatic_scaling`
block; use Cloud SQL + Cloud Scheduler as above.

---

## 4. AWS

- **Lightsail Containers / App Runner** — push the image, set the same env vars,
  point at **RDS (MySQL/Postgres)**. App Runner injects `$PORT` (handled). Health
  check path: `/health.php`.
- **Elastic Beanstalk** — "Docker running on 64bit Amazon Linux 2"; commit the
  `Dockerfile`, set env vars in the environment config, attach an RDS instance,
  and add an **EventBridge Scheduler** rule to curl `/tasks/cron.php?key=…`.
- **ECS/Fargate** — task definition from the image, env from **SSM Parameter
  Store / Secrets Manager**, RDS for the DB, an ALB target group health check on
  `/health.php`, and an EventBridge schedule for the cron.
- **EC2 / Lightsail VM** — treat it like any VM (§2): LAMP or Docker.

---

## 5. Other hosts

- **Azure** — Web App for Containers (or Container Apps) + Azure Database for
  MySQL; `$PORT` is provided; Logic Apps/Functions timer for the cron.
- **Render / Railway / Fly.io / DigitalOcean App Platform** — deploy the
  `Dockerfile`, add a managed MySQL/Postgres, set env vars, and add the platform's
  scheduled-job feature for `/tasks/cron.php`.
- **Shared cPanel (no SSH)** — no container needed; upload the files and use
  `tools/cpanel-cron-setup.mjs` (or cPanel → Cron Jobs) for the cron. See
  `tools/cpanel-cron-setup.md`.

---

## 6. Migration checklist (cPanel → cloud, or between clouds)

1. **Provision a managed DB** (Cloud SQL / RDS) and set `AV_DB_*` + `AV_DB_STRICT=1`.
2. **Move the data.** From SQLite, export and import into MySQL/Postgres (e.g.
   `sqlite3 db/diary.sqlite .dump` → adapt → import), or `mysqldump` between
   MySQL instances. The schema also auto-creates on first boot, so an empty DB is
   a valid (fresh) start.
3. **Set env vars** for app/email/AI/payments/cron (§1). Put secrets in the
   platform's secret manager, not plain env, in production.
4. **Point uploads at Cloudinary/Drive** (`CLOUDINARY_*`, `AV_GDRIVE_*`) on
   stateless hosts.
5. **Recreate the cron** as a platform scheduled job hitting
   `/tasks/cron.php?key=$AV_CRON_KEY` (reminders, task-deadline nudges, webhook
   retries, birthdays).
6. **Verify** `GET /health.php` returns `{"ok":true,"db":"mysql"}`, then send a
   test email from the Studio and load `/portal/`.
7. **Point DNS** at the new host; keep `SITE_URL` in sync.

Nothing in the application code needs to change for any of the above — it's all
configuration.

## The Google Chat task bot

The bot turns "Bode to submit the revised STS report by Friday", said in a Chat
space, into a tracked commitment on the same board as meeting minutes.

**In Google Cloud**, create a Chat app (APIs & Services → Google Chat API →
Configuration):

| Field | Value |
|---|---|
| App name | Afrovanguard Task Bot |
| Functionality | Receive 1:1 messages **and** join spaces and group conversations |
| Connection settings | **HTTP endpoint URL** → `https://your-domain/webhooks/chat` |
| Visibility | your Workspace domain |

**In the Studio** → System → *Chat task bot*, set `AV_CHAT_AUDIENCE` to the
Cloud project number shown on the API page (or the custom audience you
configured on the app). This is not optional: without it the endpoint refuses
every request rather than accepting one it cannot verify. Google signs each
event as `chat@system.gserviceaccount.com`, and the audience claim is what stops
a token minted for somebody else's Chat app being replayed at yours.

Then add the app to a space and say `help`.

**What it will and will not do.** It records the task either way, and only
assigns it when the name matches exactly one member — two people called Ada
means nobody is assigned and it says which two. The sender must also match a
member account: a valid Google token proves the request came from Chat, not that
the person behind it is one of yours.

Optionally restrict it to named spaces with the `chat.allowed_spaces` rule
(Rules & AI). Blank means any space it has been added to, which is usually
right, because the sender check is the substantive gate.

## AI provider routing

Which model answers which kind of work is three rules in Rules & AI, not a
constant in the code:

| Rule | Default | Covers |
|---|---|---|
| `ai.route_reason` | `openai,anthropic,gemini,groq` | briefs, promotion reviews, agenda drafts, minutes |
| `ai.route_bulk` | `groq,gemini,openai,anthropic` | reminder wording, catch-ups, classifications |
| `ai.route_tools` | `openai,anthropic,gemini` | the assistant that looks things up for itself |

Each is tried in turn until one answers. A provider with no API key is skipped,
so listing one costs nothing. Only the three native providers have a tool loop
implemented, so naming a support-tier endpoint in `ai.route_tools` has no
effect — the router will offer it and `AvAgent` will decline it.

The support tier (`GROQ_API_KEY` and friends, under System → *Support tier*) is
any OpenAI-compatible endpoint: Groq, OpenRouter, Together, DeepSeek, Cerebras,
or a model you host yourself. Base URLs are stable; **model names are not** —
these vendors retire ids faster than the frontier labs, and a sudden run of
failures on one provider is almost always that. Set `AV_<VENDOR>_MODEL` to fix
it. The AI Ops board shows which model each provider is actually using.

`AV_AGENT_PROVIDER` still works as an override: it promotes one provider to the
front of every route without discarding the fallbacks the rules declared.
Useful for pinning a provider while you diagnose another.

## AI Ops

Studio → **AI Ops**. Every AI feature runs on the cron tick and is silent by
design, so a scheduler that stopped and a quiet week produce identical output
everywhere else. This board is where they differ: a per-task heartbeat, model
spend and failure rates per provider, and what the features produced against
what anybody acted on.

It leads with alerts and shows an all-clear banner when there are none. **Run
tasks now** runs the same self-limiting sweeps cron runs, which answers the
question that always follows a dead heartbeat — whether the tasks themselves
still work — without shell access.

Cost is reported in tokens, not money: converting needs a per-model price list
that changes without notice, and a confident wrong figure is worse than the
number we actually know.

## The centre's Wi-Fi (CACENTRE runs it)

CACENTRE is the authority for the Wi-Fi at every site: it holds the PINs and
the routers fetch from it. Afrovanguard has its say about its own people and
shows each member their sign-in name and PIN in the portal (**Work → Wi-Fi**).

It needs **no new key**. It rides the link the portal already has with
CACENTRE (`AV_SSO_SECRET`, and `CAC_SITE_URL` when CACENTRE is not at its
default address), the same as Inventory and the follow-ups. When that link is
not set up, the Wi-Fi pane is not shown and nothing is sent.

- **The list.** Every cron tick in the first five minutes of each quarter hour
  sends every Afrovanguard member (`LmsAuth::isOrgMember`) to CACENTRE:
  coordinators and admins as staff, an account that is not active as off with
  the reason. It is a full list, so somebody no longer on it loses Wi-Fi there.
  The AI Ops board shows it as *Members to CACENTRE's Wi-Fi*.
- **The card.** The portal asks CACENTRE for the signed-in member's own card
  and for a new PIN (three a day). Nothing about the Wi-Fi is stored here.
- A new member's card says it is on its way until the next list has gone.
---

## The CACENTRE person directory (optional)

The estate runs five apps over twelve identity stores with no common key, so
one person is a dozen unrelated rows and nobody can answer "who is this, and
what do they have?" without opening five consoles. CACENTRE keeps one record
per human; this site pushes the two stores it owns — `lms_users` and
`admin_users` — on the cron tick it already runs.

**We push. CACENTRE reads nothing of ours.** It holds no credential to this
database, so a break-in there gets a list of names, addresses and roles —
what it was given on purpose — and not this site's members.

### Turning it on

Set `DIR_PUSH_SECRET_AVG` to 32+ random characters, and the **same value** in
CACENTRE's `includes/.env`. That is the whole setup: `tasks/cron.php` already
runs, and the push is one batch per tick.

Unset, nothing happens at all — no pushes, no errors, no log noise. Leave it
unset until CACENTRE is ready.

**Positions (ADR 0065).** To show members' active appointments on CACENTRE's
person page, set `DIRECTORY_SEND_POSITIONS=1`, but only **after** CACENTRE has
deployed the `positions` field. CACENTRE refuses fields it does not know, so
turning it on early gets every member row refused (`unexpected_field:positions`).
It is off by default. Turning it off again clears the lists on the next sweep.

For the first sweep, rather than waiting hours for the tick to walk the
roster:

```
php tools/directory-backfill.php --dry     # what would be sent
php tools/directory-backfill.php           # send it
```

Safe to run twice, and safe to interrupt: every row upserts on its source key
over there.

### What leaves this site

Name, email address, role, status, last sign-in, and the row's own id — for
portal members and Studio admins. **No password hash, no session token, no
postal address, no date of birth.** CACENTRE refuses a field it did not ask
for rather than ignoring it, so an addition to the shaper fails loudly on the
first push instead of quietly becoming a second copy of everybody's personal
data on another host. `tests/directorypush.test.php` asserts the field list as
a set, and that no credential appears in a shaped row.

The role travels because an operator looking at two candidate records needs
to know what each account is. **CACENTRE acts on it nowhere** — the same rule
`lib/CacSso.php` states: this side says who somebody is, never what they may
do. If permission were read off what we send, adding a role here would
silently widen access there.

## Shipping safely: releases, rollback, uptime, cron alerts

This section covers audit 2026-12-05, finding 19. The scripts are tested in `tests/deploy.test.php`.

### Deploy and roll back (`tools/deploy.sh`)

On the server, the web root points at a symlink, `current`, which leads to one of a few kept releases:

```
$AV_DEPLOY_ROOT/
  releases/20261206-101500-0c2be44/   one checkout per deploy, never edited in place
  shared/                             .env, .htaccess, the SQLite files, uploads/, db/private/, data/…
  current -> releases/…               switched atomically
  releases.log                        every switch, with the time and the reason
```

```bash
export AV_DEPLOY_ROOT=/home/afrovan/site AV_HEALTH_URL=https://afrovanguard.org.ng/health.php
tools/deploy.sh deploy main      # clone → link shared/ → boot check → migrate → switch → health check → keep the newest 5
tools/deploy.sh rollback         # back to the release before, in one command
tools/deploy.sh rollback 20261206-101500-0c2be44
tools/deploy.sh list
```

What a deploy does:

- If the new release does not boot, or its migrations fail, nothing is switched.
- If the health check fails after the switch, it switches straight back and keeps the failed release so it can be looked at.
- Rollback changes the code only. Migrations only ever add, so the older code still runs against the newer schema. That is why a migration never drops or renames anything in the same release: `docs/adr/0002-forward-only-migrations.md`.

First-time setup on cPanel:

1. Create `releases/` and `shared/`.
2. Move `.env`, `.htaccess`, `uploads/`, `db/private/`, `Images/` and the SQLite files into `shared/`.
3. Set `AV_DB_PATH` and `AV_NGV_DB_PATH` in `.env` to absolute paths under `shared/db/`, so SQLite's WAL files sit beside the real database and not beside a link.
4. Point the domain's document root at `$AV_DEPLOY_ROOT/current`.

### The outside check

`health.php` answers `{"ok":true, "schema":"ok|pending|needs_attention", "cron":"ok|late|never", "cron_age_min":N, …}`:

- It returns 503 only when the database is down.
- `cron` reports `late` when there has been no cron tick for 20 minutes.

Two monitors are available:

- **GitHub** (`.github/workflows/uptime.yml`) checks every 15 minutes once the repository variable `AV_SITE_URL` is set. A failure emails whoever watches the repository's Actions.
- **A dedicated monitor** is faster to alert and can text. In UptimeRobot or Better Stack (the free tier is enough), create an HTTP keyword monitor:
  - URL: `https://<site>/health.php`
  - Interval: 5 minutes
  - Alert when the keyword `"cron":"ok"` is missing.

  This one check catches three problems: the site is down, the database is down, or the cron has stopped.

### Missed cron

Every tick records a heartbeat (`lib/CronHeartbeat.php`):

- While the cron is stopped, health reports `late`, so the outside check alerts.
- When the ticks come back after more than an hour, the first tick emails the Super Admins how long the cron was gone, and audits it as `cron_gap`.

### Dependencies

CI runs `composer audit --locked`, so a known-vulnerable package fails the build. `vendor/` is committed, because the host has no Composer.

When the audit fails:

1. Run `composer update <package> --prefer-dist`.
2. Remove any `.git` folder it leaves under `vendor/`.
3. If the package is PHPMailer, also copy its `src/{PHPMailer,Exception,SMTP}.php` into `lib/vendor/phpmailer/`, the fallback bundle. The test checks that the two copies are the same version.

### Still the owner's to set up

These need the owner's accounts, so they are not in code:

- **Branch protection on `main`**: Settings → Branches → Add rule. Require a pull request, require the `test` and `accessibility` checks to pass, and do not allow force pushes. After that, every change arrives as a pull request.
- **A staging copy**: a second cPanel subdomain (for example `staging.afrovanguard.org.ng`) with its own `AV_DEPLOY_ROOT`, its own `.env` and databases, and `AV_MAIL_DISABLED=1`. Deploy a branch there with `tools/deploy.sh deploy <branch>` before deploying `main` to live.
- **Which uptime monitor** to use, and who it texts.

## Visitors never see technical errors

- `.user.ini` (in the site root) turns PHP's on-page errors off before any page runs. Upload it with the rest of the site.
- `lib/quiet.php` does the same at run time and serves the branded `500.html` or `503.html`. The details go to the server's error log (cPanel → Metrics → Errors).
- On a host that ignores `.user.ini`, also add `php_flag display_errors Off` to `.htaccess`. `.htaccess` is never committed, so add it by hand. See ADR 0067.
