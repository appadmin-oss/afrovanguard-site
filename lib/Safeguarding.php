<?php
/**
 * lib/Safeguarding.php — where a concern about somebody's safety goes, and who
 * may read it (docs/enforcement.md, phase 4; Constitution Art. XVII §4–5).
 *
 * Before this, "Report a concern — it goes straight to the safeguarding lead"
 * wrote a row nothing read, nobody was told, and no safeguarding lead existed
 * in code. Only mentors had a form.
 *
 * NAMED PEOPLE
 *   A superadmin names a safeguarding lead, a deputy and a director (the
 *   person who takes allegations against post-holders). Each change is audited.
 *
 * ANYBODY CAN REPORT
 *   A mentor from their portal, a member from theirs, anybody from
 *   /safeguarding/ — signed in or not, and anonymously if they choose. The
 *   reporter gets a case number.
 *
 * WHO READS IT, decided when it is made and kept with it (`readers`):
 *   • the lead and the deputy;
 *   • never anybody the concern names;
 *   • a concern naming somebody who holds a post (staff, the compliance
 *     committee, the lead or deputy themselves) goes to the director alone —
 *     an allegation against the lead does not sit with their deputy — who decides
 *     whether an outside investigator takes it (Art. XVII §5(1));
 *   • with nobody to send it to, the superadmins not named in it.
 *   Readers are told at once. Every opening is recorded.
 *
 * NOTHING SITS UNREAD
 *   Not opened within 24 hours, it goes to the director and the superadmins
 *   who are not named in it (sweep(), from tasks/cron.php).
 *
 * REPORTERS ARE PROTECTED
 *   For 90 days after a signed report, a sanction proposed against the
 *   reporter is flagged to the safeguarding lead to check it is not
 *   retaliation (Sanctions::propose asks protectedUntil()). The committee is
 *   told only that the lead has been asked to look, never why.
 *
 * MESSAGES
 *   The mentor portal tells mentors and mentees that the lead can read their
 *   messages. Now the lead and deputy can, on the desk, with a reason, and each
 *   read is on the audit trail.
 *
 * The audit trail records who opened what and when, never what a concern says.
 */
declare(strict_types=1);

final class Safeguarding
{
    public const ROLES = ['lead' => 'Safeguarding lead', 'deputy' => 'Deputy safeguarding lead', 'director' => 'Director (allegations against post-holders)'];
    public const CATEGORIES = [
        'harm'    => 'Someone is hurting them, or might',
        'self'    => 'They might hurt themselves',
        'home'    => 'Something at home',
        'money'   => 'Money, work or exploitation',
        'online'  => 'Something online',
        'conduct' => 'Conduct of an adult in the programme',
        'other'   => 'Something else that worries me',
    ];
    public const STATUSES = ['open' => 'Not yet opened', 'seen' => 'Being looked at', 'referred' => 'Referred on', 'closed' => 'Closed'];
    public const UNREAD_HOURS = 24;
    public const PROTECT_DAYS = 90;
    public const FACTS_MIN = 10;

    /** Tests set the clock; null means now. */
    public static ?int $nowForTests = null;
    private static bool $ready = false;

    public static function ensure(): void
    {
        if (self::$ready) return;
        self::$ready = true;
        $db = Database::pdo();
        Database::execSchema($db, "CREATE TABLE IF NOT EXISTS safeguarding_concerns (
            id            INTEGER PRIMARY KEY AUTOINCREMENT,
            case_no       VARCHAR(24) NOT NULL,
            source        VARCHAR(12) NOT NULL DEFAULT 'public',
            reporter_id   INTEGER NOT NULL DEFAULT 0,
            anonymous     INTEGER NOT NULL DEFAULT 0,
            contact       VARCHAR(200) NOT NULL DEFAULT '',
            mentorship_id INTEGER NOT NULL DEFAULT 0,
            category      VARCHAR(16) NOT NULL DEFAULT 'other',
            facts         TEXT NOT NULL,
            named_text    VARCHAR(400) NOT NULL DEFAULT '',
            named_ids     VARCHAR(200) NOT NULL DEFAULT '',
            route         VARCHAR(12) NOT NULL DEFAULT 'lead',
            readers       VARCHAR(200) NOT NULL DEFAULT '',
            status        VARCHAR(12) NOT NULL DEFAULT 'open',
            opened_by     INTEGER NOT NULL DEFAULT 0,
            opened_at     VARCHAR(32) NOT NULL DEFAULT '',
            escalated_at  VARCHAR(32) NOT NULL DEFAULT '',
            log           TEXT,
            created_at    VARCHAR(32) NOT NULL DEFAULT ''
        )");
        Database::ensureIndex($db, 'idx_sg_case', 'safeguarding_concerns', 'case_no', true);
        Database::ensureIndex($db, 'idx_sg_status', 'safeguarding_concerns', 'status, created_at');
        Database::ensureIndex($db, 'idx_sg_reporter', 'safeguarding_concerns', 'reporter_id, created_at');
        /* Its own record of who did what, kept out of the admin audit log, which
           every admin reads and which keeps the IP address of each request. */
        Database::execSchema($db, "CREATE TABLE IF NOT EXISTS safeguarding_audit (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            action     VARCHAR(24) NOT NULL,
            target     VARCHAR(40) NOT NULL DEFAULT '',
            detail     VARCHAR(600) NOT NULL DEFAULT '',
            actor_id   INTEGER NOT NULL DEFAULT 0,
            created_at VARCHAR(32) NOT NULL DEFAULT ''
        )");
        Database::ensureIndex($db, 'idx_sg_audit_target', 'safeguarding_audit', 'target, id');
    }

    private static function t(): int { return self::$nowForTests ?? time(); }
    private static function now(): string { return gmdate('Y-m-d H:i:s', self::t()); }
    private static function ids(string $csv): array { return array_values(array_unique(array_filter(array_map('intval', explode(',', $csv))))); }

    /* ── The named people ─────────────────────────────────────────────── */

    /** @return array{lead:int,deputy:int,director:int} */
    public static function roles(): array
    {
        $out = [];
        foreach (array_keys(self::ROLES) as $r) $out[$r] = (int) (Database::metaGet('safeguarding.' . $r) ?: 0);
        return $out;
    }

    public static function roleOf(int $uid): string
    {
        if ($uid <= 0) return '';
        foreach (self::roles() as $r => $id) if ($id === $uid) return $r;
        return '';
    }

    /** A superadmin names the lead, the deputy or the director (0 clears it). */
    public static function setRole(string $role, int $uid, array $by): array
    {
        if (!isset(self::ROLES[$role])) return ['ok' => false, 'error' => 'No such role.'];
        if ((string) ($by['role'] ?? '') !== 'superadmin') return ['ok' => false, 'error' => 'Only a superadmin names the safeguarding roles.'];
        if ($uid > 0) {
            $st = Database::pdo()->prepare("SELECT id FROM lms_users WHERE id = ? AND status = 'active'");
            $st->execute([$uid]);
            if (!$st->fetchColumn()) return ['ok' => false, 'error' => 'No active account with that number.'];
        }
        Database::metaSet('safeguarding.' . $role, (string) max(0, $uid));
        self::audit('role', '', self::ROLES[$role] . ' set to user#' . $uid, (int) ($by['id'] ?? 0));
        return ['ok' => true];
    }

    /** Somebody who holds a post: staff, the compliance committee, a safeguarding role. */
    public static function holdsPost(int $uid): bool
    {
        if ($uid <= 0) return false;
        if (self::roleOf($uid) !== '') return true;
        $st = Database::pdo()->prepare('SELECT role FROM lms_users WHERE id = ?');
        $st->execute([$uid]);
        $role = (string) ($st->fetchColumn() ?: '');
        if ($role === 'superadmin' || (class_exists('LmsAuth') && LmsAuth::rank($role) >= (LmsAuth::ROLE_RANK['coordinator'] ?? 30))) return true;
        try {
            $st = Database::pdo()->prepare('SELECT 1 FROM compliance_members WHERE user_id = ?');
            $st->execute([$uid]);
            return (bool) $st->fetchColumn();
        } catch (Throwable $e) { return false; }
    }

    private static function superadmins(): array
    {
        try { return array_map('intval', (class_exists('StaffContacts') ? StaffContacts::superadminIds() : [])); }
        catch (Throwable $e) { return []; }
    }

    /* ── Reporting ────────────────────────────────────────────────────── */

    /**
     * Anybody reports. $in: category, facts, named (emails or member numbers,
     * comma-separated, of people the concern is about), mentorship_id,
     * anonymous, contact.
     *
     * @return array{ok:bool, case_no?:string, error?:string}
     */
    public static function report(array $in, int $reporterId, string $source = 'public'): array
    {
        self::ensure();
        $cat = (string) ($in['category'] ?? '');
        if (!isset(self::CATEGORIES[$cat])) return ['ok' => false, 'error' => 'Choose what it is about.'];
        $facts = trim(strip_tags((string) ($in['facts'] ?? '')));
        if (mb_strlen($facts) < self::FACTS_MIN) return ['ok' => false, 'error' => 'Write at least a sentence about what happened.'];
        $anon = !empty($in['anonymous']) || $reporterId <= 0;
        $namedText = mb_substr(trim(strip_tags((string) ($in['named'] ?? ''))), 0, 400);
        $named = self::resolve($namedText);
        $mship = max(0, (int) ($in['mentorship_id'] ?? 0));
        /* The mentor of a pairing a concern is about is named in it: a concern
           about a mentor's conduct must not be read by that mentor. */
        if ($cat === 'conduct' && $mship > 0 && $source !== 'mentor') $named = array_merge($named, self::pairingAdults($mship));
        /* From a circle, the Lead is named whatever it is about: a member's concern
           about their circle never reaches their Circle Lead (ADR 0018). */
        if ($source === 'circle' && $mship > 0) $named = array_merge($named, self::pairingAdults($mship));
        /* Anybody who could read it and is named in words, not by email or number, is named too. */
        $named = array_merge($named, self::mentioned($namedText));
        $named = array_values(array_unique(array_filter($named, static fn($i) => $i > 0 && $i !== $reporterId)));
        [, $readers] = self::route($named);
        $route = self::intent($named);
        $id = 0; $caseNo = '';
        /* A case number nobody else has: a clash is tried again with a new one, never dropped. */
        for ($try = 0; $try < 5 && $id === 0; $try++) {
            $caseNo = self::caseNo();
            try {
                Database::pdo()->prepare('INSERT INTO safeguarding_concerns (case_no, source, reporter_id, anonymous, contact, mentorship_id, category, facts, named_text, named_ids, route, readers, status, log, created_at)
                                          VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
                    ->execute([$caseNo, in_array($source, ['mentor', 'portal', 'public', 'circle'], true) ? $source : 'public',
                               /* Anonymous means no account is kept with it, not merely hidden. */
                               $anon ? 0 : max(0, $reporterId), $anon ? 1 : 0,
                               mb_substr(trim((string) ($in['contact'] ?? '')), 0, 200), $mship, $cat, mb_substr($facts, 0, 8000), $namedText,
                               implode(',', $named), $route, implode(',', $readers), 'open', '', self::now()]);
                $id = (int) Database::pdo()->lastInsertId();
            } catch (PDOException $e) {
                if (!self::caseNoTaken($caseNo)) throw $e;
            }
        }
        if ($id === 0) return ['ok' => false, 'error' => 'The report could not be saved. Try again, or tell the safeguarding lead directly.'];
        self::audit('report', $caseNo, 'Reported (' . $source . ', routed to ' . $route . ')' . ($readers ? '' : ' — nobody without a part in it holds a role to read it; it waits for one'), $anon ? 0 : $reporterId);
        self::tellReaders($id, $readers, 'A safeguarding concern: ' . $caseNo, 'Open it on the safeguarding desk. If it is not opened within ' . self::UNREAD_HOURS . ' hours it goes further.');
        return ['ok' => true, 'case_no' => $caseNo, 'id' => $id];
    }

    /** @var string[] case numbers to hand out first (tests only) */
    public static array $caseNosForTests = [];

    public static function caseNo(): string
    {
        if (self::$caseNosForTests) return (string) array_shift(self::$caseNosForTests);
        return 'AVS-' . gmdate('ym', self::t()) . '-' . strtoupper(bin2hex(random_bytes(3)));
    }

    private static function caseNoTaken(string $caseNo): bool
    {
        $st = Database::pdo()->prepare('SELECT 1 FROM safeguarding_concerns WHERE case_no = ?');
        $st->execute([$caseNo]);
        return (bool) $st->fetchColumn();
    }

    /**
     * Emails, member numbers or full names → account ids. Entries are split on
     * commas, semicolons and new lines, so a name keeps its spaces. A number
     * written on its own is an account only if that account exists; a name matches every account of
     * that name (naming too many keeps a reader out, which is the safe side).
     * Anything else stays as text.
     */
    private static function resolve(string $text): array
    {
        $out = [];
        $pdo = Database::pdo();
        foreach (preg_split('/[,;\r\n]+/', $text) ?: [] as $entry) {
            $entry = trim((string) preg_replace('/\s+/', ' ', $entry));
            if ($entry === '') continue;
            /* A member number is an entry on its own ("1042" or "#1042"): digits inside
               other text — a phone number, a date — are not somebody's account. */
            if (preg_match('/^#?(\d{1,9})$/', $entry, $m)) {
                $st = $pdo->prepare('SELECT id FROM lms_users WHERE id = ?');
                $st->execute([(int) $m[1]]);
                if ($id = (int) ($st->fetchColumn() ?: 0)) $out[] = $id;
                continue;
            }
            foreach (preg_split('/\s+/', $entry) ?: [] as $tok) {
                if (filter_var($tok, FILTER_VALIDATE_EMAIL)) {
                    $st = $pdo->prepare('SELECT id FROM lms_users WHERE LOWER(email) = ?');
                    $st->execute([mb_strtolower($tok)]);
                    if ($id = (int) ($st->fetchColumn() ?: 0)) $out[] = $id;
                }
            }
            if (mb_strlen($entry) >= 3 && preg_match('/\pL/u', $entry)) {
                $st = $pdo->prepare('SELECT id FROM lms_users WHERE LOWER(name) = ?');
                $st->execute([mb_strtolower($entry)]);
                foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $id) $out[] = (int) $id;
            }
        }
        return $out;
    }

    /**
     * Who could read a concern (the lead, deputy, director, superadmins) and is
     * named in its text by any part of their name: a concern that says "Mr
     * Adeyemi" must not reach an Adeyemi. Over-cautious by design; the concern
     * then goes to somebody else.
     */
    private static function mentioned(string $text): array
    {
        /* Emails and numbers were matched exactly in resolve(); only the words are read here. */
        $text = mb_strtolower(trim((string) preg_replace(['/\S+@\S+/', '/\d+/'], ' ', $text)));
        if ($text === '') return [];
        $out = [];
        foreach (array_unique(array_merge(array_values(self::roles()), self::superadmins())) as $uid) {
            if ($uid <= 0) continue;
            $st = Database::pdo()->prepare('SELECT name FROM lms_users WHERE id = ?');
            $st->execute([$uid]);
            foreach (preg_split('/[\s\-\.]+/u', mb_strtolower((string) ($st->fetchColumn() ?: ''))) ?: [] as $part) {
                if (mb_strlen($part) >= 3 && preg_match('/(?<!\pL)' . preg_quote($part, '/') . '(?!\pL)/u', $text)) { $out[] = (int) $uid; break; }
            }
        }
        return $out;
    }

    private static function pairingAdults(int $mship): array
    {
        try {
            $st = Database::pdo()->prepare('SELECT mentor_id FROM mentorships WHERE id = ?');
            $st->execute([$mship]);
            return array_filter([(int) ($st->fetchColumn() ?: 0)]);
        } catch (Throwable $e) { return []; }
    }

    /** Where a concern belongs, whoever holds the roles today: 'director' when it names a post-holder, else 'lead'. */
    private static function intent(array $named): string
    {
        return array_filter($named, [self::class, 'holdsPost']) ? 'director' : 'lead';
    }

    /**
     * Who may read a concern now. Worked out from the roles as they stand, not
     * as they stood when it was made: a lead who is replaced stops reading, the
     * new lead starts. An escalated concern adds the director and superadmins.
     * Nobody it names, ever.
     *
     * @return int[]
     */
    public static function readersNow(array $c): array
    {
        $named = self::ids((string) $c['named_ids']);
        $route = (string) $c['route'];
        if (!in_array($route, ['lead', 'director'], true)) $route = self::intent($named); /* older rows */
        $readers = self::route($named, $route)[1];
        if ((string) ($c['escalated_at'] ?? '') !== '') {
            foreach (array_merge([self::roles()['director']], self::superadmins()) as $i) if ($i > 0 && !in_array($i, $named, true)) $readers[] = $i;
        }
        return array_values(array_unique($readers));
    }

    /** @return array{0:string,1:int[]} where it goes, and who may read it */
    public static function route(array $named, string $intent = ''): array
    {
        $r = self::roles();
        $postHolder = $intent !== '' ? $intent === 'director' : (bool) array_filter($named, [self::class, 'holdsPost']);
        $ok = static fn(int $id): bool => $id > 0 && !in_array($id, $named, true);
        if ($postHolder) {
            $readers = $ok($r['director']) ? [$r['director']] : [];
            $route = 'director';
        } else {
            $readers = array_values(array_filter([$r['lead'], $r['deputy']], $ok));
            $route = 'lead';
            if (!$readers && $ok($r['director'])) { $readers = [$r['director']]; $route = 'director'; }
        }
        if (!$readers) { $readers = array_values(array_filter(self::superadmins(), $ok)); $route = 'superadmin'; }
        return [$route, array_values(array_unique($readers))];
    }

    /* ── Reading ──────────────────────────────────────────────────────── */

    public static function get(int $id): ?array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT * FROM safeguarding_concerns WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** May this person read this concern? A reader, and never somebody it names. */
    public static function canRead(array $c, int $uid): bool
    {
        if ($uid <= 0 || in_array($uid, self::ids((string) $c['named_ids']), true)) return false;
        return in_array($uid, self::readersNow($c), true);
    }

    /** The concerns this person may read, newest first. Nothing else is listed. */
    public static function queueFor(int $uid): array
    {
        self::ensure();
        $rows = Database::pdo()->query('SELECT * FROM safeguarding_concerns ORDER BY id DESC LIMIT 500')->fetchAll(PDO::FETCH_ASSOC) ?: [];
        return array_values(array_filter($rows, static fn($c) => self::canRead($c, $uid)));
    }

    /** Open a concern: recorded, and the first opening stops the 24-hour clock. */
    public static function open(int $id, int $uid): ?array
    {
        $c = self::get($id);
        if (!$c || !self::canRead($c, $uid)) {
            if ($c) self::audit('refused', (string) $c['case_no'], 'Refused to open', $uid);
            return null;
        }
        if ((string) $c['opened_at'] === '') {
            Database::pdo()->prepare("UPDATE safeguarding_concerns SET opened_by = ?, opened_at = ?, status = CASE WHEN status = 'open' THEN 'seen' ELSE status END WHERE id = ? AND opened_at = ''")
                ->execute([$uid, self::now(), $id]);
        }
        self::audit('open', (string) $c['case_no'], 'Opened', $uid);
        return self::get($id);
    }

    /** Record what was done: 'seen' (a note), 'referred' (to whom), 'closed' (the outcome). */
    public static function act(int $id, int $uid, string $status, string $note): array
    {
        $c = self::get($id);
        if (!$c || !self::canRead($c, $uid)) return ['ok' => false, 'error' => 'That concern is not yours to act on.'];
        if (!in_array($status, ['seen', 'referred', 'closed'], true)) return ['ok' => false, 'error' => 'Record a note, a referral or a close.'];
        $note = trim($note);
        if (mb_strlen($note) < 10) return ['ok' => false, 'error' => 'Write what was done and why.'];
        $line = self::now() . ' · user#' . $uid . ' · ' . (self::STATUSES[$status] ?? $status) . ' — ' . mb_substr($note, 0, 2000);
        /* Built here, not with a string operator: this runs on MySQL as well as SQLite. */
        $log = ((string) ($c['log'] ?? '') !== '' ? (string) $c['log'] . "\n" : '') . $line;
        $first = (string) $c['opened_at'] === '';
        Database::pdo()->prepare('UPDATE safeguarding_concerns SET status = ?, log = ?, opened_by = ?, opened_at = ? WHERE id = ?')
            ->execute([$status, $log, $first ? $uid : (int) $c['opened_by'], $first ? self::now() : (string) $c['opened_at'], $id]);
        self::audit($status, (string) $c['case_no'], self::STATUSES[$status], $uid);
        return ['ok' => true];
    }

    /**
     * A mentor pairing's messages, for the lead or deputy, with a reason. The
     * mentor portal promises the lead can see them; each read is audited.
     */
    public static function messages(int $mentorshipId, int $uid, string $reason): array
    {
        $role = self::roleOf($uid);
        if (!in_array($role, ['lead', 'deputy'], true)) return ['ok' => false, 'error' => 'Only the safeguarding lead or deputy reads a pairing\'s messages.'];
        if (mb_strlen(trim($reason)) < 10) return ['ok' => false, 'error' => 'Say why you are reading them — it is recorded.'];
        try {
            $st = Database::pdo()->prepare('SELECT mentor_id, mentee_id FROM mentorships WHERE id = ?');
            $st->execute([$mentorshipId]);
            $pair = $st->fetch(PDO::FETCH_ASSOC);
            if (!$pair) return ['ok' => false, 'error' => 'No such pairing.'];
            if (in_array($uid, [(int) $pair['mentor_id'], (int) $pair['mentee_id']], true)) return ['ok' => false, 'error' => 'This is your own pairing.'];
            $st = Database::pdo()->prepare('SELECT sender_id, body, created_at FROM mentor_messages WHERE mentorship_id = ? ORDER BY id');
            $st->execute([$mentorshipId]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) { return ['ok' => false, 'error' => 'The messages could not be read.']; }
        self::audit('messages', 'pairing#' . $mentorshipId, 'Read the pairing\'s messages: ' . mb_substr(trim($reason), 0, 200), $uid);
        return ['ok' => true, 'messages' => $rows, 'mentor_id' => (int) $pair['mentor_id'], 'mentee_id' => (int) $pair['mentee_id']];
    }

    /* ── Nothing sits unread ──────────────────────────────────────────── */

    public static function sweep(): array
    {
        self::ensure();
        $cut = gmdate('Y-m-d H:i:s', self::t() - self::UNREAD_HOURS * 3600);
        $st = Database::pdo()->prepare("SELECT * FROM safeguarding_concerns WHERE opened_at = '' AND escalated_at = '' AND created_at <= ?");
        $st->execute([$cut]);
        $n = 0;
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $c) {
            $named = self::ids((string) $c['named_ids']);
            $was = self::ids((string) $c['readers']);
            $c['escalated_at'] = self::now();
            $all = self::readersNow($c);
            /* `readers` is kept as a record of who was told; who may read is readersNow(). */
            Database::pdo()->prepare('UPDATE safeguarding_concerns SET escalated_at = ?, readers = ? WHERE id = ?')
                ->execute([$c['escalated_at'], mb_substr(implode(',', array_unique(array_merge($was, $all))), 0, 200), (int) $c['id']]);
            self::tellReaders((int) $c['id'], $all, 'Unread for ' . self::UNREAD_HOURS . ' hours: safeguarding concern ' . $c['case_no'],
                'Nobody has opened it. Open it on the safeguarding desk now.');
            self::audit('escalated', (string) $c['case_no'], 'Unread after ' . self::UNREAD_HOURS . ' hours', 0);
            $n++;
        }
        return ['escalated' => $n];
    }

    /* ── Reporters are protected ──────────────────────────────────────── */

    /** The last day a reporter is protected, or '' (anonymous reports protect nobody by name). */
    public static function protectedUntil(int $uid): string
    {
        if ($uid <= 0) return '';
        self::ensure();
        $st = Database::pdo()->prepare('SELECT MAX(created_at) FROM safeguarding_concerns WHERE reporter_id = ? AND anonymous = 0 AND created_at >= ?');
        $st->execute([$uid, gmdate('Y-m-d H:i:s', self::t() - self::PROTECT_DAYS * 86400)]);
        $last = (string) ($st->fetchColumn() ?: '');
        return $last === '' ? '' : gmdate('Y-m-d', (int) strtotime($last . ' UTC +' . self::PROTECT_DAYS . ' days'));
    }

    /**
     * A sanction proposed against a protected reporter: somebody with no part in
     * it is asked to check it. Never the person it is against, never whoever
     * proposed it, and never anybody that reporter's concerns name — the lead
     * a reporter complained about does not judge whether they are retaliating.
     */
    public static function flagRetaliation(int $subjectId, int $sanctionId, string $what, int $proposedBy = 0): void
    {
        self::ensure();
        $out = [$subjectId, $proposedBy];
        $st = Database::pdo()->prepare('SELECT named_ids FROM safeguarding_concerns WHERE reporter_id = ? AND anonymous = 0 AND created_at >= ?');
        $st->execute([$subjectId, gmdate('Y-m-d H:i:s', self::t() - self::PROTECT_DAYS * 86400)]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $csv) $out = array_merge($out, self::ids((string) $csv));
        $free = static fn(array $ids): array => array_values(array_unique(array_filter($ids, static fn($i) => $i > 0 && !in_array($i, $out, true))));
        $r = self::roles();
        /* As with a concern: if the lead or deputy has a part in it, it goes past both to the director. */
        $to = array_intersect([$r['lead'], $r['deputy']], $out) ? [] : $free([$r['lead'], $r['deputy']]);
        if (!$to) $to = $free([$r['director']]);
        if (!$to) $to = $free(self::superadmins());
        foreach ($to as $id) {
            if (class_exists('Notifications')) {
                try { Notifications::push($id, 'info', 'Check for retaliation: ' . $what, 'A sanction has been proposed against somebody who reported a safeguarding concern in the last ' . self::PROTECT_DAYS . ' days. Read it on the compliance desk (case #' . $sanctionId . ') before it is decided.', '/safeguarding/desk.php', 'sg-retal:' . $sanctionId); }
                catch (Throwable $e) { /* best effort */ }
            }
        }
        self::audit('retaliation_check', 'sanction#' . $sanctionId, $to ? 'Asked somebody with no part in it to check' : 'Nobody without a part in it to ask', 0);
    }

    /* ── Telling and recording ────────────────────────────────────────── */

    private static function tellReaders(int $id, array $readers, string $title, string $body): void
    {
        foreach (array_unique($readers) as $uid) {
            if ($uid <= 0) continue;
            if (class_exists('Notifications')) {
                try { Notifications::push($uid, 'info', $title, $body, '/safeguarding/desk.php?id=' . $id, 'sg:' . $id . ':' . md5($title)); } catch (Throwable $e) {}
            }
            if (class_exists('Mailer')) {
                try {
                    $st = Database::pdo()->prepare('SELECT email FROM lms_users WHERE id = ?');
                    $st->execute([$uid]);
                    $to = (string) ($st->fetchColumn() ?: '');
                    /* The email says that there is a concern, never what it says. */
                    if (filter_var($to, FILTER_VALIDATE_EMAIL)) Mailer::send($to, $title, '<p><b>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</b></p><p>' . htmlspecialchars($body, ENT_QUOTES, 'UTF-8') . '</p>');
                } catch (Throwable $e) { error_log('[safeguarding] mail: ' . $e->getMessage()); }
            }
        }
    }

    /**
     * Kept in safeguarding_audit, which only the safeguarding desk reads (trail()).
     * The admin audit log gets only the naming of the roles, which says nothing
     * about any concern.
     */
    private static function audit(string $action, string $target, string $detail, int $by): void
    {
        try {
            self::ensure();
            Database::pdo()->prepare('INSERT INTO safeguarding_audit (action, target, detail, actor_id, created_at) VALUES (?,?,?,?,?)')
                ->execute([mb_substr($action, 0, 24), mb_substr($target, 0, 40), mb_substr($detail, 0, 600), max(0, $by), self::now()]);
        } catch (Throwable $e) { error_log('[safeguarding] audit: ' . $e->getMessage()); }
        if ($action === 'role' && class_exists('AdminAudit')) {
            try { AdminAudit::log('safeguarding', $action, $target, $detail, null, $by > 0 ? 'user#' . $by : 'system'); } catch (Throwable $e) {}
        }
    }

    /** What has been done with a concern, for somebody who may read it. */
    public static function trail(int $id, int $uid): array
    {
        $c = self::get($id);
        if (!$c || !self::canRead($c, $uid)) return [];
        $st = Database::pdo()->prepare('SELECT action, detail, actor_id, created_at FROM safeguarding_audit WHERE target = ? ORDER BY id');
        $st->execute([(string) $c['case_no']]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
}
