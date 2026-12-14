# 0027 — The Studio manages People profiles through guards

- **Status:** Accepted (2026-12). Batch P8 in `docs/enforcement.md`; `lib/ProfileAdmin.php`; `tests/profileadmin.test.php`.

## Context

The Studio's Team directory could add, edit and delete People profiles. Each action went straight to the table through `av_team_save` and `av_team_delete`, and only two guards stood in the way: the management capability and the CSRF check.

That left several gaps, all in `CLAUDE.md`'s list of what every staff action needs:
- **No own-record refusal.** Staff could rewrite their own public profile with the Studio's powers.
- **No audit trail.** Nothing recorded who changed what.
- **No second person for removals.** A delete was permanent, and one click.
- **Unchecked input.** Nothing checked what was typed: photo addresses (even `javascript:`), social links on the wrong host, duplicate emails, or field lengths.
- **Silent hiding.** An "Active" checkbox on the form could quietly hide somebody, and the member was never told.

ADR 0026 raised the stakes: a profile now feeds search engines.

## Decision

All Studio management of profiles goes through `lib/ProfileAdmin.php`. `admin/api.php` no longer calls `av_team_save` or `av_team_delete`.

1. **Typed input is checked** (`check()`):
   - **Name:** required.
   - **Lengths:** each field has a limit (`LIMITS`).
   - **Photo:** must be a Studio upload (a path on this site, with no `..`) or an `https://` address. `javascript:`, `data:`, `http:` and protocol-relative addresses are refused.
   - **Contact email:** must be a valid address, and no other profile may already have it (one person, one profile).
   - **Social links:** each must pass the same host check as the portal (`av_team_social_ok`). A pasted `linkedin.com/in/…` gets `https://` added first, as in the portal.

2. **Nobody manages their own profile here.** Adding, editing, hiding or removing a profile whose email is the actor's is refused (403 `own_record`). People change their own profile from the portal.
   - A held removal runs as "requester (approved by approver)", so neither person may be the subject. The member cannot approve the removal of their own profile.

3. **Hiding has its own control, with a reason.**
   - The form's "Active" checkbox is gone, and an edit keeps a profile shown or hidden as it was.
   - The Visibility card hides a profile with a reason of 5–300 characters. Tags are stripped from the reason.
   - The member gets a portal notice with the reason, and another notice when the profile is shown again.
   - A hidden profile is off the People page, the sitemap and IndexNow (ADR 0026).

4. **Removal is held for a second person.** An admin's removal waits in Approvals (`team_delete`, run by `Approvals::runHeld`) for another admin. A Super Admin waits for another Super Admin if one exists, and acts alone otherwise, as elsewhere (Batch L2). The Studio suggests hiding instead.

5. **Everything is logged.** Each write is an `AdminAudit` row in the `people` area:
   - additions and edits record old → new, with the birthday reduced to "(set)"/"(changed)";
   - hiding records the reason;
   - removal keeps the name, post and place, so the profile can be typed back in.

6. **Capability and CSRF:** `team_save`, `team_delete` and `team_visibility` are management-only (`$managementOnly`) and checked against the CSRF token (`$writing`).

## Consequences

- An admin removing a profile now needs a second person. Hiding is immediate, can be undone, and is the right tool for "take it down for now".
- Existing profiles with links on the wrong host, or with `http:` photos, must be corrected the next time they are saved from the Studio. The error says which field is wrong.
- `av_team_save` stays as the low-level write for the nightly sync and the portal. Only the Studio goes through `ProfileAdmin`.
