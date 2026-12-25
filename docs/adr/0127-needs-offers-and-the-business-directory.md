# 0127: Needs and offers, matched by skill and checked by staff; the members' business directory; ideas for improvement

- **Status:** Accepted (2026-12-25)

## Context

The 2027 framework asks for four things:
- members posting needs and offers ("Love Exchange"), matched to the people who can help;
- a business directory, so members patronise each other;
- a way to send ideas and feedback.

What already existed:
- Love Exchange is Africa GATES' neighbour-to-neighbour giving. A Love Station checks every need in person before it is public. The site reads its public feed (lib/LoveExchangeFeed.php, ADR 0033).
- Members list skills on My growth (MemberDetails).
- Batch 1 (ADR 0125) added a business with an opt-in to list it.
- Members could propose project ideas, which staff take up or decline (MemberPicks, ADR 0086).

## Decision

**`lib/MemberExchange.php`** has two tables, `member_exchange_posts` and `member_exchange_replies` (migration 0069). Members use them through a new portal section, Exchange, for org members only, beside Community.

- **Posting.** A member posts a need or an offer:
  - a category (Love Exchange's own, plus skills, work and business);
  - an optional skill from the profile's list;
  - a title and a few lines.
  - At most three are open at a time. Posts close themselves after 60 days, and the poster can close their own.
- **Checked before anyone sees it,** as Love Stations do:
  - Staff decide in the same Studio list as members' picks and ideas, under the same gate (named staff, `member_pick_decide`). The shared admin token cannot decide.
  - Nobody decides their own post. A decline needs a reason the member sees.
  - A post is decided once, and each decision is audited.
- **No money here.** Links, emails, phone numbers and account numbers are refused in posts and answers. The member is pointed to Finance requests, where two people check money.
- **Matching.**
  - A shown need with a skill brings a bell to up to ten active members who list that skill, the poster's centre first, never the poster.
  - It is marked "Matches your skills" at the top of their board.
  - Nobody sees anyone else's skills.
- **Answers.**
  - "I can help" (or "I would like this") with a line, one per member per post, never to one's own.
  - Only the poster reads answers, with the helper's first name and centre, and gets a bell.
  - The board shows posters by first name and centre only.
- **Love Exchange's checked needs** from GATES appear under the board when the feed is set. Nothing is copied into this site.

**The business directory** lists members who ticked "List it in the members' business directory", with a name and a sector, while they are active.
- It shows the owner's first name and centre.
- Members can filter it by sector or a word.
- Only signed-in org members see it.

**Ideas.**
- `member_project_ideas` gains `kind`: a project, or an improvement to how Afrovanguard works.
- The form on My growth is now "Share an idea". The joining step still sends projects.
- Staff see the kind, and the member's bell names it.

## Consequences

- **Undoing it:**
  - Remove the section and the class. The tables can stay.
  - Ideas without a kind read as projects.
- **The Studio queue grows** by one kind of row. If posts become many, they may need their own list.
- **Not done:**
  - no messaging between members here: they meet through Team Chat;
  - no public (signed-out) directory;
  - no payments between members.
