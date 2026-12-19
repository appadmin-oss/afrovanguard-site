# 0016 — Territories tag records; the Influence Journal is private unless the member shares an entry

- **Status:** Accepted (2026-12). Phase 4 of `docs/circle-of-influence-PLAN.md`; Batch C4 in `docs/enforcement.md`; `tests/influencejournal.test.php`; runbook `docs/circles.md`.

## Context

The framework names ten territories a Vanguard's influence should reach (Self, Family, Friends, School, Workplace, Career, Business, Environment, Community, Africa) and asks members to keep a journal. Phase 6 of the plan promises "no forced disclosure": nothing in the journal is visible to the Lead unless the member chose that. The site already has a member journal, the Vanguard Diary (`lib/DiaryJournal.php`), but that is a publishing pipeline: its public and event entries go through moderation into the public site.

## Decision

- **Territories are a tag, not a score.** A member picks the territories that apply to them (`member_territories`). A commitment (`commitments.territory`) and a journal entry can each carry one. Once a member has picked some, only those may be used on their records; a member who has picked none may use any. Nothing is scored for a territory a member did not pick.
- **The member tags their own commitments; whoever answers for a commitment may too** (`Commitments::canManage`, so the Lead for a circle commitment). The Lead can set it while marking the roll.
- **A separate table, `influence_journal`, not the Diary.** Nothing in it is ever published. Three kinds, chosen per entry and changeable only by the author:
  - `private`: the author alone. Never returned to the Lead or to staff.
  - `lead`: the author and the Lead they had when they chose it (`lead_id`), and only while they are still in that Lead's circle. A new Lead does not inherit entries written for the old one; the member can re-share an entry, which names the new Lead.
  - `shareable`: as `lead`, and staff may use it as an impact story. Needs the member's consent for that entry (`consent_at`). Changing the kind withdraws consent and clears the record of it.
- **Only the author edits or deletes.** A delete is for good.
- **Staff see shareable stories only**, with the author's name, in Studio > Mentorship > Circles. Never private or Lead-only entries.
- `InfluenceJournal::summary()` counts commitments and entries per picked territory, for the Quarterly Influence Report (Phase 5).

## Consequences

- The Lead's view is narrower than a mentor's view of a mentee in the old one-to-one model, on purpose: the journal is the member's.
- An entry linked to a commitment shows the commitment's title to whoever can read the entry; the commitment itself is unchanged.
- Impact stories (Phase 8) can be built from `stories()` without touching anything private.
