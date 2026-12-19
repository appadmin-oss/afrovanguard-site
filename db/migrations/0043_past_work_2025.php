<?php
/** Fills in the 2025 projects from the 2025 Afrovanguard Impact Report and adds the four it lists that were missing (lib/PastWork.php, ADR 0080). Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    PastWork::correct($main);
    PastWork::seed($main);
}];
