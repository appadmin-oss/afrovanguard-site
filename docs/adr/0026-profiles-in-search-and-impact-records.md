# 0026 — Members' profiles in search engines, their impact records, and "Ask about"

- **Status:** Accepted (2026-12). Batch P7 in `docs/enforcement.md`; `lib/PersonImpact.php`, `lib/IndexNow.php`, `ProfileAi::answer`; `tests/personimpact.test.php`; research in `docs/research/2026-12-people-in-search.md`.

## Context

Leadership asked for every member to have a rich profile on Google, Bing and the other search engines. They also asked for a smart document of each member's impact, a box for visitors to ask about a person, and for all of it to run by itself.

Before this change:
- the profile page carried only a minimal Person: name, post and photo;
- no profile was in the sitemap;
- nothing told Bing or the others when a profile changed;
- every profile, however thin, was offered for indexing.

## Decision

1. **What a profile tells search engines.** It carries schema.org `ProfilePage` with a `Person` (`PersonImpact::jsonld`), following Google's rules: only what the page shows, and no placeholder image.
   - The Person includes:
     - the post, the visible description and the organisation;
     - `sameAs` from the links the member chose (checked as before; never their email);
     - Academy certificates and Volunteer of the Month;
     - Diary articles written, as a `WriteAction` count on this site.
   - For anyone under 18, the structured data carries only the name.

2. **Only profiles with something to say are indexed** (`PersonImpact::indexable`).
   - A profile qualifies with a bio of at least 80 characters, or a record to show.
   - A thinner profile is served `noindex, follow`, and is left out of the sitemap and IndexNow until it fills in.
   - Anyone under 18 is never indexed, whatever their profile says (Nigeria Data Protection Act 2023, section 31; see the research).

3. **Every search engine finds the profiles.**
   - **Google:** indexable profiles are listed in `sitemap.xml`, with photos.
   - **Bing, Yandex, Naver, Seznam and Yep:** `lib/IndexNow.php` sends them only the profiles that changed, including those that left search.
     - The key file is at `/indexnow.txt`.
     - A refused submission is sent again the next day.
     - IndexNow is off for anything but a public https host, and the test runner sets `AV_INDEXNOW=0`.
   - **Proof of ownership:** the Google, Bing and Yandex verification tags come from the environment, so owners can prove the site is theirs without a code change.

4. **The impact record.** `/people/<id>-<slug>/impact/` is a printable page of the member's work, read live from the record (`PersonImpact::forMember`).
   - Each item links to its proof: project page, Academy certificate check, commitment certificate check, or Diary article.
   - It shows no CPI and no percentage. A commitment certificate says the standard was met, not by how much.
   - It is `noindex`, so it never competes with the profile.
   - A hidden record, or a member under 18, sends the visitor back to the profile.

5. **"Ask about <name>".** A box on the profile asks `people/ask.php`, which calls `ProfileAi::answer` and answers from that profile alone.
   - **What goes into the prompt:** the facts the page shows, plus the member's bio. The visitor's question and the bio are both marked as data.
   - **When an answer is replaced** with "The profile does not say.":
     - it gives a number that is not in the facts or the bio (a number from the question does not count);
     - it gives an email or a link;
     - it uses a banned word.
   - **Limits:** the endpoint is same-origin and POST only. Each visitor gets 8 questions in 10 minutes, and each profile 150 a day, which caps the cost.
   - **Privacy:** questions are not stored.
   - **When it is hidden:** for anyone under 18, and when no AI provider is set up.

6. **It runs itself.** The daily rung `people_search` (cron, shown on the AI Ops board):
   - sends changes to IndexNow;
   - rebuilds the sitemap when profiles changed;
   - sends each listed adult member whose profile is too thin one portal reminder a month (never email), saying what to add.

   The portal card shows the same checklist: photo, a bio, a link, the record shown.

## Consequences

- "All members" means all who chose to be on the People page (ADR 0023) and are 18 or over. Nobody is published to a search engine without having opted in to the People page.
- Thin profiles disappear from Google until they fill in. This is deliberate: an index full of near-empty pages about named people helps nobody.
- A knowledge panel is not something the site can grant. This gives each member the best foundation for one: an entity home, `sameAs` links, and consistent facts.
- `PersonRecord::forMember` now also returns the projects, teams, certificates, writing and Volunteer of the Month behind the timeline. Its existing fields are unchanged.

## Alternatives considered

- **Index every listed profile:** this would put thin pages in front of Google, and would publish children.
- **An AI-written impact narrative on each public page:** model text would appear under a person's name with nobody checking it. The record's own sentences, each with its proof, are both more useful and safe.
- **Pinging Bing's own IndexNow endpoint rather than the shared one:** the shared one reaches every participating engine with one request.
