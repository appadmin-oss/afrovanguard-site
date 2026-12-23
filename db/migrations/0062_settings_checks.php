<?php
/** Adds av_settings_checks: the last result of each Setup connection test, so the Setup screen says when each last worked and lists what needs attention (ADR 0112). Owner, 2026-12-23; lib/AvSettings.php. Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    AvSettings::ensure();
}];
