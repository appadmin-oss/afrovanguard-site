# 0126: Special days beyond the birthday, shared by the member's choice

- **Status:** Accepted (2026-12-25)

## Context

The 2027 framework asks members to "register your special moments", with a share choice for each:
- wedding and business anniversaries;
- graduations;
- professional certifications;
- business, book and product launches;
- volunteer anniversaries;
- personal milestones.

Each comes with a community benefit: showers, recognition, patronage or promotion.

The site already celebrates birthdays (ADR 0093). Wishes are checked by the AI (ADR 0109). Gifts go into the member's wallet and come out through two-person payouts. Only the people near the member are asked: their circle, mentors and mentees, and centre. The owner said: "Do not go far from what exists."

## Decision

**`lib/MemberOccasions.php`, table `member_occasions` (migration 0068).**
- A member keeps up to ten days.
- Each day has a kind from a fixed list, an optional name of its own, a day and month, an optional year, and a "shared" box that starts unticked.
- Only the member adds, changes or removes their own days. The id always comes from the session.
- The volunteer anniversary is not entered: it is the join date, which Milestones already celebrates every year.

**The birthday machinery serves every shared day.**
- `birthday_wishes` and `birthday_gifts` gain `occasion` (0 is the birthday).
- One wish per person per occasion per year: the unique key now includes `occasion`, and the old key is dropped.
- A shared day appears on Today for the same people near the member, and never for the member themselves. Wishes are checked by the same AI and read only by the member.
- **Showers.** Wedding and business anniversaries and graduations also take gifts:
  - through the same checkout, into the same wallet, out through the same two-person payouts;
  - never to a member under 18.
- **The other kinds** are celebrated with wishes only.
- **A day the member keeps private** is shown to nobody, the member's own Today included.

**My growth → My special days:**
- the birthday share choice, which before could only be changed on the birthday itself;
- the member's days, each with Shared and Remove;
- a folded "Add a special day" form.

**The twelve steps (ADR 0125):** Celebrations ticks when the birthday or any day is shared.

## Consequences

- **Undoing it:**
  - Remove the card and the class.
  - Wishes and gifts already given stay in the wallet: their `occasion` is just a number.
- **On a database that ran the old one-wish-a-year key:** `BirthdayGifts::ensure()` drops that key on every driver (MySQL through information_schema).
- **Not done:** no public calendar of members' days and no staff view. Like birthdays, only the people near the member ever see a date.
