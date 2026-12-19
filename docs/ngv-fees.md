# NGV · Fees, dues, fines, damage and receipts

What a NextGen Vanguard participant owes, what has been received, who decided
each of those things, and what the participant has been told.

## Why this exists

NGV already recorded payments: an append-only `ngv_payments` table, and a
`feeStatus()` that compared what had arrived against two constants in
`lib/NgvMember.php`. That answered exactly one question — "has this person paid
this month?" — and got several things wrong on the way:

- **Nothing was ever charged.** There was no record of an obligation, only of
  money arriving, so "outstanding" was an inference rather than a fact. Nobody
  could be shown what they owed, or why.
- **The figures were duplicated.** `MEMBERSHIP_YEARLY = 10000` sat in PHP while
  `/academy/ngv/` advertised "₦10,000 / year" from an admin-editable document.
  Edit the page and the ledger silently kept charging the old number — which is
  how somebody ends up holding a receipt that disagrees with the website.
- **There was no fine, no waiver, no arrears list, no reminder and no audit
  trail.** Voiding a payment took one click, no reason, and nobody's name.

`lib/NgvLedger.php` is the ledger those gaps needed. It is modelled on the NGG
fees subsystem (`api/_lib/domain/fees.php` in the nextgengen repo) and departs
from it wherever NGV is a different programme — every departure is listed under
[What NGV does differently](#what-ngv-does-differently-from-ngg).

## A ledger, not a payment processor

The ledger itself takes no money. It records what is owed and what arrived.
Money reaches it three ways, and no card data is ever held here:

- **Online, by the participant** (`academy/ngv/pay.php`, Paystack). The amount
  recorded is the provider's own answer, fetched server-side, never the form's.
- **A receipt the participant or the office uploads** (`portal/offline-payment.php`,
  the console, the fines desk, and the registration desk's membership fee). It is
  read and checked, then **another admin confirms the money arrived** before it is
  credited (`lib/OfflinePayments`). There is no setting to credit on the checks
  alone, and nobody confirms a payment they recorded or that is their own.
- **Nothing else.** A typed figure is never credited.

```
        the public page                          the ledger
  /academy/ngv/  (Studio-editable)
    fees[]  "₦10,000 / year" ──┐
    fees[]  "₦1,000 / month" ──┼─▶ amounts() ─▶ accrual ──▶ ngv_charges
    plans[] "₦240,000"      ───┘   (pinnable)      ▲             │
                                                   │             │
                    staff: fine · adjustment · training schedule │
                                                                 ▼
   staff console ─ payment / waiver / write-off ─▶ ngv_payments ─▶ account()
                                     payment ──▶ receipt (derived, emailed)
   members.php                                                       │
       ▲          ngv_damages ─ charged ─▶ fine ─▶ ngv_charges        │
       │               │  ▲                                          ▼
       │        status email                          ┌──── member dashboard
       │               ▼  │                           ├──── arrears list
       │          the participant ── reports damage ──┤
       └──── ngv_fee_requests ◀── "I need consideration this month"
                    │                                 ├──── reminders   (owing only)
                    └── answer, written back ─────────┴──── statements  (everyone)
```

## The four charges

| kind | cadence | posted by | page label |
|---|---|---|---|
| `membership` | yearly, while enrolled | accrual | Membership fee |
| `commitment` | monthly, while enrolled | accrual | Commitment fee |
| `programme` | the agreed instalment schedule | **staff** agree it; accrual walks it | the plans table |
| `fine` | staff, with a reason; a damage record; or **the gate** (late, absent, no card) once leadership sets a figure for it | staff · damage · `GateAttendance` | — |

…plus `adjustment`, for the correction that is neither a fine nor a mistake
worth erasing. Credits are `payment`, `waiver` and `writeoff`.

## Six decisions, not implementation details

**1. The amounts are read off the public page.** `NgvLedger::amounts()` parses
the live `Ngv` content — the fee rows by *name* (so reordering them on the page
cannot swap the yearly and the monthly charge) and each plan's price. An admin
who needs a figure the page cannot express pins it in the settings, and every
amount reports its `source` — `page`, `pinned` or `fallback` — so the console
shows where a number came from rather than asserting it.

**2. The training fee is agreed with the participant, not accrued from their
plan — and it has a shape.** Two problems, one answer.

A participant names a plan when they apply, and staff set it on enrolment —
the dashboard shows it read-only. If accrual priced from the plan alone, a school leaver clicking "Full Programme" out of curiosity would give
themselves a ₦240,000 debt and the ledger would be right to insist on it.

And ₦240,000 posted as one charge is a wall: the dashboard reads ₦240,000
outstanding from the first day to the last, the arrears list pins that person to
the top, and a reminder quotes a figure nobody could pay this month. That is not
information — it is the same fact, shouted every fortnight.

So the fee is a **commitment**: a total, a start month, and a number of monthly
instalments (default 12; "in full" is one instalment of the same machinery).
Staff agree it once, prefilled from the plan catalogue; each instalment then
becomes an ordinary charge as its month arrives, through the same idempotent
accrual as everything else. What the participant sees is "instalment 4 of 12,
₦20,000, this month" — and an account of ₦27,000, not ₦247,000.

`training_total` is **frozen** when the commitment is made. A later edit to the
plan price on the public page changes what the next person is quoted and moves
nothing for somebody already paying; the remainder of an uneven division rides
on the **last** instalment, because a bigger opening bill is exactly backwards
for somebody deciding whether they can start at all.

Stopping a schedule halts future instalments and keeps the past — somebody who
paid four instalments and left paid four instalments. Whether the unpaid ones
should still be asked for is a separate decision with its own name: waive it, or
write it off. `trainingAuto` lets an organisation skip the agreeing step; it
ships **off**, and even then it starts a schedule rather than posting a lump
sum.

**3. Switching fees on does not back-charge history.** `accrueFrom` is stamped
with the month the ledger is first enabled and no charge is posted for a period
beginning before it. Without it, the first cron tick after this shipped would
have handed every existing participant a year of arrears nobody had discussed
with them. Back-dating is possible and is an explicit edit.

**4. Payments are allocated to a line, and paying ahead never hides arrears.**
This is NGV's own idea, kept from the code that preceded the ledger and *not*
taken from NGG, which nets one account-wide total. `payable` is the sum of the
per-line shortfalls; a surplus on a settled line is reported as `paidAhead`
instead of quietly cancelling something else out. "Square on membership, two
months behind on commitment" is actionable where "you owe ₦2,000" is a number
somebody has to come and ask about.

A credit with no line — every payment recorded before this ledger existed, and
any payment staff genuinely cannot allocate — goes to an unallocated pool that
reduces the account rather than a line.

**5. "No one is turned away for lack" is on the page, so the ledger can act on
it — and the participant can start the conversation.** Two halves.

`waive()` is a first-class operation: it keeps the charge visible and records who
set it aside and why. Voiding says "that charge should never have existed",
which is a different and usually untrue thing; a ledger that can only void loses
the reason the moment somebody edits history to be kind. Waivers are clamped to
what is actually outstanding, and what a waiver settled is never reported back
to the participant as money they paid. `writeOff()` is the same arithmetic and a
different sentence — the programme has stopped carrying the balance — so it is
stored as its own kind.

Staff are emailed when somebody writes in, and when a participant reports damage
themselves. A queue on a console nobody opened this week is not a queue, it is a
drawer — and somebody who wrote "I cannot pay this month" and heard nothing for
nine days has been taught that asking does not work, which is the exact failure
the channel exists to prevent. The alert goes to the **admin role list** rather
than a configured address, so it follows whoever actually administers the site
instead of an inbox nobody checks after a handover, and it carries no message
body: staff should answer on the console where the account is in front of them.

The page also says to "speak to your track lead or send a letter requesting
consideration". A dashboard that repeats that and offers nothing makes the
promise a dead end: the person who most needs it is the one least likely to walk
up to staff and start the conversation, and "send a letter" is a real barrier to
a nineteen-year-old who is already embarrassed. So a participant can raise a
**request** — "I need consideration this month" or "a figure here looks wrong" —
from their own account card. It is a message, never a decision: nothing they
write moves a figure. Staff see the queue **above** the arrears list, because
somebody who wrote to say they cannot pay is not a debtor to chase, and the
answer is written back to them in-app. Answering with nothing is refused; a
request that disappears teaches somebody that asking does not work, and next
time they stop coming instead. One open request at a time — a second does not
get anybody helped faster, it buries the first.

**6. Nothing on a cron path can change an amount.** NGG uprates its figures on a
schedule because they live in a settings row nobody looks at. NGV's live on a
public page an admin edits by hand, and a cron that rewrote it would change what
the programme advertises without anyone deciding to. Instead `reviewDue()` says
out loud, at most once a month, that the amounts have gone a year unreviewed —
and a human goes and looks.

## The programme fee (from 29 Oct 2026)

`lib/NgvProgrammeFee.php`. Replaces the training-fee instalments for everybody who
registers from now on; a participant already on an instalment schedule keeps it
(their row has no `prog_basis`, and the old path runs for them unchanged).

It works the way NGG's training fee was meant to: **the place is given, and the
participant works the cost off through the internship half of the year.** Nobody
is asked for it while they are on the programme; it is written off (a ledger
`writeoff` on the `programme` line) when they finish; what is left becomes owed
only if they **withdraw**.

| setting | default | |
|---|---|---|
| `programmeBasis` | `total` | `total` (one charge for the year), `session` (per term their CACENTRE runs), `day` (per day it meets), `week` (per week it meets) |
| `programmeRate` | null | null = the year's total read off the page's plan (₦240,000); pinned otherwise. Required for the three per-unit bases |
| `trainingMonths` / `internshipMonths` | 6 / 6 | the two halves of the year |

Each participant's basis, rate, start day, half lengths and MoU version are
**frozen at registration** (`freeze()`), so a settings edit changes the next MoU
and nothing else.

What an audit of NGG's fee found, and how this differs:

| NGG (as found) | NGV |
|---|---|
| ₦75,000 per session came to ₦450,000 or ₦375,000 by join date | a fixed total by default; per-unit bases are explicit |
| switching basis kept the rate (₦75,000 a session → ₦75,000 a day, ₦5.25m) | a basis switch is refused unless a new rate comes with it |
| phase lengths re-read from today's settings — editing rewrote everyone | frozen per participant |
| a leaver kept working it off by the calendar | worked off only on **active** days (`ngv_status_log`); a pause or withdrawal stops it and the time is never credited back |
| what a leaver owed never became payable | on withdrawal the remainder is `due` and in `payable` |
| the notional fee counted against the ceiling, stopping real dues | excluded from `shortfall`, `payable`, the ceiling, reminders and arrears while they are on the programme |

Units on the `day`/`week` bases are only for days the participant was active and
their centre meets (`GateAttendance::isProgrammeDayFor`); a `session` is charged
for a term that starts in the training half while they were active.

The two half-year plans ("Training Only", "Internship Only") were retired: the
page offers one plan, and a stored copy that still lists them is mended on read
(`Ngv::RETIRED_PLANS`), as is the membership fee's mention of a uniform NGV does
not issue.

## Damage

`lib/NgvDamage.php`. A damage report is an **incident**, not a charge.

Before it, the only way to record damage was a fine with reason `equipment` and
a note. That collapses three separate facts into one row:

| | |
|---|---|
| what happened, and when | a laptop screen cracked on 2 September |
| what it turned out to cost | ₦45,000, from a repairer, eight days later |
| what is being asked for | ₦15,000, agreed with them — or nothing at all |

Those are different numbers and they arrive days apart. A fine posted on the day
has to guess the cost; a fine posted when the quote lands loses the date it
happened; and one `charged` figure cannot say that the programme decided to
carry two thirds of it. So the incident is recorded first and **costs nothing**,
and a charge — if there is ever one — is a later, separate, audited decision
that the record points at by `entry_id`.

### The status is the product

| status | what it means | what is on the account |
|---|---|---|
| `reported` | it happened | nothing — not even priced |
| `assessing` | somebody is finding out what it costs | nothing |
| `charged` | an amount has been agreed | a `fine` with reason `equipment` |
| `waived` | assessed, and the programme is not asking | nothing (any charge is waived too) |
| `closed` | nothing owed — wear and tear, not their fault, already fixed | nothing |

**Every move emails the participant, and the first email matters most.** The
natural fear on hearing "damage to a laptop has been recorded" is a bill, and
the worst possible figure. So that email says in as many words that nothing has
been charged, that the cost is not yet known, and that they will be told what it
is before anything reaches their account. A process nobody can see is
indistinguishable from a threat.

Only real transitions send: re-saving the same status, or correcting a typo in an
assessment, does not send a second letter. `notify` turns the emails off per
record, for the case where the conversation is already happening face to face.

### Four decisions worth arguing with

**The charged figure has to be typed.** It is *not* defaulted to the assessed
cost — not even when they are the same number. Billing a nineteen-year-old the
full retail price of a laptop screen is a decision, and a decision that happens
by leaving a box empty is one nobody made. `totals()['absorbed']` is
`assessed − charged` across the programme, named for what it is: a programme that
never absorbs anything is a programme charging young people retail for accidents.

**The charge is an ordinary fine.** Not a private damage balance. It lands on
the fines line of their account, carries reason `equipment`, and is voided,
waived and reported by exactly the same paths as every other charge. A second
one is refused — the money moves once.

**Waiving a charged record settles the charge.** Otherwise the account keeps
asking for money the programme has just said it is not asking for, which is the
single most corrosive thing a ledger can do.

**A participant can report their own, and the record says so.** This is a
leadership programme: somebody who breaks something and says so has done the
thing the programme exists to teach, and a system whose only path is "staff
notice" quietly teaches the opposite. The console shows it as a credit —
*told us themselves* — not a confession.

An assessment that has had no update in 14 days is a stalled process, and the
person waiting on it has no way to chase. `NgvDamage::noteStale()` runs on the
cron and says so on their behalf.

### Photos

A cracked screen is a thing you photograph, and a description is a poor stand-in
when somebody disputes what happened. Up to three images per record, through
`Storage::put` — so they land on Cloudinary where it is configured and in
`uploads/` where it is not, the same path every other image on the site takes.

The type is decided by the file's own bytes via `Storage::mime()`, never by the
name or the browser's claimed type: both are attacker-supplied, and a PHP file
named `.jpg` landing in a web-served directory is the reason this matters. A
test uploads exactly that and asserts it is refused.

A participant can attach a photo **while reporting**, in one step — somebody
reporting damage from a phone should not have to submit, wait for a reload, and
then find an attach button. If the picture fails to upload the report is still
saved and the failure is reported as a note, because losing what somebody typed
because their connection dropped a 4MB JPEG teaches them not to bother next
time. Members may attach only to their own record, and only while it is open;
staff may attach to a closed one too, since evidence often turns up after the
fact and the file should be able to hold it.

## Receipts

A coordinator takes ₦5,000 in cash, types it into the console, and the payer
walks away with nothing. A transfer at least leaves a bank record on their side;
cash leaves them with no evidence at all, and the only copy of the fact lives in
a database they cannot read. Being asked to trust that a payment was recorded is
exactly the thing a ledger exists to remove.

**There is no receipts table.** A receipt is not a new entity — it *is* the
payment row, viewed a certain way, and a second table holding a copy of the
amount and the date is a second place for those to be wrong. Nothing is stored
that can be derived:

| | |
|---|---|
| the number | from the row id and its year — `NGV/2026/000042` |
| the code | an HMAC of the row id — `NGVR-A1B2C3D4E5` |
| cancelled | the payment row already says so |

Only `receipt_at` — when one was last emailed — is a real column, because that
is the one fact the payment row does not already contain.

**The number is the row id**, not a separate counter. A counter needs a table, a
lock, and a story about gaps, and it can hand two staff members the same number
on a Monday morning. The autoincrement id is already unique and monotonic on
every engine NGV runs on, so a receipt number can never point at the wrong
payment or at no payment.

**Verification is the certificate pattern**, deliberately: `receipt.php?id&c`,
an HMAC compared with `hash_equals`, and a failure state that reveals nothing —
not even whether that id exists. Anyone holding the link can check the receipt
is genuine without an account.

The page shows **one payment**: amount, what it was for, when, and to whom. Not
the balance, not the arrears, not the other payments, not any fine. Anybody with
the link sees the whole page — a guardian, a bank, a landlord being shown proof
of enrolment — and what somebody still owes is nobody's business but theirs.
There is no PDF library: the print stylesheet is the deliverable, which is also
the only thing that installs cleanly on shared cPanel.

**Voiding is the case that matters.** A payment entered twice gets voided, and
somebody is holding a receipt for money no longer on their account. Silence is
worse than never issuing one: they believe they have paid, and find out when a
reminder arrives. So a voided payment's receipt renders **cancelled** rather
than "not verified" — it was real, and then it was reversed — and voiding emails
them to say so. An *unsent* receipt sends no cancellation; there is nothing to
correct.

Only `payment` credits get one. A waiver is the programme deciding not to ask,
and receipting it would tell somebody they had paid money they never handed
over. The email can be suppressed per payment (`receipt => false`) for the one
case that needs it — staff typing in a backlog, where forty emails at once is a
fault, not a feature. The receipt still exists; only the letter is held.

### Back-filling the ones that predate this

Payments recorded before receipts existed already have numbers and links —
nothing needs generating. What was missing was a way to send them without
pressing a button per payment.

**One digest per person, not one email per payment.** This is the whole design.
Somebody eighteen months in has a membership payment and a dozen commitments
behind them; receipting those individually lands thirteen emails in their inbox
inside a second — the exact fault the suppress switch exists to avoid, committed
at roster scale. The likely reading of thirteen unexpected emails about money is
not "how organised" but "something has gone wrong with my account". So the
back-fill sends one message per participant listing every receipt with its link,
and says in the second line that nothing has changed and nothing is being asked
for.

**The queue is a column, not a cursor.** "Un-receipted" is `receipt_at = ''`,
which makes the run resumable by construction: interrupt it, press again, and it
picks up exactly what it did not finish. No offset to store, nothing to reset,
and no way to skip somebody by losing a position.

Voided payments are excluded — back-filling a cancelled receipt is pure
confusion about money no longer owed. Participants with no address are counted
separately and **not** stamped, so adding an address later brings them back into
the queue instead of losing them behind a "done" flag. The preview names who is
about to hear from the programme about money after months of silence.

## Statements are not reminders

Conflating them was the gap. A **reminder** chases money: it only goes to
somebody who owes, it is gated on a cadence, and it exists to produce a payment.
Which meant a participant who was square with the programme — or waived, or
three instalments into a schedule and exactly on track — could never be told any
of that. The only letter the system could send was a demand.

A **statement** says where you stand: every fee line including the settled ones,
the training instalments month by month, **each fine with the reason it was
issued and the date**, anything set aside, anything paid ahead, and every damage
report with its status. It goes to anybody, owing or not.

A fines *total* is the one figure on an account nobody accepts — "₦17,000 of
fines" starts an argument that "late arrival, 12 August · ₦2,000" settles. That
is why the statement itemises them.

Staff send statements per person or across the cohort; the batch run is
deliberately **not** cadence-gated, because a statement run is somebody choosing
to tell the cohort where they stand and a "too soon" skip would silently drop
people from a run staff believe went out. A participant can also ask for their
own from their dashboard — rate-limited to one a day so a nervous tap on the
button four times does not send four letters. That self-service path is the
point: the answer arrives without anybody having to start a conversation about
money in a corridor.

## Watching the training fee

The participant watches their own training fee month by month on the
dashboard. Staff have the same watch, for everybody at once: **Training fees**
on the console (`/academy/ngv/members.php#training`, linked from the top bar).

One row per participant with an agreed schedule — and per participant whose
schedule was **stopped** with charges still on the account, because those are
still owed or still need a decision. Each row: the total, how many instalments
are charged, what has been **received** (and, separately, what was waived or
written off — never called money received), what is **charged and unpaid** and
how many instalments that is, and the **next** instalment (marked *not yet
posted* when its month has arrived and the next ledger run will add it). Tiles
above the table total the same columns for what is shown.

Payments count against the **oldest instalment first**, the way the
participant reads it: ₦30,000 against three ₦20,000 instalments leaves one
behind, not three. Filters (everybody, behind, running, complete, stopped),
search and sort ride in the query string (`tf`, `tq`, `ts`), so a filtered view
is a link one coordinator can send another; an unknown value falls back to the
default. `NgvLedger::trainingWatch()` builds it in three queries however long
the roster is.

On one person's record, **Training fee** now lists the months the way their
dashboard does — month, amount, and charged / due at the next run / to come —
under a paid-so-far bar, instead of numbered dots.

## Safety rails

- **Idempotent accrual.** `UNIQUE (member_id, kind, period)` on `ngv_charges`,
  plus a check-then-insert-ignore in `postCharge()`. A cron that overlaps a
  staff button cannot charge August twice.
- **A ceiling.** `balanceCap` (₦500,000 by default) stops the *accrual*, not a
  staff decision — the cap exists to stop an unattended process running somebody
  into a number nobody will pay, not to overrule the person standing in front of
  them. A fine posted past the ceiling succeeds and the response says it did.
- **Bounded batches.** Every sweep has a limit: accrual, the reminder run, the
  candidate scan, the arrears page and the lookup.
- **The sweeps group in SQL.** `NgvLedger::sweep()` answers "who is behind" for
  the whole roster in four queries. Building a balance per head is three round
  trips each, so a roster of three hundred cost nine hundred queries — the
  difference between a page that loads and a page nobody opens. The arithmetic
  lives once, in `reduce()`, which takes individual rows or pre-summed groups
  interchangeably: two copies of that sum is how an arrears list comes to
  disagree with the account it links to.
- **A reminder cadence floor** of 7 days, enforced on save rather than in the
  form, plus a per-participant off switch. Anything tighter is how a programme
  gets its sender blocked and its people to stop reading anything it sends.
- **Everything mutating is audited** under `AdminAudit`'s `ngv` area, with the
  amount and the reason in the detail.
- **Outbound mail has a kill switch.** `AV_MAIL_DISABLED=1` (env or constant)
  suppresses every send process-wide and reports failure rather than pretending
  to deliver. Receipts made this necessary: a staging or restored copy of the
  site carries the databases with it, so the first payment somebody records
  would email a real participant from a server nobody meant to be live. The test
  suite sets it too.
- **Money gates one thing, and only when leadership switches it on: the gate.**
  With `gate.block_overdue_days` set, a fine unpaid for longer than that is a
  reason the gate refuses check-in; the door is told only "Not admitted today.
  Please see the office." It is off (0) by default. Nothing else is gated: no
  balance reaches the public NGV page, the certificate page or the registration
  page, and somebody who owes is certified like anybody else.
  `tests/ngvledger.test.php` shows this by certifying a participant who owes and
  rendering their certificate page; `tests/ngvdamage.test.php` keeps damage off
  the public pages; the gate's rule is in `tests/gateattendance.test.php`.
- **Money arrives with its receipt, never as a typed figure.** Every payment
  on this ledger that did not come through the gateway goes through
  `lib/OfflinePayments`: the receipt, transfer slip or bank alert is uploaded,
  read, and checked in code against the claim — amount, payee, date,
  reference, reuse, signs of editing, legibility — and credited only if it
  passes. One that fails is HELD with its reasons, not lost. The fines desk
  (`academy/ngv/fines.php` → `NgvFines::payOne`) was the last place that still
  credited whatever figure was typed into a prompt; it does not any more, and
  the JSON `pay` action it used answers `evidence_required`. A fine can be
  issued to any Afrovanguard member, NGV or not, so an offline payment for
  `purpose: ngv` is accepted from a participant **or** from anybody carrying a
  charge on this ledger.
- **Nobody settles their own account.** `NgvLedger::selfDealing()` refuses a
  waiver, a write-off or a void where the actor is the member the row is
  about; `NgvFines::payOne()` refuses the same for a payment, and
  `OfflinePayments::submit()` refuses a staff-recorded payment into the
  recorder's own account (their own goes in from the portal, where it is
  checked identically). At the other end, `OfflinePayments::override()` — the
  Super Admin's way through when the reader is down — refuses an approver who
  submitted the payment or is the payer, and recomputes the "this receipt has
  already credited money" check instead of reading back a verdict that, when
  the reader failed, had never been computed at all. A `byUid` of 0 is the
  system (the nightly sweep, the gate voiding a fine it mis-issued, the credit
  path inside OfflinePayments) and is not caught; the appeals sponsorship
  sweep is deliberately outside the rule, because dropping the operator out of
  a list of everyone who owes would quietly under-allocate the appeal.
- **The member side reads and says; it never prices.** A participant can report
  damage, raise a request and ask for a statement. Every path that moves a
  figure — charge, waive, void, assess, agree a training fee — is staff-only,
  and both test files assert the dashboard source contains none of them.

## The end-to-end audit

Everything above was audited as a whole once it was built, with two adversarial
probe scripts rather than by re-reading the code: one for the arithmetic (money
edge cases, instalment sums that do not divide, cross-member isolation, orphan
rows, a plan deleted under a live schedule, the cap, repeat accrual, corrupt
settings) and one for what a single determined participant can make the system
do. The first found nothing. The second found six things, all now fixed and all
pinned by `tests/ngvaudit.test.php`, which is organised in the same order.

**1. One member could page every admin, without limit.** The dashboard allows
sixty writes per ten minutes and each self-reported damage record emailed every
administrator. Two admins is a hundred and twenty emails in one sitting — enough
to spend a shared host's daily mail quota and take the whole site's outbound mail
down, which is a denial of service against everybody else's password resets.
The fix throttles the *alert*, not the record: `NgvDamage::report()` pages staff
only when this is the participant's first open incident. The records stay
unlimited on purpose — somebody who has already reported a cracked screen must
still be able to report a lost charger — and the throttle re-arms the moment
staff clear the queue, so it suppresses a pile-on rather than silencing anybody.
`openCountFor()` fails to 99 on a database error: a broken count must not open
the floodgates.

**2. A participant could self-select a plan the admin had switched off**, and
then be priced by it. `Ngv::activePlans()` already filtered the public page, but
the domain never consulted it, so a stale form or a hand-written POST set any
string. `validPlan()` now checks the published names.

Two distinctions turned out to matter here, and both were wrong at first:

- The **catalogue still prices a retired plan** while the **console stops
  offering it**. Filtering both would have silently stopped the instalments of
  anybody already enrolled on the plan at the price they had agreed to pay.
  `planCatalogue()` keeps everything; `planOptions()` is the filtered offer.
- **Refusing a value means leaving the stored one alone**, not blanking it. The
  first fix returned `''` for an unrecognised plan, which is the same value as
  "no plan" — so a stale form would have quietly cleared the field that prices
  the training fee. `validPlan()` and `validTrack()` now return `null` for
  "refuse", `''` only for a deliberate empty choice, and every caller skips the
  column rather than writing over it.

**3. `certificate.php` was the weaker of two identical doors.** It verifies a
public HMAC bearer link exactly as `receipt.php` does, but had neither its
sibling's rate limit on failed verifications nor its `no-store` and
`no-referrer` headers — so it was simply where somebody would go to grind
signatures. It now matches, including the part that matters: only *failures*
count against the bucket, because throttling valid reads would lock a cohort out
of its own certificates on results day.

**4. A negative balance cap became "no ceiling".** Zero means no ceiling, and
the sanitiser clamped negatives to zero — so a slipped minus sign removed
exactly the protection it was aimed at. A negative figure now keeps the current
ceiling; somebody who genuinely wants none types 0.

**5. Repeat applications each opened a row.** One address submitting the form
twenty-one times produced twenty-one entries for staff to review. A resubmission
now updates the existing undecided application instead. Dedupe is deliberately
narrow: only an application still `new` or `reviewing` absorbs a repeat, a
decided one leaves a genuine re-approach visible as its own row, and a shorter
resubmission never blanks a field the first one filled.

**6. `rosterCount()` fetched up to a thousand full rows** — each carrying the
page's correlated subqueries — to return a single integer. It is now a
`SELECT COUNT(*)` built from the same `WHERE` construction as `roster()`, which
is the part that has to stay true: a count that disagrees with its page
paginates into pages that are not there.

Three further probe assertions fired and were *wrong* — they measured the
return value where the behaviour was in the rows, and treated two deliberate
designs as faults. They are recorded here because the corrected versions are
what `tests/ngvaudit.test.php` asserts: count the rows, not what the function
handed back; unlimited records with a throttled alert is the design; and a
catalogue that still prices a retired plan is the design.

## Only the enrolled accrue

An applicant has not started; somebody paused, withdrawn or completed has
stopped. Charging either is charging for a place nobody is taking up, so
accrual skips any participant whose status is not `active` and says which
reason it skipped for.

## Where it lives

| | |
|---|---|
| Domain | `lib/NgvLedger.php` (money) · `lib/NgvDamage.php` (incidents) |
| Schema | `lib/NgvDb.php` — `ngv_charges`, `ngv_fee_requests`, `ngv_damages` (new), `ngv_payments` and `ngv_participants` (extended) |
| Staff console | `/academy/ngv/members.php` |
| Member view | `/academy/ngv/dashboard.php` — read-only, always |
| Receipt | `/academy/ngv/receipt.php?id&c` — public, HMAC-verified, printable |
| Uploads | `Storage::put(…, 'image', 'ngv-damage')` — Cloudinary, else `uploads/ngv-damage/` |
| Cron | `NgvLedger::cronTick()` from `tasks/cron.php` — accrue, remind, review nudge, stalled-assessment nudge |
| Settings | `app_meta` key `ngv_fees` |
| Certificate | `/academy/ngv/certificate.php?id&c` — same public bearer-link posture as the receipt |
| Tests | `tests/ngvledger.test.php`, `tests/ngvdamage.test.php`, `tests/ngvreceipt.test.php`, `tests/ngvmanage.test.php`, `tests/ngvaudit.test.php`, plus the NGV rows in `tests/drift.test.php` |

`lib/NgvMember.php` keeps `recordPayment()`, `payments()`, `feeStatus()` and
`account()` as thin pass-throughs, so nothing that called them had to change.

### Two tables, not one signed table

The accrual's safety property lives in a unique index that credits cannot share
— two payments in one month are two real events. NGV also has no migration
runner that could backfill a discriminator column onto the payment rows already
deployed. Separate tables give each side the constraint it needs and cost one
union in the domain layer.

`kind` and `period` are declared `VARCHAR`, not `TEXT`: MySQL cannot index a
`TEXT` column without a prefix length, and declared `TEXT` the unique index is
silently dropped there by `execSchema()`'s benign-error path — the accrual would
quietly lose its idempotency on exactly one engine.

One trap remains in the same function, and it is asserted rather than
remembered: **no comment in `NgvDb::ddl()` may contain a semicolon** — the DDL is
split into statements by exploding on it, so a semicolon in prose cuts a `CREATE`
in half and both halves fail silently down the benign-error path.

The other two are gone structurally. `ddl()` used to be one double-quoted string,
so a `"` anywhere in the SQL *or its comments* ended it and a `$` interpolated —
both things you write without thinking when describing a schema, and both of
which broke it in practice, three times. It is a `<<<'SQL'` nowdoc now, which
takes the text verbatim. `drift.test.php` pins both facts.

## Rolling it out

1. Open **/academy/ngv/members.php → Fees & dues**. Check the three amounts and
   where each says it came from.
2. Set **Charge nothing before** to the month you are starting from. It is
   pre-filled with the month you switch fees on, which is almost always right.
3. Tick **Charge membership and monthly commitment** and save.
4. Press **Run accrual** once and read what it says it did.
5. For anybody on a paid plan, open their record and **agree the training fee**
   — the total is prefilled from their plan; pick how many months to spread it
   over. Nothing is charged beyond the instalments whose month has arrived.
6. Leave reminders off until the first accrual looks right. Then turn them on
   and use **Preview** before **Send them** — a message to sixty people cannot
   be recalled, and the preview names every exclusion and accounts for everybody
   on the roster.
7. Once the figures are right, **send statements** to the cohort. That is the
   letter that tells everybody where they stand, including the people who owe
   nothing — and it is the one worth sending first, before anybody is chased.

Existing `ngv_payments` rows need no migration: the additive schema sync gives
them `credit_kind = 'payment'`, which is what they are.

## What NGV does differently from NGG

| | NGG | NGV |
|---|---|---|
| monthly charge | "dues" | "commitment" — the page's own word |
| training fee | per programme session, accrued | per plan, **agreed with the participant** as monthly instalments |
| earn-off | written down as the member serves | **none** — Phase 2 is a *paid* internship with weekly stipends, so writing the fee down as well would be paying twice. Where a fee should not be collected, that is a waiver |
| who is chased | the child's guardian | the participant — NGV members are adults with accounts here, so a reminder goes in-app as well as by email |
| hardship | the coordinator notices, or nobody does | the participant can **ask**, from their own dashboard, and gets a written answer back |
| damage | a fine with reason `equipment` and a note | an **incident record** with its own status, emailed at every step; the fine is one possible outcome |
| letters | reminders only, to people who owe | reminders, **statements** (to anybody, including somebody who owes nothing) and **receipts** (per payment, verifiable by a third party) |
| amounts | admin settings | read off the public page, pinnable |
| price rises | automatic uprate, proposed then applied | no uprate; a review nudge only |
| allocation | one netted account total | per fee line, with `paidAhead` reported |
| rollout | greenfield | `accrueFrom` guard, because NGV has history |

## Registration day: where the fee is frozen (from 29 Oct 2026)

Nobody becomes a vanguard online. The applicant applies (`register.php`), is
**invited** from the Vanguards console, books a visit or walks in, and comes to a
CACENTRE with the MoU printed and signed by them and their guarantor, their ID,
and the guarantor in person. The desk, `/academy/ngv/desk.php`
(administrators only), completes it:

1. **Documents seen** — the office's own checklist (`reg_checklist` on the page
   content), ticked as each is seen; each tick keeps its label, who, and when.
2. **Guarantor, in person** — name, relationship, phone, and the ID they showed.
   A child's must be their parent or guardian, who consents there and then.
3. **The signed MoU** — the version printed on the paper, and a scan kept under
   `data/ngv-mou/` (closed to the web, gitignored, served only by the desk).
4. **Complete** — refused while anything required is missing, and the refusal
   names it. Then the account is made or linked, they are enrolled and given an
   NGV card, the programme fee is **frozen from that day on the MoU version they
   signed** (`NgvProgrammeFee::freeze`), and the membership fee is either
   waived, with a reason, or paid: the desk uploads the receipt, transfer or POS
   slip, and it waits for **another admin** to confirm the money arrived before
   it is credited (`OfflinePayments`). Until then it shows as owing. "Paid"
   without a receipt is refused and nobody is registered.

**NGG promotions go through the same desk.** A promotion used to make the
account at once; it now files an application already filled in from NGG and
invites them (`NgvIntake::take` → status `invited`). The NGV MoU applies to them
like anybody else and overrides NGG's terms for the NGV year; their NGG fee is
unaffected. When the desk completes, the promotion is marked linked
(`NgvIntake::registered`). Demoted on NGG before registering withdraws the
invitation. Siblings on one parent's email are held for a person, as before.

The console's Enrol button is gone; an application has **Invite to register**
and, once invited, **Open at the desk**. `reviewing` and `rejected` are still set
by hand; nothing else is.

## What is not built yet

- **No image resizing.** A 6MB phone photo is stored at 6MB. Cloudinary
  transforms on delivery where it is configured; the local fallback does not, so
  a shared-hosting install with heavy use will want a size budget.
- **No PDF statement.** Statements go out by email and the receipt page prints
  cleanly, but there is no downloadable account statement — the print stylesheet
  covers a receipt, not a full account.

## The programme year, and what survives a status change

NGV runs **a year from the start date** (`NgvMember::PROGRAMME_MONTHS`). Staff
can extend or shorten one person's year with **Programme ends** on their record
(`ngv_participants.end_date`; empty means the standard year).

- **Membership and the monthly commitment are for time on the programme.** They
  accrue only while somebody is `active`, and never past the end of their year:
  a year is twelve commitments and one membership, even when it crosses a month
  or a calendar year.
- **When the year is up, the cron completes them** (`NgvMember::completeElapsed`,
  from `NgvLedger::cronTick`, whether or not fees are switched on). Charges are
  brought up to the end date first. `completed` keeps them a vanguard.
- **An agreed training fee keeps falling due whatever the status.** Paused,
  withdrawn or completed, the instalments still post month by month, because
  the fee is a commitment they agreed and not a charge for time. To release
  somebody from it, press **Stop schedule**, then waive or write off what is
  left. Each of those is its own audited decision.
- **Participants cannot change their track, plan or phase.** The dashboard shows
  them read-only, and a save that names them is refused (403).
