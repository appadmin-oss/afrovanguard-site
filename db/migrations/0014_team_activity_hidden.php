<?php
/** A person can hide their activity (tasks, projects, timeline) from their People profile: team.activity_hidden (lib/PersonRecord.php, ADR 0023). Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    if (!Database::tableExists('team')) return;   // av_team_ensure() makes the table with the column
    if (!Database::columnExists('team', 'activity_hidden')) Database::execSchema($main, 'ALTER TABLE team ADD COLUMN activity_hidden INTEGER NOT NULL DEFAULT 0');
}];
