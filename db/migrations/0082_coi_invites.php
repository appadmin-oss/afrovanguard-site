<?php
/** coi_invites: one row per member per circle-invitation day, for the COI dashboard's invitation funnel (lib/Engage.php coiDue, ADR 0162). Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    Engage::ensure();
}];
