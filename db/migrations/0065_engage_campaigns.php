<?php
/** Adds engage_campaigns and engage_broadcasts.campaign_id: a series of broadcasts drafted whole by AI and approved by a second person (lib/EngageCampaigns.php, ADR 0123). Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    EngageCampaigns::ensure();
}];
