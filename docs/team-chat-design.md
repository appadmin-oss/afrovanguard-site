# Team Chat: how it looks and why

Team Chat is at `/community/`, a page of its own. It used to be one view
inside the member portal. Owner of this note: the Systems Lead. Version: 2026-12-09.

## What it is modelled on

People in the team already use WhatsApp every day and some use Slack, so the
chat borrows their habits rather than inventing new ones.

| Where | Pattern | Taken from |
|---|---|---|
| Desktop | A dark sidebar: who you are (Afrovanguard, back to the portal) at the top, then search, Saved items and Catch me up as menu rows, then the channels; the open channel is highlighted in gold | Slack |
| Desktop | A one-line channel header: `# name`, the topic, then quiet icon buttons (pins, settings) and a members button with the count | Slack |
| Desktop | The member list is a column that opens from the members button and closes with ×; it stays as you left it | Slack |
| Desktop | Messages start from the bottom, newest last, under a dated line across the stream | Slack, every messenger |
| Desktop | One bordered message box: formatting along the top, the text, a small Send in the corner | Slack |
| Desktop | Flat message rows, a coloured square avatar, name and time on one line, the row lights up under the pointer, actions float on hover | Slack |
| Phone | The channel list is the home screen; each row shows the channel, the latest message with who sent it, the time, and bold text with a dot when unread | WhatsApp, Slack mobile |
| Phone | A channel opens full screen with a back arrow; the phone's own Back returns to the list | WhatsApp, Telegram |
| Phone | Bubbles: your messages on the right in the brand colour; others on the left with the sender's name inside, in their colour, once per group | WhatsApp, Telegram, iMessage |
| Both | One colour per person, the same everywhere | Slack, WhatsApp groups, Telegram |
| Both | Messages from one person within 5 minutes are grouped, tight together | All of them |
| Both | The date stays pinned at the top while scrolling | WhatsApp, Telegram |
| Phone | The message box is one row: Aa (formatting), the text, a round Send | Slack mobile, WhatsApp |
| Both | Send stays dim until there is something to send; the placeholder is short ("Message #general") | WhatsApp, Slack |
| Touch | A tap on a message shows its actions, as there is no hover | WhatsApp (long press), Slack mobile |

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

- Slack, "Slack for iOS 26": https://slack.com/blog/news/redesigning-slack-ios26
- Discord, "Improving our mobile experience": https://discord.com/blog/improving-our-mobile-experience
- CometChat, chat app design best practices: https://www.cometchat.com/blog/chat-app-design-best-practices
- MUI X Chat, message appearance (grouping by time): https://mui.com/x/react-chat/display/message-appearance/
