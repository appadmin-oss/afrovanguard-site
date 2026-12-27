# 0133: Members' goals, easier to set and kept going

- **Status:** Accepted (2026-12-27)

## Context

A member's own goal (`lib/Aspirations.php`, ADR 0060; steps from `lib/GoalCoach.php`, ADR 0086) was a line of text, a kind of goal and who could read it. A "progress" text box and a status dropdown sat behind "Update progress". Every error came as a pop-up.

The owner called it terrible, and named all four problems:

- **Hard to set:** the kind of goal was required.
- **No sense of progress:** there was no deadline, no bar and no summary.
- **Nothing follows up:** a bell went out only on a step's due day, plus a review every 90 days.
- **Looks bad / confusing.**

## Decision

- **Setting a goal:**
  - Only the words are required.
  - The kind of goal is optional. Left empty, the words choose it (`Aspirations::guess`, a keyword list, falling back to Personal).
  - A deadline is optional. It must be a real date from today to three years ahead. With none, the goal is due at the end of its year.
  - "How you will know it is done" is optional too.
  - Example goals can be tapped to fill the box.
  - The coach still plans the first steps, and now fits them before the deadline.
- **Progress:**
  - Each goal shows a bar (steps done over steps), its deadline with the time left, and its last check-in.
  - The next step has one "Mark step done" button and a date to move it.
  - A summary line heads the card.
  - Members add and remove their own steps (up to 12 a goal; only steps not yet done can be removed).
- **Follow-up:**
  - "Say how it is going" offers three choices: on track, stuck, or ask my mentor for help. A check-in counts as the look back.
  - "Help" tells the member's active mentors and circle Lead that they asked. The goal's words are included only when the goal is shared with them; otherwise they learn only that the member asked.
  - `GoalCoach::nudgeQuiet` runs in the daily round. It sends one bell when an open goal has had nothing ticked, checked in or changed for 14 days, at most once per member every 14 days.
- **Look:** the card puts the summary first, then each goal, then an "Add a goal" button that opens the form. It is already open when there are no goals. Status changes are buttons ("Mark achieved", "Set aside", "Reopen goal"). Messages appear on the page; pop-ups remain only to confirm removing a step or setting a goal aside.
- **Schema:** migration 0072 and `Aspirations::ensure()` add `target_on`, `done_when`, `checkin` and `checkin_at`.

## Consequences

- Every write is still the signed-in member's own, CSRF-checked and rate-limited (`portal/growth.php`). Staff still see only counts.
- Members may get one more bell a fortnight, and only while a goal sits untouched.
- Mentors and circle Leads now hear when a member asks for help. With a private goal, they learn nothing more than that the member asked.
