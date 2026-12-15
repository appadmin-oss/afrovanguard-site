<?php
/** The document register behind verify.afrovanguard.org.ng (lib/VerifyHub.php, ADR 0038). Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    Migrations::runSql($main, __DIR__ . '/0024_verify_register.main.sql');
}];
