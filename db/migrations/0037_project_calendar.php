<?php
/** Projects announced on the public calendar (lib/ProjectCalendar.php, ADR 0074). Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    Migrations::runSql($main, __DIR__ . '/0037_project_calendar.main.sql');
}];
