<?php
/** Weekly reminders for a circle member's next onboarding step (lib/CoiOnboarding.php, ADR 0039). Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    Migrations::runSql($main, __DIR__ . '/0025_coi_onboarding_nudges.main.sql');
}];
