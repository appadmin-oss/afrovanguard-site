<?php
/**
 * events/calendar.php — /events/calendar/: the Afrovanguard calendar.
 *
 * One month at a time (?m=YYYY-MM), in a Monday-first grid with an agenda beneath
 * it; on a phone the agenda is the calendar. It holds our own events, Africa GATES'
 * and the summit (lib/SiteEvents.php), the programme sessions from CACENTRE as bands
 * across their weeks, and the anniversary; signed in, also the member's own schedule
 * and the birthdays they may see (lib/EventsCalendar.php, ADR 0072). A visitor sees
 * public events only; members' and team events follow SiteEvents::audiencesFor.
 * Drafts are never shown. The month is built in lib/; this page only renders it.
 *
 * Reached through events/view.php (slug "calendar"), so the existing rewrite rule
 * for /events/{slug}/ serves it on Apache and on the dev router alike. No event can
 * take the slug: SiteEvents::slugFor() always ends a slug with -YYYYMMDD.
 * Styles: assets/site/avcal.css. ADR 0071.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';
require_once AV_ROOT . '/lib/partials.php';
require_once AV_ROOT . '/partials/avh-chrome.php';

$S  = rtrim(SITE_URL, '/');
$ym = SiteEvents::monthOf((string) ($_GET['m'] ?? ''));

/* Only look for a session when the readable hint says there is one: a visitor costs nothing. */
$viewer = null;
if (($_COOKIE[LmsAuth::HINT] ?? '') === '1') {
    try { $viewer = LmsAuth::user(); } catch (Throwable $e) { $viewer = null; }
}

try {
    $cal = EventsCalendar::month($viewer, $ym);
} catch (Throwable $e) {
    error_log('events/calendar: ' . $e->getMessage());
    $cal = null;
}

$isThisMonth = $cal && $cal['ym'] === substr((string) $cal['today'], 0, 7);
$canonical   = $S . '/events/calendar/' . ($isThisMonth || !$cal ? '' : '?m=' . $cal['ym']);
$label       = $cal['label'] ?? 'Calendar';
$title       = 'Calendar · ' . $label . ' — Afrovanguard';
$desc        = 'The Afrovanguard calendar for ' . $label . ': events and projects in one place, with programme sessions, Africa GATES events and the summit, day by day.';
$monthUrl    = static fn(string $m): string => '/events/calendar/?m=' . $m;
$weekdays    = [['Mon', 'Monday'], ['Tue', 'Tuesday'], ['Wed', 'Wednesday'], ['Thu', 'Thursday'], ['Fri', 'Friday'], ['Sat', 'Saturday'], ['Sun', 'Sunday']];
$SHOW        = 3; /* events shown in a day's cell before "+N more" */

/* "9:00am" from "09:00". */
$clock = static function (string $t): string {
    $ts = strtotime('2000-01-01 ' . $t);
    return $ts ? strtolower(date('g:ia', $ts)) : '';
};
/* The classes, labels and link attributes of one event, shared by the grid and the agenda. */
$KINDS = ['gates' => 'gates', 'programme' => 'prog', 'project' => 'proj', 'anniversary' => 'anniv', 'mine' => 'mine', 'birthday' => 'bday'];
$evBits = static function (array $x) use ($clock, $KINDS): array {
    $cls = 'avcal-ev avcal-ev--' . ($KINDS[$x['source']] ?? 'av');
    if (in_array($x['audience'], ['members', 'org'], true)) $cls .= ' avcal-ev--private';
    if ($x['cancelled'] || !empty($x['done'])) $cls .= ' avcal-ev--cancelled';
    if ($x['continues']) $cls .= ' avcal-ev--cont';
    $when = $x['continues'] ? 'Continues' : ($x['all_day'] ? (in_array($x['source'], ['av', 'gates', 'summit'], true) ? 'All day' : '') : $clock($x['time']));
    $ext  = $x['external'] ? ' target="_blank" rel="noopener"' : '';
    $note = [];
    if ($x['cancelled']) $note[] = 'cancelled';
    if (!empty($x['done'])) $note[] = 'done';
    if ($x['audience'] === 'members') $note[] = 'members only';
    if ($x['audience'] === 'org') $note[] = 'team only';
    if ($x['audience'] === 'mine') $note[] = 'only you see this';
    if ($x['external']) $note[] = $x['source'] === 'gates' ? 'opens Africa GATES in a new tab' : 'opens in a new tab';
    return [$cls, $when, $ext, $note];
};
/* One item as a link, or as plain text when it has nowhere to go (a birthday). */
$evOpen  = static fn(array $x, string $cls, string $ext): string => $x['url'] !== '' ? '<a class="' . $cls . '" href="' . e($x['url']) . '"' . $ext . '>' : '<span class="' . $cls . '">';
$evClose = static fn(array $x): string => $x['url'] !== '' ? '</a>' : '</span>';

header('Cache-Control: ' . ($viewer ? 'private, no-store' : 'public, max-age=300'));
if ($viewer) header('Vary: Cookie');
if (function_exists('send_security_headers')) send_security_headers('public');
?>
<!DOCTYPE html>
<html lang="en-NG" prefix="og: https://ogp.me/ns#"<?= A11y::htmlClass('no-js') ?>>
<head>
  <script>document.documentElement.classList.replace('no-js','js');if(/(^|; )av_si=1/.test(document.cookie))document.documentElement.classList.add('av-si')</script>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover" />
  <title><?= e(A11y::title($title)) ?></title>
  <meta name="description" content="<?= e($desc) ?>" />
  <meta name="author" content="Afrovanguard — afrovanguard.org.ng" />
  <meta name="robots" content="<?= $isThisMonth ? 'index, follow' : 'noindex, follow' ?>" />
  <link rel="canonical" href="<?= e($canonical) ?>" />
  <meta name="theme-color" content="rgb(17,24,39)" />
  <meta property="og:type" content="website" />
  <meta property="og:site_name" content="Afrovanguard" />
  <meta property="og:locale" content="en_NG" />
  <meta property="og:title" content="<?= e($title) ?>" />
  <meta property="og:description" content="<?= e($desc) ?>" />
  <meta property="og:url" content="<?= e($canonical) ?>" />
  <meta property="og:image" content="<?= e($S) ?>/assets/og/og-default.png" />
  <meta name="twitter:card" content="summary_large_image" />
  <link rel="alternate" type="text/calendar" title="Afrovanguard events" href="/events/calendar.ics" />
  <link rel="icon" href="/favicon.ico" sizes="any" />
  <link rel="icon" type="image/png" sizes="192x192" href="/assets/site/icon-192.png" />
  <link rel="apple-touch-icon" href="/assets/site/icon-192.png" />
  <link rel="stylesheet" href="<?= e(av_asset('/assets/site/fonts.css')) ?>" />
  <link rel="stylesheet" href="<?= e(av_asset('/assets/site/av-tokens.css')) ?>" />
  <link rel="stylesheet" href="<?= e(av_asset('/assets/site/avh.css')) ?>" />
  <link rel="stylesheet" href="<?= e(av_asset('/assets/site/avev.css')) ?>" />
  <link rel="stylesheet" href="<?= e(av_asset('/assets/site/avcal.css')) ?>" />
  <script src="<?= e(av_asset('/assets/site/avh.js')) ?>" defer></script>
  <?= A11y::head() ?></head>
<body class="avh" id="top">
<a class="avh-skip" href="#main">Skip to main content</a>
<div class="avh-page">
<?php avh_nav(avh_here()); ?>
<main id="main" tabindex="-1">

<header class="avev-hero avcal-hero avev-pad">
  <div class="avev-wrap">
    <nav aria-label="Breadcrumb"><ol class="avev-crumbs"><li><a href="/">Home</a></li><li><a href="/events/">Events</a></li><li><span aria-current="page">Calendar</span></li></ol></nav>
    <div class="avev-hero-grid">
      <h1>Calendar</h1>
      <div class="avev-hero-side">
        <p>Everything on across the movement, month by month: the programme sessions, projects such as LCASP, our own gatherings, Africa GATES events, the summit and the anniversary, in one place.<?= $viewer ? ' Signed in, it also shows your own schedule and the birthdays you can see.' : '' ?></p>
        <div class="avcal-hero-links">
          <a class="avev-full" href="/events/calendar.ics">Subscribe (.ics)</a>
          <a class="avev-full" href="/events/">Back to the events list</a>
        </div>
      </div>
    </div>
  </div>
</header>

<section class="avcal avev-pad" aria-labelledby="avcal-h">
  <div class="avev-wrap">
<?php if (!$cal): ?>
    <h2 class="avcal-month" id="avcal-h">Calendar</h2>
    <p class="avcal-empty" role="status">The calendar can’t be shown just now. Please try again in a few minutes, or see the <a href="/events/">events list</a>.</p>
<?php else: ?>
    <div class="avcal-bar">
      <h2 class="avcal-month" id="avcal-h" aria-live="polite"><?= e($cal['label']) ?></h2>
      <nav class="avcal-nav" aria-label="Months">
<?php if ($cal['prev'] !== ''): ?>
        <a class="avcal-step" href="<?= e($monthUrl($cal['prev'])) ?>" rel="prev"><span aria-hidden="true">‹</span> <span class="avcal-step-l"><?= e(date('F', strtotime($cal['prev'] . '-01'))) ?></span></a>
<?php else: ?>
        <span class="avcal-step" aria-disabled="true"><span aria-hidden="true">‹</span></span>
<?php endif; ?>
<?php if (!$isThisMonth): ?>
        <a class="avcal-today" href="/events/calendar/">This month</a>
<?php endif; ?>
<?php if ($cal['next'] !== ''): ?>
        <a class="avcal-step" href="<?= e($monthUrl($cal['next'])) ?>" rel="next"><span class="avcal-step-l"><?= e(date('F', strtotime($cal['next'] . '-01'))) ?></span> <span aria-hidden="true">›</span></a>
<?php else: ?>
        <span class="avcal-step" aria-disabled="true"><span aria-hidden="true">›</span></span>
<?php endif; ?>
      </nav>
    </div>

<?php $span = static fn(string $a, string $b): string => $b === '' ? 'From ' . date('j M', strtotime($a)) : ($a === $b ? date('j M', strtotime($a)) : date('j M', strtotime($a)) . ' – ' . date('j M', strtotime($b)));
if ($cal['sessions'] || $cal['projects']): ?>
    <div class="avcal-overview">
<?php if ($cal['sessions']): ?>
      <section class="avcal-ovg" aria-labelledby="avcal-ov-prog">
        <h3 class="avcal-ovh" id="avcal-ov-prog">Programme</h3>
        <ul class="avcal-ovl">
<?php foreach ($cal['sessions'] as $ps): ?>
          <li class="avcal-ovi avcal-ovi--<?= $ps['kind'] === 'break' ? 'break' : 'session' ?>"><span class="avcal-ovn"><?= e($ps['title']) ?></span><span class="avcal-ovd"><?= e($span($ps['start_date'], $ps['end_date'])) ?></span><?php if ($ps['kind'] === 'session'): ?><span class="avcal-ovm"><?= (int) $ps['weeks'] ?> weeks</span><?php endif; ?></li>
<?php endforeach; ?>
        </ul>
      </section>
<?php endif; ?>
<?php if ($cal['projects']): ?>
      <section class="avcal-ovg" id="avcal-projects" aria-labelledby="avcal-ov-proj">
        <h3 class="avcal-ovh" id="avcal-ov-proj">Projects</h3>
        <ul class="avcal-ovl">
<?php foreach ($cal['projects'] as $pj): ?>
          <li class="avcal-ovi avcal-ovi--project"><?php if ($pj['url'] !== ''): ?><a class="avcal-ovn" href="<?= e($pj['url']) ?>"><?= e($pj['title']) ?></a><?php else: ?><span class="avcal-ovn"><?= e($pj['title']) ?></span><?php endif; ?><span class="avcal-ovd"><?= e($span($pj['starts_on'], $pj['ends_on'])) ?></span><?php if ($pj['audience'] === 'members'): ?><span class="avcal-ovm">Members only</span><?php endif; ?></li>
<?php endforeach; ?>
        </ul>
      </section>
<?php endif; ?>
    </div>
<?php endif; ?>

    <ul class="avcal-legend" aria-label="Key">
      <li><span class="avcal-key avcal-key--prog" aria-hidden="true"></span>Programme session</li>
      <li><span class="avcal-key avcal-key--proj" aria-hidden="true"></span>Project</li>
      <li><span class="avcal-key avcal-key--av" aria-hidden="true"></span>Afrovanguard</li>
      <li><span class="avcal-key avcal-key--gates" aria-hidden="true"></span>Africa GATES <span aria-hidden="true">↗</span></li>
      <li><span class="avcal-key avcal-key--anniv" aria-hidden="true"></span>Anniversary</li>
<?php if ($viewer): ?>
      <li><span class="avcal-key avcal-key--mine" aria-hidden="true"></span>Yours</li>
      <li><span class="avcal-key avcal-key--bday" aria-hidden="true"></span>Birthday</li>
      <li><span class="avcal-key avcal-key--private" aria-hidden="true"></span>Members or team only</li>
<?php endif; ?>
<?php if ($cal['count'] > 0): ?>
      <li class="avcal-legend-n"><?= $cal['count'] === 1 ? '1 event' : e((string) $cal['count']) . ' events' ?> this month</li>
<?php endif; ?>
    </ul>

    <div class="avcal-scroll">
    <table class="avcal-grid">
      <caption class="avev-sr"><?= e($cal['label']) ?>, Monday to Sunday</caption>
      <colgroup><col class="avcal-wkcol"><?php foreach ($weekdays as $_): ?><col><?php endforeach; ?></colgroup>
      <thead><tr>
        <th scope="col" class="avcal-wkh"><span class="avev-sr">Programme week</span></th>
<?php foreach ($weekdays as [$short, $long]): ?>
        <th scope="col"><abbr title="<?= e($long) ?>"><?= e($short) ?></abbr></th>
<?php endforeach; ?>
      </tr></thead>
<?php foreach ($cal['weeks'] as $wi => $week):
      $bands = $cal['bands'][$wi] ?? [];
      /* The programme is a label in the gutter, one per week; projects are bars across the days they run. */
      $prog = array_values(array_filter($bands, static fn($b) => $b['kind'] !== 'project'));
      $proj = array_values(array_filter($bands, static fn($b) => $b['kind'] === 'project'));
      $rows = $proj ? 3 : 2; ?>
      <tbody class="avcal-week">
        <tr class="avcal-numrow">
          <th scope="row" class="avcal-wk<?= $prog && end($prog)['kind'] === 'session' ? ' avcal-wk--session' : ($prog ? ' avcal-wk--break' : '') ?>" rowspan="<?= $rows ?>">
<?php foreach ($prog as $b): ?>
            <span class="avcal-wki avcal-wki--<?= e($b['kind']) ?>"<?= $b['theme'] !== '' ? ' title="' . e($b['theme']) . '"' : '' ?>><?php if ($b['kind'] === 'break'): ?><span class="avcal-wkt">Break</span><?php else: ?><span class="avcal-wkt"><?= e($b['title']) ?></span> <span class="avcal-wkn">Week <?= (int) $b['week'] ?> of <?= (int) $b['of'] ?></span><?php endif; ?></span>
<?php endforeach; ?>
          </th>
<?php foreach ($week as $d): ?>
          <td class="avcal-dnum<?= $d['in_month'] ? '' : ' avcal-day--out' ?><?= $d['today'] ? ' avcal-day--today' : '' ?>"<?= $d['today'] ? ' aria-current="date"' : '' ?>><div class="avcal-num"><time datetime="<?= e($d['date']) ?>"><?= (int) $d['day'] ?></time><?php if ($d['today']): ?> <span class="avcal-tlabel">Today</span><?php endif; ?></div></td>
<?php endforeach; ?>
        </tr>
<?php if ($proj): ?>
        <tr class="avcal-bandrow"><td colspan="7"><div class="avcal-bands" style="grid-template-rows:repeat(<?= min(count($proj), 3) + (count($proj) > 3 ? 1 : 0) ?>,auto)">
<?php foreach ($week as $c => $d): if (!$d['in_month']): ?>
          <span class="avcal-bandout avcal-f<?= $c + 1 ?> avcal-t<?= $c + 1 ?>" aria-hidden="true"></span>
<?php endif; endforeach;
      $projN = 0; $projMore = 0;
      foreach ($proj as $b):
        $bcls = 'avcal-band avcal-r' . min($projN + 1, 4) . ' avcal-f' . ((int) $b['from'] + 1) . ' avcal-t' . ((int) $b['to'] + 1) . ' avcal-band--' . $b['kind']
              . ($b['starts'] ? ' avcal-band--start' : '') . ($b['ends'] ? ' avcal-band--end' : '');
        /* At most three projects a week in the grid; the list under the month names them all. */
        if (++$projN > 3) { $projMore++; continue; }
        if (($b['audience'] ?? '') === 'members') $bcls .= ' avcal-band--private';
        $btxt = e($b['title']) . (($b['audience'] ?? '') === 'members' ? '<span class="avev-sr"> (members only)</span>' : '');
        echo '          ' . (($b['url'] ?? '') !== '' ? '<a class="' . $bcls . '" href="' . e($b['url']) . '"' . ($b['theme'] !== '' ? ' title="' . e($b['theme']) . '"' : '') . '>' . $btxt . '</a>'
                                                   : '<span class="' . $bcls . '"' . ($b['theme'] !== '' ? ' title="' . e($b['theme']) . '"' : '') . '>' . $btxt . '</span>') . "\n";
      endforeach; ?>
<?php if ($projMore): ?>
          <a class="avcal-band avcal-band--more avcal-r4 avcal-f1 avcal-t7" href="#avcal-projects">+<?= $projMore ?> more <?= $projMore === 1 ? 'project' : 'projects' ?> this week</a>
<?php endif; ?>
        </div></td></tr>
<?php endif; ?>
        <tr class="avcal-evrow">
<?php foreach ($week as $d):
        /* A session's first and last day are in the gutter, so the cell leaves them to the agenda. */
        $inCell = array_values(array_filter($d['events'], static fn($x) => $x['grid'] ?? true));
        $cls = 'avcal-day' . ($d['in_month'] ? '' : ' avcal-day--out') . ($inCell ? ' avcal-day--has' : '');
        $n = count($inCell); ?>
          <td class="<?= $cls ?>">
<?php if ($n): ?>
            <ul class="avcal-evs">
<?php foreach (array_slice($inCell, 0, $n > $SHOW ? $SHOW - 1 : $SHOW) as $x): [$ecls, $when, $ext, $note] = $evBits($x); ?>
              <li><?= $evOpen($x, $ecls, $ext) ?><?php if ($when !== ''): ?><span class="avcal-t"><?= e($when) ?></span> <?php endif; ?><span class="avcal-name"><?= $x['cancelled'] ? '<s>' . e($x['title']) . '</s>' : e($x['title']) ?></span><?php if ($x['external']): ?><span aria-hidden="true"> ↗</span><?php endif; ?><?php if ($note): ?><span class="avev-sr"> (<?= e(implode(', ', $note)) ?>)</span><?php endif; ?><?= $evClose($x) ?></li>
<?php endforeach; ?>
<?php if ($n > $SHOW): ?>
              <li><a class="avcal-more" href="#d-<?= e($d['date']) ?>">+<?= $n - $SHOW + 1 ?> more<span class="avev-sr"> on <?= e(date('j F', strtotime($d['date']))) ?></span></a></li>
<?php endif; ?>
            </ul>
<?php endif; ?>
          </td>
<?php endforeach; ?>
        </tr>
      </tbody>
<?php endforeach; ?>
    </table>
    </div>

<?php /* The agenda lists an event over several days once, on its first day this month, with its
         span; a day whose cell says "+N more" keeps every event, so that link always lands. */
      $agenda = [];
      foreach ($cal['weeks'] as $week) foreach ($week as $d) {
          if (!$d['in_month']) continue;
          $full = count(array_filter($d['events'], static fn($x) => $x['grid'] ?? true)) > $SHOW;
          $d['events'] = array_values(array_filter($d['events'], static fn($x) => $full || !$x['continues'] || $d['day'] === 1));
          if ($d['events']) $agenda[] = $d;
      } ?>
    <div class="avcal-agenda">
      <h3 class="avcal-agenda-h">Day by day</h3>
<?php if (!$agenda): ?>
      <p class="avcal-empty">Nothing is on the calendar for <?= e($cal['label']) ?> yet.<?php if ($cal['next'] !== ''): ?> Try <a href="<?= e($monthUrl($cal['next'])) ?>"><?= e(date('F', strtotime($cal['next'] . '-01'))) ?></a>, or<?php else: ?> See<?php endif; ?> the <a href="/events/">events list</a>.</p>
<?php else: ?>
      <ol class="avcal-days">
<?php foreach ($agenda as $d): ?>
        <li class="avcal-aday<?= $d['today'] ? ' avcal-aday--today' : '' ?>" id="d-<?= e($d['date']) ?>">
          <h4 class="avcal-adate"><time datetime="<?= e($d['date']) ?>"><span class="avcal-adow"><?= e(date('D', strtotime($d['date']))) ?></span> <span class="avcal-anum"><?= (int) $d['day'] ?></span></time><?php if ($d['today']): ?> <span class="avcal-tlabel">Today</span><?php endif; ?></h4>
          <ul class="avcal-aevs">
<?php foreach ($d['events'] as $x): [$ecls, $when, $ext, $note] = $evBits($x);
      $tags = [];
      if (($x['tag'] ?? '') !== '') $tags[] = $x['tag'];
      if (!empty($x['done'])) $tags[] = 'Done';
      if ($x['cancelled']) $tags[] = 'Cancelled';
      if ($x['audience'] === 'members' && $x['source'] !== 'birthday') $tags[] = 'Members';
      if ($x['audience'] === 'org') $tags[] = 'Team';
      $isEvent = in_array($x['source'], ['av', 'gates', 'summit'], true);
      $multi = $isEvent && $x['ends'] !== '' && $x['ends'] !== $x['starts'];
      $meta = array_filter([
          $x['all_day'] ? ($isEvent ? 'All day' : '') : ($x['continues'] ? '' : trim($clock($x['time']) . ($x['end_time'] !== '' ? '–' . $clock($x['end_time']) : ''), '–')),
          $multi ? date('j M', strtotime($x['starts'])) . ' – ' . date('j M', strtotime($x['ends'])) : '',
          $x['location'],
          $x['source'] === 'gates' ? 'Africa GATES' : '',
          (string) ($x['note'] ?? ''),
      ]); ?>
            <li><?= $evOpen($x, $ecls, $ext) ?>
              <span class="avcal-aname"><?= $x['cancelled'] ? '<s>' . e($x['title']) . '</s>' : e($x['title']) ?><?php if ($x['external']): ?><span aria-hidden="true"> ↗</span><span class="avev-sr"> (<?= $x['source'] === 'gates' ? 'opens Africa GATES in a new tab' : 'opens in a new tab' ?>)</span><?php endif; ?></span>
<?php if ($tags): ?>              <span class="avcal-tags"><?php foreach ($tags as $t): ?><span class="avcal-tag"><?= e($t) ?></span><?php endforeach; ?></span>
<?php endif; ?>
<?php if ($meta): ?>              <span class="avcal-meta"><?= implode('<span class="avcal-dot" aria-hidden="true"> · </span>', array_map(static fn($m) => '<span class="avcal-mi">' . e($m) . '</span>', $meta)) ?></span>
<?php endif; ?>
            <?= $evClose($x) ?></li>
<?php endforeach; ?>
          </ul>
        </li>
<?php endforeach; ?>
      </ol>
<?php endif; ?>
    </div>
    <p class="avcal-foot">Times are Lagos time (WAT). Programme sessions come from the CACENTRE calendar.<?php if (!$viewer): ?> Members: <a href="/login/?next=<?= e(rawurlencode('/events/calendar/' . ($isThisMonth ? '' : '?m=' . $cal['ym']))) ?>">sign in</a> to see members’ events, your own schedule and birthdays too.<?php else: ?> Your own schedule is only ever shown to you.<?php endif; ?></p>
<?php endif; ?>
  </div>
</section>

</main>
<?php avh_footer(); ?>
</div>
</body>
</html>
