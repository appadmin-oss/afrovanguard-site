<?php
/** Adds meeting_diaries.kind, agenda, next_on and links, and the meetdiary_actions and meetdiary_addenda tables (lib/MeetingFolders.php, ADR 0139). Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    MeetingFolders::ensure();
}];
