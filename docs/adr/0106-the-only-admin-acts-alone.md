# 0106: The only admin acts alone, and the log says so

- **Status:** Accepted
- **Date:** 2026-12-23
- **Extends:** ADR 0068 (the only Super Admin acts alone)

## Context

ADR 0068 lets the only Super Admin act without a second person. Two holds still waited for an approver who did not exist:
- **A change to a member's level** waited for "any second admin", even when the person asking was the only admin.
- **An Admin's actions** (suspensions, dues changes, profile deletion, reference letters and the like) always waited for "a second admin", even when there was no other admin.

On a site with one admin, those requests could never be approved. They sat in the queue until they expired. The owner reported it: "the only admin still needs another admin's approval for things which should not be so."

## Decision

- **An action waits only if someone else could approve it.**
  - `AdminRoles::otherApprovers($me, $needs)` names the people who could: the other valid Studio admins and Super Admins, or only the other Super Admins when the action needs one.
  - An off-domain row, an editor, an auditor and the person asking never count.
- **When nobody else could approve, the action runs at once.**
  - An `approval.alone` entry is written to the audit log, marked "[alone: no other admin to approve]".
  - The money desks (`NgvLedger`, above `HOLD_ABOVE`) use `AdminRoles::aloneId()` and mark the entry "[alone: no other admin]".
- **As soon as a second admin exists, every hold comes back.**
  - Nobody approves their own request.
  - A level change still waits for any second admin, even when a Super Admin asks.

## Consequences

Holds that only another Super Admin may approve (making or removing a Super Admin, raising NGV fines, erasing an account) already worked this way and are unchanged.

Adding a second admin is what turns the two-person rule back on. The audit log shows everything that was done alone in the meantime.

Tests:
- `tests/onlyadmin.test.php` covers the rule.
- `enforcement5` and `accountsecurity` now add the second admin their holds assume.
