# 0032 — Mentorship becomes COI, and the CPI is scored the Africa GATES way

- **Status:** Accepted (2026-12). Batch P17 in `docs/enforcement.md`. Supersedes the CPI line in ADR 0025.

## Context

1. The organisation renamed its mentorship programme to the Circle of Influence (COI). It asked that the pages move to `/coi/`, with the old links redirected.
2. It asked that the member CPI be "like the one used for nominees", with 500 as the minimum (50%). The nominee CPI lives in the Africa GATES repository (`src/Services/CpiService.php`). That CPI is out of 1000 and made of two weighted halves: community 45% and judges 55%. It is rounded once on the total, and the judge half absorbs the rounding. Its tiers are Diamond 850+, Platinum 650+, Gold 450+, Silver 250+, Bronze 100+ and Unranked.

## Decision

- **URLs.**
  - `mentorship/` is now `coi/`, and every link on the site points there.
  - `.htaccess` redirects `/mentorship/…` to `/coi/…` with a 301.
  - The old API is redirected with a 308, so a POST from a page cached before the move keeps its body.
- **Wording.**
  - "Accountability partner" is now "COI partner".
  - The programme is called "Circle of Influence (COI)" in the portal, the Studio, site search and emails.
  - "Mentor" stays as the name of the role, and "mentorship" stays where it describes the activity, such as donation types and the blueprint.
  - Code names (`Mentorship`, `mentorship_*` actions, tables) are unchanged, so no data moves.
- **CPI, per quarter.**
  - The two halves are attendance at 45% (management meetings plus COI sessions attended, out of those expected) and delivery at 55% (tasks kept by the agreed date, out of those due). Delivery plays the judges' part: it is the verified output.
  - A half with nothing expected drops out, and the other half carries the whole weight.
  - The score is rounded once. `attendance_points + delivery_points = cpi`.
  - Commitment % is CPI ÷ 10. The certificate needs CPI 500 or more.
  - The tiers are the GATES tiers.

## Consequences

- Commitment is now weighted rather than pooled. With every meeting attended and no task kept, a member scores 450 and does not pass. With every task kept and no meeting attended, a member scores 550 and passes.
- Certificates already issued keep the score they were issued with.
- The quarter is the scoring period, the same role as the GATES edition.
- The weights live in `MeetingDiary::CPI_WEIGHTS`. Changing them changes who qualifies, so change them here, by a new ADR.
