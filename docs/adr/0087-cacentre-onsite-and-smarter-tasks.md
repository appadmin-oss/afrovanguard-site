# ADR 0087: CACENTRE work goes only to the people there; tasks say what done is and fall on days that work

- **Status:** Accepted
- **Date:** 2026-12
- **Builds on:** ADR 0061 (tasks are asked, not imposed), the CACENTRE bridge (lib/CacTasks.php, lib/CacWeek.php, lib/CacGoals.php), the gate (lib/GateAttendance.php).

## Context

The owner said: "NOT all Afrovanguard should get CACENTRE tasks. They should only get tasks that are Afrovanguard only. Add some new class of members that can, the ones that are present in CACENTRE for day to day activities." Until now every organisation member saw CACENTRE's tasks, its week of commitments and its Goalspace, and the steps of a goal mirrored from CACENTRE went to whoever fitted, wherever they worked.

The owner also asked for tasks that are "more actionable, trackable, smarter, realistic and well-crafted by the AI", that follow Afrovanguard's calendar, and for reminders and notices that keep everyone on track. The planner turned "days from today" into a date and stopped there: tasks fell due on Sundays and holidays, on days their holder had said they cannot give time, or while they were on leave. Nothing checked that a drafted task named an action or said what done meant, and nobody was reminded before a task fell due.

## Decision

**An on-site class (lib/CacOnsite.php, migration 0049).**

- Who is on site, in order:
  1. Staff "not on site" wins over everything.
  2. Staff "on site" needs no gate record.
  3. With no staff decision, the gate decides: anybody the CACENTRE gate let in (present or late) on `tasks.cac_onsite_gate_days` different days in the last 14 (default 3).
- The gate is CACENTRE's own record of who is in the building. Reusing it means staff do not have to type a list CACENTRE already keeps. Setting the rule to 0 leaves the decision to staff alone.
- Staff set it on the member desk ("Work at CACENTRE", "Save on-site status"). `member_onsite` and `member_onsite_set` are management-only, CSRF-checked, refuse the member's own record (403) and are audited as `cac_onsite_set`.
- Only the class gets CACENTRE's work:
  - the CACENTRE tasks panel on the Tasks page;
  - the to-do pop-up's CACENTRE and week sections;
  - the week panel and `cac_week`, `cac_count`, `cac_toggle` and `cac_update`;
  - the Goalspace (`gs`, `gs_fit` and `gs_do`; the panel's markup is untouched and simply stays hidden);
  - the steps of a goal mirrored from CACENTRE (`team_goals.cac_goal_id`).
- A CACENTRE step is never given to, taken by, suggested to or shown in the pool to anybody outside the class (`Collab::addTask`, `assignTask`, `claimTask`, `poolTasks($limit, $viewer)` and `TaskMatch::shortlist`). The goal's owner always may: CACENTRE linked them to it. Afrovanguard goals are anybody's, as before.

**Tasks someone can act on (lib/TaskQuality.php).** Every drafted task is checked before it becomes anyone's work:

- it starts with a verb, not a noun, a pronoun or an -ing word;
- it is 12 to 200 characters long and avoids the phrases that leave work undefined ("work on", "look into", "etc");
- it has a "done when" line naming something a person could check.

A draft that fails is dropped and listed with why. When every draft fails, the planner falls back to the goal's author: "Agree the next step", which now carries its own "done when". A vague task is not repaired: it looks like work and is not.

**Dates that work (lib/TaskCalendar.php).**

- A due date always lands on a working day: the gate's programme days and holidays, which are the rules attendance already uses.
- An S task is due no sooner than the next working day, an M no sooner than two days out and an L no sooner than four. Nothing is set more than 120 days ahead.
- A date never falls while the holder is away (TaskLedger). Where the holder gave their days (MemberDetails, with consent), it lands on one of those days.
- The planner's prompt now carries the calendar: working days, holidays, the programme session and its end, dated projects and events. The model is asked for `done_when` and a `due` date on a working day. This is asked both in the user prompt and in the Studio's default `goal.tasks` text, so a prompt edited in the Studio still asks for them.
- `Collab::planFromDrafts` holds the checks, so they can be proved without a model.

**Reminders (lib/Nudges.php, category "Tasks").**

- **Task dates:** a reminder two days before a task is due, on the day, and the day after it is missed.
  - Each is sent once, keyed by the date, so moving a task's date brings a fresh reminder.
  - Only tasks the holder has said yes to are reminded: a suggestion waiting for an answer is not theirs yet.
  - Off with `tasks.due_reminders`.
  - Members switch the email off under Reminders; the bell always rings.
- **Projects:** three days before a project starts, the people on it and the volunteers of the project it sits under get a notice, once.

## Consequences

- After this ships, a member who did CACENTRE work but has not been through the gate lately sees none until staff mark them on site. The Studio's `member_onsite` roster shows who is in the class and why.
- CACENTRE itself needs no change: it already resolves members and keeps the gate log this reads. If CACENTRE later wants to send its staff roster across the bridge, that list can become a third route into the class.
- The quality rules are heuristics in English. A title in another language that starts with a verb ending in "-ing" or "-tion" would be refused. The exceptions list (Bring, Document, Implement, and others) is the place to widen it.

## Tests

- `caconsite`: 34 assertions.
- `tasksmart`: 35 assertions.
- Updated: `taskmatch` (the pool step now carries its outcome) and `goalplanner`.
- Mutations: 26 of 26 caught. They covered the own-record refusal, "off" beating the gate, the gate's present/late filter, the owner exception, the audit, the four Collab gates, the matcher gate, each quality rule, the holiday, size, far-date, away and member-day rules, the planner's quality check, the accepted-only and rule-off reminder guards, and the project membership filter.
