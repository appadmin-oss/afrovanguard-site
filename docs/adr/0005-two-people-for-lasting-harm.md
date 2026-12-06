# 0005 — No one person can do lasting harm alone

- **Status:** Accepted (2026-11). Batches L1 and L2 in `docs/enforcement.md`.

## Context

A single admin could void a large debt, raise their own role, remove the last Super Admin, erase a member or undo an import. Nobody else would see it in time.

## Decision

- **Nobody acts on their own record.** That covers their own fine, payment, role or sanction. The control is disabled and says why.
- **Money above `NgvLedger::HOLD_ABOVE` (₦5,000) is held** until a second admin approves it. Several smaller actions on one account are added together.
- **Changes that are hard to reverse wait in `Approvals`** (`hold` / `needsFor` / `runHeld`) when another eligible person exists. Examples: role grants, privacy erasure, undoing an import, member changes by a bound admin.
- **The last Super Admin cannot be removed or demoted.**
- **Every such action is audited** (0006), with old and new values where there are any.

## Consequences

- A new control that moves money, changes access or removes data must go through these seams, and its test must prove the refusal. See `docs/HANDBOOK.md`, "Adding a control".
- Small installs with one Super Admin have nobody to ask. The action goes through, and the confirmation says so.
