# Research: automation, faces in the gallery, YouTube, and each person's impact

Date: 13 December 2026. Status: research only. No code has changed.
Asked for: "research ways to automate, AI face detector from gallery, YouTube integration, full documentation of each individual's impact".

This report looks at what the site already does, then sets out options for each of the four areas. Each option names the files it would hook into. It ends with a three-phase plan and the decisions the owner needs to make.

Facts about prices, quotas and the law come from web sources checked in December 2026. Sources are at the end of each section. Where two sources disagreed, the report says so. Check prices again before you sign up for anything.

---

## Summary

1. **Automation.** The site is already heavily automated. `tasks/cron.php` runs about 60 jobs every five minutes. The real gaps are smaller and specific: Volunteer of the Month is chosen by hand with no data behind it, events have no check-in, media has no alt text unless staff type it, and nobody is told when a profile is incomplete or a consent is a year old. Six candidates are ranked in section 1.
2. **Faces: find a person in every photo, as Google Photos does.** This is face *recognition*. Each face in the gallery becomes a faceprint, and alike faces are grouped. Staff name a group once ("this is Ada Okonkwo"). From then on, a search for Ada shows every photo she is in, and new uploads are suggested automatically. Run the model **in the staff member's browser** inside the Studio. PHP stores and compares only the faceprints, never the photos. This works on the current cPanel hosting, sends no photos to a third party, and costs nothing extra to run. Because faceprints are biometric data, it needs a DPIA first and explicit consent from each person found. Children need a guardian's consent and stay staff-only (see 2.0).
3. **YouTube.** Start with the free channel RSS feed, read by cron and cached. Add the YouTube Data API v3 (free, 10,000 units a day) only if you need older videos or durations. Show videos through a click-to-load facade on `youtube-nocookie.com`. The site's CSP already allows this.
4. **Impact record.** Add one reader class, `ImpactRecord`, that pulls together what the site already holds (hours, projects, teams, attendance, mentoring, certificates, milestones, VOTM). Add one owning class, `ImpactEntries`, for the things that have no home yet (roles with dates, people reached, testimonials, photo and video appearances). Every line carries its evidence level: recorded by the system, verified by staff, or self-reported. Each person chooses what goes on their public profile. Statements and reference letters are produced as PDFs with dompdf (already in `vendor/`) and carry a serial that can be checked, like certificates.

---

## 0. What exists today (survey)

| Area | Where | What it does now |
|---|---|---|
| Scheduled jobs | `tasks/cron.php` (519 lines), triggered every 5 min by the Cloudflare Worker in `workers/engage-relay/` or by cPanel cron | Migrations, heartbeat, webhooks, reminders, meetings and bots, NGV fees, appeals, academy drip and grading, nudges, member messages (`Engage::cronTick`), gate absences, commitments, circles, influence reports, accountability, agendas, promotions (`Promotion::sweep`), quest ladder, safeguarding sweep, sanctions, Wi-Fi, leadership brief, Google sync, directory push, birthdays, milestones, report packs, audit chain check, backups. AI jobs are wrapped in `AiOps::run()` so the Studio's AI Ops board can see when one stops. |
| AI layer | `lib/AvRouter.php`, `lib/AiCompat.php`, `lib/OpenAi.php`, `lib/Gemini.php`, `lib/EngageAi.php`, `lib/AiOps.php` | Jobs are classed (`reason`, `bulk`, `tools`) and routed to OpenAI, Anthropic, Gemini or Groq. Every call is logged with tokens and cost. `ai.enabled` switches it all off. Outputs are checked and dropped when in doubt. |
| People | `lib/people.php` (`team` table), `people/index.php` | Public directory and profiles at `/people/{id}-{slug}/`. Keyed by email. Has `photo_url`, `bio`, `votm_month`, `votm_reason`, `votm_quote`. Consent to be listed is recorded (`listed_consent_at`, `listed_consent_text`) and read by `av_team_listable()`. |
| Volunteer of the Month | `av_votm()` in `lib/people.php` | Staff type the month, reason and quote into the person's `team` row by hand. Nothing suggests who. |
| Volunteer work | `lib/Volunteers.php` (`vol_hours`, `vol_teams`, `vol_team_members`, `vol_roster`), `lib/VolunteerWork.php` (`vol_opportunities`, `vol_signups`, `vol_kudos`), `lib/VolunteerProjects.php` (`vol_projects`, `vol_assignments`) | Hours are self-logged (`source = 'manual'`) or added by the system (`Volunteers::autoHours`, with a `source` and `source_ref`, for example a meeting attended). Projects and teams have start and end dates. |
| Attendance | `lib/GateAttendance.php` (`gate_attendance`), meetings | Card scans at the CACENTRE gate. Meeting attendance from Google Meet. |
| Mentoring, circles, growth | `lib/Mentorship.php`, `lib/Circles.php`, `lib/InfluenceJournal.php`, `lib/LeadershipPath.php`, `lib/Levels.php`, `lib/EngageLevels.php`, `lib/Milestones.php` | Sessions, influence reports, a journal whose `shareable` entries may be used as impact stories with the author's consent, the eight-stage leadership path, engagement levels, milestones (years with Afrovanguard, books read, NGV days). |
| Certificates | `lib/CertRegister.php`, `academy/verify.php` | Issued with a reason, never deleted, revocable, verifiable by serial. A good pattern to copy for impact statements. |
| Money statement | `lib/MemberStatement.php` | A **reader** that owns no table and copies nothing. The right pattern for an impact record. |
| Media | `lib/Media.php` (`media_items`), `lib/Storage.php`, `lib/Cloudinary.php` | The Studio's media library. Chunked uploads (works on shared hosting), originals kept, WebP variants, `alt` text field. There is **no public photo gallery with albums**. "Gallery" today means: lists of image URLs on appeals (`lib/Appeals.php`) and projects (`lib/avpj.php`, `projects/_detail.php`), and hard-coded images in `about.html`. |
| Faces, already | `lib/CardPhoto.php` | The member-card photo pipeline already sends a portrait to **Gemini** to find the head, eyes and shoulders, with the browser's `FaceDetector` as fallback. That is face **detection** for framing, not recognition. It matters because photos of members already reach a third party; the DPIA should cover it. |
| YouTube | `lib/Embeds.php`, `assets/site/avh.js`, `lib/security.php`, `.htaccess`, `lib/SiteSettings.php` | Pasted YouTube links become `youtube-nocookie.com` players. The home page story video loads only on click. Two channels: `@afrovanguardism` and `@okunalimosho`. No channel feed is read. |
| CSP | `lib/security.php` (`send_security_headers`, `av_embed_hosts()`) and `.htaccess` line 283 | `frame-src` already lists `www.youtube.com`, `youtube.com` and `www.youtube-nocookie.com`. `img-src` allows any `https:` source, so `i.ytimg.com` thumbnails load. |
| Privacy and safeguarding | `lib/PrivacyRequests.php`, `lib/Safeguarding.php`, `lib/Guardians.php`, `safeguarding/` | Export, correction and erasure requests with NDPA deadlines. Guardians are copied on adverse notices to under-18s; age comes from the NGV application's date of birth (`NgvMember::ageFromDob`). |
| Hosting | `DEPLOY.md`, `Dockerfile` | Shared cPanel today, PHP 8.4, GD (no Imagick), no Python, no long-running processes. The web cron is short. A Cloudflare Worker (Workers Paid, $5/month) already runs the cron trigger and SMS sending. |
| PDF and QR | `vendor/dompdf`, `vendor/chillerlan` | PDF generation and QR codes are already installed. |

**What this means.** Most of the building blocks exist. The new work is mainly joining them up, plus three new things: a photo-to-person link, a video catalogue, and a place for impact facts that have no home.

---

## 1. Automation

### How to read the ranking

- **Value**: hours saved for staff, or a gap that hurts members or funders.
- **Effort**: S = a day or two; M = about a week; L = more than a week. This includes tests and mutation checks as the handbook requires.
- Every job below follows the house pattern: it is a static method in `lib/`, called from `tasks/cron.php` inside `AiOps::run('<name>', …)`, gated to once a day with `Database::metaGet/metaSet` where it should not run every tick, and it **proposes** rather than acts wherever a person's record changes (the same posture as `Promotion::sweep` and `Agenda::sweep`).

### Ranked candidates

| # | Candidate | Value | Effort | Hooks into |
|---|---|---|---|---|
| 1 | **Volunteer of the Month shortlist** | High | S–M | New `lib/VotmShortlist.php`; `av_votm()` and `av_team_save()` in `lib/people.php`; cron daily gate; Studio People screen |
| 2 | **Event check-in and post-event follow-up** | High | M | `lib/SiteEvents.php` (new `av_event_attendance` table), `lib/IdCard.php` / member card QR, `Volunteers::autoHours`, cron |
| 3 | **YouTube channel ingest** | Medium–High | S | New `lib/YouTubeFeed.php`, cron (hourly gate). See section 3. |
| 4 | **Alt text drafts for media** | Medium | S | `Media::describe()`, `AvRouter` (vision-capable provider), Studio media library |
| 5 | **Profile and consent upkeep** | Medium | S | `lib/people.php` (`team`), `lib/Nudges.php`, `av_team_listing_state()` |
| 6 | **Impact figures in packs and a yearly "your year" note** | Medium | S once section 4 exists | `lib/ReportPacks.php`, `lib/Brief.php`, `lib/Engage.php` |

#### 1. Volunteer of the Month shortlist

Today a staff member types `votm_month`, `votm_reason` and `votm_quote` into a `team` row. Nothing helps them choose, and nothing reminds them.

Proposal:
- On the 20th of each month, `VotmShortlist::sweep()` scores active volunteers from data the site already has: verified hours in `vol_hours` (system-sourced hours count fully, self-logged hours count less), kudos received in `vol_kudos`, active `vol_assignments`, `engage_levels.score30`, commitments kept, gate attendance.
- It writes a shortlist of five with the figures behind each name, and asks `AvRouter` (`reason` class) for a **draft** reason in the house voice (`EngageAi::VOICE`).
- Management picks one in the Studio. The draft is edited, never published as written.
- Rules: nobody may pick themselves (own-record refusal); the pick is a staff action with CSRF, a `$managementOnly` capability (for example `votm_pick`) and `AdminAudit::log`. Only people for whom `av_team_listable()` is true may be picked, because the highlight links to a public profile.
- If nobody has picked by the 28th, the job reminds the People owner once.

Why first: it is visible on `/people/`, it is monthly, and it currently depends on one person remembering.

#### 2. Event check-in and post-event follow-up

`av_site_events` has an `rsvp_url` (an outside link) but no attendance. So the site cannot say who came to a town hall or workshop, and that is the largest gap in each person's impact record.

Proposal:
- A new `av_event_attendance (event_id, user_id, role, source, checked_by, at)` table. Roles: attendee, volunteer, speaker, organiser.
- Check-in by scanning the member card QR (the gate already reads cards), or by a staff list.
- After the event ends, a cron job: (a) adds hours for volunteers and organisers through `Volunteers::autoHours(..., 'event', 'evt:'.$id)` so a re-run never doubles them; (b) asks the event owner once to upload photos and link a diary recap; (c) feeds the impact record.
- Staff adding someone else to the list is a staff action (CSRF, capability, audit). A volunteer cannot mark their own volunteer role.

#### 3. YouTube channel ingest

See section 3. It is small, needs no key, and gives every event and project page something fresh.

#### 4. Alt text drafts for media

`media_items.alt` is often empty. The accessibility gate in CI checks pages, not uploaded photos. A daily job can take up to 20 images with no alt text, ask a vision model for a short plain description, and store it as a **suggestion** staff accept in the media library. It must never name a person: names come only from confirmed tags (section 2). This is low-risk and helps screen-reader users at once. Gemini is already used for images in `lib/CardPhoto.php`.

#### 5. Profile and consent upkeep

- Weekly: people listed on `/people/` with no photo or bio get one nudge through `lib/Nudges.php`, at most once a quarter.
- Yearly: a listing consent older than 12 months is reconfirmed. If there is no answer after 30 days the person stays listed, but the Studio shows the stale consent. This also meets the organisation's 12-month review rule.

#### 6. Impact figures in report packs

Once section 4 exists, `ReportPacks::due()` adds totals (verified hours, events held, people reached) to the quarterly board pack. Each December, `Engage` sends every member a short "your year with Afrovanguard" note built from their own verified record. It is personal and accurate, and it costs nothing to run.

### Not recommended now

- **Auto-posting to social media.** The value is low next to the risk of posting a child's photo by mistake.
- **Auto-issuing certificates.** `CertRegister` requires a person and a reason on purpose. Keep it that way.

---

## 2. Face detection and recognition in the gallery

### 2.0 What was asked for: "find this person in every photo"

*Added after the owner's clarification: the aim is recognition, finding a particular volunteer or member across the gallery as Google Photos does, not only counting faces.*

**How Google Photos does it.** It runs in four steps, and we can copy each one:

1. **Detect** every face in every photo.
2. **Embed**: turn each face into a faceprint, a list of 128 to 512 numbers. Two photos of the same person give faceprints that sit close together.
3. **Cluster**: group faceprints that sit close together, with no names, so one person's 40 photos become one group.
4. **Name** a group once. Every photo in it, and every future photo that lands near it, is linked to that person. Searching the name returns all of them.

**What it looks like on Afrovanguard:**

- **Studio → Media → People.** A grid of face groups found in the gallery, biggest first. Staff click a group and pick the person from the team or member list ("This is Ada Okonkwo"). They can split a wrong group or merge two.
- **Search by person.** In the media library, typing "Ada" shows every photo she is in, with her face outlined. The same filter works when choosing a photo for an event, diary post or project page.
- **New uploads.** When an album is uploaded, faces that match a named person are suggested ("Ada? Tunde?"). Staff confirm with one click. Nothing is tagged without that click.
- **On the person's side.**
  - In the portal, each person sees "Photos of me" and can remove any tag.
  - If they choose, confirmed photos appear on their People profile and their impact timeline (section 4).
- **Unknown faces.**
  - Faces that match nobody named stay in unnamed groups for staff only.
  - Faces of people who have not consented are never named.

**Tools.** The engine is the one recommended below: YuNet to find faces and SFace to make faceprints. Both run in the browser, are free, and are under MIT/Apache licences.
- **Clustering** (step 3) runs in the browser too. A simple method such as DBSCAN or Chinese-Whispers handles the gallery's size easily.
- **Searching** a few thousand faceprints is cheap enough for PHP.
- If accuracy on real photos isn't good enough, AWS Rekognition is the fallback. It offers "collections" and "search faces", the same feature as a service. Photos would leave Nigeria, so the DPIA must allow it.

**The catch: who it may find.**
- A faceprint used to identify someone is sensitive personal data under the NDPA. It needs **explicit consent from each person who is named**, and a DPIA before the build.
- Most of the gallery is children and teenagers.
- **Adults** (volunteers, staff, mentors, members) can be named once they tick a consent box in the portal.
- **Children** can be named only with a verified guardian's consent (`lib/Guardians.php`) and the safeguarding lead's sign-off. Their tags are visible to staff only and never public.
- Without that consent, a child's face is detected (so the blur and consent check works) but never named.

**Estimate.**
- **Build:** about 5 to 6 weeks for detection, faceprints, clustering, the People grid, search, suggestions on upload, the portal's "Photos of me", withdrawal and tests.
- **Running cost:** ₦0 on current hosting.
- **First run:** the backlog of existing photos is processed once in a staff browser. It can be left running on a desktop.

### First, three terms

- **Detection**: "there is a face here, in this box". It does not say who. Low risk.
- **Recognition (matching)**: turning a face into a list of numbers (an *embedding*, a "faceprint") and comparing it with known people. This is biometric data under Nigerian law.
- **Clustering**: grouping faces that look alike, with no names, so staff can name a group once.

### The law and the ethics (read this before choosing a tool)

**Nigeria Data Protection Act 2023 (NDPA).**
- Biometric data used to identify a person is **sensitive personal data**. Processing it is prohibited unless a condition in **section 30** applies. For a youth NGO tagging photos, the only realistic condition is **explicit consent**.
- Consent must be freely given, specific, informed and unambiguous, and it can be withdrawn at any time. Withdrawing must be as easy as giving.
- **Section 31: children.** Under the NDPA a child is anyone under 18 (it follows the Child's Rights Act). Consent must come from a parent or legal guardian, and the controller must take reasonable steps to check age and consent.
- **DPIA.** Section 28 requires a Data Protection Impact Assessment where processing is likely to be high-risk. The NDPC's **General Application and Implementation Directive (GAID) 2025**, in force from 19 September 2025, names biometric processing and children's data as DPIA triggers and provides a template in Schedule 4. The DPIA must be done **before** the build.
- **Cross-border transfer.** Sending photos or faceprints to AWS or Azure moves them out of Nigeria. That needs a lawful basis under the NDPA's transfer provisions and the contract terms in place. Processing in the staff member's browser and storing the result on our own host avoids this.
- **Data Controller of Major Importance.** The organisation may already have to register with the NDPC because it processes children's data at scale. Confirm this as part of the DPIA.

*Caveat: the summaries above come from law-firm and commentator write-ups of the Act and the GAID. Have the exact wording of sections 28, 30 and 31 checked against the gazetted Act before the DPIA is signed.*

**Safeguarding.** The organisation works with children and teenagers (NGV, NextGen Genius, Street To Stardom, school programmes). A tool that can find every photo of a named child is exactly what someone with bad intent would want. So:

1. **No recognition of anyone under 18 without a verified guardian's consent.** Without it, faces judged to belong to a child, or to anyone whose age is unknown, are only *detected*. They drive the warning before a photo is published (see "detection as a safeguard" below) and are never turned into faceprints or named.
2. If the owner later wants children tagged, it needs guardian consent through `lib/Guardians.php` (verified addresses only), the safeguarding lead's sign-off, a separate DPIA addendum, and no public display of the tag.
3. Tags are **never public by default**. A tag appears on a public profile only if the person has opted in to that and a staff member has confirmed the tag.

**Ethics beyond the law.**
- Face models have been shown to be less accurate on darker skin. Our photos are almost all of Black Africans. Treat every match as a suggestion. Never act on it without a person confirming it.
- Group photos at events catch people who never joined anything. Faces of people with no consent on file are not stored as embeddings at all.
- Being able to say "no" without consequence must be real. Opting out of face tagging must not affect membership, VOTM or anything else.

### Detection as a safeguard (worth doing even without recognition)

This is the cheapest, safest and most useful step:
- When staff upload a photo to `media_items`, the browser runs a face **detector** and stores only the count and boxes (`faces` column or a side table).
- Before that photo can be placed on a public page (`Media::usedBy` knows where photos are used), the Studio asks: "This photo shows 6 faces. Do you have consent for all of them? Are any of them children?" It offers a one-click **blur** of selected faces (done in the browser, saved as a new file through `Media::edit`, which already keeps the original).
- No identity is involved, so it is not biometric processing in the NDPA sense. It still belongs in the DPIA for completeness.

### The tagging workflow (adults who opted in)

1. **Consent.** In the portal (`portal/privacy.php`), an adult member ticks "Let staff suggest photos of me using face matching". The exact wording and time are stored, as `av_team_opt_in()` already does for listing. Separately, they choose whether confirmed photos may appear on their public profile.
2. **Reference face.** The member picks one or two photos of themselves (or uses their member card photo with permission). The browser computes the embedding. Only the numbers are posted to PHP.
3. **Detect.** When staff open an album in the Studio, the browser detects faces in each photo and computes an embedding for each face.
4. **Match or cluster.** PHP compares each new embedding with the reference embeddings of consenting members only (cosine similarity; a few thousand 128–512-number vectors is trivial work for PHP). Strong matches become *suggestions*. Faces that match nobody are grouped into unnamed clusters, and their embeddings are **discarded after the session** unless they match a consenting member.
5. **Staff confirm.** A staff member sees "Is this Ada Okonkwo?" with the face cropped. Yes or no. Confirming is a staff action: CSRF, capability (for example `media_tag` in `$managementOnly`), no confirming a tag of yourself, `AdminAudit::log`.
6. **Member sees and can remove.** The member gets a notification ("You were tagged in 3 photos from the Alimosho town hall") and can remove any tag from their portal. Removal is immediate and needs no reason.
7. **Link.** Confirmed tags go into `media_people` and appear on the member's impact timeline (section 4) at the visibility they chose.
8. **Withdrawal.** Withdrawing face consent deletes the person's reference embeddings and every stored face embedding matched to them, in the same request. Confirmed tags may stay (they are ordinary personal data, not biometric) unless the person also asks for them to go. `PrivacyRequests::erase()` must also delete these rows.
9. **Retention.** Embeddings are kept only while consent is active. Unmatched embeddings are never kept beyond the session.

Nothing in this flow publishes anything automatically.

### Options compared

| Option | Detection | Recognition | Runs where | Licence / status (Dec 2026) | Cost | Fit |
|---|---|---|---|---|---|---|
| **MediaPipe Face Detector** (`@mediapipe/tasks-vision`) | Yes | No | Browser | Apache 2.0, Google-maintained | Free | Best detector for the safeguard step |
| **OpenCV YuNet (detect) + SFace (embed)**, run in the browser with ONNX Runtime Web or OpenCV.js | Yes | Yes, 128-d embeddings | Browser, or a small server | YuNet MIT, SFace Apache 2.0, both from the official `opencv_zoo` | Free | **Recommended** for matching: clean licences for an organisation's own use |
| **Human** (`@vladmandic/human`) | Yes | Yes | Browser | Library MIT. Successor to `@vladmandic/face-api`, which is archived (last push Feb 2025). Check the licence of its face-description model before use. | Free | Good all-in-one if the model licence checks out |
| **face-api.js** (original) | Yes | Yes | Browser | Unmaintained since 2020 | Free | Do not use |
| **InsightFace** (buffalo_l, antelopev2) | Yes | Yes, very accurate | Python server | Code MIT, but **models are "non-commercial research only"**; commercial licence sold separately | Free code; paid licence for models | Not suitable without a licence. An NGO's operational use is not research. |
| **DeepFace** | Wraps others | Wraps others | Python server | Library MIT; each model keeps its own licence (VGG-Face and buffalo_l are restricted) | Free | Possible on a VPS with SFace or Facenet. Adds a Python server. |
| **dlib / face_recognition** | Yes | Yes | Python/C++ server | Library free; older; weaker on non-white faces in published tests | Free | Not recommended |
| **CompreFace** (Exadel) | Yes | Yes | Docker server with a UI | Apache 2.0, but the last release was v1.2.0 in August 2023 | VPS about €6.50/month | Stalled project. Not recommended. |
| **AWS Rekognition** | Yes | Yes (collections) | Cloud, outside Nigeria | Active | About $1 per 1,000 images at the first tier for both groups of calls, plus $0.00001 per stored face vector per month. A 5,000-photo backlog is roughly $10. | Cheap, accurate. But photos and faceprints leave Nigeria, which needs a transfer basis and a processor contract. |
| **Azure AI Face** | Yes | Yes, but **Limited Access** | Cloud | Identification and verification need Microsoft's approval, given only to managed customers and partners for listed use cases | Pay as you go | Unlikely to be approved for gallery tagging. Not recommended. |
| **Google Cloud Vision** | Yes | **No** ("specific individual facial recognition is not supported") | Cloud | Active | First 1,000 units a month free, then $1.50 per 1,000 | Detection only. The browser detector does the same for free. |

### Hosting constraint

The site runs on shared cPanel hosting with PHP and GD only. There is no Python, no GPU, and the web cron is short. So any server-side model would need a separate machine (a small VPS, about €6.50 a month at Hetzner after the June 2026 price rise, though sources disagree on the exact figure) or a cloud API.

Running the model **in the staff member's browser** avoids all of that:
- the Studio already runs heavy work in the browser (`admin/card-photo.js` resizes with pica);
- only embeddings and boxes go to PHP;
- photos never go to a third party;
- the model files (a few MB) are served from our own `/assets/`, so the CSP needs no new script host. `connect-src 'self'` covers them. If WebAssembly is used, `script-src` may need `'wasm-unsafe-eval'`; test this in the Studio only, through `send_security_headers('admin')`.

### Recommendation

**Build the "find this person" feature (2.0) as the main deliverable**, once the DPIA is signed. Use browser-side YuNet + SFace for faces and faceprints, clustering in the browser, and storage, search and suggestions in PHP in a new `lib/FaceTags.php`.
- **Consenting adults** can be named from day one.
- **Children** only with guardian consent and the safeguarding lead's sign-off, and staff-only.

**Detection as a safeguard** comes free with it: the same pass that finds faces drives the "children or no consent?" check and the blur tool before publishing. It can ship a few weeks earlier, while the DPIA is being finished, because it stores no faceprints.

**Running cost: ₦0** beyond the current hosting. **Build cost:** about 2 weeks for the safeguard, then 3 to 4 more weeks for recognition, search and suggestions, including tests.

Fall back to AWS Rekognition (collections and face search) only if browser matching proves too inaccurate on real photos. If so, choose a region and contract terms that the DPIA accepts, and send only the cropped faces of people who have consented.

### Proposed schema (Phase 2)

All through `php tools/migrate.php new …` and each class's `ensure()`.

```
face_consent      (user_id PK, consent_at, consent_text, profile_public INT,
                   withdrawn_at, updated_at)
face_refs         (id, user_id, embedding BLOB, model VARCHAR(32), created_at)
media_faces       (id, media_id, box TEXT /* json x,y,w,h */, est_minor INT,
                   embedding BLOB NULL /* only while matched to a consenting adult */,
                   model, created_at)
media_people      (id, media_id, user_id, face_id NULL, source /* suggest|staff|self */,
                   confirmed_by, confirmed_at, removed_by, removed_at,
                   visibility /* staff|members|public */)
```

Owner class: `lib/FaceTags.php`. Its `withdraw(int $uid)` deletes `face_refs` and every `media_faces.embedding` matched to that person, and is called from `PrivacyRequests::erase()`.

### Sources (section 2)

- NDPA 2023 summaries: KPMG review, https://assets.kpmg.com/content/dam/kpmg/ng/pdf/nigeria-data-protection-act2023_kpmg-review.pdf ; Future of Privacy Forum, https://fpf.org/blog/nigerias-new-data-protection-act-explained/ ; DLA Piper, https://www.dlapiperdataprotection.com/index.html?c=NG&t=law ; gazetted text via NCC, https://ncc.gov.ng/media/801/view
- GAID 2025: NDPC, https://ndpc.gov.ng/wp-content/uploads/2025/07/NDP-ACT-GAID-2025-MARCH-20TH.pdf ; DLA Piper, https://privacymatters.dlapiper.com/2025/06/nigeria-ndpc-issues-gaid-key-compliance-insights/ ; IAPP, https://iapp.org/news/a/from-principles-to-practice-operationalizing-nigerias-data-protection-act-through-the-gaid
- MediaPipe Face Detector for web: https://developers.google.com/edge/mediapipe/solutions/vision/face_detector/web_js
- OpenCV Zoo YuNet and SFace: https://huggingface.co/opencv/face_detection_yunet , https://github.com/opencv/opencv_zoo/blob/main/models/face_recognition_sface
- `@vladmandic/face-api` archived, Human as successor: https://packages.ecosyste.ms/api/v1/registries/npmjs.org/packages/@vladmandic%2Fface-api , https://cdn.jsdelivr.net/gh/vladmandic/human@main/README.md
- InsightFace model licence: https://raw.githubusercontent.com/deepinsight/insightface/HEAD/README.md , https://www.insightface.ai/solutions/face-recognition-licensing
- DeepFace: https://github.com/serengil/deepface
- CompreFace releases: https://github.com/exadel-inc/CompreFace/releases , https://hub.docker.com/r/exadel/compreface-api/tags
- AWS Rekognition pricing: https://aws.amazon.com/rekognition/pricing/ (rates could not be fetched directly in this session; figures are from AWS's own pricing examples as quoted in search results. Confirm before use.)
- Azure Face Limited Access: https://learn.microsoft.com/legal/cognitive-services/computer-vision/limited-access-identity , https://learn.microsoft.com/en-us/azure/ai-services/cognitive-services-limited-access
- Google Cloud Vision faces and pricing: https://docs.cloud.google.com/vision/docs/detecting-faces , https://cloud.google.com/vision/pricing
- Hetzner prices: https://docs.hetzner.com/general/infrastructure-and-availability/price-adjustment/ , https://www.bitdoze.com/hetzner-cloud-cost-optimized-plans/

---

## 3. YouTube integration

### What exists

- `Embeds::iframeSrc()` and `Embeds::embedify()` turn any pasted YouTube link into a `youtube-nocookie.com` player. Tests cover this (`tests/audit-2026-11.test.php`).
- The home page story video is a click-to-play facade (`assets/site/avh.js`, the `story` block).
- CSP `frame-src` already allows `www.youtube.com`, `youtube.com` and `www.youtube-nocookie.com` in both `lib/security.php` (`av_embed_hosts()`) and `.htaccess`. `img-src https:` already allows `i.ytimg.com` thumbnails.
- The privacy policy already says the home page film loads only when you press play.
- Channels: `@afrovanguardism` (main) and `@okunalimosho` (Okun Alimosho TV), set in `lib/SiteSettings.php` and `lib/SiteFacts.php`.
- There is no video catalogue and no automatic ingest.

### Ways to get the channel's videos

| Method | Key needed | Cost | What you get | Limits |
|---|---|---|---|---|
| **Channel RSS (Atom) feed** `https://www.youtube.com/feeds/videos.xml?channel_id=UC…` | No | Free | Video id, title, publish date, description, thumbnail, view count | About the **latest 15 uploads** only. Needs the `UC…` channel id, not the `@handle`. Not officially documented. |
| **YouTube Data API v3** `channels.list` → uploads playlist → `playlistItems.list`, then `videos.list` for durations | Yes, an API key kept server-side in `.env` | Free within quota | Full history, duration, tags, privacy status | **10,000 units a day**. `playlistItems.list` and `videos.list` cost **1 unit** each; `search.list` costs **100**, so avoid it. An hourly sync of two channels uses under 100 units a day. |
| **oEmbed** `https://www.youtube.com/oembed?url=…&format=json` | No | Free | Title, author, thumbnail for one known video | One video at a time. Good for when staff paste a link. |

**Recommendation:** use the RSS feed first, with the API as an optional upgrade. Read the feed hourly from cron. Store new videos. If `AV_YOUTUBE_API_KEY` is set, also backfill the full history once and fetch durations.

### Policy points

- YouTube's API Developer Policies require stored API data (titles, descriptions and so on) to be **refreshed or deleted within 30 days**. The hourly sync refreshes what is in the feed. For older videos, a daily job should re-fetch up to 50 rows a day (1 unit per 50 ids with `videos.list`), so nothing is older than 30 days. Our own links (video to event, video to person) are our data and are not affected.
- Do not hide YouTube branding or rebuild the player. The facade shows our own poster until the user clicks, then loads YouTube's normal player. This is the common, accepted pattern.

### Embedding: privacy and speed

- Keep `youtube-nocookie.com` (privacy-enhanced mode). It avoids YouTube cookies until the user plays. Some sources say it still uses local storage after play, so the privacy policy should not promise "no tracking", only "nothing loads until you press play".
- Use a **facade** for every video list: a thumbnail and play button, and the iframe only on click. A full YouTube embed loads hundreds of KB of script per video. On a page with 12 videos that hurts members on mobile data. The house already does this for the story video; reuse that code, or use `lite-youtube-embed` (Paul Irish, MIT), served from our own `/assets/` rather than a CDN.
- Captions: YouTube's own captions travel with the player. The accessibility statement already says embedded videos follow YouTube's accessibility.
- **CSP: no change needed** for embeds or thumbnails. Only add `https://www.googleapis.com` to `connect-src` if the API is ever called from the browser. It should not be; call it from PHP.

### Ideas, in order of value

1. **Videos on event and project pages.** Staff link a video to an event (`av_site_events`) or a project slug. The event page shows "Watch: …". The cron suggests links by matching dates and titles; staff confirm.
2. **A `/videos/` page** with the two channels, filters by programme, and the facade.
3. **Diary cross-posts.** A new video creates a *draft* diary entry with the embed and the description, for an editor to finish. It is never published automatically.
4. **People in videos.** Staff tag who appears or speaks (for example "speaker at 03:12"). These tags go into the same `media_people` table as photos, with `kind = 'video'`, under the same consent and confirmation rules. Face matching on video frames is not proposed.
5. **Transcripts for search.** Only if the organisation's Google account authorises the channel (OAuth, owner only). Later, and optional.

### Proposed schema and class

```
av_videos        (id, yt_id UNIQUE, channel_id, title, description, published_at,
                  duration_s, thumb_url, status /* shown|hidden */, fetched_at, created_at)
av_video_links   (video_id, target_kind /* event|project|diary */, target_ref,
                  linked_by, linked_at)
```

Owner class: `lib/YouTubeFeed.php` with `sync()`, `refreshStale()`, `link()`, `unlink()`. Cron: `AiOps::run('youtube', static fn() => YouTubeFeed::sync())` gated to once an hour. Linking is a staff action (CSRF, capability, audit). Hiding a video is a staff action and is audited.

**Cost:** ₦0. **Effort:** RSS ingest and `/videos/` page about 1 week; API backfill and event links about 1 more week.

### Sources (section 3)

- Quota costs: https://developers.google.com/youtube/v3/determine_quota_cost
- Developer Policies and the 30-day rule: https://developers.google.com/youtube/terms/developer-policies , https://developers.google.com/youtube/terms/developer-policies-guide , https://developers.google.com/youtube/terms/revision-history
- Channel RSS feed format and 15-item limit: https://feeder.co/id/knowledge-base/rss-feed-creation/youtube-rss/ (Indonesian page; the English one was not in results) , https://docs.rs/crate/rustypipe/latest/source/src/client/channel_rss.rs
- lite-youtube-embed: https://cdn.jsdelivr.net/gh/paulirish/lite-youtube-embed@0.3.4/readme.md , https://www.npmjs.com/package/lite-youtube-embed

---

## 4. Full documentation of each individual's impact

### The problem

A person's contribution is spread across at least twelve tables in two databases. No screen shows it together. The public profile (`people/index.php`) shows a photo, a bio and a VOTM badge, nothing else. When a member asks for a reference letter, or a funder asks "what have your volunteers done", someone has to dig.

### Where the facts already live

| Fact | Table / class | Evidence level today |
|---|---|---|
| Volunteer hours | `vol_hours` (`Volunteers::hoursFor`) | `source = 'manual'` is self-reported; other sources (meetings, events) are system-recorded |
| Projects, with dates | `vol_assignments` + `vol_projects` | Staff-entered (`added_by`) |
| Teams and team roles | `vol_team_members` + `vol_teams` | Staff or team lead |
| Office held in the organisation | `team.body`, `team.office`, `team.role` | Staff-entered, **no dates** |
| Days at the centre | `gate_attendance` | System (card scan) |
| Meetings attended | Meetings / Meet attendance | System |
| Mentoring given and received | `mentorships`, `mentor_sessions` | System and staff |
| Circle and leadership stage | `LeadershipPath`, `Levels`, `InfluenceReports` | Records, reviewed |
| Courses and certificates | `certificates` + `certificate_events` | Staff-issued, verifiable |
| Milestones | `member_milestones` | System |
| Volunteer of the Month | `team.votm_month`, `votm_reason` | Staff |
| Thanks from peers | `vol_kudos` | Peer (messages are private) |
| Impact stories | `InfluenceJournal` entries marked `shareable` | Self, with consent per entry |

### What is missing

- **Roles with start and end dates** (for example "Directorate of Youth Affairs, Secretary, March 2025 to now"). `team.office` is only the current post.
- **People reached** (for example "ran 6 reading sessions for 40 pupils at a Lagos school").
- **Events attended or run** (no attendance table; see automation item 2).
- **Media appearances**: photos and videos (sections 2 and 3).
- **Testimonials** from staff, partners or beneficiaries.
- **Outside awards** and press coverage.
- **A clear evidence level** on every line, and **a privacy level** the person controls.

### The model

Two classes, following the house pattern.

**`lib/ImpactRecord.php`: a reader.** Like `MemberStatement`, it owns no table and copies nothing. `ImpactRecord::for(int $userId, string $viewer)` returns one timeline built from the sources above and from `ImpactEntries`, filtered by who is looking. A second copy of an hours figure is a figure that will one day disagree with the first.

**`lib/ImpactEntries.php`: the owner of facts that have no home.**

```
impact_entries (
  id, user_id,
  kind        VARCHAR(16)   -- role | reach | event | award | testimonial | press | other
  title       VARCHAR(160),
  detail      TEXT,
  started_on  VARCHAR(10), ended_on VARCHAR(10),
  quantity    INTEGER NULL, unit VARCHAR(24)    -- e.g. 40 'pupils'
  project_id  INTEGER NOT NULL DEFAULT 0,        -- vol_projects
  event_id    INTEGER NOT NULL DEFAULT 0,        -- av_site_events
  evidence_url VARCHAR(500), evidence_media_id INTEGER NOT NULL DEFAULT 0,
  source      VARCHAR(8)    -- self | staff | system
  status      VARCHAR(10)   -- proposed | verified | rejected | withdrawn
  verified_by VARCHAR(191), verified_at VARCHAR(32), reject_reason VARCHAR(300),
  visibility  VARCHAR(8)    -- private | members | public   (the person's choice)
  author      VARCHAR(191), -- for testimonials: who wrote it
  created_by, created_at, updated_at
)

impact_prefs (
  user_id PK,
  public_timeline INT,       -- show any of this on /people/
  consent_at, consent_text,
  default_visibility VARCHAR(8)
)

impact_statements (           -- issued PDFs, verifiable like certificates
  id, user_id, serial UNIQUE, kind /* statement | reference */,
  period_from, period_to, issued_by, issued_at, approved_by,
  status /* valid | revoked */, revoked_by, revoked_at, revoke_reason
)
```

Photos and videos join through `media_people` (section 2) and `av_video_links` / a video variant of `media_people` (section 3).

**Linking people.** The public `team` row is keyed by email. Portal members are `lms_users.id`. `Volunteers::identity()` already bridges the two by email. `ImpactRecord` should do the same and never add a third identity.

### Evidence levels (shown on every line)

| Level | Meaning | Example | How it is shown |
|---|---|---|---|
| **Recorded** | The site saw it happen | Gate scan, meeting attended, certificate issued | Plain |
| **Verified** | A staff member checked it, and is named in the audit | A role with dates, people reached, a testimonial | "Verified by Afrovanguard" |
| **Self-reported** | The person said so | Manual hours, a proposed entry | "Self-reported", shown only to the person and staff, and never in a statement unless verified |

Rules for verifying (a staff action, as the handbook requires):
- CSRF check; capability `impact_verify` in `$managementOnly`;
- **own-record refusal**: nobody verifies their own entry, or one that names them as author;
- `AdminAudit::log('impact', 'verify', …)` with old and new values;
- rejection needs a reason, and the person is told.

### Privacy levels

- **Private**: the person and staff with the capability.
- **Members**: signed-in members (for example in `portal/directory.php`).
- **Public**: the person's public profile, and only if `av_team_listable()` is true **and** `impact_prefs.public_timeline = 1`.
- Default for new entries: **members**.
- **Under-18s:** no public timeline at all. Members-only at most. Age from `NgvMember::ageFromDob`, the same source as `Guardians`. If the age is unknown, treat as under 18.
- Peer kudos text, journal entries not marked `shareable`, safeguarding and conduct records are **never** part of the record, at any level.

### On the profile page

`people/index.php` gets an "Impact" section under the bio:
- a short summary line ("312 verified hours · 4 projects · 2 offices held · since 2023");
- a timeline, newest first, grouped by year: roles, projects, events, certificates (linked to `academy/verify.php`), VOTM, photos and videos they are tagged in;
- each line shows its evidence level;
- the person edits visibility from the portal, not from the public page.

### Statements and reference letters

- **Impact statement**: a PDF of verified and recorded facts for a period, made with dompdf (`vendor/dompdf`), with a QR code (`vendor/chillerlan`) and serial pointing to a verify page, as certificates do. The member can download their own at any time. It needs no approval because it only prints verified facts. It can be revoked.
- **Reference letter**: a statement plus a written paragraph from a named staff member. The paragraph may be **drafted** by `AvRouter` (`reason` class) from verified facts only, then edited by the author. Because it vouches for someone and cannot be taken back once sent, it should go through `Approvals::hold()` for a second person. The author cannot be the subject.
- Both are listed in `impact_statements` and logged with `AdminAudit::log`.
- `PrivacyRequests::export()` must include `impact_entries`, `impact_prefs`, `impact_statements` and `media_people`.

### Effort

- `ImpactRecord` reader and the members-only timeline in the portal: about 1 week.
- `ImpactEntries` with verify, reject, visibility, and the public profile section: about 1.5 weeks.
- Statements and reference letters: about 1 week.
- Each with `tests/impact.test.php` proving every refusal (own record, wrong role, minor made public, unverified line in a statement), and mutation checks recorded in `docs/enforcement.md`.

---

## 5. How these proposals meet the organisation's five operating tests

The organisation's standard says no capability is launched unless it works without the founder, is visible without chasing, has an owner, is proven, and scales without extra staff. For each proposal above:

| Test | How it is met |
|---|---|
| Repeatable | A runbook in `docs/` per feature (for example `docs/impact-record.md`, `docs/face-tags.md`, `docs/youtube.md`), each with a named owner and version date, as `CertRegister` points to `docs/academy/people-and-certificates.md`. Someone who did not build it runs it end to end before launch. |
| Visible | Every cron job runs inside `AiOps::run()`, so the AI Ops board shows when it last ran and whether it failed. Queues (VOTM pick, impact verification, tag confirmation) use `QueueOwners` so overdue items are listed. |
| Owned | Proposed owners: People lead (VOTM, profiles, impact verification); Communications lead (YouTube, media, tags); Data protection lead (face consent, DPIA, withdrawals); Safeguarding lead (sign-off on anything involving children). |
| Proven | Tests per class, every refusal proved, every guard broken once (handbook steps 5 and 6). The DPIA is signed before face matching is built. |
| Scales | All jobs are bounded per tick and idempotent. The face model runs in staff browsers, so cost does not grow with the number of photos. YouTube stays far under quota. |

Each feature is reviewed again 12 months after launch.

---

## 6. Roadmap

### Phase 1 (about 4 to 5 weeks): safe, quick wins, no biometric data

1. YouTube RSS ingest, `av_videos`, `/videos/` page, facade embeds, video links on event pages (`lib/YouTubeFeed.php`).
2. VOTM shortlist with AI-drafted reasons (`lib/VotmShortlist.php`).
3. `ImpactRecord` reader and a members-only "My impact" page in the portal.
4. Face **detection** safeguard in the Studio media library: face count, "children or no consent?" prompt before publishing, blur tool.
5. Alt-text suggestions for media.
6. Start the **DPIA** (GAID Schedule 4 template) covering CardPhoto's Gemini use, the detection safeguard and the planned matching. Confirm whether the organisation must register as a Data Controller of Major Importance.

### Phase 2 (about 5 to 6 weeks): the impact record in full

1. Event check-in (`av_event_attendance`) and automatic hours for event roles.
2. `ImpactEntries` with verification, evidence levels and visibility.
3. Impact section on public profiles (opt-in, adults only).
4. Impact statement PDF with serial and verify page.
5. Video people-tagging by staff (no face matching).
6. Profile and consent upkeep nudges.

### Phase 3 (about 4 to 6 weeks, only after the DPIA is signed): "find this person in every photo"

1. Face consent in the portal (adults), and guardian consent for children through `lib/Guardians.php`.
2. Browser faceprints with YuNet + SFace; clustering into face groups; the Studio **People** grid (name, split and merge groups); **search the media library by person**; suggestions on new uploads with one-click confirmation; "Photos of me" in the portal, with removal.
3. Withdrawal and erasure wired into `PrivacyRequests`.
4. Reference letters with a second-person approval.
5. Impact figures in the quarterly board pack and the December "your year" note.
6. Review accuracy on real photos after 3 months. Decide then whether to stop, continue, or consider a cloud service.

---

## 7. Decisions for the owner

1. **"Find this person" (recognition).** This is the feature asked for (2.0). It adds real legal duties: a DPIA, explicit consent, and withdrawal that deletes faceprints. Confirm you want it, and who will run the consent drive among volunteers and members.
2. **Children.** Most of the gallery shows under-18s. Should children be findable at all (only with verified guardian consent, safeguarding sign-off and staff-only tags), or left out of recognition entirely? Either way, under-18s have no public impact timeline.
3. **Who signs the DPIA,** and do you have, or need, a Data Protection Officer? Will you get the gazetted wording of NDPA sections 28, 30 and 31 checked by a lawyer?
4. **Cloud or not.** Are you willing to send photos of members outside Nigeria (AWS) if browser matching is not accurate enough? Or should face matching stop there?
5. **Gemini and member photos.** `lib/CardPhoto.php` already sends member card photos to Gemini. Should that continue, be covered by the DPIA, or switch to the browser detector?
6. **YouTube channels.** Which channels count: only `@afrovanguardism`, or also `@okunalimosho`? Who in Communications owns the video catalogue?
7. **Reference letters.** Who may sign them, and should a second person always approve?
8. **VOTM scoring.** How much should self-logged hours count against system-recorded ones? Should peer kudos count?
9. **Default visibility** for new impact entries: members (recommended) or private?
10. **Owners.** Name the People, Communications, Data protection and Safeguarding owners in section 5, so each feature has a person before it is built.
