<?php
/**
 * tools/academy-remove-sample-courses.php — remove the six sample courses the
 * site used to create by itself, from a database that already has them.
 *
 *     php tools/academy-remove-sample-courses.php --dry-run   report only, change nothing
 *     php tools/academy-remove-sample-courses.php             apply (safe to run again)
 *
 * Until December 2026 an empty database was filled with a starter catalogue:
 * Techome, MediaPro, Africa GATES, Street-To-Stardom, Next Generation Genius
 * and NGV Academy, each with placeholder lessons and a 3-question quiz. The
 * site no longer does that (lib/Database.php); this removes the copies that
 * are already in a database. The sample data itself now lives only in
 * tests/fixtures/ for the test suite.
 *
 * What it does with each of those six courses, found by its slug:
 *
 *   - Never used and never edited → DELETED, with its modules, lessons and
 *     any settings rows (team seats, grading, panel, rules, invitations).
 *   - Edited by someone since it was created (the course or a lesson changed,
 *     or lessons were added) → KEPT untouched: somebody may have turned it
 *     into a real course. Remove it in the Studio if it should go.
 *   - Has learner activity (an enrolment, progress, a quiz attempt, a
 *     submission, a payment, a certificate, a review, a forum post, a panel
 *     result...) → UNPUBLISHED (status draft) but NOT deleted, so no record of
 *     what a person did or paid is lost. Decide about it in the Studio.
 *
 * Every deletion runs in one transaction per course and is written to the
 * Academy audit log. Runbook: docs/academy/course-taking-rules.md
 * ("Removing the old sample courses").
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }
require_once dirname(__DIR__) . '/lib/bootstrap.php';

const AV_SAMPLE_COURSE_SLUGS = ['techome', 'mediapro', 'africa-gates', 'street-to-stardom', 'next-generation-genius', 'ngv-academy'];

/**
 * Tables whose rows record something a PERSON did or paid for. A course with
 * any of these is never deleted. [table, column, 'course'|'lesson'].
 */
const AV_ACTIVITY_TABLES = [
    ['enrollments', 'course_id', 'course'], ['course_enrolment', 'course_id', 'course'],
    ['course_access', 'course_id', 'course'], ['lesson_progress', 'course_id', 'course'],
    ['lesson_notes', 'course_id', 'course'], ['lesson_visits', 'course_id', 'course'],
    ['quiz_attempts', 'lesson_id', 'lesson'], ['quiz_draws', 'course_id', 'course'],
    ['assignment_submissions', 'course_id', 'course'], ['grade_submissions', 'course_id', 'course'],
    ['certificates', 'course_id', 'course'], ['certificate_events', 'course_id', 'course'],
    ['payments', 'course_id', 'course'], ['course_reviews', 'course_id', 'course'],
    ['course_feedback', 'course_id', 'course'], ['forum_threads', 'course_id', 'course'],
    ['forum_posts', 'course_id', 'course'], ['integrity_pledges', 'course_id', 'course'],
    ['panel_bookings', 'course_id', 'course'], ['panel_results', 'course_id', 'course'],
    ['live_sessions', 'course_id', 'course'], ['teaching_observations', 'course_id', 'course'],
];

/**
 * Remove (or report on) the sample courses. Returns one row per sample slug
 * found: [slug, title, action, detail]. $apply=false changes nothing.
 * @return list<array{slug:string,title:string,action:string,detail:string}>
 */
function av_remove_sample_courses(PDO $db, bool $apply): array
{
    $driver = (string) $db->getAttribute(PDO::ATTR_DRIVER_NAME);
    $tables = av_rsc_tables($db, $driver);
    $out = [];
    $in = implode(',', array_fill(0, count(AV_SAMPLE_COURSE_SLUGS), '?'));
    $st = $db->prepare("SELECT id, slug, title, status, created_at, updated_at FROM courses WHERE slug IN ($in) ORDER BY id");
    $st->execute(AV_SAMPLE_COURSE_SLUGS);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $c) {
        $id = (int) $c['id'];
        $lessonIds = array_map('intval', av_rsc_col($db, 'SELECT id FROM lessons WHERE course_id = ?', [$id]));

        /* 1. Learner activity → unpublish, never delete. */
        $activity = [];
        foreach (AV_ACTIVITY_TABLES as [$t, $col, $kind]) {
            if (!isset($tables[$t]) || !in_array($col, $tables[$t], true)) continue;
            $ids = $kind === 'lesson' ? $lessonIds : [$id];
            if (!$ids) continue;
            $n = av_rsc_count($db, $t, $col, $ids);
            if ($n > 0) $activity[] = "$t: $n";
        }
        if ($activity) {
            $detail = 'has learner activity (' . implode(', ', $activity) . ')';
            if ((string) $c['status'] === 'published') {
                if ($apply) {
                    $db->prepare('UPDATE courses SET status = ?, updated_at = ? WHERE id = ?')->execute(['draft', gmdate('Y-m-d H:i:s'), $id]);
                    av_rsc_audit($db, 'academy.sample_course_unpublished', $c, $detail);
                }
                $out[] = ['slug' => $c['slug'], 'title' => $c['title'], 'action' => 'unpublished', 'detail' => $detail . '; kept as a draft'];
            } else {
                $out[] = ['slug' => $c['slug'], 'title' => $c['title'], 'action' => 'kept', 'detail' => $detail . '; already unpublished'];
            }
            continue;
        }

        /* 2. Edited since it was created → somebody's real course now; keep. */
        $edited = [];
        if ((string) $c['updated_at'] !== '' && (string) $c['updated_at'] !== (string) $c['created_at']) $edited[] = 'the course was changed on ' . $c['updated_at'];
        if ($lessonIds) {
            $chg = av_rsc_col($db, 'SELECT COUNT(*) FROM lessons WHERE course_id = ? AND ((updated_at IS NOT NULL AND updated_at <> created_at) OR created_at > ?)', [$id, (string) $c['created_at']]);
            if ((int) ($chg[0] ?? 0) > 0) $edited[] = (int) $chg[0] . ' lesson(s) changed or added';
        }
        if ($edited) {
            $out[] = ['slug' => $c['slug'], 'title' => $c['title'], 'action' => 'kept', 'detail' => 'edited since it was created (' . implode('; ', $edited) . '); remove it in the Studio if it should go'];
            continue;
        }

        /* 3. Untouched sample → delete it and everything hanging off it. */
        $removed = [];
        if ($apply) {
            $db->beginTransaction();
            try {
                foreach ($tables as $t => $cols) {
                    if ($t === 'courses') continue;
                    if (in_array('lesson_id', $cols, true) && $lessonIds && !in_array('course_id', $cols, true)) {
                        $n = av_rsc_delete($db, $t, 'lesson_id', $lessonIds);
                        if ($n) $removed[] = "$t: $n";
                    }
                    if (in_array('course_id', $cols, true)) {
                        $n = av_rsc_delete($db, $t, 'course_id', [$id]);
                        if ($n) $removed[] = "$t: $n";
                    }
                }
                $db->prepare('DELETE FROM courses WHERE id = ?')->execute([$id]);
                $db->commit();
            } catch (Throwable $e) {
                $db->rollBack();
                $out[] = ['slug' => $c['slug'], 'title' => $c['title'], 'action' => 'error', 'detail' => $e->getMessage()];
                continue;
            }
            av_rsc_audit($db, 'academy.sample_course_removed', $c, implode(', ', $removed));
        } else {
            $removed[] = 'lessons: ' . count($lessonIds);
        }
        $out[] = ['slug' => $c['slug'], 'title' => $c['title'], 'action' => $apply ? 'removed' : 'would remove', 'detail' => implode(', ', $removed)];
    }
    return $out;
}

/** @return array<string, list<string>> table => column names */
function av_rsc_tables(PDO $db, string $driver): array
{
    $out = [];
    if ($driver === 'sqlite') {
        foreach ($db->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN) as $t) {
            $out[(string) $t] = array_column($db->query('PRAGMA table_info("' . str_replace('"', '', (string) $t) . '")')->fetchAll(PDO::FETCH_ASSOC), 'name');
        }
        return $out;
    }
    $schema = $driver === 'pgsql' ? "table_schema = current_schema()" : "table_schema = DATABASE()";
    foreach ($db->query("SELECT table_name, column_name FROM information_schema.columns WHERE $schema AND column_name IN ('course_id','lesson_id')")->fetchAll(PDO::FETCH_NUM) as [$t, $col]) {
        $out[(string) $t][] = (string) $col;
    }
    $out['courses'] = $out['courses'] ?? ['id'];
    return $out;
}

/** @param list<mixed> $args @return list<mixed> */
function av_rsc_col(PDO $db, string $sql, array $args): array
{
    $st = $db->prepare($sql); $st->execute($args);
    return $st->fetchAll(PDO::FETCH_COLUMN);
}

/** @param list<int> $ids */
function av_rsc_count(PDO $db, string $table, string $col, array $ids): int
{
    $st = $db->prepare('SELECT COUNT(*) FROM ' . av_rsc_ident($table) . ' WHERE ' . av_rsc_ident($col) . ' IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
    $st->execute($ids);
    return (int) $st->fetchColumn();
}

/** @param list<int> $ids */
function av_rsc_delete(PDO $db, string $table, string $col, array $ids): int
{
    $st = $db->prepare('DELETE FROM ' . av_rsc_ident($table) . ' WHERE ' . av_rsc_ident($col) . ' IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
    $st->execute($ids);
    return $st->rowCount();
}

/** Table and column names come from the database's own catalogue; refuse anything odd anyway. */
function av_rsc_ident(string $name): string
{
    if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name)) throw new RuntimeException('Unexpected identifier: ' . $name);
    return $name;
}

/** @param array<string,mixed> $course */
function av_rsc_audit(PDO $db, string $action, array $course, string $detail): void
{
    try {
        $db->prepare('INSERT INTO lms_audit (actor, action, target, detail, ip) VALUES (?,?,?,?,?)')
            ->execute(['cli:academy-remove-sample-courses', $action, 'course:' . $course['slug'], mb_substr($course['title'] . ': ' . $detail, 0, 1000), '']);
    } catch (Throwable $e) {
        error_log('[academy] sample-course audit: ' . $e->getMessage());
    }
}

if (realpath($argv[0] ?? '') === realpath(__FILE__)) {
    $apply = !in_array('--dry-run', $argv, true);
    $rows = av_remove_sample_courses(Database::pdo(), $apply);
    if (!$rows) { fwrite(STDOUT, "No sample courses found. Nothing to do.\n"); exit(0); }
    foreach ($rows as $r) fwrite(STDOUT, sprintf("%-14s %s (%s): %s\n", $r['action'], $r['title'], $r['slug'], $r['detail']));
    if (!$apply) fwrite(STDOUT, "\nDry run: nothing was changed. Run without --dry-run to apply.\n");
    exit(in_array('error', array_column($rows, 'action'), true) ? 1 : 0);
}
