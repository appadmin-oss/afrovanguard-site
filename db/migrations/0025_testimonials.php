<?php
/** Testimonies about Afrovanguard and about people on the People page, and the pictures on the homepage wall (lib/Testimonials.php, ADR 0039). Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    Migrations::runSql($main, __DIR__ . '/0025_testimonials.main.sql');
}];
