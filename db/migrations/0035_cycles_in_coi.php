<?php
/** Cycles of Influence inside COI (ADR 0065): a COI circle may belong to one cycle.
 *  circles.cycle_id (0 = none). Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    if (Database::tableExists('circles') && !Database::columnExists('circles', 'cycle_id')) {
        Database::execSchema($main, 'ALTER TABLE circles ADD COLUMN cycle_id INTEGER NOT NULL DEFAULT 0');
    }
}];
