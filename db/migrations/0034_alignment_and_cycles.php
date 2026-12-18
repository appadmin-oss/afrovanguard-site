<?php
/** Daily Alignment and Cycles of Influence (ADR 0062, ADR 0063).
 *  Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    Migrations::runSql($main, __DIR__ . '/0034_alignment_and_cycles.main.sql');
}];
