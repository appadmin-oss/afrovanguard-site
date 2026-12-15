<?php
/** Project events and collaborations (lib/ProjectActivity.php). Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    Migrations::runSql($main, __DIR__ . '/0021_project_events_partners.main.sql');
}];
