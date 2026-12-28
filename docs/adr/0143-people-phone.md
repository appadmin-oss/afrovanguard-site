# 0143: A private phone on People profiles

- **Status:** Accepted (2026-12-28).

## Context

Staff need to add and correct the phone numbers of the people on the People page, and the numbers must never be public. Member accounts already had a phone in the member profile (`member_profiles.phone`). Members set it in the portal, staff could change it at the member desk, and WhatsApp messages go to it. People profiles had no phone.

## Decision

- **The People editor (Studio > People) has a "Phone (private)" field.**
  - A number shorter than 7 digits is refused.
  - A blank field clears the number.
  - A save that doesn't send the field keeps the number as it is.
- **One number per person.** The number is kept on the profile (`team.phone`, migration 0076). If the profile is linked to a member account by email, the account's member phone is set to the same number. When an account has a phone, staff see that one, because it is the number WhatsApp uses.
- **Private:**
  - The phone is not in `av_team_member_dict`, so no public People payload, page, search result or AI bio draft can carry it.
  - The Studio list doesn't carry it; only the editor reads it, one person at a time.
  - The activity log records that a phone was added, changed or removed, never the number itself.
- **Own record:** as with any People edit, staff can't change their own profile's phone here. They change it from their portal.

## Consequences

- A staff member who edits a linked member's phone here changes the number the member sees in their portal, and the one their WhatsApp messages go to. The editor's hint says so.
- To undo, clear the field. The member's own phone is only overwritten, never cleared, from here.
