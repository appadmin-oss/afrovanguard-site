# ADR 0069: The admin token adds, edits and publishes projects

- **Status:** Accepted
- **Date:** 2026-12
- **Amends:** ADR 0055, which required a named person (a signed-in account) for Studio project work.

## Context

ADR 0055 refused project writes from the Studio's admin-token sign-in, so each change sat under a person's name. In practice the organisation's admin works through the token. With the token, they could not add, correct or publish projects at all. Leadership asked that the admin be able to manage projects, whether or not a personal account is behind the sign-in.

## Decision

Any Studio admin can add, correct and publish projects, the token sign-in included:
- `project_add`;
- `project_staff_save`;
- `project_staff_event_save` and `project_staff_event_remove`;
- the publish decision.

The audit trail still says who: `admin/api.php` sets `WorkProjects::$actor` to `av_admin_actor()`, so token actions are logged as "superadmin (token)". A named person is still refused changes to a project they are on, unless they are the only Super Admin (ADR 0068).

Money and member records keep their named-person rule (`av_named_staff_required`). This ADR is about projects only.

## Consequences

A project added with the token has `created_by = 0`. The audit log, not that column, answers "who added it". `tests/workprojects.test.php` and `tests/projectreview.test.php` prove that the token adds and corrects projects, and that the audit log names it.
