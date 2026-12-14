# Members' profiles in search engines: research and plan (December 2026)

**Question:** How can every Afrovanguard member who is on the People page appear well when someone searches their name on Google, Bing or another search engine? And how can that keep happening without anyone chasing it?

**Short answer:**
- No site can guarantee a rich result or a knowledge panel.
- A search engine lists a profile well when the page is about one real person, says something specific about them, and is confirmed by their other profiles.
- The page must also carry structured data that says only what is visible on it.
- The site now does all of this for every member who has a profile worth listing. It tells the search engines automatically when a profile changes, and it prompts members whose profiles are too thin.

## What the search engines say

**Google: ProfilePage structured data** ([Search Central][g-profile]).
- **Which pages qualify:** Google calls the markup "designed for any site where creators (either people or organizations) share first-hand perspectives". It lists "an employee page on a company website" as a valid use.
- **One person per page:** the primary focus of the page must be a single person who is affiliated with the site.
- **Required and recommended properties:**
  - required: `mainEntity` (a Person), with a `name`;
  - recommended on the Person: `alternateName`, `description`, `identifier`, `image`, `sameAs`, `interactionStatistic` and `agentInteractionStatistic`;
  - recommended on the page: `dateCreated` and `dateModified`.
- **Statistics:** they must be "about the platform that the profile page is hosted on". `agentInteractionStatistic` with `WriteAction` counts what the person wrote here.
- **Images:** never "a default image, icon, or placeholder image".
- **General rules** ([structured data guidelines][g-guidelines]):
  - mark up only information that is visible to the user;
  - no blank pages made to hold structured data;
  - a rich result is never guaranteed.

**Google: thin pages and author signals.**
- Google says E-E-A-T is not a score or a direct ranking factor ([Search Engine Land][sel-eeat], [SEL myths][sel-myth]).
- A boilerplate bio repeated on every profile does not help.
- Google's own representative suggested that pages which matter little to visitors can simply be noindexed ([SEJ][sej-author]).
- So a profile with nothing to say is better kept out of the index until it has something to say.

**Knowledge panels.** These are earned, not set up. Practitioner guides ([Search Engine Land][sel-kp], [Search Engine Journal][sej-kp], [Semrush][semrush-kp], [Schema App][schemaapp]) agree on a few points:
- Have one "entity home": a page that is plainly about the person and carries Person markup.
- Point to the person's other authoritative profiles (LinkedIn and so on) with `sameAs`.
- Make sure their name, post and organisation say the same thing everywhere.
- Even then, a panel takes months and is never promised.

These sources are SEO vendors, not Google.

**Bing, and the engines that use it.**
- **Bing reads schema.org in JSON-LD** ([Bing blog, JSON-LD support][bing-jsonld]; [schema.org launch][bing-schema]), and its Webmaster Guidelines say structured data helps it understand a page ([SEL on the guidelines][sel-bing]).
- **IndexNow lets a site tell engines about changes straight away** ([IndexNow FAQ][in-faq], [documentation][in-docs]).
  - One request to `api.indexnow.org` reaches Bing, Yandex, Naver, Seznam and Yep.
  - The site proves it owns the key with a plain-text key file, which must return 200 with no redirect ([specification][in-spec], [Yandex][yandex-key]).
  - Google does not take part, so Google is reached through the sitemap.
- **Others:** Yahoo, DuckDuckGo and the web search used by several AI assistants draw largely on Bing's index. That is widely reported, but these sources did not confirm it.

**The law, for members under 18.**
- Nigeria's Data Protection Act 2023 treats anyone under 18 as a child (sections 31 and 65), and processing a child's data needs a parent's or guardian's consent ([KPMG review][kpmg], [FPF][fpf], [Aluko & Oyebode][ao]).
- We found nothing that settles whether putting a child in a search engine is a separate act. We therefore took the safe reading: **no member under 18 is offered to any search engine.**

## What we built (ADR 0026)

| Need | What the site now does |
|---|---|
| A page that is plainly about one person | The profile page carries `ProfilePage` with a `Person`. It holds the name, post, the description shown on the page, the organisation (`worksFor`, `memberOf`), location, Academy certificates (`hasCredential`, with check links), Volunteer of the Month (`award`), Diary articles written (`agentInteractionStatistic` with `WriteAction`) and `dateCreated`. |
| `sameAs` | Only the links the member chose, and only if each passes the existing check that it is https on that network's own host. Never their email. |
| No placeholder images | `image` appears only for a real photo, never the initials. |
| No thin pages | A profile is indexable when it has a bio of 80 characters or more, or a record to show. Otherwise it is served `noindex, follow` and kept out of the sitemap and IndexNow. Members under 18 are always noindex, and their structured data carries the name only. |
| Google finds every profile | `sitemap.xml` lists every indexable profile, with its photo. |
| Bing and the others find changes the same day | `lib/IndexNow.php`: the key file is at `/indexnow.txt`. A daily job sends only the profiles that changed, including those that left, so the engines drop them. If a submission is refused, it is sent again the next day. The test suite never sends anything. |
| Owners can prove the site is theirs | Set `AV_GOOGLE_SITE_VERIFICATION`, `AV_BING_SITE_VERIFICATION` or `AV_YANDEX_SITE_VERIFICATION`, and the meta tag appears on every page. |
| A record of each member's impact | `/people/<id>-<slug>/impact/` shows the member's work on one page. Each item links to its proof: project page, certificate check, commitment certificate check or Diary article. It is read live, printable and saveable as PDF, and `noindex` so it never competes with the profile. It shows no CPI or percentages. |
| Visitors' questions | "Ask about <name>" answers from that profile alone. An answer is replaced by "The profile does not say." if it gives a number the profile does not, an email, a link or a banned word. It is not offered for anyone under 18. |
| Members know what to fix | The portal card says whether search engines can list the profile, with a checklist: photo, bio, a link, record shown. "Draft my bio with AI" (ADR 0025) writes the first draft. |
| Nobody has to chase it | The daily task "People in search" sends changes to IndexNow, rebuilds the sitemap when profiles change, and sends a portal reminder once a month to each adult member whose profile is too thin. It shows on the Studio's AI Ops board like the other tasks. |

## Running it (the organisation's operating tests)

**Owner.** The Media Director, or whoever the Studio names for the People page. Write the name here when it is agreed: ______.

**One-time setup, about 30 minutes, by the owner:**
1. Add the site to [Google Search Console][gsc] and to [Bing Webmaster Tools][bwt]. Bing can import the site straight from Search Console.
2. Put each console's verification code in the server environment as `AV_GOOGLE_SITE_VERIFICATION` and `AV_BING_SITE_VERIFICATION`, then click Verify in each console.
3. In both consoles, submit `https://afrovanguard.org.ng/sitemap.xml`.
4. Open `https://afrovanguard.org.ng/indexnow.txt`. It should show the key and nothing else.
5. Check one rich profile with Google's [Rich Results Test][rrt]. It should show a valid ProfilePage.

**Monthly, by the owner, about 10 minutes:**
- The AI Ops board shows "People in search: IndexNow, sitemap, profile nudges", and its last run was within the past day.
- Search Console's coverage report shows profiles indexed and none with errors.
- The Rich result status report shows no ProfilePage errors.
- Count the members nudged against last month. A falling number means profiles are filling in.

**What proves it works:**
- `tests/personimpact.test.php`: 53 checks. Each of 23 guards was broken once, and a test failed every time.
- Search Console's indexed-page count for `/people/`, month on month.

**What it does not do:**
- It cannot guarantee a knowledge panel or a particular ranking.
- It does not put a member on the People page; that is still their own choice (ADR 0023).
- It never lists a member who is under 18.

## Sources

[g-profile]: https://developers.google.com/search/docs/appearance/structured-data/profile-page
[g-guidelines]: https://developers.google.com/search/docs/appearance/structured-data/intro-structured-data
[rrt]: https://search.google.com/test/rich-results
[gsc]: https://search.google.com/search-console
[bwt]: https://www.bing.com/webmasters
[sel-eeat]: https://searchengineland.com/google-eeat-misconceptions-437445
[sel-myth]: https://searchengineland.com/myth-manufacturing-author-e-e-a-t-440675
[sej-author]: https://www.searchenginejournal.com/author-archive-pages-and-e-a-t/431677
[sel-kp]: https://searchengineland.com/guides/google-knowledge-panel
[sej-kp]: https://www.searchenginejournal.com/knowledge-panel-for-person/410337/
[semrush-kp]: https://www.semrush.com/blog/google-knowledge-panel
[schemaapp]: https://www.schemaapp.com/schema-markup/how-schema-markup-helps-you-gain-or-enhance-a-google-knowledge-panel/
[bing-jsonld]: https://blogs.bing.com/webmaster/august-2018/Introducing-JSON-LD-Support-in-Bing-Webmaster-Tools
[bing-schema]: https://blogs.bing.com/search/June-2011/Introducing-Schema-org-Bing,-Google-and-Yahoo-Uni
[sel-bing]: https://searchengineland.com/bing-updates-its-webmaster-guidelines-336915
[in-faq]: https://www.indexnow.org/faq
[in-docs]: https://www.indexnow.org/documentation
[in-spec]: https://specification.website/spec/seo/indexnow/
[yandex-key]: https://yandex.com/support/webmaster/en/indexnow/key.md
[kpmg]: https://assets.kpmg.com/content/dam/kpmg/ng/pdf/nigeria-data-protection-act2023_kpmg-review.pdf
[fpf]: https://fpf.org/blog/nigerias-new-data-protection-act-explained/
[ao]: https://aluko-oyebode.com/insights/child-data-protection-in-nigeria/

- Google, *Profile page (ProfilePage) structured data*: [developers.google.com][g-profile]
- Google, *Introduction to structured data, guidelines*: [developers.google.com][g-guidelines]
- Search Engine Land, *Debunking common Google E-E-A-T misconceptions*: [link][sel-eeat]; *The myth of manufacturing author E-E-A-T*: [link][sel-myth]
- Search Engine Journal, *Author archive pages and E-A-T*: [link][sej-author]; *Knowledge panel for a person*: [link][sej-kp]
- Search Engine Land, *Google Knowledge Panel guide*: [link][sel-kp]; Semrush: [link][semrush-kp]; Schema App: [link][schemaapp]
- Bing, *Introducing JSON-LD support in Bing Webmaster Tools*: [link][bing-jsonld]; *Introducing schema.org*: [link][bing-schema]; Search Engine Land on the Bing Webmaster Guidelines: [link][sel-bing]
- IndexNow, *FAQ*: [link][in-faq]; *Documentation*: [link][in-docs]; specification.website: [link][in-spec]; Yandex, *IndexNow key*: [link][yandex-key]
- Nigeria Data Protection Act 2023: KPMG review: [link][kpmg]; Future of Privacy Forum: [link][fpf]; Aluko & Oyebode on children's data: [link][ao]
