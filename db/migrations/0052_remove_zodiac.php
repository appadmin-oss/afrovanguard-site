<?php
/** Removes the Daily Alignment's opt-in zodiac line (owner, 2026-12-20): the signs members saved (user_prefs 'alignment.zodiac') are deleted, since nothing reads them any more. lib/Alignment.php, ADR 0062 (amended). Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    Prefs::ensure();
    $main->prepare('DELETE FROM user_prefs WHERE pref_key = ?')->execute(['alignment.zodiac']);
}];
