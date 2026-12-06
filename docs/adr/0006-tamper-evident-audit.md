# 0006 — The admin audit log is hash-chained

- **Status:** Accepted (2026-11). Batch L4.

## Context

An audit log that its own subjects can edit proves nothing.

## Decision

- `AdminAudit::log(area, action, target, detail, undo, actor, diff)` writes to `lms_audit`.
- Each row carries the hash of the row before it, so a changed or deleted row breaks the chain.
- The chain is checked daily by the cron, and on demand in Studio → Activity.
- Rows that can be undone carry the undo instruction, and undoing writes a new row. Nothing is rewritten.

## Consequences

- Never `UPDATE` or `DELETE` `lms_audit` rows outside `AdminAudit`.
- Personal data in audit details is kept to what the record needs. Erasure (batch L6c) blanks identity elsewhere and leaves the chain intact.
