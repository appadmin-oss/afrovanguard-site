# ADR 0157: The join-a-circle line is written for each member

- **Status:** accepted, 2026-12-30.

## Context

ADR 0156 added one fixed sentence to the daily affirmation asking members in no circle to join one. Leadership asked for it to be personal.

## Decision

`Engage::coiNudge($uid, $day)` writes the line from what the site knows about the member:

- their name, with their title when they set one;
- a circle in their pool that fits their level and has a seat left, with its Lead's first name, the seats left and when it meets;
- how many such circles have room;
- how long they have been a member, from two months.

When no circle fitting them has a seat, it asks them to request a place on the COI page.

The circle and the sentence change by day (three wordings), so a member is not sent the same line every morning. Full circles are never offered. No member of a circle is named, only its Lead, as on the COI page.

## Consequences

- No AI call: the line is built from data, so it costs nothing and cannot invent a circle.
- The circle offered is one the member can ask to join. The Lead still accepts or declines as before.
