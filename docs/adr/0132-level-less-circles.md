# 0132: Circles for every level, and circles that take the levels below

- **Status:** Accepted (2026-12-27)

## Context

Circles were tied to one level. A circle served one level only. Its Lead had to be at least `circles.lead_level_gap` levels above it, and a Lead had to sit in a circle led from a level above.

When staff formed circles for everyone waiting (ADR 0130), many people were left waiting. That happened whenever no approved mentor stood the right number of levels above them. The owner could not find the circles they expected.

The owner asked for three things:

- circles that "may have to be level-less";
- circles already open to "accept someone two levels below";
- Leads to stop seeing messages that say they are not in a circle.

## Decision

- **Circles for every level.** A circle's level may be empty, meaning every level. Such a circle takes anyone in its pool. A Lead opening a circle chooses "Every level", which is the first option, or one level.
- **Circles for one level.** These take their own level and up to `circles.reach_below` levels under it. The default is 2, and it can be changed in Studio > Rules. They never take members above their level. `Circles::fits()` is the one rule. Joining, finding, staff placing, the waiting list and forming all use it.
- **The Lead gap** (`circles.lead_level_gap`) still applies, but only to a circle opened for one level.
- **Forming.** `formPlan` now forms circles for every level:
  - everyone waiting is ordered highest level first, then earliest account;
  - they first fill open circles that take them;
  - the rest go into new circles. Those are led by approved mentors in the same pool, also highest level first. So senior people sit near the top of the line, and the mentors among them lead the next circles.
- **No loops.** Nobody is placed under someone they lead, however far down. A Lead who could only be placed that way waits, with that reason.
- **The Rule of Continuity is kept.** A Lead below the top must sit in a circle somebody else leads (`heldFromAbove`). Which levels the two are at no longer matters.
- **A Lead's own circle is their circle.** This was already true on the COI pages (`Circles::standing`). The journey step "accountability" now follows it too. That step feeds Today's next step, the engagement board and the holiday-gift steps. The influence journal and the leadership path say "you lead X" instead of "not in a circle".

## Consequences

- People no longer wait because no Lead stands at the right height. They wait only when no approved mentor is free.
- Circles opened before this keep their level. They now also take members up to two levels below it.
- A place in a circle for every level is never ended by a promotion (`endOutgrownPlace`).
- If someone turns this back: set `circles.reach_below` to 0 and open circles for one level. The old tests pin that setting and still pass.
