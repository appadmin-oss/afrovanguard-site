<?php
/** A cover photo for a project, set by staff (lib/ProjectCalendar.php, ADR 0076). Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    Migrations::runSql($main, __DIR__ . '/0038_project_cover.main.sql');
}];
