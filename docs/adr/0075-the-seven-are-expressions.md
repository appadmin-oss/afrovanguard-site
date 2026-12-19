# ADR 0075: The seven are "Expressions"

- **Status:** Accepted
- **Date:** 2026-12
- **Builds on:** ADR 0028 (projects members run), ADR 0042 (public project records), ADR 0074 (projects on the calendar).

## Context

The site used "project" for two different things:

- the seven areas of Afrovanguard's work: Street-To-Stardom, Techome, MediaPro, Kingdom Advancement Project, Africa GATES, Business Executive Club and Career Hub;
- the work members run inside them (`work_projects`), such as LCASP 2027. These have dates, teams and public records.

Some pages also called the seven "initiatives". Once projects reached the calendar (ADR 0074), "Projects" in the menu and "Projects" on the calendar meant different things. On 2026-12-18 the owner decided that the seven are now called **expressions**.

## Decision

- **Expression** is the name for the seven, in every place a visitor, member or staff member reads it:
  - the menus (static chrome and PHP nav) and the footer;
  - `/projects/` and each expression's own page;
  - the home and about pages, the partners page, the partnership form and the gallery;
  - Chioma, site search and the facts behind `/llms.txt`;
  - the portal project form, the volunteer screens and the Studio.

  "Initiative" is replaced by "expression" where it meant the seven.
- **Project** keeps its meaning: work members run, with dates and a record. The menu now has both "All expressions" and "Project records".
- **Programme** is what the office adds for volunteers beyond the seven. Volunteer screens say "expression or programme".
- **Proper names keep their words.** "Kingdom Advancement Project" and "Lagos Community Schools Advancement Project" (LCASP) do not change.
- **URLs do not change.** The seven stay at `/projects/<slug>/`. Moving them would break links and bookmarks people already hold, and it would need redirects in the live server's `.htaccess`, which is never committed.
- **Code names do not change.** `PublicProjects::initiatives()`, `vol_projects`, the `initiative` columns and the `?initiative=` query keep their names. Renaming them would touch stored data for no gain to anyone reading the site.
- `tests/expressions.test.php` holds the new wording in place, so the old word cannot creep back into the menus or the main pages.

## Consequences

- Text that management edited in the live CMS (`data-cms`) keeps its stored wording until someone edits it there. This text is on the home, about and donate pages, among others.
- New copy follows `docs/writing-guide.md`: the seven are "expressions"; the work under them is "projects".
