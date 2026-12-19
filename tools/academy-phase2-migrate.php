<?php
/**
 * tools/academy-phase2-migrate.php — bring existing Academy data under the
 * course-taking rules (lib/CourseRules.php, lib/QuizEngine.php) without
 * locking anybody out or inventing anything.
 *
 *     php tools/academy-phase2-migrate.php            apply (safe to run again)
 *     php tools/academy-phase2-migrate.php --dry-run  report what it would change, change nothing
 *
 * It runs after the schema sync has added the Phase 2 tables and columns
 * (Database::autoMigrate does this on the first request after a deploy, or
 * run any page once). What it does, all idempotent:
 *
 *   1. Records the cut-over time (app_meta academy_phase2_cutover). Work done
 *      before it counts as an enrolment for whoever did it; work after it
 *      does not — enrolment is "Start learning".
 *   2. Enrols everyone who already has progress, a submission, a certificate
 *      or a quiz attempt on a course but no enrolment row (grandfathering).
 *   3. Marks graded quizzes whose bank is under the minimum (10) as legacy:
 *      they keep working, with a warning to staff, instead of blocking.
 *   4. Removes the starter sentence "You need N% to pass — you can retake
 *      it." from lesson text: the pass mark is now the course's and attempts
 *      are limited, so it is no longer true. Nothing is written in its place.
 *
 * The player also runs this once by itself (CourseRules::migrateOnce), so a
 * host with no shell is covered; this script is for doing it on purpose and
 * seeing the counts. Runbook: docs/academy/course-taking-rules.md.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }

require_once dirname(__DIR__) . '/lib/bootstrap.php';

$dry = in_array('--dry-run', $argv, true);
$db = Database::pdo();

Database::metaGet('academy_phase2_cutover');   // makes sure app_meta exists before any transaction
if ($dry) $db->beginTransaction();               // everything below, the cut-over included, is rolled back
$r = CourseRules::migrate($db);
if ($dry) $db->rollBack();
else Database::metaSet('academy_phase2_migrated', '1');

printf("%s\n", $dry ? 'Dry run — nothing was changed.' : 'Done.');
printf("  Enrolments added for learners with earlier work: %d\n", $r['enrolled']);
printf("  Small graded quiz banks kept working as legacy:  %d\n", $r['legacy_banks']);
printf("  Lessons with the old pass-mark sentence removed: %d\n", $r['sentences']);
printf("  Cut-over time: %s UTC\n", (string) (Database::metaGet('academy_phase2_cutover') ?? ($dry ? '(would be now)' : '?')));
