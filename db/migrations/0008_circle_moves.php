<?php
/** Circle move requests (lib/Circles.php, ADR 0015): a member's request to staff for another circle. Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    Migrations::runSql($main, __DIR__ . '/0008_circle_moves.main.sql');
}];
