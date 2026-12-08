# How the Studio is organised

The Studio (`/admin/`) is the staff console. This page records how its sidebar is organised, why, what is still wrong with it, and how we will check it with staff. The decision is [ADR 0010](adr/0010-studio-by-job.md).

- **Owner:** whoever owns `lib/StudioSections.php` (the one list of sections).
- **Version:** 2026-12-08.
- **Test that holds it:** `php tests/run.php studioregistry`.

## Before and after

Ids did not change. They are URL hashes (`/admin/#members`), saved links and the routes in `admin/app.js`. Only headings, labels and order changed.

### Before

```
Overview
People      Members (NextGen Vanguard hidden inside, 8 tabs) · Attendance · Learners & certificates
            · Presentations · Mentorship · Team directory · Celebrations · Privacy requests
Money       Bank transfers · Donations · Reconcile & reports · Appeals
Content     Diary · Site · Member messages · Media · Moderation · Inbox
Programmes  Academy · Summit · Events · Sessions · Communities
Settings ▸  Team & roles · Sign-in · System · Webhooks · Rules & AI · AI Ops · Activity · Database · Design
Help        Guide
(not in the sidebar: Vanguard Quest desk, /mentorship/compliance/, Ctrl+K only)
```

### After

```
Overview
People                 Members · NextGen Vanguard · Gate attendance · Team directory · Privacy requests
Programmes & learning  Academy programmes · Academy applications · Learners & certificates · Presentations
                       · Mentorship · Summit · Events · Programme sessions · Communities
Content & messages     Member messages · Diary entries · Diary moderation · Site · Media · Celebrations
Money                  Bank transfers · Donations · Reconcile & reports · Fundraising appeals
Oversight              Activity · AI Ops
Settings ▸             Team & roles · Sign-in · System · Webhooks & integrations · Rules & AI · Database · Design
Help                   Guide
(still not in the sidebar: Vanguard Quest desk — see "What still needs code")
```

Inside NextGen Vanguard, the tab "Attendance" is now "Vanguard attendance", so it cannot be confused with Gate attendance.

## What changed, and why

| Change | The problem it fixes | Source |
|---|---|---|
| Headings name a job (look after people, run programmes, publish, handle money, check what happened, configure) | Staff look for the task they came to do, not for our internal names | NN/g, [menu design](https://www.nngroup.com/articles/menu-design/) |
| NextGen Vanguard has its own entry under People | It was folded under Members with no sidebar entry; you had to know it was there | NN/g: show the navigation, don't hide it |
| Inbox renamed "Academy applications" and moved next to the Academy | It was under Content, and "Inbox" did not say what it held | NN/g: specific, familiar labels |
| Attendance renamed "Gate attendance"; NGV tab renamed "Vanguard attendance" | Two screens were both called Attendance | NN/g: labels must be told apart |
| Appeals renamed "Fundraising appeals" | The Quest desk also has appeals (against a sanction) | Same |
| Every sidebar label is the screen's `<h1>`, word for word | Labels, headings and ids disagreed (People / Team directory, Diary / Diary entries, Design / Design studio, Moderation / Diary moderation) | GOV.UK: the page says where you are; [patterns](https://design-system.service.gov.uk/patterns/) |
| Activity and AI Ops moved from Settings to Oversight | Checking and undoing is a daily job; Settings is folded and is for configuration | One Settings area, for settings only |
| Celebrations moved to Content & messages | It holds the site's holiday doodles, not people | Card-sort logic: group by what the thing is used for |
| Two tiers only: a heading and its screens; no section hides inside another | Hidden third levels are where people get lost | NN/g, menu design |

The test `tests/studioregistry.test.php` holds every row above: each section has a heading from `StudioSections::GROUPS`, labels are unique, every section is in the sidebar, and every label matches its screen's heading.

The NGV staff pages also changed: signed out, they now say "Sign in to the Studio" and link to `/admin/`, not to the Academy Studio.

## What still needs code

These cannot be fixed by labels and order. Each needs someone to change `admin/app.js`, `admin/api.php` or a console.

1. **The Quest desk is not in the sidebar.** That is where fine reviews and sanctions are decided. The sidebar can only draw Studio screens (`<button class="tab" data-tab>`); `admin/app.js` hides tabs by role (`applyRoleVisibility`) and routes them (`activateTab`). A plain link would show to editors who cannot open it. Options: open `/mentorship/compliance/` as a framed section (it would need `academy/ngv/_in-studio.php`, like the NGV pages), or teach `app.js` to draw and gate a link entry from `StudioSections::CONSOLES`.
2. **Two curriculum editors.** The Studio's Academy screen has its own curriculum and lesson editor (`#curriculumView`, `#lessonEditorView`), and the Academy Studio (`/academy/studio/`) has another. One should go.
3. **Two sign-in surfaces.** `/admin/` and `/academy/studio/` each have a sign-in screen for the same staff accounts.
4. **The teaching team is managed twice**: in the Studio's course editor and in the Academy Studio's course panel.
5. **Three places for fines**: NextGen Vanguard → Fines, the Quest desk (money, sanctions and appeals), and the NGV files in Money → Reconcile & reports. A person should find one place to decide a fine and see the others link to it.
6. **The NGV attendance page links "Rules (Studio)" to `/academy/studio/`.** The attendance rules are in the Studio (`/admin/#rules`).
7. **"Team & roles" and "Team directory" both start with "Team".** One is who can sign in; the other is the About page. The card sort below should tell us whether staff confuse them.

## How we will check it with staff

The new tree is our best guess. Two studies, done in this order, will tell us if it works. Neither needs software we do not have; a spreadsheet and a video call are enough.

### 1. Open card sort (15 or more staff)

NN/g: [card sorting](https://www.nngroup.com/articles/card-sorting-definition/).

- **Who:** at least 15 staff across roles: editors, admins, finance, NGV desk, Academy.
- **Cards:** one per screen (about 40), written as what the screen holds, not its label. For example: "Applications to Academy courses", "Who came through the gate today".
- **Task:** put the cards in groups that make sense to you, and name each group.
- **We look for:** cards that land in the same group for most people (keep), cards that split (relabel or move), and the words people use for groups (use them as headings).

### 2. Tree test (5–8 tasks)

NN/g: [tree testing](https://www.nngroup.com/articles/tree-testing/).

Give staff the "After" tree as text only, with no screens. Ask them where they would go. The tasks avoid the words in the menu:

1. A parent says their child was charged twice for being late. Where do you check?
2. Someone sent money to the bank account yesterday and wants a receipt. Where do you start?
3. A person applied to a course last week and has heard nothing. Where do you look?
4. You need to know who changed a member's role on Tuesday.
5. A vanguard was at the gate but is marked absent in the programme's register. Where do you fix it?
6. Next month's holiday should show a picture on the home page.
7. A new volunteer should appear on the About page.
8. A member wants a copy of everything we hold about them.

- **Pass mark:** 80% find the right place first time on each task.
- **Below that:** change the tree, then run the test again with new people.

Record both studies' results in `docs/audits/`, and supersede ADR 0010 if the tree changes.
