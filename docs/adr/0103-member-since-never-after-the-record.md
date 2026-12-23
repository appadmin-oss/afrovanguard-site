# 0103: "Member since" is never later than what the profile shows

- **Status:** accepted, 2026-12-23
- **Owner:** people profiles

## Context

The founder's public profile read "Member since 2026" beside "Volunteer of the Month, November 2017".

The join date (ADR 0099) is, in order:
1. the date staff recorded;
2. otherwise the year in the printed member ID;
3. otherwise the date the account was made.

On the live site neither of the first two was read for this account, so the 2026 account date showed. Two causes:
- **One ID only:** the code looked at only one ID: the gate card, when there was one. A gate card in another format hid the printed member ID ("E-AVM-17-0001") behind it.
- **Facts ignored:** the profile's own dated facts were never weighed against the account date: Volunteer of the Month, projects, teams, certificates, and work done.

## Decision

1. **Every ID:** `MemberRoster::joined()` reads every ID the member holds and uses the first that carries a year (`MemberRoster::idYear`).
2. **A floor on the profile:** `PersonRecord::forMember()` never shows a "Member since" later than the earliest dated fact on the page.
   - Only the year is shown then, because the month is not known.
   - A date staff recorded still stands. If it is wrong, staff correct the record.
   - Diary writing is left out: it is matched by name, and a namesake could pull the date back.

## Consequences

- The portal's own "Member since" still comes from `joined()`. It reads correctly once the ID is read, or once staff record the date (Membership desk).
- Tests are in `tests/joindate.test.php`.
