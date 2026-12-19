<?php
/** Form protection (lib/FormGuard.php): the block list and the decision log. Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    Migrations::runSql($main, __DIR__ . '/0005_form_protection.main.sql');
}];
