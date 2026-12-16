<?php
/**
 * academy/panels.php — "My panels": where a panellist judges end-of-course
 * presentations (lib/PanelReview.php). /academy/panels.php
 *
 *   (no query)        the sessions this person sits on
 *   ?session=N        one session: the brief, the rubric, the panel, and for
 *                     each learner a conflict-of-interest declaration, their
 *                     slides, a scoring form and, once everyone has scored,
 *                     the agreement form
 *   ?file=N           a learner's slides (booking N), to a panellist who may score them
 *
 * Who sees it: a signed-in Academy account that sits on a panel. An outside
 * examiner has an account made by accepting their invitation
 * (lib/CourseInvites, academy/join.php) and reaches only the sessions they
 * are assigned to. A session the person does not sit on is a 404, not a 403, so the page does
 * not confirm which sessions exist. Forms are plain POSTs with a CSRF field
 * (no JavaScript needed), handled by academy/_panel_actions.php; every rule
 * is in the library. Runbook: docs/academy/panel-presentations.md.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';
require_once AV_ROOT . '/lib/partials.php';
require_once __DIR__ . '/_panel_actions.php';

header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
$self = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?: '/academy/panels.php');
$who = LmsAuth::user();
$uid = $who ? (int) $who['id'] : 0;
$method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');

if ($method === 'POST') {
    require_same_origin();
    $r = avpn_panel_action($who, $_POST);
    avpn_flash_set($r);
    if (!headers_sent()) { header('Location: ' . $self . ($r['to'] !== '' ? '?' . $r['to'] : ''), true, 303); exit; }
    parse_str((string) strtok((string) $r['to'], '#'), $q); $_GET = $q + $_GET;
}

/* Slides: only to a panellist on that learner's panel who may score them. */
if ($method === 'GET' && isset($_GET['file'])) {
    $b = PanelReview::booking((int) $_GET['file']);
    $m = ($b && $who) ? PanelReview::memberFor((int) $b['session_id'], $uid) : null;
    $ok = $m && in_array(PanelReview::standingFor((int) $m['id'], (int) $b['user_id']), ['clear', 'accepted'], true);
    $path = $ok ? PanelReview::slidesPath($b) : null;
    if (!$path) { require_once AV_ROOT . '/lib/errors.php'; av_error_render(404); return; }
    header('Content-Type: ' . ((string) $b['slides_mime'] ?: 'application/octet-stream'));
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9._ -]/', '_', (string) $b['slides_name']) . '"');
    header('X-Content-Type-Options: nosniff');
    readfile($path);
    return;
}

$sid = (int) ($_GET['session'] ?? 0);
$session = $sid > 0 ? PanelReview::session($sid) : null;
$me = ($session && $who) ? PanelReview::memberFor($sid, $uid) : null;
if ($sid > 0 && $who && (!$session || !$me)) { require_once AV_ROOT . '/lib/errors.php'; av_error_render(404); return; }

render_head([
    'title' => ($session ? 'Panel — ' . $session['course'] : 'My panels') . ' · Afrovanguard Academy',
    'desc' => 'Presentations you are judging.', 'canonical' => academy_url('panels.php'), 'og_kind' => 'website', 'robots' => 'noindex,nofollow',
    'css' => ['/academy/academy.css', '/academy/panels.css'], 'body_class' => 'academy',
]);
render_nav('academy');
echo '<main id="main" tabindex="-1"><div class="container teach grd pn">';
echo '<nav class="breadcrumb" aria-label="Breadcrumb"><ol class="av-crumbs"><li><a href="' . e($self) . '"' . ($session ? '' : ' aria-current="page"') . '>My panels</a>'
   . ($session ? '<span class="sep" aria-hidden="true">/</span></li><li><span aria-current="page">' . e((string) $session['course']) . '</span>' : '') . '</li></ol></nav>';

if (!$who) {
    echo '<div class="gate"><h1>My panels</h1><p>Sign in with your Academy account to see the presentations you are judging.</p>'
       . '<p><a class="btn btn-primary" href="/login?next=' . e(rawurlencode($self)) . '">Sign in</a></p>'
       . '<p class="grd-hint">Outside examiner without an account yet? Open the link in your invitation email to set one up. It works once; if it has expired, ask the Academy Registrar to send it again.</p></div>';
    echo '</div></main>'; render_footer(); return;
}

echo avpn_flash_html(avpn_flash_take());

if (!$session) {
    $rows = PanelReview::myPanels($uid);
    echo '<header class="pn-head"><h1>My panels</h1><p class="grd-sub">End-of-course presentations you are judging. Declare any conflict of interest, score each learner on your own, then agree the result with the rest of the panel.</p></header>';
    if (!$rows) {
        echo '<p class="grd-need">You are not on any panel at the moment. The Academy Registrar assigns panellists to sessions.</p>';
    } else {
        echo '<ul class="grd-sessions" role="list">';
        foreach ($rows as $s) {
            $n = count(array_filter(PanelReview::bookings((int) $s['id']), static fn($b) => $b['status'] === 'booked'));
            echo '<li class="grd-session"><div><strong><a href="' . e($self . '?session=' . (int) $s['id']) . '">' . e((string) $s['course']) . '<span class="av-sr">: panel on ' . e(Grading::toLocal((string) $s['starts_at'])) . '</span></a></strong>'
               . '<span>' . e(Grading::toLocal((string) $s['starts_at'], 'l j F Y, g:i a')) . ' · ' . e(trim((string) $s['venue']) !== '' ? (string) $s['venue'] : 'Online') . '</span>'
               . '<span>' . e(avpn_plural($n, 'learner')) . ' booked</span></div></li>';
        }
        echo '</ul>';
    }
    echo '</div></main>'; render_footer(); return;
}

/* ── One session ── */
$cid = (int) $session['course_id'];
$set = PanelReview::settings($cid);
$panel = PanelReview::panel($sid);
$check = PanelReview::panelCheck($sid);
echo '<header class="pn-head"><p class="pn-eyebrow">Presentation panel</p><h1>' . e((string) $session['course']) . '</h1>'
   . '<p class="grd-sub">' . e(Grading::toLocal((string) $session['starts_at'], 'l j F Y, g:i a')) . ' to ' . e(Grading::toLocal((string) $session['ends_at'], 'g:i a'))
   . (trim((string) $session['venue']) !== '' ? ' · ' . e((string) $session['venue']) : '')
   . ((string) $session['link'] !== '' ? ' · <a href="' . e((string) $session['link']) . '" rel="noopener noreferrer" target="_blank">Join online<span class="av-sr"> (opens in a new tab)</span></a>' : '') . '</p></header>';

echo '<section class="grd-card" aria-labelledby="pn-panel-h"><h2 id="pn-panel-h">The panel</h2><ul class="pn-panel" role="list">';
foreach ($panel as $m) {
    echo '<li>' . e($m['name']) . ((int) $m['id'] === (int) $me['id'] ? ' <span class="grd-pill">you</span>' : '')
       . ' <span class="grd-pill' . ($m['independent'] ? ' grd-pill--published' : '') . '">' . ($m['kind'] === 'examiner' ? 'External examiner' : ($m['independent'] ? 'Independent' : 'Teaches on this course')) . '</span></li>';
}
echo '</ul>';
if (!$check['ok']) echo '<p class="grd-need" role="note"><strong>Scoring has not opened yet.</strong> ' . e(implode(' ', $check['errors'])) . ' The Academy Registrar is completing the panel.</p>';
echo '<p class="grd-hint">Score on your own. You will not see anyone else\'s scores until you have submitted yours, and nobody sees your draft.</p></section>';

echo '<section class="grd-card" aria-labelledby="pn-brief-h"><h2 id="pn-brief-h">The brief the learners were given</h2><div class="pn-brief">' . avpn_brief_html((string) $set['brief']) . '</div>'
   . avpn_rubric_table($set['criteria'], 'The rubric (' . Grading::num((float) $set['max_points']) . ' points)')
   . '<p class="grd-hint">Pass mark: ' . (int) $set['pass_mark'] . '%. If the panel\'s scores are more than ' . (int) $set['threshold'] . ' points apart, the agreement needs a reconciliation note.</p></section>';

$bookings = array_values(array_filter(PanelReview::bookings($sid), static fn($b) => $b['status'] === 'booked'));
echo '<h2 class="pn-h2">Learners (' . count($bookings) . ')</h2>';
if (!$bookings) echo '<p class="grd-need">Nobody is booked into this session yet.</p>';
foreach ($bookings as $b) {
    $bid = (int) $b['id']; $lid = (int) $b['user_id'];
    $standing = PanelReview::standingFor((int) $me['id'], $lid);
    $result = PanelReview::result($bid);
    $vis = PanelReview::scoresVisibleTo((int) $me['id'], $bid);
    $own = $vis['own'];
    $hid = 'pn-l-' . $bid;
    echo '<article class="grd-card pn-learner" id="learner-' . $bid . '" aria-labelledby="' . $hid . '"><h3 id="' . $hid . '" class="pn-learner-h">' . e((string) $b['learner']) . '</h3>';

    /* 1. Conflict of interest */
    echo '<div class="pn-step"><h4>1. Conflict of interest</h4>';
    if ($standing === 'undeclared') {
        $fid = 'pn-dec-' . $bid;
        echo '<form method="post" action="' . e($self) . '" class="grd-form">' . avpn_csrf_field()
           . '<input type="hidden" name="act" value="declare"><input type="hidden" name="session" value="' . $sid . '"><input type="hidden" name="learner" value="' . $lid . '">'
           . '<fieldset class="grd-sub-fs"><legend>Do you have a conflict of interest with ' . e((string) $b['learner']) . '?</legend>'
           . '<p class="grd-hint" id="' . $fid . '-h">For example: a relative, a partner, a close friend, someone you manage or are managed by, someone you have mentored or taught one to one, or anything that would make it hard to judge them fairly.</p>'
           . '<label class="grd-check"><input type="radio" name="conflict" value="0" required aria-describedby="' . $fid . '-h"> No, I have no conflict of interest</label>'
           . '<label class="grd-check"><input type="radio" name="conflict" value="1"> Yes, I have a conflict</label>'
           . '<label class="grd-field"><span>If yes, what is it?</span><textarea name="detail" rows="2" maxlength="2000"></textarea></label></fieldset>'
           . '<div class="grd-actions"><button class="btn btn-pill btn-sm" type="submit">Record my declaration</button></div></form>';
    } elseif ($standing === 'clear') {
        echo '<p>You declared no conflict of interest.</p>';
        if (!$own || $own['status'] !== 'submitted') {
            echo '<details class="pn-more"><summary>Something has changed: declare a conflict</summary><form method="post" action="' . e($self) . '" class="grd-form">' . avpn_csrf_field()
               . '<input type="hidden" name="act" value="declare"><input type="hidden" name="session" value="' . $sid . '"><input type="hidden" name="learner" value="' . $lid . '"><input type="hidden" name="conflict" value="1">'
               . '<label class="grd-field"><span>What is the conflict?</span><textarea name="detail" rows="2" maxlength="2000" required></textarea></label>'
               . '<div class="grd-actions"><button class="btn btn-pill-ghost btn-sm" type="submit">Declare a conflict</button></div></form></details>';
        }
    } elseif ($standing === 'pending') {
        echo '<p role="note">You declared a conflict. An admin will decide whether you may still score this learner. Until then you cannot score them.</p>';
    } elseif ($standing === 'accepted') {
        echo '<p>You declared a conflict, and an admin accepted it: you may score this learner.</p>';
    } else {
        echo '<p role="note">You declared a conflict, so you are excluded from judging this learner. You will not see their scores.</p>';
    }
    echo '</div>';

    if (in_array($standing, ['clear', 'accepted'], true)) {
        /* 2. What they handed in */
        echo '<div class="pn-step"><h4>2. Their slides</h4>';
        $any = false;
        if ((string) $b['slides_store'] !== '') { $any = true; echo '<p><a href="' . e($self . '?file=' . $bid) . '">Download ' . e((string) $b['slides_name']) . '</a> <span class="grd-hint">(' . e(number_format(((int) $b['slides_size']) / 1024, 0)) . ' KB)</span></p>'; }
        if ((string) $b['slides_link'] !== '') { $any = true; echo '<p><a href="' . e((string) $b['slides_link']) . '" rel="noopener noreferrer nofollow" target="_blank">Open the learner\'s link<span class="av-sr"> (opens in a new tab)</span></a></p>'; }
        if (!$any) echo '<p class="grd-hint">No slides uploaded. Slides are optional.</p>';
        echo '</div>';

        /* 3. Your score */
        echo '<div class="pn-step"><h4>3. Your score</h4>';
        if ($own && $own['status'] === 'submitted') {
            echo '<p>You submitted <strong>' . e(Grading::num((float) $own['pct'])) . '%</strong> (' . e(Grading::num((float) $own['points'])) . ' of ' . e(Grading::num((float) $own['max_points'])) . ' points).</p>';
            echo avpn_scores_table($set['criteria'], array_merge([['name' => 'You', 'scores' => $own['scores'], 'pct' => $own['pct'], 'comments' => $own['comments']]], $vis['others']), 'Panel scores for ' . (string) $b['learner']);
        } else {
            $can = PanelReview::canScore((int) $me['id'], $bid);
            if (!$can['ok']) {
                echo '<p role="note">' . e((string) $can['error']) . '</p>';
            } else {
                $vals = $own['scores'] ?? [];
                echo '<form method="post" action="' . e($self) . '" class="grd-form">' . avpn_csrf_field() . '<input type="hidden" name="act" value="score"><input type="hidden" name="booking" value="' . $bid . '">'
                   . '<fieldset class="grd-rubric"><legend class="av-sr">Score ' . e((string) $b['learner']) . ' on each criterion</legend>';
                foreach ($set['criteria'] as $i => $c) {
                    $iid = 'pn-s-' . $bid . '-' . $i;
                    $lv = array_map(static fn($l) => ($l['points'] === null ? '' : Grading::num((float) $l['points']) . ': ') . $l['text'], $c['levels'] ?? []);
                    echo '<div class="grd-crit"><label for="' . $iid . '"><span class="grd-crit-n">' . e((string) $c['name']) . '</span><span class="grd-crit-m">out of ' . e(Grading::num((float) $c['max'])) . '</span></label>'
                       . '<input class="grd-num" id="' . $iid . '" name="s[' . $i . ']" type="number" inputmode="decimal" min="0" max="' . e(Grading::num((float) $c['max'])) . '" step="0.5" value="' . e(isset($vals[$i]) && $vals[$i] !== null ? Grading::num((float) $vals[$i]) : '') . '"' . ($lv ? ' aria-describedby="' . $iid . '-l"' : '') . '>'
                       . ($lv ? '<ul class="grd-levels" id="' . $iid . '-l">' . implode('', array_map(static fn($t) => '<li>' . e($t) . '</li>', $lv)) . '</ul>' : '') . '</div>';
                }
                echo '</fieldset><label class="grd-field"><span>Your comments: what the learner did well, what was missing, and why you gave these scores</span><textarea name="comments" rows="4" maxlength="5000">' . e((string) ($own['comments'] ?? '')) . '</textarea></label>'
                   . '<p class="grd-hint">A draft is private to you. Submitting is final: you cannot change a submitted score.</p>'
                   . '<div class="grd-actions"><button class="btn btn-pill-ghost btn-sm" type="submit" name="submit" value="0">Save draft</button><button class="btn btn-pill btn-sm" type="submit" name="submit" value="1">Submit my final score</button></div></form>';
            }
        }
        echo '</div>';

        /* 4. The agreed result */
        echo '<div class="pn-step"><h4>4. The agreed result</h4>';
        if ($result) {
            echo '<p>Agreed: <strong>' . e(Grading::num((float) $result['agreed_pct'])) . '%</strong>, ' . ((int) $result['passed'] ? 'a pass' : 'not a pass') . '. The result is locked'
               . ((string) $result['released_at'] !== '' ? ' and has been released to the learner.' : '; the Academy will release it to the learner.') . '</p>';
            if ((string) $result['amended_at'] !== '') echo '<p class="grd-hint">An admin amended this result on ' . e(Grading::toLocal((string) $result['amended_at'])) . '.</p>';
        } elseif (!$own || $own['status'] !== 'submitted') {
            echo '<p class="grd-hint">Once every panellist has submitted, the panel agrees the result here.</p>';
        } else {
            $st = PanelReview::agreementState($bid);
            if (!$st['ok']) {
                echo '<p role="note">Not ready to agree yet:</p><ul>' . implode('', array_map(static fn($x) => '<li>' . e($x) . '</li>', $st['blockers'])) . '</ul>';
            } else {
                $nid = 'pn-note-' . $bid;
                $sug = (float) $st['suggested'];
                echo '<p>Scores from ' . e(Grading::num((float) $st['low'])) . '% to ' . e(Grading::num((float) $st['high'])) . '% (' . e(Grading::num((float) $st['spread'])) . ' points apart). '
                   . 'Suggested: <strong>' . e(Grading::num($sug)) . '%</strong>, the ' . ((int) $st['submitted'] >= 3 ? 'median' : 'mean') . ' of the panel\'s scores.'
                   . ($st['needs_note'] ? ' <strong>The panel is split, so write a reconciliation note.</strong>' : '') . '</p>'
                   . avpn_criteria_table($st)
                   . '<form method="post" action="' . e($self) . '" class="grd-form">' . avpn_csrf_field() . '<input type="hidden" name="act" value="agree"><input type="hidden" name="booking" value="' . $bid . '">'
                   . '<label class="grd-field"><span>Agreed score, in per cent (leave empty to use ' . e(Grading::num($sug)) . '%)</span><input class="grd-num" name="pct" type="number" min="0" max="100" step="0.1" inputmode="decimal"></label>'
                   . '<label class="grd-field"><span>Reconciliation note' . ($st['needs_note'] ? ' (required)' : ' (optional)') . ': how the panel reached the agreed score</span><textarea id="' . $nid . '" name="note" rows="3" maxlength="4000"' . ($st['needs_note'] ? ' required' : '') . '></textarea></label>'
                   . '<label class="grd-field"><span>Feedback for the learner (they read this with their result)</span><textarea name="feedback" rows="4" maxlength="8000" required></textarea></label>'
                   . '<p class="grd-hint">Agreeing locks the result. After that only an admin can change it, with a reason.</p>'
                   . '<div class="grd-actions"><button class="btn btn-pill btn-sm" type="submit">Agree and lock the result</button></div></form>';
            }
        }
        echo '</div>';
    }
    echo '</article>';
}
echo '</div></main>';
render_footer();

