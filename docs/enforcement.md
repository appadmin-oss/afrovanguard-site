# Enforcement at Afrovanguard and NGV (4 Dec 2026)

**Status: phase 1 built. Phases 2–6 to follow.** Each phase is tested (`tests/enforcement*.test.php`) and pushed on its own.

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

### Phase 2: one case process

Every sanction outside Conduct becomes a case with Conduct's notice, answer, independent decider and one appeal:
- gate and desk fines
- Quest demotions, suspensions and ladder fines
- integrity findings
- NGV withdrawal and probation
- account suspension

An undecided case escalates. A floor stops the notice period or appeals being switched off by one person.

### Phase 3: sanctions that bite

- A Quest suspension is checked at sign-in, the gate pass and the gate. The door is told only the status.
- Correcting an attendance mark voids every fine derived from that day: lateness, absence and no-card.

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
