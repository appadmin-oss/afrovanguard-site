# Enforcement at Afrovanguard and NGV (4 Dec 2026)

**Status: phases 1–7 built, with fixes from a later audit.** Each phase is tested (`tests/enforcement*.test.php`) and pushed on its own.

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
- **Quest conduct cases too.** `lib/Conduct.php` applies the same floors (added after phase 6), and appeals can no longer be switched off.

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

### Phase 4: safeguarding (built)

`lib/Safeguarding.php`, the report form at `/safeguarding/` and the desk at `/safeguarding/desk.php`.

- **Named people.** A superadmin names a safeguarding lead, a deputy and a director on the desk. Each change is audited.
- **Anyone can report:**
  - a mentor, from the mentor portal (their existing form now reaches the desk under the same case number);
  - a member, from `/safeguarding/` (linked from the portal and the gate-pass page);
  - anyone at all, signed out.
  
  A signed-in member may send it without their name. The reporter gets a case number, and the page leads with "call 112".
- **Who reads it** is decided when it is made and kept with it:
  - The lead and the deputy, and never anybody the concern names.
  - A concern naming somebody who holds a post (staff at coordinator rank or above, the compliance committee, the lead or deputy themselves) goes to the director alone, who decides whether an outside investigator takes it (Art. XVII §5(1)).
  - A conduct concern about a mentor pairing names that pairing's mentor automatically.
  - With nobody else to send it to, it goes to the superadmins who are not named.
  - Readers are told at once by notification and email. The email says only that there is a concern.
- **Nothing sits unread.** Not opened within 24 hours, it goes to the director and the superadmins who are not named in it, once (`Safeguarding::sweep` from `tasks/cron.php`).
- **Opening is recorded.** The first opening stops the clock. A refused attempt is recorded too. The audit trail holds who opened what and when, never what a concern says. Notes, referrals and closes each need a reason and are kept on the case.
- **Messages.** The lead or deputy can read a mentor pairing's messages on the desk, with a reason, and each read is audited. This makes the mentor portal's promise true. Nobody reads their own pairing this way.
- **Reporters are protected for 90 days.** A sanction proposed against somebody who made a signed report in the last 90 days is flagged to the lead, who is asked to check it isn't retaliation. The compliance desk is told only that the lead has been asked to look.

### Phase 5: promotion and guardians (built)

`QuestDesk::recommend`, `promote` and `declinePromotion`, `Approvals::intercept`, and `lib/Guardians.php`.

- **A promotion takes two people (Art. V §3).**
  - A committee member recommends the next level, with written evidence (at least 30 characters): the value assessment, the behaviour score, the projects.
  - A different committee member assesses it and writes what they checked (at least 20 characters). Only then does the level move.
  - Whoever recommended can neither assess nor decline it. One recommendation waits at a time, and each is used once.
  - An open integrity finding blocks a recommendation and a promotion.
  - The record (`quest_promotion_recs`) keeps both names, both reasons and the outcome.
- **A level change at the member desk waits for a second person, a Super Admin included.** This covers a single save and a bulk change. A save that leaves the level alone is not held. The approval says "Change the level of X from A to B".
- **A child's parent or guardian is told what the child is told:** fines (`NgvFines::tell`, including the gate's), damage notices (`NgvDamage::notify`), and anything raised under `Sanctions`. The copy goes even if the child has no email address of their own.
  - Only an address the guardian has proved counts: one confirmed by the emailed link, or one recorded at the desk with the guardian present. An address the child only typed is never used, so a typo cannot send a child's fine to a stranger.
  - "Under 18" comes from the date of birth on the NGV application (or the age typed on an older one). An adult's parent gets nothing.

### Phase 6: docs and tests (built)

- **The registration desk no longer credits the membership fee on one person's word (N8).** "Paid" needs the receipt, transfer or POS slip. It goes through `OfflinePayments`, and another admin confirms the money arrived before it is credited. The desk officer cannot confirm their own.
- **No switch credits a payment on the receipt checks alone (N10).** `AV_OFFLINE_AUTO_CREDIT` is gone; setting it changes nothing.
- **The certificate code has no public fallback key (N11).** With no secret there is no code, and nothing verifies, as receipts already did. A code made with the old fallback key does not verify.
- **Nothing promotes automatically (A15).** The `levels.auto_promote` switch is gone from the rules; a value still stored for it is ignored. Promotion is always the two-person route in phase 5.
- **`docs/ngv-fees.md` now says what the code does:** the gate fines lateness, absence and a missing card once leadership sets a figure; an unpaid fine can keep somebody out at the gate when `gate.block_overdue_days` is set; participants can pay online or upload a receipt.
- **Behaviour tests replace the text searches.** "No fee state gates a certification" was a search of one function's source. It is now shown: a participant who owes is certified, and their certificate page carries no money. `tests/enforcement6.test.php` covers N8 and N11; `offlinepayments.test` and `rules.test` pin N10 and A15.
- **Each clause has a behaviour test:**

  | Clause | Test |
  |---|---|
  | Notice before a sanction; at least a 1-day notice and a 7-day appeal | `enforcement2.test` |
  | Somebody other than the proposer decides; appeals heard by somebody new | `enforcement2.test` |
  | A suspension takes the gate pass; the door says only "see the office" | `enforcement3.test` |
  | A wrong register mark is corrected and its fines reversed | `enforcement3.test` |
  | Art. XVII §4: anybody may report, anonymously | `enforcement4.test` |
  | Art. XVII §5(1): a concern about a post-holder goes to the director | `enforcement4.test` |
  | Reporters protected for 90 days | `enforcement4.test` |
  | Art. V §3: a promotion takes a recommendation and a second assessor | `enforcement5.test` |
  | A level change waits for a second person | `enforcement5.test` |
  | A child's guardian is told of fines, damage and sanctions | `enforcement5.test` |
  | Money arrives with its receipt, confirmed by a second admin | `enforcement6.test`, `offlinepayments.test` |


### Phase 7: members are mostly adults (built)

Most NGV and Afrovanguard members are adults, so nothing is copied on an adult's affairs on their behalf. What an adult gets instead is choice, and the same due process everywhere.

- **A support person the member chooses** (`lib/SupportPerson.php`, the portal's Bills page). A member may name one person — a friend, a mentor, somebody at home — who then gets a copy of every notice about the member's fines, damage records, Quest conduct cases and sanctions, so they can help the member read and answer it.
  - Only the member adds or removes them; staff cannot. The support person cannot answer, accept or appeal for the member.
  - The person is asked first and copied only once they agree (see audit batch 4). They are told when it ends, and each change is audited.
- **Guardians are for children only.** An adult's guarantor is never told about fines or sanctions, even one seen at the desk, and copies to a parent stop on the member's 18th birthday.
- **Quest conduct cases keep the same floors as every other sanction.** At least a day's notice before a fine or deduction is decided, an appeal open at least a week, and appeals can no longer be switched off (the `quest.appeals_enabled` rule is gone).
- Tests: `tests/enforcement7.test.php`.

### Audit fixes

A later audit of phases 1–7 found gaps. They are fixed in small batches, each tested on its own.

- **Batch 1: a fine review holds only that fine** (`tests/enforcement8.test.php`).
  - Asking for one gate or desk fine to be reviewed no longer counts as an open appeal on everything. Only the fine under review is set aside (`Sanctions::underReview`) by the gate's overdue check, the Quest overdue sweep and NGG pay deductions. A real appeal on a case still holds every consequence of it.
  - If the reviewed fine is all a member owes, the Quest sweep waits for the hearing instead of closing the month as settled.
  - A review must be asked within the appeal window (at least 7 days after the fine is posted).
  - A fine that came out of a case (a sanction, a Quest conduct case, or a review that reduced it) has already had its appeal, so it is not reviewed again. The portal offers no review button for it.
- **Batch 2: a safeguarding concern reaches the right person** (`tests/enforcement9.test.php`).
  - Somebody named by their full name is matched to their account, and a lead, deputy, director or superadmin with any part of their name in the "who is it about" text is kept out of it. A concern about "Mr Okafor" does not reach an Okafor. If that is a post-holder, it goes to the director.
  - A member number counts only when it is written on its own (`1042` or `#1042`). Digits inside a phone number or a date no longer name anybody.
  - Who may read a concern is worked out from the roles as they stand (`Safeguarding::readersNow`). A lead who is replaced stops reading, and the new lead starts. The `readers` column is kept only as a record of who was told.
  - A retaliation check never goes to the person the sanction is against, the person who proposed it, or anybody that reporter's concerns name. If the lead or deputy has any part in it, it goes past both to the director.
- **Batch 3: what a safeguarding report keeps, and who sees it** (`tests/enforcement10.test.php`).
  - An anonymous report keeps no account with it. Before, the account was stored and only hidden on screen. Mentors can now report anonymously too; the form warns that choosing one of their mentees may still show who they are.
  - Case numbers have six hex digits instead of four. A clash is retried with a new number. A mentor's report goes to the safeguarding desk first, and if it cannot be sent the mentor is told, instead of being given a case number for a report nobody will read.
  - Reports, openings, actions, message reads and retaliation checks are recorded in the desk's own `safeguarding_audit` table, with no IP address. Only someone who may read the concern sees that record, on the desk. The admin audit log, which every admin reads, now records only who was named lead, deputy or director.
- **Batch 4: a support person agrees first, and a copy carries no evidence** (`tests/enforcement11.test.php`).
  - Naming somebody sends them an invitation with a link to `/support-person.php`. Opening the link only shows who asked; agreeing is a button, because mail scanners open every link in a message. The link is single use and expires after 14 days, and only its hash is stored. Until they agree, nothing is copied to them.
  - The invitation's subject is fixed, never the member's own words. A member can send at most three invitations a day.
  - Somebody who agreed is told when the member removes them or names somebody else.
  - A copy to a support person or a guardian says what the notice is, what happens next and where to read it. It never carries "what was seen", which can name a victim, a witness or the staff member who acted.
- **Batch 5: ages, suspensions and the desk** (`tests/enforcement12.test.php`).
  - Where an application has only a typed age and no date of birth, a year is now added for each full year since the application (`NgvMember::isMinorNow`), so guardian copies stop once the member must be 18. Before, the typed age never changed.
  - Rejecting or overturning an account suspension no longer makes the account active while another suspension of it still stands.
  - The registration desk checks the receipt (file type, size, already used) and the payment method before it enrols anybody. If the fee still cannot be recorded, the desk says "Registered, but the membership fee was NOT recorded" and why, instead of "Registered".
- **Batch 6: the lower findings** (`tests/enforcement13.test.php`).
  - A lower level set at the member desk no longer takes effect at once. It raises a demotion case, so the member is told and can answer, and somebody else decides. A higher level still applies, and the member is told. A directory sync is not a sanction and still sets the level directly.
  - Somebody who is an active NGV participant cannot count or close a held gate day, because that decides their own attendance and fine.
  - The guardian lookup reads every application a member has made, not only the latest. A re-application without a date of birth, or before the guardian confirms again, no longer stops a child's parent being told.
  - Two fine-review requests made at the same moment: the first stands and the second is removed. This guard has no test, because a single-threaded test cannot make two requests at once.

### Fairness audit fixes

A fairness audit looked for places where a member is penalised without being told, heard or able to appeal.

- **Batch A: kept out is not staying away** (`tests/enforcement14.test.php`).
  - A suspended account cannot sign in, so a suspended member could neither answer the case that suspended them nor appeal it. While the account is suspended, each notice of a case now carries a link to `/case.php` that shows that one case and answers or appeals it. Answering is a button (a POST), because mail scanners open links. Each new link replaces the last, it stops working once nothing is left to do on the case, and only its hash is stored. Guardian and support-person copies never carry it.
  - The gate now records the day it turns somebody away (`gate_refusals`; a card or pass presented, not a name search). The sweep does not fine that day as an absence; the unpaid fine that kept them out is already its own consequence. A member whose account is suspended, or who is suspended from the Quest that week (and not appealing), is marked excused, not absent. A declined excuse for such a day does not fine it either.
  - `gate.probation_levels` now defaults to `none`. Before, it defaulted to O, so every member never promoted past the first level was on probation and paid the probation late fine without a case. An administrator can still choose levels deliberately.
- **Batch B: nothing is taken on one person's word** (`tests/enforcement15.test.php`).
  - Revoking a certificate is now a case (`cert_revocation`). The NGV desk proposes it with a reason; the holder is told and can answer; somebody else confirms it, and only then does the public link say it was withdrawn, with the reason the desk gave. Rejected, it is never revoked; overturned on appeal, the certificate verifies again.
  - A demotion on NGG no longer withdraws the member here on NGG's word alone. It raises a withdrawal case (source `ngg:<id>`); nothing changes until it is confirmed, which then stops accrual and voids the card as before. If NGG promotes them again first, the case is dropped; if it was already confirmed, it is undone.
- **Batch C: told, counted fairly, and reviewable** (`tests/enforcement16.test.php`).
  - A fine's copy to a child's parent or guardian and to a support person now goes whether or not the desk ticks "email them". That box is about the member's own inbox; the member still gets the portal notice, but a parent has no portal. The copy says the amount, the kind of fine and the day, and where to ask for a review, never the desk's note.
  - The Quest overdue sweep judges a week's reconciliation only by the fines dated up to the end of that week (payments settle the oldest first). A fine posted later no longer keeps the week open or raises an overdue suspension for it. Fines under review are set apart as before.
  - A declined promotion is now told to the member, with the committee's assessment and the last day to ask for a review (the appeal window). They ask from Bills & appeals; the Promotions desk lists the request under "Reviews asked", and it is heard by a committee member who is not the member, the recommender or the assessor (Constitution Art. V §4). The decline is upheld or they are promoted, and they are told either way.
- **Batch D: defaults and quiet changes** (`tests/enforcement17.test.php`).
  - `gate.fine_phone_signin` now defaults to off. A fine nobody has decided to charge should not be charged; switching it on is a deliberate choice in Rules. The Fines desk's suggested "Uniform or ID card" amount is unchanged: desk fines are issued by a person and can be reviewed.
  - Placing a member in an income bracket (which scales every Quest fine they get, up to ten times the manual's base) now tells them the bracket, the fine percentage and the point value, and that they can ask the committee to change it. Changing a bracket's fine percentage or point value tells its members; removing them from a bracket tells them too.
  - Pausing an NGV place, and resuming it, now tells the member (and a guardian or support person), including that the programme fee is not worked off while paused.
  - Checked and not changed: a roster import goes through the member desk's update, so a lower level opens a demotion case as at the desk, and creating an account sets a first level, which takes nothing away.
- **Batch E: bugs in the fixes above** (`tests/enforcement18.test.php`).
  - Whether a member was suspended on a day is now read from the suspension case's own dates, not the account as it is today. A case counts from when it took effect (at once if interim, otherwise when confirmed) until it was rejected, withdrawn or overturned. A member suspended after the day still answers for it; one let back since is not fined for the days they were told to stay away. An account suspended outside any case is still read from its current status, as there is nothing else to go by.
  - Leaving a pause for anything other than active (withdrawn, completed) is no longer told as "your place is active again". Those changes have their own notices.
  - When a review promotes a member, any newer recommendation for them is closed as `superseded` instead of left on the desk. If the level change fails, the review is put back as it was and can be heard again.
  - The fine copy sent to a guardian or support person of a member who is not on NGV now says to tell the office, as the member's own notice does, instead of promising a portal review only NGV has.
  - A case notice with a link (for a suspended member) now replaces the old link only after the mail has gone. If the send fails, the link the member already holds keeps working.
  - Saving the bracket a member is already in sends no notice and writes no audit line.
- **Batch F: every charge is told, and can be looked at again** (`tests/enforcement19.test.php`).
  - A fine posted from the NGV member desk now goes through the fines desk (`NgvFines::issue`), like every other fine: the member is told in their portal and by email, and can ask for a review. Nobody posts a charge to their own account (`NgvLedger::charge`).
  - A hand-posted adjustment tells the member (and a guardian or support person, without the note) and can be reviewed from the portal like a fine. On review it is upheld or cancelled; it cannot be "reduced", because a reduction is re-posted as a fine. Post a new adjustment if a smaller figure is right.
  - A damage record must be assessed before it is charged, and whoever wrote the report cannot charge it (a member's own report bars nobody). The charge goes through the fines desk, so the member is told in their portal even with the record's emails off. Turning the emails off or on is checked against the own account and audited.
  - Pay settled through NGG takes no fine still inside its review window (`Sanctions::stillReviewable`), as well as none under review. Taking it first would make the review moot.
  - A training fee cannot be agreed above the plan's published price (less is a concession and is allowed), nor on one's own account. The member is told the total, the instalments and the start month, with whom to tell if it is not what they agreed.
  - Existing tests changed to match: `ngvdamage` assesses before charging and charges as somebody other than the reporter; `nggfines` and `enforcement8` age their fines past the review window before expecting them to be taken from pay.
- **Batch G: nothing taken without a reason** (`tests/enforcement20.test.php`).
  - Revoking a learner's certificate, resetting their progress and unenrolling them now go through `lib/LearnerActions.php`. Each needs a reason of at least 10 characters, which the learner is sent. Each is refused on one's own account and written to the audit with the reason (a revocation also records the serial). Issuing a certificate by hand, which skips the completion check, is refused on one's own account and audited. The Studio asks for the reason before it sends.
  - Re-running the founding-member seed no longer changes the level of an account that already existed (that would undo a promotion, or a demotion decided in a case). It no longer brings a withdrawn gate card back to life (`GateAttendance::assignCard(..., revive: false)`). Only a Super Admin can run it.
  - Ending a membership tells the member, with the reason, and says that money paid is not affected by it. Declining or withdrawing a verification tells the member, with the reason. Nobody can verify, decline or withdraw their own verification, and the audit line names who did it.
  - Checked and not changed: the bulk desk already refuses one's own record, and cancelling a membership and changing a verification already required a reason.
- **Batch H: journeys and the public card** (`tests/enforcement21.test.php`).
  - An NGV journey (level, scores, modules) can no longer be set on one's own record, at the member desk or in `NgvJourney::set`. A save updates the row in place, and every change is written to `ngv_journey_log` with the old value, the new value, the note, who changed it and when (`NgvJourney::history`). Saving the same value again records nothing. When a value moves, the member is told what moved, and that the history is kept.
  - What a stranger sees when scanning a card (`NgvCard::standing()['public']`) no longer says a place is paused ("Member") or a membership has lapsed ("Not active"). Staff and the holder still see the full reason.
  - Existing test changed to match: `audit-2026-11` checks the member desk's own-account list with `journey_set` added.
- **Batch I: Paystack first; offline as the exception** (`tests/enforcement22.test.php`).
  - Payments go through Paystack. `OfflinePayments::submit` refuses (code `paystack_first`) unless the member has an open offline exception for that purpose (`dues` or `ngv`). This covers every offline route: the member's portal form, the Studio's member record, the NGV member desk, the fines desk (`NgvFines::payOne`) and the registration desk.
  - Only a Super Admin opens an exception (`OfflinePayments::grantException`, Studio: Members → Offline payments → Offline exceptions). It is for one member and one purpose, needs a reason of at least 10 characters, and is refused on the Super Admin's own account. The member is told, with the reason. It lasts 30 days (`EXCEPTION_DAYS`) and closes when a payment under it is credited. A rejected receipt can be sent again while it is open. A Super Admin can close it early, with a reason (`revokeException`). Every exception is in the `offline_exceptions` table and the audit.
  - The second person: whoever opened the exception cannot confirm the money arrived (`confirm`) or approve a held receipt against the check (`override`); both refuse with code `granted`. The existing rules still apply: nobody confirms their own payment or one they submitted.
  - The registration desk's normal choice is now "Pay through Paystack", which registers the member and leaves the fee owing. "Paid offline" works only if their account already has an open `ngv` exception, and is checked before anybody is enrolled.
  - The portal shows the offline form only when an exception is open. Without one, members see the Paystack button, or, if Paystack is off, a note to ask the office.
  - In the Studio, offline payment actions and exceptions need Money access; opening and closing an exception are Super Admin actions.
  - Existing tests changed to match: `offlinepayments`, `enforcement6`, `enforcement12` and `finesanymember` open an exception before taking money offline.
- **Batch J: no one person moves money** (`tests/enforcement23.test.php`).
  - A waiver, write-off or void made by staff applies at once up to ₦5,000 (`NgvLedger::HOLD_ABOVE`). Above that it is held in `ngv_money_holds` and nothing moves. A second admin approves or declines it (`NgvLedger::decideHold`). Refused: the person who asked, the member, and an anonymous token sign-in. A decline needs a reason. The applied entry starts `[2nd: asked by user#X, approved by user#Y]`.
  - What the same person waived, wrote off or voided on the same account in the last 30 days counts towards the ₦5,000, so one large waiver can't be split into small ones. Approved two-person entries don't count. The amount is what will actually be taken off (capped at what is owed), not what was typed.
  - This covers the NGV member desk (`staffForgive`, `staffVoid`), the fines desk (`NgvFines::waiveOne`/`voidOne` with `$staff = true`) and the registration desk's fee waiver (result `waiver_held`). Decisions that already had a second person are not held: a committee hearing or appeal, the programme fee written off on completion, and an NGG payout reversed.
  - Held items are listed on the NGV members page under "Waiting for a second approver". The button is disabled for whoever asked.
  - Fee settings are Super Admin only and are logged under that person's name. So is the NGV page in the Studio (`ngv_save`, `ngv_reset`, `ngv_restore`), because the fees are read from it.
  - Existing test changed to match: `accountsecurity` checks the NGV page actions are on the Super Admin list.
- **Batch K1: reminders: the engine, money, staff** (`tests/enforcement24.test.php`).
  - `lib/Nudges.php` sends each reminder once (bell plus email), keyed so a daily run never repeats it. Kinds: deadlines, money, learning, reading, growth, events, staff. A member can turn off email per kind under Membership → Reminders (`portal/reminder-prefs.php`); the bell always rings. Deadline reminders cannot be turned off, because missing one can cost a right to answer or appeal.
  - Dues: a reminder 14 days and 3 days before dues end, on the day, and once within 7 days after they lapse. Lifetime members are not reminded. Runs only when dues are switched on.
  - Offline exceptions: the member is told 5 days or less before one closes.
  - Staff: when a waiver, write-off or void is held, every other admin is told at once (not whoever asked, not the member). Once a Lagos day each admin gets one list of what is waiting: held money, offline receipts, approvals, excuses, NGV applications, book claims, verifications and member requests. Nothing is sent on a day nothing waits.
  - NGV fee reminders and statements no longer print the bank account to everyone. They point to Paystack; the bank account appears only for a member with an open NGV offline exception. With Paystack off they say to ask the office.
  - Reminder emails linked to a settings page that did not exist (`/portal/#settings`); they now link to Membership, where the settings are.
  - The cron ran the Academy reminders (drip, grading, feedback, observations) inside the fundraising block; they now have their own block, and `Nudges::cronTick()` runs after them.
  - Existing test changed to match: `ngvdamage` checks a statement says where to pay without the bank account.
- **Batch K2: reminders: deadlines in cases** (`tests/enforcement25.test.php`). All are deadline reminders: always emailed, and copied to a minor's guardian.
  - The chance to answer: in the last 24 hours of the notice on a proposed sanction or a mentor's fine or deduction, a member who has not answered is reminded (`Nudges::noticeClosing`). Self-reported cases have nothing to answer.
  - The chance to appeal: 3 days or less before the appeal window closes on a confirmed sanction or an approved fine or deduction, a member who has not appealed is reminded (`Nudges::appealClosing`).
  - Inactivity: a member 7 days from being put to the committee for a move down one level is warned while one session or sign-in can still reset it (`Nudges::inactiveWarning`). Nothing is sent when inactivity demotions are switched off, or to a member already past the limit.
  - The committee: once a week each committee member and Super Admin gets the open list: sanctions ready to decide (answered, or notice over), sanction appeals, fine reviews, mentor fines and deductions, conduct appeals, Quest suggestions (`Nudges::decidersWeekly`). Nothing is sent in a week nothing is open.
  - Reminder emails now say the settings are under Membership → Reminders, where they are.
- **Batch K3: reminders: courses, reading, mentorship, NGV visits, events** (`tests/enforcement26.test.php`).
  - Courses: an enrolled learner who has not handed in a published assignment due within 2 days is reminded once (`Nudges::assignmentsDue`, kind "learning"). Course staff are not.
  - Reading: a book claim sent back for more work and untouched for 3 days is chased once per review, with the reviewer's note, and copied to a minor's guardian (`Nudges::readingResubmit`, kind "reading").
  - Mentorship: an open goal due within 3 days reaches both the mentee and the mentor once (`Nudges::goalsDue`, kind "growth").
  - NGV applicants have no account, so they are emailed: the day before a booked visit, and 5 days before an invitation lapses. Each is sent once (`NgvRegistration::remind`, table `ngv_reg_reminders`).
  - Events: once a week members get the coming week's published events for members and the public, if there are any (`Nudges::eventsWeekly`, kind "events"). Team-only events and drafts are not included.
  - Already handled elsewhere and not repeated: lesson drip, live classes, course pace, live assessments, marking digests, learner feedback, observation follow-ups, mentorship check-ins and session-starting alerts.
- **Batch L1: one person cannot do lasting harm** (`tests/enforcement27.test.php`; findings 1–4 of `docs/audits/2026-12-05-management-design-dev.md`).
  - The admin team: nobody changes or removes their own access; the last Super Admin cannot be removed or demoted by any route (`AdminRoles::remove` refuses it too); making, demoting or removing a Super Admin waits for another Super Admin (`AdminRoles::grant`/`revoke`). On a new install with one Super Admin the second is made at once and the reply says so. Who granted access is recorded (it was always "token").
  - The approvals queue holds any action now (`Approvals::hold`/`runHeld`), with an optional "Super Admin only" approver. Nobody decides their own request, and the admin token cannot decide anything.
  - The usual NGV fine amounts are Super Admin only. Lowering one applies at once; raising one by more than ₦5,000 (`NgvFines::CATALOGUE_HOLD_RAISE`) waits for a second Super Admin. The audit records each amount old → new.
  - NGV enrolment: a pause, a completion, or a new plan, start date or end date waits for a second admin (`NgvMember::moneyFields`); the rest of the form saves at once. A return to active is not held: it only resumes charges. Nobody approves a change to their own enrolment.
  - The admin token can sign in and manage the team, but NGV staff writes and Studio money and member writes need a named person (`av_named_staff_required`).

- **Batch L2: who may do what** (audit 2026-12-05, findings 5, 6, 7; `tests/enforcement28.test.php`, 51 checks, 26 mutations all caught):
  - Four NGV trusts, granted per person on the Team screen beside Money: NGV desk, NGV attendance, NGV money, NGV reading (`AdminRoles::CAPS`). Every action on every NGV staff page names the trust it needs (`NgvAccess::MAP`). An action that is not listed is refused to everyone below Super Admin, and the test fails if a page gains a button that is not listed. Admins on the team when this shipped kept all four NGV desks, once (`AdminRoles::migrateNgv`). Admins added later hold none until a Super Admin grants them.
  - Reviewing reading needs the NGV reading trust, or the reviewer grant for that one desk.
  - Centre scope: an admin can be limited to some centres (`admin_users.centres`, Team screen). Money acts on a participant at another centre are refused by `NgvLedger::selfDealing`, the check every money action already runs. A Super Admin is never limited.
  - Auditor role (read-only): sees the Studio and the NGV pages as an admin does, and changes nothing. `require_admin` refuses every non-GET request; the Studio and the NGV pages refuse them again. An auditor holds no trusts, cannot decide approvals, and cannot be granted a trust.
  - Gifts of dues wait for a second person. That covers months with no payment (a waiver or a reason), a lifetime membership, and the bulk "give months" action (`Membership::heldGrantSummary`/`runHeldGrant`). Nobody approves a gift to themselves.
  - Super Admins are bound. While another Super Admin exists, a Super Admin's sensitive member actions (suspension, email change, ending dues in bulk, dues gifts) wait for that Super Admin, not for an admin (`Approvals::needsFor`). A Super Admin who is the only one still acts alone.
  - Fixed along the way: ticking the Money box on the Team screen saved the trust list as only "money" or nothing. With more trusts that would have wiped the others; the screen now sends the person's whole set.
- **Batch N1–N4: the NGV programme clock, leave on agreed terms, registration, the dashboard** (owner request 2026-12-05; `tests/ngvclock.test.php`, 58 checks, 19 mutations all caught):
  - Twelve months ON the programme, not twelve calendar months (`lib/NgvClock.php`). These days do not count, and the end moves out by them: suspended (an account suspension case while in force, a desk suspension, which now logs both ends on the NGV status history, and a Quest suspension week); paused or withdrawn; away without word (unexcused absences that run for 14 days or more, broken by any gap longer than a week); and leave beyond what its agreed terms count. A missed day here and there is still only the register's business (a fine).
  - A suspension the committee rejected, withdrew, or overturned on appeal costs no time. Leave never forgives a suspended day.
  - Leave has kinds: personal, family, medical, academic and other (`NgvClock::LEAVE_KINDS`). Each kind sets how long one request may be, how far ahead it can be asked for, and how many days a programme year count as time on the programme. Academic leave covers exams or a school term: up to 120 days, asked up to 180 days ahead, the school must be named, and 28 days a year count.
  - Staff approve leave on terms: within the yearly allowance (default), all of it counts (an exception, and the reason must be written down), or place held (all of it is added to the end). The register page shows, for each set of terms, how many days count, how many are added, and the end date it gives (`NgvClock::preview`). The member and their guardian are told the terms and the new expected end.
  - Approved future leave already moves the projected end. A staff-set end date still overrides the clock.
  - Completion follows the real end (`NgvMember::completeElapsed` via `programmeWindow`). The day they finished is recorded, and the vanguard and their guardian are now told. Fees still follow the standard year (`NgvMember::programmeEnd`), so time added for a suspension never adds a charge.
  - Registration fixes: a vanguard who finished or left and comes back starts a new year from the day they re-register. Their old dates used to stand, and the sweep completed them again the next night. A second form sent while invited, booked or attended now files nothing new; the applicant gets the link to the application they have.
  - From the CACENTRE intern form: an emergency contact (whose phone must not be the applicant's own), studies (institution, course, level), the version of the notice they agreed to, a rate limit per email address, a stepped form with a progress bar (when scripts run), and a parent or guardian copied on the invitation and booking emails for an applicant under 18.
  - Dashboard and console: a programme clock card (`academy/ngv/_programme-clock.php`) shows current state, days served of days required with a progress bar, start, standard end, expected or completed end, the time that did not count and why, leave counted, the allowance left by kind, and a link to ask for leave.
- **Batch N5: celebrations, and a portal laid out for vanguards** (owner request 2026-12-05; `tests/milestones.test.php`, 29 checks, 17 mutations all caught):
  - Milestones (`lib/Milestones.php`, table `member_milestones`): day one, the first week, 30, 100 and 300 days, halfway, the final month, and completing NextGen Vanguard. There are also years with Afrovanguard for every member, years as alumni, and books read (6, 12, 24). Programme milestones count days ON the programme from the clock, so a pause or suspension does not bring them sooner.
  - Each milestone is told once: a portal notification and an email, with a guardian copy for completion. If it is found more than 3 days late (a member first seen at month four, or a missed cron), it is recorded quietly instead of announced. A daily sweep from the cron (once a day, `milestones_swept`) covers every vanguard and every member whose joining anniversary is within the window.
  - Birthdays stay private. A member's own portal always wishes them happy birthday. The cohort wall shows "Birthday today" only for members who turned on sharing in My year (`celebrate_birthday`, POST with a write check). The wall uses first names only and never shows quiet backlog or a member's years with Afrovanguard. Members still cannot set their own birthday date; the office records it.
  - Portal for vanguards: a "NextGen Vanguard" group straight after Home, in this order: Programme, My year & celebrations, Fees & account, Attendance, pass & leave, Fines (`PortalNav::GROUPS_NGV`, `NGV_ORDER`). The Quest keeps the Quest, mentorship, bills and the general fines. Nothing changes for other members.
  - My year (`portal/views/ngvyear.php`): a celebration banner (motion off when reduced motion is asked for), the programme clock, milestones reached and the ones ahead with the day each is expected if nothing stops the clock, leave with its terms and a link to ask for more, and the cohort wall. Today shows a one-line ribbon on a celebration day.
  - Staff: the attendance register shows "Celebrations this week", listing birthdays and milestones of active vanguards in the next seven days.
- **Batch N6: references for every applicant, and a guarantor for every vanguard** (owner request 2026-12-05; `tests/ngvrefs.test.php`, 54 checks, 28 mutations all caught):
  - References, ported from the CACENTRE intern form and adapted for young applicants (`lib/NgvReferees.php`, table `ngv_referees`). The registration form now asks for two referees: a teacher, an employer, a mentor, or a faith or community leader. Each must be outside the family, and cannot be the applicant (checked by email and phone), the guarantor, or the other referee. Each needs a working email and a 10-digit phone.
  - Nobody is emailed when the form is sent. Inviting the applicant sends each referee a private link (`/academy/ngv/reference.php`); only a hash of the link is stored, and it stays open for 30 days. Sending a new link replaces the old one. Staff can send it at most 5 times.
  - The referee's form asks:
    - how they know the applicant, for how long, and whether they are related;
    - whether the applicant is honest;
    - seven ratings, each with a "Cannot say" option; a rating of below average or poor needs a reason;
    - about safeguarding and any disciplinary history;
    - for a recommendation, a signature and a declaration.
    The referee can decline instead. A reference is counted once.
  - A reference raises a concern if any of these is true: a safeguarding or disciplinary "yes", "not honest", "do not recommend", any "poor" rating, or the referee is a relative. The office is emailed, and the console and the desk show the concern in red.
  - References do not block registration, just as at the CACENTRE: the desk shows how many have come in. Staff can record a reference given on paper or by phone, with a summary.
  - The CACENTRE has no chasing; this does. The daily cron re-sends the link 7 days after the last one, stopping after 3 emails in all. It only chases for applications that are still in progress.
  - A guarantor for everyone (`lib/NgvGuarantor.php`, table `ngv_guarantors`). Every vanguard now shows one of three states: seen in person, named but not yet seen, or none on record. A guarantor recorded at the console takes precedence over one on an older application. The console lists every active or paused vanguard whose guarantor has not been seen. Staff record one only after seeing them in person with ID. The form's rules apply: the guarantor's phone and email must not be the vanguard's own, and a child's guarantor must be a parent or guardian, with an email address. A child known only from the birth year on record counts as a child. A child's guarantor recorded this way is also copied on that child's adverse notices (`Guardians::emailsFor`). The vanguard sees their guarantor on My year, or is told plainly to bring one in.
  - New console actions `ref_resend`, `ref_offline` and `guarantor_save` need the NGV desk trust (`NgvAccess::MAP`).
- **Batch N7: the rest of the CACENTRE intern form** (owner request 2026-12-05; `tests/ngvproof.test.php`, 28 checks, plus 7 in `tests/cardphoto.test.php`; 20 mutations all caught):
  - The email address is proved before the form (`lib/NgvEmailProof.php`, table `ngv_email_codes`).
    - Codes: a 6-digit code is emailed. Only an HMAC of it is stored, bound to the address, and it lives 15 minutes. A new code replaces the old one.
    - Tries: each code gets 5 tries. A try is claimed before the comparison, so guesses sent at the same moment cannot all be compared. A right code works once.
    - Limits: at most 5 codes an hour to one address, and 15 an hour from one network.
    - Proof: a signed proof (address and expiry) lives 2 hours in a cookie limited to `/academy/ngv/`. The form's email field is then read-only, and the server files the proved address whatever is posted. Without a proof nothing is filed.
    - Why: the application, the guarantor's and referees' emails, and every later notice depend on this address.
  - The consent box's exact words are kept once per version, keyed by hash (`NgvRegistration::recordConsentText`, table `ngv_consent_texts`). Each application stores `consent_sha`, so what someone agreed to can be shown later, whatever the page says by then.
  - Card photos (`lib/CardPhoto.php`):
    - The CACENTRE's server-side check refuses a picture that is almost one flat colour (brightness spread under 8) or looks drawn (fewer than 150 colours).
    - Every new photo waits for an officer. Under "Card photos waiting for an officer", the register page shows each active vanguard's unchecked photo with two buttons: "It is them", or "Turn down", which needs a reason, removes the photo and tells the member why.
    - Replacing a photo needs a fresh check.
    - The new actions `photo_ok` and `photo_reject` need the NGV attendance trust.
  - Not ported, and why:
    - Placement, reference and sponsorship letters: the NGV certificate and statement already cover what vanguards are given.
    - The QR gate card on approval: the CACENTRE gate pass and card numbers already do this for NGV.
    - The browser face check (face-api): it needs a model download that the CSP and low-end phones do not suit. The server check and an officer's look stand in for it.
- **Batch L3: every queue item has an owner and a due date; late items escalate** (audit 2026-12-05, findings 8 and 11; `tests/queueowners.test.php`, 40 checks; 26 mutations all caught):
  - Owners (`lib/QueueOwners.php`, table `queue_owners`, one row per item). Nine queues are covered:
    - second-admin approvals, offline payments, member requests;
    - NGV money holds, gate excuses, applications, book claims, fee requests and damage reports.
  - An admin can take an item, or give it to another Studio admin, with a due date. Without a date, the due date is the queue's own turnaround: 2 days for money and approvals, 3 for requests, 5 for applications and fee requests, 7 for books and damage.
    - Refused: anyone who is not a Studio admin, auditors, items no longer waiting, dates in the past, and dates more than 60 days ahead.
    - The admin who is given an item is notified, with the note. Taking your own item notifies nobody.
    - Every assignment and hand-back is audited (area `queues`).
  - An item that leaves its queue (decided or withdrawn) drops off on its own, because every read checks against the queue's open rows.
  - When an item is late:
    - An owned item is late after its due date. An unowned one is late once the queue's turnaround has passed since it began waiting.
    - The daily staff list (`Nudges::staffDigest`) gains a "Late" section naming each item and its owner (or "nobody owns it"), plus how many days late it is. Each owner also gets their own late items by name.
    - An item 3 or more days late goes to every Super Admin in one notice, once (`Nudges::queueEscalation`, part of the daily run). The notice names the worst six and counts the rest. Giving the item to someone again clears the escalation.
  - Studio Today:
    - New NGV rows, each opening the right page of the NGV console: money holds (needs the money trust), gate excuses, applications, references that raise a concern, book claims, fee requests, damage reports, card photos waiting, and vanguards without a guarantor seen.
    - Each owned queue's row shows how many items are yours, unassigned and late. An "Owners and due dates" panel lists the items, with Take it, Give to…, a due date and Hand back.
    - Filters: All, Mine, Unassigned and Late.
    - "Given to you and late" is shown first and is not counted twice in the total.
  - The new actions `queue_board`, `queue_assign` and `queue_release` are management-only. Each is gated again on the queue itself (`StudioToday::canSee`), so an admin without the money trust can neither see nor take NGV money holds.
- **Batch L4: a tamper-evident activity trail, with old → new, search and export** (audit 2026-12-05; `tests/auditchain.test.php`, 35 checks; 23 mutations caught, plus one that makes no difference on SQLite, whose LIKE already ignores case):
  - The chain (`AdminAudit::seal`, new column `lms_audit.chain`):
    - Each row's chain value is `sha256(previous row's chain + this row's fields)`, in id order. The fields are id, actor, action, target, detail, IP, area, undo, old → new and time. `undone` is left out on purpose, because undo flips it and records its own row.
    - Rows are chained as they are written, by both writers (`AdminAudit::log` and `LmsRepository::audit`). The cron chains anything else.
  - The signed head: the last chained id and its value, signed with the site secret. It is kept outside the database (`av_private_path('audit-head.json')`), so someone who can only touch the database cannot rewrite the whole chain to match.
  - `AdminAudit::verify()` catches each of these, naming the first broken row or saying what is wrong:
    - an edited row, or a changed actor;
    - a row deleted from the middle;
    - the newest rows deleted;
    - a whole chain rewritten in the database;
    - a head edited without the secret;
    - a missing head.
  - The daily check (`AdminAudit::dailyCheck`, once a day from the cron): it chains, verifies and records its own result in the trail. When the trail is broken, every Super Admin is told once that day.
  - Old → new: `AdminAudit::log` takes the changes (`AdminAudit::changes($old, $new, $secretKeys)`) and stores them with the row, inside the chain.
    - Changes are recorded for role grants, trusts, and AI setup saves.
    - Every setup value is treated as secret and reads "(changed)". The trail never holds a credential.
  - Studio → Activity:
    - Search by who did it, what it was done to, words in the detail, area and date range.
    - Each row shows its old → new values.
    - "Check integrity" runs the verify and says so plainly when something is wrong.
  - Export: "Export CSV" (`audit_export`) is for a Super Admin or an auditor only.
    - The CSV has one row per entry, with its chain value, so a copy can be checked later.
    - It contains no IP addresses, and formula-looking cells are defused.
    - Every export is itself recorded in the trail.
  - Known limit: on MySQL or Postgres, a row committed after a later id has already been chained is left out of the chain. `verify()` counts such rows as "not yet chained" rather than calling them tampering.
- **Batch L5: money not applied is a queue; a daily Paystack sweep; NGV files; finance and board packs** (audit 2026-12-05; `tests/reconcile.test.php`, 70 checks; 52 mutations caught):
  - The unapplied-money queue (`lib/Reconcile.php`, table `unapplied_money`, one row per Paystack reference):
    - A charge the webhook could not apply becomes an item, with a plain reason. Examples: a currency other than naira, an NGV payment for nobody, a dues renewal with no account or smaller than a month's dues, or this site failing while posting it.
    - The item keeps what traces the charge: reference, amount, currency, payer email, time, channel and metadata. It never keeps card details.
    - A redelivery bumps the same item. A late redelivery never reopens an item already resolved.
    - When the same charge later goes through, its item closes itself as applied.
    - A person closes an item with an outcome (applied by hand, refunded, duplicate, not ours, other) and a note of at least 10 characters. Both are audited with old → new.
    - It is an owned queue (L3: owner, due date in 2 days, late list, escalation), and shows on Studio Today to holders of the money trust only.
  - The daily sweep (`Reconcile::sweep`, from the cron when `PAYSTACK_SECRET_KEY` is set): it reads Paystack's successful charges for yesterday and today (`Payments::paystackList`, up to 50 pages). Any charge this site has no record of is queued as "not found". A record means a paid payment, a gift, an NGV payment, or an item already queued. When Paystack does not answer, the sweep records nothing and says so.
  - NGV exports (`lib/NgvExports.php`, action `ngv_export`), as CSV:
    - The ledger for a date range: charges, and credits as negative amounts; voided rows are marked with their reason.
    - Arrears today, from the same arithmetic as the console.
    - The gate register for vanguards, by day or summarised per person. Excused days are not counted against anybody.
    - Money files need the NGV money trust and attendance files need NGV attendance; a Super Admin and the auditor may take any. Every export is audited, and formula-looking cells are defused.
  - Finance and board packs (`lib/ReportPacks.php`, table `report_packs`):
    - A finance pack per month, a board pack per quarter. The board pack adds people, attendance, conduct and operations, and compares with the quarter before.
    - Every figure is counted from the records. A figure that cannot be counted is listed as "not counted", never shown as zero.
    - The cron makes each pack once its period ends and tells the Super Admins and the money trust. A remake keeps one pack and counts versions; both are audited.
    - Each pack can be viewed, downloaded as CSV, or printed as a page that escapes every value.
  - Studio → Money → "Reconcile & reports" (`finance`, needs the money trust): the open items and how to resolve them, "Sweep now", the packs, and the NGV export links. Every `fin_*` action is behind the money refusal and management-only.
- **Batch L6a: access review — last used, idle admins, second factor, quarterly confirmation, cover while away** (audit 2026-12-05, finding 13; `tests/accessreview.test.php`, 46 checks; 35 mutations caught):
  - Last used (`lib/AccessReview.php`, table `admin_last_seen`): every Studio request stamps the person, at most once every ten minutes. Anything they did in the activity trail also counts. `lastUsed()` is the later of the two.
  - Flags on each admin (Team & roles → Access review):
    - **idle**: not used for 45 days, or never used and on the team for 45 days;
    - **no factor**: no second step set up, or none used for 30 days;
    - **cannot sign in**: a Super Admin whose member account is missing or not active. Such an account still counts towards "two Super Admins", which is why it is named.
  - Quarterly confirmation (table `access_reviews`, one row per person per quarter):
    - A Super Admin confirms each person: keep, or remove (with a reason).
    - Nobody confirms their own access while another Super Admin exists.
    - Removing goes through `AdminRoles::revoke`, so the last-Super-Admin and two-person rules still hold. A held removal records nothing until it is approved.
    - Each decision is audited, with the role and trusts held at the time; a removal also records old → new.
  - Cover while away (table `admin_away`): a person names who covers, from the first to the last day away. You set your own; a Super Admin sets anybody's. The person covering must be on the team and not away then too. While it lasts, the cover gets the absent owner's late queue items in their daily list, marked "covering for …". Ending early is audited.
  - The Super Admins' daily list (`Nudges::accessDigest`, with the other reminders): Super Admins nobody can sign in as, idle admins, those with no recent second factor, and how many of this quarter's confirmations are left ("overdue" after 30 days). It goes only to active Super Admins, once a day, and nothing is sent on a quiet day.
  - API: `access_review` and `access_attest` are for Super Admins only; `away_list`, `away_set` and `away_end` are management-only, and the own-or-Super-Admin rule is checked inside.
- **Batch L6b: full settings history for the NGV page, its fees and the fine amounts** (audit 2026-12-05, finding 14; `tests/settingshistory.test.php`, 29 checks; 27 mutations caught):
  - `lib/SettingsHistory.php` (table `settings_revisions`): after every save, reset or restore it keeps the whole document as it now stands, plus each field that changed (old → new, as dot paths such as `fees.0.amount`), who did it and when.
    - A save that changes nothing keeps nothing.
    - The first version of an area also keeps the starting point, so the state before history began can be brought back.
    - The newest 200 versions are kept per area.
  - Areas: `ngv_page` (the NextGen Vanguard page, which also sets the membership, commitment and programme fees) and `ngv_fines` (the usual fine amounts).
  - Bringing a version back:
    - The editor first shows what would change, field by field, now → then.
    - The page: `Ngv::restoreRevision` writes the version as the whole page. The page it replaced is the one-step undo and stays in the history.
    - The fine amounts: `NgvFines::restoreRevision` goes through `saveCatalogue`, so a raise of more than ₦5,000 still waits for a second Super Admin.
    - A restore is itself a new version. Nothing in the history is ever rewritten.
  - The page save's audit line now carries old → new for every field that moved (up to 40), fees included.
  - NGV editor → History: the versions of either area, newest first, with who, when and which fields; "What bringing this back would change"; then "Bring back". `ngv_history`, `ngv_revision` and `ngv_revision_restore` are for Super Admins only, like the other NGV page and fee actions.
- **Batch L6c: privacy requests — a copy, a correction, erasure** (audit 2026-12-05, finding 15; `tests/privacy.test.php`, 46 checks; mutations caught, survivors closed with tests):
  - `lib/PrivacyRequests.php` (table `privacy_requests`): every request has a kind (`access`, `correct`, `erase`), is due in 30 days, and is closed `done` or `refused` with a reason of at least 10 characters. The member is told when it is opened and when it is closed. Each step is audited.
  - Finding a person's records: every table in the main and NGV databases is scanned. The account row is matched by its number; other rows by `user_id`, `member_id` or `subject_id`, or else by email address. Logs that must stay as they are (`lms_audit`, the safeguarding log, settings history, the request log itself) are never touched.
  - A copy (`export`): every row found, with passwords, tokens, hashes, one-time codes and session keys left out. Members download their own from Membership → Your data (five an hour); each download is logged as a closed access request. Staff can download one only against an open access request, and that is audited.
  - Erasure (`erase`):
    - Only a Super Admin erases, and only on an open erasure request. With another Super Admin on the team, it waits for their approval (`privacy_erase` in Approvals). An erasure cannot be "marked done" by hand.
    - It is refused while the person is on the Studio team, holds an admin role, has an open sanction (proposed or appealed), or is the reporter of or named in an open safeguarding concern.
    - Names, emails, phones, birthdays, addresses, notes and guardian, guarantor, next-of-kin and referee details are blanked in every row found, including rows found only by email. The email becomes `erased-…@erased.invalid`, the name "Erased member", and the password is replaced with a random one. Notifications, sessions and tokens are deleted. Money and accountability records stay, without the identity.
    - The request keeps no address afterwards: the case says what was done, not to whom.
  - Studio → People → Privacy: the open requests with days left, open/close/copy/erase. The `privacy` queue (14 days) is on Studio Today and in queue ownership. `privacy_*` actions are management-only; `privacy_erase` is for Super Admins only.
  - Found and fixed on the way:
    - Erasure left the email address on rows found only by email. Fixed.
    - The Super Admins' late-queue notice could run past 600 characters and lose its "and N more" line. It now names as many of the worst six as fit and always keeps the count.
    - A test pattern (`(.|\n)*?`) ran out of PCRE stack on the growing action list; now `[\s\S]*?`.
- **Batch L6d: an import undone as a whole, and a dry run for bulk edits** (audit 2026-12-05, finding 16; `tests/importundo.test.php`, 39 checks; 37 mutations, 36 caught — the one left is the dry run's guard check, which the earlier own-record and staff refusals make unreachable; it is kept so the dry run and the real run stay the same):
  - Member import (`MemberRoster::import`, `undoImport`, `importRuns`):
    - An applied import opens its run first (`member_import_runs`) and keeps what it did to each member (`member_import_changes`): who it added, and for each changed field the old and new value. A dry run keeps nothing.
    - Undo run N, with a reason of at least 10 characters:
      - Members it added are suspended, never deleted. One who has signed in since, or is already suspended, is left as they are and named.
      - Fields it changed go back to what they were. A field somebody changed again since is kept, and named.
      - Each member goes through the desk's own `update()`, so its guards still apply. Reverting is not a sanction: no case is opened.
      - Where a second person must approve this admin's member changes, the whole undo waits for them (`roster_import_undo` in Approvals).
      - A run is undone once. The run records who undid it, when and why; the member log and the audit log say what happened to each.
    - Studio → Members → Import: "Recent imports", each with "Undo this import". `roster_import_runs` and `roster_import_undo` are management-only; undoing needs an Admin, like applying.
  - NGV fines import (`NgvFines::undoImport`, `importRuns`):
    - Undo run N voids every fine it charged that still stands, with "Import #N undone: reason" on each.
    - Each fine goes through the desk's own void (`NgvLedger::staffVoid`): nobody voids a fine on their own account, and above ₦5,000 a second admin approves. What was held or refused can be picked up by undoing the run again.
    - Money already paid towards a voided fine stays on the member's account as credit.
    - Each undo is kept (`ngv_fine_import_undos`) and audited. NGV → Fines → Recent imports shows what still stands from each run, the last undo, and "Undo whole import" (the NGV money trust).
  - Bulk edits (`MemberRoster::bulk(..., $dry = true)`):
    - The same checks, row by row, with the same verdicts ("would apply", "unchanged", "refused" and why). Nothing is written, nobody is told and nothing is audited.
    - A dry run passes the approvals seam, since it changes nothing.
    - The bulk bar always runs the dry run first. Its confirm then says how many would change, how many are already so and how many would be refused, listed, instead of only how many were chosen.
- **Batch L7a: a numbered schema ladder with a drift test** (audit 2026-12-05, finding 17; `tests/migrations.test.php`, 48 checks; 26 mutations, 25 caught — the one left is `up()`'s quick return when nothing is pending, which gives the same result as running an empty list):
  - `db/migrations/NNNN_what_it_does.php`. Each file returns `['up' => function (PDO $main, PDO $ngv, string $driver)]`. DDL is written in SQLite's dialect and run through `Database::execSchema`, so MySQL and Postgres keep working.
  - `0001_baseline` is the whole schema as it stood on 2026-12-06: 243 main tables and 27 NGV tables, taken from every `ensure()` (`0001_baseline.main.sql`, `.ngv.sql`).
    - When a table already exists, for example one the core schema creates at connect, the columns it lacks are added before its indexes.
  - Rules the test holds:
    - Numbers run from 0001 with no gap or repeat.
    - A migration that has run is never edited. Its checksum covers the `.php` and any `.sql` beside it. An edited migration stops the ladder and is named; fix it forward with a new number.
  - The drift test:
    - builds a fresh database from the ladder alone;
    - then runs every `ensure()` in `lib/` on top;
    - fails if any table or column appears that the ladder lacks, naming it.
    - `ensure()` methods stay as the safety net for older deployments, but none of them can quietly change the schema any more.
  - `php tools/migrate.php status | up | new <what-it-does> | shape [--ensure-all] | baseline`. Runs from the command line only.
  - Applied:
    - by `tools/migrate.php up` at deploy;
    - by the cron tick, first, before every other job;
    - one run at a time, with a lock in `app_meta` that goes stale after ten minutes;
    - each migration is recorded in `schema_migrations` with its checksum and time taken, and each run is audited as `migrations_up`.
  - `health.php` reports `schema`:
    - `ok`;
    - `pending`: the cron tick will apply it;
    - `needs_attention`: a migration was edited or a number is missing, and a person must fix it.
    - It also reports `schema_head`.
  - Found on the way:
    - Seven tables (articles, courses, lessons, certificates, quiz_attempts, diary_entries, diary_comments) carry `;` inside comments in their DDL, which `execSchema` would split. The dump now strips comments.
- **Batch L7b: one staff UI kit, NGV staff pages moved onto it, and the label sweep widened** (audit 2026-12-05, finding 18; `tests/staffui.test.php`, 61 checks; 25 mutations run, all caught, checked in a real browser):
  - `partials/staff-ui.php`: six pieces, styled only with the `--afg-*` tokens (`assets/site/staff-ui.css` has no colour of its own).
    - `StaffUi::table($cols, $rows, $o)`:
      - escapes every cell unless it is wrapped in `StaffUi::raw()`;
      - says what it holds (`aria-label`) and scopes its headings;
      - marks number columns;
      - scrolls on a narrow screen;
      - with no rows, shows the empty state instead of an empty grid.
    - `StaffUi::filterBar($fields, $o)`:
      - a GET form whose fields are text, select ("Any" first), date or a tick box;
      - the submit button says what it shows ("Show fines");
      - "Clear filters" appears only once something is set, and keeps the page anchor.
    - `StaffUi::formRow($label, $control, $help, $for)`: the label points at its control, and the help is tied to the control with `aria-describedby`.
    - `StaffUi::emptyState($title, $body, $action)`: announced to screen readers, says what "nothing here" means, and gives a way to act when there is one.
    - `StaffUi::foot()` is one shared confirm `<dialog>` and one toast live region.
      - In page JS: `StaffUi.confirm(text, {go, body})` returns a promise and resolves true only for the go button.
      - Focus starts on "Go back" and returns to where it was.
      - Escape means no.
      - Without `<dialog>`, the browser's own confirm still asks.
      - A form or button with `data-confirm` asks first, by itself.
      - `StaffUi.toast(text, good)` shows a short message.
  - The NGV staff pages:
    - `_staff-style.php` loads the kit, and its colours, type, radius and focus ring now point at the tokens. Green is the exception: no token holds AA contrast on its pale fill, so it keeps its own value.
    - Fines, the book list, the course list and the reading review are light-only (`data-theme="light"`) and carry the kit's dialog and toast.
    - Their `confirm()` prompts are now the kit's dialog, and its "go" button names the action: "Charge 3 fines", "Remove the cover", "Stop them checking".
    - The review desk uses the kit's toast wherever its host page has one.
    - On the fines page, the filter is the kit's filter bar, recent imports is the kit's table, and "no fines" and "no fine matches" are kit empty states with a way on.
  - The bare-verb label sweep now covers `admin/` and `mentorship/`. It found 25 controls in `admin/index.php`, each relabelled to say what it acts on:
    - "Continue" → "Verify code";
    - "Save" → "Save event" / "Save member" / "Save webhook" / …;
    - "Cancel" → "Don't send" / "Keep the current format" / "Go back";
    - "Send" → "Send message" / "Ask the AI";
    - "Preview" → "Preview the draft";
    - the workflow dialog's "OK" → "Confirm", including the fallback in `site.js`.
    - `mentorship/` was already clean.
- **Batch L7c: ship safely — releases and rollback, cron alerts, the outside check, a dependency audit** (audit 2026-12-05, finding 19; `tests/deploy.test.php`, 41 checks, which run real deploys into a scratch folder):
  - `tools/deploy.sh deploy [ref] | rollback [release] | list`:
    - each release is its own folder;
    - `shared/` (secrets, SQLite, uploads, private data) is linked in;
    - a boot check and `migrate up` run before the switch, and a failure switches nothing;
    - `current` is swapped atomically;
    - the health check runs after the switch, and a failure switches straight back;
    - the newest `AV_DEPLOY_KEEP` releases are kept (at least 2);
    - every switch is logged.
    - Rollback is one command and changes code only (ADR 0002 and 0004).
  - `lib/CronHeartbeat.php`:
    - every tick records itself;
    - `health.php` reports `cron` as ok, late (no tick for 20 minutes) or never;
    - when the ticks come back after more than an hour, the Super Admins are emailed how long the cron was gone, and it is audited as `cron_gap`.
  - `.github/workflows/uptime.yml` checks `health.php` from outside every 15 minutes once `AV_SITE_URL` is set. It fails on a site or database outage, on `"cron":"late"`, or on `"schema":"needs_attention"`.
  - CI runs `composer audit --locked`.
    - On its first run it found 8 advisories against PHPMailer 6.12 (header and address injection, among others), fixed only in 7.4.
    - PHPMailer was upgraded to 7.4.1, in `vendor/` and in the `lib/vendor/phpmailer` fallback. The test checks that the two copies match.
    - The only breaking change in 7.0 is that `lang()` and `setLanguage()` became static. Nothing here calls either.
  - DEPLOY.md, "Shipping safely": first-time setup on cPanel, monitor settings, and what is still the owner's to do (branch protection, a staging copy, the choice of uptime monitor).
- **Batch L7d: a README, a handbook, decision records and a writing guide** (audit 2026-12-05, finding 20; `tests/docs.test.php`):
  - `README.md`: what is here, how to start, what to read next.
  - `CLAUDE.md`: the short rules for AI assistants.
  - `docs/HANDBOOK.md`: the layers, eight invariants, and "Adding a control" step by step (rule, capability, page, schema, test, mutate, record).
  - `docs/adr/`: eight records, covering:
    - the format itself;
    - forward-only migrations;
    - the staff UI kit;
    - releases and rollback;
    - two people for lasting harm;
    - the hash-chained audit;
    - one SQL dialect for three drivers;
    - committed `vendor/`.
  - `docs/writing-guide.md`: verb + object for buttons, and formulas for confirmations (question, consequence, named go button, "Go back"), errors (what happened, why, what to do), empty states (what, why, action), toasts and emails.
  - The docs test keeps them true:
    - every link and every repository path they name exists;
    - every function, constant and list they tell you to use is real (`HOLD_ABOVE` = ₦5,000, `av_csrf_require`, `$managementOnly`, `NgvAccess::MAP`, `Approvals`, `AdminAudit::log`'s signature);
    - the ADRs are numbered without gaps, indexed, and complete;
    - the guide's banned words are exactly what the sweeps refuse.
- **Batch L7e: the Studio on the staff UI kit** (audit 2026-12-05, finding 18, finished; `tests/staffui.test.php`):
  - `admin/index.php` loads the kit (`StaffUi::head()`, `StaffUi::foot()`); the Studio's own toast element is gone.
  - Every question the Studio asks is the kit's confirm dialog: 49 `confirm()` calls in `admin/app.js` and 6 in `admin/site.js`, through one helper, `ask(question, goLabel, detail, backLabel)` (also `AvAdmin.ask`).
    - Each go button names what it does ("Delete event", "Revoke access", "Send to 12 members"); "Go back" is the default and is focused first.
    - The consequence moved out of the question into the line under it, as the writing guide asks.
    - The "migration stopped part-way" question used to say "OK carries on… Cancel leaves it alone"; it now offers "Carry on migrating" and "Leave it".
    - `site.js` keeps its own workflow dialog for questions that need a note or a time; its plain yes/no questions are the kit's.
  - Every message is the kit's toast. `toast(m, good)`: `good === false` shows a failure; left out, a message that reports one ("Could not…", "Failed", "…refused") is shown as one. The three `alert()` calls are toasts too.
  - One table look: 19 tables (attendance, donors, learners, AI Ops, database, finance packs, queue owners, panels) carry `.sui-table` and say what they hold (`aria-label` or a caption). The old base rules for `.att-table`, `.tbl`, `.db-table` and `.fin-packs` are gone from `admin.css`; only what differs stays.
  - 39 list-level "nothing here" messages are the kit's empty state (`emptyHtml(title, detail)`, escaped). One-line notes inside a record stay as they are.
  - In the Studio the dialog's go button is the Studio's primary and "Go back" its outline button, so the two never look alike in either theme.
  - The kit's failure toast now holds contrast in dark (white on the dark theme's light red failed; navy ink passes). The kit had only been used on light-only pages before.
  - Tests: the Studio loads the kit; no `confirm()`/`alert()` in `admin/*.js` (a sweep that skips comments, strings and `x.confirm`); every literal go label is a verb and its object; every data table is the kit's and named; the old table rules stay gone. Each guard was broken once to see the test fail.
  - Driven in Chromium: sign-in; the dialog (labels, modal, focus on "Go back", Escape is no, the go button is yes); success and failure toasts; People empty → add → delete through the dialog; tables on Database and AI Ops; dark theme. axe: clean on these screens in both themes except AI Ops' severity tags, which fail contrast on the code before this change too (left for its own fix).
- **Batch M1: member messages — the daily affirmation, the weekly digest and the welcome series** (Member Engagement Framework, 2026-12; `docs/member-messages.md`, ADR 0009; `tests/engage.test.php`):
  - `lib/Engage.php`: a declaration queue where one person writes and another approves; a reserve that covers days nobody scheduled; each day's edition fixed once at 05:00 Lagos; both publishers warned once a day below 14 days scheduled or 7 in reserve.
  - Members choose in the portal (Membership → Messages from Afrovanguard): the affirmation at their own time in their own zone, the weekly digest, the welcome series, email / SMS / WhatsApp, and a pause until a date. Settings are read at the moment of sending.
  - Today shows the affirmation as copyable text for everyone; the branded card is a separate link.
  - The weekly digest is built on Friday from events, the Diary and projects, and goes out Monday from 09:00 member time only once a publisher has written the note and approved it.
  - The welcome series: six messages over the first 14 days, one per tick, only for members who joined after it began.
  - `lib/EngageChannels.php`: portal, email (bulk, one-click unsubscribe), SMS through Termii with Africa’s Talking as the fallback, WhatsApp through Kapso with one approved template. SMS and WhatsApp stay off until their keys are set in System → Member messages.
  - Every send is logged once per message, member and channel before the provider is called; the stop link needs no sign-in but never acts on a GET.
  - Studio → Member messages: the queue, approvals, the digest, channel status, a test send (admins), and 30-day measures. Migration `0002_member_engagement`.
- **Batch M2: member messages that know their reader** (2026-12; `docs/member-messages.md`, ADR 0011; `tests/engagelevels.test.php`):
  - Engagement levels from clicks, replies, “I declare it”, reading Today, sign-ins and centre check-ins (`lib/EngageLevels.php`); they change how often, never whether, a member hears from us. Two “we miss you” notes for quiet members.
  - Lists the team can edit and broadcasts with two-person approval, sent at member time outside quiet hours (`lib/EngageLists.php`, `lib/EngageBroadcasts.php`).
  - Each copy written for its reader from true facts (`lib/EngagePersonal.php`); optional AI drafting, rework, timing and personalising, off by default and checked (`lib/EngageAi.php`).
  - Provider limits on every send (`lib/EngageGuard.php`): quiet hours, the SMS window, weekly caps by level, WhatsApp’s tier, per-minute rates, Meta’s 131056/131049 rules, a pause on 429, bounded retries.
  - The library of words for 19 seasons and the tenets, no religious wording, and seasonal email dressing (`lib/engage_messages.php`, `lib/EngageLibrary.php`, `Mailer::shell` options).
  - Tracked, signed links (`portal/go.php`); “I declare it” on Today; WhatsApp template creation through Kapso; webhook events for affirmations, digests, broadcasts and failures.
  - The Cloudflare Worker (`workers/engage-relay/`, `tasks/engage-worker.php`, `lib/EngageWorker.php`). Migration `0004_engagement_levels`.
- **NGV: contact an admin, and fines escalation** (2026-12):
  - A member’s message to the admins and a fine review go by email to `AV_NGV_ESCALATION_EMAILS` (default academy@ and cacentre@afrovanguard.org.ng; System → NextGen Vanguard), with the member as reply-to (`lib/StaffContacts.php`).
  - A fine review nobody decides in `AV_NGV_REVIEW_ESCALATE_DAYS` (default 3) is sent again to those mailboxes and the deciders, once (`Sanctions::sweepReviews`).
  - Super Admin lookups now read the admin roster (`StaffContacts::superadminIds`) instead of a role on member accounts that new Super Admins never had, in Sanctions, QueueOwners, Nudges, AdminAudit, ReportPacks and Safeguarding.
- **Batch S1: the Studio organised by job** (ADR 0010, `docs/admin-structure.md`; `tests/studioregistry.test.php`).
- **Batch C1: the Afrovanguardism page and a content pass** (`philosophy/`, `lib/philosophy_content.php`; `tests/philosophy.test.php`).
- **Batch W1: outbound webhooks that are safe to turn on** (`docs/webhooks.md`; `tests/webhooks.test.php`): https to public addresses only, pinned; secrets shown once and rotatable; leased sends, backoff, auto-pause with email; every action audited; internal events never sent. Migration `0003_webhook_safety`.
- **Batch F1: form protection** (2026-12; `docs/form-protection.md`, ADR 0012; `tests/formguard.test.php`):
  - `lib/FormGuard.php` guards contact and mentor sign-up, birthday wishes, Diary subscribe and comments, NGV registration and summit tickets. Answers: pass, held, blocked (told it worked), limited (told to wait).
  - A staff block list: IP or range (v4 and v6; not wider than /8 or /32, never your own connection), email, domain and subdomains, phone however typed, name, phrase, country. Entries can end and count their hits.
  - Limits: one IP 6 an hour per form and 40 a day in all (`AV_FORMGUARD_IP_DAY`); one email 4 a day per form. 5 refusals in 24 hours block an IP or email for 7 days.
  - Cloudflare Turnstile when its keys are set, in "score" or "required" mode. A spam score from links, shorteners, phrases, repeated text, speed, disposable email and capitals: 5 is held, 9 is blocked.
  - Studio > Oversight > Form protection: the held queue (release by email to the staff address, or discard and block), the block list and 7-day counts. Blocks, unblocks and releases are audited. Migration `0005_form_protection`.
  - The safeguarding report form is not guarded, so a report is never held (ADR 0012).
  - The country header is believed only from Cloudflare or `AV_TRUSTED_PROXIES` (`av_peer_is_proxy()`), as the client IP already was.
  - Decisions and their IPs are kept 30 days and pruned by the daily cron as well as on submissions, so a quiet site keeps the promise.
  - Tests cover each layer, both Turnstile modes, every limit, each score signal, release, discard with block, expiry, unblock and pruning. Each guard added in this batch was broken once to see a test fail.
- **Batch C1: Circles of Influence, phase 1** (2026-12; `docs/circle-of-influence-PLAN.md`, ADR 0013; `tests/circles.test.php`):
  - `lib/Circles.php`: a Lead opens a circle for a level below theirs; members of that level and pool ask to join; the Lead accepts or declines. A place in a circle is an active mentorship with the Lead (`origin = 'circle'`), ended when the member leaves, is removed or the circle closes.
  - Refused in the server: an unapproved mentor leading, a Lead less than `circles.lead_level_gap` above the circle, more than `circles.max_led` open circles, asking at another level or from another pool, a full circle (`circles.size`), a second circle (`circles.one_circle_per_member`), removing without a reason, partner groups other than two or three.
  - Accountability partners in joining order, re-made on every join and leave; the Lead can set them by hand. No one is left alone while a circle has two members.
  - "Find a circle" replaces "Find a mentor" on `/mentorship/`, How it works, site search and the portal. The page shows Your circle (Lead, members, partner, sessions), Circles you lead (requests, members, remove, close) and Start a circle.
  - API actions `circles`, `circle_open`, `circle_ask`, `circle_respond`, `circle_leave`, `circle_remove`, `circle_pairs`, `circle_close`: same-origin, rate limited. Migration `0006_circles`.
  - Tests cover every refusal, the mentorship made and ended, pairing and re-pairing, closing, and the page as a member, a Lead and a non-member. Each guard was broken once to see a test fail.
- **Batch C2: Circles of Influence, phase 2: the weekly Influence Session** (2026-12; ADR 0014; `tests/circlesessions.test.php`):
  - `lib/CircleSessions.php`: the Lead schedules one session for the circle; it makes one `mentor_sessions` row per member (`circle_session_id`) and one Calendar invite for all. Attendance goes through `Mentorship::markAttendance()`, so consistency, health and promotion count it.
  - Refused in the server: anyone but the Lead scheduling, cancelling or marking; a time that is missing or past; a circle with no members; marking before the session starts; cancelling a held session; a commitment shorter than 8 characters, for someone not on the roll, or written by anyone but the member or the Lead; a check-in by the owner, by anyone but their partner, or twice in 12 hours.
  - Commitments filed with source `circle`, due the day before the next session; the Lead answers for them on the escalation ladder; a partner can see the title and date only and cannot close one.
  - The cron sends one mid-week reminder per held session where a partner's commitment has no check-in (`circles.nudge_after_days`). New rules `circles.session_minutes` (60) and `circles.nudge_after_days` (3). Migration `0007_influence_sessions`.
  - API actions `circle_sessions`, `cs_schedule`, `cs_cancel`, `cs_attendance`, `cs_commit`, `cs_checkin`: same-origin, rate limited.
  - Tests cover each refusal, the per-member rows, attendance on them, the due date, who can manage a commitment, the partner view without a miss reason, check-ins and the once-only nudge. Each guard was broken once to see a test fail.
- **Batch C3: Circles of Influence, phase 3: running circles from the Studio** (2026-12; ADR 0015; `tests/circleboard.test.php`; runbook `docs/circles.md`):
  - Studio > Mentorship > Circles (management roles only): the board of open circles with three flags (Lead not in a circle, no session in 21 days, under 3 members after 30 days), unplaced verified members, and open requests to move.
  - `Circles::staffPlace()` uses the same path as a Lead's accept. `Circles::staffMove()` needs a reason of 5+ characters, checks the target before ending the old place (a refused move changes nothing), and never sends the reason to the old Lead.
  - A member may hold one open request to move (`circle_move_request`); only staff read the reason. Closing a request needs a note, which the member is sent.
  - Refused in the server: placing someone already in a circle, outside the circle's pool, at the wrong level, or into a full or closed circle; moving someone not in a circle, into their own circle, or without a reason; a second open request; closing a closed request. Place, move and close are audited.
  - Migration `0008_circle_moves`. API actions `circles_board`, `circles_place`, `circles_move`, `circles_move_close` (CSRF, management only).
  - Tests cover each refusal, the flags, the unplaced list, the emails sent and the reason not sent. Each guard was broken once to see a test fail.
- **Batch C4: Circles of Influence, phase 4: territories and the Influence Journal** (2026-12; ADR 0016; `tests/influencejournal.test.php`):
  - `lib/InfluenceJournal.php`: `member_territories`, `influence_journal` and `commitments.territory`. Migration `0009_influence_journal`.
  - Refused in the server: an unknown territory, or one the member did not pick (once they have picked any); tagging someone else's commitment unless you answer for it; an entry under 10 or over 5,000 characters, of an unknown kind, linked to someone else's commitment; sharing with a Lead when not in a circle; a shareable story without consent; anyone but the author editing or deleting.
  - A Lead reads only `lead` and `shareable` entries written for them, only while the member is in their circle; a new Lead inherits nothing. Staff see shareable stories with consent only. Changing the kind withdraws consent.
  - Page `/mentorship/journal/` (and `?member=` for the Lead, 403 for anyone else). API actions `journal`, `journal_member`, `territories_set`, `commitment_tag`, `journal_write`, `journal_update`, `journal_delete`: same-origin, rate limited. `cs_commit` takes an optional `territory`.
  - Tests cover each refusal, who sees what, consent and its withdrawal, the move to a new Lead and the per-territory summary. Each guard was broken once to see a test fail.
- **Batch C5: Circles of Influence, phase 5: the Influence Report, written together** (2026-12; ADR 0017; `tests/influencereports.test.php`):
  - `lib/InfluenceReports.php`: `influence_reports`, `influence_report_witness`, `influence_report_thread`. Migration `0010_influence_reports`. One report per member per programme session.
  - Refused in the server: anyone but the circle's Lead starting reports, or for a session not yet begun; writing anyone else's part; an unknown recommendation; a partner note under 10 characters, or from someone who is not a current partner in that circle; a comment from anyone but the member and the Lead; a correction outside review or from anyone but the member; sending without an assessment and a recommendation; agreeing while a correction is open; resolving by anyone but the Lead or staff, or without a note; any edit once final.
  - A partner sees only their own note. Private journal entries are never counted. Facts freeze when sent and are counted again only when a correction is resolved. No score anywhere.
  - Page `/mentorship/report/?id=`. API actions `report`, `report_start`, `report_member`, `report_lead`, `report_witness`, `report_comment`, `report_correct`, `report_resolve`, `report_send`, `report_agree`: same-origin, rate limited. Studio `reports_resolve`, audited. The daily cron opens and finalises reports.
  - Tests cover each refusal, who sees what, the counting of facts, freezing, a correction holding review open, the partner who moves circles and the cron. Each guard was broken once to see a test fail.
- **Batch C6: Circles of Influence, phase 6: confidential feedback on Leads, and concerns** (2026-12; ADR 0018; `tests/leadfeedback.test.php`):
  - `lib/LeadFeedback.php`: `lead_feedback`. Migration `0011_lead_feedback`. One per member, Lead and programme session.
  - Refused in the server: feedback from anyone not an active member of the circle, from a member who attended no session in the programme session, from the Lead, outside the window; a missing or unknown answer; moderation without a reason to hide, twice, or by the Lead it is about.
  - The Lead sees nothing until the window closes, then totals only and only from 3 or more, with approved comments in no order. No names, ids or dates. A changed comment waits for staff again. Staff see the safety count at once, never who.
  - `Safeguarding::report` takes source `circle`: the Lead of the member's circle is named whatever the category, so the Lead cannot read it.
  - API actions `lead_feedback`, `lead_feedback_give`, `lead_feedback_results`, `circle_concern`: same-origin, rate limited. Studio `leadfb_moderate`, audited.
  - Tests cover each refusal, the window, the threshold, moderation, the safety count and a concern against a Lead who is the safeguarding lead. Each guard was broken once to see a test fail; the Lead check in `eligibility()` is a second guard behind `placeOf()`.
- **Batch C7: Circles of Influence, phase 7: the promotion path** (2026-12; ADR 0019; `tests/leadershippath.test.php`):
  - `lib/LeadershipPath.php`: `circle_nominations`. Migration `0012_leadership_path`. Required training per level in `app_meta` (`leadership_training`).
  - Refused in the server: a nomination by anyone but the member's own Lead, without a latest final report saying ready, for oneself, with a short statement, or while one is in progress; a reviewer named by anyone but the committee, inside the circle chain (the member, their circle, their Lead, any Lead above) or below the level; a review by anyone but the named reviewer, without a verdict or written finding, or twice; putting it to the committee before a supporting review, twice, or by the member, Lead or reviewer; a deployment by anyone but the committee, before promotion, twice, or for an unapproved mentor.
  - `QuestDesk::promote` and a review that promotes refuse while a required course is unfinished. Fixed: `QuestDesk::recommend` returned the audit log's row id instead of the recommendation's.
  - API actions `lp_nominate`, `lp_withdraw`, `lp_review`: same-origin, rate limited. Desk ops `lp_assign`, `lp_forward`, `lp_deploy`, `lp_training`, audited.
  - Each guard was broken once to see a test fail. Deployment's level and size checks are second guards behind `Circles::staffPlace`, which refuses a wrong level or a full circle.
- **Batch C8: Circles of Influence, phase 8: the network view** (2026-12; ADR 0020; `tests/circlenetwork.test.php`):
  - `lib/CircleNetwork.php` builds the tree of open circles and the impact totals. No new table or migration.
  - `/mentorship/network/` refuses anyone who is not a signed-in organisation member.
  - Members are never named, only counted. Impact counts only kept commitments with a territory and shareable journal entries; private and Lead-only entries are never counted. Any count from 1 to 2 is withheld as "fewer than 3".
  - A loop in the records is broken at a root so the page always draws.
  - `forViewer()` and `highlights()` return circle names and counts only; a hidden count never appears in a highlight.
  - Tests cover the parent rules, generations, the viewer's chain, the loop, the small-count rule, the territory counts, the period filter and that no name, email or entry text reaches the impact figures. Each guard was broken once to see a test fail.
- **Batch T1: the team's chat, emails, people page and register** (2026-12; `docs/team-chat-design.md`):
  - Team Chat moved out of the portal to `/community/`, full screen, for org members only. Others signed in, and any `?space=` link, go to the Community feed; signed-out visitors go to sign-in. `#chat` and the portal's menu, tab and sheet lead there; the menu keeps an unread count (`portal/chat-badge.js`).
  - Redesigned after Slack (desktop) and WhatsApp and Slack mobile (phone): the channel list with latest messages as the phone's home screen, bubbles, one colour per person, pinned dates, a one-row message box with formatting behind Aa. Fixed: the message box shrank and hugged the right edge.
  - Emails (`lib/CommunityMail.php`, `tests/communitymail.test.php`): everyone is asked to welcome each new org member, the newcomer is welcomed, and the bot greets them in #general; every Monday 08:00 Lagos time a digest of last week's messages, each reader seeing only channels they may read. Each kind can be stopped from a signed link or the API. A quiet week sends nothing.
  - "Our people" and "Organogram" are in the site's About menu and footer; `/team`, `/our-team`, `/our-people`, `/leadership` and `/staff` redirect to `/people/`.
  - The Leadership & Personnel Register (`lib/TeamRegister.php`, `tests/teamregister.test.php`) puts 50 people on `/people` once, linked to their accounts by email or by a unique full name, never by a single name. Admins can re-run it (`team_register`).
  - The floating Accessibility button is off on every page; the panel opens from the footer, the portal's menu, `/accessibility/` and Alt+Shift+A. A page can bring it back with `data-a11y-fab` on `<body>`.

- **Batch G1: the /give page, smarter** (2026-12; ADR 0021; `tests/giveplace.test.php`, `tests/give.test.php`):
  - `lib/GivePlace.php`: `av_give_plans`, `av_give_credits`. Migration `0013_give_placement`, which also adds `av_appeal_items.pledged_ngn`. One urgency order (`queue`, `score`) for the page, the placer and Chioma.
  - "Give an amount, we place it" on `/give` shows what the amount buys before paying (`place_preview`). Each item takes whole units or any amount. Each urgent target offers "₦X finishes this". Items within a category put nearly-finished ones first. "Ask Chioma where to give" opens her with the question; her new `give_where` tool answers from the same queue and links to `/give/?give=` or `?for=`.
  - Refused in the server: lines from the browser (the plan is made again from the amount); an amount under ₦100 or over ₦50,000,000; a target that is not open, malformed, or on a draft appeal; placing in another currency; a payment whose plan cannot be held. Nothing is credited before verification, and nothing twice. The verified amount wins over the planned one. A target takes no more than it needs. "Only" money never moves to another target.
  - Placement runs in `Donations::storeIfNew`, the one road a verified gift takes, and is logged to `AdminAudit` (`give`, `place_settle`). The thank-you lists where the money went, read back from the credits.
  - Staff who can open `/give/manage.php` see links on `/give` to edit each appeal, and the page is not cached for them.
  - Each of 13 guards was broken once and a test failed. A fourteenth turned out redundant (zeroing held money on funded, which the cap already ensures) and was removed.

- **Batch G2: the same give sheet on each appeal's page** (2026-12; ADR 0021; `tests/give.test.php`):
  - `/give/<slug>/` now opens the `/give` sheet (`partials/avgv-sheet.php`, `assets/site/avgv.js`): whole units or any amount toward an item, and "Give toward this" / "₦X finishes this" on each open need. The old one-item sheet (`give/pay-sheet.js`) is gone. It sent every item gift to the general fund, and nothing was credited to the item.
  - One helper decides each button (`avgv_item_attrs`, `avgv_placeable` in `give/avgv-view.php`). A row in GivePlace's queue carries its target. Any other money row ("any number welcome", or an appeal that is not live) sends a plain gift to its own appeal, named for the item. Before this, such a row on `/give` opened a sheet the server then refused.
  - Each of 3 guards was broken once and a test failed: the placeable check, the cap at what a line still needs, and escaping of the title.

- **Batch G3: edit an appeal's items** (2026-12; `tests/appealitems.test.php`):
  - The Items tab in `/give/manage.php` had add, hide, delete, "+1 covered" and a picture, but no way to change an item once made. Each row now has "Edit item", which loads it into the same form. "Save changes" sends its id, so `Appeals::saveItem` updates that row. Every item action reloads onto the Items tab (`#items`).
  - Each appeal's public page shows staff (the same test as `/give/manage.php`) "Edit this appeal" and "Edit its items", and is not cached for them.
  - Refused in `saveItem`: an edit that takes a priced item's price to nothing, and an edit to an item that does not exist (it used to answer "saved"). An item changed to "in kind" drops its figure. Each of the 3 guards was broken once and a test failed.

- **Batch M1: daily affirmations in Afrovanguard's voice** (2026-12; `tests/engagelevels.test.php`):
  - The harmattan, rainy-season and exam seasons are gone. Their weather lines replaced the ethos rotation for about eight months a year ("This harmattan I drink water…"). No fixed season now runs longer than a month.
  - The library (`lib/engage_messages.php`) is rewritten to the standard of the creed: short, bold first-person declarations of who a member is and what they take on, written to motivate. The lines are new; none copies or pads a creed or anthem line. The AI draft prompt (`EngageAi::draftAffirmations`) asks for the same.
  - Tests: an ordinary day gets an ethos line, no season runs over a month, and every seasonal line names the movement or its ethos. Each guard was broken once and a test failed.
  - The motto under the greeting on Today (and its echo at the foot) was always "Your life is becoming the evidence of your leadership." It now changes each day, in turn through 31 mottos in `lib/engage_messages.php` (`EngageLibrary::motto`), so none repeats within a month. Tests: it changes from one day to the next, and none repeats until the list has gone round. Making it constant fails both.

- **Batch P1: LCASP 2027 at /lcasp/** (2026-12; `tests/lcasp.test.php`, ADR 0022):
  - The retired LCASP 2026 page is replaced by LCASP 2027 (`lcasp/index.php`), built from the LCASP 2027 Framework. Its words are in arrays at the top of the file. It is ordered for a reader, in STS colours (`lcasp/lcasp.css`) and the site's own type.
  - `/projects/sts/lcasp(.html|/)` redirects to `/lcasp/`. The sitemap, the STS programme list, the home card and the site facts point there. The programme's name is now "Lagos Community Schools Advancement Project".
  - Interactive parts (`lcasp/lcasp.js`): the year stepper, the one-centre or network switch, the money tabs, the sponsorship picker, and one-at-a-time accordions. Without JS everything shows.
  - The Project Lead's pay and commission, the logistics ceilings and the framework's working notes stay off the page. A test fails if the pay terms appear.
  - The site navigation (`partials/avh-chrome.php`, copied into `index.html` and rebuilt into the static pages): the phone menu now has the logo and a search field at its top. The Chioma and accessibility buttons are hidden while the menu is open; the Chioma button sat on Donate. LCASP 2027 is listed under Street-To-Stardom in both menus. Tests in `tests/avhchrome.test.php`; `tests/sitesearch.test.php` now counts three search controls.
  - The navigation, second pass: each phone menu section has a one-line description, and popular pages (Events, Volunteer, LCASP 2027, Our ethos) sit under the search. Section links show two to a row, and no section lists the same address twice. Desktop search is an icon (Ctrl K still opens it), which leaves the header less crowded. Tests in `tests/avhchrome.test.php`; `tests/sitesearch.test.php` checks the icon.
  - LCASP redesigned as an Afrovanguard page in STS colours, with the owner's approved hero and original wording; a test fails if the STS site's sections or lines come back. Phones have their own layout. Playful parts: a dot funnel, a gift slider worked out from the budget, value cards that turn over, a School Storm countdown and a help chooser. Tests in `tests/lcasp.test.php` check the gift sums against the budget and the values against the ethos.
  - LCASP moved into Street To Stardom at `/projects/sts/lcasp/`. The short `/lcasp` and the old `lcasp.html` forward there with a 301, and also on their own where the `.htaccess` rule is missing. The menus, home card, STS list, sitemap and site facts point to the long address. Tested under Apache, with and without the rule.

- **Batch P2: the People page hero and layout** (2026-12; `tests/peopledirectory.test.php`, `tests/organogram.test.php`):
  - The People hero now uses the site's major-hero pattern, as on About and Projects. The serif headline is large on the left. The line and two buttons ("Join the team", "See the organogram") sit on the right, with no eyebrow and no gold italic word. A row of faces and the head count closes the hero. The organogram link moved from the toolbar into the hero, so it appears once.
  - The People column is now 1360px wide, so the hero and the sections share one edge. The launcher gutter (96px from the viewport edge) still applies.
  - A layout bug is fixed. A `:not()` rule outranked the span rules, so each directorate took half the row and its names broke word by word. Now a body of three or more people takes the full row, and one or two sit side by side. Section descriptions sit under their headings. Two leaders share the row in halves.
  - The tests check the hero pattern against `avpj.css`, the faces and count, and the full-row rule. The old `:not()` rule was put back once, and a test failed.

- **Batch P3: one hero pattern across the major pages** (2026-12; `tests/majorhero.test.php`):
  - The About/Projects hero (big serif headline left; line and two buttons right; no eyebrow) is now a shared component, `.avh-mhero` in `assets/site/avh.css`. Become a mentor (which had no hero), Reports (which used the legal-page header) and IQ (small title, emblem and eyebrow) use it. IQ's numbers sit under a hairline at the foot.
  - The Organogram and Afrovanguardism heroes follow the same pattern in their own sheets. On Afrovanguardism, the one-word headline takes its own width so it never runs into the side column, and the definition sits below as one serif statement. Franchise loses its eyebrow.
  - Left as they are, on purpose: the project detail pages (photo heroes), Donate (the form), Ethos (the book cover), Anthem (dark, ceremonial), the legal documents and the signed-in gates.
  - The forwarding stub `projects/sts/lcasp.html` is no longer counted as a page: it is out of `DocStream::PAGES`, and the analytics sweep skips forwarding pages that are noindex. This fixes three failures left from Batch P1.
  - Tests: each page's hero has its headline, a side with a button, and a breadcrumb, and has no eyebrow. Putting an eyebrow back on Reports failed the test.
  - Follow-up: on Afrovanguardism the definition now sits beside the one-word headline as the hero's line, and the "ordinary day" lede sits below a hairline in body text. Reports' list now starts on the hero's left edge (`.rep-col` in `assets/legal.css`) instead of sitting centred in a narrower column. Every hero button was checked: each reaches a real page or an id on the page.

- **Batch P4: profiles that fill themselves in** (2026-12; `tests/personrecord.test.php`, ADR 0023):
  - `lib/PersonRecord.php` reads a person's record live. A profile now shows the bio (or a plain summary when there is none), **Member since** (the earliest evidence), **Tasks completed**, and **Projects executed** split into led, collaborative and solo, then a dated journey. It shows counts only: no goal or task title reaches the page.
  - Each person controls it from the portal's new "Your People profile" card (`portal/people-profile.js` → `portal/people-listing.php`, actions `activity_show` and `activity_hide`): own row only, CSRF-checked, logged. The same card puts them on or off the People page, which had an API but no button until now. Migration 0014 adds `team.activity_hidden`. Nobody under 18 shows tasks, projects or certificates.
  - Project Directors are listed under the Board of Directors as well as in their directorate. Their Board card names the directorate. The Board filter finds them (`data-group` is now a list), and the organogram seats them on the Board. The People page's spotlight is now headed "Trustees".
  - A SQLite trap is fixed before it shipped: PDO binds as text, and a computed integer never equals text, so every goal read as shared. The comparison now uses `CAST(? AS INTEGER)`.
  - Five guards were each broken once: no cast, ignoring the switch and the age rule, no Board listing, no organogram seat, and "Leadership" back. A test failed every time. The full suite passes.
  - Follow-up (profile design and social links):
    - **Layout:** the profile is now a hero (portrait, name, role, where they sit, location and member since, the badge, social icons) over two columns: About and the journey on the left, and on the right "The record" (tasks completed, projects executed) and "Get in touch". It is one column on phones.
    - **Social links:** LinkedIn, X, Instagram, Facebook, TikTok, YouTube and a website (`AV_TEAM_SOCIALS`). A link must be https and on the network's own host (`av_team_social_ok`), both when saved and when shown. An older http link from the Studio is shown as https; a link off its network is not shown.
    - **Self-service:** members add their own links in the portal card ("Save my links" → `people-listing.php?action=socials`, `av_team_set_socials`): own row, CSRF first, rate-limited, logged.
    - **Trustees:** the spotlight now takes the CFO as well (President, Council Chair, COO, CFO).
    - Tests in `tests/personrecord.test.php`; `tests/peopledirectory.test.php` was updated for the new contact card. The renderer's host check, the save-time host check and the CFO were each broken once, and a test failed each time.
  - Second pass on the profile: the record (member since, tasks completed, projects executed) moved into the hero's empty right side, and becomes a strip under the name on tablet and phone. Social links show once, as icons under the name; "Get in touch" is the email button, or a pointer to the links and Contact Afrovanguard. The automatic About sentence states the post, where it sits and the projects (`PersonRecord::summary`), and no longer repeats the counts. Tests updated in `tests/personrecord.test.php` and `tests/peopledirectory.test.php`.

- **Batch P5: meeting notes from Claude become diary entries** (2026-12; `tests/meetingdiary.test.php`, ADR 0024):
  - **The connector.** `/mcp` is a remote MCP server with three tools: `create_diary`, `record_attendance` and `find_member`. The REST equivalents are `POST /api/diaries`, `POST /api/attendance` and `GET /api/members`. All of them call `lib/MeetingDiary.php`.
  - **Sign-in.** People sign in once through OAuth 2.1 (`lib/McpOAuth.php`, `/oauth/*`): dynamic registration, PKCE S256 only, hashed tokens, a refresh token replaced on every use, and replays revoked. They see and disconnect apps at `/oauth/connections.php`.
  - **Who may post.** Only account admins, admins in `AdminRoles`, and members with the `Secretariat` work role. Every post and every attendance record is written to the audit log under the person.
  - **The entry.** A meeting becomes a private diary entry with Decisions, Action items and Attendance tabs, shared with the matched attendees.
  - **Attendance.**
    - Members are matched by email, then by an exact name that only one member has.
    - Anyone unmatched is returned with the reason.
    - Only on-time attendance counts.
    - A poster's own line counts only when someone else records it.
  - **Quarterly figures.**
    - Commitment = management meetings, Circle of Influence sessions and tasks kept on time, over everything expected.
    - CPI = commitment × 10; 500 passes.
    - The daily cron issues each certificate once the quarter has ended; anyone can check one at `/certificates/commitment.php`.
    - Studio → People → Meeting diaries lists the diaries and the quarter's figures. It is admin-only.
  - Migration 0015 creates the six tables.
  - `.htaccess` passes `Authorization` through and routes discovery, `/api/*` and `/mcp`. `router.php` mirrors these routes.
  - **Bug fixed before shipping.** The certificate and OAuth pages called `render_head` without loading `lib/partials.php`.
  - **Mutation checks.** 17 guards were each broken once, and a test failed every time: the posting role, the suspended check, the search refusal, on-time and own-record counting, ambiguous names, issuing before a quarter ends, task due dates, https redirects, public clients only, registered redirects, PKCE, code reuse, refresh replay, rotation, suspended tokens and expiry.

- **Batch P6: AI on People profiles** (2026-12; `tests/profileai.test.php`, ADR 0025):
  - **Members' own bio.** The portal's "Your People profile" card now has a bio box with "Save my bio" (`av_team_set_bio`): own row only, CSRF first, rate-limited, logged, plain text, no links, at most 1,200 characters.
  - **AI draft.** "Draft my bio with AI" (`ProfileAi::draftBio`, `portal/people-listing.php?action=bio_draft`) fills the box and saves nothing.
    - **Inputs:** what the profile shows, plus the person's own notes. A hidden record and anyone under 18's record stay out, and so do emails and task titles.
    - **Refused** if it fails the house checks, does not name the person, or gives a number the facts did not.
    - **Limits:** six drafts an hour; every draft is logged. The button is hidden when no AI provider is available.
  - **The assistants know the team.** `ProfileAi::teamBlock` adds the public team to the brief that Chioma and AvBot use: names, posts, where each post sits and profile links, under its own budget.
    - Left out: anyone hidden, anyone under 18, and all contact details, birthdays and bios.
    - Names are flattened, so they cannot add lines to the prompt.
  - **Brief refresh.** Every team change now emits `people.updated` (`av_team_changed`), which `AiKnowledge` already listened for. Nothing emitted it before.
  - **Mutation checks.** 16 guards were each broken once, and a test failed every time: the record when hidden, the record for minors, the number check, the name check, the house checks, minors in the brief, name flattening, the budget, note sanitising, links, tags and length in bios, the change event (in two places), the team block itself, and the draft rate limit.

- **Batch P7: profiles in every search engine, impact records, "Ask about"** (2026-12; `tests/personimpact.test.php`, ADR 0026, research in `docs/research/2026-12-people-in-search.md`):
  - **Search data.** The profile carries a full schema.org ProfilePage/Person (`PersonImpact::jsonld`): post, the visible description, the organisation, `sameAs` from the member's checked links, certificates, Volunteer of the Month and Diary writing. There is no image unless a real photo exists, and never an email.
  - **Who is indexed.** A profile is indexable only with a bio of 80 characters or more, or a record. Otherwise it is served noindex, follow. Anyone under 18 is always noindex, and their structured data carries the name only.
  - **Every engine.** Indexable profiles are in `sitemap.xml` for Google. `lib/IndexNow.php` (key at `/indexnow.txt`) sends Bing, Yandex, Naver, Seznam and Yep only the profiles that changed, including those that left. A refused submission is retried, and it never runs from tests.
  - **Ownership tags.** Google, Bing and Yandex verification meta tags come from `AV_*_SITE_VERIFICATION`.
  - **Impact record.** `/people/<id>-<slug>/impact/` is printable and noindex. Each statement links to its proof. There is no CPI or percentage. A hidden record or a minor redirects to the profile.
  - **"Ask about <name>".** `people/ask.php` and `ProfileAi::answer` answer from the profile alone.
    - Questions are not stored.
    - The endpoint is same-origin, limited to 8 questions per visitor in 10 minutes and 150 per profile a day.
    - An answer with an unbacked number, an email, a link or a banned word becomes "The profile does not say."
    - There is no box for minors, or when no AI provider is set up.
  - **Automation.** The daily rung `people_search` (cron and the AI Ops board) handles IndexNow, the sitemap, and a monthly portal nudge to adult members whose profile is too thin. The portal card shows the "How you appear in search" checklist.
  - **Mutation checks.** 23 guards were each broken once, and a test failed every time. The full suite passes.

- **Batch P8: People profile management with guards** (2026-12; `lib/ProfileAdmin.php`, `tests/profileadmin.test.php`, ADR 0027):
  - **Studio actions.** The Team directory's add, edit, hide/show and remove now go through `ProfileAdmin`. All three API actions (`team_save`, `team_visibility`, `team_delete`) are management-only and CSRF-checked.
  - **Checked input.** A name is required; lengths are limited; a photo must be a Studio upload or `https://` (never `javascript:`, `data:`, `http:` or `..`); a contact email must be valid and unique; social links must pass the host check.
  - **Own-record refusal.** Adding, editing, hiding or removing a profile with your own email is refused, and so is approving the removal of your own profile.
  - **Hiding.** The form no longer hides anybody. Hiding needs a 5–300 character reason, and the member is told in the portal, then told again when the profile is shown.
  - **Removal.** An admin's removal waits for a second person (Approvals `team_delete`).
  - **Audit.** Every write is in the audit trail, with old → new values (the birthday is never written out).
  - **Tests.** 58 assertions. 28 guards were each broken once, and a test failed every time.

- **Batch P9: members manage their own People profile from the portal** (2026-12; `lib/ProfileAdmin.php` `saveOwn`/`removeOwn`, migration 0016, ADR 0027 addendum, `tests/profileadmin.test.php`):
  - **Own row only.** The member's row comes from the session email, behind sign-in, the CSRF check and 20 saves an hour. Every change is in the audit trail, logged under the member's own name.
  - **What they can change:**
    - tagline and location, with tags stripped and limits applied; no links or addresses;
    - photo, only as keep, their own member-card photo (which must be a safe address), or none; a typed address is refused.
  - **What they cannot change.** Name, post and email are ignored if sent.
  - **"Remove my profile".** Takes them off the page and clears their bio, tagline, location, photo and links. Their name and post stay with the Studio, and the audit names which fields were cleared, not their words.
  - **Each side's choice stands:**
    - The Studio's hide holds when the member says yes again (`av_team_opt_in` keeps `active = 0` while `hidden_at` is set). This includes a hide made while the member was off the page.
    - The Studio cannot show a member who took themselves off. The Visibility card answers 409 `member_choice`, and an edit doesn't do it either.
  - **Display.** The portal shows the Studio's reason; the Studio list shows "Left by choice".
  - **Tests.** 89 assertions. 20 new guards were each broken once, and a test failed every time; the earlier 28 still fail when broken.

- **Batch P10: projects members run, with evidence, reports, tagged people and opt-in face recognition** (2026-12; `lib/WorkProjects.php`, `lib/FaceMatch.php`, `portal/projects.php`, migration 0017, ADR 0028, `tests/workprojects.test.php`):
  - **Portal "Projects" (Work group).** Org members and volunteers start a project, optionally under one of Afrovanguard's projects, and become its lead. The endpoint is behind sign-in and the CSRF check, with per-action rate limits; there is no SQL in the page.
  - **Who may do what:**
    - Leads edit, tag and untag, publish reports and remove any evidence.
    - People involved add evidence and draft reports.
    - Anyone tagged may take themselves off; the last lead cannot.
  - **Evidence.** The type is read from the bytes: JPEG/PNG/WebP photos up to 8 MB, PDFs up to 10 MB, `https://` links only. A project holds 200 items; nothing is added once it is archived.
  - **Reports.** Drafts are seen by their author and the leads; a lead publishes. A published report changes only by a lead.
  - **Profiles.** A tagged member sees the project in a "Projects … took part in" card and in their journey, under the same rule as the rest of the work record (shown activity, adults only). Archived projects never show. They are told when tagged.
  - **Faces:**
    - Read in the member's browser with face-api, served from this site (works under the site's CSP; checked in headless Chromium). No photo or face leaves Afrovanguard.
    - Opt-in with stored consent words, adults only, re-checked at match time.
    - Suggestions need a distance under 0.5 and a 0.05 lead over the next person, one person once per photo. They are shown only to whoever added the photo, the leads and the person suggested, and confirmed only by the first two.
    - "Not me" and rejections stick across re-reads.
    - Group-photo descriptors are never stored. Turning it off, or a privacy erasure, deletes the templates and unconfirmed suggestions.
  - **Audit.** Every write is in the audit trail (area `projects`).
  - **Tests.** 142 assertions. 52 guards were each broken once, and a test failed for all but one (an equivalent mutation: confirming nobody is still refused by the active-member check).

- **Batch P11: the People admin, the People desk, and admins turning on recognition for members** (2026-12; `lib/PeopleDesk.php`, `lib/FaceMatch.php` `enrolFor`/`removeFor`/`statusFor`, migration 0018, ADR 0028 addendum, `tests/workprojects.test.php`):
  - **Trust.** New `people` trust (Team & roles). It opens the People desk section, and is needed for `people_desk`, `face_enrol_member` and `face_remove_member`, which are also management-only and CSRF-checked.
  - **Recognition from the Studio.** Takes effect at once. A written basis is required, never for the admin's own account or anyone under 18. The admin's photos replace earlier admin templates and keep the member's own. The member is told; enabling and disabling are audited.
  - **People desk.** Engagement, profile gaps, tasks in the last 90 days, projects and projects led, certificates, VOTM. Counts only; no emails or templates in the payload.
  - **Team directory.** Search, filters with counts, avatars and gaps, the row opens the editor, Ctrl/⌘+S, an unsaved-changes guard.
  - **Tests.** 168 assertions in the file. 9 new guards were each broken once, and a test failed every time.

- **Batch P12: linking profiles to accounts, and checking photos are the right person** (2026-12; `ProfileAdmin::findAccounts`, `FaceMatch::checkFor`, ADR 0028 addendum):
  - **Linking.** A profile is linked to a member account by email, the only link. Seeded profiles often have none.
    - The editor's "Member account" card says whether the profile is linked, and to whom.
    - It offers same-name accounts with one click, and searches by name or email.
    - Linking sets the profile's email and saves through the guarded `team_save`, so own-record, uniqueness and the audit trail all apply.
    - Accounts already linked to a profile are not offered. The directory has a "Not linked to an account" filter and badge.
  - **Is it them?** New photos are compared, in the browser, with the profile photo, and on the server with the member's saved templates and other enrolled adults (`face_check_member`, People trust; names and distances only, never a template, never a child).
    - A mismatch is shown on the photo, and turning on asks first.
  - **Tests.** 179 assertions in `tests/workprojects.test.php`.

- **Batch P13: faceless people get photos, and linked accounts show theirs** (2026-12; `ProfileAdmin::setPhoto`/`cardPhotoFor`/`useCardPhoto`, `team_photo`, `team_use_card_photo`):
  - **Add photo.** Team directory rows with initials only have "Add photo": the Studio's image upload, then `setPhoto` (upload or https only, never your own profile, audited, People page refreshed at once).
  - **Linked accounts showing initials.** When the linked member has a card photo, the row offers "Use card photo", and "Use card photos" does them all after a confirm. The photo is read on the server, never sent by the browser.
  - **Link account.** Unlinked rows open the editor at the Member account card.
  - **Guards.** Both actions are management-only, CSRF-checked and audited. The own-record guard in `useCardPhoto` is backed by the one in `setPhoto`, so breaking it alone is an equivalent mutation.
  - **Tests.** 191 assertions in `tests/workprojects.test.php`.

- **Batch P14: members build their own profile** (2026-12; `lib/ProfileGallery.php`, migration 0019, `people/profile-edit.js`, ADR 0029):
  - **Edit on their page.** The profile shows "Edit your profile" only to its own member. The page checks this with the portal endpoint, which reads the email from the session. Saves are CSRF-checked, rate-limited and audited.
  - **Profession.** Flagged important in both editors and the search checklist, a gap on the People desk, and `hasOccupation` in the schema. At most 120 characters, no links.
  - **Links.** Personal and Business take any https address. Instagram, Facebook and X stay on their own hosts.
  - **Pictures.** At most 12 images of up to 8 MB, checked by their bytes. Captions have no links.
    - Only the member's own profile, never shown for anyone under 18.
    - The Studio takes one down only with a reason, never on the admin's own profile, and the member is told.
    - Cleared by "Remove my profile" and by an erasure.
  - **Projects** show as Led, Collaborated on and Did alone. **Meetings attended** count only on-time attendance recorded by somebody else.
  - **Tests.** 39 assertions in `tests/memberprofile.test.php`. Three guards were each broken once (own picture, meeting count rule, own-record take-down), and a test failed every time.

- **Batch P15: everyone gives a profile when they join** (2026-12; `lib/MemberSetup.php`, `portal/setup-step.php`, `portal/profile-setup.php`, migration 0020, ADR 0030):
  - **The step.** Until profession, location and about are given, it is the whole portal, so every route in is covered. It is prefilled from what is known.
  - **Checks.**
    - Lengths are enforced; profession and location take no links or addresses.
    - A phone, when given, must be a number. An empty phone keeps the one already saved.
    - The account comes from the session. Saves are CSRF-checked, rate-limited and audited.
  - **In step.** The profession matches the People profile both ways. An empty People location is filled, never overwritten. The Studio's member record shows both.
  - **Tests.** 19 assertions. Two guards were each broken once (the about minimum, and never overwriting a set location), and a test failed both times.

- **Batch P16: projects record events, collaborations, a timeline and documentation** (2026-12; `lib/ProjectActivity.php`, migration 0021, `portal/projects.js`, ADR 0031):
  - **Events and collaborations.** People involved add them. Whoever added one, or a lead, changes or removes it. Archived projects take nothing new.
  - **Checks.**
    - Dates must be real. Kinds come from the list. Links must be https.
    - A collaborator is listed once per project.
    - Limits: 200 events and 50 collaborators per project.
    - The portal endpoint checks CSRF and rate-limits. Every write is audited on the project.
  - **Timeline and documentation** are built when read from what the project holds. Drafts never show.
  - **Tests.** 48 assertions in `tests/projectactivity.test.php`. Three guards were each broken once (removing somebody else's event, drafts on the timeline, archived projects taking collaborators), and a test failed every time.

- **Batch P17: COI at /coi/, and the CPI scored the Africa GATES way** (2026-12; ADR 0032):
  - **The move.**
    - `mentorship/` is now `coi/`, and every link on the site follows it.
    - Old addresses redirect: 301 for pages, 308 for the API so POSTs keep their body.
    - "Accountability partner" now reads "COI partner", and the programme is "Circle of Influence (COI)".
  - **CPI.**
    - Attendance counts 45% and delivery 55%, out of 1000, rounded once. The halves always add up to the total.
    - A half with nothing expected drops out. Commitment is CPI ÷ 10, and 500 earns the certificate.
    - The GATES tiers appear on the certificate check.
  - **Tests.**
    - 92 assertions in `tests/meetingdiary.test.php`, which pin 450 for all meetings and no tasks, 550 for all tasks and no meetings, the tiers, and that the halves add up.
    - Paths and labels were updated in the circles, nav, majorhero, a11ypanel, staffui, studioregistry and sitesearch tests.
  - **Also fixed.** The P15 joining step had stopped the portal for test accounts with no profile, failing the readingflow, navaccessible and templatecontract tests. Those accounts now complete the step (`av_test_profile_done`).
  - **Love Exchange in the newsletter** (`lib/LoveExchangeFeed.php`, ADR 0033).
    - Up to three open needs from the GATES feed appear in the weekly digest draft.
    - References must be in the LX form, links are built here, text is cleaned, and the feed is cached for six hours. A failed read leaves the section out.
    - 14 assertions. Three guards were each broken once (open needs only, links never from the feed, the LX reference form), and a test failed every time.

- **Batch P18: taking a break, and the Love Exchange feed in Africa GATES** (2026-12; `lib/MemberBreak.php`, migration 0022, `portal/break.php`, ADR 0034):
  - **Day 75 and day 90.**
    - A reminder at 75 quiet days, once per quiet spell, in the portal and by email.
    - A break starts at 90, and the member is told. Activity ends an automatic break.
  - **By themselves.** A member takes a break from today, up to six months ahead or open-ended, and ends it when they choose.
    - The account comes from the session. Changes are CSRF-checked, limited to 10 an hour, and audited.
  - **The CPI.** The management-meeting roster is not expected at meetings held during a break. Tasks stay theirs.
  - **Tests.**
    - 26 assertions in `tests/memberbreak.test.php`, plus 1 in `tests/meetingdiary.test.php`.
    - Four guards were each broken once (only automatic breaks end on activity, one reminder per quiet spell, the six-month cap, no roster expectation during a break), and a test failed every time.
    - The reminder check counts emails as well as portal notices, because the notice is de-duplicated on its own.
  - **Africa GATES.** `/love-exchange/needs.json` serves `Needs::openNeeds()` as JSON for this newsletter: open needs only, the public columns only, and empty while operations are closed. Covered by `tests/Unit/LexNeedsFeedTest.php` (commit `ad5f2a0` on `afv/tender-franklin-ycg7vs`).


- **Batch P19: commitment card, self-issued certificates, certificates on profiles** (2026-12; `lib/MeetingDiary.php`, `portal/commitment.php`, ADR 0035):
  - **The card.** The portal Membership page shows this quarter and last quarter (CPI out of 1,000, tier, 500 is the minimum) and every valid certificate with its check link.
  - **Self-issue.** Last quarter only, CPI 500 or more, one per quarter. The account comes from the session. CSRF-checked, five an hour, audited as `commitment_certificate_self`.
  - **Profiles.** People profiles show the count and the latest certificate, and the timeline lists each one, behind the member's activity setting.
  - **Tests.** 9 new assertions in `tests/meetingdiary.test.php` and 2 in `tests/personrecord.test.php`. Breaking the 500 check made a test fail.

- **Batch P20: COI getting-started page** (2026-12; `coi/start/index.php`):
  - **The page.** Public, at `/coi/start/`. It covers what a circle is (the seat count is read from `Circles::size()`), the Lead and the COI partner, the 60-minute Influence Session agenda, five first steps, and the safeguards: move privately, leave, take a break, the safeguarding desk, confidential Lead ratings.
  - **Linked** from both versions of `/coi/` (signed in and signed out), site search and the sitemap.
  - **Also fixed.** The sitemap still listed `mentorship/become-a-mentor/`, which redirects since P17. It now lists `coi/become-a-mentor/`.
  - **Tests.** 10 assertions in `tests/coistart.test.php`, plus the page in `tests/majorhero.test.php`. A hard-coded seat count and the old sitemap path were each restored once, and a test failed both times.

- **Batch P21: volunteer reference letters, record first** (2026-12; `lib/ReferenceLetters.php`, migration 0023, Studio > People > Reference letters, `/certificates/reference.php`, ADR 0036):
  - **Record first.** Staff open the member's record: CPI, certificates, meetings, tasks, projects, hours, any break. Issuing needs the record's check code, which is tied to those facts and the day.
  - **Guards.**
    - Management only (`$managementOnly`), CSRF on writes, and never the member's own record (issuer, approver or the person revoking).
    - Below the standard (CPI 500 last quarter, or a certificate in the last four quarters) needs a reason and a second person (`Approvals`, op `reference_letter`).
    - Issue and revoke are audited (`reference_letter_issue`, `reference_letter_revoke`).
  - **Public check.** Name, recipient, date and status only.
  - **Tests.** 32 assertions in `tests/referenceletters.test.php`. The member search drops LIKE wildcards rather than escaping them (SQLite and MySQL read the escape differently), and a search that is only wildcards finds nobody. Five guards were each broken once (the check code, own record, the second person, the four-quarter window, the reason), and a test failed every time.

- **Batch P22: COI onboarding, modernised** (2026-12; `lib/CoiOnboarding.php`, `coi/start/index.php`, `assets/site/coi-start.css`, ADR 0037):
  - **Fixed.** The agenda table was unreadable on the light section: the minutes were invisible and the caption was lost. It is now a proportional timeline plus a list, read from `CircleSessions::AGENDA`.
  - **Personal.** Signed in, the five steps are the member's own, read from records, with the next one first and its action in the hero. A pending ask shows as "Waiting for the Lead". The page is never cached when personal.
  - **On /coi/,** a progress strip shows until all five steps are done.
  - **Tests.** 25 assertions in `tests/coistart.test.php`. Four guards were each broken once (attended only, circle sessions only, circle commitments only, a pending ask is not joined), and a test failed every time.

- **Batch C9: fixes from the Circles of Influence code review** (2026-12; ADR addenda to 0015, 0017 and 0019):
  - **Influence Reports:** a Lead's change during review emails the member and restarts the 14 days. A report not yet final follows a member who moves circle to the new Lead (Lead's part cleared, back to draft); a Lead whose member has left or moved can no longer open it. Staff cannot resolve a correction on a report they are part of.
  - **Circles:** accepting a join request re-checks level, pool, account and the one-circle rule. Move requests close when the place ends. Staff cannot place or move themselves or answer their own move request.
  - **Sessions:** a commitment with a territory the member has not picked is refused before anything is saved (it used to be saved and reported as failed).
  - **Promotion:** deployment ends the new Lead's place in their old circle; the board's flag now asks for a circle led from a level above.
  - Tests in `circleboard`, `influencereports`, `influencejournal` and `leadershippath`. Each of the 13 new guards was broken once and a test failed every time.
- **Batch P23: one verification hub** (2026-12; `lib/VerifyHub.php`, `verify/index.php`, migration 0024, Studio > People > Document register, ADR 0038):
  - **The hub.** `verify.afrovanguard.org.ng/<CODE>` checks every document code from Afrovanguard, the Academy, NGV, NextGen Genius and CACENTRE. It takes a pasted code or any older verify link. It answers JSON with `?format=json`. It is rate limited and never indexed.
  - **Other sites, on the connections they already share.** NextGen: its shared secret, HMAC under the purpose `verify.`, ±300 s. CACENTRE: the `AV_SSO_SECRET` bridge, a v1 token for the door `verify` only, as its other doors use. Their answers are trimmed to the hub's shape. No key, or a refused one, shows "could not check".
  - **Register.** Management only, CSRF on writes, never your own document (checked again before an approval is held). A withdrawal needs a reason and a second admin. Both are audited.
  - **Fixed.** The Academy certificate email linked `/academy/verify.php?id=`, which the page ignored. The email now links to the hub, and the page reads `?id=` for emails already sent. People records had the same link.
  - **Links.** The certificate image, the reference letter, NGV certificate and receipt pages, site facts, search and the site menu now point at the hub.
  - **Tests.** 33 assertions in `tests/verifyhub.test.php`. Eight guards were each broken once (own record, withdrawal reason, the NGG signature purpose, the CACENTRE door name, no bridge means no request, revoked status, trimming remote facts, the Studio's own-record check before an approval), and a test failed every time. NextGen (branch `afv/verify-hub`) has 5 new assertions, and CACENTRE (branch `afv/verify-hub`) has 20, with six guards each broken once (door, type, issuer, expiry, short key, and the code read only from inside the token).

- **Batch C10: COI onboarding reminders, and CI fixed** (2026-12; `lib/CoiOnboarding.php`, migration 0025, ADR 0039):
  - **Reminders.** The daily cron emails each stalled circle member their next step, once a week, three times at most per step. Never someone waiting for their Lead, on a break, in a closed circle, or without an email.
  - **Lead view.** "Getting started n/5 · next: …" next to each member who has not finished.
  - **Tests.** 13 assertions in `tests/coinudge.test.php`. Four guards were each broken once (on a break, closed circle, once a week, three per step), and a test failed every time. Two more (waiting for the Lead, all five done) are already blocked earlier, by the members query and by `next` being empty.
  - **CI.** The accessibility run had no courses, since the site ships with none (2026-12-05); `tests/a11y/ci-session.php` now loads the sample catalogue into its throwaway database. With the pages back, two real faults showed: the "Important" badge on the profile form was white on bright gold (now dark gold, 7:1), and a long "Go to Lesson n: …" button overflowed a 320px screen (it now wraps). `league/commonmark` 2.10.12 and `masterminds/html5` 2.13.0 clear the five advisories `composer audit` failed on.
- **People: two Registered Trustees** (2026-12): Pastor Yemisi Israel and Dr. Yemi, added by a one-time seed of their own (`TeamRegister::TRUSTEES`), so a site already seeded gets them without the register re-running. The "Trustees" spotlight on `/people/` includes the Registered Trustees.
- **Batch P24: testimonies, the wall, and scripts off the site** (2026-12; `lib/Testimonials.php`, `lib/GoogleReviews.php`, `lib/BotShield.php`, migration 0026, Studio > People > Reviews, ADRs 0040 and 0041):
  - **Testimonies.** About Afrovanguard (`/testimonials/`) or about a member (their People page). FormGuard, same-origin, per-IP and per-target caps, no links. AI screening publishes a pass; doubts wait for a person. Never about yourself, never about a minor. The member may hide one from their profile.
  - **Staff.** Management only, CSRF, never your own (author or subject). Taking down a published one needs a reason; erasing needs a reason and a second admin (`testimony_erase`). All audited.
  - **Wall.** Homepage `#voices` and `/testimonials/`: testimonies, photographs (Studio-managed) and the Google rating through the Places API.
  - **Contact spam.** Links, bare domains and chat handles in name, location or subject are blocked silently; `share.google` and `g.co` are shorteners.
  - **BotShield.** Scanners, probe paths and scripted writes refused in `.htaccess` and PHP; block-listed IPs refused, and more than 40 writes in 10 minutes from a caller with no browser proof and no learner session; a signed `av_pass` cookie; forms with no browser proof held, not dropped.
  - **Tests.** 46 assertions in `tests/testimonials.test.php`, 35 in `tests/botshield.test.php`, 4 new in `tests/formguard.test.php`. `panelreview` and `readingflow` now send a browser User-Agent. Guards broken once each, and a test failed every time: self-review, minor, contact details forcing review, decide on own record, hiding another member's testimony, auto-publish off, honeypot, the email leaking in the public shape, the take-down reason, Google's https filter, the Studio own-record check before an erase approval, the one-line link check, empty UA, script UA, scanners, the block list, the exempt path prefix, the pass signature compare, the pass TTL, the no-proof score, GET staying open, the cap skipping a proven browser, and a forged proof not counting.
- **Batch P25: the accountable project record, the gallery and a new wall** (2026-12; `lib/PublicProjects.php`, `lib/Gallery.php`, migration 0027, Studio > Oversight > Project records, Studio > Content > Gallery, ADR 0042):
  - **Projects under initiatives.** `/projects/` shows the seven initiatives, each with its published work, the ledger, and the latest records. Each initiative page lists its own work.
  - **Record.** `/projects/record/<id>-<slug>/`. A lead asks, and the project must be ready. Management decides, never on a project they are part of. Sending back and withdrawing need a reason. Everything is audited. Adults with a public page are named; others are counted; a child is never named. A photo needs the lead's word on consent and never shows a recognised child. Partner links are https only.
  - **Partners.** `/projects/partners/` is a printable dossier: the ledger, contacts by initiative, completed work with reports, and who has worked with us.
  - **Gallery.** `/gallery/`, an album book of staff albums and published project photos. Alt text is required. Addresses are site paths or https JPEG/PNG/WebP only. 120 photos per album. Hidden and empty albums are not shown.
  - **Wall.** The homepage wall was redesigned: one featured voice with a picture, motion once on entry, and a pause on hover and focus.
  - **Studio.** Removing a gallery photo and publishing a record ask through the kit's dialog ("Remove photo", "Publish record"), not the browser's `confirm()`.
  - **Fixed.** `Gallery::addPhoto` returned the audit row's id instead of the photo's, so "remove" could take out another photo. The new test caught it.
  - **Tests.** 69 assertions in `tests/publicprojects.test.php`, 38 in `tests/gallery.test.php`; the homepage wiring test now checks the new wall and its pause control. The record test sets the page address itself, because the page 301s any address that is not its canonical one (an earlier file's address made it fail only in the full run). Guards broken once each, and a test failed every time: the canonical-address redirect, the own-record decide, a recognised child's photo, photo consent, readiness, lead-only ask, the published filter, a child named, the send-back reason, https partner links, alt text, SVG, `//host`, the album limit, hidden albums, empty albums, bad stored addresses, the date check, the initiative check, the photo id, and JSON `<` escaping on the gallery page.
- **Batch P26: redesigns after review, children with consent, and a people page for 1,000+** (2026-12; ADRs 0042 addendum and 0043):
  - **Gallery.** The 3D two-page book could stop mid-turn. Its title was unreadable on navy and its text was clipped. It is replaced by a full-screen album viewer:
    - a cover page, then each photo shown whole on a blurred backdrop;
    - a filmstrip, and a slideshow that only starts when asked and can always be paused;
    - keys, swipe, a focus trap, and nothing left behind after fast clicks.
  - **Projects.**
    - `/projects/`: the initiatives are shown once, with no grids of zeros.
    - `/projects/partners/`: rewritten to persuade and to document (ways to partner, what a partner gets, contacts).
    - The record page has a photo hero and a facts panel.
  - **Appeal cards.** An appeal without a cover photo showed its share poster, cropped ("xchange"). It now shows a branded panel; `give/feed.json` gains `photo`. `.avh-card img` gets `height:auto`, so the 4:3 shape holds.
  - **Children** (the owner's rule: they take part with consent):
    - A child with a public People page is named on a project record.
    - A photo with a recognised child is shown once the lead also confirms the parent's or guardian's consent. The audit trail records it.
    - Face recognition stays off for under-18s.
  - **People.**
    - One Trustees section (top trustees, then the Registered Trustees), then one Patrons section with every patron.
    - Council, Board and Executive are shown in full, then team cards, then a paged A–Z directory with search, filters and letters. All of it works without script; `people/feed.php` makes it instant.
    - The page no longer scrolls sideways on phones.
  - **Tests.**
    - `publicprojects`: 75 assertions. `gallery`: 41. `peopledirectory`: rewritten. `personrecord` and `teamregister` now test behaviour instead of the old page's code.
    - Guards broken once each, and a test failed every time: guardian consent, the feed's listable filter, the feed's email, the feed's rate limit, directorate patrons, Registered Trustees, trustees left out of Council and Executive, the page size, clamping a page past the end, search, card escaping, `noindex` on filtered views, a patron kept in its team's filter, the wall's open buttons, and the partner page's "in review" state.

## Batch P27: People structure back, the Assembly is everyone, two seeded trustees withdrawn

- **People page.** Each directorate, institution and volunteer class is listed again, team by team, with its lead first (as before P26). Each list shows 16 people, and "See all N" opens the rest in place from `people/feed.php`; without script it is still a link to the directory. The A–Z directory stays below. The gold line on the trustee cards is gone.
- **Organogram.** The General Assembly is no longer drawn as one more box above the Council: it is a wide band of everyone ("Everyone: every Member of Afrovanguard, together") with their faces, in both the chart and the text version. The coloured top border on every chart card is removed. The PDF download still draws the Assembly as the top box.
- **Seeds withdrawn.** `TeamRegister::TRUSTEES` is empty. `TeamRegister::unseed()` runs once on boot and deletes only the seeded rows (Pastor Yemisi Israel and Dr. Yemi as trustee/trustee). A later trustee added by staff, or anyone else with the same name, is left alone. Tested in `tests/teamregister.test.php`.

## Batch P28: the presentation is required for certification

- Courses with the panel presentation on: certificates held without a released, passing result are revoked, once on every site and again whenever the presentation is turned on (`PanelReview::revokeUnpresented`, `bootSweep`). Overrides and reinstatements cannot skip it. A later pass reinstates only the certificate revoked for this reason. ADR 0044.
- Tested in `tests/panelreview.test.php`. Each guard was broken once and a test failed: no sweep on enable, override allowed, reinstate allowed, restore any revoked certificate, revoke learners who passed.

## Batch P29: real albums, one house hero

- `/gallery/` is an index of album covers; each album has its own page at `/gallery/<key>-<slug>/` with photos whole in justified rows and the full-screen viewer. Album pages are in the sitemap. ADR 0045.
- The gallery, its albums, the partner page and every project record use the house hero (`assets/site/pagehero.css`), like About, Projects and People.
- Tests: `tests/gallery.test.php` (album page, escaping, viewer data limited to the album, filters hidden without script, 404s). Mutations each caught: viewer leaking photo fields, filters shown without script, photos without their shape. The 301 to the one album address was checked over HTTP.

## Batch P30: certificates wait for completion, smarter presentation scoring, Partners, project pages redesigned

- **Certificate before completion (bug).** `courseworkMet()` skipped the completion check when a course had graded items. Completion is now checked first, and `issueCertificate()` refuses an incomplete course itself. ADR 0046.
- **Presentation scoring.**
  - A criterion whose panel mean is under 40% fails the presentation, whatever the total.
  - With three or more panellists, the suggested score is the median.
  - The agreement block and the Studio show the range, the suggestion, and a criteria table with weak and split criteria marked.
  - An agreed score outside the panel's range, or a split criterion, needs a note. Amendments obey the same floor.
- **Partners.**
  - The People page has a Partners section (past members). A partner's card shows the published projects they partnered on.
  - Each initiative's page lists who partnered with it, from published records only. Past members link to their People page. With no partners, the page says how to become one.
- **Project pages.**
  - Each initiative page is reworked as one structured page:
    - the hero with status;
    - a sticky section nav;
    - "at a glance", with counts from published records;
    - programmes;
    - the team;
    - the work;
    - partners;
    - how to join;
    - the other projects.
  - The duplicate lead and the gallery strip are gone.
- **Tests.**
  - `panelreview` 134, `gradingcert` 17, `publicprojects` 85, `peopledirectory` 181.
  - Each guard was broken once, and a test failed every time:
    - the completion check;
    - the criterion floor;
    - the outside-range note;
    - the median;
    - the split note;
    - the initiative filter on partners;
    - the published-only filter, now tested with a record in "asked" state;
    - the Partners facet;
    - the "Former …" inference.

## Batch P31: the presentation on every course, lessons read to the end

- **Certificates without the presentation revoked.**
  - The panel presentation is now required on every course and cannot be turned off (`PanelReview::REQUIRED_ON_EVERY_COURSE`).
  - A second one-time sweep (`panel_unpresented_sweep_v2`) revokes every certificate held without a released, passing result, on every course. Each is reinstated automatically on a pass.
  - The Studio shows "Required on every course". ADR 0047.
- **Lessons strict.**
  - "Mark complete" needs the learner to reach the end of the lesson: the end of the page for readings, or 90% of a video file actually played. Skipping ahead does not count, and plays on earlier visits add up.
  - The server keeps when (`lesson_visits.reached_end_at`, migration 0028; `POST lesson_reached`).
  - The minimum time is now 75% of the stated length, capped at 30 minutes.
  - Staff can grant a new "Reaching the end" exception.
  - Runbooks updated: `docs/academy/course-taking-rules.md`, `docs/academy/panel-presentations.md`.
- **Tests.**
  - `courserules` 152, `panelreview` 136, `gradingcert` 18, `certregister` 68, `courseware` 171.
  - Tests about other things that need a certificate give their learner a passed presentation (`av_test_presented` in `tests/run.php`).
  - Each guard was broken once, and a test failed every time:
    - the presentation on everywhere;
    - no turning it off;
    - the sweep over every course;
    - the sweep running again;
    - the end required;
    - the wrong kind of signal refused, when recorded and when read;
    - reaching the end needing the lesson open and in order;
    - the 75% and 30-minute defaults;
    - the end exception.
  - Checked in a browser: a long reading stays locked until scrolled to the end, then `lesson_reached` and `lesson_complete` succeed.

## Batch P32: the testimony form and the story video open in modals

- **Testimony form.**
  - On a person's page, "Write a testimony about …" is now a solid button. It opens the form in a modal (a native `<dialog>` opened with `showModal()`), not an inline `<details>`.
  - The page behind is inert. Focus goes to the first field. Esc, the × button or a click on the backdrop closes it, and focus returns to the button.
  - The button stays hidden until the script can open the modal (sending needs script anyway). If `showModal()` is unsupported, the form shows inline.
  - Full screen below 600px.
- **Impact video ("Watch our story").**
  - It plays in a modal, not in place. The player (youtube-nocookie, Vimeo or a file) is built when the modal opens and removed when it closes, so the video stops.
  - Focus goes to the close button. A "Watch it on YouTube" link is included.
  - Page scroll is held by `overscroll-behavior` on the dialog and its backdrop. The open animation runs only under `prefers-reduced-motion: no-preference`.
  - If `showModal()` is unsupported, the old in-place player is used.
- **Tests.**
  - `testimonials` 50.
  - Each guard was broken once, and a test failed every time:
    - the video unloading on close;
    - the testimony button hidden until the script runs;
    - the form opened as a modal.
  - Checked in a browser, on desktop and iPhone 13: both modals open as `:modal`, start focus in the right place, close on Esc and return focus, and the video iframe is gone after closing.

## Batch P33: the Projects page's stats on phones

- **Fixed.** On phones the "Projects in numbers" stats showed upside down (note, then label, then number), with stray rules beside each line. The project detail page's record strip styled every `div` under any `.avpj-stats`, and the Projects page's section shares that class.
- Those rules now reach only the detail page's `<dl class="avpj-stats">` and its direct children (`assets/site/avpj.css`). Both pages were checked in a browser.
- **Test.** `projects` checks no unscoped `.avpj-stats div|dd|dt` rule is left. Putting the old selector back fails it.

## Batch P34: the homepage shows the seven projects

- **Fixed.** Under "Seven projects", the homepage showed only four of them: Street-To-Stardom, Africa GATES, Techome and Career Hub. School Storm (not a project) and two Street-To-Stardom programmes (Next Generation Genius, LCASP) filled the other places. Five of the cards linked to the projects list rather than to the project.
- It now shows the seven, matching the Projects page, each linking to its own page:
  - feature tiles: Street-To-Stardom, Techome and Africa GATES (its own site, in a new tab);
  - cards: MediaPro, Kingdom Advancement Project, Business Executive Club and Career Hub.
- New copy got fresh `data-cms` keys (`tools/cms-annotate.php`), so no stored Studio edit lands on the wrong card.
- **Test.** `projects` checks the section links to exactly the seven pages, and names no programme or the list page. The old section fails it, and so does a single card pointed back at the list.

## Batch P35: no bare email beside the partner page's closing button

- **Removed.** On `/projects/partners/`, the closing call no longer prints `info@afrovanguard.org.ng` under "Write to us about partnering". The button already opens an email to that address. The unused `.cta-mail` style went too.
- The "Ways to partner" section still names the address in its sentence.
- **Test.** `publicprojects` checks the closing call has no `cta-mail` line. The old page fails it.

## Batch P36: partnership enquiries through a form and a Studio inbox; staff can add a project

- **Partnership form (`/partner/`).**
  - Organisations ask to partner through a form, not by email. It asks about the organisation, the contact, the initiative (any, or one of the seven projects, preselected by `?initiative=`), the ways to partner and a message (40 to 3,000 characters).
  - Guarded by CSRF, a per-IP rate limit and `FormGuard` (honeypot, timing, 3 a day per email). A blocked send looks successful and stores nothing. A repeat from the same email and organisation within a day is refused.
  - Each enquiry gets a reference (`PE-YYYY-NNNN`). The sender gets a receipt and the team an alert (`PARTNERS_NOTIFY_EMAIL`, default info@).
  - Every "Partner with us" and "Write to us about partnering" link (chrome, footer, partners page, project pages, donate) now points to the form. No partner `mailto:` is left.
- **Studio → People → Partnerships.**
  - An owned queue (`QueueOwners` `partners`, five days), on Today and with a sidebar badge. Management only.
  - Staff take an enquiry, reply by email (sent from the site, answers go to the team, a failed send records nothing), add notes and move it through new → talking → agreed / declined / closed. Declining or closing needs a reason.
  - Own-record refusal: staff cannot act on, or hand out, an enquiry sent from their own email. Every action is audited.
  - Migration 0029 (`partner_enquiries`) and `Partnerships::ensure()`.
- **Studio → Project records → Add a project.**
  - Staff can start a project and name its lead (a member, not a learner). The lead is told; staff are not added to it. Staff cannot name themselves (start it from the portal instead). Audited as `project_create_staff`. Management only.
- **Tests.** `partnerships` 55 and `workprojects` 203. Each guard was broken once and a test failed every time (over 40 mutations). Related suites pass: `publicprojects`, `queueowners`, `studioregistry`, `staffui`, `studiotoday`, `drift`, `migrations`, `siteaudit`, `a11ypanel`, `projects`, `formguard`.
- **Checked in a browser:** the form on desktop and phone (preselect, error focus with input kept, success reference). The two Studio screens were checked by tests only.
- ADR 0048.

## Batch P37: making someone a partner from the Studio

- **Reported:** the People page showed no Partners, and the owner could not make someone one. The live site has the Partners filter but nobody placed under it, and the only way in was the last option of the Body list. On the current code, a profile placed under the Partners body shows on the People page.
- **Made easier:** the profile editor now has a "Make them a partner" button under Body. It places the person under Partners, with the Partner office chosen for them. A body with one office now takes that office without a second choice. Partners still appear only after the profile is saved.
- **Tests.** `publicprojects` 88: a profile saved with the Partners body through `ProfileAdmin::save` shows under Partners on the People page, and the editor has the button. Breaking the button's placement fails 2 checks; dropping the Partners facet fails 3.

## Batch P38: Partners stay people whose time with us has ended; the pages no longer say so

- **Undone:** an "Also a partner" tick (commit a0b103f, reverted) that listed current members under Partners too. The owner confirmed partners are people whose time with Afrovanguard has ended but whose work still counts (ADR 0046). They sit under Partners on the People page, and "Make them a partner" in the profile editor puts them there. Migration 0030 went with the revert. It had never been deployed.
- **Wording:** no public page calls a partner a past or former member, or says they work "from outside".
  - The partner card says "Partner".
  - The Partners section and filter say "People whose work with Afrovanguard keeps making a difference."
  - A project page labels them "Partner", and its empty state invites "people", not "former members".
  - The Studio hint says, for staff only, that the button is for someone whose time with us has ended.
- **Tests.** `publicprojects` 90: the Partners section, a project page and the filter's description never say "past member", "former member" or "from outside". Putting back each of the four old phrasings fails 2 checks.

## Batch P39: Partners is a Body in the Studio, like Registered Trustees

- **Asked:** partner should be a type you choose like Trustees, not a separate control.
- **Now:** the "Make them a partner" button (P37) is gone. In a profile's Placement, choose **Partners** under Body, as you would Registered Trustees. Partners has one office, so Partner is chosen with it (any body with a single office now works this way). Save, and the person shows under Partners on the People page.
- **Tests.** `publicprojects` 91: the rendered Body list offers Partners beside Registered Trustees, with no button, and the single office is picked automatically. Removing the automatic pick or renaming the body fails 2 checks.

## Batch P40: project partners and People-page Partners are two different things

- **Clarified by the owner:** the partners named on a project's page are real partners (organisations, schools, companies, government bodies, communities and individuals that backed the work). The People page's Partners are people whose time with Afrovanguard has ended. They are not the same list.
- **Project pages** list each project partner as its records give it: name (linked to its own site if it has one), what it is ("Organisation", "Company", "Individual"…), what it did, and the projects. Nothing is matched to a People profile by name any more. The empty state still invites organisations, schools, companies and people to ask.
- **People page Partners** list the people placed under the Partners body: name, photo, what they did with us. No "Partnered on N projects" is matched to them by name. The section says "People whose work with Afrovanguard keeps making a difference."
- **Tests.** `publicprojects` 92. Matching a People partner to project records by name fails 2 checks, and so does linking a project partner to a People profile by name. Related suites pass.

## Batch P41: "Add a project" records the whole project, not just its name

- **Asked:** the Studio's "Add a project" was too shallow next to what a project page shows.
- **Now** the form has four parts, matching the project page:
  - **What this project is:** title, initiative, lead, summary, dates, place, and a status (under way or completed). Completed needs an end date that has passed.
  - **The team:** other members and volunteers who took part. Each is told and can say "I was not part of this". Staff cannot add themselves (own record), and learners cannot be added. At most 30 people; the lead can tag more.
  - **Who worked with us:** a row per partner (name, what they are, what they gave, website). These show under "Who worked with us".
  - **Events:** a row per event that has happened (title, kind, date, place, how many came, what happened). How many came adds to the people reached. At most 20 events; the team can add more.
  - Photos, documents and reports stay with the team in the portal: they need uploads and the team's own words.
- **All or nothing:** every row is checked before anything is written. One bad row is refused with its number ("Event 2: …") and nothing is saved. The rows go in one transaction.
- **Same rules as the portal:** events and partners are checked by `ProjectActivity::eventInput` / `partnerInput`, now shared by the portal and the Studio. Each item is audited as if added in the portal, so the project's timeline shows it.
- **Tests.** `workprojects` 224 (refusals: completed with no end or a future end, archived, a bad partner name, kind or link, the same partner twice, an undated, future or unknown-kind event, a learner on the team, staff on the team). Breaking each guard, insert, notice and audit failed a test (15 mutations). `projectactivity`, `publicprojects`, `studioregistry`, `staffui` and `projects` pass. In a browser, with the Studio's API stubbed (sign-in is not available here), the form adds, removes and renumbers rows and sends the status, team, partners and events.

## Batch P42: project types (Solo, Collaborative, General), and evidence when adding a project

- **Types** (ADR 0049, migration 0030 `work_projects.kind`, `WorkProjects::TYPES`):
  - **Solo:** one member did it on their own. It has no team and no partners.
  - **Collaborative:** a team, or partners from outside, worked on it. Staff adding one name at least one of either.
  - **General:** Afrovanguard's own work, run by the organisation. Team and partners are optional.
  - Older projects without a type are worked out (`typeOf`): more than one person or any partner makes Collaborative, otherwise Solo.
  - The type shows on the public record (in the header and under "The record"), on the initiative page's project cards, and in the portal list.
  - Members choose a type when they start a project in the portal, and the lead can change it.
- **The Studio form is driven by the type:**
  - "Type of project" comes first, as three described choices.
  - Choosing Solo hides the team and partners. If some were already added, it asks first ("Take them off" / "Keep them").
  - A collaborative project with nobody else is stopped before sending.
- **Evidence when adding a project:** photos (JPEG, PNG or WebP, up to 8 MB), PDF documents (up to 10 MB) and links, each with a caption, at most 20.
  - They are checked by the portal's own rules (`WorkProjects::evidenceInput`, now shared with `addEvidence`).
  - They are sent in the same request as the form (multipart: `payload` and `evidence_file_N`, accepted only through `is_uploaded_file`).
  - Files are stored only after every row has passed. If one cannot be stored, nothing is saved.
  - Each piece is recorded under the member of staff and audited. None of it is public: the lead chooses what goes on the record when asking to publish, and a photo still needs everyone's consent.
- **Tests.** `workprojects` 246:
  - the type required; solo with others refused; collaborative alone refused; general alone accepted;
  - stored, worked-out and portal-set types;
  - a photo, a document and a link stored, audited and kept private;
  - five bad pieces refused by number, with nothing saved.
  - `publicprojects` 93 (the record shows the type). Breaking each guard failed a test (13 mutations). Related suites pass.
  - In a browser, with the Studio API stubbed (sign-in is not available here): the Solo confirmation, keep and take-off, evidence rows, and one multipart request carrying the file and the form.

## P43 — Add a project: the lead resolves from a typed name

- A lead name typed in full that matches exactly one active member or volunteer counts as chosen, both while typing and on "Add project". Nobody has to click a suggestion that repeats what they typed. When several people match, the form says so and lists them. When nobody matches, it says so. The chosen lead shows under the box ("Lead: Ada Obi."). The server still checks the lead_id, as before.
- Team chips use a small × button, labelled "Remove <name>" for screen readers. Evidence file and address fields span the full row.
- Checked in a browser with a stubbed API: ambiguous name refused, exact name submitted lead_id 7, nobody refused, no page errors.

## P44 — One bio limit, and smart formatting (ADR 0050)

- The joining step refused more than 600 characters, the portal more than 1,200 and the Studio more than 2,000. All now use `Bio::MAX` (2,000). `member_profiles.about` is widened to TEXT (migration 0031), and the directory no longer cuts "what you do" at 600.
- `Bio::tidy()` runs on every save: joining, the portal bio, the directory line and the Studio. It fixes spacing, punctuation, sentence capitals, "i", final full stops, bullets and caps-lock text, and keeps paragraphs and words. The portal shows the tidied bio after saving.
- Every bio box shows a live count ("1,900 of 2,000 characters"), which turns amber near the limit.
- The Studio page loads `lib/Bio.php` itself: it does not use the bootstrap, and without the class the page stopped at the first bio box. A test renders the page to catch that.
- Tests: `tests/bio.test.php`, 34 assertions. The `profileai` test now uses `Bio::MAX`. All 16 mutations were caught: each limit, each tidy call, the abbreviation, initial, caps-lock, paragraph and domain rules, the short-line rule and the setup box's maxlength.

## P45 — Projects can be published; the records screen and form reorganised (ADR 0042 amendment)

- Fault: projects added in the Studio, or never asked about by their lead, did not appear in the Studio's list, so they could not be published. "Across Afrovanguard" was offered in the form but refused by the readiness check.
- Project records now has tabs with counts: Not public yet, Waiting for review, Published, Sent back and Withdrawn. The screen opens on the tab where there is work to do.
- Each project is a card showing its type, initiative and counts, and a ✓/✗ checklist of what publishing needs. Publish record is available on every tab except Published.
- The add form is now in numbered sections: Type, The basics, What it is and when, The team, Who worked with us, What happened, Evidence. The intro is one line, and there is a Close button.
- The summary has a live character count. A footer stays visible at the bottom and ticks "Summary of 60+ characters" and "An event" as they are met. Once both are ticked, it offers "Publish on the projects page when added", and the button becomes "Add and publish project".
- Tests: publicprojects now has 106 assertions, including drafts, tab counts, publishing a draft, Across Afrovanguard, archived, own-record and publish-on-add. Two workprojects checks were updated for the renamed section titles. All 10 mutations were caught.
- Checked in a browser with a stubbed API: the tabs and counts, a ready card publishes, a card that isn't ready has its button disabled with the reason, and the form's checklist enables publishing only once both items are met. The payload carries `publish: true`, and there were no page errors.

## P46 — Impact pages, the menus, the portal project form and the people page on a phone (ADR 0051)

- **Fault: impact pages 404'd on the live site.**
  - `people/.htaccess` overrode the root rules for `/people/` and had no impact rule. It now has `^([0-9]+)(?:-[^/]*)?/impact/?$ → impact.php`.
  - `diary/.htaccess` had the same gap for reference codes such as `/diary/AVD-2608-0003/`. It now has the code rule.
  - `tests/htaccessdirs.test.php` checks every folder `.htaccess` against the root rules. It failed before the fix, which is how the diary gap was found.
- **"Projects cannot be viewed".** The live site has no published projects yet, because publishing was broken until P45. Locally, a published project shows on /projects/ and its record page opens. Nothing more to fix in the code.
- **The menus were reorganised** into named columns per section.
  - Repeats are gone: the Diary is no longer under About, Ethos and Academy are out of the Diary menu, and "Become a mentor" is no longer under Academy.
  - Projects lists every project, then a "Record & partners" column.
  - The phone drawer now lists exactly the desk links, in the same order. `tests/avhchrome.test.php` checks this, and that each link sits in one menu only.
- **The member portal's "Start a project" form** is in sections:
  - Type, as three cards: Solo, Collaborative, General.
  - The basics.
  - What it is and when, with a live summary count and dates and place in one row.
  - It has a Close button and Start project / Cancel buttons.
- Every input, select and textarea in the portal's projects area now has the same styling. Before, untyped inputs and selects were left unstyled.
- **People page on a phone:**
  - A long trustee name ran off its card, because names were held to one line. Names now wrap, and "View profile" links stay level across a row.
  - Each directorate, institution and leadership list shows six people on a phone, then "See all N" to the filtered directory. The phone page was about 15,700px long.
  - The "On this page" row fades at its edge, so it is clear it scrolls.
- ADR 0050 now uses the `**Status:**` form that `tests/docs.test.php` expects.
- **Tests:**
  - New: htaccessdirs (3 assertions), peoplephone (5) and avhchrome nav checks (7).
  - Updated: workprojects (the radio Type check), and peopledirectory, which used to require one-line names.
  - Mutations: all 4 for peoplephone and all 3 for the nav were caught. Without the fix, htaccessdirs fails.
  - Full suite: 15,593 assertions. The two failures found were fixed above.
- **Checked in a browser:**
  - The trustee cards on the live page, with the new stylesheet swapped in, at 1280, 1024, 820, 390 and 340px: no overflow, links level, no sideways scroll.
  - Locally: the people page at 390 and 1280px, the menus on desk and the drawer on a phone, and the portal form at 1280 and 390px.

## P47 — COI onboarding, the people page on a phone, names that fit (ADR 0052)

- **COI: circles could not be found.**
  - The onboarding's "Find a circle" went to `/coi/#find`, which does not exist. It now goes to `#find-a-circle`, and the partner, session and commitment steps go to `#my-circle`.
  - `/coi/` opens with the member's next step: what it means, its button, and the five steps with the current one marked. A row of links lists what is on the page.
  - "Find a circle" says the member's level. With no circle for that level, it says they are on the waiting list already and will get an email when placed. Before, it said "Check back soon" and nothing else.
  - Open circles at other levels are listed, without a button (`Circles::othersFor`).
  - A visitor at `/coi/` now gets the getting-started guide instead of a sign-in wall. The guide's last button signs them in and returns them to `/coi/`.
  - "Join a Circle of Influence" is in Get involved (desk, phone and footer).
  - The sidebar no longer describes the old fortnightly mentor pairs; it describes how a circle runs.
- **People page on a phone.**
  - The tiers are swipe rows.
  - Teams are tap-to-open rows, with name, count and faces.
  - "On this page" sticks under the header and highlights the section in view.
  - The directory is a dense list, and the hero is shorter.
  - Opening a team in place on a phone now shows the whole team; before, the six-name cap kept the rest hidden.
- **Names on every card** (leaders, patrons, partners, teams, the directory, Volunteer of the Month, the profile page):
  - A long name steps down in size.
  - A name that fits on one line at up to 20% smaller is shrunk to it.
  - A name breaks only between words, unless a single word is too wide even at 60%.
- **Tests:**
  - New: coiflow (18 assertions).
  - peoplephone grew to 23 assertions, covering name steps, the browser and CSS numbers kept in step, swipe rows, tap-to-open teams, the sticky bar and the dense directory.
  - Updated: peopledirectory reads names through their size span; circles matches the new heading code.
  - Mutations: all 9 people mutations and all 11 COI mutations were caught. One level-filter mutation was not caught at first; it was rewritten so the change takes effect, and then it was caught.
- **Checked in a browser, locally:**
  - `/coi/` as a member with no circle and with sample circles, at 1280 and 390px.
  - `/coi/` as a visitor.
  - The people page at 1280, 820, 390 and 340px: no name past its card, no break inside a word, no sideways scroll, team rows opening, and the sticky bar marking Directorates. There were no script errors.
- `tests/personimpact.test.php`: a check failed when the random suffix contained "71"; it now leaves the suffix out.

## P48 — The floating launchers on a phone (ADR 0053)

- **The problem.** On a phone, a link was under the assistant button's resting spot for the whole of `/people/` and `/academy/`. The "never over a control" rule kept the button tucked off-screen there, so the assistant could not be reached.
- **Docking (up to 599px).** A tucked launcher now docks as a 24px tab on its edge, in the page gutter, instead of vanishing.
  - One tap opens the panel.
  - It is mirrored right-to-left, and docks without sliding with reduced motion or "Stop moving content".
  - The Accessibility button docks the same way on the left.
  - From 600px nothing changes.
- **Phone menu.** It has "Ask Chioma, our assistant". The button stays hidden until the widget has started, and the menu closes before the panel opens. Any `[data-chioma-open]` element opens the panel.
- **Tests.**
  - New: launcherdock (16 assertions).
  - Mutations: all 11 were caught.
  - a11ypanel, avhchrome, nav, navaccessible, siteaudit, peoplephone and chioma pass.
- **Checked in a browser, locally** (iPhone 13, cookies declined):
  - On `/people/` and `/academy/` the tab shows 24px, a tap on it opens the panel, and "Ask Chioma" in the menu closes the menu and opens the panel.
  - On the home page, scrolling down docks the button on a phone and still hides it at 1280px.
  - There were no script errors.

## P49 — Admins can create projects (ADR 0054)

- **The problem.** A Studio admin whose own account is a learner record could not start a project anywhere.
  - The Studio refuses a project the person adding it would lead, and points them to their portal.
  - The portal refused them as "not a member or volunteer".
  - This was reproduced locally with an admin account and its second factor.
- **The fix.** `WorkProjects::staff` counts the Studio team (organisation address, on `admin_users`) as people who run projects.
  - The portal shows them Projects and lets them create projects.
  - The Studio can name them as a project's lead.
  - Publishing is unchanged: nobody decides their own project.
- **Tests.**
  - workprojects grew to 254 assertions, covering staff before, on and off the team, an off-domain address, starting and leading a project, being chosen as lead, and the menu.
  - Mutations: all 4 were caught.
  - publicprojects passes.
- **Checked locally:** as an admin, Projects is in the portal menu, creating a project succeeds, and the Studio's lead search finds them.

## P50 — Review and edit projects in the Studio, no unapproved projects on the live site, a smarter face reader (ADR 0055)

- **Review and edit.** Every card in Project records has "Review and edit" (`lib/ProjectReview.php`).
  - It opens the project's details, events, people, partners, evidence and reports, with what publishing still needs.
  - Staff can correct the details and add, correct or remove events.
  - Rules: a named person, admin and above, never a project you are on (shown read-only), and every change audited with its diff.
  - An edit never publishes, archives or unpublishes a project.
- **Live site.** A person's profile, impact page and profile assistant listed every project they were tagged in, approved or not. They now list published projects only, each linked to its public record.
- **Face reader on evidence photos.**
  - It reads large photos in overlapping tiles and small ones enlarged.
  - It merges duplicate detections, and counts faces too small to identify instead of suggesting them.
  - The messages say that faces are never needed to publish.
  - On a 32-face test photo it found 18 faces, where the old reader found 6.
  - Nothing about publishing depends on faces. The checklist stays: not archived, a summary, and an event or a published report.
- **Tests.**
  - New: projectreview (37 assertions).
  - Updated: workprojects.
  - Mutations: all 16 were caught. One mutation was not caught at first (an empty type); a test was added, and it was then caught.
  - workprojects, publicprojects, peoplephone, peopledirectory and personimpact pass (652 assertions in all).
- **Not checked in a browser.** The local Studio API needs the admin token, which this environment does not hold. The server side was exercised directly by the tests.

## P51 — Read the site in African languages (ADR 0056)

- **The picker.** A globe button beside search, in the header and the phone menu, opens a searchable list of 51 languages.
  - Nigeria's six (Hausa, Yoruba, Igbo, Fulfulde, Kanuri, Tiv) come first, then the rest of Africa, then French and Portuguese.
  - Each language shows in its own name; a country finds its languages.
  - On a phone it is a bottom sheet; below 480px the globe lives in the phone menu so the header stays clear.
- **Translation.** Google's free website translator, loaded only once a visitor picks a language. The page translates in place, the next page stays in that language, and English restores the original.
  - The brand is never translated. Google's banner is hidden; Arabic reads right to left.
  - If the translator cannot be reached, the picker says so and stays in English.
- **Suggestion.** A visitor whose browser prefers a listed language is offered it once. It waits for the cookie notice and Chioma's greeting, and Chioma waits for it.
- **Security policy.** `lib/security.php` and `.htaccess` now allow the translator's hosts. Under the old policy the live site would have blocked it (checked in a browser).
- **Privacy policy.** It names the `googtrans` cookie and says Google is reached only after a choice.
- **Tests.**
  - New: sitelanguages (34 assertions).
  - Updated: a11ypanel (Chioma's nudge also waits for the language suggestion).
  - Mutations: all 19 were caught.
  - Related suites pass: a11y, a11ypanel, assets, assetstamp, avhchrome, chioma, launcherdock, nav, navaccessible, navmember, portalnav, privacy, security, siteaudit, sitesearch (2219 assertions in all).
- **Checked in a browser.**
  - Nothing is sent to Google before a choice.
  - Yoruba and Hausa translate (desktop and phone), the choice carries to the next page, and English clears it.
  - The phone header does not overlap at 320–430px.
  - The suggestion appears for a Swahili phone only after the cookie notice and clears the launchers.
  - The translator works under the production security policy.

## P51b — Translated pages keep Afrovanguard's names; the site's faces carry Africa's letters (ADR 0057)

- **Names.** Translated pages keep Afrovanguard's names as written.
  - The terms list covers CACENTRE, NextGen Vanguard, VanQuest, Africa GATES, Circle of Influence, the Diary, the Academy, Chioma, the programmes and others.
  - Projects and people named in a page's structured data are kept.
  - A link whose words are its own address is kept (a project title, a person's name). "Read the record" is still translated.
  - Every person's name is kept.
  - This runs before Google's engine, and for content added later. Nothing is touched on an English page.
  - Spaces stay intact around kept words.
- **Letters.** New faces under the site's two family names, limited by unicode-range, so only a page that needs one downloads it.
  - They draw Hausa's ɓ ɗ ƙ ƴ, Ewe, Twi and Krio's ɛ ɔ ɖ ɣ ʋ, Kanuri's ǝ and Venda's ḓ ḽ ṋ ṱ in a matching face.
  - Sans: Source Sans 3's own letters, then Noto Sans. Serif: Gentium Book Plus.
  - Ge'ez (Amharic, Tigrinya), Tifinagh and Arabic come from the Noto fonts.
  - Subsets of fonts with reserved names are renamed, as the OFL requires. Licences are in `fonts/licenses/africa-fonts-OFL.txt`.
- **Scripts.**
  - Arabic loses the site's letter-spacing, which broke its joined letters.
  - Arabic, Ge'ez and Tifinagh get no faked italics and a little more heading line height.
  - The header seal keeps its gap in right-to-left.
- **Tests.**
  - sitelanguages grew to 100 assertions.
  - Mutations: all 16 were caught.
  - peoplephone and peopledirectory were updated for the marked name.
  - Related suites pass (2573 assertions across 22 files).
- **Checked in a browser.**
  - Chrome's own font report: every letter in eight sample lines (Hausa, Ewe and Twi, Yoruba, Venda, Kanuri, Amharic, Tamazight, Arabic) is drawn from the site's faces, never the phone's.
  - An English page downloads none of the new files.
  - On real translated pages, project titles, people's names and every listed term stay in English, with spaces intact.
  - Content added later is kept, and Google translates the rest when it scrolls into view.

## P52 — Cormorant's own African letters; renamed Source Sans subsets; Projects in every portal (ADR 0058)

- **Headings.** Gentium is gone. `tools/fonts/build_africa_serif.py` builds ɓ ɗ ƙ ƴ ɛ ɔ ǝ ə ɖ ɣ ʋ ɲ ʃ ʒ ʔ ɑ ɨ ʉ ḓ ḽ ṱ and their capitals from Cormorant Garamond's own strokes, one file per weight (400, 500, 600, 700, 500 italic), about 5.5 KB each.
- **Licences.** Source Sans 3's web subsets are rebuilt as `AfrovanguardSans-*.woff2` and renamed inside ("Source" is reserved). Adobe's TTFs are untouched. Licence files for Cormorant Garamond and Source Sans 3 are added; the Africa notice no longer mentions Gentium.
- **Projects.** Listed in every portal. Active NextGen Vanguards may run them (unless declined as members). Accounts waiting for confirmation see why and a link to their membership instead of the form.
- **Tone marks and more letters.** The Africa face now carries Cormorant's combining marks (and a built U+0329), with anchors on every built letter, so ɛ́ ɔ̀ Ɛ̃ are drawn and placed by one face. Added ɍ Ɍ (Kanuri) and ɵ Ɵ (Igbo).
- **Font QA.** Font Bakery outline checks (direction, contour count, overlaps) and Shaperglot language checks.
  - Contours are now clockwise, and the Ɓ/Ɗ counter slit is closed.
  - Font Bakery's remaining notes are one-unit joint lines on built letters and Cormorant's own glyphs.
  - Shaperglot finds no missing letter or unattached mark on the built letters for Hausa, Ewe, Lingala, Igbo, Kanuri, Fulfulde and Venda.
- **Tests.** sitelanguages 111 assertions; workprojects 264; full suite 15,829. Mutations: 13 of 13 caught (7 Projects, 6 fonts).
- **Checked in a browser.**
  - Chrome's font report: every heading letter in eight sample languages is drawn by Cormorant Garamond or Cormorant Garamond Africa; body text by Afrovanguard Sans. An English page downloads none of the Africa files.
  - Each built letter was looked at large in roman, italic and bold.
  - An unconfirmed account sees Projects with the reason, on desktop and phone; a member gets the app.

## P53 — Cormorant's African letters rebuilt in the designer's sources (ADR 0059)

- **Method.** The boolean cut-and-paste script is gone.
  - `tools/fonts/build_cormorant.py` takes Cormorant's Glyphs master sources (sha256-pinned).
  - `cormorant_africa.py` adds 39 letters to both masters by editing the designer's own strokes.
  - fontmake compiles every Garamond weight from them.
  - The same build writes the core TTF and WOFF2 and the AfricaSerif files.
- **Fonts.** Existing letters, metrics and advances are unchanged. Core woff2 sizes are unchanged (about 38 KB); AfricaSerif files are about 7.5 KB each.
- **Font QA.**
  - Font Bakery outline checks: no flags on the new roman letters, apart from one 6° bend in ʋ at 600. Italic notes are deliberate taper corners and k's own loop.
  - Shaperglot: Hausa, Fulfulde, Ewe, Yoruba, Lingala, Igbo, Bambara, Wolof, Kikongo, Venda, Kanuri and Dyula pass everything but the small-caps check, which Google's files fail too.
- **Tests.** sitelanguages now checks:
  - that the build uses the designer's sources and strokes, with no pathops;
  - that every TTF weight carries every letter `fonts.css` needs (read from the cmap).
- **Follow-up (seen large).**
  - ɣ and Ɣ: the loop is o drawn to a teardrop that runs into the v's point. Its strokes are lightened so the counter stays open in bold; it used to fill in.
  - ƴ and Ƴ: the hook is larger, with a long taper from the arm, so there is no notch at the join.
  - Ƙ: the hook is smaller and its ball is clear of the upper arm.

## P54 — The people spine (ADR 0060)

- **Why.** The 2027 framework needs every person's role, supervisor, status and goals. Those were scattered:
  - roles in six places, none with a supervisor;
  - "inactive" defined five ways;
  - no place for a member's own goals;
  - no consent record for profile details.
- **Appointments** (`lib/Appointments.php`): person × department × project × title × kind × reports to × duties × dates.
  - **Refused:**
    - your own appointment (to make, change or end);
    - reporting to yourself, or a loop;
    - the same active appointment twice;
    - ending without a reason;
    - changing an ended one.
  - Never deleted. Audited with old and new values.
  - A lead or coordinator waits for a second admin (`Approvals` op `appointment_create`); the approver may not be the one appointed.
  - Volunteer placements sync in each morning:
    - once per placement;
    - ended with the placement;
    - back only if the placement started again later;
    - a role ended by hand stays ended.
- **Membership status** (`lib/MemberStatus.php`): one status from the existing engagement level.
  - "Returning" lasts 60 days after inactive.
  - Alumni is set by staff with a note, never on your own record, and the sweep never undoes it.
  - Every change is logged.
- **Goals** (`lib/Aspirations.php`):
  - private by default;
  - a goal shared with mentors is read only by an active mentor or the circle lead;
  - staff see counts by category, never the words;
  - only the member edits them; at most 8 a year;
  - a review reminder once a quarter.
- **Details** (`lib/MemberDetails.php`): education, availability, experience, skills (a fixed list of 40), interests, and who sees the birthday.
  - Refused without consent to the current text (NDPA).
  - The member can clear them.
  - The birthday date stays office-recorded.
- **Screens.**
  - Studio → People → *Roles & reporting* (`$managementOnly`, POST, named staff, audited).
  - Portal → You → *My growth* (`portal/growth.php`: own rows only, same-origin + CSRF + rate limit).
- **Daily run.** In Engage's 04:00 run, after the levels: the status sweep, the placement sync, and the goal review reminders.
- **Not built (cut list):** zodiac, a 90-role catalogue, ten task statuses, a 13-tile dashboard, per-member AI affirmations, a second Cycles system. Department-scoped Studio access needs its own ADR.
- **Tests.** peoplespine has 71 assertions. Mutations: 28 of 28 caught.

## P55 — The framework's cut items: roles, task statuses, Daily Alignment, Cycles, dashboards (ADRs 0061–0064)

Each item below is enforced by the class named.

- **Role directory** (`lib/RoleDirectory.php`, `lib/Appointments.php`). It holds 93 roles in sections A–I.
  - Choosing a role fills in the department, kind, title and duties.
  - Deliverables are limited to 1,000 characters. A review date may not fall before the start date.
  - Review reminders go to whoever the person reports to, once for each date.
  - **Security fix:** `kindOf()` feeds the authority hold, so naming a directory role can no longer skip the second admin.
- **Ten task statuses** (`lib/TaskStatus.php`, `lib/Collab.php`).
  - The statuses are derived from existing fields. Withdrawal (`done = 2`) needs a reason, and only the giver can withdraw, before the task is done.
  - Withdrawn tasks leave My tasks and goal progress.
  - Review has a *Start review* step.
- **Daily Alignment** (`lib/Alignment.php`, `portal/alignment.php`).
  - One version per focus area. The AI only drafts; a second person approves, never the writer.
  - Members affirm today or yesterday, and reflect this week or last.
  - The zodiac is opt-in, and its preference is read only inside `Alignment`.
  - The endpoint checks same-origin, CSRF and a rate limit.
- **Cycles of Influence** (`lib/Cycles.php`, `portal/cycles.php`, Studio *Cycles*).
  - `$managementOnly` and audited. Staff never coordinate a cycle themselves.
  - Staff see goal counts by area only. Invitations go to members, and staff get a count back.
  - A cycle holds at most 25 members. The coordinator cannot leave. Closing needs an outcome.
- **Dashboards** (`lib/PeopleDashboard.php`).
  - The member sees their own ten tiles on Today, linked only to sections visible to them.
  - The institution's view is counts only. A test checks for the absence of names, goal words, task titles, role titles and emails.
  - Studio *People dashboard* is `$managementOnly` and read-only.
- **Migrations:** 0033 (role key, deliverables, review date, task withdrawal) and 0034 (alignment and cycles tables).
- **Tests:**

  | Test | Assertions |
  |---|---|
  | `taskstatus` | 51 |
  | `roledirectory` | 43 |
  | `alignment` | 71 |
  | `cycles` | 53 |
  | `peopledashboard` | 39 |

  Every mutation was caught, apart from one equivalent mutant in `roledirectory`. The full suite passes: 16,174 assertions.
- **Not built:** department-scoped Studio access (not chosen).

## P56 — Cycles inside COI, a restructured People dashboard, CACENTRE scoping and positions (ADR 0065)

- **Cycles inside COI** (`lib/Cycles.php`, migration 0035).
  - `circles.cycle_id` links a circle to a cycle.
  - People in a cycle = those who joined directly + active circle members + circle Leads.
  - Attaching or detaching a circle is `$managementOnly`, audited, and refused to the circle's own Lead. A circle already in another open cycle is refused as `taken`.
  - `askCircle` is refused to anyone outside the cycle, and for circles not in the cycle.
  - Leaving is refused as `circle` when the member is in the cycle through their circle.
- **Screens.**
  - Studio Cycles shows per-circle seats, sessions and attendance, with inline forms instead of browser prompts.
  - The portal's Cycles screen shows the cycle's circles and an "Ask to join circle" action.
  - The COI page links to the member's cycle.
- **Studio People dashboard.** Key figures that link to their sections only where the viewer's role allows, a "Needs attention" list and four cards. Counts only.
- **CACENTRE.**
  - The tasks tile hint shows "N more at CACENTRE" for the member who has them. The count is never added to any figure.
  - `DirectoryPush` sends `positions` only when `DIRECTORY_SEND_POSITIONS` is on. CACENTRE validates the field (`bad_positions`), stores it, shows it, and never acts on it.
  - **Deploy order:** CACENTRE first, then set the flag.
- **Tests.**
  - `cycles` 82 · `peopledashboard` 44 · `directorypush` 75 (Afrovanguard); CACENTRE `directorypush` 111.
  - Every mutation was caught on both sides: 11 on Cycles, 2 on the dashboard, 5 on the sender, 5 on the receiver. The one first missed (pending circle members counted in the cycle) now has a test.
  - Full suites pass: Afrovanguard 16,230 assertions, CACENTRE 7,404.
  - Updated for the intended nav move: `home`, `portalnav`.

## P57: Gentium Book Plus as the serif, as a quiet trial (ADR 0066)

- **Faces.** Every serif stack, the display token, mail, the PDF card, share images, certificates, the organogram and the constitution now name Gentium Book Plus. Cormorant stays in the repo, unused, as a one-commit revert.
- **Files.** SIL's TTFs, plus WOFF2 subsets from `tools/fonts/build_gentium.py`. Licence: `fonts/licenses/gentium-book-plus-OFL.txt`.
- **Weights.** 400–600 draw Book Regular and 700 draws Bold, so widths stay close to Cormorant's: the certificate's reference name still fits at 108.
- **Docs.** `docs/design-system.md` now says Source Sans 3, not Montserrat, and gains a typeface table with an owner line and a review date.
- **Tests.** `sitelanguages` has 135 assertions. New checks:
  - Gentium's faces and weights, and its Ge'ez, Tifinagh and Arabic fallbacks;
  - every TTF carries every letter;
  - the subset ranges;
  - the token;
  - no file still names Cormorant;
  - the licence.

  Six mutations, all caught. `cert` passes unchanged.

## P58: the PHP floor, no raw errors for visitors, and initials kept from the translator

- **Outage.** Production printed Composer's "requires PHP >= 8.2.0" line on every page. It also broke every Studio API reply, which is why staff could not add, publish or edit projects. ADR 0067 covers the fix:
  - dependencies are pinned to PHP 8.1;
  - Composer's platform check is off;
  - `lib/bootstrap.php` serves `503.html` or a JSON error, and logs the reason;
  - CI runs on 8.1.
- **Translator.** `assets/site/lang.js` marks avatar initials (one to four capital letters) as `notranslate`. Google had turned "EO" into a line of Ge'ez that burst its circle.
- **Tests.**
  - `phpfloor` (12 assertions): 6 mutations, all caught.
  - `sitelanguages` (138 assertions): 2 new mutations, both caught.
  - Full suite: 16,267 assertions pass.
- **Browser.** /people/ in Amharic: 107 of 108 initials are kept.

## P59: no technical text for visitors, and a sole Super Admin acts alone

- **Errors.** `lib/quiet.php` is loaded first by `lib/security.php` and `lib/bootstrap.php`. It:
  - turns PHP's on-page errors off on the web;
  - serves the branded 500 page (or JSON) for uncaught errors and crashes;
  - logs the detail.

  `.user.ini` sets the same at the host. The PHP-floor guard moved into `quiet.php`, which parses on old PHP. Checked with error display forced on:
  - a warning is hidden;
  - an uncaught error mid-page shows the branded page;
  - a fatal shows the branded page;
  - an API call gets JSON.
- **Sole Super Admin.** ADR 0068 lets the only Super Admin act alone:
  - adding and deciding a project they are on;
  - waivers and voids above ₦5,000;
  - approving their own hold or broadcast.

  All of it returns once a second Super Admin exists.
- **Responsiveness.**
  - The project record page no longer shows an empty frame when a project has no picture on the server.
  - An odd last figure in the stats takes the whole row on phones.
  - The Studio's "Add a project" form was checked at 390px.
- **Projects, end to end.** A named staff account, through the Studio API: add → edit → add an event → publish → in the published list and on its public page.
- **Tests.**
  - `solesuperadmin`: 13 assertions, 6 mutations, all caught.
  - `phpfloor`: 17 assertions, 5 new mutations, all caught.

## P60: the admin token manages projects

- **Change.** ADR 0069: the Studio's admin-token sign-in adds, edits and publishes projects. The audit trail records it as "superadmin (token)".
- **Checked end to end over HTTP with a throwaway token.** Token login, then:
  - add with an event, and publish;
  - correct;
  - add a second event;
  - the project is in the published list and on its public page.

  Five audit rows name the token.
- **Tests.** `workprojects` and `projectreview` were rewritten for the new rule. 3 mutations, all caught.

## P61: Cormorant is the serif again, with African letters adapted from Gentium

- **Change.** ADR 0070 ends the ADR 0066 trial: P57's switch to Gentium is reverted, and the site serves no Gentium file.
  - 28 of Cormorant's African letters (ɓ ɗ ƙ ƴ ɛ ɣ ʋ ʒ ɲ, their capitals and others) are replaced with Gentium Book Plus's shapes by `tools/fonts/africa_from_gentium.py`. The tool fits each letter zone by zone through a shared base letter, moves its mark anchors with it, and thins it to Cormorant's weight.
  - `build_cormorant.py` runs the tool last, so a rebuild keeps the letters. A rerun gives the same outlines.
  - SIL is credited in every file's copyright line and in the notices. The design-system doc names Cormorant again and keeps the Source Sans 3 correction.
- **Measured.** Stems and bars came out within about 10% of Cormorant's own at all five weights. For example, at 400 the stem of ɓ is 59 against b's 56, and the bar of ʒ is 16 against z's 15. Before thinning they were 80 and 41.
- **Checked by eye** in Chromium through the site's own `fonts.css`, at 400, 500, 600, 700 and 500 italic, with Hausa, Twi, Ewe, Fulfulde and Kanuri text. Only Cormorant faces load, and no font request fails. The home page headline is Cormorant.
- **Tests.** `sitelanguages`: 125 assertions. 9 mutations, all caught: thinning removed, a letter dropped, ɔ added, credit removed, anchors not moved, the build not running the tool, Gentium in the tokens, the SIL line removed from the notice, a TTF without the credit. Full suite: 16,281 passed.

## P62: the African letters are no heavier than Cormorant's own

- **Report.** The brand owner saw the P61 letters were "a bit thicker". Measured: they were 9–16% heavier per stroke than their Cormorant base letters, Ʋ up to 65%, and the italic 10% too light.
- **Change.** ADR 0070 amended. The thinning amount is now calibrated per letter to Gentium's own letter-to-base proportion. Added a hairline floor (Ɗ had fallen apart without one), a sideways-only second pass, and smooth brackets where thinning pulls a joint apart (ƙ and Ƙ).
- **Check in the build.** The build now measures what it made and stops on drift: median beyond ±5%, or any letter more than 25% heavier. Today: median 0%, worst +22% (Ɗ at 600). Rebuilt the P61 way, it fails with 16 named letters.
- **Checked by eye.** Before and after at 400, 600 and 500 italic, and close-ups of k ƙ K Ƙ ɓ Ɗ Ɓ Ʋ ɲ ɗ ɛ at 170px.
- **Tests.** `sitelanguages`: 129 assertions. 11 more mutations, all caught.

## P63: a month calendar of events

- **Request.** "It needs a calendar page, integrated with the events."
- **Change.** ADR 0071. `/events/calendar/` shows one month as a Monday-first grid with a day-by-day agenda beneath it. On a phone the agenda is the calendar.
  - It holds our own events, Africa GATES events (which open on their site) and the summit, each on every day it runs.
  - `SiteEvents::month()` builds it; the page only renders.
  - Members' and team events show only to the people they're for. Drafts never show. A signed-in page is never cached.
  - It is linked from `/events/`, the footer and the sitemap.
- **Checked by eye** in Chromium at 1366px and 390px, for December 2026 and for September 2026 (summit month). There is no sideways scroll at either size. Signed in as a throwaway local member, the members' event appeared, tagged, with `private, no-store`; signed out, it did not.
- **Fixed on the way:**
  - event chips spilled out of their cells;
  - hidden screen-reader labels widened the page;
  - an Africa GATES event whose feed ends before it starts read "6 Sep – 5 Sep".
- **Tests.** New `eventscalendar` test: 54 assertions. 16 mutations, all caught:
  - audience filter;
  - drafts let in;
  - continuing flag;
  - multi-day spreading;
  - Monday start;
  - month range;
  - month count;
  - day order;
  - external flag;
  - today;
  - in-month flag;
  - summit;
  - Africa GATES;
  - the route;
  - the signed-in cache header;
  - the phone layout.

## P64: the calendar is not just events

- **Request.** "You know the calendar is also not just events." The owner chose the programme sessions; of the holidays, only the Afrovanguard Anniversary; the member's own schedule; and birthdays. They also gave the 2027 session calendar.
- **Change.** ADR 0072. `lib/EventsCalendar.php` lays these over the events month:
  - **Programme sessions:** a band across each week ("Toni 2027 · week 3 of 12"), the first and last day in the agenda, and the month's sessions with their themes under its name.
  - **The anniversary** on 9 November.
  - **Signed in only:** the member's own reminders, tasks, sessions and meetings, and the birthdays each person allowed.
- **CACENTRE.** The 2027 sessions were on NGG's default dates (Toni from 6 January). CACENTRE commit `0b984be1` sets the published dates and themes. Its migration corrects only rows nobody edited, and never makes two sessions overlap. It needs deploying and migrating on CACENTRE before the live calendar shows 2027 correctly.
- **Checked by eye** at 1366px and 390px:
  - November 2026, signed in as a throwaway member: Domi bands, the anniversary, their reminder, their birthday and a birthday shared with the community. A birthday kept to the office did not appear.
  - April 2027 with the 2027 dates: Toni ends, a two-week gap with no band, then Medi begins.
  - No sideways scroll at either size.
  - The throwaway accounts were deleted afterwards.
- **Fixed on the way:**
  - "0 events this month" on a month full of programme entries;
  - a redundant "Members" tag on birthdays;
  - a test fixture that counted as team because of a leftover verification row.
- **Tests.**
  - `eventscalendar`: 89 assertions. 19 new mutations, all caught.
  - CACENTRE `programmesessions`: 43 assertions. 5 mutations, all caught.

## P65: The calendar shows structure, not the year's outline (ADR 0073)

- **Why.** The owner rejected P64's session boxes. The 2027 outline had been pasted in as each session's theme and shown in full under the month. It is a plan for the year, not calendar copy.
- **CACENTRE** (commit `9c0c28dc`): the 2027 outline now seeds the office-only notes. The public theme stays empty. The 2027 migration file is unchanged, so its ledger checksum holds.
- **The page:**
  - one line under the month for the programme year (sessions and breaks, with dates and weeks), replacing the boxes;
  - dashed "Break · N weeks" bands between sessions;
  - a session's first and last days in the agenda only, with no description.
- **Migration 0036** adds "Children's Summer Training" (2–27 Aug 2027) and "Exhibition, Principal Awards and Incorruptible Child Award" (28 Aug 2027) as published public events, editable in the Studio. It is idempotent by title and day.
- **Tests.**
  - `eventscalendar`: 97 assertions. 11 new mutations, all caught (two were missed at first and the tests were tightened).
  - CACENTRE `programmesessions`: 44 assertions.

## P66: Projects on the calendar (ADR 0074)

- **Why.** The owner asked for upcoming projects such as LCASP 2027 on the calendar, not only events.
- **`lib/ProjectCalendar.php`:**
  - `forRange` decides who sees which project. Members and volunteers see every live project with a start date. Others see published records and announced projects.
  - `show` announces a project's dates or takes them off. It refuses an own record, a project with no start date, and an archived project, and it audits every change.
- **Migration 0037:** the `work_project_calendar` table.
- **The page:**
  - steel-blue project bands, at most three a week, with a "+N more" count;
  - a "Projects" line under a now-labelled "Programme" line;
  - each project's first and last day in the agenda;
  - a "Project" key.
- **The Studio:**
  - Project records gains "Show dates on calendar" / "Take off calendar". The action is management-only and refuses an own record before it acts. It asks for confirmation first.
  - Each row shows the project's dates.
- **Checked by eye:** May and June 2027 with a throwaway, announced "LCASP 2027" (3 May – 25 Jun), at 1366px and 390px, with no sideways scroll. The project was deleted afterwards.
- **Tests:** `projectcalendar`: 35 assertions. 20 mutations, all caught.

## P67: The seven are "Expressions" (ADR 0075)

- **Why.** The owner renamed Afrovanguard's seven areas of work to "expressions", because "project" also meant the work members run. That clash showed once projects reached the calendar (P66).
- **Changed (wording only):**
  - the menus, mega menu and footer (static chrome rebuilt; PHP nav);
  - `/projects/` and each expression's page; the home, about, donate, partners and gallery pages;
  - project record breadcrumbs ("Expressions"), and the record's "Expression" field;
  - the partnership form ("Which expression");
  - Chioma, site search and `SiteFacts` (`/llms.txt`);
  - the portal project form, the volunteer screens ("expression or programme") and the Studio labels.
- **Unchanged:**
  - the URLs, `/projects/<slug>/`;
  - the code and column names;
  - the proper names "Kingdom Advancement Project" and LCASP's "Lagos Community Schools Advancement Project".
- **Rule:** `docs/writing-guide.md` now names expression, project and programme.
- **Tests:** `expressions`: 26 assertions. 14 mutations, which put the old word back one place at a time, all caught.
- **Note:** wording held in the live CMS (`data-cms` overrides) keeps its stored text until edited there.

## P68: One calendar for events and projects (ADR 0076)

- **Why.** The owner asked that upcoming projects and events use just one calendar. Projects were on the month page only. `/events/` also embedded a separate Google Calendar.
- **`lib/`:**
  - `SiteEvents::listFor` now returns projects with dates beside events, in date order and in the same shape (`ProjectCalendar::listFor` and `shape`). Who sees a project is unchanged (ADR 0074).
  - `calendarItems` gives the portal a project's first and last day.
  - `ics()` carries public projects as all-day spans, under the name "Afrovanguard calendar".
- **Pages:**
  - `/events/` gains a "Projects" filter and loses the Google Calendar embed.
  - The home rail tags projects.
  - Portal Today's list is "Coming up".
  - The month page and footer link are "Calendar".
- **Tests:**
  - `onecalendar`: 41 assertions. 21 mutations, all caught; one was missed at first and the test was tightened.
  - `siteevents` now checks events only, because projects share the list.
- **Clean-up after the owner's review ("This is not clean"):**
  - The card's "Hosted by" line shared a class, `.avev-host`, with the big "Host with us" section, so every Africa GATES card had a tall empty panel. It is now `.avev-hosted`.
  - On a phone, the two remaining links ("View by month", "Subscribe to the calendar") share one row. The Africa GATES link is dropped, because their events are already in the list. "When" spans the width, and the categories are one row that scrolls sideways.
  - Project covers say "Afrovanguard · Projects" and "Project".
  - Checked at 390px and 1366px: no sideways scroll, and each row on one line.
- **Project cards, after the owner's review ("The project card design looks terrible", "They should be able to have cover photos too"):**
  - Without a photo: a light date panel showing the expression, the length, the first and last day in lining numerals, and progress.
  - With a photo: the photo is the cover, with pills and the progress bar laid over it.
  - Migration 0038 adds `work_project_cover`. `ProjectCalendar::setCover` / `covers`; the Studio action `project_cover` (management-only, refuses an own record first, audited); and "Add / Change / Remove cover photo" on Project records.
  - The photo staff set comes first, then a published record's first public photo.
  - Checked at 1366px and 390px with one project with a photo and two without.
  - `onecalendar` now has 65 assertions. 14 cover mutations: 13 caught. The 14th, dropping the `//` guard, changes nothing, because `av_safe_asset_url` already refuses protocol-relative links.
- **Note:** dates kept only in the Google Calendar must be added as events in the Studio.

## P69 — The calendar page, cleaned up; /project/… addresses forward

- **Month grid:** the programme week is one label in a left gutter beside each week ("Toni 2027 / Week 2 of 12", or "Break"), instead of a stripe per session over every row. Projects are slim bars inside the week, under the day numbers, rounded where they start or end. A week is three rows that read as one: numbers, project bars, events.
- **Week numbers:** each row is numbered by its last day in the session, so two rows never show the same week (it showed "week 1 of 12" twice when a session began midweek).
- **Top of the month:** two tidy lists, Programme and Projects, with dates aligned right, instead of run-on lines. The hero names projects.
- **Phone:** the colour key is hidden (every agenda card carries its own tag) and the summary is one column. A place, a name or a date range never breaks mid-phrase. The agenda cards keep their old look, and so do the project cards on /events/.
- **Addresses:** `/project/sts` (singular), `/project/…` and the expressions' long names (`/projects/street-to-stardom`, `/projects/techome`, `/projects/kingdom-advancement-project`, …) forward (301) to the real page. `router.php` (`av_project_alias`) does it locally; `404.html` (built from `lib/errors.php`) does the same for any host; `.htaccess` has the rules for Apache, but it is never committed, so **the deployer must copy the new "project/…" block into the live `.htaccess`** (the 404 page covers it meanwhile).
- **Tests:** `calendarlayout` (11) is new; `eventscalendar` adds distinct week numbers and the hero copy. Mutations: 8 of 8 caught (one mutation line mistyped and re-checked by hand).

## P70 — When an Academy course is available (ADR 0077)

- **Dates:** four optional dates on a course (enrolment opens, enrolment closes, course starts, course ends), set in the Studio's new "Dates" card in Lagos time. Migration 0039 adds the columns and `course_interest`.
- **Enforced on the server, by the clock:** `CourseRules::start` refuses enrolment outside the window (`not_yet` / `closed`); `CourseRules::lessonState` shuts lessons before the start (`not_started`) and closes work after the end (`ended`, still readable); `pay_init` refuses payment when nobody can enrol. Staff, anyone already enrolled, and a learner with the new `dates` exception are not held. `all` does not include `dates`.
- **Pages:** the course page shows the dates in the facts, a badge ("Enrolment opens 5 Jan 2027", "Ended"), a line under the price, and hides Enrol / Pay outside the window, offering "Email me when enrolment opens". The lesson page says why a lesson is shut and offers Start learning only inside the window.
- **Automated:** `LmsDrip::sweepSchedule` in the cron tick sends, once each, "Enrolment is open" (to those who asked), "Your course has started" and "Two days left", each with a bell. The weekly "pick it back up" nudge stops once a course ends.
- **Staff action:** `ac_save` (CSRF-checked write) validates the dates before saving, keeps them unchanged for an editor (with a notice), and logs `AdminAudit` `academy/course_dates` with before and after.
- **Tests:** `courseschedule` (72 assertions) is new; `lmsdrip` expects the new sweep. 20 mutations, all caught.

## P71 — Projects: one directory, a page for work across Afrovanguard (ADR 0078)

- **Why:** the owner said project pages "feel impossible to access". The review found:
  - there was no listing page (`/projects/record/` returned 404);
  - the menu linked to a section near the bottom of the hub that needs JavaScript;
  - every live record sat under "Across Afrovanguard", which had no page;
  - expression pages listed their records near the bottom;
  - site search did not read records.
- **New pages:**
  - `/projects/records/` lists every published project, 24 to a page. It filters by expression (chips with counts), year, status and search, and sorts newest or oldest first. It uses plain GET, so it needs no JavaScript.
  - `/projects/across/` shows the work that is under no expression.
  - Filtered views are `noindex`.
- **Layout:**
  - Expression pages show their projects second, with "See all N … projects".
  - A record has a full breadcrumb (Home › Expressions › expression › title) and "More from" its expression.
  - All of these use one card, `avpj_record_card()`.
  - The menu, drawer and footer link "Every project" and "Across Afrovanguard". Both pages are in the sitemap.
- **Search:** published records are in site search (`PublicProjects::searchable`).
- **Addresses:** `/projects/record/`, `/projects/org/` and `/projects/across-afrovanguard/` forward through `router.php` and `404.html`. **The deployer must add the two `.htaccess` lines from ADR 0078.**
- **Fixed on the way:**
  - A filter sent as an array (`?year[]=…`) raised PHP warnings; it is now dropped.
  - The "not published" page linked to the hub; it now links to the directory.
  - ADR 0077 was missing from the ADR index.
- **Tests:**
  - `projectsdirectory` (57 assertions) is new.
  - `expressions` and `calendarlayout` follow the new links and 404 script.
  - Mutations: 20 tried, all caught. Two were re-run because the first attempt hit the wrong line.
- **Checked:** at 1366px and 390px with 28 seeded records. No sideways scroll on the directory, the Across page, a record or an expression page.
- **Not run:** HawkScan (no `HAWK_API_KEY`).

## P72 — A project record like an expression's page; the hub at /expressions/ (ADR 0079)

- **Why:** the owner said the record's "structure looks different from other pages", and asked to "improve structure, responsiveness, flow, psych" and for the expressions link to be `/expressions`.
- **Record layout:**
  - It now has the expression page's structure: a dark hero, a sticky "On this page" bar, an overview with facts, then full-width sections.
  - The review is stated in the hero.
  - The bar marks the section being read.
  - Events sit side by side.
  - Without a photo, the hero is short.
  - Type and status are no longer repeated in the facts.
  - A bare head count no longer gets a section of its own.
  - The page ends with "Be part of the next one".
- **Phone:**
  - The buttons fill the width.
  - The numbers stay on one row.
  - The bar fades at the edge.
  - The hero and the sections share one left edge.
  - There is no sideways scroll at 390px.
- **/expressions/:**
  - The hub moved to `expressions/index.html`, and every link to it was updated (menu, footer, breadcrumbs, search, sitemap, Home pillars).
  - `/projects/` and `/project` forward with a 301.
  - `projects/index.html` only forwards.
- **.htaccess (tracked):**
  - Added the redirects for the hub, the record directory and the Across page.
  - Added the P69 `/project/…` and long-name redirects, which had never reached the file.
  - All are above the real-file guard.
- **Tests:**
  - `projectsdirectory` (now 70 assertions) covers the layout, the bar's sections, the up-front review, the suppressed section, the next step, the hub redirects and the `.htaccess` rules.
  - Updated to the new addresses: `expressions`, `calendarlayout`, `projects`, `siteaudit`, `publicprojects` and the static-page lists.
  - Mutations: 8 tried. 7 were caught. 1 (the timeline link) is equivalent, because every record has a timeline, so it was replaced with the events link, which was caught.
- **Not run:** HawkScan (no `HAWK_API_KEY`).

## P73 — Past work from the Annual Report; evidence on published records by default (ADR 0080)

- **Seed (`lib/PastWork.php`, migration 0040):**
  - 39 project-years from the 2017–2025 Annual Report go into the review queue.
  - Records already on the site are filled in, never overwritten, and keep their state.
  - Dates and venues come from Alimosho Today stories where given (2022 Business Summit, 2024 Ogidi Ọmọ, the 2023 School Storm schools). Otherwise a record shows its year.
  - No money figures.
  - Damope Studios and Dogman Pet World are partners on every project from 2020 to 2023.
- **Evidence (migration 0041):**
  - It shows when a record is published and when it is added to a published one. Every published record was backfilled.
  - Anything taken off stays off.
  - A photo with a recognised child still needs a guardian's consent.
  - In the Studio, each piece has a "Show on the public record" or "Take off the public record" button (`project_staff_evidence`).
  - Its guards: management-only, POST with CSRF, own-record refusal, consent for photos, and the audit trail.
- **Display:**
  - A 1 January to 31 December record shows as the year: on its card, in the hero and with no timeline start or end.
  - A record with no photo uses its expression's cover art.
- **Tests:**
  - `pastwork`: 44 assertions.
  - `projectreview`: updated for the new action.
  - Full suite: 16,739 passing.
  - Mutations: 9 tried and 9 caught (own record, other project's evidence, hidden stays hidden, consent, publish default, summary overwrite, year on the card). Two first attempts hit the wrong line and were redone.
- **Not run:** HawkScan (no `HAWK_API_KEY`).

## P74 — Impact reports read online (ADR 0081)

- **Pages:** `/reports/impact/` (2017–2025 overview) and `/reports/impact/YYYY/` (one year), in `reports/impact/index.php`. A year with no edition is a 404 with `noindex`. Routed in `router.php` and `.htaccess`, and listed in the sitemap.
- **Data (`lib/ImpactReports.php`):**
  - Projects come from `PastWork::ROWS`, so no figure is typed twice.
  - 2024 and 2025 have chapters from the STS Report 2024, the 2025 Afrovanguard Impact Report and the STS 2025 Donor Impact Report.
  - Reach is shown only where a report recorded a total. 2022 and 2024 show their projects' counts, labelled, and are left out of the total.
  - Left out: money, staff and volunteer lists, children's names. `problems()` fails on money in a chapter.
- **/reports/:** each year is a `web` row in `Reports::ROWS`, opened in the same tab. `web` must be the overview or a year `ImpactReports` has.
- **Tests:**
  - `impactreports`: 34 assertions.
  - Full suite: 16,777 passing.
  - Mutations: 5 tried and 5 caught (web year, web path, 404, overview total, order).
- **Not run:** HawkScan (no `HAWK_API_KEY`).

## P75 — Wrong partners removed from the seeded past work (ADR 0080)

- **What was wrong:** the first seed gave the 2022 Alimosho Business Summit partners from a news search. The owner confirmed Afrostrength Ltd, AlimoshoToday.com and AlimoshoTv.com, which stay. Sterling Bank, Fundbox.ng and WeCare Foundation were wrong.
- **Fix (`PastWork::correct`, migration 0042):**
  - Removes those three partners, but only where the seed added them. A partner with the same name that staff added stays.
  - Empties the filler "Partner organisation" text and takes out wording the report does not support ("grants and loans").
  - Rewrites three summaries that talked about the report ("The report counts …") so they speak to the reader.
  - Every change is audited (`project_fix_seed`). Running it twice changes nothing.
- **Display:**
  - An event of kind "Other" is no longer labelled "Other" on the record or its timeline.
  - Partners sit in a grid, not one long column.
- **Tests:**
  - `pastwork`: 55 assertions. Full suite: 16,788 passing.
  - Mutations: 4 tried and 4 caught (staff partner kept, removal, filler, the "Other" label).
- **Not run:** HawkScan (no `HAWK_API_KEY`).

## P76 — 2025 records cleaned up, partner logos (ADR 0080, ADR 0082)

- **2025 records (`PastWork`, migration 0043):**
  - Summaries rewritten to speak to the reader; counts filled where the 2025 reports give them (Summer School 86, BEC employability 50).
  - New 2025 rows from the reports: Alimosho School Storm, MediaPro and Techome online training, Green Root Naija.
  - `correct()` fills a count only where the seed left it at 0. A count staff entered stays.
- **Partner logos (`lib/PartnerLogos.php`, migration 0044):**
  - One logo per partner name. Bundled logos for four partners; the others are uploaded in the Studio.
  - `partner_logo_set`: CSRF, management capability, `not_found`, `own_record`, `invalid`, and `AdminAudit::log`.
- **Tests:**
  - `pastwork`: 60 assertions. `partnerlogos`: 20 assertions.
  - Mutations: 5 tried and 5 caught (own record, any URL, partner not listed, audit, count guard).
- **Not run:** HawkScan (no `HAWK_API_KEY`).

## P77 — Repeating events and the 2027 calendar (ADR 0083)

- **Repeating events (`lib/SiteEvents.php`, migration 0045):**
  - One event carries a rule. Lists show its next date once. The grid, the portal calendar and the weekly digest show every date.
  - `.ics` and Google receive one series with its RRULE.
  - The Studio has a "Repeats" picker. It refuses a repeat that is not on the list, a last date before the start, and a weekly event longer than a week.
- **2027 plan (`lib/Plan2027.php`):**
  - Four proposed days as all-day events.
  - 15 programmes as dated projects on the calendar; month-only ones say the day will be announced.
  - 8 community series and the seven Expressions' weekly meetings (members only).
  - Nothing Africa GATES already publishes. Seeding twice changes nothing, and staff changes stay.
- **Reminders:** a day-before reminder for one-off events (`Nudges::eventsTomorrow`), once per person. The weekly digest includes series dates.
- **Home and Expressions pages:**
  - Home: "Coming up: events and projects", with at most one repeating card.
  - Expressions: a new "Expression, project, academy" section, and the 2027 mandates in the one-liners.
- **Tests:**
  - `plan2027`: 46 assertions. 25 related test files pass.
  - Mutations: 7 tried and 7 caught (unknown repeat, long weekly, listed once, month grid, no reminder for a repeat, idempotence, RRULE in .ics).
- **Not run:** HawkScan (no `HAWK_API_KEY`).
## P78 — Expression page heroes: the site's own, changeable in the Studio, always sharp (ADR 0084)

- **Hero:** every expression page uses the site's hero, the home page's style: a full-width photo, the shade, a gold eyebrow, a white serif headline and the gold button. The pages differ by photo and words only. Two earlier tries were dropped after the owner's review: a colour per expression ("inconsistent with the brand"), then three layouts on ink, gold and cream grounds ("Use the website's brand … the Afrovanguard website's hero style throughout"). No layout, colour or extra token is left.
- **Studio:** Project records → Expression pages → "Change hero", for management only. Staff can change the photo ("Upload photo" / "Use default photo"), the headline and the intro, then "Save hero" or "Cancel changes". "Reset hero to default" asks first. Each field falls back on its own.
- **Data:** migration 0046 adds `expression_hero`. `ExpressionHero::set` refuses, in order:
  - an expression with no page here;
  - a field that is not text, or contains a control character;
  - text over the length limits;
  - a photo link that is not ours or `https://` (it must pass `av_safe_asset_url` too);
  - a photo of ours under 1600 px wide (`too_small`).

  Saving an unchanged hero logs nothing. Each change is audited as `expression_hero_set` / `expression_hero_reset`, with a from/to diff. There is no own-record refusal: the page is the organisation's (see the ADR).
- **Sharp images:** the hero has a `srcset` from 640 to 2560 (`Thumbs::WIDTHS` gains 1920 and 2560, still never upscaling), with `sizes="100vw"`. The preload carries the same set. The Studio checks a photo's width before uploading it, warns on a hero already too narrow, and lists 320-wide copies.
- **Tests:**
  - `expressionhero`: 50 assertions.
  - `thumbs-search`: the ladder now reaches 2560.
  - Mutations: 11 of 11 caught. They covered the width refusal, the `srcset`, the 1920 `src`, the ladder, the preload, the page `srcset`, the Studio's width check, its thumbnails, the non-text guard, the unchanged-hero guard and `av_safe_asset_url`.
- **Screenshots:** all six pages at 1366px and 390px: no sideways scroll.
- **Still needed:** real photos at least 1600 px wide for each expression. Exports of the 2025 report's pages are 1363–1680 px wide after cropping, and KAP has no photo in the report.

## P79: expression cards, photos and the nav

- **Cards:** every expression card uses its own Canva AI cover (`art-<slug>-640…1920.webp`). Heroes keep photos: STS and Techome from the STS Report 2025, KAP from the Yeye Oodua deck.
- **Nav:** labels never wrap. Tested at 1180–1920px in English and with long translated labels.
- **Tests:** `expressionhero` 93, `projects` 426, `sitehome` 46, `thumbs-search` 28, `assetstamp` 24.
- **Mutations:** a card pointed back at its photo, and the partners card reading `img` instead of `art`. Both caught.
- **Heroes:** all seven expression pages now lead with their cover art, the same as their cards (the user's call). On desktop the art sits on the right and the words on ink on the left (`.avpj-hero--art`). The MediaPro guitars photo and the KAP photo are removed; the STS and Techome photos stay in the /projects/ gallery.

## P80: The calendar on one screen (ADR 0085)

- **Layout:** `/events/calendar/` now fits one screen on a desktop. A compact header sits across the top. The month grid is on the left with the key under it. The chosen day, the Programme and Projects lists and the footnote are on the right. Each pane scrolls on its own if it must.
  - At 1366×768 the calendar ends at the bottom of the screen, with nothing overflowing. The same holds at 1440×900 and at 1920×1080.
  - Before, the page was 2,745 px tall and the grid started near the fold.
- **Phone:** a grid of numbers and dots, one screen high, sits above the chosen day. Before, the grid was hidden on a phone.
- **Accessibility:**
  - Every day is a link named with its weekday, date and event count, and it goes to that day's entry.
  - The days are one tab stop: the arrow keys, Home and End move between them, and Page Up and Page Down change the month.
  - A polite status line says which day is showing. The caption explains the keys.
  - The month links return focus to the month heading. The arrow buttons now have words for screen readers.
  - Without JavaScript, the list is still the whole month.
- **Labels:** "Show this month", "Subscribe to the calendar (.ics)", "See the events list" and "Show the whole month" (a toggle with `aria-pressed`).
- **Tests:**
  - `calendarscreen` is new, with 30 assertions. It renders the page.
  - `eventscalendar` now expects the compact phone grid.
  - `calendarlayout`, `projectcalendar`, `onecalendar`, `siteevents` and `assetstamp` pass.
  - Mutations: 19 of 19 caught. They covered the day names, `aria-current`, the caption, the status role, the focus hash, the heading's `tabindex`, the count, the entry for every day, the script tag, the hidden dots, the pane scroll, the screen height, the hidden empty days, the phone dots, one-day mode, the arrow step, the Page Down focus, the roving tab stop and the announcement.
- **Full suite:** one failure. `siteaudit` "Africa GATES is shown with its own event photo" was already failing on the base commit and is not touched here.
- **Heroes:** all seven expression pages now lead with their cover art, the same as their cards (the user's call). On desktop the art sits on the right and the words on ink on the left (`.avpj-hero--art`). The guitars photo (now `sts-music`) and the KAP palace photo moved to the /projects/ gallery, beside the STS and Techome photos.

## P81: joining in four parts, goals with steps, roles and projects

- **Joining** (ADR 0086): About you, Your time and skills, Your goal, How you will serve, one part on screen at a time. Learners give the first part only. Everything is checked before anything is saved; a refusal opens the part to fix.
- **Profession:** a fixed list of 19 broad lines, no "Other". Old typed professions still count; the People page keeps its own wording.
- **Goal coach:** a goal becomes 4 to 6 dated steps with free resources from a fixed list. The AI may write the steps but cannot add links. One bell a day at most. My growth shows the next step and folds the rest.
- **Picks:** a role without authority and a project held for the session; staff confirm in Members → Approvals ("Confirm role", "Decline project", "Take up idea"). Own requests refused; a decline needs a reason.
- **Tests:** `memberpicks` 48 (new), `membersetup` 24, `bio` 34, `memberprofile` 39, `profileadmin` 89, `approvals` 28, `portalviews` 85, `engage` 223, `siteaudit` 147 (its Africa GATES check now pins the cover art).
- **Mutations:** 14 of 14 caught: the authority filter, the session lock, own-record, the decline reason, the idea cap, the confirmed-role lock, the profession list, the AI link drop, the resource check, the step owner, the re-plan wait, one bell a day, check-before-save, consent.
- **Browser:** the four parts and My growth checked at 1366px with no page errors.
## P82: CACENTRE work for the people there; tasks that say what done is

- **On-site class** (ADR 0087, migration 0049, lib/CacOnsite.php):
  - Who is in it: staff "on" or "off" on the member desk, else at least 3 days through the CACENTRE gate in 14 (`tasks.cac_onsite_gate_days`).
  - Only the class gets CACENTRE tasks, its week, its Goalspace and the steps of goals mirrored from CACENTRE. The goal's owner always may.
  - Refused for everyone else: given, taken, suggested, or shown in the pool.
  - Studio: `member_onsite` and `member_onsite_set` are management-only, refuse the member's own record and are audited.
- **Task quality** (lib/TaskQuality.php): a drafted task needs a verb first, a specific title and a checkable "done when". Vague drafts are dropped, and if every draft is vague the planner falls back to the author.
- **Dates** (lib/TaskCalendar.php): due dates fall on working days (programme days, holidays). They respect the task's size, a 120-day cap, the holder's away dates and the days the holder gives. The planner is given the calendar.
- **Reminders** (lib/Nudges.php): two days before a task is due, on the day and the day after, once each, for accepted tasks only; off with `tasks.due_reminders`. A notice goes out three days before a project of theirs starts.
- **Tests:** `caconsite` 34, `tasksmart` 35, `taskmatch` 38, `goalplanner` 17, `accessreview` 46.
- **Mutations:** 26 of 26 caught.
- **Africa GATES check:** `siteaudit` pinned the old event photo; P73 moved it to the cover art, and it passes.

## P83: a calmer Goalspace, here and at CACENTRE

- **CACENTRE** (branch `claude/goalspace-calm`): one next step on Home and My work with the rest folded; reasons that say what to do; "Need more time" and "Hand it back" reach the lead as a decision, and the asker hears the answer; leads see who needs a hand. 24 new checks; 8 of 8 guards caught; full suite 7408; browser flow passes. The portal door now takes `move-date` and `hand-back` (integration test 24; both caught when removed).
- **Here** (ADR 0088): the Tasks page panel drops "overdue" and red, says "Going fine", "Slower than planned", "I'm stuck", and offers the two asks on an open task. `goalspace` 26 (the routes, the reasons, no blame words, the ask form); 4 of 4 mutations caught. Checked in a browser at 390px with mocked data: the right request for each ask, a hand-back without a reason stopped on the page, no page errors.

## P84: members give their own birthday at joining

- **Joining part 1** (ADR 0089): "Your birthday (optional, no year)", day and month. Both or neither, a real date, saved once (`Birthdays::claim`); after that the office changes it. An office record and its year are never overwritten. Who sees it stays the member's choice under My growth, the office by default.
- **Tests:** `birthdays` 34 (claim: empty, half, impossible, 29 Feb, saved without a year, same date again, a different date refused, office year kept, office record not overwritten), `memberpicks` 52 (refused in part 1, needs both, a refusal saves none, saved on finish).
- **Mutations:** 6 of 6 caught.
- **Browser:** part 1 at 390px: the two selects sit side by side under their hint, no sideways scroll, no page errors.

## P85: the Goalspace card and the birthday fields, redone

- **Goalspace card** (ADR 0088, updated): a card per task with a date chip, a three-way "How's it going?" switch that remembers the last answer, and two buttons: "Mark done" (a link field; Save waits for a link) and "More time or hand back" (date chips and reason chips, an optional line). On a wide screen the switch and the buttons share one line. Checked inside the real portal page with the site's styles at 390px and 1366px, with mocked Goalspace data: the right request sent, no sideways scroll, no page errors.
- **Birthday** (ADR 0089): month first; the day list keeps only the days that month has (29 in February); the date is said back ("We'll celebrate you on 29 February. To change it later, ask the office.").
- **Tests:** `goalspace` 28, `memberpicks` 54; a request's Accept-only card mutation caught.


## P86 — Two sessions' work merged

- **What was merged:** `claude/gracious-maxwell-qkwzg1` (expression heroes and covers, the one-screen calendar, joining in four parts, CACENTRE on-site work, Goalspace, birthdays).
- **Numbers that clashed:**
  - Their ADRs 0077–0082 are now 0084–0089.
  - Their entries P70–P77 are now P78–P85.
  - Their migrations 0039–0042 are now 0046–0049. The runner keys on the number, and both sessions had used 0039–0042.
- **Other fixes:**
  - Their cover images for the old `/projects/` hub were moved to `/expressions/`, where the hub now lives.
  - The `expressionhero` test reads `/expressions/` now.
- **Tests:** full suite, 17,161 passing.
- **Not merged:**
  - `claude/afrovanguard-codebase-audit-0esnj1` (July–August, 79 conflicts) and `claude/academy-500-error-uux4an` (July, 26 conflicts).
  - Both branch from July, and main has since moved past them. They need a decision, not a blind merge.

## P87 — The 2027 calendar keeps only what the plan says (ADR 0083, amended)

- **Removed by migration 0050 (`Plan2027::correct`):**
  - the eight guessed community series;
  - the guessed meeting times (meetings are now all-day, every week, on the document's day);
  - programme dates stretched past the plan's months.
  - Anything staff have edited stays.
- **Expression pages:** "Team meets" shows each Expression's weekly meeting, read from the calendar.
- **Expressions page:** the explainer section is removed (owner).
- **Tests:**
  - `plan2027`: 57 assertions.
  - Mutations caught: staff edits kept, guessed series removed, no meeting time, page shows the meeting.
- **Not run:** HawkScan (no `HAWK_API_KEY`).

## P88 — Regular activities and the calendar filter (ADR 0083, amended)

- **Regular activities:**
  - The ten community series and yearly items are listed beside the calendar from January 2027, with how often each happens (`Plan2027::REGULAR`).
  - No day or time is guessed.
- **Day-by-day filter:**
  - Buttons for each kind hide it on the grid and the list together.
  - The choice is remembered and announced to screen readers.
  - "Members only" shows for signed-in members only.
- **Tests:**
  - `plan2027`: 65 assertions.
  - Mutations caught: regular list before 2027, "Members only" shown to visitors.
  - Calendar suites pass: eventscalendar, onecalendar, calendarlayout, siteevents, events.
- **Not run:** HawkScan (no `HAWK_API_KEY`).

## P89 — 2027 projects match the programme sessions (ADR 0083, amended)

- **Dates:** the ten projects that run through a session now use CACENTRE's published 2027 session dates (`Plan2027::SESSIONS`). Projects with named days or months keep those dates.
- **Live data:** migration 0051 runs `Plan2027::correct()`. It moves projects still on an earlier seed's dates. A project staff created, or whose dates staff changed, is left alone. Each move is audited as `project_fix_plan`.
- **Tests:**
  - `plan2027`: 72 assertions.
  - Mutations caught: an old span left out, a project off its session, staff-created projects moved.
  - Also passing: projects, projectcalendar, onecalendar, eventscalendar, home.
- **Not run:** HawkScan (no `HAWK_API_KEY`).

## P90 — Record covers and the record panel

- **Covers:** a record with no photo of its own used to show one stock photo, the same on every card. It now shows a made cover with its year and Expression, on one of six tones picked by its id (`PublicProjects::coverHtml`). The cover is the same on `/projects/`, the Expression pages, the partners page and `records.js`. A record page with no photo uses its Expression's art, or else the plain texture. It no longer falls back to the stock photo.
- **Record panel:** figures use lining numerals, which sit evenly on the line. "Completed" is left out when every project is completed, because it would repeat "projects on the record". The grid lines have a fallback colour.
- **Tests:**
  - `publicprojects`: 116 assertions.
  - Mutations caught: one tone for every record, the card back on the stock photo.
  - Also passing: pastwork, projects, home, expressions, expressionhero, partnerlogos.
- **Not run:** HawkScan (no `HAWK_API_KEY`).

## P91 — Renumbered migrations no longer stop the ladder (ADR 0090)

- **Problem:** a server that ran `gracious-maxwell` before the merge holds its migrations under 0039–0042. Our 0039–0042 then read as edited, `up()` stops, and the past-work seed (0040, 0043) never runs. The owner could not find the seeded records in "Waiting for review".
- **Fix:** `Migrations::reconcile()` runs at the start of `up()` and moves those rows to 0046–0049. Our 0039 onward then run on the next deploy or cron tick.
- **Tests:**
  - `migrations`: 89 assertions.
  - Mutations caught: no reconcile, moving onto a number that has run.
  - `dbmigrate` passes.
- **Not run:** HawkScan (no `HAWK_API_KEY`).

## P92 — The last two open branches recorded as merged (superseded)

- **Branches:** `claude/afrovanguard-codebase-audit-0esnj1` (47 commits) and `claude/academy-500-error-uux4an` (7). Both are from July–August. Their work reached this line through other merges and was developed further here.
- **Checked:** 270 of the 273 files they add are present. The other three were retired on purpose: `portal/diary.js` and `portal/notebooks.js` (diary view v1) and `lib/RecallBot.php` (`suite` test checks it stays gone). Also checked by hand: the meetings access fix, PHPMailer, the IQ games, NGV and the Academy 500 fix (now the migration ladder).
- **How:** a merge with the `ours` strategy. The history records the branches as integrated; the files are unchanged (diff empty). This follows the precedent of `dns-to-sts` (1a8c5c64).
- **Result:** every remote branch is now behind this one, none ahead.

## P93 — Migrations run on MySQL, and without cron (ADR 0090, amended)

- **Bug:** on MySQL, `0040_past_work` failed ("There is no active transaction"), so no past-work record reached "Waiting for review" and every migration after it stopped. The cause: the audit log's `CREATE TABLE IF NOT EXISTS` inside the seed's transaction, which MySQL commits implicitly.
- **Fix:**
  - `AdminAudit::ensure()` creates `lms_audit` only when it is missing.
  - `PastWork` commits or rolls back only an open transaction.
  - `Migrations::upIfDue()` runs due migrations on a Studio read, at most every ten minutes.
- **Checked on MariaDB 10.11:**
  - from empty, 51 of 51 apply, with 43 records waiting for review;
  - with the other branch's 0039–0042 recorded, reconcile moves them and the rest apply;
  - a second run changes nothing.
- **Tests:**
  - `migrations`: 95 assertions.
  - Mutation caught: upIfDue without its ten-minute wait.
  - Also passing: pastwork, publicprojects, plan2027, projects.
- **Not run:** HawkScan (no `HAWK_API_KEY`).

## P94 — Tests keep Studio reads from running the real ladder (ADR 0090, amended)

- **Problem:** since P93, any test that called a Studio read ran every due migration on the shared test database. That seeded the 2027 plan and broke 5 `eventscalendar` assertions, but only in the full run.
- **Found by:** bisecting the earlier test files. `certregister` (a Studio read) followed by `eventscalendar` failed.
- **Fix:**
  - `Migrations::upIfDue()` does nothing when `AV_MIGRATE_ON_READ=0`.
  - `tests/run.php` sets it.
  - `migrations.test.php` turns it back on only for its own check, against a scratch ladder, then off again.
- **Also:** `drift` now lists `migrations_checked` as a reviewed meta key.
- **Audit, MySQL (MariaDB 10.11):**
  - 89 public pages return 200 with no PHP errors.
  - 211 Studio read actions give no SQL errors.
  - Event, calendar, plan, record and nudge write paths all succeed.
- **Tests:**
  - Full suite: 17,212 assertions pass.
  - Mutation caught: removing the switch fails `migrations`.
- **Not run:** HawkScan (no `HAWK_API_KEY`).

## P95 — The dev router serves /give/feed.xml, and a test keeps it in step with the host

- **Audit:** a crawl of 194 public pages on the dev server checked for:
  - a missing `<title>` or `lang`;
  - an `<img>` without `alt`;
  - duplicate ids;
  - anything other than one `<h1>`;
  - PHP warnings.
- **Result:** none found. The broken links found were:
  - `/Images/…`, a folder that lives only on the host and is not in the repository;
  - `/give/feed.xml`, which `.htaccess` rewrites but `router.php` did not.
- **Fix:** `router.php` now serves `/give/feed.xml`.
- **Tests:** `htaccessdirs` now checks that every `.xml`, `.json`, `.ics` or `.txt` URL the root `.htaccess` rewrites is also routed by `router.php`, and that it checks at least eight of them.
  - Mutation caught: renaming the router's feed path.

## P96 — Commitment fees are charged without a cron

- **Problem:** the NextGen Vanguard commitment fee was posted only by `tools/cron.php`. The host runs no cron, so no member was ever charged.
- **Fix:** `NgvLedger::accrueIfDue()` runs on Studio reads and portal page loads when the cron heartbeat is not healthy. It claims a slot in meta (`ngv_accrue_web_next`), charges for at most 4 seconds, then waits 6 hours (one minute if it ran out of time). It does nothing when fees are switched off, when the cron is healthy, or under the test runner. Members' own dashboards still never call `accrue*`.
- **Owner action:** fees stay off until staff switch them on in the Studio (NGV ledger settings).
- **Tests:** `ngvledger` (124). Mutations caught: the cron check, the switched-off check, the throttle.

## P97 — Circle of Influence requests are shown

- **Problem:** requests to join a circle, and mentor requests, were stored but the portal's Circle of Influence view never listed them.
- **Fix:** `Circles::waiting()`; a "Requests" card at the top of the view with Accept request / Decline request, a link to mentor requests, and the member's own pending asks; a "Needs you" item on Today.
- **Open:** circle writes in `coi/api.php` check the origin but carry no CSRF token. Not changed in this batch.
- **Tests:** `circles` (146).

## P98 — Daily Alignment first after the hero, shareable, no zodiac on screen

- **Fix:** see the 2026-12-20 amendment to ADR 0062. The zodiac is hidden from members but still works under the hood.
- **Owner action:** no affirmation is approved ahead, so the site uses the library fallback each day. Staff should draft and approve upcoming affirmations in the Studio (Engage).
- **Tests:** `alignment` (76). Browser: phone and desktop order, share menu, "I affirm" saves.

## P99 — Member visits and activity are tracked

- **Fix:** `MemberVisits` (ADR 0091, migration 0053). The first visit of a day is an engagement signal, so members who stay signed in are no longer read as absent. Staff see last seen, days and pages in 30 days and sections used most in the member drawer.
- **Tests:** `membervisits` (24). Mutations caught: the section filter, per-request dedupe, the daily signal, the double-count skip, the keep window, the portal hook.

## P100 — "For you today"

- **Fix:** `MemberMessage` (ADR 0092): one line in the Today hero, chosen by engagement level from the member's own goals, goal steps, tasks and visits. `EngagePersonal` can name the next goal step in the member's own messages.
- **Tests:** `membermessage` (27). Mutations caught: the My growth check, done steps left out, a shaming word, done tasks left out, the win-back exclusion, today-first order. Browser: the line shows on phone and desktop, and its link opens My growth.
- **Not run:** HawkScan (no `HAWK_API_KEY`).

## P101 — Zodiac signs are kept, and 0052 is reissued

- **Problem:** P98 removed the zodiac from `Alignment`, and migration 0052 deleted members' saved signs. The owner wanted it only hidden from member screens, still working underneath.
- **Fix:**
  - `Alignment` keeps the sign, its validation and its line again. `portal/alignment.php` takes it. No member screen shows or asks for it.
  - 0052 now deletes nothing.
  - `Migrations::REISSUED` names 0052's first checksum. A server that ran the first body takes the new checksum (audited `migration_reissued`) instead of stopping the ladder. Any other edit is still refused.
- **Note:** a server that already ran the first 0052 lost the signs saved before it. They can only come back from a backup.
- **Tests:** `alignment`. Mutations caught: reissue for any checksum, reissue switched off, 0052 deleting again, sign validation, the line.
- **Not run:** HawkScan (no `HAWK_API_KEY`).

## P102 — The site works out the zodiac from the birthday, and keeps it secret

- **Owner:** "Zodiac figured out by the site itself … no one should know. The essence of the zodiac is to tailor messages and affirmations."
- **Fix:** `Alignment::signFor/signOf/traitOf/nudge`. The sign is never returned to a member, shown to staff or sent to the AI. The trait tailors the Today nudge and the member's own messages. The portal API no longer takes a sign. See ADR 0062.
- **Tests:** `alignment` (87). Mutations caught: a date edge, birthday before a saved sign, a nudge naming the sign, the sign sent to the AI, the sign in the settings payload.

## P103 — Birthday gifts into the wallet, wishes, card and badge

- **Owner:** members receive gifts on their birthday. The site prompts people smartly to give from ₦200, and the money goes to the member's wallet and can be withdrawn. Also a card, wishes and a badge. No zodiac on any of it.
- **Fix:** `BirthdayGifts`, migration 0054, ADR 0093.
  - Today: the badge; the member's own card, wishes and gifts; a prompt for people near someone celebrating.
  - Wallet: gift money and withdrawals.
  - Studio: Members → Gift payouts.
  - `PaymentWebhook`: a new `birthday_gift` kind.
- **Guards:** shared birthdays only; near people only; one wish each; ₦200–₦50,000; no money to under-18s; counted once and only when confirmed in full; withdrawals up to the balance and one at a time; two staff people; nobody decides their own; audited.
- **Tests:** `birthdaygifts` (64). Mutations caught: sharing, nearness, minors, the minimum, a short payment, already paid, the balance, one at a time, own approval, two people, paid money held, the audit, the webhook. Not caught by a test: the self check in `mayCelebrate`, which `nearness()` already covers, and the pending-only update, a race guard behind the "already paid" check.
- **Browser:** checked on desktop and phone. The wish is sent. The gift shows "Online payment is not set up" here, because there are no keys. The own card, wishes and gift total show, the card PNG is served, and the withdrawal request is accepted.
- **Not run:** HawkScan (no `HAWK_API_KEY`).
- **Found, not fixed:** between 23:00 and 00:00 UTC (midnight to 1am in Lagos), `calendarscreen` (today's cell) and `enforcement` P3/P7 (a gate suspension's dates) fail on a clean checkout. Some code reads today in UTC and some in Lagos time. It is the same at `ba186d54`, so it was not caused by this batch.
- **Card redesign (follow-up):** the owner found the first card plain. It now uses the site's own fonts (Cormorant Garamond and Source Sans 3 from `assets/site/fonts/`), the Afrovanguard seal, a dark ground with a soft warm glow, a thin gold frame and confetti that stays clear of the words. It is drawn at twice the size and scaled down so the shapes are smooth. The confetti is the same for a given name and year. It still shows no age and no sign. `birthdaygifts`, `docs` and `drift` pass.
- **Card photo (follow-up):** the owner asked for the member's face on the card. The card now shows their own member card photo in a gold ring, with the seal pinned to it; without a photo it keeps the seal-only design, and the Today card suggests adding one. The photo is read only from `uploads/cards/` or Cloudinary over https (`BirthdayGifts::photoSource`), with no redirects, an 8-second limit and a 12 MB cap. `birthdaygifts` (86) proves the refusals: traversal, other folders and types, plain http, look-alike hosts, a Cloudinary address buried in another URL. Mutations caught: the file-name pattern, the host, the scheme, the anchor, `..` in a remote path, the page's wiring. Not caught: the extra `..` check on local names, which the pattern already rules out.
- **Birthday message with context (follow-up):** `lib/BirthdayMessage.php`, `EngageAi::birthday`, migration 0055 (`birthday_messages`), ADR 0093 addendum. The card line and the Today message come from the member's own year; the people celebrating them get suggested wishes from what they share. Tests: `birthdaymessage` (50). Mutations caught: goal and step titles leaking to the AI, the invented-number check, the sign check, the shaming words, a quiet year's numbers (rules and AI), the yearly keep, wishes to oneself, other people's tasks counted, the card length. Browser: Today and the card checked on desktop and phone; found and fixed a doubled "your your" and a greeting repeated under the heading.
- **Birthday section tidied (follow-up):** the owner found the birthday section "disorganized and confusing" and the face missing. Today now shows the card itself (with the face) beside the message, one line of wishes and gifts, and one button; wishes fold away. For someone else's birthday there is one wish box, filled with the best suggested wish, a "Suggest another" link, and the gift folded behind "Add a gift to their wallet". The older birthday pop-up (`celebrations.js`) now carries the same message and photo, and "See your birthday card" takes the member to the card instead of only closing. The photo falls back to the member's team profile photo when they have no card photo (`BirthdayGifts::photoUrl`), from this site's own folders or Cloudinary only. The face was never removed: the demo account had no photo. Tests: `birthdaygifts`, `birthdaymessage`, `celebrations`, `home`, `portal`, `docs` (869).
- **One birthday greeting (follow-up):** on the owner's word ("cut it to the pop-up and section"), Today no longer greets a member's birthday in the hero or the milestone banner. The pop-up and the birthday section do; the "Birthday today" badge stays. `home` pins it. Browser: desktop and phone show "Hello" in the hero, no banner.

## Follow-up: card photo test seams no longer live in `$GLOBALS`

The host's virus scanner rejected the site zip with `php.generic.globals.507`. That signature matches code that calls a function stored in `$GLOBALS`, a common web-shell shape. `lib/CardPhoto.php` did exactly that for its test seams (`$GLOBALS['__card_photo_mock']`, `$GLOBALS['__card_photo_fetch']`). The seams are now typed class statics, `CardPhoto::$measureWith` and `CardPhoto::$fetchWith`, as `EngageAi::$complete` already is. Behaviour is unchanged; `tests/cardphoto.test.php` sets the statics instead. Rule: never call a callable held in `$GLOBALS`.

## Follow-up: portal navigation and the Circle of Influence

The owner reported: "The portal has UX issues, navigation and layout is complex. Navigation in COI is confusing." The details are in ADR 0094.

**COI before this change:**
- The menu said "Circle of Influence"; the page it opened said "Mentorship".
- "Cycles of Influence" was a second entry right beside it.
- The work of COI was on /coi/ and /coi/mentor/, which had no way back to the portal.
- "Answer mentor requests" sent a member with no mentor profile to a page that only offered "Become a mentor". They could not answer the person waiting on them.

**The fix:**
- One Circle of Influence page: first steps, requests, your circle and the ones you lead, your sessions, your cycles, then "More in COI".
- Mentor requests are answered there. `Circles::waiting()` now lists each request, and the page uses the same `respond` call as the mentor portal. Only the mentor who was asked can answer.
- Cycles is drawn inside the page. In `PortalNav`, `'in' => 'mentorship'` keeps it out of the sidebar, the More sheet and the shortcuts. `#cycles` still lands on the section.
- /coi/ and /coi/mentor/ have "Back to my portal".
- `/coi/` "Become a mentor" now has the `#become` anchor that its links pointed at.

**Today:**
- The row of quick links that repeated the menu is gone.
- The ten "My Afrovanguard" tiles moved below the record, so "Act now" comes straight after the greeting, the alignment and the task bar.
- The sidebar footer no longer squeezes three links and two icons into one row.

**Tests:** `tests/coiportal.test.php` (19). It proves the refusals (another member, or the person who asked, cannot answer a mentor request) and the nav shape. Each guard was broken once and a test caught it: the list, the total, the respond owner check, the nav filter, the shortcut filter, the alias and the back link. `circles`, `portalnav` and `home` pins were updated. 1275 assertions pass across the 17 related files.

## 2026-12-21 — The COI hub moved into the portal (ADR 0095)

- **Moved:**
  - /coi/'s body is now `coi/_hub.php`, drawn as tabs inside the portal's Circle of Influence view;
  - its styles and script are now `coi/coi.css` and `coi/coi.js`;
  - /coi/ sends a signed-in member to `/portal/?v=coi` with a 302, and a visitor still gets the guide.
- **Guards:**
  - every document listener in `coi/coi.js` returns unless the event came from inside `[data-coi-hub]`;
  - the hub renders in a closure, so it cannot overwrite the shell's variables;
  - the Leading tab is only for a Lead or an approved mentor.
- **No new staff action, endpoint or schema.** `coi/api.php` is unchanged, with its CSRF, same-origin and owner checks intact.
- **Fixed on the way:**
  - visit tracking posted anchors (`journey`) as sections and got 422; it now records the view;
  - the circle line no longer shows "Lead: · Level" when those are empty.
- **Tests:** `coiportal` has 34 assertions. Six guards were broken and caught. 1128 assertions pass across 17 related files.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-22 — Portal menu cleanup and the year-end letter (ADR 0096, 0097)

- **Menu (0096):**
  - one Money group;
  - a Settings view, with its cards moved unchanged from Membership and notification links repointed;
  - Team Chat inside Community;
  - the palette now also searches the site;
  - phone overlaps fixed;
  - the tab reads "Quest".
- **Year-end letter (0097):**
  - `lib/YearLetter.php` counts only the member's own year: tasks, meetings on time, Quest points gained, circle sessions led.
  - `portal/yearletter.php` marks it read. It is the member's own (session id), CSRF-checked, same-origin and rate-limited, and works in season only.
  - It gives no money. A gift of money or a dues credit would need Approvals.
- **No new staff action or schema.**
- **Tests:**
  - `yearletter` has 25 assertions;
  - `portalux` has 18;
  - `portalnav`, `questappeals` and `sitesearch` pins were updated;
  - eight letter guards were broken once each, and every break was caught (the season guard on "mark read" by a type error);
  - 434 assertions pass across the 7 closest files.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-22 — Year-end letter, smarter; Afrovanguard Wrapped; WhatsApp templates (ADR 0097)

- **Letter:**
  - more facts from the member's own year;
  - their busiest month;
  - a word for the year;
  - what all members did together;
  - one next step.
  A member with nothing counted gets a welcome that does not say what they missed.
- **Wrapped:** `portal/wrapped-card.php` gives the signed-in member their own card only, in season only, with `Cache-Control: private`. It takes no id from the request. It never shows goal words or the next step.
- **WhatsApp:**
  - `{year}` placeholder;
  - three Studio templates that only fill the broadcast form. The existing second-person approval is unchanged.
  No new staff action, endpoint that writes, or schema.
- **Tests:**
  - `yearletter` has 44 assertions;
  - six new guards were broken once each, and every break was caught (goal leak, card season, `{year}`, word scoring, together, share target);
  - 766 assertions pass across 10 related files.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-22 — Letter opening, {portal}, Studio templates (ADR 0097 revision 2)

- **Opening:**
  - played by script only; the stylesheet never hides the letter;
  - tap or key to skip, a 4.5 s safety stop, none under reduced motion;
  - a failure lands on the finished letter.
- **{portal}:**
  - built from SITE_URL;
  - the link field accepts only `{portal}`, `/…` or `https://…`;
  - the save check now knows `{year}` (it was refused before) and refuses unknown placeholders and unfilled `[brackets]`.
- **Templates (`engage_templates`, migration 0056):**
  - `engage_tpl_save` and `engage_tpl_retire` are editor capabilities, POST only, behind the shared CSRF check, and logged with `AdminAudit::log`;
  - names go into the picker as text;
  - there is no own-record refusal, because templates belong to no member;
  - no Approvals, because a template never sends: broadcasts made from one still need a second person.
- **Tests:**
  - `yearletter` has 55 assertions and `engagetemplates` 18;
  - 16 guards were broken once each and all were caught (a duplicate seed is refused by the unique key);
  - 1,107 assertions pass across the related files.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-22 — Letter opening and year card rebuilt (ADR 0097 revision 3)

- No new endpoint, capability or schema.
- **Opening:**
  - script only; the stylesheet never hides the letter;
  - a failure lands on the letter;
  - it ends by 1.65 s, with a 2.5 s safety stop;
  - none under reduced motion.
- **Card:** still the member's own, in season only, `Cache-Control: private`, and never a goal's words.
- **Tests:**
  - `yearletter` has 57 assertions;
  - 5 guards were broken once each and all were caught (safety stop, length, failure path, CSS hiding, word fit);
  - 797 assertions pass across the related files.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-22: WhatsApp templates in Meta's format

- **Why:** Meta rejected a template because it carried the Studio's `{first}` and `[fill-in]` placeholders. Meta accepts only `{{1}}`, `{{2}}` … in order.
- **Converter:** `EngageTemplates::forMeta()` turns each template into Meta's format, with a sample value for each parameter.
- **Checker:** `EngageTemplates::metaProblems()` refuses anything Meta refuses:
  - a stray bracket;
  - parameters out of order;
  - a missing sample;
  - a body that starts or ends on a parameter;
  - two parameters side by side;
  - too many parameters for the length;
  - a body over 1,024 characters.
- **Generator:** `tools/build-meta-templates.php` writes `docs/templates/whatsapp-meta-templates.md` and refuses to write while any template fails the checker. It caught 3 event messages, which were reworded.
- **Studio template:** `av_member_update` now has words between `{{1}}` and `{{2}}`.
- **Tests:** each rule was broken once and every break was caught.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-22: Letter opening follows the order of opening a real letter (ADR 0097 revision 4)

- **What changed:**
  - The envelope is back.
  - The real letter slides out of it, with no stand-in.
  - The steps sit on one named timeline, which a test keeps in order and within 2.6 s.
  - A tap during the opening only skips it; it never closes the letter.
- **Unchanged:**
  - the stylesheet never hides the letter;
  - a failure lands on the letter;
  - the safety stop (3.4 s);
  - no motion under reduced motion.
- **Tests:**
  - `yearletter`: 60 assertions;
  - related files: 808;
  - 7 guards broken and all caught (order, length, safety stop, envelope left on, envelope shown without script, failure path, a tap closing the letter);
  - the browser checks pass (full, skip, reduced motion, desktop, reopen).
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-22: Send all WhatsApp templates to Meta in one press

- **What:** Studio → Channels → *WhatsApp templates at Meta*. One button sends every template to Meta through Kapso: the Studio's sending template and the 19 per-message ones. Another records Meta's decision on each. One row per template shows *Not sent yet*, *Waiting for Meta*, *Approved*, or *Refused* with Meta's reason.
- **Rules:**
  - admins only (`$managementOnly`);
  - shared CSRF check;
  - sending and checking are POST only;
  - every press goes into `AdminAudit::log` (`meta.submit_all`, `meta.status`).
  - Approvals are not needed: nothing moves money, and a template can be deleted at Meta.
- **Safety:**
  - it refuses to send anything Meta would refuse;
  - it never sends a template twice while one is waiting or approved, unless its wording has changed;
  - a failure on one template does not stop the rest;
  - it records only the templates Meta returns and never guesses a status.
- **Schema:** migration `0057_engage_meta_templates` (`engage_meta_templates`).
- **Seeding:** built-in templates nobody has edited now follow the current wording. Staff edits are kept.
- **Tests:** `engagetemplates` has 39 assertions, and 8 guards were broken once each and all caught.
- **Not checked:** the panel was not opened in a browser (no staff login here).
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-22: COI welcome, the circle's principle, and the circle board

- **What:**
  - The "10 reasons" now live in `lib/CoiCharter.php`, restructured into Grow, Belong and Multiply.
  - Each reason names how the circle makes it real and links to that feature.
  - A three-page welcome opens by itself for anyone who has joined or asked to join a circle and has not committed.
  - Committing is a new first step (`charter`).
  - A private circle board (support, opportunity, lesson) makes the three reasons that lacked a feature possible between sessions.
  - `/coi/start/` shows the same content.
  - The acceptance and placement emails point to the welcome.
- **Rules:**
  - The board is for the circle's active members and its Lead only, checked on every call.
  - Nobody answers their own post.
  - Only the author or the Lead takes a post down.
  - Staff have no screen for it.
  - Every write is same-origin, CSRF-checked and rate-limited, and acts as the session's user only.
- **Schema:** migration `0058_coi_charter_and_board` (`coi_charter_accepts`, `circle_posts`, `circle_post_answers`).
- **Tests:**
  - `coicharter`: 41 assertions, including that every reason's link exists;
  - `coistart`, `coiflow` and `coinudge` were updated for six steps;
  - related files: 731;
  - 21 guards were broken once each and all caught.
- **Browser:**
  - phone and desktop: the welcome opens by itself, and committing saves and stops it opening;
  - the board posts and answers;
  - no errors.
- **HawkScan:** not run (HAWK_API_KEY unset).
- **Found and fixed on the way (the full suite had 12 failures from earlier batches):**
  - **The Studio page stopped partway.** Since the templates batch it called `EngageTemplates::all()` itself, but the page loads without `lib/bootstrap.php`. It also put the templates in a page served before sign-in. Templates now come after sign-in through `engage_tpl_list`, which has the same capability as saving.
  - **Retiring and updating a template** used the browser's `confirm()`. They now use the kit's dialog.
  - **The Meta table** is now the kit's table, with a label.
  - **`tools/build-meta-templates.php`** now refuses web requests.
  - **Stale tests:**
    - the bio, privacy, reminders and profile tests now look in `portal/views/settings.php`, where the menu cleanup moved those cards;
    - the stylesheet checks no longer pin neighbours, only "listed, and shell.css last".
  - **Not checked:** the Studio panel was not opened in a browser (no staff login).

## 2026-12-22: "Member since" uses the recorded join date

- **What was wrong:** the public profile's *Member since* took the earliest of the account date and team or project records, and ignored the join date staff record on the member desk (`member_profiles.joined_on`). So a member since 2017 whose account was made this year showed 2026.
  - The year-end letter had the same mistake. It said "you joined in March" from the account date, and counted this year's joiners by account date.
- **Now:** `MemberRoster::joinedOn()` is the one source. It holds the recorded date, if it is a real date.
  - The profile uses it first, and falls back to the earliest evidence.
  - The letter, and its count of members who joined this year, use it before the account date.
  - Evaluation, anniversaries and personal messages already used it.
- **Tests:**
  - `personrecord` and `yearletter`: the recorded date wins, an impossible date is ignored, and a long-standing member is not "new this year";
  - 3 guards were broken and all caught;
  - related files: 906.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-22: One join date everywhere, including the year in the printed ID

- **What:** `MemberRoster::joined()` gives one answer: the recorded date, else the year in the printed ID ("E-AVM-17-0001" means 2017, as the ID card reads it), else the account.
  - It is used by the profile, the year-end letter and its count of joiners, onboarding messages, engagement levels, list filters, personal messages and member evaluation.
  - Where only the year is known, no month is shown or said.
- **Not changed:** dues. An earlier date would create arrears (ADR 0099).
- **Tests:**
  - `joindate`: 16 assertions;
  - related files: 1,296;
  - 8 guards were broken once each and all caught.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-22: Shorter portal pages (audit part C, ADR 0100)

- **Today:**
  - one heading for what needs doing;
  - one "Your progress" card (no counts of 0, the record inside it, the growth signature folded);
  - "member since" from the join date;
  - the My Afrovanguard tiles folded.
  - Phone: about 5 screens down to 3.9. Laptop: 3 down to 2.6.
- **Membership:** four tabs (`portal/view-tabs.js`), and old links open the right tab. Each tab is about 1 screen; the whole page was 7–9.
- **Projects:** search, a filter, a count, and 20 at a time with "Show more".
- **Found and fixed in the browser:** on a phone, the record's numbers were white on a white card inside the dark progress card.
- **Tests:**
  - `portalpages`: 21 assertions;
  - 4 guards were broken and all caught;
  - 2 older checks were pointed at the folded tiles.
  - Browser, phone and laptop: tabs, anchors, search, filter, "Show more" and the no-match message work, with no script errors.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-22: The portal menu and top bar on a laptop

- **Menu:**
  - The "You" group (My growth, Membership) was last in the menu. On a laptop it sat below the fold, under the pinned footer, so on Membership no highlighted item could be seen. It now comes right after Home.
  - Settings was listed twice. It is now only in the pinned footer.
  - The highlighted item is always scrolled into sight inside the menu.
- **Top bar:** the site search script added a second search icon to the portal, which already has "Search or jump". The two split the bar's space, leaving the notification and photo buttons floating mid-bar. The script now adds nothing to a page with its own search.
- **Tests:** `portalnav` has 4 new checks; 328 assertions pass across the related files. The browser check passes at 1000px: Membership and Diary stay in sight.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-22: COI as actions; a Lead's circle counts as theirs (ADR 0101)

- **"What to do now"** on the Overview lists real actions from the person's state, each linked to its form:
  - answer requests, mark who came, record commitments, schedule a session;
  - check in on a partner, come to or join the session, keep a commitment;
  - for a Lead below the top, a circle above.
- **`Circles::standing`:**
  - A Lead in no other circle sees "Your circle: …" with Manage and Post buttons, and gets Lead first steps.
  - Find a circle no longer says they are on a waiting list they are not on.
  - The top of the ladder is told why they lead, is never sent to find a circle above, and is never on the waiting list.
- **Partners:** a circle of two or more members is paired whenever anyone looks.
- **Tests:**
  - `coiactions`: 23 assertions;
  - 8 guards were broken and all caught;
  - the full suite passes, 17,743 assertions.
  - Browser, laptop and phone, as a Lead only: each button opens the Leading tab at the scheduling form, with no errors.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-22: Chioma knows the portal; the top level leads at any level below (ADR 0102)

- **Chioma:**
  - **Finding pages:** she finds portal pages. "Where do I pay my dues", tasks, the wallet, Find a circle, the card and settings each land on their page, and she can read a /portal/#… link.
  - **The member's record:** her "my record" tool now has dues, their circle and their to-do list.
  - **In the portal:** she is loaded there, knows which page the member is on, and her button stands above To do.
  - **Without AI:** her fallback answer finds the page and links it.
- **Dues fix:** dues no longer fail on a fresh database; `Membership::obligation` now makes sure the level column exists.
- **Circle of Influence:** the top level is told they can open circles at any level below theirs. A test proves the level rule allows every level below and refuses their own.
- **Tests:**
  - `chiomaportal`: 23 assertions;
  - `coiactions`: now 25;
  - 8 guards were broken and all caught;
  - the full suite passes, 17,770 assertions;
  - browser: asking "Where do I pay my dues?" in the portal gives a link that opens Membership.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-22: "Lives transformed" → "Lives reached"

- **What changed:** the owner's wording. Every "lives transformed" now reads "lives reached":
  - the home page (stat, ticker, social card);
  - About (stat and the history paragraph);
  - Expressions, Donate and the Diary.
- **Tests:** `sitepages` and `siteaudit` pass.
- **Studio:** a version of the ticker text saved in the Studio would still show the old words until it is edited there.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-22: The zip was refused again (php.generic.globals.507)

- **What the signature is:** it comes from Linux Malware Detect, and it is the literal text of a shell_exec call that runs rm with the -rf flags.
  - Downloaded from rfxn's signature pack and decoded; this is a fact, not a guess.
  - The only match was the cleanup line in `tests/deploy.test.php`. That folder is now removed in PHP.
- **Checked before sending:** every tracked file was scanned against the whole signature pack:
  - 2,296 pattern signatures and about 88,000 MD5/SHA-256 fingerprints;
  - nothing matches now;
  - the old file does match, so the scan does catch it.
- **For next time:** before sending a zip, no PHP should run rm -rf through shell_exec or call a function held in `$GLOBALS`.
- **Tests:** `deploy` passes.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-23: "Member since 2026" beside "Volunteer of the Month, November 2017" (ADR 0103)

- **IDs:** the join date now reads every ID a member holds. A gate card in another format no longer hides the printed member ID that carries the year.
- **The profile floor:** a profile's "Member since" is never later than its earliest dated fact (Volunteer of the Month, projects, teams, certificates, work). A date staff recorded still stands.
- **Tests:**
  - `joindate`: 19 assertions;
  - 3 guards were broken and all caught;
  - the full suite passes, 17,775 assertions.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-23: WhatsApp templates did not send

- **What I could reproduce:** on a test copy, the Studio's "Send all templates" works end to end. With Kapso not set up it says why, next to each template, with no script error.
- **The script error:** the owner's error came from a script named `wka0x6pt.js`. No such file is in the site. The name looks like Meta's own WhatsApp Manager scripts or a browser extension, not this site.
- **Fixed against Kapso's documentation:**
  - "Check Meta's decisions" asked for 250 templates a page; Kapso allows at most 100. It now asks for 100 and follows the pages, and shows Kapso's reason when it refuses.
  - Send all, Check, the single-template submit and "Send a test message" answered 502 when Meta or Kapso said no. A host can swap a 502 for its own error page, which loses the reasons. They now answer 200, with the reasons in the reply.
- **Tests:**
  - `engagetemplates`: 45 assertions;
  - 3 guards were broken and all caught;
  - the full suite passes.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-23: Templates not reaching Kapso

- **What I found:** "Send all templates" sent all 20 in one request. A host stops a request at about 30 seconds, and Kapso can take seconds a template.
- **What changed:** each request now sends what fits in about 12 seconds, always at least one. The Studio asks again for the rest, skipping the ones already tried, and the button shows the progress. See ADR 0104.
- **Checked:**
  - in the browser, against a fake Kapso at 1.5 s a template: 3 requests, and all 20 arrived once;
  - `engagetemplates`: 48 assertions;
  - 3 more guards were broken and all caught;
  - the full suite passes.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-23: A stale Volunteer of the Month

- **What was wrong:** the site still showed the November 2017 pick as Volunteer of the Month.
- **What changed:** `av_votm()` now returns this month's or last month's pick, else nobody. See ADR 0105.
- **Checked:**
  - `peopledirectory` and `joindate` pass;
  - widening the window back to "any age" is caught by a test;
  - the full suite passes.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-23: The only admin is held for nobody

- **What was wrong:** level changes, and anything an Admin did, waited for a second admin even when there was none.
- **What changed:**
  - `AdminRoles::otherApprovers` and `aloneId` are the single rule.
  - `Approvals::needsFor` and `intercept` use it, as do the NGV money holds.
  - Every action done alone is logged as `approval.alone`.
  - See ADR 0106.
- **Tests:**
  - `onlyadmin` (13 assertions);
  - 9 guards were broken and all caught;
  - `enforcement5` and `accountsecurity` now add the second admin they assume;
  - the full suite passes.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-23: Project tabs, and a reading bar only on long reads

- **Project tabs:**
  - The tabs (Overview, Events, Timeline, More projects) stuck at top:0, over the sticky site header. The header showed through their see-through white.
  - They now stick below it: `avh.js` sets `--avh-head-h`. Their background is solid, and the facts card and the tab targets are offset to match.
- **The reading bar:**
  - It was on every page that uses the shared header.
  - Pages now ask for it with `render_head(['read_progress' => true])`. Only the diary entries, shared entries, notebooks, constitution, privacy policy, terms, accessibility statement and blueprint do. Academy lessons keep their own bar.
- **Checked:**
  - in the browser at laptop and phone size; the tabs land their sections below both bars;
  - `readprogress`: 8 assertions;
  - 3 guards were broken and all caught;
  - the full suite passes.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-23 — Joining essentials (ADR 0107)

- **What changed:** the joining step opens with "Your details".
  - Every account gives first and last name, gender (Male or Female), full date of birth, phone (WhatsApp) and an emergency contact (name, relation, phone).
  - Members who finished the older profile see only this part, once, at their next sign-in.
- **Where:**
  - `MemberSetup::checkEssentials`, `saveEssentials` and `state()['essentials_missing']`;
  - `MemberOnboarding::PARTS` now has 5 parts;
  - the endpoint takes an `essentials_only` save only when the older profile is done;
  - migration 0059.
- **Guards:**
  - each field is refused when missing or wrong;
  - gender has no third answer;
  - the age must be 5 to 110;
  - a recorded birthday cannot be moved by the member;
  - the emergency number cannot be the member's own;
  - the audit row has field names only.
- **Checked:**
  - both screens in the browser (phone and laptop);
  - `membersetup` and `memberpicks`;
  - 10 guards were broken, all caught (2 only after a test fix);
  - the full suite passes.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-23 — The alignment calendar, and held wishes (ADR 0108)

- **The alignment calendar:**
  - **The problem:** a future day with nothing scheduled and an empty reserve showed "Nothing approved" and no button. `Engage::edition($day, false)` previews the library line with id 0. Days with a reserve all showed its first line.
  - **The fix:**
    - The calendar now follows the reserve in turn and shows the library line a day will get.
    - "Schedule this line" (`Alignment::scheduleLibrary`, `engage_align_schedule`) fixes it ahead of time, so focus versions can be written.
    - Only a library day can be scheduled, within the next month. It is POST-only, CSRF-checked and audited.
- **Held wishes:**
  - A birthday wish from the portal is held (`birthday_wishes.status`) until somebody passes it on in Members > Birthday wishes (`bday_wishes`, `bday_wish_decide`, management-only).
  - Nobody decides a wish they sent or received.
  - It is audited, and a declined wish never shows and rings no bell.
- **Checked:**
  - both screens in the Studio browser;
  - `alignment`: 97 assertions; `birthdaygifts`: 105;
  - 11 guards were broken, and 10 caught; the 11th, "past day", is also refused by the calendar range;
  - the full suite.
- **HawkScan:** not run (HAWK_API_KEY unset).


## 2026-12-23: Birthday WhatsApp, focus versions, AI drafting, tailoring, AI-checked wishes (ADR 0109)

- **Birthday WhatsApp:** `Engage::tick` sends one greeting on the day from 08:00 member time. It ignores the member's channels and the weekly cap, but respects a pause. Tested with a fake Kapso transport.
- **Focus versions:** `lib/alignment_versions.php` (56) is used when no approved version exists. Tests check every slot, banned and blaming words, and length.
- **AI drafting:** done in time-limited rounds on the bulk route; the Studio loops and shows the provider's reason.
- **Tailoring:** a blank `AV_ENGAGE_AI` means personalise; WhatsApp gets the fuller copy (`wa`).
- **Wishes:**
  - The AI checks each one: kind ones are passed on at once, unkind ones declined with a reason; links and numbers are declined by rule.
  - While the AI is down a wish waits, and the cron retries it.
  - Office decisions are allowed only while a wish waits. ADR 0108 is superseded. Migration 0061 adds `reason`.
- **Checked:**
  - `engage`, `engagelevels`, `alignment`, `birthdaygifts`, `birthdaymessage`;
  - 15 guards were broken: 14 were caught, and the 15th, "birthday once", is also refused by `deliver`'s dedupe;
  - the full suite.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-23: Settings in one place (ADR 0110)

- **One reading order:** member-message AI, the Drive folder and the NGV escalation days are read through `Config::get` (the Studio, then `config.php`, then the environment).
- **Defaults:**
  - `AvSettings` entries may declare `default`, and every dropdown with no blank option does.
  - The Studio shows "Not set: X (the default)" instead of the first option. This fixes "AI for member messages" reading off while it was on.
- **New in Setup:** 20 runtime settings: Resend, the partnership email, read aloud, the meeting recorder, IndexNow and visit counting. `int` settings have limits.
- **Kept out of the Studio:** infrastructure settings (database, keys, tokens, paths, Paystack).
- **Setup page:** a search, a section index with counts, and links to the 11 settings screens elsewhere. Groq and the bulk route have Test buttons.
- **Checked:**
  - `settings`: 151 assertions;
  - 7 guards were broken, and all were caught;
  - the Setup screen in the browser: search, index, the "Not set" dropdown and a link to Sign-in;
  - the full suite.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-23: Member management audit (ADR 0111)

- **Second person, no side doors:** staff targets count (level, free dues; and a Super Admin's suspension or email change of staff); the CSV import keeps its two-person flag for every row and never moves a level; lifting a suspension and ending one member's dues wait.
- **Reasons:** the drawer asks for one (10 characters or more) through `StaffUi.reason()`; the API passes it on to the committee case and the approval request.
- **Your own record:** notes, join date, work roles and your own card are another admin's to change.
- **Named person:** `member_*` (not the seed), card reissue/title/photo, centres, roles and volunteers refuse the admin token.
- **Records kept:** a deleted note's words and a deleted role's holders go to the sealed audit log; role rename and delete run in one transaction.
- **Price:** `ac_pricing_save`/`reset` are Super-Admin-only, like `academy_membership_save`.
- **Dashboard:** dormant excludes accounts under 60 days old; joined counts and the joined sort use the join date; an empty level is the base level.
- **Studio:** the Members desk's shared lists load after sign-in, not before (no more 401s on the sign-in page).
- **Checked:**
  - `accountsecurity`, `memberdesk`, `academypricing`, `approvals`;
  - 15 guards were broken, and all were caught;
  - the reason dialog in the browser: short reasons refused, Go back sends nothing;
  - the full suite.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-23: Settings say what needs attention (ADR 0112)

- **Attention list:** `AvSettings::NEEDS` (about 30 rules) and `health()`: unreadable keys, the AI on with no provider, a choice missing its key, a failed last test. It leads Setup, and each line links to the field or the test.
- **Tests remembered:** `av_settings_checks` (migration 0062) keeps each test's last result, by whom and when. The buttons show it, and running a test refreshes the list.
- **Input kept:** a refused field keeps its value and shows its reason inline. Save counts the waiting changes, leaving with any asks first, and the message uses the setting's label.
- **Named:** values are saved under `av_admin_actor()`, not "admin". Fields show who changed them and when, and the log says "setup values", not "AI setup values".
- **Rules:** a search box and an "only changed from their default" filter.
- **Checked:**
  - `settings`: 172 assertions;
  - 7 guards were broken, and all were caught (one only after a fairer mutation, because a type error masked the first);
  - in the browser: the attention list, jumping to the Groq key, a refused IndexNow key kept beside a saved voice, the change counter, and the Rules search and filter;
  - the full suite.
- **HawkScan:** not run (HAWK_API_KEY unset).

## Birthday emails that arrive, and a held delete that says who approves it (ADR 0113)

- **Why emails went missing:** both birthday jobs marked a person done before the email went. A single failed send meant no email that year.
  - Now `Notify::birthday()` returns whether it was sent, and a failure is retried on later cron runs, three times a day at most.
  - The Team job counts Lagos's day.
- **The letter:** the new `birthday` template with the animated cake (`cake.gif`, and `cake.png` for Outlook). Members get their own birthday message and a portal button.
- **Held deletes:** asking again while a request waits returns the same request (`repeat`), not a second copy with a second round of emails. The message names who can approve it and where: Members → Approvals.
- **Checked:**
  - `birthdays` 45, `emailtemplates` 242 and `accountsecurity` 79 assertions;
  - 9 guards were broken, and all were caught (the Team try cap only after a test was added for it);
  - the rendered email was viewed in a browser;
  - the full suite.
- **HawkScan:** not run (HAWK_API_KEY unset).

## The birthday email on brand, and the COO leads the Executive (ADR 0114)

- **The email:** the birthday card in motion: night, a warm glow, a thin gold frame, the seal with a gold halo, confetti falling slowly, and the name in cream Cormorant. Only the card's colours. The earlier cake, the balloons and the pink page are gone, and so is their frame.
- **Phones:** the name has its own size (44px) instead of the standard heading's 29px.
- **The Executive:** "led by the Chief Operating Officer" in the directory, with the COO listed first. In the organogram, the Chief Officers, Directorates and institutions sit under the COO, and the COO under the President.
- **Not changed:** the constitution's Article X, which still vests executive administration in the President.
- **Checked:**
  - `birthdays`, `emailtemplates`, `peopledirectory`, `organogram`, `teamregister` and `docs`: 932 assertions;
  - 5 guards were broken (an off-brand colour, the year, the old art, the Executive led by the President, the Chief Officers moved), and all were caught;
  - the email was viewed at desktop and phone widths;
  - the full suite.
- **HawkScan:** not run (HAWK_API_KEY unset).


## 2026-12-23: The COO in the constitution; the constitution public; the birthday email in Afrovanguard's voice (ADR 0115)

- **The constitution:** Article X §1, §2 and §4 and Schedule B now say the COO leads the Executive and answers to the President and Chief Servant, who sets direction. The Explanatory Note records it, and the organogram cites the new clauses. It is still a draft for adoption under Article XXVI.
- **Live:** `ConstitutionDoc::PUBLIC = true`: page, PDF, indexing and site search. It is also in the sitemap, and its classification is Public.
- **Layout:**
  - phones and tablets get a slim reading bar under the header that names the Part being read and opens the contents;
  - a jump closes the list first and lands below the bar, on the right Part;
  - the empty gap is gone;
  - the "Not yet in force" notice is removed (the owner's request); the status stays in the line under the title.
- **Birthday email:**
  - the card line sits under the name;
  - the message is "From your Afrovanguard family";
  - a Creed line "for your new year";
  - "See your birthday wishes";
  - the anthem's call as the sign-off;
  - the AI prompt and the rule-based closes are in the movement's voice.
- **Checked:**
  - `constitution`, `sitesearch`, `peopledirectory`, `organogram`, `birthdays`, `birthdaymessage` and `emailtemplates`;
  - 9 guards were broken, and all were caught:
    - the Executive led by the President;
    - the old Schedule B;
    - private again;
    - no sitemap entry;
    - the wrong article;
    - no fold before the jump;
    - a smooth jump;
    - any line of the Creed;
    - no anthem sign-off;
  - the page was viewed at 390, 820 and 1366 wide, and the email at 640 wide;
  - the full suite.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-23: A quiet constitution page; the birthday email as a short plain letter (ADR 0116)

- **Constitution:**
  - the hero is paper, not a grey band;
  - on desktop the contents are plain text by a thin rule, with no card and no arrows;
  - the text is darker and slightly larger;
  - the listen control is a plain row;
  - phones and tablets keep the reading bar.
- **Birthday email:**
  - the card, "Dear {name}", their year, "Have a wonderful day.", one button, and "With love, The Afrovanguard family";
  - no labels, Creed box or slogans; `creedLine` is removed;
  - the AI and the rules use plain words.
- **Checked:** `constitution`, `birthdays`, `birthdaymessage`, `emailtemplates` and `docs`; the page was viewed at 390 and 1366 wide and the email at 640; the full suite.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-23: People who have passed stay on the People page (ADR 0117)

- **Data:** `team.late` and `team.late_on` (migration 0063 and `av_team_ensure`). Migration 0063 adds Elizabeth Soares Obiageli: STS, Volunteer, late.
- **Page:**
  - a "Late" badge on the card and the profile;
  - "In memory" instead of "Get in touch";
  - no contact links, AI questions or testimony form;
  - the past tense, and no made-up "Member since".
- **Never celebrated or contacted:**
  - Team and member birthdays (list, email, calendar, wishes, gift, card);
  - Volunteer of the Month;
  - AI questions and testimonies, refused on the server.
- **Office:** not an organogram holder; the assistants call them "the late …".
- **Studio:**
  - an In memory box (checkbox and date or year), saved through the audited `ProfileAdmin::save` with the own-record refusal;
  - `profile_late` and `profile_late_undo` audit lines;
  - a save that does not mention it leaves it alone.
- **Checked:**
  - `latepeople`: 30 assertions;
  - 10 guards were broken, and all were caught:
    - Team birthday;
    - VotM;
    - member birthday;
    - organogram;
    - testimony;
    - a save wiping the flag;
    - the audit line;
    - the AI brief;
    - the migration's first run;
    - the past tense;
  - her profile and card were viewed in a browser;
  - the full suite.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-23: The Late badge sits beside the role (ADR 0117, follow-up)

- The owner rejected the badge on its own line. Directories mark someone who has passed with a quiet word or date beside the name, and Nigerian usage says "the late …".
- The badge is now inline with the role on the card and the profile, so the card keeps its three lines. The portrait is softened to grey. The About line reads "served Afrovanguard as … in Street-to-Stardom (STS)".
- **Checked:** `latepeople` (30), the full suite, and a browser view of the card and profile. HawkScan was not run (HAWK_API_KEY unset).

## 2026-12-23: A token sign-in on a one-admin team acts alone (ADR 0118)

- **The bug:** a token sign-in ("superadmin (token)") counted the team's only admin as someone else who could approve, so every hold waited on the person asking.
- **The fix:** `AdminRoles::otherApprovers()` treats an actor who names nobody (a token sign-in), on a team of one admin or none, as alone. Only Admins and Super Admins count; editors do not. Two admins still hold.
- **Checked:**
  - `onlyadmin`: 19 assertions;
  - 4 guards were broken, and all were caught:
    - the token rule;
    - a loose team count;
    - a named outsider treated as alone;
    - editors counted as approvers;
  - the full suite.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-24: Every action is seen to happen (ADR 0119)

- **The problem:** the owner said "When things are happening you have no idea". Many of the ~96 scripts that send requests showed nothing while they waited, so people pressed twice. Failures were often silent.
- **The fix:** `assets/site/busy.js`, loaded on every page. It covers `render_head`, 50 pages with their own `<head>`, the Studio and the portal. It adds:
  - a spinner and `aria-busy` on the button pressed, with one press only;
  - the gold bar, after 300 ms;
  - "Still working…" after 8 seconds;
  - plain alerts when the connection or the server fails;
  - offline and back-online notices;
  - form posts are covered too.
- Background requests stay silent. A button its script already disabled keeps its own wording. `data-no-busy` opts out.
- **Checked:**
  - `busy`: 15 assertions, including that every page with its own `<head>` loads the layer or is listed with a reason;
  - `tests/a11y/busy-ci.js`: 24 checks in Chromium, with axe on the note; added to CI;
  - guards broken, all caught:
    - the shared head;
    - three single pages;
    - all requests counted;
    - the double press;
    - the script's own wording;
    - the abort rule;
    - the download release;
    - the CI step;
    - in the browser: the double press and the no-flicker delay;
  - the full suite: 18,088.
- The portal check in `busy-ci.js` was not run here: its session helper writes a test account only in CI. The portal uses `render_head`, so it loads the layer.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-24: Uploads show their progress and their limit (ADR 0120)

- **The problem:** "How about uploads". An upload showed only a spinner. A file over the host's limit failed only after the whole wait, and the endpoint, seeing an empty form, said something unrelated.
- **The fix:**
  - **Progress:** `busy.js` sends an upload a person starts through `XMLHttpRequest`. The note shows the name, %, MB and a filling bar, with Cancel upload, then "Processing…". The page still gets an ordinary Response.
  - **The limit, said first:** `<meta name="av-upload-max">` is on every PHP page. Too big is said when the file is chosen and before a script or a form sends it.
  - **The limit, said after:** `UploadLimit::guard()` in the bootstrap answers a post PHP dropped, or a file it kept out, with a plain 413: JSON for scripts, a page for forms. Raw bodies are untouched.
  - **Load order:** `busy.js` now loads before `csrf-renew.js`, so uploads carry a fresh token.
- **Checked:**
  - `uploadlimit` (35) and `busy` (15);
  - `busy-ci.js`: 39 browser checks, including a real upload at 200 KB/s, cancel, the refusals and axe;
  - real 3 MB and 9 MB posts to `/card/photo.php` and `/process-contact.php` were answered 413 in plain words;
  - guards broken, all caught:
    - the guard;
    - raw bodies;
    - fields present;
    - the larger limit;
    - MAX_FILE_SIZE;
    - several files under one name;
    - the "Go back" link to another site;
    - unescaped output;
    - the meta tag, shared and in admin;
    - in the browser: progress, and a classic form not stopped;
  - the full suite: 18,125.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-24: What a page left unsaid is said (ADR 0121)

- **The problem:** "There's a lot more". The count: 81 swallowed errors, 43 unshown refusals, 106 browser boxes, and "Loading…" left forever when a list failed. In chat, a failed send lost the message.
- **The fix, in `busy.js`:**
  - an unshown `{ok:false, error}` is said, never twice;
  - `alert()` becomes the note;
  - 401 and 429 are explained;
  - the bar runs while the next page loads;
  - leaving mid-save asks first;
  - a stuck "Loading…" becomes "This didn't load." with Reload page;
  - typing and clicking into a box are not actions, so typing pings stay silent.
- **The fix, in `portal/chat-panel.js`:** an unsent message or edit comes back into the box.
- **Checked:**
  - `busy` (26), and `busy-ci.js` with 54 browser checks;
  - a real portal list with its request blocked showed "This didn't load. Reload page";
  - a real chat send cut off brought the message back, with the reason said;
  - a sweep of 7 public pages, 15 portal sections, the Studio and admin found no false alarms, no stray notes and no script errors;
  - guards broken, all caught:
    - the unsent chat message;
    - a stuck mark while loading;
    - any text containing "Loading";
    - hash links;
    - in the browser: saying it twice, the native alert, the leave warning, the text-box rule;
  - the full suite: 18,138.
- The audit of individual screens was started with a helper agent, which stopped at the account's usage limit. The shared rules above cover most of what it was looking for; screens needing their own change are still to do.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-24: Errors reach screen readers, and writing is not lost (ADR 0122)

- **The problem:** "Audit. There's more". The audit covered every write request in the scripts, then counted the other moments where a person is left without an answer:
  - 56 error boxes revealed, and 37 more in page markup, that screen readers never hear;
  - no question before leaving with an unsent reply;
  - writing lost when a classic post fails;
  - forms stopped silently by a field the person cannot see.

  Most screens handle their own saves well (diary comments, mentoring messages, the wallet's bank details, payments).
- **The fix, in `busy.js`:**
  - errors shown only on screen are said to screen readers;
  - leaving with 30 or more unsent characters asks first, and any successful save counts as saved;
  - writing from a failed post is given back (this tab, 30 minutes, into an empty box, only after a 4xx or 5xx answer or the sign-in page);
  - a closed section holding a missing field is opened, and a hidden field is named.

  The error pages, built from `lib/errors.php`, now load the script.
- **Checked:**
  - `busy` (41 checks) and `busy-ci.js` (64 browser checks);
  - a sweep of real public, portal and admin pages found no false announcements, notes or leave questions;
  - a real chat send asked on leaving before it was sent and not after;
  - guards broken, all caught:
    - the screen-reader rule;
    - the leave question;
    - "always give back";
    - "overwrite the box";
    - the error page without the script;
    - no saving on send;
    - not ignoring our own note.

    The closed-section fallback is caught by the source check only: Chromium already hides such fields.
  - the full suite: 18,155 checks.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-24: Campaigns drafted whole, and retired AI models replaced (ADR 0123)

- **The problem:** "The engagements is not active. We need a campaign. AI-draft completely. … The AI is not working."
  - The bulk route's two leading defaults had been shut down: Groq `llama-3.3-70b-versatile` (16 August 2026) and Gemini `gemini-2.0-flash` (1 June 2026). Every member-message draft failed.
  - Broadcasts could only be written one at a time.
- **The fix:**
  - `lib/AiModels.php`: a retired model is never sent. A model the provider calls gone is swapped for its successor on the same call and remembered (`ai_models_gone`, migration 0064). The defaults are now `openai/gpt-oss-120b` and `gemini-3.6-flash`.
  - `lib/EngageCampaigns.php` and `EngageAi::campaign`: a campaign drafted whole, saved as linked broadcasts (migration 0065) all or nothing, and approved or stopped as one by a second person.
  - Admin API `engage_camp_*`: broadcast permissions, CSRF, the AI rate limit, the audit log.
  - Engage → Campaigns on the admin screen.
- **Checked:**
  - `aimodels` (21 checks): a real fake provider served with `php -S`, covering a hand-set retired model, a model gone mid-call, the memory between requests, an outage that is not a retirement, and the bulk route end to end.
  - `engagecampaigns` (33 checks): every refusal before the AI is asked; what the AI is told; house rules; square brackets; two bad drafts; a database failure on message 4 leaving nothing; the writer refused; edit after approval; sending on the day, once; stopping.
  - In Chromium: the screen lists a campaign, and a second person approves every message.
  - Guards broken, all caught:
    - no retry;
    - no retired list;
    - no memory;
    - an outage read as gone;
    - the Groq client not wired;
    - no rollback;
    - the AI's refusal removed;
    - a start day in the past;
    - stopping nothing;
    - both writer checks (the campaign's own and the broadcast's underneath) removed together.
  - The full suite: 18,211 checks.
- **Not checked:** the production AI keys and ledger (not reachable from here).
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-24: Every member claims a holiday gift on their portal (ADR 0124)

- **The problem:** "First campaign is christmas. Everyone claims a gift on their portal for the holidays." The owner chose a card and a badge, plus a physical gift, "so the sign in and profile completion ought to be tracked". Claims are open until 6 January.
- **The fix:**
  - `lib/HolidayGift.php`, with `holiday_gift_claims` (migration 0066).
  - Portal: the gift on Today (`portal/holiday.php`, `holiday.js`, `holiday-card.php`), with a 🎁 badge.
  - Admin: Engage → Holiday gift, showing the tracking and the claims, with Mark packed, Mark received, Cancel gift and the CSV. Management-only, and audited.
  - The campaign AI is told about the gift, and a list rule finds members who have not claimed.
- **Checked:**
  - `holidaygift` (40 checks):
    - the window and moving it;
    - a profile not finished is refused, and so is anyone not signed in;
    - every rule for collection and delivery;
    - one claim each; no change after packing;
    - the steps, and nobody moving their own gift;
    - the tracking (sign-ins only during the window, profile completion, by centre);
    - the CSV, including the formula guard;
    - the list rule and the campaign fact;
    - the card only after claiming; management-only actions.
  - In Chromium:
    - a member is refused a short address, then claims delivery and gets the card and the badge;
    - staff mark it packed, and the member's portal then says it is on its way;
    - the CSV downloads.
  - Guards broken, all caught:
    - the profile check;
    - the opening date;
    - one's own gift;
    - change after packing;
    - the CSV formula guard;
    - a cancel with no reason;
    - the list rule;
    - the visit window;
    - the card for anyone;
    - the actions not management-only.
  - The full suite: 18,255 checks.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-25: The twelve steps, the profile and the wallet (ADR 0125)

- **The problem:** the owner's 2027 framework asks for twelve steps with a progress bar and next best actions, a fuller profile (vision, qualifications, business, a potential self-check), eight goal areas and an "activate your wallet" step. Their instruction: "Fill the gaps. Integrate. Do not go far from what exists."
- **The fix:**
  - `lib/MemberJourney.php` reads the twelve steps from existing records. It shows them on Today inside the one progress card.
  - `MemberDetails` gains the profile parts. `Aspirations` gains four goal areas, while Daily Alignment keeps its eight.
  - `lib/MemberWallet.php` turns the wallet on, with an account and terms.
  - The levels stay O–G and the points stay the Quest's.
- **Checked:**
  - `tests/journey.test.php`, 53 checks:
    - every profile refusal, and kept values on a partial save;
    - the goal areas and the alignment mapping;
    - every wallet refusal, the last four digits only, the audit without the account number, and deletion on turning it off;
    - each step: ticked only by its proving record, not by a near miss.
  - In Chromium:
    - Today shows 3 of 12, then 5 of 12 after the member saved strengths and turned the wallet on;
    - the wallet refuses without agreement in plain words;
    - desktop and phone layouts.
  - Guards broken, all caught:
    - the terms check;
    - the full account in the audit;
    - turning off keeping the account;
    - the wizard wiping the vision;
    - a strength also to develop;
    - listing a business with no name;
    - belonging without a centre;
    - a date counted as a celebration;
    - an unpublished project as legacy;
    - a pending role;
    - an asked-for circle seat;
    - a new goal area breaking alignment.
  - The full suite: 18,311 checks. One directory check failed only because this test left a published org-wide project behind; the test now removes it.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-25: Special days beyond the birthday, shared by choice (ADR 0126)

- **The problem:** the 2027 framework asks members to register their special moments (anniversaries, graduations, certifications, launches, milestones), with a share choice for each and a community benefit. Only birthdays existed, and their share choice could only be changed on the day.
- **The fix:**
  - `lib/MemberOccasions.php` keeps the days.
  - Birthday wishes and gifts carry an `occasion`. Shared days appear on Today for the people near the member.
  - Anniversaries and graduations take gifts into the same wallet.
  - My growth gains My special days, with the birthday share choice.
- **Checked:**
  - `tests/occasions.test.php`, 46 checks:
    - every refusal on saving a day (kind, date, leap day, year, links, length, the limit);
    - nobody else changes or removes a member's day;
    - private days shown to nobody, the member included; shared days only to people near, never the member;
    - one wish per person per day, kept apart from birthday wishes; the AI declines an unkind one; the bell names the day;
    - gifts only on shower days, never from far, never to a minor, settled once into the same wallet;
    - Celebrations ticks only when something is shared.
  - The birthday, payment-webhook, journey, wallet and portal suites still pass.
  - In Chromium:
    - an impossible date is refused in plain words;
    - a shared business anniversary is added;
    - the birthday choice turns off and on;
    - the member's Today says "Happy business anniversary (Ada Foods)… 5 years today".
  - Guards broken, caught:
    - a private day shown;
    - a gift on a wishes-only day;
    - a gift to a minor;
    - someone else changing or removing a day;
    - two wishes each;
    - wishes mixed between days;
    - an impossible leap day;
    - a private day on the member's own Today.
  - Not caught, and covered twice over: dropping the skip of one's own day, because `nearness()` already refuses oneself.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-25: Needs and offers, the business directory, and ideas (ADR 0127)

- **The problem:** the 2027 framework asks for:
  - needs and offers matched to the people who can help ("Love Exchange");
  - a members' business directory;
  - a way to send ideas and feedback.
  
  None existed for members among themselves.
- **The fix:**
  - `lib/MemberExchange.php` and the portal section Exchange: posts are checked by staff, matched by skill and answered one-to-one.
  - Love Exchange's checked needs appear beside them.
  - The business directory comes from the profile's opt-in.
  - `MemberPicks` ideas gain a kind (project or improvement).
- **Checked:**
  - `tests/exchange.test.php`, 65 checks:
    - every refusal on posting (kind, category, skill, lengths, links, emails, phone and account numbers, the limit);
    - nothing seen before staff show it;
    - no deciding one's own, a reason to decline, decided once, audited;
    - matches reach members with the skill, centre first, never the poster, and are marked for them only;
    - answers one each, never to one's own, read only by the poster;
    - only the poster closes a post; old posts close;
    - the directory only lists businesses that are ticked, named and active, by sector and word;
    - improvement ideas.
  - The picks, navigation, portal and journey suites still pass.
  - In Chromium:
    - a phone number in a need is refused in plain words;
    - the need waits to be checked;
    - the Studio lists it, and refuses the shared admin token's "Show" because a named person must decide;
    - a seeded shown need with the member's skill sits first, marked as a match;
    - "I can help" sends;
    - the directory filters by sector and word;
    - desktop and phone layouts.
  - Guards broken, caught:
    - an unchecked post shown;
    - deciding one's own;
    - a decline without a reason;
    - numbers let through;
    - the poster told of their own need;
    - the centre-first order;
    - answering one's own post;
    - closing another's;
    - an unlisted business;
    - an inactive owner's business;
    - the open limit;
    - an unknown idea kind.
  - Not caught, and covered twice over: dropping either the status check or the conditional update, because each alone keeps a post decided once.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-25: Impact confirmed by someone near, value badges, the year report, and next-step reminders (ADR 0128)

- **The problem:** the 2027 framework asks for:
  - an impact portfolio with lives impacted;
  - badges for the seven values;
  - a yearly report;
  - messages toward each member's next step.

  The twelve steps' Legacy step already waited on confirmed impact that nothing recorded.
- **The fix:**
  - `lib/MemberImpact.php`:
    - impact is recorded by the member and confirmed by someone near them;
    - lives are counted once per person;
    - badges are read from mentors' value ratings;
    - the year report is registered with VerifyHub.
  - The "My impact" card on My growth, `portal/impact.php` and `portal/year-report.php`.
  - `Nudges::journeySteps` and `Nudges::awayMonth`.
- **Checked:**
  - `tests/impact.test.php`, 70 checks:
    - every refusal on recording;
    - only the person asked confirms, never the member;
    - a decline needs a reason, an entry is decided once, and each decision is audited and told;
    - only confirmed impact counts, each person once, groups by number, lifetime and twelve months;
    - names are kept only as fingerprints;
    - withdrawing is the member's, while it waits;
    - the waiting limit;
    - the Legacy step;
    - badges at Demonstrated or better, for the mentee only, and the Seven-Star Distinction;
    - the report checks out at VerifyHub, is issued once, and is replaced (the old code withdrawn) when figures change;
    - the next step skips done steps;
    - the daily guard;
    - "we miss you" once, only after 30 days.
  - The journey, growth, portal views, migrations, VerifyHub, year letter, mentor portal, occasions and exchange suites still pass.
  - In Chromium:
    - the card shows confirmed lives;
    - names and a number together are refused in plain words;
    - the member confirms an entry they were asked about;
    - the report opens with its code and figures;
    - desktop and phone.
  - Guards broken, caught:
    - naming oneself;
    - someone not near;
    - an inactive confirmer;
    - confirming one's own;
    - someone not asked;
    - a decline without a reason;
    - names counted twice;
    - names stored plainly;
    - waiting impact counted (entries, and lives);
    - another mentee's values;
    - the badge level;
    - withdrawing another's or a decided entry;
    - the waiting limit;
    - the old report left standing;
    - names and a number together;
    - a future date;
    - the daily guard;
    - a recent visitor told they were missed.
  - Not caught, and covered twice over: dropping the status check before deciding, because the conditional update alone keeps an entry decided once.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-25: The season's greeting by WhatsApp (ADR 0129)

- **The problem:** the owner asked for WhatsApp messages to every member on Christmas Day. Only birthdays went to everyone by WhatsApp.
- **The fix:** `Engage::seasonMessage` and a block in `Engage::cronTick`. It sends to every member with a phone, on 25 December from 08:00 their time, once a year, with the holiday gift's claim line.
- **Checked:** `tests/engage.test.php`:
  - nothing the day before;
  - nothing before 08:00 their time;
  - it goes to a member who chose email only and is at their weekly cap;
  - it names them and thanks them;
  - no religious words;
  - none to a member with no phone or who paused;
  - once;
  - a member further west gets theirs at their own 08:00;
  - not the next day.

  Guards broken, all caught:
  - any day;
  - sending twice;
  - only to members who chose WhatsApp.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-25: The season's greeting reaches everyone (ADR 0129, amended)

- **The problem:** the owner said everyone should get the greeting. The first version left out members who had paused messages or had no phone.
- **The fix:** `Engage::seasonChannels`:
  - the portal bell for all;
  - WhatsApp to a usable phone;
  - email when there is no phone, WhatsApp is off, or WhatsApp failed for good.

  The greeting is sent before the pause check.
- **Checked:** `tests/engage.test.php`:
  - no phone: email and the bell;
  - paused: still WhatsApp and the bell;
  - a number WhatsApp refused: the email instead;
  - WhatsApp reached: no extra email;
  - once each.

  Guards broken, all caught:
  - no fallback email;
  - no email for a member without a phone;
  - the pause check before the greeting.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-25: The season's greeting reaches the team directory, and remembers those who have passed (ADR 0129, amended)

- **The problem:** two groups were missed or wrongly served:
  - people in the team directory without a member account got nothing;
  - people who have passed were simply skipped, but the owner wants them remembered.
- **The fix:**
  - `Engage::seasonTeam`: WhatsApp to the phone on a site account with the same email, else email; once each; after the members.
  - `Engage::rememberMessage`, for anyone marked late: to their family, with no greeting, gift or bell.
- **Checked:** `tests/engage.test.php`:
  - a member who has passed: the remembrance by WhatsApp, with no gift and no bell;
  - a directory entry who has passed: by email, or by WhatsApp with the remembrance wording;
  - a directory-only person: by email;
  - one with a phone on their account: WhatsApp and no email;
  - an inactive entry: nothing;
  - an entry who is also a member: the member greeting only;
  - once.

  Guards broken, all caught:
  - a late member greeted;
  - a late directory entry greeted;
  - an inactive entry;
  - a member greeted twice;
  - no WhatsApp for the directory;
  - no email for the directory.

  A no-bell line for late members was found dead (the bell only comes from the message) and removed.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-25: The season's greeting does not wait for a tomorrow it does not have (ADR 0129)

- **The gap:** once WhatsApp's daily tier (AV_ENGAGE_WA_DAILY, 250 people a day) was spent, the remaining members' WhatsApp waited "later". The greeting only runs on 25 December, so they would have got the portal bell alone, and no email.
- **The fix:** `EngageGuard::waDailyFull()`. `Engage::seasonChannels` and `Engage::seasonTeam` send email instead to anyone not yet tried on WhatsApp once the tier is spent.
- **Checked:** `tests/engage.test.php`: with the tier at 1, a member still to be greeted gets email and the bell, and no WhatsApp. Breaking the fallback is caught (2 failures).
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-25: Email the mail server refused is tried again, slowly (ADR 0129)

- **The problem:** on Christmas morning Gmail refused the site's SMTP login ("Too many login attempts"):
  - 15 member and 141 directory greetings failed;
  - the member ones were logged as final, so those members would never have got them;
  - the directory sender tried again every run, which kept the lock in place.
- **The fix:**
  - `EngageGuard::smtpBlocked`: a refused login or throttle is code `smtp`, which is retryable.
  - Email pauses for 30 minutes after one (`engage_pause_email`), and a send is tried up to 8 times.
  - At most `AV_ENGAGE_EMAIL_PER_TICK` emails go in one run (25 by default), since each one is a fresh login.
  - Refusals logged as final in the last two days are queued again (`requeueSmtp`).
  - The directory sender now waits out a retry time instead of trying every run.
- **Checked:** `tests/engage.test.php`:
  - a refusal is classed as the server's, retried after a pause, and has its own limit;
  - nothing goes while paused;
  - at most the per-run share of emails goes;
  - an earlier refusal is queued again and sent;
  - the directory sender waits while paused.

  Guards broken, all caught: smtp-final, no-pause, no-cap, no-requeue, team-ungated.

  `tests/drift.test.php` registers `engage_pause_email`.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-25: A WhatsApp template in Afrovanguard's voice (ADR 0129)

- **The change:** the owner asked that the fixed wording around every WhatsApp message carry the "transcend into love" theme.
  - The new template is `av_member_love`: "Afrovanguard, with love: {{1}} / From our hearts to yours: {{2}} / We rise together and transcend into love. You can change what you receive in your member portal."
  - `EngageChannels::waTemplateName()` uses it once Meta has approved it (`engage_meta_templates`). Until then it keeps the approved `av_member_update`, so WhatsApp never stops while the new one is reviewed.
  - A name set in System → Member messages still wins.
- **Checked:** `tests/engagetemplates.test.php`:
  - the first template is used while the new one is pending, and the new one once approved;
  - the wording carries the theme and no religious words;
  - the bulk submit sends `av_member_love` first.

  Breaking the switch so it happens before approval is caught (3 failures). The Meta guide was rebuilt.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-25: The season's greeting without a deadline or "rest" (ADR 0129)

- **The change:** the owner asked for no claim deadline in the greeting and no "rest".
  - The gift line now reads "claim it on your portal, and download your season's card".
  - "Rest well, and come back bold in 2027." became "Carry the love of this season into 2027, and let us rise bold together." in the member greeting, the directory greeting, the season's card (`HolidayGift::CARD_LINE`) and the WhatsApp template's sample.
- **Checked:** `tests/engage.test.php`: the greeting has no weekday deadline, no "January" and no "rest", and closes with the love line. The card was rendered and looked at.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-25: Five holiday gifts, for those who did the steps (ADR 0124, amended)

- **The rule:** to claim, a member needs the first five journey steps, a role and a completed task. Only the first five members get a gift.
  - The count and the insert are one statement.
  - Earlier claims are held until the member does the steps.
  - The portal shows the steps and how many gifts are left.
  - The greeting and the campaign AI say so.
- **Found while breaking guards:** the limit was bound as a string, and SQLite ranks numbers below text, so `5 < '5'` was true and a sixth claim got in. It is now written into the SQL as an integer.
- **Checked:** `tests/holidaygift.test.php`:
  - every step missing is refused, and so are just the circle and the task;
  - the steps are the first five plus a role and a task;
  - the fourth and fifth claim and the sixth is refused, though someone already in may change theirs;
  - a cancelled claim frees its gift;
  - an earlier claim is held from ready and from received until the steps are done;
  - the report shows who qualifies and how many gifts are left.

  Guards broken: no-steps, the early count check, the atomic count alone (with the early check also off), not-held and no-COI. All caught.
- **Not done:** the portal card was not viewed in a browser.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-25: Staff form circles for everyone waiting, as one lineage (ADR 0130)

- **Studio → Mentorship → Circles:** Preview circles for everyone waiting, then Form these circles.
  - Open circles at the level fill first, then new circles, each led by the nearest free approved mentor above, in the same pool.
  - Everything goes through `open()` and `staffPlace()`.
- **Lineage (asked the same day):** every Lead below the top also sits in a circle led from above, so the network counts connected generations. The preview shows each circle's generation.
- **Checked:** `tests/circleform.test.php` (20).
  - the preview saves nothing;
  - fill-first, the size limit, the nearest Lead;
  - never a same-level, unapproved, other-pool or busy Lead;
  - B Leads, new and existing, sit in a circle led from C, and the C Lead in one led from the top;
  - the top leads but is never placed or waiting;
  - generations 1, 2 and 3, and one root in the network after applying;
  - waiting with a reason;
  - staff are neither placed nor made a Lead by their own hand;
  - after applying, members are active, Leads lead, and a second run does nothing;
  - management-only, CSRF and audit.

  Guards broken: fill-first, farthest Lead, the level gap, unapproved, existing Lead not seated, Leads left out of the pool, self-placed, other pool, busy Lead, oversize, flat generations, self-Lead and management-only. All caught. Two guards were redundant with others and were removed.
- **Not done:** the Studio buttons were not tried in a browser.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-26: The engagement board (ADR 0131)

- **Studio → People → Engagement board** shows, for every member:
  - the journey steps done, with the next one;
  - days and pages on the site in the last 30 days;
  - when they were last seen;
  - their standing: active, quiet, gone quiet or never.

  It has per-step totals, filters, a sort that shows who needs a nudge first, an audited CSV, and a button on each row to open the member.
- **Checked:** `tests/engagementboard.test.php` (20).
  - members only, active accounts only;
  - steps and the next step;
  - the 30-day window, and last seen from visits, else the last sign-in;
  - the 30- and 90-day edges of each standing;
  - filters by level, standing, step not done and name, with totals unchanged;
  - per-step totals, and standings that add up;
  - the nudge, steps and recent sorts;
  - the CSV's columns, and formula safety;
  - management-only, an audited export, and the screen under People.

  Guards broken: non-members, inactive accounts, days counted for all time, no sign-in fallback, both standing edges, the last step shown as the next, no step filter, the nudge sort, CSV formulas, management-only and the audit. All caught. The audit check first passed with the call disabled, so it was tightened.
- **Not done:** the screen was not viewed in a browser.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-26: The Afrovanguard 3-day Shutdown Retreat on the members' calendar

- **The request:** the owner asked for the retreat "on the 7 week of the session. thur, fri, sat", for members only.
- **The dates:** the Toni session starts Monday 11 January 2027 (`Plan2027::SESSIONS`). Its week 7 is 22–28 February, so the retreat runs Thursday 25 to Saturday 27 February 2027.
- **How it is stored:** `Plan2027::MEMBER_DAYS` holds the entry, and `seedMemberDays()` adds it. Migration 0071 runs it once, and it is safe to run again. The event is all day, for signed-in members, and published.
- **Checked:** `tests/plan2027.test.php` (+6):
  - the dates are derived from the session start;
  - the event is added only once;
  - its fields are correct;
  - a member sees it on all three days and the public sees nothing;
  - the migration calls the seed.

  Guards broken: made public, not idempotent, wrong week, one day only. All caught.
- **Clash:** the Family and CACENTRE Showcase (a proposed date, public) is also on Saturday 27 February. The owner has been told.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-27: Circles for every level, reach two below, and Leads counted as in a circle (ADR 0132)

- **The request:** the owner could not find the circles they expected. They asked for:
  - level-less circles;
  - existing circles that take someone two levels below;
  - an end to "not in a circle" messages for Leads.
- **One rule:** `Circles::fits()`. It is used by findFor, othersFor, ask, staff place, unplaced and formPlan. A circle for every level (`''`) takes anyone in its pool. A circle for one level takes that level and up to `circles.reach_below` levels under it (a new rule, default 2), never above.
- **Forming:** `formPlan` forms circles for every level. People are ordered highest level first. A planned or existing seat is never under someone the person leads. `heldFromAbove` now means "in a circle somebody else leads".
- **Leads:** `MemberJourney` accountability uses `Circles::standing()['in_circle']`, so a Lead's own circle counts. The influence journal and the leadership path wording now name the circle the Lead leads. Portal and COI copy no longer says "at your level" or "one level up".
- **Checked:** `tests/circleform.test.php` was rewritten (36 checks):
  - fits;
  - labels;
  - fill first;
  - lineage and generations;
  - the actor never placed;
  - apply;
  - the journey for a Lead;
  - no loops, with both waiting reasons;
  - join, ask and place two levels below, refused above, and refused at reach 0;
  - outgrown places.

  The older COI suites pin `reach_below = 0` and pass unchanged, apart from two wording checks and one board flag (a Lead held by a Lead at their own level is no longer flagged).

  Guards broken: 14 (fits above, reach, level-less, loop guard, findFor, place, ask, plan fit, outgrown, held, actor as Lead, lead order, journey, reason). All caught. Full suite: 18,601 OK.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-27: Members' goals reworked (ADR 0133)

- **The request:** the owner said members' goals were "terrible". They named all four problems: hard to set, no sense of progress, nothing follows up, looks bad.
- **What changed:**
  - **Aspirations:**
    - `guess()` picks the area when the member leaves it empty;
    - `target_on` and `done_when` are checked, and a saved deadline is kept on edit even after it passes;
    - `checkIn()` saves on track, stuck or help. Help tells `walkersOf()`, with the words only when the goal is shared.
  - **GoalCoach:**
    - the plan fits before a deadline;
    - `addStep` and `removeStep` work on the member's own open goal only, up to 12 steps;
    - `nudgeQuiet()` runs in Engage's daily round.
  - **Portal:** `portal/growth.php` gains `checkin`, `step_add` and `step_remove`. `portal/growth.js` and `portal/views/growth.php` show the summary, the progress bar, the next step, check-ins, inline edit, own steps and examples, with no pop-up alerts. Styles are in `portal/avp.css`.
  - **Migration:** 0072.
- **Checked:** `tests/goals.test.php` (40 checks, every refusal proved).

  Guards broken: 15 (guess, deadline check, kept deadline, done-when length, check-in on a closed goal, private words leaked, telling on every check-in, any check-in value, deadline fit, step cap, adding to another's goal, removing another's or a done step, quiet while active, quiet twice). All caught.

  One guard was removed as redundant: "a goal set this fortnight". The activity rule already covers it, and the test still proves it.

  The goals card was rendered with sample data at desktop and phone widths, with the portal's stylesheets, and showed no script errors. Full suite: 18,641 OK.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-27: A calm layer over the member portal (ADR 0134)

- **The request:** the owner said the whole portal's layout and design was terrible, and asked it to learn from Apple, Google and Anthropic.
- **What changed:**
  - `portal/calm.css` is loaded last from `portal/index.php`;
  - on Today (`portal/views/today.php`), the gift card shows a progress bar and the next step, and the full list folds away.
- **Checked:** `tests/home.test.php` (5 new checks: loaded last, typeface and dark mode, phone rules kept apart, 44px taps, the gift summary). The pinned checks for "shell.css last" in home and yearletter now expect calm.css last. Guards broken: 2 (wide-screen rule leaked to phones; the sheet not loaded). Both caught.
- **Viewed:** desktop (1366px) and phone (390px) were rendered locally with a test member. On the phone, a card collapsed and the announcement went unreadable; both are fixed. Full suite: 18,648 OK.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-27: Today, restructured (ADR 0135)

- **The request:** "I meant fix layout and structure."
- **What changed:** `portal/views/today.php` has its blocks reordered. The repeats are gone: the tiles, the second motto, the finance link, the gift's next step and the Details button. It now shows three events, and "Needs you" and "Your week" share the row evenly.
- **Checked:** `tests/home.test.php` gained 4 checks (the order, no repeats, three events with no Details button, the even row). Pinned old-layout checks were updated in alignment, cfisrequests, coiportal, peopledashboard, portalpages, portalviews and siteevents. Guard broken: four events (caught).
- **Viewed:** desktop and phone, rendered locally. No sideways overflow on the phone beyond the announcement's scrolling text. Full suite: 18,653 OK.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-27: The calm layer removed (ADR 0134 superseded)

- **The request:** "Keep the styles and colors same as before", then "Just fix the layout and styling and UX issues alone".
- **What changed:** `portal/calm.css` was removed and its line in `portal/index.php` taken out. The gift summary from ADR 0135 is now styled in `portal/home.css`, in the house tokens.
- **Checked:** the tests assert there is no extra layer and that shell.css is last again. Full suite: 18,653 OK.

## 2026-12-27: Portal layout and UX fixes (ADR 0136)

- **The request:** "Just fix the layout and styling and UX issues alone", with the styles and colours kept.
- **What changed:**
  - `portal/home.css`: Needs you keeps its own height; the next-step list is capped at 680px.
  - `portal/portal.css`: the task row's fields are all 40px.
  - `portal/shell.css`: the menu fits a laptop screen.
  - `assets/site/chioma.js`: closing the bubble is remembered.
  - `portal/meetings.php`: the setup detail goes to staff only.
- **Checked:**
  - `tests/home.test.php`: 6 new checks.
  - `tests/meetmanage.test.php`: updated.
  - Guard broken: setup detail shown to all (caught).
  - Rendered locally: Today, Tasks, Quest, Membership, Community, Exchange, Meetings, Projects, COI, Settings, Wallet and Bills, at desktop and phone widths. The date box was measured before and after (20px, then 40px).
  - Full suite: 18,659 OK.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-27: Gift reminders, titles, and the connector's sign-in (ADRs 0137, 0138)

- **The request:**
  - Babatunde: "Why is the WhatsApp not working daily … Why I'm not seeing any escalation." The owner: "Escalations for the gift."
  - From his voice notes: greet by name, no "Miss". The owner: "Add the titles … for emails and messages. Please do not use it everywhere."
  - Claude's connector setup: "Couldn't register with Afrovanguard MCP's sign-in service."
- **What changed:**
  - `lib/Engage.php`:
    - gift reminders on 28 and 31 December, 3 and 5 January (`giftDue`, `giftMessage`);
    - a daily counts-only report to the Super Admins (`giftReport`);
    - `firstName` skips typed titles, and `greetName` adds a chosen one.
  - `lib/EngagePersonal.php`: `{first}` skips typed titles.
  - `lib/MemberSetup.php`: `TITLES` (no "Miss"), `titleOf`, and `setTitle`, which is audited.
  - The joining form and Settings → How we greet you (`portal/title-pref.js`); `portal/profile-setup.php` gains `title_only`.
  - `lib/McpOAuth.php` and `oauth/token.php`: clients with a secret, stored hashed, sent in the body or a Basic header.
  - Migration 0073.
- **Checked:**
  - `tests/giftreminder.test.php`: 22 new checks.
  - `tests/meetingdiary.test.php`: 8 new checks, and the metadata check updated.
  - Guards broken, and each caught:
    - a claimed member reminded;
    - no gifts left;
    - before 10:00;
    - "Miss" accepted in Settings;
    - "Miss" accepted on the joining form;
    - typed titles kept;
    - the secret check skipped (6 failures).
- **Not checked:** the WhatsApp sends themselves, since there is no network here. The office report's channel choice is the season greeting's.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-27: Meeting diaries in folders, with tasks and minutes (ADR 0139)

- **The request:** "Improve diary notes feature with folders and more for a better documentation and organization." The owner chose: type then year; actions as tasks; Claude can find and read past notes; agenda, next meeting and links; minutes as a PDF.
- **What changed:**
  - `lib/MeetingFolders.php` (new): folders, readers, actions as tasks, corrections and follow-ups, minutes HTML and PDF.
  - `lib/MeetingDiary.php`: `post` checks and saves the extras, adds an Agenda tab and makes the tasks; `quarter` expects the roster at management meetings only.
  - `lib/McpServer.php`: `list_meetings`, `get_meeting`, `open_action_items` and `add_to_meeting`; `create_diary` takes the type, agenda, next meeting and links.
  - `oauth/authorize.php`: the consent screen lists the new abilities.
  - `portal/minutes.php` (new): the minutes page and PDF.
  - Studio → Meeting diaries: folders, search, detail, Download minutes (`admin/index.php`, `admin/app.js`, `admin/panels.css`, `admin/api.php` `meetdiary_get`, management-only).
  - Migration 0074.
- **Checked:**
  - `tests/meetingfolders.test.php`: 55 checks.
  - Guards broken, and each caught:
    - visibility opened to all;
    - `canRead` always true;
    - corrections by any member;
    - `javascript:` links accepted;
    - unknown types accepted;
    - unknown owners given tasks;
    - minutes unescaped;
    - roster expected at every type;
    - done actions listed as open.
  - `tests/meetingdiary.test.php`: the tool list check now names seven tools.
  - A sample PDF was rendered and viewed.
  - Full suite: 18,754 OK.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-27: Meeting folders, fixes after review (ADR 0139)

- **The request:** "Find and fix please."
- **Found and fixed:**
  - The connector returned links as bare paths (`/portal/minutes.php…`), which Claude cannot open. `McpServer::call` now makes the site's own links absolute.
  - On a site where no task had been made yet, `collab_tasks` does not exist, and the folder list, search and open actions would fail. `MeetingFolders::taskJoin` now treats every action as open there. Checked on an empty database.
  - The Studio list broke "(2 open)" across lines. It now reads "3 actions, 2 open", with singulars.
  - On phones, the year chips did not say which type they belonged to ("2027"). They now say "Management 2027".
  - On phones, meeting titles were centred. The search box had no inner padding.
  - The Commitment note said meetings were "management meetings". It now states the rule: the roster is expected at management meetings only.
- **Checked:**
  - `tests/meetingfolders.test.php`: 2 new checks (links are absolute, and other fields are left alone).
  - The Studio screen was rendered locally at desktop and phone width, with sample data, before and after, with no script errors.
  - Full suite: 18,756 OK.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-28: Member messages no longer stop part-way (ADR 0137 amendment)

- **The request:** "WhatsApp reminders: this does not send to everyone. It stops."
- **Found:**
  - One member's error ended the whole run, and every later run stopped at the same member.
  - Web-cron runs cut off at the host's time limit left that member marked as sent forever.
- **What changed:**
  - `lib/Engage.php`: a per-member `try`, with `errors` and `stopped` in the run's result; `deadline()` and `TICK_MARGIN`; `retryOrphans()` and `ORPHAN_AFTER`.
  - `tasks/cron.php`: `ignore_user_abort` and `set_time_limit(120)`.
- **Checked:**
  - `tests/giftreminder.test.php`: 9 new checks (a failing member is skipped and the rest are reached; out of time, nothing is started and the next run carries on; deadlines on the web and command line; orphans are retried after 15 minutes but not at 5 minutes or after days).
  - Guards broken, and each caught: no `try` (the run dies), no deadline, no orphan retry, orphans retried too young.
  - Full suite: 18,765 OK.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-28: Backups on older SQLite; gift reminders by email too; daily template check

- **The request:** "fix the backup and fee reminder"; "still using the wrong template"; "it is also not sending to everyone".
- **Found:**
  - The host's SQLite library predates VACUUM INTO (`near "INTO": syntax error`), so no backups were being made.
  - The fee reminder's `reminders_off` is a setting (reminders switched off in the NGV fee settings), not a fault; nothing was changed.
  - The site never refreshed Meta's template decisions without a person pressing the button, so it kept sending with the old template.
  - WhatsApp delivery is never confirmed back to the site.
- **What changed:**
  - `lib/Backups.php`: `sqliteCopy()`, which tries VACUUM INTO, then `SQLite3::backup()`, then the file read under a read transaction.
  - `lib/EngageTemplates.php` and `tasks/cron.php`: `dailyMetaCheck()`, once a day before the sends.
  - `lib/Engage.php`: gift reminders go by email as well as WhatsApp.
- **Checked:**
  - `tests/backupcopy.test.php` (new, 6 checks): the copy is whole with and without VACUUM INTO, includes a late write, and leaves writers unlocked; the template check runs once a day.
  - `tests/giftreminder.test.php`: a member with WhatsApp also gets the email.
  - `tests/drift.test.php`: the `engage_meta_checked` key has been reviewed.
  - Guards broken, and each caught: the fallback copy, and the email copy.
  - Full suite: 18,773 OK.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-28: The member's photo in the site header

- **The request:** "The member's photo should display here" (the account button in the site header).
- **What changed:**
  - `lib/CardPhoto.php`: `headerPhoto()`, the member's card photo or else their team profile photo (`BirthdayGifts::photoUrl`, which accepts only site uploads and Cloudinary), cropped to 96 px on the face where Cloudinary holds it.
  - `academy/api.php`: `action=me` returns it, for the signed-in member only.
  - `assets/site/avh.js` and `avh.css`: the photo replaces the initial; if it fails to load, the initial comes back.
  - Assets restamped.
- **Checked:**
  - `tests/headerphoto.test.php` (6 checks).
  - Viewed in a browser: the photo shows in the button, with no page errors.
  - Guard break: the extra address check in `headerPhoto()` sits behind `photoUrl`'s own check, so breaking it alone changes nothing. The test proves an unaccepted address never reaches the page.
  - Full suite: 18,779 OK.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-28: The redesigned portal brought into the live code

- **What changed:** the approved portal redesign (preview copy B) now lives in the main code.
  - Sidebar: Today, Tasks, Meetings, Projects, Quest, Learn, Community (with who is online), Suite; your account at the top; Settings and Main site in the footer. No profile icon in the top bar.
  - You pages: Membership (About you, Contact, Your membership), Wallet, Bills, Fines, Requests and Growth sit under your account.
  - New `portal/system.css`, loaded after `shell.css`. Today follows ADR 0140.
  - Fixed: the large gap under each page title; the unstyled Settings title dropdown.
- **Proof:**
  - Tests updated to the new markup (a11ypanel, cfisrequests, communitypage, home, memberroster, portalnav, portalpages, portalux, walletview, yearletter). The intent of each check is kept, for example every menu, tab and sheet link still uses `PortalNav::href`.
  - Viewed in a browser on desktop and phone (Today, Membership, Wallet, Tasks, Settings): no page errors.
  - Full suite: 18,791 OK.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-28: Circles grow by generation (ADR 0141)

- **What changed:**
  - Once a day, the site places everyone waiting in a circle, oldest account first. When a circle is full, its members lead the next generation in join order.
  - Members can no longer open circles or ask to join one.
  - A Lead with no session held for three half-months hands over to the circle's most consistent member, with a warning one half-month before.
  - Staff can hand a circle over in the Studio.
  - "Substance: the 2027 theme" is now a session subject.
  - Two new rules: `circles.generational` and `circles.lead_missed_limit`.
  - Migration 0075 adds `circles.lead_since` and `circles.lead_warned_at`.
- **Staff action `circles_hand_over`:**
  - CSRF: it is in `$writing`;
  - capability: `$managementOnly`;
  - own-record refusal: never to or from yourself;
  - hard to undo: no; a hand-over is reversed by another hand-over with a reason, so no approval step;
  - audited: `AdminAudit::log`. The site's own changes are logged as "the site".
- **Proof:**
  - `tests/generational.test.php` (46 checks). The older circle tests are pinned to `circles.generational = 0`, as they already were for `reach_below`.
  - Guard breaks, each caught: member open, member ask, the system-only Lead bypass, the start date, the own-record refusal, the tie to the earliest join, join-date order, newly seated members joining the line, new circles' members joining the line, once a day, warn once.
  - The COI page was opened in a browser: it shows the placement text and the new "How a circle runs", with no page errors.
  - Full suite: 18,838 OK.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-28: The COI register (ADR 0142)

- **What changed:**
  - Staff can preview and load the founding circles COI 001 to 009. Each name links to an existing member account and is never guessed.
  - The daily run forms nothing until the register is loaded.
- **Staff action `coi_register_load`:**
  - CSRF: it is in `$writing`;
  - capability: `$managementOnly`;
  - own-record refusal: refused for staff who are in the register;
  - hard to undo: no; placements are reversed by the usual move and hand-over, so no approval step;
  - audited: `AdminAudit::log`.
  - The preview, `coi_register_plan`, is read-only.
- **Proof:**
  - `tests/coiregister.test.php` (34 checks).
  - Guard breaks, each caught: exact duplicates guessed, a part match guessed among several, own-record, twice refused, making room, skipping unresolved names, loading twice, the daily wait, dropping "Van.".
  - Full suite: 18,875 OK.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-28: Patrons stand outside the circles (ADR 0142, amendment 1)

- **What changed:**
  - The daily run never places a patron or makes one a Lead.
  - A patron's COI onboarding shows only the profile and charter steps.
  - The COI page tells patrons they stand outside the circles.
  - A patron is identified by their email on the People page's Patron row.
- **Proof:**
  - `tests/coiregister.test.php`: 41 checks, 7 of them new.
  - Guard breaks, each caught: patrons waiting to be placed, patrons made Lead, patron onboarding, email letter case.
  - Full suite: 18,884 OK.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-28: A private phone on People profiles (ADR 0143)

- **What changed:**
  - Staff can add, change and clear a phone on a People profile.
  - A linked profile sets the member's own phone too.
  - Migration 0076 adds `team.phone`.
- **Staff action `team_save` (existing), now with the phone:**
  - CSRF: it is in `$writing`;
  - capability: the People area, as before;
  - own-record refusal: `ProfileAdmin::own`;
  - hard to undo: no; a phone is cleared or changed back, so no approval step;
  - audited: `profile_phone`, without the number.
- **Proof:**
  - `tests/peoplephone.test.php` (13 checks).
  - Guard breaks, each caught: too short, account sync, account number first, the number in the log, a leak into the People data, own record, blank clears.
  - Full suite: 18,875 OK across 76 files.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-28: Expression mandates, Africa GATES page, Lives Reached (ADR 0144)

- **What changed:**
  - Every Expression page has a Mandate section from the Seven Expressions brief (`lib/ExpressionMandate.php`). Weekly meetings and minutes stay off the public pages.
  - The hero button reads "Explore …", not "Register free". Africa GATES has its page here again, and its Explore button opens afg.afrovanguard.org.ng.
  - Lives Reached is the Expressions' reach added up (`lib/ExpressionReach.php`, `tools/stamp-reach.php`): 12,000+.
  - School Storm corrected to 3,000 (2023) and 2,000 (2024): `PastWork::FIX_COUNTS`, migration 0077.
- **Staff actions:** none new. The seed correction runs in a migration, changes only rows that still hold the old number, and is audited as `project_fix_seed`.
- **Proof:**
  - `tests/expressionreach.test.php` (54 checks), plus updated `projects`, `afg` and `expressionhero` tests.
  - Guard breaks, each caught: seeded records counted twice, a staff-edited count overwritten, a page figure left unstamped, meetings in the public copy, general work counted as Expression reach.
  - Full suite: 18,934 checks across 77 files; one failure (the ADR heading format) fixed after the run, and the affected tests rerun clean.
- **Not committed:** `.htaccess` still sends all of `/projects/africa-gates/` to the GATES site; the owner changes it on the host.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-28: The account row in the site menu

- **What changed:** the signed-in account button in the website menu now matches the portal's account row: the photo, the full name, and "Your account" under it. The dropdown it opens is unchanged.
- **Staff actions:** none.
- **Proof:** `tests/navmember.test.php` (35 checks) and `tests/headerphoto.test.php` (6 checks); a screenshot at 1280px shows it fits beside the language picker and Donate.
- **HawkScan:** not run (HAWK_API_KEY unset).
- **Follow-up, same day:**
  - The search icon in the menu took 136px for one icon: a width rule meant for the full search box also applied to the icon. The rule now skips the icon, so the gap before the language picker is gone.
  - The account photo has no gold ring, as in the portal.
  - At the user's request, the gold ring is back on the photo, and the row sits in one bordered pill (photo, name, "Your account", arrow) so it reads as a single button.

## 2026-12-28: Portal redesign withdrawn, Today kept (ADR 0140, amendment 1)

- **What changed:**
  - The portal sidebar and pages go back to how they were before the redesign, so every link is in the sidebar again.
  - Today keeps its new layout.
- **Staff actions:** none.
- **Proof:**
  - home, portalviews, portalpages, portalnav, portalux, walletview, yearletter, coiportal, onecalendar, siteevents and the other portal tests pass.
  - Screenshots of Today, Membership, Wallet, Tasks and Settings, on desktop and phone, show no page errors.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-28: One You group in the portal sidebar (ADR 0145)

- **What changed:**
  - The You and Money groups are one group, headed by the member's photo, name and "Your account".
  - Settings moved from the footer to the end of that group.
  - The top bar no longer repeats the photo on a desktop.
- **Staff actions:** none.
- **Proof:**
  - portalnav (21 checks), portalux, cfisrequests, questappeals, home, portalviews, portalpages and walletview pass.
  - Putting Settings back in the footer, and dropping the desktop rule for the top-bar photo, each fail a check.
  - Desktop and phone screenshots show no page errors.
- **HawkScan:** not run (HAWK_API_KEY unset).
- **Follow-up, same day:**
  - At the owner's word, You left the sidebar. It opens from the photo in the top bar as a menu with the member's name, email, every You page with its status, and Sign out. A dot on the photo shows when something there needs them.
  - Proof: removing the sidebar skip, and Esc not returning focus, each fail a check. In a browser the menu opens, routes to Wallet and closes, and Esc returns focus to the photo, with no page errors.

## 2026-12-28: Your profile, checked by the AI (ADR 0146)

- **What changed:**
  - "Your profile" in the You menu, with `lib/ProfileReview.php`, migration 0078 and a cron retry.
  - The Studio's "Profile changes" queue.
  - The Circle of Influence moved under Today.
  - The sidebar foot is trimmed.
  - The Tasks page is restyled.
- **Staff actions:** `profile_reviews`, `profile_review_decide`.
  - Management-only, in `$managementOnly`.
  - The POST is CSRF-checked by the Studio.
  - Own record: nobody decides their own change (code `own`, 403).
  - Not money, and undone by another edit, so no Approvals or HOLD_ABOVE.
  - Logged with `AdminAudit::log`: field names only.
- **Member endpoint:** `portal/profile-update.php`. It is CSRF-checked, allows 20 saves an hour, and takes the account from the session.
- **Proof:**
  - profilereview: 20 checks. Breaking each of these fails a check: the own-record refusal, the phone-in-About refusal, and the limit on what the AI sees.
  - portalnav: 23 checks. Moving the Circle of Influence back, and putting Sign out back in the foot, each fail a check.
  - portalux, home, portalviews, portalpages, a11ypanel, assets, coiportal, membersetup and docs pass.
  - In a browser, a place change waits for a check (no AI here), and a phone number in About is refused.
- **HawkScan:** not run (HAWK_API_KEY unset).
- **Follow-up, same day: the Tasks page is redesigned (ADR 0146, amendment 1).**
  - There is one add bar, whose details open as you type. Empty cards shrink or hide, and the counters are one line of pills. On a phone, task rows wrap.
  - Proof: portalux has 21 checks, and showing the owed card when nothing is owed fails one.
  - In a browser, a typed task is added and the bar closes when you leave it, on desktop and phone, with no page errors.
  - home, portalviews, portalpages, palette, settings, membership and assets pass.
  - gateattendance, ngvcard and profileadmin already failed on the earlier commit (a1c8f30f). They are unrelated and unchanged.

## 2026-12-28: 2024 Summer School reach is 2,000 (ADR 0144, amendment 1)

- **What changed:** the 2024 impact report's Summer School "people reached" goes from 30,000 to 2,000, as the owner confirmed.
- **Staff actions:** none.
- **Proof:**
  - expressionreach: 56 checks. Putting 30,000 back fails one.
  - impact, impactreports, home and siteaudit pass.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-28: the COI register loads itself (ADR 0142, amendment 2)

- **What changed:**
  - The first scheduled run after upload loads the founding circles, placing exact name matches only.
  - Staff are emailed the names that wait.
  - Founding seats stay free while names wait, for up to 7 days.
  - Members with no circle are no longer promised "within a day" until then.
  - `circles.register_auto` turns this off.
- **Staff actions:** none new. The site's own load is audited as "the site". The staff load keeps its CSRF check, management-only capability, own-record refusal and audit.
- **Proof:**
  - coiregisterauto: 15 checks. Each of these was broken in turn and failed checks: no hold (3), placing part matches (5), the old wording (3), no automatic load (4).
  - coiregister, generational, circles, circlenetwork, coiportal, coiactions and rules pass.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-28: earlier circles annulled at the register's first load; "The Healer of Africa" on the anthem page

- **Circles (ADR 0142, amendment 3):**
  - The first register load annuls every earlier circle, keeping its record, and tells anyone left without a place.
  - The register uses the People page's full names for Simeon, Joseph, Kehinde and Rhodar Ojo.
  - Proof: coiregister and coiregisterauto pass together (61 checks). Each of these breaks failed checks: no annulment (9), annulling on every load (3), keeping the sessions still to come (2).
  - generational, circles, circlenetwork, coiportal and coiactions pass.
- **Song:**
  - The anthem page has a "More of our songs" section, listed in `Anthem::SONGS`. Its first song is "The Healer of Africa": 5:29, 128 kbps MP3, about 5 MB, loaded only when played.
  - Proof: anthem has 43 checks, and a wrong title fails 2. In a browser, the file serves as audio/mpeg and loads its 329 seconds, with no page errors.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-28: custom audio player; audio by byte range (ADR 0147)

- **What changed:**
  - `assets/site/avplayer.js` drives the anthem and every song with one custom player.
  - `audio.php` serves recordings by byte range and uncompressed. `router.php` uses it on the dev server.
- **Staff actions:** none.
- **Proof:**
  - anthem: 50 checks.
    - Ignoring ranges fails 3.
    - Dropping the path check fails 2: a request for `/assets/audio/../../router.php` returns nothing.
  - In a browser, on desktop and phone:
    - the native controls are hidden;
    - Play shows "Pause The Healer of Africa";
    - six Page Ups move to 3:02;
    - starting the anthem pauses the song;
    - at 0:40 the anthem lights its line;
    - there are no page errors.
  - assets, portalpages, siteaudit and home pass.
- **Owner action:** add the two `.htaccess` lines in ADR 0147. On 2026-12-28 the live site sent the MP3 compressed (br) and with no byte ranges.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-28: "The Healer of Africa" video with lyrics (ADR 0148)

- **What changed:**
  - `tools/video/` (page, renderer, lyrics, fonts) makes `assets/video/the-healer-of-africa.mp4`: 5:29, 1080p, 22 MB.
  - The song card links the video and offers it to download.
  - `audio.php` also streams `assets/video/*.mp4`.
- **Staff actions:** none.
- **Proof:**
  - anthem: 56 checks. Removing the stream's path check still fails 2.
  - Every frame of the MP4 was measured: mean brightness 31–44 of 255, at most 0.8 between frames and 4.8 within any second. No flashes.
  - In a browser: the video is served with 206 and video/mp4, both links work, and there are no page errors.
- **Owner action:**
  - Replace ADR 0147's `.htaccess` lines with ADR 0148's.
  - Confirm the six held-back lines and the chant.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-28: "Your circle" tells members how they are placed (ADR 0142 amendment 4)

- **What changed:** `Circles::notPlaced()` gives the text of both "Your circle" boxes (`coi/_hub.php` and `portal/views/mentorship.php`). They no longer send members to "Find a circle" while the site places them.
- **Staff actions:** none.
- **Proof:**
  - coinotplaced: 5 checks. Removing the patron case, the old case or the new button each fails 2.
  - generational, coiportal, circles, circlenetwork, coiregister, portalviews and docs pass.
  - In a browser, My circle reads "Your circle is being set up from the founding list. You get an email when you are placed." with a "How you are placed" button.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-28: circles are placed without the host's scheduled task (ADR 0142 amendment 5)

- **What changed:** opening the Circle of Influence or the portal's circle section runs the daily circle job when it is due. It runs at most once every 15 minutes, taken atomically, and after the page is sent. Members are placed even where `tasks/cron.php` does not run.
- **Staff actions:** none.
- **Proof:**
  - coicatchup: 8 checks. Each of five guards broken fails at least 1.
  - coinotplaced, coiregister, generational, circles, coiportal and portalviews pass.
  - On a dev copy, one page view loaded the register and opened 3 circles.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-28: the site nav on the anthem page (ADR 0147 amendment 1)

- **What changed:** the anthem page loads the nav's control styles. `avh_nav()` now adds them to any page that left them out, except in the static build.
- **Staff actions:** none.
- **Proof:**
  - navassets: 4 checks; each of three guards broken fails 1.
  - anthem, siteaudit, assets, home, docs and portalpages pass.
  - Locally, the anthem, academy and ethos language buttons measure 57×44 with no border, matching the home page.
- **HawkScan:** not run (HAWK_API_KEY unset).


## 2026-12-28: the updated anthem recording (ADR 0147 amendment 2)

- **What changed:** the new recording is the anthem, with its lyric lines re-timed. The first recording stays on /anthem/ as "Africa Arise (first recording)".
- **Staff actions:** none.
- **Proof:** anthem 56 checks pass. The site accepts all 17 new timings. In a browser, all three recordings load with no page errors.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-28: the anthem video (ADR 0148 amendment 1)

- **What changed:** `assets/video/africa-arise.mp4` (2:12, 24 MB) holds the sung part of the updated anthem. It combines our own photos, stars forming the seal, the verse 2 words at the centre, and a sky from night to sunrise, with sing-along captions. It is linked to watch and download under the anthem's main player.
- **Staff actions:** none.
- **Proof:**
  - anthem 62 checks pass; removing `Anthem::video()`'s missing-file check fails 2.
  - Measured in the MP4: brightness 25–116 of 255; at most 1.8 between frames (no flashes); at most 45 within any second, from photo cross-fades of 1.4 s or more.
- **HawkScan:** not run (HAWK_API_KEY unset).

## 2026-12-29: the Claude connector on its own host (ADR 0149)

- **What changed:** `mcp.afrovanguard.org.ng` serves the connector only (discovery, registration, tokens, `/mcp`), so ModSecurity can stay on for the main site while Claude's servers, which ModSecurity drops, can still reach the connector. People still sign in on the main site.
- **Staff actions:** none.
- **Proof:** mcphost 11 checks, meetingdiary 109. Each guard was broken in turn and the test failed every time: the host check (a look-alike host), the path allow-list, `refused()`, its call in bootstrap, sign-in staying on the main site, the resource check and the resource metadata. On a dev server, the connector host answered 404 for `/`, `/portal/`, `/oauth/authorize.php` and a stylesheet, and gave the right 401 on `/mcp`.
- **HawkScan:** not run (HAWK_API_KEY unset).
- **Follow-up, the same day:** the subdomain's folder is now `connector-host/`, which holds only the four connector files and its `.htaccess`, so files that never load `lib/bootstrap.php` (the blog, some academy files) do not exist on that host. Checked by serving the folder alone: the connector answered, and `/portal/index.php`, `/blog/`, `/index.php` and `/config.php` were 404. mcphost now has 14 checks.
- **Audit, the same day (ADR 0149 amendment 1):** codes may only go back to Claude or this machine; codes and refresh keys are claimed with a compare-and-set; registrations have a site-wide daily cap and unused ones are cleared after a day; the connector host passes the Authorization header. mcphost 22 checks. Each fix was broken in turn and the test failed every time. The two compare-and-set claims are checked by reading the code, because a sequential test cannot make two requests race.
- **Independent review, the same day (ADR 0149 amendment 2):** attendance and task owners match only email-verified organisation members, so a sign-up using a member's name gets nothing; `/mcp` caps bodies at 256 KB and batches at 10 and counts every message; codes go only to Claude's exact callback addresses; a password change, reset or account claim ends app connections, and a connection lasts at most 180 days (migration 0079); a replayed code needs the verifier before it revokes anything; IPv6 registration limits count by /64 and registration and token send no CORS; the folder's `.htaccess` lets AutoSSL through and hides the PHP version. Tests: mcphost 34, each new guard broken and caught. HawkScan not run (HAWK_API_KEY unset).

## 2026-12-29: WhatsApp on by default (ADR 0150)

- A member who never chose their channels gets email and WhatsApp when a usable phone is on their record; a member's own choice, including none, stands.
- Every WhatsApp carries the member's stop link (`what=whatsapp`), which needs no sign-in and keeps email and the portal.
- Tests: engage 372 (default on, no phone means no WhatsApp, the stop link is in the sent message and works, a choice of nothing is not switched back on), each guard broken and caught. Birthday, gift, season, campaign, level and template tests pass. HawkScan not run (HAWK_API_KEY unset).

## 2026-12-29: campaigns and broadcasts that respond to members (ADR 0151)

- **What changed:**
  - A campaign stops for a member once they click, sign in or check in (staff choose, or "Never"); the first message always goes to everyone.
  - Broadcasts and campaigns can go at each member's best time (08:00–19:00 their time).
  - Each tracked link records its channel.
  - Results show under each broadcast and campaign, and the campaign AI is told how earlier broadcasts did.
  - Lists gain attendance, activity and phone rules, and "Build list from description" turns plain words into rules with a preview.
- **Staff actions:**
  - `engage_list_ai` (POST, CSRF, editor and up with the other message actions, rate-limited with the other AI help). It saves nothing; saving uses `engage_list_save`, which is audited.
  - The campaign's stopping rule is set when drafting, which is already audited and needs a second person to approve.
- **Proof:** engagesmart has 51 checks. Each guard was broken in turn and the test failed every time:
  - the skip once a member acts, and that the skip is logged;
  - the first message going to everyone;
  - "never" and unknown rules stopping nobody;
  - sign-ins and check-ins counting only since the campaign began, and an absence not counting;
  - the per-channel link;
  - the best time: the 08:00–19:00 clamp, the member's own zone, the no-history fallback, and its use in the send loop;
  - the zone and stopping-rule allow-lists;
  - lessons: the "did poorly" lines and the minimum size;
  - the AI's rules filtered to known ones;
  - each new list rule;
  - real dates only;
  - refusing rules that match everyone.

  The lessons check found a bug, which is now fixed: with two past broadcasts, both were labelled "did well". engage 423, engagecampaigns 33, engagelevels 89 and the other message tests pass.
- **Schema:** migration 0080 (`engage_campaigns.exit_on`).
- **HawkScan:** not run (HAWK_API_KEY unset).

## Broadcast preview and member-messages audit fixes (ADR 0152)

- **What changed:**
  - The template picked for a broadcast shows in full. "Preview the message" shows the email, WhatsApp (in its template), SMS and portal copies, built by the real sending code for the list's first member.
  - Audit fixes: a member's AI copy is written once and kept; members with nothing that could go this run are skipped before any copy is built; the link goes once, tracked, in SMS and WhatsApp; a long WhatsApp is trimmed to fit 1,024 characters without losing its links; whoever last changed a broadcast cannot approve it, and a campaign is checked whole first; a changed list sends approved messages back for approval and cannot change while one is going out; "signed in" counts visits and the last sign-in; queued Worker sends count toward caps; a broadcast copy held by a cap retries after 12 hours; results show reach outside the portal and campaigns count each member once; best time clamps a night owl to 19:00; `//host` links are refused; "has a phone" means a usable number.
- **Staff actions:** `engage_bc_preview` (POST, CSRF, the broadcast writers' capability; reads only, saves nothing, so no audit row). Broadcast and list saves were already audited; the list audit now says how many messages went back for approval.
- **Proof:**
  - engagepreview has 18 checks and engageaudit 25. Each fix was broken in turn and 2–4 checks failed each time.
  - One break was not caught: skipping a member whose email cannot go this run. With the AI copy kept, the skip only saves building a message, which no test can see.
  - engage 466 (9 files), engagecampaigns 33, engagelevels 89 and migrate 37 pass.
  - One engagelevels worker test changed: the member is marked active, so no win-back SMS takes their week's SMS first, now that queued sends count toward the cap.
- **Schema:** migration 0081 (`engage_broadcasts.edited_by`).
- **Follow-ups:** list building costs a look-up per member; level recompute and the member loop read every member each run; SMS has no stop wording.
- **HawkScan:** not run (HAWK_API_KEY unset).

## The only Super Admin acts alone everywhere (ADR 0153)

- **What changed:** `AdminRoles::solo()` and `alone()` now apply to about 100 second-person and own-record refusals: 46 `lib/` files, one NGV page and nine copies in `admin/api.php`. What the only Super Admin does alone is written to the audit trail as `alone`, saying what and on what.
- **Still refused:** with a second Super Admin, or for an ordinary admin, every refusal holds. The only Super Admin is still refused:
  - their own admin role, account role, status and email (a slip would lock out the only person who can restore them);
  - resetting their own second factor;
  - their own record inside a bulk action;
  - member-side rules (their own referee, a testimony about themselves).
- **Proof:** `tests/solesuperadmin.test.php` has 41 checks. Forcing `solo()` to always false fails 12; always true fails 21; removing the kept member-desk guard fails 2. Related suites match HEAD; their earlier failures are unchanged.
- **HawkScan:** not run (HAWK_API_KEY unset).

## COI dashboard (ADR 0154)

- **What changed:**
  - The COI page opens on an Overview tab. It shows:
    - figures for the period against the one before;
    - 12 weeks of sessions held and attendance, as charts or a table;
    - what needs attention, most urgent first;
    - sortable, searchable tables of circles and Leads.
  - Circles can be downloaded as a CSV.
- **Staff actions:**
  - `coi_dashboard` (GET, management-only, reads only).
  - `coi_dashboard_export` (GET, management-only): written to the audit trail before any row is sent, with formula cells defused.
- **Privacy:** a Lead's rating shows only from 3 answers, as in the Lead's own view. "Not yet safe" answers are counted, never who gave them; the test checks that no member who answered is named.
- **Proof:** coidashboard has 20 checks. Each guard was broken in turn and 2 checks failed each time:
  - the rating hidden under 3 answers;
  - only marked attendance counted;
  - "not yet safe" listed as urgent;
  - the previous period kept apart;
  - the pools kept apart;
  - the export audited.

  One guard can't be seen in a test: leaving cancelled commitments out. Kept is worked out from kept and missed commitments only, so a cancelled one changes nothing either way.

  The page was checked in a browser in light and dark mode and at phone width (no overflow), with no page errors.
- **HawkScan:** not run (HAWK_API_KEY unset).

## Daily affirmation on WhatsApp (ADR 0155)

- **What changed:**
  - The daily affirmation goes on WhatsApp every day to members who chose WhatsApp, at every engagement level.
  - It is outside the weekly SMS/WhatsApp cap and does not count toward it.
  - Email and SMS keep their schedule and cap.
  - The Studio's levels table now says the cap covers the other messages.
- **Staff actions:** none new.
- **Proof:** the engage tests have 3 new checks; all 469 assertions pass. Each guard was broken in turn and 2 checks failed each time:
  - the cap skipped for the WhatsApp affirmation;
  - the affirmation not counted toward the cap;
  - WhatsApp sent on a quiet member's off day.

  engagelevels, engageaudit, membermessage and alignment also pass.
- **HawkScan:** not run (HAWK_API_KEY unset).

## Affirmation on by default, with the COI drive (ADR 0156)

- **What changed:**
  - The daily affirmation is on for every member who has not turned it off.
  - Members in no circle, and leading none, get a line asking them to join one. The message's link opens the COI page.
- **Staff actions:** none new.
- **Proof:** the engage tests have 473 assertions, all passing. Each rule was broken in turn and the tests failed each time:
  - the default switched off;
  - a member in a circle asked anyway;
  - the line left out of WhatsApp;
  - a member's "off" ignored.

  Four older engage test files set the old default so their counts hold. membermessage, alignment, circles, coidashboard, portal and docs pass.
- **HawkScan:** not run (HAWK_API_KEY unset).

## Personal join-a-circle line (ADR 0157)

- **What changed:**
  - The line in the daily affirmation for members in no circle names the member.
  - It offers a circle that fits their level and has seats, with its Lead, the seats left and when it meets.
  - It gives how many circles have room and how long they have been a member.
  - The circle and the wording change by day.
- **Staff actions:** none new.
- **Proof:** the engage tests have 476 assertions, all passing. Each rule was broken in turn and the tests failed each time:
  - a full circle offered;
  - the same words every day;
  - the Lead left out;
  - the member's name left out.
- **HawkScan:** not run (HAWK_API_KEY unset).

## Circle invitation copy and titles (ADR 0158)

- **What changed:**
  - The invitation names the member and the Lead with their titles.
  - It says what the circle gives, who is already in it and how few seats are left, with a hook from the member's own work.
  - It becomes the email subject, and its link opens the COI page.
- **Staff actions:** none new.
- **Proof:** the engage tests have 479 assertions, all passing. Each rule was broken in turn and the tests failed each time:
  - the Lead's title dropped;
  - the member's title dropped;
  - the subject not used;
  - the link not to the COI page.
- **HawkScan:** not run (HAWK_API_KEY unset).

## Circle invitation reworded (ADR 0158, revision)

- **What changed:** "your level" is removed, and the copy is warmer and more exciting.
- **Proof:** a new check fails if "level" appears in an invitation. Putting it back in failed 3 checks. Dropping the Lead's title failed 2. The engage tests pass: 480 assertions.
- **HawkScan:** not run (HAWK_API_KEY unset).

## Circle invitation tailored to the member (ADR 0159)

- **What changed:**
  - The opening fits the member: birthday week, new, or gone quiet.
  - The next step of their own goal is named.
  - Circles whose focus matches their goal, project or track are offered first.
- **Proof:** 5 new checks; the engage tests pass with 485 assertions. Each rule was broken in turn and the tests failed each time:
  - focus matching;
  - the goal step;
  - "missed you";
  - the name said only once.
- **HawkScan:** not run (HAWK_API_KEY unset).

## Circle invitation follows the holiday season (ADR 0160)

- **What changed:**
  - In the holiday, year-end and New Year seasons, the invitation opens with "Happy holidays" or "Happy New Year".
  - It adds a line about starting 2027 in a circle.
  - The subject starts with the same greeting.
- **Proof:** 4 new checks; the engage tests pass with 489 assertions. Each rule was broken in turn and the tests failed each time:
  - the festive line;
  - the New Year greeting;
  - "we've missed you" kept after the greeting.

  One check finds no religious words, and one finds no greeting after the season.
- **HawkScan:** not run (HAWK_API_KEY unset).

## Circle invitation: labelled link, playful tone (ADR 0160 amendment 1)

- **What changed:**
  - The WhatsApp link comes after "👉 Claim your seat:", or "👉 Ask for your place:" when no circle has room.
  - The email button matches.
  - The copy is more playful.
- **Proof:** 2 new checks; the engage tests pass with 491 assertions. Each rule was broken in turn and the tests failed each time:
  - the label dropped from the WhatsApp link;
  - the "full circles" label made the same as the "seat open" one.
- **HawkScan:** not run (HAWK_API_KEY unset).

## WhatsApp: no stop link; invitation first (ADR 0161)

- **What changed:**
  - No WhatsApp carries a stop link; the template's last line points members to their portal.
  - With the circle invitation, the greeting is in the title line, and the body goes news, then labelled link, then the day's affirmation.
  - The broadcast preview matches.
- **Proof:** the engage tests pass with 494 assertions; the stop-link checks were rewritten for the new rule. Each rule was broken in turn and the tests failed each time:
  - the stop link put back;
  - the affirmation before the link;
  - a long affirmation not cut;
  - the greeting said twice.
- **HawkScan:** not run (HAWK_API_KEY unset).

## Circle invitation: split, spaced out, measured (ADR 0162)

- **What changed:**
  - On an invitation day the WhatsApp carries only the invitation and its link.
  - Invitations go at most every 3 days, with a week's break after a tap, 30 days after two taps and 21 days after five unanswered.
  - Each invitation is logged (`coi_invites`, migration 0082), and its link is tagged `coi`.
  - The Studio COI Overview counts members invited, tapped, asked to join and now in a circle.
- **Found and fixed while testing:** a date bug, where going back N days moved forward instead.
- **Proof:** engage passes with 505 assertions and coidashboard with 25. Each rule was broken in turn and the tests failed each time:
  - the split undone;
  - invitations every day;
  - no break after a tap;
  - no rest after five;
  - the rhythm not used;
  - the link not tagged;
  - the other pool counted;
  - any tap counted;
  - requests made before the invitation counted.
- **HawkScan:** not run (HAWK_API_KEY unset).

## Circle invitation: "Claim my seat" button (ADR 0163)

- **What changed:**
  - A new template, `av_circle_seat`, with a URL button carrying the member's signed link, is added to the Studio's list for Meta.
  - It is used automatically once Meta approves it; until then the text link stays.
- **Proof:** engage passes with 513 assertions. Each rule was broken in turn and the tests failed each time:
  - the button used before approval;
  - the link left in the words;
  - the button not sent to Meta;
  - the button never used.
- **HawkScan:** not run (HAWK_API_KEY unset).

## COI links: /portal/coi did not exist (ADR 0162 amendment 1)

- **What changed:**
  - The invitation lands on `/portal/#find-a-circle`, and the accountability reminders on `/portal/#mentorship`.
  - Signed links already sent, and `/portal/coi` itself, forward there.
- **Proof:** engage passes with 517 assertions; accountability, circles, coiportal and portal also pass. Each fix was broken in turn and the tests failed each time:
  - the old address put back;
  - the forward for links already sent removed;
  - a reminder link reverted.
- **HawkScan:** not run (HAWK_API_KEY unset).

## WhatsApp: accepted is not delivered (ADR 0164)

- **What changed:**
  - A WhatsApp test from the Studio now checks with Kapso whether the message was delivered or refused, and gives Meta's code and what it means.
  - A new "Show failed WhatsApp messages" button lists recent refusals.
  - Both actions are management-only, POST and CSRF-checked, and audited. Numbers are masked.
- **Proof:** engagewadelivery passes with 15 assertions; engage, engagetemplates, engagesmart and engageaudit also pass. Each guard was broken in turn and a test failed each time:
  - the empty or over-long id refusal;
  - the not-set-up refusal;
  - the 404 "wait" answer;
  - the limit of 100;
  - the management-only listing;
  - the audit log.
- **HawkScan:** not run (HAWK_API_KEY unset).

## WhatsApp reaches every member with a number (ADR 0165)

- **What changed:**
  - WhatsApp now reads every phone format the profile form accepts.
  - It falls back to the number on the member's People record.
  - A new Studio count, "Show who WhatsApp can reach", is management-only, POST and audited, and returns counts only.
- **Proof:** engagewadelivery passes with 28 assertions; engage (545), engagetemplates, engagesmart, engageaudit, engagelevels and membersetup also pass. Each change was broken in turn and a test failed each time:
  - the "+234 0" fix;
  - the Nigerian number without its 0;
  - the foreign-number bound;
  - the People fallback;
  - the unreadable count;
  - the management-only listing.
- **Not fixed here:** profileadmin fails 3 assertions about two-person profile removal. It fails the same way without this change.
- **HawkScan:** not run (HAWK_API_KEY unset).

## WhatsApp for People-page members with no account (ADR 0166)

- **What changed:**
  - `EngageContacts` sends the daily affirmation and a birthday greeting to active People-page records that have a readable phone number and no account, one per number.
  - The send runs after the members, within the same limits and budget.
  - Every message carries a signed stop link. Stopping only happens on POST and is kept by number (migration 0083).
  - The reach count in the Studio includes these contacts.
- **Proof:** engagecontacts passes with 17 assertions; engage (561), engagewadelivery, engagetemplates, engagesmart, engageaudit, engagelevels and membersetup also pass. Each guard was broken in turn and a test failed each time:
  - the account-number exclusion;
  - the stopped-number exclusion;
  - one per number;
  - active only;
  - the signature check;
  - the 06:30 start;
  - the stop link in the message;
  - POST-only stopping.
- **Covered twice:** three guards are each backed by another check, so breaking one alone fails no test:
  - the account-email skip, which the account-number exclusion also covers;
  - the "already sent" check, which the retry check also covers;
  - the loop's budget break, which a budget check on each send also covers.
- **HawkScan:** not run (HAWK_API_KEY unset).

## Members post their own meetings; the connector returns to Claude (ADR 0167)

- **What changed:**
  - `oauth/authorize.php` hands back to Claude with a page instead of a 302, because the site's CSP `form-action` blocked the redirect after "Allow access".
  - `MeetingDiary::canWrite` and `canWorkOn` let any verified member post meetings and work on the ones they posted.
  - Attendance a member records is kept but not counted until the secretariat records it.
  - Members search by name only, with no emails.
  - Members read the meetings they posted.
- **Proof:** meetingdiary passes with 120 assertions; meetingfolders (57), mcphost (34), meetings (42) and cacmeetings (19) also pass. Each guard was broken in turn and a test failed each time:
  - verified org member;
  - own-meeting only;
  - not counted;
  - no emails;
  - addendum ownership;
  - reading own meeting, one-by-one and in lists;
  - the page instead of the redirect.
- **HawkScan:** not run (HAWK_API_KEY unset).
- **Amendment (any @afrovanguard.org.ng address may post):** meetingdiary passes with 123 assertions. A test proves that a new org address, not a verified member, may post; an unconfirmed one may not; a declined one may not. Each guard was broken in turn and a test failed each time. HawkScan was not run (HAWK_API_KEY unset).

## A template Meta already has is not a failure (ADR 0168)

- **What changed:** when Meta says it already holds a template in English, "Send all templates to Meta" now records Meta's own status for it instead of showing "Not sent".
- **Proof:** engagetemplates passes with 55 assertions. Disabling the check makes 2 of them fail.
- **HawkScan:** not run (HAWK_API_KEY unset).
- **Amendment (reason column):** the Last 30 days table shows each row's commonest failure reason. engage passes with 565 assertions; blanking the reason makes the test fail. HawkScan was not run (HAWK_API_KEY unset).

## Member mail through Apps Script; Kapso's monthly use (ADR 0169)

- **What changed:**
  - Bulk mail may take Apps Script while its allowance is above `AV_GAS_BULK_RESERVE` (default 100).
  - The new Studio button "Show this month's WhatsApp use" (`engage_wa_usage`) is management-only, POST-only and audited.
- **Proof:** these all pass:
  - appsscriptmail (99): the plan, the reserve, a stale count, gas carrying an announcement, and the refusal at the reserve;
  - engagewadelivery (33): month only, paging, counts, masking, a refused key, and nothing sent when not set up;
  - engage (570), mailer (14), settings (172), engagetemplates (55).
  Breaking the reserve check, the allowance note, the month filter and the not-set-up guard each made tests fail.
- **HawkScan:** not run (HAWK_API_KEY unset).

## WhatsApp straight to Meta (ADR 0170)

- **What changed:**
  - `AV_WA_PROVIDER=meta` sends through `graph.facebook.com` with a System User token.
  - New `integrations/whatsapp.php` takes Meta's delivery reports, signed with the app secret, into `wa_events` (migration 0084).
  - The Studio's delivery, failures and usage checks read that record under `meta`. No new staff action.
- **Proof:** whatsappmeta (27) passes. It covers both providers' addresses and keys; no call without a token; the handshake refusals (wrong token, unset token, unsafe challenge); the report refusals (unsigned, wrong key, altered body, no secret, another number); masking; delivery, failures and usage. Breaking each of the 8 guards (signature, secret, number filter, unset verify token, challenge, auth header, readiness, masking) made tests fail. These also pass: engagewadelivery (33), engagetemplates (55), engage (570), settings (172), appsscriptmail (99), migrate (37).
- **HawkScan:** not run (HAWK_API_KEY unset).
