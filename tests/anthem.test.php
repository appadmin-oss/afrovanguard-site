<?php
/**
 * tests/anthem.test.php — the anthem and creed (/anthem/, lib/Anthem.php,
 * lib/anthem_content.php).
 *
 * What is pinned:
 *   - the words: 17 sung lines (two verses, the chorus twice) and 8 creed lines,
 *     and /ethos/ shows the same creed as /anthem/;
 *   - line timings are used only when they match the words one for one and
 *     run forwards, so a bad timing file can never light the wrong line;
 *   - the page renders with and without a recording, offers the plain-text
 *     version, and is linked from the nav, the ethos page and the sitemap.
 *
 * Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);
require_once AV_ROOT . '/lib/Anthem.php';

$c = Anthem::content();
$lines = Anthem::lines();
ck('anthem: 17 sung lines', count($lines) === 17);
ck('anthem: two verses and the chorus twice',
    array_column($c['anthem'], 0) === ['verse', 'chorus', 'verse', 'chorus']);
ck('anthem: starts "With love and joyful heart"', $lines[0][1] === 'With love and joyful heart,');
ck('anthem: the chorus is "Africa arise, take your place now"',
    $c['anthem'][1][2] === ['Africa arise,', 'take your place now.'] && $c['anthem'][3][2] === $c['anthem'][1][2]);
ck('anthem: the creed has 8 lines', count($c['creed']) === 8);
ck('anthem: the creed opens "I am an African Model."', $c['creed'][0] === 'I am an African Model.');
$ethos = require AV_ROOT . '/lib/ethos_content.php';
ck('anthem: /ethos/ shows the same creed', $ethos['creed'] === $c['creed']);

/* ── Timings ───────────────────────────────────────────────────── */
$lrc = '';
foreach ($lines as $i => [, $w]) $lrc .= sprintf("[%02d:%05.2f]%s\n", intdiv(5 + $i * 3, 60), fmod(5 + $i * 3, 60), $w);
$t = Anthem::timings("[ar:Afrovanguard]\n[ti:Africa Arise]\n" . $lrc);
ck('anthem: a matching LRC file gives one time per line', is_array($t) && count($t) === 17 && $t[0] === 5.0 && $t[16] === 53.0);
ck('anthem: one line short is ignored', Anthem::timings(implode("\n", array_slice(explode("\n", trim($lrc)), 0, 16))) === null);
ck('anthem: times that go backwards are ignored',
    Anthem::timings(str_replace('[00:08.00]', '[00:04.00]', $lrc)) === null);
ck('anthem: no file means no timings', Anthem::timings('') === null);
ck('anthem: [offset] shows lines sooner', (Anthem::timings("[offset:+500]\n" . $lrc)[0] ?? null) === 4.5);
ck('anthem: mm:ss and mm:ss.xxx both read', Anthem::parseLrc("[01:02]a\n[01:02.345]b") === [62.0, 62.35]);

/* ── Plain text ────────────────────────────────────────────────── */
$txt = Anthem::text();
ck('anthem: plain text has the chorus in capitals', str_contains($txt, "AFRICA ARISE,\nTAKE YOUR PLACE NOW."));
ck('anthem: plain text has the creed', str_contains($txt, 'I put my environment in order.'));

/* ── The page ──────────────────────────────────────────────────── */
$render = static function (array $get): string {
    $_GET = $get; $_SERVER['REQUEST_URI'] = '/anthem/';
    ob_start();
    try { require AV_ROOT . '/anthem/index.php'; } finally { $out = (string) ob_get_clean(); $_GET = []; }
    return $out;
};
$html = $render([]);
ck('anthem: page renders every sung line', substr_count($html, 'data-avan-line="') === 17);
ck('anthem: page renders the creed', str_contains($html, 'I am a selfless one.'));
if (!Anthem::audio()) {
    ck('anthem: without a recording, says it is coming', str_contains($html, 'The recording is coming soon.') && !str_contains($html, '<audio'));
}
ck('anthem: has the full-screen view', str_contains($html, 'data-avan-stage') && str_contains($html, 'data-stage-song'));
ck('anthem: the full-screen button starts hidden (shown by script)', (bool) preg_match('/data-avan-open hidden/', $html));
ck('anthem: links the plain-text version', str_contains($html, 'href="?format=txt"'));
ck('anthem: no inline event handlers', !preg_match('/\son[a-z]+="/', $html));
ck('anthem: ?format=txt is the text', $render(['format' => 'txt']) === Anthem::text());
ck('anthem: the timing tool is not indexed', str_contains($render(['timing' => '1']), 'noindex') && str_contains($render(['timing' => '1']), 'data-avan-timer'));

ck('anthem: linked from the site nav', str_contains((string) file_get_contents(AV_ROOT . '/partials/avh-chrome.php'), 'href="/anthem/"'));
ck('anthem: linked from the ethos creed', str_contains((string) file_get_contents(AV_ROOT . '/ethos/index.php'), 'href="/anthem/"'));
ck('anthem: in the sitemap', str_contains((string) file_get_contents(AV_ROOT . '/sitemap.xml'), '/anthem/</loc>'));
ck('anthem: in the sitemap generator, so a rebuild keeps it', str_contains((string) file_get_contents(AV_ROOT . '/lib/Sitemap.php'), "['anthem/',"));
ck('anthem: the dev router serves it', str_contains((string) file_get_contents(AV_ROOT . '/router.php'), "'/anthem/index.php'"));

/* ── The page and full-screen view as redesigned (December 2026) ───────── */
ck('anthem: the breadcrumb is styled by the page itself (its .av-crumbs styles were never loaded here)',
    str_contains($html, '<nav class="avan-crumbs" aria-label="Breadcrumb"><ol>') && !str_contains($html, 'class="av-crumbs"')
    && str_contains((string) file_get_contents(AV_ROOT . '/assets/site/avan.css'), '.avan-crumbs ol{list-style:none'));
ck('anthem: the player names each part of the song, each a link to it',
    substr_count($html, 'href="#avan-part-') === 4 && substr_count($html, 'id="avan-part-') === 4);
if (Anthem::timings()) {
    ck('anthem: the page says when the singing starts', (bool) preg_match('/The singing starts at \d+:\d\d, after the instrumental opening\./', $html));
}
ck('anthem: the creed is numbered 01–08', str_contains($html, '>01</span>') && str_contains($html, '>08</span>'));
ck('anthem: the full-screen buttons say what they do', str_contains($html, '>Close full-screen view<') && str_contains($html, '>Fill the screen<')
    && !str_contains($html, 'data-stage-song aria-pressed'));
ck('anthem: the full-screen view has the lead-in (countdown and four dots) and no previous line',
    str_contains($html, 'data-stage-count') && substr_count((string) preg_replace('~.*data-stage-dots[^>]*>(.*?)</div>.*~s', '$1', $html), '<span></span>') === 4
    && !str_contains($html, 'data-stage-prev'));
$avanCss = (string) file_get_contents(AV_ROOT . '/assets/site/avan.css');
$avanJs  = (string) file_get_contents(AV_ROOT . '/assets/site/avan.js');
ck('anthem: at rest every line is bright; sung lines dim only once the song has started',
    str_contains($avanCss, '.is-running .avan-line.is-past') && !str_contains($avanCss, '.is-synced .avan-line{') && str_contains($avanJs, "root.classList.toggle('is-running'"));
ck('anthem: the chorus is not set in capitals on the page or the big screen', !str_contains($avanCss, '.avan-sec--chorus .avan-line{text-transform:uppercase') && !str_contains($avanCss, 'is-chorus{text-transform:uppercase'));
ck('anthem: the opening is called the instrumental opening, never "Introduction"', str_contains($avanJs, "'Instrumental opening'") && !str_contains($avanJs, "'Introduction'"));
ck('anthem: the key hints name → next line with the song on too', str_contains($avanJs, "'Space play or pause · → next line · '"));
ck('anthem: line-end commas and full stops are left off on the big screen only', str_contains($avanJs, "replace(/[,.;:]+$/, '')") && str_contains($html, 'With love and joyful heart,'));

/* ── more of our songs (owner, 2026-12-28) ──────────────────────────────── */
$songs = Anthem::songs();
ck('songs: The Healer of Africa is listed with its length', count($songs) >= 1 && $songs[0][1] === 'The Healer of Africa' && str_starts_with($songs[0][0], '/assets/audio/the-healer-of-africa.mp3?v=') && $songs[0][2] === '5:29');
ck('songs: a song whose file is missing is not shown', Anthem::songs(sys_get_temp_dir() . '/no-such-site-' . random_int(1000, 9999)) === []);
$ap = (string) file_get_contents(AV_ROOT . '/anthem/index.php');
ck('songs: the anthem page lists them, each player named by its title, loading nothing until played', str_contains($ap, 'id="songs"') && str_contains($ap, 'aria-labelledby="avan-song-<?= $si ?>"') && str_contains($ap, 'preload="none"'));
ck('songs: the file is a web-sized MP3', is_file(AV_ROOT . '/assets/audio/the-healer-of-africa.mp3') && filesize(AV_ROOT . '/assets/audio/the-healer-of-africa.mp3') < 6_000_000);

/* ── the custom player and the audio stream (owner, 2026-12-28) ─────────── */
$ap = (string) file_get_contents(AV_ROOT . '/anthem/index.php');
ck('player: both the anthem and each song use the custom player, named and with their length', substr_count($ap, ' data-avp ') >= 2 && str_contains($ap, 'data-avp-title="<?= e($title) ?>"') && str_contains($ap, 'data-avan-audio data-avp') && str_contains($ap, "av_asset('/assets/site/avplayer.js')"));
$pj = (string) file_get_contents(AV_ROOT . '/assets/site/avplayer.js');
ck('player: native controls stay until the script runs (works without JavaScript)', str_contains($ap, 'class="avan-song-audio" controls') && str_contains($pj, "audio.removeAttribute('controls')"));
ck('player: the bar is a keyboard slider with spoken values; one plays at a time; lock-screen controls', str_contains($pj, "role: 'slider'") && str_contains($pj, "'aria-valuetext'") && str_contains($pj, "if (o !== audio && !o.paused) o.pause();") && str_contains($pj, 'navigator.mediaSession'));
$run = function (string $uri, string $range = ''): string {
    $env = 'REQUEST_URI=' . escapeshellarg($uri) . ($range !== '' ? ' HTTP_RANGE=' . escapeshellarg($range) : '');
    return (string) shell_exec('cd ' . escapeshellarg(AV_ROOT) . " && $env php audio.php 2>/dev/null");
};
$song = (string) file_get_contents(AV_ROOT . '/assets/audio/the-healer-of-africa.mp3');
ck('stream: a byte range returns exactly those bytes', $run('/assets/audio/the-healer-of-africa.mp3?v=1', 'bytes=1000-1999') === substr($song, 1000, 1000));
ck('stream: the last bytes, by suffix range', $run('/assets/audio/the-healer-of-africa.mp3', 'bytes=-500') === substr($song, -500));
ck('stream: refuses anything outside assets/audio', $run('/assets/audio/../config.php') === '' && $run('/assets/audio/../../router.php') === '' && $run('/assets/audio/the-healer-of-africa.php') === '' && $run('/assets/audio/nope.mp3') === '');
ck('stream: tells Cloudflare and the host not to compress it', str_contains((string) file_get_contents(AV_ROOT . '/audio.php'), 'no-transform') && str_contains((string) file_get_contents(AV_ROOT . '/router.php'), "require __DIR__ . '/audio.php'"));

/* ── the song's video (ADR 0148) ───────────────────────────────────────── */
$ap = (string) file_get_contents(AV_ROOT . '/anthem/index.php');
ck('video: the song card links the video and offers it to download for a meeting', str_contains($ap, 'Watch the video') && str_contains($ap, 'Download for a meeting') && str_contains($ap, 'download="<?= e($title) ?> (Afrovanguard).mp4"'));
$tmp = sys_get_temp_dir() . '/avvid' . bin2hex(random_bytes(4));
@mkdir("$tmp/assets/audio", 0777, true); @mkdir("$tmp/assets/video", 0777, true);
copy(AV_ROOT . '/assets/audio/the-healer-of-africa.mp3', "$tmp/assets/audio/the-healer-of-africa.mp3");
$noVid = Anthem::songs($tmp);
file_put_contents("$tmp/assets/video/the-healer-of-africa.mp4", str_repeat('v', 3 * 1048576));
$withVid = Anthem::songs($tmp);
ck('video: no file, no link; with the file, a stamped link and its size', ($noVid[0][3] ?? 'x') === '' && str_starts_with($withVid[0][3] ?? '', '/assets/video/the-healer-of-africa.mp4?v=') && ($withVid[0][4] ?? '') === '3 MB');
array_map('unlink', ["$tmp/assets/audio/the-healer-of-africa.mp3", "$tmp/assets/video/the-healer-of-africa.mp4"]);
if (is_file(AV_ROOT . '/assets/video/the-healer-of-africa.mp4')) {
    $v = (string) file_get_contents(AV_ROOT . '/assets/video/the-healer-of-africa.mp4', false, null, 0, 4000);
    ck('stream: the video by byte range', $run('/assets/video/the-healer-of-africa.mp4', 'bytes=0-3999') === $v);
}
ck('stream: refuses a video outside assets/video', $run('/assets/video/../../router.php') === '' && $run('/assets/video/nope.mp4') === '');
$ly = json_decode((string) file_get_contents(AV_ROOT . '/tools/video/lyrics.json'), true);
$okLy = is_array($ly) && count($ly) > 10; $prev = 0.0;
foreach ((array) $ly as $l) { $okLy = $okLy && $l['start'] >= $prev && $l['end'] > $l['start'] && $l['end'] <= 329.4 && trim((string) $l['text']) !== ''; $prev = (float) $l['end']; }
ck('lyrics: in order, never overlapping, inside the song', $okLy);
$vh = (string) file_get_contents(AV_ROOT . '/tools/video/healer-of-africa.html');
ck('video: calm by design (breathing pace 0.1 Hz, slow fades, no cuts)', str_contains($vh, 'const BREATH = 0.1;') && !preg_match('/setInterval|Math\.random/', $vh));
/* The anthem's video (ADR 0148 amendment 1): the sung part only, linked under the main player. */
@mkdir("$tmp/assets/video", 0777, true);
ck('anthem video: no file, no link', Anthem::video(Anthem::VIDEO, $tmp) === ['', '']);
file_put_contents("$tmp/" . Anthem::VIDEO, str_repeat('a', 2 * 1048576));
[$aVid, $aSize] = Anthem::video(Anthem::VIDEO, $tmp);
ck('anthem video: with the file, a stamped link and its size', str_starts_with($aVid, '/assets/video/africa-arise.mp4?v=') && $aSize === '2 MB');
unlink("$tmp/" . Anthem::VIDEO);
$ap = (string) file_get_contents(AV_ROOT . '/anthem/index.php');
ck('anthem video: the page offers it to watch and to download', str_contains($ap, 'Anthem::video()') && str_contains($ap, 'Watch the anthem video') && str_contains($ap, 'download="Africa Arise (Afrovanguard).mp4"'));
$al = json_decode((string) file_get_contents(AV_ROOT . '/tools/video/anthem-lyrics.json'), true);
$okA = is_array($al) && count($al) >= 17; $prev = 0.0;
foreach ((array) $al as $l) { $okA = $okA && $l['start'] >= $prev && $l['end'] > $l['start'] && $l['end'] <= 132.2 && trim((string) $l['text']) !== ''; $prev = (float) $l['end']; }
ck('anthem video lyrics: in order, never overlapping, inside the video', $okA);
$okW = true; foreach ((array) $al as $l) { $okW = $okW && count($l['words']) === count(explode(' ', $l['text'])); }
ck('anthem video lyrics: one time per word, for the sing-along highlight', $okW);
$aa = (string) file_get_contents(AV_ROOT . '/tools/video/africa-arise.html');
ck('anthem video: its own scene (photos, stars forming the seal, the words, the sky), no member uploads, fixed seed, no timers', $aa !== $vh && str_contains($aa, 'function starSeal(') && str_contains($aa, 'function photos(') && str_contains($aa, 'function wordsLead(') && !str_contains($aa, 'uploads/') && !preg_match('/setInterval|Math\.random/', $aa));
