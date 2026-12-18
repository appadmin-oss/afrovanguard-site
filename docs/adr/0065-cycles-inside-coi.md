# ADR 0065: Cycles of Influence inside COI; a restructured People dashboard; CACENTRE kept separate and shown who holds what

- **Status:** Accepted
- **Date:** 2026-12
- **Supersedes:** ADR 0063's decision to build Cycles as a system separate from COI circles

## Context

ADR 0063 built Cycles of Influence apart from COI circles. Leadership corrected this: a Cycle of Influence *is* part of COI. A cycle is the larger community for one area of growth, and COI circles are its small groups. Two parallel systems would have asked members to sign up twice and would have counted progress twice.

Leadership also asked for a clearer Studio People dashboard and for a connection to CACENTRE, with two limits:

- CACENTRE tasks span several organisations, so not everyone should see them.
- Afrovanguard roles should be visible in CACENTRE.

## Decision

- **Circles belong to a cycle.** Migration 0035 adds `circles.cycle_id`, and a circle belongs to at most one open cycle.
  - Staff attach and detach circles in Studio. The actions are `$managementOnly` and audited (`cycle_circle_add`, `cycle_circle_remove`).
  - A circle's Lead cannot place their own circle (own-record refusal). A circle in another open cycle is refused as `taken`.
- **Who is in a cycle:** the people who joined it directly, plus the active members and Leads of its open circles. Someone waiting for a circle's answer is not in the cycle.
  - A member in a cycle only through their circle cannot leave the cycle separately (`circle`). They leave the circle instead.
- **Progress comes from COI itself:** Influence Sessions held in the last 90 days and the attendance the Lead marks. No second meeting log is kept for circles.
- **Joining a circle through a cycle:** a member of a cycle sees its circles with free seats at their level and asks through `Circles::ask`, the circle's own request, which its Lead answers.
- **Navigation:** Cycles moves to the portal's Vanguard Quest group next to COI, and to Studio's *Programmes & learning* group next to Mentorship ("COI — Cycles of Influence").
- **Studio People dashboard:** key figures that link to their sections (gated by the viewer's role), a "Needs attention" list, and four cards. Bars hide zero rows. Counts only, as in ADR 0064.
- **CACENTRE tasks are kept apart.**
  - A member CACENTRE gives tasks to sees "N more at CACENTRE" in their tasks hint. The tile's number stays the portal's own count.
  - Nobody else sees anything of CACENTRE. The institution's figures never include CACENTRE tasks, and the dashboard says so.
- **Roles in CACENTRE's person directory.** The directory push may carry `positions`: up to 8 lines of up to 120 characters, one per active appointment, as `Appointments::describe` writes it.
  - **Display only.** CACENTRE's matcher, grants and permissions never read it; that side's tests assert this.
  - **Off by default** behind `DIRECTORY_SEND_POSITIONS`, because CACENTRE refuses unknown fields.
  - **Deploy order:** CACENTRE first, then set the flag. While the flag is on, a member with no appointments sends an empty list, which clears a stale one.

## Consequences

- One sign-up path. A Vanguard placed in a circle is in the cycle at once.
- A cycle with no circles still works for direct members, as before.
- Turning on positions before CACENTRE is deployed gets every member row refused as `unexpected_field:positions`. The flag and this ADR exist to prevent that.
