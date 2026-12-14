<?php
/**
 * lib/McpServer.php — the Model Context Protocol tools behind /mcp (ADR 0024).
 *
 * mcp.php takes the HTTP request (Streamable HTTP, stateless, JSON responses),
 * checks the OAuth token (lib/McpOAuth.php) and hands each JSON-RPC message
 * here with the member it speaks for. Three tools, one per API endpoint, each a
 * thin call into lib/MeetingDiary.php, so the API and the connector cannot
 * disagree:
 *
 *   create_diary       POST /api/diaries
 *   record_attendance  POST /api/attendance
 *   find_member        GET  /api/members?query=
 *
 * The descriptions are written for the model reading them: they say what to
 * pull out of meeting notes and in which order to call the tools.
 */
declare(strict_types=1);

final class McpServer
{
    public const VERSIONS = ['2025-06-18', '2025-03-26', '2024-11-05'];
    public const NAME = 'afrovanguard-meetings';
    public const VERSION = '1.0.0';

    public const INSTRUCTIONS = "Afrovanguard meeting diaries. When someone asks you to post a meeting's notes to Afrovanguard: "
        . "1) read the notes and pull out the title, the date (YYYY-MM-DD), the start time if given, a summary, the decisions and the action items (task, owner, due date); "
        . "2) call create_diary; 3) call record_attendance with the id it returns and every attendee you can find (email when the notes have it, otherwise the full name), "
        . "setting on_time to false for anyone the notes say joined after the start; 4) for anyone returned as unmatched, use find_member to look them up, confirm with the user, and record them again by email. "
        . "Only admins and the secretariat can post; if a tool says so, tell the user. Never invent attendees, decisions or dates that are not in the notes.";

    public static function tools(): array
    {
        $str = static fn(string $d, int $max = 0) => ['type' => 'string', 'description' => $d] + ($max ? ['maxLength' => $max] : []);
        return [
            [
                'name' => 'create_diary',
                'title' => 'Post a meeting diary',
                'description' => "Save a management meeting to the Afrovanguard Diary, from its notes. Creates a private Diary entry for the signed-in poster "
                    . "(the summary is the entry; decisions and action items become tabs). Call this first, then record_attendance with the returned id. "
                    . "Pull everything from the notes: do not make up a decision, owner or due date the notes do not contain. Returns the diary id.",
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'title' => $str('The meeting\'s name, e.g. "Management meeting — December".', 160),
                        'date' => $str('The day the meeting was held, YYYY-MM-DD.') + ['pattern' => '^\d{4}-\d{2}-\d{2}$'],
                        'start_time' => $str('When it started, HH:MM 24-hour, Lagos time, if the notes say.') + ['pattern' => '^([01]\d|2[0-3]):[0-5]\d$'],
                        'summary' => $str('A faithful summary of what was discussed, in plain prose. Several short paragraphs are fine.', 20000),
                        'decisions' => ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => 50, 'description' => 'Each decision the meeting made, one sentence each.'],
                        'action_items' => ['type' => 'array', 'maxItems' => 50, 'description' => 'Each action agreed.', 'items' => [
                            'type' => 'object', 'required' => ['task'],
                            'properties' => ['task' => $str('What is to be done.', 500), 'owner' => $str('Who will do it, as named in the notes.', 160),
                                             'due' => $str('Due date YYYY-MM-DD, only if the notes give one.') + ['pattern' => '^\d{4}-\d{2}-\d{2}$']],
                        ]],
                        'source' => $str('Where the notes came from, e.g. "Google Meet transcript" or "secretary\'s notes".', 200),
                    ],
                    'required' => ['title', 'date', 'summary'],
                ],
                'annotations' => ['title' => 'Post a meeting diary', 'readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => false],
            ],
            [
                'name' => 'record_attendance',
                'title' => 'Record who attended',
                'description' => "Record who attended a meeting posted with create_diary. Give every attendee in the notes: their email if the notes have it, and their full name. "
                    . "Members are matched by email first, then by an exact, unique name. Set on_time to false for anyone who joined after the meeting started: "
                    . "only people who joined before the start are counted towards attendance. Each matched member is sent a copy of the diary. "
                    . "Returns who was matched and who was not, and why; for the unmatched, use find_member and record them again by email. Recording someone again replaces their earlier line.",
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'diary_id' => ['type' => 'integer', 'description' => 'The id create_diary returned.'],
                        'attendees' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 200, 'items' => [
                            'type' => 'object',
                            'properties' => ['email' => $str('Their email address, if known.', 191), 'name' => $str('Their full name as written in the notes.', 160),
                                             'on_time' => ['type' => 'boolean', 'description' => 'False if they joined after the meeting started. Defaults to true.']],
                        ]],
                    ],
                    'required' => ['diary_id', 'attendees'],
                ],
                'annotations' => ['title' => 'Record who attended', 'readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
            [
                'name' => 'find_member',
                'title' => 'Find a member',
                'description' => 'Search Afrovanguard members by part of a name or email (two letters or more). Use it to find the email of an attendee record_attendance could not match, then confirm the right person with the user before recording them.',
                'inputSchema' => ['type' => 'object', 'properties' => ['query' => $str('Part of a name or an email address.', 120)], 'required' => ['query']],
                'annotations' => ['title' => 'Find a member', 'readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
        ];
    }

    /** Run one tool as $u. Returns MeetingDiary's result array. */
    public static function call(array $u, string $name, array $args): array
    {
        return match ($name) {
            'create_diary' => MeetingDiary::post($u, $args, 'mcp', (string) ($u['oauth_client'] ?? '')),
            'record_attendance' => MeetingDiary::attend($u, (int) ($args['diary_id'] ?? 0), (array) ($args['attendees'] ?? [])),
            'find_member' => MeetingDiary::search($u, (string) ($args['query'] ?? '')),
            default => ['ok' => false, 'error' => 'No tool is called "' . $name . '".', 'status' => 404],
        };
    }

    /**
     * One JSON-RPC message in, its response out (null for a notification).
     * $u is the member the request's token speaks for.
     */
    public static function handle(array $msg, array $u): ?array
    {
        $id = $msg['id'] ?? null;
        $method = (string) ($msg['method'] ?? '');
        $params = is_array($msg['params'] ?? null) ? $msg['params'] : [];
        if (($msg['jsonrpc'] ?? '') !== '2.0' || $method === '') return self::error($id, -32600, 'Invalid request.');
        if (!array_key_exists('id', $msg)) return null;   // a notification: nothing to answer

        switch ($method) {
            case 'initialize':
                $want = (string) ($params['protocolVersion'] ?? '');
                return self::result($id, [
                    'protocolVersion' => in_array($want, self::VERSIONS, true) ? $want : self::VERSIONS[0],
                    'capabilities' => ['tools' => ['listChanged' => false]],
                    'serverInfo' => ['name' => self::NAME, 'title' => 'Afrovanguard meeting diaries', 'version' => self::VERSION],
                    'instructions' => self::INSTRUCTIONS,
                ]);
            case 'ping':
                return self::result($id, new stdClass());
            case 'tools/list':
                return self::result($id, ['tools' => self::tools()]);
            case 'tools/call':
                $name = (string) ($params['name'] ?? '');
                if (!in_array($name, array_column(self::tools(), 'name'), true)) return self::error($id, -32602, 'Unknown tool: ' . $name);
                try {
                    $r = self::call($u, $name, is_array($params['arguments'] ?? null) ? $params['arguments'] : []);
                } catch (Throwable $e) {
                    error_log('[mcp] ' . $name . ': ' . $e->getMessage());
                    $r = ['ok' => false, 'error' => 'Something went wrong on the site. Try again in a minute.'];
                }
                unset($r['status']);
                return self::result($id, ['content' => [['type' => 'text', 'text' => json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)]],
                                          'structuredContent' => $r, 'isError' => empty($r['ok'])]);
            default:
                return self::error($id, -32601, 'Method not found: ' . $method);
        }
    }

    private static function result($id, $result): array { return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]; }
    public static function error($id, int $code, string $message): array { return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]]; }
}
