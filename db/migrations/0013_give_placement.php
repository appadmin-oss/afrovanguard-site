<?php
/** "Give an amount, we place it" (lib/GivePlace.php, ADR 0021): held plans, per-gift credits, and money held toward an item's next unit. Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    Migrations::runSql($main, __DIR__ . '/0013_give_placement.main.sql');
    try {
        if (!Database::columnExists('av_appeal_items', 'pledged_ngn')) $main->exec('ALTER TABLE av_appeal_items ADD COLUMN pledged_ngn INTEGER NOT NULL DEFAULT 0');
    } catch (Throwable $e) { /* av_appeal_items is made by Appeals::ensure(), which adds the column then */ }
}];
