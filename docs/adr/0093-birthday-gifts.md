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
