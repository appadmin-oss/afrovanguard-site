# Transactional email

Every transactional email the site sends is rendered by the drop-in module in
`lib/email/`. That module arrived as a design handoff and is treated as
read-only: the markup, colours, spacing and copy in `lib/email/templates/*.php`
belong to the designer, not to this codebase. The one deliberate exception is
recorded at the bottom of this page.

## How a message is sent

```php
Mailer::sendTemplate($to, 'donation_receipt', $vars, $opt);
```

`Mailer::sendTemplate()` (`lib/Mailer.php`) calls `av_email_render()` from
`lib/email/_layout.php`, which returns `['subject', 'html', 'text']`, and hands
all three to the normal multi-road transport (smtp → gas → resend → relay →
host). The plain-text part comes from the renderer, never from a `strip_tags()`
guess. A template name the module does not know throws, and `sendTemplate()`
turns that into `false` plus a logged `Mailer::$lastError` rather than sending
a half-rendered message.

Three frames exist: the Academy templates sit on the card frame
(`_frame_card.php`), `vanquest_welcome` on the VanQuest frame (`_frame_vq.php`),
everything else on the centre frame (`_frame.php`).

## The eighteen templates and what fires them

| Template | Fired by |
| --- | --- |
| `sign_in_code` | `Otp::issue()` |
| `welcome` | `Notify` on account creation |
| `password_reset` | `LmsAuth::requestPasswordReset()` |
| `donation_receipt` | `process-donation.php` on a confirmed payment |
| `dues_receipt` | `Membership::grant()`, only when the amount is above zero |
| `event_ticket` | `Summit` registration, carrying the `AVT-` ticket code |
| `diary_reply` | `DiaryRepository::setCommentStatus(…, 'published')` |
| `birthday` | `Notify::birthday()` from `Birthdays::emailToday()` (members) and `av_birthday_emails_run()` (Team page); the member's birthday card come to life (`birthday-head.gif` and `birthday-foot.gif`, drawn by `tools/make-birthday-email-art.py`, in the card's night, gold and cream); a failed send is tried again, three times a day (ADR 0113) |
| `portal_message` | `MentorPortal::sendMessage()`, throttled to one per 30 min, skipped in quiet hours |
| `mentorship_closing` | `MentorPortal::closeStep('schedule', true)`, once per pairing ever (`mentorships.close_told_at`) |
| `mentor_application_received` | `Mentorship` application, pending applications only |
| `mentor_approved` | `Mentorship` on the transition into approved, not on every save |
| `mentee_matched` | `Mentorship` pairing |
| `academy_enrolled` | `Notify` on enrolment |
| `academy_quiz_passed` | `academy/api.php`, suppressed when the course completes in the same step |
| `academy_certificate` | `Notify`, carrying the certificate serial |
| `academy_lesson_available` | `LmsDrip::cronTick()` |
| `academy_continue` | `LmsDrip::cronTick()` |
| `academy_live_class` | `LmsDrip::cronTick()` |
| `academy_course_dates` | `LmsDrip::sweepSchedule()` from the cron tick: enrolment opened (for those who asked), course started, two days left (ADR 0077) |

The drip templates run off `tasks/cron.php`; everything else is sent in
the request that caused it.

Recipients can mute diary reply notifications without an account through
`diary/api.php?action=reply.mute&t=<token>`.

## Illustrations and the Outlook fallback

`assets/site/email/*.gif` holds sixteen 200x150 animated illustrations, each 36
frames, shown at 100x75. Twelve templates use one; the Academy card templates
use none.

**This is the one place this repo departs from the handoff.** The handoff says
not to replace the GIFs with static images and accepts that Outlook for Windows
shows the first frame. Frame 1 of these animations is the blank start of a
draw-on sequence — `heart`, `bubbles` and `check` measure 0.0% ink — so an
Outlook reader of a donation receipt, a diary reply or a mentor approval saw an
empty 100x75 hole where the picture should be. Each GIF therefore ships a PNG of
its **last** frame beside it, served to Outlook alone:

```html
<!--[if !mso]><!--><img … src="…/heart.gif" …><!--<![endif]-->
<!--[if mso]><img … src="…/heart.png" …><![endif]-->
```

Every other client still receives the untouched GIF at the same size, in the
same box. Nothing else in the templates changed. Regenerate the PNGs with the
last frame of each GIF (`convert x.gif -coalesce -delete 0--2 x.png`) if the
illustrations are ever redrawn.

`tests/emailtemplates.test.php` holds the fallback to that contract: every
referenced GIF must be hidden from Outlook, must have a PNG beside it at the
same dimensions, and that PNG must carry real ink rather than being another
blank frame.

## VanQuest

Two mails are not part of the designer's handoff. They belong to VanQuest, the
game at `vquest.afrovanguard.org.ng` (source: `appadmin-oss/van-quest`, `site/`),
whose players live here in `lib/VanQuest.php` and talk to `vanquest/api.php`.

| Template | Fired by | What it does |
| --- | --- | --- |
| `vanquest_welcome` | `VanQuest::join()` (the VanQuest join form; `process-contact.php` with `source=vanquest` hands over to it) | How the game works, their status, the players already in, and "Confirm your seat" |
| `vanquest_onboard` | `VanQuest::tick()`, fifteen minutes after the seat is confirmed | Greets them by name with their avatar, picks their next step (placement test, else interview), shows who joined since them, and "Enter the community" |

The journey: join, mail 1, the seat page (first name, Male / Female) confirms the
seat and so the address, the community page, mail 2 fifteen minutes later.
Community **numbers** (active and inactive volunteers, centres, leaders at C and
above, players) appear on the community page only, never in a mail.

`VanQuest::tick()` runs from `tasks/cron.php`, the web cron every other timed job
uses (`/tasks/cron.php?key=...` every few minutes). Every call to `vanquest/api.php`
also runs a small tick, so the mail still goes on a host whose cron is not set up.

Both mails sit on their own frame, `_frame_vq.php`, built from the pieces in
`_vq_parts.php`: dark ground, one orange accent, Geist and Geist Mono, pixel art.
Rank names come from `lib/quest/ranks.json`.

The illustrations are the `vq*` files in `assets/site/email/`, drawn from VanQuest's
own pixel icons by `php tools/make-vanquest-email-art.php`, which also writes each
PNG fallback (the last frame). They are not 100x75: the hero is 192x120 and the
quest icons 40x40; the test requires only that each PNG takes its GIF's box.
Player avatars are drawn on request by `vanquest/api.php?action=avatar`.
