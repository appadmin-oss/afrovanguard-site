# ADR 0156: The daily affirmation is on by default, and asks members to join a circle

- **Status:** accepted, 2026-12-30.

## Context

The affirmation was opt-in, so most members never got it, even with WhatsApp on by default (ADR 0150) and sent daily (ADR 0155). Leadership is mobilising members to join the Circles of Influence and wants every member reached every day.

## Decision

- The daily affirmation is on for every member who has not turned it off. A member who turned it off keeps it off. The stop link and settings work as before.
- A member who is in no circle (active or asked to join) and leads none gets a line in the affirmation asking them to join one. On email it shows in bold. Its link and button ("Join a circle") open the COI page in the portal. Members already in a circle get the usual link to Today.
- `Engage::$affirmDefault` holds the default so that tests written before this can count sends as they did. A test checks that the value in the code is '1'.

## Consequences

- Many more members get a message every day: by email, and by WhatsApp when they have a phone. WhatsApp cost rises by one message a day per member with a phone.
- Email volume rises too. The per-run email share still applies, so a large list goes out over several cron runs.
- To undo: set `$affirmDefault` back to '0', and make `Engage::coiNudge` return ''.
