# 0094 — One Circle of Influence page in the portal; Today puts what needs doing first

**Status:** Accepted · 2026-12-21

## Context

The owner wrote: "The portal has UX issues, navigation and layout is complex. Navigation in COI is confusing."

What a member met:

- **Two entries a word apart.** The sidebar had "Circle of Influence" and "Cycles of Influence" side by side, under the Vanguard Quest.
- **A page named differently from its menu entry.** "Circle of Influence" opened a page titled "Mentorship". It showed four zero tiles and "Find a circle" twice.
- **Three shells.** The working parts of COI were on /coi/ (the public site's header and footer) and /coi/mentor/ (another shell). Neither had a way back to the portal.
- **A dead end.** "Answer mentor requests" linked to /coi/mentor/?v=requests. The mentor portal opens only for a member with a mentor profile; anyone else saw "Become a mentor" and could not answer the person waiting on them.
- **The same sections named again and again on Today.** The sidebar, then ten "My Afrovanguard" tiles, then a row of seven quick links, all before "Act now".

## Decision

**The Circle of Influence page is the one place in the portal for COI.** Its title matches the menu. It reads top to bottom:

1. the first steps (`CoiOnboarding`), with the next one as a button;
2. requests waiting on the member, answered on the page;
3. their circle and the circles they lead, side by side with their sessions;
4. their cycles;
5. a list of where the rest of COI lives, each link a verb and an object.

**Mentor requests are answered in place.** `Circles::waiting()` now returns each request with its id, name and note, not a count. The page calls the same `coi/api.php?action=respond` the mentor portal uses. `Mentorship::respond` still accepts only the mentor who was asked.

**Cycles is a section of that page, not a menu entry.** In `PortalNav`, `cycles` keeps its id, label and audience but has no view of its own and is marked `'in' => 'mentorship'`. A section marked `in` is left out of the sidebar, the More sheet and the shortcuts. `#cycles` from old links and the people dashboard still lands on the section (`portal/avp.js`, `ALIAS` and `SUB`).

**/coi/ and /coi/mentor/ link back to the portal.**

**Today puts "Act now" before the overview.** The quick-link row is removed: the sidebar, the tab bar, the More sheet and the palette already cover it. The ten tiles move below the record.

## Consequences

- A member sees one COI page whose title matches the menu, and nothing they are asked to do leads to a page that refuses them.
- To bring Cycles back as its own entry, remove `'in'` and give it its view again. `tests/coiportal.test.php` pins the current shape, so that change should be deliberate.
- Today's order is pinned by `tests/portalviews.test.php`, `tests/alignment.test.php` and `tests/coiportal.test.php`.
