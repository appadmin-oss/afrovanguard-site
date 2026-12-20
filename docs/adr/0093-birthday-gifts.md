# 0093 — Birthday wishes and gifts, into the member's wallet

**Status:** Accepted · 2026-12-20

## Context

The owner asked that members receive gifts on their birthday. In their words, the site should "prompt people to do so smartly and donate or give to them, the money is withdrawable and goes to their wallets", from ₦200. The gifts should include a birthday card picture, wishes from members and a birthday badge. The card must not show the zodiac: "no one should know".

Before this, a birthday was private (ADR 0089). The gate gave points if the member came in, and the member was sent an email.

## Decision

`BirthdayGifts` (tables `birthday_wishes`, `birthday_gifts`, `gift_withdrawals`; migration 0054).

**Who is asked.** Only for a member who chose to share their birthday. This is the existing `celebrate_birthday` preference, off by default. A birthday member can turn it on from their own Today card. Only the people near them are asked: their circle (members and lead), their mentor or mentees, and members of the same centre, closest first, at most six. Nobody else learns the day.

**Wishes.** One wish per person per birthday, up to 280 characters. Only the birthday member reads them, with the sender's first name. They get a bell.

**Money in.**
- A gift is ₦200 to ₦50,000, a whole number of naira.
- The giver pays through the site's checkout (`Payments::startCheckout`). The row is written first.
- `PaymentWebhook` classifies the charge as `birthday_gift`, after NGV and before every other owner, so it is never recorded as a donation to Afrovanguard.
- The charge is re-verified with Paystack. It counts only when at least the amount asked is confirmed, and only once.
- The return page (`portal/birthday.php?action=return`) does the same check for the giver.

**No money to minors.** A member whose recorded birth year makes them under 18 can be sent wishes, never money.

**Money out.**
- The member asks to withdraw to a bank account, from ₦200 up to their gift balance, one request at a time.
- In the Studio (Members → Gift payouts) one person approves, and a different person records the bank transfer reference. The exception is a sole Super Admin, which is marked in the audit.
- Nobody decides their own.
- Rejected or cancelled requests go back to the balance.
- These actions are management-only and need the money trust (`$moneyOnly`). They are POST only and CSRF-checked, and every step goes to `AdminAudit`.

**Card and badge.** The member downloads a 1080px card (`portal/birthday-card.php`), their own and only on the day. It shows their first name, their own member card photo when they have one, and the family's wish, never their age or sign. The photo is read only from this site's `uploads/cards/` or from Cloudinary over https (`BirthdayGifts::photoSource`), never from any other address. A "Birthday today" badge shows in their Today hero.

## Consequences

- The office pays withdrawals by hand from the Afrovanguard account. Paystack's fee on each gift is the office's cost: the member receives the full amount given.
- Gift money is held by Afrovanguard on the member's behalf until it is withdrawn. The office should check the legal and accounting treatment of holding members' money.
- Undoing this: hide the Today block and the wallet section. Do not drop the tables while any balance is unpaid.
- Tests: `birthdaygifts` (64).

## Addendum (2026-12-21): a birthday message with context

The owner asked that "the birthday message needs intelligence and context". `lib/BirthdayMessage.php` now writes it from the member's own year:

- **What it reads:** time with Afrovanguard, their project and track, team tasks finished in the past year, goal steps done, goals reached, centre check-ins, the next step of an open goal, their engagement level, and one strength the site works out from the birthday (`Alignment::traitOf`, never the sign).
- **Two texts:** a short line for the card, which they may share, so it holds nothing private (no goal, no counts); and a longer, private message on Today that looks back on their year and ahead to the next. The Today heading already says happy birthday, so the message does not repeat it.
- **A quiet year:** dormant, resting and at-risk members are welcomed with no numbers (ADR 0088).
- **AI:** when `AV_ENGAGE_AI` is on, `EngageAi::birthday` drafts both texts from counts and names only, never goal or step titles. Every line is checked again (`BirthdayMessage::safe`): house rules, no age, no sign, no shaming word, no number that is not in the facts, no numbers at all in a quiet year. A line that fails falls back to the rules.
- **Kept for the year** in `birthday_messages` (migration 0055), so the card and Today agree all day and the AI is asked once. A preference could not hold it (200 characters).
- **Suggested wishes:** the people celebrating them get up to three wishes to tap, from what the two share: a circle, a mentorship, a project, tasks done together, a centre. They can edit before sending.
