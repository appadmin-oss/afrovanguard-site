#!/usr/bin/env bash
# tools/package-production.sh — build the zip a person uploads to cPanel.
#
#   tools/package-production.sh [out.zip]     (default: dist/afrovanguard-production.zip)
#
# The site is plain PHP with vendor/ committed (the host has no Composer), so
# the package is the committed tree at HEAD, minus what never runs on the host:
# the test suite, CI, internal docs and audits, Docker files and the build and
# dev tools. It never contains config.php, a .env or a database file: those are
# the server's, and `git archive` only sees tracked files.
#
# Extract the zip into the site's document root (public_html). docs/INSTALL.md
# in it (refused to the web by the root .htaccess, like all of docs/) is the
# install and update guide. Needs git, zip and php on the machine that builds it.
set -euo pipefail

root="$(cd "$(dirname "$0")/.." && pwd)"
out="${1:-$root/dist/afrovanguard-production.zip}"
case "$out" in /*) ;; *) out="$PWD/$out" ;; esac
stage="$(mktemp -d)"
trap 'rm -rf "$stage"' EXIT

cd "$root"
rev="$(git rev-parse --short HEAD)"
git archive --format=tar HEAD | tar -x -C "$stage"

# ── not runtime ─────────────────────────────────────────────────────────────
# Tests, CI and repository plumbing.
rm -rf "$stage/tests" "$stage/.github" "$stage/.gitattributes" "$stage/.gitignore"
# Containers (DEPLOY.md §2-4 build images from the repository, not from this zip).
rm -rf "$stage/deploy" "$stage/Dockerfile" "$stage/docker-compose.yml" "$stage/.dockerignore"
# Developer tooling: CI checks, generators and one-off seeds. The operational
# tools that run on the server (backup-decrypt, gate-revoke, directory-backfill,
# gws-sync/-watch, warm-error-poems, academy-a11y-audit, build-recorder) stay.
rm -rf "$stage/bin" "$stage/scripts" "$stage/composer.json" "$stage/composer.lock"
# The Cloudflare Worker deploys to Cloudflare from the repository (workers/engage-relay/README.md),
# and .claude/ holds writing tools for editors: neither runs on the host.
rm -rf "$stage/workers" "$stage/.claude"
for t in build-avh-chrome.php build-chrome.php build-error-pages.php build-favicon.php stamp-assets.php \
         cms-annotate.php make-doodles.php make-vanquest-email-art.php optimize-illustrations.php cpanel-cron-setup.mjs \
         package-production.sh; do
  rm -f "$stage/tools/$t"
done
# Internal docs: audits, hand-offs, plans. The operator's guides stay in docs/,
# which the root .htaccess refuses to the web.
keep_docs="configuration.md EMAIL-APPS-SCRIPT.md db-portability.md google-workspace.md meeting-recorder-RUNBOOK.md webhooks.md enforcement.md ngv-fees.md member-messages.md admin-structure.md writing-guide.md form-protection.md circle-of-influence-PLAN.md circles.md team-chat-design.md"
mkdir -p "$stage/.keep-docs"
for d in $keep_docs; do [ -f "$stage/docs/$d" ] && mv "$stage/docs/$d" "$stage/.keep-docs/"; done
# docs/governance/ holds text the site itself serves: the constitution page and
# its PDF (lib/ConstitutionDoc.php) read docs/governance/constitution.md, and
# without it /constitution/ answers 503 "being prepared".
[ -d "$stage/docs/governance" ] && mv "$stage/docs/governance" "$stage/.keep-docs/governance"
# docs/academy/ holds the Academy runbooks (staff and grading, course-taking
# rules, panel presentations, people and certificates) that the people running
# the site follow; the org standard requires each procedure to be at hand.
[ -d "$stage/docs/academy" ] && mv "$stage/docs/academy" "$stage/.keep-docs/academy"
rm -rf "$stage/docs" && mv "$stage/.keep-docs" "$stage/docs"
mv "$stage/DEPLOY.md" "$stage/docs/DEPLOY.md"
rm -f "$stage"/*.md

# ── never the server's own files ───────────────────────────────────────────
rm -f "$stage/config.php" "$stage/.env" "$stage/.htpasswd"
bad="$(cd "$stage" && find . \( -name 'config.php' -path './config.php' -o -name '.env' -o -name '.env.*' ! -name '.env.example' \
        -o -name '*.sqlite' -o -name '*.sqlite-*' -o -name '*.rl' -o -name 'donations.json' -o -name 'contacts.json' \) -print)"
if [ -n "$bad" ]; then echo "Refusing to package server-owned files:" >&2; echo "$bad" >&2; exit 1; fi
for must in index.html router.php .htaccess config.example.php vendor/autoload.php vendor/phpmailer/phpmailer/src/PHPMailer.php lib/bootstrap.php db/schema.sql; do
  [ -e "$stage/$must" ] || { echo "Refusing to package: $must is missing" >&2; exit 1; }
done
# Every PHP file must at least parse with the PHP building this.
( cd "$stage" && find . -name '*.php' -not -path './vendor/*' -print0 | xargs -0 -n1 -P4 php -l >/dev/null )

# ── the guide ───────────────────────────────────────────────────────────────
cat > "$stage/docs/INSTALL.md" <<'TXT'
# Installing or updating Afrovanguard on cPanel (no SSH, no Composer)

Every library is already in the package (vendor/). The database creates and
migrates itself on the first request (lib/Database.php, from db/schema*.sql).

## Update an installed site

1. cPanel > File Manager > public_html > Upload this zip > Extract (overwrite).
   It never contains config.php, .env, the SQLite databases or uploads/, so
   none of those is touched.
2. Open the site once; the schema is brought up to date on that request.
   Studio > System shows the database driver and any problem.

## First install

1. cPanel > MultiPHP Manager: PHP 8.2 or newer, with pdo_mysql (or pdo_sqlite),
   mbstring, openssl, curl, gd, zip, intl, sodium.
2. cPanel > MySQL Databases: a database and a user with ALL PRIVILEGES.
3. Upload and extract the zip into public_html. The root `.htaccess` in it is
   the site's: it replaces WordPress's own (WORDPRESS-COEXISTENCE in the
   repository) and refuses lib/, db/, data/, docs/, tools/, vendor/ and every
   dotfile to the web.
4. Settings, ONE of:
   - a `.env` file ABOVE public_html (preferred; /home/<user>/.env), or beside
     index.php (the root .htaccess refuses dotfiles to the web), and/or
   - `config.php` copied from `config.example.php` (secrets only: the database
     settings must be in .env or the environment, see the top of that file).
   Not SetEnv in the root .htaccess: the next package overwrites that file.
   At least: SITE_URL, APP_KEY (32+ random characters), AV_DB_HOST, AV_DB_NAME,
   AV_DB_USER, AV_DB_PASS, AV_DB_STRICT=1, AV_CRON_KEY, the SMTP settings,
   AV_SSO_SECRET (the same value as on CACENTRE). Full list: docs/configuration.md
   and config.example.php.
5. Open https://<site>/health.php: it answers {"ok":true,"db":"mysql"}.
6. Make the first administrator with a one-off cPanel cron line, then delete
   the line, read the log and delete the log (it holds the first password):
   /opt/cpanel/ea-php84/root/usr/bin/php /home/<user>/public_html/db/seed_admin.php >> /home/<user>/seed-admin.log 2>&1
7. cPanel > Cron Jobs, every 5 minutes (reminders, task nudges, webhook
   retries, the daily backup):
   */5 * * * * curl -fsS --max-time 60 -H "X-AV-Cron-Key: <AV_CRON_KEY>" "https://<site>/tasks/cron.php" >/dev/null 2>&1
   tools/cpanel-cron-setup.md has more, including the backup key.
8. Writable by PHP: db/, data/, uploads/ (folders 755, files 644).

## This update (December 2026): once, after extracting

No SSH is needed: each step is a one-off cPanel cron line, the same way as the
first administrator above. Set it to run in the next minute, wait, then DELETE
the line and read the log. Back up the database first (cPanel > Backup, or
phpMyAdmin > Export).

1. Remove the old sample courses (Techome, MediaPro, Africa GATES,
   Street-To-Stardom, Next Generation Genius, NGV Academy). First see what it
   would do (changes nothing):
   /opt/cpanel/ea-php84/root/usr/bin/php /home/<user>/public_html/tools/academy-remove-sample-courses.php --dry-run >> /home/<user>/sample-courses.log 2>&1
   Then, if the log looks right, apply it:
   /opt/cpanel/ea-php84/root/usr/bin/php /home/<user>/public_html/tools/academy-remove-sample-courses.php >> /home/<user>/sample-courses.log 2>&1
   A course nobody used or edited is deleted. One with learner activity is
   unpublished, never deleted. One edited since it was created is kept.
   Details: docs/academy/course-taking-rules.md, section 10.
2. The course-taking rules migration runs by itself the first time anyone opens
   a lesson. To run it on purpose and see the counts:
   /opt/cpanel/ea-php84/root/usr/bin/php /home/<user>/public_html/tools/academy-phase2-migrate.php >> /home/<user>/phase2.log 2>&1
3. In the Studio, give every course a lead (People > course team): until then
   nobody can grade. Panel presentations are off until an admin turns them on.

4. Member messages, webhooks and NGV escalation (this update). The database
   changes (migrations 0003 and 0004) run by themselves on the next cron tick.
   Then, in Studio > System:
   - Member messages: name two affirmation publishers; set "WhatsApp: people
     a day" to your number's Meta tier; leave "AI for member messages" off
     until you want it. "Who sends SMS and WhatsApp" stays "site" unless the
     Cloudflare Worker is deployed (see workers/engage-relay in the repository).
   - NextGen Vanguard: the escalation mailboxes (default academy@ and
     cacentre@afrovanguard.org.ng) and the days before a fine review is sent again.
   - Webhooks: endpoints saved before this update must be https to a public
     address; check each one under Settings > Webhooks & integrations.
   Runbook: docs/member-messages.md. If the homepage hero was ever saved in the
   Studio, re-save it there to pick up the new wording.
5. Form protection (this update). Its tables (migration 0005) are made by
   themselves on the next cron tick. Nothing else is required: the block list,
   limits and spam score work at once. Optional, in Studio > System > Form
   protection: the Cloudflare Turnstile site and secret keys (leave "When
   Turnstile fails" on "score"). Then check Studio > Oversight > Form
   protection now and then: anything held waits there, and its sender was told
   it worked. Runbook: docs/form-protection.md.
6. Circles of Influence (this update). Its tables (migration 0006) are made by
   themselves on the next cron tick. "Find a mentor" is now "Find a circle".
   Approved mentors can start a circle for Vanguards a level below them. The
   size (5), the level gap (1), circles per Lead (1) and one circle per member
   are under Mentorship in Studio > Settings > Rules & AI.
   Plan: docs/circle-of-influence-PLAN.md.
   Influence Sessions (phase 2, migration 0007) need nothing either: a Lead
   schedules the weekly session on /coi/, and the 5-minute cron sends
   the mid-week partner reminder. Session length (60) and reminder day (3)
   are under Mentorship in Studio > Settings > Rules & AI.
   Running circles (phase 3, migration 0008): Studio > Mentorship > Circles
   shows every circle with its flags, members with no circle, and members'
   requests to move. Staff place and move people there. Runbook:
   docs/circles.md (its owner is still to be named).
   Territories and the Influence Journal (phase 4, migration 0009) need
   nothing: members pick territories and write at /coi/journal/.
   Entries are private unless the member shares one; staff see only the
   shareable stories, under Studio > Mentorship > Circles.
   Influence Reports (phase 5, migration 0010): the daily cron opens a draft
   for each member after a programme session ends and makes reports final
   after 14 days with no open correction. Corrections reach staff by email
   and under Studio > Mentorship > Circles. See docs/circles.md.
   Feedback on Leads (phase 6, migration 0011) needs nothing set up:
   members answer on /coi/; staff check comments under Studio >
   Mentorship > Circles. Concerns from a circle reach the safeguarding desk.
   The promotion path (phase 7, migration 0012): Leads nominate on
   /coi/; the committee names an independent reviewer, puts supported
   nominations to its usual two-person decision, sets the courses each level
   needs and opens a promoted Lead's circle, all under Promotions on
   /coi/compliance/. No courses are required until the committee
   names them.
   The network view (phase 8) needs no migration: /coi/network/ shows
   the circles by generation and the Africa 2040 Impact totals to org members.
   Getting-started reminders (migration 0025): the daily cron emails a
   stalled circle member their next step once a week, three times at most.
   Mail must be working (AV_MAIL_*). Leads see each member's progress on /coi/.
7. Team Chat and its emails (this update). Team Chat is now at /community/
   (org members). The 5-minute cron now sends two emails: a welcome to the
   team for each new @afrovanguard.org.ng member (the first run only sets a
   mark, so existing members are not welcomed again), and on Mondays at 08:00
   Lagos time a digest of last week's chat. Mail must be working (AV_MAIL_*).
   The Leadership & Personnel Register fills /people on the first page view.
   The floating Accessibility button is gone; the footer link opens the panel.
   Notes: docs/team-chat-design.md.
8. Give placement (this update). Its tables and the pledged column (migration
   0013) are made by themselves on the next cron tick. Nothing to set up:
   /give/ now takes an amount and places it on the most urgent needs, lets a
   donor give any amount toward an item, and Chioma answers "where should I
   give?". Staff signed in with the money permission see "Edit" links to each
   appeal on /give/. Card payments in naira only. Decision: docs/adr/0021.

The Academy runbooks are in docs/academy/. Cases, sanctions, safeguarding and
the payment controls are in docs/enforcement.md; NGV fees in docs/ngv-fees.md.
Their daily checks run from the 5-minute cron above: nothing to run by hand.

DEPLOY.md here covers moving to a container host and the integrations.
TXT
printf 'commit %s\nbuilt %s\n' "$rev" "$(date -u +%Y-%m-%dT%H:%MZ)" > "$stage/docs/BUILD.txt"

find "$stage" -type d -exec chmod 755 {} +
find "$stage" -type f -exec chmod 644 {} +

mkdir -p "$(dirname "$out")"
rm -f "$out"
( cd "$stage" && zip -qr -X "$out" . )
echo "$out ($(du -h "$out" | cut -f1), commit $rev)"
