# Form protection

How the public forms keep out spam and abuse, and how to run it. The code is `lib/FormGuard.php`; the decision is ADR [0012](adr/0012-form-protection.md); the tests are `tests/formguard.test.php`.

## Which forms

Contact and mentor sign-up (`process-contact.php`), birthday wishes (`process-wish.php`), Diary subscribe and comments (`diary/api.php`), NGV registration (`academy/ngv/register.php`) and summit tickets (`academy/dns/index.php`).

The safeguarding report form is deliberately left out. A report must reach the safeguarding desk at once, so it never waits in a queue (ADR 0012).

## What happens to a submission

Each form calls `FormGuard::check()` before it does anything. The answer is one of four:

| Answer | What the sender sees | What happens |
|---|---|---|
| pass | The form's usual reply | The form carries on. |
| held | "Sent" | Nothing is sent. The fields wait in Studio > Oversight > Form protection for a person. |
| blocked | "Sent" | Nothing is sent and nothing is kept but the log line. |
| limited | "Too many tries from here. Please wait a while and try again." | Nothing is sent. |

Blocked and held senders are told it worked, so a spammer learns nothing from the reply. A person who is only sending too often is told the truth.

The checks, cheapest first:

1. **Honeypot.** A hidden field people never fill. Filled: blocked.
2. **Block list.** Kept by staff: an IP or range (v4 or v6), an email, an email domain (and its subdomains), a phone number (however it is typed), a name, a phrase, or a country. Entries can have an end date, and each counts its hits.
3. **Limits.**
   - One IP: 6 an hour on one form.
   - One IP: 40 a day across every form (`AV_FORMGUARD_IP_DAY`; a school or café shares one IP, so keep it generous).
   - One email: 4 a day on one form.
4. **Automatic block.** An IP or email refused 5 times in 24 hours is blocked for 7 days. These entries say "Automatic" and can be removed like any other.
5. **Cloudflare Turnstile**, when its keys are set. In "score" mode a failed check adds 4 to the score; in "required" mode it blocks.
6. **Spam score** from the text. Each signal adds points:
   - more than one link: 2 for each extra link;
   - a link shortener (bit.ly and the like): 3;
   - each spam phrase (SEO, crypto, casino…): 3;
   - the same text sent before in the last 7 days: 4, or 9 from the third copy;
   - the form sent less than 2.5 seconds after the page opened: 4;
   - a disposable email address: 4;
   - more than 40 letters, mostly capitals: 2.

   A score of 5 or more is held. 9 or more is blocked.

## Setting it up

In Studio > System > Form protection:

- **Cloudflare Turnstile site key** and **secret key.** From Cloudflare > Turnstile > Add site (free). Leave both blank to run without Turnstile; everything else still works.
- **When Turnstile fails:** "score" (the default) or "required". Start with "score". Use "required" only during an attack: a visitor whose browser blocks Cloudflare's script cannot send at all.
- **Submissions a day from one IP:** blank means 40.

Country blocks only work when the site is behind Cloudflare. The country comes from Cloudflare's `CF-IPCountry` header, and the site believes it only when the request came from a Cloudflare address (or a proxy listed in `AV_TRUSTED_PROXIES`). A request sent straight to the server has no country.

## Day to day

Studio > Oversight > Form protection has three parts.

- **Held.** Read each one, then:
  - **Release** emails it to the staff address (`ADMIN_EMAIL`) with the sender as reply-to. The form is not run again, so a released NGV application or summit ticket must be entered by hand.
  - **Discard** throws its fields away. It can also block the sender's IP, email or email domain in the same step.
- **Block list.** Add or remove entries. You cannot block a range wider than /8 (IPv4) or /32 (IPv6), or a range that includes your own connection: ask someone on another connection.
- **Last 7 days.** Counts by form and answer, and the IPs refused most.

Every block, unblock and release is in Activity, with who did it.

## What is kept, and for how long

- Every decision is logged in `form_events` with the IP, country, email, name, a hash of the text and its first 400 characters.
- Only a held submission keeps its full fields. Discard deletes them at once. A released one keeps them until the 30-day cleanup below.
- Decisions older than 30 days are deleted, with their IPs. The daily cron does this (`tasks/cron.php`), and so does 1 in 50 submissions.
- Block entries that ended more than a month ago are deleted.

## When something goes wrong

- **A real person says the form "worked" but nobody got it.** Look for their email under Held, then in the Last 7 days list. If a block list entry caught them, remove it and release anything held.
- **A flood of spam gets through.** Set "When Turnstile fails" to "required", block the IPs at the top of the Last 7 days list, and add a phrase entry for the words they share.
- **Everyone at one place is told to wait.** They share one IP. Raise "Submissions a day from one IP".
