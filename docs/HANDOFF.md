# HANDOFF — NGG × Afrovanguard program of work

> **Latest (P69, Dec 2026): start with [`HANDOFF-P69.md`](HANDOFF-P69.md)** — the current state, the user's open requests (fix the nav; a changeable, distinct hero for each expression page) and the questions still waiting on them. This file is the longer history.

Working memory for the next agent. This file is duplicated in both repos
(`nextgengen/docs/HANDOFF.md` and `afrovanguard-site/docs/HANDOFF.md`).

---

## 0. Intent (what the user asked for)

Verbatim scope, plus one mid-stream addition:

1. **Audit and index the NGG website.**
2. **Find a way to sync it with Afrovanguard.**
3. **All Afrovanguard changes go to the `vigilant` branch.**
4. **Add a default super admin** with access to all admins and managers — "I need
   to be able to login."
5. **Improve the admin and managers UI and logic.**
6. **Upgrade the Anchor Journal** (design comps were provided as a zip).
7. (Added later) **"Do the separate super admin for NGG"** — NGG needs its own
   super admin, distinct from Afrovanguard.

The user's email (the intended super-admin identity): `mamcareer@afrovanguard.org.ng`.

### Repos & branches — IMPORTANT
- **Afrovanguard** (`appadmin-oss/afrovanguard-site`): develop on
  **`claude/vigilant-knuth-kuhk7c`** — this is the "vigilant" branch the user
  meant. Do NOT use the audit-sync branch for Afrovanguard.
- **NGG** (`appadmin-oss/nextgengen`): develop on
  **`claude/ngg-afrovanguard-audit-sync-becs2k`**.
- **mam-academy**: in scope but untouched — nothing was required there.
- No PRs have been opened yet (user was asked; hasn't answered). Don't open PRs
  unless asked.

---

## 1. Status — DONE, verified, pushed

| # | Task | Where | Verified |
|---|------|-------|----------|
| 1 | NGG audit & index | `nextgengen/docs/NGG-AUDIT-INDEX.md` | n/a (doc) |
| 2 | Afrovanguard default super admin + login | `afrovanguard-site` (vigilant) | login → superadmin, wrong pw rejected, idempotent |
| 3 | Admin/manager UI + logic | AV Studio card + NGG lockout guards | guard unit-tested |
| 4 | Anchor Journal upgrade (phases 2–4) | `nextgengen/journal/*` | `node build.js` clean |
| 5 | NGG ↔ Afrovanguard sync | both repos | end-to-end over HTTP |
| 6 | Separate NGG super admin | `nextgengen` | login → super_admin, idempotent |

### Task 2 — Afrovanguard super admin (vigilant branch)
- `lib/SuperAdmin.php` — idempotent, fingerprint-guarded `ensure()` sets BOTH
  `admin_users(email→superadmin)` AND `lms_users(role=admin, active, verified,
  password)`. Config: `AV_SUPERADMIN_EMAIL` / `_NAME` / `_PASSWORD`.
- Hooked into `login/index.php` and `admin/api.php` (login/session actions only).
- `db/seed_admin.php` CLI prints/reveals credentials. `admin/api.php` action
  `superadmin_reveal` + `admins_list` extras. Studio UI: `admin/index.php`
  `#adSuperCard` + `admin/app.js` `renderSuperCard()`.
- `.env.example` documents the block.

### Task 6 — NGG super admin (audit-sync branch)
- `api/_lib/superadmin.php` — `ensure_super_admin()` creates/promotes a
  `members` row `role=super_admin` with a password; config `super_admin`
  {email,name,password} in `api/config.php`.
- Hooked into `api/auth/{login,request,verify}.php`. CLI `api/tools/seed-admin.php`.
- NGG admins still pass a one-time TOTP setup on first Control Room visit (by
  design — do not weaken).

### Task 3 — admin logic
- AV: `admin/app.js` shows the default super admin + one-time password reveal.
- NGG: `api/_lib/domain/admin.php` `admin_members_upsert()` now blocks demoting/
  suspending the **last** active super_admin and **self**-demotion/suspension
  (`last_super_admin`, `cannot_demote_self`, `cannot_suspend_self`).

### Task 5 — sync (NGG mirrors Afrovanguard's approved mentor pool)
- **AV side:** `integrations/api.php` action `mentors.directory` + new
  `mentors:read` scope in `lib/AppTokens.php`.
- **NGG side:** `api/tools/sync-afrovanguard.php` (CLI/cron) upserts into
  `mentors` (`source='afrovanguard'`, keyed on `ref`); config `afrovanguard`
  {api_base, api_token}. Docs: `nextgengen/docs/afrovanguard-sync.md`.

### Task 4 — Anchor Journal (all in `nextgengen/journal/app.jsx` + `app.css`)
- Reflect editor v2 (School/Home/Peer structured logs + Coach entry card).
- Coach chat screen (`Coach`) → `NGGApi.member.coach`.
- Focus tool (`Focus`) + 4-tab nav (Journey·Focus·Growth·You).
- Notepad (`Notepad`) + Goals (`Goals`) + Quick Tools grid on Home.
- New `member_state` keys loaded on boot: `focusTasks:<day>`, `notes`, `goals`.

---

## 2. How to log in (tell the user)

**Afrovanguard:** email `mamcareer@afrovanguard.org.ng`. Set
`AV_SUPERADMIN_PASSWORD` in env for a known password, OR run
`php db/seed_admin.php` on the server to reveal an auto-generated one. Sign in at
`/login`. If Google sign-in is configured, "Continue with Google" (org account)
also lands as superadmin. Break-glass `AV_ADMIN_TOKEN` at `/admin` always works.

**NGG:** set `super_admin.password` in `api/config.php` (or run
`php api/tools/seed-admin.php` to reveal a generated one), then sign in with the
email + password and complete the authenticator (TOTP) setup on first Control
Room visit.

---

## 3. Anchor Journal — ALL PHASES DELIVERED (this session)

Everything below is pushed to `claude/ngg-afrovanguard-audit-sync-becs2k`,
each increment verified with `node build.js` (+ `php api/tests/run.php`,
148/148, where the backend changed). Details in
`docs/anchor-journal-v2-gap-analysis.md` §G.

1. ✅ **Multi-step onboarding (Phase 1).** Welcome → Name → Why → Study time;
   persists to `member_state.prefs` (+ `onboardedAt` — completion follows the
   account); Replay intro re-enters pre-filled (one-shot session flag).
2. ✅ **Shop + economy (Phase 5) + XP reconciliation.** Client adopts the
   server's flat model (60 XP/reflection-day, 250/level — `momentum.php` was
   already canonical). `member_state.shop`: diamonds (5/day + 5/focus-session
   − spend), Streak Freeze (30💎, max 2, auto-consume, sync-gated), accent
   themes (20💎) swapping `--a/--a-ink/--a-rgb` app-wide, gold level-up
   overlay (per-device baseline in localStorage — no server-clobber race).
3. ✅ **You → Your Circle (Phases 6–7).** Real invite code + Copy/rotate,
   LINKED/PENDING from `circle_links`, per-link revoke, and circle remarks
   surfacing in Weekly Review ("From your circle").
4. ✅ **Portal cohort strip (Phase 8 remainder).** New `circle.cohort` op
   (device token list → read-only summaries + at-risk flags); /circle
   remembers pairings, chip-switches students, "+ Add", graceful fall-over
   on revocation. (The role→code→verify→consent→dashboard flow shipped in
   an earlier session.)
5. ✅ **Phase 9 core** — printable report was already live; remark→Review
   wiring landed with (3). ✅ **Phase 10** fonts (earlier session).
   ✅ "Sound & haptics" toggle (A10).

6. ✅ **Runtime smoke.** `tests/journal-smoke.js` (Playwright + Chromium +
   real PHP backend on a throwaway SQLite DB): OTP sign-in → onboarding →
   Journey → Shop → Growth → You (live circle code) → Focus → anchor a
   reflection. PASS, zero uncaught page errors. Setup in the file header.

Nothing from the Anchor design comps remains open.

---

## 3b. Platform build wave (post-blueprint) — DONE, verified, pushed

All on `claude/ngg-afrovanguard-audit-sync-becs2k`; suite now 182/182 +
browser E2E. UX blueprint (locked v2): https://claude.ai/code/artifact/6744d694-868b-4f14-b547-7c2edcc52aaf

| Piece | Where | Verified |
|---|---|---|
| Identity gateway (one door, staff invisible) + device sessions/revoke + lockout + Argon2id + headers | auth.gateway, api/member/security.php, session.php, migration 10 | tests + live HTTP + smoke |
| AI key profiles (coach/behaviour/analysis/moderation, Gemini+Groq, fallback chains) | api/_lib/ai.php | tests (offline resolution) |
| Integration bus (outbox→GChat/signed webhooks/Apps Script Sheets; retries+log) + SMS (Termii→Twilio) | api/_lib/bus.php, sms.php, admin/integrations.php, tools/dispatch-events.php, docs/integrations.md, migration 11 | tests (mocked HTTP) |
| Registration stack (versioned form builder, gate links, parent verify + consents ledger, QR bind on verify, reminders) | api/_lib/domain/registration.php, admin/registration.php, public/gate.php, public/verify.php, tools/registration-reminders.php, migration 12 | tests + browser E2E |
| Inbound attendance webhook + published spec | api/hooks/attendance.php, docs/attendance-webhook.md | tests |
| Behaviour monitor (AI classify + rules fallback, wellbeing flags → bus) | api/_lib/domain/behaviour.php, migration 13 | tests |
| Gate desk UI (/gate?g=…) + parent page (/verify?t=…) | page-other.jsx (GatePage, ParentVerifyPage), app.jsx routes | Playwright E2E 12/12 |
| Audit (M&E) role — read-only by construction | util.php admin_role_caps, audit tail | tests green |

## 3c. REMAINING UI (backends all exist — wire, don't invent)

1. **Member dashboard shell** (dark blue #16223E + gold #FFCE54 + Tilt from
   motion.jsx): tabs Home · Growth · Me; journal = launcher REDIRECT (never a
   tab); W10 first-run (member.security has hasPassword/sessions; setPassword
   exists); Me → Security = NGGApi.member.security/securityRevoke*.
2. **Admin Today screen** (mobile-first W7): stat tiles from
   admin.registrations.list (pendingCount), admin.behaviour.list (openFlags),
   admin.summer.attendance; "Needs you" rows; gate-link manager
   (admin.registration.gates/gateCreate/gateRevoke); integrations screen
   (admin.integrations.*, test-fire + log); behaviour screen (admin.behaviour.*).
3. **Form builder UI** (W5) — admin.registration.form/publishForm; builder is
   super_admin-gated server-side already.
4. **Audit/M&E workspace** (W8 §6) — audit tail op is open to the 'audit'
   role; KPIs derivable from admin.summer.attendance + behaviour trend;
   indicators/report-builder = new (small) ops.
5. **ID card render + QR scan-by-camera** — waiting on the user's ID design;
   QR decode needs a vendored lib (jsQR); tokens already bind at verification
   and check in via typed code today.
6. **Legal pages** (NDPR set, §blueprint) — static content page + footer links.
7. Desktop journal rail shell (W9) + ⌘K in journal.

Gotchas for the wave: new JSX pages were appended to page-other.jsx (no new
ORDER entry needed); /gate + /verify are chrome-less routes in app.jsx; the
verify POST is CSRF-exempt (token IS the proof); test with throwaway config —
NEVER commit api/config.php; camera Permissions-Policy is camera=(self) in
.htaccess now.

---

## 4. Advice / gotchas for the next agent

- **NGG build is in-browser Babel; prod build needs esbuild.** `node build.js`
  requires `npm install esbuild --no-save` first (not vendored). It transpiles
  BOTH targets (main SPA + journal PWA), validates the `ORDER` array against
  `index.html`, and fails on drift. ALWAYS run it after editing `.jsx` — it's the
  only compile check. It does NOT catch runtime React errors — for those run
  `tests/journal-smoke.js` (Playwright; setup in its header).
- **Never commit** `nextgengen/api/config.php`, `afrovanguard-site/config.php`,
  `dist/`, or `node_modules/` (all git-ignored). Tests used throwaway SQLite DBs
  under the scratchpad + temporary config files that were cleaned up.
- **Journal entry body is line-based.** The Reflect editor joins labelled lines
  (`School: …`, `Home: …`, `Peer: …`, `Did well by …`, etc.); `parseEntry()`
  (top of `journal/app.jsx`) is the inverse. Keep each field on ONE line (no
  internal `\n`) or the parser breaks. The v2 structured logs fold into these
  single lines on purpose.
- **`member_state` persistence:** `setState(key, value)` in the journal is
  optimistic + fire-and-forget to `NGGApi.member.stateSet`. To have a key survive
  a reload, add it to the `stateGet([...])` boot fetch (~line 242 of
  `journal/app.jsx`).
- **Afrovanguard org-email → Google** only fires when Google is actually
  configured (`av_require_google_for_org`, `login/auth.js` `isOrgEmail`). So the
  seeded password super admin works out of the box; when Google IS configured,
  use Google instead. Don't "fix" this — it's intended.
- **Both super admins are idempotent + fingerprint-guarded** — safe to re-run.
  Changing the configured password re-applies automatically (fingerprint keyed
  on email|password). A blank password generates one, stored once for a single
  reveal (CLI `--reveal` or Studio button), then cleared.
- **Afrovanguard is a mature, well-built PHP app** ("the Studio"): superadmin >
  admin > editor (`admin_users`), member RBAC via `LmsAuth`
  (learner<member<mentor<coordinator<admin), OTP/password/Google sign-in,
  mentorship engine, webhooks, inbound integrations API + App Tokens. Reuse this
  infra rather than building parallel systems (the sync did — extend the same
  pattern for any new cross-site flow: scoped App Token in, webhook/cron out).
- **Verification commands** (throwaway DB; clean up after):
  - AV: `AV_DB_PATH=/tmp/…/x.sqlite php db/seed_admin.php`
  - NGG: create a temp `api/config.php` (sqlite_path → scratch), then
    `php api/tools/seed-admin.php`; delete config.php after.
  - Sync e2e: serve AV via `php -S 127.0.0.1:8199 -t afrovanguard-site` with
    `AV_DB_PATH` set + a seeded approved mentor + `mentors:read` token, point
    NGG's `afrovanguard.api_token` at it, run `sync-afrovanguard.php --dry-run`.
- **Commit trailers**: a `Claude-Session:` line only. Do NOT add a
  `Co-Authored-By` line, a model identifier, or any external email to
  commits or PRs.
- **Don't touch mam-academy** unless asked.

---

## 5. Key file map (quick jump)

**Afrovanguard (vigilant):** `lib/SuperAdmin.php` · `db/seed_admin.php` ·
`admin/api.php` (superadmin_reveal, admins_list) · `admin/app.js`
(renderSuperCard) · `admin/index.php` (#adSuperCard) · `integrations/api.php`
(mentors.directory) · `lib/AppTokens.php` (mentors:read) · `.env.example`.

**NGG (audit-sync):** `api/_lib/superadmin.php` · `api/tools/seed-admin.php` ·
`api/tools/sync-afrovanguard.php` · `api/_lib/domain/admin.php` (lockout guards)
· `api/auth/{login,request,verify}.php` · `api/config.example.php` ·
`journal/app.jsx` + `journal/app.css` · `docs/NGG-AUDIT-INDEX.md` ·
`docs/afrovanguard-sync.md` · `docs/anchor-journal-v2-gap-analysis.md`.

## NGV ID card, its standing, and the two-way scan (2026-10)

- **Two-way scan, as NGG's cards have.** A secure card's QR is now `SITE_URL/q/AVQR-…` (`MemberCards::scanUrl`), not a bare code. A phone camera opens `q.php` (routed in `.htaccess` and `router.php`); the CACENTRE gate reads the `AVQR-` code out of the same URL (its `AV_CARD` pattern matches anywhere, before its `/q/` rule, so the path never makes it a cacentre card; `gate/test/units.test.ts` pins that). `MemberCards::tokenFrom()` extracts the code; `lookup()` accepts a whole URL. The `AVQR-` prefix must stay in the path.
- **One standing**, `NgvCard::standing($u)`, most severe first: suspended account → withdrawn → not a member (learners are not members) → completed → applicant → paused → gate blocked (`GateAttendance::whyNot`) → probation → dues owing (NGV ledger payable now) → membership lapsed (non-NGV members) → active. Each has a word, a tone, a detail sentence, and a `public` word that never names money or discipline.
- **One card**, `NgvCard::html()`: ID-1 portrait, name, track, NGV number, the QR, and a status band (white on a dark fill, ≥ 6:1) that says the date it was true — a printed status goes stale; the QR gives the live one.
- **`/q/AVQR-…`**: a stranger sees the first name and the public standing; the holder sees their standing and the gate's verdict; NGV staff (admin/superadmin, or coordinator and above) see the full record and can print the card (only the card prints). A replaced card says so (410); an unknown code says only that (404), and only failures are rate-limited.
- Portal → Attendance & pass shows the card with the live standing. The Studio member drawer links each secure card to its page.
- Tests: `tests/ngvcard.test.php` (27 checks). The default probation rule is now `none`: probation is a sanction decided by a case, not where a new member starts. Set `gate.probation_levels` to O to restore the old spreadsheet's rule.

## NGV fines on the page, leave with a duration, and the book list (2026-10)

- **Fines.** The public page `/academy/ngv/` has a **Fines** section: the
  reasons and usual amounts read from the fines desk's own catalogue
  (`NgvFines::catalogue()`), and how a fine is seen, paid and questioned
  (`fines_enabled` in `lib/Ngv.php`). Each vanguard's portal has a **Fines** view
  (`#ngv-fines`, card `fines` in `_dashboard-body.php`) from
  `NgvFines::forMember()` — the desk's own standing, narrowed to them. The fine
  notice now links there. Recording stays on the admin-only fines desk
  (`academy/ngv/fines.php`), linked from the page's admin bar.
- **Leave has a duration.** `GateAttendance::requestLeave($member, $from, $to, $why)`:
  up to `LEAVE_MAX_DAYS` (31), every day checked before any is written. Still
  one `gate_excuses` row per day (the sweep and the unique index are unchanged),
  grouped by a new `leave_key` column and shown and decided as one leave
  (`asLeaves()`, `leaveLabel()` — "Mon 6 Oct – Fri 10 Oct · 5 days"). Forms:
  the portal's Attendance view and `/gate-pass` ask for a first and last day;
  the staff desk shows the days and decides the whole leave.
- **Books are prepared by admins.** `/academy/ngv/books.php` keeps `ngv_books`
  (title, author, chapters). Vanguards choose from it and write a summary of
  each chapter plus the whole-book reflection — see `docs/ngv-reading.md`.
- Tests: `tests/gateattendance.test.php` (Leave:), `tests/ngvreading.test.php`
  (book list:), `tests/ngvfines.test.php` (a vanguard's own fines).

## 2026-10-22 — Centres follow CACENTRE's locations; absences by each location's calendar

- **CACENTRE decides the places.** Its locations list is the only one. The
  CACENTRE gate sends it to `integrations/cacentre-gate.php` as
  `{op:"locations", version, tz, locations:[{id, name, status, aliases, calendar}]}`,
  signed with the resolve key the gate already uses, and retries every five
  minutes until this answers `{ok:true}`.
- `Centres::syncFromCacentre()`: checked whole, one transaction, one audit line
  (`centre.cacentre`). A location is linked to a centre by its id (`av_centres.cac_id`,
  added by `Centres::ensure()`), else by its name or a former name. New → a centre
  with a code from its name. Renamed → the same centre renamed, with its members
  (`member_profiles.centre`). Removed → retired. The calendar goes in `cac_calendar`.
  The list's version and time are kept in meta `av_cac_locations`.
- Once the list has arrived: `Centres::save()` refuses a new centre and a linked
  centre's rename; `setStatus()` and `delete()` refuse a linked centre
  (`managed_by_cacentre`, with where to do it). The code is still the portal's.
  `adopt()` no longer adds a centre typed on a member. Studio → Members →
  Centres shows the note, a CACENTRE badge, and read-only names.
- **Absences by the member's location.** `GateAttendance::isProgrammeDayFor($member, $day)`:
  the portal's holidays never count; otherwise the member's centre's calendar
  decides (`meetsOn()`: its weekdays, inside the terms it runs, not on its
  holidays); a member at no centre, or a centre with no calendar, keeps
  `gate.programme_days`. Used by `sweep()` (absences and absence fines),
  `award()`, runs and perfect weeks, and the day register's "not in yet" list.
  Members' centres are read in one query per request (`centreOf`).
- Tests: `tests/cacentrelocations.test.php`; CACENTRE's
  `tests/integration/gate-e2e.php` renames a location in CACENTRE and sees it
  arrive here through the real gate.

## 2026-10-22 — Fines for any member, not only NGV participants

- `NgvFines` fines any active portal member (`MemberRoster::memberWhere`), NGV
  or not. The roll (`population()`) is the NGV participants plus every active
  member, each marked `ngv`; the desk's picker and the spreadsheet import match
  them the same way (NGV ID, card, email, phone, name).
- Same ledger: a member outside NGV gets `ngv_charges` rows of kind `fine`
  under their portal id (one id space). `issue()` posts directly for them
  (`NgvLedger::charge()` stays participant-only for fees). `NgvLedger::postCredit`
  accepts the `fine` line for any member, so a payment, waiver or void works;
  `receiptFor()` takes name and email from `lms_users` when there is no
  participant row. Fees, Paystack and reminders stay NGV-only.
- The fines desk (`/academy/ngv/fines.php`) has **Record payment** on an open
  fine (`NgvFines::payOne`: cash, transfer, POS or other, with a reference).
  Like every payment it comes off the member's oldest fine first.
- The portal: a member outside NGV who has had a fine gets **Fines** under You
  (`portal/views/fines.php`); the email and notification say "Afrovanguard
  account" and link there. A vanguard's fines are unchanged, under NextGen
  Vanguard.
- Tests: `tests/finesanymember.test.php`.

## 2026-10-22 — The fines import, smarter

- **Reads what people have** (`NgvFines::parseAny`): an `.xlsx` workbook (first
  sheet, read with ZipArchive + SimpleXML; Excel day numbers become dates), a
  CSV with headings (as before), a CSV or tab sheet with NO headings (each
  column typed by what most of its cells are: `kindOf()` — email, phone, NGV
  ID, date, amount, reason, name, note), and a typed list, one fine a line
  ("Tunde Bakare – late – 12 Oct – 2k"). Amounts read "2k", "₦1,500", "N2000".
  A day with no year is the last one that has passed. The desk says how it read
  the sheet (`read_as`).
- **Remembers who people meant**: when a person picks who a row is for and the
  import is applied, the row's name, email and phone are remembered for that
  member (meta `ngv_fine_aliases`, at most 3000). The next sheet that says the
  same is matched "by what you chose before" — unless that name now belongs
  exactly to someone else, when it asks again.
- **No double fines**: a row for a member already fined for the same reason on
  the same day — by the CACENTRE gate (`late:`/`absent:`/`nocard:` periods), at
  the desk, or by an earlier import — is "already fined", and says how.
- **Repeat offences are pointed out**: "3rd late arrival fine in 30 days".
  Nothing is escalated automatically; the amount is still the catalogue's.
- Tests: `tests/finessmart.test.php`.


## Members owe dues; dues are calculated, not just recorded (Oct 2026)

Before this, dues were only ever *paid*: nothing said a member owed them, so
a member who never paid read "never paid" and owed nothing, and a member who
lapsed in March and renewed in October got a year from October (the seven
months between were forgiven). `lib/Membership.php` now owns the obligation:

- **Who owes**: an Afrovanguard member (not a learner), active, at a level
  from `from_level` up, not a NextGen Vanguard (membership is on their NGV
  account), not lifetime, not ended by the office, not the community bot.
  `Membership::obligation()` gives the reason when somebody does not owe.
- **How much**: from the later of the start date, the day they joined (or the
  moment the account was made) and the day paid dues ran out, a month falls
  due on that day and every month after. Arrears = months × the monthly
  price, with whole years at the yearly price (`Membership::price`).
  Computed when read, with no cron and no charge table.
- **Paying clears the oldest month first**: `Membership::nextBase()` is where
  new months begin, read by the office's grant and by Paystack's
  `LmsRepository::grantMembership`.
- **The rules are the office's**: Studio → Members → **Dues** (prices, start
  date, from level, on/off; changing them is Super Admin only), meta
  `av_dues_settings`. The start date is fixed the first time it is read (the
  first of that month) so it does not slide. Every price reader (portal,
  offline receipt check, how-it-works, the assistant) reads
  `Membership::monthly()/annual()/price()`. A Paystack monthly plan's amount
  is set in Paystack, and the screen says so.
- **Member management**: dashboard tiles "Behind on dues" (total owed) and
  "Owe dues"; roster filters for both; an "Owes ₦…" badge per row (one query
  per page); the drawer says how far behind and why; the Dues tab lists the
  largest debts first; the CSV export has months and naira owed.
- **Portal**: Membership shows what is owed and since when, a "Pay what's
  owed" button (period `arrears`), and the offline form offers that amount.
- **Bug fixed**: `portal/dues.php` read `$body` without ever setting it, so
  "Pay a month" started a checkout for a year.
- **NGV ledger**: a membership year runs from the day somebody began, not
  the calendar year (a 5 December start was charged again on 1 January). The
  keys are still `YYYY`, so nothing already posted is charged twice. The year
  that straddles a rollout guard is still owed. The balance ceiling is tested
  before every charge, not once per run.
- **Finance requests are on by default**: CFIS's address
  (`https://cacentre.afrovanguard.org.ng/finance`) and Afrovanguard's property
  code (`avg`) are defaults, so the private key alone switches finance
  requests and the CFIS checkout on. It can be pasted into Studio → Setup →
  CACENTRE finance (CFIS), or set as `CFIS_SECRET`. An explicitly empty
  setting still switches it off.
- Tests: `tests/dues.test.php`, `tests/cfisdefault.test.php`.

## Setup → Test Google Workspace always answers (Oct 2026)

The Test buttons on Studio → Rules & AI → Setup were drawn **disabled** when a
provider was not ready, with the reason only in a hover tooltip. A Workspace
key set in config.php that the site could not use (cut short, no
private_key, defined twice, on the empty template line) therefore made
"Test Google Workspace" do nothing. Every test button can now be pressed. One
that is not ready shows the server's reason beside it before it is pressed
(`AvSettings::testable()['why']`, from `GoogleWorkspace::whyNotConfigured()`).
That reason says when the bad key is in config.php rather than the Studio, and
what is wrong with it. A refusal before the test (not a Super Admin, rate
limited) now prints its error instead of a bare ✗. Test:
`tests/setuptests.test.php`.

## Meetings: everybody sees them; CACENTRE staff schedule them (Oct 2026)

Every member and staff member now sees every meeting, and the organiser can
keep a meeting's minutes to the people in it. CACENTRE's Staff Office schedules
and lists meetings through `integrations/cacentre-meetings.php`, which is
signed with the existing `AV_SSO_SECRET`. Meetings has its own portal menu
entry. Details: docs/meetings.md, "Everybody sees every meeting". The nav test
now recognises router aliases (`portal/avp.js` `ALIAS`).

## CACENTRE's email goes out through this site's mail (Oct 2026)

CACENTRE's own outbound mail was not being delivered. Its mailer
(`cac/includes/mail-transport.php`) now hands each message here first, through
`integrations/cacentre-send.php` (`lib/CacSend.php`). The request is signed with
the bridge secret both sites already hold (`AV_SSO_SECRET`), for the
`mail-send` door, bound to the message, with a nonce spent once. One check
covers every door CACENTRE calls: `lib/CacInbound.php` (meetings now uses it
too). This site sends it at once with its own roads (`Mailer::send`), with the
sender name "CACENTRE", replies to CACENTRE, and this site's own From address
(the one its mail may send as). Only List-Unsubscribe headers are carried.
There is a daily ceiling: `AV_CAC_SEND_DAILY`, default 500. Past it the answer
is `daily_cap` and CACENTRE falls through to its own routes. Tests:
`tests/cacsend.test.php` here, and `cac/tests/avmail.test.php` in CACENTRE.

## Finance requests on by default; volunteer meetings editable (Oct 2026)

- **Finance requests are always open.** With CFIS not connected, or not
  answering, a member's request is kept under its own reference (status
  `unsent`, with who asked and the bank details). The office is emailed
  (`AV_FINANCE_EMAIL`, else `ADMIN_EMAIL`), and the cron sends it by itself
  once finance can take it (`CfisRequests::sendPending`). The form offers
  CFIS's own default spending kinds while finance cannot be asked
  (`CfisRequests::DEFAULT_CATEGORIES`, mirroring CFIS `config/cfis.php`);
  CFIS still decides on arrival. A refusal from finance is still shown as
  such. Tests: `tests/cfisrequests.test.php`, rewritten for this rule.
- **Volunteer dashboard → Coming up:** the edit button always reads "Edit".
  It said "⚠ Add Meet link" on any meeting without a link, which was every
  meeting on a site without Google Workspace, so nobody saw it could edit.
  `portal/volunteer.js` and `portal/views/volunteer.php` now write no inline
  styles: bar and meter sizes are 5% step classes (`.vh-w*`, `.vh-h*`), and
  the toast is `.vh-toast`. Test: `tests/volunteerui.test.php`.

## The CFIS key is collected, not carried (Oct 2026)

Setup used to say: "CACENTRE's finance team mints it with
`php artisan cfis:connect avg` and hands it over privately. Minting a new one
stops the old one working." Behind that, a 64-character signing key was
printed to a terminal at CACENTRE, lived in scrollback, travelled by whatever
the two people found convenient, and was pasted into a form here. The
instruction to keep it private was the entire control. And because the only
verb was `cfis:connect`, a lost hand-over and a compromised key had the same
remedy — which mints a NEW key, so the commoner problem was fixed by breaking
this site until somebody carried the new key across.

- **Setup → CACENTRE finance → Pair with CFIS.** Finance runs
  `php artisan cfis:pair avg` and gives out a pairing code (sixteen
  characters, fifteen minutes, one use, stored by CFIS only as a hash). Enter
  it and this site fetches its key from CFIS over TLS. The key is never
  displayed on either side.
- **Why a second credential at all.** This site cannot simply ask for its own
  key, because the only thing that proves it is Afrovanguard is that key. The
  code breaks the loop with something whose leaking matters far less, and
  whose use CFIS records (`income_source.paired`, with when and from where).
- **A re-pair does not change the key**, so a hand-over that goes astray no
  longer means a rotation. Only `cfis:connect` changes a key.
- **The fingerprint is the check.** Both sides show the same 16 characters
  (`CfisPairing::fingerprint()`, mirroring CFIS's `IncomeSource::fingerprintFor()`).
  This site also verifies the key against the fingerprint CFIS sends with it,
  so a truncated answer is refused here rather than failing every settlement
  days later with nothing pointing back.
- `CFIS_PAIRING_CODE` is declared as type **`action`** — a button, not a
  setting. `AvSettings::save()` refuses to store an action, and the Studio
  field carries no `data-skey`, so a live credential cannot end up in
  `av_settings` by either route.
- `CFIS_SECRET` stays in Setup for a host that cannot reach CFIS outbound;
  there finance uses `cfis:connect avg --show-secret` as before.
- Super Admin only, rate-limited (10 per 10 minutes), audited by fingerprint
  and never by key. Tests: `tests/cfispairing.test.php` here, and
  `tests/Feature/Integrations/PropertyPairingTest.php` in CACENTRE.

## Nobody settles their own account, and no fine is cleared by a typed figure (Oct 2026)

Two findings from the member-management audit, both about money and both the
same shape: a control that moved money with nobody on the other side of it.

- **Fines (H9).** `academy/ngv/fines.php` recorded a payment from three
  `prompt()`s — how much, how, a reference — and `NgvFines::payOne()` wrote it
  straight to the ledger. The member desk two pages away had already stopped
  doing that (`evidence_required`), so a fine was the one charge on the site
  that could be cleared by typing its amount, and nothing stopped the fined
  person typing it. `payOne()` now goes through `lib/OfflinePayments` —
  purpose `ngv`, line `fine`, which ends in the same ledger call — so the
  receipt is read and checked before a naira moves, and the desk has a form
  with a file on it instead of a chain of prompts. The old JSON `pay` action
  stays as a route and answers `evidence_required`, so an old tab says what to
  do rather than failing as "Unknown action".
- **The self-check.** `NgvLedger::selfDealing()` refuses a waiver, a write-off
  or a void by the member the row is about; `payOne()` refuses a payment the
  same way, and `OfflinePayments::submit()` refuses a *staff-recorded* payment
  into the recorder's own account — their own still goes in from the portal,
  where it is checked identically. A `byUid` of 0 is the system and is exempt.
  The appeals sponsorship sweep is deliberately outside the rule: it credits
  everyone on a list who owes, and dropping the operator out of that list
  would quietly under-allocate the appeal; who ran it is on
  `av_appeal_allocations.by_uid`.
- **The offline override (M8).** A Super Admin could approve a payment they
  had submitted themselves, and the "this receipt already credited money"
  guard read back a stored verdict — which, when the reader was unavailable,
  had never been computed, so it said `ok`. The one case the override exists
  for was the one case the guard was missing. It now refuses an approver who
  submitted the payment or is the payer, and recomputes the reuse and
  same-day checks against the record as it stands.
- **NGV offline payments widened.** A fine can be issued to any Afrovanguard
  member, NGV or not, and sits on the NGV ledger — so an offline payment for
  `purpose: ngv` is now accepted from a participant or from anybody carrying a
  charge there, not participants alone.

Tests: `tests/finesanymember.test.php` (the desk, the self-check, the receipt),
`tests/offlinepayments.test.php` (staff self-submission, the two recomputed
reuse cases), `tests/ngvfines.test.php` (the desk's wiring).

## One front door for the gateway's webhook (Oct 2026)

A payment gateway posts to one address. This site had two money routes, each
understanding only its own kind, and which one was live depended on a setting
in the Paystack dashboard that nothing in the code could see.

- `/academy/pay.php` treated any charge carrying a plan as a dues renewal, so
  a recurring **donation** would have bought somebody a month of membership,
  and donations were never recorded at all.
- `/process-donation.php` filed everything that was not an NGV fee as a
  donation, so a dues or course charge landed on a campaign total, could
  appear on the public donor wall, and left the learner unenrolled.

Both now hand the event to `lib/PaymentWebhook::handle()`. The kind decides
the owner, in a fixed order: a fee (`metadata.ngv_member`), then a charge we
started (a `payments` row for the reference — which covers the FIRST charge of
a dues subscription), then the dues plan (`AV_DUES_PLAN_CODE`, a positive
signal rather than "has a plan"), then a donation as the fallback. Money whose
owner cannot be named is recorded as given, never granted as bought.
`classify()` is pure and its reason is logged, so "why did this charge go
there" is answerable without a reproduction.

A dues **renewal** now writes a `payments` row keyed on the gateway's
reference and goes through the same `finalizePayment` as every other dues
charge: `reference` is UNIQUE so a redelivery cannot add a second month, the
amount is checked against today's price (short is refused, left pending, and
written to the trail as `dues_renewal_short`), and the money is in the dues
totals and the member's own history for the first time.
`LmsRepository::grantMembershipByEmail()` is removed rather than left unused.

Donation de-duplication moved out of `donations.json` into `donation_refs`:
the file keeps only the newest 500, so a webhook redelivered for an older
reference was counted again. The donation store itself moved to
`lib/Donations.php` — a handler inside a 999-line top-level script cannot be
called by the other address.

Two things found on the way and fixed with it: `Payments::paystackWebhookValid`
required the PUBLIC key to check a signature made with the SECRET one, so a
deployment holding only its secret answered 401 to every webhook at
`/academy/pay.php` while `/process-donation.php` accepted the same call; and
`Payments::paystackVerify` read `PAYSTACK_SECRET_KEY` unguarded, which is a
fatal on an unconfigured site rather than "not paid".

**For the operator:** one URL in the Paystack dashboard, either address. Set
`AV_DUES_PLAN_CODE` if monthly dues auto-renew; without it a plan charge is a
donation, which is the safe direction. `docs/webhooks.md` has the table.

## The donor wall is opt-in, and lists donations (Oct 2026)

It was opt-out — a box saying "keep my name off the donor wall" — so a donor
who read nothing was published on a public page. Worse, a GATEWAY charge with
no donate form behind it (dues, a renewal, a course fee) carried no form
fields at all, fell through to the payer's own name and amount, and went up as
a donation they had never made.

The consent now travels as a field of its own (`wall`), set only by the donate
form, and the entry records `listed`. `get_donors` shows an entry only when
`listed` is true — absence is not consent, **including for the entries already
in the file**, which nobody was ever asked about. Expect the wall to be empty
after this deploy and to fill as people tick the box; the page already has an
honest empty state ("No gifts on the wall yet. Yours can be the first.").

The old `anonymous` field is still written and still read on the way in, so a
checkout started before the deploy finishes as the donor meant it — but it is
never a reason to LIST anybody, because its absence used to mean "publish me".

Figures are not names. The campaign totals, the thermometer and the donor
count are unchanged, and `get_donors` now returns `gifts` (every gift)
alongside `total` (how many are on the wall) so the page's "N gifts so far"
does not shrink because people stopped consenting to be named.

Tests: `tests/donorwall.test.php`, including the endpoint over HTTP.

---

## 29 Oct 2026 — Applying to NGV: the form, the account, and a guardian's own consent

Asked: make "Apply" reach the application, take the account step off the
applicant, ask a date of birth, and have a child's guardian confirm for
themselves.

**Every "Apply now" on `/academy/ngv/` went to `bit.ly/ngv`, which is a WhatsApp
group invite.** The form at `/academy/ngv/register.php` existed and the shipped
defaults pointed at it, but the page's stored copy (`ngv_content`) still held the
old link, so nobody reached the form, the staff queue or the consent notice.
`Ngv::mendApplyUrl()` maps the shortlink and any `chat.whatsapp.com/` group link
to the form in every apply field (hero primary, closing CTA, contact, each plan),
on the way OUT of `Ngv::get()` and after `save()`, so it holds for the stored
copy and for the old link pasted back in. The "Chat on WhatsApp" button
(`cta_secondary_url`) is a chat and is left alone. The Academy course card
(then `db/academy_content.php`, now test data in `tests/fixtures/academy_sample_courses.php`; `academy/course.php` for seeded rows) and the
editor's new-plan default were the other two places carrying it.

**NGG hands over pre-filled.** NGG's application sends 18-and-overs to
`register.php?from=ngg&name=…&dob=…&email=…&phone=…`; the form fills those in
on a GET and saves nothing until it is sent (`<meta name="referrer"
content="same-origin">` keeps them on this site).

**Enrolment makes the account** (`NgvMember::enrollApplication`), through
`MemberRoster::create`, as `NgvIntake` already did for NGG promotions. The old
path marked the application `accepted` and emailed the applicant to make an
account with the same address; nothing chased the ones who never did. The
welcome email says to sign in with a code; no password is needed first.

**Date of birth, not age.** `ngv_applications.dob` (the column sync adds it);
`age` is still written, derived, for older readers. `NgvMember::applicantIsMinor`
reads the date, or the typed age on an application from before.

**A child's guardian consents themselves.** The form takes the guardian's email
(not the applicant's own) and `NgvMember::askGuardian` emails them a link to
`/academy/ngv/guardian.php`. Opening it agrees to nothing — mail scanners open
every link — the guardian ticks and POSTs. The token is single use, 14 days
(`GUARDIAN_LINK_DAYS`), and only its hash is stored; a new link voids the last.
The office can record consent given another way (signed form, in person, phone
— never "email link") from the console, logged by name. Enrol is disabled for a
child until one or the other has happened, and refused on the server too
(`needs_guardian`).

**Behaviour change to know about:** an application filed before this whose only
consent was the applicant's own tick now shows "no consent yet". The office
records the guardian's consent when they have it.

Tests: `tests/ngvguardian.test.php`; `tests/ngvregister.test.php`'s form check
was rewritten to the new rule.

---

## 29 Oct 2026 — The NGV programme fee, worked off through the internship

Asked: make NGV's full programme fee work like NGG's training fee; one year,
₦240,000 by default and editable; every NGG basis available; remove the
half-year plans; no uniform.

An audit of NGG's fee (run against its real code with a throwaway database)
found it wrong in ways that would have carried across, so this is modelled on
what NGG's fee was MEANT to do rather than copied: see `docs/ngv-fees.md`, "The
programme fee". The NGG findings themselves were reported to the owner and NGG
was left unchanged pending a decision.

New: `lib/NgvProgrammeFee.php`, `ngv_status_log`, the `prog_*` columns on
`ngv_participants`, the fee settings section in the Vanguards console, the
dashboard's "not a bill" explanation (its chip says "% covered", never "Paid").
`tests/ngvprogrammefee.test.php`; three older tests that used "Training Only" as
the second real plan now use a fixture plan, the rule unchanged.

Not yet wired: `freeze()` is called by nothing in production — the registration
desk (next) is where it belongs, so until then nobody new carries the fee.

---

## 29 Oct 2026 — The CACENTRE registration desk; NGG promotions invite rather than enrol

Asked (the concept agreed earlier): an applicant completes registration in
person at a CACENTRE with the signed MoU, their ID and their guarantor; NGG
promotions go through registration day too; the membership fee is taken that
day; the MoU scan is kept.

New: `academy/ngv/desk.php` (plain forms, CSRF field, 303 after success, every
action on the audit trail as `ngv.desk.*`); the desk functions in
`lib/NgvRegistration.php` (`deskState`, `arrive`, `tick`, `guarantorSeen`,
`setMouVersion`, `attachScan`, `complete`); `NgvIntake::registered()`.

Changed:
- `NgvIntake::take` files an invited application instead of making an account.
  It reuses an open application under the same email and name rather than
  filing a second, and holds one under the same email but another name.
  `revoke` withdraws an invitation not yet registered.
- The console: Enrol → Invite to register / Open at the desk; `app_enroll`
  refuses with a pointer to the desk; `app_status` sets only `reviewing` and
  `rejected`. Recording a guardian's consent from the console is gone from the
  screen — it is given in person at the desk now (the action still exists).
- `data/ngv-mou/` is gitignored.

Left as it was: "Enrol by member email" in the console (an existing account
onto the roster without the desk) and the restore path for a vanguard NGG
promotes again after a demotion — both are for people who already registered.

Tests: `tests/ngvregistration.test.php` (desk: 15 checks, including a
mutation run — removing the "still needed" refusal fails four of them),
`tests/ngvintake.test.php` rewritten to the invited flow,
`tests/accountsecurity.test.php`, `ngvregister`, `ngvguardian`, `ngvmanage`,
`ngvconsole` updated; `tests/_ngvdesk.php` is the shared "register at the desk"
helper. Verified live on `php -S` with a throwaway database: found by MoU
reference, early completion refused naming five items, a bad CSRF token
refused, each step 303s, scan stored and served only to an admin, completion
made member #10 with a card and the fee frozen on NGV-MoU-2026.10.


## A second factor on the Studio (Oct 2026)

Audit B16. A Studio sign-in stood on one secret, while the admin roles reach
every member record, every export, the gate passes and the money screens —
and the sister site has required a second factor on exactly those roles for a
year. `lib/AdminMfa.php` is NGG's scheme in this site's shapes, and each part
of it was a fix there:

- **Enrolment is once.** Writing a fresh secret over an existing one, from a
  session that has not yet passed the factor (a first-time enroller has none
  to pass), makes the factor optional: sign in with the password, enrol
  again, satisfy the gate with the secret you chose a moment ago. A lost
  authenticator goes through `reset()`, which another Super Admin runs — and
  never your own, which would be the same hole wearing a different hat.
- **Eight backup codes**, shown once, stored hashed, consumed on use. A
  scheme whose recovery hurts gets turned off.
- **Attempts are counted against the ADMIN**, not the address: a per-IP
  ceiling buys another handful of guesses at a six-digit space. Eight wrong
  codes, fifteen minutes, on the same `lms_login_throttle` table as the
  password lockout.
- **The QR is drawn here** (`AdminMfa::qr`, the chillerlan encoder already in
  the tree). Fetching it from a chart service would put the shared secret in
  somebody else's logs.

The gate is **one sentence**: `av_admin_role()` now answers
`AdminRoles::effective()`, which is the role held or `''` when the factor is
required and unpassed — so `require_admin()`, every NGV page and every API
action is gated with no edit each. `AdminRoles::current()` stays the raw
answer, for the two endpoints that must run before the factor (setting one up,
entering a code) and for the Studio page, which has to tell "not an admin"
from "an admin who has not finished signing in".

The flag rides **inside the signed admin cookie** (a sixth part), so nothing
the browser holds can set it. The five-part cookie is no longer read, as the
three- and four-part ones before it were not: a bridged member's is re-issued
on the next request, and a token session signs in again.

**The break-glass `ADMIN_TOKEN` is exempt**, deliberately: it is a credential
held outside any account, for when the normal road is broken, and requiring
an enrolled authenticator to use the door that exists to route around a broken
door would make it no door at all. It is already bound to the token's
fingerprint, so rotating `ADMIN_TOKEN` ends every such session.

Required for **every** Studio role, not a list of some: an editor reaches
learner records and exports, so a list would drift out of step with what each
role can actually see. Nobody is locked out by the deploy — an admin with no
enrolment is shown the set-up panel at their next visit.

Also fixed here: `tests/volunteers.test.php` logged its leaderboard hours at
today − 7 and today − 14 days and then asserted a rank for THIS CALENDAR
MONTH, so it failed on the 1st to the 14th of every month. Found when the
date rolled into November; it is the test that was wrong, not the code.

Tests: `tests/adminmfa.test.php`, including RFC 6238's own vectors.

## Reading: a sitting at a time (Nov 2026)

The 24-book challenge kept one record per book, written at the end. So the
programme could see that somebody had finished twenty-four and nothing about
the reading — not when it happened, not how long it took, not what they made
of it as they went.

**Every sitting is logged now** (`ngv_reading_sessions`), and a book cannot be
sent with none behind it. A sitting records the day, the minutes, how far
(chapters or pages), where, what it covered, **what they agree with or argue
against and why**, and **the life application**. The mood is the only
optional field. Once the book is sent its
sittings freeze with it: the evidence under a claim a reviewer is reading must
not move any more than the claim does.

**The seven values are on the book list, not on the sitting.** A sitting was
asked which value it grew, briefly, and that was taken back out: what a book
grew in a person is a judgement for a conversation, and the spoken check is
where that conversation already happens. A dropdown at the end of every
sitting would have recorded a guess and then reported on it. What stays is
curation — a book names the values it is **on the list for**
(`ngv_books.value_keys`, from `MentorPortal::VALUES`, no second list, and a
test says so), and the book list page shows what each value is taught as
against how many books speak to it, so a gap is visible before a cohort reads
its way into it. The page says in its own words that this is for choosing
what to add next and is not a measure of anybody's reading.

**The diary has a Reading section.** It reads `NgvReading::sessionsFor()` — it
does not keep a copy, so the record a track lead checks and the page the
member reads back are one thing. Read-only there for the same reason: a
sitting is edited on the book it belongs to. "Download my diary" carries the
reading with it, in date order, which answers the audit's R6: a participant's
sittings are the largest body of personal writing the programme holds about
them and they were in no export at all.

The flow changed shape, so the tests did: a claim is drafted, read in
sittings, then sent. `tests/readingflow.test.php` drives it over HTTP as a
signed-in vanguard, because if the dashboard's endpoint, the claim sheet and
the diary disagree about that, the member is the one who finds out.

## Membership is an act, not an email address (Nov 2026)

An `@afrovanguard.org.ng` address WAS membership, in three places:
`LmsAuth::isOrgMember()` (role **or** org email), account creation at
sign-in (org email ⇒ role `member`), and promotion of an existing learner on
sign-in — by code **and**, separately, by Google. So anybody the organisation
had ever given an address to was a member for ever: a contractor, a one-week
volunteer, somebody who left two years ago, a shared inbox. "Who made this
person a member?" had no answer, because nobody had.

It is an explicit act now, with a record of **who, when and on what basis**,
in the same shape as `Volunteers::isVolunteer()` — a roster an admin writes
to, never inferred. Four states: `verified`, `grandfathered`, `declined` (which
beats both an elevated role and the address) and none. The basis is
**required**: a verification with nothing behind it is the old rule with a
button on it, and the refusal says so.

**Nobody was locked out.** `grandfatherAll()` runs once on the first request
after the deploy and marks everybody the old rule covered. Enforcing
immediately would have locked out everybody the office had not reached, and an
organisation that cannot sign in does not finish the clean-up — it turns the
check off. The pass **claims the marker before working**, because the first
request after a deploy is several processes at once; the claim is
time-limited so a process that dies mid-pass does not stall it for ever.

Studio → Members → **To verify** lists who is waiting and why, with a count on
the tab. A member on an org address who is not verified is TOLD on their own
Account view rather than silently shown less.

The org domain still decides whether a sign-in code is required, which
Workspace account somebody has, how the community segments and which
addresses may hold an elevated role. None of that is membership.

Two things worth keeping: the test suite found the **Google** promotion path,
which the first pass missed — the OTP one was the obvious one and there were
two. And the first version of the claim test asserted only that a running
marker is respected, which passes just as well when nothing ever writes one;
mutation testing caught it, and the claim is its own method now so the write
can be pinned.

See `docs/member-verification.md`.

## Membership classes: built, then removed the same day (Nov 2026)

"Dues vary by user type" was first built as a **membership class** — a list
the office keeps (Student, Working, Volunteer, Associate, Patron, Honorary),
each with its own monthly price, assigned per member with a dated history so
arrears priced each month at the class in force when it fell due. It worked
and it was tested. It was removed within the hour, on the owner's call: *"This
is not how I want it. This would be too stressful. It is just verified and
unverified. Unverified gets just volunteer with limited access."*

That is a better answer, and the reason is worth keeping: the organisation
already had the distinction it needed, in the verification state. Six priced
categories was a second taxonomy to maintain on top of it, and the office is
the one who would have maintained it.

So: **only a verified member owes dues.** An unverified person is a volunteer
with limited access and no bill. `Membership::obligedSql()` carries
`MemberVerification::countsSql()` and `obligation()` answers `unverified` with
that in words.

Two anchoring rules came out of it and are the part most likely to be
re-broken:

- **Dues begin the day somebody first counts as a member.** Verified from
  scratch ⇒ the verification day. Otherwise verifying somebody would hand
  them a year of arrears for months in which they owed nothing.
- **Verifying a grandfathered member changes nothing about their money.**
  They were being charged the day before; the office doing its paperwork must
  not wipe a real debt. `anchorOf()` applies the verification date only when
  there is no `grandfather` row for them.

`git revert` took out the class commit; `grep` for `MemberClasses`,
`member_class` and `mem-class` is clean. `tests/dues.test.php`'s fixtures are
now grandfathered rather than verified, for the same anchoring reason — a
fresh verification would move every anchor to today and every figure in that
file to zero.

One thing to remember if a cache is ever added to a state like this:
`MemberVerification` memoises per request, and a test that put the rows back
with raw SQL left the memo stale, so the next test file in the process read a
state that was no longer in the database. `forget()` exists for that.

## Members and volunteers read books too (Nov 2026)

The 24-book challenge was a NextGen Vanguard thing in the code as well as in
the copy: the only door was the NGV dashboard, gated on enrolment. Reading is
not something the programme does to vanguards, though — it is what the
organisation asks of the people in it, and a member or a volunteer who wanted
to read and be checked hit an `isVanguard()` that had nothing to do with
reading.

`NgvReading::mayRead()` now answers for a vanguard, a **verified** member or a
volunteer. A learner nobody has verified is not included: the reading ends in
a conversation, and there has to be a relationship for that conversation to
happen.

Two structures keep it from forking:

- **`NgvReading::action()`** — every reading action in one place, returning
  null for "not mine" so a route calls it first and carries on. On the NGV
  dashboard it runs ABOVE the enrolment gate; the multipart damage actions
  are gated by name further up, because `php://input` is empty on a multipart
  request and they must be handled before it is read. Getting that order
  wrong ungates them, which it briefly did.
- **`portal/_reading-card.php`** — one card, drawn by the Programme view and
  by the new Reading page. A vanguard does not get the section as well:
  `$mayRead` is "may read AND is not a vanguard".

Screenshots earned their keep again, three defects deep. The Reading page
drew the claim sheet with no script and no CSRF token behind it — both come
from `academy/ngv/_dashboard-body.php`, which only a vanguard's view includes
— so every save came back **"Bad token."** The sheet also still said "from
the programme's book list" and "your track lead may ask you about this" to
people with neither. And the sitting panel was still offering to show **which
of the seven values** a book was growing, a week after the values were taken
out of reading entirely. None of the three was visible to 7,000 assertions.

---

## Courses count too (2026-11-03)

Reading was half the learning record. Courses are the other half, and most of
them are taken somewhere else — freeCodeCamp, Google, Microsoft, a tutor at
the centre — so the organisation held no record of them at all.
`lib/NgvCourses.php` is the second half, deliberately the same shape as the
first: pick it, log the time sitting by sitting, write what you made of it,
have a person check it. `docs/ngv-courses.md` is the reference.

Three things the owner corrected mid-build, each of which changed the code:

- **The target is asymmetric.** A vanguard is asked for **12 a year**.
  Everybody else has **no target and no clock** and may set one of their own.
  A progress bar reading "3 of 12" to somebody who never agreed to twelve is
  a reproach, not information, and `targetFor()` is the one place that
  answers it.
- **The list is a menu with a required start.** Only **Foundation** is asked
  of every vanguard (`REQUIRED_GROUP`); Business, Art, Media and Tech are
  chosen with a track in mind. Drawing all eighteen as compulsory tells an
  Art-track vanguard they are fourteen behind. `progress()` counts the
  foundation separately and only that group is marked on the card.
- **A certificate is evidence beside the claim, never the claim itself.** It
  changes no status, and a claim with a certificate and no sittings still
  cannot be sent. The sheet says so in its own copy, because somebody who
  thinks the upload is the point will stop writing.

Two defects found by driving the real screens, not by the suite:

- **"Start the book first, then log your reading of it."** The sheet offers
  "Log a sitting" the moment a book is picked, so somebody chose their book,
  wrote three paragraphs about an evening's reading, pressed save and lost it
  to a sentence telling them to have done something they had no way of
  knowing about. Both `logSession()` methods open the draft themselves now,
  from the book or course being logged against; the clients send `book_id` /
  `started_on` so they can. This had been live for reading since the sittings
  went in.
- **"Member #412."** The review queues join `ngv_participants` for the name,
  which answers for a vanguard and for nobody else — and reading has been a
  member's and a volunteer's since the verification work. Every one of them
  reached the desk without a name. `NgvReading::nameRows()` fills them in
  with ONE query, and both queues use it.

7,135 assertions across 175 files. Four guards were mutation-tested: dropping
the foundation count, moving `REQUIRED_GROUP`, no-opping `nameRows()`, and
putting the "start it first" refusal back — each failed only its own test.

---

## E-versions of the books (2026-11-03)

A book nobody can get hold of is a book nobody reads, and the list assumed
every reader could find a copy. Each book may now carry an **e-version**: a
PDF or EPUB the office holds, or a link to where the book is free and
legitimate. Both, because the office has some of each — a field that took
only one would push the other into the note, where nothing can open it. It is
never required, and a book without one is simply a book somebody borrows.
`docs/ngv-reading.md` has the reference.

Three things that needed care:

- **An EPUB cannot be identified by its sniffed type or its name.** fileinfo
  on a shared host often calls one `application/zip`, so the sniff alone
  rejects real books; and `/uploads` is under the web root, so the `.epub`
  name alone is not something to trust. The format settles it: the spec puts
  `mimetypeapplication/epub+zip` at byte 30, and `isEpub()` reads it there.
  `Storage::safeExt` also had to learn `epub`, or every one would have been
  stored as `.bin` and no phone would open it.
- **The size limit has to be the server's own.** PHP drops an upload over
  `upload_max_filesize` before any of our code runs — `$_FILES` comes back
  empty — so a page claiming 25MB on a host capped at 2M can only report "no
  file arrived", which sends an operator looking for a problem with the file.
  `uploadLimitBytes()` reads the real number (2MB on the dev host), the screen
  states it, and the browser refuses an oversized file up front. Anything
  larger goes in as a link.
- **A failed upload is not a note edit.** The first version let a field with
  no usable file fall through to "save the note", so a 12MB book PHP had
  already refused was answered with "Note saved" over a book that still had no
  copy. `UPLOAD_ERR_NO_FILE` and a real upload error are different answers
  now. Its own test crashed rather than failing when mutated, which is how the
  conflation was found.

And one more nameless-row fix of the same family as the review queues: the
**reviewers list on the book list page** called a checker who is not a
vanguard "Member #66" — on the very screen that had just granted them the
review. `nameRows()` took a key argument and now fills that list too.

7,241 assertions across 176 files. Five guards mutation-tested: the https-only
link, the EPUB byte check, the `.epub` extension, the failed-upload branch,
and the reviewer naming. Verified in a browser: a real EPUB uploaded through
the book list, served back as `application/epub+zip`, a Gutenberg link added
with its note, and both reachable from the member's shelf and claim sheet.

---

## The course names were a brainstorm, not a curriculum (2026-11-03)

The first version of the course list shipped the shorthand the owner wrote
while thinking out loud, verbatim: `Designs Colour`, `Acting / Music
Instrument` — two courses on one line — and a course called `FreeCodeCamp`,
which is a provider, not a course. It went on screen as the programme's
published curriculum. That was mine to catch and I did not.

`SEED` is written as a curriculum now: a real title, a named provider, and a
one-line note saying what each one covers (eighteen bare titles tell somebody
choosing between them nothing). The note shows on the member's row and in the
sheet.

The interesting part is the correction, because `seed()` only ever fills an
empty table — a list already seeded cannot be reseeded. `fixSeedNames()` runs
once from `ensure()` and renames those rows in place, under two guards that
are the whole point:

- **`created_by = 0`** — ours. The first version checked only "has it been
  edited", and every fresh row has `created_at` equal to `updated_at`, so a
  course the office typed a minute earlier looked untouched and was renamed
  under them. Its test caught that.
- **`updated_at` still equal to `created_at`** — an office that has named a
  course keeps its name.

It also sets each row's position, because the order changed with the names;
retires `FreeCodeCamp` rather than deleting it, since a claim has to keep
resolving; and adds `Learning an Instrument` only where the row it was split
from is actually present. Claims are not rewritten: a verified course keeps
the title it was verified under, and a draft picks the new one up by itself
because `save()` re-reads it.

7,264 assertions across 176 files. The correction is tested against the state
it migrates — a fresh database is seeded with the NEW names, so asserting on
one would prove nothing — by planting the shorthand rows exactly as `seed()`
left them and running it over them. Five guards mutation-tested.

---

## "Your week": a card that measured the window (2026-11-03)

The owner sent back a screenshot of the Today page's week card at 417px: the
event's title rendered as **"C.."**, its date wrapping one word per line down
ten rows, and the line **"Nothing in your calendar for the next three weeks.
A clear run."** printed directly above an event.

Three defects, one root cause and one of its own.

**The card measured the window.** `.hv-ag` is a three-column grid — date,
text, actions — and the phone rule that stacks it was a
`@media (max-width: 720px)`. This card is one column of a grid that goes from
four columns to one, so it is ~420px wide in a 1400px window: the media query
said "wide", the `auto` actions column took what three buttons wanted, and
`minmax(0,1fr)` collapsed to twenty pixels. Every `.hv-card` is now a
container (`container:hvcard / inline-size`) and the row answers to the
card's own width. The window-measuring copy had to be **deleted**, not left
alongside — it is later in the file at equal specificity, so it won and the
container rule did nothing. The tasks row on the neighbouring card had the
identical rule and is converted too; one button squeezes less than three,
which is the only reason it was not in the screenshot.

**A one-line ellipsis in a narrow column names nothing.** `white-space:nowrap`
+ `text-overflow:ellipsis` is why the title was "C..". Two lines, then clip.

**"A clear run" was about a different list.** `#hvWeek` is the member's own
calendar feed; the Events list below it is the programme's, from another
source entirely. Its empty line was printed whenever the feed was empty — so
the card said nothing was coming up and then listed something. The feed now
knows whether events follow (`data-has-events`) and says only what it knows.

And one found while reproducing it: **`SiteEvents::where()` said the place
twice** — "Online, Online, Africa". The guard asked only whether the location
sat inside the venue, which is the rarer way round; the common one, a venue
inside the location, went straight through.

7,276 assertions across 176 files. Four guards mutation-tested. Verified in a
browser at the reported size and, more to the point, at a **417px card in a
1400px window** — the case a media query cannot see.

## 2026-11-04 — November audit: Academy, NGV, database layer

Every finding of the audit is fixed; `tests/audit-2026-11.test.php` holds one
case per finding. The database half was run for real against MySQL 8.0.46
(strict mode) and PostgreSQL 16, not only read.

- **Academy.** Pass codes never leave the server (`AcademyRepository::publicView`,
  `PUBLIC_COLS`); learners act on published courses only; a quiz lesson is
  completed by passing it and a certificate needs every quiz passed; an
  instructor teaches their own courses (`LmsRepository::teaches`); links are read
  as a browser reads them; a lesson video frames only `Embeds::iframeSrc()`;
  JSON-LD is `JSON_HEX_TAG`; a live class's calendar entry is signed per
  recipient (`LmsDrip::classSig`).
- **Why edits took days to show.** The host stamps every response with
  `max-age=604800`, and API answers carried no header of their own. `json_out`
  is `no-store`, `.htaccess` gives HTML and JSON no lifetime, and the admin and
  Studio fetch with `cache: 'no-store'`.
- **NGV.** A new training fee releases a voided month (`NgvLedger::VOID_SLOT`);
  a declined leave is fined; nobody changes their own enrolment, fee or fines;
  the desk records the membership fee, not any sum.
- **MySQL 8.** `Database::mysqlDdl()`: TEXT defaults as `DEFAULT ('…')`, inline
  REFERENCES as table-level FOREIGN KEYs. An existing MySQL database gets its
  keys where no row breaks them; the rest are listed on Health.
- **Schema.** Server databases sync from `db/schema.sql` itself; a failed step
  is retried, never stamped; the verification backfill finishes on a later run.
- **Migration.** Every source table is created or named; progress saved per
  slice under a lock with a 20s cap; Postgres serials reset; nothing is moved
  out of a fallback database.
- **Ops.** Docker data lives on volumes, never over `db/`; APP_KEY required;
  PHP 8.4; nginx deny rules in DEPLOY.md; Postgres backups; busy_timeout
  independent of WAL; timestamps UTC throughout; the one-time superadmin
  password sealed and expiring after a week.
- **Rotate the pass codes.** Every restricted course's pass code was readable
  by anyone before this change. Set new ones in the Studio.

### Deeper pass (same day)

Traced what the first pass did not: every upload path, the payment
confirmations, sign-in (password, code, Google, reset, verification),
ownership checks on member and mentor records, server-side fetches, the
admin role lists, webhooks and integrations, exports, redirects, API tokens.
Seven defects, all fixed and pinned in `tests/audit-2026-11.test.php`:

- `Otp::check` claims a try in the WHERE of its UPDATE and spends a code once.
  Proven on MySQL 8 with 19 simultaneous guesses: the counter stops at the cap
  and the right code is refused afterwards.
- A password reset spends its link before setting the password, retires live
  sign-in codes, and emails the owner afterwards.
- A verification link no longer signs in a suspended account.
- `finalizePayment` refuses a non-naira payment for a course or membership.
- `AvWeb` pins cURL to the address it checked (`CURLOPT_RESOLVE`), closing DNS
  rebinding past the private-address check.

Checked and sound: uploads (bytes decide the extension, /uploads cannot run
code, scans under data/), payment idempotency and ownership, Google state and
nonce, account email changes, mentor and mentorship ownership, the editor
deny-list (content only), XML parsing, CSV formula escaping, redirects,
integration signatures and expiry, API token hashing and scopes.

## 2026-11-04 — The Academy as a course platform

The LMS was a reading list with optional quizzes. It now has the structure a
learner expects from a course platform. `lib/LmsCourseware.php` holds the new
parts; `tests/courseware.test.php` (125 checks) pins each promise; MySQL 8 and
Postgres 16 were run for real, fresh and migrated.

- **Items, not lessons.** A module has a summary and learning objectives. An
  item is a video, reading, graded quiz, practice quiz, assignment or
  discussion prompt (`LmsRepository::lessonType`, one resolver). Each has a
  grade weight.
- **Quizzes.** One answer, several answers or true/false, with an explanation
  per question and an optional attempt limit. A practice quiz completes on any
  score and never counts; a graded one completes on a pass. The answer key is
  only shown on practice, once passed, or when attempts run out. Old quizzes
  read as graded, unlimited and single-answer — what they always were. The
  Studio saves through the same `normaliseQuestion()` the player reads with.
- **Assignments.** Learners submit text and/or a link; instructors grade
  (0–100) or return with feedback from `/academy/teach/grading`. A pass is
  final; a fail or a return can be resubmitted. Permission is
  `LmsRepository::teaches()` per submission, never the queue's list.
- **A certificate certifies a pass.** Every item done, every graded item
  passed, and the weighted grade at or above the course's `pass_mark`.
  `requirementsMet()` is the one answer; the grades page, the issue path and
  completion all ask it. A course with no graded work certifies on completion,
  as before. An unearned certificate link now goes to the grades page.
- **Discussions.** Every course has a forum (`/academy/<course>/discussions`);
  a discussion item is completed by replying to its prompt. Instructors pin,
  close and hide. A paid or restricted course's forum is read by its learners
  only — the prompts are course content.
- **Reviews.** 1–5 stars and text, one per learner who took the course;
  summary, distribution and `aggregateRating` on the course page.
- **Programmes.** A series of courses with its own certificate (`AVP-` serial,
  checked by the same verify page). Built in the Studio's Programmes view.
- **Course page.** Skills, prerequisites, language, total time, suggested pace,
  the syllabus by module with objectives and item kinds, reviews, "part of"
  a programme, and the pass rule stated wherever the certificate is mentioned.
- **Catalogue.** Search covers skills and every word must match; filter by
  track, level and price; sort by popularity, rating, newest or length. It is a
  GET form, so a filtered view is a shareable link and works without script.
  Its figures are grouped queries — it was four queries a course.
- **My learning** (`/academy/my`): resume at the next item with a suggested
  date (the course's pace spread over its modules; nothing locks), a "behind"
  flag, assignment feedback, programmes, completed courses.
- **Reserved slugs.** A course cannot be called `my`, `programmes`, `teach`…;
  it would sit behind the page of that name. It gets `-course` appended.
- **Postgres caught one.** `graded_at` stays text there while `updated_at` is
  a timestamp, so they cannot be COALESCEd; grading stamps `updated_at` and
  everything sorts on that.
---

## The Academy: grades, discussions and a study coach (2026-11-08)

Audited the Academy end to end as a learner and as an instructor. The player
itself is good — contents, notes, quizzes, up-next, keyboard shortcuts. What
was missing is what a course is for once there is more than one person on it.
`docs/academy-learning.md` is the reference.

**Grades were write-only.** `quiz_attempts` has been written on every
submission since the LMS shipped and read back by NOTHING. A learner saw a
score for the two seconds the page held it; an instructor could not see one
at all. There is a Grades tab now, and a gradebook. The best attempt counts,
never the last — the quiz copy invites a retake and a scheme that reads the
most recent attempt punishes somebody for taking it. The average is over what
has been attempted, because averaging an unreached quiz as a nought tells a
learner three lessons in that they are failing.

**There were no discussions at all.** `lib/LmsDiscussion.php`: one thread per
lesson, replies one level deep, gated on exactly who may read the lesson —
a discussion is part of its lesson, so it cannot be a looser gate. A removal
keeps the row and darkens the body, because a row that silently disappears
makes a reply to it read as a reply to nothing. The instructor's half is the
reason it is worth having: unanswered questions first, on their dashboard.

**Instructors could not reach their own dashboard.** `promoteToInstructor()`
promoted only a row whose role was exactly `'learner'`. Accounts become
`'member'` on joining or paying — 25 of 28 here — so assigning a course to a
real person set `courses.instructor_id`, left the role alone, reported
success, and locked them out of the course they had just been given. Fixed to
promote anybody below instructor while never demoting anybody above it.

**The study coach.** First pass was a one-shot ask box at the bottom of the
lesson; the owner sent it back, correctly, as not what a course coach is. It
is a drawer on the lesson's own rail now, opened from a control always on
screen, holding a conversation whose earlier turns travel with each message,
with four quick actions — summarise, explain simply, give an example, quiz me
— and practice that gives feedback and records nothing.

Three properties hold it up, and the third is the one to keep:

- Grounded in the lesson text, with a FIXED refusal sentence that the screen
  reads to offer the discussion instead. The wording is a contract between
  the prompt and the code.
- Labelled on every answer, with a link to a person.
- **It cannot grade.** Not as a promise in a prompt: the file cannot reach
  `gradeQuiz`, `markComplete`, `issueCertificate` or any table behind them,
  and the test asserts those strings are absent from it. Off by default
  (`academy.coach`), silent with no provider configured.

Two things caught by the repo's own standards while building: `avac.test.php`
rejected the native `confirm`/`prompt` I had used for moderation (replaced
with in-page confirmation, which is better anyway), and `.avle-keys` was
already the keyboard-hint class that is hidden under 640px — the summary box
would have vanished on every phone.

7,352 assertions across 177 files. Five guards mutation-tested: best-vs-last
attempt, the average's denominator, the promotion rule, removal-keeps-the-row,
and the history relabelling. Driven in a browser throughout, including the
coach end to end against a stub speaking the real provider wire format.

---

## Bank transfers are two-person, in the Studio (2026-11-18)

From the administration audit (`docs/audits/2026-11-18-administration.md`).
A bank-transfer donation was recorded from a form on the donor dashboard that
took the master `ADMIN_TOKEN`: nobody named, no second factor, nobody else
looking. It is now `lib/BankGifts.php` and Studio → Money → Bank transfers:
one admin records what the statement shows (held: nothing counted, no
receipt), a different admin verifies it (then stored through
`Donations::storeIfNew()` and receipted through `Donations::sendReceipt()`, the
one receipt helper). The recorder cannot verify; the token cannot do either
(`no_actor`). `record_bank_transfer` and `verify_admin_token` answer 410.
Tests: `tests/bankgifts.test.php`; `security.test.php` now asserts nothing in
process-donation.php takes the token. Driven in Chromium with two real admins
and real second factors.

Found alongside, not yet fixed: the Studio API's role gate is a deny-list
(an action not in `$managementOnly` is open to editors). Next in the plan.

## One list of Studio sections; the server gate is closed by default (2026-11-18)

`lib/StudioSections.php` is the only list of the Studio's sections: the
sidebar is drawn from it (`StudioSections::navHtml()`, byte-identical to the
old hand-written markup), and admin/app.js reads each screen's least role from
the JSON the page carries — its own `TAB_MIN` table is gone. A section missing
from it needs a Super Admin. An unknown screen name now lands on the Overview
(it fell through to the Inbox).

The API's gate was a deny-list: an action not in `$managementOnly` was an
editor's. `$editorAllowed` now names what editors may do; an action in none
of the three lists is refused below Super Admin and logged. That found real
drift — `cel_*`, `comm_*` and `art_*` were open to editors on the server while
their screens were hidden from them; they are management now.
`tests/studioregistry.test.php` holds all of it (mutation-tested: an unlisted
action and an editor-open hidden section both fail it). Add a section to the
registry and nowhere else in the nav; add an action to exactly one list.

## The Overview opens on "Waiting on you" (2026-11-18)

`lib/StudioToday.php` + `?action=today`: every queue in the Studio that needs a
person, counted, each opening the screen (and member-desk pane) that resolves
it. Shown only where the viewer's role may open that screen (read from
`StudioSections`), so an editor never sees money or the member desk. A queue
whose count throws is listed as "could not be counted", never as nothing
waiting — which is why `BankGifts::pendingCount()` no longer swallows errors.
Four states on screen: loading, nothing waiting, could-not-count, could-not-load
with Retry. Tests: `tests/studiotoday.test.php`; driven in Chromium across an
admin, a second admin and an editor. To add a queue, add one row to
`StudioToday::sources()`.

## The Studio's screen is in the address; one search (Ctrl+K) (2026-11-18)

`#gifts`, `#members/offline`: opening a screen writes it to the address
(pushState), Back and Forward reopen it (popstate), a refresh stays on it, and
a link can be sent. A screen the viewer's role may not open is dropped from the
address. Ctrl+K (or Find in the header) searches every Studio screen the viewer
may open, the member desk's panes, and the other staff consoles listed in
`StudioSections::CONSOLES` — a labelled dialog, arrow keys, Enter, Escape
returns focus. Driven in Chromium (16 checks, admin and editor).

## The Studio, in NGG's Control Room style; NGV and Appeals inside it (2026-11-18)

- **Sidebar by job**, from `StudioSections` alone: People (Members, NextGen
  Vanguard, Mentorship, Team directory, Celebrations), Money (Bank transfers,
  Appeals), Content, Programmes, Settings (nine system screens, **folded** by
  default and unfolding when one of them is opened), Help.
- **NextGen Vanguard and Appeals are Studio sections now.** A registry entry
  with `frames` is a console of its own pages, opened inside the Studio one tab
  each (`#ngv/fines`), with "Open on its own". Each page includes
  `academy/ngv/_in-studio.php`, which — only when framed by the Studio — hides
  the page's title and its links to the other console pages, keeps its own
  buttons and status line, and hides the public cookie notice. Opened alone,
  every page is unchanged. The Quest desk stays a separate console in Ctrl+K.
- **The Control Room skin** (end of admin/admin.css): Geist (self-hosted,
  SIL OFL in `assets/site/fonts/licenses/`), neutral greys, ink for the live
  state and the primary button, gold kept for money and focus, 8/10/14 radii,
  compact rows, a light top bar; dark theme to match. Tokens are scoped to
  `body.studio`, so the public site keeps its look. No `!important`.
- Phone header: Find, View site and Log out become icons (named for screen
  readers) so the bar is one row; the Overview's six cards sit three, two or
  one to a row by the panel's own width.
Verified in Chromium: bank transfers (13), editor (7), Today (7), links and
search (17), NGV and the sidebar (14); full suite 10,211.

## Afrovanguard members have a lateness time; Attendance is one organised screen (2026-11-19)

The owner: "Afrovanguard attendance and settings needs to be more structured
and organized. Afrovanguard members should have a lateness time just like NGG
has."

- **Lateness, NGG's way.** New rules `gate.lateness_on`, `gate.resumption_ngv`
  (07:00, the spreadsheet's), `gate.resumption_member` (09:00),
  `gate.grace_minutes` (10), and a `time` rule type (HH:MM, refused
  otherwise). `GateAttendance::punctualityFor()` answers the gate's lookup with
  the member's own rule — the contract NGG answers (`gate_person_punctuality`),
  which gate.ts already grades by — so the desk records what Afrovanguard will,
  not the location's hours. `null` (no lateness) on a day not theirs, a holiday,
  or with lateness off; always sent, so the gate never falls back to the
  location for an Afrovanguard member. Late minutes count from the resumption
  time, as NGG's do.
- **People → Attendance** in the Studio: *The day* (any date: counts, each
  arrival with its time and minutes late, who is expected and not in) and
  *Settings* in `GateAttendance::SETTING_GROUPS` — When people are expected,
  Lateness, Absence (an admin's), Fines and the gate pass, Points (a Super
  Admin's, read-only to an admin). Programme days are day toggles; holidays a
  list of dates. Saves go through `rules_save`, so audit and undo are the same;
  an admin's save passes only if every key is theirs to set.
- **Two defects fixed on the way.** `gate.holidays` could never be emptied once
  set (csv without `allow_empty`). And Undo replayed any rule change for any
  admin, so an admin could reverse a Super Admin's fine or promotion rule; an
  admin may now undo only the attendance keys they could have set.
Tests: `tests/attendancesettings.test.php`; `gateattendance.test.php` now
expects `punctuality` in what the gate is told. Driven in Chromium (12 checks).

## The money desk, and Money as a trust granted per person (2026-11-19)

The last two items of the administration audit.

- **Money is a trust, not a role** (`AdminRoles::CAPS`, `admin_users.caps`),
  as NGG keeps fees out of every bundle. A Super Admin holds it; any other admin
  must be granted it by name in Team & roles ("Money access", logged). Every
  money action is behind one list and one refusal in admin/api.php
  (`$moneyOnly`, `needs_money`); the Money screens carry `cap: money` in
  `StudioSections`, so the sidebar, search and links hide them; the Today
  queue's bank-transfer row and the Appeals console need it too.
  **On deploy, existing admins lose the Money screens until a Super Admin
  grants them** — deliberate.
- **The ledger** (`donations_ledger`, `Donations::ledgerAdd/ledger/donors/
  summary`): every gift kept for good with the donor's real name, passed
  privately (`storeIfNew(..., $private)`) so the display file — which the
  public wall reads — still says "Anonymous" for anyone off the wall. No public
  page reads the ledger. Gifts from before are carried over from the file once
  (`ledgerBackfill`). In-kind gifts are recorded too.
- **Money → Donations**: Gifts (search, appeal, kind, dates; true total and sum
  for the filter; paged; who recorded and confirmed a bank gift) and Donors
  (one row per email; segments: gave last year and not yet this year — LYBUNT,
  new this year, give regularly; retention = last year's donors who gave
  again). Export CSV of the filter, logged, formula-safe.
Tests: `tests/moneydesk.test.php`; the Today test covers the trust. Driven in
Chromium: record → verify → ledger with the real name, wall still silent,
donors, export, an admin without Money refused everywhere until a Super Admin
grants it (18 checks); every earlier browser check rerun and passing.

## Member evaluation, and NextGen Vanguard as part of Members (2026-11-19)

Asked for: "focus more on effective member management and evaluation;
NextGen Vanguards are members — merge them".

- **How they are doing** (`lib/MemberEvaluation.php`, read by `roster_get`):
  opening a member now starts with their record side by side — attendance at
  the gate over 90 days (came, on time, late and by how many minutes, absent,
  streak), commitments kept, their level and what stands between them and the
  next, fines owing and months behind on dues — and one standing (Doing well /
  Steady / Needs attention) **with its reasons written out**. Records only, no
  AI. A judgement needs evidence: attendance is judged on 5+ counted days,
  commitments on 3+ settled; too little is said, not scored. A part that fails
  to read is named (`unavailable`), never shown as zero.
- **A vanguard's programme is a block of their member record**: status,
  track, cohort, months in and end date, points, probation, programme account,
  NGV card, and buttons straight to their NGV record, the fines desk and NGV
  attendance. Probation counts as a concern on the member's standing.
- **Attendance tiles** on the Members dashboard: attendance under 70%
  (90 days), late 3+ times (30 days), attending and on time (90%+, on time
  85%+). They are roster segments, so each is a list, a filter and an export.
  The thresholds are `MemberEvaluation`'s constants, used by both, so a tile
  and the drawer cannot disagree. (The day minimum is inlined in the SQL: a
  bound value arrives as text, and SQLite ranks every number below every text,
  so `>= '5'` was never true.)
- **NextGen Vanguard is part of Members** in the Studio: `parent: members` in
  `StudioSections`. It has no sidebar entry of its own; it opens from the
  Members tab row ("NextGen Vanguard →") and from a vanguard's record, Members
  stays lit, and its screen says "← Members". `#ngv/...` links still land —
  the address parser now resolves a section from the registry, not from the
  presence of a sidebar tab (which had silently dropped every NGV deep link).
Tests: `tests/memberevaluation.test.php` (18), the registry test (parent).
Driven in Chromium: tiles → list → drawer with reasons, vanguard block,
programme record opened inside the Studio, Members lit, back link, deep link
(16 checks); the NGV console check rerun through Members (14 checks).

## Following up, and seeing it early (2026-11-19)

"Research and improve" on member management and evaluation. What the research
said, and what changed for it:

- **A flag nobody owns changes nothing.** Harvard CEPR found one district's
  attendance early-warning system had no measurable effect; the systems that
  worked kept a shared log of who intervened and what happened. So
  **follow-ups** (`lib/MemberFollowUps.php`, table `member_followups`): from a
  member's record, an admin starts one — what for (filled in from the first
  concern), who (an admin; editors cannot open the member desk), by when
  (today to 60 days). One open per member, so two people do not call the same
  family. It is closed as done or cancelled **with what happened**, and that
  outcome is written into the member's notes, dated and signed. Opens and
  closes are audited. Due or late follow-ups are a roster list and a
  dashboard tile ("Follow-ups due", "Being followed up") and a line on the
  Overview's Today queue; a late one is a concern on the member's standing.
- **Tardiness and a falling rate come before chronic absence**, and the
  first weeks are when to act. So the evaluation has a **trend**: the last 30
  days against the 60 before (each on 3+ counted days; a shift of 15 points
  or more). "Slipping" is a concern even while the 90-day rate is still fine
  (100% → 25% with 70% overall); "improving" is a strength.
- **Being a first-year member is the main predictor of leaving** (4-H
  retention study). The record says "First year" (from the joined date, else
  the account's), and a first-year member with any concern gets "follow up
  early".
Also: `tests/ngvcourses.test.php` built "tomorrow" in UTC, which after 23:00
UTC is already today in Lagos, so it failed every night; it now uses the
programme's clock.
Tests: `tests/memberfollowups.test.php` (22). Driven in Chromium: tiles,
trend, first-year flag, start and close a follow-up, outcome in the notes
(22 checks in the members run).
