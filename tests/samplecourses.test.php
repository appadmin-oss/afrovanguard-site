<?php
/**
 * tests/samplecourses.test.php — the site no longer creates sample courses,
 * and tools/academy-remove-sample-courses.php removes the old ones safely.
 *
 * The removal runs on a COPY of the suite's database, so other test files
 * keep their sample courses.
 *
 * Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);
require_once AV_ROOT . '/tools/academy-remove-sample-courses.php';

/* ── The site ships with no courses ────────────────────────────────── */
$dbSrc = (string) file_get_contents(AV_ROOT . '/lib/Database.php');
ck('sample courses: the site no longer seeds courses', !str_contains($dbSrc, 'av_seed_courses') && !str_contains($dbSrc, 'av_seed_lessons'));
ck('sample courses: the seed files are gone from db/',
    !is_file(AV_ROOT . '/db/academy_content.php') && !is_file(AV_ROOT . '/db/academy_seed.php') && !is_file(AV_ROOT . '/db/lessons_seed.php'));
ck('sample courses: they survive only as test fixtures', is_file(AV_ROOT . '/tests/fixtures/academy_sample_courses.php'));

$fresh = sys_get_temp_dir() . '/av-fresh-' . getmypid() . '.db';
@unlink($fresh);
$freshOut = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg(
    'putenv("AV_DB_PATH=' . $fresh . '"); putenv("AV_DB_DSN=sqlite:' . $fresh . '"); putenv("AV_DB_DRIVER=sqlite"); putenv("AV_MAIL_DISABLED=1");'
    . ' require ' . var_export(AV_ROOT . '/lib/bootstrap.php', true) . ';'
    . ' $d = Database::pdo(); echo "C=", $d->query("SELECT COUNT(*) FROM courses")->fetchColumn(), " L=", $d->query("SELECT COUNT(*) FROM lessons")->fetchColumn();'
) . ' 2>/dev/null');
ck('sample courses: a brand-new database has no courses and no lessons', str_contains($freshOut, 'C=0 L=0'));
@unlink($fresh); @unlink($fresh . '-wal'); @unlink($fresh . '-shm');

/* ── The removal tool, on a copy ───────────────────────────────────── */
$copy = sys_get_temp_dir() . '/av-samplecopy-' . getmypid() . '.db';
@unlink($copy);
Database::pdo()->exec('VACUUM INTO ' . Database::pdo()->quote($copy));
$db = new PDO('sqlite:' . $copy, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$id = static fn(string $slug): int => (int) $db->query('SELECT id FROM courses WHERE slug = ' . $db->quote($slug))->fetchColumn();
ck('sample courses: the copy starts with all six', (int) $db->query("SELECT COUNT(*) FROM courses WHERE slug IN ('techome','mediapro','africa-gates','street-to-stardom','next-generation-genius','ngv-academy')")->fetchColumn() === 6);

/* Make every course untouched-looking first (other test files may have used them), then set up three cases. */
foreach (AV_ACTIVITY_TABLES as [$t]) { try { $db->exec("DELETE FROM $t"); } catch (Throwable $e) {} }
$db->exec("UPDATE courses SET updated_at = created_at, status = 'published'");
$db->exec('UPDATE lessons SET updated_at = created_at, created_at = (SELECT created_at FROM courses WHERE courses.id = lessons.course_id)');
$db->exec('UPDATE lessons SET updated_at = created_at');
$db->prepare("INSERT INTO certificates (serial, user_id, course_id, issued_at) VALUES (?,?,?,?)")
   ->execute(['AVA-SAMPLE-TEST', 1, $id('mediapro'), '2026-12-01 10:00:00']);
$db->exec("UPDATE courses SET updated_at = '2026-12-05 09:00:00' WHERE slug = 'africa-gates'");
$ngvLessons = (int) $db->query('SELECT COUNT(*) FROM lessons WHERE course_id = ' . $id('ngv-academy'))->fetchColumn();
$db->exec("INSERT INTO course_grading (course_id, pass_mark) VALUES (" . $id('ngv-academy') . ", 70)");

$dry = av_remove_sample_courses($db, false);
$by = array_column($dry, null, 'slug');
ck('sample courses: a dry run changes nothing', (int) $db->query('SELECT COUNT(*) FROM courses')->fetchColumn() >= 6 && ($by['techome']['action'] ?? '') === 'would remove');

$res = array_column(av_remove_sample_courses($db, true), null, 'slug');
ck('sample courses: an untouched sample is removed', ($res['techome']['action'] ?? '') === 'removed' && $id('techome') === 0);
ck('sample courses: its lessons and settings go with it', $ngvLessons > 0 && ($res['ngv-academy']['action'] ?? '') === 'removed'
    && (int) $db->query("SELECT COUNT(*) FROM lessons WHERE course_id NOT IN (SELECT id FROM courses)")->fetchColumn() === 0
    && (int) $db->query("SELECT COUNT(*) FROM course_grading WHERE course_id NOT IN (SELECT id FROM courses)")->fetchColumn() === 0);
ck('sample courses: a course with a certificate is unpublished, not deleted',
    ($res['mediapro']['action'] ?? '') === 'unpublished' && $id('mediapro') > 0
    && $db->query("SELECT status FROM courses WHERE slug = 'mediapro'")->fetchColumn() === 'draft'
    && (int) $db->query("SELECT COUNT(*) FROM certificates WHERE serial = 'AVA-SAMPLE-TEST'")->fetchColumn() === 1);
ck('sample courses: an edited course is kept as it was',
    ($res['africa-gates']['action'] ?? '') === 'kept' && $db->query("SELECT status FROM courses WHERE slug = 'africa-gates'")->fetchColumn() === 'published');
ck('sample courses: removals are in the audit log', (int) $db->query("SELECT COUNT(*) FROM lms_audit WHERE action = 'academy.sample_course_removed'")->fetchColumn() >= 4);
$again = array_column(av_remove_sample_courses($db, true), 'action');
ck('sample courses: running it again removes nothing more', !in_array('removed', $again, true) && !in_array('unpublished', $again, true));
$db = null;
@unlink($copy);
