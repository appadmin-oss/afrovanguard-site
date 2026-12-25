# 0125: The 2027 framework's twelve steps, read from records, on the systems already here

- **Status:** Accepted (2026-12-25)

## Context

The owner shared the 2027 "Progressive Engagement, Impact & Rewards System" and asked for the gap with the site. Most of it was already built under other names: circles, tasks, goals, reading, certificates, mentoring generations, verification and privacy rules. Then the owner said: "Fill the gaps. Integrate. Do not go far from what exists."

The framework proposes its own points (AIP) and eight levels (Seeker to Legacy Builder). The site already has the Quest's points and its O–G levels, which decide circle placement, promotion and the ID card. A second ladder would give every member two levels at once.

## Decision

**Keep what exists where the framework overlaps it.**
- The levels stay the Quest's O–G, and the points stay Quest points (lib/Levels, lib/QuestPoints).
- The framework's twelve steps are shown as what to do next, not as a second ladder or a second score.
- The rules the owner set earlier also stay: the date of birth on every account (ADR 0107), and the Pyramid Manual's fines and offsets (lib/QuestMoney, still switched off). The safeguards the framework names are said out loud in the wallet's terms.

**The twelve steps (`lib/MemberJourney.php`)** own no table and store no ticks.
- Each step is done when the record that proves it exists, the way COI's first steps tick themselves (ADR 0037).
- Identity: essentials plus a profile at least 70% filled.
- Discovery: strengths and skills chosen.
- Vision: a vision written and a goal set for the planning year.
- Accountability: an active circle seat; asking to join is not enough.
- Wallet: the wallet turned on.
- Celebrations: the birthday or another date shared. Every account holds a date of birth since ADR 0107, so a date alone proves nothing.
- Belonging: a centre plus a project chosen or placed on.
- Responsibility: an appointment, or a role pick staff confirmed.
- Productivity: a completed task.
- Development: a certificate or a verified book.
- Influence: someone introduced, or an active mentee.
- Legacy: a published project the member leads, or impact someone else checked (MemberImpact, a later batch).

**On Today**, inside the one progress card (ADR 0100):
- a bar (n of 12);
- "Your next best actions": the first three steps not done, each with what it unlocks and the framework's button wording;
- all twelve, folded.
- Org members only.

**The profile (`MemberDetails`, migration 0067)** gains, on the same row and under the same consent:
- a personal vision;
- qualifications;
- a business: name, sector from a fixed list, what it does, and an opt-in to list it in a members' directory;
- "Discover my potential": up to five strengths and up to three to develop, from one fixed list of twenty, so they can be looked up like skills.

A save that leaves these out keeps what was there, because the joining wizard saves only its own part. Vision and strengths now count toward completeness.

**Goal areas.** `Aspirations::CATEGORIES` gains the framework's missing four: spiritual growth, financial growth, relationships and family, intellectual development.
- Daily Alignment keeps its eight focuses (`Aspirations::FOCUSES`), because its library has one version for each.
- A goal in a new area reads as the nearest focus (`focusFor`): spiritual and family as personal, financial as enterprise, intellectual as education.

**The wallet (`lib/MemberWallet.php`, `member_wallets`).** Turning it on means two things: the bank account the office pays into, and agreeing to terms that say:
- points are never cash;
- nothing is offered that is not funded;
- gifts, earnings, dues and contributions are kept apart;
- payouts are checked by two people.

It moves no money and creates no balance. The birthday-gift withdrawal form is filled in from it. The account number is never in the audit trail and is shown back by its last four digits only. Turning the wallet off deletes the account details. Only the member writes their own row (portal/wallet-account.php: same origin, CSRF, rate-limited).

## Consequences

- **Undoing it:**
  - Remove the step panel and the wallet card, and drop the two class files.
  - The added profile columns and tags are harmless left in place.
  - Moving the four goal areas back is safe only if no member chose them.
- **What later batches add to the steps:**
  - other occasions (MemberOccasions) feed Celebrations;
  - verified impact (MemberImpact) feeds Legacy.
- **Not done, by choice:**
  - no AIP point table and no Seeker-to-Legacy levels;
  - the framework's point values are not added to the Quest's catalogue, which comes from the owner's van-quest documents.
