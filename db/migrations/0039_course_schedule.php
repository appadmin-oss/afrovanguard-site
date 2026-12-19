<?php
/** When an Academy course is available (lib/CourseSchedule.php, ADR 0077): four optional dates on a course, and the list of people waiting for enrolment to open. Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    Migrations::runSql($main, __DIR__ . '/0039_course_schedule.main.sql');
    foreach (['enrol_opens_at', 'enrol_closes_at', 'starts_at', 'ends_at'] as $f) {
        try {
            if (!Database::columnExists('courses', $f)) $main->exec("ALTER TABLE courses ADD COLUMN $f VARCHAR(32) NOT NULL DEFAULT ''");
        } catch (Throwable $e) { /* courses is made by the core schema; CourseSchedule::ensure() adds the column then */ }
    }
}];
