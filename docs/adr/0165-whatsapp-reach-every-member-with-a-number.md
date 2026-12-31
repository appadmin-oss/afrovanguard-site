# ADR 0165: WhatsApp reaches every member with a number

- **Status:** Accepted
- **Date:** 2026-12-31

## Context

WhatsApp had only ever reached 5 members, and Kapso showed no failures, so the messages were never sent in the first place. A member gets WhatsApp only when `Engage::phone()` finds a number that `EngageChannels::e164()` can read. Two gaps stopped most members:

1. **Formats.** The profile form (`MemberSetup::phoneOk`) accepts numbers that `e164()` refused:
   - "+234 0803 …", where the country code and the local 0 are both typed;
   - a Nigerian mobile typed without its 0;
   - a foreign number typed with its country code but no +.

   A member could save their WhatsApp number and still never get a message.
2. **Where the number lives.** Numbers saved on the People page before ADR 0143 stay on the People record (`team.phone`) and were never copied to `member_profiles`, which is the only place `phone()` looked.

## Decision

- `e164()` now reads every format the profile form accepts. It still refuses:
  - a too-short number;
  - a 10-digit number that is not a Nigerian mobile, such as a US number without its 1;
  - a 234 number of the wrong length.

  A test checks that each format the profile form takes is readable.
- `phone()` falls back to the People record that shares the account's email. The member's own profile number still comes first.
- **Show who WhatsApp can reach** (Studio, management-only, audited) counts the members WhatsApp can reach now, and why it can't reach the rest:
  - no phone number anywhere;
  - a number we cannot read;
  - WhatsApp turned off;
  - paused.

  It only returns counts; no phone numbers leave the server.

## Not done

Members who saved their message choices before WhatsApp was on by default (ADR 0150) have "email" alone stored. The site does not switch WhatsApp on for them: that was their saved choice, and only they can change it. The reach count shows how many there are.
