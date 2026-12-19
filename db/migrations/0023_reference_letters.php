<?php
/** Volunteer reference letters (lib/ReferenceLetters.php, ADR 0036). Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    Migrations::runSql($main, __DIR__ . '/0023_reference_letters.main.sql');
}];
