# ADR 0049: Projects have a type (Solo, Collaborative, General) that decides who may be on them

- **Status:** Accepted
- **Date:** 2026-12

## Context

The owner asked for projects to be "of different types, Solo, Collaborative and General", and chose the meaning "who did it". They also asked that adding a project take evidence.

## Decision

- `work_projects.kind` holds the type (migration 0030):
  - **Solo:** one member, on their own.
  - **Collaborative:** a team and/or partners.
  - **General:** Afrovanguard's own work.
- When staff add a project, the type is required and enforced: Solo refuses a team or partners, and Collaborative needs at least one of them. In the portal, members choose a type at the start and add people later, so Collaborative is not enforced there.
- A project with no type (one older than this) is shown as Collaborative when more than one person or any partner is on it, otherwise Solo. Nothing is back-filled.
- Evidence added with a project follows the portal's rules and stays private until the lead chooses what is public (ADR 0042).

## Consequences

- Dropping the type check in `createFor` would let a "Solo" project list a team; `workprojects` tests fail if it does.
