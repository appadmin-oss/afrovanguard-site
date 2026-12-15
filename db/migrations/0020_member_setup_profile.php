<?php
/** Everyone gives a profile on joining (ADR 0030): member_profiles.profession and .location, and when the profile was completed (lib/MemberSetup.php).
 *  Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    if (!Database::tableExists('member_profiles')) return;   // MemberRoster::ensure() makes it, and MemberSetup::ensure() adds these
    foreach (['profession' => "VARCHAR(120) NOT NULL DEFAULT ''", 'location' => "VARCHAR(120) NOT NULL DEFAULT ''", 'setup_at' => "VARCHAR(32) NOT NULL DEFAULT ''"] as $c => $decl) {
        if (!Database::columnExists('member_profiles', $c)) Database::execSchema($main, "ALTER TABLE member_profiles ADD COLUMN $c $decl");
    }
}];
