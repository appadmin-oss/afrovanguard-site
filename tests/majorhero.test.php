<?php
/**
 * tests/majorhero.test.php — the site's major-hero pattern (About, Projects) on the
 * pages that used to have a small or missing hero: a big serif headline on the left,
 * the line and buttons on the right, no eyebrow above the headline.
 *
 * The shared component is .avh-mhero in assets/site/avh.css (Become a mentor, Reports,
 * IQ). People, Organogram and Afrovanguardism draw the same pattern in their own sheets.
 */
declare(strict_types=1);

$avh = (string) file_get_contents(AV_ROOT . '/assets/site/avh.css');
ck('major hero: the shared component sets the About/Projects headline and grid',
   str_contains($avh, '.avh-mhero h1{font-family:var(--av-serif);font-weight:400;font-size:clamp(3.5rem,7.4vw,6.75rem);line-height:.95;')
   && str_contains($avh, '.avh-mhero-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,460px),1fr));gap:32px 72px;align-items:end}'));

$hero = static function (string $html, string $cls): string {
    return preg_match('~<header class="' . preg_quote($cls, '~') . '[^"]*">(.*?)</header>~s', $html, $m) ? $m[1] : '';
};
$pages = [
    'coi/become-a-mentor/index.php' => ['avh-mhero', 'avh-mhero-side', '<h1>Become a mentor</h1>'],
    'coi/start/index.php'           => ['avh-mhero', 'avh-mhero-side', '<h1>Getting started in your Circle of Influence</h1>'],
    'reports/index.php'                    => ['avh-mhero', 'avh-mhero-side', '<h1>What our work reached, year by year</h1>'],
    'IQ/index.php'                         => ['avh-mhero', 'avh-mhero-side', '<h1>Sharpen your mind. Prove your integrity.</h1>'],
    'people/organogram/index.php'          => ['ppl-hero org-hero', 'ppl-hero-side', '<h1>How Afrovanguard is organised</h1>'],
    'philosophy/index.php'                 => ['aveth-hero', 'avphil-hero-side', '<h1>Afrovanguardism</h1>'],
];
foreach ($pages as $rel => [$cls, $side, $h1]) {
    $h = $hero(render_page(AV_ROOT . '/' . $rel), $cls);
    ck("major hero: $rel has the headline, a side with the line and a button, a breadcrumb",
       $h !== '' && str_contains($h, $h1) && str_contains($h, 'class="' . $side . '"') && str_contains($h, 'aria-label="Breadcrumb"')
       && (bool) preg_match('~class="[a-z-]*btn[ "]~', $h));
    ck("major hero: $rel has no eyebrow above the headline", !preg_match('~eyebrow|kicker~', $h));
}
ck('major hero: Franchise keeps its grid and loses the eyebrow', !str_contains((string) file_get_contents(AV_ROOT . '/franchise.php'), 'class="avfr-eyebrow"'));
