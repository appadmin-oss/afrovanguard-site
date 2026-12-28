# 0144: Expression mandates, Africa GATES back on the site, and Lives Reached from the Expressions

- **Status:** Accepted (2026-12-28).

## Context

The owner's Seven Expressions brief (19 December 2026) sets out what each Expression is for: its mandate, what it is responsible for, the projects and programmes it runs, and for some a 2027 target. The Expression pages did not say any of this. Africa GATES had no page here at all; its address redirected to afg.afrovanguard.org.ng. The home page claimed "10,000+ Lives Reached" as a fixed number. The seeded School Storm records counted 30,000 students in 2023 and 32,000 in 2024. The owner says the real figures are 3,000 and 2,000.

## Decision

1. **A Mandate section on every Expression page** (`lib/ExpressionMandate.php`, printed by `projects/_detail.php` straight after the overview). It has:
   - the mandate, and the 2027 target where the brief sets one;
   - the responsibilities, each with a short title;
   - the projects and programmes, grouped by purpose;
   - a strip of the seven Expressions, each with its part in 2027;
   - a fold-out with what every Expression answers for.

   The brief's internal routine (weekly meetings and minutes) stays off the public pages; a test refuses it.
2. **The hero button explores, it does not register.** An Expression is not a course. The first button reads "Explore …": it opens the Expression's own website when it has one (`'site'` in `lib/projects_content.php`), otherwise it goes to the Mandate section. Joining is the How to join section's job ("Join as a volunteer" or "Apply to join").
3. **Africa GATES has its page here again** (`local`, `site` = afg.afrovanguard.org.ng). The menus, the footer, the Expressions page, the home card and the sitemap link to `/projects/africa-gates/`. Only deeper old addresses (`/projects/africa-gates/<more>`) still go to the GATES site.
4. **Lives Reached is the Expressions' reach added up** (`lib/ExpressionReach.php`). It counts:
   - every project the impact reports name, under its Expression;
   - the people at events in records that staff published since.

   Records the reports seeded are not counted twice, and general work outside any Expression is left out. The figure is rounded down to the thousand: 12,000+ today. The static pages get it from `php tools/stamp-reach.php`, and a test fails while any page shows a stale figure.
5. **School Storm is 3,000 (2023) and 2,000 (2024).** The data is corrected in `lib/PastWork.php`. Seeded rows are fixed by `PastWork::correct` (`FIX_COUNTS`, migration 0077) only while they still hold the old number; a number staff changed is left alone. Every change is audited as `project_fix_seed`.

## Consequences

- The host's `.htaccess` still has the rule that sends all of `/projects/africa-gates/` away. It is not committed from here (`CLAUDE.md`), so the owner must change it on the host before the GATES page can be seen there.
- Browsers that followed the old 301 may keep going to the GATES site until their cache clears.
- After a project record is published, run `tools/stamp-reach.php` and upload the five pages it names.

## Amendment 1 (2026-12-28): the 2024 Summer School figure

The 2024 impact report's Alimosho Summer School section said "30,000 people reached". The owner confirmed it is the same corrected figure: 2,000 (`lib/ImpactReports.php`). The report is drawn from code, so no migration is needed. The about page's "30,000 students through School Storm" is the 2026 target, not a reach, and is unchanged.

