<?php
/** Members taking a break (lib/MemberBreak.php, ADR 0034). Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    Migrations::runSql($main, __DIR__ . '/0022_member_breaks.main.sql');
}];
