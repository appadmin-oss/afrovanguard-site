# Audit: management, design and development — Afrovanguard and NGV against NGG and leading systems

Date: 2026-12-05. Scope: how staff run Afrovanguard (AV) and NextGen Vanguard (NGV) in `afrovanguard-site`, and how designers and developers build and ship it, compared with NGG (`nextgengen`) and with practice at leading products. Read-only survey of both codebases; the claims that drive the findings were re-checked in the code. Measured against the organisation's Five Operating Tests: repeatable without the founder, visible without chasing, owned, proven, scales without proportional overhead.

---

## 1. Verdict in one paragraph

AV/NGV is ahead of NGG on **due process and money controls** (two-person holds over ₦5,000 with 30-day aggregation, offline payment only by Super Admin exception, approvals that expire, notice/decision/appeal on every sanction, escalation sweeps, daily staff and weekly committee lists) and on **developer gates** (WCAG 2.2 accessibility job and MySQL run on every push, encrypted off-site backups). NGG is ahead on **who may do what** (16 capabilities, 7 tiered roles, per-centre scoping, a read-only auditor, no grant above your own tier, last-Super-Admin lockout guard), on **owned work** (support cases with priorities, response targets and an assignee), on **finance reconciliation** (Paystack sweep and an unapplied-money queue), on **audit search and export**, and on **design and engineering structure** (one admin component layer, versioned migrations, an engineering handbook). Neither has a tamper-evident audit log, before/after values on most changes, owners and escalation on most queues, scheduled finance or board reporting, periodic access review, staging and rollback, or production alerting.

---

## 2. The yardstick: principles from leading systems

| # | Principle | Where it is standard practice |
|---|---|---|
| P1 | **Least privilege by capability and scope**: roles are bundles of permissions; access can be narrowed to a centre or record; a read-only auditor exists | Salesforce (profiles, permission sets, sharing), Google Workspace admin roles, AWS IAM |
| P2 | **Maker-checker on money, access and configuration**: the person who asks never approves; no one grants access alone | Banking core systems, Stripe and Paystack team approvals, SOX controls |
| P3 | **Every queue item has an owner, a target time and an escalation** | Zendesk, ServiceNow, Linear, Jira Service Management |
| P4 | **Tamper-evident audit with before and after values, searchable and exportable** | AWS CloudTrail (log integrity validation), GitHub audit log, Okta System Log |
| P5 | **Joiner–mover–leaver and periodic access review**: last-used tracking, quarterly attestation, delegation while away, no orphan Super Admin | Okta, Workday, ISO 27001 A.5.18 |
| P6 | **Reconciliation as a queue, not a log line**: every payment matched or explained | Stripe Dashboard, Xero bank reconciliation |
| P7 | **Configuration is versioned data**: history, diff, rollback, two-person for sensitive keys | LaunchDarkly, Terraform, Shopify admin history |
| P8 | **Scheduled reporting from computed figures**: one finance pack and one board pack, on a calendar | Workday, Xero, NetSuite |
| P9 | **One design system and one admin component kit, enforced by tests** | GOV.UK Design System, Atlassian, Shopify Polaris |
| P10 | **Ship safely**: review, versioned migrations, staging, one-command rollback, alerting, dependency scanning | Google SRE, GitHub flow, Vercel previews |
| P11 | **Privacy requests are tracked cases** with deadlines (NDPA/GDPR) | OneTrust, Transcend |

---

## 3. Five Operating Tests scorecard

Pass = the capability works today with evidence; Partial = parts exist; Fail = absent.

| Test | AV | NGV | NGG |
|---|---|---|---|
| **Repeatable** (written runbook, executed by a non-designer) | Partial — rich `docs/`, few runbooks with owners; no README | Partial — `ngv-fees.md`, `enforcement.md`; no desk SOPs | Partial — 5,900-line `ADMIN-GUIDE.md`, `CLAUDE.md`; no offboarding or incident runbook |
| **Visible** (state seen without chasing) | Pass — Studio Today, daily staff list, weekly committee list | Partial — holds, sanctions and gate excuses missing from Studio Today | Partial — "Needs you" with ageing; no digest, no ageing reminders |
| **Owned** (named owner per item) | Fail — only member follow-ups have an owner | Fail — shared pools | Partial — support cases only |
| **Proven** (tests prove the control) | Pass — ~26 enforcement suites with mutation checks; WCAG gate in CI | Pass — ledger, fines, holds suites | Partial — strong PHP suite; browser and a11y suites not in CI |
| **Scales** (no proportional overhead) | Partial — dry-run imports, bulk with per-row results; no undo, no shared admin kit | Fail — no NGV roles, every admin sees every NGV desk, no NGV exports | Partial — scoped roles and bulk layer; no backups, dist committed |

---

## 4. Management, side by side

| Area | AV / NGV | NGG | Better |
|---|---|---|---|
| Roles | 3 ranks + one "money" trust; deny-by-default action lists, tested. **NGV has no roles of its own** — any admin runs every NGV desk | 7 tiered roles, 16 capabilities, per-person extras, **per-centre scoping**, read-only auditor | NGG |
| Granting access | One Super Admin adds anyone, a Super Admin included; **no guard against removing yourself or the last Super Admin** (`AdminRoles::remove`); `added_by` always stored as `token` | No grant above own tier; last-Super-Admin guard; role change revokes sessions; still one person | NGG |
| Maker-checker | Approvals queue (admin suspensions, email changes, bulk cancels, **every level change**), expire after 14 days; NGV money > ₦5,000 with 30-day aggregation; offline payments; bank gifts; sanctions | Queued roles only; bank-account change; offline payment; provider keys; appeals. **Waivers and voids one-person with no own-account guard**; approvals never expire | AV/NGV |
| Still one person | Super Admin suspensions, email changes, dues cancels; any admin: dues waivers and lifetime grants, bulk grant of 500, NGV status/plan/end date, NGV adjustments of any size, bulk fines of 1,000, **fine catalogue (any admin, ₦0–₦10M, audit without amounts)**; ADMIN_TOKEN acts as nobody | Admin/Super Admin everything; role grants; fee prices | Both weak |
| Queues | Studio Today (role-filtered, errors not shown as zero) + daily list with oldest age; escalation for sanctions, safeguarding; no owner except follow-ups | "Needs you" sorted oldest first; **support cases with P1–P4 targets, assignee, "mine"**; no escalation | Mixed |
| Audit | One table, broad, actor named, undo payloads; capped 300 rows, area filter only, **no search, no export**, few old values | Broad, **actor/event filters, CSV export 20,000 rows**; few old values; noise pruned at 180 days | NGG |
| Reporting | Weekly/monthly leadership brief (mentorship), data CSVs; **no NGV ledger/arrears export, no finance or board pack** | Analytics workspace, CSV and PDF, fees journal; no scheduled or board reports | NGG |
| People ops | Immediate revocation; Workspace leaver closes the account; no access review, no delegation | Invite on grant, session revoke, instructor leave/offboard with cover list, status board flags dormant/no-2FA | NGG |
| Bulk | Dry-run digest bound to apply (members, NGV fines); per-row results; no undo | Same digest pattern; shared bulk layer with caps; client undo toast | Even |
| Configuration | AvRules typed, audited, **undoable**; CMS revisions; NGV pages one step back | Key/value with updatedBy; no history | AV |
| Staff reminders | Daily list, weekly committee list, held-money alert, escalation sweeps | Arrival alerts throttled; nothing for ageing items | AV |
| Finance | Paystack first; ledger never deletes; receipts and statements. **Unpostable webhooks go to `error_log` only** | **Paystack sweep and unapplied-money queue with reasons**; re-used bank reference refused | NGG |
| Privacy | No access/erasure tooling | Member self-export; audited erase; no request queue | NGG |

---

## 5. Design and development, side by side

| Area | AV (this repo) | NGG | Better |
|---|---|---|---|
| Design tokens | `assets/site/tokens.css` documented, but ~30% adoption; 7 legacy namespaces; **NGV staff pages entirely off-system** (`academy/ngv/_staff-style.php`, 16 inline `<style>` blocks) | Closed scales tested; two monolithic stylesheets; ~4,000 inline styles | NGG |
| Admin UI kit | Three admin surfaces, no shared table/form/empty-state partial; 10 empty-state class names; 85 native `confirm()`; bare-verb label test covers `academy/ngv/` only | One section registry, shared bulk bar, one table, one toast, rules tested | NGG |
| Accessibility | **axe WCAG 2.2 AA and 320px reflow in CI on every push**; public statement | Better-designed suites (contrast, focus ring) but **not in CI** | AV |
| Writing guide | Scattered | UX principles, vocabulary rules | NGG |
| Architecture | 233 lib classes, god-files (`NgvLedger.php` 3,133 lines); pages call lib directly | Layered API (route → dispatch → domain); larger god-files | NGG |
| Tests | ~9,000 assertions, SQLite and MySQL in CI, mutation checks on recent batches; many source-text assertions | ~7,650 PHP + ~170 browser files; only 5 in CI; `&&` chain hides failures | AV on gating |
| Database | **236 runtime `CREATE TABLE IF NOT EXISTS`, no versioned migrations**; encrypted rotated backups | **Versioned migration ladder**; MySQL schema hand-mirrored; **no backups** | Split |
| Deploy | CI on push; manual zip; no staging, no rollback | CI; `dist/` committed; manual zip; no staging | Even, both weak |
| Review | Agent pushes to branches, no PRs, no branch protection | Same | Both weak |
| Observability | `health.php`, ~690 `error_log`, cron heartbeats; no alerting | Health, webcron; no alerting | Even, both blind |
| Security | HMAC CSRF, CSP, admin MFA; rate limits per class | Central rate limiter and validator | NGG slightly |
| Dev docs | ~40 topic docs; **no README, no handbook**, no ADRs | `CLAUDE.md` handbook, `SETUP.md`; no README, no ADRs | NGG |

---

## 6. Findings for AV and NGV, ranked

**Fixed in this audit**
- **F0. Staff list links broken.** The daily staff list (`lib/Nudges.php`, added in Batch K1) linked book claims to `/academy/ngv/reading.php` (the page is `reading-review.php`) and approvals to `/admin/#approvals` (the Studio screen is `#members/approvals`); offline payments, verifications and requests opened the Members screen without the right tab. All corrected, and `tests/enforcement24.test.php` now fails if any link in the staff or committee lists stops resolving.

**Critical — a single person or a lockout can do lasting harm**
1. **Admin removal has no guard.** `AdminRoles::remove` deletes any row: a Super Admin can remove themselves or the last Super Admin, and nothing records a second person. *Fix:* refuse removing the last active Super Admin and one's own row; record the real actor in `added_by` (today always `token`); require a second Super Admin to add or remove a Super Admin. (P2, P5)
2. **The NGV fine catalogue is any admin, ₦0–₦10M, and its audit line has no amounts.** One admin can set the usual fine to ₦500,000 and the next bulk import charges everyone. *Fix:* Super Admin only, old→new amounts in the audit, changes above a threshold held for a second person. (P2, P7)
3. **NGV status, plan and end date are one-person, and changing them can write off the programme fee.** *Fix:* route plan/end-date/status changes that alter money through the existing money hold. (P2)
4. **ADMIN_TOKEN acts as nobody.** `selfDealing` allows user 0; the token can waive and fine with no named person. *Fix:* the token may sign in and manage admins only; every money or member action requires a named account. (P2, P4)

**High — controls exist but leave the door ajar**
5. **No NGV roles.** Every admin runs every NGV desk. *Fix:* adopt NGG's model in miniature: capabilities `ngv.desk`, `ngv.attendance`, `ngv.money`, `ngv.reading`, `ngv.view` and an optional centre scope, plus a read-only **auditor** role across AV and NGV. (P1)
6. **Dues waivers, lifetime memberships and bulk grants of up to 500 are one-person.** *Fix:* the same hold pattern as NGV money (months × fee above a threshold, and every lifetime grant). (P2)
7. **Super Admins are not bound by the approvals queue.** *Fix:* bind suspension, email change and dues cancellation for every role; a Super Admin's request is approved by another Super Admin. (P2)
8. **Queues have no owner.** *Fix:* an `assignee` and `due_by` on approvals, holds, offline payments, applications and book claims; "Mine / Unassigned" filters; the daily list names overdue items and escalates to Super Admins after a set number of days (NGG's support-case model, generalised). (P3)
9. **Audit is not tamper-evident, rarely keeps old values, and cannot be searched or exported.** *Fix:* a hash chain on `lms_audit` (each row stores the hash of the previous one, verified daily by cron); old→new on member, NGV enrolment, fee and catalogue changes; search by actor, target and date; CSV export for Super Admins and the auditor. (P4)
10. **Reconciliation is a log line.** Unpostable Paystack webhooks only reach `error_log`. *Fix:* port NGG's unapplied-money queue (every item resolved with a reason, on the daily list) and a daily Paystack transaction sweep. (P6)

**Medium — visibility, scale and continuity**
11. NGV holds, sanctions and gate excuses are missing from Studio Today. Add them. (P3)
12. No NGV exports (ledger, arrears, attendance) and no monthly finance pack or quarterly board pack. Add CSVs and a scheduled pack from computed figures, as the leadership brief already does. (P8)
13. No periodic access review, last-used tracking or delegation. Record each admin's last action, list dormant admins and admins without recent MFA on the daily list, and run a quarterly attestation where a Super Admin confirms each admin. (P5)
14. NGV page and fee settings keep at most one step of history. Store full revisions with diff and restore, as the CMS does. (P7)
15. No privacy-request handling. Add member self-export, an audited erase/anonymise for Super Admins, and a request case with a deadline. (P11)
16. Imports and bulk edits cannot be undone. Make an import run reversible as a whole (void every row from run N, with a reason), and add a dry run to bulk edits. (P7)

**Design and development**
17. **Versioned migrations.** Replace runtime `CREATE TABLE IF NOT EXISTS` with a numbered ladder and a schema-drift test, keeping today's multi-driver support. (P10)
18. **One staff UI kit** on `--afg-*` tokens: table, filter bar, form row, empty state, confirm dialog, toast as PHP partials. Move the NGV staff pages onto it, and widen the bare-verb label test to `admin/` and `mentorship/`. (P9)
19. **Ship safely:** pull requests with branch protection, a staging copy, a deploy script that keeps the last releases and rolls back in one command, an external uptime check on `health.php`, missed-cron alerts, and `composer audit` in CI. (P10)
20. **A README and a handbook** (`CLAUDE.md`-style: layers, invariants, how to add a control), an `docs/adr/` folder, and one writing guide (button verbs, error and empty-state formulas). (Repeatable test)

---

## 7. What each should take from the other

**AV/NGV from NGG:** capability roles with centre scope and an auditor role; the last-Super-Admin and no-grant-above-tier guards; owned queues with targets; audit search and export; the unapplied-money queue and Paystack sweep; member data export and audited erase; the shared admin component kit; versioned migrations; the engineering handbook.

**NGG from AV/NGV:** money holds above a threshold with aggregation (NGG waivers and voids are one-person with no own-account guard); approvals that expire; escalation sweeps and the daily/weekly staff lists; offline payment only by a time-limited exception; undoable typed rules; the accessibility job in CI; encrypted rotated backups.

---

## 8. Proposed order of work

| Batch | Contents | Findings |
|---|---|---|
| L1 | Admin lifecycle guards; named actor for every money action (token limited); fine catalogue Super Admin with amounts audited and large changes held; NGV plan/status money changes held | 1–4 |
| L2 | NGV capabilities and centre scope; auditor role; dues waivers and lifetime grants held; Super Admins bound | 5–7 |
| L3 | Owners, due dates, escalation on queues; NGV items on Studio Today | 8, 11 |
| L4 | Hash-chained audit with old→new, search and export | 9 |
| L5 | Unapplied-money queue and Paystack sweep; NGV exports; finance and board packs | 10, 12 |
| L6 | Access review, last-used, delegation; settings history; privacy requests; import undo | 13–16 |
| L7 | Migrations ladder, staff UI kit, safe deploy and alerting, README/handbook/ADRs | 17–20 |

Items in L7 that need a hosting decision (staging, uptime monitor, error tracker) need the owner's choice of provider.
