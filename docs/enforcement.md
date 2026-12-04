# Enforcement at Afrovanguard and NGV (4 Dec 2026)

**Status: phases 1–3 built. Phases 4–6 to follow.** Each phase is tested (`tests/enforcement*.test.php`) and pushed on its own.

This plan is based on a read of the code on `claude/quirky-pasteur-fnogt3`. It takes two things from NGG: the outage brake, and a sanction that is honoured wherever the person signs in or comes through a door. It also reuses what was built for CACENTRE: cases with notice and appeal, a safeguarding queue, and reversing a fine when its mark is corrected.

## 1. What already works, and stays

- **Conduct (`lib/Conduct.php`)** is the model to extend to every other sanction:
  - A fine is presented like a bill, and the member can answer it.
  - The decider is never the proposer or the subject, and a case is claimed atomically so two people can't decide it at once.
  - There is one appeal, heard by someone who took no part in the decision.
- **The machine only suggests** demotions, suspensions and fines. Dismissing a suggestion needs a reason.
- **The NGV ledger:**
  - Nothing is deleted. Voids, waivers and write-offs each need a reason.
  - An offline payment is checked against its receipt, and a second person confirms it.
  - A gate fine is keyed per day, so it can never be posted twice.
  - Every amount defaults to ₦0.
- **Rules are data (`lib/AvRules.php`).** Every change to them is audited.

## 2. The principles

1. Nobody decides anything about their own record, or about a case they proposed or decided.
2. A sanction is not final until the person has had notice, a chance to answer, and one appeal.
3. While an appeal is open, the sanction has no consequences.
4. If the system clearly failed, nobody is punished for it.
5. A sanction is honoured everywhere it claims to be (sign-in, gate, portal), and nowhere is told why.
6. Safeguarding goes to named people, is escalated if it goes unread, and is kept from anyone it names.
7. Guardians of minors are told.
8. The docs say what the code does, and tests prove it by behaviour, not by searching the source.

## 3. Phases

### Phase 1: stop the harm (built)

- **Outage brake (NGV gate).** Before a programme day is marked, the sweep counts how many participants were expected and how many came through the gate. If at least `GateAttendance::HOLD_MIN_EXPECTED` (3) were expected and fewer than `HOLD_MIN_SHARE` (10%) came through, the day is **held**:
  - Nobody is marked absent or fined, the admin address is emailed, and the day appears on the NGV attendance page.
  - A person then **counts** it (absences are marked then, as the sweep would have) or **closes** it (nobody is marked). Either way they must give a reason.
  - A decided day is never held again.
  - Code: `holdIfBroken`, `decideHeldDay`, and the table `gate_held_days`.
- **No self-dealing.**
  - Excusing a day, deciding an excuse, and setting or lifting probation are refused when they concern your own record.
  - Fines voided because an excuse was approved now record the person who decided, not actor 0. Before, actor 0 let the void past the ledger's own-account check.
  - `NgvFines::issue`, `NgvDamage::advance` and `NgvMember::revokeCertification` refuse your own account. The console's guard list now covers `cert` too.
  - Nobody resolves an integrity finding that is about them, or one they raised (Constitution Art. XVII §5(2)). Nobody moves themselves along the journey.
- **Enrolment only at the desk.**
  - The console's `enroll` action is refused (HTTP 410), recorded on the audit trail, and points staff to the registration desk.
  - `admin` and `cert` refuse anyone who is not already a participant, so neither enrols them silently any more.
- **An appealed fine holds its consequences.** While the member has an open Conduct appeal, `GateAttendance::overdueFine` is 0, so the gate lets them in. `NggFineSettle::owed` and `::settle` also take nothing from their NGG pay. This matches the hold the Quest overdue sweep already applied.

### Phase 2: one case process (built)

Every sanction outside a mentor's Conduct case is now a case in `lib/Sanctions.php`, decided on the compliance desk (**Sanctions** section) by the compliance committee or a superadmin. NGV staff and the machine propose; they do not decide.

- **The life of a case.**
  - Raised with what was seen (at least 30 characters). The member is told the same day, by notification and email.
  - The member accepts it or gives their side, from their portal (**Bills & appeals → Other decisions about you**).
  - Nobody decides a case about themselves, one they raised, or one they had a part in. For a Quest demotion or fine, that includes whoever proposed or approved the deduction behind it.
  - It can be rejected at any time, with a reason the member reads. It can be confirmed only once the member has answered or their notice has run. The effect is applied only on confirmation.
  - One appeal, within the appeal window, heard by somebody who did not decide it: uphold, overturn (the effect is undone) or, for a fine, reduce.
  - While an appeal is open the member is treated as under appeal everywhere (`Conduct::hasOpenAppeal` reads it): an overdue fine doesn't block the gate and nothing comes out of NGG pay.
- **What goes through it:**
  - **Quest demotions, suspensions and ladder fines.** Accepting a suggestion raises the case; it no longer applies it. A demotion also waits while the deduction behind it can still be appealed. An overturned deduction cancels the cases it raised, and undoes any that were confirmed.
  - **Integrity findings.** Recording one opens a case. The finding stands (and holds a promotion) while the case is decided, and is dismissed if it isn't confirmed or is overturned.
  - **NGV withdrawal.** Choosing "withdrawn" on the console asks for what was seen and proposes it. The rest of the form saves as before.
  - **NGV probation.** The attendance page's **Propose probation** raises a case; probation starts when it is confirmed.
  - **Account suspension.** The member desk still suspends at once, for safety (sessions end, the gate pass is withdrawn). It also opens a case the member can answer. If the case is rejected or overturned, the account is reactivated. A Google Workspace sync closing a departed account is not a sanction and opens no case.
  - **Gate and desk fines.** These are still posted by the rules, but the member is now always told in the portal; the desk's tick box controls only the email. The member can ask for a review from the portal. Whoever issued the fine can't hear the review, and while it is open the fine holds nothing against them.
- **Floors.** Whatever the rules say, notice is at least 1 day (`NOTICE_DAYS_MIN`) and an appeal is open for at least 7 days (`APPEAL_DAYS_MIN`).
- **Nothing waits for ever.** A case still undecided 3 days after its notice runs (`DECIDE_DAYS`) goes to every superadmin, once (`Sanctions::sweep`, daily from `tasks/cron.php`).
- **Known limit.** Conduct's own rules (`quest.notice_days`, `quest.appeals_enabled`) still allow a 0-day notice and switching mentor-case appeals off. Many existing tests rely on that; it is left for phase 6.

### Phase 3: sanctions that bite (built)

- **A confirmed Quest suspension is honoured at the gate.** `GateAttendance::whyNot` refuses the member for the rest of that week, so:
  - no gate pass is issued;
  - a printed card is refused when it is read;
  - passes issued before the suspension are revoked when it is confirmed, since the gate checks a pass without asking this site.
  
  The member's own gate-pass page and portal say until when, and point to the appeal. While the suspension is under appeal it does not bite. Once it is overturned, it is gone.
- **Sign-in is deliberately not blocked** by a Quest suspension. The member must be able to read the case and appeal it. An account suspension (phase 2) still ends sessions.
- **The door is told only the status.** Whenever somebody may not come in, the gate receives `GateAttendance::DOOR_REFUSED` ("Not admitted today. Please see the office."). That covers a suspension, an overdue fine and an inactive account alike. The reason and any amount are shown only to the member.
- **Correcting a mark takes its fines with it.**
  - `GateAttendance::correctDay` (the NGV attendance page, **Correct a mark**) sets a day to present or excused, with a required reason kept in the register's note and on the audit trail.
  - It voids every fine derived from that day: lateness, absence, and the no-card fine (found by its `nocard:<day>` key).
  - Nobody corrects their own mark.
  - An approved excuse now covers a late day too, and voids every fine of the day in the same way.

### Phase 4: safeguarding

- A queue with a named lead and deputy. Anyone can report, anonymously if they wish.
- A concern unread after 24 hours escalates.
- People named in a concern can't open it.
- Reporters are protected for 90 days.
- Allegations against people who hold a post go to the director or an outside investigator.
- The mentor portal's "Report a concern" and its case messages reach the lead.

### Phase 5: promotion and guardians

- A promotion needs a recommendation plus a second assessor (Art. V §3).
- Level changes need a second person.
- Guardians of minors are copied on every adverse notice.

### Phase 6: docs and tests

- Rewrite `docs/ngv-fees.md` to say what the gate does.
- Replace the source-text tests with behaviour tests.
- Add one test per clause.
