<?php
/** Adds birthday_wishes, birthday_gifts and gift_withdrawals: wishes and money gifts on a member's birthday, kept in their wallet until staff pay a withdrawal (owner, 2026-12-20). lib/BirthdayGifts.php, ADR 0093. Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    BirthdayGifts::ensure();
}];
