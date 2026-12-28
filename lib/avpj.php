<?php
/**
 * lib/avpj.php — read model for the project pages (REPLACEMENT_MAP row 6).
 *
 * Behaviour ported from the projectVals() of design/Afrovanguard Project.dc.html:
 * the facts panel, the three join steps, the call to action, the How to join
 * images and the three "Other projects" all derive from one project entry in
 * lib/projects_content.php. No markup here; projects/_detail.php renders it.
 */
declare(strict_types=1);

const AVPJ_VOLUNTEER_URL = 'https://cacentre.afrovanguard.org.ng/volunteer';
/** Each project page's directorate on the People page (AV_TEAM_STRUCTURE body): its team. */
const AVPJ_DIRECTORATE = ['sts' => 'sts', 'africa-gates' => 'gates', 'techhome' => 'techome', 'mediapro' => 'mediapro',
    'kap' => 'kcap', 'bec' => 'bec', 'career-hub' => 'careerhub'];

/** Every project, keyed by slug, in the design's card order. */
function avpj_projects(): array
{
    static $all = null;
    if ($all === null) {
        $all = require AV_ROOT . '/lib/projects_content.php';
    }
    return $all;
}

/** The filter categories, in the design's order, with their counts. */
function avpj_filters(array $all): array
{
    $out = ['All' => count($all)];
    foreach (['Arts & Media', 'Leadership', 'Technology', 'Business', 'Culture'] as $c) {
        $out[$c] = count(array_filter($all, static fn (array $p): bool => $p['cat'] === $c));
    }
    return $out;
}

/**
 * What each shared photograph actually shows — one description, used for its
 * alt text wherever it appears (tests/siteaudit.test.php holds the static
 * pages to it). A photo lent to a project is still described as what it is.
 */
const AVPJ_IMG_ALT = [
    '/Images/Afrovanguard Volunteers Get-Together- Lagos ChapterOn December 8th, 2024, the Lagos Chapter of  (1).webp' => 'Afrovanguard volunteers at the Lagos Chapter get-together, December 2024',
    '/Images/Afrovanguard Volunteers Get-Together- Lagos ChapterOn December 8th, 2024, the Lagos Chapter of  (4).webp' => 'Afrovanguard volunteers at the Lagos Chapter get-together, December 2024',
    '/Images/Afrovanguard Volunteers Get-Together- Lagos ChapterOn December 8th, 2024, the Lagos Chapter of  (5).webp' => 'Afrovanguard volunteers at the Lagos Chapter get-together, December 2024',
    '/Images/Afrovanguard Volunteers Get-Together- Lagos ChapterOn December 8th, 2024, the Lagos Chapter of .webp' => 'Afrovanguard volunteers at the Lagos Chapter get-together, December 2024',
    '/assets/img/expressions/sts-2560.webp' => 'Pupils crowding round a table at a Street-To-Stardom school outreach, seen from above',
    '/assets/img/expressions/sts-music-2560.webp' => 'Two young people playing guitars beside a sound desk, with a mentor guiding them',
    '/assets/img/expressions/kap-1920.webp' => 'Yeye Oodua, holding a ceremonial sword, greeting a king in yellow aso-oke at the palace',
    '/assets/img/expressions/art-sts-1920.webp' => 'Flat abstract art in navy, gold and red: a rising sun with arcs like stage light',
    '/assets/img/expressions/art-techhome-1920.webp' => 'Flat abstract art in green, gold and navy: squares and a line joined by nodes',
    '/assets/img/expressions/art-kap-1920.webp' => 'Flat abstract art in gold, navy and red: a stepped crown shape above a zigzag and a row of beads',
    '/assets/img/expressions/art-africa-gates-1920.webp' => 'Flat abstract art in green and gold: a tall arch and a star above a woven band',
    '/assets/img/expressions/art-bec-1920.webp' => 'Flat abstract art in navy, gold and red: three rising blocks under a gold arc',
    '/assets/img/expressions/art-career-hub-1920.webp' => 'Flat abstract art in cream, green and navy: stepping squares leading to a doorway',
    '/assets/img/expressions/art-mediapro-1920.webp' => 'Flat abstract art in red, gold and navy: a camera aperture and a band of woven pattern',
    '/assets/img/expressions/techhome-2560.webp' => 'Young people in a classroom facing a projector screen during a training session',
    '/Images/alimosho.jpg' => 'An Alimosho community celebration of Nigeria at 60',
    '/Images/bootcamp1.png' => 'Children at an Afrovanguard community programme in Alimosho',
    '/Images/career1.png' => 'Three volunteers in Alimosho T-shirts',
    '/Images/culture1.png' => 'A cultural dance performance with drummers',
    '/Images/gates1.png' => 'A speaker on stage at an Africa GATES event',
    '/Images/gates2.png' => 'Young volunteers in green Alimosho T-shirts celebrating',
    '/Images/storm2.jpg' => 'Students and volunteers at a School Storm outreach in a Lagos secondary school',
    '/Images/storm3.png' => 'A volunteer speaking to pupils at a School Storm outreach',
    '/Images/summer1.png' => 'Two smiling girls in Alimosho T-shirts',
    '/Images/summer4.png' => 'A young person holding a hand-written “Support us” sign',
    '/Images/summer6.jpg' => 'Teenagers holding hand-written signs about character and accountability',
];

function avpj_img_alt(string $src, string $fallback = ''): string
{
    return AVPJ_IMG_ALT[rawurldecode((string) strtok($src, '?'))] ?? $fallback;
}

/** Everything the detail page shows for $slug, or null when it has no page here. */
function avpj_view(array $all, string $slug): ?array
{
    $p = $all[$slug] ?? null;
    if ($p === null || empty($p['local'])) return null;
    $sel = !empty($p['selective']);

    $gallery = $p['gallery'] ?? array_slice(array_values(array_filter(
        ['/Images/storm2.jpg', '/Images/summer6.jpg', '/Images/gates1.png'],
        static fn (string $g): bool => $g !== $p['img'])), 0, 2);

    $others = [];
    foreach ($all as $s => $o) {
        if ($s === $slug) continue;
        $others[$s] = $o;
        if (count($others) === 3) break;
    }

    return [
        'slug'    => $slug,
        'p'       => $p,
        'facts'   => [
            ['Category', $p['cat']],
            ['Status', $p['status']],
            ['Entry', $sel ? 'Application' : 'Open to all'],
            ['Base', 'Alimosho, Lagos'],
        ],
        'steps'   => [
            [$sel ? 'Apply' : 'Sign up', $sel
                ? 'Submit a short application. We look for a real wish to lead and to serve.'
                : 'Tell us who you are and where you want to serve. Anyone can join.'],
            ['Show up', 'Join sessions at a CACENTRE with mentors who are doing the work themselves.'],
            ['Grow into a Vanguard', 'Build real skills and character, then come back to mentor the next group.'],
        ],
        /* The hero's first button explores the Expression: its own website when it has one, otherwise
           its mandate on this page. An Expression is not a course, so nothing here says "Register" (owner, 2026-12-28). */
        'cta'     => 'Explore ' . (!empty($p['site']) ? $p['name'] : $p['abbr']),
        'ctaHref' => !empty($p['site']) ? (string) $p['site'][0] : '#avpj-mandate',
        'ctaExt'  => !empty($p['site']),
        'joinCta' => $sel ? 'Apply to join' : 'Join as a volunteer',
        'joinHref' => !empty($p['ext']) ? $p['href'] : AVPJ_VOLUNTEER_URL,
        'gallery' => $gallery,
        'others'  => $others,
        'programmes' => $p['programmes'] ?? [],
    ];
}

/**
 * One published project as a card (records.css .rc): the expression page, the projects
 * directory, Across Afrovanguard and a record's "More from" all print the same card.
 * Numbers only when above zero. $fallbackImg stands in when the record has no photo.
 */
function avpj_record_card(array $card, int $i = 0, string $fallbackImg = '', string $heading = 'h3'): string
{
    $h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $month = static fn(string $d): string => preg_match('/^(\d{4})-(\d{2})/', $d, $m) ? date('M Y', (int) mktime(0, 0, 0, (int) $m[2], 1, (int) $m[1])) : '';
    /* No photo of its own: a made cover (PublicProjects::coverHtml), never a borrowed photo
       repeated across cards. $fallbackImg is kept for callers but no longer used. */
    $s = $month((string) $card['starts_on']); $f = $month((string) $card['ends_on']);
    $when = $s !== '' && $f !== '' && $s !== $f ? "$s to $f" : ($s !== '' && $card['status'] === 'active' ? "Since $s" : ($s ?: $f));
    if (($y = PublicProjects::wholeYear((string) $card['starts_on'], (string) $card['ends_on'])) !== '') $when = $y;
    $c = $card['counts'] ?? ['reached' => 0, 'events' => 0, 'partners' => 0, 'reports' => 0];
    $nums = array_slice(array_filter([['people came', $c['reached']], [$c['events'] === 1 ? 'event' : 'events', $c['events']],
        [$c['partners'] === 1 ? 'partner' : 'partners', $c['partners']], [$c['reports'] === 1 ? 'report' : 'reports', $c['reports']]], static fn($x) => $x[1] > 0), 0, 4);
    $hx = in_array($heading, ['h2', 'h3'], true) ? $heading : 'h3';
    $o = '<li class="rc rv" style="--d:' . (min($i, 4) * 0.08) . 's"><div class="rc-in">'
       . PublicProjects::coverHtml($card)
       . '<div class="rc-body"><p class="rc-kick">' . $h((string) $card['initiative']['name']) . (($card['type_label'] ?? '') !== '' ? ' · ' . $h((string) $card['type_label']) : '') . '</p>'
       . "<$hx><a href=\"" . $h((string) $card['url']) . '">' . $h((string) $card['title']) . "</a></$hx>";
    if ($when !== '' || $card['location'] !== '') {
        $o .= '<p class="rc-meta">' . ($when !== '' ? '<span>' . $h($when) . '</span>' : '') . ($card['location'] !== '' ? '<span>' . $h((string) $card['location']) . '</span>' : '') . '</p>';
    }
    if ($card['excerpt'] !== '') $o .= '<p class="rc-ex">' . $h((string) $card['excerpt']) . '</p>';
    if ($nums) {
        $o .= '<dl class="rc-n">';
        foreach ($nums as [$l, $v]) $o .= '<div><dt>' . $h($l) . '</dt><dd>' . number_format((int) $v) . '</dd></div>';
        $o .= '</dl>';
    }
    return $o . '<p class="rc-go" aria-hidden="true">Read the record <span>→</span></p></div></div></li>' . "\n";
}
