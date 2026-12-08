# 0009 — Member messages that keep their promises

- **Status:** Accepted (2026-12). Batch M1 in `docs/enforcement.md`; how to run it: `docs/member-messages.md`.

## Context

Afrovanguard wants to stay in touch with members every day: a morning declaration, a weekly digest, a welcome series. The Member Engagement Framework's stress tests asked what happens when the editor is away for five days, when members live in other time zones, when someone changes a setting just before sending, and when someone needs to step back. A feature that works only while one person is free, or that messages people who asked it to stop, does harm.

## Decision

- **Two people per declaration.** One writes, another approves (`Engage::approveAffirmation` refuses the author). Two publishers are named in `AV_ENGAGE_PUBLISHERS` and both are warned once a day when fewer than `Engage::RUNWAY_DAYS` days are approved ahead or the reserve falls below `Engage::RESERVE_MIN`.
- **A reserve set covers gaps.** A day with nothing scheduled takes the approved, undated declaration used longest ago. The day's edition is fixed once in `engage_editions` at `Engage::PUBLISH_AT` Lagos time and never changes after.
- **Opt-in, in the member's own time.** The affirmation is sent only to members who ask, at the time they choose in their own zone (`av_user_tz`). The digest and the welcome series are on by default and stop with one click. SMS and WhatsApp need the member to choose them and a phone on record.
- **Settings are read at the moment of sending**, and a pause (`engage.paused_until`) stops everything.
- **Every send is logged once** per message, member and channel (`engage_sends`, unique), written before the provider is called, so a retry or a second cron tick cannot send twice.
- **SMS has a fallback.** `EngageChannels` tries Termii, then Africa’s Talking (`AV_SMS_PROVIDER=auto`). WhatsApp goes through Kapso with one approved template, as CACENTRE's finance notices do.
- **The stop link needs no sign-in but never acts on GET.** Mail scanners open links; only a press of the button or a mail app's one-click POST stops anything.

## Consequences

- With one publisher, nothing can be approved: name two people, or the queue stops. This is deliberate.
- A member far east of Lagos gets the morning declaration once Lagos publishes it (05:00 Lagos), which can be later than the time they chose.
- An unapproved digest does not go out. Somebody has to write the note each week; the Studio and the publishers' warning make that visible.
- SMS and WhatsApp cost money per message. They stay off until their keys are set, and only members who choose them get them.
