# 0141: Circles grow by generation, formed by the site

- **Status:** Accepted (2026-12-28). Changes who opens and leads circles under ADR 0130 and ADR 0132. Both models stay in the code; `circles.generational` chooses. Amended by ADR 0142: the daily run waits for the COI register.

## Context

Before this, any approved mentor could open a circle (a Lead and five members). Members asked to join and the Lead accepted. At first a member had to be one level below the Lead, and later two. The team found this too unstructured.

The team agreed a generational model:

- Members no longer create circles. The site creates them and assigns people.
- A Lead starts a generation and five people join. When that circle is full, another five opens.
- Everyone under a Lead goes on to lead the next generation, so the circles grow progressively.
- Leadership comes from your generation (when you joined) and is kept by commitment. A Lead who misses about two or three meetings is replaced by the most consistent member.
- Joining a circle is compulsory. Circles meet at least twice a month, record each meeting, focus on members' goals and growth, and meet within the Afrovanguard system.
- The 2027 theme, "Substance", should drive circle discussions.

Already in place before this record:

- COI sessions count toward attendance, the CPI and the certificate (ADR 0032).
- The COI onboarding page (ADR 0037, 0098).
- Joining a circle as a holiday-gift step (ADR 0132).
- The "COI partner" wording (ADR 0032).

## Decision

- **The site forms circles, once a UTC day, from cron** (`Circles::daily`, then `formApply` as "the site").
  - Everyone waiting is placed oldest account first, whatever their level.
  - Open circles with a seat fill first.
  - The rest go to new circles for every level, led from **the line**: everyone already in a circle, oldest generation first, then by when they joined. Members seated earlier in the same run come next, and so do the members of each circle formed in that run. So when a circle is full, its first member leads the next five, then its second member, and so on.
  - An approved mentor starts a new first generation only when nobody in the line can lead.
  - A member made a Lead this way needs no mentor profile. This is allowed only when the site opens the circle (`open(..., bySystem: true)`).
  - Nobody sits under someone they lead (unchanged), and a Lead keeps their own seat in the circle above.
- **Members cannot open or ask.** On the COI page, `memberOpen` and `memberAsk` refuse while the model is on. The page says the site places you within a day. Staff can still place and move people by hand.
- **Commitment keeps the lead.**
  - A half-month (1st–15th, or 16th to the month's end) with no session held counts as a missed meeting. Circles meet at least twice a month, so this is one missed meeting.
  - One half-month short of `circles.lead_missed_limit` (default 3), the Lead gets an email warning once per half-month, and it is the first item in their COI actions.
  - At the limit, `handOver` passes the circle to its **most consistent member**: the one marked present at the most of its sessions, with ties going to whoever joined first.
  - Half-months count only once the Lead has the circle and it has a member, and only from the day the model first ran (meta `circles_generational_since`). Nobody is handed over for meetings missed before the rule existed.
- **A hand-over** does the following:
  - ends the new Lead's seat (status `promoted`);
  - moves every member's mentorship to the new Lead;
  - gives the new Lead the sessions still to come;
  - tells everyone.
  The old Lead keeps any seat they hold above. If they hold none, the next daily run places them. A hand-over made by the site is in the activity log as "the site".
- **Staff can hand a circle over by hand** (Studio, Circles: "Hand over the circle"), for example to reverse an automatic hand-over. The action is management-only, CSRF-checked and audited, and needs a reason the circle sees. Staff can never hand a circle to themselves or take one from themselves.
- **The theme.** "Substance: the 2027 theme" is added once to the session subjects. It is never re-added after staff retire it.
- **Wording.** "Mentorship page" is now "COI page" in circle emails, the Tasks page and the report page. "How a circle runs" now says at least two sessions a month.

## Consequences

- Nobody waits for an approved mentor. People wait only if nobody in the line is free (`circles.max_led`, default 1). That happens mainly when everyone already leads.
- A member who becomes Lead by hand-over may now lead two circles (their own next generation and the one handed to them). The daily run then gives them a seat above, because their old seat has ended.
- "Meetings must happen within the system" is read as: scheduled, held and marked on the COI page. A circle may still use an outside video link, but a session that isn't marked doesn't count.
- **To undo:** set `circles.generational` to 0 in Studio > Rules. Members can open and ask again, staff form circles by hand, and the older tests prove that model. To keep the model but stop hand-overs, set `circles.lead_missed_limit` to 0.
