# 0118: A token sign-in on a one-admin team acts alone

- **Status:** Accepted (2026-12-23)

## Context

ADR 0106 lets the only admin act alone instead of waiting for a second admin who does not exist. The owner reported that the site still said "Sent for approval" with one admin.

The cause: a sign-in with the admin token names nobody. The actor is recorded as "superadmin (token)". `AdminRoles::otherApprovers()` left out only the actor's own email, so the one admin on the team, the person holding the token, counted as "someone else who could approve". Every hold then waited on the person who asked.

## Decision

- In `otherApprovers()`: if the actor names nobody (a token sign-in) and the team has one admin or none, there is nobody else to approve. The act runs at once, and the audit log records `approval.alone`, as in ADR 0106.
- Only Admins and Super Admins count. Editors cannot approve, and rows outside the organisation's domain count for nothing.
- With two or more admins, nothing changes: a token sign-in is held for a second person, as before.

## Consequences

- A token sign-in on a team with one admin is treated as that admin. The token is the break-glass key, which the owner holds.
- Requests already held stay in Members → Approvals until someone withdraws or decides them.
