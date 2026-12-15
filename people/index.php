<?php
/**
 * people/index.php — the team directory and individual profiles.
 *   /people/              → directory: a plain hero, a slim Volunteer of the Month strip, one
 *                           toolbar (search, and one row of group chips with counts that are
 *                           in-page links without script and filters with it), Trustees (the spotlight)
 *                           full width, then one section per constitutional body
 *                           (AV_TEAM_STRUCTURE), each a full-width header over a grid of
 *                           cards, then a call to action
 *   /people/<id>-<slug>/  → a single member's profile (see .htaccess; ?id=N)
 *
 * Server-rendered from the native team data (lib/people.php). Only rows that
 * pass av_team_listable() are ever shown here: curated by hand, or auto-synced
 * AND opted in, and never a system or organisation account. Everything is in
 * the markup, so the page works without script; people/people.js only adds
 * the search (hidden until it runs) and turns the chips into filters, keeps them in
 * the URL (?q=, ?g=), and on a profile points "All our people" back at the
 * filtered directory the visitor came from.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';
require_once AV_ROOT . '/lib/partials.php';
require_once AV_ROOT . '/lib/people.php';
require_once AV_ROOT . '/lib/Organogram.php';

$S = rtrim(SITE_URL, '/');
$pdo = Database::pdo();
$id = (int) ($_GET['id'] ?? 0);

// The routes the nav and footer use for "Volunteer" and "Become a member".
defined('PPL_VOLUNTEER_URL') || define('PPL_VOLUNTEER_URL', 'https://cacentre.afrovanguard.org.ng/volunteer');
defined('PPL_MEMBER_URL') || define('PPL_MEMBER_URL', '/academy/#membership');

/* ---------- helpers ---------- */
$socIcon = [
    'li' => '<svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true" focusable="false"><path d="M20.45 20.45h-3.55v-5.57c0-1.33-.02-3.04-1.85-3.04-1.85 0-2.14 1.45-2.14 2.94v5.67H9.35V9h3.41v1.56h.05c.48-.9 1.64-1.85 3.37-1.85 3.6 0 4.27 2.37 4.27 5.45v6.29zM5.34 7.43a2.06 2.06 0 110-4.13 2.06 2.06 0 010 4.13zM7.12 20.45H3.56V9h3.56z"/></svg>',
    'tw' => '<svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true" focusable="false"><path d="M18.24 2.25h3.31l-7.23 8.26 8.5 11.24h-6.66l-5.21-6.82-5.97 6.82H1.66l7.73-8.84L1.25 2.25H8.08l4.71 6.23zm-1.16 17.52h1.83L7.08 4.13H5.12z"/></svg>',
    'ig' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true" focusable="false"><rect x="3" y="3" width="18" height="18" rx="5"/><circle cx="12" cy="12" r="4"/><circle cx="17.5" cy="6.5" r="1" fill="currentColor" stroke="none"/></svg>',
    'fb' => '<svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true" focusable="false"><path d="M13.5 21.95v-7.7h2.6l.4-3.02h-3v-1.93c0-.87.24-1.47 1.5-1.47h1.6V5.13c-.28-.04-1.23-.12-2.33-.12-2.3 0-3.88 1.4-3.88 3.98v2.24H7.8v3.02h2.6v7.7A10 10 0 1113.5 21.95z"/></svg>',
    'tt' => '<svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true" focusable="false"><path d="M16.6 3c.3 2.2 1.6 3.6 3.9 3.8v3.1c-1.4.1-2.6-.3-3.9-1.1v5.9c0 7.4-8.1 9.7-11.3 4.4-2.1-3.4-.8-9.4 5.9-9.6v3.3c-.5.1-1.1.2-1.6.4-1.5.5-2.4 1.5-2.1 3.2.6 3.3 6.6 4.2 6.1-2.2V3h3z"/></svg>',
    'yt' => '<svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true" focusable="false"><path d="M23 7.2a3 3 0 00-2.1-2.1C19 4.6 12 4.6 12 4.6s-7 0-8.9.5A3 3 0 001 7.2 31 31 0 00.5 12 31 31 0 001 16.8a3 3 0 002.1 2.1c1.9.5 8.9.5 8.9.5s7 0 8.9-.5a3 3 0 002.1-2.1 31 31 0 00.5-4.8 31 31 0 00-.5-4.8zM9.8 15.1V8.9l5.8 3.1z"/></svg>',
    'web' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="10"/><line x1="2" y1="12" x2="22" y2="12"/><path d="M12 2a15 15 0 010 20 15 15 0 010-20z"/></svg>',
    'pl' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true" focusable="false"><path d="M10 13a5 5 0 007.07 0l3-3a5 5 0 00-7.07-7.07l-1.5 1.5"/><path d="M14 11a5 5 0 00-7.07 0l-3 3a5 5 0 007.07 7.07l1.5-1.5"/></svg>',
    'biz' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true" focusable="false"><rect x="2" y="7" width="20" height="14" rx="2"/><path d="M16 7V5a2 2 0 00-2-2h-4a2 2 0 00-2 2v2"/><path d="M2 13h20"/></svg>',
    'email' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true" focusable="false"><rect x="2" y="4" width="20" height="16" rx="2"/><path d="M22 7l-10 6L2 7"/></svg>',
];
$socName = AV_TEAM_SOCIALS + ['email' => 'Email'];
$ext = '<span class="av-sr"> (opens in a new tab)</span>';

/** The social links row for one person ($cls: the row's class). $named: the network's name shows
    beside the icon (the profile's "Get in touch"); the accessible name still starts with the person's. */
$socials = function (array $m, string $cls, bool $named = false) use ($socIcon, $socName, $ext): string {
    $out = '';
    foreach ($m['socials'] as $k => $v) {
        if (!isset($socIcon[$k])) continue;
        $isMail = $k === 'email';
        /* The same rule as the portal's form (av_team_social_ok): https, on the network's own host.
           An older http:// link entered in the Studio is shown as https. */
        if (!$isMail) $v = (string) preg_replace('~^http://~i', 'https://', $v);
        if ($isMail ? !filter_var($v, FILTER_VALIDATE_EMAIL) : !av_team_social_ok($k, $v)) continue;
        $label = $isMail ? ('Email ' . $m['name']) : ($m['name'] . ' on ' . $socName[$k]);
        $out .= '<li><a href="' . e($isMail ? 'mailto:' . $v : $v) . '"' . ($isMail ? '' : ' target="_blank" rel="noopener"')
              . '>' . $socIcon[$k] . ($named && !$isMail ? '<span class="av-sr">' . e($m['name']) . ' on </span>' . e(ucfirst($socName[$k]))
                                                  : '<span class="av-sr">' . e($label) . '</span>') . ($isMail ? '' : $ext) . '</a></li>';
    }
    return $out === '' ? '' : '<ul class="' . $cls . '">' . $out . '</ul>';
};

/** The initials on a tint from the palette, with the photo (when there is one) laid over them:
    a photo that is missing or fails to load leaves the initials showing, with no script and
    no inline handler (the CSP allows neither). Decorative either way: the name is right beside it. */
$avatar = function (array $m, string $cls, int $size) : string {
    $tint = 'ppl-tint-' . av_person_tint($m['name']); $ini = e(av_person_initials($m['name']));
    $img = $m['photo'] !== '' ? '<img class="' . $tint . '" src="' . e($m['photo']) . '" alt="" data-ini="' . $ini . '" width="' . $size . '" height="' . $size . '" loading="lazy" decoding="async" />' : '';
    return '<span class="' . $cls . ' ' . $tint . ($img ? ' ppl-av--ph' : '') . '" aria-hidden="true">' . $ini . $img . '</span>';
};

/** The text a search matches against: name, role, office, body (directorate, institution…),
    group and place. people.js folds accents and allows a one-letter typo in longer words. */
$haystack = function (array $m): string {
    $p = av_team_placement($m); $G = AV_TEAM_STRUCTURE[$p['group']];
    return mb_strtolower(implode(' ', array_unique(array_filter([$m['name'], av_person_role_line($m), av_team_body_label($p['body']),
        av_team_office_label($p['body'], $p['office']), $G['label'], $G['short'], $m['location']]))));
};
/** The data attributes the filter reads: the person (counted once however often shown), their group, the search text. */
/* data-group lists every group a card belongs to: a Project Director is in their directorate
   and on the Board, so the Board chip finds them too (people.js reads it as a list). */
$groupsOf = function (array $m): string { $p = av_team_placement($m); return $p['group'] . ($p['group'] === 'directorates' && $p['office'] === 'project-director' ? ' board' : ''); };
$dataAttrs = fn(array $m) => 'data-id="' . (int) $m['id'] . '" data-group="' . e($groupsOf($m)) . '" data-q="' . e($haystack($m)) . '"';

/** Where a directorate or institution person works ("TECHOME"), unless their role already says so.
    Under a directorate heading the CSS hides it; in search results and "More from" it shows. */
$cardMeta = function (array $m, string $role): string {
    $p = av_team_placement($m);
    if (!in_array($p['group'], ['directorates', 'institutions'], true)) return '';
    $label = av_team_body_label($p['body']);
    $core = trim((string) preg_replace('~\s*\(.*\)$~', '', $label));
    return ($core === '' || mb_stripos($role, $core) !== false) ? '' : $label;
};

/** One directory card: avatar, name, role (and directorate). The name's link stretches over the
    whole card, so the card is one link; the arrow is a visual hint only. */
$card = function (array $m, string $hLevel = 'h4') use ($avatar, $dataAttrs, $cardMeta): string {
    $role = av_person_role_line($m); $meta = $cardMeta($m, $role);
    ob_start(); ?>
          <li class="ppl-card" <?= $dataAttrs($m) ?>>
            <?= $avatar($m, 'ppl-av', 128) ?>

            <div class="ppl-card-b">
              <<?= $hLevel ?> class="ppl-card-n"><a href="<?= e(av_person_url($m)) ?>"><?= e($m['name']) ?></a></<?= $hLevel ?>>
              <p class="ppl-card-r"><?= e($role) ?></p>
<?php if ($meta !== ''): ?>              <p class="ppl-card-d"><?= e($meta) ?></p>
<?php endif; ?>
            </div>
            <span class="ppl-go" aria-hidden="true">→</span>
          </li>
<?php return (string) ob_get_clean();
};

/** The closing call to action (directory and profile). */
$cta = function () use ($ext): void { ?>
    <section class="ppl-cta" aria-labelledby="ppl-cta-h">
      <div class="ppl-wrap ppl-cta-in">
        <div>
          <h2 id="ppl-cta-h">Want to be part of the vanguard?</h2>
          <p>Give a few hours a month as a volunteer, or join as a member and grow through the Academy. Either way, there is a place for you here.</p>
        </div>
        <div class="ppl-btns">
          <a class="ppl-btn ppl-btn--gold" href="<?= e(PPL_VOLUNTEER_URL) ?>" target="_blank" rel="noopener">Volunteer with us<span aria-hidden="true"> ↗</span><?= $ext ?></a>
          <a class="ppl-btn ppl-btn--onink" href="<?= e(PPL_MEMBER_URL) ?>">Become a member</a>
        </div>
      </div>
    </section>
<?php };

$pin = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true" focusable="false"><path d="M12 22s7-6.1 7-12a7 7 0 10-14 0c0 5.9 7 12 7 12z"/><circle cx="12" cy="10" r="2.5"/></svg>';
$star = '<svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true" focusable="false"><path d="M12 2.5l2.9 6.1 6.6.8-4.9 4.6 1.3 6.5L12 17.3l-5.9 3.2 1.3-6.5L2.5 9.4l6.6-.8z"/></svg>';
$abs = fn(string $u) => preg_match('~^https?://~i', $u) ? $u : ($S . '/' . ltrim($u, '/'));
$monthName = fn(int $m, int $y) => date('F', mktime(0, 0, 0, max(1, min(12, $m)), 1)) . ' ' . $y;

/* ============================================================ PROFILE */
if ($id) {
    $res = av_team_public_one($pdo, $id);
    /* Hidden, unconsented, system or missing: the same 404, so a profile URL
       cannot be used to learn that somebody is in the Studio. `return`, not
       exit, ends this script the same way and lets the suite render it. */
    if (($res['status'] ?? '') !== 'ok') { require_once AV_ROOT . '/lib/errors.php'; av_error_render(404); return; }
    $m = $res['member'];
    $canonical = $S . av_person_url($m);
    $place = av_team_placement($m);
    $grpDef = AV_TEAM_STRUCTURE[$place['group']];
    $where = $grpDef['label'] . (count($grpDef['bodies']) > 1 ? ' · ' . av_team_body_label($place['body']) : '');
    $role = av_person_role_line($m);
    $votm = av_votm($pdo)['votm'] ?? null;
    $isVotm = $votm && (int) $votm['id'] === (int) $m['id'];
    // Listable people from the same body (else the same group), not this person — up to four.
    $others = array_values(array_filter(array_map('av_team_member_dict', av_team_public_rows($pdo)), fn($p) => $p['id'] !== $m['id']));
    $related = array_values(array_filter($others, fn($p) => av_team_placement($p)['body'] === $place['body']));
    $relLabel = count($grpDef['bodies']) > 1 ? av_team_body_label($place['body']) : $grpDef['label'];
    if (!$related) { $related = array_values(array_filter($others, fn($p) => av_team_placement($p)['group'] === $place['group'])); $relLabel = $grpDef['label']; }
    $related = array_slice($related, 0, 4);
    // How to reach them: only what they chose to list (socials), checked the same way as the icons.
    $mail = (string) ($m['socials']['email'] ?? '');
    $mail = filter_var($mail, FILTER_VALIDATE_EMAIL) ? $mail : '';
    $links = $socials(['socials' => array_diff_key($m['socials'], ['email' => 1])] + $m, 'ppl-soc ppl-soc--named', true);
    $contact = ['mail' => $mail, 'links' => $links, 'any' => $mail !== '' || $links !== ''];
    // The same links as icons under the name, so they are seen without scrolling (email included).
    $heroSoc = $socials($m, 'ppl-soc ppl-soc--hero');
    $first = explode(' ', trim($m['name']))[0] ?: $m['name'];
    // What they have done, read live from the site's records (lib/PersonRecord.php, ADR 0023).
    $imp = PersonImpact::forMember($pdo, $m);
    $rec = $imp['rec'];
    $showWork = $imp['work'];
    /* Offered to search engines only with something to say, and never for anyone under 18 (ADR 0026). */
    [$indexable] = PersonImpact::indexable($m, $imp);
    $about = $m['bio'] !== '' ? $m['bio'] : ($rec['summary'] !== '' ? $rec['summary'] : $first . ' serves as ' . $role . ' in ' . $where . '.');
    $askable = !$rec['minor'] && ProfileAi::available();
    /* Their own pictures (lib/ProfileGallery.php, ADR 0029): never shown for anyone under 18. */
    $pictures = !$rec['minor'] ? ProfileGallery::forTeam($pdo, (int) $m['id']) : [];
    /* Testimonies (lib/Testimonials.php, ADR 0040): shown and taken only for adults. */
    $tmOpen = !$rec['minor'];
    $tms = $tmOpen ? Testimonials::forPerson((int) $m['id'], 12) : [];
    $tmSum = $tmOpen ? Testimonials::summary((int) $m['id']) : ['count' => 0, 'rated' => 0, 'avg' => 0];
    require_once AV_ROOT . '/partials/testimony-form.php';
    /* Projects by how they took part (WorkProjects::how): led, collaborated on, did alone. */
    $byHow = ['led' => [], 'collab' => [], 'solo' => []];
    foreach ($rec['involved'] ?? [] as $iv) $byHow[$iv['how'] ?? 'collab'][] = $iv;
    $howLabel = ['led' => 'Led', 'collab' => 'Collaborated on', 'solo' => 'Did alone'];

    render_head([
        'title' => $m['name'] . ' — ' . $role . ' · Afrovanguard',
        'desc'  => $m['bio'] !== '' ? mb_substr(preg_replace('/\s+/u', ' ', $m['bio']), 0, 160) : ($m['name'] . ' — ' . $role . ' at Afrovanguard.'),
        'canonical' => $canonical, 'og_kind' => 'profile',
        'robots' => $indexable ? null : 'noindex, follow',
        'image' => $m['photo'] !== '' ? $abs($m['photo']) : null, 'css' => ['/people/people.css', '/assets/site/testimonials.css'],
        'jsonld' => [schema_org(), PersonImpact::jsonld($m, $imp, $canonical, $S, $abs, preg_replace('/\s+/u', ' ', $about)), schema_breadcrumb([
            ['name' => 'Home', 'url' => $S . '/'], ['name' => 'About', 'url' => $S . '/about.html'],
            ['name' => 'Our people', 'url' => $S . '/people/'], ['name' => $m['name']],
        ])],
    ]);
    render_nav('people');
    ?>
  <main id="main" tabindex="-1" class="ppl ppl-profile">
    <header class="ppl-phero">
      <div class="avh-topo" data-avh-topo="light" data-seed="11" aria-hidden="true"></div>
      <div class="ppl-wrap">
        <nav class="ppl-crumbs" aria-label="Breadcrumb"><ol class="av-crumbs"><li><a href="/">Home</a><span aria-hidden="true">›</span></li><li><a href="/about.html">About</a><span aria-hidden="true">›</span></li><li><a href="/people/">Our people</a><span aria-hidden="true">›</span></li><li><span aria-current="page"><?= e($m['name']) ?></span></li></ol></nav>
        <?php /* Who they are, at a glance: the portrait, then name, role, where they sit, and the links they chose to share. */ ?>
        <div class="ppl-pid">
          <div class="ppl-pphoto<?= $m['photo'] === '' ? ' ppl-pphoto--ini' : '' ?>">
            <span class="ppl-pini ppl-tint-<?= av_person_tint($m['name']) ?>" aria-hidden="true"><?= e(av_person_initials($m['name'])) ?></span>
<?php if ($m['photo'] !== ''): ?>            <img class="ppl-tint-<?= av_person_tint($m['name']) ?>" src="<?= e($m['photo']) ?>" alt="Portrait of <?= e($m['name']) ?>" data-ini="<?= e(av_person_initials($m['name'])) ?>" width="600" height="750" />
<?php endif; ?>          </div>
          <div class="ppl-pbody">
            <p class="ppl-eyebrow"><a class="ppl-where" href="/people/organogram/#org-<?= e(Organogram::anchorFor($place)) ?>"><?= e($where) ?><span class="av-sr"> (see where this sits on the organogram)</span></a></p>
            <h1><?= e($m['name']) ?></h1>
            <p class="ppl-prole"><?= e($role) ?></p>
<?php if ($m['profession'] !== ''): ?>            <p class="ppl-pprof"><span class="av-sr">Profession: </span><?= e($m['profession']) ?></p>
<?php endif; ?><?php if ($m['location'] !== ''): ?>            <p class="ppl-pmeta"><?= $pin ?><?= e($m['location']) ?></p>
<?php endif; ?>
<?php if ($tmSum['count'] > 0): ?>            <p class="tm-summary"><?php if ($tmSum['rated'] > 0): $avr = (int) round($tmSum['avg']); ?><span class="tm-stars-show" role="img" aria-label="Rated <?= e((string) $tmSum['avg']) ?> out of 5"><?= str_repeat('★', $avr) ?><?php if ($avr < 5): ?><span class="tm-off"><?= str_repeat('★', 5 - $avr) ?></span><?php endif; ?></span><?php endif; ?><a href="#testimonies"><?= $tmSum['count'] === 1 ? '1 testimony' : (int) $tmSum['count'] . ' testimonies' ?></a></p>
<?php endif; ?><?php if ($isVotm): ?>            <p class="ppl-badge"><?= $star ?>Volunteer of the Month, <?= e($monthName((int) $votm['month'], (int) $votm['year'])) ?></p>
<?php endif; ?>
<?= $heroSoc !== '' ? '            ' . $heroSoc . "\n" : '' ?>
          </div>
<?php /* The record, read live (lib/PersonRecord.php), beside who they are. Counts only;
         hidden by the person, or for anyone under 18, only "Member since" stays. */ ?>
<?php if ($rec['since'] !== '' || $showWork): $ex = $rec['executed']; ?>
          <dl class="ppl-pstats" aria-label="<?= e($first) ?>’s record">
<?php if ($rec['since'] !== ''): ?>            <div><dt>Member since</dt><dd><time datetime="<?= e($rec['since']) ?>" title="<?= e(date('F Y', (int) strtotime($rec['since'] . ' 00:00:00 UTC'))) ?>"><?= e(date('Y', (int) strtotime($rec['since'] . ' 00:00:00 UTC'))) ?></time></dd></div>
<?php endif; if ($showWork): ?>
            <div><dt>Tasks completed</dt><dd class="av-num"><?= number_format($rec['tasks']) ?></dd></div>
            <div><dt>Meetings attended</dt><dd class="av-num"><?= number_format((int) ($rec['meetings'] ?? 0)) ?></dd>
              <p class="ppl-pstats-s"><span>joined before the start</span></p></div>
            <div><dt>Projects executed</dt><dd class="av-num"><?= (int) $ex['total'] ?></dd>
<?php if ($ex['total'] > 0): ?>              <p class="ppl-pstats-s"><?= implode(' · ', array_map(fn($x) => '<span>' . $x . '</span>', array_filter([$ex['led'] ? $ex['led'] . ' led' : '', $ex['collab'] ? $ex['collab'] . ' collaborative' : '', $ex['solo'] ? $ex['solo'] . ' solo' : '']))) ?></p>
<?php endif; ?>            </div>
<?php if (!empty($rec['commit'])): $cc = $rec['commit'][0]; ?>            <div><dt>Commitment certificates</dt><dd class="av-num"><?= count($rec['commit']) ?></dd>
              <p class="ppl-pstats-s"><span>latest <a href="/certificates/commitment.php?serial=<?= e(rawurlencode($cc['serial'])) ?>"><?= e(str_replace('-', ' ', $cc['quarter'])) ?>, CPI <?= (int) $cc['cpi'] ?></a></span></p></div>
<?php endif; ?>
<?php endif; ?>          </dl>
<?php endif; ?>
        </div>
      </div>
    </header>

    <?php /* The body: what they are about and what they have done (left); the record and how
             to reach them (right). One column on phones, in that order. */ ?>
    <?php /* Shown by people/profile-edit.js only to the member this profile belongs to (checked by the
             server: portal/people-listing.php answers with their own row's id). The page stays cacheable. */ ?>
    <div class="ppl-wrap ppl-own" data-ppl-own="<?= (int) $m['id'] ?>" hidden></div>
    <div class="ppl-wrap ppl-pmain">
      <div class="ppl-pcol">
<?php if ($m['tagline'] !== ''): ?>        <blockquote class="ppl-pquote"><p><?= e($m['tagline']) ?></p></blockquote>
<?php endif; ?>
        <section class="ppl-pblock" aria-labelledby="ppl-about-h">
          <h2 class="ppl-pblock-h" id="ppl-about-h">About <?= e($first) ?></h2>
<?php if ($m['bio'] !== ''): ?>          <div class="ppl-pbio"><?= nl2br(e($m['bio'])) ?></div>
<?php else: ?>          <div class="ppl-pbio ppl-pbio--auto"><p><?= e($about) ?></p></div>
<?php endif; ?>
        </section>
<?php if ($rec['timeline']): ?>
        <section class="ppl-pblock ppl-work" aria-labelledby="ppl-work-h">
          <h2 class="ppl-pblock-h ppl-work-h" id="ppl-work-h"><?= e($first) ?>’s journey</h2>
          <ol class="ppl-tl">
<?php foreach ($rec['timeline'] as $ev): ?>
            <li class="ppl-tl-i ppl-tl--<?= e($ev['kind']) ?>"><time datetime="<?= e(substr($ev['date'], 0, 10)) ?>"><?= e(date('M Y', (int) strtotime(substr($ev['date'], 0, 10) . ' 00:00:00 UTC'))) ?></time>
              <span><?= $ev['url'] !== '' ? '<a href="' . e($ev['url']) . '">' . e($ev['text']) . '</a>' : e($ev['text']) ?></span></li>
<?php endforeach; ?>
          </ol>
        </section>
<?php endif; ?>
<?php /* Work projects they were tagged into (lib/WorkProjects.php), by a lead or a confirmed photo. */ ?>
<?php if (!empty($rec['involved'])): ?>
        <section class="ppl-pblock ppl-inv" aria-labelledby="ppl-inv-h">
          <h2 class="ppl-pblock-h" id="ppl-inv-h"><?= e($first) ?>’s projects</h2>
<?php foreach ($byHow as $how => $list): if (!$list) continue; ?>
          <h3 class="ppl-inv-g"><?= e($howLabel[$how]) ?> <span class="ppl-inv-n">(<?= count($list) ?>)</span></h3>
          <ul class="ppl-inv-l">
<?php foreach ($list as $iv): ?>
            <li><strong><?= e($iv['title']) ?></strong><span class="ppl-inv-m"><?= e(implode(' · ', array_filter([$iv['parent'], $iv['year'], $iv['status'] === 'completed' ? 'Completed' : 'Under way']))) ?></span></li>
<?php endforeach; ?>
          </ul>
<?php endforeach; ?>
        </section>
<?php endif; ?>
<?php if ($pictures): ?>
        <section class="ppl-pblock ppl-gal" aria-labelledby="ppl-gal-h">
          <h2 class="ppl-pblock-h" id="ppl-gal-h">Pictures</h2>
          <ul class="ppl-gal-l">
<?php foreach ($pictures as $pic): ?>
            <li><figure><a href="<?= e($pic['url']) ?>" target="_blank" rel="noopener"><img src="<?= e($pic['url']) ?>" alt="<?= e($pic['caption'] !== '' ? $pic['caption'] : 'A picture ' . $first . ' added') ?>" loading="lazy" decoding="async" /><span class="av-sr"> (opens in a new tab)</span></a><?php if ($pic['caption'] !== ''): ?><figcaption><?= e($pic['caption']) ?></figcaption><?php endif; ?></figure></li>
<?php endforeach; ?>
          </ul>
        </section>
<?php endif; ?>
<?php if ($tmOpen): ?>
        <section class="ppl-pblock tm-pblock" id="testimonies" aria-labelledby="ppl-tm-h">
          <h2 class="ppl-pblock-h" id="ppl-tm-h">What people say about <?= e($first) ?></h2>
<?php if ($tms): ?>          <ul class="tm-wall">
<?= av_testimony_cards($tms) ?>          </ul>
<?php else: ?>          <p class="tm-empty">Nobody has written about <?= e($first) ?> yet. If you have worked with <?= e($first) ?>, your words help others know them.</p>
<?php endif; ?>
          <details class="tm-write" data-tm-write>
            <summary class="tm-btn tm-btn--ghost">Write a testimony about <?= e($first) ?></summary>
            <?= av_testimony_form('person', (int) $m['id'], $first, 'tmp') ?>
            <noscript><p class="tm-empty">Sending a testimony needs JavaScript.</p></noscript>
          </details>
        </section>
<?php endif; ?>
      </div>

      <aside class="ppl-paside" aria-label="<?= e($first) ?> at a glance">
        <?php /* How to reach them: what they chose to list, else through Afrovanguard. */ ?>
        <section class="ppl-pcard ppl-next" aria-labelledby="ppl-next-h">
<?php if ($contact['mail'] !== ''): ?>
          <h2 class="ppl-pcard-h" id="ppl-next-h">Get in touch</h2>
          <p class="ppl-next-p">Write to <?= e($first) ?> directly.</p>
          <a class="ppl-btn ppl-btn--block" href="mailto:<?= e($contact['mail']) ?>">Email <?= e($first) ?></a>
<?php else: ?>
          <h2 class="ppl-pcard-h" id="ppl-next-h"><?= $contact['links'] !== '' ? 'Get in touch' : 'Want to reach ' . e($first) . '?' ?></h2>
          <p class="ppl-next-p"><?= $contact['links'] !== '' ? 'Find ' . e($first) . ' through the links above, or write to Afrovanguard and our team will pass it on.' : 'Write to Afrovanguard and our team will get back to you.' ?></p>
          <a class="ppl-btn ppl-btn--block" href="/contact.html">Contact Afrovanguard</a>
<?php endif; ?>
        </section>
<?php if ($showWork && count($imp['statements']) > 2): ?>
        <section class="ppl-pcard" aria-labelledby="ppl-imp-h">
          <h2 class="ppl-pcard-h" id="ppl-imp-h">Impact record</h2>
          <p class="ppl-next-p"><?= e($first) ?>’s work with Afrovanguard on one page, with a link to check each item. Print it or save it as a PDF.</p>
          <a class="ppl-btn ppl-btn--block ppl-btn--ghost" href="<?= e(rtrim(av_person_url($m), '/')) ?>/impact/">See <?= e($first) ?>’s impact record</a>
        </section>
<?php endif; ?>
<?php if ($askable): ?>
        <?php /* Answers come only from this profile (lib/ProfileAi.php::answer, people/ask.php). Not for anyone under 18. */ ?>
        <section class="ppl-pcard ppl-ask" aria-labelledby="ppl-ask-h" data-ppl-ask="<?= (int) $m['id'] ?>" hidden>
          <h2 class="ppl-pcard-h" id="ppl-ask-h">Ask about <?= e($first) ?></h2>
          <form>
            <label class="av-sr" for="ppl-ask-q">Your question about <?= e($first) ?></label>
            <textarea id="ppl-ask-q" name="q" rows="2" maxlength="300" required placeholder="What does <?= e($first) ?> do at Afrovanguard?"></textarea>
            <button class="ppl-btn ppl-btn--block" type="submit">Ask about <?= e($first) ?></button>
          </form>
          <p class="ppl-ask-a" aria-live="polite" hidden></p>
          <p class="ppl-ask-n">AI answers from this profile only, and can be wrong. Questions are not kept.</p>
        </section>
<?php endif; ?>
        <a class="ppl-back" href="/people/" data-ppl-back><span aria-hidden="true">←</span> All our people</a>
      </aside>
    </div>

<?php if ($related): ?>
    <section class="ppl-sec ppl-related" aria-labelledby="ppl-rel-h">
      <div class="ppl-wrap">
        <div class="ppl-sec-h">
          <h2 id="ppl-rel-h">More from <?= e($relLabel) ?></h2>
          <a class="ppl-more" href="/people/#ppl-g-<?= e($place['group']) ?>">See everyone <span aria-hidden="true">→</span></a>
        </div>
        <ul class="ppl-grid">
<?php foreach ($related as $p) echo $card($p, 'h3'); ?>
        </ul>
      </div>
    </section>
<?php endif; ?>
<?php $cta(); ?>
  </main>
  <script src="<?= e(av_asset('/people/people.js')) ?>" defer></script>
  <script src="<?= e(av_asset('/people/profile-edit.js')) ?>" defer></script>
<?php if ($tmOpen): ?>  <script src="<?= e(av_asset('/assets/site/avshield.js')) ?>" defer></script>
  <script src="<?= e(av_asset('/assets/site/testimonials.js')) ?>" defer></script>
<?php endif; ?>
<?php
    render_footer();
    return;
}


/* ============================================================ DIRECTORY */
// Auto-enrol @afrovanguard.org.ng members. They are created HIDDEN and stay
// off this page until they opt in (av_team_opt_in; av_team_listable).
av_team_sync_org_members($pdo);
$people = array_map('av_team_member_dict', av_team_public_rows($pdo));   // constitutional order

/* The spotlight: the President and Chief Servant, the Governing Council
   Chairperson and the COO, when the page has them. A directory with none of
   them (every live row today) falls back to anybody the Studio featured, and
   with nobody featured the section is left out. A spotlit person appears only
   there: their section below leaves them out, and the filter chips still find
   them (their card carries their group). */
$spot = [];
foreach ([['executive', 'president'], ['council', 'chair'], ['executive', 'coo'], ['executive', 'cfo']] as [$b, $o]) {
    foreach ($people as $m) { $p = av_team_placement($m); if ($p['body'] === $b && $p['office'] === $o) { $spot[] = $m; break; } }
}
// The Registered Trustees join them under the same "Trustees" heading.
foreach ($people as $m) { $p = av_team_placement($m); if ($p['body'] === 'trustees') $spot[] = $m; }
if (!$spot) $spot = array_slice(array_values(array_filter($people, fn($m) => $m['featured'])), 0, 3);
$spotIds = array_flip(array_map(fn($m) => (int) $m['id'], $spot));

/* Everybody counted once, per group: a chip for each group that has anybody. */
$chipCount = [];
foreach (array_keys(AV_TEAM_STRUCTURE) as $g) $chipCount[$g] = 0;
foreach ($people as $m) $chipCount[av_team_placement($m)['group']]++;
foreach ($people as $m) { $p = av_team_placement($m); if ($p['group'] === 'directorates' && $p['office'] === 'project-director') $chipCount['board']++; }
$chipCount = array_filter($chipCount);

/* Sorted into the constitutional structure: group → body → people (spotlit people excluded). */
$tree = []; $boardExtra = [];
foreach ($people as $m) { if (isset($spotIds[(int) $m['id']])) continue; $p = av_team_placement($m); $tree[$p['group']][$p['body']][] = $m; }
/* Every Project Director also sits on the Board of Directors: listed there as well as in
   their directorate, and counted in the Board chip (Everyone still counts them once). */
foreach ($people as $m) {
    if (isset($spotIds[(int) $m['id']])) continue;
    $p = av_team_placement($m);
    if ($p['group'] === 'directorates' && $p['office'] === 'project-director') { $tree['board']['board'][] = $m; $boardExtra[(int) $m['id']] = true; }
}
$tree = array_filter(array_map(fn($g) => $tree[$g] ?? [], array_combine(array_keys(AV_TEAM_STRUCTURE), array_keys(AV_TEAM_STRUCTURE))));
foreach ($tree as $g => $bodies) {   // bodies in map order
    $ordered = [];
    foreach (array_keys(AV_TEAM_STRUCTURE[$g]['bodies']) as $b) if (!empty($bodies[$b])) $ordered[$b] = $bodies[$b];
    $tree[$g] = $ordered;
}

$votm = av_votm($pdo)['votm'] ?? null;
$total = count($people);

/* The chips: one row that is both the structure at a glance and the filter. The groups in
   constitutional order, only those with listable people, each with how many (everyone
   once, leaders included). Without script each chip is a link to its section (a group
   whose only people are in Leadership links there), so the row is a <nav> of anchor
   links; people.js turns it into a group of toggle buttons that filter (aria-pressed),
   so each mode says what it does — never a "link" that filters or a "button" that jumps. */
$chips = ['all' => ['label' => 'Everyone', 'n' => $total, 'href' => $spot ? '#ppl-leadership' : '#ppl-g-' . array_key_first($tree)]];
foreach ($chipCount as $g => $n) {
    $chips[$g] = ['label' => AV_TEAM_STRUCTURE[$g]['short'], 'n' => $n, 'href' => isset($tree[$g]) ? '#ppl-g-' . $g : '#ppl-leadership'];
}

render_head([
    'title' => 'Our People — The Vanguard Behind the Movement · Afrovanguard',
    'desc'  => 'Meet the people who govern, lead and serve Afrovanguard, which aims to raise one million incorruptible leaders for Africa by 2040.',
    'canonical' => $S . '/people/', 'css' => ['/people/people.css'],
    'jsonld' => [schema_org(), schema_website(), [
        '@type' => 'CollectionPage', '@id' => $S . '/people/#webpage', 'url' => $S . '/people/',
        'name' => 'Our People', 'inLanguage' => 'en-NG', 'isPartOf' => ['@id' => $S . '/#website'],
        'about' => ['@id' => $S . '/#organization'],
    ], schema_breadcrumb([
        ['name' => 'Home', 'url' => $S . '/'], ['name' => 'About', 'url' => $S . '/about.html'], ['name' => 'Our people'],
    ])],
]);
render_nav('people');
?>
  <main id="main" tabindex="-1" class="ppl ppl-dir">
    <header class="ppl-hero">
      <div class="avh-topo" data-avh-topo="light" data-seed="11" aria-hidden="true"></div>
      <div class="ppl-wrap">
        <nav class="ppl-crumbs" aria-label="Breadcrumb"><ol class="av-crumbs"><li><a href="/">Home</a><span aria-hidden="true">›</span></li><li><a href="/about.html">About</a><span aria-hidden="true">›</span></li><li><span aria-current="page">Our people</span></li></ol></nav>
        <div class="ppl-hero-grid">
          <h1>The Vanguard behind the movement</h1>
          <div class="ppl-hero-side">
            <p>Every leader, coordinator and volunteer who gives their time and talent to raise a generation of incorruptible African leaders.</p>
            <div class="ppl-btns">
              <a class="ppl-btn" href="<?= e(PPL_VOLUNTEER_URL) ?>" target="_blank" rel="noopener">Join the team<span aria-hidden="true"> ↗</span><?= $ext ?></a>
              <a class="ppl-btn ppl-btn--line" href="/people/organogram/">See the organogram</a>
            </div>
          </div>
        </div>
<?php if ($people): ?>
        <?php /* The faces: a few of the team, then the count. Decorative (the names follow below). */ ?>
        <div class="ppl-faces">
          <span class="ppl-faces-row" aria-hidden="true">
<?php foreach (array_slice($people, 0, 6) as $fm) echo '            ', $avatar(['id' => $fm['id'], 'name' => $fm['name'], 'photo' => $fm['photo']], 'ppl-av ppl-av--face', 96), "\n"; ?>
<?php if ($total > 6): ?>            <span class="ppl-av ppl-av--face ppl-av--more">+<?= $total - 6 ?></span>
<?php endif; ?>          </span>
          <p class="ppl-faces-t"><strong><?= $total ?> people</strong> serving Afrovanguard, from the Board to our community centres.</p>
        </div>
<?php endif; ?>
      </div>
    </header>

<?php if ($votm): $vm = ['id' => $votm['id'], 'name' => $votm['name'], 'photo' => $votm['photo']]; ?>
    <aside class="ppl-votm" aria-labelledby="ppl-votm-h">
      <div class="ppl-wrap ppl-votm-in">
        <?= $avatar($vm, 'ppl-av ppl-av--sm', 96) ?>

        <div class="ppl-votm-b">
          <p class="ppl-votm-k" id="ppl-votm-h"><?= $star ?>Volunteer of the Month<span class="ppl-votm-m"><span aria-hidden="true"> · </span><span class="av-sr">, </span><?= e($monthName((int) $votm['month'], (int) $votm['year'])) ?></span></p>
          <p class="ppl-votm-n"><a href="<?= e(av_person_url($votm)) ?>"><?= e($votm['name']) ?></a><span class="ppl-votm-r"><?= e(av_person_role_line($votm)) ?></span></p>
        </div>
<?php if ($votm['quote'] !== ''): ?>        <blockquote class="ppl-votm-q"><p><?= e($votm['quote']) ?></p></blockquote>
<?php endif; ?>      </div>
    </aside>
<?php endif; ?>

<?php if (!$people): ?>
    <section class="ppl-sec">
      <div class="ppl-wrap"><p class="ppl-none">Our directory is being prepared. Check back soon.</p></div>
    </section>
<?php else: ?>
    <div class="ppl-tools-band">
      <div class="ppl-wrap ppl-tools-row">
        <div class="ppl-tools" id="ppl-tools">
          <div class="ppl-search" data-ppl-search hidden>
            <label class="av-sr" for="ppl-q">Search people</label>
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true" focusable="false"><circle cx="11" cy="11" r="7"/><path d="M20 20l-3.5-3.5"/></svg>
            <input type="search" id="ppl-q" placeholder="Search name, role, directorate or place" autocomplete="off" spellcheck="false" />
          </div>
          <nav class="ppl-chips" aria-label="Browse our people by group" data-ppl-chips>
<?php foreach ($chips as $g => $c): ?>            <a class="ppl-chip" href="<?= e($c['href']) ?>" data-group="<?= e($g) ?>"><?= e($c['label']) ?> <span class="ppl-chip-n"><?= (int) $c['n'] ?><span class="av-sr"> <?= $c['n'] === 1 ? 'person' : 'people' ?></span></span></a>
<?php endforeach; ?>          </nav>
        </div>
        <div class="ppl-status">
          <p class="ppl-count" id="ppl-count"></p>
          <button type="button" class="ppl-clear" data-ppl-clear hidden>Clear<span class="av-sr"> search and filters</span></button>
        </div>
      </div>
    </div>

<?php if ($spot): ?>
    <section class="ppl-sec ppl-leaders" id="ppl-leadership" aria-labelledby="ppl-lead-h" data-ppl-section>
      <div class="ppl-wrap"><div class="ppl-sec-in">
        <div class="ppl-sec-head">
          <h2 id="ppl-lead-h">Trustees</h2>
        </div>
        <ul class="ppl-lead-grid">
<?php foreach ($spot as $m): $role = av_person_role_line($m); ?>
          <li class="ppl-lead" <?= $dataAttrs($m) ?>>
            <?= $avatar($m, 'ppl-av ppl-av--xl', 240) ?>

            <div class="ppl-lead-b">
              <h3 class="ppl-lead-n"><a href="<?= e(av_person_url($m)) ?>"><?= e($m['name']) ?></a></h3>
              <p class="ppl-lead-r"><?= e($role) ?></p>
<?php if ($m['tagline'] !== ''): ?>              <p class="ppl-lead-t"><?= e($m['tagline']) ?></p>
<?php endif; ?>
              <div class="ppl-lead-f">
                <?= $socials($m, 'ppl-soc') ?>

                <span class="ppl-lead-go" aria-hidden="true">View profile →</span>
              </div>
            </div>
          </li>
<?php endforeach; ?>
        </ul>
      </div></div>
    </section>
<?php endif; ?>

<?php foreach ($tree as $g => $bodies): $G = AV_TEAM_STRUCTURE[$g]; $multi = count($G['bodies']) > 1; ?>
    <section class="ppl-sec ppl-group" id="ppl-g-<?= e($g) ?>" aria-labelledby="ppl-g-<?= e($g) ?>-h" data-ppl-section>
      <div class="ppl-wrap"><div class="ppl-sec-in">
        <div class="ppl-sec-head">
          <h2 id="ppl-g-<?= e($g) ?>-h"><?= e($G['label']) ?></h2>
          <p class="ppl-sec-d"><?= e($G['desc']) ?></p>
        </div>
        <div class="ppl-sec-c">
<?php if (!$multi): ?>
        <ul class="ppl-grid">
<?php foreach (reset($bodies) as $m) echo $card($m, 'h3'); ?>
        </ul>
<?php else: foreach ($bodies as $b => $list): $B = $G['bodies'][$b]; ?>
        <?php /* A div, not a section: a sub-group is not a landmark of its own (and
                 "Registered Trustees" inside "Registered Trustees" would name two alike).
                 ppl-body--nN: it takes N of the section's columns, so small sub-groups sit
                 side by side instead of each starting a new row. */ ?>
        <div class="ppl-body ppl-body--n<?= min(4, count($list)) ?>" id="ppl-b-<?= e($b) ?>" data-ppl-section>
          <div class="ppl-body-h">
            <h3 id="ppl-b-<?= e($b) ?>-h"><?= e($B['label']) ?></h3>
<?php if (!empty($B['desc'])): ?>            <p class="ppl-body-d"><?= e($B['desc']) ?></p>
<?php endif; ?>
          </div>
          <ul class="ppl-grid">
<?php foreach ($list as $m) echo $card($m); ?>
          </ul>
        </div>
<?php endforeach; endif; ?>
        </div>
      </div></div>
    </section>
<?php endforeach; ?>

    <div class="ppl-wrap">
      <div class="ppl-empty" id="ppl-empty" hidden>
        <p>No one matches that search.</p>
        <button type="button" class="ppl-btn ppl-btn--line" data-ppl-reset>Clear search and filters</button>
      </div>
    </div>
<?php endif; ?>

<?php $cta(); ?>
  </main>
  <script src="<?= e(av_asset('/people/people.js')) ?>" defer></script>
<?php render_footer();
