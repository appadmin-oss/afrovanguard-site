# 0110: One place to start for settings, one order to read them

- **Status:** Accepted
- **Date:** 2026-12-23
- **Decided by:** the owner ("fix, improve, research, optimize and centralize the Afrovanguard settings")

## Context

A survey of the code found the settings in these places:

- **Two registries.** `AvSettings` holds credentials and integrations: 96 keys, edited in Rules & AI → Setup. `AvRules` holds the policy numbers.
- **About a dozen other screens**, each with its own settings: dues, sign-in policy, attendance, form protection and more.
- **About 90 environment names** that the Studio never showed.

Some of these caused real failures:

- A dropdown with nothing saved showed its first option. "AI for member messages" therefore read **off** while tailoring was on, the default (ADR 0109). That is one reason the AI looked dead when it was on.
- Member-message AI read the environment before `config.php`; the rest of the site reads the Studio, then `config.php`, then the environment.
- The Drive folder read an old environment name before the one set in the Studio.
- The NGV escalation days ignored `config.php`.
- Groq, the provider the site tries first for member messages and wishes, had no Test button. Nothing tested the AI the way the site actually uses it.

## Decision

- **One order:** the Studio, then `config.php`, then the environment, through `Config::get`. Member-message AI, the Drive folder and the NGV escalation days now follow it.
- **Defaults said out loud:**
  - A setting may declare `default`.
  - Every dropdown with no blank option must declare one, and a test checks this.
  - The Studio shows "Not set: X (the default)" instead of the first option.
- **More in the Studio:** these settings are read while the site runs, so they now appear in Setup:
  - Resend and the partnership-enquiry address;
  - read aloud (voice service, keys, voice, model);
  - the meeting recorder (who, where, how long, how much);
  - IndexNow and visit counting.
  - Number settings have a new `int` type with limits.
- **Kept out of the Studio on purpose:**
  - the database, APP_KEY, admin and cron tokens, the superadmin;
  - site addresses, file paths, Paystack keys (read at start-up, before the Studio's values apply).
  - A Studio account must not be able to change these.
- **One place to start:** Setup now has:
  - a search;
  - an index of its sections, each showing how many of its settings are set;
  - a list of the settings that live on other screens, linked.
- **Tests:**
  - every OpenAI-compatible provider with a key (Groq first) gets its own Test button;
  - "Test the AI as the site uses it" sends one request down the bulk route and says which provider answered, or why none did.

## Consequences

- A key that was only in `.env` still works. Setting it in the Studio now overrides it, as for every other key, and the screen says so.
- `AvRules` stays a separate store: it has validation, defaults and undo that credentials do not need. Setup links to it.
- Moving the other screens' settings (dues, fees, sign-in policy) into one table was not done. They keep their own validation and history; Setup links to each.
- To undo: remove the new keys from `AvSettings::DEFS`, and the environment values apply as before.
