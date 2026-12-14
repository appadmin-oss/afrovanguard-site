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

## Addendum (Batch P9): the member's own portal

Members manage their own profile from the portal (`portal/people-listing.php`), through the same class:

- **What they change** (`ProfileAdmin::saveOwn`):
  - their tagline and location, with tags stripped and the length limits applied; links and email addresses go in their social links, not here;
  - their photo, by choosing one of three options: keep it, use their member-card photo, or no photo. They cannot type an address, so nobody can put somebody else's picture, or a tracking pixel, on their profile.
  - Their bio, links, activity and listing were already theirs.
- **What they don't change:** their name, post and placement are the Studio's record.
- **Their own row only:** the email comes from the session and never from the request.
- **Other guards:** sign-in, the CSRF check, 20 saves an hour, and an audit entry under their own name.
- **"Remove my profile"** (`ProfileAdmin::removeOwn`):
  - takes them off the page and out of search, and clears their bio, tagline, location, photo and links;
  - keeps their name and post with the Studio;
  - the audit trail names which fields were cleared, never their words.

**Each side's choice stands.** Migration 0016 records who keeps a profile off the page:
- `hidden_at`, `hidden_reason` and `hidden_by` when the Studio hid it;
- `opted_out_at` when the member took themselves off.

How the two interact:
- A member saying yes again does not undo the Studio's hide. Their yes is kept, they see the reason, and the profile shows when the Studio shows it.
- The Studio cannot put back a member who took themselves off. Neither the Visibility card (409 `member_choice`) nor an edit can do it.
- The Studio list marks such profiles "Left by choice".
