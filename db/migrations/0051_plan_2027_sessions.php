<?php
/** Moves the 2027 projects that run through a programme session onto that session's published dates (CACENTRE, 2026-12-18; owner, 2026-12-19): Toni 11 Jan–4 Apr, Medi 19 Apr–11 Jul, Summer 19 Jul–12 Sep, Domi 20 Sep–26 Dec. Only projects still on a date an earlier seed gave; anything staff changed stays. lib/Plan2027.php::correct(), ADR 0083. Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    Plan2027::correct($main);
}];
