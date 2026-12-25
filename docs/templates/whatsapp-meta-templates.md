# WhatsApp templates for Meta (ready to submit)

Built by `php tools/build-meta-templates.php` from lib/EngageTemplates.php. Do not edit by hand.

**Why your template was rejected.** Meta only accepts parameters written as two curly brackets around a number: `{{1}}`, `{{2}}`, in order. The Studio's own placeholders (`{first}`, `{portal}`, `{year}`) and the `[fill-in]` words are for the Studio only. Never paste them into Meta.

**How to submit one** (WhatsApp Manager → Message templates → Create, or Kapso):
1. Category as given below, name exactly as given, language *English*.
2. Paste the body as it is.
3. For each `{{n}}`, Meta asks for a sample: use the samples listed. Samples are only for the reviewers; real messages fill in each member's own.

Rules every body below already meets: numbered parameters in order, never at the very start or end, never two side by side, enough words for the number of parameters, under 1,024 characters.

---

## 1. The one template the Studio sends with

Sending from the Studio needs only this one. Its name goes in System → Member messages → WhatsApp template (blank means `av_member_love` once Meta approves it, and the first template, `av_member_update`, until then). The Studio puts the heading in `{{1}}` and the message in `{{2}}`. The Studio's **Send all templates to Meta** button (Studio → Channels) submits this one and all of section 2 in one go, and shows Meta's decision on each.

- **Name:** `av_member_love`
- **Category:** Marketing
- **Language:** English (`en`)

```
Afrovanguard, with love: {{1}}

From our hearts to yours: {{2}}

We rise together and transcend into love. You can change what you receive in your member portal.
```

- Sample for `{{1}}`: Season’s greetings, Ada
- Sample for `{{2}}`: Thank you for every step you took with us this year. Carry the love of this season into 2027, and let us rise bold together. https://afrovanguard.org.ng/portal/

---

## 2. One template per message (for sending by hand from WhatsApp Manager or Kapso)

Only needed if you send these outside the Studio. Submit the ones you will use.

### Everyday

#### Your week ahead (Monday)

- **Name:** `av_week_ahead`
- **Category:** Marketing
- **Language:** English (`en`)

```
Good morning {{1}}. A new week with Afrovanguard: your tasks and meetings are waiting. Pick one thing to finish by Friday: https://afrovanguard.org.ng/portal/
```

- Sample for `{{1}}`: Amaka

#### A task is waiting

- **Name:** `av_task_waiting`
- **Category:** Utility
- **Language:** English (`en`)

```
Hi {{1}}, a task is waiting for you. Done? Mark it done. Stuck? Say so on the task and we will help: https://afrovanguard.org.ng/portal/
```

- Sample for `{{1}}`: Amaka

#### Come to the centre

- **Name:** `av_come_to_centre`
- **Category:** Marketing
- **Language:** English (`en`)

```
Hi {{1}}, the centre is open this week and your people will be there. Come by, and check in at the gate so it counts: https://afrovanguard.org.ng/portal/
```

- Sample for `{{1}}`: Amaka

#### Change of plan

- **Name:** `av_change_of_plan`
- **Category:** Utility
- **Language:** English (`en`)

```
Hi {{1}}, a change of plan: {{2}}. Everything else stays the same. Details: https://afrovanguard.org.ng/portal/
```

- Sample for `{{1}}`: Amaka
- Sample for `{{2}}`: the meeting moves to 5 pm on Zoom

#### Thank you (after an activity)

- **Name:** `av_quick_thanks`
- **Category:** Marketing
- **Language:** English (`en`)

```
Thank you, {{1}}, for being part of {{2}}. Together we {{3}}. Photos and next steps: https://afrovanguard.org.ng/portal/
```

- Sample for `{{1}}`: Amaka
- Sample for `{{2}}`: the Saturday community clean-up
- Sample for `{{3}}`: cleared three streets

### Meetings and events

#### Meeting today

- **Name:** `av_meeting_today`
- **Category:** Utility
- **Language:** English (`en`)

```
Hi {{1}}, a reminder that {{2}} is today at {{3}} in {{4}}. You will find the link and the agenda here: https://afrovanguard.org.ng/portal/
```

- Sample for `{{1}}`: Amaka
- Sample for `{{2}}`: the monthly members meeting
- Sample for `{{3}}`: 4 pm
- Sample for `{{4}}`: the Ikeja centre

#### Event invitation

- **Name:** `av_event_invite`
- **Category:** Marketing
- **Language:** English (`en`)

```
Hi {{1}}, you are warmly invited to {{2}} on {{3}} from {{4}} at {{5}}. Please tell us you are coming, so we can plan for you: https://afrovanguard.org.ng/portal/
```

- Sample for `{{1}}`: Amaka
- Sample for `{{2}}`: the Builders Summit
- Sample for `{{3}}`: Saturday 10 January
- Sample for `{{4}}`: 4 pm
- Sample for `{{5}}`: the Ikeja centre

#### Event tomorrow

- **Name:** `av_event_tomorrow`
- **Category:** Utility
- **Language:** English (`en`)

```
Hi {{1}}, we look forward to seeing you tomorrow at {{2}} from {{3}} at {{4}}. Please remember to bring {{5}}. All the details are here: https://afrovanguard.org.ng/portal/
```

- Sample for `{{1}}`: Amaka
- Sample for `{{2}}`: the Builders Summit
- Sample for `{{3}}`: 4 pm
- Sample for `{{4}}`: the Ikeja centre
- Sample for `{{5}}`: your laptop and a water bottle

### Learning and growth

#### Pick up your course

- **Name:** `av_course_nudge`
- **Category:** Marketing
- **Language:** English (`en`)

```
Hi {{1}}, your next Academy lesson is ready. Fifteen minutes today keeps you moving: https://afrovanguard.org.ng/portal/
```

- Sample for `{{1}}`: Amaka

#### Check in on your goal

- **Name:** `av_goal_checkin`
- **Category:** Marketing
- **Language:** English (`en`)

```
Hi {{1}}, how is your goal going? Tick off a step or write the next one: https://afrovanguard.org.ng/portal/
```

- Sample for `{{1}}`: Amaka

#### Your Circle of Influence

- **Name:** `av_mentor_nudge`
- **Category:** Marketing
- **Language:** English (`en`)

```
Hi {{1}}, your Circle of Influence works best when you talk often. Send your mentor or mentee a short message this week: https://afrovanguard.org.ng/portal/
```

- Sample for `{{1}}`: Amaka

### Membership

#### Welcome a new member

- **Name:** `av_welcome`
- **Category:** Marketing
- **Language:** English (`en`)

```
Welcome to Afrovanguard, {{1}}! Your portal is ready: finish your profile and say hello in the community: https://afrovanguard.org.ng/portal/
```

- Sample for `{{1}}`: Amaka

#### We miss you (quiet members)

- **Name:** `av_we_miss_you`
- **Category:** Marketing
- **Language:** English (`en`)

```
Hi {{1}}, your place at Afrovanguard is still here. Whenever you are ready, one small step is enough: https://afrovanguard.org.ng/portal/
```

- Sample for `{{1}}`: Amaka

#### Membership dues (gentle reminder)

- **Name:** `av_dues_reminder`
- **Category:** Utility
- **Language:** English (`en`)

```
Hi {{1}}, a gentle reminder: membership dues for {{2}} are open. See yours and the ways to pay: https://afrovanguard.org.ng/portal/
```

- Sample for `{{1}}`: Amaka
- Sample for `{{2}}`: January to March

#### Update your details

- **Name:** `av_profile_update`
- **Category:** Utility
- **Language:** English (`en`)

```
Hi {{1}}, please check your phone number, photo and emergency contact are up to date: https://afrovanguard.org.ng/portal/
```

- Sample for `{{1}}`: Amaka

#### Ask for feedback

- **Name:** `av_feedback`
- **Category:** Marketing
- **Language:** English (`en`)

```
Hi {{1}}, two minutes for your view on {{2}}? We read every answer: https://afrovanguard.org.ng/portal/
```

- Sample for `{{1}}`: Amaka
- Sample for `{{2}}`: the Academy

### Year-end (15 December to 6 January)

#### Year-end thank-you (every member)

- **Name:** `av_yearend`
- **Category:** Marketing
- **Language:** English (`en`)

```
Dear {{1}}, thank you for this year with Afrovanguard. {{2}} Your letter and your year card are waiting: https://afrovanguard.org.ng/portal/
```

- Sample for `{{1}}`: Amaka
- Sample for `{{2}}`: In 2026 you finished 9 tasks and were on time to 4 meetings.

#### Year-end welcome back (quiet members)

- **Name:** `av_comeback`
- **Category:** Marketing
- **Language:** English (`en`)

```
Dear {{1}}, there is a seat for you at Afrovanguard next year. Your letter, with one small first step, is waiting: https://afrovanguard.org.ng/portal/
```

- Sample for `{{1}}`: Amaka

#### Share your year card (Status nudge)

- **Name:** `av_wrapped`
- **Category:** Marketing
- **Language:** English (`en`)

```
Hi {{1}}, your year with Afrovanguard is ready as a card. {{2}} Share it on your Status: https://afrovanguard.org.ng/portal/
```

- Sample for `{{1}}`: Amaka
- Sample for `{{2}}`: In 2026 you finished 9 tasks and were on time to 4 meetings.
