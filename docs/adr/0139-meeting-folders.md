# 0139: Meeting diaries filed by type and year, with tasks, corrections and minutes

- **Status:** Accepted (2026-12-27)

## Context

Meeting diaries posted from Claude (ADR 0024) went into one flat list in the Studio. A meeting could not be found again by type or year, and the connector could only post, not read. Action items were a tab of text that nobody was held to. A mistake in a posted meeting could only be fixed by posting it again. There were no minutes to file or send to the board.

The owner asked for "folders and more for a better documentation and organization", and chose:

- folders by meeting type, then year;
- action items as tasks;
- Claude able to find and read past notes;
- agenda, next meeting and links;
- minutes as a PDF.

`lib/MeetingMinutes.php` already exists. It handles minutes for meetings scheduled in the portal (draft, review, publish), which is a different flow. This work is a separate class, `lib/MeetingFolders.php`, with its own tables (`meetdiary_actions`, `meetdiary_addenda`).

## Decision

- **Folders are derived, not made:**
  - A meeting's folder is its type (`MeetingFolders::KINDS`: Management, Board, Circle of Influence, Projects, Partners, Other), then the year it was held.
  - There is nothing to create, rename or tidy. The type defaults to Management, so existing meetings stay where they were.
- **Who reads:**
  - Admins and the secretariat (`MeetingDiary::canPost`) read every meeting.
  - Any other member reads only the meetings they were recorded at.
  - The Studio reads all, behind its existing management-only capability.
- **Action items become tasks:**
  - Each action whose owner is named is matched to a member: by email, then by an exact, unique name.
  - The match becomes a task from the poster (`Collab::addTask`, given by a person, so it waits for the owner to accept).
  - Unmatched or missing owners are reported back to the poster, not guessed.
  - The meeting shows each action as open, done, declined, or "not a task".
- **Corrections and follow-ups** are added to a meeting, never edited into it:
  - Each is kept with who added it and when, in a tab on the Diary entry and in the minutes.
  - Only posters can add, and each one is audited.
- **Extras:** the agenda, the next meeting's date and links, all checked before anything is saved. Links must be `http(s)`.
- **Quarters:** the management roster is expected only at management meetings. At other types, only the people recorded there count.
- **Minutes:**
  - `/portal/minutes.php?id=N` shows the minutes on the letterhead, and `&pdf=1` downloads them as a PDF (Dompdf).
  - Everything in them is escaped.
  - A meeting a person may not read is a 404.
- **The connector** gains four tools: `list_meetings`, `get_meeting`, `open_action_items` and `add_to_meeting`.
  - `create_diary` takes `kind`, `agenda`, `next_meeting` and `links`.
  - The consent screen lists the new abilities.
- **The Studio** shows the folders beside the list, plus search, a meeting's detail, and a Download minutes button.

## Consequences

- A meeting is found by where it belongs or by what was said in it, and Claude can answer "what did we decide about X" or "what is still open for Ada".
- Posting a meeting now hands out work. Owners get a task to accept, so a wrong match is visible and can be declined.
- Members who were not at a meeting cannot read its record through the connector or the minutes page, so the secretariat must record attendance for members to see their own meetings.
- Adding a new type is one line in `KINDS`. Changing an existing type's key would orphan its folder, so add new types and never rename old ones.
