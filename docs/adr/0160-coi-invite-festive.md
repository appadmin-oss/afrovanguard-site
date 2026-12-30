# ADR 0160: The circle invitation follows the holiday season

- **Status:** accepted, 2026-12-30.

## Context

The COI drive runs over the holidays. Leadership asked for the invitation to feel festive.

## Decision

The invitation (ADR 0158, 0159) reads the season from `EngageLibrary::season`, the same calendar as the seasonal greetings.

- **Holiday and year-end seasons:**
  - opening: "Happy holidays, Mr. Babatunde!";
  - added line: "Give yourself a gift this season: start 2027 with a circle of people in your corner."
- **New Year season:**
  - opening: "Happy New Year, Mr. Babatunde!";
  - added line: "Start 2027 with a circle of people in your corner."
- The email subject starts with the same greeting.
- A member's birthday week comes first. A new or quiet member keeps their line after the greeting ("Happy holidays, …! We've missed you.").
- The wording that already says "make 2027 the year…" drops that sentence in the season, so the year is not said twice.
- No religious words. A test checks this.
- Outside the season, nothing changes.

## Consequences

The festive wording ends by itself when the New Year season ends (early January), with no change needed.

## Amendment 1, same day: the link, and a playful tone

- **The link has a label.** In WhatsApp the link now comes after "👉 Claim your seat:", or "👉 Ask for your place:" when no circle has room. It no longer sits bare at the end. `EngageChannels::waBody` keeps the label with the link when long words are cut. The email button says the same.
- **The tone is more playful:**
  - "there's one seat left 🪑 … and it has your name on it";
  - "plot twist for 2027: you, in a circle of people who want you to win";
  - "Come and join the fun!";
  - members "cheer each other on, swap contacts and open doors for one another".
- Emoji are kept to a few (🪑 🎁 🎉 👉), and only in this invitation.
