<?php
/** Removes the 2022 summit partners the first seed took from a news search, not the Annual Report, and filler text (lib/PastWork.php correct(), ADR 0080). Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    PastWork::correct($main);
}];
