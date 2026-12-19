# 0081 — Impact reports read online, one edition a year

**Status:** Accepted (owner, 2026-12-19)

## Context

The owner asked for the rest of Afrovanguard's impact reports on the site, "professionally
structured, modern, attractive, clean", and for 2024, 2025 "and so on". The reports exist as Canva
designs: the 2017–2025 Annual Report, the Street-To-Stardom Report 2024, the 2025 Afrovanguard
Impact Report and the Street-To-Stardom 2025 Donor Impact Report. As PDFs they run to tens of
megabytes, mix public results with income and spending, staff lists and names of children, and
cannot link to the project records the site now holds (ADR 0080).

## Decision

1. **The reports are web pages, not PDFs.** `/reports/impact/` is the whole period;
   `/reports/impact/YYYY/` is one year (`reports/impact/index.php`, a rule in `router.php` and
   `.htaccess`). A year with no edition is a 404 with `noindex`.
2. **One source for the numbers.** `lib/ImpactReports.php` reads its projects from
   `PastWork::ROWS`, so a figure is typed once. It adds each year's theme and story, and, for 2024
   and 2025, a chapter per expression from that year's own report (`CHAPTERS`, with the figures
   each chapter counts) and the organisations those reports name (`PARTNERS`).
3. **Reach is only what a report recorded.** A year's total is shown only where a report gives
   one (2025: the 2025 report's 12,520). For 2022 and 2024 the page shows the projects' own
   counts, says that no total was recorded, and leaves them out of the overview's total.
4. **Left out:** income, expenses and cost of execution; staff, volunteers and board lists;
   names of children and scholarship holders. `ImpactReports::problems()` fails a chapter that
   mentions money, and the tests fail on any problem. The full reports stay available to
   partners and funders on request.
5. **A published project links to its record** from its year, so a reader can go from the
   number to the evidence.
6. **`/reports/` lists each year** as a web edition: `Reports::ROWS` takes `web` as a third kind
   of link beside `doc` and `url`; it must be `/reports/impact/` or a year `ImpactReports` has.

## Consequences

- Adding a year: its projects go into `PastWork::ROWS` (a new migration seeds them), its theme,
  story and reach into `ImpactReports::YEARS`, and a `Reports::ROWS` entry with `web`.
- The Canva PDFs are not published. If the owner wants them downloadable too, export them with
  the money pages removed and add them as `doc` rows (docs/REPORTS.md).
- Undoing this means removing the `web` rows; the PastWork records stay.
