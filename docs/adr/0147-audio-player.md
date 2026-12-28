# 0147: One custom audio player, and audio served by byte range, uncompressed

- **Status:** Accepted (2026-12-28).

## Context

The owner added a second song ("The Healer of Africa") and asked for custom players with better UX, "like an Apple designer".

Each browser draws its own `<audio controls>`, and they don't match each other or the site. A check on 2026-12-28 found two problems with the live site's audio:

- The live host compresses the MP3 (`content-encoding: br`, from Cloudflare) and answers a Range request with the whole file (200 instead of 206).
- Without byte ranges, a browser can't seek, so pressing a line of the anthem restarts it. Safari on iPhone refuses to play such audio at all.

The PDFs on the live site are compressed in the same way, despite their `no-gzip` rule.

## Decision

- **One player, `assets/site/avplayer.js`, for every `<audio data-avp>` on the anthem page.** It is progressive: the native controls stay until the script runs, and the script then drives the same `<audio>` element. The anthem's line-by-line words and its full-screen view keep working.
  - **Play button:** one round button, gold on the anthem's dark card and ink on a song card. A ring turns while the audio loads.
  - **Progress bar:** thin, thickening and showing its knob under the pointer, the finger or keyboard focus. While dragging, the time follows the finger, and the song moves when it is released. Time played sits on the left and time left (−m:ss) on the right, in tabular figures. Before anything loads, the known length shows.
  - **Song cards:** artwork (the seal), the title, "Afrovanguard · m:ss" and the play button on one line, with the bar beneath. The card lifts and the artwork grows slightly while it plays, as in Apple Music.
  - **Behaviour:**
    - Only one recording plays at a time.
    - The phone's lock screen and headphone buttons get the title, the artwork, play/pause and seeking (Media Session).
    - The bar is a slider. Its value is spoken ("3 minutes 2 seconds of 5 minutes 29 seconds"), the arrow keys move 5 s, Page Up/Down move 30 s, and Home/End go to the ends. Space or K plays.
    - If loading fails, the card offers a download.
    - Motion stops under reduced motion.
- **Audio is served by `audio.php`.** It answers Range requests with 206 and sends `Cache-Control: … no-transform` so that Cloudflare and the host leave the bytes alone. A stamped URL (`?v=`) is cached for a year. It serves only `assets/audio/<name>.(mp3|m4a|ogg)`. `router.php` uses it on the dev server. On the live host, `.htaccess` must send the audio there (see Consequences).

## Consequences

- **The owner adds two lines to `.htaccess`.** The file isn't committed. Add them beside the `llms.txt` rule:
  ```
  RewriteRule ^assets/audio/[a-z0-9-]+\.(mp3|m4a|ogg)$ audio.php [L,QSA]
  SetEnvIfNoCase Request_URI "^/assets/audio/" no-gzip dont-vary
  ```
  Until then, the player works, but seeking may not, and an iPhone may not play.
- If Cloudflare still compresses after this, a Cloudflare Compression Rule can exclude `/assets/audio/`.
- **To undo:** remove `data-avp` from the `<audio>` tags (the native controls return) and the `.htaccess` lines (static files are served again).

## Amendment 1 (2026-12-28): the anthem page's nav

- **What was wrong:** the anthem page loaded the nav but not its control styles (language, search, accessibility). Its language button showed as a grey browser-default box with a border, and its search icon was spaced wrongly.
- **Decision:**
  - The page now loads `A11y::head()`.
  - `avh_nav()` adds the same styles to any page whose head left them out. `A11y::head()` runs once per page, so nothing loads twice.
  - The static-page build (`avh_chrome_html()`) skips this, because static pages carry the styles in their own head.
- **Proof:** `tests/navassets.test.php`. Removing the fallback, the build guard or the anthem head line each fails 1 check.

## Amendment 2 (2026-12-28): the updated anthem recording

- **What changed:** `assets/audio/afrovanguard-anthem.mp3` is the updated recording (2:40). It was re-encoded to a constant 128 kbps, because `Anthem::length()` reads the first frame header.
- **The first recording is kept:**
  - it is `africa-arise-first-recording.mp3` (2:34), listed under "More of our songs" as "Africa Arise (first recording)";
  - its timings are kept in `africa-arise-first-recording.lrc`.
- **Timings:** the anthem's `.lrc` was re-timed from the new recording. Each line starts where speech recognition heard its first word.
