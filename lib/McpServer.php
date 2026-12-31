<?php
/**
 * lib/McpServer.php — the Model Context Protocol tools behind /mcp (ADR 0024).
 *
 * mcp.php takes the HTTP request (Streamable HTTP, stateless, JSON responses),
 * checks the OAuth token (lib/McpOAuth.php) and hands each JSON-RPC message
 * here with the member it speaks for. Each tool is a thin call into
 * lib/MeetingDiary.php or lib/MeetingFolders.php, so the API and the connector
 * cannot disagree:
 *
 *   create_diary       POST /api/diaries        (type, agenda, next meeting, links: ADR 0139)
 *   record_attendance  POST /api/attendance
 *   find_member        GET  /api/members?query=
 *   list_meetings      the folders, and the meetings in one, or a search    (ADR 0139)
 *   get_meeting        one meeting in full
 *   open_action_items  action items not yet done
 *   add_to_meeting     a correction or follow-up on a meeting already posted
 *
 * The descriptions are written for the model reading them: they say what to
 * pull out of meeting notes and in which order to call the tools.
 */
declare(strict_types=1);

final class McpServer
{
    public const VERSIONS = ['2025-06-18', '2025-03-26', '2024-11-05'];
    public const NAME = 'afrovanguard-meetings';
    public const VERSION = '1.1.0';

    public const INSTRUCTIONS = "Afrovanguard meeting diaries. When someone asks you to post a meeting's notes to Afrovanguard: "
        . "1) read the notes and pull out the title, the date (YYYY-MM-DD), the start time if given, the meeting type (management, board, coi, projects, partners or other), "
        . "the agenda, a summary, the decisions, the action items (task, owner, due date), the next meeting's date and any links (recording, slides, documents); "
        . "2) call create_diary: each action item with a named owner becomes a task for that member, so give the owner's full name or email exactly; "
        . "3) call record_attendance with the id it returns and every attendee you can find (email when the notes have it, otherwise the full name), "
        . "setting on_time to false for anyone the notes say joined after the start; 4) for anyone returned as unmatched, use find_member to look them up, confirm with the user, and record them again by email. "
        . "Meetings are filed in folders by type, then year. To answer questions about past meetings, use list_meetings (folders, or a search) and get_meeting; "
        . "for what is still to be done, open_action_items. To fix or add to a meeting already posted, use add_to_meeting: never post the same meeting twice. "
        . "Anyone signed in with a confirmed @afrovanguard.org.ng address, and any verified member, can post their own meetings and record attendance and follow-ups on them; admins and the secretariat can work on every meeting. A member's attendance record counts toward commitment once the secretariat records it too. If a tool says no, tell the user. "
        . "Never invent attendees, decisions, owners or dates that are not in the notes.";

    public static function tools(): array
    {
        $str = static fn(string $d, int $max = 0) => ['type' => 'string', 'description' => $d] + ($max ? ['maxLength' => $max] : []);
        return [
            [
                'name' => 'create_diary',
                'title' => 'Post a meeting diary',
                'description' => "Save a management meeting to the Afrovanguard Diary, from its notes. Creates a private Diary entry for the signed-in poster "
                    . "(the summary is the entry; decisions and action items become tabs), files it under its type and year, and makes each action item with a named owner a task for that member. "
                    . "Call this first, then record_attendance with the returned id. "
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
                        'kind' => ['type' => 'string', 'enum' => array_keys(MeetingFolders::KINDS), 'description' => 'The type of meeting, which is its folder: management (the default), board, coi (Circle of Influence), projects, partners or other.'],
                        'agenda' => ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => MeetingFolders::MAX_AGENDA, 'description' => 'The agenda items, in order, if the notes give them.'],
                        'next_meeting' => $str('The date of the next meeting, YYYY-MM-DD, only if the notes give one.') + ['pattern' => '^\\d{4}-\\d{2}-\\d{2}$'],
                        'links' => ['type' => 'array', 'maxItems' => MeetingFolders::MAX_LINKS, 'description' => 'Links the notes give: the recording, slides, documents.', 'items' => [
                            'type' => 'object', 'required' => ['url'],
                            'properties' => ['label' => $str('What it is, e.g. "Recording".', 120), 'url' => $str('The web address, https://…', 500)],
                        ]],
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
                'description' => 'Search Afrovanguard members by part of a name (admins and the secretariat: also by email, and see emails; two letters or more). Use it to find the email of an attendee record_attendance could not match, then confirm the right person with the user before recording them.',
                'inputSchema' => ['type' => 'object', 'properties' => ['query' => $str('Part of a name or an email address.', 120)], 'required' => ['query']],
                'annotations' => ['title' => 'Find a member', 'readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
            [
                'name' => 'list_meetings',
                'title' => 'List or search meetings',
                'description' => 'With no arguments, returns the folders (meeting types, then years) and how many meetings each holds. With kind and/or year, the meetings in that folder, newest first. '
                    . 'With query, meetings whose title, summary, decisions, action items, agenda or corrections contain it. Returns each meeting\'s id for get_meeting. Members other than admins and the secretariat see only meetings they posted or attended.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'kind' => ['type' => 'string', 'enum' => array_keys(MeetingFolders::KINDS), 'description' => 'The folder: the type of meeting.'],
                    'year' => $str('The year, e.g. "2027".') + ['pattern' => '^\\d{4}$'],
                    'query' => $str('Words to search for.', 120),
                ]],
                'annotations' => ['title' => 'List or search meetings', 'readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
            [
                'name' => 'get_meeting',
                'title' => 'Read a meeting',
                'description' => 'One meeting in full: date, type, agenda, who was present, late or not matched, the summary, decisions, action items with their owners and whether each is done, corrections and follow-ups, the next meeting and links. Also the address of its minutes as a PDF.',
                'inputSchema' => ['type' => 'object', 'properties' => ['diary_id' => ['type' => 'integer', 'description' => 'The meeting\'s id, from list_meetings or create_diary.']], 'required' => ['diary_id']],
                'annotations' => ['title' => 'Read a meeting', 'readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
            [
                'name' => 'open_action_items',
                'title' => 'Action items still open',
                'description' => 'Action items from meetings that are not done yet, earliest due date first, each with its meeting. Narrow by part of an owner\'s name, or by meeting type.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'owner' => $str('Part of the owner\'s name.', 120),
                    'kind' => ['type' => 'string', 'enum' => array_keys(MeetingFolders::KINDS), 'description' => 'Only meetings of this type.'],
                ]],
                'annotations' => ['title' => 'Action items still open', 'readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
            [
                'name' => 'add_to_meeting',
                'title' => 'Add a correction or follow-up',
                'description' => 'Add a correction or a follow-up to a meeting already posted, instead of posting it again. It is kept with the meeting, on its Diary entry and in its minutes, with who added it and when. Admins and the secretariat on any meeting; other members on meetings they posted.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'diary_id' => ['type' => 'integer', 'description' => 'The meeting\'s id.'],
                    'kind' => ['type' => 'string', 'enum' => array_keys(MeetingFolders::ADDENDA), 'description' => 'correction: something in the record was wrong. follow_up: what happened after.'],
                    'text' => $str('What to add, in plain sentences.', 5000),
                ], 'required' => ['diary_id', 'kind', 'text']],
                'annotations' => ['title' => 'Add a correction or follow-up', 'readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => false],
            ],
        ];
    }

    /**
     * Run one tool as $u. Returns MeetingDiary's or MeetingFolders' result array,
     * with the site's own links made absolute: Claude cannot open a bare path.
     */
    public static function call(array $u, string $name, array $args): array
    {
        return self::absolute(self::run($u, $name, $args));
    }

    private static function absolute(array $r): array
    {
        $base = McpOAuth::base();
        array_walk_recursive($r, static function (&$v, $k) use ($base): void {
            if (is_string($v) && in_array($k, ['url', 'minutes_pdf', 'minutes_url', 'diary_url'], true) && str_starts_with($v, '/') && !str_starts_with($v, '//')) $v = $base . $v;
        });
        return $r;
    }

    private static function run(array $u, string $name, array $args): array
    {
        return match ($name) {
            'create_diary' => MeetingDiary::post($u, $args, 'mcp', (string) ($u['oauth_client'] ?? '')),
            'record_attendance' => MeetingDiary::attend($u, (int) ($args['diary_id'] ?? 0), (array) ($args['attendees'] ?? [])),
            'find_member' => MeetingDiary::search($u, (string) ($args['query'] ?? '')),
            'list_meetings' => self::listMeetings($u, $args),
            'get_meeting' => ($m = MeetingFolders::one($u, (int) ($args['diary_id'] ?? 0)))
                ? ['ok' => true, 'meeting' => $m + ['minutes_pdf' => $m['minutes_url'] . '&pdf=1']]
                : ['ok' => false, 'error' => 'There is no meeting with that id that you can read.', 'status' => 404],
            'open_action_items' => ['ok' => true, 'items' => MeetingFolders::openActions($u, (string) ($args['owner'] ?? ''), (string) ($args['kind'] ?? ''))],
            'add_to_meeting' => MeetingFolders::addendum($u, (int) ($args['diary_id'] ?? 0), (string) ($args['kind'] ?? ''), (string) ($args['text'] ?? '')),
            default => ['ok' => false, 'error' => 'No tool is called "' . $name . '".', 'status' => 404],
        };
    }

    private static function listMeetings(array $u, array $args): array
    {
        $kind = (string) ($args['kind'] ?? ''); $year = (string) ($args['year'] ?? ''); $q = (string) ($args['query'] ?? '');
        if ($kind !== '' && MeetingFolders::kindOf($kind) === null) return ['ok' => false, 'error' => 'The type must be one of: ' . implode(', ', array_keys(MeetingFolders::KINDS)) . '.', 'status' => 422];
        if ($kind === '' && $year === '' && trim($q) === '') return ['ok' => true, 'folders' => MeetingFolders::folders($u)];
        return ['ok' => true, 'meetings' => MeetingFolders::find($u, ['kind' => $kind, 'year' => $year, 'q' => $q, 'limit' => 50])];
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
