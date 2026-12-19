# 0034 — Taking a break at 90 quiet days, and coming back

- **Status:** Accepted (2026-12). Batch P18 in `docs/enforcement.md`; `lib/MemberBreak.php`, migration 0022, `portal/break.php`; `tests/memberbreak.test.php`.

## Context

The organisation asked for a re-engagement message before the 3-month inactivity cutoff. It answered "what happens at the cutoff" with its Member Engagement Framework, under "Taking a break or returning": pause invitations, keep the member's participation history, and let them choose a manageable step when they are ready to return. Members should also be able to pause themselves from their profile. Message pauses already existed (Engage `paused_until`). Participation could not be paused.

## Decision

- **Day 75** with no activity, where activity is the engagement levels' `last_active`: one re-engagement message, in the portal and by email. It offers one small step and names the date the break would start. It is sent once per quiet spell.
- **Day 90:** an automatic break starts. Nothing is deleted. The member is told what it means and how to come back.
- **By themselves:** a member can take a break from today, open-ended or until a date at most six months ahead, and end it whenever they like. No breaks start in the past. The Membership card offers the steps back: today's affirmation, a COI check-in, a project, a volunteer assignment.
- **What a break changes:** the management-meeting roster does not expect them at meetings held during it, so the quarter's CPI does not count those meetings against them. Tasks given to them stay theirs, which stops a break being used to drop work.
- **Ending:** an automatic break ends on their next activity. A break they chose ends on its date or when they say they are back. Every start and end is audited.
- The daily step runs once a day from the cron, after 11:00.

## Consequences

- The day counts are constants (`WARN_DAYS`, `CUTOFF_DAYS`, `MAX_DAYS`). Change them here, by a new ADR.
- The engagement levels (New … Resting) still decide how often messages go. A break does not stop the daily affirmation; message pauses stay under "Messages from Afrovanguard".
