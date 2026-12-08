<?php
/** Member messages, part two: engagement signals and levels, lists, broadcasts, and the send log's limits/retry/Worker columns. Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    Migrations::runSql($main, __DIR__ . '/0004_engagement_levels.main.sql');
}];
