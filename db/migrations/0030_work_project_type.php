<?php
/** work_projects.kind: the project's type, Solo, Collaborative or General (WorkProjects::TYPES, ADR 0049).
 *  Blank on older rows: WorkProjects::typeOf() works it out from who is on it.
 *  Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    if (!Database::tableExists('work_projects')) return;   // WorkProjects::ensure() makes it with the column
    if (!Database::columnExists('work_projects', 'kind')) Database::execSchema($main, "ALTER TABLE work_projects ADD COLUMN kind VARCHAR(16) NOT NULL DEFAULT ''");
}];
