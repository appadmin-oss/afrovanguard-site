<?php
/**
 * tests/philosophy.test.php — /philosophy/ ("Afrovanguardism"),
 * lib/philosophy_content.php.
 *
 * What is pinned:
 *   - the words: seven tenets with the organisation's names, in its order, each
 *     with a one-line idea, a paragraph and an example; five portraits; the
 *     four-line Afrovanguardist Creed; seven daily practices;
 *   - the Afrovanguard Creed (lib/anthem_content.php) is left as it is, and the
 *     page names both creeds apart;
 *   - Faith is the ethos's own (non-religious) sense of the word;
 *   - the page renders, offers plain text, has one call to action, no inline
 *     event handlers, and is linked from the nav, /ethos/, /about.html, the
 *     sitemap, the sitemap generator and the dev router.
 *
 * Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$p = require AV_ROOT . '/lib/philosophy_content.php';
$names = array_column($p['tenets'], 0);
ck('philosophy: seven tenets, named and ordered as the organisation gave them', $names === [
    'Accountability Fuels Leadership', 'Responsibility Unlocks Creativity', 'Communal Spirit Creates Synergy',
    'Diligence Breeds Excellence', 'Faith Drives Limitless Possibilities', 'Individuation Cultivates Uniqueness',
    'Cultural Appreciation Grounds Progress']);
ck('philosophy: every tenet has an idea, a paragraph and an example with its sphere',
    count(array_filter($p['tenets'], static fn(array $t): bool => $t[1] !== '' && strlen($t[2]) > strlen($t[1]) && $t[3][0] !== '' && $t[3][1] !== '')) === 7);
$ethos = require AV_ROOT . '/lib/ethos_content.php';
$valueNames = array_column($ethos['values'], 0);
ck('philosophy: each tenet starts with one of the ethos\'s seven core values',
    count(array_filter($names, static fn(string $n): bool => (bool) array_filter($valueNames, static fn(string $v): bool => str_starts_with($n, $v . ' ')))) === 7);
ck('philosophy: five portraits, with "Magnetic Leaders"', count($p['portraits']) === 5 && in_array('Magnetic Leaders', array_column($p['portraits'], 0), true)
    && !str_contains(json_encode($p), 'Magnetically'));
ck('philosophy: the Afrovanguardist Creed has four "We are" lines', $p['creed_title'] === 'The Afrovanguardist Creed' && count($p['creed']) === 4
    && count(array_filter($p['creed'], static fn(string $l): bool => str_starts_with($l, 'We are '))) === 4);
ck('philosophy: one daily practice per tenet', count($p['practices']) === 7);
$anthem = require AV_ROOT . '/lib/anthem_content.php';
ck('philosophy: the Afrovanguard Creed is untouched (8 lines, "I am an African Model.")', count($anthem['creed']) === 8 && $anthem['creed'][0] === 'I am an African Model.');
ck('philosophy: Faith is belief in our roots, as the ethos defines it', str_contains($p['tenets'][4][2], 'belief in our roots'));
$words = strtolower(json_encode($p, JSON_UNESCAPED_UNICODE));
foreach (['superhuman', 'the only path', 'unleash', 'tapestry', 'delve', 'testament', 'not just a movement', 'sacred', 'divine', 'god'] as $w) {
    ck("philosophy: the words avoid \"$w\"", !preg_match('/\b' . preg_quote($w, '/') . '\b/', $words));
}

/* ── The page ──────────────────────────────────────────────────── */
$render = static function (array $get): string {
    $_GET = $get; $_SERVER['REQUEST_URI'] = '/philosophy/';
    ob_start();
    try { require AV_ROOT . '/philosophy/index.php'; } finally { $out = (string) ob_get_clean(); $_GET = []; }
    return $out;
};
$html = $render([]);
ck('philosophy: page renders the title', str_contains($html, '<h1>Afrovanguardism</h1>'));
ck('philosophy: page renders all seven tenets', substr_count($html, 'class="aveth-c"') === 7
    && count(array_filter($names, static fn(string $n): bool => str_contains($html, '>' . e($n) . '</h3>'))) === 7);
ck('philosophy: each tenet has an example', substr_count($html, 'class="avphil-eg"') === 7);
ck('philosophy: page renders five portraits', substr_count((string) preg_replace('~.*<ol class="aveth-marks avphil-portraits">(.*?)</ol>.*~s', '$1', $html), '<li>') === 5);
ck('philosophy: page renders the Afrovanguardist Creed', str_contains($html, 'The Afrovanguardist Creed') && str_contains($html, e($p['creed'][0])));
ck('philosophy: names the other creed and links it', str_contains($html, 'href="/anthem/#creed"'));
ck('philosophy: one call to action, to the movement\'s join link', substr_count($html, 'class="avphil-join"') === 1
    && str_contains($html, 'class="avphil-join" href="https://cacentre.afrovanguard.org.ng/volunteer"'));
ck('philosophy: links the ethos', str_contains($html, 'href="/ethos/#values"'));
ck('philosophy: breadcrumb and JSON-LD', str_contains($html, 'aria-label="Breadcrumb"') && str_contains($html, '"@type":"BreadcrumbList"') && str_contains($html, '"headline":"Afrovanguardism"'));
ck('philosophy: the nav marks this page as current', str_contains($html, '<a href="/philosophy/" aria-current="page">Afrovanguardism</a>'));
ck('philosophy: every section is labelled', substr_count($html, '<section ') === 6
    && !preg_match('~<section(?![^>]*aria-(labelledby|label)=)[^>]*>~', $html));
ck('philosophy: no inline event handlers', !preg_match('/\son[a-z]+="/', $html));
ck('philosophy: links the plain-text version', str_contains($html, 'href="?format=txt"'));
$txt = $render(['format' => 'txt']);
ck('philosophy: ?format=txt is plain text with every tenet and the creed', str_starts_with($txt, 'AFROVANGUARDISM')
    && count(array_filter($names, static fn(string $n): bool => str_contains($txt, $n))) === 7 && str_contains($txt, $p['creed'][3]));

/* ── Linked from the site ──────────────────────────────────────── */
ck('philosophy: linked from the site nav', str_contains((string) file_get_contents(AV_ROOT . '/partials/avh-chrome.php'), 'href="/philosophy/"'));
ck('philosophy: linked from /ethos/', str_contains((string) file_get_contents(AV_ROOT . '/ethos/index.php'), 'href="/philosophy/"'));
ck('philosophy: linked from /about.html', str_contains((string) file_get_contents(AV_ROOT . '/about.html'), 'href="/philosophy/"'));
ck('philosophy: in the sitemap', str_contains((string) file_get_contents(AV_ROOT . '/sitemap.xml'), '/philosophy/</loc>'));
ck('philosophy: in the sitemap generator, so a rebuild keeps it', str_contains((string) file_get_contents(AV_ROOT . '/lib/Sitemap.php'), "['philosophy/',"));
ck('philosophy: the dev router serves it', str_contains((string) file_get_contents(AV_ROOT . '/router.php'), "'/philosophy/index.php'"));
