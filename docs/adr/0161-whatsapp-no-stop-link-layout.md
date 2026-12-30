# ADR 0161: No stop link in WhatsApp; the circle invitation leads

- **Status:** accepted, 2026-12-30.

## Context

Every WhatsApp ended with "To stop WhatsApp messages: <link>". With the circle invitation, the message read as one run of text: the affirmation, the greeting halfway through, the link, then the stop link. Leadership found it hard to read and asked to drop the stop link and point members to their portal.

## Decision

- **No stop link on any WhatsApp the site sends** (daily messages, broadcasts, campaigns). The approved template already ends with "You can change what you receive in your member portal.", so members are told where to go. The stop pages still work for email and old links.
- **When the circle invitation is in the message, WhatsApp shows it in this order:**
  - the template's title line carries the greeting and the offer ("Happy holidays, Mr. Babatunde! A seat in COI 002 Alimosho is waiting for you");
  - the body starts with the news, with no second greeting and no name;
  - then the labelled link ("👉 Claim your seat:");
  - then "✨ Today's affirmation: "…"" and the day's action.
- A long message cuts the affirmation first, then the words. The link is never cut.

## Consequences

- WhatsApp and Meta expect people to be able to opt out. Here that is the portal setting, which the template names, plus blocking the number in WhatsApp. If Meta asks for an in-message opt-out, the stop link can return by passing `wa_stop` again in `Engage::deliver`.
- Template parameters cannot hold line breaks (Meta's rule), so the layout comes from the order and the emoji markers, not from new lines.
