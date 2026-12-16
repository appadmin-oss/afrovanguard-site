# End-of-course presentations and the independent panel: runbook

| | |
|---|---|
| **Owner** | Academy Registrar (placeholder role; until it is filled, the Studio admin who runs the Academy) |
| **Version** | 1.0, 5 December 2026 |
| **Applies to** | Studio → People → **Presentations**; `/academy/panels.php` (My panels); `/academy/presentation.php?course=<slug>` (the learner's page) |
| **Code** | `lib/PanelReview.php`, `admin/panels.js`, the `panel_*` actions in `admin/api.php`, `academy/panels.php`, `academy/presentation.php`, `academy/_panel_actions.php` |
| **Tests** | `tests/panelreview.test.php` (run `php tests/run.php panelreview`) |
| **Review** | Every 12 months, and whenever the screens or the rules below change |

## What this is

A course can end with a presentation. The learner presents what the course covered to a panel, and the panel judges it against a rubric. When a course's presentation is **on**, its certificate is issued only after:

1. the learner's coursework is complete (every lesson, and a pass on any graded items), and
2. the panel has agreed a result, the Academy has released it, and it is at or above the course's pass mark.

When a course's presentation is **off** (the default for every course), certificates work exactly as they did before. When a course's presentation is **on**, it MUST be done for the certificate (ADR 0044). Turning it on revokes every certificate held on that course without a released, passing result, and each one is reinstated automatically when its learner passes. No override issues the certificate without it, and it cannot be reinstated by hand before a pass. Changing a result does not revoke a certificate; revoking is done only in the certificate register (see `docs/academy/people-and-certificates.md`).

## Who may do what

| Who | Can | Cannot |
|---|---|---|
| **Studio admin, Super Admin** | Everything in Studio → Presentations: settings, sessions, panels, bookings, conflict decisions, agreeing, amending and releasing results | Score a learner (panellists score from My panels) |
| **Studio editor** | Nothing here. Every `panel_*` action answers *403* | |
| **Panellist** (any Academy account an admin puts on a panel) | On `/academy/panels.php`, for their own sessions only: declare conflicts, read the brief and slides, score, see the other scores after submitting their own, agree the result | See another session; see anyone's draft; change a submitted score; release a result |
| **External examiner** | The same as a panellist, for the sessions they are assigned to. They hold the course's *External examiner* seat (see `docs/academy/staff-and-grading.md`) | Reach the Studio (*401*); open a session they are not on (*404*) |
| **Learner** | Read the brief and rubric, see their booking, upload slides, read their result once released | Score, see a panel page, see another learner's slides |

Every change listed below is written to the course's audit trail (bottom of the course in Studio → Presentations) and to the Academy audit log (Studio → Activity, area *academy*, actions starting `panel.`).

## The rules the system enforces

You cannot break these by mistake: the screens refuse and say why.

- A panel has **at least 2 panellists**, and **at least 1 is independent**. Independent means no seat on the course's teaching team, or the course's *External examiner* seat. Lead instructor, Instructor and Teaching assistant seats are **not** independent.
- Nobody scores a learner before declaring, for that learner, either **no conflict of interest**, or a **conflict** that an admin then **accepts** with a reason. A conflict an admin **excludes** takes that panellist out for that learner only.
- Somebody who declared a conflict with a learner when marking the course's work (Phase 1 marking conflicts) cannot declare "no conflict" on the panel for the same learner.
- Panellists score **independently**. Nobody sees another panellist's score until they have submitted their own. Drafts are seen only by their author. A submitted score cannot change.
- If the highest and lowest submitted scores are more than the **threshold** apart (15 points unless changed), agreeing needs a **reconciliation note**.
- An agreed result is **locked**. Only a Studio admin can change it, with a reason. The old and new scores are logged.
- A learner can be booked only once their **coursework is complete**, and not while they already hold a valid certificate for the course or have another open booking on it.
- A panellist cannot be removed after they have submitted a score; exclude them through a conflict decision instead. A session cannot be cancelled, and a booking cannot be cancelled, once a result in it is agreed.

## 1. Set up a course's presentation

1. Open Studio → People → **Presentations**. The table lists every course with its presentation On or Off, its scheduled sessions, its booked learners and its results waiting to be released.
2. Choose the course's name.
3. Under **Settings**:
   1. Read the **Brief for learners**. It is generated from the course's learning outcomes (the course's *Outcomes* field, one per line) and its modules and lessons. Edit it so it covers the whole scope of the course and says what a good presentation includes. To start again from the course, choose **Regenerate the brief from the course**, then save.
   2. Check the **Rubric**. One criterion per line, in the form `Name | max points | 0: description; 15: description; 30: description`. The default has four criteria worth 100 points. Keep the levels concrete: a panellist should be able to tell which level a presentation reached.
   3. Set the **Disagreement threshold** (points; default 15) and the **Presentation length** (minutes; default 20; it appears in a regenerated brief).
   4. The **pass mark** shown at the top is the course's one pass mark, set by its lead on the course's grading settings. It is not set here.
   5. Tick **Presentation is on for this course** and choose **Save settings**.
4. Tell the course's learners. From now on their certificate needs the presentation, and the course's certificate tab links to their presentation page.

To turn the presentation **off**, untick it, write the **reason** and save. Learners part-way through then no longer need it, and anyone whose coursework is complete gets their certificate the next time the course checks (for example, when they open the certificate page).

## 2. Schedule a session

1. In the course, under **Sessions**, open **Schedule a session**.
2. Give the **start** (Lagos time), and optionally the end (two hours if left empty), the **capacity** (1 to 60 learners), and a **venue**, an **online link** starting with `https://`, or both. Add notes for the panel if needed.
3. Choose **Schedule**.

To cancel a session, open **Cancel this session** under it, write the reason, and confirm. Its bookings are cancelled with it. This is refused once any result in the session is agreed.

## 3. Form the panel

Do this before the day. Scoring does not open until the panel is valid.

1. Under the session, in **Panel**:
   - **Add a panellist**: type the email of their Academy account and choose **Add to panel**. Each panellist shows whether they are *Independent* or *Teaches on the course*.
   - To bring in somebody from outside, see section 4.
2. Check the line above the list. It says **Panel ready** when there are at least 2 panellists and at least 1 is independent. Otherwise it says what is missing.
3. To take somebody off, open **Remove** next to their name, write the reason, and confirm. This is refused after they have submitted a score.

Do not put a learner who is booked on the course onto its panel (the system refuses), and do not use real names in tests or examples: always assign real people through the screen.

## 4. Invite an outside examiner

Outside examiners use the course's ordinary invitation (the same one as the teaching team) with the **External examiner** role. There is no separate examiner login.

1. The course must have a **lead instructor** first (Studio → Academy → the course → Teaching team).
2. Under the session's panel, type the examiner's email in **Invite an outside examiner** and choose **Invite**.
   - **If they already have an Academy account**, they are seated as the course's External examiner and put on this panel at once.
   - **If not**, they are emailed an invitation link. It works once and expires in 14 days. The panel shows them as *External examiner, invitation pending*. When they accept and set up their account, they join the panel automatically and are taken to **My panels**.
3. If the email did not arrive, resend it from the course's Teaching team (*Resend*), or check the email address and invite again.
4. Somebody who already teaches on the course (lead, instructor, assistant) cannot be made its examiner; add them as an ordinary panellist and make sure another panellist is independent.

What the External examiner seat gives them: on the panel, only the sessions they are assigned to (any other session is a 404). On the course, the External examiner seat also lets them view the course's teaching pages, and mark any graded item an admin assigns to them. Remove the seat in the Teaching team when the engagement ends.

## 5. Book learners

1. Under the session, type the learner's email in **Book a learner** and choose **Book**. They are emailed the date, the place and a link to their presentation page.
2. If it is refused, the message says why: coursework not complete, already certified, already booked on this course, or the session is full.
3. To cancel a booking, open **Cancel this booking** under the learner, write the reason and confirm. This is refused once their result is agreed.

The learner can upload slides (a PDF, an office document, an image or a zip, up to 10 MB) or give a link on their presentation page until the result is agreed. Panellists download them from their panel page; staff use the **Slides** link next to the learner.

## 6. Handle conflicts of interest

Each panellist declares, for each learner, before scoring. They do this on their panel page.

- **No conflict**: they may score.
- **Conflict**: the learner shows *Conflict: decision needed* in the Studio. Read what they wrote, then either:
  - **Accept, may score**: the conflict is minor (for example, a distant acquaintance). Write why.
  - **Exclude for this learner**: they do not score or see scores for this learner. Write why.

After excluding somebody, check that the learner still has at least 2 eligible panellists, one of them independent. If not, add a panellist to the session; the learner's agreement shows what is missing.

A panellist cannot withdraw a conflict once declared. If they declared one by mistake, accept it with that reason.

## 7. On the day: scoring

Tell panellists to open **My panels** (`/academy/panels.php`), signed in with their own account. For each learner they:

1. declare (section 6),
2. open the slides,
3. score every criterion and write comments explaining the scores. **Save draft** keeps it private; **Submit my final score** is final.
4. After submitting, they see the other panellists' submitted scores side by side.

## 8. Reconcile and agree the result

Agreement opens for a learner when every eligible panellist has submitted. Any panellist can agree it from the panel page, or an admin from the Studio (under the learner).

1. Read the scores. The screen shows the **mean** and the **spread** (highest minus lowest).
2. If the spread is more than the threshold, the panel discusses the difference and writes a **reconciliation note**: what they disagreed on and how they reached the agreed score. This is required.
3. Enter the **agreed result** (empty on the panel page, or the prefilled value in the Studio, takes the mean) and the **feedback for the learner**. The learner reads this feedback with their result.
4. Choose **Agree and lock the result**. It is now locked.

## 9. Release results

Results are not shown to learners, and do not issue certificates, until released.

1. In the Studio, under the learner, choose **Release to the learner**.
2. The learner is emailed a link to their result and feedback.
3. If the result passes, the certificate is issued at that moment through the Academy's normal certificate path, and it appears in the certificate register.
4. A learner who did not pass can be booked into a later session.

## 10. Change an agreed result (admins only)

Use this only to correct a mistake (for example, an arithmetic slip, or a decision on appeal).

1. Under the learner, open **Amend the agreed result**.
2. Enter the new result, update the feedback if needed, and write the **reason**.
3. Choose **Amend**. The change from the old to the new score, who made it and why are logged. If the result was already released and now passes, the certificate is issued. A certificate already issued is never removed by an amendment; if it must go, revoke it in the certificate register with a reason.

## Checks and escalation

- **Weekly while sessions are running**: in Presentations, look for courses with *Results to release*, and for learners showing *Conflict: decision needed* or blockers.
- **Before each session**: every panel says *Panel ready*; every outside examiner has accepted (no *invitation pending*).
- **After each session**: every booked learner has an agreed result; release them.
- A learner who disputes a result: the Academy Registrar reviews the scores, comments and reconciliation note in the Studio and the audit trail, and decides whether to amend (section 10).
- Problems with the screens: report them to the Studio admin who maintains the site, with the course, session and learner.

## Production migration

The tables are created automatically the first time the code runs (`PanelReview::ensure()`). To create them ahead of time on MySQL, run the block headed **Phase 3** at the end of `db/schema.mysql.sql` (PostgreSQL: the same block in `db/schema.pgsql.sql`). It only adds tables and indexes (`panel_settings`, `panel_sessions`, `panel_members`, `panel_bookings`, `panel_declarations`, `panel_scores`, `panel_results`, `panel_events`); it changes no existing table. Every course starts with its presentation off, so nothing changes for learners until an admin turns a course's presentation on.
