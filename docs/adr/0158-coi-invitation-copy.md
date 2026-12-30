# ADR 0158: The circle invitation sells the circle and uses titles

- **Status:** accepted, 2026-12-30.

## Context

Leadership found ADR 0157's line flat ("has 1 seat left … Ask to join today") and wanted titles used.

## Decision

`Engage::coiInvite($uid, $day)` returns the invitation line and an email subject:

- The member and the circle's Lead are named with the titles they chose in Settings (Mr., Mrs., Dr., Chief and so on), through `Engage::greetName`. Someone with no title is named by first name. The site does not guess a title.
- The copy says what a circle gives: people who know your goals, meet, keep each other to them and open doors. It also says who is already in the circle, and how few seats are left ("only one seat left", "Claim your seat before it goes").
- A hook comes from the member's own record, in this order: their volunteer project, NGV track, centre, then months with Afrovanguard.
- Every fact is real: a circle that fits their level with a seat left, its Lead, the members already in it, when it meets. No other member is named.
- The email goes out under the invitation as its subject ("Mr. Babatunde, a seat in COI 002 Alimosho is waiting for you"), and the button opens the COI page.
- Three wordings; the wording and the circle change by day.

## Consequences

Titles appear only for members and Leads who set one. Members can set theirs in Settings.

## Revision, same day

Leadership found "members at your level" demeaning and asked for the copy to be exciting.

- The invitation no longer mentions level anywhere. It still offers only circles the member can join; a test fails if the word "level" appears.
- The copy is warmer, with a few exclamation marks: "Good news, Mr. Babatunde!", "Grab your seat today!", "make 2027 the year you go further with people beside you".
- It still states only what the site knows: the circle, its Lead, the seats left, how many members meet there and when.
- What members do together is said plainly: they push each other on their goals, swap contacts and bring each other into opportunities.
- The centre hook was dropped: it claimed other members from the centre were in circles, which the site does not check.
