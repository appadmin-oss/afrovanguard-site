# 0135: Today, restructured

- **Status:** Accepted (2026-12-27)

## Context

ADR 0134 changed how the portal looks. The owner answered: "I meant fix layout and structure". Today had grown block by block:

- The bar for adding a task sat under the holiday gift card, far from the greeting.
- The gift's steps sat twenty cards away from the 12 steps they repeat.
- The gift card and Your progress both showed the same next step.
- A fold of ten tiles repeated the menu.
- The day's motto appeared twice.
- "Ask finance for money" was repeated as a link, though it is already in the menu under Money.
- Each event took three lines with a separate Details button, leaving a large gap beside "Needs you".

## Decision

- **One order:**
  1. The greeting.
  2. Daily Alignment, kept straight after the greeting as the owner asked on 2026-12-20.
  3. The task bar.
  4. Celebrations, when there are any.
  5. One grid, in this order:
     - the announcement;
     - **Needs you** and **Your week**, side by side at equal width;
     - Your growth;
     - the holiday gift;
     - Your progress.
- **The gift sits next to the progress it asks for.** It shows a progress bar and folds its list away. It says its steps are among the 12 steps below, and leaves the next step to Your progress.
- **Removed from Today, because the menu already has them:**
  - the My Afrovanguard tiles (they stay in `PeopleDashboard`);
  - the second motto;
  - the finance link;
  - the empty line about a first book or course.
- **Your week** shows three events. An event's name opens it, so there is no Details button.

## Consequences

- Today is shorter and reads top to bottom: who you are, today's thought, what to do, what is coming, how you are growing.
- Tests that pinned the old layout were updated to the new one. `tests/home.test.php` checks the order and that the removed repeats stay removed.
- The other pages are next, one at a time, by the same rules: one clear next action, no repeats of the menu, and the long parts folded away.
