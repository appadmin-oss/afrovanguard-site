# Runbook: course teams, invitations and grading

| | |
|---|---|
| **Owner** | Academy Registrar (role placeholder; rename to the post that holds it) |
| **Applies to** | Every Academy course, in both Studios (`/admin/` and `/academy/studio/`) and the teach console (`/academy/teach/<course>/`) |
| **Version** | 1.0 — 2026-12-05 |
| **Review** | Every 12 months, and whenever the team or grading rules change |
| **Reference** | How it works in detail: [docs/academy-grading.md](../academy-grading.md). Code: `lib/CourseTeam.php`, `lib/CourseInvites.php`, `lib/Grading.php`, `lib/GradingWork.php` |

This is the procedure. Follow the steps in order. Someone who did not write it
should be able to do every step from this page alone.

---

## 1. Roles: who can do what

Each person on a course's team holds **one** role. Academy staff (Academy
accounts with the role *admin* or *coordinator*) can do everything on every
course without a seat on its team.

| Role | Can do | Cannot do |
|---|---|---|
| **Lead instructor** | Everything below, plus: run the team, set the pass mark and how many marks work needs, agree a score when markers disagree | — |
| **Instructor** | Set up graded items and assign markers, change weights, mark, agree a score once the marks are in and close, release grades, grade lesson assignments | Run the team; settle a disagreement between markers |
| **Teaching assistant** | See the course's teaching pages and mark | Release, agree scores, edit items, grade lesson assignments |
| **External examiner** | See the course's teaching pages and mark the items assigned to them | Mark unassigned items; edit anything; release |

Rules that always hold:

- Every course keeps **one lead at least**. The first person on a team must be
  the lead. The last lead cannot be removed or demoted: make someone else lead
  first.
- A lead or instructor seat on any course makes the person an *instructor* on
  the Academy; losing the last one returns them to what they were. Admins and
  coordinators are never changed.
- Leads are **never** assigned automatically. A course without one shows
  **"No lead: nobody can grade this course"** in both Studios until an admin
  adds one.

## 2. Add a course team (admin)

Only a Studio **admin** can do this. A Studio *editor* cannot see or change a
team.

1. Open the Studio. Either:
   - main Studio (`/admin/`): *Academy* → the course → *Edit*; or
   - Academy Studio (`/academy/studio/`): *Courses* → the course → *Details*.
2. Save the course once if it is new. The *Teaching team* panel needs a saved
   course.
3. In *Teaching team*, type the person's email address.
4. Choose the role. If the course has no lead, the role is already set to
   *Lead instructor*, and any other role is refused with the reason shown
   under the panel.
5. Press *Add* (or Enter in the email box; this does not save the course).
6. Read the message under the panel:
   - "already has an account: added … and emailed": done. They are on the team
     now and have an email with a link to their teaching page.
   - "an invitation was emailed": they have no Academy account yet. Go to §3.
   - an error: it says what to change (for example, "the first person on its
     team must be the lead instructor").
7. To change someone's role, pick a new role in their row. To remove them,
   press *Remove*.

A course lead can do the same from the teach console: *Team* tab → *Add by
email*.

## 3. Invitations

1. An invitation is emailed from the Academy. Its link works **once** and
   expires after **14 days**.
2. The person opens the link and either:
   - sets their name and a password (no account yet); or
   - signs in (they already have an account, or it is an Afrovanguard address
     that signs in with Google), and comes back to the link.
   They land on the course's teaching page with their role in place.
3. Until they accept, the invitation shows in the team list as
   "invited, not yet accepted" (or "invitation expired").
   - **Resend** sends a fresh link; the old link stops working.
   - **Revoke** withdraws it; the link stops working at once.
4. A link opened while signed in with a different email is refused. Ask the
   person to sign out and open it again.
5. Inviting is limited to 30 invitations an hour per person sending them, and
   every invitation, resend, revoke and acceptance is in the audit log
   (`team.invite`, `team.invite.resend`, `team.invite.revoke`,
   `team.invite.accept`).

## 4. Set up grading (lead)

In the teach console, *Graded items* tab:

1. **Add a graded item:** choose its kind first (quiz, assignment, peer-reviewed
   assignment, live assessment). The form then shows only that kind's fields.
2. **Rubric:** one row per criterion, with its maximum points and, if you
   want, a description of what earns each level of points. Blank rows are
   ignored. With JavaScript on, *+ Another criterion* adds a row.
3. **Assigned markers (optional):** tick who marks this item. Leave all
   unticked and anyone on the team may mark it. An external examiner marks
   only items ticked for them.
4. **Weights** must add to 100 before you *Publish*.
5. **Pass mark** (default 70%): a learner passes with every item passed and a
   weighted grade at least this high. An admin may also set it in the Studio.
   It is the one pass mark for the course.
6. **Independent marks** (default 2): how many team members must mark each
   assignment or live assessment. Quizzes and peer-reviewed items need one.

## 5. Marking, second marking and release

In the teach console, *Marking* tab:

1. Open a submission from *Needs marking*. The page says how many marks are in
   ("1 of 2 independent marks in").
2. **Conflict of interest:** if you know the learner (a relative, a close
   friend, someone you manage), tick the declaration under the marking form,
   give a reason if you like, and press *Declare conflict of interest*. You
   are then blocked from that learner's work on the course and any unreleased
   mark you gave them is withdrawn. Another marker takes it.
3. Otherwise score every rubric criterion, write feedback for the learner, and
   *Save mark*. The learner sees nothing yet.
4. **Second marking:** a different team member opens the same submission and
   marks it independently. Marking is blind: you see other marks only after
   saving your own.
5. When the required marks are in:
   - marks within the item's moderation threshold → the final score is their
     average, and it moves to *Marked, not released*;
   - marks further apart → *Needs moderation*. The **lead** opens it, reads
     both marks, enters the agreed score and a reason (recorded), and presses
     *Agree final score*.
6. **Release** (lead or instructor): *Release grades* → *Release* on the item.
   Learners are emailed and see their grade and feedback. If marks are still
   missing or not agreed, the release is refused and the message says what is
   outstanding.
7. **Lesson assignments** (submitted on a lesson page) are in the same tab,
   under *Lesson assignments*. A lead or instructor grades or returns them;
   the learner sees the grade as soon as it is saved. Assistants see them
   read-only. The old address `/academy/teach/grading` now opens this tab.

## 6. Checks and escalation

- Weekly, the Academy Registrar checks both Studios' course lists for
  **"No lead: nobody can grade this course"** and assigns a lead (§2).
- The daily digest emails each team about work waiting more than 3 days.
- A dispute about a released grade goes to the course lead, then to the
  Academy Registrar. Every mark, agreement, release and conflict is in the
  audit log.
