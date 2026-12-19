<?php
/** Who keeps a People profile off the page (ADR 0027): team.hidden_at / hidden_reason / hidden_by when the Studio hid it,
 *  team.opted_out_at when the member took themselves off. Each side's choice stops the other undoing it.
 *  Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    if (!Database::tableExists('team')) return;   // av_team_ensure() makes the table with the columns
    foreach (['hidden_at', 'hidden_reason', 'hidden_by', 'opted_out_at'] as $c) {
        if (!Database::columnExists('team', $c)) Database::execSchema($main, "ALTER TABLE team ADD COLUMN $c TEXT NOT NULL DEFAULT ''");
    }
}];
