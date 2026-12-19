<?php
/** A member's own goal in dated steps with free resources (lib/GoalCoach.php, ADR 0079). Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    Migrations::runSql($main, __DIR__ . '/0041_goal_steps.main.sql');
}];
