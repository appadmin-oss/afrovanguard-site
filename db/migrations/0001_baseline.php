<?php
/** The schema as it stood when the ladder began: every table and index the ensure() calls made. Never edit. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    Migrations::runSql($main, __DIR__ . '/0001_baseline.main.sql');
    Migrations::runSql($ngv, __DIR__ . '/0001_baseline.ngv.sql');
}];
