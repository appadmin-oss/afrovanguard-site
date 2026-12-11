# 0022 — LCASP lives at /lcasp/, in STS colours, with the team's internal terms left off

- **Status:** Accepted (2026-12). Batch P1 in `docs/enforcement.md`; `lcasp/index.php`; `tests/lcasp.test.php`.

## Context

The LCASP 2026 campaign page (`projects/sts/lcasp.html`) was retired in November 2026 and its addresses sent people to the STS page. The LCASP 2027 Framework replaces it. The old address was four levels deep and hard to say or share. The framework itself is written for management, so it mixes the programme with the team's own terms.

## Decision

- **A short address.** The page is `/lcasp/` (`lcasp/index.php`, a real directory like `/academy/dns/`). `/projects/sts/lcasp`, `/projects/sts/lcasp/` and `/projects/sts/lcasp.html` redirect there (`.htaccess` and `router.php`). The old HTML file stays as the record and is not served.
- **A reader's order.** The page runs: what LCASP is, a child's year, what children learn, the centres, the plan, take part, the money, accountability. It does not follow the framework's management order.
- **An Afrovanguard page in STS colours, not a copy of the STS site.** The structure and type are Afrovanguard's own. That means the Home page's centred section heads, pillar cards with a photo and a "Division | 01" line, and a dark closing band, set in Cormorant Garamond and Source Sans 3. STS is in the colours only: blue for accents, navy, and red for the main action. The wording is the page's own. The hero is the one the owner approved (2026-12-11). Phones have their own layout: left-aligned text, full-width buttons, number tiles, and swipeable rails for the divisions and values. The photos are the programme's own, from the STS repository (`lcasp/img/`).
- **Playful, complete without JS.** A dot funnel shows a child's year: 100 dots, one per 30 children, lit for each stage. A gift slider shows what an amount pays for, worked out from the working budget (School Storm ₦3m for 3,000 children, Summer ₦3m for 1,500, Boot Camp ₦2.5m for 300). The seven values are cards that turn over to the ethos's own definitions. A hero chip counts the days to School Storm. Visitors choose how they want to help. There is a one-centre or network switch, a sponsorship picker that fills in the email, and money tabs. The plan opens on the current stage, marked "Now". Without JavaScript every part is shown in full.
- **Left off the public page.** These stay internal:
  - the Project Lead's MOU pay and commission;
  - the month-by-month logistics ceilings and marketing start-up costs;
  - staffing and removal procedures;
  - the framework's working notes: recovered deadlines, arithmetic corrections and figures still to confirm.
  - A test fails if the pay terms appear on the page.

## Consequences

- Undoing the short address means changing the redirect, the sitemap, the STS programme list and the home card together. `tests/siteaudit.test.php` and `tests/lcasp.test.php` check all of them.
- Publishing the internal terms would be a deliberate change to this ADR, and to the test that guards it.
