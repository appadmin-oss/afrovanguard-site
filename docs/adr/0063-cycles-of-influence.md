# ADR 0063: Cycles of Influence — development communities formed from goals

- **Status:** Accepted; its "separate from COI" decision is superseded by [ADR 0065](0065-cycles-inside-coi.md)
- **Date:** 2026-12
- **Context document:** the 2027 framework (section 6)

## Context

The framework describes Cycles of Influence: small communities of members growing in the same area, such as Technology & Innovation or Creative Arts, each with a coordinator, regular meetings and an outcome. The COI circles already on the site are a different thing: they are the organisation's leadership and accountability circles. Building Cycles as a separate, lighter system keeps both clear.

## Decision

- **`lib/Cycles.php`**:
  - A cycle has an area of growth, a purpose, objectives, a meeting time and a coordinator. It holds at most 25 members.
  - Its status moves from forming, to active (at its first recorded meeting), to closed.
  - Staff form a cycle, but never make themselves its coordinator.
- **Formed from goals, without exposing them.**
  - Staff see only how many members have goals in each area, and a suggestion when an area reaches 5.
  - *Invite by goals* sends the invitation straight to the members whose goals match. Staff get back a count, never names.
  - Joining is the member's choice. They may also decline or leave. The coordinator stays.
- **Activities.**
  - Only the coordinator or staff record meetings, workshops and projects.
  - Members are told.
  - Closing needs an outcome of at least 10 characters. Any invitations still open lapse, and the cycle is kept.
- **Screens.**
  - Studio → People → *Cycles* (`$managementOnly`, audited).
  - Portal → *My cycles* (own memberships, open cycles, past cycles).
- **Daily Alignment** follows a member's cycle area when they have not chosen a focus (ADR 0062).

## Consequences

- Tests: `cycles` (53). All mutations were caught.
