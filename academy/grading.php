<?php
/**
 * academy/grading.php — /academy/teach/grading, kept only so old links work.
 *
 * Marking happens in one place: the teach console's Marking tab
 * (academy/teach.php → _teach_grading.php), which lists graded-item work and,
 * under "Lesson assignments", the older per-lesson submissions
 * (lib/LmsCourseware). Someone on one course's team goes straight to that
 * course's Marking tab; anyone else to the teach dashboard, which signs them
 * in if needed.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';

$u = LmsAuth::user();
$to = academy_url('teach/');
if ($u && !LmsAuth::atLeast($u, 'coordinator')) {
    $mine = CourseTeam::coursesFor((int) $u['id']);
    if (count($mine) === 1) $to = academy_url('teach/' . $mine[0]['slug'] . '/') . '?tab=marking';
}
header('Cache-Control: no-store');
header('Location: ' . $to, true, 302);
exit;
