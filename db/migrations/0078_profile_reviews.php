<?php
/** The profile_reviews table: a member's own profile edit, read by the AI before it is saved (lib/ProfileReview.php, ADR 0146). Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    ProfileReview::ensure();
}];
