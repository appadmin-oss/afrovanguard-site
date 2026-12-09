# 0014 — One Influence Session for the circle, one session row per member

- **Status:** Accepted (2026-12). Phase 2 of `docs/circle-of-influence-PLAN.md`; Batch C2 in `docs/enforcement.md`; `tests/circlesessions.test.php`.

## Context

The framework asks each circle to meet weekly for 60 minutes, on a fixed agenda, and for every Vanguard to leave with a practical commitment. Phase 1 made each place in a circle a mentorship with the Lead (ADR 0013), so the Lead could log sessions per member in the mentor portal. For a circle of five that meant scheduling, inviting and marking the same meeting five times.

Attendance at sessions already drives consistency, relationship health and promotion. Commitments already have an owner, a due date, a confidential miss reason, and an escalation ladder that tells whoever answers for them on day 3.

## Decision

- **One `circle_sessions` row per meeting, plus one `mentor_sessions` row per active member** on that member's circle mentorship, linked by `mentor_sessions.circle_session_id`. Attendance is marked through `Mentorship::markAttendance()` on each member's row, so consistency, health and promotion count circle sessions unchanged.
- **Only the Lead** schedules, cancels and marks attendance. One Calendar invite (with a Meet link, when Google is connected) goes to the Lead and every member. A link that is not https is dropped. A Lead enters a local time; the browser sends its zone and the server stores UTC. Times are shown in Lagos time (WAT).
- **The agenda is the framework's seven items, 60 minutes**, shown to the Lead and put in the invite. Length defaults to `circles.session_minutes` (60).
- **The subject library** is seeded once from the seven tenets on the philosophy page: the tenet, its one-line meaning and its practice habit. Staff can retire a subject; a retired one is not re-seeded.
- **Commitments are ordinary commitments** with `source_kind = 'circle'` and the circle session as source. The member writes their own, or the Lead writes it for them (the member is told). One open commitment per member per session; writing again changes the wording, not the record. Due: the day before the circle's next scheduled session, else 7 days on. `Commitments::chairOf()` names the Lead, so the existing ladder chases it. `canManage()` lets the owner and the Lead close it, not a partner.
- **Partners see, they do not mark.** A member sees their partners' open circle commitments, title and due date only, never a miss reason. They can press "I checked in" (once in 12 hours). The owner sees who checked in.
- **One mid-week nudge per held session**, `circles.nudge_after_days` (3) after it, to each member whose partner has an open circle commitment nobody has checked in on. Sessions older than 14 days are not nudged.
- **The Lead sees what the session still owes:** a count of members who came and have no commitment.

## Consequences

- The mentor portal still lists each member's rows. A circle session appears there once per member, titled "Influence Session: <circle>".
- A member's session history on `/mentorship/` includes circle sessions, as it did for sessions the Lead logged by hand.
- Check-in notes are stored but shown to nobody yet. They are kept for the Quarterly Influence Report (Phase 5), which will say how often partners checked in.
- Territories on commitments, the Studio circle board and the Lead's ratings are later phases.
