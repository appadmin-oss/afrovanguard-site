# 0013 — A place in a Circle of Influence is a mentorship with the Lead

- **Status:** Accepted (2026-12). Phase 1 of `docs/circle-of-influence-PLAN.md`; Batch C1 in `docs/enforcement.md`; `tests/circles.test.php`.

## Context

The Circle of Influence framework asks every Vanguard to grow inside a small circle: a Lead one level up, a handful of members at the same level, and accountability partners inside the circle. The site already had one-to-one mentorships, and several engines read them: levels and promotion (Levels, Promotion), accountability and consistency, member evaluation and the mentor portal. A circle built as a separate system would leave every one of those blind to it, or need each of them rewritten.

"Find a mentor" was the front door to the mentor network. Leadership asked for it to become "Find a circle", because mentorship and accountability partners now come through circles.

## Decision

- **A place in a circle is a mentorship row.** When a Lead accepts a member, an active `mentorships` row is made with the Lead as mentor, `origin = 'circle'` and `circle_id` set. Leaving, removal or closing ends that row. Every engine that counts mentorships now counts circles without a change.
- **Circles live in two tables.** `circles` (name, Lead, level, pool, focus, when it meets, open or closed) and `circle_members` (pending, active, declined, left or removed, with the pair number and the reason). Migration `0006_circles` adds both and `mentorships.circle_id`.
- **Who may lead.** An approved mentor whose level is at least `circles.lead_level_gap` (default 1) above the circle's level, leading at most `circles.max_led` open circles (default 1).
- **Who may join.** Members of the same pool (org or external, as for mentorships) and the same level as the circle, while a seat is left (`circles.size`, default 5). One circle at a time by default (`circles.one_circle_per_member`). Members ask; the Lead accepts or declines.
- **Accountability partners.** Paired in joining order: 1 and 2, 3 and 4, and an odd last member makes the last pair a three. They are re-made whenever someone joins or leaves. A Lead may set groups of two or three by hand; those are kept while two of their people remain. A member left alone joins a kept pair, or takes the latest joiner from a kept three, so no one is without a partner while the circle has two or more members.
- **Removal needs a reason.** The member sees it and is told they can appeal through the safeguarding desk.
- **The existing O–G ladder is used for levels** until leadership maps the framework's seven ranks onto it (open decision 2 in the plan).
- **"Find a circle" replaces "Find a mentor"** on the mentorship page, How it works, site search and the portal. One-to-one mentorships that already exist keep working and still show under "Your mentors".

## Consequences

- A circle member's sessions with their Lead are logged in the mentor portal as for any mentee, and count toward hours, consistency and promotion.
- A Lead sees each circle member as a mentee in the portal. The portal does not yet group them by circle; that is Phase 3 in the plan.
- Members can no longer browse individual mentors from the mentorship page. Staff can still pair one-to-one from the Studio, and the `request` API action remains for it.
- The weekly Influence Session, territories, the quarterly report and Lead ratings are not built. The plan lists them, with the decisions leadership must make first.
