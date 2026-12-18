<?php
/** The people spine: appointments, membership status, aspirations, member details and tags (ADR 0060).
 *  Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    Migrations::runSql($main, __DIR__ . '/0032_people_spine.main.sql');
}];
