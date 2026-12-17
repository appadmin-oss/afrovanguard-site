# ADR 0042: A public project record, under initiatives, and one photo gallery

- **Status:** Accepted
- **Date:** 2026-12

## Context

Projects lived only in the portal and on members' profiles. The public projects page listed the seven initiatives (STS, Africa GATES and the others), but not the work done under them. Brands and organisations that want to partner had nothing to check. Photographs were scattered across pages, with no single place to see them.

## Decision

- **Initiatives hold the work.** `/projects/` now reads "Seven initiatives". Each project sits under one (or "Across Afrovanguard"). The initiative pages list their published projects, and `/projects/` shows the ledger and the latest records, all from `projects/feed.php`.
- **A project becomes public only by asking and review.** A lead asks (`publish_ask` in the portal). The project must be ready: under an initiative, a real summary, and an event or a published report. Management staff decide in Studio > Oversight > Project records (publish, send back, withdraw). Sending back and withdrawing need a reason. Staff never decide a project they are part of (checked in `admin/api.php` before `decide`, and in `PublicProjects::decide`). Every step is audited.
- **What a record shows.** Summary, events, published reports, the documents and photos a lead chose to show, partners (https links only), the team and the timeline. People are named only when they are adults with a public People page; everyone else is counted. A child is never named. No email ever appears. A photo needs the lead's word on consent, and a photo with a recognised child stays off, consent or not.
- **The record shows its own keeping.** The record says when it opened, that it was published after review, and how many changes are in its audit trail. It also has a "Save as PDF" button and JSON-LD `Project`. Published records join the sitemap.
- **For partners.** `/projects/partners/` puts the ledger, the initiatives with contacts, the completed projects with reports, who has worked with us, and how work is documented on one printable page.
- **One gallery.** `/gallery/` is an album shelf that opens as a book (a page-turn on wide screens, a slide on phones; no motion when reduced motion is asked for). It takes every photo: staff albums (Studio > Content > Gallery) and the photos of published project records. A photo needs alt text (5 to 300 characters) and an address that is a site path or https to a JPEG, PNG or WebP. Never SVG, http, `//host` or `javascript:`. An album holds at most 120 photos.
- **Motion that can stop.** The homepage wall and the gallery move once on entry, then stop. Nothing loops without a pause control (WCAG 2.2.2).

## Consequences

- Migration 0027 adds `work_project_public`, `work_evidence_public`, `gallery_albums` and `gallery_photos`. It runs from `ensure()`.
- A published record is public. Withdrawing takes it down, but copies others made remain. That is why it needs a reason, and why only management decides.
- Undoing the record means dropping the portal ask, the Studio queue and `projects/record.php`. Projects stay in the portal and on profiles as before. The gallery stands on its own.

## Addendum (2026-12): children take part with consent

The owner's rule: every child who takes part does so with a parent's or guardian's consent. So the record no longer hides them:

- **Names.** A child with a public People page is named on a record, as that page already names them. Everyone without a public page is still only counted.
- **Photos.** A photo with a recognised child can be shown once the lead confirms two things: everyone recognisable agreed, and the child's parent or guardian agreed (`guardian` in `showEvidence`). The audit trail records the guardian's consent.
- **Unchanged.** Face recognition stays off for under-18s, because that is biometric data and a separate decision.

Undoing this means restoring the `minorFor` skip in `PublicProjects::people` and the hard refusal in `showEvidence`.

## Amendment (2026-12-17, P45): staff publish any ready project

Projects added in the Studio, and projects whose lead never asked to publish, had no publication row, so the Studio's list never showed them and nobody could publish them. The readiness check also refused "Across Afrovanguard" (no parent initiative), even though the form offered it and the projects page has a section for it. Now:

- The Studio's Project records screen has tabs with counts: Not public yet, Waiting for review, Published, Sent back and Withdrawn. "Not public yet" lists every project that isn't archived and has no publication row.
- A member of staff may publish a ready project from any tab except Published, whether or not its lead asked. The rules are unchanged: never a project you are on, the readiness check, the audit trail, and the lead is told.
- Readiness is a checklist (`PublicProjects::checklist()`) shown on each card: not archived, a summary of `SUMMARY_MIN`+ characters, and an event or a published report. Having no initiative ("Across Afrovanguard") counts as a home of its own.
- The add form ticks off the same checklist as it fills. Once both items are met, it offers "Publish on the projects page when added". That runs the same `decide()` call. If publishing fails, the project is still added and the reason is shown.
- Evidence stays private until the lead chooses what the public sees, as before.
