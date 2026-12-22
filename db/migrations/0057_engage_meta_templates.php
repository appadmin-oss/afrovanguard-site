<?php
/** Adds engage_meta_templates: which WhatsApp templates were sent to Meta for review and Meta's decision on each (owner, 2026-12-22: bulk send for approval). lib/EngageTemplates.php. Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    EngageTemplates::ensure();
}];
