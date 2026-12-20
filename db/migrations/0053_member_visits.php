<?php
/** Adds member_visits: one row per member per day with first and last time seen, page loads and portal sections opened (owner, 2026-12-20: track member visits and activity). lib/MemberVisits.php, ADR 0091. Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    MemberVisits::ensure();
}];
