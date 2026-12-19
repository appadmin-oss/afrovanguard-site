<?php
/** Who works at CACENTRE day to day, as staff set it (lib/CacOnsite.php, ADR 0080). Never edit once it has run: fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    Migrations::runSql($main, __DIR__ . '/0042_cac_onsite.main.sql');
}];
