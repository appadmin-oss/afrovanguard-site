# 0022 — LCASP lives at /lcasp/, in STS colours, with the team's internal terms left off

- **Status:** Accepted (2026-12). Batch P1 in `docs/enforcement.md`; `lcasp/index.php`; `tests/lcasp.test.php`.

## Context

The LCASP 2026 campaign page (`projects/sts/lcasp.html`) was retired in November 2026 and its addresses sent people to the STS page. The LCASP 2027 Framework replaces it. The old address was four levels deep and hard to say or share. The framework itself is written for management, so it mixes the programme with the team's own terms.

## Decision

- **A short address.** The page is `/lcasp/` (`lcasp/index.php`, a real directory like `/academy/dns/`). `/projects/sts/lcasp`, `/projects/sts/lcasp/` and `/projects/sts/lcasp.html` redirect there (`.htaccess` and `router.php`). The old HTML file stays as the record and is not served.
- **A reader's order.** The page runs: what LCASP is, a child's year, what children learn, the centres, the plan, take part, the money, accountability. It does not follow the framework's management order.
- **STS colours, this site's type.** Blue `#1b39e8`, navy `#001f5f` and red `#e8123c` from the STS site. Headings and text use the site's own Cormorant Garamond and Source Sans 3, as the DNS and NGV pages do. No STS font.
- **The DNS and NGV feel.** The hero is a navy poster with a facts panel. Small uppercase kickers sit over centred section heads. Content is in cards on alternating bands (navy, light, white), the divisions are numbered pillars, and a gradient band closes the page. Corners are tight, as on DNS, and cards have no coloured edges. Money and accountability share one block of four tabs. The project scorecard is not shown.
- **Interactive where it helps, complete without JS.** The page has a stepper for a child's year, a switch between one centre's targets and all ten, tabs for the money, a sponsorship picker that fills in the email, and accordions for the plan and the risks. The plan opens on the current stage and marks it "Now", worked out on the server. Without JavaScript every part is shown in full.
- **Left off the public page.** These stay internal:
  - the Project Lead's MOU pay and commission;
  - the month-by-month logistics ceilings and marketing start-up costs;
  - staffing and removal procedures;
  - the framework's working notes: recovered deadlines, arithmetic corrections and figures still to confirm.
  - A test fails if the pay terms appear on the page.

## Consequences

- Undoing the short address means changing the redirect, the sitemap, the STS programme list and the home card together. `tests/siteaudit.test.php` and `tests/lcasp.test.php` check all of them.
- Publishing the internal terms would be a deliberate change to this ADR, and to the test that guards it.
