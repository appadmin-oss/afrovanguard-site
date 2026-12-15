# 0015 — Staff run circles from the Studio; a member's request to move goes to staff only

- **Status:** Accepted (2026-12). Phase 3 of `docs/circle-of-influence-PLAN.md`; Batch C3 in `docs/enforcement.md`; `tests/circleboard.test.php`; runbook `docs/circles.md`.

## Context

Phases 1 and 2 let Leads run their own circles. Nobody could see all circles at once, members who had not found a circle were invisible, and a member unhappy with their Lead could only leave (the Lead is told) or stay. The framework makes the Lead responsible for the member's formation, so a complaint about the Lead cannot go through the Lead.

## Decision

- **Studio > Mentorship > Circles** (management roles only, like Health): every open circle in the pool with its Lead, level, seats, members, sessions held, the last session and attendance at Influence Sessions over 8 weeks; members with no circle; and open requests to move.
- **Three flags**, worst first: the Lead is not in a circle themselves (except at the top of the ladder); no session held for 21 days, counted from opening if none was ever held; fewer than 3 members 30 days after opening (a reading of "under 3 for a month" that needs no history table).
- **Unplaced members** are verified members (or elevated roles) in the pool, active, not in or waiting for a circle, not leading one, oldest account first, each with the circles at their level that have a seat.
- **Staff place** a member into an open circle in their pool, at their level, with a seat, through the same path a Lead's accept takes (a mentorship with the Lead, partners re-made). A request the member had waiting elsewhere is withdrawn. Member and Lead are told.
- **Staff move** a member with a reason of at least 5 characters, kept on the old place. The target is checked before the old place ends, so a refused move changes nothing. The old Lead is told the member moved, never why.
- **A member may ask to move** from `/mentorship/`, one open request at a time, with an optional reason that only staff read. Staff move them (the request closes as moved) or close it with a note the member is sent.
- Place, move and close are audited (`AdminAudit`, mentorship).

## Consequences

- Staff can fill circles without waiting for members to ask, which the framework's deployment step (Phase 7) needs.
- The flags are a prompt for a conversation, not a sanction. Nothing happens automatically to a flagged circle.
- The board is per pool (org or external), like the rest of Mentorship.

## Addendum, 2026-12-14 (code review)

- **Own-record refusal.** Staff cannot place or move themselves, or answer their own move request (`$actorUid` on `Circles::staffPlace`, `staffMove`, `closeMoveRequest`; passed from `admin/api.php`).
- **Move requests end with the place.** Leaving, removal and closing the circle close any open move request, with a note saying why and no email.
- **Accepting a request checks again.** A Lead's accept runs the same checks as a staff placement (level, pool, active account) and the one-circle rule, since a member may have been promoted or placed elsewhere while waiting.
- **The "Lead not held" flag** now asks for a circle led from a level above the Lead (`Circles::heldFromAbove`), not just any circle.
