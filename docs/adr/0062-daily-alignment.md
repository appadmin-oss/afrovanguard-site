# ADR 0062: Daily Alignment — affirmations by focus area, AI drafts only, zodiac opt-in

- **Status:** Accepted
- **Date:** 2026-12
- **Context document:** the 2027 framework (section 12, Daily Alignment); builds on Engage's daily affirmation

## Context

The framework asks for a personalised daily affirmation with a reflection and an action, and offers an optional zodiac theme. Three risks come with that:

- **Privacy.** An affirmation written per person from their private goals leaks those goals into a generated text.
- **Review.** Unreviewed AI text sent to every member is outside the two-person approval every published message has.
- **Belief.** Zodiac content pushed to everyone would conflict with some members' convictions.

## Decision

- **Personalised by focus area, never by person.** Each day's affirmation can have one approved version for each area of growth (the goal categories). A member's focus is, in order:
  1. the focus they chose;
  2. the area of their Cycle of Influence;
  3. their newest open goal.

  No goal's words are ever read into the text.
- **Two-person approval stays.**
  - The AI (`AvAgent::complete`) only writes drafts. A person approves each version, never its writer.
  - Approving a version retires the older approved one for that area.
- **The card.** It shows the weekday's theme, the statement, why it matters, a reflection question and an action.
  - The member affirms with the framework's words, "I affirm. I act. I grow.", today or yesterday only, and may note their action.
  - A weekly reflection covers this week or last.
- **Zodiac: opt-in, labelled "For fun", entertainment only.** It is off by default. Nothing outside `Alignment` reads the preference (a test checks this), so it never steers anything else.
- **Delivery.** The morning send uses the member's own version (`Alignment::forSend`).

## Consequences

- Staff see acknowledgement counts only.
- The Studio's Engage screen gains a 14-day calendar of versions by area, with draft, approve and retire.
- Tests: `alignment` (71). Mutations: 28 of 28 caught.

## Amended 2026-12-20: no zodiac; first after the hero; shareable

- **Zodiac off the member screens, kept under the hood.** The owner asked for it to go from the member-facing site, but to keep working underneath. The Today card shows no sign and no line, and nothing on a member screen asks for one. `Alignment` still keeps a member's saved sign (`settings`, `saveSettings`, `zodiacLine`, `forMember()['zodiac']`), and `portal/alignment.php` still accepts it. Saved signs are kept: migration 0052's first body deleted them; it was reissued the same day to delete nothing, and `Migrations::REISSUED` lets a server that ran the first body take the new one instead of stopping. Any other edit of a migration that ran is still refused.
- **Position.** The Daily Alignment block is the first thing after the hero on Today, on phone and desktop. Reflecting and planning fold into a `<details>` under it.
- **Sharing.** "Share today's affirmation" uses the phone's share sheet with the card picture where it can, else WhatsApp, X, Facebook, the picture, or the link. The public page `/affirmation/?d=` and its picture `/affirmation/card.php?d=` (`lib/AffirmationCard.php`) show only an approved edition for today or earlier, never a draft or a future day. The page is `noindex`.
- Tests: `alignment` (zodiac saved, refused off the list, kept by 0052, reissue accepted only for the old checksum, no member screen shows it).

## Amended 2026-12-20 (later): the site works the zodiac out, and nobody sees it

- The sign comes from the member's recorded birthday (`Alignment::signFor`, tropical dates). A sign saved earlier is used only when no birthday is recorded. Members can no longer set one.
- It is secret. No member screen, staff screen, API payload or AI prompt carries the sign. Its only use is wording: one trait ("your warmth") in the day's nudge under "Act today" (`forMember()['nudge']`), and as an option in the member's own affirmation and digest messages (`EngagePersonal`). The AI may get the trait, never the sign.
- As before, it is never used for assignments, matching or assessment.
