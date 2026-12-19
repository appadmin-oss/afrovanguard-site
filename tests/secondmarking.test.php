<?php
/**
 * tests/secondmarking.test.php — marking integrity (lib/GradingWork.php,
 * lib/Grading.php): independent marks required per item, release refused
 * until they are in and agreed, disagreements settled by the lead, conflicts
 * of interest, the external examiner, assigned markers, the structured rubric
 * editor, the item form showing one kind's fields, lesson assignments in the
 * one Marking tab, and the old /academy/teach/grading address redirecting.
 *
 * Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);
require_once __DIR__ . '/_grading.php';
require_once AV_ROOT . '/academy/_grading_actions.php';
require_once AV_ROOT . '/academy/_teach_grading.php';

$db = Database::pdo();
Grading::reset(); Grading::ensure();
Grading::setClock(null);
$csrf = av_csrf_token();

$course = gt_course('Second Marking ' . getmypid());
$crow = $db->query('SELECT * FROM courses WHERE id = ' . $course)->fetch(PDO::FETCH_ASSOC);
$lead = gt_user('Lara Lead'); $ins = gt_user('Ivo Instructor'); $asst = gt_user('Ama Assistant'); $asst2 = gt_user('Abe Assistant'); $ext = gt_user('Esi Examiner');
CourseTeam::add($course, $lead, 'lead', CourseTeam::STUDIO);
CourseTeam::add($course, $ins, 'instructor', $lead);
CourseTeam::add($course, $asst, 'assistant', $lead);
CourseTeam::add($course, $asst2, 'assistant', $lead);
CourseTeam::add($course, $ext, 'examiner', $lead);
$l1 = gt_user('Kemi Learner'); gt_enrol($l1, $course);
$l2 = gt_user('Tobi Learner'); gt_enrol($l2, $course);
$l3 = gt_user('Uche Learner'); gt_enrol($l3, $course);

/* ══ Settings ═══════════════════════════════════════════════════════════ */

ck('marks: two independent marks by default', Grading::marksRequired($course) === 2);
ck('marks: an auto-marked quiz needs one', Grading::marksRequired($course, ['kind' => 'quiz']) === 1);
ck('marks: an assistant cannot change it', !Grading::setMarksRequired($course, 1, $asst)['ok']);
ck('marks: nor can an instructor (it is the lead\'s rule)', !Grading::setMarksRequired($course, 1, $ins)['ok']);
ck('marks: out-of-range values are refused', !Grading::setMarksRequired($course, 0, $lead)['ok'] && !Grading::setMarksRequired($course, 9, $lead)['ok']);

/* ══ The structured rubric editor saves to the existing format ══════════ */

$rows = [
    ['name' => 'Argument', 'max' => '10', 'levels' => [['points' => '0', 'text' => 'missing'], ['points' => '10', 'text' => 'clear'], ['points' => '', 'text' => '']]],
    ['name' => '', 'max' => '', 'levels' => [['points' => '', 'text' => '']]],   // a spare row, left blank
    ['name' => 'Evidence', 'max' => '10', 'levels' => []],
];
$p = Grading::parseRubricRows($rows);
ck('rubric: rows parse, blank spare rows skipped', $p['ok'] && count($p['criteria']) === 2 && $p['criteria'][0]['levels'][1]['text'] === 'clear');
ck('rubric: the result is the same shape as the text format', $p['criteria'] === Grading::parseRubric("Argument | 10 | 0: missing; 10: clear\nEvidence | 10")['criteria']);
ck('rubric: a level above the maximum is refused, naming the criterion', !($e = Grading::parseRubricRows([['name' => 'X', 'max' => '5', 'levels' => [['points' => '9', 'text' => 'too many']]]]))['ok'] && str_contains($e['error'], '"X"'));
ck('rubric: a criterion without a name is refused', !Grading::parseRubricRows([['name' => '', 'max' => '5', 'levels' => []]])['ok']);

$r = avgr_teach_action($crow, $lead, ['act' => 'item_save', 'kind' => 'assignment', 'title' => 'Essay', 'weight' => 70, 'pass_score' => 50,
    'rubric' => $rows, 'accepts' => ['text'], 'max_attempts' => 1, 'moderation_pct' => 15,
    'markers_sent' => 1, 'markers' => [$asst, $asst2, $ins, $lead], 'csrf' => $csrf]);
$essay = (int) (Grading::items($course, 'all')[0]['id'] ?? 0);
ck('rubric: the item form saves rubric rows', $r['ok'] && Grading::rubricMax(Grading::item($essay)['rubric']) === 20.0);
ck('markers: assigned markers are saved with the item', count(Grading::markers($essay)) === 4 && !Grading::isAssigned($essay, $ext));
$r2 = avgr_teach_action($crow, $lead, ['act' => 'item_save', 'kind' => 'live', 'title' => 'Viva', 'weight' => 30, 'pass_score' => 50,
    'rubric' => "Presence | 10", 'moderation_pct' => 15, 'markers_sent' => 1, 'markers' => [$ext, $lead], 'csrf' => $csrf]);
$viva = 0; foreach (Grading::items($course, 'all') as $i) if ($i['kind'] === 'live') $viva = (int) $i['id'];
ck('markers: the examiner is assigned to the viva only', $r2['ok'] && Grading::isAssigned($viva, $ext));
ck('markers: an assistant cannot assign markers', !Grading::setMarkers($essay, [$asst], $asst)['ok']);
ck('markers: only people on the team can be assigned', !Grading::setMarkers($essay, [$l1], $lead)['ok']);
ck('publish', avgr_teach_action($crow, $lead, ['act' => 'publish', 'csrf' => $csrf])['ok']);

/* ══ The examiner: marks assigned items, edits nothing ══════════════════ */

ck('examiner: can view and mark', CourseTeam::can($course, $ext, 'view') && CourseTeam::can($course, $ext, 'mark'));
ck('examiner: cannot edit the course, its items, weights, team, or release', !CourseTeam::can($course, $ext, 'edit_course') && !CourseTeam::can($course, $ext, 'manage_items')
   && !CourseTeam::can($course, $ext, 'change_weights') && !CourseTeam::can($course, $ext, 'manage_team') && !CourseTeam::can($course, $ext, 'release'));
ck('examiner: is labelled "External examiner"', CourseTeam::label('examiner') === 'External examiner');
ck('examiner: an item form post from them changes nothing', !avgr_teach_action($crow, $ext, ['act' => 'item_save', 'id' => $essay, 'title' => 'Hacked', 'csrf' => $csrf])['ok'] && Grading::item($essay)['title'] === 'Essay');

/* ══ Two independent marks before anything counts ═══════════════════════ */

$s1 = (int) GradingWork::submit($essay, $l1, ['text' => 'Answer one'])['id'];
$s2 = (int) GradingWork::submit($essay, $l2, ['text' => 'Answer two'])['id'];
$s3 = (int) GradingWork::submit($essay, $l3, ['text' => 'Answer three'])['id'];
ck('examiner: cannot mark an item not assigned to them', !GradingWork::mark($s1, $ext, [5, 5], 'x')['ok']);
ck('examiner: their queue holds only assigned items', GradingWork::queue($course, 'all', 0, $ext) === []);

ck('second: the assistant marks first', GradingWork::mark($s1, $asst, [8, 8], 'Good')['ok']);
$sub = GradingWork::submission($s1);
ck('second: one mark is not a final score', $sub['final_pct'] === null);
$q = array_values(array_filter(GradingWork::queue($course, 'unmarked'), static fn($r) => (int) $r['id'] === $s1));
ck('second: it stays in "Needs marking", showing 1 of 2', $q && (int) $q[0]['mark_count'] === 1 && (int) $q[0]['required'] === 2 && (int) $q[0]['marks_needed'] === 1);
ck('second: the lead cannot agree a score before both marks are in', !GradingWork::agree($s1, $lead, 16, 'early')['ok']);
$rel = GradingWork::release($essay, $lead);
ck('second: release is refused while marks are missing, saying why', !$rel['ok'] && ($rel['code'] ?? '') === 'not_ready' && str_contains($rel['error'], 'marks'));
$rf = avgr_teach_action($crow, $lead, ['act' => 'release', 'id' => $essay, 'csrf' => $csrf]);
ck('second: the console shows that refusal in plain words', !$rf['ok'] && str_contains($rf['msg'], 'Nothing was released'));
ck('second: a second marker marks', GradingWork::mark($s1, $asst2, [9, 7], 'Fine')['ok']);
$sub = GradingWork::submission($s1);
ck('second: two close marks make a final score (their average)', $sub['final_pct'] !== null && abs((float) $sub['final_pct'] - 80.0) < 0.01);

/* Far apart: flagged; only the lead settles it. */
GradingWork::mark($s2, $asst, [10, 10], 'Excellent');
GradingWork::mark($s2, $ins, [2, 2], 'Weak');
$sub = GradingWork::submission($s2);
ck('moderation: marks far apart are flagged, no final score', (int) $sub['flagged'] === 1 && $sub['final_pct'] === null);
$a = GradingWork::agree($s2, $ins, 12, 'Split the difference');
ck('moderation: an instructor cannot settle a disagreement; the lead does', !$a['ok'] && str_contains($a['error'], 'lead'));
ck('moderation: the lead agrees it', GradingWork::agree($s2, $lead, 12, 'Read both; the brief was met in part')['ok'] && abs((float) GradingWork::submission($s2)['final_pct'] - 60.0) < 0.01);

/* ══ Conflict of interest ═══════════════════════════════════════════════ */

GradingWork::mark($s3, $asst, [5, 5], 'OK');
$r = avgr_teach_action($crow, $asst, ['act' => 'conflict', 'id' => $s3, 'reason' => 'My cousin', 'csrf' => $csrf]);
ck('conflict: the checkbox is required', !$r['ok']);
$r = avgr_teach_action($crow, $asst, ['act' => 'conflict', 'id' => $s3, 'declare' => '1', 'reason' => 'My cousin', 'csrf' => $csrf]);
ck('conflict: declared through the marking screen', $r['ok'] && GradingWork::hasConflict($course, $asst, $l3));
ck('conflict: the marker\'s earlier mark on that learner is withdrawn', count(GradingWork::marks($s3)) === 0);
ck('conflict: they can no longer mark that learner', !GradingWork::mark($s3, $asst, [5, 5], 'again')['ok']);
ck('conflict: but still mark others', GradingWork::canMarkItem(Grading::item($essay), $asst));
ck('conflict: the queue shows it to them', (array_values(array_filter(GradingWork::queue($course, 'all', 0, $asst), static fn($r) => (int) $r['id'] === $s3))[0]['conflict'] ?? false) === true);
ck('conflict: it is audited', (int) $db->query("SELECT COUNT(*) FROM lms_audit WHERE action = 'grading.conflict'")->fetchColumn() >= 1);
GradingWork::mark($s3, $asst2, [6, 6], 'ok'); GradingWork::mark($s3, $ins, [6, 7], 'ok');
ck('conflict: two other markers complete it', GradingWork::submission($s3)['final_pct'] !== null);

$rel = GradingWork::release($essay, $lead);
ck('release: with every mark in and agreed, all three release', $rel['ok'] && $rel['released'] === 3 && $rel['held'] === 0 && $rel['waiting'] === 0);

/* Raising the requirement re-opens unreleased work, never agreed work. */
ck('marks: the lead can lower it to one', Grading::setMarksRequired($course, 1, $lead)['ok'] && Grading::marksRequired($course) === 1);
Grading::setMarksRequired($course, 2, $lead);

/* ══ The pages ══════════════════════════════════════════════════════════ */

gt_sign_in($lead);
$_GET = ['tab' => 'items', 'new' => '1', 'kind' => 'quiz'];
ob_start(); avgr_item_form($crow, null, $lead, true); $quizForm = (string) ob_get_clean();
ck('form: a new quiz shows quiz fields only', str_contains($quizForm, 'name="lesson_id"') && !str_contains($quizForm, 'rubric[0][name]') && !str_contains($quizForm, 'peer_count'));
$_GET = ['tab' => 'items', 'new' => '1', 'kind' => 'assignment'];
ob_start(); avgr_item_form($crow, null, $lead, true); $asgForm = (string) ob_get_clean();
ck('form: an assignment shows the rubric editor and submission types, not quiz or peer fields', str_contains($asgForm, 'rubric[0][name]') && str_contains($asgForm, 'rubric[0][levels][3][text]')
   && str_contains($asgForm, 'name="accepts[]"') && !str_contains($asgForm, 'name="lesson_id"') && !str_contains($asgForm, 'peer_count'));
ck('form: the rubric editor works without JavaScript (spare rows; the add button starts hidden)', str_contains($asgForm, 'rubric[2][name]') && str_contains($asgForm, 'data-rubric-add hidden'));
ck('form: markers can be assigned', str_contains($asgForm, 'name="markers[]"') && str_contains($asgForm, 'name="markers_sent"'));
$_GET = ['tab' => 'items', 'new' => '1'];
ob_start(); avgr_item_form($crow, null, $lead, true); $pick = (string) ob_get_clean();
ck('form: with no kind chosen, the page asks which kind first', str_contains($pick, 'What kind of item?') && !str_contains($pick, 'name="title"'));
ob_start(); avgr_item_form($crow, Grading::item($essay), $lead, true); $edit = (string) ob_get_clean();
ck('form: editing shows the saved rubric in rows', str_contains($edit, 'value="Argument"') && str_contains($edit, 'value="clear"'));
$css = (string) file_get_contents(AV_ROOT . '/academy/academy.css');
ck('form: checkboxes are not stretched like text fields', str_contains($css, '.grd-check input[type="checkbox"] { width: 18px;'));

$_GET = ['tab' => 'marking', 'sub' => (string) $s1];
ob_start(); avgr_view_marking($crow, $asst); $screen = (string) ob_get_clean();
ck('screen: the marking screen offers a conflict declaration (checkbox + reason)', str_contains($screen, 'name="declare"') && str_contains($screen, 'value="conflict"') && str_contains($screen, 'name="reason"'));
ck('screen: and says how many marks are in', str_contains($screen, '2 of 2 independent marks in'));
$_GET = ['tab' => 'marking', 'sub' => (string) $s3];
ob_start(); avgr_view_marking($crow, $asst); $blocked = (string) ob_get_clean();
ck('screen: a conflicted marker sees no marking form for that learner', str_contains($blocked, 'conflict of interest') && !str_contains($blocked, 'value="mark"'));

/* ══ Lesson assignments: in the same Marking tab ════════════════════════ */

$lms = new LmsRepository();
$mid = $lms->addModule($course, 'Lesson tasks');
$lid = $lms->saveLesson(['module_id' => $mid, 'slug' => 'reflect-' . getmypid(), 'title' => 'Reflection task', 'body_html' => '<p>x</p>', 'video_url' => '',
    'assignment_json' => json_encode(['prompt' => 'Reflect', 'pass' => 50, 'accepts' => ['text']])]);
$db->prepare("INSERT INTO assignment_submissions (lesson_id, course_id, user_id, body, link_url, status, created_at, updated_at) VALUES (?,?,?,?,?,'submitted',?,?)")
   ->execute([$lid, $course, $l1, 'My reflection <b>', '', gmdate('Y-m-d H:i:s'), gmdate('Y-m-d H:i:s')]);
$cwSub = (int) $db->lastInsertId();
$_GET = ['tab' => 'marking'];
ob_start(); avgr_view_marking($crow, $lead); $mk = (string) ob_get_clean();
ck('legacy: lesson assignments show in the Marking tab, escaped', str_contains($mk, 'Lesson assignments') && str_contains($mk, 'My reflection &lt;b&gt;') && str_contains($mk, 'value="cw_grade"'));
ob_start(); avgr_view_marking($crow, $asst); $mkA = (string) ob_get_clean();
ck('legacy: an assistant sees them read-only', str_contains($mkA, 'Lesson assignments') && !str_contains($mkA, 'value="cw_grade"'));
ck('legacy: an assistant cannot grade one by posting', !avgr_teach_action($crow, $asst, ['act' => 'cw_grade', 'id' => $cwSub, 'score' => 90, 'csrf' => $csrf])['ok']);
ck('legacy: the lead grades it there', avgr_teach_action($crow, $lead, ['act' => 'cw_grade', 'id' => $cwSub, 'score' => 77, 'feedback' => 'Thoughtful', 'csrf' => $csrf])['ok']
   && (int) (new LmsCourseware(null, $lms))->submissionById($cwSub)['score'] === 77);
$other = gt_course('Other ' . getmypid());
$orow = $db->query('SELECT * FROM courses WHERE id = ' . $other)->fetch(PDO::FETCH_ASSOC);
CourseTeam::add($other, $lead, 'lead', CourseTeam::STUDIO);
ck('legacy: a submission from another course cannot be graded through this one', !avgr_teach_action($orow, $lead, ['act' => 'cw_grade', 'id' => $cwSub, 'score' => 10, 'csrf' => $csrf])['ok']);
$apiSrc = (string) file_get_contents(AV_ROOT . '/academy/api.php');
ck('legacy: the API grade call uses the same right (grade_lessons)', str_contains($apiSrc, "CourseTeam::can((int) \$gc['id'], (int) \$u['id'], 'grade_lessons')"));

/* The old queue address now redirects into the console. */
$old = (string) file_get_contents(AV_ROOT . '/academy/grading.php');
ck('redirect: /academy/teach/grading redirects to the teach console', str_contains($old, "header('Location: ' . \$to, true, 302)") && str_contains($old, "?tab=marking") && !str_contains($old, 'avcw_open'));
foreach ([AV_ROOT . '/router.php', AV_ROOT . '/.htaccess', AV_ROOT . '/academy/.htaccess'] as $f) {
    ck('redirect: the route is kept in ' . basename(dirname($f)) . '/' . basename($f), str_contains((string) file_get_contents($f), 'grading'));
}
$_GET = [];
gt_sign_in(0);
