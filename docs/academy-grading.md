# Academy grading: teaching teams, graded items, marking and certificates

For the people who run the Academy. How a course is taught by a team, how work
is graded, who can do what, and when a learner gets a certificate.

Code: `lib/CourseTeam.php` (teams and permissions), `lib/Grading.php` (items,
weights, pass mark, a learner's standing), `lib/GradingWork.php` (submissions,
marking, moderation, release, the digest), `lib/PeerReview.php`,
`lib/LiveAssess.php`. Screens: `/academy/teach/<course>/` (instructor console),
`/academy/<course>/grades/` (the learner's grades), the Studio's course editor
(teams). The step-by-step procedure for staff is
[docs/academy/staff-and-grading.md](academy/staff-and-grading.md).

---

## 1. Teaching teams

A course has a **team**. Each member holds one role:

| | Lead | Instructor | Assistant | External examiner |
|---|---|---|---|---|
| See the course's teaching pages | ✓ | ✓ | ✓ | ✓ |
| Mark work (record rubric scores and feedback) | ✓ | ✓ | ✓ | assigned items only |
| Create, edit, publish and retire graded items; assign markers | ✓ | ✓ | | |
| Change weights | ✓ | ✓ | | |
| Agree a final score once the marks are in (moderation) | ✓ | ✓ | | |
| Agree a score where the marks **disagree** | ✓ | | | |
| Release grades to learners | ✓ | ✓ | | |
| Grade a lesson assignment (seen by the learner at once) | ✓ | ✓ | | |
| Excuse an absence from a live assessment | ✓ | ✓ | | |
| Edit the course, manage the team, set the pass mark and marks required | ✓ | | | |

- **A course always keeps at least one lead.** The first person put on a team
  must be its lead; the last lead cannot be removed or demoted — make someone
  else lead first.
- **Academy staff** — accounts with the LMS role *admin* or *coordinator* — can
  do everything on every course without being on its team.
- **Where teams are managed:** admins in the Studio (course editor → *Teaching
  team*); a lead (or staff) in the instructor console (*Team* tab). Adding
  someone takes their email: with an account they are added at once and
  emailed; without one, they are emailed a single-use invitation (14 days)
  that lets them set a name and password and lands them on the course's
  teach page with the role applied (`lib/CourseInvites.php`,
  `/academy/join.php`). Pending invitations show in the team list, where they
  can be resent or revoked. Only admins change a team in the Studio; editors
  cannot, through any action.
- **The Academy role follows the team.** Holding a lead or instructor seat on
  any course makes a learner or member an *instructor*; losing the last such
  seat puts them back to what they were (`teaching_role_prior`). Admins and
  coordinators are never changed. Who *teaches* a course
  (`LmsRepository::teaches()`) is decided by the team alone.
- **A course with no lead** cannot have work agreed or its team run. Both
  Studios show "No lead: nobody can grade this course"; existing courses were
  not given invented leads.
- Courses that had a single instructor before teams existed were moved onto a
  team automatically, with that instructor as lead. `courses.instructor_id`
  still exists and always names the (first) lead, so older screens stay right.
- The course page lists every member of the team, lead first.

For developers: every permission check is `CourseTeam::can($courseId, $userId,
$action)` with an action from `CourseTeam::RIGHTS`. Never write a role check of
your own; add a right to the table instead. Unknown actions are refused.

## 2. Graded items

A course may have graded items. Four kinds:

- **Quiz** — an existing lesson quiz counted towards the grade. Machine-marked:
  the best counted attempt is the score, and it counts as soon as it is taken.
- **Assignment** — the learner submits a written answer, a link and/or one file
  (images, PDF, office documents, zip; up to 10 MB). Instructors mark it
  against a rubric.
- **Peer-reviewed assignment** — learners review each other's work with the
  rubric (section 4).
- **Live assessment** — learners book a slot in a scheduled session and a panel
  scores them there with the rubric (section 5).

Each item has: a **weight**, a **passing score**, an optional **due date** (Lagos
time) with a **late window** (hours) and **late penalty** (%), a number of
**attempts**, and a **moderation threshold** (default 15% of the maximum).

**Rubrics** are written one criterion per line:

    Argument | 10 | 0: missing; 5: present but thin; 10: clear and evidenced
    Evidence | 10 | 0: none; 10: sourced

(name | maximum points | level descriptors). Markers see the descriptors and
score each criterion from 0 to its maximum.

**Rules:**

- **Drafts are invisible to learners.** Items are published together with
  *Publish*, which is refused unless all the course's items' weights add to
  exactly **100**. Once anything is published, weights can only be changed
  together (the *Weights* form) and must still add to 100.
- **Once learners have used an item** (submitted, booked, or taken its quiz),
  changing its rubric or its weight needs a **reason**, which is recorded in the
  audit trail like a regrade.
- **Used items are retired, never deleted.** A retired item leaves the grade but
  keeps its submissions and marks. Only an unused draft can be deleted.

## 3. Submitting, marking, moderation and release

**Submitting.** Inside the window and within the attempts. After the due date
but inside the late window, the submission is accepted and marked **late**;
after the window, it is refused. Files are stored outside the web root and
only the learner, the course team, staff and the peers assigned to review it
can download them.

**Marking.** The *Marking* tab is a queue, oldest first, filterable by item and
by state (needs marking, needs moderation, marked but not released,
everything). Only each learner's latest attempt is listed. Each marker records
their own rubric scores and feedback — **one mark per marker per submission**
(marking again edits your own mark). Marking is blind: you see other markers'
scores once you have marked, or if you can moderate.

**Independent marks.** Each course sets how many team members must mark each
piece of work (*Graded items* tab → *Independent marks*; the lead's setting,
1–5, **default 2**). Auto-marked quizzes and peer-reviewed items need one.
Work stays in *Needs marking* ("1 of 2") until enough have marked it.

**The final score:**

- fewer marks than required → none yet;
- the required marks within the item's moderation threshold → their average
  (with one required, the single mark);
- marks further apart than the threshold → **flagged**. Only the **lead** (or
  staff) agrees the final score, with a reason (recorded).

**Conflicts of interest.** A marker who declares one on the marking screen
(a checkbox and an optional reason) is blocked from that learner on that
course; any unreleased mark they gave that learner is withdrawn
(`grading_conflicts`, audited as `grading.conflict`).

**Assigned markers** are optional, per item (`grading_markers`). An external
examiner marks only the items assigned to them.

**Lesson assignments** (the older per-lesson kind, `lib/LmsCourseware`) are
marked in the same *Marking* tab, under *Lesson assignments*, by a lead or
instructor; their grade reaches the learner at once. `/academy/teach/grading`
now redirects there.

**Release.** Nothing a marker types is shown to the learner. A lead or
instructor presses *Release* for an item; every final, unflagged score is then
shown to its learner with the feedback, and the learner is emailed. A mark
changed after release is not shown until the item is released again. Flagged
work waits for moderation. If nothing can be released because marks are
missing or not agreed, *Release* is refused and says why. Quizzes are not released: their scores count at
once, because the learner saw them on the lesson.

**Late penalty** comes off the final score at release and is shown separately
("marked 90%, less a 10% late penalty").

**Resubmission.** Within the attempts and before the window closes. **The
latest marked (released) attempt counts — not the best.** The learner's page
says so.

Who marked what and when is in `grade_marks` (marker, time) and in the audit
trail (`grading.mark`, `grading.agree`, `grading.release`, …).

## 4. Peer review

- A learner who has submitted is given `N` other submissions to review (the
  item's *peer reviews per submission*). The system chooses them, never the
  learner's own, and balances them so every submission gets its reviews.
- **A reviewer must have submitted themselves.** Reviewers do not see whose work
  it is; authors do not see who reviewed them.
- The score is the **median** of the peer scores once a submission has `N`
  reviews. It is released like any other grade.
- An instructor may mark any peer submission; their mark **overrides** the peer
  median.
- A submission still short of reviews when the **grace period** after the due
  date ends appears in the instructor's marking queue.
- A peer item takes one attempt (reviews attach to one submission).

## 5. Live assessments

- An instructor schedules one or more **sessions** for a live item: date, start
  and end (Lagos time), a place and/or meeting link, and a capacity.
- A learner **books a slot** from their grades page, or anyone on the team seats
  them from the session screen. **One booking per learner per item**; booking
  another session moves the booking. A full session refuses the booking — for
  the team too. A session that has started cannot be booked.
- Learners are **reminded the day before**, once.
- **On the day**, open *Graded items → the item → Open panel*. The roster is in
  booking order; mark each learner present or absent. Each panelist scores the
  learner in front of them with the rubric and a note — **one mark per
  panelist**, so the moderation threshold applies exactly as for assignments.
  Saving the same scores again (a retry on a weak connection) changes nothing.
- **Absent** uses an attempt and scores nothing. A lead or instructor may
  **excuse** it with a reason; the attempt is given back and the learner can
  book again. A learner absent for every attempt has missed the item (0).
- Results are seen only when **released**, as for every item.

## 6. Grades and the gradebook

- **The course grade** is the weighted average of the item scores (released
  scores, and 0 for anything missed). The learner's *Grades* page shows each
  item with its due date (or session), status — not started, submitted,
  marked, released, late, missed — score and feedback, their grade so far, and
  the average they still need on what remains to reach the pass mark.
- **The pass mark** defaults to **70** and is set by the lead (*Graded items*
  tab) or an admin in the Studio. `course_grading.pass_mark` is the one source;
  `courses.pass_mark` is kept in step and is only a fallback, and lesson-graded
  courses use the same figure. A learner passes when **every item is passed and the course grade meets
  the pass mark**.
- **The gradebook** (*Gradebook* tab; the only one — the roster links to it;
  for a course with no graded items it shows the lesson-graded gradebook) lists every learner, each item's released
  score (unreleased finals in brackets, for the team only), the grade and the
  result, and exports as CSV (safe to open in Excel).

## 7. Certificates

- A course **without** graded items keeps the original rule: every lesson
  complete.
- A course **with** published graded items issues the certificate only when the
  learner has **passed every item and reached the pass mark**. Finishing the
  lessons alone is not enough. The certificate shows the **grade** it was
  issued on. It is issued automatically when the release that completes a pass
  goes out (and the learner is emailed).
- **An issued certificate is never revoked** by anything grading does — a later
  regrade, a retired item or a higher pass mark leaves it, and its recorded
  grade, as they were.

## 8. Notices and scheduled work

Sent through the site's mailer (best effort):

- to a learner when a grade is released, or re-released with new feedback;
- to a learner when their certificate is issued;
- to a learner the day before a booked live session;
- to every member of a course team, once a day, a **digest** of work waiting
  more than 3 days to be marked or moderated.

The digest and the reminders run from the web cron (`tasks/cron.php`, via
`GradingWork::cronTick()`), and each is recorded before it sends
(`grading_digests` per course per Lagos day; `live_bookings.reminded_at`), so a
cron every five minutes still sends each once.

## 9. Schema

Tables: `course_instructors`, `course_invites`, `teaching_role_prior`,
`course_grading` (with `marks_required`), `graded_items`,
`grade_submissions`, `grade_marks`, `grading_conflicts`, `grading_markers`,
`peer_reviews`, `live_sessions`, `live_bookings`, `grading_digests`, plus
`certificates.grade_pct`. They are
created at runtime by `CourseTeam::ensure()` / `Grading::ensure()` through
`Database::execSchema()` (no shell step), and the same definitions are in
`db/schema.sql`, `db/schema.mysql.sql` and `db/schema.pgsql.sql`;
`tests/grading.test.php` fails if the two drift. `live_bookings` holds "one
active booking per learner per item" in the database itself: it is UNIQUE on
(item, learner, `live_key`), and `live_key` is `live` only while a booking is
active.

## 10. Instructors being assessed

Learners' written feedback on a course (no ratings), teaching observations by
Academy staff, and the instructor scorecard are described in
[academy-instructors.md](academy-instructors.md). They key on
`CourseTeam::members()` / `CourseTeam::coursesFor()` for who taught what, and
their permissions are rights in `CourseTeam::RIGHTS` (`view_team_scorecard`,
`view_all_scorecards`, `observe`, `moderate_feedback`) checked through
`CourseTeam::can()`.
