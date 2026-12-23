<?php
/** Adds reason to birthday_wishes: the AI (Groq first) checks each wish and passes it on or declines it, keeping its reason (ADR 0109, replacing ADR 0108's office review). Owner, 2026-12-23; lib/BirthdayGifts.php. Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    BirthdayGifts::ensure();
}];
