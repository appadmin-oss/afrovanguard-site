# ADR 0154: A dashboard for the Circles of Influence

- **Status:** accepted, 2026-12-30.

## Context

The COI page in the Studio opened on the pairings list. It had five counts at the top and a board of circles, but no view of how the circles were doing over time: whether sessions are being held, who attends, whether commitments are kept, what members say of their Leads, and what needs a person now.

## Decision

The COI page opens on an **Overview** tab (`lib/CoiDashboard.php`, actions `coi_dashboard` and `coi_dashboard_export`, both management-only like the board and health).

- **Figures** for the chosen period (7, 30, 90, 180 or 365 days), each against the same length of time before it where that means something:
  - open circles;
  - members in circles;
  - share of members placed;
  - sessions held;
  - attendance;
  - commitments kept;
  - Influence Reports finalised;
  - the share of "Yes" members give their Leads.
- **Twelve weeks** of sessions held (bars) and attendance (a line) as two charts with their own scales, never one chart with two, and a table view of the same numbers.
- **Needs attention**, most urgent first: "not yet safe" answers, then sessions planned but not marked held, then the board's flags, members waiting, move requests, comments to moderate and overdue commitments.
- **Circles** and **Leads** tables, sortable, with search, and the circles as a CSV. The download is written to the audit trail first, and cells that a spreadsheet would read as formulas are defused.
- Privacy as for the Lead's own view: a Lead's rating shows only from `LeadFeedback::MIN_MEMBERS` answers, and "not yet safe" is counted, never who said it.

## Consequences

- One read costs a few grouped queries per section and one per week for the trend, plus the board's per-circle queries. That is fine for tens of circles; at hundreds the board's queries are the first to batch.
- The figures depend on Leads marking sessions held and attendance. A session left unmarked shows as "planned but not marked held" rather than disappearing.
