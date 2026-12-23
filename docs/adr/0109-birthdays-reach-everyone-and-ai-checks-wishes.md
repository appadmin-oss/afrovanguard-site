# 0109: Birthdays reach everyone, and the AI checks wishes

- **Status:** Accepted
- **Date:** 2026-12-23
- **Decided by:** the owner
- **Supersedes:** [0108](0108-portal-wishes-are-held.md)

## Context

The owner asked for five things at once:

- "Always send messages to people's whatsapp on their birthdays."
- "Add the versions": the Daily Alignment calendar showed 0 of 8 focus versions, so every member got the same words.
- "The AI is not working even tho it is switched on": drafting versions made eight reasoning-model calls in one request. This ran past the host's ~30 s limit, and failures gave no reason.
- "The custom/tailored messages to each member is not active": `AV_ENGAGE_AI` defaulted to off whatever the AI switch said, and only the email copy of a broadcast was tailored.
- "the wishes should only be AI-moderated (groq) and goes automatically": ADR 0108 had made a person pass each wish on.

## Decision

- **Birthday WhatsApp:**
  - `Engage::tick` sends every member with a phone a WhatsApp greeting on their birthday. It goes from 08:00 their time, once (dedupe on `birthday`, the day).
  - The text is `BirthdayMessage::forMember(...)['today']`, sent with the approved member-update template.
  - It goes whatever channels the member chose and past the weekly paid cap (`uncapped`): it is one message a year.
  - It is not sent while the member has paused messages, nor in quiet hours.
- **Library versions:**
  - `lib/alignment_versions.php` holds 56 reviewed versions: 8 focuses × 7 weekday themes.
  - A member with a focus gets the version written for the day once it is approved; until then, the library's version for their focus and the day's theme.
  - The calendar counts both, and the Studio lists the library versions in use.
- **Drafting:**
  - `Alignment::draftVariants` uses the bulk route (Groq first).
  - It works in rounds that end after ~12 s (at least one draft each). The Studio loops, skipping focuses that failed.
  - The provider's error is shown.
- **Tailored messages:**
  - A blank `AV_ENGAGE_AI` now means `personalise`. Only an explicit `off` or `assist` turns it down, and nothing changes without an AI provider and the AI switch on.
  - A WhatsApp message now carries the member's fuller copy (`wa`): their version, today's action and their own line. SMS keeps the short form.
- **Wishes:**
  - `BirthdayGifts::moderate` checks each wish as it is sent, through `AvRouter` JOB_BULK (Groq first).
  - A wish the AI judges kind is passed on at once, with a bell. An unkind one is declined, never shown, and its reason is kept.
  - A link, email or phone number is declined by rule, without asking.
  - If the AI cannot answer, the wish waits and `tasks/cron.php` asks again (`moderateHeld`). Only then may the office pass it on or decline it, never their own.

## Consequences

- A member who chose email only still gets one WhatsApp a year. To stop it, they pause messages or remove their phone.
- The AI now decides wishes alone. A mistake shows as a declined kind wish or a passed-on unkind one; the Studio list shows each decision and its reason, so the office can see a mistake.
- Groq usage rises a little: one short call per wish, and one per member per tailored message.
- To undo the tailoring default, set `AV_ENGAGE_AI=off`. To return wishes to people, revert `BirthdayGifts::wish` to hold without calling `moderate`.
