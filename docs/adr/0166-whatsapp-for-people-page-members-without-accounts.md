# ADR 0166: WhatsApp for People-page members with no account

- **Status:** Accepted
- **Date:** 2026-12-31

## Context

Member messages go only to portal accounts, because they read each member's choices, goals and record. Many members are on the People page only: they have a phone number but no account, so WhatsApp never reached them. The direction was "everyone we have their contact, inactive NGV is a no-no".

## Decision

`lib/EngageContacts.php` sends WhatsApp to every People-page record that meets all of these:
- active;
- not marked as passed;
- has a phone number WhatsApp can read;
- has no account by email;
- its number is not already an account member's;
- its number has not stopped.

Each number is messaged once, even if it appears on two records.

They get the two messages that need no account:
- **Today's affirmation:** from 06:30 Lagos time, once published.
- **A birthday greeting:** from 08:00 Lagos time, on the birthday their People record holds.

Each person gets one message per tick, which keeps to WhatsApp's six-second rule.

**Limits.** These sends follow the same per-minute and daily-tier limits as member messages and use the tick's budget. They run after the members. They are logged under `user_id = -team.id`, so they never share rows or caps with an account.

**Stopping.** Every message ends with "To stop these messages:" and a link signed for that number (`/portal/wa-stop.php`):
- Opening the link only shows a button, because link previews open links on their own.
- Pressing the button (POST) stops that number for good (`engage_contact_stops`, migration 0083), even if a new People record with the same number is added later.

**Also changed.** The season's greeting to People-only contacts now uses the People record's own number when there is no account number.

**NextGen Vanguards.**
- Active Vanguards already have accounts and get member messages.
- Inactive Vanguards and applicants are not on the People page, so they are never contacted here.

## Not done

- Broadcasts. Their audiences are lists of accounts. Adding "People-page contacts" as an audience is a separate change.
- An invitation to claim a portal account. Worth doing next, because an account gets the full set of messages.
