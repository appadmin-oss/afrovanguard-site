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

/** One card: avatar, name, role (and where they serve, or what they are patron of: av_people_card_lines).
    The name's link stretches over the whole card, so the card is one link; the arrow is a visual hint only.
    data-id: the person, so a test (or a script) can count each once. */
$card = function (array $m, string $hLevel = 'h4') use ($avatar): string {
    [$role, $meta] = av_people_card_lines($m);
    ob_start(); ?>
          <li class="ppl-card" data-id="<?= (int) $m['id'] ?>">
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
          <?php /* The form opens in a modal (assets/site/testimonials.js shows the button once it can open it; sending needs script anyway). */ ?>
          <div class="tm-write">
            <button type="button" class="tm-btn" data-tm-open="tm-dlg" aria-haspopup="dialog" hidden>Write a testimony about <?= e($first) ?></button>
            <dialog class="tm-dlg" id="tm-dlg" aria-labelledby="tm-dlg-h">
              <div class="tm-dlg-head">
                <h2 class="tm-dlg-h" id="tm-dlg-h">Write a testimony about <?= e($first) ?></h2>
                <button type="button" class="tm-dlg-x" data-tm-close aria-label="Close"><span aria-hidden="true">×</span></button>
              </div>
              <?= av_testimony_form('person', (int) $m['id'], $first, 'tmp') ?>
            </dialog>
            <noscript><p class="tm-empty">Sending a testimony needs JavaScript.</p></noscript>
          </div>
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
$total = count($people);
$votm = av_votm($pdo)['votm'] ?? null;

/* ── Who heads the page (lib/people.php). Each person is shown once above the directory. ──
   Trustees: the President and Chief Servant, the Governing Council Chairperson, the COO and
   the CFO, then the Registered Trustees: one section, one card style. The Honorary
   Institutional Custodians sit beside them (not Trustees: a sub-group of their own).
   Patrons: every patron in one place (the Honorary body, and each directorate's or
   institution's Patron, saying what they are patron of), then advisers. Then the Governing
   Council, the Board (with every Project Director, who sits on it) and the Executive, each
   without anybody already shown. */
$topIds = av_people_top_trustee_ids($people);
$trustees = av_people_trustees($people);
$patrons = av_people_patrons($people);
$shown = array_flip(array_merge(array_map(fn($m) => (int) $m['id'], $trustees), array_map(fn($m) => (int) $m['id'], $patrons)));
$custodians = array_values(array_filter($people, fn($m) => !isset($shown[(int) $m['id']]) && av_team_placement($m)['body'] === 'custodians'));
$facetsOf = [];
foreach ($people as $m) $facetsOf[(int) $m['id']] = av_people_facets($m, $topIds);
$inFacet = fn(string $f) => array_values(array_filter($people, fn($m) => !isset($shown[(int) $m['id']]) && in_array($f, $facetsOf[(int) $m['id']], true)));
$leaders = [];
foreach (['council', 'board', 'executive'] as $g) if ($list = $inFacet($g)) $leaders[$g] = $list;
/* Partners: past members who now work with us from outside. Each with the published project
   records that name them as a partner (lib/PublicProjects.php partneredBy): only work on the record. */
$partners = [];
/* Everyone under Partners, even if already shown above: "also a partner" adds to where they sit. */
foreach (array_filter($people, fn($m) => in_array('partners', $facetsOf[(int) $m['id']], true)) as $m) {
    $done = [];
    try { $done = PublicProjects::partneredBy($pdo, (string) $m['name']); } catch (Throwable $t) { error_log('[people] partners: ' . $t->getMessage()); }
    $partners[] = ['m' => $m, 'projects' => $done];
}
/* Who has partnered on most first; then the order the Studio gave. */
usort($partners, fn($a, $b) => count($b['projects']) <=> count($a['projects']));
$hasAdvisers = (bool) array_filter($patrons, fn($m) => av_team_placement($m)['office'] === 'adviser');
$patronsTitle = $hasAdvisers ? 'Patrons and advisers' : 'Patrons';

/* ── Teams: one card per directorate, institution and volunteer class, with how many serve
   there (patrons are under Patrons), who leads it, a few faces, and a link to its people. */
$teams = [];
foreach (['directorates', 'institutions', 'volunteers'] as $g) {
    foreach (AV_TEAM_STRUCTURE[$g]['bodies'] as $b => $def) {
        $list = array_values(array_filter($people, fn($m) => in_array($b, $facetsOf[(int) $m['id']], true)));
        if (!$list) continue;
        $lead = null;
        foreach (['project-director', 'head', 'coordinator'] as $o) {
            foreach ($list as $m) if (av_team_placement($m)['office'] === $o) { $lead = $m; break 2; }
        }
        $faces = array_values(array_filter($list, fn($m) => $m['photo'] !== '' && (!$lead || $m['id'] !== $lead['id'])));
        $faces = array_slice(array_merge($faces, array_values(array_filter($list, fn($m) => $m['photo'] === '' && (!$lead || $m['id'] !== $lead['id'])))), 0, 4);
        if ($lead) $list = array_merge([$lead], array_values(array_filter($list, fn($m) => $m['id'] !== $lead['id'])));
        $teams[$g][$b] = ['def' => $def, 'n' => count($list), 'lead' => $lead, 'faces' => $faces, 'list' => $list];
    }
}

/* ── The directory: everybody, A to Z, a page at a time (lib/people.php av_people_directory).
   Every state is a plain link (?q=, ?g=, ?letter=, ?page=), so it works without script and a
   search engine can walk every page; people/people.js then answers clicks and typing at once
   from people/feed.php and keeps the address in step. */
$dq = av_people_query($_GET);
$D = av_people_directory($people, $dq);
$defs = av_people_facet_defs();
$filtered = $D['query']['q'] !== '' || $D['query']['g'] !== '' || $D['query']['letter'] !== '';
$dirUrl = function (array $over = []) use ($D): string {
    $s = array_merge(['q' => $D['query']['q'], 'g' => $D['query']['g'], 'letter' => $D['query']['letter'], 'page' => 1], $over);
    $p = [];
    foreach (['q', 'g', 'letter'] as $k) if ((string) $s[$k] !== '') $p[$k] = (string) $s[$k];
    if ((int) $s['page'] > 1) $p['page'] = (int) $s['page'];
    return '/people/' . ($p ? '?' . http_build_query($p, '', '&', PHP_QUERY_RFC3986) : '') . '#ppl-directory';
};
$fmt = fn(int $n) => number_format($n);
$statusLine = function () use ($D, $fmt): string {
    if ($D['total'] === 0) return 'No people match';
    $from = ($D['page'] - 1) * $D['per'] + 1; $to = $from + count($D['items']) - 1;
    return $D['pages'] > 1 ? 'Showing ' . $fmt($from) . '–' . $fmt($to) . ' of ' . $fmt($D['total']) . ($D['total'] === 1 ? ' person' : ' people')
                           : 'Showing ' . ($D['total'] === 1 ? '1 person' : 'all ' . $fmt($D['total']) . ' people');
};
/* The page numbers: the first, the last, and two either side of this one; gaps as an ellipsis. */
$pageList = function () use ($D): array {
    $out = []; $last = 0;
    for ($i = 1; $i <= $D['pages']; $i++) {
        if ($i === 1 || $i === $D['pages'] || abs($i - $D['page']) <= 1 || ($D['page'] <= 3 && $i <= 4) || ($D['page'] >= $D['pages'] - 2 && $i >= $D['pages'] - 3)) {
            if ($last && $i > $last + 1) $out[] = 0;
            $out[] = $i; $last = $i;
        }
    }
    return $out;
};
$activeParent = $D['query']['g'] !== '' ? ($defs[$D['query']['g']][1] ?: $D['query']['g']) : '';
$children = $activeParent !== '' ? array_keys(array_filter($defs, fn($d) => $d[1] === $activeParent)) : [];

/* Search engines: the plain directory and its pages are indexable, each page canonical to itself
   (Google indexes every page of a series; pointing page 2 at page 1 would hide its people). A
   search, a filter or a letter is one view among thousands of combinations: noindex, follow, and
   its links are marked nofollow, so crawling stays on the pages that matter. */
$canonical = $S . '/people/' . (!$filtered && $D['page'] > 1 ? '?page=' . $D['page'] : '');
$items = [];
foreach ($D['items'] as $i => $m) $items[] = ['@type' => 'ListItem', 'position' => ($D['page'] - 1) * $D['per'] + $i + 1, 'url' => $S . av_person_url($m), 'name' => $m['name']];

/* The trustee's title over their name. */
$trusteeTitle = function (array $m) use ($topIds): string {
    if (!in_array((int) $m['id'], $topIds, true)) return 'Registered Trustee';
    $p = av_team_placement($m);
    return $p['body'] === 'council' ? 'Chairperson, Governing Council' : av_team_office_label($p['body'], $p['office']);
};
/* A large card for a Trustee. */
$leadCard = function (array $m) use ($avatar, $socials, $trusteeTitle): string {
    $role = av_person_role_line($m); $title = $trusteeTitle($m);
    ob_start(); ?>
          <li class="ppl-lead" data-id="<?= (int) $m['id'] ?>">
            <?= $avatar($m, 'ppl-av ppl-av--xl', 240) ?>

            <div class="ppl-lead-b">
              <p class="ppl-lead-k"><?= e($title) ?></p>
              <h3 class="ppl-lead-n"><a href="<?= e(av_person_url($m)) ?>"><?= e($m['name']) ?></a></h3>
<?php if (mb_strtolower($role) !== mb_strtolower($title) && !str_contains(mb_strtolower($title), mb_strtolower(trim((string) preg_replace('~\s*\(.*\)$~', '', $role))))): ?>              <p class="ppl-lead-r"><?= e($role) ?></p>
<?php endif; ?><?php if ($m['tagline'] !== ''): ?>              <p class="ppl-lead-t"><?= e($m['tagline']) ?></p>
<?php endif; ?>
              <div class="ppl-lead-f">
                <?= $socials($m, 'ppl-soc') ?>

                <span class="ppl-lead-go" aria-hidden="true">View profile →</span>
              </div>
            </div>
          </li>
<?php return (string) ob_get_clean();
};
/* A patron: the office over the name, what they are patron of under it. */
$patronCard = function (array $m) use ($avatar): string {
    $p = av_team_placement($m);
    $office = av_team_office_label($p['body'], $p['office']) ?: ($p['body'] === 'honorary' ? av_person_role_line($m) : 'Patron');
    $of = $p['body'] === 'honorary' ? (av_person_role_line($m) !== $office ? av_person_role_line($m) : '') : av_team_body_label($p['body']);
    ob_start(); ?>
          <li class="ppl-pat<?= $p['office'] === 'grand-patron' ? ' ppl-pat--grand' : '' ?>" data-id="<?= (int) $m['id'] ?>">
            <?= $avatar($m, 'ppl-av ppl-av--lg', 160) ?>

            <div class="ppl-pat-b">
              <p class="ppl-pat-k"><?= e($office) ?></p>
              <h3 class="ppl-pat-n"><a href="<?= e(av_person_url($m)) ?>"><?= e($m['name']) ?></a></h3>
<?php if ($of !== ''): ?>              <p class="ppl-pat-of"><?= $p['body'] === 'honorary' ? '' : '<span class="ppl-pat-ofk">Patron of </span>' ?><?= e($of) ?></p>
<?php endif; ?>
            </div>
          </li>
<?php return (string) ob_get_clean();
};
/* A partner (a past member): who they were with us, and the projects they partnered on, each a link
   to its public record. Not one stretched link, because the projects are links of their own. */
$partnerCard = function (array $row) use ($avatar): string {
    $m = $row['m']; $done = $row['projects'];
    $was = trim((string) $m['tagline']) !== '' ? (string) $m['tagline'] : (trim((string) $m['role']) !== '' && mb_strtolower(trim((string) $m['role'])) !== 'partner' ? (string) $m['role'] : '');
    $inits = PublicProjects::initiatives();
    ob_start(); ?>
          <li class="ppl-ptn" data-id="<?= (int) $m['id'] ?>">
            <div class="ppl-ptn-top">
              <?= $avatar($m, 'ppl-av ppl-av--md', 112) ?>
              <div>
                <p class="ppl-ptn-k">Partner<?php if (av_team_placement($m)['group'] === 'partners'): ?><span aria-hidden="true"> · </span><span class="av-sr">, </span>past member<?php endif; ?></p>
                <h3 class="ppl-ptn-n"><a href="<?= e(av_person_url($m)) ?>"><?= e($m['name']) ?></a></h3>
<?php if ($was !== ''): ?>                <p class="ppl-ptn-was"><?= e($was) ?></p>
<?php endif; ?>              </div>
            </div>
<?php if ($done): ?>
            <div class="ppl-ptn-work">
              <p class="ppl-ptn-wk"><?= count($done) === 1 ? 'Partnered on 1 project' : 'Partnered on ' . count($done) . ' projects' ?></p>
              <ul>
<?php foreach (array_slice($done, 0, 3) as $d): ?>                <li><a href="<?= e($d['url']) ?>"><?= e($d['title']) ?></a><?php if (isset($inits[$d['initiative']]) && $d['initiative'] !== 'org'): ?> <span class="ppl-ptn-init"><?= e($inits[$d['initiative']]['abbr']) ?></span><?php endif; ?></li>
<?php endforeach; ?>              </ul>
<?php if (count($done) > 3): ?>              <p class="ppl-ptn-more"><a href="<?= e(av_person_url($m)) ?>">and <?= count($done) - 3 ?> more on <?= e(explode(' ', trim($m['name']))[0]) ?>'s profile</a></p>
<?php endif; ?>            </div>
<?php endif; ?>
          </li>
<?php return (string) ob_get_clean();
};
/* A long list above the directory shows its first few and links to the rest there. */
defined('PPL_LEAD_CAP') || define('PPL_LEAD_CAP', 16);
$more = function (array $list, string $g, string $what) use ($dirUrl, $fmt): string {
    if (count($list) <= PPL_LEAD_CAP) return '';
    return '<p class="ppl-seeall"><a href="' . e($dirUrl(['q' => '', 'letter' => '', 'g' => $g])) . '" rel="nofollow">See all ' . $fmt(count($list)) . ' ' . e($what) . ' <span aria-hidden="true">→</span></a></p>';
};

render_head([
    'title' => 'Our People — The Vanguard Behind the Movement' . (!$filtered && $D['page'] > 1 ? ' (page ' . $D['page'] . ')' : '') . ' · Afrovanguard',
    'desc'  => 'Meet the people who govern, lead and serve Afrovanguard, which aims to raise one million incorruptible leaders for Africa by 2040.',
    'canonical' => $canonical, 'css' => ['/people/people.css'],
    'robots' => $filtered ? 'noindex, follow' : null,
    'jsonld' => [schema_org(), schema_website(), [
        '@type' => 'CollectionPage', '@id' => $S . '/people/#webpage', 'url' => $canonical,
        'name' => 'Our People', 'inLanguage' => 'en-NG', 'isPartOf' => ['@id' => $S . '/#website'],
        'about' => ['@id' => $S . '/#organization'],
    ] + ($items && !$filtered ? ['mainEntity' => ['@type' => 'ItemList', 'numberOfItems' => $D['total'], 'itemListOrder' => 'https://schema.org/ItemListOrderAscending', 'itemListElement' => $items]] : []),
    schema_breadcrumb([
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
        <div class="ppl-hero-foot">
          <?php /* The faces: a few of the team, then the count. Decorative (the names follow below). */ ?>
          <div class="ppl-faces">
            <span class="ppl-faces-row" aria-hidden="true">
<?php foreach (array_slice($people, 0, 6) as $fm) echo '              ', $avatar(['id' => $fm['id'], 'name' => $fm['name'], 'photo' => $fm['photo']], 'ppl-av ppl-av--face', 96), "\n"; ?>
<?php if ($total > 6): ?>              <span class="ppl-av ppl-av--face ppl-av--more"><?= $total - 6 > 999 ? '+' . rtrim(rtrim(number_format(($total - 6) / 1000, 1), '0'), '.') . 'k' : '+' . ($total - 6) ?></span>
<?php endif; ?>            </span>
            <p class="ppl-faces-t"><strong><?= $fmt($total) ?> people</strong> serving Afrovanguard, from the Board to our community centres.</p>
          </div>
          <?php /* Search first: the quickest way to one person among a thousand. A plain GET to the
                   directory below; people.js answers it in place. */ ?>
          <form class="ppl-hsearch" role="search" action="/people/#ppl-directory" method="get" data-ppl-hsearch>
            <label class="av-sr" for="ppl-hq">Find a person</label>
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true" focusable="false"><circle cx="11" cy="11" r="7"/><path d="M20 20l-3.5-3.5"/></svg>
            <input type="search" id="ppl-hq" name="q" placeholder="Find a person by name, role or place" autocomplete="off" spellcheck="false" maxlength="80" />
            <button type="submit" class="ppl-btn ppl-hsearch-b">Search</button>
          </form>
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
<?php /* On this page: where each part is, in one short row (scrolls sideways on a phone). */
      $jumps = array_filter(['ppl-g-trustees' => $trustees ? 'Trustees' : '', 'ppl-g-honorary' => $patrons ? $patronsTitle : '',
          'ppl-leaders-rest' => $leaders ? 'Leadership' : '', 'ppl-g-directorates' => isset($teams['directorates']) ? 'Directorates' : '', 'ppl-g-institutions' => isset($teams['institutions']) ? 'Institutions' : '', 'ppl-g-volunteers' => isset($teams['volunteers']) ? 'Volunteers' : '', 'ppl-g-partners' => $partners ? 'Partners' : '', 'ppl-directory' => 'Everyone A–Z']); ?>
    <nav class="ppl-jump" aria-label="On this page">
      <div class="ppl-wrap"><ul class="ppl-jump-l">
<?php foreach ($jumps as $href => $label): ?>        <li><a href="#<?= e($href) ?>"><?= e($label) ?></a></li>
<?php endforeach; ?>      </ul></div>
    </nav>

<?php if ($trustees || $custodians): ?>
    <section class="ppl-sec ppl-tier ppl-trustees" id="ppl-g-trustees" aria-labelledby="ppl-g-trustees-h">
      <div class="ppl-wrap">
        <div class="ppl-sec-head">
          <p class="ppl-kicker">Governance</p>
          <h2 id="ppl-g-trustees-h">Trustees</h2>
          <p class="ppl-sec-d">The President and Chief Servant, the Chairperson of the Governing Council, the Chief Operating and Chief Financial Officers, and the Registered Trustees, who hold what Afrovanguard owns in trust for its mission.</p>
        </div>
<?php if ($trustees): ?>
        <ul class="ppl-lead-grid">
<?php foreach ($trustees as $m) echo $leadCard($m); ?>
        </ul>
<?php endif; ?>
<?php if ($custodians): ?>
        <div class="ppl-sub" id="ppl-b-custodians">
          <h3 class="ppl-sub-h"><?= e(av_team_body_label('custodians')) ?></h3>
          <p class="ppl-sub-d">Beside the Trustees with counsel and mentorship. They are not Trustees.</p>
          <ul class="ppl-grid ppl-grid--tier">
<?php foreach (array_slice($custodians, 0, PPL_LEAD_CAP) as $m) echo $card($m, 'h4'); ?>
          </ul>
          <?= $more($custodians, 'custodians', 'custodians') ?>
        </div>
<?php endif; ?>
      </div>
    </section>
<?php endif; ?>

<?php if ($patrons): ?>
    <section class="ppl-sec ppl-tier ppl-patrons" id="ppl-g-honorary" aria-labelledby="ppl-g-honorary-h">
      <div class="ppl-wrap">
        <div class="ppl-sec-head">
          <p class="ppl-kicker">Honorary</p>
          <h2 id="ppl-g-honorary-h"><?= e($patronsTitle) ?></h2>
          <p class="ppl-sec-d">Friends who lend their name, counsel and influence to Afrovanguard and to each of our directorates and institutions.</p>
        </div>
        <ul class="ppl-pat-grid">
<?php foreach (array_slice($patrons, 0, max(PPL_LEAD_CAP, 24)) as $m) echo $patronCard($m); ?>
        </ul>
<?php if (count($patrons) > max(PPL_LEAD_CAP, 24)): ?>        <p class="ppl-seeall"><a href="<?= e($dirUrl(['q' => '', 'letter' => '', 'g' => 'patrons'])) ?>" rel="nofollow">See all <?= $fmt(count($patrons)) ?> patrons <span aria-hidden="true">→</span></a></p>
<?php endif; ?>
      </div>
    </section>
<?php endif; ?>

<?php if ($leaders): ?>
    <section class="ppl-sec ppl-tier ppl-leaders" id="ppl-leaders-rest" aria-labelledby="ppl-leaders-h">
      <div class="ppl-wrap">
        <div class="ppl-sec-head">
          <p class="ppl-kicker">Leadership</p>
          <h2 id="ppl-leaders-h">Council, Board and Executive</h2>
        </div>
        <div class="ppl-lbodies">
<?php foreach ($leaders as $g => $list): $G = AV_TEAM_STRUCTURE[$g]; ?>
          <div class="ppl-sub ppl-lbody ppl-lbody--<?= count($list) > 4 ? 'wide' : 'n' . count($list) ?>" id="ppl-g-<?= e($g) ?>">
            <h3 class="ppl-sub-h" id="ppl-g-<?= e($g) ?>-h"><?= e($G['label']) ?> <span class="ppl-sub-n"><?= $fmt(count($list)) ?></span></h3>
            <p class="ppl-sub-d"><?= e($G['desc']) ?></p>
            <ul class="ppl-grid ppl-grid--tier">
<?php foreach (array_slice($list, 0, PPL_LEAD_CAP) as $m) echo $card($m, 'h4'); ?>
            </ul>
            <?= $more($list, $g, 'in ' . ($g === 'executive' ? 'the Executive' : 'the ' . $G['short'])) ?>
          </div>
<?php endforeach; ?>
        </div>
      </div>
    </section>
<?php endif; ?>

<?php if ($teams): foreach ($teams as $g => $bodies): $G = AV_TEAM_STRUCTURE[$g]; ?>
    <section class="ppl-sec ppl-tier ppl-group" id="ppl-g-<?= e($g) ?>" aria-labelledby="ppl-g-<?= e($g) ?>-h">
      <div class="ppl-wrap">
        <div class="ppl-sec-head">
          <p class="ppl-kicker"><?= e($G['short']) ?></p>
          <h2 id="ppl-g-<?= e($g) ?>-h"><?= e($G['label']) ?></h2>
        </div>
        <div class="ppl-lbodies">
<?php foreach ($bodies as $b => $t): ?>
          <div class="ppl-sub" id="ppl-b-<?= e($b) ?>">
            <h3 class="ppl-sub-h"><?= e($t['def']['label']) ?> <span class="ppl-sub-n"><?= $fmt($t['n']) ?></span></h3>
<?php if (!empty($t['def']['desc'])): ?>            <p class="ppl-sec-d"><?= e($t['def']['desc']) ?></p>
<?php endif; ?>
            <ul class="ppl-grid">
<?php foreach (array_slice($t['list'], 0, PPL_LEAD_CAP) as $m) echo $card($m, 'h4'); ?>
            </ul>
            <?= $more($t['list'], $b, 'in ' . $t['def']['label']) ?>
          </div>
<?php endforeach; ?>
        </div>
      </div>
    </section>
<?php endforeach; endif; ?>

<?php if ($partners): $withWork = count(array_filter($partners, fn($r) => $r['projects'] !== [])); ?>
    <section class="ppl-sec ppl-tier ppl-partners" id="ppl-g-partners" aria-labelledby="ppl-g-partners-h">
      <div class="ppl-wrap">
        <div class="ppl-sec-head">
          <p class="ppl-kicker">Partners</p>
          <h2 id="ppl-g-partners-h">Partners <span class="ppl-sub-n"><?= $fmt(count($partners)) ?></span></h2>
          <p class="ppl-sec-d">Past members who now partner with us from outside, and members who partner with us as well.<?php if ($withWork): ?> The projects beside a name are the ones its public record says they partnered on.<?php endif; ?> <a href="/projects/partners/">Partner with us</a>.</p>
        </div>
        <ul class="ppl-ptn-grid">
<?php foreach (array_slice($partners, 0, max(PPL_LEAD_CAP, 24)) as $row) echo $partnerCard($row); ?>
        </ul>
<?php if (count($partners) > max(PPL_LEAD_CAP, 24)): ?>        <p class="ppl-seeall"><a href="<?= e($dirUrl(['q' => '', 'letter' => '', 'g' => 'partners'])) ?>" rel="nofollow">See all <?= $fmt(count($partners)) ?> partners <span aria-hidden="true">→</span></a></p>
<?php endif; ?>
      </div>
    </section>
<?php endif; ?>

    <section class="ppl-sec ppl-dsec" id="ppl-directory" aria-labelledby="ppl-dir-h" data-ppl-dir data-per="<?= (int) $D['per'] ?>">
      <div class="ppl-wrap">
        <div class="ppl-sec-head ppl-dhead">
          <div>
            <p class="ppl-kicker">Directory</p>
            <h2 id="ppl-dir-h" tabindex="-1">Everyone, A to Z</h2>
          </div>
          <p class="ppl-sec-d"><?= $fmt($D['all'] ?: $total) ?> people. Search, or narrow by team or letter.</p>
        </div>
        <div class="ppl-dtools">
          <form class="ppl-dsearch" role="search" action="/people/#ppl-directory" method="get" data-ppl-form>
            <label class="av-sr" for="ppl-q">Search people</label>
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true" focusable="false"><circle cx="11" cy="11" r="7"/><path d="M20 20l-3.5-3.5"/></svg>
            <input type="search" id="ppl-q" name="q" value="<?= e($D['query']['q']) ?>" placeholder="Search name, role, team or place" autocomplete="off" spellcheck="false" maxlength="80" aria-controls="ppl-results" />
<?php if ($D['query']['g'] !== ''): ?>            <input type="hidden" name="g" value="<?= e($D['query']['g']) ?>" />
<?php endif; ?>            <button type="submit" class="ppl-dsearch-b">Search</button>
          </form>
          <nav class="ppl-facets" aria-label="Filter by team" data-ppl-facets>
            <ul class="ppl-frow">
              <li><a class="ppl-fchip" data-g="" href="<?= e($dirUrl(['g' => ''])) ?>" rel="nofollow"<?= $D['query']['g'] === '' ? ' aria-current="true"' : '' ?>>Everyone <span class="ppl-fchip-n"><?= $fmt($D['everyone']) ?></span></a></li>
<?php foreach ($defs as $k => [$label, $parent]): if ($parent !== '' || ($D['facets'][$k] === 0 && $k !== $activeParent)) continue; ?>
              <li><a class="ppl-fchip" data-g="<?= e($k) ?>" href="<?= e($dirUrl(['g' => $k])) ?>" rel="nofollow"<?= $D['query']['g'] === $k ? ' aria-current="true"' : '' ?>><?= e($label) ?> <span class="ppl-fchip-n"><?= $fmt($D['facets'][$k]) ?></span></a></li>
<?php endforeach; ?>
            </ul>
<?php if ($children): ?>            <ul class="ppl-frow ppl-frow--sub">
<?php foreach ($children as $k): if ($D['facets'][$k] === 0 && $D['query']['g'] !== $k) continue; ?>
              <li><a class="ppl-fchip ppl-fchip--sub" data-g="<?= e($k) ?>" href="<?= e($dirUrl(['g' => $k])) ?>" rel="nofollow"<?= $D['query']['g'] === $k ? ' aria-current="true"' : '' ?>><?= e($defs[$k][0]) ?> <span class="ppl-fchip-n"><?= $fmt($D['facets'][$k]) ?></span></a></li>
<?php endforeach; ?>            </ul>
<?php endif; ?>
          </nav>
          <nav class="ppl-az" aria-label="Filter by first letter" data-ppl-az>
            <ul>
              <li><a href="<?= e($dirUrl(['letter' => ''])) ?>" rel="nofollow" data-letter=""<?= $D['query']['letter'] === '' ? ' aria-current="true"' : '' ?>>All</a></li>
<?php foreach ($D['letters'] as $L => $n): ?>
              <li><?php if ($n > 0 || $D['query']['letter'] === (string) $L): ?><a href="<?= e($dirUrl(['letter' => (string) $L])) ?>" rel="nofollow" data-letter="<?= e((string) $L) ?>"<?= $D['query']['letter'] === (string) $L ? ' aria-current="true"' : '' ?>><?= e((string) $L) ?><span class="av-sr"> (<?= $n ?>)</span></a><?php else: ?><span aria-disabled="true" data-letter="<?= e((string) $L) ?>"><?= e((string) $L) ?></span><?php endif; ?></li>
<?php endforeach; ?>
            </ul>
          </nav>
        </div>
        <div class="ppl-dbar">
          <p class="ppl-dstatus" id="ppl-status" role="status" aria-live="polite" aria-atomic="true"><?= e($statusLine()) ?></p>
          <a class="ppl-clear" href="/people/#ppl-directory" data-ppl-clear<?= $filtered ? '' : ' hidden' ?>>Clear all<span class="av-sr"> searches and filters</span></a>
        </div>
        <ul class="ppl-grid ppl-dgrid" id="ppl-results">
<?php foreach ($D['items'] as $m) echo $card($m, 'h3'); ?>
        </ul>
        <div class="ppl-empty" id="ppl-empty"<?= $D['total'] === 0 ? '' : ' hidden' ?>>
          <p class="ppl-empty-t">No one matches<?= $D['query']['q'] !== '' ? ' “<span data-ppl-empty-q>' . e($D['query']['q']) . '</span>”' : ' those filters' ?>.</p>
          <p class="ppl-empty-s">Check the spelling, try part of a name, or search everyone.</p>
          <a class="ppl-btn ppl-btn--line" href="/people/#ppl-directory" data-ppl-reset>Clear search and filters</a>
        </div>
        <nav class="ppl-pager" aria-label="Directory pages" data-ppl-pager<?= $D['pages'] > 1 ? '' : ' hidden' ?>>
          <ul>
<?php if ($D['page'] > 1): ?>            <li class="ppl-pg-prev"><a href="<?= e($dirUrl(['page' => $D['page'] - 1])) ?>" rel="prev<?= $filtered ? ' nofollow' : '' ?>" data-page="<?= $D['page'] - 1 ?>"><span aria-hidden="true">←</span> Previous<span class="av-sr"> page</span></a></li>
<?php endif; ?>
<?php foreach ($pageList() as $n): ?>
<?php if ($n === 0): ?>            <li class="ppl-pg-gap" aria-hidden="true">…</li>
<?php elseif ($n === $D['page']): ?>            <li><a href="<?= e($dirUrl(['page' => $n])) ?>" aria-current="page" data-page="<?= $n ?>"><span class="av-sr">Page </span><?= $n ?></a></li>
<?php else: ?>            <li><a href="<?= e($dirUrl(['page' => $n])) ?>"<?= $filtered ? ' rel="nofollow"' : '' ?> data-page="<?= $n ?>"><span class="av-sr">Page </span><?= $n ?></a></li>
<?php endif; ?>
<?php endforeach; ?>
<?php if ($D['page'] < $D['pages']): ?>            <li class="ppl-pg-next"><a href="<?= e($dirUrl(['page' => $D['page'] + 1])) ?>" rel="next<?= $filtered ? ' nofollow' : '' ?>" data-page="<?= $D['page'] + 1 ?>">Next<span class="av-sr"> page</span> <span aria-hidden="true">→</span></a></li>
<?php endif; ?>
          </ul>
        </nav>
      </div>
    </section>
<?php endif; ?>

<?php $cta(); ?>
  </main>
  <script src="<?= e(av_asset('/people/people.js')) ?>" defer></script>
<?php render_footer();
