<?php
/** Member profiles (ADR 0029): team.profession, and team_pictures, the pictures a member adds to their own profile (lib/ProfileGallery.php).
 *  Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    if (Database::tableExists('team') && !Database::columnExists('team', 'profession')) {
        Database::execSchema($main, "ALTER TABLE team ADD COLUMN profession TEXT NOT NULL DEFAULT ''");
    }
    Migrations::runSql($main, __DIR__ . '/0019_member_profile_extras.main.sql');
}];
