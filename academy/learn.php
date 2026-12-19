<?php
/**
 * academy/learn.php — lesson player. /academy/<course>/learn/<lesson?>
 *
 * Rebuilt to the design "Afrovanguard Lesson": a focused player with its own
 * slim header (no marketing nav), the course contents on the left (a drawer on
 * phone and tablet), the lesson in the middle, notes on the right, and a
 * sticky bar to move on. Data as v1: AcademyRepository, LmsRepository
 * (ordered lessons, curriculum, progress, access, quiz, notes), LmsAuth.
 * Progress, quizzes and notes go through academy/api.php; a locked lesson
 * offers the same sign-in / membership / course checkout / pass code as v1.
 * Styles: academy/avle.css · behaviour: academy/avac.js (gate) + avle.js.
 *
 * Course-taking rules (lib/CourseRules, lib/QuizEngine; runbook
 * docs/academy/course-taking-rules.md): a lesson is worked on only by an
 * enrolled learner, in order; "Mark complete" waits until the lesson has
 * been open long enough; a graded quiz is a set drawn for this attempt; the
 * integrity pledge comes before the first graded work. The page explains
 * every lock in words; the server enforces each rule again on submit.
 * "Start learning" and the pledge are plain forms POSTed here, so they work
 * without JavaScript.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';
require_once AV_ROOT . '/lib/partials.php';
require_once __DIR__ . '/_avac.php';

/** Item type → label + glyph (▤ reading, ▶ video, ? quiz, ✎ assignment, ❝ discussion). */
if (!function_exists('avle_type')) {
function avle_type(string $type): array
{
    return ['video' => ['Video', '▶'], 'quiz' => ['Graded quiz', '?'], 'practice' => ['Practice quiz', '?'],
            'assignment' => ['Assignment', '✎'], 'discussion' => ['Discussion', '❝']][$type] ?? ['Reading', '▤'];
}
}

$courseSlug = preg_replace('/[^a-z0-9\-]/', '', strtolower((string) ($_GET['course'] ?? '')));
$lessonSlug = preg_replace('/[^a-z0-9\-]/', '', strtolower((string) ($_GET['lesson'] ?? '')));

$ac = new AcademyRepository();
$lms = new LmsRepository();
$cw = new LmsCourseware(null, $lms);
$course = $courseSlug ? $ac->bySlug($courseSlug) : null;
if (!$course) { require_once AV_ROOT . '/lib/errors.php'; av_error_render(404); exit; }

$user = LmsAuth::user();
$ordered = $lms->orderedLessons((int) $course['id']);
if (!$ordered) { header('Location: ' . academy_url($courseSlug . '/')); exit; }

$progress = $user ? $lms->progress((int) $user['id'], (int) $course['id'])
                  : ['ids' => [], 'pct' => 0, 'completed' => 0, 'total' => count($ordered), 'complete' => false];
$doneIds = $progress['ids'];

// No lesson in the URL → resume at the first incomplete lesson (v1 rule).
if ($lessonSlug === '') {
    $lessonSlug = $ordered[0]['slug'];
    if ($user && $doneIds && empty($progress['complete'])) {
        foreach ($ordered as $l) { if (!in_array((int) $l['id'], $doneIds, true)) { $lessonSlug = $l['slug']; break; } }
    }
}
$lesson = $lms->lesson((int) $course['id'], $lessonSlug);
if (!$lesson) { require_once AV_ROOT . '/lib/errors.php'; av_error_render(404); exit; }
CourseRules::migrateOnce();
$learnUrl = static fn(string $s): string => academy_url($courseSlug . '/learn/' . $s);

/* "Start learning" and the integrity pledge: POST, same origin, signed form
   token; then back to the lesson (303) with a fixed notice code. */
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    require_same_origin();
    $act = (string) ($_POST['avle_action'] ?? '');
    $back = $learnUrl($lessonSlug);
    $notice = 'expired';
    if (!$user) { header('Location: /login?next=' . rawurlencode($back), true, 303); exit; }
    if (av_csrf_valid((string) ($_POST['csrf'] ?? ''))) {
        if ($act === 'start') {
            $r = CourseRules::start($user, $course);
            $notice = !empty($r['ok']) ? 'started' : 'start_' . ($r['code'] ?? 'access');
        } elseif ($act === 'pledge') {
            $notice = empty($_POST['agree']) ? 'pledge_agree'
                : (!empty(CourseRules::makePledge((int) $user['id'], (int) $course['id'], av_client_ip())['ok']) ? 'pledged' : 'start_enrol');
        }
    }
    header('Location: ' . $back . '?notice=' . $notice . ($act === 'pledge' ? '#avle-work' : ''), true, 303);
    exit;
}
$notices = [
    'started' => [true, 'You are enrolled. Your progress is saved as you go.'],
    'pledged' => [true, 'Thank you — your pledge is recorded. Your graded work is open.'],
    'pledge_agree' => [false, 'Tick the box to make the pledge.'],
    'expired' => [false, 'That form expired. Please try again.'],
    'start_access' => [false, 'You do not have access to this course yet.'],
    'start_signin' => [false, 'Sign in to start learning.'],
    'start_missing' => [false, 'This course is not open yet.'],
    'start_enrol' => [false, 'Choose Start learning to enrol first.'],
    /* The course's dates (ADR 0077): the sentence says when. */
    'start_not_yet' => [false, CourseSchedule::enrolMessage($course) ?: 'Enrolment for this course has not opened yet.'],
    'start_closed' => [false, CourseSchedule::enrolMessage($course) ?: 'Enrolment for this course is closed.'],
];
$notice = $notices[(string) ($_GET['notice'] ?? '')] ?? null;
$csrf = av_csrf_token();

/* Where this learner stands on the lesson: read = may see it; open = may work on it. */
$rule = CourseRules::lessonState($user, $course, $lesson, $doneIds);
$rules = CourseRules::lessonStates($user, $course);
$canAccess = $rule['read'];
$canWork = $rule['open'];
$isStaff = CourseRules::isStaff($user, $course);
$enrolled = $user && CourseRules::enrolled((int) $user['id'], (int) $course['id']);
if ($user && $canWork) CourseRules::recordOpen((int) $user['id'], $lesson);
/* May this learner enrol from here? (Signed in, with access, not yet enrolled.) */
$mayStart = $user && !$enrolled && !$isStaff && $lms->canAccess($user, $course, ['is_preview' => 0])
    && (CourseSchedule::canEnrol($course) || CourseRules::hasException((int) $user['id'], (int) $course['id'], 'dates'));
/* The study coach and the lesson's key points. Both are drawn only when
   there is something behind them: a control that cannot act has no business
   on the screen, and a summary nobody has generated is not a heading with
   nothing under it. */
$coachOn = $canAccess && $user && LmsCoach::available();
$summary = $canAccess ? LmsCoach::points(LmsCoach::summary($lesson)['text'] ?? '') : [];
$access = (string) ($course['access_type'] ?? 'open');
$curriculum = $lms->curriculum((int) $course['id']);

$pos = 0; foreach ($ordered as $i => $l) { if ($l['slug'] === $lessonSlug) { $pos = $i; break; } }
$prev = $ordered[$pos - 1] ?? null; $next = $ordered[$pos + 1] ?? null;
$lessonNum = $pos + 1; $lessonTotal = count($ordered);
$modTitle = '';
foreach ($curriculum as $m) { foreach ($m['lessons'] as $l) { if ($l['slug'] === $lessonSlug) { $modTitle = (string) $m['title']; break 2; } } }

$lType = LmsRepository::lessonType($lesson);
[$typeLabel, $typeGlyph] = avle_type($lType);
$mins = (int) ($lesson['duration_min'] ?? 0);
$quiz = $canAccess ? $lms->quiz($lesson) : null;
$isDone = in_array((int) $lesson['id'], $doneIds, true);
$courseUrl = academy_url($courseSlug . '/');
$nextUrl = $next ? $learnUrl((string) $next['slug']) : '';
$pct = (int) $progress['pct'];
$savedNote = ($user && $canAccess) ? $lms->getNote((int) $user['id'], (int) $lesson['id']) : '';
/* The quiz as this learner may take it now: its state, and the set drawn
   for this attempt when one is open (lib/QuizEngine). */
$quizState = ($quiz && $user && $canWork) ? QuizEngine::state($user, $course, $lesson) : null;
$quizDraw = ($quizState && $quizState['status'] === 'ready') ? QuizEngine::open($user, $course, $lesson) : null;
$needPledge = $user && $canWork && !$isStaff && CourseRules::needsPledge($user, $course);
$wait = ($user && $canWork && !$isDone && !$isStaff) ? CourseRules::secondsLeft((int) $user['id'], $course, $lesson) : 0;
$submission = ($lType === 'assignment' && $user && $canAccess) ? $cw->submission((int) $user['id'], (int) $lesson['id']) : null;
$asgPass = $lType === 'assignment' ? LmsCourseware::assignmentPass($lesson) : 0;
$prompt = ($lType === 'discussion' && $canAccess) ? $cw->promptThread($lesson) : null;
$replies = $prompt ? $cw->posts((int) $prompt['id']) : [];
/* Items completed by doing something, not by ticking a box. */
$selfComplete = !$quiz && !in_array($lType, ['assignment', 'discussion'], true);
/* What "the end" still needs: '' when reached (or not this learner's to reach), else 'scroll' | 'video' (CourseRules::reachedEnd). */
$needEnd = ($user && $canWork && $selfComplete && !$isDone && !$isStaff && !CourseRules::reachedEnd((int) $user['id'], $course, $lesson)) ? CourseRules::endSignal($lesson) : '';
$gradesUrl = academy_url($courseSlug . '/grades');
$forumUrl = academy_url($courseSlug . '/discussions');
// A course with team-graded items (lib/Grading) earns its certificate on those grades, not lessons alone.
$graded = Grading::hasGradedItems((int) $course['id']);

avac_head([
    'title' => $lesson['title'] . ' — ' . $course['title'] . ' · Afrovanguard Academy',
    'desc' => (string) $course['summary'],
    'canonical' => $learnUrl($lessonSlug),
    'css' => ['/academy/avle.css'],
    'js'  => ['/academy/avac.js', '/academy/avle.js'],
]);
?>
<body class="avle" data-course="<?= e($courseSlug) ?>">
<a class="avle-skip" href="#main">Skip to main content</a>
<header class="avle-top">
  <div class="avle-top-l">
    <button type="button" class="avle-icon" data-avle-side-toggle aria-controls="avle-side" aria-expanded="true" aria-label="Hide contents"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h10" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg></button>
    <a class="avle-brand" href="/academy/"><span class="avle-diamond" aria-hidden="true"></span><span>Academy</span></a>
    <span class="avle-slash" aria-hidden="true">/</span>
    <a class="avle-course" href="<?= e($courseUrl) ?>"><?= e((string) $course['title']) ?></a>
  </div>
  <div class="avle-top-r">
    <?= SiteSearch::trigger() ?>
    <span class="avle-ring" style="--p:<?= $pct ?>" aria-hidden="true"></span><span class="avle-ring-n av-num" data-avle-count aria-hidden="true"><?= (int) $progress['completed'] ?>/<?= (int) $progress['total'] ?></span><span class="av-sr" data-avle-count-sr><?= (int) $progress['completed'] ?> of <?= (int) $progress['total'] ?> lessons complete</span>
<?php if ($coachOn): ?>    <button type="button" class="avle-btn avle-btn--line avle-coach-btn" data-avle-coach-toggle aria-controls="avle-coach" aria-expanded="false">Ask Coach</button>
<?php endif; ?>
<?php if ($user && $canAccess): ?>    <a class="avle-btn avle-btn--line avle-hide-sm" href="<?= e($gradesUrl) ?>">Grades</a>
    <a class="avle-btn avle-btn--line avle-hide-sm" href="<?= e($forumUrl) ?>">Discussions</a>
<?php endif; ?>
<?php if ($canAccess): ?>    <button type="button" class="avle-btn avle-btn--line avle-notes-btn" data-avle-notes-toggle aria-controls="avle-notes" aria-expanded="false">Notes</button>
<?php endif; ?>
<?php if ($graded && !($user && $canAccess)): ?>    <a class="avle-btn avle-btn--line" href="<?= e($gradesUrl) ?>">Grades</a>
<?php endif; ?>    <a class="avle-btn" href="<?= e($courseUrl) ?>">Exit</a>
  </div>
  <div class="avle-read" aria-hidden="true"><span data-avle-readbar></span></div>
</header>

<div class="avle-shell">
<aside class="avle-side" id="avle-side" aria-label="Course content" data-avle-side>
  <div class="avle-side-head">
    <div class="avle-side-k">Course content</div>
    <div class="avle-side-t"><?= e((string) $course['title']) ?></div>
    <div class="avle-bar"><span data-avle-bar style="width:<?= $pct ?>%"></span></div>
    <div class="avle-side-n av-num" data-avle-note><?= $pct ?>% · <?= (int) $progress['completed'] ?> of <?= (int) $progress['total'] ?> lessons complete</div>
    <button type="button" class="avle-icon avle-side-x" data-avle-side-close aria-label="Close contents"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg></button>
  </div>
  <nav aria-label="Lessons">
<?php foreach ($curriculum as $mi => $m):
    $hasCur = false; $mDone = 0;
    foreach ($m['lessons'] as $l) { if ($l['slug'] === $lessonSlug) $hasCur = true; if (in_array((int) $l['id'], $doneIds, true)) $mDone++; }
    $open = $hasCur || $mi === 0; ?>
    <div class="avle-mod">
      <button type="button" class="avle-mod-h" aria-expanded="<?= $open ? 'true' : 'false' ?>" aria-controls="avle-mod-<?= (int) $m['id'] ?>" data-avle-mod>
        <span><span class="avle-mod-t"><?= e((string) $m['title']) ?></span><span class="avle-mod-n av-num" data-avle-modcount><?= $mDone ?>/<?= count($m['lessons']) ?> complete</span></span>
        <span class="avle-chev" aria-hidden="true">▼</span>
      </button>
      <ul class="avle-items" role="list" id="avle-mod-<?= (int) $m['id'] ?>"<?= $open ? '' : ' hidden' ?>>
<?php foreach ($m['lessons'] as $l):
        $done = in_array((int) $l['id'], $doneIds, true); $cur = $l['slug'] === $lessonSlug;
        /* Locked by order only once enrolled: before that the gate says "Start learning". */
        $lk = $rules[(int) $l['id']] ?? null; $lockMsg = ($lk && !$lk['open'] && in_array($lk['code'], ['order', 'drip', 'not_started'], true)) ? (string) $lk['message'] : '';
        [$tl, $tg] = avle_type((string) ($l['type'] ?? 'reading')); ?>
        <li><a class="avle-item<?= $cur ? ' is-cur' : '' ?><?= $done ? ' is-done' : '' ?><?= $lockMsg !== '' ? ' is-locked' : '' ?>" href="<?= e($learnUrl((string) $l['slug'])) ?>"<?= $cur ? ' aria-current="page" data-avle-cur' : '' ?>>
          <span class="avle-ck" aria-hidden="true"><?= $done ? '✓' : '' ?></span>
          <span><span class="avle-item-t"><?= e((string) $l['title']) ?></span><span class="avle-item-m"><span aria-hidden="true"><?= $tg ?></span><?= e($tl) ?><?= (int) $l['duration_min'] ? ' · ' . (int) $l['duration_min'] . ' min' : '' ?><?php if (!empty($l['is_preview'])): ?> · Preview<?php endif; ?></span><?php if ($lockMsg !== ''): ?><span class="avle-item-lock"><?= e($lockMsg) ?></span><?php endif; ?></span>
          <span class="av-sr" data-avle-done-sr><?= $done ? ' (completed)' : ($lockMsg !== '' ? ' (locked)' : '') ?></span>
        </a></li>
<?php endforeach; ?>
      </ul>
    </div>
<?php endforeach; ?>
  </nav>
</aside>
<div class="avle-scrim" data-avle-scrim hidden></div>

<div class="avle-pane">
<main class="avle-main" id="main" tabindex="-1" data-course="<?= e($courseSlug) ?>" data-lesson="<?= e($lessonSlug) ?>">
<?php $startForm = static function () use ($csrf): string {
    return '<form method="post" class="avle-start"><input type="hidden" name="avle_action" value="start"><input type="hidden" name="csrf" value="' . e($csrf) . '">'
         . '<button type="submit" class="avle-btn avle-btn--lg">Start learning →</button></form>';
}; ?>
<?php if ($notice): ?>
  <div class="avle-col"><p class="avle-notice<?= $notice[0] ? ' is-ok' : ' is-err' ?>" role="<?= $notice[0] ? 'status' : 'alert' ?>"><?= e($notice[1]) ?></p></div>
<?php endif; ?>
<?php if (!$canAccess): ?>
  <div class="avle-col">
    <div class="avle-meta"><?php if ($modTitle !== ''): ?><span><?= e($modTitle) ?></span><span aria-hidden="true">·</span><?php endif; ?><span class="av-num">Lesson <?= $lessonNum ?> of <?= $lessonTotal ?></span></div>
    <h1 class="avle-h1"><?= e((string) $lesson['title']) ?></h1>
    <section class="avle-gate" aria-labelledby="avle-gate-h" data-avac-paycard>
      <div class="avle-gate-k">Locked</div>
      <h2 id="avle-gate-h">This lesson is locked</h2>
<?php if (in_array($rule['code'], ['order', 'drip', 'not_started'], true)): /* Says what is locked and why, and where to go instead. */ ?>
      <p><?= e($rule['message']) ?></p>
<?php if ($rule['code'] === 'order' && $rule['prev']): ?>      <div class="avle-gate-btns"><a class="avle-btn avle-btn--lg" href="<?= e($learnUrl((string) $rule['prev']['slug'])) ?>">Go to Lesson <?= (int) $rule['prev_n'] ?>: <?= e((string) $rule['prev']['title']) ?> →</a></div>
<?php endif; ?>
<?php elseif ($rule['code'] === 'enrol'): ?>
      <p><?= e($rule['message']) ?></p>
      <div class="avle-gate-btns"><?= $mayStart ? $startForm() : '' ?><a class="avle-btn avle-btn--line avle-btn--lg" href="<?= e($courseUrl) ?>">Course overview</a></div>
<?php elseif (!$user): ?>
      <p>Create a free account or sign in to start learning <strong><?= e((string) $course['title']) ?></strong> and track your progress.</p>
      <div class="avle-gate-btns">
        <a class="avle-btn avle-btn--lg" href="/login?mode=register" data-avac-auth="register">Create free account</a>
        <a class="avle-btn avle-btn--line avle-btn--lg" href="/login" data-avac-auth="login">Sign in</a>
      </div>
<?php elseif ($access === 'restricted'): ?>
      <p><strong><?= e((string) $course['title']) ?></strong> is a restricted programme. Access is limited to invited members or those holding a pass.</p>
<?php if (trim((string) ($course['pass_code'] ?? '')) !== ''): ?>
      <form class="avle-pass" data-avac-pass="<?= e($courseSlug) ?>">
        <label><span class="av-sr">Pass code</span><input name="code" placeholder="Enter your pass code" autocomplete="off" required></label>
        <button type="submit" class="avle-btn avle-btn--lg">Unlock →</button>
      </form>
<?php endif; ?>
      <div class="avle-gate-btns"><a class="avle-btn avle-btn--line avle-btn--lg" href="<?= e($courseUrl) ?>">Course overview</a></div>
<?php elseif ($access === 'membership'): ?>
      <p><strong><?= e((string) $course['title']) ?></strong> is a members’ programme. <?= e(AcademyDonation::summary()) ?>, and it unlocks every lesson.</p>
<?php if (Payments::canCollect()): ?>
      <?= AcademyDonation::field('avle-give') ?>
      <div class="avle-gate-btns">
        <button type="button" class="avle-btn avle-btn--lg" data-avac-pay="membership"><?= e(AcademyDonation::buttonLabel()) ?></button>
        <a class="avle-btn avle-btn--line avle-btn--lg" href="<?= e($courseUrl) ?>">Course overview</a>
      </div>
<?php else: ?>
      <div class="avle-gate-btns"><a class="avle-btn avle-btn--lg" href="<?= e(rtrim(SITE_URL, '/')) ?>/contact/?subject=Academy+membership">Become a member</a></div>
<?php endif; ?>
<?php else: ?>
      <p><strong><?= e((string) $course['title']) ?></strong> requires enrolment to unlock every lesson and your certificate.</p>
<?php if (Payments::canCollect()): ?>
      <div class="avle-gate-btns">
        <button type="button" class="avle-btn avle-btn--lg" data-avac-pay="course" data-course="<?= e($courseSlug) ?>">Enrol<?= (int) ($course['price_ngn'] ?? 0) > 0 ? ' — ₦' . e(number_format((int) $course['price_ngn'])) : '' ?> →</button>
        <a class="avle-btn avle-btn--line avle-btn--lg" href="<?= e($courseUrl) ?>">Course overview</a>
      </div>
<?php else: ?>
      <div class="avle-gate-btns"><a class="avle-btn avle-btn--lg" href="<?= e($courseUrl) ?>">Back to programme</a></div>
<?php endif; ?>
<?php endif; ?>
      <p class="avle-msg" data-avac-msg role="status" aria-live="polite" hidden></p>
    </section>
  </div>
<?php else: ?>
<?php if (!$canWork && $rule['message'] !== ''): /* A free preview: readable, but nothing here is saved until they enrol. */ ?>
  <div class="avle-col"><div class="avle-preview" role="note"><p><?= e($rule['message']) ?></p><?php if ($mayStart): ?><?= $startForm() ?><?php elseif (!$user): ?><a class="avle-btn avle-btn--lg" href="/login" data-avac-auth="login">Sign in</a><?php endif; ?></div></div>
<?php endif; ?>
<?php if ($lType === 'video'): $vid = Embeds::lessonVideo((string) $lesson['video_url']); $caps = Embeds::captionsFile((string) ($lesson['captions_url'] ?? '')); ?>
  <div class="avle-stage">
    <div class="avle-video">
<?php if (($vid['kind'] ?? '') === 'file'): ?>
      <video data-avle-video src="<?= e($vid['src']) ?>" controls preload="metadata" playsinline<?= $caps && !str_starts_with($caps, '/') ? ' crossorigin="anonymous"' : '' ?> data-key="av.vpos.<?= e($courseSlug) ?>.<?= e($lessonSlug) ?>"<?= $user && $canWork && !$isDone ? ' data-autocomplete="1"' : '' ?>>
<?php if ($caps): ?>        <track kind="captions" src="<?= e($caps) ?>" srclang="en" label="English" default>
<?php endif; ?>
        <a href="<?= e($vid['src']) ?>">Download the video</a>
      </video>
<?php elseif ($vid): ?>
      <iframe src="<?= e($vid['src']) ?>" title="<?= e((string) $lesson['title']) ?>" loading="lazy" allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; fullscreen" allowfullscreen></iframe>
<?php else: ?>
      <p class="avle-video-off">This video can’t be shown here.</p>
<?php endif; ?>
    </div>
<?php if (($vid['kind'] ?? '') === 'file'): ?>
    <div class="avle-vbar" role="group" aria-label="Playback speed">
      <span>Speed</span>
<?php foreach (['0.75', '1', '1.25', '1.5', '2'] as $sp): ?>      <button type="button" class="avle-speed" data-avle-speed="<?= $sp ?>" aria-pressed="<?= $sp === '1' ? 'true' : 'false' ?>"><?= $sp ?>×</button>
<?php endforeach; ?>
    </div>
<?php endif; ?>
  </div>
<?php endif; ?>
  <div class="avle-col<?= $lType === 'video' ? ' avle-col--video' : '' ?>">
<?php if ($lType === 'video'): ?>
    <h1 class="avle-h1 avle-h1--video"><?= e((string) $lesson['title']) ?></h1>
    <div class="avle-byline">
      <div class="avle-by"><span class="avle-by-mark" aria-hidden="true"><span></span></span><div><div class="avle-by-n">Afrovanguard Academy</div><div class="avle-by-s av-num"><?= $modTitle !== '' ? e($modTitle) . ' · ' : '' ?>Lesson <?= $lessonNum ?> of <?= $lessonTotal ?></div></div></div>
      <div class="avle-pills">
<?php if ($coachOn): ?>        <button type="button" class="avle-pill" data-avle-coach-toggle aria-controls="avle-coach" aria-expanded="false"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M21 11.5a8.4 8.4 0 0 1-9 8.4L3 21l1.1-4.6A8.4 8.4 0 1 1 21 11.5z" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linejoin="round"/></svg>Ask Coach</button>
<?php endif; ?>        <button type="button" class="avle-pill" data-avle-notes-toggle aria-controls="avle-notes" aria-expanded="false"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 20h9M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4z" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"/></svg>Take notes</button>
        <button type="button" class="avle-pill" data-avle-share><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M14 5h5v5M19 5l-8 8M18 14v4a1 1 0 0 1-1 1H6a1 1 0 0 1-1-1V7a1 1 0 0 1 1-1h4" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"/></svg><span data-avle-share-label>Share</span></button>
      </div>
    </div>
    <?= A11y::listen('.avle-main .avle-body', 'Listen to this lesson') ?>
    <div class="avle-about">
      <div class="avle-about-k av-num"><?= $mins ? $mins . ' min · ' : '' ?>Video lesson</div>
      <article class="avle-body avle-prose-sm" aria-label="<?= e((string) $lesson['title']) ?>"><?= $lesson['body_html'] ?></article>
    </div>
<?php else: ?>
    <div class="avle-meta"><?php if ($modTitle !== ''): ?><span><?= e($modTitle) ?></span><span aria-hidden="true">·</span><?php endif; ?><span class="av-num">Lesson <?= $lessonNum ?> of <?= $lessonTotal ?></span><span class="avle-type"><span aria-hidden="true"><?= $typeGlyph ?></span><?= e($typeLabel) ?><?= $mins ? ' · ' . $mins . ' min' : '' ?></span></div>
    <h1 class="avle-h1"><?= e((string) $lesson['title']) ?></h1>
<?php if ($summary): ?>
    <?php /* What the reader will be able to do, written from the lesson and
             cached against a hash of it. It is a way in, never a
             replacement, and the label says which it is. */ ?>
    <aside class="avle-brief" aria-labelledby="avle-brief-h">
      <h2 class="avle-brief-h" id="avle-brief-h">In short<span>written by AI from this lesson</span></h2>
      <ul>
<?php foreach ($summary as $pt): ?>        <li><?= e($pt) ?></li>
<?php endforeach; ?>
      </ul>
    </aside>
<?php endif; ?>
    <?= A11y::listen('.avle-main .avle-body', 'Listen to this lesson') ?>
    <article class="avle-body" aria-label="<?= e((string) $lesson['title']) ?>"><?= $lesson['body_html'] ?></article>
<?php endif; ?>

<?php if ($needEnd === 'scroll'): /* Seen on screen = the learner reached the end (avle.js reports it). */ ?>
    <span class="avle-endmark" data-avle-endmark aria-hidden="true"></span>
<?php endif; ?>
<?php $transcript = trim((string) ($lesson['transcript'] ?? '')); $hasCues = $lType === 'video' && !empty($caps) && ($vid['kind'] ?? '') === 'file'; ?>
<?php if ($transcript !== '' || $hasCues): ?>
    <details class="avle-trans" data-avle-trans<?= $hasCues ? ' data-cues="1"' : '' ?>>
      <summary>Transcript</summary>
      <ol class="avle-cues" data-avle-cues hidden role="list"></ol>
<?php if ($transcript !== ''): ?>      <div class="avle-trans-text" data-avle-trans-text><?= nl2br(e($transcript)) ?></div>
<?php endif; ?>
    </details>
<?php endif; ?>
<?php if ($lType === 'video' && $transcript === '' && empty($caps)): /* No way to follow this video without sound: say so, and offer the way to get one. */ ?>
    <p class="avle-noaccess" role="note">This video has no captions or transcript yet. If you need one to follow it, <a href="/contact.html?purpose=general&amp;subject=<?= rawurlencode('Captions for: ' . (string) $lesson['title']) ?>&amp;message=<?= rawurlencode('Please add captions or a transcript to the lesson “' . (string) $lesson['title'] . '” (' . (string) $courseSlug . ').') ?>#contact-form">ask the team</a> and we will add it.</p>
<?php endif; ?>
<?php if ($resources = LmsRepository::resources($lesson)): ?>
    <section class="avle-res" aria-labelledby="avle-res-h">
      <h2 class="avle-h2" id="avle-res-h">Resources</h2>
      <ul>
<?php foreach ($resources as $rs): $rx = strtoupper((string) pathinfo((string) parse_url($rs['url'], PHP_URL_PATH), PATHINFO_EXTENSION)); ?>
        <li><a href="<?= e($rs['url']) ?>" target="_blank" rel="noopener"><span class="avle-res-k" aria-hidden="true"><?= e(in_array($rx, ['PDF', 'DOC', 'DOCX', 'PPT', 'PPTX', 'XLS', 'XLSX', 'CSV', 'TXT', 'MP3', 'MP4', 'ZIP'], true) ? $rx : 'LINK') ?></span><span><?= e($rs['title']) ?></span><span class="av-sr"> (opens in a new tab)</span></a></li>
<?php endforeach; ?>
      </ul>
    </section>
<?php endif; ?>

<?php $curMod = null; foreach ($curriculum as $mi => $mm) { if (($mm['lessons'][0]['slug'] ?? '') === $lessonSlug) { $curMod = $mm + ['n' => $mi + 1]; break; } }
if ($curMod && (trim((string) ($curMod['summary'] ?? '')) !== '' || LmsCourseware::objectives($curMod))): $mMins = array_sum(array_map(static fn($x) => (int) $x['duration_min'], $curMod['lessons'])); ?>
    <section class="avle-modintro" aria-labelledby="avle-modintro-h">
      <div class="avle-modintro-k av-num">Module <?= (int) $curMod['n'] ?> · <?= e(avac_plural(count($curMod['lessons']), 'item')) ?><?= $mMins ? ' · ' . $mMins . ' min' : '' ?></div>
      <h2 class="avle-h2" id="avle-modintro-h"><?= e((string) $curMod['title']) ?></h2>
<?php if (trim((string) ($curMod['summary'] ?? '')) !== ''): ?>      <p><?= e((string) $curMod['summary']) ?></p>
<?php endif; ?>
<?php if ($objs = LmsCourseware::objectives($curMod)): ?>      <h3>By the end of this module you will be able to</h3>
      <ul><?php foreach ($objs as $ob): ?><li><?= e($ob) ?></li><?php endforeach; ?></ul>
<?php endif; ?>
    </section>
<?php endif; ?>
<?php $pledgeForm = static function () use ($csrf): string {
    return '<section class="avle-pledge" id="avle-work" aria-labelledby="avle-pledge-h">'
         . '<h2 class="avle-h2" id="avle-pledge-h">Integrity pledge</h2>'
         . '<p>Before your first graded work in this course, read this pledge and make it. You make it once for the course, and the date is kept on your record.</p>'
         . '<blockquote class="avle-pledge-text">' . e(CourseRules::PLEDGE_TEXT) . '</blockquote>'
         . '<form method="post" class="avle-pledge-form"><input type="hidden" name="avle_action" value="pledge"><input type="hidden" name="csrf" value="' . e($csrf) . '">'
         . '<label class="avle-check"><input type="checkbox" name="agree" value="1" required> <span>I make this pledge</span></label>'
         . '<button type="submit" class="avle-btn avle-btn--lg">Make the pledge</button></form></section>';
};
$reveal = static function (?array $marks): string {
    if (!$marks) return '';
    $h = '<ol class="avle-reveal" role="list">';
    foreach ($marks as $k => $m) {
        $show = static fn($v) => is_array($v) ? implode('; ', array_map('strval', $v)) : (string) ($v ?? '—');
        $h .= '<li class="' . ($m['correct'] ? 'is-right' : 'is-wrong') . '"><p class="avle-reveal-q"><span class="av-num">Question ' . ($k + 1) . '.</span> ' . e((string) $m['q']) . '</p>'
            . '<p>' . ($m['correct'] ? 'Correct' : 'Not right') . ' — you chose: ' . e($show($m['chose'])) . '</p>'
            . ($m['correct'] ? '' : '<p>The answer: ' . e($show($m['answer'])) . '</p>')
            . (!empty($m['explain']) ? '<p class="avle-reveal-x">' . e((string) $m['explain']) . '</p>' : '') . '</li>';
    }
    return $h . '</ol>';
}; ?>
<?php if ($quiz): $qs = $quizState; $qPass = CourseRules::passMark($course);
    $qMax = QuizEngine::maxAttempts($course, $quiz); $qBank = count($quiz['questions']);
    $qDrawN = $quiz['graded'] ? min(CourseRules::settings($course)['quiz_draw'], $qBank) : $qBank; ?>
    <section class="avle-quiz-wrap" aria-labelledby="avle-quiz-h">
      <h2 class="av-sr" id="avle-quiz-h">Quiz</h2>
      <p class="avle-quiz-intro"><?php if ($quiz['graded']): ?>Graded quiz · pass mark <?= $qPass ?>%<?= (int) ($lesson['weight'] ?? 1) > 1 ? ' · weight ' . (int) $lesson['weight'] : '' ?><?= $qMax > 0 ? ' · ' . e(avac_plural($qMax, 'attempt')) . ' allowed' : '' ?><?php else: ?>Practice quiz · doesn’t count toward your grade<?php endif; ?> · <?= e(avac_plural($qDrawN, 'question')) ?><?= $quiz['graded'] && $qDrawN < $qBank ? ' drawn from ' . $qBank : '' ?></p>
<?php if ($quiz['graded']): ?>      <p class="avle-quiz-rules">Each attempt gets its own set of questions in a new order. <?php $wh = (int) CourseRules::settings($course)['quiz_wait_hours']; ?><?= $wh > 0 ? 'After an attempt that does not pass, the next one opens ' . e(avac_plural($wh, 'hour')) . ' later. ' : '' ?>You see your score each time; which answers were wrong is shown once you pass or have used every attempt.</p>
<?php endif; ?>
<?php if (!$qs): ?>
      <p class="avle-quiz-lock" role="note"><?= $user ? 'This quiz opens once you have started learning and reached this lesson.' : 'Sign in and start learning to take this quiz.' ?></p>
<?php elseif ($qs['status'] === 'pledge'): ?>
      <?= $pledgeForm() ?>
<?php elseif ($qs['status'] === 'ready' && $quizDraw): $qn = count($quizDraw['questions']); ?>
<?php if ($qs['used'] > 0): ?>      <p class="avle-quiz-stat av-num" data-avle-quiz-stat>Attempt <?= (int) $quizDraw['attempt'] ?><?= $qMax > 0 ? ' of ' . $qMax : '' ?> · best score so far <?= (int) $qs['best'] ?>%</p>
<?php endif; ?>
    <form class="avle-quiz" data-avle-quiz data-course="<?= e($courseSlug) ?>" data-lesson="<?= e($lessonSlug) ?>" data-draw="<?= (int) $quizDraw['id'] ?>" data-graded="<?= $quiz['graded'] ? '1' : '0' ?>">
<?php foreach ($quizDraw['questions'] as $qi => $q): $multi = $q['type'] === 'multi'; ?>
      <fieldset class="avle-q" data-avle-q="<?= $qi ?>" data-type="<?= e($q['type']) ?>">
        <legend><span class="avle-q-k av-num">Question <?= $qi + 1 ?> of <?= $qn ?><?= $multi ? ' · choose all that apply' : '' ?></span><span class="avle-q-t"><?= e((string) $q['q']) ?></span></legend>
<?php foreach ($q['options'] as $oi => $opt): ?>
        <label class="avle-opt" data-opt="<?= $oi ?>"><input type="<?= $multi ? 'checkbox' : 'radio' ?>" name="q<?= $qi ?><?= $multi ? '[]' : '' ?>" value="<?= $oi ?>"><span class="avle-opt-k" aria-hidden="true"><?= e(chr(65 + ($oi % 26))) ?></span><span><?= e((string) $opt) ?></span></label>
<?php endforeach; ?>
        <p class="avle-q-fb" data-avle-qfb role="status" hidden></p>
      </fieldset>
<?php endforeach; ?>
      <div class="avle-quiz-foot">
        <button type="submit" class="avle-btn avle-btn--lg">Submit answers</button>
        <p class="avle-quiz-out" data-avle-quiz-out role="status" aria-live="polite"></p>
      </div>
    </form>
<?php else: /* cooldown, exhausted or passed: say where they stand */ ?>
      <div class="avle-quiz-state is-<?= e($qs['status']) ?>" data-avle-quiz-state>
        <p><?= e(QuizEngine::message($qs, $qs['last']['score'] ?? null)) ?></p>
<?php if ($qs['status'] === 'cooldown'): ?>        <p class="avle-quiz-wait"><b>Available again in <?= e($qs['wait']) ?></b> (<?= e(gmdate('j M Y, H:i', (int) $qs['next_at'])) ?> UTC). Use the time to go back over the lessons.</p>
<?php endif; ?>
<?php if ($qs['reveal'] && !empty($qs['last']['marks'])): ?>        <h3 class="avle-h3">Your last attempt</h3>
        <?= $reveal($qs['last']['marks']) ?>
<?php endif; ?>
      </div>
<?php endif; ?>
    </section>
<?php endif; ?>

<?php if ($lType === 'assignment'): $st = (string) ($submission['status'] ?? ''); $locked = $st === 'graded' && (int) ($submission['score'] ?? 0) >= $asgPass; ?>
    <section class="avle-asg" aria-labelledby="avle-asg-h">
      <h2 class="avle-h2" id="avle-asg-h">Your submission</h2>
      <p class="avle-asg-rule">Graded by your instructor · pass mark <?= $asgPass ?>%<?= (int) ($lesson['weight'] ?? 1) > 1 ? ' · weight ' . (int) $lesson['weight'] : '' ?></p>
<?php if ($submission): ?>
      <div class="avle-asg-state is-<?= e($st) ?>" data-avle-asg-state>
<?php if ($st === 'graded'): ?>
        <b class="av-num"><?= (int) $submission['score'] ?>%</b> <?= (int) $submission['score'] >= $asgPass ? 'Passed' : 'Not yet passed — revise and resubmit' ?>
<?php elseif ($st === 'returned'): ?>
        <b>Returned</b> Your instructor asked for changes.
<?php else: ?>
        <b>Submitted</b> Waiting for your instructor to grade it.
<?php endif; ?>
<?php if (trim((string) $submission['feedback']) !== ''): ?>
        <div class="avle-asg-fb"><span>Feedback</span><?= nl2br(e((string) $submission['feedback'])) ?></div>
<?php endif; ?>
      </div>
<?php endif; ?>
<?php if (!$user): ?>
      <p>Sign in to submit your work.</p>
<?php elseif (!$canWork): ?>
      <p role="note"><?= e($rule['message'] !== '' ? $rule['message'] : 'Start learning to submit your work.') ?></p>
<?php elseif (!$locked && $needPledge): ?>
      <?= $pledgeForm() ?>
<?php elseif (!$locked): $aiPrev = (string) ($submission['ai_use'] ?? ''); ?>
      <form class="avle-asg-form" data-avle-asg data-course="<?= e($courseSlug) ?>" data-lesson="<?= e($lessonSlug) ?>">
        <label for="avle-asg-body">Your answer</label>
        <textarea id="avle-asg-body" name="body" rows="8" maxlength="20000"><?= e((string) ($submission['body'] ?? '')) ?></textarea>
        <label for="avle-asg-url">Link to your work <span>(optional)</span></label>
        <input id="avle-asg-url" name="url" type="url" inputmode="url" placeholder="https://" value="<?= e((string) ($submission['link_url'] ?? '')) ?>">
        <?php /* The AI-use declaration: stored with the submission and shown to whoever marks it (lib/CourseRules::aiDeclaration). */ ?>
        <fieldset class="avle-ai" data-avle-ai>
          <legend>Did you use AI tools on this work? <span>(required)</span></legend>
<?php foreach (CourseRules::AI_USE as $aiK => $aiL): ?>
          <label class="avle-check"><input type="radio" name="ai_use" value="<?= e($aiK) ?>" required<?= $aiPrev === $aiK ? ' checked' : '' ?>> <span><?= e($aiL) ?></span></label>
<?php endforeach; ?>
          <label for="avle-ai-note">If you used AI tools, say which and what they did <span>(for example “used a chatbot to check my grammar”)</span></label>
          <textarea id="avle-ai-note" name="ai_use_note" rows="3" maxlength="2000" aria-describedby="avle-ai-hint"><?= e((string) ($submission['ai_use_note'] ?? '')) ?></textarea>
          <p class="avle-ai-hint" id="avle-ai-hint">Using AI to help is allowed when you say so. Your marker sees this answer.</p>
        </fieldset>
        <div class="avle-asg-foot"><button type="submit" class="avle-btn avle-btn--lg"><?= $submission ? 'Resubmit' : 'Submit' ?></button><p class="avle-quiz-out" data-avle-asg-out role="status" aria-live="polite"></p></div>
      </form>
<?php endif; ?>
    </section>
<?php endif; ?>

<?php if ($lType === 'discussion' && $prompt): $mine = $user && array_filter($replies, static fn($p) => (int) $p['user_id'] === (int) $user['id']); ?>
    <section class="avle-disc" aria-labelledby="avle-disc-h">
      <h2 class="avle-h2" id="avle-disc-h">Responses <span class="av-num">(<?= count($replies) ?>)</span></h2>
<?php if ($user && $canWork): ?>
      <form class="avle-asg-form" data-avle-disc data-course="<?= e($courseSlug) ?>" data-lesson="<?= e($lessonSlug) ?>">
        <label for="avle-disc-body"><?= $mine ? 'Add another response' : 'Your response — posting completes this item' ?></label>
        <textarea id="avle-disc-body" name="body" rows="5" maxlength="10000" required></textarea>
        <div class="avle-asg-foot"><button type="submit" class="avle-btn avle-btn--lg">Post</button><p class="avle-quiz-out" data-avle-disc-out role="status" aria-live="polite"></p></div>
      </form>
<?php endif; ?>
      <ol class="avle-posts">
<?php foreach (array_reverse($replies) as $p): ?>
        <li><div class="avle-post-h"><b><?= e((string) ($p['author'] ?? 'Learner')) ?></b><span class="av-num"><?= e(substr((string) $p['created_at'], 0, 10)) ?></span></div><div class="avle-post-b"><?= nl2br(e((string) $p['body'])) ?></div></li>
<?php endforeach; ?>
<?php if (!$replies): ?>        <li class="avle-posts-none">No responses yet — be the first.</li>
<?php endif; ?>
      </ol>
    </section>
<?php endif; ?>

<?php if ($user && $graded): ?>
    <div class="avle-done" data-avle-done<?= !empty($progress['complete']) ? '' : ' hidden' ?>>
      <span>You’ve finished the lessons of <strong><?= e((string) $course['title']) ?></strong>. This course is graded: your certificate comes with passing its graded work.</span>
      <a class="avle-btn avle-btn--gold" href="<?= e($gradesUrl) ?>">See your grades →</a>
    </div>
<?php elseif ($user): ?>
    <div class="avle-done" data-avle-done<?= $lms->getCertificate((int) $user['id'], (int) $course['id']) ? '' : ' hidden' ?>>
      <span>You’ve completed <strong><?= e((string) $course['title']) ?></strong> — your certificate is ready.</span>
      <a class="avle-btn avle-btn--gold" href="<?= e(academy_url($courseSlug . '/certificate')) ?>" target="_blank" rel="noopener">Get your certificate →<span class="av-sr"> (opens in a new tab)</span></a>
    </div>
<?php endif; ?>
<?php if ($next): [$ntl, $ntg] = avle_type((string) ($next['type'] ?? 'reading')); ?>
    <section class="avle-upnext" data-avle-upnext data-next-url="<?= e($nextUrl) ?>" aria-labelledby="avle-upnext-t" hidden>
      <div class="avle-upnext-k" data-avle-upnext-k>Up next</div>
      <h2 class="avle-upnext-t" id="avle-upnext-t"><?= e((string) $next['title']) ?></h2>
      <div class="avle-upnext-m"><span aria-hidden="true"><?= $ntg ?></span> <?= e($ntl) ?><?= (int) ($next['duration_min'] ?? 0) ? ' · ' . (int) $next['duration_min'] . ' min' : '' ?> · Lesson <?= $lessonNum + 1 ?> of <?= $lessonTotal ?></div>
      <div class="avle-upnext-b">
        <button type="button" class="avle-upnext-alt" data-avle-upnext-cancel>Cancel</button>
        <a class="avle-upnext-go" href="<?= e($nextUrl) ?>">Next lesson</a>
      </div>
    </section>
<?php endif; ?>
  </div>

  <div class="avle-bar-wrap" data-bottom-ui>
    <div class="avle-barline<?= $lType === 'video' ? ' avle-barline--video' : '' ?>">
<?php if ($prev): ?>      <a class="avle-btn avle-btn--line avle-btn--lg" href="<?= e($learnUrl((string) $prev['slug'])) ?>" data-avle-prev><span aria-hidden="true">← </span>Previous<span class="av-sr"> lesson: <?= e((string) $prev['title']) ?></span></a>
<?php endif; ?>
      <div class="avle-bar-r">
        <span class="avle-keys" aria-hidden="true">N next · P prev<?= $selfComplete ? ' · K complete' : '' ?> · S contents</span>
<?php if ($selfComplete && $canWork): /* Waits until the lesson has been open long enough (CourseRules::secondsLeft); the server checks again. */ ?>
<?php if ($wait > 0): ?>        <span class="avle-wait" id="avle-wait" data-avle-wait="<?= (int) $wait ?>">You can mark this complete in <?= e(CourseRules::wait($wait)) ?>.</span>
<?php endif; ?>
<?php if ($needEnd !== ''): ?>        <span class="avle-wait" id="avle-need-end" data-avle-need-end="<?= e($needEnd) ?>" aria-live="polite"><?= $needEnd === 'video' ? 'Watch the video through to finish this lesson.' : 'Read to the end of the lesson to finish it.' ?></span>
<?php endif; ?>
<?php $blocked = $wait > 0 || $needEnd !== ''; $describedBy = trim(($wait > 0 ? 'avle-wait ' : '') . ($needEnd !== '' ? 'avle-need-end' : '')); ?>
        <button type="button" class="avle-btn avle-btn--lg" data-avle-complete data-done="<?= $isDone ? '1' : '0' ?>"<?= $next ? ' data-next="' . e($nextUrl) . '"' : '' ?><?= $blocked ? ' aria-disabled="true" aria-describedby="' . e($describedBy) . '"' : '' ?>><?= $isDone ? 'Completed' : 'Mark complete' . ($next ? ' & continue' : '') ?></button>
<?php elseif ($selfComplete): ?>
        <span class="avle-qstatus" data-avle-qstatus><?= $user ? 'Start learning to save progress' : 'Sign in to save progress' ?></span>
<?php else: ?>
        <span class="avle-qstatus<?= $isDone ? ' is-done' : '' ?>" data-avle-qstatus><?= $isDone ? 'Completed' : ($quiz ? 'Quiz required' : ($lType === 'assignment' ? 'Submission required' : 'Response required')) ?></span>
<?php endif; ?>
<?php if ($next): ?>        <a class="avle-btn avle-btn--line avle-btn--lg" href="<?= e($nextUrl) ?>" data-avle-next>Next<span class="av-sr"> lesson: <?= e((string) $next['title']) ?></span><span aria-hidden="true"> →</span></a>
<?php endif; ?>
      </div>
    </div>
  </div>
<?php endif; ?>
</main>
<?php /* The player's contentinfo: the same three ways to help as every other footer. */ ?>
<footer class="avle-foot">
  <a href="/accessibility/">Accessibility</a><?= A11y::footerLink() ?><a href="/privacy-policy/">Privacy</a>
</footer>
</div>

<?php if ($coachOn): ?>
<?php /* THE COACH. A drawer beside the lesson, not a box at the bottom of
         it: a learner who is stuck is stuck HERE, with the paragraph still
         in front of them, and a panel they have to scroll past the whole
         lesson to reach is one they will not use.

         It is a conversation — earlier turns travel with each question, so
         "say that again, simpler" means something. The four quick actions
         are the four things people actually ask for.

         PRACTICE IS NOT ASSESSMENT: "Quiz me" asks and responds and records
         nothing. Graded quizzes are the lesson's own, and a person wrote
         them. lib/LmsCoach.php cannot reach a grade. */ ?>
<aside class="avle-coach" id="avle-coach" aria-labelledby="avle-coach-h" data-avle-coach hidden
       data-course="<?= e($courseSlug) ?>" data-lesson="<?= e($lessonSlug) ?>" data-forum="<?= e($forumUrl) ?>">
  <div class="avle-coach-hd">
    <div>
      <h2 id="avle-coach-h">Study coach</h2>
      <p class="avle-coach-tag">AI · reads this lesson only · never marks your work</p>
    </div>
    <button type="button" class="avle-icon" data-avle-coach-close aria-label="Close the coach"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg></button>
  </div>
  <div class="avle-coach-log" data-avle-coach-log role="log" aria-live="polite">
    <p class="avle-coach-hello">Ask me anything about <strong><?= e((string) $lesson['title']) ?></strong>. I read this lesson and nothing else — if you need something it does not cover, or you want a person, the <a href="<?= e($forumUrl) ?>">course discussions</a> are where a person will see it.</p>
  </div>
  <div class="avle-coach-acts" data-avle-coach-acts>
    <button type="button" class="avle-chip" data-coach-mode="summarise">Summarise it</button>
    <button type="button" class="avle-chip" data-coach-mode="simpler">Explain it simply</button>
    <button type="button" class="avle-chip" data-coach-mode="example">Give an example</button>
    <button type="button" class="avle-chip" data-coach-mode="quiz">Quiz me</button>
  </div>
  <form class="avle-coach-form" data-avle-coach-form>
    <label class="av-sr" for="avle-coach-q">Your message to the coach</label>
    <textarea id="avle-coach-q" rows="2" maxlength="<?= (int) LmsCoach::MAX_QUESTION ?>" placeholder="Ask about this lesson…"></textarea>
    <button type="submit" class="avle-btn" data-avle-coach-send>Send</button>
  </form>
</aside>
<?php endif; ?>
<?php if ($canAccess): ?>
<aside class="avle-notes" id="avle-notes" aria-labelledby="avle-notes-h" data-avle-notes hidden
       data-key="av.notes.<?= e($courseSlug) ?>.<?= e($lessonSlug) ?>" data-remote="<?= $user ? '1' : '0' ?>" data-lesson-title="<?= e((string) $lesson['title']) ?>">
  <div class="avle-notes-h"><h2 id="avle-notes-h">My notes</h2><button type="button" class="avle-icon" data-avle-notes-close aria-label="Close notes"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg></button></div>
  <p class="avle-notes-s">Saved per lesson · <?= e((string) $lesson['title']) ?><span data-avle-notes-status role="status" aria-live="polite"></span></p>
  <label class="av-sr" for="avle-notes-area">Notes for this lesson</label>
  <textarea id="avle-notes-area" data-avle-notes-area placeholder="<?= $user ? 'Write what you’re learning… Saved to your account and synced across your devices.' : 'Write what you’re learning… Saved on this device — sign in to sync your notes.' ?>"><?= e($savedNote) ?></textarea>
  <button type="button" class="avle-btn avle-btn--line avle-btn--lg" data-avle-notes-dl>Download all notes</button>
</aside>
<?php endif; ?>
</div>
<div class="avle-toast" data-avac-toast role="status" aria-live="polite" hidden></div>
</body>
</html>
