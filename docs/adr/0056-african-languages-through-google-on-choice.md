# ADR 0056: Read the site in African languages: our own picker, Google's free translator, loaded only on choice

- **Status:** Accepted
- **Date:** 2026-12

## Context

The owner asked for "language support … a smart free integration to support ALL major African languages", then "real integration! Smart functional modern", and chose "Own picker + Google".

- The site is written in English. Writing and maintaining it by hand in dozens of languages is not possible for the team.
- The only free engine that covers the major African languages is Google's website translator. It has Hausa, Yoruba, Igbo, Fulfulde, Kanuri, Tiv, Swahili, Amharic, Somali, Zulu, Wolof, Twi and about forty more.
- Google's own widget is a grey drop-down with Google's banner. It shifts the page down and offers more than a hundred languages in no useful order.
- Loading it on every page would send every visitor's page to Google whether they wanted a translation or not.

## Decision

- **Our own picker.** A globe button sits beside search in the header and the phone menu. It opens a searchable list (`assets/site/lang.js`, `lib/SiteLanguages.php`).
  - It lists 51 languages, each checked against Google's engine.
  - The six spoken in Nigeria come first. Then the rest of Africa, A–Z. French and Portuguese come last.
  - Each language shows in its own name, with the English name and where it is spoken. A search finds a language by its name or by a country ("Kenya" finds Dholuo, Oromo, Somali, Swahili).
  - On a phone it is a bottom sheet. Below 480px the header has no room, so the globe is in the phone menu.
- **Google only on choice.** Nothing is loaded from Google until a visitor picks a language.
  - The page then translates in place. The choice is kept in Google's own `googtrans` cookie, so the next page opens in the same language.
  - English removes the cookie and reloads a clean page.
  - If the translator cannot be reached, the picker says so and stays in English.
  - Google's banner and tooltips are hidden; the page does not shift.
  - Arabic turns the page right to left.
- **Names are kept.** The brand and the picker itself are marked `notranslate`.
- **A suggestion, once.** When the browser's language is one in the list (not English), a bar offers it once ("Kiswahili? Read Afrovanguard in Swahili.").
  - It waits for the cookie notice to be answered and for Chioma's greeting to go. Chioma waits while it is up. One prompt at a time.
  - On a phone it sits above the floating launchers.
- **The security policy.** Both copies (`lib/security.php` and `.htaccess`) allow the translator's hosts:
  - scripts: translate.google.com and translate.googleapis.com;
  - translations: translate-pa.googleapis.com;
  - its stylesheet: www.gstatic.com.
  - Without this the live site would have refused the translator. This was checked in a browser under the old policy.
- **Privacy.** The privacy policy names the cookie and says Google is reached only after a visitor picks a language.

## Consequences

- Translations are machine translations. They read well for Hausa, Yoruba and Swahili, and less well for smaller languages. Nothing the organisation publishes is legally binding in translation; the English page stands.
- Google could change or withdraw the free website translator. If it does, the picker says the translator cannot be reached, and the site stays in English. Moving to a paid API would change only `loadEngine()` and `drive()`.
- Adding a language is one line in `LANGS`, after checking Google's engine has it. The test pins the list.
