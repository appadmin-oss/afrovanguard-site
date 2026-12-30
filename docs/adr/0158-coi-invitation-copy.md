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
