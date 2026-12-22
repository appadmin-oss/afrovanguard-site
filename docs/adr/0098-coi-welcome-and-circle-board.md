# 0098: COI welcome, the circle's principle, and the circle board

- **Status:** accepted, 2026-12-22
- **Owner:** the COI programme lead

## Context

The "10 Compelling Reasons to Join Afrovanguard COI" were written as a flyer. New circle members never saw them. Some of the reasons were not backed by anything the site did. A circle could rally support, share opportunities and pass on lessons only inside its weekly session.

## Decision

1. **One source.** `lib/CoiCharter.php` holds the content, restructured into three themes:
   - **Grow:** accountability, vision, character.
   - **Belong:** relationships, collective intelligence, resilience.
   - **Multiply:** opportunities, mentorship, compounded influence, legacy.

   Every reason carries a line saying *how the circle makes it real* and a link to the feature that does. A test checks every link resolves.
2. **The welcome** (`portal/_coi-welcome.php`) has three short pages:
   - why a circle;
   - alone or within a circle;
   - the principle: what it is earned through, and the commitment.

   It opens by itself for a member who has joined or asked to join a circle and has not committed. It opens after the year-end letter, and at most once a day after "Later". "Why your circle exists" on the COI page and `#coi-welcome` reopen it.
3. **Committing is a first step.** `CoiOnboarding::STEPS` gains `charter` after `profile`. It is done when `coi_charter_accepts` holds the member's commitment to the current `VERSION`. Raising `VERSION` asks everyone again.
4. **The circle board** (`lib/CircleBoard.php`) is how three of the reasons become possible between sessions:
   - ask for support (Communal resilience);
   - share an opportunity (Opportunity multiplication);
   - share a lesson (Collective intelligence).

   Its rules:
   - Only the circle's active members and its Lead see or use it, checked on every call. A member who leaves loses it at once. Someone still asking to join does not have it yet.
   - Members answer with one tap, never on their own post, and the author is emailed once.
   - The author or the Lead takes a post down.
5. **Staff have no screen for the board.** This is the Confidentiality commitment. Concerns still go to the safeguarding desk through "Raise a concern", which the board links to.
6. The public `/coi/start/` page shows the same content from the same class and counts its steps rather than saying "five". The acceptance and placement emails point to the welcome.

## Consequences

- Anyone who undoes the board must also change the three reasons that link to it. The test fails until they do.
- Moderation depends on the Lead and the author. If a circle needs staff to see its board, that is a new decision, made with the members' knowledge, not a quiet admin screen.
- Member writes (commit, post, answer, take down) go through `av_require_write`: same-origin, CSRF and a rate limit. Who acts is always the session's user. No staff action was added, so Approvals and AdminAudit do not apply.
