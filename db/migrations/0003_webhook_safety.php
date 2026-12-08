<?php
/** Webhook safety (lib/Webhooks.php): secret rotation, consecutive failures and the auto-pause on endpoints; duration and test flag on deliveries. Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    Migrations::runSql($main, __DIR__ . '/0003_webhook_safety.main.sql');
}];
