# 0129: The season's greeting goes to every member on 25 December, by WhatsApp first

- **Status:** Accepted (2026-12-25)

## Context

The owner asked for WhatsApp messages to every member on Christmas Day. Two things already existed:
- the birthday greeting (ADR 0109), which already reaches every member with a phone, once, whatever channels they chose;
- the holiday gift (ADR 0124), open from 25 December to 6 January.

## Decision

`Engage::cronTick` sends a season's greeting to **every member** on 25 December. The owner asked for everyone:
- **When:** from 08:00 in each member's own time zone, once a year (send log kind `season`, ref the year).
- **To everyone:** whatever channels they chose, past the weekly WhatsApp cap, and even while they have paused messages.
- **WhatsApp** to every member with a usable phone number.
- **Email instead** when the member has no phone, WhatsApp is not set up, or their WhatsApp send failed for good (for example, a number WhatsApp refuses). The email goes on the next tick.
- **The portal bell** for everyone, so nobody is missed even without email.

The greeting:
- **opening:** "Season's greetings, {first}";
- **body:** thanks for the year;
- **gift:** while the holiday gift is open, either where to claim it by 6 January or that theirs is being prepared;
- **close:** "Rest well, and come back bold in 2027";
- **link:** the member's portal.

It uses the approved WhatsApp template, and it contains no religious words, like every member message.

It needs no second approver, like the birthday greeting: the wording is fixed here and reviewed in this change.

## Consequences

- **Every member gets the greeting on that day, every year,** until `SEASON_DAY` is changed or the block removed.
- **Without WhatsApp set up** (System → Member messages), everyone gets it by email and the bell instead. The cron sends up to 200 messages a tick, so a large membership goes out over a few ticks.
- **Undoing it:** remove the block in `Engage::cronTick`. Sends already logged stay in the log.

## Amendment (2026-12-25): the team directory, and people who have passed

The owner asked that everyone in the team directory gets the greeting, and that people who have passed get one too, tailored.

- **The team directory** (`team`, lib/people.php) lists people who may have no member account.
  - `Engage::seasonTeam` sends to each active entry with an email and no member account, after the members in each tick.
  - It uses WhatsApp when a phone is on any site account with that email (the directory holds no phone of its own), and email otherwise or once WhatsApp has failed three times.
  - Each person is sent it once a year (send log kind `season_team`, user_id = the directory row).
- **People who have passed** (`late`, ADR 0117), whether members or directory entries, get `Engage::rememberMessage`:
  - addressed to their family, who keep their phone and inbox;
  - it remembers them with gratitude;
  - no greeting to them, no gift line, no portal bell, and no religious words.

  This is the one exception to ADR 0117's "never contacted", at the owner's request. Birthdays still never reach them.
