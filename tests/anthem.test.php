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
