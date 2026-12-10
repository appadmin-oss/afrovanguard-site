# 0020 — The network view: circles shown by generation, impact shown only as totals

- **Status:** Accepted (2026-12). Phase 8 of `docs/circle-of-influence-PLAN.md`; Batch C8 in `docs/enforcement.md`; `tests/circlenetwork.test.php`; runbook `docs/circles.md`.

## Context

The framework pictures circles multiplying: each Lead sits in a circle led from above, and promoted members go on to lead circles of their own (§9). It also asks for impact to be reported against Africa 2040. The site holds personal records on every step (journal entries, commitments, reports, feedback), most of them private by earlier decisions (ADRs 0016–0018). The network view must show the shape and reach of the work without becoming a way to look people up.

## Decision

- **One page, `/mentorship/network/`, for signed-in organisation members.** Anyone else gets a sign-in prompt or a refusal.
- **A circle's parent is worked out, never typed in.** It is the circle its Lead sits in as an active member. If the Lead sits in none, it is the circle the Lead was nominated from (a deployed nomination, ADR 0019). Otherwise the circle is a root, generation 1. Generations count down from the roots. If records ever form a loop, the loop is broken at a root so the page always draws.
- **Circles and Leads are named; members are not.** Each card shows the circle's name, its Lead, the level, filled seats out of the circle size and its generation. Leads already lead in public view of their members. Members appear only as counts.
- **The viewer's own chain is marked in gold:** their circle, every circle above it and any circle they lead. Nobody else's place is marked.
- **Africa 2040 Impact shows totals only**, for this year or since the start: circles, members and Leads in circles today, sessions held, new Leads deployed, commitments kept, community solutions (kept commitments in the Community and Africa territories) and shared impact stories, with the same counts per territory.
  - Only **shareable** journal entries count as stories. Private and Lead-only entries are never counted, not even as a number.
  - Only **kept** commitments with a territory count.
  - **Any count from 1 to 2 shows as "fewer than 3"**, so a tiny group cannot be picked out. Zero shows as zero.
  - No names, ids, text or dates leave the impact figures.

- **The page speaks to the viewer.** "You in the network" shows their chain from the first circle down to theirs, the circles they lead and how many Vanguards their influence reaches below them (counts only), and one next step worked out from their place: open seats in a circle they lead, their leadership journey, a pending request, circles at their level with room (marked "Open to you"), or that staff will place them.
- **Plain highlights** sum up the numbers in a few sentences: how far the chain has grown, how many circles have room, the top territories and the share of community solutions. Hidden counts are never used in a sentence.
- **Finding a circle is easy:** search by circle or Lead, filters (your chain, has room, open to you), branches that fold, and "Show me on the map". Networks over 12 circles start folded except the viewer's chain. Without JavaScript everything shows, unfolded.

## Consequences

- Members can see where their circle sits and how far the work reaches, which is the framework's point, without anyone being able to browse another member's record.
- Circle names and Lead names are visible to every organisation member. A Lead who should not be listed must have their circle renamed or closed by staff.
- Small chapters will see "fewer than 3" often at first. That is intended.
- The tree is built on each page view. With hundreds of circles it stays cheap (two queries and a walk); it should be cached if it ever grows to thousands.
