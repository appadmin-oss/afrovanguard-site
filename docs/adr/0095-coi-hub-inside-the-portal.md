# 0095 — The Circle of Influence hub lives inside the portal, as tabs

**Status:** Accepted · 2026-12-21 · Builds on 0094

## Context

After 0094 the portal had a Circle of Influence page, but most of the work still happened on /coi/: your circle, its sessions and commitments, Influence Reports, the leadership journey, the circles you lead, finding a circle, becoming a mentor. That page used the public site's header and footer. Every "Open my circle" or "Manage this circle" took a member out of the portal and into a second layout with a different menu.

The owner asked: "move the coi page into the portal."

## Decision

**/coi/ for a signed-in member is the portal's Circle of Influence view.**

- The body of /coi/ is now `coi/_hub.php`. Its style block became `coi/coi.css`, and its script became `coi/coi.js`. They are moved unchanged except:
  - links that pointed back at /coi/ now point within the page;
  - the onboarding strip is not drawn twice;
  - there is a token shim so the hub follows the portal's theme, dark mode included.
- The portal view (`portal/views/mentorship.php`) draws the hub inside a closure, so the hub's local names (`$journey`, `$profile` …) never meet the shell's. It reuses the facts the hub hands back (circle, circles led, first steps, mentor or not) instead of reading them twice.
- **Tabs:** Overview · My circle · Leading (only for a Lead or an approved mentor) · Mentors · Find a circle. They follow the ARIA tabs pattern: arrow keys, Home, End. A badge shows what waits on the member. Each tab puts `#coi-<tab>` in the address, so Back steps through the tabs.
- **Old links keep working.** `/coi/` sends a signed-in member to `/portal/?v=coi` with a 302, and the browser keeps the fragment. `portal/avp.js` now opens the view that holds any element a hash names. `portal/coi-tabs.js` shows the tab it is in, and the card is scrolled into view. So `/coi/#journey`, `/coi/#find-a-circle` and `/coi/#circle-12` land on the right card. A visitor who is not signed in still gets the getting-started guide.
- **The hub's script is scoped.** Every document listener in `coi/coi.js` first checks that the click, submit or change came from inside `[data-coi-hub]`. Its generic attributes cannot fire on the rest of the portal.
- **Visit tracking** records the view, not the anchor (`window.avpSection`). `portal/visit.php` refuses names that are not sections, and it was answering 422 for `#journey`.

## Consequences

- One layout and one menu for COI. /coi/start/, /coi/network/, /coi/journal/ and /coi/mentor/ are still pages of their own.
- `coi/api.php` is unchanged. The hub calls it exactly as before.
- To undo: restore the old `coi/index.php` from git and drop the include from the view. The hub's markup is the same markup.

## Tests

- `tests/coiportal.test.php`, now 34 assertions:
  - the redirect, with a visitor still getting the guide;
  - the hub's panels, anchors and the Leading tab gate;
  - no link back to /coi/;
  - the listener guard, the closure, the tabs, the anchor fallback, `?v=coi` and the visit section.
- Each guard was broken once and a test caught it: the listener guard, the redirect, drawing the hub on /coi/, the Leading gate, the anchor fallback and the visit section.
- `circles`, `coiflow`, `coinudge`, `coistart` and `cycles` now read and render the hub.
