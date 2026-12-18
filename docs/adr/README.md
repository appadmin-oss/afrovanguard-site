# Architecture decision records

One short file per decision that shapes how the code is written and that someone would otherwise undo by accident. Each records what was decided, why, and what it costs.

- Number them in order: `NNNN-what-was-decided.md`.
- Never rewrite one. If a decision changes, write a new record that supersedes it, and mark the old one `Superseded by NNNN`.
- Template: [0001](0001-record-decisions.md).

| # | Decision | Status |
|---|---|---|
| [0001](0001-record-decisions.md) | Record decisions as ADRs | Accepted |
| [0002](0002-forward-only-migrations.md) | Schema changes go through a numbered, forward-only ladder | Accepted |
| [0003](0003-one-staff-ui-kit.md) | Staff pages share one UI kit on the `--afg-*` tokens | Accepted |
| [0004](0004-releases-and-rollback.md) | Deploy as kept releases behind an atomic symlink; health-gated | Accepted |
| [0005](0005-two-people-for-lasting-harm.md) | No one person can do lasting harm alone | Accepted |
| [0006](0006-tamper-evident-audit.md) | The admin audit log is hash-chained | Accepted |
| [0007](0007-one-sql-dialect-three-drivers.md) | Write SQLite DDL; translate for MySQL and Postgres | Accepted |
| [0008](0008-vendor-committed.md) | `vendor/` is committed | Accepted |
| [0009](0009-member-messages-that-keep-their-promises.md) | Member messages that keep their promises | Accepted |
| [0010](0010-studio-by-job.md) | The Studio's sidebar is organised by job | Accepted |
| [0011](0011-engagement-levels-limits-and-personal-copies.md) | Engagement levels, provider limits and a copy for each member | Accepted |
| [0012](0012-form-protection.md) | Public forms are guarded in layers; refused senders are told it worked | Accepted |
| [0013](0013-circles-on-mentorships.md) | A place in a Circle of Influence is a mentorship with the Lead | Accepted |
| [0014](0014-influence-sessions.md) | One Influence Session for the circle, one session row per member | Accepted |
| [0015](0015-running-circles-from-the-studio.md) | Staff run circles from the Studio; a member's request to move goes to staff only | Accepted |
| [0016](0016-territories-and-influence-journal.md) | Territories tag records; the Influence Journal is private unless the member shares an entry | Accepted |
| [0017](0017-influence-report-written-together.md) | The Influence Report is written together, counted from records, and never scored | Accepted |
| [0018](0018-confidential-lead-feedback.md) | Members give their Lead confidential feedback; a concern about a circle never reaches its Lead | Accepted |
| [0019](0019-promotion-path.md) | The Lead nominates, someone outside the circle assesses, the committee decides; training is finished first | Accepted |
| [0020](0020-network-view.md) | The network view: circles shown by generation, impact shown only as totals | Accepted |
| [0021](0021-give-placement.md) | Give an amount, we place it: gifts placed by urgency, on verified money only | Accepted |
| [0022](0022-lcasp-short-address.md) | LCASP lives at /projects/sts/lcasp/ (the short /lcasp forwards), in STS colours, with the team's internal terms left off | Accepted |
| [0023](0023-living-profiles.md) | People profiles fill themselves in from the record; Project Directors sit on the Board; the spotlight is "Trustees" | Accepted |
| [0024](0024-meeting-diaries-from-claude.md) | Meeting notes become diary entries through a Claude connector (OAuth, MCP); on-time attendance feeds commitment, CPI and quarterly certificates | Accepted |
| [0025](0025-profile-ai.md) | AI on People profiles: members draft their bio with AI and approve it; the assistants know the public team (no minors, no contact details) | Accepted |
| [0026](0026-profiles-in-search-and-impact-records.md) | Members' profiles in search engines (rich schema, noindex when thin or under 18, sitemap, IndexNow), printable impact records, and "Ask about" | Accepted |
| [0027](0027-profile-management-guards.md) | People profiles are managed through guards, in the Studio (checked input, no own profile, hiding with a reason, removal held for a second person) and in the member's portal (own row only; tagline, location, card photo; remove my profile); neither side undoes the other's choice; all audited | Accepted |
| [0028](0028-work-projects-and-face-recognition.md) | Projects members run (under an Afrovanguard project or alone), with evidence, reports and tagged people shown on profiles; opt-in, adults-only face recognition in group photos, run in the browser on this site, suggested and never decided | Accepted |
| [0029](0029-member-profiles.md) | Members build their own profile, editing it on the page itself: profession (flagged important), personal and business links, up to 12 pictures (Studio take-down with a reason; none for under-18s), projects as led, collaborated on or done alone, and meetings counted only when joined before the start | Accepted |
| [0030](0030-profile-on-joining.md) | Everyone gives a profile when they join: profession, where they are and a few lines about them, asked once before the portal opens, kept private on the account and in step with the People profile | Accepted |
| [0031](0031-project-activity.md) | Projects record their events and outside collaborations; the timeline and documentation are built from what the project holds, and drafts never show | Accepted |
| [0032](0032-coi-and-cpi.md) | Mentorship becomes COI at /coi/ (old links redirect); the member CPI is scored like the Africa GATES nominee CPI: attendance 45%, delivery 55%, out of 1000, 500 passes | Accepted |
| [0033](0033-love-exchange-in-newsletter.md) | Love Exchange needs from Africa GATES appear in the weekly newsletter, read from a public JSON feed, open needs only, links built here | Accepted |
| [0034](0034-taking-a-break.md) | A reminder at 75 quiet days and a break at 90, or a break the member takes; history kept, meetings in the break not counted, an automatic break ends on their next activity | Accepted |
| [0035](0035-own-commitment-certificates.md) | A member issues their own commitment certificate for last quarter once their CPI reaches 500; certificates show on the portal and the People profile | Accepted |
| [0036](0036-reference-letters.md) | Volunteer reference letters only after the record is checked (a check code ties the letter to it); below the standard, a reason and a second person; never your own; checkable and revocable | Accepted |
| [0037](0037-coi-onboarding-from-records.md) | COI onboarding is read from records: five steps that tick themselves, the next one first; the page takes seats and agenda from the code that enforces them | Accepted |
| [0038](0038-one-verification-hub.md) | Every document from Afrovanguard, the Academy, NGV, NextGen Genius and CACENTRE is checked at verify.afrovanguard.org.ng; each code is answered by its issuer, signed; a register covers letters no system makes | Accepted |
| [0039](0039-coi-onboarding-reminders.md) | A circle member who stalls on the five first steps gets one reminder a week for the next step, three at most per step, never while waiting for the Lead or on a break; the Lead sees each member's progress | Accepted |
| [0040](0040-testimonies-and-reviews-wall.md) | Testimonies about Afrovanguard and about members, read by AI, decided by people; never about yourself or a child; a homepage wall with photographs and the Google rating | Accepted |
| [0041](0041-botshield-site-wide.md) | Scanners, probe paths and scripted writes refused site-wide (`.htaccess` and `BotShield`); a signed browser-proof cookie; links in one-line fields dropped | Accepted |
| [0042](0042-public-project-record-and-gallery.md) | Projects published under their initiative only after a lead asks and independent staff review; children never named, photos only with consent; one gallery of albums and project photos | Accepted |
| [0043](0043-people-directory-at-scale.md) | People page: one Trustees section, one Patrons section after it, then a paged, searchable A–Z directory (feed for instant filtering) built for 1,000+ people | Accepted |
| [0044](0044-presentation-required-for-certificate.md) | Where a course requires the panel presentation, no certificate stands without it: held ones revoked, no override, restored on a pass | Accepted |
| [0045](0045-real-albums-and-one-page-hero.md) | The gallery as real albums (an index of covers, each album its own page, photos whole in justified rows); inner pages share one house hero (`pagehero.css`) | Accepted |
| [0046](0046-certificate-completion-scoring-and-partners.md) | No certificate before every lesson is complete; a presentation passes only with no criterion under 40% and starts from the panel median; Partners (past members) on People and project pages, from published records only | Accepted |
| [0047](0047-presentation-on-every-course-and-strict-lessons.md) | The panel presentation is required on every course (no off switch) and certificates held without a pass are swept once more; a lesson is complete only once read or watched to the end, after 75% of its length | Accepted |
| [0048](0048-partnership-enquiries-through-the-studio.md) | Partnership enquiries go through `/partner/` and a Studio inbox (owned queue, replies sent and logged from the Studio), not a mailbox | Accepted |
| [0049](0049-project-types.md) | Projects have a type (Solo, Collaborative, General) that decides who may be on them; staff can add evidence with a project, private until published | Accepted |
| [0050](0050-one-bio-limit-and-tidy.md) | One bio limit (`Bio::MAX`, 2,000) on every screen, and every bio tidied on save (spacing, capitals, full stops, bullets), words never changed | Accepted |
| [0051](0051-one-menu-and-folder-rewrites.md) | One site menu: the phone drawer lists exactly the desk links, each link in one menu; every folder `.htaccess` carries its pretty URLs; people lists cap at six on a phone | Accepted |
| [0052](0052-coi-onboarding-and-phone-people-page.md) | COI opens on the next step, circles are findable (waiting list said plainly, other levels shown), visitors get the guide; the people page has a phone layout (swipe rows, tap-to-open teams, sticky section bar); names sized to fit on every card | Accepted |
| [0053](0053-launchers-dock-on-a-phone.md) | On a phone a tucked launcher (Chioma, Accessibility) docks as a 24px edge tab that opens on one tap, instead of vanishing; "Ask Chioma" is in the phone menu | Accepted |
| [0054](0054-studio-team-runs-projects.md) | Members of the Studio team run projects like members (portal Projects page, chosen as lead); nobody still decides their own | Accepted |
| [0055](0055-staff-review-and-edit-projects.md) | Staff review and correct projects in the Studio (details, events; never their own; audited); profiles show published projects only; the evidence face reader reads small faces in tiles and never blocks a photo | Accepted |
| [0056](0056-african-languages-through-google-on-choice.md) | Read the site in 51 African languages: our own picker (Nigeria's first, searchable by country), Google's free translator loaded only once a visitor picks one; names kept; one suggestion, once | Accepted |
| [0057](0057-african-names-and-letters.md) | Translated pages keep Afrovanguard's names (terms list, structured data, self-describing links, people); the site's faces carry Africa's letters and scripts through unicode-range faces under the same family names (Noto, Gentium; renamed subsets) | Accepted |
| [0058](0058-cormorant-africa-and-projects-everywhere.md) | Africa's letters in headings built from Cormorant Garamond's own strokes (Gentium dropped); Source Sans web subsets renamed "Afrovanguard Sans" with licences shipped; Projects listed in every portal, vanguards may run them, others told why | Accepted |
| [0059](0059-cormorant-africa-from-sources.md) | Africa's letters added in Cormorant's own Glyphs master sources from the designer's strokes and compiled with fontmake, replacing 0058's boolean patching of finished fonts | Accepted |
| [0060](0060-people-spine.md) | The people spine: appointments (department, project, who you report to; never your own; leads need a second admin; placements synced), one membership status from the engagement level (alumni set by staff), private goals (counts only to staff), details saved only with consent | Accepted |
| [0061](0061-role-directory-and-task-statuses.md) | The framework's 93-role directory fills an appointment's department, kind, title and duties (the authority hold reads the directory's kind); deliverables and review dates; ten task statuses derived from existing fields, plus withdrawal with a reason | Accepted |
| [0062](0062-daily-alignment.md) | Daily Alignment: one approved version per focus area (never per person, never from a goal's words); AI drafts only, a second person approves; affirm, act, reflect; zodiac opt-in, labelled for fun, read nowhere else | Accepted |
| [0063](0063-cycles-of-influence.md) | Cycles of Influence: development communities by area of growth, separate from COI circles; staff see counts and invite by goals without names; joining is the member's choice; meetings recorded by the coordinator; closed with an outcome | Accepted |
| [0064](0064-people-dashboards.md) | "My Afrovanguard" (ten tiles, the member's own, linked to visible sections) and a counts-only institutional dashboard, both read live from the records; no table of their own | Accepted |
| [0065](0065-cycles-inside-coi.md) | Cycles of Influence are part of COI: circles belong to a cycle, membership includes circle members and Leads, progress from Influence Sessions; restructured People dashboard; CACENTRE tasks shown apart, never counted; appointments sent to CACENTRE's directory as display-only positions behind an off-by-default flag | Accepted |
| [0066](0066-gentium-book-plus.md) | Gentium Book Plus replaces Cormorant Garamond as the serif everywhere (web, mail, PDF card, images, certificates), as a quiet trial: Book Regular for 400–600, Bold for 700; Cormorant kept unused as a one-commit revert; docs corrected (Source Sans 3, not Montserrat) | Superseded by 0070 |
| [0067](0067-php-floor-no-raw-errors.md) | PHP 8.1 is the floor: dependencies pinned to it, Composer's platform check off, our own guard serves the branded 503 (or JSON) and logs the reason; CI tests on 8.1; hosting recommended on 8.2+ | Accepted |
| [0068](0068-sole-superadmin-acts-alone.md) | The only Super Admin acts alone: every second-person control (project decisions, money holds above ₦5,000, broadcast approval) gives way when exactly one Super Admin exists; all return the moment a second one is added | Accepted |
| [0069](0069-admin-token-manages-projects.md) | The admin token adds, edits and publishes projects (amends ADR 0055); the audit trail logs it as the token; money and member records keep the named-person rule | Accepted |
| [0070](0070-cormorant-with-gentium-letters.md) | Cormorant Garamond is the serif again (ends the ADR 0066 trial); its 28 hooked and open African letters (ɓ ɗ ƙ ƴ ɛ ɣ ʋ ʒ ɲ, capitals and more) are Gentium Book Plus's shapes, fitted to Cormorant's metrics and thinned to its stroke weights by one script; SIL credited in every file | Accepted |
| [0071](0071-events-month-calendar.md) | A month calendar at /events/calendar/: our events, Africa GATES' and the summit in one Monday-first grid with an agenda beneath (the agenda alone on a phone); built by `SiteEvents::month()`, same audience rules as everywhere (members' and team events only for them, never drafts), signed-in pages never cached; routed through the existing /events/{slug}/ rule | Accepted |
| [0072](0072-calendar-not-just-events.md) | The calendar is not just events: programme sessions from CACENTRE as weekly bands (the 2027 dates set there), the Afrovanguard Anniversary as the only holiday, and, signed in, the member's own schedule (from the portal's feed, theirs alone) and birthdays as each person chose who sees theirs | Accepted |
| [0073](0073-programme-year-structure.md) | The calendar shows the programme year's structure, not its outline: one line placing the month among sessions and breaks, session and break bands, a session's first and last days in the agenda only; the 2027 outline kept in CACENTRE's office notes, and its two dated summer items added as editable events (migration 0036) | Accepted |
| [0074](0074-projects-on-the-calendar.md) | Projects on the calendar: members and volunteers see every live project with dates; the public sees a project once its record is published or management staff announce its dates (title, initiative, dates and place only; never on a project they are on; audited) | Accepted |
| [0075](0075-the-seven-are-expressions.md) | The seven (Street-To-Stardom, Techome, MediaPro, KAP, Africa GATES, BEC, Career Hub) are "expressions"; "project" means the work members run; proper names and `/projects/` URLs unchanged | Accepted |
