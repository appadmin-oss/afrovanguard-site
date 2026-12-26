<?php
/** Puts the Afrovanguard 3-day Shutdown Retreat (Thursday 25 to Saturday 27 February 2027, week 7 of the Toni session) on the members' calendar (Plan2027::MEMBER_DAYS). Safe to run again. Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    Plan2027::seedMemberDays($main);
}];
