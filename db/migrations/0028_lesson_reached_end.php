<?php
/** When a learner reached the end of a lesson, and how (scrolled to the end, or played 90% of its video):
 *  lesson_visits.reached_end_at / reached_how. "Mark complete" asks for it (lib/CourseRules.php, ADR 0047).
 *  Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    if (!Database::tableExists('lesson_visits')) return;   // the schema files make it with the columns
    foreach (['reached_end_at', 'reached_how'] as $c) {
        if (!Database::columnExists('lesson_visits', $c)) Database::execSchema($main, "ALTER TABLE lesson_visits ADD COLUMN $c VARCHAR(32) NOT NULL DEFAULT ''");
    }
}];
