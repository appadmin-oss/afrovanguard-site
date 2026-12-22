<?php
/** Adds coi_charter_accepts (a member's commitment to the circle's principle) and circle_posts / circle_post_answers (a circle's own board between sessions). Owner, 2026-12-22; lib/CoiCharter.php, lib/CircleBoard.php, ADR 0098. Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    CoiCharter::ensure();
    CircleBoard::ensure();
}];
