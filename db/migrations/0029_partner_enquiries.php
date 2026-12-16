<?php
/** Partnership enquiries from /partner/ and the Studio's Partnerships inbox (lib/Partnerships.php, ADR 0048). Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    Migrations::runSql($main, __DIR__ . '/0029_partner_enquiries.main.sql');
}];
