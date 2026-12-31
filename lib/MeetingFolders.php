<?php
/**
 * lib/MeetingFolders.php — the filing, follow-through and record of meeting
 * diaries (ADR 0139). MeetingDiary posts a meeting and records who came; this
 * class keeps it findable and acted on.
 *
 *   folders     every meeting sits in a folder by its type (KINDS) and then the
 *               year it was held: "Management › 2027". Nothing to create or
 *               tidy: the folder follows from the meeting. A poster (admin or
 *               secretariat) sees every folder; any other member sees the
 *               meetings they were recorded at.
 *   actions     each action item whose owner the notes name is matched to a
 *               member (email, then an exact, unique name) and becomes a task
 *               given by the poster. It waits for the owner to accept it, as
 *               any task given by a person does. Unmatched owners are reported.
 *   addenda     a correction or a follow-up, added later to a meeting without
 *               rewriting it. Each one is kept with who added it and when.
 *   extras      the agenda, the next meeting's date and links (recording,
 *               slides, documents), kept with the meeting.
 *   minutes     one meeting as printable minutes, on the letterhead, as HTML
 *               or as a PDF (Dompdf).
 *
 * Reading is open to whoever canRead(); writing is MeetingDiary::canPost()
 * only, and every write is audited.
 */
declare(strict_types=1);

final class MeetingFolders
{
    /** Folder types, in the order they are listed. 'management' is the default and the only one the roster is expected at. */
    public const KINDS = [
        'management' => 'Management',
        'board' => 'Board',
        'coi' => 'Circle of Influence',
        'projects' => 'Projects',
        'partners' => 'Partners',
        'other' => 'Other',
    ];
    public const ADDENDA = ['correction' => 'Correction', 'follow_up' => 'Follow-up'];
    public const MAX_LINKS = 10;
    public const MAX_AGENDA = 30;

    private static bool $ready = false;

    public static function ensure(): void
    {
        if (self::$ready) return;
        self::$ready = true;
        MeetingDiary::ensure();
        $pdo = Database::pdo();
        foreach ([
            'kind' => "VARCHAR(16) NOT NULL DEFAULT 'management'",
            'agenda' => "TEXT NOT NULL DEFAULT ''",
            'next_on' => "VARCHAR(10) NOT NULL DEFAULT ''",
            'links' => "TEXT NOT NULL DEFAULT ''",
        ] as $col => $ddl) {
            if (!Database::columnExists('meeting_diaries', $col)) {
                /* MySQL refuses a DEFAULT on TEXT: there the default is supplied by every insert. */
                $def = Database::driver() === 'mysql' && str_starts_with($ddl, 'TEXT') ? 'TEXT NULL' : $ddl;
                $pdo->exec('ALTER TABLE meeting_diaries ADD COLUMN ' . $col . ' ' . $def);
            }
        }
        Database::execSchema($pdo, "
        CREATE TABLE IF NOT EXISTS meetdiary_actions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            diary_id INTEGER NOT NULL DEFAULT 0,
            position INTEGER NOT NULL DEFAULT 0,
            task VARCHAR(500) NOT NULL DEFAULT '',
            owner_name VARCHAR(160) NOT NULL DEFAULT '',
            owner_id INTEGER NOT NULL DEFAULT 0,
            due VARCHAR(10) NOT NULL DEFAULT '',
            task_id INTEGER NOT NULL DEFAULT 0,
            note VARCHAR(240) NOT NULL DEFAULT '',
            created_at VARCHAR(32) NOT NULL DEFAULT ''
        );
        CREATE INDEX IF NOT EXISTS idx_mdact_diary ON meetdiary_actions(diary_id);
        CREATE INDEX IF NOT EXISTS idx_mdact_owner ON meetdiary_actions(owner_id);
        CREATE TABLE IF NOT EXISTS meetdiary_addenda (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            diary_id INTEGER NOT NULL DEFAULT 0,
            kind VARCHAR(12) NOT NULL DEFAULT 'follow_up',
            body TEXT NOT NULL,
            author_id INTEGER NOT NULL DEFAULT 0,
            created_at VARCHAR(32) NOT NULL DEFAULT ''
        );
        CREATE INDEX IF NOT EXISTS idx_mdadd_diary ON meetdiary_addenda(diary_id);
        ");
    }

    /**
     * The join to a meeting action's task, aliased t. On a site where no task has
     * been made yet collab_tasks does not exist, and every action reads as open.
     */
    private static function taskJoin(string $on): string
    {
        return Database::tableExists('collab_tasks') ? 'LEFT JOIN collab_tasks t ON t.id = ' . $on
            : "LEFT JOIN (SELECT 0 AS id, 0 AS done, '' AS accept_state) t ON 1 = 0";
    }

    /* ── Checking what a poster sends ─────────────────────────────────────── */

    /** The type of meeting, or null if it is not one of KINDS. Empty is management. */
    public static function kindOf(string $k): ?string
    {
        $k = strtolower(trim($k));
        if ($k === '') return 'management';
        $alias = ['circle' => 'coi', 'circle of influence' => 'coi', 'project' => 'projects', 'partner' => 'partners', 'trustees' => 'board'];
        $k = $alias[$k] ?? $k;
        return isset(self::KINDS[$k]) ? $k : null;
    }

    /**
     * The extras from a poster's input, checked. Returns [extras, error].
     * extras: kind, agenda[] (strings), next_on (Y-m-d or ''), links[] ({label, url}).
     */
    public static function extras(array $in): array
    {
        $kind = self::kindOf((string) ($in['kind'] ?? ''));
        if ($kind === null) return [null, 'The meeting type must be one of: ' . implode(', ', array_keys(self::KINDS)) . '.'];
        $agenda = [];
        foreach ((array) ($in['agenda'] ?? []) as $x) {
            $x = trim(mb_substr(trim((string) (is_array($x) ? ($x['item'] ?? $x['title'] ?? '') : $x)), 0, 300));
            if ($x !== '') $agenda[] = $x;
        }
        if (count($agenda) > self::MAX_AGENDA) return [null, 'At most ' . self::MAX_AGENDA . ' agenda items.'];
        $next = trim((string) ($in['next_meeting'] ?? $in['next_on'] ?? ''));
        if ($next !== '' && (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $next, $d) || !checkdate((int) $d[2], (int) $d[3], (int) $d[1])))
            return [null, 'The next meeting\'s date must be a real date written YYYY-MM-DD.'];
        $links = [];
        foreach ((array) ($in['links'] ?? []) as $l) {
            $l = is_array($l) ? $l : ['url' => (string) $l];
            $url = trim((string) ($l['url'] ?? ''));
            if ($url === '') continue;
            /* Only web links: a javascript: or data: link in minutes is a trap for whoever clicks it. */
            if (!preg_match('~^https?://[^\s<>"]+$~i', $url) || mb_strlen($url) > 500) return [null, 'Each link must be a web address starting with https:// or http://.'];
            $label = trim(mb_substr(trim((string) ($l['label'] ?? '')), 0, 120));
            $links[] = ['label' => $label !== '' ? $label : (string) parse_url($url, PHP_URL_HOST), 'url' => $url];
        }
        if (count($links) > self::MAX_LINKS) return [null, 'At most ' . self::MAX_LINKS . ' links.'];
        return [['kind' => $kind, 'agenda' => $agenda, 'next_on' => $next, 'links' => $links], ''];
    }

    /** Store the extras on a meeting just posted. */
    public static function saveExtras(int $diaryId, array $x): void
    {
        self::ensure();
        Database::pdo()->prepare('UPDATE meeting_diaries SET kind = ?, agenda = ?, next_on = ?, links = ? WHERE id = ?')
            ->execute([$x['kind'], json_encode($x['agenda'], JSON_UNESCAPED_UNICODE), $x['next_on'], json_encode($x['links'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $diaryId]);
    }

    /* ── Actions become tasks ─────────────────────────────────────────────── */

    /**
     * Each action with an owner the notes name becomes a task for that member,
     * given by the poster. Returns [{task, owner, member_id, task_id, note}].
     */
    public static function actionsToTasks(array $u, int $diaryId, array $actions): array
    {
        self::ensure();
        $pdo = Database::pdo();
        $poster = (int) $u['id'];
        $out = [];
        foreach (array_values($actions) as $i => $a) {
            $owner = trim((string) ($a['owner'] ?? ''));
            $ownerId = 0; $taskId = 0; $note = '';
            if ($owner === '') {
                $note = 'No owner in the notes: not made a task.';
            } else {
                $email = str_contains($owner, '@') ? strtolower($owner) : '';
                [$m, , $why] = MeetingDiary::match($email, $email === '' ? $owner : '');
                if (!$m) {
                    $note = $why . ' Not made a task.';
                } else {
                    $ownerId = (int) $m['id'];
                    /* The poster's right to hand out this work is canPost (checked by the caller); Collab still refuses an inactive account. */
                    $taskId = class_exists('Collab') ? Collab::addTask($poster, (string) $a['task'], $ownerId, (string) ($a['due'] ?? ''), 'normal', 0, '', 'person', null) : 0;
                    if ($taskId <= 0) $note = (class_exists('Collab') ? Collab::$lastError : '') ?: 'The task was not made.';
                }
            }
            $pdo->prepare('INSERT INTO meetdiary_actions (diary_id, position, task, owner_name, owner_id, due, task_id, note, created_at) VALUES (?,?,?,?,?,?,?,?,?)')
                ->execute([$diaryId, $i, mb_substr((string) $a['task'], 0, 500), mb_substr($owner, 0, 160), $ownerId, (string) ($a['due'] ?? ''), $taskId, mb_substr($note, 0, 240), gmdate('Y-m-d H:i:s')]);
            $out[] = ['task' => (string) $a['task'], 'owner' => $owner, 'member_id' => $ownerId, 'task_id' => $taskId] + ($note !== '' ? ['note' => $note] : []);
        }
        return $out;
    }

    /** A meeting's action items, each with whether its task is done. */
    public static function actions(int $diaryId): array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT a.*, t.done AS task_done, t.accept_state AS task_accept, u.name AS member_name FROM meetdiary_actions a
            ' . self::taskJoin('a.task_id') . ' LEFT JOIN lms_users u ON u.id = a.owner_id WHERE a.diary_id = ? ORDER BY a.position, a.id');
        try { $st->execute([$diaryId]); } catch (Throwable) { return []; }
        return array_map(static fn($r) => self::actionRow($r), $st->fetchAll(PDO::FETCH_ASSOC));
    }

    private static function actionRow(array $r): array
    {
        $status = (int) $r['task_id'] <= 0 ? 'not a task' : ((int) ($r['task_done'] ?? 0) === 1 ? 'done' : (($r['task_accept'] ?? '') === 'declined' ? 'declined' : 'open'));
        return ['id' => (int) $r['id'], 'diary_id' => (int) $r['diary_id'], 'task' => (string) $r['task'], 'owner' => (string) ($r['member_name'] ?? '') !== '' ? (string) $r['member_name'] : (string) $r['owner_name'],
                'member_id' => (int) $r['owner_id'], 'due' => (string) $r['due'], 'task_id' => (int) $r['task_id'], 'status' => $status] + ((string) $r['note'] !== '' ? ['note' => (string) $r['note']] : []);
    }

    /**
     * Action items not yet done, oldest due first, from meetings $u may read.
     * $ownerQuery narrows to owners whose name contains it.
     */
    public static function openActions(array $u, string $ownerQuery = '', string $kind = '', int $limit = 100): array
    {
        self::ensure();
        [$where, $args] = self::visibleWhere($u, 'd');
        $sql = 'SELECT a.*, t.done AS task_done, t.accept_state AS task_accept, u.name AS member_name, d.title AS meeting, d.held_on, d.kind
                FROM meetdiary_actions a JOIN meeting_diaries d ON d.id = a.diary_id ' . self::taskJoin('a.task_id') . ' LEFT JOIN lms_users u ON u.id = a.owner_id
                WHERE ' . $where . ' AND (a.task_id = 0 OR COALESCE(t.done, 0) = 0)';
        if (($k = self::kindOf($kind)) !== null && $kind !== '') { $sql .= ' AND d.kind = ?'; $args[] = $k; }
        if (($q = trim($ownerQuery)) !== '') {
            $like = '%' . str_replace(['%', '_', '\\'], '', mb_strtolower($q)) . '%';
            $sql .= ' AND (LOWER(a.owner_name) LIKE ? OR LOWER(COALESCE(u.name, \'\')) LIKE ?)';
            $args[] = $like; $args[] = $like;
        }
        $sql .= " ORDER BY CASE WHEN a.due = '' THEN 1 ELSE 0 END, a.due, d.held_on, a.position LIMIT " . max(1, min(300, $limit));
        $st = Database::pdo()->prepare($sql);
        $st->execute($args);
        return array_map(static fn($r) => self::actionRow($r) + ['meeting' => (string) $r['meeting'], 'held_on' => (string) $r['held_on'], 'folder' => self::folderName((string) $r['kind'], (string) $r['held_on'])], $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /* ── Corrections and follow-ups ───────────────────────────────────────── */

    public static function addendum(array $u, int $diaryId, string $kind, string $text): array
    {
        if (!MeetingDiary::canWrite($u)) return ['ok' => false, 'error' => 'Only verified members of Afrovanguard can add to a meeting.', 'status' => 403];
        self::ensure();
        $d = MeetingDiary::get($diaryId);
        if (!$d) return ['ok' => false, 'error' => 'No meeting diary has that id.', 'status' => 404];
        if (!MeetingDiary::canWorkOn($u, $d)) return ['ok' => false, 'error' => 'You can add only to meetings you posted. Ask the secretariat for others.', 'status' => 403];
        $kind = strtolower(trim($kind)) === 'correction' ? 'correction' : (in_array(strtolower(trim($kind)), ['follow_up', 'follow-up', 'followup', ''], true) ? 'follow_up' : '');
        if ($kind === '') return ['ok' => false, 'error' => 'Say whether it is a correction or a follow-up.', 'status' => 422];
        $text = trim($text);
        if ($text === '') return ['ok' => false, 'error' => 'Write what to add.', 'status' => 422];
        if (mb_strlen($text) > 5000) return ['ok' => false, 'error' => 'Keep it under 5,000 characters.', 'status' => 422];
        $pdo = Database::pdo();
        $pdo->prepare('INSERT INTO meetdiary_addenda (diary_id, kind, body, author_id, created_at) VALUES (?,?,?,?,?)')
            ->execute([$diaryId, $kind, $text, (int) $u['id'], gmdate('Y-m-d H:i:s')]);
        $id = (int) $pdo->lastInsertId();
        self::addendaTab($d);
        AdminAudit::log('meetings', 'diary_addendum', 'meeting_diary:' . $diaryId, self::ADDENDA[$kind] . ': ' . mb_substr($text, 0, 200), null, (string) ($u['email'] ?? ''));
        return ['ok' => true, 'diary_id' => $diaryId, 'id' => $id, 'kind' => $kind];
    }

    public static function addenda(int $diaryId): array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT a.*, u.name AS author FROM meetdiary_addenda a LEFT JOIN lms_users u ON u.id = a.author_id WHERE a.diary_id = ? ORDER BY a.id');
        $st->execute([$diaryId]);
        return array_map(static fn($r) => ['id' => (int) $r['id'], 'kind' => (string) $r['kind'], 'label' => self::ADDENDA[(string) $r['kind']] ?? 'Note',
            'text' => (string) $r['body'], 'by' => (string) ($r['author'] ?? ''), 'at' => (string) $r['created_at']], $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /** The entry's "Corrections and follow-ups" tab, rewritten from the record. */
    private static function addendaTab(array $d): void
    {
        $e = static fn(string $s) => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $html = '';
        foreach (self::addenda((int) $d['id']) as $a)
            $html .= '<p><strong>' . $e($a['label']) . '</strong>, ' . $e(substr($a['at'], 0, 10)) . ($a['by'] !== '' ? ' (' . $e($a['by']) . ')' : '') . ': ' . nl2br($e($a['text'])) . '</p>';
        $tabs = new DiaryTabs();
        foreach ($tabs->all((int) $d['entry_id']) as $t) {
            if (($t['title'] ?? '') === 'Corrections and follow-ups' && empty($t['is_first'])) { $tabs->save((int) $d['poster_id'], (int) $d['entry_id'], (int) $t['id'], null, $html); return; }
        }
        $tabs->add((int) $d['poster_id'], (int) $d['entry_id'], 'Corrections and follow-ups', $html);
    }

    /* ── Who may read ─────────────────────────────────────────────────────── */

    /** The secretariat reads every meeting; anyone else, the ones they posted or were recorded at. */
    public static function canRead(?array $u, int $diaryId): bool
    {
        if (!$u || (int) ($u['id'] ?? 0) <= 0) return false;
        if (MeetingDiary::canPost($u)) return MeetingDiary::get($diaryId) !== null;
        self::ensure();
        $st = Database::pdo()->prepare('SELECT 1 FROM meeting_diaries d WHERE d.id = ? AND (d.poster_id = ? OR EXISTS (SELECT 1 FROM meeting_diary_attendance a WHERE a.diary_id = d.id AND a.member_id = ?)) LIMIT 1');
        $st->execute([$diaryId, (int) $u['id'], (int) $u['id']]);
        return (bool) $st->fetchColumn();
    }

    /**
     * SQL limiting meeting_diaries (aliased $t) to what $u may read. $u null is
     * the Studio, whose caller has already checked the staff capability.
     */
    private static function visibleWhere(?array $u, string $t): array
    {
        if ($u === null || MeetingDiary::canPost($u)) return ['1 = 1', []];
        return ["($t.poster_id = ? OR EXISTS (SELECT 1 FROM meeting_diary_attendance x WHERE x.diary_id = $t.id AND x.member_id = ?))", [(int) ($u['id'] ?? 0), (int) ($u['id'] ?? 0)]];
    }

    /* ── Folders and finding ──────────────────────────────────────────────── */

    public static function folderName(string $kind, string $heldOn): string
    {
        return (self::KINDS[$kind] ?? 'Other') . ' › ' . substr($heldOn, 0, 4);
    }

    /**
     * The folder tree $u may see: [{kind, label, count, years:[{year, count}]}],
     * in KINDS order, newest year first. Empty types are left out.
     */
    public static function folders(?array $u): array
    {
        self::ensure();
        [$where, $args] = self::visibleWhere($u, 'd');
        $st = Database::pdo()->prepare('SELECT d.kind, SUBSTR(d.held_on, 1, 4) AS y, COUNT(*) AS n FROM meeting_diaries d WHERE ' . $where . ' GROUP BY d.kind, SUBSTR(d.held_on, 1, 4)');
        $st->execute($args);
        $by = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $k = isset(self::KINDS[(string) $r['kind']]) ? (string) $r['kind'] : 'other';
            $by[$k][(string) $r['y']] = ($by[$k][(string) $r['y']] ?? 0) + (int) $r['n'];
        }
        $out = [];
        foreach (self::KINDS as $k => $label) {
            if (empty($by[$k])) continue;
            krsort($by[$k]);
            $out[] = ['kind' => $k, 'label' => $label, 'count' => array_sum($by[$k]),
                      'years' => array_map(static fn($y, $n) => ['year' => (string) $y, 'count' => $n], array_keys($by[$k]), array_values($by[$k]))];
        }
        return $out;
    }

    /**
     * Meetings $u may read, newest first. $f: kind, year, q (title, summary,
     * decisions, actions, agenda and addenda), limit.
     */
    public static function find(?array $u, array $f = []): array
    {
        self::ensure();
        [$where, $args] = self::visibleWhere($u, 'd');
        $sql = 'SELECT d.*, p.name AS poster_name,
                (SELECT COUNT(*) FROM meeting_diary_attendance a WHERE a.diary_id = d.id AND a.counted = 1) AS counted,
                (SELECT COUNT(*) FROM meeting_diary_attendance a WHERE a.diary_id = d.id AND a.member_id = 0) AS unmatched,
                (SELECT COUNT(*) FROM meetdiary_actions m ' . self::taskJoin('m.task_id') . ' WHERE m.diary_id = d.id AND (m.task_id = 0 OR COALESCE(t.done, 0) = 0)) AS open_actions
                FROM meeting_diaries d LEFT JOIN lms_users p ON p.id = d.poster_id WHERE ' . $where;
        $kind = (string) ($f['kind'] ?? '');
        if ($kind !== '') {
            if (($k = self::kindOf($kind)) === null) return [];
            $sql .= ' AND d.kind = ?'; $args[] = $k;
        }
        if (preg_match('/^\d{4}$/', (string) ($f['year'] ?? ''))) { $sql .= ' AND d.held_on LIKE ?'; $args[] = $f['year'] . '-%'; }
        if (($q = trim((string) ($f['q'] ?? ''))) !== '') {
            $like = '%' . str_replace(['%', '_', '\\'], '', mb_strtolower($q)) . '%';
            $sql .= ' AND (LOWER(d.title) LIKE ? OR LOWER(d.summary) LIKE ? OR LOWER(d.decisions) LIKE ? OR LOWER(d.actions) LIKE ? OR LOWER(COALESCE(d.agenda, \'\')) LIKE ?
                       OR EXISTS (SELECT 1 FROM meetdiary_addenda ad WHERE ad.diary_id = d.id AND LOWER(ad.body) LIKE ?))';
            array_push($args, $like, $like, $like, $like, $like, $like);
        }
        $sql .= ' ORDER BY d.held_on DESC, d.id DESC LIMIT ' . max(1, min(200, (int) ($f['limit'] ?? 50)));
        $st = Database::pdo()->prepare($sql);
        $st->execute($args);
        return array_map(static fn($r) => [
            'id' => (int) $r['id'], 'title' => (string) $r['title'], 'held_on' => (string) $r['held_on'], 'starts_at' => (string) $r['starts_at'],
            'kind' => (string) $r['kind'], 'folder' => self::folderName((string) $r['kind'], (string) $r['held_on']),
            'poster' => (string) ($r['poster_name'] ?? ''), 'via' => (string) $r['via'], 'client' => (string) $r['client'],
            'decisions' => count((array) json_decode((string) $r['decisions'], true)), 'actions' => count((array) json_decode((string) $r['actions'], true)),
            'open_actions' => (int) $r['open_actions'], 'counted' => (int) $r['counted'], 'unmatched' => (int) $r['unmatched'],
            'next_on' => (string) ($r['next_on'] ?? ''), 'source' => (string) $r['source'],
        ], $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /** One meeting in full, for $u (null: the Studio), or null if they may not read it. */
    public static function one(?array $u, int $diaryId): ?array
    {
        if ($u !== null && !self::canRead($u, $diaryId)) return null;
        self::ensure();
        $d = MeetingDiary::get($diaryId);
        if (!$d) return null;
        $st = Database::pdo()->prepare('SELECT name, member_id, on_time, counted FROM meeting_diary_attendance WHERE diary_id = ? ORDER BY name');
        $st->execute([$diaryId]);
        $present = []; $late = []; $unmatched = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if ((int) $r['member_id'] === 0) $unmatched[] = (string) $r['name'];
            elseif ((int) $r['on_time']) $present[] = (string) $r['name'];
            else $late[] = (string) $r['name'];
        }
        $p = Database::pdo()->prepare('SELECT name FROM lms_users WHERE id = ?');
        $p->execute([(int) $d['poster_id']]);
        return [
            'id' => $diaryId, 'entry_id' => (int) $d['entry_id'], 'title' => (string) $d['title'], 'held_on' => (string) $d['held_on'], 'starts_at' => (string) $d['starts_at'],
            'kind' => (string) ($d['kind'] ?? 'management'), 'folder' => self::folderName((string) ($d['kind'] ?? 'management'), (string) $d['held_on']),
            'agenda' => (array) (json_decode((string) ($d['agenda'] ?? ''), true) ?: []), 'summary' => (string) $d['summary'],
            'decisions' => (array) (json_decode((string) $d['decisions'], true) ?: []), 'actions' => self::actions($diaryId),
            'attendance' => ['present' => $present, 'late' => $late, 'not_matched' => $unmatched],
            'addenda' => self::addenda($diaryId), 'next_on' => (string) ($d['next_on'] ?? ''),
            'links' => (array) (json_decode((string) ($d['links'] ?? ''), true) ?: []),
            'source' => (string) $d['source'], 'posted_by' => (string) ($p->fetchColumn() ?: ''), 'via' => (string) $d['via'], 'posted_at' => (string) $d['created_at'],
            'diary_url' => '/diary/me/?entry=' . (int) $d['entry_id'], 'minutes_url' => '/portal/minutes.php?id=' . $diaryId,
        ];
    }

    /* ── Minutes ──────────────────────────────────────────────────────────── */

    /** One meeting as minutes on the letterhead: a whole HTML document, for print and for Dompdf. */
    public static function minutesHtml(array $m): string
    {
        $e = static fn(string $s) => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $date = static fn(string $ymd) => $ymd !== '' && ($t = strtotime($ymd)) ? date('j F Y', $t) : $ymd;
        $list = static fn(array $items) => $items ? '<ul>' . implode('', array_map(static fn($s) => '<li>' . $e((string) $s) . '</li>', $items)) . '</ul>' : '<p class="none">None recorded.</p>';
        $seal = '';
        $sealFile = AV_ROOT . '/assets/site/av-seal-96.png';
        if (is_file($sealFile)) $seal = '<img class="seal" alt="" src="data:image/png;base64,' . base64_encode((string) file_get_contents($sealFile)) . '">';

        $att = $m['attendance'];
        $actions = $m['actions'] ? '<table class="acts"><thead><tr><th>Action</th><th>Owner</th><th>Due</th><th>Status</th></tr></thead><tbody>' . implode('', array_map(static fn($a) =>
            '<tr><td>' . $e($a['task']) . '</td><td>' . $e($a['owner'] !== '' ? $a['owner'] : '—') . '</td><td>' . $e($a['due'] !== '' ? $date($a['due']) : '—') . '</td><td>' . $e(ucfirst($a['status'])) . '</td></tr>', $m['actions'])) . '</tbody></table>'
            : '<p class="none">None recorded.</p>';
        $addenda = '';
        foreach ($m['addenda'] as $a) $addenda .= '<p><b>' . $e($a['label']) . '</b>, ' . $e($date(substr($a['at'], 0, 10))) . ($a['by'] !== '' ? ', ' . $e($a['by']) : '') . ': ' . nl2br($e($a['text'])) . '</p>';
        $links = $m['links'] ? '<ul>' . implode('', array_map(static fn($l) => '<li>' . $e((string) $l['label']) . ': <a href="' . $e((string) $l['url']) . '">' . $e((string) $l['url']) . '</a></li>', $m['links'])) . '</ul>' : '';
        $summary = implode('', array_map(static fn($p) => '<p>' . nl2br($e(trim($p))) . '</p>', array_filter(preg_split('/\n\s*\n/', $m['summary']) ?: [], static fn($p) => trim($p) !== '')));

        return '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>' . $e('Minutes: ' . $m['title']) . '</title><style>
            @page { margin: 22mm 20mm 20mm; }
            body { font-family: "DejaVu Sans", "Source Sans 3", Arial, sans-serif; font-size: 10.5pt; line-height: 1.5; color: #111827; }
            .head { border-bottom: 2px solid #F3B416; padding-bottom: 8px; margin-bottom: 14px; }
            .seal { width: 44px; height: 44px; float: left; margin-right: 12px; }
            .org { font-size: 15pt; font-weight: bold; letter-spacing: .02em; }
            .tag { font-size: 8.5pt; color: #6B7280; text-transform: uppercase; letter-spacing: .12em; }
            h1 { font-size: 17pt; margin: 18px 0 2px; clear: both; }
            .meta { color: #4B5563; margin: 0 0 12px; }
            h2 { font-size: 11.5pt; margin: 16px 0 4px; border-bottom: 1px solid #E5E7EB; padding-bottom: 2px; }
            ul { margin: 4px 0 4px 18px; padding: 0; } li { margin: 2px 0; }
            p { margin: 4px 0; } .none { color: #6B7280; }
            table.acts { width: 100%; border-collapse: collapse; margin-top: 4px; }
            .acts th, .acts td { text-align: left; padding: 4px 6px; border-bottom: 1px solid #E5E7EB; vertical-align: top; }
            .acts th { font-size: 8.5pt; text-transform: uppercase; letter-spacing: .08em; color: #4B5563; }
            .foot { margin-top: 22px; border-top: 1px solid #E5E7EB; padding-top: 6px; font-size: 8.5pt; color: #6B7280; }
            a { color: #111827; }
            @media screen { body { max-width: 760px; margin: 32px auto; padding: 0 20px; } }
            </style></head><body>'
            . '<div class="head">' . $seal . '<div class="org">Afrovanguard</div><div class="tag">Minutes of meeting · ' . $e($m['folder']) . '</div></div>'
            . '<h1>' . $e($m['title']) . '</h1>'
            . '<p class="meta">' . $e($date($m['held_on'])) . ($m['starts_at'] !== '' ? ', ' . $e($m['starts_at']) . ' (Lagos)' : '') . ' · ' . $e(self::KINDS[$m['kind']] ?? 'Other') . ' meeting</p>'
            . '<h2>Present</h2>' . $list($att['present'])
            . ($att['late'] ? '<h2>Joined late</h2>' . $list($att['late']) : '')
            . ($att['not_matched'] ? '<h2>Also present (no member account matched)</h2>' . $list($att['not_matched']) : '')
            . ($m['agenda'] ? '<h2>Agenda</h2><ol>' . implode('', array_map(static fn($s) => '<li>' . $e((string) $s) . '</li>', $m['agenda'])) . '</ol>' : '')
            . '<h2>Summary</h2>' . ($summary !== '' ? $summary : '<p class="none">None recorded.</p>')
            . '<h2>Decisions</h2>' . $list($m['decisions'])
            . '<h2>Action items</h2>' . $actions
            . ($addenda !== '' ? '<h2>Corrections and follow-ups</h2>' . $addenda : '')
            . ($m['next_on'] !== '' ? '<h2>Next meeting</h2><p>' . $e($date($m['next_on'])) . '</p>' : '')
            . ($links !== '' ? '<h2>Links</h2>' . $links : '')
            . '<div class="foot">Recorded by ' . $e($m['posted_by'] !== '' ? $m['posted_by'] : 'the secretariat') . ($m['source'] !== '' ? ' from ' . $e($m['source']) : '')
            . ' on ' . $e($date(substr($m['posted_at'], 0, 10))) . '. Meeting record ' . (int) $m['id'] . '.</div>'
            . '</body></html>';
    }

    /** The minutes as a PDF, or null if Dompdf is not installed. */
    public static function pdf(array $m): ?string
    {
        if (!class_exists(\Dompdf\Dompdf::class)) return null;
        @mkdir(sys_get_temp_dir() . '/av-dompdf-fonts', 0700, true);
        $pdf = new \Dompdf\Dompdf(new \Dompdf\Options([
            'isRemoteEnabled' => false, 'isHtml5ParserEnabled' => true, 'defaultFont' => 'DejaVu Sans',
            'fontDir' => sys_get_temp_dir() . '/av-dompdf-fonts', 'fontCache' => sys_get_temp_dir() . '/av-dompdf-fonts',
            'chroot' => AV_ROOT, 'tempDir' => sys_get_temp_dir(),
        ]));
        $pdf->loadHtml(self::minutesHtml($m), 'UTF-8');
        $pdf->setPaper('A4', 'portrait');
        $pdf->render();
        return (string) $pdf->output();
    }

    public static function filename(array $m): string
    {
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($m['title'])), '-');
        return 'minutes-' . $m['held_on'] . '-' . substr($slug !== '' ? $slug : 'meeting', 0, 60) . '.pdf';
    }
}
