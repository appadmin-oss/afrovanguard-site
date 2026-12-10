# Circle of Influence: build plan

The framework (December 2026) asks for every member to sit in a Circle of six: one Circle Lead and five Vanguards. Inside the circle the Lead mentors each member, and the members hold each other to account as partners. This plan builds it on what the site already has, in phases, circles first.

Status: Phase 1 built (ADR [0013](adr/0013-circles-on-mentorships.md); Batch C1 in `enforcement.md`; `tests/circles.test.php`). Phase 2 built (ADR [0014](adr/0014-influence-sessions.md); Batch C2; `tests/circlesessions.test.php`). Phase 3 built (ADR [0015](adr/0015-running-circles-from-the-studio.md); Batch C3; `tests/circleboard.test.php`; runbook [`circles.md`](circles.md)). Phase 4 built (ADR [0016](adr/0016-territories-and-influence-journal.md); Batch C4; `tests/influencejournal.test.php`). The rest is proposed.

## The rule that shapes everything

**A place in a circle is a mentorship.** When a Vanguard joins a circle, the site keeps an active `mentorships` row between the Lead and the Vanguard, marked with the circle's id. So everything that already reads mentorships counts circles with no change:

- `Levels::recommend()` and the promotion queue (`lib/Promotion.php`): active mentees, multiplication, depth;
- `Accountability`: weekly reminders, the escalation ladder, green/amber/red health;
- `Mentorship::consistency()` and `memberConsistency()`: meeting attendance;
- `MemberEvaluation`: the member drawer in the Studio;
- the mentor portal (`/mentorship/mentor/`): roster, sessions, check-ins.

A second, parallel system would drift from these within months. This way the circle is a group of mentorships plus what only a group has: a name, a seat limit, partners, and (Phase 2) one shared weekly session.

Existing one-to-one mentorships keep working. Members simply find circles, not individual mentors, from now on.

## Phase 1: circles and accountability partners (built)

- **Circles.** A Lead opens a circle with a name, a focus, a meeting time and the level it is for. Tables `circles` and `circle_members` (migration 0006).
- **Who can lead.** An approved mentor whose level is at least `circles.lead_level_gap` (default 1) above the circle's level. The level is the existing ladder (O, A–G) until leadership approves the framework's seven names.
- **Seats.** `circles.size` (default 5) members, not counting the Lead.
- **Find a circle** replaces Find a mentor on `/mentorship/`. It lists open circles in the member's pool (org or external) at the member's own level, with seats left.
- **Joining.** A member asks to join, with a note. The Lead accepts or declines. On accept the mentorship row is made. A member sits in one circle at a time (`circles.one_circle_per_member`, default on).
- **Leaving.** A member can leave, and the Lead can remove a member with a reason. Either ends the mentorship row. The Lead is told when a member leaves; a removed member sees the reason and is told they can appeal through the safeguarding desk.
- **Accountability partners.** Members are paired in the order they joined: 1 with 2, 3 with 4, and the fifth makes a three with the last pair. Pairs are re-made when someone joins or leaves. The Lead can set groups of two or three by hand; those are kept while two of their people remain. No one is left without a partner while the circle has two members. Each member sees their partner on `/mentorship/`.
- **Closing.** A Lead can close a circle. Every member's mentorship row ends, and members are told and can find another circle.

## Phase 2: the weekly Influence Session (built)

- **One session for the circle.** The Lead schedules it once on `/mentorship/` (date, length, subject, an optional ethical dilemma case, an optional Meet link). It makes one `mentor_sessions` row per member, so attendance, health and promotion keep working, and sends one Calendar invite to everyone when Google is connected. Table `circle_sessions` (migration 0007).
- **The 60-minute agenda** from the framework is shown to the Lead and put in the invite: thanksgiving and victories (5), accountability reports (15), the subject of the week (15), an ethical dilemma case (10), opportunity exchange (5), commitments (7), affirmations and closing (3).
- **Roll call and commitments in one form.** After the session starts, the Lead marks each member There or Not there and writes each member's commitment. A member can write their own instead. Commitments are ordinary `Commitments` (source `circle`), owned by the member, due the day before the next session. The Lead sees how many members came and still have no commitment.
- **Partners.** Each member sees their partner's open commitment (title and date only) and can press "I checked in". They cannot mark it done. One reminder goes mid-week (`circles.nudge_after_days`, 3) where nobody has checked in.
- **The subject library** (`circle_subjects`) is seeded from the seven tenets on the philosophy page.

## Phase 3: running circles from the Studio (built)

- Studio > Mentorship > Circles (management roles): every open circle with Lead, level, seats, members, sessions held, last session and attendance over 8 weeks, flagged circles first.
- Unplaced members: verified members with no circle, oldest account first, each with the circles at their level that have a seat. Staff place them in one.
- Staff move a member with a reason (kept, never sent to the old Lead). A member can ask to move from `/mentorship/` without saying why to their Lead; the request goes to staff, who move them or close it with a note.
- Flags: a Lead who is not themselves in a circle (except at the top of the ladder); no session in 21 days; under 3 members 30 days after opening.
- Built as ADR 0015 records. Runbook: `docs/circles.md`.

## Phase 4: territories and the Influence Journal (built)

- The ten territories (Self, Family, Friends, School, Workplace, Career, Business, Environment, Community, Africa) as a tag on commitments and journal entries. A member picks the territories that apply to them; no score for the others. The member tags their commitments on `/mentorship/`; the Lead can set it while marking the roll.
- The Influence Journal at `/mentorship/journal/`, with three kinds of entry chosen when writing: private (only the member), for my Lead (the member and the Lead they had then, while still in that circle), shareable (also usable as an impact story, with consent per story; changing the kind withdraws it). Staff see shareable stories only, in Studio > Mentorship > Circles.
- Built as ADR 0016 records. It is kept apart from the Vanguard Diary, which publishes to the public site.

## Phase 5: the Quarterly Influence Report

- One report per member per programme session, using the dates CACENTRE sends (`ProgrammeSessions`), not fixed quarters.
- Built from records: sessions attended, commitments kept, partner check-ins, territories worked on, journal entries the member shared, training finished, and the Lead's written assessment and recommendation.
- No Influence Index and no percentage per value until leadership approves a method. Each value shows evidence, not a score.
- The member gets it by email and in the portal, and has 14 days to correct facts before it is final. A correction goes to the Lead and to staff.

**Built (2026-12).** At `/mentorship/report/`, written together: the member writes a reflection and evidence per value, the Lead the assessment, evidence and recommendation, and each accountability partner a short note. Member and Lead talk in one thread on the report. The Lead starts reports from `/mentorship/`; the daily cron opens them after a session ends and makes them final when review ends with no open correction. Built as ADR 0017 records.

## Phase 6: safeguards

- Each member rates their Lead once a session, confidentially. Results are shown to the Lead only as totals from 3 or more members, never by name.
- Grievances go to the existing safeguarding desk or appeals, not to the Lead.
- No forced disclosure: nothing in the journal is visible to the Lead unless the member chose that.

**Built (2026-12).** On `/mentorship/`, members answer six statements about their Lead (Yes, Mostly, Not yet) once a programme session, with an optional comment staff check first. The Lead sees totals only after the window closes, from 3 or more. A "Something wrong?" panel sends concerns to the safeguarding desk with the Lead named, so they cannot read it. Built as ADR 0018 records.

## Phase 7: the promotion path

- The eight stages from the framework shown on "My leadership journey", read from records.
- The Lead's nomination plus an independent reviewer (someone outside the member's circle chain) before the committee decides, using the existing two-person promotion.
- Training required per level: Academy courses named per level, finished before the promotion takes effect.
- Deployment: a newly promoted Lead is given a new circle filled from unplaced members. Leads do not have to recruit their own members (ADR 0013).

**Built (2026-12).** "My leadership journey" on `/mentorship/` shows the eight stages from records. A Lead nominates a member whose latest final report says ready; the committee names a reviewer outside the member's circle chain; a supported nomination goes to the committee's existing two-person decision. Courses named per level must be finished before the level changes. The committee opens a promoted Lead's circle and it fills from members waiting. Built as ADR 0019 records.

## Phase 8: the network view

- COI Network: the chain of circles, generation by generation.
- Africa 2040 Impact: totals from shareable journal entries and community solutions, never personal data.

**Built (2026-12).** `/mentorship/network/` shows every open circle as a tree, generation by generation, with the viewer's own chain in gold; members are never named. Africa 2040 Impact shows totals for this year or since the start, from kept commitments and shareable stories only, and any count below 3 shows as "fewer than 3". Built as ADR 0020 records.

## Open decisions

These are leadership's to settle. Phase 1 uses the defaults shown.

| Decision | Phase 1 default |
|---|---|
| The framework's seven rank names against the existing O–G ladder | The existing ladder |
| Commitment threshold for promotion: 80% (framework) or 90% (current rule) | 90%, unchanged |
| Influence Index: a percentage per value, or evidence per value | Not built |
| Who holds the top level to account | Not built |
| Who the independent reviewer is | Not built |
| Whether old one-to-one mentorships are moved into circles | Kept as they are |

## Before launch

The organisation's standard requires a written procedure with a named owner, run end to end by someone who did not design it, before any new capability launches. So circles should be piloted with a few Leads at one centre, the runbook (`docs/circles.md`, Phase 3) written from that pilot, and only then opened to everyone.
