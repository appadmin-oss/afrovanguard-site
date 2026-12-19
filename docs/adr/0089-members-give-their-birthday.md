# ADR 0089: Members may give their birthday when they join, once

- **Status:** Accepted
- **Date:** 2026-12
- **Builds on:** ADR 0086 (joining in four parts), lib/Birthdays.php. Settles the "Not done" note in ADR 0086.

## Context

Birthdays were recorded by the office only, so most members had none and were never wished a happy birthday. The owner chose "Yes, optional" when asked whether members should give their own day and month at joining.

## Decision

- Part 1 of joining ("About you") asks for the day and the month, no year, both optional. The hint says only the office sees it, and that who else sees it is chosen under My growth (MemberDetails::BIRTHDAY_SHOW, default the office).
- Both or neither; the date must be real (29 February allowed). A refusal names part 1 and saves nothing.
- **Once.** `Birthdays::claim` saves only when nothing is recorded. The same date again is fine; a different date is refused with "Ask the office to change it". An office record, with its year, is never overwritten. The gate gives points on the day, so a date a member could move would be points on demand.
- If a birthday is already recorded, part 1 shows it instead of the fields.

## Consequences

- No new table or column: `lms_users.birthday` and `birth_year` (0 when not given).
- Undoing it means removing the two fields and the `claim` call in `MemberOnboarding::submit`; what members gave stays, as if the office had recorded it.
