# ADR 0151: Campaigns and broadcasts that respond to members

- **Status:** accepted, 2026-12-29.

## Context

Campaigns (ADR 0123) and broadcasts sent every message to everyone on the list, at one time of day, whatever members did. Staff had no results to look at except a send count, and the AI drafting a campaign knew nothing about how earlier messages had done. Lists could only be built from centre, level, engagement, role and join date.

## Decision

1. **A campaign stops once a member has done what it asks.** Staff choose the stopping rule when drafting: they clicked a link in it (the default), signed in, checked in at a centre, or never stop. The first message always goes to everyone. A member who has done the thing since the campaign began gets no later messages. Each skipped message is logged per channel with code `acted`, so it is not tried again and the results can count it. The AI is told that later messages go only to people who have not responded yet, so each later message takes a different angle.
2. **Each member's best time.** A broadcast or campaign can be sent at each member's best time: the hour they most often click, reply or read, taken from `engage_levels.best_hour` and kept between 08:00 and 19:00 in their own time zone. Members with no history get the broadcast's own time. Every tracked link now records the channel it came on (`bcast:ID@email`), so clicks can be counted by channel.
3. **Results.** Each broadcast and campaign shows:
   - how many members it reached;
   - who clicked, and on which channel;
   - who signed in within 7 days;
   - who checked in at a centre within 14 days;
   - who stopped getting it because they had already acted.

   These come from the send log, the click signals, sign-ins and attendance. The campaign AI also gets the best and worst broadcasts with at least 10 members reached, with their real rates, and is told what tends to work.
4. **Smarter lists.** New rules:
   - checked in at a centre between two days;
   - no check-in since a day;
   - active since a day;
   - quiet since a day;
   - has a phone.

   Staff can also describe a list in plain words, and the AI turns the description into rules. Only rules the site has are kept, and anything left out is named. Staff see the count and a few names before they save. Nothing is saved until they do. No member's name goes to the AI.

## Consequences

- Clicks made before this change have no channel, so channel counts start from now.
- "Best time" depends on members having at least three timed actions; until then it uses the broadcast's own time.
- A member who acts between two messages gets no more, which is the point. Staff who want everyone to get every message choose "Never".
- The stopping rule is checked once per message per member; it is never undone for that message.
- Migration 0080 adds `engage_campaigns.exit_on`.
