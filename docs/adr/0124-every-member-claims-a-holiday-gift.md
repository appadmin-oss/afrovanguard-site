# 0124: Every member claims a holiday gift on their portal

- **Status:** Accepted (2026-12-24)

## Context

The owner wrote: "First campaign is christmas. Everyone claims a gift on their portal for the holidays." Asked what the gift is, they chose a card and a badge, and added: "There's gonna be a physical gift. So the sign in and profile completion ought to be tracked." Claims are open until 6 January.

The point of the gift is to bring members back: to sign in, and to finish the profile the office needs to reach them. So claiming has to depend on both, and the office has to see both.

## Decision

`lib/HolidayGift.php`, with one table, `holiday_gift_claims` (migration 0066).

- **The window:** 25 December 2026 to 6 January 2027, Lagos days, both included. The office can move either end with `AV_HOLIDAY_OPENS` or `AV_HOLIDAY_CLOSES`.
- **Who claims:** a signed-in member whose profile is complete, including the essentials (ADR 0107). The member's id always comes from the session. Each member claims once per season.
- **How they get it:** collect it at their centre (only offered when their profile has one), or have it delivered (full address, town or city, and state). Either way, a phone to call, defaulting to the one on their profile. They can change their choice until the office packs the gift.
- **What claiming unlocks at once:**
  - **The season's card:** the birthday card's drawing, with "Season's greetings", their name and photo, and a thank-you line. `BirthdayGifts::cardPng` gained a headline parameter; the birthday card is unchanged.
  - **A badge:** "🎁 Holidays 2026" beside their level on Today.
- **The physical gift:**
  - Staff move it from claimed to packed to received, or cancel it with a reason that the member sees. The member's portal says where it is.
  - Nobody moves their own gift.
  - Every step is in the audit log. Addresses are never in it.
  - These are management-only actions (`holiday_report`, `holiday_export`, `holiday_move`), because they show addresses and phone numbers.
- **The tracking (Engage → Holiday gift):**
  - By centre and in total: members, signed in during the window (from `member_visits`), profile complete, claimed, and received.
  - Also: how many finished their profile during the window (the later of `setup_at` and the first saving of the essentials), how many collect or want delivery, and how many are still waiting to be packed.
  - A CSV lists every member, claimed or not, for the packers and for follow-up. Typed text cannot run as a spreadsheet formula, and each export is audited.
- **The campaign:**
  - While claims are open, `EngageCampaigns::brief` tells the AI about the gift: how to claim and by when.
  - A new list rule, "has not claimed the holiday gift", sends reminders only to those who have not claimed.

## Consequences

- The gift is the reason to sign in and finish a profile, and the office sees both as they happen.
- How many gifts to pack is known from the claims. Nothing here limits the number of claims: if stock runs short, the office closes the window early or cancels with a reason.
- The card's headline is "Season's greetings", because the window runs past New Year. Campaign messages can say Christmas: the house checks ban religious words (ADR 0011), not the holiday's name, and the season library already says "Merry Christmas".
- The birthday section uses a button class that has no style (`hv-btn-solid`), so its buttons look like outlines. It was left as it was; the gift section uses `hv-btn--ink`.

## Amendment (2026-12-25): five gifts, for those who did the steps

On Christmas Day Babatunde asked, and the owner agreed: "Fill their profile and roles and task and must be first five… They should even have joined COI… or else we just have made it a waste and would have given those who are not interested to gain it by sacrifice needed to transcend into love." The owner read "first five" as both things at once: the first five journey steps, and only the first five members.

- **Who may claim** (`HolidayGift::NEEDS`):
  - the first five steps of the journey (ADR 0125): Identity (profile), Discovery (strengths and skills), Vision (a vision and a goal for the year), Accountability (a seat in a Circle of Influence) and Wallet;
  - Responsibility (a role they hold);
  - Productivity (a task completed).
- **How many:** `HolidayGift::GIFTS` = 5, the first five to claim.
  - The count and the insert are one statement, so two members at the same moment cannot both take the last.
  - The limit is written into the SQL as a number: SQLite ranks any number below any text, so a bound '5' let a sixth in.
  - A cancelled claim frees its gift.
- **Claims made before the rule** stay but are held: staff cannot mark one packed or received until the member has done the steps (`move` answers `waiting`). Cancelling still works. The owner thought there were none.
- **The portal** shows each step with a tick when done and a button to the next one, and how many of the five are left. The claim form appears only when every step is done and a gift is left. When all five are taken, it thanks the member instead.
- **The season's greeting** names the rule while gifts are left, and says nothing of a gift once they are gone. The campaign AI's fact line says the same.
- **Not changed:** the "has not claimed" list still lists everyone who has not claimed. Before sending it as a reminder, narrow it, or say in the message that the gifts are for the first five.
