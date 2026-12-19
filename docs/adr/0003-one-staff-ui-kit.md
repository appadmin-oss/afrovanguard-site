# 0003 — Staff pages share one UI kit on the `--afg-*` tokens

- **Status:** Accepted (2026-12-06). Audit 2026-12-05, finding 18.

## Context

Each staff page had its own table markup, its own "No results" line, its own `confirm()` text and its own one-line toast. Colours were copied hex values. A fix made on one page, such as a contrast or focus-ring repair, did not reach the others.

## Decision

- `partials/staff-ui.php` provides the shared pieces:
  - `StaffUi::table`, `filterBar`, `formRow` and `emptyState`;
  - one confirm `<dialog>` and one toast, from `StaffUi::foot()`, driven by `StaffUi.confirm()` and `StaffUi.toast()`.
- Its CSS (`assets/site/staff-ui.css`) uses only `--afg-*` tokens (`assets/site/tokens.css`). It has no colour of its own.
- New staff screens use the kit. Existing ones move onto it as they are touched. The NGV fines, book list, course list and reading review pages were first.
- Labels follow `docs/writing-guide.md`. The bare-verb sweep covers `academy/ngv/`, `admin/` and `mentorship/`.

## Consequences

- To change how every staff table or dialog looks, edit one file.
- The kit escapes by default. Raw HTML must be wrapped in `StaffUi::raw()`, which makes it visible in review.
- The Studio SPA (`admin/app.js`) builds its own DOM in JavaScript and is not on the kit yet. Its labels are swept, but not its markup.
