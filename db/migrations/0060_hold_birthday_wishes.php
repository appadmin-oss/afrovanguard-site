<?php
/** Adds status, reviewed_by and reviewed_at to birthday_wishes: a wish sent in the portal is held until somebody in the office passes it on (ADR 0108). Existing wishes were delivered, so they are 'released'. Owner, 2026-12-23; lib/BirthdayGifts.php. Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    BirthdayGifts::ensure();
}];
