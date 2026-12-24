<?php
/** Adds holiday_gift_claims: one holiday gift per member per season, collected at a centre or delivered (lib/HolidayGift.php, ADR 0124). Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    HolidayGift::ensure();
}];
