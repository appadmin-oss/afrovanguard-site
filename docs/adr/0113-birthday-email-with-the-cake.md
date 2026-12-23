# 0113: The birthday email is the designed letter with the cake, and it retries

- **Status:** Accepted; the letter's look superseded by 0114 (the retries and Lagos's day stand)

## Context

Members said birthday emails were not arriving. Two daily jobs send them: `Birthdays::emailToday()` for members and `av_birthday_emails_run()` for the Team page. Both marked a person as done for the day *before* knowing whether the email went. `Notify::birthday()` swallowed every failure. So one failed send (the mail road down for a minute, a refused relay) meant no birthday email that year, with nothing to show for it but a log line. The Team job also counted the day by the server's clock, not Lagos's, so near midnight it could miss the day.

The email itself was the old plain `Mailer::shell` letter. Every other email the site sends uses a designed template with an animated illustration (`assets/site/email/*.gif`, with a PNG of the last frame for Outlook).

## Decision

- **The letter:** a `birthday` template in `lib/email/templates/`, in the house style, with an animated cake. The candle lights and gold confetti pops (`cake.gif`, drawn by `tools/make-birthday-email-art.py`, with `cake.png` for Outlook).
  - A member gets their own birthday message, the one the WhatsApp greeting uses (`Engage::birthdayMessage`: their year, AI when on, else the rules), and a button to their portal.
  - Somebody only on the Team page gets the warm general letter and a line about their work.
- **Done means sent:** `Notify::birthday()` returns whether the email went. Both jobs mark a person done only then. A failure is tried again on the next cron run, at most three times a day, so a broken address is not mailed on every tick.
- **Lagos's day:** the Team job uses `av_today_tz()`, as the member job already did.
- **Unchanged:** the WhatsApp greeting (ADR 0109) still goes as well; email and WhatsApp are separate.

## Consequences

- A short mail outage on someone's birthday now costs a delay, not the email.
- A failed send logs `[notify] birthday email to … not sent: <reason>`, which says why.
- If mail is down all day, three tries are spent and nothing more is sent that day. The log says so.
- To change the cake, edit the script and re-run it. Never edit the GIF by hand.
