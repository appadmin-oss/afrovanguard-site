<?php
/** Adds aspirations.target_on, done_when, checkin and checkin_at (lib/Aspirations.php): a member's goal gets a deadline, what done looks like, and "how is it going?" (ADR 0133). Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    Aspirations::ensure();
}];
