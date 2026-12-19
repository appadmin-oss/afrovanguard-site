<?php
/**
 * academy/course.php — one programme. /academy/<slug>/ (or ?slug=<slug>).
 *
 * Rebuilt to the design "Afrovanguard Course" inside the shared Home chrome.
 * Sections: course hero → body (Overview · Curriculum · Certificate tabs, FAQ)
 * with the sticky enrol card → Keep learning. Data as v1: AcademyRepository
 * (course, others), LmsRepository (curriculum, lesson + enrolment counts,
 * progress, access, membership, instructor), LmsAuth. Every access branch of
 * v1 is kept: open / tracked / membership / paid (checkout) / restricted (pass
 * code) and the lead-capture form for a programme with no lessons yet.
 * Styles: academy/avac.css + academy/avco.css · behaviour: avac.js + avco.js.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';
require_once AV_ROOT . '/lib/partials.php';
require_once AV_ROOT . '/partials/avh-chrome.php';
require_once __DIR__ . '/_avac.php';

$slug = preg_replace('/[^a-z0-9\-]/', '', strtolower((string) ($_GET['slug'] ?? '')));
$repo = new AcademyRepository();
$c = $slug ? $repo->bySlug($slug) : null;
if (!$c) {
    require_once AV_ROOT . '/lib/errors.php';
    av_error_render(404);
    exit;
}

$S = rtrim(SITE_URL, '/');
$canonical = $S . '/academy/' . $c['slug'] . '/';
$ogImage = ($c['og_image'] ?? '') ?: ($S . '/academy/og/' . $c['slug'] . '.png');
$outcomes = array_values(array_filter(array_map('trim', preg_split('/\r?\n/', (string) ($c['outcomes'] ?? '')))));
$lms = new LmsRepository();
$user = LmsAuth::user();
$id = (int) $c['id'];
$curriculum = $lms->curriculum($id);
$lessonTotal = $lms->lessonCount($id);
$ordered = $lms->orderedLessons($id);
$access = (string) ($c['access_type'] ?? 'open');
$am = avac_access($access);
$progress = ($user && $lessonTotal) ? $lms->progress((int) $user['id'], $id) : null;
$doneIds = $progress['ids'] ?? [];
$firstLesson = $ordered[0]['slug'] ?? '';
$moduleCount = count($curriculum);
$totalMins = 0;
foreach ($curriculum as $m) { foreach ($m['lessons'] as $l) { $totalMins += (int) ($l['duration_min'] ?? 0); } }

$isMember = $user ? ($lms->isMember((int) $user['id']) || LmsAuth::isOrgMember($user)) : false;
$hasAccess = $user && $lms->canAccess($user, $c, ['is_preview' => 0]);
$price = (int) ($c['price_ngn'] ?? 0);
$ngn = static fn(int $n): string => '₦' . number_format($n);
$enrolledCount = $lms->enrolledCount($id);
/* The teaching team, lead first (lib/CourseTeam). The hero names them all;
   the overview lists each with their role. */
$team = CourseTeam::members($id);
$instructorName = $team ? implode(', ', array_map(static fn($m) => (string) $m['name'], $team)) : null;
$graded = Grading::hasGradedItems($id);
/* Learners' feedback (lib/LearnerFeedback): no stars and no averages. Only
   approved feedback a learner said may be quoted appears, as a testimonial;
   and a learner who qualifies is invited to give feedback. */
$testimonials = LearnerFeedback::testimonials($id);
$inviteFeedback = $user && LearnerFeedback::shouldInvite($id, (int) $user['id']);
$started = $progress && !empty($progress['completed']);
// Certificate-ready: all lessons on an ungraded course; every item passed and the pass mark on a graded one.
$complete = $user ? $lms->certificateEligible((int) $user['id'], $id) : false;
$certUrl = academy_url($c['slug'] . '/certificate');
$cw = new LmsCourseware(null, $lms);
$skills = LmsCourseware::skills($c);
$prereqs = LmsCourseware::prerequisites($c);
$rating = $cw->ratingSummary($id);
$reviews = $cw->reviews($id, 12);
$canReview = $user && $cw->canReview((int) $user['id'], $id);
$myReview = $user ? $cw->myReview((int) $user['id'], $id) : null;
$partOf = $cw->programmesFor($id);
$certified = $user ? (bool) $lms->getCertificate((int) $user['id'], $id) : false;
$grades = ($user && $progress && $started) ? $cw->grades((int) $user['id'], $c) : null;
/* Duration, delivery, pass mark and price come from one place (lib/CourseFacts). */
$cf = CourseFacts::of($c, $curriculum);
$passMark = $cf['pass_mark'];
$enrolled = $user && CourseRules::enrolled((int) $user['id'], $id);
/* Signed in with access but not enrolled: "Start learning" is a form that enrols (academy/learn.php). */
/* The course's dates (lib/CourseSchedule, ADR 0077). Nobody new enrols outside
   the window; staff and anyone already enrolled are not held. The server
   refuses the same things (CourseRules::start, pay_init); this only says so. */
$sched = CourseSchedule::view($c);
$datesHold = !$enrolled && $sched['enrol'] !== 'open' && !CourseRules::isStaff($user, $c)
    && !($user && CourseRules::hasException((int) $user['id'], $id, 'dates'));
$waiting = $datesHold && $user && CourseSchedule::waiting((int) $user['id'], $id);
if ($enrolled && $sched['run'] === 'soon') $schedLine = 'You are enrolled. The course starts on ' . CourseSchedule::when(CourseSchedule::times($c)['starts_at']) . '.';
elseif ($enrolled && $sched['run'] === 'ended') $schedLine = $sched['line'] . ' You can still read the lessons.';
else $schedLine = $sched['line'];
$canStart = $user && !$enrolled && $hasAccess && $firstLesson !== '' && !$datesHold;
/* What a learner will do, counted by kind — the syllabus header. */
$kinds = ['video' => 0, 'reading' => 0, 'quiz' => 0, 'practice' => 0, 'assignment' => 0, 'discussion' => 0];
foreach ($curriculum as $m) { foreach ($m['lessons'] as $l) { $kinds[(string) ($l['type'] ?? 'reading')] = ($kinds[(string) ($l['type'] ?? 'reading')] ?? 0) + 1; } }
$kindLabel = ['video' => 'video', 'reading' => 'reading', 'quiz' => 'graded quiz', 'practice' => 'practice quiz', 'assignment' => 'assignment', 'discussion' => 'discussion prompt'];
$hasGraded = $kinds['quiz'] + $kinds['assignment'] > 0;
$fmtMins = static fn(int $m): string => $m >= 60 ? (intdiv($m, 60) . ' hr' . ($m % 60 ? ' ' . ($m % 60) . ' min' : '')) : $m . ' min';

/* Primary call to action: the same rules as v1. */
$resumeUrl = $firstLesson ? academy_url($c['slug'] . '/learn/' . $firstLesson) : '#enrol';
$ctaLabel = 'Enrol now';
if ($lessonTotal && $firstLesson) {
    if ($started) $ctaLabel = 'Continue learning';
    elseif ($hasAccess || $access === 'open' || $access === 'tracked') $ctaLabel = 'Start learning';
}
$heroHref = ($lessonTotal && $firstLesson) ? $resumeUrl : '#enrol';
$heroLabel = ($lessonTotal && $firstLesson) ? $ctaLabel : 'Apply / enrol';
// A gated course the learner cannot open yet sends the hero button to the enrol card.
if ($lessonTotal && $firstLesson && !$hasAccess && !in_array($access, ['open', 'tracked'], true)) { $heroHref = '#enrol'; }
// Enrolment not open: the hero button goes to the dates in the enrol card.
if ($datesHold) { $heroHref = '#enrol'; $heroLabel = $sched['enrol'] === 'soon' ? 'See when enrolment opens' : 'See course dates'; }

/* Price block. */
if ($access === 'paid') { $priceBig = $cf['price']['label']; $priceNote = $cf['price']['note']; }
elseif ($access === 'membership') { $priceBig = AcademyDonation::headline(); $priceNote = AcademyDonation::note(); }
elseif ($access === 'restricted') { $priceBig = 'Restricted'; $priceNote = $hasAccess ? 'Access unlocked.' : 'Invite or pass required.'; }
else { $priceBig = 'Free'; $priceNote = $access === 'tracked' ? ($user ? 'Free — your progress is saved to your account.' : 'Free to join — sign in to save your progress.') : 'Open programme — start straight away.'; }
// Outside the enrolment window "start straight away" is not true (ADR 0077).
if ($datesHold && in_array($access, ['open', 'tracked'], true)) $priceNote = 'Free to join while enrolment is open.';

$facts = array_column($sched['rows'], 1, 0) + array_filter([
    'Level' => (string) ($c['level'] ?? ''), 'Delivery' => $cf['delivery'],
    'Length' => $cf['length'], 'Language' => (string) ($c['language'] ?? 'English'),
    'Modules' => $moduleCount ? (string) $moduleCount : '', 'Lessons' => $lessonTotal ? (string) $lessonTotal : '',
    'Pace' => $cf['pace'] !== '' ? 'Suggested ' . $cf['pace'] : '',
    'Location' => $cf['location'],
    'Programme' => $cf['programme'] !== '' ? 'Also runs ' . $cf['programme'] : '',
    'Certificate' => $hasGraded ? 'Yes — pass with ' . $passMark . '%' : 'Yes, on completion',
]);
$badges = array_filter([$sched['badge'], (string) ($c['level'] ?? ''), $cf['delivery'], $cf['length'], $lessonTotal ? avac_plural($lessonTotal, 'lesson') : '']);

$faqs = [
    ['Do I earn a certificate?', $hasGraded
        ? 'Yes. Complete every item and pass the graded work — an overall grade of ' . $passMark . '% or more, with every graded quiz and assignment passed — to earn a verifiable certificate with a unique serial.'
        : 'Yes. Complete every lesson to earn a verifiable Afrovanguard Academy certificate with a unique serial you can share on LinkedIn and your CV.'],
    ['How much does it cost?', $access === 'paid'
        ? 'This programme is ' . ($price > 0 ? $ngn($price) . ' (one-time)' : 'paid') . '. Academy members get it included — see membership.'
        : ($access === 'membership'
            ? 'This programme is included with Academy membership. ' . AcademyDonation::summary() . '.'
            : ($access === 'restricted'
                ? 'This programme is restricted to invited members or those holding a pass.'
                : 'This programme is free. ' . ($access === 'tracked' ? 'Create a free account to save your progress and earn your certificate.' : 'You can start straight away.')))],
    ['How long does it take?', $lessonTotal
        ? 'The lessons add up to ' . $cf['length'] . ', across ' . avac_plural($lessonTotal, 'lesson') . '. It is self-paced' . ($cf['pace'] !== '' ? ' — we suggest ' . $cf['pace'] : '') . ', so you can learn on your own schedule.'
        : ($cf['length'] !== '' ? 'About ' . strtolower($cf['length']) . '.' : 'The team will confirm the schedule when you apply.')],
    ['Do I need any prior experience?', $prereqs
        ? 'You should have: ' . implode('; ', $prereqs) . '.'
        : 'This programme is pitched at ' . strtolower((string) $c['level']) . '. Come curious and ready to build — we take it step by step.'],
];

$othersRows = avac_decorate($repo->others($c['slug']), $lms, $user);

$courseSchema = [
    '@type' => 'Course', 'name' => $c['title'], 'description' => $c['summary'],
    'provider' => ['@type' => 'Organization', 'name' => 'Afrovanguard', '@id' => SITE_URL . '/#organization'],
    'url' => $canonical,
    'hasCourseInstance' => array_filter(['@type' => 'CourseInstance', 'courseMode' => $lessonTotal ? 'online' : (string) $c['format'],
        'courseWorkload' => $cf['minutes'] > 0 ? 'PT' . intdiv($cf['minutes'], 60) . 'H' . ($cf['minutes'] % 60) . 'M' : null,
        'location' => $cf['location'] !== '' ? $cf['location'] : null]),
];
/* Free or not from the access rule and the naira price, never the free-text label. */
$courseSchema['isAccessibleForFree'] = $cf['price']['free'];
if (($cf['price']['amount'] ?? 0) > 0) $courseSchema['offers'] = ['@type' => 'Offer', 'category' => $access === 'paid' ? 'Paid' : 'Subscription', 'price' => $cf['price']['amount'], 'priceCurrency' => 'NGN'];
if ($rating['count'] > 0) $courseSchema['aggregateRating'] = ['@type' => 'AggregateRating', 'ratingValue' => $rating['avg'], 'ratingCount' => $rating['count'], 'bestRating' => 5, 'worstRating' => 1];
if ($skills) $courseSchema['teaches'] = $skills;
if (!empty($c['language'])) $courseSchema['inLanguage'] = (string) $c['language'];
$crumbs = schema_breadcrumb([
    ['name' => 'Home', 'url' => $S . '/'],
    ['name' => 'Academy', 'url' => $S . '/academy/'],
    ['name' => $c['title'], 'url' => $canonical],
]);

avac_head([
    'title' => $c['title'] . ' — Afrovanguard Academy',
    'desc' => (string) $c['summary'],
    'canonical' => $canonical, 'image' => $ogImage, 'image_alt' => (string) $c['title'],
    'keywords' => $c['title'] . ', ' . $c['category'] . ', Afrovanguard Academy, free training, Lagos',
    'jsonld' => [schema_org(), $courseSchema, $crumbs],
    'css' => ['/assets/site/avh.css', '/academy/avac.css', '/academy/avco.css'],
    'js'  => ['/assets/site/avh.js', '/academy/avac.js', '/academy/avco.js'],
]);
$cta = trim((string) ($c['cta_url'] ?? ''));
// The NGV course card was seeded with the retired bit.ly/ngv → WhatsApp group link (Ngv::mendApplyUrl).
if ($cta !== '' && class_exists('Ngv')) $cta = Ngv::mendApplyUrl($cta);
$startCsrf = $canStart ? av_csrf_token() : '';
$startBtn = static function (string $cls) use ($resumeUrl, $started, $canStart, $startCsrf): void {
    if ($canStart) {   // enrols, then opens the first lesson (academy/learn.php handles the POST)
        echo '<form method="post" action="' . e($resumeUrl) . '" class="avco-startform"><input type="hidden" name="avle_action" value="start"><input type="hidden" name="csrf" value="' . e($startCsrf) . '">'
           . '<button type="submit" class="' . e($cls) . '">Start learning →</button></form>';
        return;
    }
    echo '<a class="' . e($cls) . '" href="' . e($resumeUrl) . '">' . ($started ? 'Continue learning' : 'Start learning') . ' →</a>';
};
?>
<body class="avh avac avco" id="top" data-slug="<?= e((string) $c['slug']) ?>">
<a class="avh-skip" href="#main">Skip to main content</a>
<div class="avh-page">
<?php avh_nav(avh_here()); ?>
<main id="main" tabindex="-1">
<?php avac_pay_flash('avac-flash'); ?>

<header class="avco-hero avh-pad">
  <div class="avh-topo" data-avh-topo="light" data-seed="7" aria-hidden="true"></div>
  <div class="avh-wrap">
    <nav aria-label="Breadcrumb"><ol class="avac-crumbs avco-crumbs" role="list"><li><a href="/academy/">Academy</a></li><li><span aria-current="page"><?= e((string) $c['title']) ?></span></li></ol></nav>
    <div class="avco-hero-grid">
      <div class="avco-hero-copy">
        <div class="avac-eyebrow"><?= e((string) $c['category']) ?> · Afrovanguard Academy</div>
        <h1><?= e((string) $c['title']) ?></h1>
        <p class="avco-dek"><?= e((string) $c['summary']) ?></p>
        <div class="avco-badges">
<?php foreach ($badges as $b): ?>          <span><?= e($b) ?></span>
<?php endforeach; ?>
          <span class="avco-badge-price"><?= e($access === 'paid' ? avac_price($c) : $am['label']) ?></span>
        </div>
        <div class="avac-btns">
<?php if ($canStart && $heroHref === $resumeUrl): $startBtn('avac-btn'); else: ?>          <a class="avac-btn" href="<?= e($heroHref) ?>"><?= e($heroLabel) ?> →</a>
<?php endif; ?>
<?php if ($cta !== ''): ?>          <a class="avac-btn avac-btn--line" href="<?= e($cta) ?>" target="_blank" rel="noopener">Programme site ↗<span class="av-sr"> (opens in a new tab)</span></a>
<?php endif; ?>
        </div>
<?php if ($rating['count'] > 0): ?>        <p class="avco-rating"><?= avac_stars((float) $rating['avg'], (int) $rating['count']) ?> <a href="#reviews" data-avco-goto="reviews">Read reviews</a></p>
<?php endif; ?>
<?php if ($partOf): ?>        <p class="avco-partof">Part of <?php foreach ($partOf as $pi => $po): ?><?= $pi ? ', ' : '' ?><a href="/academy/programmes/<?= e(rawurlencode((string) $po['slug'])) ?>/"><?= e((string) $po['title']) ?></a><?php endforeach; ?></p>
<?php endif; ?>
        <p class="avco-trust"><span class="avac-live" aria-hidden="true"></span><?= $enrolledCount > 0 ? '<b class="av-num">' . e(number_format($enrolledCount)) . '</b> already enrolled' : 'New programme — be among the first' ?> · <?= $hasGraded ? 'Graded · certificate when you pass' : 'Certificate on completion' ?><?= $instructorName ? ' · Taught by ' . e($instructorName) : '' ?></p>
      </div>
      <div class="avco-hero-media"><?= avac_cover($c, 'avco-hero-img') ?></div>
    </div>
  </div>
</header>

<section class="avco-body avh-pad">
  <div class="avh-wrap avco-layout">
    <div class="avco-main">
      <div class="avco-tabs" role="tablist" aria-label="Course sections">
        <button type="button" class="avco-tab" role="tab" id="avco-t-overview" aria-controls="avco-p-overview" aria-selected="true" data-avco-tab="overview">Overview</button>
<?php if ($curriculum): ?>        <button type="button" class="avco-tab" role="tab" id="avco-t-curriculum" aria-controls="avco-p-curriculum" aria-selected="false" tabindex="-1" data-avco-tab="curriculum">Syllabus</button>
<?php endif; ?>
        <button type="button" class="avco-tab" role="tab" id="avco-t-certificate" aria-controls="avco-p-certificate" aria-selected="false" tabindex="-1" data-avco-tab="certificate">Certificate</button>
        <button type="button" class="avco-tab" role="tab" id="avco-t-reviews" aria-controls="avco-p-reviews" aria-selected="false" tabindex="-1" data-avco-tab="reviews">Reviews<?= $rating['count'] ? ' (' . (int) $rating['count'] . ')' : '' ?></button>
      </div>

      <section class="avco-panel" role="tabpanel" id="avco-p-overview" aria-labelledby="avco-t-overview" data-avco-panel="overview">
<?php if ($outcomes): ?>
        <div>
          <h2 class="avco-h2">What you’ll learn</h2>
          <ul class="avco-learn" role="list">
<?php foreach ($outcomes as $o): ?>            <li><?= e($o) ?></li>
<?php endforeach; ?>
          </ul>
        </div>
<?php endif; ?>
<?php if ($skills): ?>
        <div>
          <h2 class="avco-h2">Skills you’ll gain</h2>
          <ul class="avco-skills" role="list">
<?php foreach ($skills as $sk): ?>            <li><?= e($sk) ?></li>
<?php endforeach; ?>
          </ul>
        </div>
<?php endif; ?>
<?php if (trim(strip_tags((string) ($c['body_html'] ?? ''))) !== ''): ?>
        <div class="avco-about"><?= $c['body_html'] ?></div>
<?php endif; ?>
<?php if ($prereqs): ?>
        <div>
          <h2 class="avco-h2">Before you start</h2>
          <ul class="avco-pre">
<?php foreach ($prereqs as $pq): ?>            <li><?= e($pq) ?></li>
<?php endforeach; ?>
          </ul>
        </div>
<?php endif; ?>
<?php if ($team): ?>
        <div class="avco-team">
          <div class="avco-ins-k"><?= count($team) > 1 ? 'Your teaching team' : 'Your instructor' ?></div>
<?php foreach ($team as $m): ?>
          <div class="avco-instructor">
            <span class="avco-avatar" aria-hidden="true"><?= e(mb_substr((string) $m['name'], 0, 1)) ?></span>
            <div><div class="avco-ins-n"><?= e((string) $m['name']) ?></div><div class="avco-ins-r"><?= e(CourseTeam::label((string) $m['role'])) ?> · Afrovanguard Academy</div></div>
          </div>
<?php endforeach; ?>
        </div>
<?php else: ?>
        <div class="avco-instructor">
          <span class="avco-avatar" aria-hidden="true">A</span>
          <div><div class="avco-ins-k">Your instructor</div><div class="avco-ins-n">The Afrovanguard Academy Faculty</div><div class="avco-ins-r">Practitioners and mentors raising one million incorruptible leaders</div></div>
        </div>
<?php endif; ?>
<?php if ($inviteFeedback): ?>
        <p class="avco-rate">Tell the course team what is working and what could be clearer. <a href="<?= e(academy_url($c['slug'] . '/grades/?feedback=1')) ?>">Give feedback on this course →</a></p>
<?php endif; ?>
<?php if ($testimonials): ?>
        <div class="avco-quotes">
          <h2 class="avco-h2">What learners say</h2>
<?php foreach ($testimonials as $t): ?>
          <figure class="avco-review">
            <blockquote><?= nl2br(e($t['text'])) ?></blockquote>
            <figcaption><?= e($t['who']) ?> · <?= e($t['month']) ?> · Shared with permission</figcaption>
          </figure>
<?php endforeach; ?>
        </div>
<?php endif; ?>
      </section>

<?php if ($curriculum): ?>
      <section class="avco-panel" role="tabpanel" id="avco-p-curriculum" aria-labelledby="avco-t-curriculum" data-avco-panel="curriculum" hidden>
        <h2 class="avco-h2 avco-h2--tight">Syllabus</h2>
        <p class="avco-sub av-num"><?= e(avac_plural($moduleCount, 'module')) ?> · <?= e(avac_plural($lessonTotal, 'item')) ?><?= $totalMins ? ' · ' . e($fmtMins($totalMins)) : '' ?> · self-paced<?= $cf['pace'] !== '' ? ', suggested ' . e($cf['pace']) : '' ?></p>
        <p class="avco-kinds"><?= e(implode(' · ', array_map(static fn($k, $n) => avac_plural($n, $kindLabel[$k]), array_keys(array_filter($kinds)), array_filter($kinds)))) ?></p>
<?php if ($progress): ?>
        <div class="avac-prog avco-prog"><span class="av-num"><?= (int) $progress['completed'] ?>/<?= (int) $progress['total'] ?> done</span><span class="avac-bar"><span style="width:<?= (int) $progress['pct'] ?>%"></span></span><span class="av-num"><?= (int) $progress['pct'] ?>%</span></div>
<?php if ($complete): ?>
<?php if ($certified): ?>        <div class="avco-done">You’ve passed this course. <a href="<?= e($certUrl) ?>" target="_blank" rel="noopener">Get your certificate →</a></div>
<?php else: ?>        <div class="avco-done">Every item is done. <a href="<?= e(academy_url($c['slug'] . '/grades')) ?>">Check your grades →</a></div>
<?php endif; ?>
<?php endif; ?>
<?php endif; ?>
<?php $n = 0; $openMap = $lms->canAccessMany($user, $c, $ordered); foreach ($curriculum as $mi => $m):
        $mDone = 0; $mMins = 0; foreach ($m['lessons'] as $l) { if (in_array((int) $l['id'], $doneIds, true)) $mDone++; $mMins += (int) $l['duration_min']; }
        $objs = LmsCourseware::objectives($m); ?>
        <div class="avco-modbox">
        <h3 class="avco-mod"><span><span class="avco-mod-k">Module <?= $mi + 1 ?></span><?= e((string) $m['title']) ?></span><span class="av-num"><?= $progress ? $mDone . '/' : '' ?><?= e(avac_plural(count($m['lessons']), 'item')) ?><?= $mMins ? ' · ' . e($fmtMins($mMins)) : '' ?></span></h3>
<?php if (trim((string) ($m['summary'] ?? '')) !== ''): ?>        <p class="avco-mod-s"><?= e((string) $m['summary']) ?></p>
<?php endif; ?>
<?php if ($objs): ?>        <details class="avco-objs"><summary>Learning objectives</summary><ul>
<?php foreach ($objs as $ob): ?>          <li><?= e($ob) ?></li>
<?php endforeach; ?>        </ul></details>
<?php endif; ?>
        <ol class="avco-lessons" role="list">
<?php foreach ($m['lessons'] as $l):
            $n++;
            $lOpen = $openMap[(int) $l['id']] ?? false;
            $done = in_array((int) $l['id'], $doneIds, true);
            $type = (string) ($l['type'] ?? 'reading');
            $sub = array_filter([ucfirst($kindLabel[$type] ?? $type), (int) $l['duration_min'] ? (int) $l['duration_min'] . ' min' : '', !empty($l['is_preview']) ? 'Preview · open to everyone' : ($lOpen ? '' : 'Locked')]); ?>
          <li><a class="avco-lesson<?= $done ? ' is-done' : '' ?><?= $lOpen ? '' : ' is-locked' ?>" href="<?= e(academy_url($c['slug'] . '/learn/' . $l['slug'])) ?>">
            <span class="avco-n av-num"><?= str_pad((string) $n, 2, '0', STR_PAD_LEFT) ?></span>
            <span><span class="avco-lt"><?= e((string) $l['title']) ?></span><span class="avco-ls"><?= e(implode(' · ', $sub)) ?></span></span>
            <span class="avco-li" aria-hidden="true"><?= $done ? '✓' : ($lOpen ? '▶' : '—') ?></span><?= $done ? '<span class="av-sr"> (completed)</span>' : ($lOpen ? '' : '<span class="av-sr"> (locked)</span>') ?>
          </a></li>
<?php endforeach; ?>
        </ol>
        </div>
<?php endforeach; ?>
      </section>
<?php endif; ?>

      <section class="avco-panel" role="tabpanel" id="avco-p-certificate" aria-labelledby="avco-t-certificate" data-avco-panel="certificate" hidden>
        <h2 class="avco-h2 avco-h2--tight">Your certificate</h2>
<?php if ($graded): ?>
        <p class="avco-lede"><?= $graded ? 'Pass every graded item and reach the course pass mark to earn a verifiable Afrovanguard Academy certificate showing your grade.' : 'Complete every lesson to earn a verifiable Afrovanguard Academy certificate with a unique serial you can share on LinkedIn and your CV.' ?></p>
<?php if ($graded && $user): ?>        <p><a class="avac-more" href="<?= e(academy_url($c['slug'] . '/grades/')) ?>">Your grades →</a></p>
<?php endif; ?>
<?php else: ?>
        <p class="avco-lede"><?= $hasGraded ? 'Complete every item and pass the graded work (' . $passMark . '% overall, every graded item passed) to earn' : 'Complete every lesson to earn' ?> a verifiable Afrovanguard Academy certificate with a unique serial you can share on LinkedIn and your CV.</p>
<?php if ($hasGraded && $user): ?>        <p><a class="avac-more" href="<?= e(academy_url($c['slug'] . '/grades')) ?>">Your grades →</a></p>
<?php endif; ?>
<?php endif; ?>
<?php if (PanelReview::enabled((int) $c['id'])): /* Phase 3: the presentation gates the certificate */ ?>
        <p class="avco-lede">The course ends with a presentation on what it covered, judged by an independent panel. The certificate is issued once you pass it.<?php if ($user): ?> <a class="avac-more" href="<?= e(PanelReview::learnerUrl((string) $c['slug'])) ?>">Your presentation: brief, booking and result →</a><?php endif; ?></p>
<?php endif; ?>
        <div class="avco-cert" aria-hidden="true">
          <div class="avco-cert-k">Afrovanguard Academy · Certificate of completion</div>
          <div class="avco-cert-n"><?= $user ? e((string) $user['name']) : 'Your name here' ?></div>
          <div class="avco-cert-c">has completed <strong><?= e((string) $c['title']) ?></strong></div>
          <div class="avco-cert-f"><span>Serial · AVA-XXXX-XXXX</span><span>Verify at academy/verify</span></div>
        </div>
<?php if ($certified): ?>
        <a class="avac-btn" href="<?= e($certUrl) ?>" target="_blank" rel="noopener">Get your certificate →</a>
<?php elseif ($progress): ?>
        <p class="avco-sub">You’re <?= (int) $progress['pct'] ?>% through<?= $grades && $grades['graded_count'] ? ', with a grade of ' . (int) $grades['overall'] . '% so far' : '' ?>. <a href="<?= e(academy_url($c['slug'] . '/grades')) ?>">See your grades →</a></p>
<?php endif; ?>
        <a class="avac-more" href="/academy/verify.php">Verify a certificate →</a>
      </section>

      <section class="avco-panel" role="tabpanel" id="avco-p-reviews" aria-labelledby="avco-t-reviews" data-avco-panel="reviews" hidden>
        <h2 class="avco-h2 avco-h2--tight" id="reviews">Learner reviews</h2>
<?php if ($rating['count'] > 0): ?>
        <div class="avco-rsum">
          <div class="avco-rsum-n"><b class="av-num"><?= e(number_format((float) $rating['avg'], 1)) ?></b><span aria-hidden="true">★</span><span class="av-num"><?= e(avac_plural((int) $rating['count'], 'rating')) ?></span></div>
          <ul class="avco-rdist" aria-label="Ratings by stars" role="list">
<?php foreach ($rating['dist'] as $stars => $cnt): $pc = $rating['count'] ? (int) round($cnt / $rating['count'] * 100) : 0; ?>
            <li><span class="av-num"><?= $stars ?> ★</span><span class="avac-bar"><span style="width:<?= $pc ?>%"></span></span><span class="av-num"><?= $pc ?>%</span></li>
<?php endforeach; ?>
          </ul>
        </div>
<?php else: ?>
        <p class="avco-sub avco-sub--flat">No ratings yet.</p>
<?php endif; ?>
<?php if ($canReview): ?>
        <form class="avco-rform" data-avco-review="<?= e((string) $c['slug']) ?>">
          <fieldset><legend><?= $myReview ? 'Update your rating' : 'Rate this course' ?></legend>
            <div class="avco-stars">
<?php for ($st = 5; $st >= 1; $st--): ?>              <input type="radio" id="avco-st<?= $st ?>" name="rating" value="<?= $st ?>"<?= (int) ($myReview['rating'] ?? 0) === $st ? ' checked' : '' ?> required><label for="avco-st<?= $st ?>"><span aria-hidden="true">★</span><span class="av-sr"><?= e(avac_plural($st, 'star')) ?></span></label>
<?php endfor; ?>
            </div>
          </fieldset>
          <label for="avco-rbody">Your review <span>(optional)</span></label>
          <textarea id="avco-rbody" name="body" rows="4" maxlength="2000"><?= e((string) ($myReview['body'] ?? '')) ?></textarea>
          <div class="avco-rfoot"><button type="submit" class="avac-btn">Save review</button><p class="avac-msg" data-avco-review-msg role="status" aria-live="polite"></p></div>
        </form>
<?php elseif (!$user): ?>
        <p class="avco-sub avco-sub--flat"><a href="/login" data-avac-auth="login">Sign in</a> and enrol to rate this course.</p>
<?php endif; ?>
<?php if ($reviews): ?>
        <ul class="avco-reviews" role="list">
<?php foreach ($reviews as $rv): ?>
          <li><div class="avco-rv-h"><span class="avco-rv-s" aria-label="<?= (int) $rv['rating'] ?> out of 5"><?= str_repeat('★', (int) $rv['rating']) ?><span class="avco-rv-off"><?= str_repeat('★', 5 - (int) $rv['rating']) ?></span></span><b><?= e((string) $rv['author']) ?></b><span class="av-num"><?= e(substr((string) $rv['updated_at'], 0, 10)) ?></span></div><p><?= nl2br(e((string) $rv['body'])) ?></p></li>
<?php endforeach; ?>
        </ul>
<?php endif; ?>
      </section>

      <div class="avco-faq">
        <h2 class="avco-h2 avco-h2--tight">Frequently asked questions</h2>
<?php foreach ($faqs as $i => [$q, $a]): ?>
        <div class="avco-q">
          <h3><button type="button" aria-expanded="<?= $i === 0 ? 'true' : 'false' ?>" aria-controls="avco-a<?= $i ?>" data-avco-faq><span><?= e($q) ?></span><span class="avco-plus" aria-hidden="true"></span></button></h3>
          <p id="avco-a<?= $i ?>"<?= $i === 0 ? '' : ' hidden' ?>><?= e($a) ?></p>
        </div>
<?php endforeach; ?>
      </div>
    </div>

    <aside class="avco-side" id="enrol" aria-label="Enrol" data-avac-paycard>
      <p class="avco-price"><?= e($priceBig) ?></p>
<?php if (!$datesHold && $schedLine !== ''): ?>      <p class="avco-when"><?= e($schedLine) ?></p>
<?php endif; ?>
<?php if ($progress): ?>
      <div class="avco-side-prog"><div class="avco-side-row"><span class="av-num"><?= (int) $progress['completed'] ?> of <?= (int) $progress['total'] ?> lessons</span><span class="av-num"><?= (int) $progress['pct'] ?>%</span></div><span class="avac-bar"><span style="width:<?= (int) $progress['pct'] ?>%"></span></span></div>
<?php endif; ?>
<?php if ($datesHold): /* Enrolment is not open (ADR 0077): say when, and offer to tell them. */ ?>
      <p class="avco-state avco-state--lock"><?= e($schedLine) ?></p>
<?php if ($sched['enrol'] === 'soon'): ?>
<?php if ($waiting): ?>
      <p class="avco-state">We will email you when enrolment opens.</p>
<?php elseif ($user): ?>
      <button type="button" class="avco-go" data-avac-notify="<?= e((string) $c['slug']) ?>">Email me when enrolment opens →</button>
<?php else: ?>
      <a class="avco-go" href="/login" data-avac-auth="login">Sign in to be told when it opens →</a>
<?php endif; ?>
<?php endif; ?>
<?php elseif ($access === 'paid'): ?>
<?php if ($hasAccess): ?>
      <p class="avco-state">You’re enrolled — full access unlocked.</p>
<?php if ($firstLesson) $startBtn('avco-go'); ?>
<?php elseif ($user): ?>
      <button type="button" class="avco-go" data-avac-pay="course" data-course="<?= e((string) $c['slug']) ?>">Enrol — <?= $price > 0 ? e($ngn($price)) : 'pay now' ?> →</button>
      <p class="avco-note">Members get this course included. <a href="/academy/#membership">See membership →</a></p>
<?php else: ?>
      <a class="avco-go" href="/login?mode=register" data-avac-auth="register">Create an account to enrol →</a>
      <p class="avco-note">Already have an account? <a href="/login" data-avac-auth="login">Sign in</a></p>
<?php endif; ?>
<?php elseif ($access === 'membership'): ?>
<?php if ($isMember): ?>
      <p class="avco-state">Your membership unlocks this programme.</p>
<?php if ($firstLesson) $startBtn('avco-go'); ?>
<?php elseif ($user): ?>
      <?= AcademyDonation::field('avco-give') ?>
      <button type="button" class="avco-go" data-avac-pay="membership"><?= e(AcademyDonation::buttonLabel()) ?></button>
      <p class="avco-note">Unlocks every members’ programme for a year.</p>
<?php else: ?>
      <a class="avco-go" href="/login?mode=register" data-avac-auth="register">Create an account to join →</a>
      <p class="avco-note">Already a member? <a href="/login" data-avac-auth="login">Sign in</a></p>
<?php endif; ?>
<?php elseif ($access === 'restricted'): ?>
<?php if ($hasAccess): ?>
      <p class="avco-state">You have access to this restricted programme.</p>
<?php if ($firstLesson) $startBtn('avco-go'); ?>
<?php elseif ($user): ?>
      <p class="avco-state avco-state--lock">This programme is restricted. If you were given a pass code, enter it below — otherwise ask an Academy admin to grant you access.</p>
<?php if (trim((string) ($c['pass_code'] ?? '')) !== ''): ?>
      <form class="avco-form" data-avac-pass="<?= e((string) $c['slug']) ?>">
        <label><span class="av-sr">Pass code</span><input name="code" placeholder="Enter your pass code" autocomplete="off" required></label>
        <button type="submit" class="avco-go">Unlock →</button>
      </form>
<?php endif; ?>
<?php else: ?>
      <p class="avco-state avco-state--lock">This is a restricted programme.</p>
      <a class="avco-go" href="/login" data-avac-auth="login">Sign in to continue →</a>
      <p class="avco-note">Access is limited to invited members or those holding a pass.</p>
<?php endif; ?>
<?php else: /* open / tracked */ ?>
<?php if ($lessonTotal && $firstLesson): ?>
<?php if ($canStart): $startBtn('avco-go'); else: ?>      <a class="avco-go" href="<?= e($resumeUrl) ?>"><?= e($ctaLabel) ?> →</a>
<?php endif; ?>
<?php else: ?>
      <p class="avco-state">Free to join. Tell us a little about you and our team will reach out.</p>
      <form class="avco-form" data-avac-lead="<?= e((string) $c['slug']) ?>">
        <label><span class="av-sr">Full name</span><input name="name" placeholder="Full name" required autocomplete="name"></label>
        <label><span class="av-sr">Email address</span><input name="email" type="email" placeholder="Email address" required autocomplete="email"></label>
        <label><span class="av-sr">Phone (optional)</span><input name="phone" placeholder="Phone (optional)" autocomplete="tel"></label>
        <label><span class="av-sr">Why are you interested? (optional)</span><textarea name="note" rows="3" placeholder="Why are you interested? (optional)"></textarea></label>
        <button type="submit" class="avco-go">Submit application →</button>
      </form>
<?php endif; ?>
<?php endif; ?>
<?php if ($cta !== ''): ?>      <a class="avco-site" href="<?= e($cta) ?>" target="_blank" rel="noopener">Programme site ↗<span class="av-sr"> (opens in a new tab)</span></a>
<?php endif; ?>
      <p class="avco-note"><?= e($priceNote) ?><?php if ($access === 'tracked' && !$user && $lessonTotal): ?> <a href="/login" data-avac-auth="login">Sign in</a><?php endif; ?></p>
      <p class="avac-msg" data-avac-msg role="status" aria-live="polite" hidden></p>
      <dl class="avco-facts">
<?php foreach ($facts as $k => $v): ?>        <div><dt><?= e($k) ?></dt><dd><?= e($v) ?></dd></div>
<?php endforeach; ?>
      </dl>
    </aside>
  </div>
</section>

<?php if ($othersRows): ?>
<section class="avco-more avh-pad" aria-labelledby="avco-more-h">
  <div class="avh-topo" data-avh-topo="light" data-seed="11" aria-hidden="true"></div>
  <div class="avh-wrap">
    <div class="avco-more-head"><h2 class="avco-h2 avco-h2--more" id="avco-more-h">Keep learning</h2><a class="avac-more" href="/academy/#catalogue">View the full catalogue →</a></div>
    <ul class="avac-grid" role="list">
<?php foreach ($othersRows as $r) avac_card($r); ?>
    </ul>
  </div>
</section>
<?php endif; ?>

</main>
<?php avac_footer(); ?>
</div>
<div class="avac-toast" data-avac-toast role="status" aria-live="polite" hidden></div>
<script src="<?= e(av_asset('/assets/site/chioma.js')) ?>" defer></script>
<script src="<?= e(av_asset('/assets/site/celebrations.js')) ?>" defer></script>
</body>
</html>
