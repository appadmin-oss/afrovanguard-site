# ADR 0074: Projects on the calendar

- **Status:** Accepted
- **Date:** 2026-12
- **Builds on:** ADR 0028 (projects members run), ADR 0042 (public project records), ADR 0073 (the calendar's structure).

## Context

The owner pointed out that the calendar should show upcoming projects such as LCASP 2027, not only events.

Projects (`work_projects`) already have a start and usually an end date. Until now, though, a project reached the public only through its public record. That record needs proof of work done (an event or a published report: ADR 0042). By that rule, an upcoming project can never be public.

## Decision

- **Members and volunteers** who may open the portal's projects (`WorkProjects::allowed`) see every project that is not archived and has a start date. The portal's project list already shows them these. On the calendar these are marked "members", with a dashed band, and they link to the portal.
- **Everyone else** sees a project in one of two cases:
  - its record is published; it then links to that record;
  - management staff have announced its dates. A new Studio action does this ("Show dates on calendar" / "Take off calendar", `project_calendar`). It links to the project's initiative page.

  An announcement shows only the title, initiative, dates and place. People, the summary and evidence stay private until the record is published.
- **The announcing action follows the staff-action rules:**
  - POST with CSRF;
  - management-only;
  - refused on a project the staff member is part of (unless they are the sole Super Admin, as for publishing);
  - audited (`project_calendar_show` / `project_calendar_hide`);
  - confirmed before it runs.

  A project needs a start date to be announced. An archived project leaves the calendar, and cannot be announced again.
- **On the page:**
  - A project with an end date is a steel-blue band across the weeks it runs, under the programme band. At most three project bands show per week; the rest are counted ("+2 more projects this week").
  - The month's projects are listed on a "Projects" line under the "Programme" line.
  - A project's first and last day appear in the agenda only, with its place, initiative and dates.
  - A project with no end date is marked on its first day only.
- **Storage:** migration 0037 adds `work_project_calendar` (`project_id`, `shown_by`, `shown_at`).

## Consequences

- LCASP 2027 appears once someone adds it as a project with its dates (Studio → Project records → Add project). Staff then use "Show dates on calendar".
- Announcing is not publishing. The record still needs its summary and an event or report before it can be published, and publishing makes the announcement redundant.
