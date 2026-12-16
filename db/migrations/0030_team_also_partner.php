<?php
/** team.also_partner: someone placed anywhere on the People page who is also a partner, and so is
 *  listed under Partners as well (lib/people.php av_people_facets, ADR 0049).
 *  Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    if (!Database::tableExists('team')) return;   // av_team_ensure() makes it with the column
    if (!Database::columnExists('team', 'also_partner')) Database::execSchema($main, 'ALTER TABLE team ADD COLUMN also_partner INTEGER NOT NULL DEFAULT 0');
}];
