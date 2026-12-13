# 0023 — People profiles fill themselves in from the record; Project Directors sit on the Board; the spotlight is "Trustees"

- **Status:** Accepted (2026-12). Batch P4 in `docs/enforcement.md`; `lib/PersonRecord.php`; `tests/personrecord.test.php`.

## Context

A People profile showed a name, a role and a contact box, and nothing else unless someone typed a bio. The owner called it "dead and disconnected". The site already records what each person does: tasks, goals, projects, teams, certificates, Volunteer of the Month and Diary bylines. The owner asked for the profile to show the bio, tasks completed, projects executed (collaborative, lead and singular) and member since. They also asked for every Project Director to be on the Board of Directors, and for the spotlight section to be called "Trustees".

## Decision

- **Read live, owned nowhere.** `PersonRecord::forMember()` reads the existing tables each time a profile is shown. It owns no table and writes nothing. A team row is matched to an account by email, as the directory sync does.
- **What it shows:**
  - **Member since:** the earliest evidence, from the account, the directory row, or the first project or team joined.
  - **Tasks completed:** `collab_tasks` that are done and were given to the person (or were theirs, with nobody else assigned).
  - **Projects executed:** finished goals (`team_goals`, closed or at 100%), counted three ways. **Led:** they set it and others finished tasks on it. **Solo:** they set it and finished every task themselves. **Collaborative:** someone else set it and they finished at least one task on it.
  - **A journey:** dated steps (projects and teams joined, certificates, Volunteer of the Month, Diary entries).
  - **When there is no bio:** a plain summary sentence built from these facts.
- **Counts only.** Goal and task titles are internal and never reach the page. Mentees, kudos, gate attendance and hours are not shown.
- **On by default, with the person's own switch.** A listed person's activity shows unless they hide it in the portal ("Your People profile" card; `portal/people-listing.php`, `team.activity_hidden`, migration 0014). Their address comes from the session, the endpoint checks CSRF, and every change is logged. It is on by default because these are facts about work done for the organisation, on a profile the person already agreed to publish. If that changes, make it opt-in here.
- **Never for under-18s.** With a full birthday under 18, no tasks, projects or certificates are shown, whatever the setting.
- **Project Directors on the Board.** A directorate's Project Director is listed under the Board of Directors as well as in their directorate. Their Board card names the directorate. The Board filter finds them, and the organogram gives them a Board seat (`Organogram::holders`).
- **"Trustees".** The spotlight at the top of the People page is headed "Trustees". It shows the President, the Governing Council Chair, the COO and the CFO.
- **Social links on every profile.** The links a person lists show as icons under their name and by name in "Get in touch". A link must be https and on its network's own host, both when saved and when shown. Members set their own in the portal.

## Consequences

- A new source of facts (photo tags, event attendance) is added in `PersonRecord`. It is shown only if it meets the same rules: counts or dated public facts, the person's switch, and nothing for under-18s.
- Taking Project Directors off the Board means changing `people/index.php` (tree, chips, `data-group`) and `Organogram::holders` together. The tests check both.
