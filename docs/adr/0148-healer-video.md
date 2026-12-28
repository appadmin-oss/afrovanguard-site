# 0148: A video for "The Healer of Africa", made in code, calm by design, with lyrics

- **Status:** Accepted (2026-12-28).

## Context

The owner asked for a video of "The Healer of Africa" that can be played in meetings, with "people motion art" that is not disturbing and is backed by science, and asked for its lyrics on screen.

## Decision

- **Made in code, so it can be remade.** `tools/video/healer-of-africa.html` draws every frame for an exact time. `tools/video/render.js` turns the frames into `assets/video/the-healer-of-africa.mp4` with the song: 1920×1080, 30 fps, H.264 and AAC, with the index at the front so it starts playing at once. Open the page with `?t=<seconds>` to see any moment. Rendering again gives the same film.
- **People as points of light.** Each person is 13 points at the joints, a point-light figure (Johansson, 1973). People read these as human movement at once, and there are no faces or bodies to cast or get wrong.
- **The story, paced to the song's loudness:**
  1. 0:00–0:31: dawn, and the title.
  2. One person walks.
  3. They find someone kneeling, take their hand and lift them.
  4. The two walk on, and others catch up one by one.
  5. From 3:03, they stand in a circle, hands joined, swaying.
  6. At the drop (4:44), the circle stills and a light grows at its centre. With the final lift (4:52), the joined hands rise.
  7. 5:16: the seal and the anthem page's address.
- **Calm by design:**
  - Nothing flashes: no light changes faster than a 2 s fade, well inside WCAG 2.3.1 (no more than 3 flashes a second).
  - No stripes or grids, which cause visual discomfort near 3 cycles per degree (Wilkins).
  - Walking is at a slow, natural cadence (a cycle every 1.5 s).
  - The camera follows on a critically damped spring: no cuts, no shake, no overshoot.
  - The circle sways and breathes at 0.1 Hz, six breaths a minute, the pace of slow-breathing studies (Zaccaro et al., 2018).
- **Lyrics, one line at a time, low and large** (50 px on 1080p), so a room can read and follow them.
  - `tools/video/lyrics.json` was made from the recording itself. Two speech models read each line: their timings, and the words where they agreed. Where they disagreed, only the part both agreed on is shown, so nothing wrong appears on screen.
  - The opening chant (1:00–2:26) is in a Nigerian language that the models cannot spell, so it carries no text until the owner supplies the words.
  - To correct a line, edit `lyrics.json` and render again.
- **On the site:**
  - The song card on the anthem page has "Watch the video" and "Download for a meeting" (MP4, with its size).
  - `audio.php` also serves `assets/video/*.mp4` by byte range and uncompressed, so the video can be scrubbed.

## Consequences

- **The owner replaces ADR 0147's two `.htaccess` lines with these:**
  ```
  RewriteRule ^assets/(audio/[a-z0-9-]+\.(mp3|m4a|ogg)|video/[a-z0-9-]+\.mp4)$ audio.php [L,QSA]
  SetEnvIfNoCase Request_URI "^/assets/(audio|video)/" no-gzip dont-vary
  ```
- **Lines held back until the owner confirms the words** (shown in part, or not at all):
  - 2:58, "Unapologetically African and globally …" (shown up to "African").
  - 3:10, "… force in the global …" (shown up to "force").
  - 3:25, "… mindset(s)" (not shown).
  - 3:27, "… every other sector that holds … back" (shown up to "sector").
  - 4:23, "This is more than a movement …" (shown up to "movement").
  - 4:35, "It's about a world …" (not shown).
  - The chant from 1:00 to 2:26.
- **To undo:** remove the third entry of the song in `Anthem::SONGS`, and the video file.

## Amendment 1 (2026-12-28): a video of its own for the anthem, "Africa Arise"

- **Decision:** the anthem has its own meeting video, `assets/video/africa-arise.mp4` (2:12), drawn by `tools/video/africa-arise.html`.
- **How we got here:** three single-style drafts were turned down: the Healer scene reused, lights gathering into a map, and a plain sky. Offered four researched directions, the owner chose all four. Each is used where it fits the words.
- **Sung part only:** it starts at 0:27.5 of the recording, just before the singing at 0:30, and runs to the end, with a 1.5 s fade in and a 3 s fade out.
- **The four directions:**
  - **Our own photos (verse 1, chorus 3).** Slow pans across real Afrovanguard photos as the land and its people are named: joy, a full hall, the School Storm crowd, music, and the royal couple for "Court of we Kings". Brand anthem films lead with real people. Members' personal birthday cards in `uploads/` are not used.
  - **Stars form the seal (choruses 1 and 4).** Stars rise from the horizon and gather into a ring around the Afrovanguard seal. This follows the UEFA Champions League anthem intro, where stars rise to form its emblem.
  - **The words lead (verse 2).** Kinetic typography: the anthem's words large at the centre, lit as they are sung. An Adinkrahene (the Adinkra symbol of greatness and leadership) and kente-style edging draw in slowly behind them.
  - **The sky behind it all.** Night and stars, sunrise after "Africa arise", day, sunset, a crescent moon, and a last sunrise under the seal and the title.
- **Sing-along captions:**
  - the words sung together appear together, one line at a time, and each word lights as it is sung;
  - they are large and light, on a dark band.
  - This follows the design guidelines in the Stanford/Adobe lyric-video study (arXiv 2308.14922).
  - The word times are from speech recognition of the updated recording (`tools/video/anthem-lyrics.json`). 15 of 18 lines have sung word times; the other 3 are spread evenly across the line.
- **Calm:** photos cross-fade over 1 s or more, the sky changes over tens of seconds, stars twinkle slowly, and there are no flashes or cuts. Placement comes from a fixed seed, so every render is the same.
- **On the page:** "Watch the anthem video" and "Download for a meeting" sit under the main player (`Anthem::video()`).
- **Render:** `node tools/video/render.js --song=anthem`.
