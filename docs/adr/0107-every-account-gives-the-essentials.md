# 0107: Every account gives the essentials

- **Status:** Accepted
- **Date:** 2026-12-23
- **Decided by:** the owner

## Context

At joining, an account gave a profession, a place and a few lines about itself. The phone was optional and the birthday was optional, day and month only. The office had no last name, gender, age or anyone to call in an emergency. It needs these to reach members and look after them at activities.

## Decision

Every account gives these, learners included. They are the first part of the joining step, "Your details" (`MemberSetup::ESSENTIALS`):

- **First and last name.** Letters only, at most 60 characters each. The account name becomes "First Last".
- **Gender:** Male or Female. The owner chose two answers and no third ("Prefer not to say" was declined).
- **Full date of birth:** the age must be 5 to 110. It is stored as the birthday plus the year (`lms_users.birthday` and `birth_year`).
  - A member whose day was already recorded adds only the year.
  - A different day or year is still the office's to change. The birthday gift hangs on it (ADR 0082).
- **Phone number (WhatsApp):** now required.
- **Emergency contact:** a name, a relation from a fixed list, and a phone that is not the member's own.

The essentials are part of `MemberSetup::complete()`. An account that finished the older profile is therefore asked again at its next sign-in. It sees "Your details" only and saves through `saveEssentials`.

None of it is public. The audit row names the fields saved, never their values.

## Consequences

- Existing members meet one short step before the portal opens again.
- `tests/run.php` provides `av_test_essentials()` for tests that need a complete profile.
- The optional "Your birthday" box has gone from the joining step. Migration 0059 adds the columns.
