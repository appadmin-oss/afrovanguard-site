# ADR 0150: WhatsApp on by default for members with a phone

- **Status:** accepted, 2026-12-29. Changes ADR 0009, which sent SMS and WhatsApp only to members who chose them.

## Context

A member could only switch WhatsApp on in their portal settings. Most members have never signed in, so everyday messages (the digest, the welcome series, broadcasts, the affirmation for those who asked) reached them by email only, even when the office had their phone number. Afrovanguard asked for WhatsApp to go to everyone with a phone.

## Decision

- **A member who never chose** gets email, and WhatsApp too when a usable phone is on their member record (`Engage::prefs`). With no phone, email only.
- **A member who chose** keeps their choice, including choosing nothing. Saving settings in the portal, or using a stop link, records a choice.
- **Every WhatsApp carries the member's own stop link** (`/portal/engage-stop.php?what=whatsapp`), which needs no sign-in. It turns WhatsApp off and keeps email and the portal.
- The weekly paid-message cap per member (EngageGuard) and the engagement levels (EngageLevels) still apply, so quiet members get fewer messages, not more.

## Consequences

- The WhatsApp bill rises with the number of members who have a phone on record.
- Meta's rules expect people to have agreed to WhatsApp messages. Members gave their number when joining to be contacted by Afrovanguard; the stop link in every message lets anyone leave at once.
- There is no inbound WhatsApp handler, so replying STOP does nothing. The link is the way out.
