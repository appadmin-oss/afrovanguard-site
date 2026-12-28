# 0140: Today is one list for now

- **Status:** Accepted (2026-12-27). Supersedes the running order of ADR 0135.
- **Credits:** three designs were tried side by side. This one ("one list for now") was kept as the base. Two parts are grafted from the others:
  - from A: the Daily Alignment as one slim line under the greeting, and whole-row links with a chevron;
  - from C: the alignment's centred pull quote, and the daily motto as one serif line in the greeting.

## Context

The owner said of Today: "The layout UI, everything is just terrible", and asked for it done professionally, with the colours, typefaces and tokens kept.

Measured on a 390x844 phone, the first screen was the greeting and the Daily Alignment with three buttons, and nothing to act on. The page had:
- 14 sections, about 4,100px tall;
- 20 buttons, 6 of them in the strong style;
- 10 text sizes;
- 32 of 49 targets under 44px.

The owner then asked that the order and wording follow member psychology and importance, not features.

Research we applied:
- one filled button per screen (Material 3; Apple's prominent style for the most likely action);
- three text sizes and two big elements at most (NN/g);
- lists for similar items, and whitespace over boxes;
- no blank sections;
- a short home with depth one tap away (Headspace, Duolingo, Apple Health);
- the goal-gradient effect, the Zeigarnik effect, Hick's law, identity and belonging, positive framing, and the peak-end rule.

## Decision

- **Order.**
  - A compact greeting: the week line, the name, one identity line, and on a desktop the day's motto in serif italic (from C).
  - Directly under it, the Daily Alignment as one slim line (from A): a gold dot, "Daily Alignment", the first line of the statement in serif italic, and "Read" or "Affirmed ✓".
  - Then a celebration (only on the day) and the task bar.
  - Then ONE list, "Up next", like Slack's Activity, Linear's Inbox and Things' Today.
- **The alignment opens in place** to the statement as a centred serif pull quote (from C).
  - "I affirm. I act. I grow." is a plain button. Share and copy are quiet text links.
  - Reflect, plan and focus fold below.
  - It is shown once. It is not repeated in the side column.
- **The list is ranked by what matters to the member, not by feature.** Each row has a rank, and the list is sorted on it:
  - 1: late, refused or happening now;
  - 2: the ONE growth step;
  - 2.5: a plan they started and have not finished;
  - 3: what is due soon;
  - 3.5: a bill that is only due;
  - 4: community, the line written for them, and the announcement;
  - 5: the rest.
- **Bills.** A bill that is only due never takes the gold button. Five rows show, and the rest wait behind "Show N more" (Hick's law).
- **Rows.** Only the first row has a button, gold at normal width (`.hv-btn--gold`, `--hv-on-gold`); it is the one strong button on the page.
  - Every other row is a link as a whole, with a chevron (from A). A screen reader hears its verb + object.
  - An event row keeps one quiet text action ("Reserve", "Join now", "Add to calendar").
- **Words.**
  - Nearness, not distance: "1 step to your Digital Vanguard ID" and "N more steps to claim yours". It never says "Step 1 of 12" or "0 of N".
  - What was started says "Continue" ("Continue my book", "Continue the course", "Continue my plan") and is listed before what is new.
  - Membership reads "Renew to stay a verified member". There is no "Not paid", and no fear or guilt copy.
  - Community rows say the posts are from members.
- **Zero states say nothing:** no "0 of 12", "0 Quest points", empty attendance or mentorship, or an empty gift bar. An event at midnight shows its date only.
- **Side column (below on a phone).** One slim row each, which opens in place (`<details>`):
  - Your progress;
  - Your growth;
  - Google;
  - then the holiday gift and the year-end letter, so the page ends warm, not on a row of links (peak-end). The task links sit under the list, and "All events" sits in the events heading.
- **Type and targets.** One ramp, from tokens: `--hv-t-cap` 13, `--hv-t-body` 15, `--hv-t-lead` 17 (the motto and inputs, so a phone does not zoom), `--hv-t-head` 22, and the greeting at 32 on a phone and 34 on a desktop. Body text has a line height of 1.45 to 1.5; headings 1.15 to 1.25. Every target is at least 44px.
- **Craft rules** (measured with `getComputedStyle` on a phone and a desktop, light and dark):
  - Spacing only from 4, 8, 12, 16, 24, 32, 48 and 64. An offset that must line up with a row's text is built from two values on the scale (48 + 8, 48 + 24).
  - Three radii: 12 for controls and rows, 16 for cards, and round.
  - Two weights, 400 and 600. Bold elements are 600 too.
  - Gold only on the one primary button and on progress: the level, the next step, rings and bars, and the unaffirmed dot. Links, labels, the week line, the motto and the alignment's frame are neutral.
  - No card inside a card: the share menu is a row of buttons, not a tinted box.
  - One left edge for the cards' content (16px in).
  - Icons are 20px with one stroke (1.75), quieter than their text.
  - Buttons are padded about twice as wide as they are tall.
- **Colours and tokens.** No colours, typefaces or tokens changed. The cream band, gold and ink keep their meanings.

## Consequences

- The first phone screen now holds the greeting, the alignment line, the task bar and the first rows of the list, so the next step is still above the fold.
- Ranking lives in the view as presentation. The rows and their facts still come from `lib/`. If ranking is ever needed elsewhere, move it to a `lib/` class.
- No count of who else is taking part is shown on events. `SiteEvents` does not expose reservation counts, and we do not invent numbers. Add it to `lib/` first.
- There is no "You showed up N days this week". `EngageLevels::measure` gives points and the last active day, not a weekly count.
- An empty calendar adds nothing to the list. "A clear run" shows only when the list is otherwise empty.
- Tried and dropped:
  - Group headings inside the list ("Needs you", "This week"). They split one list back into the cards it replaced.
  - Two actions per event. The event's own page has both, so the row keeps one.
  - The alignment as a card after the list. It hid the day's statement; the slim line keeps it on top without costing the next step.

## Amendment (2026-12-28): brought into the live code

- Drafted in a preview copy as "0137"; renumbered 0140 because 0137 was already taken.
- Brought into the main code with the sidebar and You-page work it depended on: `PortalNav::YOU`, the hub sidebar with Settings in the footer, the Membership rows, the Wallet hero, and `portal/system.css`.
- Two fixes found while checking it in a browser:
  - the centred page heading took the 320px row width as its height, leaving a large gap under every page title. `.avp-head-t` now has `flex: 0 0 auto`.
  - the Settings title dropdown had no style. Plain dropdowns in a portal card now match the other fields (44px high).

## Amendment 1 (2026-12-28): the redesign is withdrawn, Today stays

- **Status:** Accepted (2026-12-28).
- **Why:** the owner found links missing from the portal after the redesign: the hub sidebar folded sections into tabs, so they no longer had their own row. The owner asked to revert everything and keep the portal home.
- **Decision:**
  - The sidebar, the You pages, Membership, Wallet, Tasks and the shared page system (`portal/system.css`) go back to how they were before commit 061008d5.
  - Today (`portal/views/today.php`, `home.css`, `home.js`), the year letter and the affirmation keep the redesign.
- **Consequence:** the sidebar shows every section again under its group headings, and the profile photo is back in the top bar.
