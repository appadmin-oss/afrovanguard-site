# ADR 0036: Volunteer reference letters are issued only after the record is checked

- **Status:** Accepted
- **Date:** 2026-12

## Context

The member brief asked staff to check a member's record before giving any volunteer a reference. A reference speaks for Afrovanguard to an outside body, and it cannot be taken back once it has been read.

## Decision

- **Record first, by construction.** Studio > People > Reference letters opens the member's record:
  - commitment last quarter and this quarter (CPI, tier);
  - commitment certificates in the last four quarters;
  - meetings attended on time, tasks done, projects and volunteer hours;
  - any break, and how many letters they already have.
  The record carries a check code: an HMAC over those facts and the day. `ReferenceLetters::issue` recomputes it and refuses a letter without it, with an old one, or after the record changed (`record_not_checked`, 409).
- **The standard.** A CPI of 500 or more last quarter, or a commitment certificate in the last four quarters (ADR 0032, 0035).
- **Below the standard** a letter needs a written reason, and it is held for a second person through `Approvals` (op `reference_letter`). A lone Super Admin acts alone, as for every held act.
- **Never your own.** A letter is refused if the issuer, the approver or the person revoking it is the member.
- **Facts only.** The letter states only what the record holds. The record is stored with the letter as it was on the day.
- **Checking and revoking.** Anyone can check a letter at `/certificates/reference.php`. The check shows the name, the recipient, the date and whether it stands, and nothing from the record. Revoking needs a reason. Issue and revoke are audited, and the member is told when a letter is issued.

## Consequences

- Staff who write a letter outside the Studio skip all of this. The letter number is how a recipient tells a real reference from one written outside the Studio.
- To relax the standard, change `meets` in `record()`. The four-quarter window is `LOOKBACK_QUARTERS`.
