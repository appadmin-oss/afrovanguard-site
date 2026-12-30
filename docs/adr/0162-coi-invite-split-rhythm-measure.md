# ADR 0162: Circle invitation: on its own, spaced out, and measured

- **Status:** accepted, 2026-12-30.

## Context

The circle invitation rode inside the daily WhatsApp affirmation. That made the message long (about 700 characters), mixed two asks, and repeated the same ask every day. On WhatsApp, the same marketing ask every day leads people to mute, block or report the number. Blocks and reports lower the number's quality rating, which can limit sending for every member. Leadership also asked to see whether the invitations work.

## Decision

- **Split.** On an invitation day, the WhatsApp is the invitation alone. The title line has the greeting and the offer. The body has one sentence on the circle, the seat, a short closing and "👉 Claim your seat:" with the link. That is about 250 characters. The day's affirmation stays on Today in the portal and in the email. ADR 0161 put the affirmation after the link; this replaces that part.
- **Rhythm** (`Engage::coiDue`, kept in the member's `engage.coi_invite` preference):
  - at most one invitation every 3 days; the days between carry the affirmation as before;
  - a tap on the invitation link gives a week's break;
  - two taps without joining give 30 days' rest, counted from the last tap;
  - five invitations without a reply give 21 days' rest, counted from the last one, and then it starts again;
  - asking to join, or joining, ends it (`coiInvite` returns nothing for a member placed or waiting).
- **Measure.**
  - Each invitation day is logged in `coi_invites` (one row per member per day, migration 0082).
  - The invitation link is tagged `coi`, so its taps are told apart from affirmation taps.
  - The Studio COI Overview shows a "Circle invitations" card for the period: members invited, invitations sent, the share who tapped, the share who asked to join after their first invitation, and the share now in a circle.
  - It shows counts only, never names, and each pool (org or external) only counts its own members.

## Consequences

- Members in no circle get far fewer invitations: no more than about 10 a month, and fewer once they tap.
- A member who asked to join before being invited is not counted as a result of the invitation.
- A "Claim your seat" URL button needs a new template approved by Meta. Leadership chose not to do that now.

## Amendment 1, same day: the link went to a page that does not exist

- **The fault:** the invitation linked to `/portal/coi`, and so did six accountability reminders (`lib/Accountability.php`). That address never existed, so members got "not found". It was found by checking the live site after upload.
- **The fix:**
  - The invitation now lands on `/portal/#find-a-circle`, the Circle of Influence page opened on its "Find a circle" tab (`Engage::COI_PAGE`).
  - The reminders go to `/portal/#mentorship`.
  - Links already sent still work. `Engage::followTrack` sends a signed link to `/portal/coi` on to the new page, and `portal/coi/index.php` forwards anyone who opens `/portal/coi` directly.
- **The tests:** the old test only checked the link held the text "/portal/coi". It now checks that the page it lands on exists.
