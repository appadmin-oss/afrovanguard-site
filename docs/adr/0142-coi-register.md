# 0142: The COI register seeds the founding circles

- **Status:** Accepted (2026-12-28). Amends ADR 0141: the daily run forms nothing until the register is loaded.

## Context

The organisation set out its founding circles in the Generational COI document (22 December 2026): nine circles, COI 001 to 009, with 46 people over three generations. Each Lead also sits in the circle above (Rule of Continuity). Under ADR 0141 the site forms circles by itself, oldest account first. If it ran first, it would build a lineage that contradicts the register.

## Decision

- `lib/CoiRegister.php` holds the register as data: the code, the generation, the Lead and five members of each circle. Nothing in it is an account.
- **Names link to existing member accounts; no account is created.**
  - A name matches when an account has the same words in any order (ignoring "Van." and case).
  - If only one account contains all the words of the name (for example "Simeon"), that is a part match, shown for staff to check.
  - When two or more accounts fit, or none, staff choose, either from a list or by member number. Nothing is guessed.
  - A name left unresolved is skipped and reported.
- **Loading** (Studio > Mentorship > Circles > The COI register):
  - Each Lead's circle opens under its COI name. A circle the Lead already leads is reused and renamed.
  - Each circle's members are placed. Anyone the site seated elsewhere moves. Anyone else in these circles is told, and the daily run places them again.
  - Leads keep their seat above.
  - Loading again changes only what differs.
- **Refusals:**
  - the same account matched to two places (other than being a Lead and a member of the circle above);
  - staff who are themselves in the register, who must have another member of staff load it.
  The action is management-only, CSRF-checked and audited.
- **Until the register is loaded, the daily run forms no circle and hands over no Lead.** The hand-over count (`circles_generational_since`) starts from the first daily run after loading.

## Consequences

- The register's PCD approval rule for new Leads is replaced by ADR 0141: every member leads the next generation. Omolola and Olajumoke are placed as listed. The four patrons aren't in the register.
- The site's generation numbers start at 1, so the register's Generation 0 shows as Generation 1.
- To change the founding circles later, staff place, move or hand over in the Studio as usual. The register is a one-time load, not a constraint.

## Amendment 1 (2026-12-28): patrons stand outside the circles

The team confirmed that patrons are kept out of circles.

- A patron is an account whose email is on an active People-page row with the Patron tier (`Circles::isPatron`). The team register links that email.
- The site never places a patron and never makes one a Lead, even an approved mentor.
- Their COI onboarding shows only the profile and the charter steps, and the COI page tells them they stand outside the circles.
- Staff can still place a patron by hand if one asks to join.
- A patron with no email on the People page isn't recognised, so link the row's email for each patron.
