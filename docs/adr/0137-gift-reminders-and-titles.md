# 0137: Holiday gift reminders on WhatsApp, and titles members choose

- **Status:** Accepted (2026-12-27)

## Context

Two days after the holiday gift opened (ADR 0124), nobody had claimed one. Babatunde asked why WhatsApp was not "working daily" and why he saw no escalations about the gift. The season's greeting had gone out once on 25 December. After that, nothing reminded a member of the gift: the "has not claimed" list only helps a person who writes a broadcast, and no gift escalation existed.

In voice notes he asked for a message that opens with the season's greeting, tells members their gift is still waiting, and greets them by name, not with a "Mr." or "Miss" slapped on. He also asked that "Miss" not be used: "Ms." is for every woman. The owner asked for titles on the site "for emails and messages", but "not everywhere: it may not work".

## Decision

- **Reminders to members** (`Engage::giftDue`, `Engage::giftMessage`):
  - Sent on `GIFT_DAYS` (28 and 31 December, 3 and 5 January) from 10:00 in the member's own time.
  - Only to members who have not claimed, or whose claim was cancelled, while claims are open and gifts are left.
  - WhatsApp to a phone, email when WhatsApp cannot reach them, and the bell. Past the weekly cap, as the season's greeting is. Not while a member has paused messages.
  - The text greets them by name, says their gift is waiting and how many of the five are left, and gives how many of the seven steps they have done and the next one. It never names anyone else.
  - On 5 January it is the last call.
- **The office's daily report** (`Engage::giftReport`):
  - While claims are open, from 09:00 Lagos, to the Super Admins: claimed and left, how many members have done every step without claiming, and how many are one or two steps away.
  - Counts only, never names or addresses. Those stay in Engage → Holiday gift.
- **Names:** `Engage::firstName` skips a title typed into a name ("Miss Ada Obi" becomes "Ada"). Every message's `{first}` (`EngagePersonal::context`) now uses it.
- **Titles** (`MemberSetup::TITLES`, column `member_profiles.title`, migration 0073):
  - Optional, chosen by the member: on the joining form, or in Settings → How we greet you.
  - The list is Mr., Ms., Mrs., Dr., Prof., Engr., Barr., Arc. and Chief. No "Miss".
  - Setting one is audited.
  - `Engage::greetName` puts it before the first name ("Ms. Ada"), and only the season's greeting and the gift reminders use it. The portal, cards, lists and other messages do not, as the owner asked.

## Consequences

- Members hear about the gift four more times before claims close. Staff hear once a day, without opening the Studio.
- Nobody gets a title they did not choose. A member who wants one sets it. Others are greeted by their first name.
- Using titles in more places is one call to `greetName` each, a choice to make message by message.
- The reminders need the WhatsApp template that the season's greeting already uses. If WhatsApp is off, they go by email.
