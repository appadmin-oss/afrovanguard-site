# 0128: Impact confirmed by someone near, value badges from mentors, a year report anyone can check, and reminders of the next step

- **Status:** Accepted (2026-12-25)

## Context

The 2027 framework asks for:
- an impact portfolio with "lives impacted";
- badges for the seven values (Discoverer, Pioneer, Finisher, Accountable, Custodian, Heritage Ambassador, Community Builder, and a Seven-Star Distinction for all seven);
- a yearly report;
- messages that nudge each member towards their next step.

What already existed:
- The twelve steps (ADR 0125) waited on a `MemberImpact::verifiedCount` for their Legacy step.
- Mentors already rate each mentee's seven values every month (MentorPortal, `mentor_values`, levels 0 to 3).
- VerifyHub registers documents with a code anyone can check (ADR 0038).
- Nudges sends each reminder once, by bell and email, with per-category email settings.
- MemberVisits records the days a member visits.

## Decision

**`lib/MemberImpact.php`** adds `member_impact` and `member_impact_people` (migration 0070).

**Impact**
- A member records:
  - what they did and when (within five years, never in the future);
  - who it helped: names, or a number for a group;
  - who should confirm it: someone near them, as birthdays use it (circle, circle lead, mentor or mentee, or centre), active, never themselves.
- Only that person confirms or declines it. A decline needs a reason the member sees. An entry is decided once, and each decision is audited (`impact_verified` / `impact_declined`).
- A member may have five entries waiting at once, and may withdraw one while it waits.
- Only confirmed impact counts anywhere.

**Lives impacted**
- Each named person counts once across all of the member's confirmed entries, plus the numbers given for groups.
- Figures are given for the lifetime and for the last twelve months.
- Names are stored only as a salted fingerprint (the member's id and the normalised name) for that counting. They are never stored as names and never shown.

**Value badges**
- Nothing new is entered. A value's badge is earned the first time a mentor records it for this mentee at Demonstrated (2) or better.
- All seven earn the Seven-Star Distinction.

**The year report**
- The site issues it on request, from records only:
  - the twelve steps done;
  - lives impacted (confirmed);
  - badges;
  - the year letter's own figures.
- It is registered with VerifyHub as an attestation by "Afrovanguard (from its records)". Anyone shown it can check the code, and the code states the figures.
- Asking again gives the same code. When the figures change, the old code is withdrawn (it still answers, as withdrawn) and a new one is issued.
- `portal/year-report.php` prints it.

**Reminders** (`Nudges`, category "Levels, quests and mentorship", so members can switch the emails off):
- Once a day, each org member's next step not done is reminded:
  - in this order: wallet, celebrations, business (once, and only after they have filled in their potential), responsibility, legacy, influence;
  - at most once every 14 days, the same step at most once a month, and at most 300 reminders a day.
- "We have not seen you in a while" goes once to a member whose last visit was 30 to 60 days ago.

## Consequences

- **The Legacy step can now be reached without leading a published project.**
- **Confirmers are the people the birthday rules already trust.** A centre can be large, so the form shows the closest 40, circle and mentors first.
- **Undoing it:**
  - Remove the card and the class. The tables can stay.
  - The journey falls back to published projects.
  - Reports already issued keep answering at VerifyHub.
  - The reminders are two names in `Nudges::cronTick`.
- **Not done:**
  - no public impact page (PersonImpact and the profile are unchanged);
  - no automatic yearly issue: a member asks for their own;
  - no staff override of a confirmation.
