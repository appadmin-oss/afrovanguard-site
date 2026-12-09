<?php
/** Confidential feedback on Circle Leads (lib/LeadFeedback.php, ADR 0018). Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    Migrations::runSql($main, __DIR__ . '/0011_lead_feedback.main.sql');
}];
