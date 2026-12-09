<?php
/** Influence Sessions (lib/CircleSessions.php, ADR 0014): circle sessions, the subject library, partner check-ins, and mentor_sessions.circle_session_id. Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    Migrations::runSql($main, __DIR__ . '/0007_influence_sessions.main.sql');
    try {
        if (!Database::columnExists('mentor_sessions', 'circle_session_id')) $main->exec('ALTER TABLE mentor_sessions ADD COLUMN circle_session_id INTEGER NOT NULL DEFAULT 0');
    } catch (Throwable $e) { /* mentor_sessions is made by Mentorship::ensure(); CircleSessions::ensure() adds the column then */ }
}];
