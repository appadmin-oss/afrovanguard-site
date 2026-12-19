<?php
/** Territories and the Influence Journal (lib/InfluenceJournal.php, ADR 0016): member_territories, influence_journal, commitments.territory. Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    Migrations::runSql($main, __DIR__ . '/0009_influence_journal.main.sql');
    try {
        if (!Database::columnExists('commitments', 'territory')) $main->exec("ALTER TABLE commitments ADD COLUMN territory VARCHAR(16) NOT NULL DEFAULT ''");
    } catch (Throwable $e) { /* commitments is made by Commitments::ensure(); InfluenceJournal::ensure() adds the column then */ }
}];
