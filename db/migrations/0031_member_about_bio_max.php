<?php
/** member_profiles.about holds up to Bio::MAX characters, the one bio limit (ADR 0050).
 *  It was VARCHAR(600), which refused what the Studio allows. SQLite does not enforce a
 *  VARCHAR length, so only MySQL and PostgreSQL need the column widened.
 *  Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    if (!Database::tableExists('member_profiles') || !Database::columnExists('member_profiles', 'about')) return; // MemberRoster::ensure() makes it TEXT
    if ($driver === 'mysql') $main->exec('ALTER TABLE member_profiles MODIFY about TEXT');
    elseif ($driver === 'pgsql') $main->exec('ALTER TABLE member_profiles ALTER COLUMN about TYPE TEXT');
}];
