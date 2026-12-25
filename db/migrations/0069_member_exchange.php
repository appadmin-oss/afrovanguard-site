<?php
/** Adds member_exchange_posts and member_exchange_replies (lib/MemberExchange.php) and the kind of a member's idea, a project or an improvement (lib/MemberPicks.php), for ADR 0127. Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    MemberExchange::ensure();
    MemberPicks::ensure();
}];
