<?php
/** Adds engage_templates: the Studio's ready-made member messages, seeded with everyday and year-end ones, editable and retirable by staff (owner, 2026-12-22). lib/EngageTemplates.php, ADR 0097 revision. Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    EngageTemplates::ensure();
}];
