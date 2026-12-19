# ADR 0081: The Goalspace panel says what to do, and lets a member ask

- **Status:** Accepted
- **Date:** 2026-12
- **Builds on:** CACENTRE's Goalspace "Calm by design" (cac/docs/goalspace.md), the Goalspace door (lib/CacGoalspace.php; CACENTRE's api/afrovanguard-goalspace.php).

## Context

The owner said Goalspace "is still stressful and not as effective". On the Tasks page the panel said "3 days overdue" in red, told a lead that a member's "task is 5 days overdue", and offered only "On track", "Behind" and "Blocked". A member who could not make a date had no way to say so except "I can't" on a new request.

## Decision

- Reasons say what to do: "Its date (10 Nov) has passed. Do it now, ask for a new date, or hand it back." A lead reads "Its date passed 2 days ago. Ask Tunde what would help." No "overdue", no red. A goal behind its pace is "a little behind", in the warning colour.
- "How is it going?" with "Going fine", "Slower than planned" and "I'm stuck". The statuses sent are unchanged.
- On an open task, "Need more time, or hand it back…" sends `tasks/{id}/move-date` (a date, a line on why) or `tasks/{id}/hand-back` (a line on why is required). Both doors list the two routes, and Goalspace's own rules decide: only the owner, not on a closed task, not a date already gone, one open ask each. The lead answers in Goalspace and the member hears back.

## Consequences

- Nothing about the order of "Now" changes; only the words and the two asks.
- Undoing it means taking the two routes off both doors' lists.
