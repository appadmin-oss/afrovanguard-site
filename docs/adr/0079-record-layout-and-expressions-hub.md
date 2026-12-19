# ADR 0079: A project record laid out like an expression's page; the hub at /expressions/

- **Status:** Accepted
- **Date:** 2026-12
- **Builds on:** ADR 0042 (the public project record), ADR 0075 (the seven are "expressions") and ADR 0078 (the project directory).

## Context

The owner said a project record's "structure looks different from other pages" and asked for better structure, responsiveness, flow and psychology.

The record page had its own structure:
- a light house hero with the facts on the right and a "Read the record" button;
- a floating numbers card;
- a two-column body with a dark facts card in the sidebar.

An expression's page (`projects/_detail.php`) has a different one:
- a full-width dark hero;
- a sticky "On this page" bar;
- an overview with the facts beside it;
- then full-width sections.

People move between the two pages all the time, and the change of layout made them feel like two different sites.

The owner also asked that the expressions link be `/expressions`. ADR 0075 had kept the hub at `/projects/`.

## Decision

- **The record uses the expression page's structure and styles** (`avpj.css`, `body.avpj.avpj-d`, scoped by `.pr-x` in `records.css`). The page runs in this order:
  1. **Hero.** Status pill, project type, title, then one line with the expression, dates and place.
  2. **The review, in the hero.** "Checked by staff who are not on the project · published …". This is the record's main claim to trust, so it comes first, not at the bottom.
  3. **"On this page" bar.** It marks the section being read (`records.js`) and fades at the edge on a phone to show it scrolls.
  4. **Overview.** The summary and the numbers, with the facts beside them.
  5. **Events, reports, photographs, partners and team, timeline.** The events sit side by side.
  6. **How the record is kept.**
  7. **More from the expression.**
  8. **"Be part of the next one."** A link to the expression and a link to give, as the next step.
- **Without a cover photo, the hero is short** and textured, not a tall empty dark block.
- **Nothing is said twice:**
  - Type and status are in the hero, not in the facts.
  - A head count with nobody named, no partner and no document is not a section of its own; the numbers already show it.
- **Phone:**
  - The hero buttons fill the width.
  - The three numbers stay on one row.
  - The sections and the hero start on the same line at every width.
- **The hub is `/expressions/`** (`expressions/index.html`; canonical, sitemap, menu, footer, search and breadcrumbs). `/projects/` and `/project` forward there with a 301, through `.htaccess`, `router.php` and `404.html`. `projects/index.html` remains only as a forwarding page.
  - The expressions' own pages stay at `/projects/<name>/`.
  - The project records stay at `/projects/records/` and `/projects/record/<id>-<slug>/`.
- **`.htaccess` is in git** (force-added, and it holds no secrets). It now carries the redirects for ADR 0078 and this ADR, and the "project/…" and long-name redirects from P69, all above the real-file guard.

## Consequences

- An expression's page and its records read as one family, and someone who has seen one knows where things are on the other.
- Links to `/projects/` that others have shared keep working.
- **To undo the move:** reverse the redirect lines, the stub, and the `/expressions/` links (`grep -rn '"/expressions/'`).
