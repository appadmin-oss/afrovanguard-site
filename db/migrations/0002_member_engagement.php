<?php
/** Member engagement (lib/Engage.php): the affirmation queue, each day's edition, the weekly digests and the send log. Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    Migrations::runSql($main, __DIR__ . '/0002_member_engagement.main.sql');
}];
