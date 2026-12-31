<?php
declare(strict_types=1);

/**
 * Ready-made member messages for the Studio's broadcast form ("Start from a
 * template"), kept in engage_templates so staff can edit them, add their own
 * and retire old ones. DEFAULTS (and YearLetter::TEMPLATES) are seeded once
 * each by key: a template someone edited or retired is never overwritten.
 * Picking one only fills the form: saving makes a draft, and a second person
 * approves it before anything goes (EngageBroadcasts). A template never sends.
 *
 * Placeholders are filled for each member (EngagePersonal::render): {first},
 * {portal} (their portal link), and in the year-end season {year}. Words in
 * [square brackets] are for the writer to fill in; a broadcast cannot be saved
 * while any are left (EngageBroadcasts::clean).
 *
 * Each 'sms' is the WhatsApp and SMS text: short (at most 300 characters before
 * the name and link go in), one idea, one link. No template shames a member,
 * names an amount owed, or says what someone missed.
 */
final class EngageTemplates
{
    public const DEFAULTS = [
        'Everyday' => [
            'week_ahead' => [
                'label' => 'Your week ahead (Monday)',
                'title' => 'Your week with Afrovanguard, {first}',
                'body'  => "Good morning {first},\n\nA new week, and a few things are waiting for you: your tasks, this week's meetings and what is new from your circle.\n\nTake two minutes to look, pick one thing to finish by Friday, and tell your team.",
                'sms'   => 'Good morning {first}. A new week with Afrovanguard: your tasks and meetings are waiting. Pick one thing to finish by Friday: {portal}',
                'cta'   => 'See my week',
            ],
            'task_waiting' => [
                'label' => 'A task is waiting',
                'title' => 'A task is waiting for you, {first}',
                'body'  => "Hi {first},\n\nYou have a task waiting in your portal. If it is done, mark it done so your team knows. If you are stuck, say so on the task and someone will help.\n\nSmall steps keep the whole team moving.",
                'sms'   => 'Hi {first}, a task is waiting for you. Done? Mark it done. Stuck? Say so on the task and we will help: {portal}',
                'cta'   => 'Open my tasks',
            ],
            'come_to_centre' => [
                'label' => 'Come to the centre',
                'title' => 'Your seat at the centre is waiting, {first}',
                'body'  => "Hi {first},\n\nThe centre is open this week and your people will be there. Come and work, learn or just say hello.\n\nRemember to check in at the gate so your visit counts.",
                'sms'   => 'Hi {first}, the centre is open this week and your people will be there. Come by, and check in at the gate so it counts: {portal}',
                'cta'   => 'See the centre times',
            ],
            'change_of_plan' => [
                'label' => 'Change of plan',
                'title' => 'Change of plan: [what changed]',
                'body'  => "Hi {first},\n\nA quick change: [what changed, and the new time or place].\n\nEverything else stays the same. Sorry for the short notice, and thank you for adjusting.",
                'sms'   => 'Hi {first}, a change of plan: [what changed, new time or place]. Everything else stays the same. Details: {portal}',
                'cta'   => 'See the details',
            ],
            'quick_thanks' => [
                'label' => 'Thank you (after an activity)',
                'title' => 'Thank you, {first}',
                'body'  => "Hi {first},\n\nThank you for being part of [the activity]. [One thing it achieved.]\n\nIt happened because people like you turned up. The photos and next steps are in your portal.",
                'sms'   => 'Thank you, {first}, for being part of [the activity]. Together we [one thing it achieved]. Photos and next steps: {portal}',
                'cta'   => 'See what we did',
            ],
        ],
        'Meetings and events' => [
            'meeting_today' => [
                'label' => 'Meeting today',
                'title' => 'We meet today at [time], {first}',
                'body'  => "Hi {first},\n\nA reminder that [the meeting] is today at [time], [place or online].\n\nPlease be on time; the link and the agenda are in your portal. If you cannot make it, let the team know there.",
                'sms'   => 'Hi {first}, a reminder that [the meeting] is today at [time] in [place or online]. You will find the link and the agenda here: {portal}',
                'cta'   => 'Open the meeting',
            ],
            'event_invite' => [
                'label' => 'Event invitation',
                'title' => 'You are invited: [event]',
                'body'  => "Hi {first},\n\nYou are invited to [event] on [day] at [time], [place].\n\n[One line on why it is worth coming.]\n\nSay you are coming in your portal so we can plan for you.",
                'sms'   => 'Hi {first}, you are warmly invited to [event] on [day] from [time] at [place]. Please tell us you are coming, so we can plan for you: {portal}',
                'cta'   => 'Say I am coming',
            ],
            'event_tomorrow' => [
                'label' => 'Event tomorrow',
                'title' => 'See you tomorrow at [event], {first}',
                'body'  => "Hi {first},\n\n[Event] is tomorrow at [time], [place]. [What to bring.]\n\nWe are looking forward to seeing you.",
                'sms'   => 'Hi {first}, we look forward to seeing you tomorrow at [event] from [time] at [place]. Please remember to bring [what to bring]. All the details are here: {portal}',
                'cta'   => 'See the details',
            ],
        ],
        'Learning and growth' => [
            'course_nudge' => [
                'label' => 'Pick up your course',
                'title' => 'Your next lesson is ready, {first}',
                'body'  => "Hi {first},\n\nYour next lesson in the Academy is ready. Fifteen minutes today keeps you moving.\n\nPick up where you stopped.",
                'sms'   => 'Hi {first}, your next Academy lesson is ready. Fifteen minutes today keeps you moving: {portal}',
                'cta'   => 'Continue learning',
            ],
            'goal_checkin' => [
                'label' => 'Check in on your goal',
                'title' => 'How is your goal going, {first}?',
                'body'  => "Hi {first},\n\nHow is your goal going? Take a minute to tick off a step, or write the next one.\n\nIf it has changed, that is fine: change it in your portal and keep going.",
                'sms'   => 'Hi {first}, how is your goal going? Tick off a step or write the next one: {portal}',
                'cta'   => 'Update my goal',
            ],
            'mentor_nudge' => [
                'label' => 'Your Circle of Influence',
                'title' => 'Someone in your circle would like to hear from you',
                'body'  => "Hi {first},\n\nYour Circle of Influence works best when people talk often. Send a short message to your mentor or mentee this week, or ask for a meeting.\n\nOne conversation can change a month.",
                'sms'   => 'Hi {first}, your Circle of Influence works best when you talk often. Send your mentor or mentee a short message this week: {portal}',
                'cta'   => 'Open my circle',
            ],
        ],
        'Membership' => [
            'welcome' => [
                'label' => 'Welcome a new member',
                'title' => 'Welcome to Afrovanguard, {first}',
                'body'  => "Dear {first},\n\nWelcome. We are glad you are here.\n\nYour portal is where everything lives: your tasks, your meetings, your learning and your people. Start by finishing your profile and saying hello in the community.\n\nIf you need anything, ask; someone will answer.",
                'sms'   => 'Welcome to Afrovanguard, {first}! Your portal is ready: finish your profile and say hello in the community: {portal}',
                'cta'   => 'Open my portal',
            ],
            'we_miss_you' => [
                'label' => 'We miss you (quiet members)',
                'title' => 'Your place is still here, {first}',
                'body'  => "Hi {first},\n\nWe have not seen you for a while, and we wanted to say your place at Afrovanguard is still here.\n\nWhenever you are ready, one small thing is enough: read what is new, or say hello to your team.",
                'sms'   => 'Hi {first}, your place at Afrovanguard is still here. Whenever you are ready, one small step is enough: {portal}',
                'cta'   => 'See what is new',
            ],
            'dues_reminder' => [
                'label' => 'Membership dues (gentle reminder)',
                'title' => 'Your membership dues, {first}',
                'body'  => "Hi {first},\n\nA gentle reminder that membership dues for [period] are open. Your portal shows what is due and the ways to pay.\n\nIf now is hard, tell us there; we would rather talk than lose you.",
                'sms'   => 'Hi {first}, a gentle reminder: membership dues for [period] are open. See yours and the ways to pay: {portal}',
                'cta'   => 'See my dues',
            ],
            'profile_update' => [
                'label' => 'Update your details',
                'title' => 'Are your details up to date, {first}?',
                'body'  => "Hi {first},\n\nPlease take a minute to check your phone number, photo and emergency contact in your portal.\n\nIt helps us reach you, and it keeps your member card right.",
                'sms'   => 'Hi {first}, please check your phone number, photo and emergency contact are up to date: {portal}',
                'cta'   => 'Check my details',
            ],
            'feedback' => [
                'label' => 'Ask for feedback',
                'title' => 'Two minutes for your view, {first}?',
                'body'  => "Hi {first},\n\nWe want to know how [the thing] is working for you. It takes two minutes, and we read every answer.\n\n[What we will do with it.]",
                'sms'   => 'Hi {first}, two minutes for your view on [the thing]? We read every answer: {portal}',
                'cta'   => 'Give my view',
            ],
        ],
    ];

    public const YEAR_END = 'Year-end (15 December to 6 January)';
    private static bool $ready = false;

    public static function ensure(): void
    {
        if (self::$ready) return; self::$ready = true;
        $db = Database::pdo();
        Database::execSchema($db, "CREATE TABLE IF NOT EXISTS engage_templates (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tkey VARCHAR(60) NOT NULL DEFAULT '',
            grp VARCHAR(60) NOT NULL DEFAULT 'Everyday',
            label VARCHAR(80) NOT NULL DEFAULT '',
            title VARCHAR(140) NOT NULL DEFAULT '',
            body TEXT,
            sms_body VARCHAR(480) NOT NULL DEFAULT '',
            url VARCHAR(500) NOT NULL DEFAULT '{portal}',
            cta VARCHAR(60) NOT NULL DEFAULT '',
            built_in INTEGER NOT NULL DEFAULT 0,
            retired INTEGER NOT NULL DEFAULT 0,
            updated_by VARCHAR(160) NOT NULL DEFAULT '',
            updated_at VARCHAR(32) NOT NULL DEFAULT ''
        )");
        try { Database::execSchema($db, 'CREATE UNIQUE INDEX IF NOT EXISTS ux_engage_templates_key ON engage_templates(tkey)'); } catch (Throwable $e) {}
        /* What was sent to Meta for review, and Meta's decision (owner, 2026-12-22: "a place to bulk send for approval"). */
        Database::execSchema($db, "CREATE TABLE IF NOT EXISTS engage_meta_templates (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name VARCHAR(120) NOT NULL DEFAULT '',
            body_hash VARCHAR(64) NOT NULL DEFAULT '',
            status VARCHAR(30) NOT NULL DEFAULT '',
            reason VARCHAR(500) NOT NULL DEFAULT '',
            submitted_at VARCHAR(32) NOT NULL DEFAULT '',
            checked_at VARCHAR(32) NOT NULL DEFAULT ''
        )");
        try { Database::execSchema($db, 'CREATE UNIQUE INDEX IF NOT EXISTS ux_engage_meta_name ON engage_meta_templates(name)'); } catch (Throwable $e) {}
        self::seed();
    }

    /** Adds any default that is missing, by key, and brings built-in ones nobody has edited up to the current wording. Returns how many were added. */
    public static function seed(): int
    {
        $db = Database::pdo();
        $have = array_flip(array_map('strval', $db->query('SELECT tkey FROM engage_templates')->fetchAll(PDO::FETCH_COLUMN)));
        $groups = self::DEFAULTS;
        if (class_exists('YearLetter')) $groups[self::YEAR_END] = YearLetter::TEMPLATES;
        $ins = $db->prepare('INSERT INTO engage_templates (tkey, grp, label, title, body, sms_body, url, cta, built_in, updated_by, updated_at) VALUES (?,?,?,?,?,?,?,?,1,?,?)');
        $n = 0;
        $fresh = $db->prepare("UPDATE engage_templates SET label = ?, title = ?, body = ?, sms_body = ?, cta = ? WHERE tkey = ? AND built_in = 1 AND updated_by = 'seed'
            AND (label <> ? OR title <> ? OR body <> ? OR sms_body <> ? OR cta <> ?)");
        foreach ($groups as $g => $list) foreach ($list as $k => $t) {
            if (isset($have[$k])) { $v = [$t['label'], $t['title'], $t['body'], $t['sms'], $t['cta']]; $fresh->execute(array_merge($v, [$k], $v)); continue; }
            $ins->execute([$k, $g, $t['label'], $t['title'], $t['body'], $t['sms'], $t['url'] ?? '{portal}', $t['cta'], 'seed', Engage::stamp()]);
            $n++;
        }
        return $n;
    }

    /** The templates in use, grouped in a steady order (everyday first, year-end last), keyed by id. */
    public static function all(): array
    {
        self::ensure();
        $order = array_flip(array_merge(array_keys(self::DEFAULTS), [self::YEAR_END]));
        $rows = Database::pdo()->query('SELECT * FROM engage_templates WHERE retired = 0')->fetchAll(PDO::FETCH_ASSOC);
        usort($rows, static fn($a, $b) => [$order[$a['grp']] ?? 50, $a['grp'], $a['label']] <=> [$order[$b['grp']] ?? 50, $b['grp'], $b['label']]);
        $out = [];
        foreach ($rows as $r) $out[(int) $r['id']] = ['group' => (string) $r['grp'], 'label' => (string) $r['label'], 'title' => (string) $r['title'], 'body' => (string) $r['body'],
            'sms' => (string) $r['sms_body'], 'url' => (string) $r['url'], 'cta' => (string) $r['cta'], 'built_in' => (int) $r['built_in']];
        return $out;
    }

    /** Save the broadcast form as a template: a new one ($id 0) or an update. Staff only, from admin/api.php. */
    public static function save(int $id, array $in, string $by): array
    {
        self::ensure();
        $db = Database::pdo();
        $label = trim(mb_substr((string) ($in['label'] ?? ''), 0, 80));
        $grp = trim(mb_substr((string) ($in['group'] ?? ''), 0, 60));
        $title = trim(mb_substr((string) ($in['title'] ?? ''), 0, 140));
        $body = trim(str_replace("\r", '', mb_substr((string) ($in['body'] ?? ''), 0, 4000)));
        $sms = trim(mb_substr((string) ($in['sms_body'] ?? ''), 0, 480));
        $url = trim(mb_substr((string) ($in['url'] ?? ''), 0, 500));
        $cta = trim(mb_substr((string) ($in['cta'] ?? ''), 0, 60));
        if (mb_strlen($label) < 3) return ['ok' => false, 'error' => 'Give the template a name people will recognise.'];
        if ($title === '' || mb_strlen($body) < 20) return ['ok' => false, 'error' => 'A template needs a heading and a message.'];
        if ($url !== '' && $url !== '{portal}' && !preg_match('~^(/|https://)~', $url)) return ['ok' => false, 'error' => 'The link must be {portal}, or start with / or https://.'];
        if (preg_match('/\{(?!(?:' . implode('|', EngageBroadcasts::PLACEHOLDERS) . ')\})[a-z_]+\}/', $title . $body . $sms, $m)) return ['ok' => false, 'error' => 'Unknown placeholder ' . $m[0] . '.'];
        $dup = $db->prepare('SELECT id FROM engage_templates WHERE LOWER(label) = LOWER(?) AND id <> ? AND retired = 0');
        $dup->execute([$label, $id]);
        if ($dup->fetchColumn()) return ['ok' => false, 'error' => 'There is already a template called “' . $label . '”. Choose it and update it, or pick another name.'];
        if ($grp === '') $grp = 'Everyday';
        if ($id > 0) {
            $st = $db->prepare('SELECT id FROM engage_templates WHERE id = ? AND retired = 0'); $st->execute([$id]);
            if (!$st->fetchColumn()) return ['ok' => false, 'error' => 'That template is gone. Save it as a new one.'];
            $db->prepare('UPDATE engage_templates SET grp=?, label=?, title=?, body=?, sms_body=?, url=?, cta=?, updated_by=?, updated_at=? WHERE id=?')
               ->execute([$grp, $label, $title, $body, $sms, $url, $cta, mb_substr($by, 0, 160), Engage::stamp(), $id]);
        } else {
            $key = 'own_' . bin2hex(random_bytes(5));
            $db->prepare('INSERT INTO engage_templates (tkey, grp, label, title, body, sms_body, url, cta, built_in, updated_by, updated_at) VALUES (?,?,?,?,?,?,?,?,0,?,?)')
               ->execute([$key, $grp, $label, $title, $body, $sms, $url, $cta, mb_substr($by, 0, 160), Engage::stamp()]);
            $id = (int) $db->lastInsertId();
        }
        if (class_exists('AdminAudit')) AdminAudit::log('engage', 'template.save', '#' . $id, $label, null, $by);
        return ['ok' => true, 'id' => $id, 'templates' => self::all()];
    }

    /** Take a template out of the picker. Kept in the table, so seeding never brings it back. */
    public static function retire(int $id, string $by): array
    {
        self::ensure();
        $db = Database::pdo();
        $st = $db->prepare('SELECT label FROM engage_templates WHERE id = ? AND retired = 0'); $st->execute([$id]);
        $label = $st->fetchColumn();
        if ($label === false) return ['ok' => false, 'error' => 'That template is already gone.'];
        $db->prepare('UPDATE engage_templates SET retired = 1, updated_by = ?, updated_at = ? WHERE id = ?')->execute([mb_substr($by, 0, 160), Engage::stamp(), $id]);
        if (class_exists('AdminAudit')) AdminAudit::log('engage', 'template.retire', '#' . $id, (string) $label, null, $by);
        return ['ok' => true, 'templates' => self::all()];
    }

    /* ── WhatsApp (Meta) versions ─────────────────────────────────────────
       Meta accepts only numbered parameters, {{1}}, {{2}} … in order, and
       refuses a template that starts or ends on one, puts two side by side,
       or has too many for its length. These turn a template's WhatsApp text
       into that shape, with the sample values Meta's reviewers ask for.
       docs/templates/whatsapp-meta-templates.md is built from them
       (php tools/build-meta-templates.php). */

    /** Realistic samples for the reviewers; anything else uses its own words. */
    public const META_SAMPLES = [
        '{first}' => 'Amaka', '{centre}' => 'the Ikeja centre', '{project}' => 'the Builders project', '{months}' => '8', '{track}' => 'Tech',
        '{year}' => 'In 2026 you finished 9 tasks and were on time to 4 meetings.',
        'the meeting' => 'the monthly members meeting', 'time' => '4 pm', 'place or online' => 'the Ikeja centre', 'place' => 'the Ikeja centre',
        'day' => 'Saturday 10 January', 'event' => 'the Builders Summit', 'what to bring' => 'your laptop and a water bottle',
        'what changed, new time or place' => 'the meeting moves to 5 pm on Zoom', 'the activity' => 'the Saturday community clean-up',
        'one thing it achieved' => 'cleared three streets', 'period' => 'January to March', 'the thing' => 'the Academy',
    ];
    public const META_UTILITY = ['task_waiting', 'change_of_plan', 'meeting_today', 'event_tomorrow', 'dues_reminder', 'profile_update'];

    /** One template as Meta wants it: name, category, body with {{n}}, and one sample per parameter. */
    public static function forMeta(string $key, array $t): array
    {
        $text = str_replace('{portal}', EngagePersonal::portalUrl(), (string) $t['sms']);
        $samples = [];
        $body = (string) preg_replace_callback('/\{(?:first|centre|project|months|track|year)\}|\[([^\]\n]{2,80})\]/', static function (array $m) use (&$samples): string {
            $k = isset($m[1]) && $m[1] !== '' ? mb_strtolower(rtrim($m[1], '.')) : $m[0];
            $samples[] = self::META_SAMPLES[$k] ?? (isset($m[1]) ? rtrim($m[1], '.') : trim($m[0], '{}'));
            return '{{' . count($samples) . '}}';
        }, $text);
        $body = trim((string) preg_replace('/\s+/u', ' ', $body));
        if (preg_match('/^\{\{\d+\}\}/', $body)) $body = 'Hello! ' . $body;
        if (preg_match('/\{\{\d+\}\}[\s[:punct:]]*$/u', $body)) $body .= ' Thank you.';
        return ['name' => 'av_' . $key, 'category' => in_array($key, self::META_UTILITY, true) ? 'UTILITY' : 'MARKETING',
                'language' => 'en', 'body' => $body, 'samples' => $samples];
    }

    /** What Meta would refuse in a body, as plain sentences; [] when it is fit to submit. */
    public static function metaProblems(string $body, array $samples): array
    {
        $out = [];
        $bare = (string) preg_replace('/\{\{\d+\}\}/', '', $body);
        if (preg_match('/[{}\[\]]/', $bare)) $out[] = 'It has a bracket that is not part of a {{number}} parameter.';
        preg_match_all('/\{\{(\d+)\}\}/', $body, $m);
        $nums = array_map('intval', $m[1]);
        if ($nums !== range(1, count($nums)) && $nums) $out[] = 'Parameters must be numbered {{1}}, {{2}} … in order.';
        if (count($samples) !== count($nums) || in_array('', array_map('trim', $samples), true)) $out[] = 'Every parameter needs a sample value.';
        if (preg_match('/^\s*\{\{\d+\}\}/', $body)) $out[] = 'It starts with a parameter.';
        if (preg_match('/\{\{\d+\}\}[\s[:punct:]]*$/u', $body)) $out[] = 'It ends with a parameter.';
        if (preg_match('/\{\{\d+\}\}[\s[:punct:]]*\{\{\d+\}\}/u', $body)) $out[] = 'Two parameters sit side by side with no words between them.';
        $words = str_word_count((string) preg_replace('/https?:\S+/', '', $bare));
        if ($nums && $words < 3 * count($nums) + 2) $out[] = 'Too many parameters for the length of the message.';
        if (mb_strlen($body) > 1024) $out[] = 'Longer than 1,024 characters.';
        return $out;
    }

    /** Every template, in the picker's order, as Meta wants it. */
    public static function metaAll(): array
    {
        $groups = self::DEFAULTS;
        if (class_exists('YearLetter')) $groups[self::YEAR_END] = YearLetter::TEMPLATES;
        $out = [];
        foreach ($groups as $g => $list) foreach ($list as $k => $t) $out[$k] = self::forMeta($k, $t) + ['label' => $t['label'], 'group' => $g];
        return $out;
    }

    /* ── Sending them all to Meta for review ──────────────────────────────── */

    /** Every template Meta should have: the Studio's sending template first, then one per message. */
    public static function metaQueue(): array
    {
        $out = [EngageChannels::WA_TEMPLATE => ['name' => EngageChannels::WA_TEMPLATE, 'label' => 'The Studio sends with this one once Meta approves it (until then, av_member_update)', 'group' => 'Needed to send',
            'category' => 'MARKETING', 'body' => EngageChannels::WA_BODY, 'samples' => EngageChannels::WA_SAMPLES],
            EngageChannels::WA_COI_TEMPLATE => ['name' => EngageChannels::WA_COI_TEMPLATE, 'label' => 'The circle invitation with a “Claim my seat” button (until Meta approves it, the link goes in the text)', 'group' => 'Needed to send',
            'category' => 'MARKETING', 'body' => EngageChannels::WA_COI_BODY, 'samples' => EngageChannels::WA_COI_SAMPLES, 'buttons' => EngageChannels::waCoiButtons()]];
        foreach (self::metaAll() as $t) $out[$t['name']] = $t;
        return $out;
    }

    private static function metaHash(array $t): string { return hash('sha256', $t['category'] . '|' . $t['body'] . (!empty($t['buttons']) ? '|' . json_encode($t['buttons']) : '')); }

    /** The queue with what Meta last said about each. */
    public static function metaList(): array
    {
        self::ensure();
        $rows = [];
        foreach (Database::pdo()->query('SELECT name, body_hash, status, reason, submitted_at, checked_at FROM engage_meta_templates')->fetchAll(PDO::FETCH_ASSOC) as $r) $rows[$r['name']] = $r;
        $out = [];
        foreach (self::metaQueue() as $name => $t) {
            $r = $rows[$name] ?? null;
            $out[] = ['name' => $name, 'label' => $t['label'], 'group' => $t['group'], 'category' => $t['category'],
                      'status' => $r ? $r['status'] : '', 'reason' => $r ? $r['reason'] : '', 'submitted_at' => $r ? $r['submitted_at'] : '',
                      'changed' => $r !== null && $r['body_hash'] !== '' && $r['body_hash'] !== self::metaHash($t)];
        }
        return $out;
    }

    private static function metaRecord(string $name, array $fields): void
    {
        $db = Database::pdo();
        $db->prepare("INSERT INTO engage_meta_templates (name) SELECT ? WHERE NOT EXISTS (SELECT 1 FROM engage_meta_templates WHERE name = ?)")->execute([$name, $name]);
        $set = implode(', ', array_map(static fn ($k) => $k . ' = ?', array_keys($fields)));
        $db->prepare("UPDATE engage_meta_templates SET $set WHERE name = ?")->execute(array_merge(array_values($fields), [$name]));
    }

    /**
     * Send every template Meta does not already have (or has refused, or that has changed since) for review.
     * Ones waiting for Meta or approved, unchanged, are left alone, so pressing it twice sends nothing twice.
     * @return array{ok:bool, error:string, sent:int, skipped:int, failed:int, errors:array<string,string>}
     */
    /**
     * Shared hosts stop a request at about 30 seconds, and Kapso can take seconds a
     * template, so one request sends only what fits in $budget seconds and says how
     * many are left; the Studio asks again, passing the names already tried in $skip.
     */
    public static function submitAllToMeta(string $actor, ?array $queue = null, array $skip = [], float $budget = 12.0): array
    {
        self::ensure();
        @set_time_limit(60);
        $start = microtime(true);
        $queue = $queue ?? self::metaQueue();
        $bad = [];
        foreach ($queue as $name => $t) if (self::metaProblems($t['body'], $t['samples'])) $bad[] = $name;
        if ($bad) return ['ok' => false, 'error' => 'Not sent: Meta would refuse ' . implode(', ', $bad) . '. Fix the wording first.', 'sent' => 0, 'skipped' => 0, 'failed' => 0, 'errors' => [], 'tried' => [], 'left' => 0];
        $prev = [];
        foreach (Database::pdo()->query('SELECT name, body_hash, status FROM engage_meta_templates')->fetchAll(PDO::FETCH_ASSOC) as $r) $prev[$r['name']] = $r;
        $sent = $skipped = $failed = 0; $errors = []; $tried = []; $left = 0; $known = null;
        $skip = array_flip(array_map('strval', $skip));
        foreach ($queue as $name => $t) {
            if (isset($skip[$name])) continue;
            if ($tried && microtime(true) - $start > $budget) { $left++; continue; }   /* the rest in the next request */
            $h = self::metaHash($t); $p = $prev[$name] ?? null;
            if ($p && $p['body_hash'] === $h && in_array($p['status'], ['PENDING', 'APPROVED', 'IN_APPEAL'], true)) { $skipped++; continue; }
            $tried[] = $name;
            $r = EngageChannels::submitTemplate($name, $t['category'], $t['body'], $t['samples'], $t['buttons'] ?? []);
            if ($r['ok']) { $sent++; self::metaRecord($name, ['body_hash' => $h, 'status' => strtoupper($r['status'] ?: 'PENDING'), 'reason' => '', 'submitted_at' => Engage::stamp()]); }
            else {
                /* Meta already holds this name in this language (pressed before, or made in Kapso): take its decision instead of failing (ADR 0168). */
                if (preg_match('/already .{0,40}content for this template|already exists/i', $r['error'])) {
                    $known ??= EngageChannels::templateStatuses();
                    $have = $known['ok'] ? ($known['list'][$name] ?? null) : null;
                    if ($have && $have['status'] !== '') {
                        $skipped++;
                        self::metaRecord($name, ['body_hash' => $h, 'status' => $have['status'], 'reason' => $have['reason'], 'submitted_at' => Engage::stamp()]);
                        continue;
                    }
                }
                $failed++; $errors[$name] = $r['error'];
                self::metaRecord($name, ['body_hash' => $h, 'status' => 'NOT_SENT', 'reason' => mb_substr($r['error'], 0, 480), 'submitted_at' => Engage::stamp()]);
                if (str_contains($r['error'], 'Kapso API key')) { $left = 0; break; }   /* not set up: no point trying the rest */
            }
        }
        AdminAudit::log('engage', 'meta.submit_all', '', $actor . ': ' . $sent . ' sent to Meta for review, ' . $skipped . ' already there, ' . $failed . ' not sent');
        return ['ok' => $failed === 0, 'error' => $failed ? $failed . ' not sent. The reason is next to each.' : '', 'sent' => $sent, 'skipped' => $skipped, 'failed' => $failed, 'errors' => $errors,
                'tried' => $tried, 'left' => $left];
    }

    /** Ask Meta for its decision on each and record it. */
    /**
     * Once a day from the cron: ask Meta (through Kapso) what it decided on our templates, so the
     * new wording is used as soon as Meta approves it, with nobody having to press "Check with Meta".
     * @return array{checked:bool, error?:string, updated?:int, love?:string}
     */
    public static function dailyMetaCheck(): array
    {
        $day = gmdate('Y-m-d', Engage::nowTs());
        if ((string) (Database::metaGet('engage_meta_checked') ?? '') === $day) return ['checked' => false];
        Database::metaSet('engage_meta_checked', $day);
        $r = self::refreshMetaStatus('cron');
        $love = '';
        try {
            $st = Database::pdo()->prepare('SELECT status FROM engage_meta_templates WHERE name = ?');
            $st->execute([EngageChannels::WA_TEMPLATE]);
            $love = (string) ($st->fetchColumn() ?: 'not submitted');
        } catch (Throwable $e) {}
        return ['checked' => true, 'error' => (string) $r['error'], 'updated' => (int) $r['updated'], 'love' => $love];
    }

    public static function refreshMetaStatus(string $actor): array
    {
        self::ensure();
        $r = EngageChannels::templateStatuses();
        if (!$r['ok']) return ['ok' => false, 'error' => $r['error'], 'updated' => 0];
        $n = 0;
        foreach (self::metaQueue() as $name => $t) {
            if (!isset($r['list'][$name])) continue;
            self::metaRecord($name, ['status' => $r['list'][$name]['status'], 'reason' => mb_substr($r['list'][$name]['reason'], 0, 480), 'checked_at' => Engage::stamp()]);
            $n++;
        }
        AdminAudit::log('engage', 'meta.status', '', $actor . ': checked ' . $n . ' templates with Meta');
        return ['ok' => true, 'error' => '', 'updated' => $n];
    }
}
