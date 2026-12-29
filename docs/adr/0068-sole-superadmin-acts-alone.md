# ADR 0068: The only Super Admin acts alone

- **Status:** Accepted; widened by [ADR 0153](0153-sole-superadmin-everywhere.md), which also lets the only Super Admin act on their own account ("Unchanged" below no longer holds for them)
- **Date:** 2026-12

## Context

Several controls ask for a second person:
- deciding a project you are on;
- a waiver or void above ₦5,000 (`NgvLedger::HOLD_ABOVE`);
- approving a broadcast you wrote.

When the organisation has one Super Admin, there is nobody to ask. The work waits for ever, and leadership could not add or publish its own projects. The approval queue (`Approvals::needsFor`), the fine catalogue and privacy erasure already let a lone Super Admin act. The other controls did not.

## Decision

`AdminRoles::soleSuperadmin($email)` (and `soleSuperadminId($uid)`) is true when exactly one Super Admin exists and it is this person. Every second-person control gives way for them:
- `PublicProjects::ownBlocks` (deciding a project they are on);
- `ProjectReview::update` (editing it);
- `WorkProjects::createFor` (adding one they lead or are on);
- `NgvLedger::staffForgive` and `staffVoid` apply above the hold limit at once, with the note marked `[alone: only Super Admin]`;
- `NgvLedger::decideHold` (approving a hold they asked for);
- `EngageBroadcasts::approve`.

Unchanged:
- Nobody waives or voids their own account (`selfDealing`).
- Everything still goes to the audit trail.

The moment a second Super Admin is added, every control holds again. `tests/solesuperadmin.test.php` proves both directions.

## Consequences

One person can now move money and publish records without a check. That is the reality of a one-person organisation, and it is visible in the audit log. Adding a second Super Admin restores the controls with no code change.
