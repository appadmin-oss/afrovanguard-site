# ADR 0153: The only Super Admin acts alone, everywhere

- **Status:** accepted, 2026-12-29.

## Context

ADR 0068 said that when the organisation has one Super Admin, every "a second person must…" rule gives way for them. Only six controls applied it (projects, two NGV money holds, broadcasts, gift payments, partner logos). Dozens of others still said "somebody else must decide it", and with one Super Admin there is nobody else. Their own request waited for ever; their own dues, attendance, NGV account, profile changes and cases could not be handled at all.

The owner asked (2026-12-29): "when there's only one super admin, that super admin should be able to do ALL that would normally require another superadmin approval".

## Decision

1. **One question, one helper.** `AdminRoles::solo($who)` is true only when `$who` is the only Super Admin. `$who` is an email, an `lms_users` id, or a held act's "requester (approved by approver)" actor. For that actor, every person it names must be the only Super Admin. `AdminRoles::alone($who, $area, $what, $target)` asks the same question. When the answer is yes, it writes an audit row with action `alone`, and the detail starts `[alone: only Super Admin]`. Every exempt refusal reads `if ($own && !AdminRoles::alone(...)) return refusal;`. So the row is written only when the rule would otherwise have refused, and only for the only Super Admin.
2. **Every second-person and own-record refusal gives way**, including:
   - deciding their own approval request, and the runs of held acts they approve (enrolment, appointment, gift of dues);
   - their own NGV account (`NgvLedger::selfDealing`, own-account case only; the centre scope still applies), reading and courses;
   - holds they asked for, and damage they reported;
   - their own member record (level, notes, join date, work roles), membership status, profile changes, gifts, requests and picks;
   - their own exchange posts, certificates, references and documents;
   - their own offline payments, and exceptions they opened;
   - their own gate attendance, excuses and probation;
   - their own meeting attendance, which counts at once;
   - sanctions, conduct cases, appeals and promotions they proposed, recommended or are the subject of;
   - Quest findings and brackets;
   - circles, cycles and appointments about themselves;
   - partnership enquiries from their own address;
   - testimonials;
   - declarations and alignment versions they wrote;
   - feedback about them, or on courses they teach;
   - bank gifts they recorded;
   - confirming their own access in the quarterly review.
3. **Kept, for everyone, the only Super Admin included:**
   - Changing or removing one's own admin role (`AdminRoles::grant`/`revoke`).
   - Changing one's own account role, status or email at the member desk. A slip in any of these signs the only Super Admin out, and nobody is left to let them back in.
   - Resetting one's own second factor. That is account security, not a second opinion.
   - Changing one's own record in a bulk action. The rule is one record at a time; the drawer is open to them.
   - Member-side rules that are not staff approvals: choosing yourself as a referee or impact verifier, writing a testimony about yourself, replying to your own exchange post.
   - Messages that send staff to the portal, where they can already do it themselves (`ProfileAdmin` edit, hide and photo; `FaceMatch`).
   - "Somebody else decided it a moment ago" race messages.

The moment a second Super Admin exists, every exempt rule holds again, with no code change. An ordinary admin is never exempt.

## Consequences

- One person can now approve their own requests and move their own money. That is the reality of a one-person organisation. Each such act is in the audit trail as `alone`, so a later second Super Admin can find and review every one.
- Some constitutional "nobody controls their own case" rules (Art. XVII §5(2) findings, Art. V §3 level changes through `Approvals`) now give way for the only Super Admin, on the owner's instruction.
- `admin/api.php` has its own copies of some of these refusals (testimonials, document withdrawal, appointments, member-desk dues, offline payments and exceptions, card reissue and title). Each carries the same `!AdminRoles::solo(...)` clause, so the Studio lets the only Super Admin through and the `lib/` rule records the act as alone. Card reissue and title have no `lib/` rule, so the Studio writes the alone note itself with `AdminRoles::alone()`.
- `tests/solesuperadmin.test.php` proves all three states:
  - one Super Admin: the act goes through, recorded as alone;
  - two Super Admins: refused;
  - an ordinary admin: refused.
  It also proves the kept guards still refuse.
