<?php
/** Meeting diaries posted from Claude, their attendance, quarterly commitment certificates, and the OAuth server for MCP clients (lib/MeetingDiary.php, lib/McpOAuth.php, ADR 0024). Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    Migrations::runSql($main, __DIR__ . '/0015_meeting_diaries.main.sql');
}];
