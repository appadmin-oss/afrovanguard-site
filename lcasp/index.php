<?php
/**
 * lcasp/index.php — LCASP 2027, the Lagos Community Schools Advancement Project.
 *
 * Served at /lcasp/ (a short address; the old /projects/sts/lcasp.html and its
 * variants redirect here, see .htaccess and router.php). Built from the
 * "LCASP 2027 Framework" (December 2026), reordered for a reader rather than
 * for management: what LCASP is, a child's year, the centres, the plan, how to
 * take part, the money, and how it is held to account.
 *
 * Left out on purpose (internal to the team, not for a public page): the
 * Project Lead's MOU remuneration and commission, the month-by-month
 * logistics ceilings and marketing start-up costs, staffing and removal
 * procedures, and the framework's working notes (recovered deadlines,
 * arithmetic corrections, figures still to confirm).
 *
 * Styled in Street To Stardom's brand colours (sts.afrovanguard.org.ng: blue
 * #1b39e8, navy #001f5f, red #e8123c) in this site's own type, in lcasp/lcasp.css.
 * lcasp/lcasp.js adds the interactive parts (stepper, centre/network switch,
 * money tabs, sponsorship picker, one-open-at-a-time accordions); without it
 * every part is still shown in full. Every word on the
 * page is in the arrays directly below: edit those, not the markup.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';
require_once AV_ROOT . '/lib/partials.php';

Sitemap::ensureFresh();

/* ══════════════════════════════════════════════════════════════════════════
   CONTENT
   ══════════════════════════════════════════════════════════════════════════ */

$LC = [
    'name'    => 'Lagos Community Schools Advancement Project',
    'short'   => 'LCASP',
    'year'    => '2027',
    'lede'    => 'LCASP discovers potential, develops character, builds competence, creates opportunity and raises leaders, in schools and community centres across Lagos.',
    'mail'    => 'sts@afrovanguard.org.ng',
    'volunteer' => 'https://cacentre.afrovanguard.org.ng/volunteer',
    'give'    => '/donate/',
    'pdf'     => '',   // the 2027 framework PDF, when published (the 2026 one is /projects/sts/2026-LCASP-Document.pdf)
];

/* The four headline numbers (network-wide). */
$STATS = [
    ['10',      'Community centres', 'plus 2 more when ready'],
    ['3,000',   'Children reached',  'in 20 to 30 schools'],
    ['400',     'Trained volunteers', 'about 40 per centre'],
    ['₦20m',    'To raise in 2027',   'about ₦2m per centre'],
];

/* Who does what: the partners behind LCASP. */
$PARTNERS = [
    ['Afrovanguard',                    'Governance and philosophy'],
    ['Street To Stardom (STS)',         'Child-development oversight'],
    ['LCASP',                           'Coordinates the work in schools and communities'],
    ['CACENTRE',                        'The community centres themselves'],
    ['School Storm',                    'Finds the children, school by school'],
    ['Next Generation Genius Club',     'Keeps forming them after the year'],
    ['Next Generation Vanguard',        'Carries them on into leadership'],
];

/* A child's year: the funnel from first meeting to leadership. */
$JOURNEY = [
    ['April to June',          'School Storm',           '3,000 children',
     'We visit 20 to 30 schools, introduce our values, spot talent, meet parents and record consent, so we can follow each child’s progress.'],
    ['July to September',      'Summer development',     '1,500 children',
     'Children come to their community centre for the summer: arts, media, technology, business, chess, mentorship and service.'],
    ['From the summer',        'Boot Camp and incubation', '300 children',
     'The most committed go deeper. We choose them by commitment, potential, responsibility and what they need to grow.'],
    ['October to December',    'Celebration of Afrovanguard', 'The evidence',
     'The year ends by showing what changed: children who have grown into responsible leaders, measured against where they started.'],
    ['After the year',         'NGGC and NGV',           'Continuing formation',
     'The Next Generation Genius Club and Next Generation Vanguard keep them growing into leadership.'],
];

/* What children learn: four divisions, plus what runs through all of them. */
$DIVISIONS = [
    ['Creative and Performing Arts',               'Music, dance, drama and the discipline of performance.'],
    ['Media and Content Strategy',                  'Telling stories well, with the tools of today.'],
    ['Technology and Applied Engineering',          'Building, coding and solving real problems.'],
    ['Business Strategy, Operations and Administration', 'How organisations are run, and how to start one.'],
];
$ACROSS = ['Chess', 'Mentorship', 'Values', 'Community service'];
$VALUES = ['Individuation', 'Faith', 'Diligence', 'Accountability', 'Responsibility', 'Cultural Appreciation', 'Communal Spirit'];

/* One centre, and the whole network. */
$CENTRES = [
    ['Operational centres',     '1',           '10, plus 2 conditional'],
    ['Centre leads / assistants', '1 / 1',     '10 / 10'],
    ['Schools',                 '2 to 3',      '20 to 30'],
    ['Children reached',        '300',         '3,000'],
    ['Summer development',      '150',         '1,500'],
    ['Boot Camp and incubation', '30',         '300'],
    ['Volunteers',              '40',          '400'],
    ['Funds raised',            '₦2m',         '₦20m'],
    ['Outreach letters',        '20',          '200'],
];
$READY = ['An approved location', 'A lead and trained people', 'Access to schools', 'A budget', 'Working equipment', 'Safeguarding in place', 'A way to report'];

/* The year, from now to the Celebration: [first month, last month, label, stage, what happens].
   The stage whose months include today opens on its own and is marked "Now". */
$ROADMAP = [
    ['2026-12', '2026-12', 'December 2026',     'Approvals and outreach', 'Secure the approvals we need, start the marketing team, send letters and seek corporate commitments.'],
    ['2027-01', '2027-01', 'January 2027',      'Leads in place',         '10 centre leads and assistants confirmed, centres assessed, 150 volunteers and 20 schools identified.'],
    ['2027-02', '2027-02', 'February',          'Training begins',        '300 volunteers, the first training cycle, and 20 to 30 schools confirmed.'],
    ['2027-03', '2027-03', 'March',             'Ready',                  '400 trained volunteers and 10 ready centres, with the school calendar, budget, crew, registration and safeguarding in place.'],
    ['2027-04', '2027-06', 'April to June',     'School Storm',           '20 to 30 schools and 3,000 children. It launches only when permissions, crew, safety and funding are ready.'],
    ['2027-07', '2027-09', 'July to September', 'Summer',                 '1,500 children in development; 300 chosen for Boot Camp and deeper formation.'],
    ['2027-10', '2027-12', 'October to December', 'Celebration',         'Impact evaluation, the Celebration of Afrovanguard, sponsor renewal, and the next two centres if they are ready.'],
];

/* Sponsorship (indicative). */
$PACKAGES = [
    // [package, contribution, what it means, featured]
    ['Strategic Project Partner',      '₦5m and above', 'Stands behind the whole project: all ten centres and the year’s programme.', true],
    ['Network Advancement Partner',    '₦2m',           'Advances the network as a whole, across every centre.', false],
    ['Centre Adoption Partner',        '₦1m',           'Adopts one community centre for the year.', false],
    ['School Advancement Partner',     '₦500,000',      'Supports one school, from School Storm through the year.', false],
    ['Community Advancement Partner',  '₦250,000',      'Supports the work in one community.', false],
    ['Supporting Partner',             '₦100,000',      'Helps where the need is greatest.', false],
    ['Resource Partner',               'In kind',       'Gives equipment, food, venues, transport, scholarships or professional services.', false],
];

/* Volunteer roles across the network. */
$ROLES = [
    ['Instruction', 120], ['School outreach', 60], ['Mentorship', 60], ['Community mobilisation', 40],
    ['Logistics', 40], ['Media', 30], ['Technology', 30], ['Monitoring and administration', 20],
];

/* Money: where it comes from, and where it goes (a working plan, not yet approved). */
$SOURCES = [
    ['Corporate and FMCG',  '₦7m'],
    ['Grants',              '₦5m'],
    ['Local businesses',    '₦3m'],
    ['Individuals',         '₦2.5m'],
    ['In kind',             '₦2.5m'],
];
$BUDGET = [
    ['Centre infrastructure and equipment', 4000000],
    ['School Storm',                         3000000],
    ['Summer development',                   3000000],
    ['Incubation',                           2500000],
    ['Instructor and volunteer welfare',     1500000],
    ['Professional and performance fees',    1900000],
    ['Training the trainers',                800000],
    ['Media and evidence',                   750000],
    ['Pre-Storm logistics',                  550000],
    ['Systems and data',                     500000],
    ['Compliance and safeguarding',          500000],
    ['Monitoring and evaluation',            500000],
    ['Contingency',                          500000],
];
$MONEY_RULES = [
    'All cash goes through Afrovanguard’s official accounts. Never to a person.',
    'Cash, pledges, restricted funds and gifts in kind are each tracked on their own.',
    'Every gift in kind is followed from delivery to distribution to impact.',
    'No sponsor gets marketing access to the children or their personal data.',
];

/* How it is held to account. */
$CHAIN = [
    ['Executive Management', 'Chief Servant, COO and CFO: strategy, resources and financial controls.'],
    ['STS Director',         'Oversees the project and receives every formal report.'],
    ['LCASP Project Lead',   'Coordinates the centre leads, delegates, sets deadlines and checks results.'],
    ['10 Centre Leads',      'Each builds a team, mobilises schools and community, raises funds and tracks every child.'],
];
$REPORTING = [
    'A weekly performance report to the STS Director, copied to Management',
    'Finance checks cash and spending every month',
    'Weekly centre coordination from January, and a team meeting in person every month',
    'Agendas a day before meetings, minutes within a day after, with every decision given an owner and a deadline',
];
$RISKS = [
    ['Approvals are late',         'A recovery plan with owners and dates'],
    ['Sponsors are slow',          'A wide pipeline of prospects'],
    ['Not enough cash',            'A separate ledger for gifts in kind'],
    ['Volunteers drift away',      'Welfare and training'],
    ['A child is at risk',         'Screening, and a clear way to escalate'],
    ['Equipment falls short',      'Borrow and share between centres'],
    ['A school says no',           'Alternatives lined up'],
    ['Growing too fast',           'New centres open only when they pass readiness'],
];

/* ══════════════════════════════════════════════════════════════════════════
   PAGE
   ══════════════════════════════════════════════════════════════════════════ */

$S     = rtrim(SITE_URL, '/');
$canon = $S . '/lcasp/';
$title = 'LCASP ' . $LC['year'] . ': ' . $LC['name'] . ' | Street To Stardom';
$desc  = $LC['lede'] . ' 10 centres, 3,000 children, 400 volunteers.';
$naira = static fn(int $n): string => '₦' . ($n >= 1000000 ? rtrim(rtrim(number_format($n / 1000000, 2), '0'), '.') . 'm' : number_format($n));
$budgetTotal = array_sum(array_column($BUDGET, 1));
$month = (new DateTimeImmutable('now', new DateTimeZone('Africa/Lagos')))->format('Y-m');
$roadNow = 0;
foreach ($ROADMAP as $i => $r) { if ($month >= $r[0]) $roadNow = $i; }
$mailto = static fn(string $subject): string => 'mailto:' . $LC['mail'] . '?subject=' . rawurlencode($subject);

render_head([
    'title'      => $title,
    'desc'       => $desc,
    'canonical'  => $canon,
    'og_kind'    => 'website',
    'keywords'   => 'LCASP, Lagos Community Schools Advancement Project, Street To Stardom, STS, School Storm, CACENTRE, Afrovanguard, Lagos schools, children, volunteers, sponsorship',
    'jsonld'     => [schema_org(), schema_breadcrumb([
        ['name' => 'Home', 'url' => $S . '/'],
        ['name' => 'Street To Stardom', 'url' => $S . '/projects/sts/'],
        ['name' => 'LCASP ' . $LC['year'], 'url' => $canon],
    ])],
    'css'        => ['/lcasp/lcasp.css'],
    'body_class' => 'lcasp',
    'slug'       => 'lcasp',
]);
render_nav('projects');
?>
<main id="main" tabindex="-1" class="lc">

  <!-- ── Hero: a poster, as the DNS and NGV pages open ───────────────────── -->
  <section class="lc-hero lc-dark">
    <div class="lc-wrap lc-hero-grid">
      <div class="lc-hero-in">
        <nav class="lc-crumbs" aria-label="Breadcrumb"><a href="/projects/sts/">Street To Stardom</a><span aria-hidden="true">/</span><span aria-current="page">LCASP <?= e($LC['year']) ?></span></nav>
        <p class="lc-presents"><b>Street To Stardom</b> presents LCASP <?= e($LC['year']) ?></p>
        <h1><span>Lagos Community</span><span>Schools</span><span class="lc-hl">Advancement Project</span></h1>
        <p class="lc-chip">Discover · Develop · Lead</p>
        <p class="lc-hero-lede"><?= e($LC['lede']) ?></p>
        <div class="lc-btn-row">
          <a class="lc-btn lc-btn-red" href="#take-part">Take part</a>
          <a class="lc-btn lc-btn-ghost" href="#journey">See a child’s year</a>
        </div>
      </div>
      <dl class="lc-facts">
<?php foreach ($STATS as [$n, $l, $sub]): ?>
        <div><dt><?= e($l) ?></dt><dd><b><?= e($n) ?></b><small><?= e($sub) ?></small></dd></div>
<?php endforeach; ?>
      </dl>
    </div>
  </section>

  <!-- ── What LCASP is ──────────────────────────────────────────────────── -->
  <section class="lc-sec lc-tint" id="about" aria-labelledby="lc-about-h">
    <div class="lc-wrap">
      <div class="lc-head">
        <p class="lc-kicker">What LCASP is</p>
        <h2 class="lc-h2" id="lc-about-h">Reaching children is the start. Raising leaders is the point.</h2>
        <p class="lc-lead">A Street To Stardom initiative of Afrovanguard, run through the CACENTRE network of community centres. It goes into Lagos schools, finds children with potential and walks with them through a year of growth.</p>
      </div>
      <ul class="lc-cards lc-cards--3">
<?php foreach ($PARTNERS as [$who, $role]): ?>
        <li class="lc-card"><h3><?= e($who) ?></h3><p><?= e($role) ?></p></li>
<?php endforeach; ?>
      </ul>
    </div>
  </section>

  <!-- ── A child's year ─────────────────────────────────────────────────── -->
  <section class="lc-sec lc-dark" id="journey" aria-labelledby="lc-journey-h">
    <div class="lc-wrap">
      <div class="lc-head">
        <p class="lc-kicker">A child’s year</p>
        <h2 class="lc-h2" id="lc-journey-h">From 3,000 children met to 300 formed in depth.</h2>
        <p class="lc-lead">Every child is counted once. Turning up is not the measure: we look for real growth, from where each child began.</p>
      </div>
      <div class="lc-steps" data-lc-tabs>
        <div class="lc-steps-nav" role="tablist" aria-label="Stages of a child’s year" data-lc-tablist hidden>
<?php foreach ($JOURNEY as $i => [$when, $what, $count]): ?>
          <button type="button" role="tab" id="lc-jt-<?= $i ?>" aria-controls="lc-jp-<?= $i ?>" aria-selected="<?= $i === 0 ? 'true' : 'false' ?>"<?= $i ? ' tabindex="-1"' : '' ?>><span class="lc-step-n">0<?= $i + 1 ?></span><span><?= e($what) ?></span></button>
<?php endforeach; ?>
        </div>
        <ol class="lc-journey">
<?php foreach ($JOURNEY as $i => [$when, $what, $count, $text]): ?>
          <li id="lc-jp-<?= $i ?>" data-lc-panel>
            <p class="lc-when"><?= e($when) ?></p>
            <h3><?= e($what) ?></h3>
            <p class="lc-count"><?= e($count) ?></p>
            <p><?= e($text) ?></p>
          </li>
<?php endforeach; ?>
        </ol>
      </div>
    </div>
  </section>

  <!-- ── What children learn ────────────────────────────────────────────── -->
  <section class="lc-sec" id="learn" aria-labelledby="lc-learn-h">
    <div class="lc-wrap">
      <div class="lc-head">
        <p class="lc-kicker">What children learn</p>
        <h2 class="lc-h2" id="lc-learn-h">Four divisions. One set of values.</h2>
        <p class="lc-lead"><?= e(implode(', ', array_slice($ACROSS, 0, -1))) ?> and <?= e(strtolower(end($ACROSS))) ?> run through every division.</p>
      </div>
      <ol class="lc-pillars">
<?php foreach ($DIVISIONS as $i => [$d, $t]): ?>
        <li><span class="lc-pillar-n">0<?= $i + 1 ?></span><h3><?= e($d) ?></h3><p><?= e($t) ?></p></li>
<?php endforeach; ?>
      </ol>
      <div class="lc-values">
        <p class="lc-kicker">The seven values</p>
        <ul><?php foreach ($VALUES as $v): ?><li><?= e($v) ?></li><?php endforeach; ?></ul>
        <p class="lc-note">We look for them in what children do, at their age, not in labels.</p>
      </div>
    </div>
  </section>

  <!-- ── The plan and the centres ───────────────────────────────────────── -->
  <section class="lc-sec lc-tint" id="year" aria-labelledby="lc-year-h">
    <div class="lc-wrap">
      <div class="lc-head">
        <p class="lc-kicker">The plan</p>
        <h2 class="lc-h2" id="lc-year-h">Ten centres. Thirteen months.</h2>
      </div>
      <div class="lc-two">
        <ol class="lc-road">
<?php foreach ($ROADMAP as $i => [$from, $to, $when, $what, $text]): $now = $i === $roadNow; ?>
          <li<?= $now ? ' class="is-now"' : '' ?>>
            <details<?= $now ? ' open' : '' ?> data-lc-acc="road">
              <summary><span class="lc-when"><?= e($when) ?></span><span class="lc-road-t"><?= e($what) ?><?php if ($now): ?> <span class="lc-now">Now</span><?php endif; ?></span></summary>
              <p><?= e($text) ?></p>
            </details>
          </li>
<?php endforeach; ?>
        </ol>
        <div class="lc-targets" id="centres" data-lc-scope>
          <div class="lc-targets-head">
            <h3 id="lc-targets-h">Targets for <?= e($LC['year']) ?></h3>
            <div class="lc-switch" role="group" aria-label="Show targets for" data-lc-switch hidden>
              <button type="button" aria-pressed="true" data-scope="all">All 10 centres</button>
              <button type="button" aria-pressed="false" data-scope="one">One centre</button>
            </div>
          </div>
          <dl class="lc-tiles" aria-labelledby="lc-targets-h" aria-live="polite">
<?php foreach ($CENTRES as [$m, $one, $all]): ?>
            <div><dt><?= e($m) ?></dt><dd><b data-all="<?= e($all) ?>" data-one="<?= e($one) ?>"><?= e($all) ?></b><small data-other-all="One centre: <?= e($one) ?>" data-other-one="All 10 centres: <?= e($all) ?>">One centre: <?= e($one) ?></small></dd></div>
<?php endforeach; ?>
          </dl>
          <p class="lc-note">A centre opens only when it has <?= e(strtolower(implode(', ', array_slice($READY, 0, -1)))) ?> and <?= e(strtolower(end($READY))) ?>.</p>
        </div>
      </div>
    </div>
  </section>

  <!-- ── Take part ──────────────────────────────────────────────────────── -->
  <section class="lc-sec" id="take-part" aria-labelledby="lc-part-h">
    <div class="lc-wrap">
      <div class="lc-head">
        <p class="lc-kicker">Take part</p>
        <h2 class="lc-h2" id="lc-part-h">Sponsor, volunteer or bring your school.</h2>
      </div>
      <div class="lc-ways">
        <div class="lc-card lc-way lc-way--wide">
          <p class="lc-kicker">Sponsor</p>
          <h3>Back a centre, a school or the network</h3>
          <fieldset class="lc-packages" data-lc-sponsor>
            <legend class="av-sr">Choose a sponsorship package</legend>
<?php foreach ($PACKAGES as $i => [$p, $amt, $what, $top]): ?>
            <label class="lc-pkg">
              <input type="radio" name="lc-pkg" value="<?= e($p . ' (' . $amt . ')') ?>"<?= $i === 2 ? ' checked' : '' ?>>
              <span class="lc-pkg-t"><b><?= e($p) ?></b><span><?= e($amt) ?></span></span>
              <span class="lc-pkg-d"><?= e($what) ?></span>
            </label>
<?php endforeach; ?>
          </fieldset>
          <a class="lc-btn lc-btn-red lc-btn-block" href="<?= e($mailto('LCASP 2027 sponsorship')) ?>" data-lc-sponsor-link data-mail="<?= e($LC['mail']) ?>">Ask about sponsorship</a>
          <p class="lc-note">Packages are indicative. Gifts in kind are welcome too, or <a href="<?= e($LC['give']) ?>">give any amount</a>.</p>
        </div>
        <div class="lc-card lc-way">
          <p class="lc-kicker">Volunteer</p>
          <h3>400 places across the network</h3>
          <p>Instruction, school outreach, mentorship, community mobilisation, logistics, media, technology and monitoring. Online or on site. Every volunteer is screened, trained and given a supervisor.</p>
          <a class="lc-btn lc-btn-blue lc-btn-block" href="<?= e($LC['volunteer']) ?>" target="_blank" rel="noopener">Volunteer with LCASP<span class="av-sr"> (opens in a new tab)</span></a>
        </div>
        <div class="lc-card lc-way">
          <p class="lc-kicker">Schools</p>
          <h3>Bring School Storm to your school</h3>
          <p>We visit 20 to 30 Lagos schools between April and June, and plan each visit with the school, with parents’ consent recorded and safeguarding in place.</p>
          <a class="lc-btn lc-btn-dark lc-btn-block" href="<?= e($mailto('LCASP 2027: invite School Storm to our school')) ?>">Invite School Storm</a>
        </div>
      </div>
    </div>
  </section>

  <!-- ── Money and accountability ───────────────────────────────────────── -->
  <section class="lc-sec lc-tint" id="money" aria-labelledby="lc-money-h">
    <div class="lc-wrap">
      <div class="lc-head">
        <p class="lc-kicker">Money and accountability</p>
        <h2 class="lc-h2" id="lc-money-h">₦20 million, every naira accounted for.</h2>
      </div>
      <ul class="lc-rules">
<?php foreach ($MONEY_RULES as $r): ?>
        <li><?= e($r) ?></li>
<?php endforeach; ?>
      </ul>
      <div class="lc-card lc-money" id="accountability" data-lc-tabs>
        <div class="lc-tabs" role="tablist" aria-label="Money and accountability" data-lc-tablist hidden>
          <button type="button" role="tab" id="lc-mt-0" aria-controls="lc-mp-0" aria-selected="true">Where it comes from</button>
          <button type="button" role="tab" id="lc-mt-1" aria-controls="lc-mp-1" aria-selected="false" tabindex="-1">Where it goes</button>
          <button type="button" role="tab" id="lc-mt-2" aria-controls="lc-mp-2" aria-selected="false" tabindex="-1">Who answers</button>
          <button type="button" role="tab" id="lc-mt-3" aria-controls="lc-mp-3" aria-selected="false" tabindex="-1">Risks</button>
        </div>
        <div class="lc-panel" id="lc-mp-0" data-lc-panel>
          <h3 class="lc-panel-h">Where it comes from</h3>
          <ul class="lc-bars">
<?php foreach ($SOURCES as [$src, $amt]): $v = (float) str_replace(['₦', 'm'], '', $amt); ?>
            <li><span class="lc-bar-l"><?= e($src) ?></span><span class="lc-bar"><i style="--w:<?= round($v / 7 * 100) ?>%"></i></span><b><?= e($amt) ?></b></li>
<?php endforeach; ?>
          </ul>
          <p class="lc-note">About ₦2m per centre. Gifts in kind count towards the goal but do not become cash we can spend.</p>
        </div>
        <div class="lc-panel" id="lc-mp-1" data-lc-panel>
          <h3 class="lc-panel-h">Where it goes</h3>
          <table class="lc-table">
            <caption class="av-sr">The 2027 working budget</caption>
            <tbody>
<?php foreach ($BUDGET as [$cat, $amt]): ?>
              <tr><th scope="row"><?= e($cat) ?></th><td><?= e($naira($amt)) ?></td></tr>
<?php endforeach; ?>
            </tbody>
            <tfoot><tr><th scope="row">Total</th><td><?= e($naira($budgetTotal)) ?></td></tr></tfoot>
          </table>
          <p class="lc-note">A working plan, revised as quotations come in. It is not yet a final, approved budget.</p>
        </div>
        <div class="lc-panel" id="lc-mp-2" data-lc-panel>
          <h3 class="lc-panel-h">Who answers</h3>
          <dl class="lc-pairs">
<?php foreach ($CHAIN as [$who, $what]): ?>
            <div><dt><?= e($who) ?></dt><dd><?= e($what) ?></dd></div>
<?php endforeach; ?>
          </dl>
          <p class="lc-note"><?= e(implode('. ', $REPORTING)) ?>.</p>
        </div>
        <div class="lc-panel" id="lc-mp-3" data-lc-panel>
          <h3 class="lc-panel-h">Risks, and what we will do</h3>
          <ul class="lc-risks">
<?php foreach ($RISKS as [$risk, $resp]): ?>
            <li><details data-lc-acc="risk"><summary><?= e($risk) ?></summary><p><?= e($resp) ?></p></details></li>
<?php endforeach; ?>
          </ul>
        </div>
      </div>
    </div>
  </section>

  <!-- ── Close: the gradient band ───────────────────────────────────────── -->
  <section class="lc-close">
    <div class="lc-wrap">
      <p class="lc-kicker">Street To Stardom · LCASP <?= e($LC['year']) ?></p>
      <h2>Help raise 3,000 children into leaders.</h2>
      <p class="lc-close-lede">Sponsor a centre, give your time, or bring LCASP to your school.</p>
      <div class="lc-btn-row">
        <a class="lc-btn lc-btn-white" href="#take-part">Take part</a>
        <a class="lc-btn lc-btn-ghost" href="<?= e($mailto('LCASP 2027')) ?>">Email <?= e($LC['mail']) ?></a>
      </div>
      <p class="lc-close-note">A programme of <a href="/projects/sts/">Street To Stardom</a>, an Afrovanguard project. Last year’s plan: <a href="/projects/sts/2026-LCASP-Document.pdf">LCASP 2026 (PDF)</a>.</p>
    </div>
  </section>
</main>
<script src="<?= e(av_asset('/lcasp/lcasp.js')) ?>" defer></script>
<?php render_footer(); ?>
