# ADR 0052: COI onboarding a newcomer can follow; the people page built for a phone; names sized to fit

- **Status:** Accepted
- **Date:** 2026-12

## Context

The owner reported three things.

- "There's no proper COI onboarding. The COI circles cannot be found, the page is confusing." On the live site:
  - the onboarding's "Find a circle" button went to `/coi/#find`, an anchor that does not exist;
  - a member with no circle at their level read "No circle at your level is open in your pool yet. Check back soon", and nothing else;
  - a visitor at `/coi/` met a sign-in wall;
  - no menu linked the Circle of Influence;
  - the sidebar's "COI standard" described the old mentor pairs (a session every two weeks), which contradicted the weekly circle session on the guide.
- On the people page, "the mobile is not well-built, it's just a scaled-down version". The phone page was the desk page in one column, about 13,800px long.
- Long names need "smarter" handling on every people card, not only the leaders'.

## Decision

- **COI onboarding.**
  - `/coi/` opens with the member's next step: its title, what it means, its button, and the five steps with the current one marked. It is drawn from `CoiOnboarding`, with no step logic of its own (ADR 0037).
  - Every step's button goes to a real anchor: `#find-a-circle`, or `#my-circle` for the partner, session and commitment steps.
  - A row of links lists what is on the page.
  - "Find a circle" says the member's level. With no circle for that level, it says they are on the waiting list already. That is true: `Circles::unplaced()` lists them for staff, and `staffPlace()` emails them when they are placed.
  - Open circles at other levels in the member's pool are listed, read-only (`Circles::othersFor`), so a newcomer sees the circles that run. Asking to join one is still refused by `Circles::ask`.
  - A visitor at `/coi/` gets the public getting-started guide, whose last button signs them in and returns them to `/coi/`.
  - "Join a Circle of Influence" (`/coi/start/`) is in the Get involved menu, the phone drawer and the footer. The public menu still never links the gated `/coi/` (nav test).
  - The sidebar describes how a circle runs, with the seat count and session length read from the code.
- **The people page on a phone (600px or less).**
  - Trustees, Custodians, Patrons, Council, Board, Executive and Partners are swipe rows of compact cards that snap into place, with the next card peeking in.
  - Each team (Directorates, Institutions, Volunteers) is one row that opens with a tap: its name, count and three faces. It is a real `<button aria-expanded>`, added by `people/people.js` only on a phone. Without script, a team shows six people and "See all" (P46).
  - "On this page" sticks under the header and marks the section in view.
  - The directory is a dense list.
  - The hero is shorter, with its two buttons side by side.
  - Opening a team in place lifts the six-name cap.
- **Names on every card.**
  - `av_name_html()` (`lib/people.php`) tags a name with a size step by its length: 0 up to 16 characters, 1 up to 22, 2 up to 30, 3 beyond. A word of 13 or more letters counts as step 2.
  - The steps are em sizes (`.93`, `.86`, `.78`), so each card keeps its own size and breakpoints.
  - Names break only between words, in balanced lines.
  - `people.js` then fits each name: one that would sit on one line at up to 20% smaller is shrunk to it, and a single word wider than its card shrinks to 60% before it may break inside the word.
  - The browser-drawn directory cards use the same numbers, which a test holds in step.

## Consequences

- To show more on `/coi/`, add it to the jump row as well.
- Changing the name steps means changing `AV_NAME_STEPS`, `NM_STEPS` and the CSS sizes together; `tests/peoplephone.test.php` fails if they drift.
- The phone layout depends on `:has()` and complex `:not()`. Older browsers show the P46 layout, which still works.
