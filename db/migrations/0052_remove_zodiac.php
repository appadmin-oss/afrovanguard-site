<?php
/**
 * Reissued 2026-12-20. The first body deleted members' saved zodiac signs (user_prefs
 * 'alignment.zodiac'). The owner wanted them kept: the zodiac still works under the hood,
 * it is only not shown on member screens. So this now deletes nothing. A server that ran
 * the first body is accepted by Migrations::REISSUED. lib/Alignment.php, ADR 0062.
 */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    /* Nothing to do: saved signs are kept. */
}];
