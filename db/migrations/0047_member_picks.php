<?php
/** What members pick when they join: a role, a project for the session, ideas (lib/MemberPicks.php, ADR 0079). Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    Migrations::runSql($main, __DIR__ . '/0047_member_picks.main.sql');
}];
