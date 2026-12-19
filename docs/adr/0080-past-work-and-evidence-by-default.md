# 0080 — Past work from the Annual Report, and evidence on a published record by default

**Status:** Accepted (owner, 2026-12-19)

## Context

The live projects page held three records, typed in from the organisation's "2017 - 2025 Annual
Report" (Canva). The rest of the report's projects were not on the site. On published records no
photo showed: only a project's lead could put evidence on the public record, from the portal, and
projects added and published from the Studio often had nobody there to do it.

## Decision

1. **Past work is seeded, once (`lib/PastWork.php`, migration 0040).** One record per project per
   year, in the report's words and numbers. Dates and places come from public news reports
   (Alimosho Today) where they exist; otherwise the record is dated to its year (1 January to
   31 December), and the site shows the year alone (`PublicProjects::wholeYear`), never two
   invented days. The report's money figures are marked "Strictly Confidential" and are left out.
   Where the report disagrees with itself, the summary says so. On the owner's word, Damope
   Studios and Dogman Pet World partner every project from 2020 to 2023 (`YEAR_PARTNERS`).
   *Corrected (P75, migration 0042):* three of the 2022 summit's partners (Sterling Bank,
   Fundbox.ng, WeCare Foundation) came from a news search and were wrong; they are removed.
   The owner confirmed Afrostrength, AlimoshoToday and AlimoshoTv. Partners now come only from the
   organisation's own reports or the owner.
2. **New records wait for review.** The public record says it was checked by staff who are not on
   the project, so the seed puts new records in the queue; it does not publish them.
3. **Existing records are filled in, never overwritten.** A record already there (matched on its
   year and name, in any order) gets only what it lacks: a summary when it has none worth
   publishing (the new one goes after the old), an expression, dates, a place, an event, and
   partners not yet listed. It keeps its state. Running the seed twice changes nothing.
4. **Evidence shows by default (migration 0041).** Publishing a record puts its photos, documents
   and links on it. Evidence added to a published record shows too, and every record published
   before gets its evidence once. Evidence someone took off stays off (`work_evidence_hidden`).
   A photo in which a recognised child appears still needs a parent's or guardian's consent
   confirmed. Staff can show or hide evidence from the Studio (`ProjectReview::showEvidence`):
   never on their own project, and a photo only with consent confirmed.
5. **Default covers.** A record with no photo of its own uses its expression's cover art
   (`PublicProjects::art`).

## Consequences

- Photos already uploaded went public without anyone confirming consent for each one. Children
  are never tagged in photos, so a child in a photo is not detected. Staff should review the
  published photos in the Studio and take off any that show a child without a parent's consent.
- Undoing (4) means removing the `showByDefault` calls. The rows the default added carry
  `basis = 'default'` in `work_evidence_public`, so they can be found and taken down.
