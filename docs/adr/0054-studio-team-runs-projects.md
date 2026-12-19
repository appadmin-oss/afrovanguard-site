# ADR 0054: Members of the Studio team run projects like members

- **Status:** Accepted
- **Date:** 2026-12

## Context

The owner reported that "the admin is not allowed to create projects". A Studio admin signs in with an organisation address, and that account is often a learner record, not a member record. Two rules then refused them everywhere:

- The Studio's "Add a project" refuses a project the person adding it would lead, and sends them to their portal. This is the own-record rule.
- The portal's Projects page was for members and volunteers only, so it refused them ("Projects are for Afrovanguard members and volunteers"). The Projects link was not in their menu, and the Studio could not name them as a lead.

## Decision

- `WorkProjects::allowed` also lets in anyone on the Studio team: an `admin_users` row with an organisation address, through `AdminRoles::roleForEmail`, which already ignores off-domain rows.
- The portal sets a `staff` flag, and `PortalNav` shows Projects for it.
- The Studio can now name a member of staff as a project's lead.
- Unchanged:
  - The Studio still refuses a project the person adding it would lead. They start it from their portal, which now lets them.
  - Nobody decides (publishes, returns or withdraws) a project they are on (`PublicProjects`).
  - The admin token on its own still cannot add a project: the record needs a named person.

## Consequences

- An admin can run and lead projects. Another member of staff publishes them.
- Removing someone from the Studio team also removes this access, unless they are a member or volunteer in their own right.
- `tests/workprojects.test.php` holds the rule.
