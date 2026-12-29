<?php
/** engage_campaigns.exit_on: what ends a campaign for a member who has done it (lib/EngageSmart.php, ADR 0151). Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    EngageCampaigns::ensure();
}];
