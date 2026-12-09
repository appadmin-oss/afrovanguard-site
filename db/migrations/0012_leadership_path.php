<?php
/** The Circle of Influence promotion path: nominations (lib/LeadershipPath.php, ADR 0019). Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    Migrations::runSql($main, __DIR__ . '/0012_leadership_path.main.sql');
}];
