<?php
/**
 * coi/_hub.php — the Circle of Influence hub: everything a member does in COI,
 * drawn inside the portal's Circle of Influence view (portal/views/mentorship.php)
 * as four tab panels. It was /coi/, a page of its own in the public site's
 * chrome with no way back to the portal; /coi/ now sends a signed-in member here
 * (ADR 0095).
 *
 *   My circle   their circle, its sessions and commitments, feedback on the
 *               Lead and where to raise a concern, Influence Reports, the
 *               leadership journey, nominations they were asked to review
 *   Leading     the circles they lead, feedback from them, starting a circle
 *               (only for a Lead or an approved mentor)
 *   Mentors     their mentors, the way to the mentor portal, a mentor profile
 *   Find        circles for their level, others running, how a circle runs
 *
 * Reads $u when the caller has it (the portal, inside a closure of its own so
 * these names never meet the shell's: the shell has a $journey too), else the
 * signed-in member (the tests render this file directly). Sets $coiHubOut for
 * the portal view: which panels it drew and the facts its Overview reuses.
 * The panel ids (my-circle, journey, find-a-circle, circle-N, become …) are the
 * old /coi/ anchors, so a link to /coi/#journey lands on the same card.
 * Behaviour: coi/coi.js, scoped to [data-coi-hub]. Styles: coi/coi.css.
 */
declare(strict_types=1);
$u = $u ?? LmsAuth::user();
if (class_exists('Circles')) Circles::catchUpLater(); // places members even when the host's scheduled task does not run
if (!$u) { $coiHubOut = ['tabs' => []]; return; }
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
/* What a Lead may open a circle for: every level (ADR 0132), or one level at least the configured gap below them. */
$leadLevels = [];
if ($canLead) {
    $leadLevels[''] = 'Every level';
    $ladder = Levels::order();
    $mine = array_search(Levels::of((int) $u['id']), $ladder, true);
    if ($mine !== false) foreach ($ladder as $i => $code) if ($mine - $i >= Circles::leadGap()) $leadLevels[$code] = Levels::labelOf($code);
}
// A member's mentorship footprint across every pairing — real hours logged.
$myStats   = Mentorship::memberConsistency((int) $u['id']);
$myHours   = (float) ($myStats['hours'] ?? 0);
$hoursDisp = rtrim(rtrim(number_format($myHours, 1), '0'), '.');

/* The page's helpers. Guarded so the hub can be rendered more than once in a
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
$coiPlan = CoiOnboarding::forMember((int) $u['id']);
$coiLeadTab = $ledCircles || $canLead;
$coiHubOut = [
    'tabs'      => array_values(array_filter(['circle', $coiLeadTab ? 'lead' : '', 'mentors', 'find'])),
    'mine'      => $myCircle, 'led' => $ledCircles, 'plan' => $coiPlan, 'in_circle' => $inCircle,
    'is_mentor' => $isMentor, 'journey' => (bool) $journey, 'reports' => (bool) ($myReports || ($ledCircles && $repSession)),
    'lead_waiting' => array_sum(array_map(static fn($c) => count($c['requests'] ?? []), $ledCircles)),
    'to_review' => count($toReview),
];
?>
<div class="cm mn coi-hub" data-coi-hub>
  <section class="coi-panel" id="coi-circle" role="tabpanel" aria-labelledby="coiTab-circle" tabindex="-1" hidden>
<?php if ($myCircle): ?>
      <!-- Your circle -->
      <div class="cm-card mn-card" id="my-circle">
        <h2 class="mn-h">Your circle<?php if ($myCircle['my_status'] === 'pending'): ?> <span class="mn-status mn-status--pending">Awaiting the Lead</span><?php endif; ?></h2>
        <p class="mn-sub"><b><?= e($myCircle['name']) ?></b><?= e(implode('', array_map(static fn($x) => ' · ' . $x, array_filter([trim((string) $myCircle['lead_name']) !== '' ? 'Lead: ' . $myCircle['lead_name'] : '', (string) $myCircle['level'] !== '' ? (string) $myCircle['level_label'] : '', $myCircle['meets'] !== '' ? 'Meets ' . $myCircle['meets'] : ''])))) ?></p>
<?php $mnCyc = (int) (Circles::get((int) $myCircle['id'])['cycle_id'] ?? 0); $mnCycle = $mnCyc > 0 ? Cycles::find($mnCyc) : null;
      if ($mnCycle && $mnCycle['status'] !== 'closed'): ?>        <p class="mn-sub">Part of the Cycle of Influence <b><?= e($mnCycle['name']) ?></b> (<?= e($mnCycle['category_label']) ?>): <a href="#cycles">see the cycle and its other circles</a>.</p>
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
            <p class="cs-hint">Mark it kept, or say what got in the way, in <a href="#tasks">your portal</a>. Write how it went in <a href="/coi/journal/">your Influence Journal</a>.</p>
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

<?php $hubStand = Circles::standing((int) $u['id']); ?>
<?php if (!$myCircle && $hubStand['state'] === 'lead'): $hl = $hubStand['led'][0]; ?>
      <div class="cm-card mn-card" id="my-circle">
        <h2 class="mn-h">Your circle: <?= e($hl['name']) ?></h2>
        <p class="mn-sub">You lead it · <?= count($hl['members']) ?>/<?= Circles::size() ?> members<?= $hl['meets'] !== '' ? ' · Meets ' . e($hl['meets']) : '' ?></p>
        <p class="mn-actions"><a class="cm-post-btn mn-sm" href="#circle-<?= (int) $hl['id'] ?>">Manage my circle</a></p>
<?php if ($hubStand['top']): ?>
        <p class="mn-sub">Nobody is above your level, so you lead: you can open circles at any level below yours.</p>
<?php elseif ($hubStand['needs_above']): ?>
        <p class="mn-sub">A Lead keeps growing under someone further on (the Rule of Continuity). When a circle led from a level above has a seat, <a href="#find-a-circle">ask to join it</a>.</p>
<?php endif; ?>
      </div>
<?php elseif (!$myCircle): ?>
      <div class="cm-card mn-card" id="my-circle">
        <h2 class="mn-h">Your circle</h2>
<?php $np = Circles::notPlaced((int) $u['id']); ?>
        <p class="mn-empty"><?= e($np['text']) ?></p>
        <p class="mn-actions"><a class="cm-post-btn mn-sm" href="#find-a-circle"><?= e($np['label']) ?></a></p>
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

<?php if (class_exists('CircleBoard') && CircleBoard::circleFor((int) $u['id']) > 0): /* the circle's own board between sessions (ADR 0098) */ ?>
      <div class="cm-card mn-card cb" id="circle-board" data-circle-board data-csrf="<?= e(av_csrf_token()) ?>">
        <h2 class="mn-h">Your circle’s board</h2>
        <p class="mn-sub">Only your circle sees this: its members and its Lead. Between sessions, ask for support, pass on an opportunity or share what you have learned.</p>
        <form class="cb-form" data-cb-form>
          <fieldset class="cb-kinds"><legend class="avn-sr">What kind of post</legend>
<?php $cbFirst = true; foreach (CircleBoard::KINDS as $cbK => [$cbBtn]): ?>            <label class="cb-kind"><input type="radio" name="kind" value="<?= e($cbK) ?>"<?= $cbFirst ? ' checked' : '' ?>><span><?= e($cbBtn) ?></span></label>
<?php $cbFirst = false; endforeach; ?>
          </fieldset>
          <label class="cb-text"><span class="avn-sr">Your post</span><textarea name="body" rows="3" maxlength="<?= CircleBoard::MAX ?>" required placeholder="What do you need, what have you found, or what did you learn?"></textarea></label>
          <div class="cb-row"><button type="submit" class="cm-post-btn mn-primary">Post to my circle</button><span class="cb-msg" role="status" aria-live="polite"></span></div>
        </form>
        <ul class="cb-list" data-cb-list></ul>
        <p class="mn-sub cb-foot">Something wrong in your circle? <a href="#concern">Raise a concern</a>: it goes to the safeguarding desk, not to your Lead.</p>
      </div>
<?php endif; ?>
  </section>

<?php if ($coiLeadTab): ?>
  <section class="coi-panel" id="coi-lead" role="tabpanel" aria-labelledby="coiTab-lead" tabindex="-1" hidden>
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
        <p class="mn-empty">No members yet. <?= e($lc['who_may_join']) ?> can find this circle and ask to join.</p>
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

<?php if ($canLead && !Circles::generational()): ?>
      <div class="cm-card mn-card">
        <h2 class="mn-h">Start a circle</h2>
<?php if ($why = Circles::whyCannotLead((int) $u['id'], '')): ?>
        <p class="mn-empty"><?= e($why) ?></p>
<?php else: ?>
        <p class="mn-sub">Lead up to <?= Circles::size() ?> Vanguards. Members ask to join; you accept them, and the site pairs COI partners.</p>
        <form id="mnCircle" class="mn-form">
          <label class="mn-field"><span>Circle name</span><input name="name" maxlength="120" placeholder="e.g. Lagos Builders" required /></label>
          <label class="mn-field"><span>Who may join</span><select name="level"><?php foreach ($leadLevels as $code => $label): ?><option value="<?= e($code) ?>"><?= e($label) ?></option><?php endforeach; ?></select></label>
          <label class="mn-field"><span>When it meets</span><input name="meets" maxlength="120" placeholder="e.g. Saturdays, 10am WAT" /></label>
          <label class="mn-field"><span>Focus areas (comma-separated)</span><input name="focus" maxlength="255" placeholder="leadership, civics" /></label>
          <label class="mn-field"><span>About this circle</span><textarea name="about" rows="3" maxlength="2000"></textarea></label>
          <button type="submit" class="cm-post-btn">Start circle</button>
          <p class="mn-formmsg" role="status" aria-live="polite"></p>
        </form>
<?php endif; ?>
      </div>
<?php endif; ?>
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

  </section>
<?php endif; ?>

  <section class="coi-panel" id="coi-mentors" role="tabpanel" aria-labelledby="coiTab-mentors" tabindex="-1" hidden>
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
  </section>

  <section class="coi-panel" id="coi-find" role="tabpanel" aria-labelledby="coiTab-find" tabindex="-1" hidden>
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
        <p class="mn-sub">Your level is <b><?= e($mnLevel) ?></b>.<?php if (!$hubStand['top'] && !Circles::generational()): ?> You can join any circle open to you. Each has a Lead and <?= Circles::size() ?> seats.<?php endif; ?></p>
<?php if (Circles::generational() && !$inCircle && Circles::isPatron((int) $u['id'])): ?>
        <p class="mn-empty">As a patron, you stand outside the circles: the site does not place you in one. You can still see the network of circles.</p>
<?php elseif (Circles::generational() && !$inCircle): ?>
        <div class="mn-wait"><p><b><?= e(Circles::waitLine()) ?></b> Every member belongs to a circle. You don't need to ask. Once you are in, you go on to lead the next generation, a circle of your own.</p></div>
<?php elseif ($hubStand['top'] && !$inCircle): ?>
        <p class="mn-empty">Nobody is above your level, so no circle can be led for it: you lead circles, at any level below yours. <?= $hubStand['led'] ? 'Your circle is ' . e($hubStand['led'][0]['name']) . '.' : 'Open a circle under Leading.' ?></p>
<?php elseif ($inCircle && Circles::oneCircle()): ?>
        <p class="mn-empty">You're in <b><?= e($myCircle['name']) ?></b>. A Vanguard belongs to one circle at a time. To change, use "Ask to move to another circle" under My circle.</p>
<?php elseif (!$circles && $hubStand['state'] === 'lead'): ?>
        <p class="mn-empty">No circle open to you has a seat yet. You lead <?= e($hubStand['led'][0]['name']) ?> meanwhile; when one opens, it shows here.</p>
<?php elseif (!$circles): ?>
        <div class="mn-wait">
          <p><b>No circle open to you has a seat yet.</b> You don't have to keep checking: you are on the waiting list already. Staff place members who are waiting, oldest first, as soon as a circle for your level opens, and you get an email when you are placed.</p>
<?php if (($coiPlan['steps'][0]['state'] ?? '') !== 'done'): ?>          <p>Meanwhile, <a href="#membership">finish your profile</a> so your Lead knows who you are.</p>
<?php endif; ?>        </div>
<?php else: ?>
<?php if (!$mnOpen): ?>        <div class="mn-wait"><p><b>Every circle open to you is full right now.</b> You are on the waiting list: staff place members who are waiting, oldest first, and you get an email when you are placed.</p></div>
<?php endif; ?>
        <div class="mn-grid">
<?php foreach ($circles as $c):
    if ($c['my_status']) $foot = '            <span class="mn-have">' . ($c['my_status'] === 'active' ? 'Your circle' : 'Request sent. The Lead will reply.') . '</span>' . "\n";
    elseif ($c['seats_left'] <= 0) $foot = '            <span class="mn-have">Circle is full</span>' . "\n";
    elseif ($myCircle) $foot = '            <span class="mn-have">You already have a circle</span>' . "\n";
    elseif (Circles::generational()) $foot = '            <span class="mn-have">' . (int) $c['seats_left'] . ' seat' . ($c['seats_left'] === 1 ? '' : 's') . ' left. The site fills it.</span>' . "\n";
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
      <div class="cm-card mn-card mn-standard">
        <h2 class="mn-h">How a circle runs</h2>
        <p class="mn-sub">Every circle runs the same way.</p>
        <ol class="mn-std-list">
<?php if (Circles::generational()): ?>
          <li><b>One Lead and up to <?= Circles::size() ?> members.</b> The site forms circles and places everyone. When a circle is full, the next five go to a new circle led by one of its members: every member leads the next generation.</li>
          <li><b>At least two <?= CircleSessions::minutes() ?>-minute sessions a month,</b> on the same agenda, held and recorded on this page. Your Lead sends the invite. A Lead who holds none for <?= Circles::missedLimit() ?> half-months in a row hands the circle to its most consistent member.</li>
<?php else: ?>
          <li><b>One Lead and up to <?= Circles::size() ?> members.</b> The Lead is one level above the circle; the members share a level.</li>
          <li><b>A <?= CircleSessions::minutes() ?>-minute session every week,</b> on the same agenda. Your Lead sends the invite.</li>
<?php endif; ?>
          <li><b>One commitment between sessions.</b> Your COI partner checks in on it; only you can mark it done.</li>
          <li><b>Your CPI counts sessions and commitments.</b> 500 of 1,000 in a quarter earns the commitment certificate.</li>
          <li><b>You are never stuck.</b> Ask to move privately, take a break or raise a concern at any time.</li>
        </ol>
        <p><a href="/coi/start/">The full guide</a></p>
      </div>
  </section>
</div>
