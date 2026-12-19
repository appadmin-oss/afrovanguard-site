# 0029 — Members build their own profile: profession, links, pictures, projects, meetings

- **Status:** Accepted (2026-12). Batch P14 in `docs/enforcement.md`; `lib/ProfileGallery.php`, migration 0019; `tests/memberprofile.test.php`.

## Context

Members asked to edit their own profile on the profile itself, to say what they do for a living, to add personal and business links, to add pictures, and to show their projects and the meetings they attended. The profile already showed tasks completed and projects; meetings were recorded (ADR 0024) but not shown.

## Decision

- **Edit on their own page.** The public profile carries an editor, revealed by `people/profile-edit.js` only when the signed-in member owns that profile. The page asks `portal/people-listing.php` who is signed in; that endpoint answers with their own team row's id, so the page itself stays the same for everybody and stays cacheable.
  - Every save goes through the portal's own-row-only endpoint: the email comes from the session, writes are CSRF-checked and rate-limited, and each is audited under the member's name.
  - The same fields stay in the portal's People profile card.
- **Profession, flagged as important.** `team.profession`, at most 120 characters, no links, tags stripped.
  - It shows under the post on the profile, goes into the schema.org Person as `hasOccupation`, and comes first in the search checklist, marked important.
  - The People desk counts a missing profession as a gap.
  - A Studio save that does not send it keeps the member's own.
- **Links.** Two new kinds, *Personal link* and *Business*, take any https address, as the website always did. Instagram, Facebook and X (Twitter) stay restricted to their own hosts.
- **Pictures.** At most 12, JPEG, PNG or WebP of up to 8 MB, read from the bytes, stored through `Storage` like project evidence.
  - Captions are plain text, up to 200 characters, with no links.
  - A member adds and removes pictures on their own profile only.
  - The Studio takes one down with a written reason: management access, never on the admin's own profile, audited, and the member is told.
  - Never shown for anyone under 18.
  - "Remove my profile" and a privacy erasure delete them.
- **Projects by how they took part.**
  - Alone: the only person on the project.
  - Led: a lead, with others.
  - Collaborated on: everyone else.
  - Read from `work_project_people` (`WorkProjects::how`).
- **Meetings attended.** These count only meetings joined before the start and recorded by somebody else: `on_time = 1 AND counted = 1`, the rule the quarterly commitment uses. A late arrival stays in the diary and is never counted.

## Consequences

- Pictures are public the moment they are added; the Studio's take-down is the check. If that proves too loose, the fix is a review queue in front of `addOwn`.
- The profile page makes one extra same-origin request for signed-in visitors. Signed-out visitors get a 401 and no editor.
