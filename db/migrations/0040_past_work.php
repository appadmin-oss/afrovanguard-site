<?php
/** Afrovanguard's work from 2017 to 2025, from the Annual Report, put in the publishing queue (lib/PastWork.php, ADR 0080). Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    PastWork::seed($main);
}];
