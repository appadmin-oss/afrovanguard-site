# Circles of Influence: runbook

How to run circles day to day. The plan is `docs/circle-of-influence-PLAN.md`; the decisions are ADRs [0013](adr/0013-circles-on-mentorships.md), [0014](adr/0014-influence-sessions.md), [0015](adr/0015-running-circles-from-the-studio.md), [0016](adr/0016-territories-and-influence-journal.md), [0017](adr/0017-influence-report-written-together.md), [0018](adr/0018-confidential-lead-feedback.md) [0019](adr/0019-promotion-path.md) and [0020](adr/0020-network-view.md); the code is `lib/Circles.php` and `lib/CircleSessions.php`; the tests are `tests/circles.test.php`, `tests/circlesessions.test.php` and `tests/circleboard.test.php`, `tests/influencejournal.test.php`, `tests/influencereports.test.php`, `tests/leadfeedback.test.php` `tests/leadershippath.test.php` and `tests/circlenetwork.test.php`.

- **Owner:** _to be named by leadership_ (the organisation's standard needs a named owner before launch)
- **Version:** 1.7, 2026-12-15
- **Not yet done:** the run-through by someone who did not design it, which the standard also needs. Record who and when here.

## Who does what

| Who | Where | What |
| --- | --- | --- |
| Member | `/coi/` > Find a circle | Ask to join a circle, see their partners, write and check commitments, ask to move |
| Lead | `/coi/` > Circles you lead | Accept or decline, schedule the weekly session, mark the roll, set commitments, remove a member (with a reason), close the circle |
| Staff (management roles) | Studio > Mentorship > Circles | See every circle and its flags, place members with no circle, move members, answer requests to move |
| Admin | Studio > Settings > Rules & AI > Mentorship | Circle size, level gap, circles per Lead, one circle per member, session length, reminder day |

## Weekly routine (staff, about 15 minutes)

1. Open **Studio > Mentorship > Circles**. The badge on the tab counts flagged circles plus open requests.
2. **Requests to move** first. Read the reason (the Lead never sees it). Either pick a circle and **Move** (a reason is required; the member, the new Lead and the old Lead are told, the old Lead without the reason), or **Close** with a note, which is emailed to the member.
3. **Flagged circles**, worst first:
   - *Lead is not in a circle themselves:* ask the Lead to join a circle a level above, or note why not. The top of the ladder is never flagged.
   - *No session in 21 days:* contact the Lead. If they can't continue, move the members to other circles and ask the Lead to close theirs.
   - *Under 3 members after 30 days:* place unplaced members there, or merge it with another circle by moving its members.
4. **Members with no circle**, oldest account first. Each row lists the circles at their level with a seat; pick one and **Place**. The member and the Lead are told. If a row has no circles, there is no circle at that level with a seat: ask an approved mentor a level above to start one.

A flag is a prompt for a conversation, not a sanction. Nothing happens to a flagged circle on its own.

## Territories and the Influence Journal

- Members pick their territories and write entries at `/coi/journal/`. They tag a commitment with a territory on `/coi/`; the Lead can set it while marking the roll.
- **Private** entries are the member's alone. Nobody, staff included, can read them, and nobody should ask to.
- **For my Lead** entries show as "Journal (n shared)" next to the member's name in the Lead's circle. The Lead loses access when the member leaves or moves; the new Lead sees only what the member shares with them.
- **Shareable stories** appear at the bottom of Studio > Mentorship > Circles. Before using one outside the organisation, check it is still listed: if the member changed who can see it, it is gone and consent is withdrawn. Use the member's name, never their contact details.

## Influence Reports

- **When:** after each programme session ends, the daily cron opens a draft for every active member of an open circle and emails them. A Lead can start them earlier from the "Influence Reports" card on `/coi/`.
- **Who writes what:** the member writes their reflection, the Lead the assessment and a recommendation, and each accountability partner a short note. Everyone else sees nothing. There is no score.
- **The Lead** sends the report for review once the assessment and recommendation are written. The facts freeze, and the member has 14 days.
- **Corrections** come to the Lead and to staff by email, and show under Influence Reports in Studio > Mentorship > Circles. The Lead resolves it on the report; if the Lead is away, staff resolve it there with a note. Check the record (attendance, a commitment) is fixed first: resolving counts the facts again.
- **Weekly routine:** look at the Influence Reports counts on the circles board. Drafts still open two weeks after a session ended mean a Lead needs a nudge. Open corrections older than a week need staff to step in.
- If the Lead changes their part while the member is reviewing, the member is emailed and the 14 days start again.
- **A member who moves circle** takes any report that is not final with them: the new Lead writes the Lead's part from the start, and the old Lead can no longer open it. A member who leaves a circle is also out of the old Lead's reach. Final reports stay readable by the Lead who wrote them.
- The report becomes final when the member agrees, or on its own after 14 days with no open correction. A final report cannot be changed; if something is badly wrong, record it in the next session's report.

## Feedback on Leads, and concerns

- Members answer six statements about their Lead on `/coi/` once a programme session, until 14 days after it ends. The Lead sees totals only after that, and only from 3 or more members.
- **Comments** wait under "Feedback on Circle Leads" in Studio > Mentorship > Circles. Approve one only if it cannot identify who wrote it; otherwise hide it with the reason. Never decide feedback about yourself.
- **A safety flag** ("n members do not yet feel safe and respected") means: tell the safeguarding lead and the Lead's supervisor the same week. Do not ask the circle who it was, and do not tell the Lead it came from feedback.
- **Many "Not yet" answers** on one statement are a prompt for a supportive conversation with the Lead, using the totals they can already see. Not a sanction.
- **Concerns** from the "Something not right?" panel go to the safeguarding desk with the Lead named, as source "circle". Handle them like any concern; the Lead cannot read them.

## Nominations and promotion

- **A Lead nominates** from their circle on `/coi/`. The button shows only for a member whose latest final Influence Report says ready and who has no nomination in progress.
- **The committee names a reviewer** under Promotions on the compliance desk (`/coi/compliance/#promotions`). The list holds only people outside the member's circle chain who already hold the level. Choose someone who can watch the member lead within two weeks.
- **The reviewer** answers on their own `/coi/` page. "Not yet" ends it; the member and Lead are told without the reviewer's name or words. Share the finding with the Lead in person if it helps them.
- **A supported nomination** is put to the committee with "Recommend for…" by someone who had no part in it. A different committee member then promotes or declines, as with any promotion.
- **Training:** set the courses for each level in "Training required for each level" on the same page. A promotion is refused while any is unfinished; the recommendation stays open, so promote once the member has finished.
- **Deployment:** after a promotion, approve the new Lead's mentor profile (Studio > Mentorship), then "Open their circle". It fills from members waiting at the level below, oldest first. Their place in their old circle ends, since it is for the level they have left, and that circle's Lead is told. The board flags the new Lead ("not in a circle led from a level above") until staff place them in one.

## Getting started reminders

- **What members get:** a member of a circle who has not done all five first steps (`/coi/start/`) gets one email a week naming their next step, three at most for the same step. Nobody waiting for their Lead, on a break, or without an email address is written to.
- **What Leads see:** "Getting started n/5 · next: …" next to each member who has not finished, under the circle they lead on `/coi/`.
- **When the emails stop** (three sent for the same step), the Lead talks to the member at the next session or calls them. Staff do nothing unless the Lead asks.

## The network and Africa 2040 Impact

- **Where:** `/coi/network/`, for any signed-in organisation member, linked from "My leadership journey" on `/coi/`.
- **The tree** builds itself: a circle sits under the circle its Lead is a member of, or, failing that, the circle the Lead was nominated from. To fix a circle shown in the wrong place, place its Lead in the right circle (Studio > Mentorship > Circles).
- **"You in the network"** at the top gives each member their chain, their reach and one next step. A member with no circle sees circles at their level with room marked "Open to you"; the button takes them to Find a circle.
- **Impact figures** count kept commitments with a territory and shareable journal stories. Anything from 1 to 2 shows as "fewer than 3". Use these figures for reports to the board or funders; never quote a single member's record instead.

## When things go wrong

| Problem | What to do |
| --- | --- |
| Place or Move is refused | The message says why: the circle is full or closed, the member is at the wrong level, is in another pool, or is already in a circle. Nothing was changed. |
| A move request disappeared | It closes on its own when the member leaves, is removed, or their circle closes; the note says which. Nobody is emailed. |
| Place, Move or a correction is refused as "about you" | You cannot act on your own place, your own request, or a report you are part of. Ask another staff member. |
| A member says they never heard back | Check that their request is in the list. Closing needs a note, and the note is emailed; check mail is working (`AV_MAIL_*`). |
| A Lead leaves the organisation | Move each member to another circle, then close the Lead's circle from the Studio's mentorship tools. |
| Attendance looks wrong | The Lead marks the roll on `/coi/` after the session starts. Marks go through the normal mentorship attendance, so health and promotion use them too. |
| A member wants a story taken down | They change who can see the entry, or delete it, on `/coi/journal/`. It leaves the staff list at once. Remove any copy already used elsewhere. |
| No reviewer is listed | Nobody outside the member's circle chain holds the level yet. Wait, or ask leadership to name someone from another chapter. Do not pick someone in the chain. |
| Promote is refused for training | The message names the unfinished courses. Leave the recommendation open and promote once they are done. |
| Open their circle is refused | Approve their mentor profile first, or check they are not already leading the most circles one person may. |
| A circle shows in the wrong place on the network | Its Lead is in the wrong circle, or in none. Place the Lead in the circle led from the level above; the network redraws at once. |
| Partners are uneven | Partners are re-made when anyone joins or leaves. A Lead can set them by hand. |

Every place, move and close is in the admin audit log under mentorship.
