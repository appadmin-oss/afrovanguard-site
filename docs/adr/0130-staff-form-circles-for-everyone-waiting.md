# 0130. Staff form circles for everyone waiting

Date: 2026-12-25
Status: Accepted

## Context

The holiday gift (ADR 0124, amended) now asks for a seat in a Circle of Influence. Until now a circle existed only when a Lead opened it from the portal, and members joined one at a time. On Christmas Day the owner asked: "Create the circles please." The circles have to come from real members and real Leads. Seeding names would fabricate people.

## Decision

The Studio's Circles tab gets **Preview circles for everyone waiting**, then **Form these circles** (`Circles::formPlan` and `formApply`, actions `circles_form_plan` and `circles_form`).

- **Who is placed:** the members `unplaced()` already lists for the pool (org or external), at their own level.
  - Open circles at that level with seats are filled first.
  - The rest go into new circles of at most the circle size.
- **Who leads a new circle:**
  - an approved mentor in the same pool;
  - at least the lead gap above the members, the fewest levels above, the earliest account first;
  - not already leading the most circles allowed.
  - Levels are filled lowest first. A member chosen to lead is not also placed as a member.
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
