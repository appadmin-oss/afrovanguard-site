# Team Chat: how it looks and why

Team Chat is at `/community/`, a page of its own. It used to be one view
inside the member portal. Owner of this note: the Systems Lead. Version: 2026-12-09.

## What it is modelled on

The layout follows Google Chat, which the team already knows from Google
Workspace. A few working habits come from Slack. Nothing is copied: the
colours, seal and names are Afrovanguard's own.

| Where | Pattern | Taken from |
|---|---|---|
| Both | A top bar: back to the portal with the seal, "Team Chat", one wide rounded search field, Portal, your initials | Google Chat |
| Desktop | The conversation and the member list are white cards with rounded corners on a tinted page | Google Chat |
| Desktop | A light sidebar: a "New channel" button at the top (admins only), then Saved items and Catch me up, then the channels as rounded rows; the open channel has a tinted highlight | Google Chat (layout); Slack (Saved, Catch me up) |
| Both | Each channel has its own coloured tile with "#" | Google Chat (space tiles); Slack ("#" channels) |
| Both | Channel header: tile, name, topic, then round icon buttons (pins, settings) and a members button with the count | Google Chat; Slack (members button) |
| Both | The member list opens from the members button as a card (desktop) or a full-screen sheet (phone), with a close button; the desktop remembers it | Google Chat, Slack |
| Both | Others' messages on the left: a small round avatar in the person's colour, name and time above a rounded grey bubble; yours on the right in a warm tint, time above, no name; one person's messages within 5 minutes are grouped | Google Chat |
| Both | Messages start from the bottom; a plain centred date line between days | Google Chat |
| Desktop | A floating action bar on a message under the pointer (react, reply in thread, save, pin) | Slack |
| Both | Replies open in a thread drawer beside the conversation | Slack |
| Both | The message box is one rounded field: Aa (formatting appears above when on), the text, a Send arrow that lights up only when there is something to send | Google Chat |
| Phone | The search field and the channel list are the home screen; each row shows the latest message, who sent it and when, bold with a dot when unread; Saved items and Catch me up are chips above the list; "New channel" floats bottom-right | Google Chat (Android/iOS) |
| Phone | A channel opens full screen with a back arrow; the phone's own Back returns to the list | Google Chat, WhatsApp |
| Touch | A tap on a message shows its actions, as there is no hover | Google Chat (long press), Slack mobile |

## Design v4 (9 Dec 2026): Afrovanguard's own voice

Google Chat's layout stays (top search bar, light sidebar, rounded cards).
What changed:
- **Identity:** titles in the brand serif (Cormorant Garamond); the seal with
  a gold ring; one line icon per channel (people, megaphone, sprout, cup, lock
  for private) in place of the rainbow of "#" tiles; gold for what is yours
  and what is new; a faint gold dot grid behind the messages.
- **Messages:** white bubbles with a tail on the first of a run; names in each
  person's colour; the time inside the bubble, bottom right.
- **Header:** the members button shows who is online as an avatar stack.
- **Message box:** a raised white field with a gold round Send.
- **Phone home screen:** a large title, then search, then chips (All, Unread,
  Saved items, Catch me up), then the channels as round icons with previews.
- **Fix:** on a phone, the channel loaded behind the list was marked read
  before anyone opened it, so its unread mark never showed. It is now marked
  read when it comes on screen (`tcp:view`).

### v4.1 polish

- Message actions are one set of line icons (react, reply, pin, assign,
  save, edit, delete), not emoji; "N replies" uses the reply icon.
- An empty channel shows a welcome: its icon, "Welcome to …", its topic.
- The thread drawer: a serif title with the channel, the chat paper behind
  replies, and a full-width reply box with a gold Reply. It closes when the
  channel changes (it used to stay open over the next channel).
- "Online now" under the channels on desktop.
- The message box says "Message General", not "Message #general".
- Fixes: the pin counter and the channel-settings gear showed even when
  hidden (a `display` rule beat `[hidden]`), so non-admins saw the gear; the
  site-wide focus ring drew a blue box inside the message box's own frame.

## Taken from WhatsApp (Dec 2026)

- **"N unread messages"**: opening a channel lands on a bar above the first
  message that arrived since you last read it (your own don't count). Replying
  clears it. The last-read point is the per-browser `av_chat_seen`.
- **Jump to latest**: scrolled up reading older messages, new ones no longer
  pull you to the bottom. A round button bottom-right takes you there and shows
  how many arrived meanwhile. Your own message always goes to the bottom.
- **Swipe to reply** (touch): drag a message right; past 56px it opens the
  reply thread, with a light vibration where the phone allows it.

Not taken: read ticks (there is no "read by" record, and the earlier redesign
removed ticks to cut clutter), voice notes and disappearing messages.

## Where it lives

- `community/index.php`: the page, and who may see it (org members; others go to the Community feed or sign-in).
- `partials/team-chat.php`: the markup.
- `portal/chat-panel.js`: the chat (messages, channels, threads, reactions). `portal/chat.php` is its API.
- `community/chat-page.js`: the page's behaviour (phone list and conversation, Aa, tap for actions).
- `community/chat-page.css`: the look above. The chat's base rules are in `portal/portal.css` (`.tc-*`).
- `portal/chat-badge.js`: the unread count on the portal's Team Chat link.

## How to check it

`php tests/run.php communitypage` checks the page, its access rules, the
links to it and each pattern above. To see it, open `/community/` on a phone
and on a computer while signed in with an `@afrovanguard.org.ng` account.

## Sources

- Google, Material Design 3 (navigation drawer, extended FAB, search bar): https://m3.material.io/components
- Google Workspace, "Get started with Google Chat": https://support.google.com/chat/answer/7655820
- Slack, "Slack for iOS 26": https://slack.com/blog/news/redesigning-slack-ios26
- Discord, "Improving our mobile experience": https://discord.com/blog/improving-our-mobile-experience
- CometChat, chat app design best practices: https://www.cometchat.com/blog/chat-app-design-best-practices
- MUI X Chat, message appearance (grouping by time): https://mui.com/x/react-chat/display/message-appearance/
