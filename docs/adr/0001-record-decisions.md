# 0001 — Record decisions as ADRs

- **Status:** Accepted (2026-12-06)

## Context

The reasons behind the code's shape lived in commit messages, `docs/enforcement.md` batch notes and people's heads. A newcomer reading `NgvLedger::staffVoid` cannot tell whether the second-approver hold is deliberate, so they cannot tell whether it is safe to remove.

## Decision

Each decision that a reasonable person might reverse without knowing why gets one file here. It has four sections:

- **Status**: Proposed, Accepted, or Superseded by NNNN, with a date.
- **Context**: the problem, in a few sentences.
- **Decision**: what we do.
- **Consequences**: what it costs, and what a change must keep.

## Consequences

- A pull request that goes against an ADR either writes a new one that supersedes it, or it does not merge.
- `docs/enforcement.md` stays the log of what each batch did. The ADRs record why the shape is what it is.
