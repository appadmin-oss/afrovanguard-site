<?php
/**
 * coi/start/index.php — getting started in the Circle of Influence (COI).
 *
 * Public, and personal when signed in (ADR 0037): a signed-in member sees their
 * own first steps read from their records (lib/CoiOnboarding.php), with the next
 * one to do on top. Everybody sees how a circle works, the agenda as a timeline
 * and the safeguards.
 *
 * Facts come from the code that enforces them, never retyped:
 *   seats      Circles::size()
 *   agenda     CircleSessions::AGENDA (the same list the Calendar invite carries)
 *   minutes    CircleSessions::minutes()
 */
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/lib/bootstrap.php';
require_once AV_ROOT . '/lib/partials.php';

$canonical = rtrim(SITE_URL, '/') . '/coi/start/';
$seats = Circles::size();
$agenda = CircleSessions::AGENDA;
$agendaTotal = array_sum(array_column($agenda, 1));
$u = LmsAuth::user();
$uid = $u ? (int) $u['id'] : 0;
$plan = CoiOnboarding::forMember($uid);
if ($u) header('Cache-Control: private, no-store');   // personal: never in a shared cache

$nextStep = null;
foreach ($plan['steps'] as $s) if ($s['state'] === 'now' || $s['state'] === 'waiting') { $nextStep = $s; break; }

/* The circle drawn as it is paired: 1–2, 3–4, and an odd last member joins the last pair. */
$ring = [];
for ($i = 0; $i < $seats; $i++) {
    $a = -M_PI / 2 + 2 * M_PI * $i / $seats;
    $ring[] = [round(160 + 112 * cos($a), 1), round(160 + 112 * sin($a), 1)];
}
$pairs = [];
for ($i = 0; $i + 1 < $seats; $i += 2) $pairs[] = [$i, $i + 1];
if ($seats % 2 === 1 && $seats >= 3) { $pairs[] = [$seats - 1, $seats - 3]; $pairs[] = [$seats - 1, $seats - 2]; }

$faq = [
    ['Who can join a circle?', 'Any verified member. You see the open circles at your own level, in your own pool, that still have a seat.'],
    ['What if no circle has a seat?', 'Staff place members who are waiting, oldest first. A newly promoted Lead is given a new circle filled from members waiting, so you do not have to find one yourself.'],
    ['How much time does it take?', 'One ' . CircleSessions::minutes() . '-minute session a week, one commitment between sessions, and a short check-in on your partner\'s commitment.'],
    ['Does my Lead read my journal?', 'Only the entries you choose to share with your Lead. Private entries stay private, and staff see only the stories you mark as shareable.'],
    ['What counts towards my CPI?', 'Coming to sessions and keeping your commitments. A CPI of 500 out of 1,000 in a quarter earns that quarter\'s commitment certificate.'],
];

render_head([
    'title'     => 'Getting started in the Circle of Influence — Afrovanguard',
    'desc'      => 'What a Circle of Influence is, what your COI partner does, what happens in the weekly Influence Session, and your first steps.',
    'canonical' => $canonical,
    'css'       => ['/assets/site/coi-start.css'],
    'jsonld'    => [
        '@context' => 'https://schema.org',
        '@type'    => 'HowTo',
        'name'     => 'Getting started in a Circle of Influence',
        'url'      => $canonical,
        'description' => 'How a member joins a Circle of Influence at Afrovanguard: the circle, the COI partner, the weekly session and the safeguards.',
        'step'     => array_map(static fn($s, $i) => ['@type' => 'HowToStep', 'position' => $i + 1, 'name' => $s['title']], $plan['steps'], array_keys($plan['steps'])),
    ],
]);
render_nav('involved');
?>
<main id="main" tabindex="-1" class="cs">

  <header class="avh-mhero">
    <div class="avh-topo" data-avh-topo="light" data-seed="11" aria-hidden="true"></div>
    <div class="avh-mhero-in">
      <nav class="avh-mhero-crumbs" aria-label="Breadcrumb"><ol class="av-crumbs"><li><a href="/">Home</a><span aria-hidden="true">›</span></li><li><a href="/coi/">Circle of Influence</a><span aria-hidden="true">›</span></li><li><span aria-current="page">Getting started</span></li></ol></nav>
      <div class="avh-mhero-grid">
        <h1>Getting started in your Circle of Influence</h1>
        <div class="avh-mhero-side">
          <p>You grow inside a small circle: one Lead, up to <?= (int) $seats ?> Vanguards at your level, and a COI partner who checks in on you every week.</p>
          <div class="avh-mhero-btns">
<?php if ($u && $plan['complete']): ?>
            <a class="avh-mhero-btn" href="/coi/">Go to my circle</a>
<?php elseif ($u && $nextStep): ?>
            <a class="avh-mhero-btn" href="<?= e($nextStep['url']) ?>"><?= e($nextStep['action']) ?></a>
<?php else: ?>
            <a class="avh-mhero-btn" href="/login?next=/coi/start/" data-login-link>Sign in to start</a>
<?php endif; ?>
            <a class="avh-mhero-btn avh-mhero-btn--line" href="#why-h">Why join a circle</a>
          </div>
        </div>
      </div>
    </div>
  </header>

  <section class="cs-sec cs-why" aria-labelledby="why-h">
    <div class="cs-in">
      <p class="cs-kicker">Why join a circle</p>
      <h2 class="cs-h" id="why-h"><?= e(CoiCharter::OPENING) ?></h2>
      <p class="cs-lead">Ten things a circle gives you, and how it makes each one real.</p>
      <div class="cs-why-grid">
<?php foreach (CoiCharter::THEMES as $tk => [$tName, $tLine, $reasons]): ?>
        <article class="cs-why-col">
          <h3><span><?= e($tName) ?></span> <?= e($tLine) ?></h3>
          <ul>
<?php foreach ($reasons as [$rTitle, $rQuote, $rWhat, $rHow]): ?>
            <li><b><?= e($rTitle) ?></b><q><?= e($rQuote) ?></q><span><?= e($rWhat) ?></span><em>In your circle: <?= e($rHow) ?></em></li>
<?php endforeach; ?>
          </ul>
        </article>
<?php endforeach; ?>
      </div>
      <table class="cs-vs">
        <caption>Alone, and within a functional circle</caption>
        <thead><tr><th scope="col">Alone</th><th scope="col">Within a functional circle</th></tr></thead>
        <tbody>
<?php foreach (CoiCharter::COMPARE as [$alone, $within]): ?>          <tr><td><?= e($alone) ?></td><td><?= e($within) ?></td></tr>
<?php endforeach; ?>
        </tbody>
      </table>
      <div class="cs-principle">
        <h3>The principle</h3>
        <p><?= e(CoiCharter::NOT_THIS) ?> <b><?= e(CoiCharter::IS_THIS) ?></b></p>
        <p>Being in a circle guarantees none of this. It is earned through:</p>
        <ol>
<?php foreach (CoiCharter::EARNED_BY as [$eName, $eMeans]): ?>          <li><b><?= e($eName) ?></b>: <?= e($eMeans) ?></li>
<?php endforeach; ?>
        </ol>
        <p class="cs-come"><?= e(implode(' ', CoiCharter::COME_WITH)) ?></p>
        <p class="cs-motto"><?= e(CoiCharter::MOTTO) ?> <span><?= e(CoiCharter::CREED) ?></span></p>
      </div>
    </div>
  </section>

  <section class="cs-sec" aria-labelledby="steps-h">
    <div class="cs-in cs-steps-grid">
      <div>
        <p class="cs-kicker"><?= $u ? 'Your first month' : 'Your first month' ?></p>
        <h2 class="cs-h" id="steps-h"><?= $u ? ($plan['complete'] ? 'You are fully in' : 'Your next step') : 'The first ' . (int) $plan['total'] . ' steps' ?></h2>
<?php if ($u): ?>
        <div class="cs-progress" role="img" aria-label="<?= (int) $plan['done'] ?> of <?= (int) $plan['total'] ?> steps done">
          <svg viewBox="0 0 36 36" aria-hidden="true"><circle cx="18" cy="18" r="15.9" class="cs-progress-track"/><circle cx="18" cy="18" r="15.9" class="cs-progress-bar" style="stroke-dasharray:<?= round(100 * $plan['done'] / max(1, $plan['total'])) ?> 100"/></svg>
          <span><b><?= (int) $plan['done'] ?></b>/<?= (int) $plan['total'] ?></span>
        </div>
        <p class="cs-lead"><?= $plan['complete'] ? 'Every step is done. Keep coming each week, keep your commitments, and check in on your partner.' : 'Each step is read from your records, so it ticks itself when it is done.' ?></p>
<?php else: ?>
        <p class="cs-lead">Sign in and this list becomes yours: each step ticks itself as you do it.</p>
<?php endif; ?>
      </div>
      <ol class="cs-steps">
<?php foreach ($plan['steps'] as $i => $s): $st = $u ? $s['state'] : 'later'; ?>
        <li class="cs-step cs-step--<?= e($st) ?>"<?= $st === 'now' || $st === 'waiting' ? ' aria-current="step"' : '' ?>>
          <span class="cs-step-n" aria-hidden="true"><?= $st === 'done' ? '✓' : $i + 1 ?></span>
          <div class="cs-step-body">
            <h3><?= e($s['title']) ?><?php if ($u): ?> <span class="cs-tag"><?= e(['done' => 'Done', 'now' => 'Next', 'waiting' => 'Waiting for the Lead', 'later' => 'Later'][$st]) ?></span><?php endif; ?></h3>
            <p><?= e($s['detail']) ?></p>
<?php if ($u && ($st === 'now' || $st === 'waiting')): ?>
            <a class="cs-btn" href="<?= e($s['url']) ?>"><?= e($s['action']) ?></a>
<?php endif; ?>
          </div>
        </li>
<?php endforeach; ?>
      </ol>
    </div>
  </section>

  <section class="cs-sec cs-sec--tint" aria-labelledby="what-h">
    <div class="cs-in cs-two">
      <div>
        <p class="cs-kicker">How it works</p>
        <h2 class="cs-h" id="what-h">A circle of <?= (int) $seats + 1 ?></h2>
        <p class="cs-lead">One Circle Lead and up to <?= (int) $seats ?> Vanguards at the same level. The Lead mentors each member; the members hold each other to account.</p>
        <dl class="cs-defs">
          <div><dt>Your Circle Lead</dt><dd>An approved mentor at least one level above the circle. Runs the weekly session, marks the roll, helps you set each commitment and writes your quarterly report with you.</dd></div>
          <div><dt>Your COI partner</dt><dd>Paired in the order you joined: first with second, third with fourth<?= $seats % 2 ? ', and the last member makes a three with the pair before' : '' ?>. Your partner sees your open commitment and presses "I checked in". Only you can mark it done.</dd></div>
        </dl>
      </div>
      <figure class="cs-ring">
        <svg viewBox="0 0 320 320" role="img" aria-labelledby="ring-t ring-d">
          <title id="ring-t">A circle of <?= (int) $seats + 1 ?></title>
          <desc id="ring-d">The Lead in the middle, linked to each of <?= (int) $seats ?> Vanguards around them. Vanguards are joined to their COI partners.</desc>
<?php foreach ($ring as [$x, $y]): ?>          <line x1="160" y1="160" x2="<?= $x ?>" y2="<?= $y ?>" class="cs-ring-spoke"/>
<?php endforeach; foreach ($pairs as [$a, $b]): ?>          <line x1="<?= $ring[$a][0] ?>" y1="<?= $ring[$a][1] ?>" x2="<?= $ring[$b][0] ?>" y2="<?= $ring[$b][1] ?>" class="cs-ring-pair"/>
<?php endforeach; ?>
          <circle cx="160" cy="160" r="40" class="cs-ring-lead"/><text x="160" y="165" class="cs-ring-lt">Lead</text>
<?php foreach ($ring as $i => [$x, $y]): ?>          <circle cx="<?= $x ?>" cy="<?= $y ?>" r="24" class="cs-ring-v"/><text x="<?= $x ?>" y="<?= $y + 5 ?>" class="cs-ring-vt"><?= $i + 1 ?></text>
<?php endforeach; ?>
        </svg>
        <figcaption><span class="cs-key cs-key--pair"></span> COI partners <span class="cs-key cs-key--spoke"></span> Lead to member</figcaption>
      </figure>
    </div>
  </section>

  <section class="cs-sec" aria-labelledby="session-h">
    <div class="cs-in">
      <p class="cs-kicker">Every week</p>
      <h2 class="cs-h" id="session-h">The <?= (int) $agendaTotal ?>-minute Influence Session</h2>
      <p class="cs-lead">One session for the whole circle, on the same agenda every week. The invite your Lead sends carries it.</p>
      <div class="cs-bar" aria-hidden="true">
<?php foreach ($agenda as $i => [$part, $min]): ?>        <span class="cs-bar-seg cs-bar-seg--<?= $i % 7 ?>" style="flex:<?= (int) $min ?>"><?= (int) $min ?></span>
<?php endforeach; ?>
      </div>
      <ol class="cs-agenda">
<?php $at = 0; foreach ($agenda as $i => [$part, $min]): ?>
        <li><span class="cs-dot cs-bar-seg--<?= $i % 7 ?>" aria-hidden="true"></span><span class="cs-agenda-t"><?= e($part) ?></span><span class="cs-agenda-m"><?= (int) $min ?> min <small>(<?= $at ?>–<?= $at + (int) $min ?>)</small></span></li>
<?php $at += (int) $min; endforeach; ?>
      </ol>
      <p class="cs-note">You leave with one commitment, due the day before the next session. Coming to sessions and keeping commitments make up your CPI, out of 1,000; 500 in a quarter earns your commitment certificate.</p>
    </div>
  </section>

  <section class="cs-sec cs-sec--ink" aria-labelledby="safe-h">
    <div class="cs-in">
      <p class="cs-kicker">If it is not working</p>
      <h2 class="cs-h" id="safe-h">You are never stuck in a circle</h2>
      <div class="cs-cards">
        <article class="cs-card"><h3>Move privately</h3><p>Ask to move from the COI page without telling your Lead why. Staff handle it.</p></article>
        <article class="cs-card"><h3>Leave or pause</h3><p>Leave a circle at any time, or <a href="/portal/#membership">take a break</a> from your portal. Your history is kept.</p></article>
        <article class="cs-card"><h3>Something wrong?</h3><p>A worry about anyone's safety goes to the <a href="/safeguarding/">safeguarding desk</a>, never to your Lead. You can send it without your name.</p></article>
        <article class="cs-card"><h3>Rate your Lead</h3><p>Each session you can rate your Lead in confidence. They only ever see totals from three or more members.</p></article>
      </div>
    </div>
  </section>

  <section class="cs-sec" aria-labelledby="faq-h">
    <div class="cs-in cs-faq-in">
      <p class="cs-kicker">Questions</p>
      <h2 class="cs-h" id="faq-h">Before you join</h2>
<?php foreach ($faq as [$q, $a]): ?>
      <details class="cs-faq"><summary><?= e($q) ?></summary><p><?= e($a) ?></p></details>
<?php endforeach; ?>
<?php if ($u): ?>      <p class="cs-end"><a class="cs-btn" href="<?= e($nextStep['url'] ?? '/coi/') ?>"><?= e($nextStep['action'] ?? 'Go to my circle') ?></a></p>
<?php else: ?>      <p class="cs-end"><a class="cs-btn" href="/login?next=/coi/" data-login-link>Sign in to find your circle</a></p>
<?php endif; ?>
    </div>
  </section>

</main>
<?php render_footer(); ?>
