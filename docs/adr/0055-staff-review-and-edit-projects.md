# ADR 0055: Staff review and correct projects in the Studio; profiles show published projects only

- **Status:** Accepted
- **Date:** 2026-12

## Context

The owner reported three problems.

- "I cannot review or update the project as an admin. I can only publish."
  - Each card in Project records offered Publish, with Send back and Withdraw in their states.
  - The project behind the card (its people, events, evidence and reports) could not be seen.
  - Nothing on it could be fixed. A record held back by "an event or a published report" waited on its lead.
- "Projects that are not approved display on the live site."
  - Every public listing (`PublicProjects::cards`, the record, the partners page, the gallery and the sitemap) already read published records only.
  - A person's public profile did not. `PersonRecord` listed every project they were tagged in ("Led …", "Took part in …"), approved or not. The same list fed the impact page and the profile assistant.
- "Projects are only published when the face of the person is in all image evidence."
  - The publish checklist has no face rule.
  - The evidence-photo reader ran once over the whole photo, so it missed small and distant faces in group photos. Its result read like a failure ("No faces found in that photo").

## Decision

- **Review and edit (`lib/ProjectReview.php`).** Every record has "Review and edit", which opens the whole project under its card.
  - Staff can correct its details: title, type, initiative, summary, dates, place, and under way or completed.
  - They can add, correct and remove events.
  - The rules:
    - It needs a named person, not the admin token alone.
    - Staff never edit a project they are on: they see it read-only ("View project") and change it from their portal.
    - It is admin and above (the management list); an auditor can look but not change anything.
    - Every change is audited under the staff member's address, with the diff.
  - Publishing stays `PublicProjects::decide`. An edit never publishes, archives or unpublishes.
- **Profiles show published projects only.** `WorkProjects::involvedFor($pdo, $uid, true)` is what `PersonRecord` reads, and each project links to its public record.
  - Staff-only uses (the People desk, reference letters) keep the full list.
- **A smarter face reader, and plain words.**
  - A large photo is read whole, then in overlapping tiles (2×2, or 3×3 from 2,400px). A small photo is read enlarged.
  - The same face found twice is kept once.
  - A face under 28px is too small to identify: it is counted, not suggested.
  - Everything still runs in the browser, and only boxes and descriptors are sent.
  - The messages say that a photo needs no faces to count as evidence or to be published, including when the reader fails.

## Consequences

- Staff can finish and correct a record themselves. The lead still owns the project's people and evidence.
- A test group photo with 32 faces: the reader now finds 18, where it found 6. It takes longer (about 30s instead of 12s on the test machine), and the reader shows a progress message.
- `tests/projectreview.test.php` holds all three.
