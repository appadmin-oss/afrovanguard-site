<?php
/** Circles of Influence (lib/Circles.php, ADR 0013): circles, their members, and mentorships.circle_id. Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    Migrations::runSql($main, __DIR__ . '/0006_circles.main.sql');
}];
