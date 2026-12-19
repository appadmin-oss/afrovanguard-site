# ADR 0088: The Goalspace panel says what to do, and lets a member ask

- **Status:** Accepted
- **Date:** 2026-12
- **Builds on:** CACENTRE's Goalspace "Calm by design" (cac/docs/goalspace.md), the Goalspace door (lib/CacGoalspace.php; CACENTRE's api/afrovanguard-goalspace.php).

## Context

The owner said Goalspace "is still stressful and not as effective". On the Tasks page the panel said "3 days overdue" in red, told a lead that a member's "task is 5 days overdue", and offered only "On track", "Behind" and "Blocked". A member who could not make a date had no way to say so except "I can't" on a new request.

## Decision

- Reasons say what to do: "Its date (10 Nov) has passed. Do it now, ask for a new date, or hand it back." A lead reads "Its date passed 2 days ago. Ask Tunde what would help." No "overdue", no red. A goal behind its pace is "a little behind", in the warning colour.
- Each task is a card: title and a date chip, the reason, then "How's it going?" as one switch ("Going fine", "Slower", "Stuck") that keeps the last answer pressed, beside "Mark done" and "More time or hand back". One panel opens at a time. The statuses sent are unchanged.
- "Mark done" opens a link field whose Save lights up once the text looks like a link.
- "More time or hand back" offers dates as chips (+3 days, +1 week, +2 weeks from the later of today and the task's date, or pick one) and reasons as chips (waiting on someone, too much on, need help, something else) with an optional line. It sends `tasks/{id}/move-date` (a date, a line on why) or `tasks/{id}/hand-back` (a line on why is required). Both doors list the two routes, and Goalspace's own rules decide: only the owner, not on a closed task, not a date already gone, one open ask each. The lead answers in Goalspace and the member hears back.

## Consequences

- Nothing about the order of "Now" changes; only the words and the two asks.
- Undoing it means taking the two routes off both doors' lists.
