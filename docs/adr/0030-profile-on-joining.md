# 0030 — Everyone gives a profile when they join

- **Status:** Accepted (2026-12). Batch P15 in `docs/enforcement.md`; `lib/MemberSetup.php`, migration 0020; `tests/membersetup.test.php`.

## Context

The organisation asked that everyone provide a profile on registration. Accounts are made in several ways (the email sign-in code, Google, course invitations, the Studio's import), so a field on one sign-up form would miss most people.

## Decision

- **One step, before the portal.** Every account completes its profile before the portal opens: `portal/index.php` shows `portal/setup-step.php` and nothing else until `MemberSetup::complete()`. This catches every way in, and existing members on their next visit.
- **What is asked:**
  - profession, 2–120 characters, flagged important;
  - where they are, 2–120 characters;
  - a few lines about them, 20–600 characters;
  - a phone number, optional.
  - Profession and location may not hold links or addresses, and tags are stripped.
- **Private.** It is stored on the account (`member_profiles`), never published. The public People page stays a separate yes (ADR 0027).
- **One profession per person.** When they also have a People profile, the profession is kept in step both ways, and an empty People location is filled. A location they set there is never overwritten.
- **Own account only.** The id and email come from the session. The save is CSRF-checked, limited to 20 an hour, and audited (`profile_setup`, then `profile_setup_edit`).

## Consequences

- Existing members meet the step once on their next visit. The step is prefilled from what is already known, such as their People profile.
- Staff accounts are not exempt: everyone has a profile.
