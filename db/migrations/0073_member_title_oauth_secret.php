<?php
/** Adds member_profiles.title (lib/MemberSetup.php, ADR 0137) and oauth_clients.auth_method and secret_hash (lib/McpOAuth.php, ADR 0138). Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    MemberSetup::ensure();
    McpOAuth::ensure();
}];
