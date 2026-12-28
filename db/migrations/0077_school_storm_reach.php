<?php
/** Corrects the seeded Alimosho School Storm reach: 3,000 in 2023 and 2,000 in 2024, not 30,000 and 32,000 (lib/PastWork.php FIX_COUNTS, owner 2026-12-28). Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    PastWork::correct($main);
}];
