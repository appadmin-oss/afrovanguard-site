<?php
/** Partner logos: one per organisation, set from the Studio (lib/PartnerLogos.php, ADR 0082). Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    Migrations::runSql($main, __DIR__ . '/0044_partner_logos.main.sql');
}];
