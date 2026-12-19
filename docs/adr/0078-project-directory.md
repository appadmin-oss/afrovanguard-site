# ADR 0078: One directory for project records, and a page for work across Afrovanguard

- **Status:** Accepted
- **Date:** 2026-12
- **Builds on:** ADR 0042 (the public project record) and ADR 0075 (the seven are "expressions").

## Context

Published project records had no listing page of their own. `/projects/record/` returned 404. The menu's "Project records" link jumped to a section near the bottom of the expressions hub (`/projects/#the-work`), which loads with JavaScript and shows only the latest few. On each expression's page, its records came after the programmes, team and partners.

Projects that sit under no expression (`parent_id` 0, shown as "Across Afrovanguard") had nowhere to go: their breadcrumb pointed at `/projects/`. At the time of the review, every live record was in that group. Site search did not read records at all.

## Decision

- **`/projects/records/` is the directory.** It lists every published, unarchived project, 24 to a page, newest first or oldest first. It is served by `projects/records/index.php` through `projects/_records.php`.
  - Filters are expression (as chips), year, status and a text search. They are plain GET parameters, so the page works without JavaScript and any view can be linked to.
  - Each choice shows its count, computed with the other filters applied.
  - Unknown values are dropped, never trusted.
  - Filtered, searched, later and oldest-first views are `noindex, follow`. The bare page and the per-expression pages may be indexed.
- **`/projects/across/` is the page for work across Afrovanguard.** It uses the same template, without the expression chips. The `org` bucket's link (`PublicProjects::initiatives()['org']['href']`) points to it, and in links it is spelt `across`.
- **Each expression page shows its projects second,** right after the overview. The header link reads "See all N <abbr> projects" and goes to the directory, filtered to that expression.
- **A record page's breadcrumb** runs Home › Expressions › its expression › its title. The record ends with "More from <expression>": up to three others, plus a link to all of them.
- **One card markup,** `avpj_record_card()` in `lib/avpj.php`, is used on the expression pages, the directory and "More from". The directory uses a uniform grid (`.rc-list--grid`) so every page fills whole rows.
- **Navigation:**
  - The menu, drawer and footer link "Every project" (`/projects/records/`) and "Across Afrovanguard".
  - The hub's "Projects you can check" section links to the directory.
  - Both pages are in `sitemap.xml`.
- **Search:** `SiteSearch` reads published records through `PublicProjects::searchable()`, a single query without the counts a card needs.
- **Old addresses:**
  - `/projects/record/` (bare) goes to `/projects/records/`.
  - `/projects/org/` and `/projects/across-afrovanguard/` go to `/projects/across/`.
  - These redirects are in `router.php` (`av_project_alias`) and in `404.html` (built from `lib/errors.php`). Apache needs the same rules in `.htaccess`, which is never committed; see below.

## Consequences

- There is one place to look for "what has Afrovanguard done", and it works without JavaScript and can be bookmarked or shared with its filters.
- The directory reads every published row to count the filters. This is fine for hundreds of records. Past a few thousand, the counts should move into SQL `GROUP BY` queries.
- **For the deployer:** add these lines to the live `.htaccess`, beside the "project/…" block. The 404 page handles these addresses until then.

  ```
  RewriteRule ^projects/record/?$ /projects/records/ [R=301,L]
  RewriteRule ^projects/(org|across-afrovanguard)/?$ /projects/across/ [R=301,L]
  ```
- **Not done here:**
  - The portal edit form still cannot move a project to another expression.
  - Records still have no cover photo unless a photo is shown on them.
