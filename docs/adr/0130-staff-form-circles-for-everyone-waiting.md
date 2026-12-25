# 0130: Staff form circles for everyone waiting, as one lineage

- **Status:** Accepted (2026-12-25)

## Context

The holiday gift (ADR 0124, amended) now asks for a seat in a Circle of Influence. Until now a circle existed only when a Lead opened it from the portal, and members joined one at a time. On Christmas Day the owner asked: "Create the circles please." The circles have to come from real members and real Leads. Seeding names would fabricate people.

## Decision

The owner then asked for the circles to follow the generations in the COI brief: "a six-member, generational leadership community… an upstream leadership structure". The network (ADR 0020) counts a circle's generation from the circle its Lead sits in as a member. So a Lead below the top of the ladder needs a seat in a circle led from above, or the lineage breaks at them.

The Studio's Circles tab gets **Preview circles for everyone waiting**, then **Form these circles** (`Circles::formPlan` and `formApply`, actions `circles_form_plan` and `circles_form`).

- **Who is placed:** the members `unplaced()` already lists for the pool (org or external), at their own level.
  - Open circles at that level with seats are filled first.
  - The rest go into new circles of at most the circle size.
- **Who leads a new circle:**
  - an approved mentor in the same pool;
  - at least the lead gap above the members, the fewest levels above, the earliest account first;
  - not already leading the most circles allowed.
  - **Lineage:** every Lead below the top, chosen now or leading already, also sits in a circle led from above, with the waiting members of their level. Levels are filled lowest first, so the chain runs up to a top-of-ladder Lead, who leads and sits in no circle.
  - The preview shows each circle's generation as the network will count it, top first.
- **When no Lead is free**, the member is listed as waiting, with the reason. Nothing is invented.
- **Names** are "Bisi's Circle · Active Member": the Lead's first name and the level. The Lead can rename it.
- **Applying** goes through `open()` and `staffPlace()`, so every existing rule and notice holds. Each member and each Lead is told. A refused step is reported, not forced.
- **Guards:**
  - management-only;
  - CSRF-checked;
  - the staff member doing it is never placed, nor made a Lead, by their own hand;
  - one `AdminAudit` line with the counts.
- **No two-person approval.** Every step can be undone: a member can be moved or removed, and a circle can be closed. No money moves.

## Consequences

- A member placed this way is active at once, so the journey's Accountability step and the gift's circle requirement count.
- Members are placed by staff without first asking to join. They can ask to move, or leave, as before.
- If no mentors are approved, nobody is placed. The preview says why, and the fix is to approve mentors under Mentorship.
