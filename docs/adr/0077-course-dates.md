# ADR 0077: When an Academy course is available

- **Status:** Accepted
- **Date:** 2026-12
- **Builds on:** ADR 0069 (course-taking rules, staff exceptions), the drip emails in `lib/LmsDrip.php`.

## Context

A course was either published or not. Staff could not say "enrolment opens on 5 January", "the course runs 10 January to 1 March", or "enrolment closes on 20 January". The owner asked to be able to set a course's timing, and for it to run by itself ("Automate").

## Decision

- **Four optional dates on a course** (`courses.enrol_opens_at`, `enrol_closes_at`, `starts_at`, `ends_at`; migration 0039, `CourseSchedule::ensure()`). Stored in UTC as `Y-m-d H:i:s`, entered and shown in Lagos time. Empty means no limit, so a course without dates behaves as before.
- **What each does:**
  - before `enrol_opens_at`, or from `enrol_closes_at` or `ends_at`, nobody new can enrol, and nobody can pay for the course;
  - before `starts_at`, enrolled learners see the lessons listed but cannot open them (free previews stay readable);
  - from `ends_at`, lessons stay readable, but nothing more is submitted or marked complete.
- **No switch to flip.** The checks read the clock on every request (`CourseRules::start`, `CourseRules::lessonState`, `academy/api.php` `pay_init`), so a course opens and closes at the set times by itself. The pages only say what those decided.
- **Who is not held:** staff who teach the course; anyone already enrolled stays enrolled when enrolment closes; and one learner with a `dates` exception, granted with a reason like the other exceptions.
- **`all` does not include `dates`.** `all` lifts order, minimum time and reaching the end. Letting someone in after a course has closed is a different decision and needs its own exception.
- **The emails** (`LmsDrip::sweepSchedule`, from the cron tick, template `academy_course_dates`, each with a bell):
  - "Enrolment is open" to everyone who chose "Email me when enrolment opens" (`course_interest`), once. Not sent if enrolment closed again before the tick, or to someone already enrolled.
  - "Your course has started" to enrolled learners, once, up to two days late. Later than that it is old news and is not sent.
  - "Two days left" to enrolled learners who have not finished, 48 hours before the end, once.
  - The weekly "pick it back up" nudge stops once a course has ended.
- **Who sets the dates:** an Academy admin, in the Studio's "Dates" card. They are a rule, like the pass mark: an editor's save keeps the old dates and says so. `ac_save` checks the order (enrolment closes after it opens and no later than the end; the end after the start) before saving, and each change is audited with before and after.
- **Duplicating a course does not copy its dates.** A copy is usually the next run, and copied dates would make it "Ended" at once.

## Consequences

- Moving a date does not resend an email already sent (`lms_drip_sent`, `course_interest.notified_at`).
- A payment started before enrolment closed still enrols the learner when it completes.
- The pace reminders (`AcademyNudges::sweepPace`) still measure from enrolment, not from `starts_at`.
