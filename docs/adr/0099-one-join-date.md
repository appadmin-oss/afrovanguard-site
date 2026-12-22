# 0099: One join date, read from the record and the printed ID

- **Status:** accepted, 2026-12-22
- **Owner:** the membership office

## Context

When a member joined was worked out in nine places, each a little differently. The ID card read the year from the printed ID: "E-AVM-17-0001" is a member since 2017. Most others used the date staff record on the member desk, or else the day the account was made. The public profile ignored the recorded date entirely. So a founding member whose account was made in 2026 showed "Member since 2026", and the year-end letter told them they had joined this year.

## Decision

1. `MemberRoster::joined()` is the one answer, in order of trust:
   1. the date staff recorded ("Date joined"): exact;
   2. the year in the printed ID or NGV number, as the ID card reads it. Only the year is known, so the date is 1 January of it, marked not exact. If the account was made in that same year, the account's date is used instead.
   3. the day the account was made.
2. The profile, the year-end letter and its count of joiners, onboarding messages, engagement levels, list filters by join date, personal messages and member evaluation all use it.
3. Where only the year is known, nothing claims a month: the profile shows the year only, and the letter names no month.
4. **Dues are excluded.** `Membership` keeps its own anchor: the recorded date, else the account. An earlier date from the ID would push the start of dues back and bill months nobody is charged for today. Changing that is a money decision for the owner, made openly, not a side effect of tidying dates.

## Consequences

- Recording a member's full join date on the member desk makes every screen exact.
- Anyone who wires dues to `joined()` must decide first what happens to the arrears it creates. The `joindate` test fails until they do.
