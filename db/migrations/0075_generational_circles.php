<?php
/** Adds circles.lead_since and circles.lead_warned_at, and the 2027 theme as a circle subject (lib/Circles.php, lib/CircleSessions.php, ADR 0141). Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    Circles::ensure();
    CircleSessions::ensure();
}];
