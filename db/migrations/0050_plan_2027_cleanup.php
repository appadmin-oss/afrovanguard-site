<?php
/** Takes off what the first 2027 seed guessed (owner, 2026-12-19): the community series whose day and time the plan does not give, the guessed times of the Expressions' weekly meetings (now all day), and programme dates stretched past the plan's months. Only what staff have not changed. lib/Plan2027.php::correct(), ADR 0083. Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    Plan2027::correct($main);
}];
