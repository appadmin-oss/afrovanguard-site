<?php
/**
 * lib/Engage.php — staying in touch with members, on a schedule that does not
 * depend on one person being free (the Member Engagement Framework, 2026-12).
 *
 * WHAT IT SENDS
 *   Today's affirmation  one first-person declaration a day, fixed each morning
 *                        in Lagos. Everyone sees it on Today. A member who asks
 *                        for a reminder gets it at the time THEY chose, in their
 *                        own time zone, on the channels they chose.
 *   Weekly digest        "This week at Afrovanguard": a short note from the team,
 *                        what is coming up, what is new on the Diary, where help
 *                        is needed. Built by itself on Friday; goes out on Monday
 *                        only once a publisher has approved it.
 *   Onboarding series    six messages over a new member's first 14 days: how
 *                        Afrovanguard works, the affirmation, choosing how
 *                        involved to be, a first useful action, who to ask, and
 *                        a next step.
 *
 * WHAT KEEPS IT DEPENDABLE (the framework's stress tests)
 *   - Two publishers. A declaration is written by one person and approved by
 *     another, so the editor and the backup share the load and neither can
 *     publish alone. When fewer than RUNWAY_DAYS days are approved ahead, or the
 *     reserve set runs low, both publishers are emailed once a day.
 *   - A reserve set. Approved declarations with no date. A day with nothing
 *     scheduled takes the reserve used longest ago, so a five-day absence still
 *     gives members a fresh declaration each morning.
 *   - A day's edition is fixed once, at PUBLISH_AT Lagos time, and recorded: it
 *     never changes under a member who has already read or shared it.
 *   - Every send is logged once per (message, member, channel): a cron tick that
 *     runs twice, or a retry after a timeout, never sends a second copy.
 *   - Settings are read at the moment of sending, so a member who pauses or
 *     turns something off five minutes before is not sent it.
 *   - A member can pause everything until a date, and every email has a
 *     one-click stop link that needs no sign-in.
 *
 * SMS and WhatsApp go out only to members who chose them and have a phone on
 * their record (lib/EngageChannels.php says how they are sent). Members' own
 * settings live in Prefs (engage.*); the queue, the editions, the digests and
 * the send log in the tables below.
 */
declare(strict_types=1);

final class Engage
{
    public const HQ_TZ = 'Africa/Lagos';
    public const PUBLISH_AT = '05:00';        // the day's edition is fixed at this Lagos time
    public const RUNWAY_DAYS = 14;            // warn the publishers below two weeks of approved declarations
    public const RESERVE_MIN = 7;             // …or below a week's worth of reserve
    public const BATCH = 200;                 // sends per cron tick, so one tick stays well inside the host's time limit
    public const DIGEST_DAY = 'Mon';          // the digest goes out on Monday…
    public const DIGEST_AT = '09:00';         // …from 09:00 in the member's own time zone
    public const AFFIRM_DEFAULT_AT = '06:30';

    /** [day, title, text, path, cta] — the first 14 days. */
    public const ONBOARDING = [
        [0, 'Welcome to Afrovanguard', 'Your portal is where everything lives: Today’s affirmation, your projects, your people and what to do next. Start on Today.', '/portal/', 'Open Today'],
        [1, 'A declaration every morning', 'Each morning there is a new affirmation on Today. If you would like it sent to you, choose a time in your settings; it arrives at that time wherever you are.', '/portal/#membership', 'Choose a time'],
        [3, 'Choose how involved you want to be', 'Stay connected, grow personally, serve on a project or lead others. You can change your mind at any time, and take a break when life is full.', '/portal/#volunteer', 'See the options'],
        [7, 'Your first useful action', 'Pick one thing to do this week: an open assignment, a project that needs hands, or a session to attend. Small and finished beats big and waiting.', '/portal/#volunteer', 'Find something to do'],
        [10, 'Who to ask', 'Your centre lead and the team are in the directory. If you are stuck, waiting on someone, or unsure what to do next, ask: that is what they are there for.', '/portal/directory.php', 'Open the directory'],
        [14, 'Your next step', 'Two weeks in. Tell us how it is going and choose your next step: a goal, a project, a partner to keep you accountable, or simply staying connected.', '/portal/', 'Choose your next step'],
    ];

    public const PREF_CHANNELS = 'engage.channels';     // comma list of email, sms, whatsapp (the portal is always on)
    public const PREF_AFFIRM = 'engage.affirm';         // '1' — send me the affirmation
    public const PREF_AFFIRM_AT = 'engage.affirm_at';   // 'HH:MM' in the member's time zone
    public const PREF_DIGEST = 'engage.digest';         // '0' — no weekly digest (on by default)
    public const PREF_ONBOARD = 'engage.onboarding';    // '0' — no onboarding series (on by default)
    public const PREF_PAUSE = 'engage.paused_until';    // 'Y-m-d' — nothing until after this day
    public const PREF_TOKEN = 'engage.token';           // the one-click stop link's key

    /** For tests: "now" as a Unix time. */
    public static ?int $now = null;
    /** For tests: only these member ids (the suite shares one database). Null means every member. */
    public static ?array $only = null;

    private static bool $ready = false;

    public static function ensure(): void
    {
        if (self::$ready) return; self::$ready = true;
        $pdo = Database::pdo();
        Database::execSchema($pdo, "CREATE TABLE IF NOT EXISTS engage_affirmations (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            body TEXT NOT NULL,
            card_url VARCHAR(500) NOT NULL DEFAULT '',
            publish_on VARCHAR(10) NOT NULL DEFAULT '',
            status VARCHAR(12) NOT NULL DEFAULT 'draft',
            used_on VARCHAR(10) NOT NULL DEFAULT '',
            created_by VARCHAR(160) NOT NULL DEFAULT '',
            created_at VARCHAR(32) NOT NULL DEFAULT '',
            approved_by VARCHAR(160) NOT NULL DEFAULT '',
            approved_at VARCHAR(32) NOT NULL DEFAULT ''
        )");
        Database::execSchema($pdo, "CREATE TABLE IF NOT EXISTS engage_editions (
            day VARCHAR(10) PRIMARY KEY,
            affirmation_id INTEGER NOT NULL DEFAULT 0,
            source VARCHAR(12) NOT NULL DEFAULT '',
            published_at VARCHAR(32) NOT NULL DEFAULT ''
        )");
        Database::execSchema($pdo, "CREATE TABLE IF NOT EXISTS engage_digests (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            week VARCHAR(10) NOT NULL DEFAULT '',
            subject VARCHAR(200) NOT NULL DEFAULT '',
            intro TEXT,
            sections TEXT,
            status VARCHAR(12) NOT NULL DEFAULT 'draft',
            built_at VARCHAR(32) NOT NULL DEFAULT '',
            approved_by VARCHAR(160) NOT NULL DEFAULT '',
            approved_at VARCHAR(32) NOT NULL DEFAULT '',
            sent_at VARCHAR(32) NOT NULL DEFAULT ''
        )");
        Database::execSchema($pdo, "CREATE TABLE IF NOT EXISTS engage_sends (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            kind VARCHAR(16) NOT NULL DEFAULT '',
            ref VARCHAR(40) NOT NULL DEFAULT '',
            user_id INTEGER NOT NULL DEFAULT 0,
            channel VARCHAR(12) NOT NULL DEFAULT '',
            ok INTEGER NOT NULL DEFAULT 0,
            provider VARCHAR(20) NOT NULL DEFAULT '',
            error VARCHAR(300) NOT NULL DEFAULT '',
            sent_at VARCHAR(32) NOT NULL DEFAULT ''
        )");
        foreach ([
            'CREATE UNIQUE INDEX IF NOT EXISTS ux_engage_digests_week ON engage_digests(week)',
            'CREATE UNIQUE INDEX IF NOT EXISTS ux_engage_sends_once ON engage_sends(kind, ref, user_id, channel)',
            'CREATE INDEX IF NOT EXISTS ix_engage_sends_at ON engage_sends(sent_at)',
            'CREATE INDEX IF NOT EXISTS ix_engage_affirm_day ON engage_affirmations(status, publish_on)',
        ] as $ix) { try { Database::execSchema($pdo, $ix); } catch (Throwable $e) {} }
    }

    /* ══ Time ═════════════════════════════════════════════════════════════ */

    public static function nowTs(): int { return self::$now ?? time(); }

    public static function at(string $tz): DateTimeImmutable
    {
        try { $z = new DateTimeZone($tz !== '' ? $tz : self::HQ_TZ); } catch (Throwable $e) { $z = new DateTimeZone(self::HQ_TZ); }
        return (new DateTimeImmutable('@' . self::nowTs()))->setTimezone($z);
    }

    public static function hqToday(): string { return self::at(self::HQ_TZ)->format('Y-m-d'); }
    public static function stamp(): string { return gmdate('Y-m-d H:i:s', self::nowTs()); }

    private static function validDate(string $d): bool
    {
        return (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && checkdate((int) substr($d, 5, 2), (int) substr($d, 8, 2), (int) substr($d, 0, 4));
    }

    /* ══ A member's settings ══════════════════════════════════════════════ */

    public static function prefs(int $uid): array
    {
        $ch = array_values(array_intersect(['email', 'sms', 'whatsapp'], explode(',', Prefs::get($uid, self::PREF_CHANNELS, 'email'))));
        $at = Prefs::get($uid, self::PREF_AFFIRM_AT, self::AFFIRM_DEFAULT_AT);
        $pause = Prefs::get($uid, self::PREF_PAUSE, '');
        return [
            'channels' => $ch,
            'affirm' => Prefs::get($uid, self::PREF_AFFIRM, '0') === '1',
            'affirm_at' => preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $at) ? $at : self::AFFIRM_DEFAULT_AT,
            'digest' => Prefs::get($uid, self::PREF_DIGEST, '1') !== '0',
            'onboarding' => Prefs::get($uid, self::PREF_ONBOARD, '1') !== '0',
            'paused_until' => self::validDate($pause) ? $pause : '',
            'tz' => function_exists('av_user_tz') ? av_user_tz($uid) : self::HQ_TZ,
            'phone' => self::phone($uid),
        ];
    }

    /** Save what the member chose. Unknown keys are ignored; each value is checked. */
    public static function savePrefs(int $uid, array $in): array
    {
        if ($uid <= 0) return ['ok' => false, 'error' => 'Please sign in.'];
        $e = [];
        if (array_key_exists('channels', $in)) {
            $ch = array_values(array_unique(array_intersect(['email', 'sms', 'whatsapp'], (array) $in['channels'])));
            if (array_intersect(['sms', 'whatsapp'], $ch) && self::phone($uid) === '') $e['channels'] = 'Add a phone number to your record first: SMS and WhatsApp need one.';
            else Prefs::set($uid, self::PREF_CHANNELS, implode(',', $ch));
        }
        if (array_key_exists('affirm', $in)) Prefs::set($uid, self::PREF_AFFIRM, !empty($in['affirm']) ? '1' : '0');
        if (array_key_exists('affirm_at', $in)) {
            $at = (string) $in['affirm_at'];
            if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $at)) $e['affirm_at'] = 'Choose a time like 06:30.';
            else Prefs::set($uid, self::PREF_AFFIRM_AT, $at);
        }
        if (array_key_exists('digest', $in)) Prefs::set($uid, self::PREF_DIGEST, !empty($in['digest']) ? '1' : '0');
        if (array_key_exists('onboarding', $in)) Prefs::set($uid, self::PREF_ONBOARD, !empty($in['onboarding']) ? '1' : '0');
        if (array_key_exists('paused_until', $in)) {
            $p = trim((string) $in['paused_until']);
            $max = self::at(self::HQ_TZ)->modify('+180 days')->format('Y-m-d');
            if ($p !== '' && (!self::validDate($p) || $p < self::hqToday())) $e['paused_until'] = 'Choose a day from today on, or leave it empty to resume.';
            elseif ($p > $max) $e['paused_until'] = 'A pause can last up to six months; choose an earlier day.';
            else Prefs::set($uid, self::PREF_PAUSE, $p);
        }
        return $e ? ['ok' => false, 'errors' => $e, 'error' => implode(' ', $e), 'prefs' => self::prefs($uid)] : ['ok' => true, 'prefs' => self::prefs($uid)];
    }

    public static function paused(array $p, string $localDay): bool
    {
        return $p['paused_until'] !== '' && $localDay <= $p['paused_until'];
    }

    private static function phone(int $uid): string
    {
        try {
            if (!class_exists('MemberRoster')) return '';
            MemberRoster::ensure();
            $st = Database::pdo()->prepare('SELECT phone FROM member_profiles WHERE user_id = ?');
            $st->execute([$uid]);
            $ph = (string) ($st->fetchColumn() ?: '');
            return EngageChannels::e164($ph) !== null ? $ph : '';
        } catch (Throwable $e) { return ''; }
    }

    /* ── The one-click stop link (no sign-in) ─────────────────────────── */

    public static function token(int $uid): string
    {
        $t = Prefs::get($uid, self::PREF_TOKEN, '');
        if (strlen($t) < 32) { $t = bin2hex(random_bytes(16)); Prefs::set($uid, self::PREF_TOKEN, $t); }
        return $uid . '.' . $t;
    }

    public static function stopUrl(int $uid, string $what): string
    {
        $site = defined('SITE_URL') ? rtrim(SITE_URL, '/') : '';
        return $site . '/portal/engage-stop.php?t=' . rawurlencode(self::token($uid)) . '&what=' . rawurlencode($what);
    }

    /** Act on a stop link. $what: affirm | digest | onboarding | email (all email). */
    public static function stop(string $token, string $what): array
    {
        if (!preg_match('/^(\d+)\.([a-f0-9]{32})$/', $token, $m)) return ['ok' => false, 'error' => 'This link is not complete. Copy the whole link from the email.'];
        $uid = (int) $m[1];
        $have = Prefs::get($uid, self::PREF_TOKEN, '');
        if ($have === '' || !hash_equals($have, $m[2])) return ['ok' => false, 'error' => 'This link is no longer valid. Change your settings in the portal instead.'];
        switch ($what) {
            case 'affirm': Prefs::set($uid, self::PREF_AFFIRM, '0'); $said = 'You will no longer get the daily affirmation. It is still on Today in your portal.'; break;
            case 'digest': Prefs::set($uid, self::PREF_DIGEST, '0'); $said = 'You will no longer get the weekly digest.'; break;
            case 'onboarding': Prefs::set($uid, self::PREF_ONBOARD, '0'); $said = 'You will get no more welcome messages.'; break;
            case 'email':
                $ch = array_values(array_diff(self::prefs($uid)['channels'], ['email']));
                Prefs::set($uid, self::PREF_CHANNELS, implode(',', $ch)); $said = 'We will not email you these messages any more. They still appear in your portal.'; break;
            default: return ['ok' => false, 'error' => 'This link does not say what to stop.'];
        }
        return ['ok' => true, 'message' => $said, 'uid' => $uid];
    }

    /* ══ Affirmations ═════════════════════════════════════════════════════ */

    private static function affRow(array $r): array
    {
        return ['id' => (int) $r['id'], 'body' => (string) $r['body'], 'card_url' => (string) $r['card_url'], 'publish_on' => (string) $r['publish_on'],
            'status' => (string) $r['status'], 'used_on' => (string) $r['used_on'], 'reserve' => (string) $r['publish_on'] === '',
            'created_by' => (string) $r['created_by'], 'created_at' => (string) $r['created_at'],
            'approved_by' => (string) $r['approved_by'], 'approved_at' => (string) $r['approved_at']];
    }

    public static function affirmation(int $id): ?array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT * FROM engage_affirmations WHERE id = ?');
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ? self::affRow($r) : null;
    }

    /** The queue for the Studio: drafts, scheduled from today, the reserve, and the last fortnight. */
    public static function queue(): array
    {
        self::ensure();
        $db = Database::pdo();
        $today = self::hqToday();
        $rows = array_map([self::class, 'affRow'], $db->query("SELECT * FROM engage_affirmations WHERE status <> 'retired' ORDER BY CASE WHEN publish_on = '' THEN 1 ELSE 0 END, publish_on, id")->fetchAll(PDO::FETCH_ASSOC));
        return [
            'drafts' => array_values(array_filter($rows, static fn($r) => $r['status'] === 'draft')),
            'scheduled' => array_values(array_filter($rows, static fn($r) => $r['status'] === 'approved' && !$r['reserve'] && $r['publish_on'] >= $today)),
            'reserve' => array_values(array_filter($rows, static fn($r) => $r['status'] === 'approved' && $r['reserve'])),
            'today' => self::edition($today, false),
            'health' => self::health(),
        ];
    }

    private static function cleanBody(string $body): string
    {
        return trim((string) preg_replace("/[ \t]+/", ' ', str_replace("\r", '', $body)));
    }

    /** Write a declaration. A date schedules it; no date puts it in the reserve. It waits for a second person to approve it. */
    public static function addAffirmation(string $body, string $publishOn, string $cardUrl, string $by): array
    {
        self::ensure();
        $body = self::cleanBody($body);
        $e = self::checkAffirmation($body, $publishOn, $cardUrl);
        if ($e) return ['ok' => false, 'errors' => $e, 'error' => implode(' ', $e)];
        Database::pdo()->prepare('INSERT INTO engage_affirmations (body, card_url, publish_on, status, created_by, created_at) VALUES (?,?,?,\'draft\',?,?)')
            ->execute([$body, trim($cardUrl), $publishOn, mb_substr($by, 0, 160), self::stamp()]);
        $id = (int) Database::pdo()->lastInsertId();
        if (class_exists('AdminAudit')) AdminAudit::log('engage', 'affirmation.add', '#' . $id, $publishOn !== '' ? 'for ' . $publishOn : 'reserve', null, $by);
        return ['ok' => true, 'affirmation' => self::affirmation($id)];
    }

    private static function checkAffirmation(string $body, string $publishOn, string $cardUrl): array
    {
        $e = [];
        $len = mb_strlen($body);
        if ($len < 20) $e['body'] = 'Write the declaration in full: at least a sentence.';
        elseif ($len > 1200) $e['body'] = 'Keep it under 1,200 characters, so it reads on a phone and fits a card.';
        if ($publishOn !== '' && !self::validDate($publishOn)) $e['publish_on'] = 'The day is a date like 2026-12-14, or empty for the reserve.';
        elseif ($publishOn !== '' && $publishOn < self::hqToday()) $e['publish_on'] = 'That day has passed. Choose today or later, or leave it empty for the reserve.';
        if ($cardUrl !== '' && !preg_match('~^(https://|/)[^\s"<>]+$~', $cardUrl)) $e['card_url'] = 'The card is a link starting https:// or /, or empty.';
        return $e;
    }

    /** Change a draft or an approved declaration. A change to an approved one sends it back to draft: what goes out is what was approved. */
    public static function editAffirmation(int $id, string $body, string $publishOn, string $cardUrl, string $by): array
    {
        $a = self::affirmation($id);
        if (!$a || $a['status'] === 'retired') return ['ok' => false, 'error' => 'That declaration is not in the queue.'];
        if ($a['used_on'] !== '' && $a['status'] === 'approved' && $a['publish_on'] !== '' && $a['publish_on'] <= self::hqToday()) return ['ok' => false, 'error' => 'It has gone out already; write a new one instead.'];
        $body = self::cleanBody($body);
        $e = self::checkAffirmation($body, $publishOn, $cardUrl);
        if ($e) return ['ok' => false, 'errors' => $e, 'error' => implode(' ', $e)];
        Database::pdo()->prepare("UPDATE engage_affirmations SET body = ?, publish_on = ?, card_url = ?, status = 'draft', approved_by = '', approved_at = '' WHERE id = ?")
            ->execute([$body, $publishOn, trim($cardUrl), $id]);
        if (class_exists('AdminAudit')) AdminAudit::log('engage', 'affirmation.edit', '#' . $id, 'back to draft', null, $by, ['body' => [$a['body'], $body], 'publish_on' => [$a['publish_on'], $publishOn]]);
        return ['ok' => true, 'affirmation' => self::affirmation($id)];
    }

    /** Approve: by somebody other than the person who wrote it. Two to one day refused. */
    public static function approveAffirmation(int $id, string $by): array
    {
        $a = self::affirmation($id);
        if (!$a || $a['status'] !== 'draft') return ['ok' => false, 'error' => 'Only a draft can be approved.'];
        if (mb_strtolower(trim($a['created_by'])) === mb_strtolower(trim($by))) return ['ok' => false, 'code' => 'own', 'error' => 'Somebody else approves what you wrote: that is what keeps the voice consistent and the queue covered when one of you is away.'];
        if ($a['publish_on'] !== '') {
            $st = Database::pdo()->prepare("SELECT id FROM engage_affirmations WHERE status = 'approved' AND publish_on = ? AND id <> ?");
            $st->execute([$a['publish_on'], $id]);
            if ($st->fetchColumn()) return ['ok' => false, 'error' => 'Another declaration is already approved for ' . $a['publish_on'] . '. Move one of them to another day or to the reserve.'];
            if ($a['publish_on'] < self::hqToday()) return ['ok' => false, 'error' => 'That day has passed. Change the day, then approve it.'];
        }
        Database::pdo()->prepare("UPDATE engage_affirmations SET status = 'approved', approved_by = ?, approved_at = ? WHERE id = ?")->execute([mb_substr($by, 0, 160), self::stamp(), $id]);
        if (class_exists('AdminAudit')) AdminAudit::log('engage', 'affirmation.approve', '#' . $id, $a['publish_on'] !== '' ? 'for ' . $a['publish_on'] : 'reserve', null, $by);
        return ['ok' => true, 'affirmation' => self::affirmation($id)];
    }

    public static function retireAffirmation(int $id, string $by): array
    {
        $a = self::affirmation($id);
        if (!$a || $a['status'] === 'retired') return ['ok' => false, 'error' => 'That declaration is not in the queue.'];
        Database::pdo()->prepare("UPDATE engage_affirmations SET status = 'retired' WHERE id = ?")->execute([$id]);
        if (class_exists('AdminAudit')) AdminAudit::log('engage', 'affirmation.retire', '#' . $id, '', null, $by);
        return ['ok' => true];
    }

    /**
     * The day's edition: fixed once, then the same for everyone all day.
     * Scheduled for that day first; otherwise the reserve declaration used longest ago.
     * $fix false only reads (the Studio's preview before PUBLISH_AT).
     */
    public static function edition(string $day, bool $fix = true): ?array
    {
        self::ensure();
        $db = Database::pdo();
        $st = $db->prepare('SELECT e.day, e.source, e.published_at, a.* FROM engage_editions e JOIN engage_affirmations a ON a.id = e.affirmation_id WHERE e.day = ?');
        $st->execute([$day]);
        if ($r = $st->fetch(PDO::FETCH_ASSOC)) return ['day' => $day, 'source' => (string) $r['source'], 'published_at' => (string) $r['published_at']] + self::affRow($r);
        $pick = null; $source = '';
        $st = $db->prepare("SELECT * FROM engage_affirmations WHERE status = 'approved' AND publish_on = ? ORDER BY id LIMIT 1");
        $st->execute([$day]);
        if ($r = $st->fetch(PDO::FETCH_ASSOC)) { $pick = $r; $source = 'scheduled'; }
        else {
            $r = $db->query("SELECT * FROM engage_affirmations WHERE status = 'approved' AND publish_on = '' ORDER BY used_on, id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
            if ($r) { $pick = $r; $source = 'reserve'; }
        }
        if (!$pick) return null;
        if (!$fix) return ['day' => $day, 'source' => $source, 'published_at' => ''] + self::affRow($pick);
        try {
            $db->prepare('INSERT INTO engage_editions (day, affirmation_id, source, published_at) VALUES (?,?,?,?)')->execute([$day, (int) $pick['id'], $source, self::stamp()]);
            $db->prepare('UPDATE engage_affirmations SET used_on = ? WHERE id = ?')->execute([$day, (int) $pick['id']]);
        } catch (Throwable $e) { /* another tick fixed it first: read theirs */ }
        return self::edition($day, false);   /* now fixed: read the stored row (ours, or the tick that won) */
    }

    /** What members see on Today: the day's edition once it is fixed, else the latest fixed one. */
    public static function today(): ?array
    {
        self::ensure();
        $today = self::hqToday();
        if (self::at(self::HQ_TZ)->format('H:i') >= self::PUBLISH_AT) { $e = self::edition($today); if ($e) return $e; }
        $d = Database::pdo()->query('SELECT day FROM engage_editions WHERE day <= ' . Database::pdo()->quote($today) . ' ORDER BY day DESC LIMIT 1')->fetchColumn();
        return $d ? self::edition((string) $d, false) : null;
    }

    /** Days ahead (from today) with an approved declaration scheduled, without a gap; the reserve; and whether to warn. */
    public static function health(): array
    {
        self::ensure();
        $db = Database::pdo();
        $today = self::hqToday();
        $days = [];
        $st = $db->prepare("SELECT publish_on FROM engage_affirmations WHERE status = 'approved' AND publish_on >= ?");
        $st->execute([$today]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $d) $days[(string) $d] = true;
        $run = 0; $d = new DateTimeImmutable($today, new DateTimeZone(self::HQ_TZ));
        while ($run < 366 && isset($days[$d->format('Y-m-d')])) { $run++; $d = $d->modify('+1 day'); }
        $reserve = (int) $db->query("SELECT COUNT(*) FROM engage_affirmations WHERE status = 'approved' AND publish_on = ''")->fetchColumn();
        $drafts = (int) $db->query("SELECT COUNT(*) FROM engage_affirmations WHERE status = 'draft'")->fetchColumn();
        $since = (new DateTimeImmutable($today))->modify('-29 days')->format('Y-m-d');
        $st = $db->prepare('SELECT COUNT(*) FROM engage_editions WHERE day >= ? AND day <= ?');
        $st->execute([$since, $today]);
        $published30 = (int) $st->fetchColumn();
        $warn = [];
        if ($run < self::RUNWAY_DAYS) $warn[] = 'Only ' . $run . ' day' . ($run === 1 ? '' : 's') . ' of approved declarations are scheduled ahead (aim for ' . self::RUNWAY_DAYS . ').';
        if ($reserve < self::RESERVE_MIN) $warn[] = 'The reserve holds ' . $reserve . ' (aim for ' . self::RESERVE_MIN . ' or more), so a gap would repeat a declaration sooner.';
        if ($run === 0 && $reserve === 0) $warn[] = 'Nothing is approved: tomorrow has no affirmation.';
        return ['runway' => $run, 'reserve' => $reserve, 'drafts' => $drafts, 'published_30' => $published30, 'warnings' => $warn, 'publishers' => self::publishers()];
    }

    /** The editor and the backup, from System → Member messages. */
    public static function publishers(): array
    {
        $raw = (string) (getenv('AV_ENGAGE_PUBLISHERS') ?: '');
        return array_values(array_filter(array_map('trim', preg_split('/[,;\s]+/', $raw) ?: []), static fn($e) => filter_var($e, FILTER_VALIDATE_EMAIL)));
    }

    /** Once a day, when the runway or the reserve is short, email both publishers. */
    public static function warnPublishers(): int
    {
        $h = self::health();
        if (!$h['warnings'] || !$h['publishers'] || !class_exists('Mailer')) return 0;
        $today = self::hqToday();
        if ((string) Database::metaGet('engage_warned_on') === $today) return 0;
        Database::metaSet('engage_warned_on', $today);
        $site = defined('SITE_URL') ? rtrim(SITE_URL, '/') : '';
        $paras = array_map(static fn($w) => htmlspecialchars($w, ENT_QUOTES, 'UTF-8'), $h['warnings']);
        $paras[] = htmlspecialchars($h['drafts'] . ' draft' . ($h['drafts'] === 1 ? ' is' : 's are') . ' waiting for a second person to approve.', ENT_QUOTES, 'UTF-8');
        $html = Mailer::shell('The affirmation queue needs you', $paras, ['text' => 'Open the queue', 'url' => $site . '/admin/#engage'], 'Approve declarations so members keep getting one each morning.');
        $n = 0;
        foreach ($h['publishers'] as $to) if (Mailer::send($to, 'Affirmations: ' . $h['runway'] . ' days queued', $html)) $n++;
        return $n;
    }

    /* ══ The weekly digest ════════════════════════════════════════════════ */

    /** The digest's week: the Monday it goes out on, as Y-m-d. */
    public static function digestWeek(?DateTimeImmutable $at = null): string
    {
        $at ??= self::at(self::HQ_TZ);
        return $at->format('D') === 'Mon' ? $at->format('Y-m-d') : $at->modify('next monday')->format('Y-m-d');
    }

    private static function digestRow(array $r): array
    {
        return ['id' => (int) $r['id'], 'week' => (string) $r['week'], 'subject' => (string) $r['subject'], 'intro' => (string) ($r['intro'] ?? ''),
            'sections' => json_decode((string) ($r['sections'] ?? '[]'), true) ?: [], 'status' => (string) $r['status'], 'built_at' => (string) $r['built_at'],
            'approved_by' => (string) $r['approved_by'], 'approved_at' => (string) $r['approved_at'], 'sent_at' => (string) $r['sent_at']];
    }

    public static function digest(string $week): ?array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT * FROM engage_digests WHERE week = ?');
        $st->execute([$week]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ? self::digestRow($r) : null;
    }

    public static function digests(int $limit = 8): array
    {
        self::ensure();
        return array_map([self::class, 'digestRow'], Database::pdo()->query('SELECT * FROM engage_digests ORDER BY week DESC LIMIT ' . max(1, min(52, $limit)))->fetchAll(PDO::FETCH_ASSOC));
    }

    /** What the digest says by itself: coming up, new on the Diary, where help is needed. Each part is best-effort. */
    public static function gather(string $week): array
    {
        $out = [];
        $site = defined('SITE_URL') ? rtrim(SITE_URL, '/') : '';
        $mon = new DateTimeImmutable($week, new DateTimeZone(self::HQ_TZ));
        try {
            if (class_exists('SiteEvents')) {
                $until = $mon->modify('+14 days')->format('Y-m-d');
                $items = [];
                foreach ((SiteEvents::all()['upcoming'] ?? []) as $ev) {
                    if (($ev['status'] ?? 'published') !== 'published' || substr((string) $ev['starts_at'], 0, 10) > $until) continue;
                    $items[] = ['title' => (string) $ev['title'], 'note' => substr((string) $ev['starts_at'], 0, 16), 'url' => $site . '/events/' . rawurlencode((string) $ev['slug']) . '/'];
                    if (count($items) >= 4) break;
                }
                if ($items) $out[] = ['heading' => 'Coming up', 'items' => $items];
            }
        } catch (Throwable $e) {}
        try {
            $since = $mon->modify('-7 days')->format('Y-m-d');
            $st = Database::pdo()->prepare('SELECT slug, title FROM articles WHERE published_at >= ? ORDER BY published_at DESC LIMIT 3');
            $st->execute([$since]);
            $items = array_map(static fn($r) => ['title' => (string) $r['title'], 'note' => '', 'url' => $site . '/diary/' . rawurlencode((string) $r['slug']) . '/'], $st->fetchAll(PDO::FETCH_ASSOC));
            if ($items) $out[] = ['heading' => 'New on the Diary', 'items' => $items];
        } catch (Throwable $e) {}
        try {
            if (class_exists('VolunteerProjects')) {
                $items = [];
                foreach (VolunteerProjects::projects(true) as $p) {
                    $items[] = ['title' => (string) $p['name'], 'note' => mb_substr((string) $p['blurb'], 0, 140), 'url' => $site . '/portal/#volunteer'];
                    if (count($items) >= 3) break;
                }
                if ($items) $out[] = ['heading' => 'Where help is needed', 'items' => $items];
            }
        } catch (Throwable $e) {}
        return $out;
    }

    /** Build the draft for a week (once). The team adds a note and a publisher approves it. */
    public static function buildDigest(string $week): array
    {
        self::ensure();
        if (!self::validDate($week)) return ['ok' => false, 'error' => 'The week is the Monday it goes out, like 2026-12-14.'];
        if ($d = self::digest($week)) return ['ok' => true, 'digest' => $d, 'existing' => true];
        $subject = 'This week at Afrovanguard · ' . (new DateTimeImmutable($week))->format('j F');
        try {
            Database::pdo()->prepare("INSERT INTO engage_digests (week, subject, intro, sections, status, built_at) VALUES (?,?,'',?, 'draft', ?)")
                ->execute([$week, $subject, json_encode(self::gather($week), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), self::stamp()]);
        } catch (Throwable $e) { /* built by another tick */ }
        return ['ok' => true, 'digest' => self::digest($week)];
    }

    public static function editDigest(int $id, string $subject, string $intro, string $by): array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT * FROM engage_digests WHERE id = ?');
        $st->execute([$id]);
        $d = $st->fetch(PDO::FETCH_ASSOC);
        if (!$d || $d['status'] === 'sent') return ['ok' => false, 'error' => 'Only a digest that has not gone out can change.'];
        $subject = trim(mb_substr($subject, 0, 200)); $intro = trim(mb_substr(str_replace("\r", '', $intro), 0, 2000));
        if (mb_strlen($subject) < 5) return ['ok' => false, 'error' => 'Give the digest a subject line.'];
        Database::pdo()->prepare("UPDATE engage_digests SET subject = ?, intro = ?, status = 'draft', approved_by = '', approved_at = '' WHERE id = ?")->execute([$subject, $intro, $id]);
        if (class_exists('AdminAudit')) AdminAudit::log('engage', 'digest.edit', (string) $d['week'], 'back to draft', null, $by);
        return ['ok' => true, 'digest' => self::digest((string) $d['week'])];
    }

    public static function approveDigest(int $id, string $by): array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT * FROM engage_digests WHERE id = ?');
        $st->execute([$id]);
        $d = $st->fetch(PDO::FETCH_ASSOC);
        if (!$d || $d['status'] !== 'draft') return ['ok' => false, 'error' => 'Only a draft digest can be approved.'];
        if (trim((string) $d['intro']) === '') return ['ok' => false, 'error' => 'Write the note from the team first: it is the part members read.'];
        Database::pdo()->prepare("UPDATE engage_digests SET status = 'approved', approved_by = ?, approved_at = ? WHERE id = ?")->execute([mb_substr($by, 0, 160), self::stamp(), $id]);
        if (class_exists('AdminAudit')) AdminAudit::log('engage', 'digest.approve', (string) $d['week'], '', null, $by);
        return ['ok' => true, 'digest' => self::digest((string) $d['week'])];
    }

    /* ══ Sending ══════════════════════════════════════════════════════════ */

    /** Members who can be messaged, with what sending needs. */
    public static function members(): array
    {
        if (!class_exists('MemberRoster')) return [];
        MemberRoster::ensure();
        $sql = 'SELECT u.id, u.name, u.email, u.created_at, p.joined_on FROM lms_users u LEFT JOIN member_profiles p ON p.user_id = u.id'
             . " WHERE u.status = 'active' AND " . MemberRoster::memberWhere()
             . (self::$only !== null ? ' AND u.id IN (' . (self::$only ? implode(',', array_map('intval', self::$only)) : '0') . ')' : '') . ' ORDER BY u.id';
        return Database::pdo()->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    }

    private static function sentAlready(string $kind, string $ref, int $uid, string $channel): bool
    {
        $st = Database::pdo()->prepare('SELECT 1 FROM engage_sends WHERE kind = ? AND ref = ? AND user_id = ? AND channel = ?');
        $st->execute([$kind, $ref, $uid, $channel]);
        return (bool) $st->fetchColumn();
    }

    /** Send one message to one member on each channel they chose, once. Returns sends attempted. */
    private static function deliver(string $kind, string $ref, array $member, array $prefs, array $msg, array $budget): int
    {
        $uid = (int) $member['id'];
        $n = 0;
        $channels = array_merge(!empty($msg['portal']) ? ['portal'] : [], $prefs['channels']);
        foreach (array_unique($channels) as $ch) {
            if ($budget['left'] <= $n) break;
            if (!EngageChannels::available($ch) || self::sentAlready($kind, $ref, $uid, $ch)) continue;
            if (in_array($ch, ['sms', 'whatsapp'], true) && $prefs['phone'] === '') continue;
            /* The row first: a crash between the provider and the log must not send twice. */
            try {
                Database::pdo()->prepare('INSERT INTO engage_sends (kind, ref, user_id, channel, ok, sent_at) VALUES (?,?,?,?,0,?)')->execute([$kind, $ref, $uid, $ch, self::stamp()]);
            } catch (Throwable $e) { continue; }
            $r = EngageChannels::send($ch, $msg + ['uid' => $uid, 'email' => (string) $member['email'], 'phone' => $prefs['phone'], 'kind' => $kind, 'dedupe' => $kind . ':' . $ref]);
            Database::pdo()->prepare('UPDATE engage_sends SET ok = ?, provider = ?, error = ? WHERE kind = ? AND ref = ? AND user_id = ? AND channel = ?')
                ->execute([$r['ok'] ? 1 : 0, mb_substr($r['provider'], 0, 20), mb_substr($r['error'], 0, 300), $kind, $ref, $uid, $ch]);
            $n++;
        }
        return $n;
    }

    private static function firstName(string $name): string
    {
        $f = trim((string) strtok(trim($name), ' '));
        return $f !== '' ? $f : 'friend';
    }

    /** The affirmation, for one member: their local day's edition, at their chosen time. */
    private static function affirmMessage(array $ed, int $uid): array
    {
        $site = defined('SITE_URL') ? rtrim(SITE_URL, '/') : '';
        $esc = static fn(string $s): string => nl2br(htmlspecialchars($s, ENT_QUOTES, 'UTF-8'));
        $paras = ['<span style="font-family:Georgia,serif;font-size:20px;line-height:1.5;color:#111827">' . $esc($ed['body']) . '</span>'];
        if ($ed['card_url'] !== '') $paras[] = '<a href="' . htmlspecialchars(str_starts_with($ed['card_url'], '/') ? $site . $ed['card_url'] : $ed['card_url'], ENT_QUOTES, 'UTF-8') . '">Open today’s card to share it</a>';
        return ['title' => 'Today’s affirmation', 'subject' => 'Today’s affirmation · ' . (new DateTimeImmutable($ed['day']))->format('j F'),
            'text' => $ed['body'], 'sms' => $ed['body'], 'paras' => $paras, 'url' => $site . '/portal/', 'cta' => 'Open Today',
            'unsub_url' => self::stopUrl($uid, 'affirm'), 'preheader' => mb_substr($ed['body'], 0, 110), 'portal' => false];
    }

    private static function digestMessage(array $d, int $uid): array
    {
        $site = defined('SITE_URL') ? rtrim(SITE_URL, '/') : '';
        $esc = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $paras = array_map(static fn($p) => nl2br($esc($p)), array_values(array_filter(array_map('trim', explode("\n\n", $d['intro'])))));
        $plain = [$d['intro']];
        foreach ($d['sections'] as $s) {
            $li = '';
            foreach ($s['items'] as $it) {
                $li .= '<br>· <a href="' . $esc((string) $it['url']) . '">' . $esc((string) $it['title']) . '</a>' . ((string) $it['note'] !== '' ? ' — ' . $esc((string) $it['note']) : '');
                $plain[] = '· ' . $it['title'];
            }
            $paras[] = '<strong>' . $esc((string) $s['heading']) . '</strong>' . $li;
        }
        $first = trim((string) (array_values(array_filter(array_map('trim', explode("\n", $d['intro']))))[0] ?? ''));
        return ['title' => $d['subject'], 'subject' => $d['subject'], 'text' => mb_substr(implode("\n", $plain), 0, 600),
            'sms' => $d['subject'] . ': ' . $first, 'paras' => $paras, 'url' => $site . '/portal/', 'cta' => 'Open your portal',
            'unsub_url' => self::stopUrl($uid, 'digest'), 'preheader' => mb_substr($first, 0, 110), 'portal' => true];
    }

    private static function onboardMessage(array $step, int $uid): array
    {
        $site = defined('SITE_URL') ? rtrim(SITE_URL, '/') : '';
        [$day, $title, $text, $path, $cta] = $step;
        return ['title' => $title, 'subject' => $title, 'text' => $text, 'sms' => $title . '. ' . $text,
            'paras' => [htmlspecialchars($text, ENT_QUOTES, 'UTF-8')], 'url' => $site . $path, 'cta' => $cta,
            'unsub_url' => self::stopUrl($uid, 'onboarding'), 'preheader' => $text, 'portal' => true];
    }

    /** The first day of a member's onboarding, as Y-m-d: when they joined, else when their account was made. */
    private static function startDay(array $m): string
    {
        $j = (string) ($m['joined_on'] ?? '');
        if (self::validDate($j)) return $j;
        return substr((string) ($m['created_at'] ?? ''), 0, 10);
    }

    /**
     * One cron tick: fix today's edition, send what is due, build the digest, warn the publishers.
     * Members who joined before the series existed are not sent it (engage_onboarding_from).
     */
    public static function cronTick(): array
    {
        self::ensure();
        $out = ['edition' => null, 'affirm' => 0, 'onboarding' => 0, 'digest' => 0, 'digest_built' => false, 'warned' => 0];
        $hq = self::at(self::HQ_TZ);
        $today = $hq->format('Y-m-d');
        $from = (string) Database::metaGet('engage_onboarding_from');
        if ($from === '') { $from = $today; Database::metaSet('engage_onboarding_from', $from); }

        if ($hq->format('H:i') >= self::PUBLISH_AT) { $e = self::edition($today); $out['edition'] = $e ? $e['source'] : 'missing'; }
        /* Friday onwards, next Monday's digest exists as a draft for the team to finish. */
        if (in_array($hq->format('D'), ['Fri', 'Sat', 'Sun'], true)) { $w = self::digestWeek($hq); if (!self::digest($w)) { self::buildDigest($w); $out['digest_built'] = true; } }
        $digest = self::digest(self::digestWeek($hq->format('D') === 'Mon' ? $hq : $hq->modify('last monday')));
        if ($digest && $digest['status'] !== 'approved') $digest = null;

        $budget = ['left' => self::BATCH];
        foreach (self::members() as $m) {
            if ($budget['left'] <= 0) break;
            $uid = (int) $m['id'];
            $p = self::prefs($uid);
            $local = self::at($p['tz']);
            $day = $local->format('Y-m-d');
            if (self::paused($p, $day)) continue;

            /* The affirmation: at their time, the edition of their day (never one Lagos has not published yet). */
            if ($p['affirm'] && $local->format('H:i') >= $p['affirm_at']) {
                $edDay = min($day, $today);
                if ($edDay < $today || $hq->format('H:i') >= self::PUBLISH_AT) {
                    $ed = self::edition($edDay, $edDay === $today);
                    if ($ed && ($ed['published_at'] ?? '') !== '') { $n = self::deliver('affirm', $edDay, $m, $p, self::affirmMessage($ed, $uid), $budget); $budget['left'] -= $n; $out['affirm'] += $n; }
                }
            }
            /* Onboarding: each step on or after its day, in order; a step missed while paused is sent late rather than skipped. */
            $start = self::startDay($m);
            if ($p['onboarding'] && self::validDate($start) && $start >= $from) {
                $age = (int) floor(((new DateTimeImmutable($day))->getTimestamp() - (new DateTimeImmutable($start))->getTimestamp()) / 86400);
                foreach (self::ONBOARDING as $step) {
                    if ($step[0] > $age) break;
                    if ($age - $step[0] > 7) continue;   // more than a week late: let it go rather than arrive out of place
                    if (self::sentAlready('onboard', 'd' . $step[0], $uid, 'portal')) continue;
                    $n = self::deliver('onboard', 'd' . $step[0], $m, $p, self::onboardMessage($step, $uid), $budget);
                    $budget['left'] -= $n; $out['onboarding'] += $n;
                    break;   // one step per tick per member: never three welcome emails in one minute
                }
            }
            /* The digest: Monday from DIGEST_AT in their time zone, once approved. */
            if ($digest && $p['digest'] && $local->format('D') === self::DIGEST_DAY && $local->format('H:i') >= self::DIGEST_AT && $day === $digest['week']) {
                $n = self::deliver('digest', $digest['week'], $m, $p, self::digestMessage($digest, $uid), $budget);
                $budget['left'] -= $n; $out['digest'] += $n;
            }
        }
        if ($digest && $out['digest'] > 0 && $digest['sent_at'] === '') Database::pdo()->prepare('UPDATE engage_digests SET sent_at = ? WHERE id = ?')->execute([self::stamp(), $digest['id']]);
        if ($digest && $digest['status'] === 'approved') {
            /* "sent" once Monday has passed in every time zone (Lagos is a day on by then). */
            if ($today > (new DateTimeImmutable($digest['week']))->modify('+1 day')->format('Y-m-d')) Database::pdo()->prepare("UPDATE engage_digests SET status = 'sent' WHERE id = ? AND status = 'approved'")->execute([$digest['id']]);
        }
        $out['warned'] = self::warnPublishers();
        return $out;
    }

    /* ══ Measures (the framework's §4) ════════════════════════════════════ */

    public static function measures(int $days = 30): array
    {
        self::ensure();
        $db = Database::pdo();
        $today = self::hqToday();
        $since = (new DateTimeImmutable($today))->modify('-' . ($days - 1) . ' days')->format('Y-m-d');
        $st = $db->prepare('SELECT COUNT(*) FROM engage_editions WHERE day >= ? AND day <= ?'); $st->execute([$since, $today]);
        $editions = (int) $st->fetchColumn();
        $st = $db->prepare("SELECT COUNT(*) FROM engage_editions WHERE day >= ? AND day <= ? AND source = 'reserve'"); $st->execute([$since, $today]);
        $reserveDays = (int) $st->fetchColumn();
        $by = [];
        $st = $db->prepare('SELECT kind, channel, SUM(ok) AS ok, COUNT(*) AS n FROM engage_sends WHERE sent_at >= ? GROUP BY kind, channel');
        $st->execute([$since . ' 00:00:00']);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $by[] = ['kind' => (string) $r['kind'], 'channel' => (string) $r['channel'], 'sent' => (int) $r['ok'], 'failed' => (int) $r['n'] - (int) $r['ok']];
        $st = $db->prepare('SELECT channel, error, COUNT(*) AS n FROM engage_sends WHERE ok = 0 AND sent_at >= ? GROUP BY channel, error ORDER BY n DESC LIMIT 5');
        $st->execute([$since . ' 00:00:00']);
        return ['days' => $days, 'editions' => $editions, 'reliability' => $days ? round($editions / $days * 100) : 0, 'reserve_days' => $reserveDays,
            'sends' => $by, 'top_errors' => $st->fetchAll(PDO::FETCH_ASSOC)];
    }
}
