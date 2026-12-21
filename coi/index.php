<?php
/**
 * mentorship/index.php — the Afrovanguard mentor network hub.
 * Signed-in members find a Circle of Influence (a Lead, up to five members and
 * COI partners — ADR 0013), manage their mentorships, and (org
 * members) publish a mentor profile; approved mentors start and lead circles. SSR + a small inline JS
 * that drives /coi/api.php and reloads on success.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';
require_once AV_ROOT . '/lib/partials.php';
require_once AV_ROOT . '/lib/Mentorship.php';
require_once AV_ROOT . '/lib/Circles.php';

$u = LmsAuth::user();
/* P47: a visitor who is not signed in gets the public "Getting started" page
   (how a circle works, the five steps, a Sign in button), not a sign-in wall. */
if (!$u) { require AV_ROOT . '/coi/start/index.php'; return; }
MemberVisits::touch((int) $u['id'], 'coi');   // lib/MemberVisits.php
$canonical = rtrim(SITE_URL, '/') . '/coi/';

render_head([
    'title'     => 'Circles of Influence — Afrovanguard',
    'desc'      => 'Find a circle, meet your COI partner, and give back as a Circle Lead in the Afrovanguard network.',
    'canonical' => $canonical,
    'robots'    => 'noindex, nofollow',
    'css'       => ['/community/community.css'],
]);
render_nav('mentorship');


$isOrg     = LmsAuth::isOrgMember($u);
$isMentor  = Mentorship::isMentor((int) $u['id']);
$profile   = Mentorship::profile((int) $u['id']);
$asMentee  = Mentorship::myMentors((int) $u['id']);
/* A place in a circle is a mentorship with the Lead (ADR 0013). Show it in the
   circle card, not again under "Your mentors". */
$circleRel = null;
foreach ($asMentee as $k => $m) {
    if (($m['origin'] ?? '') === 'circle') { if ($m['status'] === 'active') $circleRel = $m; unset($asMentee[$k]); }
}
$myCircle  = Circles::mine((int) $u['id']);
/** A territory <select>: the member's own territories, or all ten if they have picked none (COI Phase 4). */
if (!function_exists('mn_territory_select')) {
function mn_territory_select(int $memberId, string $current, string $attrs): string
{
    $keys = InfluenceJournal::territoriesOf($memberId) ?: array_keys(InfluenceJournal::TERRITORIES);
    if ($current !== '' && !in_array($current, $keys, true)) $keys[] = $current;
    $h = '<select class="cs-tt" ' . $attrs . '><option value="">Territory…</option>';
    foreach ($keys as $k) $h .= '<option value="' . e($k) . '"' . ($k === $current ? ' selected' : '') . '>' . e(InfluenceJournal::label($k)) . '</option>';
    return $h . '</select>';
}
}
$mySession = $myCircle && $myCircle['my_status'] === 'active' ? CircleSessions::memberView((int) $u['id']) : null;
$ledCircles = Circles::led((int) $u['id']);
/* Influence Reports (COI Phase 5): the ones I write in, and the programme session a Lead can start them for. */
$myReports = InfluenceReports::forUser((int) $u['id']);
$repSession = null;
if ($ledCircles) {
    try {
        $pn = ProgrammeSessions::now();
        $repSession = $pn['current'];
        if (!$repSession) {
            foreach (array_reverse(ProgrammeSessions::forYear((int) date('Y'))) as $ps) { if ($ps['state'] === 'past') { $repSession = $ps; break; } }
        }
    } catch (Throwable $e) { $repSession = null; }
}
/* Lead feedback and concerns (COI Phase 6, ADR 0018). */
$inCircle = $myCircle && $myCircle['my_status'] === 'active';
$myFb = $inCircle ? LeadFeedback::mine((int) $u['id']) : ['can' => false];
$fbResults = $ledCircles ? LeadFeedback::forLead((int) $u['id']) : [];
/* The promotion path (COI Phase 7, ADR 0019): the journey, the Lead's nominations, reviews asked of this person. */
$journey = ($inCircle || $ledCircles) ? LeadershipPath::journey((int) $u['id']) : null;
$myNoms = $ledCircles ? LeadershipPath::byLead((int) $u['id']) : [];
$toReview = LeadershipPath::forReviewer((int) $u['id']);
$circles   = Circles::findFor((int) $u['id']);
$canLead   = $profile && (string) ($profile['approval'] ?? '') === 'approved';
/* Levels a Lead may open a circle for: at least the configured gap below them. */
$leadLevels = [];
if ($canLead) {
    $ladder = Levels::order();
    $mine = array_search(Levels::of((int) $u['id']), $ladder, true);
    if ($mine !== false) foreach ($ladder as $i => $code) if ($mine - $i >= Circles::leadGap()) $leadLevels[$code] = Levels::labelOf($code);
}
// A member's mentorship footprint across every pairing — real hours logged.
$myStats   = Mentorship::memberConsistency((int) $u['id']);
$myHours   = (float) ($myStats['hours'] ?? 0);
$hoursDisp = rtrim(rtrim(number_format($myHours, 1), '0'), '.');

/* The page's helpers. Guarded so the page can be rendered more than once in a
   process (the test suite renders it as several different people). */
if (!function_exists('mn_av')) {
/** A small avatar chip. */
function mn_av(array $m): string {
    return '<span class="cm-av" style="--c:#27607a;width:40px;height:40px;font-size:17px">' . e($m['initial']) . '</span>';
}

/** Render a small sessions list. */
function mn_sessions_html(array $sessions): string {
    if (!$sessions) return '';
    $attLabel = ['scheduled' => 'Scheduled', 'attended' => 'Attended', 'missed' => 'Missed', 'cancelled' => 'Cancelled'];
    $out = '<ul class="mn-sessions">';
    foreach ($sessions as $s) {
        $when = $s['when'] !== '' ? date('M j, g:ia', strtotime($s['when'] . ' UTC') ?: time()) : 'TBD';
        $att  = (string) ($s['attendance'] ?? 'scheduled');
        $meet = (string) ($s['meet_url'] ?? '');
        $tr   = (string) ($s['transcript_url'] ?? '');
        $dur  = (int) ($s['duration_min'] ?? 0);
        $durTxt = $att === 'attended' ? ' · ' . ($dur > 0 ? $dur : 60) . ' min' : ($dur > 0 && $att === 'scheduled' ? ' · ' . $dur . ' min' : '');
        $type = (string) ($s['type'] ?? 'checkin');
        $agenda = trim((string) ($s['notes'] ?? ''));
        $outcome = trim((string) ($s['outcome'] ?? ''));
        $out .= '<li class="mn-sess mn-sess--' . e($att) . '">';
        $out .= '<div class="mn-sess-row"><span class="mn-sess-title"><span class="mn-type">' . e(Mentorship::typeLabel($type)) . '</span> <b>' . e($s['title']) . '</b> · ' . e($when) . e($durTxt) . '</span>';
        $out .= '<span class="mn-att mn-att--' . e($att) . '">' . e($attLabel[$att] ?? $att) . '</span></div>';
        if ($agenda !== '')  $out .= '<p class="mn-sess-agenda"><b>Agenda:</b> ' . e($agenda) . '</p>';
        if ($outcome !== '') $out .= '<p class="mn-sess-outcome"><b>Outcome &amp; action items:</b> ' . e($outcome) . '</p>';
        $out .= '<div class="mn-sess-links">';
        if ($meet !== '') $out .= '<a class="mn-join" href="' . e($meet) . '" target="_blank" rel="noopener">▶ Join Meet</a>';
        if ($tr !== '')   $out .= '<a class="mn-transcript" href="' . e($tr) . '" target="_blank" rel="noopener">📄 Transcript</a>';
        $out .= '</div>';
        $out .= '</li>';
    }
    return $out . '</ul>';
}

/** The pairing's shared goals — the professional anchor for the relationship. */
function mn_goals_html(array $m): string {
    if (($m['status'] ?? '') !== 'active') return '';
    $g = trim((string) ($m['goals'] ?? ''));
    $id = (int) $m['id'];
    if ($g === '') return '';
    return '<div class="mn-goals"><span class="mn-goals-lbl">Goals</span><span class="mn-goals-txt">' . e($g) . '</span></div>';
}

function mn_consistency_html(array $c): string {
    if ((int) ($c['held'] ?? 0) <= 0) return '';
    $rate = (int) ($c['rate'] ?? 0);
    $streak = (int) ($c['streak'] ?? 0);
    $hours = (float) ($c['hours'] ?? 0);
    $hrTxt = $hours > 0 ? ' · ' . rtrim(rtrim(number_format($hours, 1), '0'), '.') . ' hr' . ($hours == 1.0 ? '' : 's') . ' logged' : '';
    return '<div class="mn-consist" title="Attendance & hours of past sessions">'
        . '<div class="mn-consist-bar"><span style="width:' . $rate . '%"></span></div>'
        . '<span class="mn-consist-txt">' . $rate . '% consistent · ' . (int) $c['attended'] . '/' . (int) $c['held'] . ' attended'
        . $hrTxt . ($streak > 1 ? ' · ' . $streak . '🔥' : '') . '</span></div>';
}
}
?>
<main id="main" tabindex="-1" class="cm mn"><div class="cm-wrap">
  <?php /* /coi/ wears the public site's chrome; a member who came from the portal needs the way back. */ ?>
  <p class="mn-back"><a href="/portal/#mentorship">← Back to my portal</a></p>
  <header class="cm-hero">
    <div class="cm-hero-txt">
      <span class="cm-online"><span class="cm-online-dot"></span>Circles of Influence</span>
      <h1>Circle of Influence (COI)</h1>
      <p>Every Vanguard grows inside a circle: a Lead one level up, up to <?= Circles::size() ?> members at your level, and a COI partner who keeps you to your word. <a href="/coi/start/">New here? Read how it works</a>.</p>
    </div>
<?php if ((int) ($myStats['held'] ?? 0) > 0): ?>
    <dl class="mn-stats" aria-label="Your COI at a glance">
      <div class="mn-stat"><dt><?= e($hoursDisp) ?></dt><dd>Hour<?= $myHours == 1.0 ? '' : 's' ?> logged</dd></div>
      <div class="mn-stat"><dt><?= (int) $myStats['attended'] ?></dt><dd>Sessions attended</dd></div>
<?php if ($myStats['rate'] !== null): ?>      <div class="mn-stat"><dt><?= (int) $myStats['rate'] ?>%</dt><dd>Consistency</dd></div>
<?php endif; ?>
    </dl>
<?php endif; ?>
  </header>

<?php
/* P47: onboarding is the first thing on the page until it is done. The steps and
   their states come from CoiOnboarding (ADR 0037); this only draws them. */
$coiPlan = CoiOnboarding::forMember((int) $u['id']);
$coiNext = array_values(array_filter($coiPlan['steps'], static fn($s) => in_array($s['state'], ['now', 'waiting'], true)))[0] ?? null;
if (!$coiPlan['complete']): ?>
  <section class="mn-next" aria-labelledby="mn-next-h">
    <div class="mn-next-top">
      <div>
        <p class="mn-next-k">Your first steps · <?= (int) $coiPlan['done'] ?> of <?= (int) $coiPlan['total'] ?> done</p>
        <h2 class="mn-next-h" id="mn-next-h"><?= $coiNext ? ($coiNext['state'] === 'waiting' ? 'Waiting: ' : 'Next: ') . e($coiNext['title']) : 'Your first steps' ?></h2>
<?php if ($coiNext): ?>        <p class="mn-next-d"><?= e($coiNext['detail']) ?></p>
<?php endif; ?>
      </div>
<?php if ($coiNext): ?>      <a class="cm-post-btn mn-next-btn" href="<?= e($coiNext['url']) ?>"><?= e($coiNext['action']) ?></a>
<?php endif; ?>
    </div>
    <ol class="mn-steps">
<?php foreach ($coiPlan['steps'] as $i => $st): ?>
      <li class="mn-step mn-step--<?= e($st['state']) ?>"<?= in_array($st['state'], ['now', 'waiting'], true) ? ' aria-current="step"' : '' ?>><span class="mn-step-n" aria-hidden="true"><?= $st['state'] === 'done' ? '✓' : $i + 1 ?></span><span class="mn-step-t"><?= e($st['title']) ?><span class="av-sr"> (<?= e(['done' => 'done', 'now' => 'next', 'waiting' => 'waiting', 'later' => 'later'][$st['state']] ?? $st['state']) ?>)</span></span></li>
<?php endforeach; ?>
    </ol>
  </section>
<?php endif; ?>

<?php
/* P47: a row of links to what is on this page, so nothing is found only by scrolling. */
$mnJump = [];
if ($myCircle) $mnJump[] = ['#my-circle', 'Your circle'];
foreach ($ledCircles as $lc) $mnJump[] = ['#circle-' . (int) $lc['id'], 'You lead: ' . $lc['name']];
if ($journey) $mnJump[] = ['#journey', 'Leadership journey'];
$mnJump[] = ['#find-a-circle', $inCircle ? 'Other circles' : 'Find a circle'];
$mnJump[] = ['/coi/network/', 'Network of circles'];
$mnJump[] = ['/coi/start/', 'How circles work'];
?>
  <nav class="mn-jump" aria-label="On this page">
<?php foreach ($mnJump as [$h, $l]): ?>    <a href="<?= e($h) ?>"><?= e($l) ?></a>
<?php endforeach; ?>  </nav>

  <div class="mn-cols">
    <section class="mn-main">
<?php if ($myCircle): ?>
      <!-- Your circle -->
      <div class="cm-card mn-card" id="my-circle">
        <h2 class="mn-h">Your circle<?php if ($myCircle['my_status'] === 'pending'): ?> <span class="mn-status mn-status--pending">Awaiting the Lead</span><?php endif; ?></h2>
        <p class="mn-sub"><b><?= e($myCircle['name']) ?></b> · Lead: <?= e($myCircle['lead_name']) ?> · <?= e($myCircle['level_label']) ?><?= $myCircle['meets'] !== '' ? ' · Meets ' . e($myCircle['meets']) : '' ?></p>
<?php $mnCyc = (int) (Circles::get((int) $myCircle['id'])['cycle_id'] ?? 0); $mnCycle = $mnCyc > 0 ? Cycles::find($mnCyc) : null;
      if ($mnCycle && $mnCycle['status'] !== 'closed'): ?>        <p class="mn-sub">Part of the Cycle of Influence <b><?= e($mnCycle['name']) ?></b> (<?= e($mnCycle['category_label']) ?>): <a href="/portal/#cycles">see the cycle and its other circles</a>.</p>
<?php endif; ?><?php if ($myCircle['about'] !== ''): ?>        <p class="mn-circle-about"><?= e($myCircle['about']) ?></p>
<?php endif; ?>
<?php if ($myCircle['my_status'] === 'active'): ?>
        <div class="mn-partner">
          <span class="mn-goals-lbl">COI partner<?= count($myCircle['partners']) > 1 ? 's' : '' ?></span>
<?php if ($myCircle['partners']): ?>
          <span class="mn-goals-txt"><?= e(implode(' and ', array_column($myCircle['partners'], 'name'))) ?></span>
<?php else: ?>
          <span class="mn-goals--empty">You'll be paired when the next member joins.</span>
<?php endif; ?>
        </div>
        <ul class="mn-members">
<?php foreach ($myCircle['members'] as $mm): ?>          <li><?= e($mm['name']) ?><?= $mm['id'] === (int) $u['id'] ? ' (you)' : '' ?></li>
<?php endforeach; ?>
        </ul>
<?php if ($mySession): ?>
        <div class="cs-member">
<?php if ($mySession['next']): $nx = $mySession['next']; ?>
          <div class="cs-next">
            <span class="cs-k">Next Influence Session</span>
            <b><?= e(CircleSessions::local($nx['scheduled_at'], 'l j M, g:ia')) ?></b> · <?= (int) $nx['duration_min'] ?> min
<?php if ($nx['subject'] !== ''): ?>            <p class="cs-subj">Subject of the week: <b><?= e($nx['subject']) ?></b><?= $nx['prompt'] !== '' ? '. ' . e($nx['prompt']) : '' ?></p>
<?php endif; ?>
<?php if ($nx['meet_url'] !== ''): ?>            <a class="mn-join" href="<?= e($nx['meet_url']) ?>" target="_blank" rel="noopener">Join the session</a>
<?php endif; ?>
          </div>
<?php else: ?>
          <p class="mn-sub cs-none">No session scheduled yet. Your Lead will set the next one.</p>
<?php endif; ?>
          <div class="cs-commits">
            <span class="cs-k">Your commitment</span>
<?php if ($mySession['mine']): foreach ($mySession['mine'] as $cm): ?>
            <p class="cs-commit"><b><?= e($cm['title']) ?></b> <span class="cs-due">due <?= e(date('D j M', strtotime($cm['due']))) ?></span>
<?php if ($cm['last_checkin']): ?>              <span class="cs-chk"><?= e($cm['last_checkin']['by']) ?> checked in</span>
<?php endif; ?>              <?= mn_territory_select((int) $u['id'], $cm['territory'], 'data-cm-tag="' . (int) $cm['id'] . '" aria-label="Territory of this commitment"') ?></p>
<?php endforeach; ?>
            <p class="cs-hint">Mark it kept, or say what got in the way, in <a href="/portal/#tasks">your portal</a>. Write how it went in <a href="/coi/journal/">your Influence Journal</a>.</p>
<?php else: ?>
            <p class="mn-sub">None open. After each session you leave with one, due before the next.</p>
<?php endif; ?>
          </div>
<?php foreach ($mySession['partners'] as $pt): ?>
          <div class="cs-commits">
            <span class="cs-k">Your partner <?= e($pt['name']) ?></span>
<?php if ($pt['commitments']): foreach ($pt['commitments'] as $pc): ?>
            <div class="cs-commit cs-commit--row"><span><b><?= e($pc['title']) ?></b> <span class="cs-due">due <?= e(date('D j M', strtotime($pc['due']))) ?></span></span>
<?php if ($pc['i_checked_in']): ?>              <span class="cs-chk">You checked in</span>
<?php else: ?>              <button class="cm-ask-btn mn-sm" data-cs-checkin="<?= (int) $pc['id'] ?>" data-name="<?= e($pt['name']) ?>">I checked in</button>
<?php endif; ?>
            </div>
<?php endforeach; else: ?>
            <p class="mn-sub">No open commitment this week.</p>
<?php endif; ?>
          </div>
<?php endforeach; ?>
          <p class="cs-journal"><a class="cm-ask-btn mn-sm" href="/coi/journal/">Your Influence Journal</a> <span class="mn-sub">Private unless you choose to share an entry with your Lead.</span></p>
        </div>
<?php endif; ?>
<?php if ($circleRel): ?>
<?= mn_goals_html($circleRel) ?>
<?= mn_consistency_html($circleRel['consistency'] ?? []) ?>
<?= mn_sessions_html($circleRel['sessions']) ?>
<?php endif; ?>
        <p class="mn-actions"><button class="cm-ask-btn mn-sm" data-circle-leave>Leave circle</button>
<?php if (Circles::openMoveRequest((int) $u['id'])): ?>          <span class="mn-have">Staff have your request to move</span>
<?php else: ?>          <button class="cm-ask-btn mn-sm" data-circle-move>Ask to move to another circle</button>
<?php endif; ?>        </p>
<?php else: ?>
        <p class="mn-actions"><button class="cm-ask-btn mn-sm" data-circle-leave data-pending="1">Withdraw request</button></p>
<?php endif; ?>
      </div>
<?php endif; ?>

<?php if ($myReports || ($ledCircles && $repSession)): ?>
      <!-- Influence Reports, written together (ADR 0017) -->
      <div class="cm-card mn-card" id="reports">
        <h2 class="mn-h">Influence Reports</h2>
        <p class="mn-sub">Written together each programme session: the member, their Lead and their partners.</p>
<?php foreach ($myReports as $rp): $rl = ['member' => 'Your report', 'lead' => 'Report for ' . $rp['member'], 'partner' => 'Add a partner note for ' . $rp['member']][$rp['role']];
      $rs = ['draft' => 'Being written', 'review' => 'In review', 'final' => 'Final'][$rp['status']] ?? $rp['status']; ?>
        <a class="mn-rep" href="/coi/report/?id=<?= (int) $rp['id'] ?>"><span><b><?= e($rl) ?></b> <span class="mn-sub"><?= e($rp['session']) ?></span></span><span class="mn-rep-st mn-rep-st--<?= e($rp['status']) ?>"><?= e($rp['role'] === 'partner' ? 'Open' : $rs) ?></span></a>
<?php endforeach; ?>
<?php if ($ledCircles && $repSession): foreach ($ledCircles as $lc): if (!$lc['members']) continue; ?>
        <p class="mn-actions"><button class="cm-ask-btn mn-sm" data-rep-start="<?= (int) $lc['id'] ?>" data-session="<?= e($repSession['session_id']) ?>">Start reports for <?= e($repSession['label']) ?><?= count($ledCircles) > 1 ? ' · ' . e($lc['name']) : '' ?></button></p>
<?php endforeach; endif; ?>
      </div>
<?php endif; ?>

<?php if ($journey): ?>
      <!-- My leadership journey: eight stages, each read from records (ADR 0019) -->
      <div class="cm-card mn-card" id="journey">
        <h2 class="mn-h">My leadership journey</h2>
        <p class="mn-sub">You are <?= e($journey['level_label']) ?><?= $journey['next'] ? '. Next: ' . e($journey['next_label']) : '' ?>. Every step is read from your records; nobody types it in.</p>
        <ol class="lp-steps">
<?php foreach ($journey['stages'] as $stg): ?>
          <li class="lp-step lp-step--<?= e($stg['state']) ?>"<?= $stg['state'] === 'current' ? ' aria-current="step"' : '' ?>>
            <span class="lp-dot" aria-hidden="true"><?= $stg['state'] === 'done' ? '✓' : (int) $stg['n'] ?></span>
            <div class="lp-body"><b><?= e($stg['label']) ?></b><span class="av-sr"> (<?= $stg['state'] === 'done' ? 'done' : ($stg['state'] === 'current' ? 'where you are now' : 'ahead') ?>)</span>
              <p><?= e($stg['shows']) ?></p>
<?php if ($stg['key'] === 'training' && !empty($stg['courses']) && $stg['state'] !== 'ahead'): ?>
              <ul class="lp-courses"><?php foreach ($stg['courses'] as $co): ?><li class="<?= $co['done'] ? 'is-done' : '' ?>"><?php if ($co['slug'] !== '' && !$co['done']): ?><a href="/academy/<?= e(rawurlencode($co['slug'])) ?>/"><?= e($co['title']) ?></a><?php else: ?><?= e($co['title']) ?><?php endif; ?><?= $co['done'] ? ' · finished' : '' ?></li><?php endforeach; ?></ul>
<?php endif; ?>
            </div>
          </li>
<?php endforeach; ?>
        </ol>
        <p class="mn-sub lp-foot">The framework's guides (two quarters, <?= LeadershipPath::GUIDE['attendance_pct'] ?>% attendance, <?= LeadershipPath::GUIDE['commitments_pct'] ?>% of commitments kept) help, but numbers alone never promote anyone.</p>
        <p class="mn-actions"><a class="cm-ask-btn mn-sm" href="/coi/network/">See the network of circles</a></p>
      </div>
<?php endif; ?>

<?php if ($toReview): ?>
      <!-- Nominations this person was asked to review independently (ADR 0019) -->
      <div class="cm-card mn-card" id="review-nominations">
        <h2 class="mn-h">Nominations for you to review <span class="mn-badge"><?= count($toReview) ?></span></h2>
        <p class="mn-sub">The committee chose you because you are outside this member's circle. Assess them in practice: watch them lead, talk with them, then write what you found. Only the committee reads your finding.</p>
<?php foreach ($toReview as $rv): $rf = $rv['facts']; ?>
        <form class="lp-review" data-lp-review="<?= (int) $rv['id'] ?>">
          <h3><?= e($rv['member']) ?> <span class="mn-sub">for <?= e($rv['to_label']) ?></span></h3>
          <p class="lp-quote"><b>Their Lead, <?= e($rv['lead']) ?>:</b> <?= nl2br(e($rv['statement'])) ?></p>
          <p class="mn-sub"><?= (int) $rf['reports'] ?> final report<?= $rf['reports'] === 1 ? '' : 's' ?> · attendance <?= $rf['attendance_pct'] === null ? 'not recorded' : (int) $rf['attendance_pct'] . '%' ?> · commitments kept <?= $rf['commitments_pct'] === null ? 'not recorded' : (int) $rf['commitments_pct'] . '%' ?></p>
          <div class="lf-opts" role="radiogroup" aria-label="Your verdict">
            <label class="lf-opt lf-opt--yes"><input type="radio" name="verdict" value="support" required><span>I support the nomination</span></label>
            <label class="lf-opt lf-opt--not_yet"><input type="radio" name="verdict" value="not_yet"><span>Not yet</span></label>
          </div>
          <label class="lf-c"><span>What you assessed, and what you found</span><textarea name="note" rows="4" minlength="<?= LeadershipPath::REVIEW_MIN ?>" maxlength="4000" required></textarea></label>
          <p class="mn-actions"><button class="cm-post-btn mn-primary" type="submit">Send your review</button> <span class="mn-formmsg" role="status"></span></p>
        </form>
<?php endforeach; ?>
      </div>
<?php endif; ?>

<?php if ($inCircle): ?>
      <!-- Confidential feedback on the Lead, and where to go when something is wrong (ADR 0018) -->
      <div class="cm-card mn-card" id="lead-feedback">
<?php if (!empty($myFb['can'])): ?>
        <h2 class="mn-h">How is your circle going?</h2>
        <p class="mn-sub">Confidential feedback on your Lead for <?= e($myFb['session']) ?>. Your Lead never sees who answered. After <?= e(date('j M', strtotime($myFb['closes_on']))) ?>, they see totals only, and only if <?= LeadFeedback::MIN_MEMBERS ?> or more members answered.</p>
        <form class="lf-form" data-lf-form>
<?php foreach (LeadFeedback::STATEMENTS as $k => $label): $cur = (string) ($myFb['answers'][$k] ?? ''); ?>
          <fieldset class="lf-q"><legend><?= e($label) ?></legend><div class="lf-opts">
<?php foreach (LeadFeedback::ANSWERS as $a => $al): ?>            <label class="lf-opt lf-opt--<?= e($a) ?>"><input type="radio" name="<?= e($k) ?>" value="<?= e($a) ?>"<?= $cur === $a ? ' checked' : '' ?> required><span><?= e($al) ?></span></label>
<?php endforeach; ?>          </div></fieldset>
<?php endforeach; ?>
          <label class="lf-c"><span>Anything you want your Lead to hear? <em>Optional. Staff check it cannot identify you before your Lead sees it.</em></span>
            <textarea name="comment" rows="3" maxlength="<?= LeadFeedback::MAX_COMMENT ?>"><?= e((string) $myFb['comment']) ?></textarea></label>
          <p class="mn-actions"><button class="cm-ask-btn mn-sm mn-primary" type="submit"><?= $myFb['given'] ? 'Update my feedback' : 'Send feedback' ?></button> <span class="mn-formmsg" aria-live="polite"><?= $myFb['given'] ? 'Sent. You can change it until ' . e(date('j M', strtotime($myFb['closes_on']))) . '.' : '' ?></span></p>
        </form>
<?php else: ?>
        <h2 class="mn-h">Something not right?</h2>
<?php endif; ?>
        <div class="lf-help" id="concern">
          <p><b>If something is wrong in your circle, you do not have to tell your Lead.</b></p>
          <ul>
            <li>A worry about anyone's safety, or about how an adult behaves: <button type="button" class="lf-link" data-lf-concern>tell the safeguarding desk</button>. Your Lead is named in it and can never read it. You can send it without your name.</li>
            <li>If the circle is not right for you: <button type="button" class="lf-link" data-circle-move>ask staff to move you</button>. Only staff see why.</li>
            <li>If you were given a sanction you think is wrong, appeal it from your portal. The Lead does not decide appeals.</li>
          </ul>
          <form class="lf-concern" data-lf-concern-form hidden>
            <label><span>What is it about?</span><select name="category" required><option value="">Choose…</option>
<?php foreach (Safeguarding::CATEGORIES as $ck => $cl): ?>              <option value="<?= e($ck) ?>"><?= e($cl) ?></option>
<?php endforeach; ?>            </select></label>
            <label><span>What happened?</span><textarea name="facts" rows="4" minlength="<?= Safeguarding::FACTS_MIN ?>" required></textarea></label>
            <label class="lf-chk"><input type="checkbox" name="anonymous" value="1"> Send it without my name</label>
            <p class="mn-actions"><button class="cm-ask-btn mn-sm mn-primary" type="submit">Send to the safeguarding desk</button> <span class="mn-formmsg" aria-live="polite"></span></p>
          </form>
        </div>
      </div>
<?php endif; ?>

<?php if ($fbResults): ?>
      <!-- Feedback from the Lead's circle: totals only, from 3 or more, after the window (ADR 0018) -->
      <div class="cm-card mn-card" id="feedback">
        <h2 class="mn-h">Feedback from your circle</h2>
        <p class="mn-sub">Confidential. You see totals only, never who answered, and only once at least <?= LeadFeedback::MIN_MEMBERS ?> members have answered.</p>
<?php foreach ($fbResults as $fr): ?>
        <div class="lf-res">
          <h3><?= e($fr['session']) ?></h3>
<?php if (!$fr['released']): ?>
          <p class="mn-sub"><?= $fr['why'] === 'collecting' ? 'Members can answer until ' . e(date('j M Y', strtotime($fr['closes_on']))) . '. Totals appear after that.' : 'Fewer than ' . LeadFeedback::MIN_MEMBERS . ' members answered, so nothing is shown. This keeps every answer anonymous.' ?></p>
<?php else: ?>
          <p class="mn-sub"><?= (int) $fr['count'] ?> members answered.</p>
<?php foreach ($fr['totals'] as $t): $n = max(1, $t['yes'] + $t['mostly'] + $t['not_yet']); ?>
          <div class="lf-bar"><span class="lf-bar-l"><?= e($t['label']) ?></span>
            <span class="lf-bar-t" role="img" aria-label="<?= (int) $t['yes'] ?> yes, <?= (int) $t['mostly'] ?> mostly, <?= (int) $t['not_yet'] ?> not yet"><i class="y" style="width:<?= round(100 * $t['yes'] / $n, 1) ?>%"></i><i class="m" style="width:<?= round(100 * $t['mostly'] / $n, 1) ?>%"></i><i class="n" style="width:<?= round(100 * $t['not_yet'] / $n, 1) ?>%"></i></span>
            <span class="lf-bar-n"><?= (int) $t['yes'] ?> yes · <?= (int) $t['mostly'] ?> mostly · <?= (int) $t['not_yet'] ?> not yet</span></div>
<?php endforeach; ?>
<?php if ($fr['comments']): ?>          <h4>What members want you to hear</h4>
<?php foreach ($fr['comments'] as $cm): ?>          <blockquote class="lf-q-c"><?= nl2br(e($cm)) ?></blockquote>
<?php endforeach; endif; ?>
<?php endif; ?>
        </div>
<?php endforeach; ?>
      </div>
<?php endif; ?>

<?php foreach ($ledCircles as $lc): ?>
      <!-- A circle this member leads -->
      <div class="cm-card mn-card" id="circle-<?= (int) $lc['id'] ?>">
        <h2 class="mn-h">You lead: <?= e($lc['name']) ?><?php if ($lc['requests']): ?> <span class="mn-badge"><?= count($lc['requests']) ?></span><?php endif; ?></h2>
        <p class="mn-sub"><?= e($lc['level_label']) ?> · <?= (int) $lc['taken'] ?>/<?= (int) $lc['size'] ?> members<?= $lc['meets'] !== '' ? ' · Meets ' . e($lc['meets']) : '' ?></p>
<?php foreach ($lc['requests'] as $rq): ?>
        <div class="mn-row">
          <div class="mn-row-bd"><b><?= e($rq['name']) ?></b> <span class="mn-status mn-status--pending">Asked to join</span>
<?php if ($rq['note'] !== ''): ?>            <p class="mn-msg">"<?= e($rq['note']) ?>"</p>
<?php endif; ?>
          </div>
          <div class="mn-row-ops">
            <button class="cm-post-btn mn-sm" data-circle-respond="<?= (int) $rq['row_id'] ?>" data-accept="1">Accept request</button>
            <button class="cm-ask-btn mn-sm" data-circle-respond="<?= (int) $rq['row_id'] ?>" data-accept="0">Decline request</button>
          </div>
        </div>
<?php endforeach; ?>
<?php if (!$lc['members']): ?>
        <p class="mn-empty">No members yet. Vanguards at <?= e($lc['level_label']) ?> in your pool can find this circle and ask to join.</p>
<?php else: ?>
        <ul class="mn-members mn-members--lead">
<?php $jShared = InfluenceJournal::sharedCounts((int) $u['id']); $onb = CoiOnboarding::progressFor(array_map(static fn($x) => (int) $x['id'], $lc['members'])); foreach ($lc['members'] as $mm): $ob = $onb[(int) $mm['id']] ?? null; ?>
          <li><span><?= e($mm['name']) ?><?php if ($ob && $ob['done'] < $ob['total']): ?> <span class="mn-onb" title="First steps: <?= (int) $ob['done'] ?> of <?= (int) $ob['total'] ?> done. Next: <?= e((string) $ob['next']) ?>">Getting started <?= (int) $ob['done'] ?>/<?= (int) $ob['total'] ?> · next: <?= e((string) $ob['next']) ?></span><?php endif; ?><?= $mm['pair_no'] > 0 ? ' <span class="mn-pairno">Pair ' . (int) $mm['pair_no'] . '</span>' : '' ?><?php if (!empty($jShared[$mm['id']])): ?> <a class="mn-jlink" href="/coi/journal/?member=<?= (int) $mm['id'] ?>">Journal (<?= (int) $jShared[$mm['id']] ?> shared)</a><?php endif; ?></span>
            <span class="lp-ops"><?php if (isset($myNoms[$mm['id']])): $mn = $myNoms[$mm['id']]; ?><span class="mn-status mn-status--pending">Nominated for <?= e($mn['to_level']) ?><?= $mn['status'] === 'forwarded' ? ' · with the committee' : ($mn['status'] === 'reviewed' ? ' · reviewer supports it' : ($mn['has_reviewer'] ? ' · being reviewed' : '')) ?></span><?php if ($mn['status'] !== 'forwarded'): ?> <button class="mn-chip" data-lp-withdraw="<?= (int) $mn['id'] ?>">Withdraw</button><?php endif; ?>
<?php elseif (LeadershipPath::whyCannotNominate((int) $u['id'], (int) $mm['id']) === null): ?><button class="mn-chip" data-lp-nominate="<?= (int) $mm['id'] ?>" data-name="<?= e($mm['name']) ?>">Nominate</button><?php endif; ?>
            <button class="mn-chip" data-circle-remove="<?= (int) $mm['id'] ?>" data-circle="<?= (int) $lc['id'] ?>">Remove member</button></span></li>
<?php endforeach; ?>
        </ul>
        <p class="mn-sub">Partners are paired in joining order.</p>
<?php $csList = CircleSessions::forCircle((int) $lc['id'], 4); $csNext = CircleSessions::next((int) $lc['id']);
      $csHeld = null; foreach ($csList as $x) { if ($x['past']) { $csHeld = $x; break; } } ?>
        <div class="cs-lead">
          <h3 class="cs-h">Influence Sessions</h3>
<?php if ($csNext): ?>
          <div class="cs-next">
            <span class="cs-k">Next session</span>
            <b><?= e(CircleSessions::local($csNext['scheduled_at'], 'l j M, g:ia')) ?></b> · <?= (int) $csNext['duration_min'] ?> min<?= $csNext['subject'] !== '' ? ' · ' . e($csNext['subject']) : '' ?>
<?php if ($csNext['meet_url'] !== ''): ?>            <a class="mn-join" href="<?= e($csNext['meet_url']) ?>" target="_blank" rel="noopener">Join</a>
<?php endif; ?>
            <button class="mn-chip" data-cs-cancel="<?= (int) $csNext['id'] ?>">Cancel session</button>
          </div>
<?php endif; ?>
<?php if ($csHeld): $miss = 0; foreach ($csHeld['members'] as $rm) if ($rm['attendance'] === 'attended' && !$rm['commitment']) $miss++; ?>
          <form class="cs-roll" data-cs-roll="<?= (int) $csHeld['id'] ?>">
            <p class="cs-k">Last session · <?= e(CircleSessions::local($csHeld['scheduled_at'], 'D j M')) ?><?= $csHeld['subject'] !== '' ? ' · ' . e($csHeld['subject']) : '' ?>
<?php if ($miss > 0): ?> <span class="mn-badge" title="Members who came and have no commitment yet"><?= $miss ?></span><?php endif; ?></p>
<?php foreach ($csHeld['members'] as $rm): ?>
            <div class="cs-rm">
              <span class="cs-rm-name"><?= e($rm['name']) ?></span>
              <span class="cs-seg" role="radiogroup" aria-label="Was <?= e($rm['name']) ?> there?">
                <label><input type="radio" name="a<?= (int) $rm['id'] ?>" value="attended"<?= $rm['attendance'] === 'attended' ? ' checked' : '' ?>><span>There</span></label>
                <label><input type="radio" name="a<?= (int) $rm['id'] ?>" value="missed"<?= $rm['attendance'] === 'missed' ? ' checked' : '' ?>><span>Not there</span></label>
              </span>
              <input class="cs-cm" type="text" maxlength="300" data-member="<?= (int) $rm['id'] ?>" placeholder="Their commitment for this week" value="<?= e($rm['commitment']['title'] ?? '') ?>"<?= ($rm['commitment']['status'] ?? 'open') !== 'open' ? ' disabled title="Already closed"' : '' ?>>
              <?= mn_territory_select((int) $rm['id'], (string) ($rm['commitment']['territory'] ?? ''), 'data-member-t="' . (int) $rm['id'] . '" aria-label="Territory of ' . e($rm['name']) . '\'s commitment"' . (($rm['commitment']['status'] ?? 'open') !== 'open' ? ' disabled' : '')) ?>
            </div>
<?php endforeach; ?>
            <button type="submit" class="cm-post-btn mn-sm">Save attendance and commitments</button>
            <p class="mn-formmsg"></p>
          </form>
<?php endif; ?>
          <details class="cs-sched"<?= !$csNext ? ' open' : '' ?>>
            <summary>Schedule the next session</summary>
            <form class="mn-form" data-cs-schedule="<?= (int) $lc['id'] ?>">
              <div class="mn-field-row">
                <label class="mn-field" style="flex:1"><span>Date and time</span><input type="datetime-local" name="when" required></label>
                <label class="mn-field mn-field--sm"><span>Minutes</span><input type="number" name="duration_min" min="15" max="240" value="<?= CircleSessions::minutes() ?>"></label>
              </div>
              <label class="mn-field"><span>Subject of the week</span><select name="subject_id"><option value="0">Choose later</option>
<?php foreach (CircleSessions::subjects() as $sj): ?>                <option value="<?= (int) $sj['id'] ?>"><?= e($sj['title']) ?></option>
<?php endforeach; ?></select></label>
              <label class="mn-field"><span>Ethical dilemma case (optional)</span><textarea name="dilemma" rows="2" maxlength="1000" placeholder="A short real-life case for the circle to discuss"></textarea></label>
              <label class="mn-field"><span>Meet link (optional; one is made for you when Google is connected)</span><input type="url" name="meet_url" placeholder="https://meet.google.com/…"></label>
              <button type="submit" class="cm-post-btn">Schedule session</button>
              <p class="mn-formmsg"></p>
            </form>
            <details class="cs-agenda"><summary>The 60-minute agenda</summary><ol>
<?php foreach (CircleSessions::AGENDA as [$ai, $am]): ?>              <li><?= e($ai) ?> <span><?= (int) $am ?> min</span></li>
<?php endforeach; ?>            </ol><p class="mn-sub">Every Vanguard leaves with one commitment, due before the next session.</p></details>
          </details>
        </div>
<?php endif; ?>
        <p class="mn-actions"><button class="cm-ask-btn mn-sm" data-circle-close="<?= (int) $lc['id'] ?>">Close circle</button></p>
      </div>
<?php endforeach; ?>

<?php if ($asMentee): ?>
      <div class="cm-card mn-card">
        <h2 class="mn-h">Your mentors</h2>
<?php foreach ($asMentee as $m): ?>
        <div class="mn-row">
          <?= mn_av($m) ?>
          <div class="mn-row-bd"><b><?= e($m['name']) ?></b>
            <span class="mn-status mn-status--<?= e($m['status']) ?>"><?= $m['status'] === 'pending' ? 'Awaiting reply' : 'Active' ?></span>
<?= mn_goals_html($m) ?>
<?= mn_consistency_html($m['consistency'] ?? []) ?>
<?= mn_sessions_html($m['sessions']) ?>
          </div>
          <div class="mn-row-ops"><?= $m['status'] === 'active' ? '<button class="cm-ask-btn mn-sm" data-end="' . (int) $m['id'] . '">End</button>' : '' ?></div>
        </div>
<?php endforeach; ?>
      </div>
<?php endif; ?>

<?php if ($isMentor): ?>
      <?php /* The route into the portal. Everything a mentor does now lives
               there; this page stays the mentee side and the directory. */ ?>
      <div class="cm-card mn-card">
        <h2 class="mn-h">Your mentees</h2>
        <p class="mn-sub">Your roster, sessions, values, check-ins and training are in the mentor portal.</p>
        <p><a class="cm-post-btn" href="/coi/mentor/">Open the mentor portal</a></p>
      </div>
<?php endif; ?>

      <!-- Find a circle -->
<?php
$mnLevel = Levels::labelOf(Levels::of((int) $u['id']));
$mnOpen = array_values(array_filter($circles, static fn($c) => $c['seats_left'] > 0 || $c['my_status'] !== ''));
$mnOthers = $inCircle ? [] : Circles::othersFor((int) $u['id']);
$mnCard = static function (array $c, string $foot): string {
    $h = '          <div class="mn-mentor" data-circle="' . (int) $c['id'] . '">' . "\n"
       . '            <div class="mn-mentor-head">' . mn_av($c) . '<div><b>' . e($c['name']) . '</b><span class="mn-mentor-line">Lead: ' . e($c['lead_name']) . ' · ' . (int) $c['taken'] . ' of ' . (int) $c['size'] . ' seats taken</span></div></div>' . "\n";
    if ($c['about'] !== '') $h .= '            <p class="mn-mentor-headline">' . e($c['about']) . '</p>' . "\n";
    if ($c['meets'] !== '') $h .= '            <span class="mn-mentor-line">Meets ' . e($c['meets']) . '</span>' . "\n";
    if ($c['focus']) { $h .= '            <div class="mn-tags">'; foreach (array_slice($c['focus'], 0, 4) as $t) $h .= '<span class="mn-tag">' . e($t) . '</span>'; $h .= '</div>' . "\n"; }
    return $h . $foot . '          </div>' . "\n";
};
?>
      <div class="cm-card mn-card" id="find-a-circle">
        <h2 class="mn-h"><?= $inCircle ? 'Other circles' : 'Find a circle' ?></h2>
        <p class="mn-sub">Your level is <b><?= e($mnLevel) ?></b>. You can join a circle for your level. Each has a Lead one level up and <?= Circles::size() ?> seats.</p>
<?php if ($inCircle && Circles::oneCircle()): ?>
        <p class="mn-empty">You're in <b><?= e($myCircle['name']) ?></b>. A Vanguard belongs to one circle at a time. To change, use "Ask to move to another circle" in your circle above.</p>
<?php elseif (!$circles): ?>
        <div class="mn-wait">
          <p><b>No circle for <?= e($mnLevel) ?> is open yet.</b> You don't have to keep checking: you are on the waiting list already. Staff place members who are waiting, oldest first, as soon as a circle for your level opens, and you get an email when you are placed.</p>
<?php if (($coiPlan['steps'][0]['state'] ?? '') !== 'done'): ?>          <p>Meanwhile, <a href="/portal/#membership">finish your profile</a> so your Lead knows who you are.</p>
<?php endif; ?>        </div>
<?php else: ?>
<?php if (!$mnOpen): ?>        <div class="mn-wait"><p><b>Every circle for <?= e($mnLevel) ?> is full right now.</b> You are on the waiting list: staff place members who are waiting, oldest first, and you get an email when you are placed.</p></div>
<?php endif; ?>
        <div class="mn-grid">
<?php foreach ($circles as $c):
    if ($c['my_status']) $foot = '            <span class="mn-have">' . ($c['my_status'] === 'active' ? 'Your circle' : 'Request sent. The Lead will reply.') . '</span>' . "\n";
    elseif ($c['seats_left'] <= 0) $foot = '            <span class="mn-have">Circle is full</span>' . "\n";
    elseif ($myCircle) $foot = '            <span class="mn-have">You already have a circle</span>' . "\n";
    else $foot = '            <span class="mn-open">Open to you · ' . (int) $c['seats_left'] . ' seat' . ($c['seats_left'] === 1 ? '' : 's') . ' left</span>' . "\n"
              . '            <button class="cm-post-btn mn-sm" data-circle-ask="' . (int) $c['id'] . '">Ask to join</button>' . "\n";
    echo $mnCard($c, $foot);
endforeach; ?>
        </div>
<?php endif; ?>
<?php if ($mnOthers): ?>
        <h3 class="mn-h3">Circles running for other levels</h3>
        <p class="mn-sub">You can't join these, but they show the circles that are running. When you move up a level, the circles for your new level open to you.</p>
        <div class="mn-grid mn-grid--quiet">
<?php foreach ($mnOthers as $c) echo $mnCard($c, '            <span class="mn-have">For ' . e($c['level_label']) . '</span>' . "\n"); ?>
        </div>
<?php endif; ?>
        <p class="mn-actions"><a class="cm-ask-btn mn-sm" href="/coi/network/">See the network of circles</a> <a class="cm-ask-btn mn-sm" href="/coi/start/">How circles work</a></p>
      </div>
    </section>

    <!-- Start a circle, become a mentor -->
    <aside class="mn-side">
<?php if ($canLead): ?>
      <div class="cm-card mn-card">
        <h2 class="mn-h">Start a circle</h2>
<?php if ($why = ($leadLevels ? Circles::whyCannotLead((int) $u['id'], (string) array_key_first($leadLevels)) : 'A Circle Lead must be at least ' . Circles::leadGap() . ' level above the members, and there is no level below yours yet.')): ?>
        <p class="mn-empty"><?= e($why) ?></p>
<?php else: ?>
        <p class="mn-sub">Lead up to <?= Circles::size() ?> Vanguards below your level. Members ask to join; you accept them, and the site pairs COI partners.</p>
        <form id="mnCircle" class="mn-form">
          <label class="mn-field"><span>Circle name</span><input name="name" maxlength="120" placeholder="e.g. Lagos Builders" required /></label>
          <label class="mn-field"><span>Members' level</span><select name="level" required><?php foreach (array_reverse($leadLevels, true) as $code => $label): ?><option value="<?= e($code) ?>"><?= e($label) ?></option><?php endforeach; ?></select></label>
          <label class="mn-field"><span>When it meets</span><input name="meets" maxlength="120" placeholder="e.g. Saturdays, 10am WAT" /></label>
          <label class="mn-field"><span>Focus areas (comma-separated)</span><input name="focus" maxlength="255" placeholder="leadership, civics" /></label>
          <label class="mn-field"><span>About this circle</span><textarea name="about" rows="3" maxlength="2000"></textarea></label>
          <button type="submit" class="cm-post-btn">Start circle</button>
          <p class="mn-formmsg" role="status" aria-live="polite"></p>
        </form>
<?php endif; ?>
      </div>
<?php endif; ?>
      <div class="cm-card mn-card mn-standard">
        <h2 class="mn-h">How a circle runs</h2>
        <p class="mn-sub">Every circle runs the same way.</p>
        <ol class="mn-std-list">
          <li><b>One Lead and up to <?= Circles::size() ?> members.</b> The Lead is one level above the circle; the members share a level.</li>
          <li><b>A <?= CircleSessions::minutes() ?>-minute session every week,</b> on the same agenda. Your Lead sends the invite.</li>
          <li><b>One commitment between sessions.</b> Your COI partner checks in on it; only you can mark it done.</li>
          <li><b>Your CPI counts sessions and commitments.</b> 500 of 1,000 in a quarter earns the commitment certificate.</li>
          <li><b>You are never stuck.</b> Ask to move privately, take a break or raise a concern at any time.</li>
        </ol>
        <p><a href="/coi/start/">The full guide</a></p>
      </div>
      <div class="cm-card mn-card" id="become">
        <h2 class="mn-h">Become a mentor</h2>
<?php if (!$isOrg): ?>
        <p class="mn-sub">Circle Leads are approved mentors, one level above their circle. Mentor profiles are published from an <strong>@<?= e(defined('AV_ORG_DOMAIN') ? AV_ORG_DOMAIN : 'afrovanguard.org.ng') ?></strong> account.</p>
        <p><a href="/coi/become-a-mentor/">How to become a mentor</a></p>
<?php else: ?>
        <p class="mn-sub"><?= $isMentor ? 'Update your mentor profile.' : 'Publish a profile. Once staff approve it, you can lead a circle.' ?></p>
        <form id="mnBecome" class="mn-form">
          <label class="mn-field"><span>Headline</span><input name="headline" maxlength="160" placeholder="e.g. Product & leadership mentor" value="<?= e((string) ($profile['headline'] ?? '')) ?>" required /></label>
          <label class="mn-field"><span>Focus areas (comma-separated)</span><input name="focus" maxlength="255" placeholder="leadership, tech, civics" value="<?= e((string) ($profile['focus'] ?? '')) ?>" /></label>
          <label class="mn-field"><span>About your mentoring</span><textarea name="bio" rows="4" maxlength="4000" placeholder="What you can help with, your background…"><?= e((string) ($profile['bio'] ?? '')) ?></textarea></label>
          <div class="mn-field-row">
            <label class="mn-field mn-field--sm"><span>Capacity</span><input name="capacity" type="number" min="1" max="50" value="<?= (int) ($profile['capacity'] ?? 3) ?>" /></label>
            <label class="mn-check"><input type="checkbox" name="accepting" <?= ($profile === null || (int) $profile['accepting'] === 1) ? 'checked' : '' ?> /> <span>Accepting requests</span></label>
          </div>
          <button type="submit" class="cm-post-btn"><?= $isMentor ? 'Save profile' : 'Become a mentor' ?></button>
          <p class="mn-formmsg" role="status" aria-live="polite"></p>
        </form>
<?php endif; ?>
      </div>
    </aside>
  </div>
</div></main>
<?php if ($ledCircles): ?>
<dialog class="lp-dialog" id="lpNominate" aria-labelledby="lpNomH">
  <form id="lpNominateForm" method="dialog">
    <h2 id="lpNomH">Nominate <span data-lp-name></span></h2>
    <p class="mn-sub">For the next level. An independent reviewer outside your circle assesses them, then the committee decides, two people. Their latest final Influence Report must say they are ready.</p>
    <input type="hidden" name="member_id" value="">
    <label class="lf-c"><span>Why are they ready? <em>What you have seen them do, for each value.</em></span>
      <textarea name="statement" rows="6" minlength="<?= LeadershipPath::STATEMENT_MIN ?>" maxlength="4000" required></textarea></label>
    <p class="mn-actions"><button class="cm-post-btn mn-primary" type="submit" value="send">Nominate</button> <button class="cm-ask-btn" type="submit" value="cancel" formnovalidate>Close without nominating</button> <span class="mn-formmsg" role="status"></span></p>
  </form>
</dialog>
<?php endif; ?>

<style>
  .mn-next { margin: 8px 0 18px; padding: 22px 24px; border-radius: 16px; background: #fff; border: 1px solid var(--line, #E5E7EB); box-shadow: 0 1px 2px rgba(17,24,39,.04); }
  .mn-next-top { display: flex; gap: 16px 24px; align-items: flex-start; justify-content: space-between; flex-wrap: wrap; }
  .mn-next-k { margin: 0 0 4px; font-size: 12px; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; color: var(--gold-text, #8A6A00); }
  .mn-next-h { margin: 0; font-family: var(--serif, Georgia, serif); font-weight: 400; font-size: clamp(1.35rem, 2.4vw, 1.75rem); line-height: 1.2; }
  .mn-next-d { margin: 6px 0 0; max-width: 60ch; color: var(--muted, #4B5563); }
  .mn-next-btn { flex: 0 0 auto; align-self: center; }
  .mn-steps { list-style: none; margin: 18px 0 0; padding: 0; display: grid; grid-template-columns: repeat(5, minmax(0, 1fr)); gap: 8px; counter-reset: none; }
  .mn-step { display: flex; align-items: center; gap: 8px; padding: 10px 12px; border-radius: 10px; background: #F9FAFB; font-size: 13.5px; line-height: 1.3; color: var(--muted, #4B5563); }
  .mn-step-n { flex: 0 0 26px; height: 26px; border-radius: 50%; display: inline-flex; align-items: center; justify-content: center; font-weight: 700; font-size: 12px; background: #E5E7EB; color: #374151; }
  .mn-step--done { color: #14532D; background: #F0FDF4; } .mn-step--done .mn-step-n { background: #16A34A; color: #fff; }
  .mn-step--now, .mn-step--waiting { color: var(--ink, #111827); background: var(--gold-soft, #FBF4E0); font-weight: 700; } .mn-step--now .mn-step-n, .mn-step--waiting .mn-step-n { background: var(--ink, #111827); color: #fff; }
  /* On a phone the five steps become a row of numbers; only the current step keeps its name on screen. */
  @media (max-width: 760px) {
    .mn-next { padding: 18px; } .mn-next-btn { width: 100%; text-align: center; }
    .mn-steps { grid-template-columns: repeat(5, minmax(0, 1fr)); gap: 6px; }
    .mn-step { justify-content: center; padding: 8px 4px; }
    .mn-step-t { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }
  }
  .mn-back { margin: 14px 0 0; font-size: 14px; font-weight: 600; }
  .mn-back a { color: var(--av-text-2, #454A56); text-decoration: none; }
  .mn-back a:hover { text-decoration: underline; }
  .mn-jump { display: flex; gap: 8px; overflow-x: auto; margin: 0 0 18px; padding: 2px 0 6px; scrollbar-width: thin; }
  .mn-jump a { flex: 0 0 auto; padding: 8px 14px; border-radius: 999px; border: 1px solid var(--line, #E5E7EB); background: #fff; color: var(--ink, #111827); font-size: 14px; font-weight: 600; text-decoration: none; white-space: nowrap; }
  .mn-jump a:hover { border-color: var(--ink, #111827); }
  .mn-wait { margin: 12px 0 4px; padding: 14px 16px; border-radius: 12px; background: var(--gold-soft, #FBF4E0); }
  .mn-wait p { margin: 0 0 6px; } .mn-wait p:last-child { margin: 0; }
  .mn-h3 { margin: 22px 0 4px; font-size: 1rem; }
  .mn-open { display: inline-block; margin: 6px 0; font-size: 13px; font-weight: 700; color: #15803D; }
  .mn-grid--quiet .mn-mentor { background: #F9FAFB; }
  .mn-actions { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 16px; }
  .mn-onboard { display: inline-flex; align-items: center; gap: 10px; margin-top: 14px; padding: 8px 16px 8px 8px; border-radius: 999px; background: var(--gold-soft, #FBF4E0); color: var(--ink, #111827); font-weight: 700; font-size: 14px; text-decoration: none; }
  .mn-onboard:hover { background: #F6E7B8; }
  .mn-onboard-n { display: inline-flex; align-items: center; justify-content: center; min-width: 40px; height: 28px; padding: 0 8px; border-radius: 999px; background: var(--ink, #111827); color: #fff; font-size: 12px; }
  .mn .cm-hero { padding-bottom: 18px; }
  .mn-cols { display: grid; grid-template-columns: minmax(0,1fr) 320px; gap: 24px; align-items: start; }
  .mn-main { display: flex; flex-direction: column; gap: 18px; }
  .mn-card { padding: 22px 22px 24px; }
  .mn-h { font-family: var(--font-heading); font-size: 22px; color: var(--ink); margin: 0 0 14px; display: flex; align-items: center; gap: 10px; }
  .mn-badge { background: var(--gold); color: #111827; font-family: var(--font-body); font-size: 12px; font-weight: 800; border-radius: 999px; padding: 1px 9px; }
  .mn-row { display: flex; align-items: center; gap: 12px; padding: 12px 0; border-bottom: 1px solid var(--divider); }
  .mn-row:last-child { border-bottom: none; }
  .mn-row--col { flex-direction: column; align-items: stretch; gap: 10px; }
  .mn-row-top { display: flex; align-items: center; gap: 12px; }
  .mn-row-bd { flex: 1; min-width: 0; } .mn-row-bd b { color: var(--ink); font-size: 14.5px; }
  .mn-msg { margin: 3px 0 0; font-size: 13px; color: var(--muted); font-style: italic; }
  .mn-row-ops { display: flex; gap: 8px; flex-shrink: 0; }
  .mn-sm { padding: 7px 14px !important; min-height: 36px !important; font-size: 12.5px !important; }
  .mn-status { font-size: 11px; font-weight: 800; letter-spacing: .04em; text-transform: uppercase; padding: 2px 8px; border-radius: 999px; margin-left: 8px; }
  .mn-status--active { background: rgba(26,138,63,.14); color: #1a8a3f; }
  .mn-status--pending { background: var(--gold-soft); color: var(--gold-deep); }
  .mn-sessions { list-style: none; margin: 10px 0 0; padding: 0; display: flex; flex-direction: column; gap: 8px; }
  .mn-sessions b { color: var(--ink); }
  .mn-sess { border: 1px solid var(--divider); border-radius: 12px; padding: 10px 12px; background: var(--surface); }
  .mn-sess--attended { border-left: 3px solid #1a8a3f; } .mn-sess--missed { border-left: 3px solid #c0392b; }
  .mn-sess--scheduled { border-left: 3px solid var(--gold); }
  .mn-sess-row { display: flex; align-items: center; justify-content: space-between; gap: 10px; }
  .mn-sess-title { font-size: 13px; color: var(--body); }
  .mn-att { font-size: 10px; font-weight: 800; letter-spacing: .04em; text-transform: uppercase; padding: 2px 8px; border-radius: 999px; white-space: nowrap; }
  .mn-att--scheduled { background: rgba(243,180,22,.16); color: var(--gold-deep); }
  .mn-att--attended { background: rgba(26,138,63,.14); color: #1a8a3f; }
  .mn-att--missed { background: rgba(192,57,43,.12); color: #c0392b; }
  .mn-att--cancelled { background: var(--surface-2); color: var(--muted); }
  .mn-sess-links { display: flex; gap: 10px; margin-top: 6px; flex-wrap: wrap; }
  .mn-sess-links a { font-size: 12px; font-weight: 700; text-decoration: none; }
  .mn-join { color: #fff; background: var(--gold); padding: 4px 12px; border-radius: 999px; }
  .mn-join:hover { filter: brightness(.96); } .mn-transcript { color: var(--link); align-self: center; }
  .mn-sess-ctl { display: flex; gap: 6px; margin-top: 8px; flex-wrap: wrap; }
  .mn-chip { font-size: 11px; font-weight: 700; padding: 4px 10px; border-radius: 999px; border: 1px solid var(--divider); background: var(--surface-2); color: var(--body); cursor: pointer; }
  .mn-chip:hover { border-color: var(--gold); color: var(--ink); }
  /* standardised session structure */
  .mn-type { display: inline-block; font-size: 10px; font-weight: 800; letter-spacing: .05em; text-transform: uppercase; color: var(--gold-deep); background: var(--gold-soft); padding: 2px 8px; border-radius: 999px; margin-right: 4px; vertical-align: middle; }
  .mn-sess-agenda, .mn-sess-outcome { font-size: 12.5px; line-height: 1.5; margin: 6px 0 0; color: var(--body); }
  .mn-sess-agenda b, .mn-sess-outcome b { color: var(--ink); }
  .mn-sess-outcome { padding: 8px 10px; background: var(--surface-2); border-radius: 8px; }
  /* goals (the professional anchor) */
  .mn-goals { display: flex; align-items: baseline; gap: 8px; flex-wrap: wrap; margin: 8px 0 2px; padding: 10px 12px; background: var(--surface-2); border-radius: 8px; }
  .mn-goals-lbl { font-size: 10px; font-weight: 800; letter-spacing: .08em; text-transform: uppercase; color: var(--gold-deep); }
  .mn-goals-txt { flex: 1; font-size: 13px; line-height: 1.5; color: var(--ink); font-weight: 600; }
  .mn-goals--empty { color: var(--muted); font-size: 12.5px; }
  .mn-goals-edit { margin-left: auto; font-size: 11px; font-weight: 700; color: var(--gold-deep); background: none; border: 0; cursor: pointer; padding: 0; }
  .mn-goals-edit:hover { text-decoration: underline; }
  /* the standard panel */
  .mn-standard .mn-std-list { margin: 10px 0 0; padding: 0 0 0 18px; display: flex; flex-direction: column; gap: 8px; }
  .mn-standard .mn-std-list li { font-size: 13px; line-height: 1.5; color: var(--body); }
  .mn-standard .mn-std-list b { color: var(--ink); }
  .mn-stats { display: flex; gap: 26px; flex-wrap: wrap; margin: 18px 0 0; padding: 0; }
  .mn-stat dt { font-family: var(--font-heading, 'Cormorant Garamond', Georgia, serif); font-weight: 700; font-size: 30px; line-height: 1; color: var(--ink); }
  .mn-stat dd { margin: 4px 0 0; font-size: 12px; font-weight: 700; letter-spacing: .04em; text-transform: uppercase; color: var(--muted); }
  .mn-consist { margin: 10px 0 2px; }
  .mn-consist-bar { height: 7px; border-radius: 999px; background: var(--surface-2); overflow: hidden; }
  .mn-consist-bar > span { display: block; height: 100%; background: linear-gradient(90deg, var(--gold), #1a8a3f); border-radius: 999px; }
  .mn-consist-txt { display: block; margin-top: 5px; font-size: 11.5px; font-weight: 600; color: var(--muted); }
  .mn-session-form input[type=url] { margin-top: 6px; }
  .mn-session-form { display: flex; gap: 8px; flex-wrap: wrap; align-items: center; }
  .mn-session-form input { border: 1px solid var(--divider); border-radius: 10px; padding: 8px 11px; font: inherit; font-size: 13px; background: var(--bg); color: var(--ink); }
  .mn-session-form input[name=title] { flex: 1; min-width: 160px; }
  .mn-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; }
  .mn-mentor { border: 1px solid var(--divider); border-radius: var(--radius-md); padding: 15px; display: flex; flex-direction: column; gap: 9px; }
  .mn-mentor-head { display: flex; align-items: center; gap: 10px; } .mn-mentor-head b { color: var(--ink); font-size: 14.5px; display: block; }
  .mn-mentor-line { font-size: 12px; color: var(--muted); }
  .mn-mentor-headline { font-size: 13.5px; color: var(--body); line-height: 1.5; margin: 0; flex: 1; }
  .mn-tags { display: flex; flex-wrap: wrap; gap: 6px; } .mn-tag { font-size: 11px; font-weight: 700; color: var(--gold-deep); background: var(--gold-soft); padding: 3px 9px; border-radius: 999px; }
  .mn-have { font-size: 12px; font-weight: 700; color: var(--muted); }
  .mn-form { display: flex; flex-direction: column; gap: 12px; } .mn-field { display: flex; flex-direction: column; gap: 5px; font-size: 13px; font-weight: 600; color: var(--ink); }
  .mn-field span { color: var(--muted); } .mn-field input, .mn-field textarea { border: 1px solid var(--divider); border-radius: 10px; padding: 10px 12px; font: inherit; font-size: 14px; background: var(--bg); color: var(--ink); }
  .mn-field-row { display: flex; gap: 14px; align-items: flex-end; } .mn-field--sm { width: 90px; } .mn-field--sm input { width: 100%; }
  .mn-check { display: flex; align-items: center; gap: 8px; font-size: 13px; color: var(--ink); } .mn-check input { width: auto; }
  .mn-sub { font-size: 13.5px; color: var(--muted); margin: -4px 0 4px; } .mn-empty { color: var(--muted); font-size: 14px; }
  .mn-formmsg { font-size: 13px; margin: 0; } .mn-formmsg.ok { color: #1a8a3f; } .mn-formmsg.err { color: #c0392b; }
  .mn-circle-about { font-size: 13.5px; color: var(--body); line-height: 1.5; margin: 0 0 10px; }
  .mn-partner { display: flex; align-items: baseline; gap: 8px; flex-wrap: wrap; margin: 6px 0 10px; padding: 10px 12px; background: var(--gold-soft); border-radius: 8px; }
  .mn-members { list-style: none; margin: 0 0 8px; padding: 0; display: flex; flex-wrap: wrap; gap: 6px; }
  .mn-members li { font-size: 13px; color: var(--ink); background: var(--surface-2); padding: 4px 10px; border-radius: 999px; }
  .mn-members--lead { flex-direction: column; } .mn-members--lead li { display: flex; justify-content: space-between; align-items: center; gap: 8px; border-radius: 10px; }
  .mn-onb { display: inline-block; margin-left: 6px; padding: 1px 8px; border-radius: 99px; font-size: 11px; font-weight: 600; background: var(--gold-soft, #fbf3dc); color: #5c4300; }
  .mn-pairno { font-size: 10px; font-weight: 800; text-transform: uppercase; color: var(--gold-deep); margin-left: 6px; }
  .mn-actions { margin: 12px 0 0; }
  .mn-field select { border: 1px solid var(--divider); border-radius: 10px; padding: 10px 12px; font: inherit; font-size: 14px; background: var(--bg); color: var(--ink); }
  .cs-member, .cs-lead { display: flex; flex-direction: column; gap: 10px; margin: 6px 0 4px; }
  .cs-lead { border-top: 1px solid var(--divider); padding-top: 14px; margin-top: 10px; }
  .cs-h { font-size: 15px; margin: 0; color: var(--ink); }
  .cs-k { display: block; font-size: 11px; font-weight: 800; letter-spacing: .06em; text-transform: uppercase; color: var(--muted); margin: 0 0 4px; }
  .cs-next { border: 1px solid var(--divider); border-left: 3px solid var(--gold-deep); border-radius: 10px; padding: 10px 12px; font-size: 13.5px; color: var(--ink); display: flex; flex-wrap: wrap; align-items: baseline; gap: 6px 10px; }
  .cs-next .mn-join { color: #1a1407; }
  .cs-next .cs-k { flex-basis: 100%; } .cs-subj { flex-basis: 100%; margin: 2px 0 0; font-size: 13px; color: var(--body); line-height: 1.5; }
  .cs-commits { background: var(--surface-2); border-radius: 10px; padding: 10px 12px; }
  .cs-tt { font: inherit; font-size: 12.5px; padding: 3px 6px; border: 1px solid var(--divider); border-radius: 8px; background: var(--surface, #fff); color: var(--ink); margin-left: 6px; }
  .lf-q { border: 0; padding: 10px 0; margin: 0; border-top: 1px solid var(--divider); } .lf-q legend { font-weight: 600; font-size: 14.5px; padding: 0 0 8px; color: var(--ink); }
  .lf-opts { display: flex; gap: 8px; flex-wrap: wrap; }
  .lf-opt { position: relative; } .lf-opt input { position: absolute; opacity: 0; inset: 0; cursor: pointer; }
  .lf-opt span { display: inline-block; padding: 7px 16px; border: 1px solid var(--divider); border-radius: 999px; font-size: 13.5px; font-weight: 600; transition: background .15s, border-color .15s; }
  .lf-opt input:focus-visible + span { outline: 2px solid var(--gold); outline-offset: 2px; }
  .lf-opt--yes input:checked + span { background: #e5f5ea; border-color: #1a6b38; color: #1a6b38; }
  .lf-opt--mostly input:checked + span { background: #fdf3dc; border-color: #b7791f; color: #7a4f0e; }
  .lf-opt--not_yet input:checked + span { background: #fbe6e3; border-color: #b03a2e; color: #8c2a20; }
  .lf-c { display: block; margin-top: 12px; } .lf-c span { display: block; font-weight: 600; font-size: 14px; margin-bottom: 6px; } .lf-c em { font-weight: 400; color: var(--muted, #666); font-style: normal; }
  .lf-c textarea, .lf-concern textarea, .lf-concern select { width: 100%; box-sizing: border-box; border: 1px solid var(--divider); border-radius: 10px; padding: 10px 12px; font: inherit; background: var(--surface, #fff); color: inherit; }
  .mn-primary { background: var(--ink); color: var(--paper, #fff); border-color: var(--ink); }
  .lf-help { margin-top: 16px; padding: 14px 16px; border-radius: 12px; background: var(--surface-2); font-size: 14px; line-height: 1.55; }
  .lf-help p { margin: 0 0 6px; } .lf-help ul { margin: 0; padding-left: 18px; } .lf-help li { margin: 4px 0; }
  .lf-link { background: none; border: 0; padding: 0; font: inherit; color: var(--gold-deep, #8a6510); text-decoration: underline; cursor: pointer; }
  .lf-concern { margin-top: 12px; display: grid; gap: 10px; } .lf-concern label span { display: block; font-weight: 600; margin-bottom: 4px; } .lf-chk { display: flex; gap: 8px; align-items: center; }
  .lf-res { padding: 12px 0; border-top: 1px solid var(--divider); } .lf-res h3 { margin: 0 0 4px; font-size: 15px; } .lf-res h4 { margin: 14px 0 6px; font-size: 14px; }
  .lf-bar { display: grid; grid-template-columns: minmax(0, 1.4fr) minmax(0, 1fr); gap: 4px 14px; align-items: center; padding: 8px 0; font-size: 13.5px; }
  .lf-bar-t { display: flex; height: 10px; border-radius: 999px; overflow: hidden; background: var(--surface-2); } .lf-bar-t i { display: block; height: 100%; }
  .lf-bar-t .y { background: #2f8f55; } .lf-bar-t .m { background: #e0a93a; } .lf-bar-t .n { background: #c0503f; }
  .lf-bar-n { grid-column: 2; font-size: 12px; color: var(--muted, #666); }
  .lp-steps { list-style: none; margin: 10px 0 0; padding: 0; position: relative; }
  .lp-step { display: grid; grid-template-columns: 30px minmax(0, 1fr); gap: 12px; position: relative; padding: 0 0 16px; }
  .lp-step:not(:last-child)::before { content: ''; position: absolute; left: 14px; top: 30px; bottom: 0; width: 2px; background: var(--divider); }
  .lp-step--done:not(:last-child)::before { background: var(--gold); }
  .lp-dot { width: 30px; height: 30px; border-radius: 50%; display: grid; place-items: center; font-size: 13px; font-weight: 800; border: 2px solid var(--divider); background: var(--bg); color: var(--muted); }
  .lp-step--done .lp-dot { background: var(--gold); border-color: var(--gold); color: #1a1407; }
  .lp-step--current .lp-dot { border-color: var(--gold-deep); color: var(--gold-deep); box-shadow: 0 0 0 4px var(--gold-soft); }
  .lp-body b { display: block; font-size: 14.5px; color: var(--ink); padding-top: 4px; } .lp-step--ahead .lp-body b { color: var(--muted); }
  .lp-body p { margin: 2px 0 0; font-size: 13.5px; color: var(--body); line-height: 1.5; } .lp-step--ahead .lp-body p { color: var(--muted); }
  .lp-courses { margin: 6px 0 0; padding-left: 18px; font-size: 13px; } .lp-courses .is-done { color: var(--muted); }
  .lp-foot { margin-top: 4px; }
  .lp-ops { display: inline-flex; flex-wrap: wrap; gap: 6px; align-items: center; justify-content: flex-end; }
  .lp-review { border-top: 1px solid var(--divider); padding: 14px 0 4px; } .lp-review h3 { margin: 0 0 6px; font-size: 15px; }
  .lp-quote { margin: 0 0 8px; padding: 10px 14px; border-left: 3px solid var(--gold); background: var(--surface-2); border-radius: 0 10px 10px 0; font-size: 14px; line-height: 1.5; }
  .lp-dialog { border: 0; border-radius: 16px; padding: 20px; width: min(520px, calc(100vw - 32px)); box-sizing: border-box; background: var(--bg); color: var(--ink); }
  .lp-dialog::backdrop { background: rgba(10, 14, 20, .45); } .lp-dialog h2 { margin: 0 0 6px; font-size: 18px; }
  .lp-dialog textarea { width: 100%; box-sizing: border-box; border: 1px solid var(--divider); border-radius: 10px; padding: 10px 12px; font: inherit; background: var(--surface, #fff); color: inherit; }
  .lf-q-c { margin: 8px 0; padding: 10px 14px; border-left: 3px solid var(--gold); background: var(--surface-2); border-radius: 0 10px 10px 0; font-size: 14px; }
  @media (max-width: 640px) { .lf-bar { grid-template-columns: 1fr; } .lf-bar-n { grid-column: 1; } }
  .mn-rep { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 12px 14px; border: 1px solid var(--divider); border-radius: 12px; text-decoration: none; color: var(--ink); margin-bottom: 8px; transition: border-color .15s; }
  .mn-rep:hover { border-color: var(--gold); } .mn-rep b { font-size: 14.5px; } .mn-rep .mn-sub { margin: 0 0 0 6px; }
  .mn-rep-st { font-size: 12px; font-weight: 700; padding: 3px 10px; border-radius: 999px; background: var(--surface-2); white-space: nowrap; }
  .mn-rep-st--review { background: #fdf0e1; color: #8a4b0b; } .mn-rep-st--final { background: #e5f5ea; color: #1a6b38; }
  .cs-journal { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; margin: 2px 0 0; }
  .mn-jlink { font-size: 12.5px; margin-left: 8px; }
  .cs-commit { margin: 0 0 4px; font-size: 13.5px; color: var(--ink); line-height: 1.45; }
  .cs-commit--row { display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap; }
  .cs-due { font-size: 12px; color: var(--muted); white-space: nowrap; }
  .cs-chk { font-size: 11.5px; font-weight: 700; color: #1a8a3f; white-space: nowrap; }
  .cs-hint { font-size: 12px; color: var(--muted); margin: 4px 0 0; }
  .cs-roll { display: flex; flex-direction: column; gap: 8px; }
  .cs-rm { display: grid; grid-template-columns: minmax(90px, 1fr) auto; gap: 6px 10px; align-items: center; padding: 8px 0; border-bottom: 1px solid var(--divider); }
  .cs-rm-name { font-size: 13.5px; font-weight: 600; color: var(--ink); }
  .cs-cm { grid-column: 1 / -1; border: 1px solid var(--divider); border-radius: 8px; padding: 8px 10px; font: inherit; font-size: 13px; background: var(--bg); color: var(--ink); }
  .cs-seg { display: inline-flex; border: 1px solid var(--divider); border-radius: 999px; overflow: hidden; }
  .cs-seg label { cursor: pointer; } .cs-seg input { position: absolute; opacity: 0; pointer-events: none; }
  .cs-seg span { display: block; padding: 5px 11px; font-size: 12px; font-weight: 700; color: var(--muted); }
  .cs-seg input:checked + span { background: var(--gold-soft); color: var(--gold-deep); }
  .cs-seg input:focus-visible + span { outline: 2px solid var(--gold-deep); outline-offset: -2px; }
  .cs-sched > summary, .cs-agenda > summary { cursor: pointer; font-size: 13.5px; font-weight: 700; color: var(--gold-deep); padding: 4px 0; }
  .cs-sched[open] > summary { margin-bottom: 10px; }
  .cs-agenda { margin-top: 10px; } .cs-agenda ol { margin: 6px 0; padding-left: 20px; font-size: 13px; color: var(--body); }
  .cs-agenda li { padding: 2px 0; } .cs-agenda li span { color: var(--muted); font-size: 12px; margin-left: 4px; }
  .mn-field textarea { resize: vertical; }
  @media (max-width: 900px) { .mn-cols { grid-template-columns: 1fr; } .mn-grid { grid-template-columns: 1fr; } }
</style>
<script>
(function () {
  'use strict';
  var API = '/coi/api.php';
  function post(action, payload) {
    return fetch(API + '?action=' + action, { method: 'POST', headers: { 'Content-Type': 'application/json' }, credentials: 'same-origin', body: JSON.stringify(payload || {}) })
      .then(function (r) { return r.json().catch(function () { return { ok: false, error: 'Server error.' }; }); });
  }
  function reloadSoon() { setTimeout(function () { location.reload(); }, 350); }

  /* Nominate a member (ADR 0019): a small dialog, so the Lead writes a real statement. */
  function lpOpen(mid, name) {
    var dlg = document.getElementById('lpNominate');
    if (!dlg) return;
    dlg.querySelector('[data-lp-name]').textContent = name;
    dlg.querySelector('[name=member_id]').value = mid;
    dlg.querySelector('textarea').value = '';
    dlg.querySelector('.mn-formmsg').textContent = '';
    dlg.showModal(); dlg.querySelector('textarea').focus();
  }
  document.addEventListener('submit', function (e) {
    var f = e.target;
    if (f.id === 'lpNominateForm') {
      e.preventDefault();
      if (e.submitter && e.submitter.value === 'cancel') { f.closest('dialog').close(); return; }
      var m = f.querySelector('.mn-formmsg'), b = f.querySelector('[type=submit][value=send]');
      b.disabled = true; m.className = 'mn-formmsg'; m.textContent = 'Sending…';
      post('lp_nominate', { member_id: +f.member_id.value, statement: f.statement.value }).then(function (d) {
        if (d.ok) { m.className = 'mn-formmsg ok'; m.textContent = 'Nominated. The committee names an independent reviewer next.'; reloadSoon(); }
        else { b.disabled = false; m.className = 'mn-formmsg err'; m.textContent = d.error || 'Could not send it.'; }
      });
      return;
    }
    if (f.hasAttribute('data-lp-review')) {
      e.preventDefault();
      var msg = f.querySelector('.mn-formmsg'), btn = f.querySelector('[type=submit]'), v = f.querySelector('[name=verdict]:checked');
      btn.disabled = true; msg.className = 'mn-formmsg'; msg.textContent = 'Sending…';
      post('lp_review', { id: +f.getAttribute('data-lp-review'), verdict: v ? v.value : '', note: f.note.value }).then(function (d) {
        if (d.ok) { msg.className = 'mn-formmsg ok'; msg.textContent = 'Thank you. The committee has your review.'; setTimeout(function () { f.remove(); }, 900); }
        else { btn.disabled = false; msg.className = 'mn-formmsg err'; msg.textContent = d.error || 'Could not send it.'; }
      });
    }
  });

  document.addEventListener('click', function (e) {
    var ask = e.target.closest('[data-circle-ask]');
    if (ask) {
      var why = prompt('Tell the Lead why you want to join (optional):') || '';
      ask.disabled = true; ask.textContent = 'Sending request…';
      post('circle_ask', { circle_id: +ask.getAttribute('data-circle-ask'), note: why }).then(function (d) {
        if (d.ok) { ask.textContent = 'Request sent'; reloadSoon(); }
        else { ask.disabled = false; ask.textContent = 'Ask to join'; alert(d.error || 'Could not send the request.'); }
      }); return;
    }
    var cr = e.target.closest('[data-circle-respond]');
    if (cr) {
      cr.disabled = true;
      post('circle_respond', { id: +cr.getAttribute('data-circle-respond'), accept: cr.getAttribute('data-accept') === '1' })
        .then(function (d) { if (d.ok) reloadSoon(); else { cr.disabled = false; alert(d.error || 'Could not answer the request.'); } });
      return;
    }
    var lv = e.target.closest('[data-circle-leave]');
    if (lv) {
      var pending = lv.hasAttribute('data-pending');
      if (!confirm(pending ? 'Withdraw your request to join?' : 'Leave this circle? Your Lead is told, and your partner is re-paired.')) return;
      var reason = pending ? '' : (prompt('Tell your Lead why you are leaving (optional):') || '');
      lv.disabled = true;
      post('circle_leave', { reason: reason }).then(function (d) { if (d.ok) reloadSoon(); else { lv.disabled = false; alert(d.error || 'Could not leave the circle.'); } });
      return;
    }
    var mvq = e.target.closest('[data-circle-move]');
    if (mvq) {
      var why = prompt('Why would you like another circle? Only staff read this. Your Lead is not told the reason. (optional)');
      if (why === null) return;
      mvq.disabled = true;
      post('circle_move_request', { reason: why }).then(function (d) {
        if (d.ok) mvq.outerHTML = '<span class="mn-have">Staff have your request to move</span>';
        else { mvq.disabled = false; alert(d.error || 'Could not send the request.'); }
      });
      return;
    }
    var nom = e.target.closest('[data-lp-nominate]');
    if (nom) { lpOpen(+nom.getAttribute('data-lp-nominate'), nom.getAttribute('data-name') || ''); return; }
    var wd = e.target.closest('[data-lp-withdraw]');
    if (wd) {
      if (!confirm('Withdraw this nomination? You can nominate them again later.')) return;
      wd.disabled = true;
      post('lp_withdraw', { id: +wd.getAttribute('data-lp-withdraw') }).then(function (d) { if (d.ok) reloadSoon(); else { wd.disabled = false; alert(d.error || 'Could not withdraw it.'); } });
      return;
    }
    var rm = e.target.closest('[data-circle-remove]');
    if (rm) {
      var r = prompt('Why are you removing this member? They will see this reason and can appeal it.');
      if (r === null) return;
      rm.disabled = true;
      post('circle_remove', { circle_id: +rm.getAttribute('data-circle'), member_id: +rm.getAttribute('data-circle-remove'), reason: r })
        .then(function (d) { if (d.ok) reloadSoon(); else { rm.disabled = false; alert(d.error || 'Could not remove the member.'); } });
      return;
    }
    var cl = e.target.closest('[data-circle-close]');
    if (cl) {
      if (!confirm('Close this circle? Every member\'s place ends and they are told.')) return;
      var cr2 = prompt('Tell the members why (optional):') || '';
      cl.disabled = true;
      post('circle_close', { circle_id: +cl.getAttribute('data-circle-close'), reason: cr2 })
        .then(function (d) { if (d.ok) reloadSoon(); else { cl.disabled = false; alert(d.error || 'Could not close the circle.'); } });
      return;
    }
  });

  document.addEventListener('submit', function (e) {
    if (e.target.id !== 'mnCircle') return;
    e.preventDefault();
    var f = e.target, msg = f.querySelector('.mn-formmsg');
    msg.textContent = 'Starting the circle…'; msg.className = 'mn-formmsg';
    post('circle_open', { name: f.name.value, level: f.level.value, meets: f.meets.value, focus: f.focus.value, about: f.about.value }).then(function (d) {
      if (d.ok) { msg.textContent = 'Circle started.'; msg.className = 'mn-formmsg ok'; reloadSoon(); }
      else { msg.textContent = d.error || 'Could not start the circle.'; msg.className = 'mn-formmsg err'; }
    });
  });

  document.addEventListener('click', function (e) {
    var req = e.target.closest('[data-request]');
    if (req) {
      var note = prompt('Add a short note for this mentor (optional):') || '';
      req.disabled = true; req.textContent = 'Requesting…';
      post('request', { mentor_id: +req.getAttribute('data-request'), message: note }).then(function (d) {
        if (d.ok) { req.textContent = 'Requested ✓'; reloadSoon(); }
        else { req.disabled = false; req.textContent = 'Request'; alert(d.error || 'Could not request.'); }
      }); return;
    }
    var resp = e.target.closest('[data-respond]');
    if (resp) {
      resp.disabled = true;
      post('respond', { id: +resp.getAttribute('data-respond'), accept: resp.getAttribute('data-accept') === '1' })
        .then(function (d) { if (d.ok) reloadSoon(); else { resp.disabled = false; alert(d.error || 'Failed.'); } });
      return;
    }
    var end = e.target.closest('[data-end]');
    if (end) {
      if (!confirm('End this COI pairing?')) return;
      end.disabled = true;
      post('end', { id: +end.getAttribute('data-end') }).then(function (d) { if (d.ok) reloadSoon(); else { end.disabled = false; alert(d.error || 'Failed.'); } });
      return;
    }
  });

  document.addEventListener('submit', function (e) {
    if (e.target.id === 'mnBecome') {
      e.preventDefault();
      var f = e.target, msg = f.querySelector('.mn-formmsg');
      msg.textContent = 'Saving…'; msg.className = 'mn-formmsg';
      post('become', {
        headline: f.headline.value, focus: f.focus.value, bio: f.bio.value,
        capacity: f.capacity.value, accepting: f.accepting.checked,
      }).then(function (d) {
        if (d.ok) { msg.textContent = 'Saved.'; msg.className = 'mn-formmsg ok'; reloadSoon(); }
        else { msg.textContent = d.error || 'Could not save.'; msg.className = 'mn-formmsg err'; }
      }).catch(function () { msg.textContent = 'Network error.'; msg.className = 'mn-formmsg err'; });
    }
  });

  /* ── Influence Sessions (lib/CircleSessions.php) ── */
  var TZ = 'Africa/Lagos';
  try { TZ = Intl.DateTimeFormat().resolvedOptions().timeZone || TZ; } catch (_) {}
  document.addEventListener('submit', function (e) {
    var sf = e.target.closest('[data-cs-schedule]');
    if (sf) {
      e.preventDefault();
      var msg = sf.querySelector('.mn-formmsg');
      msg.textContent = 'Scheduling…'; msg.className = 'mn-formmsg';
      post('cs_schedule', { circle_id: +sf.getAttribute('data-cs-schedule'), when: sf.when.value, tz: TZ, duration_min: +sf.duration_min.value,
        subject_id: +sf.subject_id.value, dilemma: sf.dilemma.value, meet_url: sf.meet_url.value }).then(function (d) {
        if (d.ok) { msg.textContent = 'Scheduled. Every member has been told.'; msg.className = 'mn-formmsg ok'; reloadSoon(); }
        else { msg.textContent = d.error || 'Could not schedule the session.'; msg.className = 'mn-formmsg err'; }
      }).catch(function () { msg.textContent = 'Network error.'; msg.className = 'mn-formmsg err'; });
      return;
    }
    var rf = e.target.closest('[data-cs-roll]');
    if (rf) {
      e.preventDefault();
      var id = +rf.getAttribute('data-cs-roll'), m2 = rf.querySelector('.mn-formmsg'), marks = {};
      rf.querySelectorAll('input[type=radio]:checked').forEach(function (r) { marks[r.name.slice(1)] = r.value; });
      var tsel = function (inp) { return rf.querySelector('[data-member-t="' + inp.getAttribute('data-member') + '"]'); };
      var tchanged = function (s) { return s && !s.disabled && !s.options[s.selectedIndex].defaultSelected; };
      var cms = [].slice.call(rf.querySelectorAll('.cs-cm')).filter(function (i) { return !i.disabled && i.value.trim() !== '' && (i.value !== i.defaultValue || tchanged(tsel(i))); });
      m2.textContent = 'Saving…'; m2.className = 'mn-formmsg';
      var first = Object.keys(marks).length ? post('cs_attendance', { id: id, marks: marks }) : Promise.resolve({ ok: true });
      first.then(function (d) {
        if (!d.ok) throw new Error(d.error || 'Could not save attendance.');
        return cms.reduce(function (p, inp) {
          var ts = tsel(inp), payload = { id: id, member_id: +inp.getAttribute('data-member'), title: inp.value };
          if (ts && !ts.disabled) payload.territory = ts.value;
          return p.then(function () { return post('cs_commit', payload).then(function (r) { if (!r.ok) throw new Error(r.error); }); });
        }, Promise.resolve());
      }).then(function () { m2.textContent = 'Saved.'; m2.className = 'mn-formmsg ok'; reloadSoon(); })
        .catch(function (err) { m2.textContent = err.message || 'Could not save.'; m2.className = 'mn-formmsg err'; });
    }
  });
  document.addEventListener('submit', function (e) {
    var lf = e.target.closest('[data-lf-form]'), cf = e.target.closest('[data-lf-concern-form]');
    if (!lf && !cf) return;
    e.preventDefault();
    var f = lf || cf, msg = f.querySelector('.mn-formmsg'), btn = f.querySelector('button[type=submit]');
    btn.disabled = true; msg.textContent = 'Sending…'; msg.className = 'mn-formmsg';
    var p;
    if (lf) {
      var answers = {};
      f.querySelectorAll('input[type=radio]:checked').forEach(function (r) { answers[r.name] = r.value; });
      p = post('lead_feedback_give', { answers: answers, comment: f.querySelector('textarea').value });
    } else {
      p = post('circle_concern', { category: f.querySelector('select').value, facts: f.querySelector('textarea').value, anonymous: f.querySelector('input[name=anonymous]').checked });
    }
    p.then(function (d) {
      btn.disabled = false;
      if (!d.ok) { msg.textContent = d.error || 'Could not send.'; msg.className = 'mn-formmsg err'; return; }
      if (lf) {
        msg.textContent = 'Thank you. Your Lead will never see who answered.'; msg.className = 'mn-formmsg ok'; btn.textContent = 'Update my feedback';
        if (d.safety_prompt) { var cfm = document.querySelector('[data-lf-concern-form]'); if (cfm) { cfm.hidden = false; document.getElementById('concern').scrollIntoView({ behavior: 'smooth', block: 'center' }); } }
      } else {
        f.innerHTML = '<p class="mn-formmsg ok">Sent to the safeguarding desk. Your case number is <b>' + (d.case_no || '') + '</b>. Keep it if you want to follow up. Your Lead cannot see it.</p>';
      }
    });
  });
  document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-lf-concern]');
    if (!b) return;
    var cfm = document.querySelector('[data-lf-concern-form]'); if (cfm) { cfm.hidden = false; cfm.querySelector('select').focus(); }
  });
  document.addEventListener('click', function (e) {
    var rs = e.target.closest('[data-rep-start]');
    if (!rs) return;
    rs.disabled = true;
    post('report_start', { circle_id: +rs.getAttribute('data-rep-start'), session_id: rs.getAttribute('data-session') }).then(function (d) {
      if (d.ok) { rs.textContent = d.opened ? 'Started ' + d.opened + ' report' + (d.opened === 1 ? '' : 's') + '. Members have been told.' : 'Every member already has a report.'; reloadSoon(); }
      else { rs.disabled = false; alert(d.error || 'Could not start the reports.'); }
    });
  });
  document.addEventListener('change', function (e) {
    var tg = e.target.closest('[data-cm-tag]');
    if (!tg) return;
    tg.disabled = true;
    post('commitment_tag', { commitment_id: +tg.getAttribute('data-cm-tag'), territory: tg.value }).then(function (d) {
      tg.disabled = false;
      if (!d.ok) { alert(d.error || 'Could not save the territory.'); tg.value = tg.querySelector('option[selected]') ? tg.querySelector('option[selected]').value : ''; }
      else { [].forEach.call(tg.options, function (o) { o.defaultSelected = o.selected; }); }
    });
  });
  document.addEventListener('click', function (e) {
    var ck = e.target.closest('[data-cs-checkin]');
    if (ck) {
      var note = prompt('How is ' + (ck.getAttribute('data-name') || 'your partner') + ' getting on? A short note (optional)');
      if (note === null) return;
      ck.disabled = true;
      post('cs_checkin', { commitment_id: +ck.getAttribute('data-cs-checkin'), note: note }).then(function (d) {
        if (d.ok) { ck.outerHTML = '<span class="cs-chk">You checked in</span>'; }
        else { ck.disabled = false; alert(d.error || 'Could not record the check-in.'); }
      });
      return;
    }
    var cx = e.target.closest('[data-cs-cancel]');
    if (cx) {
      if (!confirm('Cancel this session? Every member is told.')) return;
      cx.disabled = true;
      post('cs_cancel', { id: +cx.getAttribute('data-cs-cancel') }).then(function (d) { if (d.ok) reloadSoon(); else { cx.disabled = false; alert(d.error || 'Could not cancel.'); } });
    }
  });
})();
</script>
<?php render_footer();
