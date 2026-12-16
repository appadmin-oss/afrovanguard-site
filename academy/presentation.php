<?php
/**
 * academy/presentation.php?course=<slug> — a learner's end-of-course
 * presentation (lib/PanelReview.php): the brief and the rubric the panel
 * uses, their booking (date, time, venue or online link), a place to upload
 * slides, and — only once the Academy has released it — the panel's agreed
 * result and feedback, with the way to the certificate when they passed.
 *
 * A course whose presentation is off has no such page (404). Forms are plain
 * POSTs with a CSRF field (academy/_panel_actions.php).
 * Runbook: docs/academy/panel-presentations.md.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';
require_once AV_ROOT . '/lib/partials.php';
require_once __DIR__ . '/_panel_actions.php';

$slug = preg_replace('/[^a-z0-9\-]/', '', strtolower((string) ($_GET['course'] ?? '')));
$course = $slug ? (new AcademyRepository())->bySlug($slug) : null;
if (!$course || !PanelReview::enabled((int) $course['id'])) { require_once AV_ROOT . '/lib/errors.php'; av_error_render(404); return; }
$cid = (int) $course['id'];
$user = LmsAuth::user();
$self = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?: '/academy/presentation.php') . '?course=' . rawurlencode($slug);
header('Cache-Control: no-store');

if ($user && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    require_same_origin();
    $r = avpn_learner_action((int) $user['id'], $_POST, $_FILES);
    avpn_flash_set($r);
    if (!headers_sent()) { header('Location: ' . $self, true, 303); exit; }
}

render_head([
    'title' => 'Presentation — ' . $course['title'] . ' · Afrovanguard Academy',
    'desc' => 'Your end-of-course presentation: the brief, your booking and your result.',
    'canonical' => PanelReview::learnerUrl($slug), 'og_kind' => 'website', 'robots' => 'noindex,nofollow',
    'css' => ['/academy/academy.css', '/academy/panels.css'], 'body_class' => 'academy',
]);
render_nav('academy');
echo '<main id="main" tabindex="-1"><div class="container teach grd pn">';
echo '<nav class="breadcrumb" aria-label="Breadcrumb"><ol class="av-crumbs"><li><a href="' . e(academy_url($slug . '/')) . '">' . e((string) $course['title']) . '</a><span class="sep" aria-hidden="true">/</span></li><li><span aria-current="page">Presentation</span></li></ol></nav>';
echo '<header class="pn-head"><p class="pn-eyebrow">End-of-course presentation</p><h1>' . e((string) $course['title']) . '</h1>'
   . '<p class="grd-sub">Every learner on this course finishes with a presentation on what the course covered, judged by an independent panel of at least two people, at least one of whom does not teach on the course. Your certificate is issued once the panel\'s agreed result is released and you pass.</p></header>';

if (!$user) {
    echo '<div class="gate"><h2>Your presentation</h2><p>Sign in to see your brief, your booking and your result.</p><a class="btn btn-primary" href="/login?next=' . e(rawurlencode($self)) . '">Sign in</a></div>';
    echo '</div></main>'; render_footer(); return;
}
echo avpn_flash_html(avpn_flash_take());
$v = PanelReview::learnerView((int) $user['id'], $cid);
$set = $v['settings'];

/* Status first: what happens next. */
echo '<section class="grd-card" aria-labelledby="pn-status-h"><h2 id="pn-status-h">Where you are</h2>';
$latest = $v['results'][0] ?? null;
if ($v['passed']) {
    echo '<p><strong>You passed your presentation.</strong> <a href="' . e(academy_url($slug . '/certificate')) . '">Get your certificate</a>.</p>';
} elseif (!$v['coursework']) {
    echo '<p>Finish the course work first: every lesson, and a passing grade on the graded items. Then the Academy will book you into a presentation session. <a href="' . e(academy_url($slug . '/grades/')) . '">See your grades</a>.</p>';
} elseif ($v['awaiting']) {
    echo '<p>The panel has agreed your result. The Academy will release it to you here shortly.</p>';
} elseif ($v['booking'] && $v['session']) {
    $s = $v['session'];
    echo '<p>You are booked to present on <strong>' . e(Grading::toLocal((string) $s['starts_at'], 'l j F Y, g:i a')) . '</strong> (until ' . e(Grading::toLocal((string) $s['ends_at'], 'g:i a')) . ', Lagos time).</p>'
       . (trim((string) $s['venue']) !== '' ? '<p>Venue: ' . e((string) $s['venue']) . '</p>' : '')
       . ((string) $s['link'] !== '' ? '<p><a href="' . e((string) $s['link']) . '" rel="noopener noreferrer" target="_blank">Join online<span class="av-sr"> (opens in a new tab)</span></a></p>' : '')
       . ($s['status'] === 'cancelled' ? '<p role="alert">This session was cancelled. The Academy will book you into another.</p>' : '');
} elseif ($latest && !(int) $latest['passed']) {
    echo '<p>Your last presentation did not reach the pass mark. Read the panel\'s feedback below; the Academy will book you into another session.</p>';
} else {
    echo '<p>Your course work is complete. The Academy will book you into a presentation session and email you the date. Start preparing with the brief below.</p>';
}
echo '</section>';

echo '<section class="grd-card" aria-labelledby="pn-brief-h"><h2 id="pn-brief-h">Your brief</h2><div class="pn-brief">' . avpn_brief_html((string) $set['brief']) . '</div>'
   . avpn_rubric_table($set['criteria'], 'How the panel scores you (' . Grading::num((float) $set['max_points']) . ' points)')
   . '<p class="grd-hint">You pass with ' . (int) $set['pass_mark'] . '% or more overall <strong>and</strong> at least ' . PanelReview::CRITERION_FLOOR . '% on every criterion: a strong total does not cover a criterion left unmet. Each panellist scores you on their own; the panel then agrees one result, starting from the middle of their scores.</p></section>';

/* Slides, while the booking is open. */
$b = $v['booking'];
if ($b && !$v['awaiting'] && !PanelReview::result((int) $b['id'])) {
    echo '<section class="grd-card" aria-labelledby="pn-slides-h"><h2 id="pn-slides-h">Your slides (optional)</h2>';
    if ((string) $b['slides_store'] !== '') echo '<p>On file: ' . e((string) $b['slides_name']) . ', uploaded ' . e(Grading::toLocal((string) $b['slides_at'])) . '. Uploading again replaces it.</p>';
    if ((string) $b['slides_link'] !== '') echo '<p>Link on file: <a href="' . e((string) $b['slides_link']) . '" rel="noopener noreferrer nofollow">' . e((string) $b['slides_link']) . '</a></p>';
    echo '<form method="post" action="' . e($self) . '" enctype="multipart/form-data" class="grd-form">' . avpn_csrf_field()
       . '<input type="hidden" name="act" value="slides"><input type="hidden" name="booking" value="' . (int) $b['id'] . '">'
       . '<label class="grd-field"><span>Slides file (PDF, PowerPoint, Keynote export or images, 10 MB at most)</span><input type="file" name="slides" accept=".pdf,.ppt,.pptx,.odp,.png,.jpg,.jpeg,.zip" aria-describedby="pn-slides-hint"></label>'
       . '<label class="grd-field"><span>Or a link to them (https://)</span><input type="url" name="link" inputmode="url" value="' . e((string) $b['slides_link']) . '"></label>'
       . '<p class="grd-hint" id="pn-slides-hint">Only the panel and Academy staff can open them.</p>'
       . '<div class="grd-actions"><button class="btn btn-pill btn-sm" type="submit">Save my slides</button></div></form></section>';
}

/* Released results, newest first. Never an unreleased one. */
if ($v['results']) {
    echo '<section class="grd-card" aria-labelledby="pn-res-h"><h2 id="pn-res-h">Your result' . (count($v['results']) > 1 ? 's' : '') . '</h2>';
    foreach ($v['results'] as $r) {
        echo '<div class="pn-result"><p class="grd-score">' . e(Grading::num((float) $r['agreed_pct'])) . '%</p>'
           . '<p><strong>' . ((int) $r['passed'] ? 'Passed' : 'Not passed') . '</strong> · presented ' . e(Grading::toLocal((string) $r['starts_at'], 'j F Y')) . ' · pass mark ' . (int) $set['pass_mark'] . '%</p>'
           . '<h3>The panel\'s feedback</h3><div class="grd-answer">' . nl2br(e((string) $r['feedback'])) . '</div></div>';
    }
    echo '</section>';
}
echo '</div></main>';
render_footer();
