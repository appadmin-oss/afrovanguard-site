# ADR 0037: COI onboarding is read from the member's records

- **Status:** Accepted
- **Date:** 2026-12

## Context

`/coi/start/` (P20) told every visitor the same five steps. A member already in a circle was still told to find one. Its agenda table was also unreadable: a dark-section table style was reused on a light section, which hid the minutes.

## Decision

- **Five steps, read from records** (`lib/CoiOnboarding.php`), never ticked by hand:
  1. Profile complete (`MemberSetup::complete`).
  2. An active place in a circle. A pending ask shows as "Waiting for the Lead".
  3. A COI partner (`Circles::partnersOf`).
  4. A circle session the Lead marked them at. One-to-one sessions and missed sessions do not count.
  5. A circle commitment. Commitments from meetings do not count.
- The first step not done is "Next". The page's main button goes straight to that step.
- **Signed in, the page is personal.** It shows a progress ring and the member's own steps, with names (their circle, their Lead, their partner) and the next session time. It is sent `Cache-Control: private, no-store`.
- **On `/coi/`,** a member who has not done all five sees a progress strip linking to their checklist.
- **Facts come from the code that enforces them:**
  - the seat count from `Circles::size()`;
  - the agenda and its minutes from `CircleSessions::AGENDA`, the same list the Calendar invite carries. It is drawn as a proportional timeline.
- The page also has:
  - a diagram of the circle as it is paired;
  - the safeguards;
  - a short FAQ;
  - HowTo structured data.

## Consequences

- Changing the agenda or the seat count changes the page with no edit to it.
- To show a step as done in a new way, change `CoiOnboarding` and its test. The page has no step logic of its own.
