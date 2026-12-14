# 0028 — Projects members run, with evidence, reports, tagged people, and opt-in face recognition in group photos

- **Status:** Accepted (2026-12). Batch P10 in `docs/enforcement.md`; `lib/WorkProjects.php`, `lib/FaceMatch.php`, `portal/projects.php`, migration 0017; `tests/workprojects.test.php`.

## Context

Members do work that leaves no trace on the site: an outreach, a workshop series, a production. Proof of it lives in WhatsApp groups and personal phones. Profiles (ADR 0023, 0026) list tasks and flagship-project membership, but not "I was part of this".

The request was a place to start a project (optionally under one of Afrovanguard's own projects), add evidence and reports, and tag the members involved, so that it shows on their profiles. For group photos, it asked for photo-library-style recognition that finds a member in a group photo and matches them correctly.

A face template is biometric data. Under the Nigeria Data Protection Act 2023, s. 30, it is sensitive personal data and may be processed only with explicit consent. A wrong match puts somebody's name on a stranger's face. A match on a child tags a minor in a photo.

## Decision

### Projects (`lib/WorkProjects.php`)

1. **Who.** Any org member or volunteer may start a project, and becomes its lead.
   - **Leads** edit the project, tag and untag people, publish reports and remove any evidence.
   - **People involved** add evidence and write draft reports, and remove their own.
   - **Anyone tagged** may take themselves off.
   - **The last lead** cannot step down or leave (409 `last_lead`).
2. **Parent.** A project may sit under one of the flagship projects (`vol_projects`), or stand alone.
3. **Evidence.** A photo (JPEG, PNG or WebP, up to 8 MB), a PDF (up to 10 MB), or an `https://` link.
   - The file type is read from the bytes, never the name.
   - A project holds at most 200 items. Nothing is added once it is archived.
   - Files go through `Storage::put`: Cloudinary or local for photos, Drive or local for documents.
4. **Reports.** A draft is seen only by its author and the leads. A lead publishes it.
   - The author may edit or remove it only while it is a draft. A lead may do either at any time.
5. **Tagging.** The tagged person is told (`project_tag`, once).
   - The project shows on their People profile under the same rule as the rest of their work record: shown only if they show their activity, never for anyone under 18 (`PersonRecord`'s `$work`).
   - Archived projects never show, and are visible only to their own people.
6. **Audit.** Every write is in the audit trail (area `projects`, target `project:<id>`), with old → new values on edits.

### Faces (`lib/FaceMatch.php`)

1. **In the browser, on this site.** The photo is read in the browser of the person adding it, with the MIT-licensed face-api models served from `/assets/vendor/face-api/`.
   - The server gets a box and 128 numbers per face, and never the face.
   - No photo or face goes to any outside service. Claude and other AI providers are **not** used to identify people.
2. **Opt-in, adults only.**
   - **Turning it on:** a member makes 1–5 templates from photos of themselves (one face each), in their own browser. They tick a consent statement; its exact words and the time are stored with the templates.
   - **Under 18:** nobody under 18 can turn it on. Nobody under 18 is ever suggested, and this is re-checked at match time, so an age learned later still counts. Nobody under 18 can be tagged in a photo by hand either.
   - **Turning it off:** deletes the templates at once, along with every suggestion of them nobody has confirmed. A privacy erasure (`PrivacyRequests::DELETE`) deletes them too.
3. **Suggest, never decide.**
   - **When a suggestion is made:** only when the closest template is under 0.5 (face-api's usual cut-off is 0.6) and beats the next person by at least 0.05.
   - **One person at most once per photo:** the closest pair wins.
   - **Who sees a suggestion:** whoever added the photo, the leads, and the person suggested.
   - **Who confirms:** only whoever added the photo, or a lead. Confirming tags the person into the project (source `photo`) and tells them (`project_photo`).
4. **"Not me" sticks.** The tagged or suggested person can say "Not me", and a decider can reject a suggestion.
   - Either way, that person is never suggested or confirmed for that face again, across later re-reads of the photo.
   - Someone who takes themselves off a project also loses their tags in its photos.
5. **Nothing kept that need not be.** The descriptors of faces in a group photo are compared and dropped; only the face's box is stored.
   - Only a member's own enrolled templates are kept, and no API returns them.

## Consequences

- Members build a public record of work done, with evidence, and confirmed group photos fill in "who was there" without anyone typing names.
- **Accuracy depends on the photo.** Small, blurred, turned or masked faces often get no suggestion; the person adding the photo can still tag by hand.
  - The thresholds are in one place (`THRESHOLD`, `MARGIN`), and the tests pin them.
- **Model upgrades re-enrol everybody.** Templates from one model version do not match another, so changing the model means every member enrols again (`assets/vendor/face-api/VENDOR.md`).
- **Browser cost.** The vendored engine and models are about 14 MB. They load only when a member adds a photo or turns recognition on, and then come from the browser cache.
- **Not built yet:**
  - a public project page, or public photos (projects are members-only; profiles show titles, never photos);
  - a Studio screen to moderate projects or remove somebody else's evidence;
  - a staff role that overrides leads.
  - Until a Studio screen exists, a wrongly tagged person takes themselves off, and a lead removes bad evidence.
- **Undoing this:** dropping recognition means deleting `face_enrolments` and `work_photo_faces` and removing the portal's face controls. Projects, evidence and tags stand without it.

## Addendum (2026-12): admins turn recognition on for members; the People admin and People desk

- **Immediate, from the Studio.** In the Team directory, a person's editor has a "Recognition in group photos" card.
  - The admin chooses 1–5 photos of the member. Each is read in the admin's browser, and must show exactly one face.
  - The admin writes how the member agreed (at least 5 characters, e.g. "Said yes at the March meeting") and turns it on. It **takes effect at once**: there is no wait for the member.
  - The basis and the admin's address are kept with the templates (migration 0018: `added_by`, `basis`) and in the audit trail.
  - The member is told (`face_enrol`). Their portal says who turned it on, when and why, and they can turn it off.
  - Adding photos again replaces the admin-added templates and keeps the member's own.
- **Kept from the rules above.**
  - Never for anyone under 18.
  - Never by an admin for themselves: refused by email in `FaceMatch::enrolFor` and by account in `admin/api.php`.
  - Only templates reach the server.
- **Photos.** The first photo goes through the Studio's image upload (Cloudinary, or this site) only when the profile has no photo yet, and becomes it once the editor is saved.
- **Why a written basis rather than the member's own tick.** The organisation wanted it to work at once, for members who will not set it up themselves. NDPA s. 30 still needs the member's explicit consent to process biometric data. The admin records where that consent was given, so it can be shown; the member is told and can withdraw at any time.
- **The People admin.** `people` is a new trust (`AdminRoles::CAPS`), granted per person by a Super Admin in Team & roles, as Money is.
  - It opens the **People desk** (`lib/PeopleDesk.php`): engagement from the last sign-in (active ≤ 30 days, quiet ≤ 90, gone quiet, never, no account); what profiles lack; tasks done in the last 90 days; projects taken part in and led; certificates; VOTM.
  - The desk shows "needs attention" and short "most …" lists, never a combined score.
  - Turning recognition on or off for members needs the same trust (`$peopleOnly`).
- **Team directory UX.**
  - Find by name, role, office or group, with filters and counts (On the page, Hidden, No photo, No bio, Recognised in photos).
  - Avatars, and the gaps in each row; the whole row opens the editor (keyboard too).
  - Ctrl/⌘+S saves. Leaving with unsaved changes asks first, and Save shows that it is working.
