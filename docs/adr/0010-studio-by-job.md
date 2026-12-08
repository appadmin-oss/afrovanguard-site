# 0010 — The Studio's sidebar is organised by job

- **Status:** Accepted (2026-12). Details, before and after, and the plan to test it with staff: `docs/admin-structure.md`.

## Context

The Studio's sidebar had grown one screen at a time. An audit found:

- labels, headings and ids that disagreed (the "Team directory" tab opened a screen headed "People");
- Academy applications filed under Content as "Inbox";
- NextGen Vanguard hidden inside Members, with no sidebar entry;
- two screens both called Attendance;
- the audit log (Activity) inside the folded Settings;
- the Quest desk, where sanctions are decided, reachable only by search.

NN/g's research on menus says to organise the top level by the job people came to do, use specific, familiar labels, keep to two tiers and show where you are. GOV.UK's patterns say the same.

## Decision

- **Headings name a job.** `StudioSections::GROUPS` is the list, in order: Overview, People, Programmes & learning, Content & messages, Money, Oversight, Settings, Help. Every section uses one of them.
- **Two tiers only.** A heading and its screens. No section hides inside another, so NextGen Vanguard has its own entry. The `parent` field stays supported but is unused.
- **The label is the heading.** A section's sidebar label is the same words as its screen's `<h1>`. Where they differed, whichever was less clear changed.
- **Ids never change.** They are URL hashes, saved links and `app.js` routes. Renaming is done in labels only.
- **One Settings area, for configuration only.** Checking what happened (Activity, AI Ops) is under Oversight.

`tests/studioregistry.test.php` holds each of these.

## Consequences

- A new section must choose a heading from `GROUPS` and give its screen an `<h1>` equal to its label, or the build fails.
- Adding a heading means changing `GROUPS` and the test. Keep it to eight or fewer.
- The Quest desk is still not in the sidebar. That needs `admin/app.js` to draw and gate a link entry, or the desk to open inside the Studio.
- This tree is a hypothesis until staff have done the card sort and the tree test in `docs/admin-structure.md`. If the results change the tree, write a new ADR that supersedes this one.
