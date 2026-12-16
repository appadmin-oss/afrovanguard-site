# Course-taking rules — runbook

| | |
|---|---|
| **Owner** | Academy Registrar (placeholder role; until it is filled, the Studio admin who runs the Academy) |
| **Version** | 1.1, 5 December 2026 (section 10: removing the old sample courses) |
| **Applies to** | The lesson player `/academy/<course>/learn/…`; the course page `/academy/<course>/`; the team's grading pages; Studio → People → **Learners & certificates**; Academy Studio → course editor → **Course-taking rules** and the quiz editor |
| **Code** | `lib/CourseRules.php` (enrolment, order, minimum time, exceptions, pledge, AI declaration, certificate gate), `lib/QuizEngine.php` (draws, attempts, the wait, what learners see), `lib/CourseFacts.php` (what the course page states); `academy/learn.php`, `academy/api.php`, `admin/api.php` (`people_rule_*`, `people_quiz_reset`), `admin/learners.js` |
| **Data migration** | `php tools/academy-phase2-migrate.php` (see section 8) |
| **Review** | Every 12 months, and whenever a rule below changes |

This runbook says what the rules are, how staff make an exception for one learner or give back quiz attempts, and how to build a question bank. You do not need to read the code to follow it.

## 1. The rules, as a learner meets them

Each rule is checked by the server on every submission, as well as shown on the page. Changing the page in a browser does not get around one.

| Rule | What happens | What the learner is told |
|---|---|---|
| **Enrolment** | Nothing on a course can be worked on until the learner chooses **Start learning**: lessons, quizzes, assignments, discussions or the certificate. Choosing it again does nothing (it is idempotent). On a paid, members' or restricted course, **Start learning** only works once the learner has access (paid, a member, or a pass). | "Choose Start learning to enrol on this course. Lessons open once you are enrolled." |
| **Free previews** | A lesson marked *Preview* can be read by anyone, but nothing is saved until the learner enrols. | "This is a free preview…" |
| **Lessons in order** | A lesson opens once the one before it is complete. The first lesson is always open, and so is any lesson already completed. | In the lesson list and on the lesson: "Opens after you finish Lesson 2: *title*." with a link back to that lesson. |
| **Minimum time** | **Mark complete** works once the lesson has been open for 75% of its stated length (`duration_min`). The wait is never under 1 minute and never over 30 minutes. The clock starts the first time the learner opens the lesson and is kept on the server, so reloading does not restart it. | Beside the button: "You can mark this complete in 8 min." Screen readers hear the same. The button reports itself as unavailable until then. |
| **The end** | **Mark complete** also needs the learner to have reached the end of the lesson: for a reading (or a lesson with an embedded video), the end of the lesson on the page; for a lesson with a video file, at least 90% of the video actually played (skipping ahead does not count; plays on earlier visits add up). The page reports it and the server keeps when. A video file finishes the lesson by itself once it is watched and the time is up. | Beside the button: "Read to the end of the lesson to finish it." or "Watch the video through to finish this lesson." Then "You reached the end of the lesson." |
| **Quizzes** | Each attempt gets its own set: up to 10 questions drawn from the quiz's bank, shuffled, with the options shuffled too. The set is kept for that attempt. A learner has **3 attempts**. After an attempt that does not pass, the next one opens **24 hours** later. | The score every time. "Available again in 23 h" during the wait. |
| **Pass mark** | One pass mark per course: the one set in the grading screen (Grading → pass mark, which also writes `courses.pass_mark`). Every quiz on the course uses it. When a course has none, it is **70%**. A quiz has no pass mark of its own any more. | "Graded quiz · pass mark 70% · 3 attempts allowed · 10 questions drawn from 12" |
| **Which answers were wrong** | Hidden until the learner passes or has used every attempt. After that, every question is shown with what they chose, the right answer and the explanation. Practice quizzes show this at once and have no limits. | "Which answers were wrong stays hidden until you pass or use every attempt." |
| **Integrity pledge** | Before the first graded work on a course (a graded quiz, a lesson assignment, or a team-graded submission), the learner ticks a short pledge. It is asked once per course and stored with the date and time (`integrity_pledges`). | The pledge text, a checkbox "I make this pledge", and **Make the pledge**. |
| **AI-use declaration** | Every assignment submission says either *I did not use AI tools*, or *I used AI tools to help* with a description of at least 10 characters. It is stored with the submission and shown to whoever marks it. Using AI is allowed when it is declared. | A required question on the submission form. |
| **Certificate** | Needs an enrolment, plus everything the grades already required, plus a released, passing panel result: every course requires the presentation (ADR 0047, docs/academy/panel-presentations.md). Further course-taking requirements go in one place: `CourseRules::certificateExtraRequirements()`. | — |

Deliberately **not** done: webcam monitoring, lockdown browsers, per-question timers.

### Courses that already had learners

Nobody is locked out mid-course. Anyone who had progress, a submission, a certificate or a quiz attempt on a course before these rules went live is treated as enrolled (section 8). Quiz attempts made before the rules do not count against the 3, and an earlier pass still counts as a pass.

## 2. Change a course's limits

Every limit above is a default that a course can change.

1. Academy Studio → **Courses** → open the course.
2. Open **Course-taking rules** (under *Certificate & pace*).
3. Each box shows the default in grey. Type a number only where this course should differ; leave the others empty.

| Box | Default | Allowed |
|---|---|---|
| Graded attempts per quiz | 3 | 1–10 |
| Hours to wait after an attempt that did not pass | 24 | 0–168 |
| Questions drawn for each attempt | 10 | 1–100 |
| Smallest question bank a new graded quiz may publish with | 10 | 1–100 |
| Minimum time on a lesson, as a % of its stated length | 75 | 0–100 |
| Minimum time floor (seconds) | 60 | 0–3600 |
| Minimum time cap (seconds) | 1800 | 0–7200 |

4. Choose **Save**. Only admins and above can change these (an editor's save leaves them as they were), the same as the pass mark.

The pass mark itself is set under *Certificate & pace* (or on the course's grading screen). It is the pass mark for the course and for every quiz on it.

A quiz can still allow **fewer** attempts than the course (quiz editor → *Attempts allowed*), never more.

## 3. Grant an exception for one learner

Use this when a learner has a good reason not to follow a rule. For example, they did part of the course in person and need to skip ahead, or they use assistive technology and read offline, so the minimum time does not fit them.

1. Studio → People → **Learners & certificates** → **People**. Find the learner and open their record.
2. Under the course, open **Course rules**. You will see whether they have made the pledge, any exceptions, and their graded quiz attempts.
3. Choose **Grant an exception**.
4. Under *What the exception lifts*, choose one:
   - **Lesson order**: they may open lessons in any order.
   - **Minimum time**: they may mark lessons complete without waiting.
   - **Reaching the end**: they may mark lessons complete without reaching the end of the page or video (for example, they read the printed pack).
   - **All three** (order, time and the end).
5. Write the reason (at least 5 characters). It is for staff only, is never shown to the learner, and is kept on their record.
6. Choose **Grant**. It applies at once, to this learner on this course only.

**To withdraw it:** open the same record → **Course rules** → **Withdraw** next to the exception → write a reason → **Withdraw**. The rule applies to them again. The exception and its withdrawal both stay on the record.

An exception does not change quiz attempts, the pledge, the AI declaration, grades or the certificate requirements.

## 4. Give back quiz attempts (reset)

Use this when a learner has used every attempt (or is in the 24-hour wait) and the course team agrees they should try again. For example, a power cut during an attempt, or they have since had extra support.

1. Open the learner's record as in section 3 → the course → **Course rules**.
2. The table lists each graded quiz with attempts used, scores, and whether it was passed.
3. Choose **Reset attempts** on the quiz. The button is shown only for a quiz that has not been passed.
4. Write the reason → **Reset attempts**.

The learner gets every attempt back at once, with no wait. Nothing is deleted. Each earlier attempt is kept, marked *void*, with who reset it, when and why. A pass can never be reset.

Each grant, withdrawal and reset is also written to Studio → Activity (area *academy*: `rule_exception_grant`, `rule_exception_revoke`, `quiz_attempts_reset`).

## 5. Build a question bank

A graded quiz draws a fresh set of questions for each attempt from its **bank**: every question you write for it. A bigger bank means two attempts, or two learners, rarely see the same set.

1. Academy Studio → the course → **Curriculum** → open (or add) the quiz item.
2. Under *Questions*, choose **Graded quiz**. (A *Practice check* has no bank rule: it shows every question, and the answers at once.)
3. Add **at least 10 questions**. 15 to 20 is better: with 10 questions drawn from 20, each attempt is a different set.
4. For each question:
   - Write one clear question that the lesson answers.
   - Give 3 or 4 options. Every wrong option should be one a learner who skimmed might pick. Do not use "all of the above" or "none of the above": options are shuffled, so "above" means nothing.
   - Mark the right option (for *choose all that apply*, every right option).
   - Add a short explanation. Learners see it once they have passed or used every attempt.
   - Do not make one question give away another's answer. Any two of them can come up in the same attempt.
5. Save. There is no pass mark to set on a quiz: it uses the course's.

**Publishing.** A course cannot be published while it has a graded quiz with fewer than 10 questions (or the course's minimum). The course editor's checklist ("N things to finish before learners arrive") says so: "“Module quiz” has 3 questions in its bank. A graded quiz needs at least 10 before the course can be published." Publishing from the course list, or saving the course as *Published*, is refused with a message naming the quiz; the course stays a draft. Fix it by adding questions or by making the quiz a practice check.

**Quizzes that existed before this rule** keep working with however many questions they have. The checklist shows a warning ("…it predates this rule and still works, but every learner sees the same few questions. Add more."). They are drawn in full and shuffled. Add questions when you can; nothing else is needed.

If you edit a quiz while a learner has an attempt open, their open attempt is dropped and they get a new set from the new bank the next time they open the quiz. Submitted attempts are kept as they were asked.

## 6. What the course page states

The course page and catalogue card take four facts from one place (`lib/CourseFacts.php`):

- **Length**: the lessons' stated minutes added up ("1 hr 35 min of lessons"). Set each lesson's *Duration (min)* honestly: it is also the base of the minimum-time rule.
- **Suggested pace**: shown only when you set *Suggested length* in weeks. It is no longer made up from the number of modules.
- **Delivery**: a course with lessons here is "Online, self-paced". The course's *Format*, *Duration* and *Location* fields describe the programme it belongs to, and the page shows them as that: "Also runs In-person: 12 weeks · Alimosho, Lagos".
- **Price**: from *Access* and the naira price. The free-text *Price* label is no longer shown anywhere: it said "Free" on a paid course.

A course with no cover image, or a cover that will not load, shows a title tile instead of a broken image.

## 7. Questions learners ask

- **"Mark complete is greyed out."** The lesson has not been open long enough yet, or the learner has not reached its end; the lines beside the button say which. If the learner has a good reason (section 3), grant a *Minimum time* or *Reaching the end* exception.
- **"A lesson says it is locked."** It says which lesson comes first. If they should skip it, grant a *Lesson order* exception.
- **"Why can't I see which answers I got wrong?"** So that a retake tests what they know rather than a copied key. They see it once they pass or use every attempt.
- **"I've used all my attempts."** The course team decides; if they agree, reset the attempts (section 4).
- **"Do I have to say I used AI?"** Yes, on every assignment. Using it is allowed when they say how.

## 8. Going live, and the data migration (once, after the deploy)

1. Deploy the code. On the first request, the schema sync adds the Phase 2 tables and columns:
   - tables `lesson_visits`, `quiz_draws`, `integrity_pledges`, `course_rule_exceptions`
   - columns `courses.rules_json`, `lessons.quiz_bank_legacy`, `quiz_attempts.draw_id`, `assignment_submissions.ai_use` and `ai_use_note`, `grade_submissions.ai_use` and `ai_use_note`

   Nothing is removed or renamed.
2. With a shell, from the site folder: `php tools/academy-phase2-migrate.php --dry-run`, read the counts, then `php tools/academy-phase2-migrate.php`.
   - Without a shell, the lesson player runs the same migration by itself the first time anyone uses it.
3. What it does, and it is safe to run again:
   1. Records the cut-over time.
   2. Enrols everyone with earlier work on a course.
   3. Marks the graded quizzes already under 10 questions as legacy, so they keep working.
   4. Removes the starter sentence "You need N% to pass — you can retake it." from lesson text, which is no longer true. Nothing is written in its place.
4. Afterwards: open one course as a test learner (an `@test.invalid` email) and check that the first lesson opens, the second says it opens after the first, and **Mark complete** counts down.

## 9. Records kept

| What | Where | Kept |
|---|---|---|
| Enrolment | `course_enrolment` | As long as the account |
| First and last time a lesson was opened | `lesson_visits` | As long as the account |
| Every quiz attempt: the set asked, the answers given, the marks, the score, the pass mark used; voids with who, when, why | `quiz_draws` (+ `quiz_attempts.draw_id`) | As long as the account |
| Pledge, with time, version and IP address | `integrity_pledges` | As long as the account |
| Exceptions, with who granted or withdrew them and why | `course_rule_exceptions` | As long as the account |
| AI-use declaration | `assignment_submissions.ai_use*`, `grade_submissions.ai_use*` | With the submission |

These are personal data under the Nigeria Data Protection Act 2023. They are shown only to staff on the learner's record and to the people who mark the work.

## 10. Removing the old sample courses (once, after the deploy)

Until December 2026 an empty database was filled with six sample courses: Techome, MediaPro, Africa GATES, Street-To-Stardom, Next Generation Genius and NGV Academy. Each had placeholder lessons and a 3-question quiz. The site no longer creates them, and real courses are made in the Studio. Databases that already have them need this step once.

1. Back up the database.
2. On the server, from the site folder, run `php tools/academy-remove-sample-courses.php --dry-run`. Nothing changes; it lists what it would do with each of the six.
3. Run `php tools/academy-remove-sample-courses.php`. It is safe to run again.
4. What it does with each course:
   - **Never used and never edited:** removed, with its modules, lessons and settings.
   - **Edited since it was created** (the course or a lesson changed, or lessons were added): kept untouched. Someone may have made it a real course. Remove it in the Studio if it should go.
   - **Has learner activity** (an enrolment, progress, an attempt, a submission, a payment, a certificate, a review, a panel result): unpublished, not deleted, so no record of what a person did or paid is lost. Decide about it in the Studio.
5. Every removal and unpublishing is written to the Academy audit log, with the actor `cli:academy-remove-sample-courses`.
6. Afterwards, open `/academy/`. With no published courses it says "New programmes are on the way". The sitemap drops the old course pages on its next automatic rebuild (within the hour), or straight away if any page is saved in the Studio.

The six project pages (`/projects/...`) are separate and are not affected.
