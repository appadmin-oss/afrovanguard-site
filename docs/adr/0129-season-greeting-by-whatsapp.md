# 0129: The season's greeting goes to every member by WhatsApp on 25 December

- **Status:** Accepted (2026-12-25)

## Context

The owner asked for WhatsApp messages to every member on Christmas Day. Two things already existed:
- the birthday greeting (ADR 0109), which already reaches every member with a phone, once, whatever channels they chose;
- the holiday gift (ADR 0124), open from 25 December to 6 January.

## Decision

`Engage::cronTick` sends a season's greeting the same way as the birthday greeting:
- by WhatsApp;
- on 25 December, from 08:00 in each member's own time zone;
- once a year (send log kind `season`, ref the year);
- past the weekly WhatsApp cap, and whatever channels the member chose;
- never while they have paused messages, and never without a phone.

The greeting:
- **opening:** "Season's greetings, {first}";
- **body:** thanks for the year;
- **gift:** while the holiday gift is open, either where to claim it by 6 January or that theirs is being prepared;
- **close:** "Rest well, and come back bold in 2027";
- **link:** the member's portal.

It uses the approved WhatsApp template, and it contains no religious words, like every member message.

It needs no second approver, like the birthday greeting: the wording is fixed here and reviewed in this change.

## Consequences

- **Every member with a phone gets one WhatsApp message on that day, every year,** until `SEASON_DAY` is changed or the block removed.
- **It sends only if WhatsApp is set up** (System → Member messages shows it ready). The cron sends up to 200 messages a tick, so a large membership goes out over a few ticks.
- **Undoing it:** remove the block in `Engage::cronTick`. Sends already logged stay in the log.
