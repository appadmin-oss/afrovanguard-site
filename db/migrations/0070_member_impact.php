<?php
/** Adds member_impact and member_impact_people (lib/MemberImpact.php): impact a member records and someone near them confirms, counted once per person (ADR 0128). Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    MemberImpact::ensure();
}];
