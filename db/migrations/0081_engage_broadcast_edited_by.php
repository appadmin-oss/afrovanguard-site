<?php
/** engage_broadcasts.edited_by: who last changed a broadcast, who may not approve it either (lib/EngageBroadcasts.php, ADR 0152). Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    EngageBroadcasts::ensure();
}];
