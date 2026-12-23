# 0111: The member desk's second person has no side doors

- **Status:** Accepted
- **Date:** 2026-12-23
- **Decided by:** the owner ("Research, audit, improve and fix the member management")

## Context

The Members desk was audited against the handbook's four rules for staff actions. Every action already checks CSRF and its capability. The second-person rule (ADR 0106, `lib/Approvals.php`) had gaps:

- **Staff targets.** `Approvals::live()` left staff members out of every count. One admin could raise a colleague's level, or give them dues for free, with no second person. A Super Admin could suspend another staff member, or change their email, alone.
- **The CSV import.** It reused the variable that held "a second admin must approve" for a card lookup, so one ID column turned the rule off for every later row. It also changed levels directly.
- **Lifting a suspension** undid a sanction with no second person. Ending one member's dues did not wait, though ending several did.
- **Reasons were dropped.** The drawer and the API removed the reason, so every desk suspension opened a committee case that said "No reason was given".
- **Your own record.** Staff could rewrite the notes, the join date and the work roles on their own record, and reissue or retitle their own card.
- **The break-glass token** could verify or decline members, and change cards, centres, roles and volunteers, as "superadmin (token)".
- **Lost records.** A deleted note's words, and the people holding a deleted work role, were not kept anywhere.
- **The Academy price** could be set by any admin through one form, though the other form for the same figure was Super-Admin-only.
- **The dashboard** counted brand-new accounts as dormant, and counted joiners by the day the account was made rather than the day they joined (ADR 0099). An empty level showed as its own tile, which disagreed with the list.

## Decision

- **Staff count.** A level change or a gift of dues to a staff member waits for a second person. So does a Super Admin's suspension or email change of a staff member: it waits for another Super Admin. An admin asking for the same is still refused outright, by the desk.
- **The import** keeps the second-person flag for every row. A level in a CSV is not applied while another admin could approve it; the dry run says to make the change at the desk.
- **Lifting a suspension** waits like imposing one, singly and in bulk. Ending one member's dues waits like ending several.
- **A reason is required** when suspending or reactivating at the drawer: at least 10 characters. It goes to the committee's case and appears in the request the approver sees. The shared staff dialog gains `StaffUi.reason()`; the browser's own prompt is used only as a fallback.
- **Your own record.** You cannot change the notes, join date or work roles on your own record, or reissue or retitle your own card. Name, phone, birthday and centre stay yours to edit.
- **The token** cannot make these changes: `member_*` (except the founding-member seed), card reissue, title and photo, centres, work roles and volunteers need a named person.
- **The audit log keeps** the words of a deleted note and the member ids that held a deleted work role. Renaming or deleting a role runs in one transaction.
- **The Academy price** is set only by a Super Admin, through either form.
- **The dashboard:**
  - "Dormant" counts only accounts older than 60 days.
  - "Joined in 30 days / a year" and the "joined" sort use the join date, falling back to the account's creation date.
  - An empty level counts as the base level.
- **Unchanged:**
  - The offline-payment override already takes two people, since the Super Admin who overrides cannot be the payer, the submitter or the person who opened the exception.
  - The dashboard's cost per request (a duplicate scan, and the dues owed) is left for when the roster is large enough to need a cache.

## Consequences

- More requests wait in Approvals, chiefly reactivations and level moves on staff. Where nobody else can approve, they run at once and are logged as done alone (ADR 0106).
- An import that carries levels needs a second step at the desk.
- An Admin who used to set the Academy price must ask a Super Admin.
- The "Joined" tiles fall after a bulk import of long-standing members, which is the point.
