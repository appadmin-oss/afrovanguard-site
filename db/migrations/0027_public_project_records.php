<?php
/** The public record of projects, what of their evidence is shown, and the gallery's albums (lib/PublicProjects.php, ADR 0042). Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    Migrations::runSql($main, __DIR__ . '/0027_public_project_records.main.sql');
}];
