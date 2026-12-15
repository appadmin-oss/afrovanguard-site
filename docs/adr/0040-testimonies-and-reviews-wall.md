# ADR 0040: Testimonies to profiles and to Afrovanguard, read by AI, shown on a wall

- **Status:** Accepted
- **Date:** 2026-12

## Context

People wanted to thank the members they worked with, and to say something about Afrovanguard itself. There was nowhere to do either. The homepage had no voices on it, and the Google rating sat on Google only. A public form that publishes text is a spam and abuse target, so it needed the same protection as the contact form, and more.

## Decision

- **Two targets, one table** (`testimonials`, migration 0025): a testimony is about Afrovanguard (`org`) or about one person (`person`, with a `team_id`). `lib/Testimonials.php` owns every rule. `testimonials/submit.php` and `testimonials/feed.php` are thin.
- **Spam first.** `FormGuard` (form `testimony`) runs before anything else: honeypot, Turnstile when set, page timer, browser proof, 5 an hour per IP, 3 a day per email. The endpoint adds `require_same_origin`, 6 an hour per IP, and a daily cap per target (15 for a person, 60 for Afrovanguard). No links anywhere in a testimony; email addresses and phone numbers send it to a person.
- **AI reads, people decide.** `Testimonials::screen()` asks the bulk model for `pass`, `review` or `block`, with the testimony passed as data and never as instructions. A pass publishes when `REVIEWS_AUTO_PUBLISH` is on (the default). A block is rejected. Anything else, an unreadable answer, or no AI at all, waits for a person.
- **Never about yourself, never about a child.** The sender's email may not be the member's email. Minors' profiles take no testimonies and none of theirs are shown, on the profile or the wall.
- **The person it is about** sees every testimony about them, published or pending, and may hide one from their profile. They cannot edit or delete it.
- **Staff** (Studio > People > Reviews, management only): publish, reject, hide, feature on the homepage, erase. Never a testimony they wrote or one about themselves. Taking down a published one needs a reason. Erasing needs a reason and a second admin (`Approvals`, op `testimony_erase`). All audited.
- **Public shape** carries the first name and surname initial, the line, the words, the rating and the photo. Never the email, AI notes or the decision.
- **The wall** on the homepage and at `/testimonials/`: Afrovanguard testimonies and featured person ones, with real photographs between them (Studio-managed, the site's own photos by default) and one tile for the Google rating.
- **Google reviews** through the Places API (New), on an API key (`GOOGLE_PLACES_KEY`, `GOOGLE_PLACE_ID`): the rating, the count and up to five reviews, linked back to Google. Cached for `GOOGLE_REVIEWS_CACHE_MIN` minutes (0 turns the cache off).

## Alternatives

- **Full Google review sync** (the Business Profile API) reads every review and allows replies, but needs the owner's OAuth and Google's approval of API access. Rejected for now; the Places path needs only a key and can be swapped later without touching the wall.
- **Hand moderation only.** Rejected: slow for kind words, which are most of them. AI with a person behind every doubt keeps the queue short.

## Consequences

- Without `GOOGLE_PLACES_KEY` the Google tile is not shown. The Places reviews field is billed by Google, and Google's terms limit caching; set the cache to 0 if in doubt.
- Turning `REVIEWS_AUTO_PUBLISH` off sends every testimony to a person.
