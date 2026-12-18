# ADR 0073: The calendar shows the programme year's structure, not its outline

- **Status:** Accepted
- **Date:** 2026-12
- **Amends:** ADR 0072 (programme sessions on the calendar).

## Context

ADR 0072 took the 2027 session calendar as the owner gave it. That text was an outline for the year: each session with a sentence about what happens in it. The descriptions went into each session's public theme. The calendar then showed them in large boxes under the month, and again in the "begins" entries.

The owner rejected this. The text was unstructured, and listing it like that looks unprofessional. It is a planning outline, not calendar copy.

## Decision

- **CACENTRE keeps the outline as a plan.** The 2027 rows seed it into the office-only notes, which the public API never sends. The theme stays empty until the office writes a short title (CACENTRE commit `9c0c28dc`).
- **The calendar shows structure.**
  - Under the month, one line places the month in the programme year: each session or break it touches, with dates, and weeks for a session. For example: "Toni 2027 11 Jan – 4 Apr (12 weeks) · Break 5 Apr – 18 Apr · Medi 2027 19 Apr – 11 Jul (12 weeks)".
  - Grid bands: "Medi 2027 · week 3 of 12" for a session; a muted, dashed "Break · 2 weeks" for the days between two sessions.
  - A break is drawn only between two known sessions, never after the last one.
  - Sessions are read 120 days past each side of the grid, so a month that falls wholly in a break still shows it.
  - A session's first and last days are in the "Day by day" list only ("Medi 2027 begins · 12 weeks · 19 Apr – 11 Jul"). The grid cells leave them out, because the band already says it.
- **Dated items become events.** Migration 0036 adds the outline's two dated items as published, public Afrovanguard events the office can edit in the Studio:
  - "Children's Summer Training", all day, 2–27 August 2027 (Learning);
  - "Exhibition, Principal Awards and Incorruptible Child Award", 28 August 2027 (Community).

  It adds each only if no event with that title is already on that day.
- **Undated items stay off.** Volunteer onboarding, the NGG Club launch, school partnerships, Training-the-Trainers, the LCASP School Storm, Summer registration, Love Exchange, the Alimosho Carol Concert and the awards have no dates yet. They go on the calendar as Studio events once they have dates.

## Consequences

- A session's theme is a short public title. Long descriptions belong in its notes, or as events with dates.
- If the office deletes or renames one of the two summer events, the migration does not bring it back: it runs once.
