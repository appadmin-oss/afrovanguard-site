# 0092 — "For you today": one line from status, goals, tasks and visits

**Status:** Accepted · 2026-12-20

## Context

The owner asked for member messages tailored to each member's status, drawn from their goals, tasks and activities. Today already had a greeting (two to four words, `lib/Greeting.php`) and a motto that is the same for everyone. Neither said what to do next, and nothing on the page changed with the member's engagement level.

## Decision

`MemberMessage` builds one line under the motto in the Today hero. `facts()` reads only the member's own record:

- their engagement level (`EngageLevels`);
- open goals this year and the next step not yet done (`Aspirations`, `GoalCoach`);
- their tasks (`Collab::myTasks`, passed in by the page);
- their days on the site (`MemberVisits`, ADR 0091) and centre check-ins this month.

`pick()` is pure and chooses by level:

| Level | Line |
|---|---|
| new | write one goal, or its first step, or the first task |
| champion | thanks for what they did (check-ins or days), then the next thing |
| active | today's task, then a waiting task, then the next goal step, then "write a goal" |
| at risk | "one small thing is enough this week" and one thing |
| quiet, resting | "welcome back", where they left off, no count of days away |

Rules, all tested on every branch:

- One thing, never a list.
- No "overdue", "missed", "late", "behind" (as ADR 0088), no exclamation marks.
- A link only to a portal section the member has. Members without My growth are never sent there and never shown a goal step.

The member's own WhatsApp and email messages (`EngagePersonal::line`) may also name the next goal step (affirmation and digest only, never a win-back) or their days on the site. `factsForAi()` never includes the goal or its steps, because goals are private (ADR 0060).

## Consequences

- Undoing this: remove the block in `portal/views/today.php` and the two options in `EngagePersonal::line`.
- Tests: `membermessage` (every level, tone on every branch, own-record facts, the AI never gets the goal, the place on Today).
