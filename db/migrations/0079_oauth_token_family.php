<?php
/** oauth_tokens.family_at: when the person allowed the connection, so refreshing cannot keep it alive for ever (lib/McpOAuth.php, ADR 0149 amendment 2). Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    McpOAuth::ensure();
}];
