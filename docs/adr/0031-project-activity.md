# 0031 — Projects record their events, collaborations, timeline and documentation

- **Status:** Accepted (2026-12). Batch P16 in `docs/enforcement.md`; `lib/ProjectActivity.php`, migration 0021; `tests/projectactivity.test.php`. Extends ADR 0028.

## Context

The organisation asked that projects hold their events, collaborations, a timeline, reports and documentation. Reports and evidence (photos, documents, links) already existed (ADR 0028). What was missing was a record of what happened when, who outside Afrovanguard took part, and one place to see the project's history and papers.

## Decision

- **Events** are dated rows on the project: a title, a kind (meeting, outreach, workshop, launch, visit, fundraiser, other), a real date, an optional place, summary and attendance count.
- **Collaborations** are outside organisations, communities, companies, government bodies, schools or individuals, each with what they gave and an optional https link. A name is listed once per project, whatever its case.
- **Who may write.** Anyone involved in the project adds events and collaborations. Whoever added one, or a lead, changes or removes it; nobody else. An archived project takes nothing new. At most 200 events and 50 collaborations a project. Every write is audited on the project (`project_event_*`, `project_partner_*`).
- **The timeline is derived, not stored.** It is built when read from the start and completion dates, events, people joining, collaborations, evidence and published reports, newest first. Drafts never appear, so it can never leak something unpublished.
- **Documentation is derived too.** It is the documents and links in the evidence and the published reports. Documents are still added through Evidence, which checks the file's bytes. No second upload path exists.

## Consequences

- Nothing to back-fill: existing projects get a timeline at once from what they already hold.
- Collaborators are free text, not linked records. If a partner directory is built later, it can match these by name.
- Collaborator links open with `rel="noopener nofollow ugc"`.
