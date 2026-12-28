<?php
/** Adds team.phone, a private phone on People profiles (lib/people.php, lib/ProfileAdmin.php, ADR 0143). Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    require_once dirname(__DIR__, 2) . '/lib/people.php';
    av_team_ensure($main);
}];
