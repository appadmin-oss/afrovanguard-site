<?php
/** Adds ai_models_gone: models a provider answered as retired, skipped for 30 days so the same provider's successor is asked instead (lib/AiModels.php, ADR 0123). Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    AiModels::ensure();
}];
