# ADR 0053: On a phone, a tucked launcher docks as an edge tab instead of vanishing

- **Status:** Accepted
- **Date:** 2026-12

## Context

The owner reported that the floating assistant button overlapped things on a phone, then asked for "a solution to those that have plenty links".

The two corner launchers are Chioma (bottom right) and Accessibility (bottom left). They share one rule, `assets/site/launcher-tuck.js`, which has two parts:

- **Reading down:** scrolling down tucks the launcher off its edge. On a phone it stays away until the reader scrolls up.
- **Never over a control:** while a link, button or field is under its resting spot, it stays tucked.

That rule stops the launcher covering a button. On a link-heavy page, though, some control is under the spot all the time. A phone check (iPhone 13, cookies declined) found Chioma's launcher off-screen for the whole page on `/people/` and `/academy/`. On those pages the assistant could not be reached at all.

## Decision

- **Docking (up to 599px, the tuck module's phone).** A tucked launcher no longer vanishes. It docks as a tab, with 24px of it showing flush on the screen edge, in the page gutter.
  - It stays drawn and tappable: one tap opens the panel.
  - It is still the same button, with the same name and tab stop.
  - 24px matches the page gutter, so the tab covers no row's button. It is also the smallest target WCAG 2.5.8 allows.
  - It is mirrored right-to-left. With reduced motion or "Stop moving content" it docks without sliding.
  - The Accessibility button docks the same way on the left edge.
- **From 600px nothing changes:** a tucked launcher still slides off and fades.
- **A second way in.** The phone menu has an "Ask Chioma, our assistant" button (`[data-chioma-open]`).
  - It starts hidden, and `chioma.js` shows it once the widget has started, so a page without the widget never shows a dead button.
  - The menu closes before the panel opens.
  - Any `[data-chioma-open]` element opens the panel, and never closes an open one.

## Consequences

- On a phone the assistant can always be reached: from the docked tab, or from the menu.
- On a phone the tuck rule's "reading down" part now docks the launcher rather than hiding it. A 24px tab stays at the edge while a person reads.
- Undoing the dock (vanishing again on a phone) brings back the unreachable launcher on `/people/` and `/academy/`. `tests/launcherdock.test.php` holds it.
