<?php
/** The hero of each expression's page, set by staff (lib/ExpressionHero.php, ADR 0077). Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    Migrations::runSql($main, __DIR__ . '/0046_expression_hero.main.sql');
}];
