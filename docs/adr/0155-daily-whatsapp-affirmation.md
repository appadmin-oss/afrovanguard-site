# ADR 0155: The daily affirmation goes on WhatsApp every day

- **Status:** accepted, 2026-12-30.

## Context

Members who chose WhatsApp expected the affirmation every day. It came about twice a week. The weekly SMS/WhatsApp cap (2 for most members, 7 for champions, 1 for quiet members) covered it like every other message. Quiet members were also on a slower schedule (three times a week, or Mondays). Leadership asked for it every day.

## Decision

- The daily affirmation goes on WhatsApp every day to every member who has WhatsApp turned on and the affirmation on, whatever their engagement level.
- It is outside the weekly SMS/WhatsApp cap, and it does not use the cap up. Other messages (broadcasts, nudges) keep the same weekly allowance they had.
- Everything else still applies to it:
  - the member's own time and pause;
  - the stop link and the stop-WhatsApp link;
  - the per-minute and daily WhatsApp limits;
  - the wait after Meta's per-person limit (131049).
- Email and SMS keep their schedule and cap.

## Consequences

- WhatsApp cost grows to one message a day per member who chose it. Kapso and Meta charge per message.
- The template is in Meta's marketing category. Meta may hold back some of these from people who get many marketing messages. When it does, the site waits a day before trying that person again, as before. A utility-category template would avoid this, if Meta approves one.
- To undo: remove `wa_daily` from `Engage::affirmMessage`, and the `kind = 'affirm'` exclusion in `EngageGuard::check`.
