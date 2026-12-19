# ADR 0082 — Partner logos on project records

- **Status:** Accepted
- **Date:** 2026-12-19

## Context

Project records list partners as plain names. The owner asked that each partner can show its logo or a photo, and that we find the logos we can.

## Decision

- **One logo per partner name, not per project.** `partner_logos` (migration 0044) is keyed by the partner's name, folded to lower case. A partner that worked on six projects is set once.
- **Bundled logos.** Logos found in public sources ship in `assets/img/partners/` and are listed in `PartnerLogos::BUNDLED`: AlimoshoTv, Enterprise Development Centre, Mastercard and the Lagos State Ministry of Education (District 1). A logo staff set wins over a bundled one.
- **Staff set them in the Studio.** Projects → Review → Partners has "Add logo", "Change logo" and "Remove logo". The file goes through the existing upload path, then `partner_logo_set` in `admin/api.php`.
- **Guards on `partner_logo_set`:**
  - CSRF and the management capability.
  - `not_found` when no project lists that partner.
  - `own_record` when the member of staff is on a project with that partner.
  - `invalid` unless the URL is an image under `/uploads/`, `/assets/img/` or our Cloudinary account.
  - Every change is logged with `AdminAudit::log`.
- **Display.** The record shows the logo in the partner tile, and falls back to the initials.

## Not found

Damope Studios, Dogman Pet World, Damns Consulting, AlimoshoToday and Afrostrength had no usable public logo. Staff can upload them from the partners.

## Consequences

- Mastercard's mark has brand-use rules. It is shown only as a partner credit, unchanged.
- Undoing this means dropping the table and the bundled files; records fall back to initials.
