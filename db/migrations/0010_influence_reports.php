<?php
/** Influence Reports, written together (lib/InfluenceReports.php, ADR 0017): reports, partner notes and the thread. Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    Migrations::runSql($main, __DIR__ . '/0010_influence_reports.main.sql');
}];
