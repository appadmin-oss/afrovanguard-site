<?php
/** Adds member_occasions (lib/MemberOccasions.php) and the occasion column on birthday_wishes and birthday_gifts, with one wish per person per occasion per year (ADR 0126). Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    MemberOccasions::ensure();
    BirthdayGifts::ensure();
}];
