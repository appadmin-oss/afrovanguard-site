<?php
/** Adds birthday_messages: the message the site writes for a member's birthday, kept for the year so the card and Today agree and the AI is asked once (owner, 2026-12-20). lib/BirthdayMessage.php, ADR 0093 addendum. Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    BirthdayMessage::ensure();
}];
