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
    /** The birthday WhatsApp goes from this time in the member's own zone (ADR 0109). */
    public const BIRTHDAY_AT = '08:00';
    /** The season's greeting goes by WhatsApp to every member with a phone on this day, from BIRTHDAY_AT their time, once a year (ADR 0129). */
    public const SEASON_DAY = '12-25';
    /** Holiday gift reminders (ADR 0137): these days, from GIFT_AT their time, to members who have not claimed while gifts are left. */
    public const GIFT_DAYS = ['12-28', '12-31', '01-03', '01-05'];
    public const GIFT_AT = '10:00';
    /** The office's daily gift report, from this hour Lagos, while claims are open. */
    public const GIFT_REPORT_AT = '09:00';
    public const RUNWAY_DAYS = 14;            // warn the publishers below two weeks of approved declarations
    public const RESERVE_MIN = 7;             // …or below a week's worth of reserve
    public const BATCH = 200;                 // sends per cron tick, so one tick stays well inside the host's time limit
    /** Seconds kept free at the end of a tick: no new member is started inside them, so the host never kills a send half-way. */
    public const TICK_MARGIN = 8;
    /** A send logged as started but never answered (the run was killed) is tried again once it is this old. */
    public const ORPHAN_AFTER = 900;
    public const DIGEST_DAY = 'Mon';          // the digest goes out on Monday…
    public const DIGEST_AT = '09:00';         // …from 09:00 in the member's own time zone
    public const AFFIRM_DEFAULT_AT = '06:30';

    /** [day, title, text, path, cta] — the first 14 days. */
    public const ONBOARDING = [
        [0, 'Welcome to Afrovanguard', 'Your portal holds Today’s affirmation, your projects, your people and what to do next. Start on Today.', '/portal/', 'Open Today'],
        [1, 'A declaration every morning', 'Each morning there is a new affirmation on Today. If you would like it sent to you, choose a time in your settings; it arrives at that time wherever you are.', '/portal/#engagePrefs', 'Choose a time'],
        [3, 'Choose how involved you want to be', 'Stay connected, grow personally, serve on a project or lead others. You can change your mind at any time, and take a break when life is full.', '/portal/#volunteer', 'See the options'],
        [7, 'One thing to do this week', 'Pick one thing to do this week: an open assignment, a project that needs hands, or a session to attend. Finish it before you take on more.', '/portal/#volunteer', 'Find something to do'],
        [10, 'Who to ask', 'Your centre lead and the team are in the directory. If you are stuck, waiting on someone or unsure what to do next, ask them. They are glad to help.', '/portal/directory.php', 'Open the directory'],
        [14, 'Your next step', 'Two weeks in. Tell us how it is going and choose your next step: a goal, a project, a partner to keep you accountable, or simply staying connected.', '/portal/', 'Choose your next step'],
    ];

    public const PREF_CHANNELS = 'engage.channels';     // comma list of email, sms, whatsapp (the portal is always on)
    /** The affirmation for a member who never chose: on (ADR 0156). Tests written before it set '0'. */
    public static string $affirmDefault = '1';
    public const PREF_AFFIRM = 'engage.affirm';         // '1' or unset — send me the affirmation; '0' — they turned it off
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
        /* One row per member per invitation day: what the COI dashboard measures the invitations by (ADR 0162). */
        Database::execSchema($pdo, "CREATE TABLE IF NOT EXISTS coi_invites (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL DEFAULT 0,
            day VARCHAR(10) NOT NULL DEFAULT ''
        )");
        try { $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS coi_invites_user_day ON coi_invites (user_id, day)'); } catch (Throwable $e) {}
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
            sent_at VARCHAR(32) NOT NULL DEFAULT '',
            attempts INTEGER NOT NULL DEFAULT 0,
            retry_at VARCHAR(32) NOT NULL DEFAULT '',
            code VARCHAR(16) NOT NULL DEFAULT '',
            payload TEXT
        )");
        /* Added by migration 0004 (limits, retries, the Worker); a site that has not run it yet gets them here. */
        foreach (['attempts' => "INTEGER NOT NULL DEFAULT 0", 'retry_at' => "VARCHAR(32) NOT NULL DEFAULT ''", 'code' => "VARCHAR(16) NOT NULL DEFAULT ''", 'payload' => 'TEXT'] as $col => $decl) {
            try { if (!Database::columnExists('engage_sends', $col)) $pdo->exec('ALTER TABLE engage_sends ADD COLUMN ' . $col . ' ' . $decl); } catch (Throwable $e) {}
        }
        foreach ([
            'CREATE UNIQUE INDEX IF NOT EXISTS ux_engage_digests_week ON engage_digests(week)',
            'CREATE UNIQUE INDEX IF NOT EXISTS ux_engage_sends_once ON engage_sends(kind, ref, user_id, channel)',
            'CREATE INDEX IF NOT EXISTS ix_engage_sends_at ON engage_sends(sent_at)',
            'CREATE INDEX IF NOT EXISTS ix_engage_sends_user ON engage_sends(user_id, channel, sent_at)',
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

    /**
     * A member who never chose gets email, and WhatsApp too when a usable phone is on their record (ADR 0150).
     * Most members never sign in, so a WhatsApp that waited for them to switch it on reached nobody.
     * Every WhatsApp carries a stop link that needs no sign-in; once they choose, their choice stands.
     */
    public static function prefs(int $uid): array
    {
        $phone = self::phone($uid);
        $set = Prefs::get($uid, self::PREF_CHANNELS, "\0unset");
        $raw = $set === "\0unset" ? ($phone !== '' ? 'email,whatsapp' : 'email') : $set;
        $ch = array_values(array_intersect(['email', 'sms', 'whatsapp'], explode(',', $raw)));
        $at = Prefs::get($uid, self::PREF_AFFIRM_AT, self::AFFIRM_DEFAULT_AT);
        $pause = Prefs::get($uid, self::PREF_PAUSE, '');
        return [
            'channels' => $ch,
            'affirm' => Prefs::get($uid, self::PREF_AFFIRM, self::$affirmDefault) === '1',   /* on unless the member turned it off (ADR 0156) */
            'affirm_at' => preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $at) ? $at : self::AFFIRM_DEFAULT_AT,
            'digest' => Prefs::get($uid, self::PREF_DIGEST, '1') !== '0',
            'onboarding' => Prefs::get($uid, self::PREF_ONBOARD, '1') !== '0',
            'paused_until' => self::validDate($pause) ? $pause : '',
            'tz' => function_exists('av_user_tz') ? av_user_tz($uid) : self::HQ_TZ,
            'phone' => $phone,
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
            if (EngageChannels::e164($ph) !== null) return $ph;
            /* A number kept only on the member's People record (saved there before ADR 0143 copied it across). */
            $pp = self::peoplePhone($uid);
            return EngageChannels::e164($pp) !== null ? $pp : '';
        } catch (Throwable $e) { return ''; }
    }

    /** The phone on the People record that shares this account's email, or '' (ADR 0165). */
    private static function peoplePhone(int $uid): string
    {
        try {
            if (!Database::tableExists('team') || !Database::columnExists('team', 'phone') || !Database::columnExists('team', 'email')) return '';
            $st = Database::pdo()->prepare("SELECT t.phone FROM team t JOIN lms_users u ON LOWER(u.email) = LOWER(t.email)
                WHERE u.id = ? AND t.email <> '' AND t.phone <> '' ORDER BY t.active DESC, t.id DESC LIMIT 1");
            $st->execute([$uid]);
            return (string) ($st->fetchColumn() ?: '');
        } catch (Throwable $e) { return ''; }
    }

    /**
     * Who WhatsApp can reach, and why not the rest (ADR 0165). Counts only; no number leaves this.
     * @return array{members:int, reachable:int, reached_30d:int, no_phone:int, unreadable:int, from_people:int, turned_off:int, paused:int}
     */
    public static function waReach(): array
    {
        self::ensure();
        $out = ['members' => 0, 'reachable' => 0, 'reached_30d' => 0, 'no_phone' => 0, 'unreadable' => 0, 'from_people' => 0, 'turned_off' => 0, 'paused' => 0, 'contacts' => 0, 'contacts_stopped' => 0];
        $pdo = Database::pdo();
        $prof = $pdo->prepare('SELECT phone FROM member_profiles WHERE user_id = ?');
        $today = self::hqToday();
        foreach (self::members() as $m) {
            $uid = (int) $m['id'];
            $out['members']++;
            $prof->execute([$uid]);
            $own = trim((string) ($prof->fetchColumn() ?: ''));
            if (EngageChannels::e164($own) === null) {
                $pp = self::peoplePhone($uid);
                if (EngageChannels::e164($pp) !== null) $out['from_people']++;
                elseif ($own !== '' || $pp !== '') { $out['unreadable']++; continue; }
                else { $out['no_phone']++; continue; }
            }
            $p = self::prefs($uid);
            if (!in_array('whatsapp', $p['channels'], true)) { $out['turned_off']++; continue; }
            if ($p['paused_until'] !== '' && $p['paused_until'] >= $today) { $out['paused']++; continue; }
            $out['reachable']++;
        }
        $st = $pdo->prepare("SELECT COUNT(DISTINCT user_id) FROM engage_sends WHERE channel = 'whatsapp' AND ok = 1 AND user_id > 0 AND sent_at >= ?");
        $st->execute([gmdate('Y-m-d H:i:s', self::nowTs() - 30 * 86400)]);
        $out['reached_30d'] = (int) $st->fetchColumn();
        /* People-page members with no account, reached by EngageContacts (ADR 0166). */
        if (class_exists('EngageContacts')) { $c = EngageContacts::counts(); $out['contacts'] = $c['contacts']; $out['contacts_stopped'] = $c['stopped']; }
        return $out;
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

    /** The key that signs tracked links; made once. */
    private static function linkKey(): string
    {
        $k = (string) Database::metaGet('engage_link_key');
        if (strlen($k) < 32) { $k = bin2hex(random_bytes(24)); Database::metaSet('engage_link_key', $k); }
        return $k;
    }

    /**
     * A link that records the member's click (a signal for their engagement level) and goes on to $url.
     * Signed, so it can never be made into an open redirect.
     */
    public static function trackUrl(int $uid, string $kind, string $ref, string $url): string
    {
        $site = defined('SITE_URL') ? rtrim(SITE_URL, '/') : '';
        $sig = substr(hash_hmac('sha256', $uid . '|' . $kind . '|' . $ref . '|' . $url, self::linkKey()), 0, 24);
        return $site . '/portal/go.php?' . http_build_query(['u' => $uid, 'k' => $kind, 'r' => $ref, 'to' => $url, 's' => $sig]);
    }

    /** For /portal/go.php: where to go, after recording the click; null when the link was altered. */
    public static function followTrack(array $q): ?string
    {
        $uid = (int) ($q['u'] ?? 0); $kind = (string) ($q['k'] ?? ''); $ref = (string) ($q['r'] ?? ''); $url = (string) ($q['to'] ?? ''); $sig = (string) ($q['s'] ?? '');
        if ($uid <= 0 || $url === '' || strlen($sig) !== 24) return null;
        if (!hash_equals(substr(hash_hmac('sha256', $uid . '|' . $kind . '|' . $ref . '|' . $url, self::linkKey()), 0, 24), $sig)) return null;
        if (!preg_match('~^(https://|/)~', $url)) return null;
        try { EngageLevels::record($uid, 'click', mb_substr($kind . ':' . $ref, 0, 60)); } catch (Throwable $e) {}
        /* Invitations sent 30-31 Dec 2026 pointed at /portal/coi, which never existed; their signed links still land. */
        if (preg_match('~^(https://[^/]+)?/portal/coi/?$~', $url, $mm)) return ($mm[1] ?? '') . self::COI_PAGE;
        return $url;
    }

    /** Act on a stop link. $what: affirm | digest | onboarding | email (all email) | whatsapp (all WhatsApp). */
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
            case 'whatsapp':
                $ch = array_values(array_diff(self::prefs($uid)['channels'], ['whatsapp']));
                Prefs::set($uid, self::PREF_CHANNELS, implode(',', $ch)); $said = 'We will not send you these messages on WhatsApp any more. They still appear in your portal.'; break;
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
        if (mb_strtolower(trim($a['created_by'])) === mb_strtolower(trim($by)) && !AdminRoles::alone($by, 'engage', 'Approved a declaration they wrote', 'affirmation:' . $id)) return ['ok' => false, 'code' => 'own', 'error' => 'Somebody else approves what you wrote: that is what keeps the voice consistent and the queue covered when one of you is away.'];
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
        if (!$pick && class_exists('EngageLibrary')) {
            /* Last resort: nothing scheduled, the reserve empty. The library's line for the day
               (lib/engage_messages.php, reviewed with the code) rather than a morning with nothing.
               Recorded as 'library' so the Studio and the measures show the queue needs people. */
            $body = EngageLibrary::fallback($day);
            if (!$fix) return ['day' => $day, 'source' => 'library', 'published_at' => '', 'id' => 0, 'body' => $body, 'card_url' => '', 'publish_on' => $day,
                'status' => 'approved', 'used_on' => '', 'reserve' => false, 'created_by' => 'library', 'created_at' => '', 'approved_by' => 'library', 'approved_at' => ''];
            $db->prepare("INSERT INTO engage_affirmations (body, card_url, publish_on, status, created_by, created_at, approved_by, approved_at) VALUES (?, '', ?, 'approved', 'library', ?, 'library', ?)")
               ->execute([$body, $day, self::stamp(), self::stamp()]);
            $st = $db->prepare('SELECT * FROM engage_affirmations WHERE id = ?');
            $st->execute([(int) $db->lastInsertId()]);
            $pick = $st->fetch(PDO::FETCH_ASSOC) ?: null; $source = 'library';
        }
        if (!$pick) return null;
        if (!$fix) return ['day' => $day, 'source' => $source, 'published_at' => ''] + self::affRow($pick);
        try {
            $db->prepare('INSERT INTO engage_editions (day, affirmation_id, source, published_at) VALUES (?,?,?,?)')->execute([$day, (int) $pick['id'], $source, self::stamp()]);
            $db->prepare('UPDATE engage_affirmations SET used_on = ? WHERE id = ?')->execute([$day, (int) $pick['id']]);
            if (class_exists('Webhooks')) {
                try { Webhooks::dispatch('engage.affirmation.published', ['affirmation_id' => (int) $pick['id'], 'day' => $day, 'source' => $source, 'body' => (string) $pick['body'], 'card_url' => (string) $pick['card_url']]); } catch (Throwable $e) {}
            }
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
        $html = Mailer::shell('The affirmation queue is running low', $paras, ['text' => 'Open the queue', 'url' => $site . '/admin/#engage'], 'Approve declarations so members keep getting one each morning.');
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
        try {
            if (class_exists('LoveExchangeFeed') && ($lx = LoveExchangeFeed::section())) $out[] = $lx;   // ADR 0033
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

    /** The send log row for one message to one member on one channel, or null. */
    /** A broadcast copy the AI wrote for this member, kept in their portal row's payload ('' when none). */
    private static function aiCopy(string $ref, int $uid): string
    {
        try {
            $st = Database::pdo()->prepare("SELECT payload FROM engage_sends WHERE kind = 'bcast' AND ref = ? AND user_id = ? AND channel = 'portal'");
            $st->execute([$ref, $uid]);
            $j = json_decode((string) ($st->fetchColumn() ?: ''), true);
            return is_array($j) ? (string) ($j['ai'] ?? '') : '';
        } catch (Throwable $e) { return ''; }
    }

    private static function keepAiCopy(string $ref, int $uid, string $text): void
    {
        try {
            Database::pdo()->prepare("UPDATE engage_sends SET payload = ? WHERE kind = 'bcast' AND ref = ? AND user_id = ? AND channel = 'portal' AND (payload IS NULL OR payload = '')")
                ->execute([json_encode(['ai' => $text], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $ref, $uid]);
        } catch (Throwable $e) {}
    }

    private static function sendRow(string $kind, string $ref, int $uid, string $channel): ?array
    {
        $st = Database::pdo()->prepare('SELECT ok, attempts, retry_at, code FROM engage_sends WHERE kind = ? AND ref = ? AND user_id = ? AND channel = ?');
        $st->execute([$kind, $ref, $uid, $channel]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    }

    private static function sentAlready(string $kind, string $ref, int $uid, string $channel): bool
    {
        return self::sendRow($kind, $ref, $uid, $channel) !== null;
    }

    /**
     * Whether anything of this message is still to go to this member: a channel with no log row yet,
     * or one waiting for a retry that is due. Checked before building the member's copy, so a tick
     * does not read every member's record (or ask the AI) for messages already sent.
     */
    private static function pending(string $kind, string $ref, int $uid, array $channels): bool
    {
        return self::todo($kind, $ref, $uid, $channels) !== [];
    }

    /** The channels of a message still to go to this member: no log row yet, or a retry that is due. */
    private static function todo(string $kind, string $ref, int $uid, array $channels): array
    {
        $channels = array_values(array_unique(array_filter($channels, [EngageChannels::class, 'available'])));
        if (!$channels) return [];
        $st = Database::pdo()->prepare('SELECT channel, ok, attempts, retry_at, code FROM engage_sends WHERE kind = ? AND ref = ? AND user_id = ?');
        $st->execute([$kind, $ref, $uid]);
        $have = []; $due = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $have[$r['channel']] = true;
            if ((int) $r['ok'] === 0 && (string) $r['retry_at'] !== '' && (string) $r['retry_at'] <= self::stamp() && (int) $r['attempts'] < EngageGuard::maxFor((string) $r['code'])) $due[] = (string) $r['channel'];
        }
        foreach ($channels as $c) if (!isset($have[$c])) $due[] = $c;
        return array_values(array_unique(array_intersect($due, $channels)));
    }

    /**
     * Whether any of these channels could go to this member in this tick, checked before their copy is built
     * (and before any AI call): not in quiet hours; email only while this tick has room; SMS and WhatsApp only with a phone.
     */
    private static function couldGo(array $todo, array $prefs, DateTimeImmutable $local): bool
    {
        if (EngageGuard::inQuiet($local)) return false;
        foreach ($todo as $c) {
            if (in_array($c, EngageGuard::PAID, true) && $prefs['phone'] === '') continue;
            if ($c === 'email' && !EngageGuard::emailRoom()) continue;

            return true;
        }
        return false;
    }

    public static function deliveryMode(): string
    {
        $v = getenv('AV_ENGAGE_DELIVERY');
        if ($v === false || $v === '') $v = defined('AV_ENGAGE_DELIVERY') ? (string) constant('AV_ENGAGE_DELIVERY') : '';
        return trim((string) $v) === 'worker' ? 'worker' : 'site';
    }

    /**
     * Send one message to one member on each channel they chose, once, inside every limit (EngageGuard).
     * A send refused for a reason that passes (rate limit, network) is retried on a later tick, up to
     * EngageGuard::MAX_ATTEMPTS. With AV_ENGAGE_DELIVERY = worker, SMS and WhatsApp are queued for the
     * Cloudflare Worker instead of sent here. Returns sends attempted (or queued).
     */
    private static function deliver(string $kind, string $ref, array $member, array $prefs, array $msg, array $budget, string $level = 'active', ?DateTimeImmutable $local = null, bool $quiet = false): int
    {
        $uid = (int) $member['id'];
        $local ??= self::at($prefs['tz']);
        $n = 0;
        $db = Database::pdo();
        $channels = array_merge(!empty($msg['portal']) ? ['portal'] : [], $prefs['channels']);
        if (isset($msg['channels_only'])) $channels = array_values(array_intersect($channels, (array) $msg['channels_only']));
        foreach (array_unique($channels) as $ch) {
            if ($budget['left'] <= $n) break;
            if (!EngageChannels::available($ch)) continue;
            $paid = in_array($ch, EngageGuard::PAID, true);
            if ($paid && $prefs['phone'] === '') continue;
            $row = self::sendRow($kind, $ref, $uid, $ch);
            if ($row && ((int) $row['ok'] === 1 || (int) $row['attempts'] >= EngageGuard::maxFor((string) $row['code']) || (string) $row['retry_at'] === '' || (string) $row['retry_at'] > self::stamp())) continue;
            /* The daily affirmation on WhatsApp is not counted against the weekly cap (ADR 0155); SMS still is. */
            $g = EngageGuard::check($ch, $uid, $level, $local, $quiet, empty($msg['uncapped']) && !($ch === 'whatsapp' && !empty($msg['wa_daily'])));
            if (!$g['ok']) {
                /* Past this member's weekly SMS/WhatsApp cap. A broadcast's copy waits half a day and tries again while the
                   broadcast is still going out (a gift reminder must not cost a WhatsApp-only member a campaign); anything else is final. */
                if ($g['wait'] === 'skip') {
                    $later = $kind === 'bcast' ? gmdate('Y-m-d H:i:s', self::nowTs() + 12 * 3600) : '';
                    try {
                        if (!$row) $db->prepare("INSERT INTO engage_sends (kind, ref, user_id, channel, ok, attempts, error, code, retry_at, sent_at) VALUES (?,?,?,?,0,0,?,'capped',?,?)")->execute([$kind, $ref, $uid, $ch, $g['why'], $later, self::stamp()]);
                        elseif ($later !== '') $db->prepare("UPDATE engage_sends SET code = 'capped', retry_at = ? WHERE kind = ? AND ref = ? AND user_id = ? AND channel = ?")->execute([$later, $kind, $ref, $uid, $ch]);
                    } catch (Throwable $e) {}
                }
                continue;
            }
            if (!isset($msg['season'])) $msg['season'] = (string) (EngageLibrary::season(self::hqToday())['key'] ?? '');   // every email wears the season
            $payload = $msg + ['uid' => $uid, 'email' => (string) $member['email'], 'phone' => $prefs['phone'], 'kind' => $kind, 'dedupe' => $kind . ':' . $ref]
                     /* No stop link on WhatsApp (ADR 0161): the template tells members to use their portal. */;
            if (isset($msg['track'])) $payload['url'] = self::trackUrl($uid, (string) $msg['track'][0], $msg['track'][1] . '@' . $ch, (string) $msg['track'][2]);
            /* The row first: a crash between the provider and the log must not send twice. */
            try {
                if ($row) $db->prepare('UPDATE engage_sends SET attempts = attempts + 1, retry_at = ?, sent_at = ? WHERE kind = ? AND ref = ? AND user_id = ? AND channel = ?')->execute(['', self::stamp(), $kind, $ref, $uid, $ch]);
                else $db->prepare('INSERT INTO engage_sends (kind, ref, user_id, channel, ok, attempts, sent_at) VALUES (?,?,?,?,0,1,?)')->execute([$kind, $ref, $uid, $ch, self::stamp()]);
            } catch (Throwable $e) { continue; }
            $attempts = $row ? (int) $row['attempts'] + 1 : 1;
            if ($paid && self::deliveryMode() === 'worker') {
                $job = ['to' => (string) EngageChannels::e164($prefs['phone']), 'title' => EngageChannels::waParam((string) $msg['title']),
                        'text' => $ch === 'sms' ? EngageChannels::smsText($payload) : EngageChannels::waBody($payload)];
                $db->prepare("UPDATE engage_sends SET code = 'queued', payload = ? WHERE kind = ? AND ref = ? AND user_id = ? AND channel = ?")->execute([json_encode($job, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $kind, $ref, $uid, $ch]);
                $n++;
                continue;
            }
            $r = EngageChannels::send($ch, $payload);
            self::logResult($kind, $ref, $uid, $ch, $r, $attempts);
            $n++;
        }
        return $n;
    }

    /** Write a provider's answer to the log, schedule a retry when it is worth one, tell webhooks of a final failure. */
    public static function logResult(string $kind, string $ref, int $uid, string $ch, array $r, int $attempts): void
    {
        if ($ch === 'email' && EngageGuard::smtpBlocked($r)) $r['code'] = 'smtp';
        $retry = EngageGuard::after($ch, $r, $attempts);
        Database::pdo()->prepare('UPDATE engage_sends SET ok = ?, provider = ?, error = ?, code = ?, retry_at = ? WHERE kind = ? AND ref = ? AND user_id = ? AND channel = ?')
            ->execute([!empty($r['ok']) ? 1 : 0, mb_substr((string) ($r['provider'] ?? ''), 0, 20), mb_substr((string) ($r['error'] ?? ''), 0, 300), mb_substr((string) ($r['code'] ?? ''), 0, 16), $retry, $kind, $ref, $uid, $ch]);
        if (empty($r['ok']) && $retry === '' && class_exists('Webhooks')) {
            try { Webhooks::dispatch('engage.message.failed', ['kind' => $kind, 'ref' => $ref, 'member_id' => $uid, 'channel' => $ch, 'provider' => (string) ($r['provider'] ?? ''), 'error' => mb_substr((string) ($r['error'] ?? ''), 0, 200)]); } catch (Throwable $e) {}
        }
    }

    /** Titles a typed name may start with ("Miss Ada Obi"): skipped, so a greeting uses the name itself (ADR 0137). */
    private const NAME_TITLES = ['mr', 'mrs', 'ms', 'miss', 'mister', 'master', 'madam', 'dr', 'prof', 'engr', 'barr', 'arc', 'chief', 'hon', 'sir',
                                 'pastor', 'rev', 'mallam', 'alhaji', 'alhaja', 'prince', 'princess'];

    public static function firstName(string $name): string
    {
        foreach (preg_split('/\s+/u', trim($name)) ?: [] as $w) {
            if ($w === '' || in_array(rtrim(mb_strtolower($w), '.'), self::NAME_TITLES, true)) continue;
            return $w;
        }
        return 'friend';
    }

    /**
     * The name a greeting uses: their own title, if they chose one, before their first name ("Ms. Ada"),
     * else the first name alone (ADR 0137). Only the season's greeting and the gift reminders use it.
     */
    public static function greetName(int $uid, string $first): string
    {
        $t = class_exists('MemberSetup') ? MemberSetup::titleOf($uid) : '';
        return $t !== '' && $first !== 'friend' ? $t . ' ' . $first : $first;
    }

    /** The affirmation, for one member: their local day's edition, at their chosen time. */
    /** The birthday greeting: this member's own message (BirthdayMessage: their year, AI when on, else the rules). */
    public static function birthdayMessage(int $uid, string $day): array
    {
        $site = defined('SITE_URL') ? rtrim(SITE_URL, '/') : '';
        $ctx = EngagePersonal::context($uid);
        $text = '';
        try { $text = (string) (BirthdayMessage::forMember($uid, $day)['today'] ?? ''); } catch (Throwable $e) { error_log('[engage] birthday message: ' . $e->getMessage()); }
        if ($text === '') $text = EngagePersonal::render((string) (EngageLibrary::lib()['birthday'][0] ?? 'Happy birthday, {first}.'), $ctx);
        $first = $ctx['first'] !== '' ? $ctx['first'] : 'friend';
        return ['title' => 'Happy birthday, ' . $first, 'subject' => 'Happy birthday, ' . $first, 'text' => $text, 'sms' => $text,
            'url' => self::trackUrl($uid, 'birthday', $day, $site . '/portal/'), 'cta' => 'Open your portal', 'portal' => false, 'uncapped' => true,
            'paras' => [htmlspecialchars($text, ENT_QUOTES, 'UTF-8')], 'preheader' => mb_substr($text, 0, 110)];
    }

    /**
     * The season's greeting (ADR 0129): thanks for the year and, while the holiday gift is open, where to
     * claim it, or that theirs is on its way. No religious words, as for every member message.
     */
    public static function seasonMessage(int $uid, string $year): array
    {
        $site = defined('SITE_URL') ? rtrim(SITE_URL, '/') : '';
        $first = self::firstName((string) (EngagePersonal::context($uid)['first'] ?? ''));
        $text = 'Thank you for every step you took with us this year.';
        if (class_exists('HolidayGift') && HolidayGift::isOpen()) {
            $mine = null; try { $mine = HolidayGift::mine($uid); } catch (Throwable $e) {}
            /* Gifts go to the first HolidayGift::GIFTS members who finish the steps; say so only while some are left. */
            if ($mine && $mine['status'] !== 'cancelled') $text .= ' Your holiday gift is claimed and we are getting it ready for you.';
            elseif (HolidayGift::left() > 0) $text .= ' Our holiday gifts go to the first ' . HolidayGift::GIFTS . ' members who finish their first steps on the portal, take up a role and complete a task: see yours there.';
        }
        $text .= ' Carry the love of this season into 2027, and let us rise bold together.';
        $title = 'Season’s greetings, ' . self::greetName($uid, $first);
        return ['title' => $title, 'subject' => $title, 'text' => $text, 'sms' => $text,
            'url' => self::trackUrl($uid, 'season', $year, $site . '/portal/'), 'cta' => 'Open your portal', 'portal' => false, 'uncapped' => true,
            'paras' => [htmlspecialchars($text, ENT_QUOTES, 'UTF-8')], 'preheader' => mb_substr($text, 0, 110)];
    }

    /**
     * The holiday gift reminder (ADR 0137), to a member who has not claimed while gifts are left: the
     * season's greeting by name, that their gift is still waiting, how many steps they have done and
     * the next one. Never names anyone else or says who has claimed. No religious words.
     */
    public static function giftMessage(int $uid, string $day): array
    {
        $site = defined('SITE_URL') ? rtrim(SITE_URL, '/') : '';
        $name = self::greetName($uid, self::firstName((string) (EngagePersonal::context($uid)['first'] ?? '')));
        $needs = HolidayGift::needs($uid);
        $done = count(array_filter($needs, static fn($n) => $n['done']));
        $next = null;
        foreach ($needs as $n) if (!$n['done']) { $next = $n; break; }
        $left = HolidayGift::left();
        $close = (new DateTimeImmutable(HolidayGift::window()[1]))->format('j F');
        $last = $day >= (new DateTimeImmutable(HolidayGift::window()[1]))->modify('-1 day')->format('Y-m-d');
        $text = 'Season’s greetings, ' . $name . '. Your holiday gift has not been claimed yet. '
              . ($left === 1 ? 'Only 1 of our ' . HolidayGift::GIFTS . ' gifts is left' : 'Only ' . $left . ' of our ' . HolidayGift::GIFTS . ' gifts are left')
              . ', for the first members to finish their steps on the portal. '
              . ($next ? 'You have done ' . $done . ' of ' . count($needs) . '. Next: ' . rtrim((string) $next['cta'], '.') . '. ' : 'You have done every step: claim yours now. ')
              . ($last ? 'Claims close on ' . $close . ': this is the last call.' : 'Claims close on ' . $close . '.');
        $title = $last ? 'Last call for your holiday gift, ' . $name : 'Your holiday gift is waiting, ' . $name;
        return ['title' => $title, 'subject' => $title, 'text' => $text, 'sms' => $text,
            'url' => self::trackUrl($uid, 'gift', $day, $site . '/portal/'), 'cta' => 'Claim my gift', 'portal' => true, 'uncapped' => true,
            'paras' => [htmlspecialchars($text, ENT_QUOTES, 'UTF-8')], 'preheader' => mb_substr($text, 0, 110)];
    }

    /** Should this member get the gift reminder on this, their local, day? */
    public static function giftDue(int $uid, string $day, string $hhmm): bool
    {
        if (!class_exists('HolidayGift') || !in_array(substr($day, 5), self::GIFT_DAYS, true) || $hhmm < self::GIFT_AT) return false;
        if (!HolidayGift::isOpen($day) || HolidayGift::left() <= 0) return false;
        $mine = HolidayGift::mine($uid);
        return !$mine || $mine['status'] === 'cancelled';
    }

    /**
     * The office's view (ADR 0137): once a day while claims are open, on WhatsApp (email when WhatsApp cannot
     * reach them) to the Super Admins: gifts claimed and left, and how many members are one or two steps
     * away. Counts only, never names or addresses: those stay in Engage → Holiday gift.
     */
    public static function giftReport(DateTimeImmutable $hq, array &$budget): int
    {
        $day = $hq->format('Y-m-d');
        if (!class_exists('HolidayGift') || !HolidayGift::isOpen($day) || $hq->format('H:i') < self::GIFT_REPORT_AT || $budget['left'] <= 0) return 0;
        $left = HolidayGift::left();
        $close = 0; $done = 0;
        foreach (self::members() as $m) {
            $mine = HolidayGift::mine((int) $m['id']);
            if ($mine && $mine['status'] !== 'cancelled') continue;
            $missing = count(array_filter(HolidayGift::needs((int) $m['id']), static fn($n) => !$n['done']));
            if ($missing === 0) $done++; elseif ($missing <= 2) $close++;
        }
        $claimed = HolidayGift::GIFTS - $left;
        $text = 'Holiday gift, ' . $hq->format('j F') . ': ' . $claimed . ' of ' . HolidayGift::GIFTS . ' claimed, ' . $left . ' left. '
              . $done . ' member' . ($done === 1 ? ' has' : 's have') . ' done every step but not claimed; ' . $close . ' ' . ($close === 1 ? 'is' : 'are') . ' one or two steps away. '
              . 'Reminders go to members on ' . implode(', ', array_map(static fn($d) => (new DateTimeImmutable('2026-' . $d))->format('j M'), self::GIFT_DAYS)) . '. Details: Engage, Holiday gift.';
        $site = defined('SITE_URL') ? rtrim(SITE_URL, '/') : '';
        $msg = ['title' => 'Holiday gift today', 'subject' => 'Holiday gift: ' . $claimed . ' of ' . HolidayGift::GIFTS . ' claimed', 'text' => $text, 'sms' => $text,
                'url' => $site . '/admin/#engage', 'cta' => 'Open Engage', 'portal' => true, 'uncapped' => true,
                'paras' => [htmlspecialchars($text, ENT_QUOTES, 'UTF-8')], 'preheader' => mb_substr($text, 0, 110)];
        $n = 0;
        $st = Database::pdo()->prepare("SELECT id, name, email FROM lms_users WHERE id = ? AND status = 'active'");
        foreach (StaffContacts::superadminIds() as $sid) {
            if ($budget['left'] <= 0) break;
            $st->execute([(int) $sid]);
            if (!($m = $st->fetch(PDO::FETCH_ASSOC))) continue;
            $p = self::prefs((int) $sid);
            $ch = self::seasonChannels((int) $sid, $day, (string) $p['phone'], 'gift_report');
            if (!self::pending('gift_report', $day, (int) $sid, $ch)) continue;
            $k = self::deliver('gift_report', $day, $m, ['channels' => array_values(array_diff($ch, ['portal']))] + $p, $msg, $budget, 'active', $hq, true);
            $budget['left'] -= $k; $n += $k;
        }
        return $n;
    }

    /** The emails of people who have passed (team directory, ADR 0117), as keys: never greeted. */
    private static function lateEmails(): array
    {
        try {
            if (!function_exists('av_team_late_emails')) require_once AV_ROOT . '/lib/people.php';
            return array_fill_keys(array_map(static fn($e) => strtolower(trim((string) $e)), av_team_late_emails(Database::pdo())), true);
        } catch (Throwable $e) { return []; }
    }

    /**
     * For someone who has passed (team directory, ADR 0117): the season's message to their family, who
     * keep their phone and inbox. Remembrance, not a greeting to them; no gift, no portal. No religious words.
     */
    public static function rememberMessage(string $name): array
    {
        $site = defined('SITE_URL') ? rtrim(SITE_URL, '/') : '';
        $first = self::firstName($name);
        $text = 'To the family of ' . trim($name) . ': this season we remember ' . $first . ' with gratitude for all they gave to Afrovanguard and to the people around them. '
              . 'We are thinking of you, and ' . $first . '’s memory stays with us.';
        $title = 'Remembering ' . $first . ' this season';
        return ['title' => $title, 'subject' => $title, 'text' => $text, 'sms' => $text, 'url' => $site . '/', 'cta' => 'Visit Afrovanguard',
                'portal' => false, 'uncapped' => true, 'paras' => [htmlspecialchars($text, ENT_QUOTES, 'UTF-8')], 'preheader' => mb_substr($text, 0, 110)];
    }

    /**
     * The season's greeting to each active person in the team directory with no member account (members
     * get theirs in the member loop). Their contact: the phone on any site account with their email
     * (WhatsApp), else their email; email too once WhatsApp has failed for good. Someone who has passed:
     * the remembrance, to their family. From 08:00 Lagos on SEASON_DAY, once a year each (send log kind
     * season_team, user_id = the team row), one address once, a failure tried again up to three times.
     */
    public static function seasonTeam(DateTimeImmutable $hq, array $members, array &$budget): int
    {
        if ($hq->format('m-d') !== self::SEASON_DAY || $hq->format('H:i') < self::BIRTHDAY_AT) return 0;
        if (!function_exists('av_team_ensure')) require_once AV_ROOT . '/lib/people.php';
        $db = Database::pdo();
        av_team_ensure($db);
        if (class_exists('MemberRoster')) MemberRoster::ensure();
        $year = $hq->format('Y');
        $isMember = [];
        foreach ($members as $m) $isMember[strtolower(trim((string) $m['email']))] = true;
        $log = [];
        $st = $db->prepare("SELECT user_id, channel, ok, attempts, retry_at, code FROM engage_sends WHERE kind = 'season_team' AND ref = ?");
        $st->execute([$year]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $log[(int) $r['user_id']][(string) $r['channel']] = $r;
        $phoneOf = $db->prepare("SELECT p.phone FROM lms_users u JOIN member_profiles p ON p.user_id = u.id WHERE LOWER(u.email) = ? AND p.phone <> '' ORDER BY u.id LIMIT 1");
        $site = defined('SITE_URL') ? rtrim(SITE_URL, '/') : '';
        $season = (string) (EngageLibrary::season(self::hqToday())['key'] ?? '');
        $seen = []; $n = 0;
        foreach ($db->query("SELECT id, name, email, late, phone FROM team WHERE active = 1 AND email <> '' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) as $t) {
            if ($budget['left'] <= 0) break;
            $email = strtolower(trim((string) $t['email']));
            if (!filter_var($email, FILTER_VALIDATE_EMAIL) || isset($isMember[$email]) || isset($seen[$email])) continue;
            $seen[$email] = true;
            $id = (int) $t['id'];
            $phone = '';
            try { $phoneOf->execute([$email]); $phone = (string) ($phoneOf->fetchColumn() ?: ''); } catch (Throwable $e) {}
            if (EngageChannels::e164($phone) === null) $phone = (string) ($t['phone'] ?? '');   /* the People record's own number (ADR 0166) */
            $waRow = $log[$id]['whatsapp'] ?? null;
            $wa = $phone !== '' && EngageChannels::e164($phone) !== null && EngageChannels::available('whatsapp') && ($waRow || !EngageGuard::waDailyFull());
            $waDead = $waRow && (int) $waRow['ok'] === 0 && ((string) $waRow['retry_at'] === '' || (int) $waRow['attempts'] >= EngageGuard::maxFor((string) $waRow['code']));
            $chs = $wa ? ['whatsapp'] : [];
            if ((!$wa || $waDead) && EngageChannels::available('email')) $chs[] = 'email';
            if ((int) $t['late'] === 1) $msg = self::rememberMessage((string) $t['name']);
            else {
                $first = self::firstName((string) $t['name']);
                $text = 'Thank you for every step you took with us this year. Carry the love of this season into 2027, and let us rise bold together.';
                $title = 'Season’s greetings, ' . $first;
                $msg = ['title' => $title, 'subject' => $title, 'text' => $text, 'sms' => $text, 'url' => $site . '/', 'cta' => 'Visit Afrovanguard',
                        'paras' => [htmlspecialchars($text, ENT_QUOTES, 'UTF-8')], 'preheader' => $text];
            }
            $msg += ['email' => $email, 'phone' => $phone, 'season' => $season];
            foreach ($chs as $ch) {
                $row = $log[$id][$ch] ?? null;
                /* Sent, given up on, or not due yet: the mail server's refusal waits out its pause, never every tick. */
                if ($row && ((int) $row['ok'] === 1 || (int) $row['attempts'] >= EngageGuard::maxFor((string) $row['code'])
                    || (string) $row['retry_at'] === '' || (string) $row['retry_at'] > self::stamp())) continue;
                if ($ch === 'email' && !EngageGuard::emailGate()) continue;
                if ($row) $db->prepare("UPDATE engage_sends SET attempts = attempts + 1, retry_at = '', sent_at = ? WHERE kind = 'season_team' AND ref = ? AND user_id = ? AND channel = ?")->execute([self::stamp(), $year, $id, $ch]);
                else $db->prepare("INSERT INTO engage_sends (kind, ref, user_id, channel, ok, attempts, sent_at) VALUES ('season_team', ?, ?, ?, 0, 1, ?)")->execute([$year, $id, $ch, self::stamp()]);
                $r = EngageChannels::send($ch, $msg);
                if ($ch === 'email' && EngageGuard::smtpBlocked($r)) $r['code'] = 'smtp';
                $retry = EngageGuard::after($ch, $r, $row ? (int) $row['attempts'] + 1 : 1);
                $db->prepare("UPDATE engage_sends SET ok = ?, provider = ?, error = ?, code = ?, retry_at = ? WHERE kind = 'season_team' AND ref = ? AND user_id = ? AND channel = ?")
                   ->execute([!empty($r['ok']) ? 1 : 0, mb_substr((string) ($r['provider'] ?? ''), 0, 20), mb_substr((string) ($r['error'] ?? ''), 0, 300), mb_substr((string) ($r['code'] ?? ''), 0, 16), $retry, $year, $id, $ch]);
                $budget['left']--; $n++;
            }
        }
        return $n;
    }

    /**
     * When this run must stop starting new members: the host's time limit (max_execution_time, else 120
     * seconds) counted from the start of the web request, less TICK_MARGIN. A web cron is often cut at 30
     * seconds, and every WhatsApp is a call out, so a long list is sent over several runs.
     */
    public static function deadline(): float
    {
        $limit = (int) ini_get('max_execution_time');
        /* From the command line the process may be long-lived and a limit counts from when it was set:
           a run gets its limit (or five minutes, with none) from now. */
        if (PHP_SAPI === 'cli' && !isset($_SERVER['AV_TICK_FROM_REQUEST'])) return microtime(true) + ($limit > 0 ? max(10, $limit - self::TICK_MARGIN) : 300);
        $start = (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true));
        if ($limit <= 0) $limit = 120;
        return $start + max(10, $limit - self::TICK_MARGIN);
    }

    /**
     * Sends the host killed half-way: the row written before the provider was called, with no answer
     * ever logged (ok 0, no code, no retry time). Without this they read as finished and the member is
     * never sent that message. Each is tried again once it is ORPHAN_AFTER old and less than two days old.
     */
    public static function retryOrphans(): int
    {
        $st = Database::pdo()->prepare("UPDATE engage_sends SET code = 'orphan', retry_at = ? WHERE ok = 0 AND code = '' AND retry_at = '' AND attempts < ? AND sent_at < ? AND sent_at >= ?");
        $st->execute([self::stamp(), EngageGuard::MAX_ATTEMPTS, gmdate('Y-m-d H:i:s', self::nowTs() - self::ORPHAN_AFTER), gmdate('Y-m-d H:i:s', self::nowTs() - 2 * 86400)]);
        return $st->rowCount();
    }

    /** Where the season's greeting goes for one member: the bell, WhatsApp to a phone, and email when WhatsApp cannot reach them. */
    public static function seasonChannels(int $uid, string $year, string $phone, string $kind = 'season'): array
    {
        $ch = ['portal'];
        $waOk = $phone !== '' && EngageChannels::available('whatsapp') && EngageChannels::e164($phone) !== null;
        $row = $waOk ? self::sendRow($kind, $year, $uid, 'whatsapp') : null;
        /* WhatsApp's daily tier spent before their turn: email today, since the greeting has no tomorrow. */
        if ($waOk && !$row && EngageGuard::waDailyFull()) $waOk = false;
        if ($waOk) {
            $ch[] = 'whatsapp';
            if ($row && (int) $row['ok'] === 0 && ((string) $row['retry_at'] === '' || (int) $row['attempts'] >= EngageGuard::MAX_ATTEMPTS)) $ch[] = 'email';
        } else $ch[] = 'email';
        return $ch;
    }

    /**
     * The invitation to join a Circle of Influence, written for one member (ADR 0156-0158).
     * It sells the circle: what it gives them, who is already in it, how few seats are left,
     * and a hook from their own work (project, NGV track, time with us). Member and
     * Lead are named with their titles. Facts only: a real circle that fits their level with
     * a seat left, its real Lead, seats and meeting time. The circle and the wording change by
     * day. Returns ['line' => …, 'subject' => …], or [] for a member already in a circle (or
     * who asked to join one), or leading one.
     */
    public static function coiInvite(int $uid, string $day = '', ?array $ctx = null): array
    {
        if (!class_exists('Circles')) return [];
        try {
            if (Circles::placeOf($uid) || Circles::led($uid)) return [];
            $open = array_values(array_filter(Circles::findFor($uid, 60), static fn($c) => (int) $c['seats_left'] > 0));
        } catch (Throwable $e) { return []; }
        $ctx ??= class_exists('EngagePersonal') ? EngagePersonal::context($uid) : [];
        $name = self::greetName($uid, self::firstName((string) ($ctx['first'] ?? '')));
        $day = $day !== '' ? $day : self::hqToday();
        /* An opening that fits where the member is: their birthday week, new, or gone quiet. */
        $eng = (string) ($ctx['engagement'] ?? 'active');
        /* The holiday season (ADR 0160): the greeting and a line about starting the new year in a circle. No religious words. */
        $sKey = class_exists('EngageLibrary') ? (string) (EngageLibrary::season($day)['key'] ?? '') : '';
        $dd = new DateTimeImmutable($day);
        $nextYear = (int) $dd->format('Y') + ((int) $dd->format('n') === 12 ? 1 : 0);
        $fest = match ($sKey) {
            'christmas', 'year_end' => ['Happy holidays, ' . $name . '!', ' 🎁 Give yourself a gift this season: start ' . $nextYear . ' with a circle of people in your corner.'],
            'new_year' => ['Happy New Year, ' . $name . '!', ' 🎉 Start ' . $nextYear . ' with a circle of people in your corner.'],
            default => ['', ''],
        };
        $quietWord = $eng === 'new' ? ' Welcome to Afrovanguard.' : (in_array($eng, ['at_risk', 'dormant', 'sunset'], true) ? ' We’ve missed you.' : '');
        $greet = !empty($ctx['birthday_week']) ? 'Happy birthday week, ' . $name . '!'
            : ($fest[0] !== '' ? $fest[0] . $quietWord
            : ($eng === 'new' ? 'Welcome to Afrovanguard, ' . $name . '!'
            : (in_array($eng, ['at_risk', 'dormant', 'sunset'], true) ? 'We’ve missed you, ' . $name . '!' : '')));
        $turn = (int) (sprintf('%u', crc32($uid . '|' . $day)) % 3);
        $hook = '';
        if (($ctx['step'] ?? '') !== '') $hook = 'Your next step, “' . mb_substr((string) $ctx['step'], 0, 80) . '”, gets a lot easier with a crew asking how it went.';
        elseif (($ctx['project'] ?? '') !== '') $hook = 'Bring your work on ' . $ctx['project'] . ' along and get fresh ideas and help with it.';
        elseif (($ctx['track'] ?? '') !== '') $hook = 'Your ' . $ctx['track'] . ' work will move faster with them behind you.';
        elseif ((int) ($ctx['months'] ?? 0) >= 2) $hook = 'After ' . (int) $ctx['months'] . ' months with Afrovanguard, this is a great next step.';
        $hook = $hook !== '' ? ' ' . $hook : '';
        $d = new DateTimeImmutable($day);
        $year = (int) $d->format('Y') + ((int) $d->format('n') === 12 ? 1 : 0);
        if (!$open) {
            $hook .= $fest[1];
            return self::coiGreet($greet, $name, ['short' => 'Every circle open to you is full right now. Ask for your place and we’ll put you in the next free seat.' . ($fest[0] !== '' ? ' 🎉 Start ' . $nextYear . ' in a circle!' : ''), 'cta' => 'Ask for your place', 'subject' => ($fest[0] !== '' ? $fest[0] . ' ' : $name . ', ') . 'Your place in a circle is one tap away',
                'line' => [
                    $name . ', circles are filling fast and the open ones are full right now. Ask for your place today and you’ll be in line for the next seat!' . $hook,
                    $name . ', a Circle of Influence is a small group that meets regularly, pushes each other on their goals and shares opportunities. Ask for your place today so you’re in the next circle that opens!' . $hook,
                    $name . ', ' . ($fest[1] === '' ? 'make ' . $year . ' the year you grow with people beside you. ' : '') . 'the open circles are full, so ask for a place today and we’ll put you in the next seat.' . $hook,
                ][$turn]]);
        }
        /* Prefer circles whose focus matches the member's own goal, project or track; rotate among the best. */
        $about = mb_strtolower(implode(' ', [(string) ($ctx['step'] ?? ''), (string) ($ctx['project'] ?? ''), (string) ($ctx['track'] ?? '')]));
        $score = static function (array $c) use ($about): int {
            $n = 0;
            foreach ((array) ($c['focus'] ?? []) as $f) { $f = mb_strtolower(trim((string) $f)); if ($f !== '' && $about !== '' && str_contains($about, $f)) $n++; }
            return $n;
        };
        $best = max(array_map($score, $open));
        $pool = array_values(array_filter($open, static fn($c) => $score($c) === $best));
        $c = $pool[(int) (sprintf('%u', crc32($day . '|' . $uid)) % count($pool))];
        $focusHit = $best > 0;
        $seats = (int) $c['seats_left'];
        $seatLeft = $seats === 1 ? 'one seat left' : $seats . ' seats left';
        $leadName = trim((string) $c['lead_name']);
        $lead = $leadName !== '' ? self::greetName((int) $c['lead_id'], self::firstName($leadName)) : '';
        $whose = $lead !== '' ? $lead . '’s circle, ' . $c['name'] . ',' : $c['name'];
        $taken = (int) $c['taken'];
        $when = trim((string) $c['meets']) !== '' ? trim((string) $c['meets']) : 'regularly';
        $members = $taken > 0
            ? $taken . ' member' . ($taken === 1 ? '' : 's') . ' meet' . ($taken === 1 ? 's' : '') . ' there ' . $when . ' to cheer each other on, swap contacts and open doors for one another.'
            : ($lead !== '' ? $lead . ' is starting it now' : 'It’s just starting') . ', so you could be one of its founding members. It meets ' . $when . '.';
        /* The short WhatsApp version (ADR 0162): the title line greets; this is one sentence on the circle, the seat, and a closing. */
        $short = ($seats === 1 ? 'There’s one seat left 🪑 in ' : 'There are ' . $seats . ' seats left 🪑 in ') . ($lead !== '' ? $lead . '’s circle, ' . $c['name'] : $c['name']) . '. '
            . ($taken > 0 ? $taken . ' member' . ($taken === 1 ? '' : 's') . ' meet' . ($taken === 1 ? 's' : '') . ' ' . $when . ' to cheer each other on and open doors for one another.'
                          : ($lead !== '' ? $lead . ' is starting it now, so you could be a founding member.' : 'It’s just starting, so you could be a founding member.'))
            . ($sKey === 'new_year' || $sKey === 'christmas' || $sKey === 'year_end' ? ' 🎉 Start ' . $nextYear . ' with them!' : ' ' . ['Come and join them!', 'Grab it before someone else does!', 'Say yes!'][$turn]);
        if ($focusHit) $hook = ' Its focus is close to what you’re working on.' . $hook;
        $hook .= $fest[1];
        return self::coiGreet($greet, $name, ['short' => $short, 'cta' => 'Claim your seat', 'subject' => ($fest[0] !== '' ? $fest[0] . ' A seat in ' : $name . ', a seat in ') . $c['name'] . ' is waiting for you',
            'line' => [
                $name . ', there’s ' . $seatLeft . ' 🪑 in ' . $whose . ' and ' . ($seats === 1 ? 'it has' : 'one has') . ' your name on it. ' . $members . $hook . ' Grab it before someone else does!',
                $name . ', ' . ($fest[1] === '' ? 'plot twist for ' . $year . ': you, in a circle of people who want you to win. ' : '') . $c['name'] . ($lead !== '' ? ', led by ' . $lead . ',' : '') . ' has ' . $seatLeft . ' 🪑. ' . $members . $hook . ' Say yes!',
                'Good news, ' . $name . '! ' . ($lead !== '' ? $lead . '’s circle, ' . $c['name'] . ', has ' : $c['name'] . ' has ') . $seatLeft . ' 🪑, and we think ' . ($seats === 1 ? 'it’s' : 'one is') . ' yours. ' . $members . $hook . ' Come and join the fun!',
            ][$turn]]);
    }

    /** Put the member's opening (birthday week, welcome, missed you) in front, in place of the plain "Name, ". */
    private static function coiGreet(string $greet, string $name, array $inv): array
    {
        /* Without the opening or the name: WhatsApp has both in its title line (ADR 0161). */
        $p = (string) $inv['line'];
        if (str_starts_with($p, 'Good news, ' . $name . '! ')) $p = 'Good news! ' . substr($p, strlen('Good news, ' . $name . '! '));
        elseif (str_starts_with($p, $name . ', ')) { $p = substr($p, strlen($name . ', ')); $p = mb_strtoupper(mb_substr($p, 0, 1)) . mb_substr($p, 1); }
        $inv['plain'] = $p;
        if ($greet === '') return $inv;
        $l = (string) $inv['line'];
        if (str_starts_with($l, 'Good news, ' . $name . '! ')) $l = $greet . ' Good news! ' . substr($l, strlen('Good news, ' . $name . '! '));
        elseif (str_starts_with($l, $name . ', ')) { $rest = substr($l, strlen($name . ', ')); $l = $greet . ' ' . mb_strtoupper(mb_substr($rest, 0, 1)) . mb_substr($rest, 1); }
        else $l = $greet . ' ' . $l;
        $inv['line'] = $l;
        return $inv;
    }

    public const PREF_COI = 'engage.coi_invite';
    /** Where the circle invitation lands: the portal's Circle of Influence page, on its Find a circle tab. */
    public const COI_PAGE = '/portal/#find-a-circle';   // JSON {n, last, since, rest}: the circle invitation's own rhythm (ADR 0162)

    /**
     * Is today an invitation day for this member? (ADR 0162) The same ask every day wears people
     * out, and blocks and reports lower the WhatsApp number's quality for everyone. So:
     *   · at most one invitation every 3 days; the days between carry the affirmation alone;
     *   · a tap on the invitation: a week's break (they have seen the page);
     *   · two taps without joining: 30 days' rest;
     *   · five invitations without that: 21 days' rest, then it starts again;
     *   · joining, or asking to join, ends it (coiInvite returns nothing).
     * Marks the day when it says yes, so a retry the same day gives the same answer.
     */
    public static function coiDue(int $uid, string $day): bool
    {
        $st = json_decode((string) Prefs::get($uid, self::PREF_COI, ''), true);
        $st = is_array($st) ? $st + ['n' => 0, 'last' => '', 'since' => '', 'rest' => ''] : ['n' => 0, 'last' => '', 'since' => '', 'rest' => ''];
        if ($st['last'] === $day) return true;
        if ($st['rest'] !== '' && $day < $st['rest']) return false;
        $plus = static fn(string $d, int $n): string => (new DateTimeImmutable($d))->modify(sprintf('%+d days', $n))->format('Y-m-d');
        $save = static function (array $st) use ($uid): void { Prefs::set($uid, self::PREF_COI, (string) json_encode($st)); };
        $taps = []; 
        try {
            $q = Database::pdo()->prepare("SELECT ref FROM engage_signals WHERE user_id = ? AND kind = 'click' AND ref LIKE 'coi:%'");
            $q->execute([$uid]);
            foreach ($q->fetchAll(PDO::FETCH_COLUMN) ?: [] as $r) { $d = substr((string) $r, 4, 10); if ($d >= (string) $st['since'] && $d <= $day) $taps[] = $d; }
        } catch (Throwable $e) {}
        if (count($taps) >= 2) { $r = $plus(max($taps), 30); $save(['n' => 0, 'last' => '', 'since' => $r, 'rest' => $r]); return $day >= $r ? self::coiDue($uid, $day) : false; }
        if ($taps && max($taps) > $plus($day, -7)) return false;
        if ((int) $st['n'] >= 5) { $r = $plus((string) $st['last'], 21); $save(['n' => 0, 'last' => '', 'since' => $r, 'rest' => $r]); return $day >= $r ? self::coiDue($uid, $day) : false; }
        if ($st['last'] !== '' && $st['last'] > $plus($day, -3)) return false;
        $save(['n' => (int) $st['n'] + 1, 'last' => $day, 'since' => $st['since'] !== '' ? $st['since'] : $day, 'rest' => '']);
        try {
            self::ensure();
            $has = Database::pdo()->prepare('SELECT 1 FROM coi_invites WHERE user_id = ? AND day = ?'); $has->execute([$uid, $day]);
            if (!$has->fetchColumn()) Database::pdo()->prepare('INSERT INTO coi_invites (user_id, day) VALUES (?, ?)')->execute([$uid, $day]);
        } catch (Throwable $e) {}
        return true;
    }

    /** The invitation line alone ('' when there is none). */
    public static function coiNudge(int $uid, string $day = ''): string
    {
        return (string) (self::coiInvite($uid, $day)['line'] ?? '');
    }

    private static function affirmMessage(array $ed, int $uid, string $line = ''): array
    {
        $site = defined('SITE_URL') ? rtrim(SITE_URL, '/') : '';
        $esc = static fn(string $s): string => nl2br(htmlspecialchars($s, ENT_QUOTES, 'UTF-8'));
        $paras = ['<span style="font-family:Georgia,serif;font-size:20px;line-height:1.5;color:#111827">' . $esc($ed['body']) . '</span>'];
        if (($ed['action_line'] ?? '') !== '') $paras[] = $esc($ed['action_line']);
        if ($line !== '') $paras[] = '<em>' . $esc($line) . '</em>';
        /* The COI drive (ADR 0156, 0157): a member in no circle, leading none, is asked every day, by name, to join one that fits them; the link opens the COI page. */
        /* Only on an invitation day (ADR 0162); the other days carry the affirmation alone. */
        $invite = self::coiInvite($uid, (string) $ed['day']);
        if ($invite && !self::coiDue($uid, (string) $ed['day'])) $invite = [];
        $coi = (string) ($invite['line'] ?? '');
        if ($coi !== '') { $paras[] = '<strong>' . $esc($coi) . '</strong>'; $line = trim($line . ($line !== '' ? ' ' : '') . $coi); }
        if ($ed['card_url'] !== '') $paras[] = '<a href="' . htmlspecialchars(str_starts_with($ed['card_url'], '/') ? $site . $ed['card_url'] : $ed['card_url'], ENT_QUOTES, 'UTF-8') . '">Open today’s card to share it</a>';
        return ['title' => $coi !== '' ? (string) $invite['subject'] : 'Today’s affirmation',
            'subject' => $coi !== '' ? (string) $invite['subject'] : 'Today’s affirmation · ' . (new DateTimeImmutable($ed['day']))->format('j F'),
            'text' => $ed['body'] . (($ed['action_line'] ?? '') !== '' ? "\n\n" . $ed['action_line'] : '') . ($line !== '' ? "\n\n" . $line : ''), 'sms' => $ed['body'],
            /* WhatsApp has room for the member's own version, today's action and their line (SMS keeps to the statement). */
            /* With the circle invitation (ADR 0161): the invitation and its link first, the day's affirmation after them; the greeting is in the title line. */
            'wa' => $coi !== '' ? (string) $invite['short']
                : trim($ed['body'] . (($ed['action_line'] ?? '') !== '' ? ' ' . $ed['action_line'] : '') . ($line !== '' ? ' ' . $line : '')),
            /* Split (ADR 0162): on an invitation day WhatsApp carries the invitation alone; the affirmation is on Today and in the email. */
            'wa_after' => '', 'paras' => $paras, 'url' => $coi !== '' ? self::trackUrl($uid, 'coi', $ed['day'], $site . self::COI_PAGE) : self::trackUrl($uid, 'affirm', $ed['day'], $site . '/portal/'), 'cta' => $coi !== '' ? (string) $invite['cta'] : 'Open Today', 'wa_cta' => $coi !== '' ? '👉 ' . $invite['cta'] . ':' : '', 'wa_button' => $coi !== '' && ($invite['cta'] ?? '') === 'Claim your seat',
            'season' => (string) (EngageLibrary::season($ed['day'])['key'] ?? ''),
            'unsub_url' => self::stopUrl($uid, 'affirm'), 'preheader' => mb_substr($ed['body'], 0, 110), 'portal' => false,
            'wa_daily' => true];   /* on WhatsApp every day, outside the weekly cap (ADR 0155) */
    }

    private static function digestMessage(array $d, int $uid, string $line = ''): array
    {
        $site = defined('SITE_URL') ? rtrim(SITE_URL, '/') : '';
        $esc = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $paras = array_map(static fn($p) => nl2br($esc($p)), array_values(array_filter(array_map('trim', explode("\n\n", $d['intro'])))));
        $plain = [$d['intro']];
        foreach ($d['sections'] as $s) {
            $li = '';
            foreach ($s['items'] as $it) {
                $li .= '<br>· <a href="' . $esc((string) $it['url']) . '">' . $esc((string) $it['title']) . '</a>' . ((string) $it['note'] !== '' ? ' · ' . $esc((string) $it['note']) : '');
                $plain[] = '· ' . $it['title'];
            }
            $paras[] = '<strong>' . $esc((string) $s['heading']) . '</strong>' . $li;
        }
        $first = trim((string) (array_values(array_filter(array_map('trim', explode("\n", $d['intro']))))[0] ?? ''));
        if ($line !== '') { array_splice($paras, 1, 0, ['<em>' . $esc($line) . '</em>']); $plain[] = $line; }
        return ['title' => $d['subject'], 'subject' => $d['subject'], 'text' => mb_substr(implode("\n", $plain), 0, 600),
            'sms' => $d['subject'] . ': ' . $first, 'paras' => $paras, 'url' => self::trackUrl($uid, 'digest', $d['week'], $site . '/portal/'), 'cta' => 'Open your portal',
            'season' => (string) (EngageLibrary::season($d['week'])['key'] ?? ''),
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

    /** A gentle "we miss you" for a member who has gone quiet: from the library, with one true line about them. */
    private static function winbackMessage(int $step, int $uid, array $ctx): array
    {
        $site = defined('SITE_URL') ? rtrim(SITE_URL, '/') : '';
        $lines = EngageLibrary::lib()['welcome_back'];
        [$title, $text] = $lines[($step - 1) % count($lines)];
        $title = EngagePersonal::render($title, $ctx); $text = EngagePersonal::render($text, $ctx);
        $line = EngagePersonal::line($ctx, 'winback');
        $esc = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        return ['title' => $title, 'subject' => $title, 'text' => $text . ($line !== '' ? ' ' . $line : ''), 'sms' => $title . '. ' . $text,
            'paras' => array_values(array_filter([$esc($text), $line !== '' ? '<em>' . $esc($line) . '</em>' : ''])),
            'url' => self::trackUrl($uid, 'winback', 'w' . $step, $site . '/portal/'), 'cta' => 'Open Today',
            'unsub_url' => self::stopUrl($uid, 'email'), 'preheader' => $text, 'portal' => true];
    }

    /** How often the affirmation goes on email/SMS/WhatsApp at this cadence: daily, thrice (Mon, Wed, Fri) or weekly (Mon). */
    public static function cadenceDay(string $cadence, DateTimeImmutable $local): bool
    {
        return match ($cadence) {
            'thrice' => in_array($local->format('D'), ['Mon', 'Wed', 'Fri'], true),
            'weekly' => $local->format('D') === 'Mon',
            'monthly' => $local->format('D') === 'Mon' && (int) $local->format('j') <= 7,
            default => true,
        };
    }

    /** The first day of a member's onboarding, as Y-m-d: when they joined (MemberRoster::joined: the recorded date, else the year in their ID, else the account). */
    private static function startDay(array $m): string
    {
        return MemberRoster::joined((int) ($m['id'] ?? 0), $m)['date'];
    }

    /**
     * One cron tick: fix today's edition, send what is due, build the digest, warn the publishers.
     * Members who joined before the series existed are not sent it (engage_onboarding_from).
     */
    public static function cronTick(): array
    {
        self::ensure();
        $out = ['edition' => null, 'affirm' => 0, 'onboarding' => 0, 'digest' => 0, 'broadcast' => 0, 'winback' => 0, 'birthday' => 0, 'digest_built' => false, 'warned' => 0, 'levels' => null];
        $hq = self::at(self::HQ_TZ);
        $today = $hq->format('Y-m-d');
        $from = (string) Database::metaGet('engage_onboarding_from');
        if ($from === '') { $from = $today; Database::metaSet('engage_onboarding_from', $from); }

        if ($hq->format('H:i') >= self::PUBLISH_AT) { $e = self::edition($today); $out['edition'] = $e ? $e['source'] : 'missing'; }
        /* Friday onwards, next Monday's digest exists as a draft for the team to finish. */
        if (in_array($hq->format('D'), ['Fri', 'Sat', 'Sun'], true)) { $w = self::digestWeek($hq); if (!self::digest($w)) { self::buildDigest($w); $out['digest_built'] = true; } }
        $digest = self::digest(self::digestWeek($hq->format('D') === 'Mon' ? $hq : $hq->modify('last monday')));
        if ($digest && $digest['status'] !== 'approved') $digest = null;

        /* Once a day, each member's engagement level from their signals and activity (EngageLevels). */
        $members = self::members();
        if ((string) Database::metaGet('engage_levels_day') !== $today && $hq->format('H:i') >= '04:00') {
            try { $out['levels'] = EngageLevels::recompute($members); } catch (Throwable $e) { error_log('[engage] levels: ' . $e->getMessage()); }
            /* The people spine (ADR 0060): one membership status from the levels, placements as appointments, the quarterly goal review. */
            try { $out['status'] = MemberStatus::sweep($today)['changed']; } catch (Throwable $e) { error_log('[engage] status: ' . $e->getMessage()); }
            try { $out['placements'] = count(Appointments::syncPlacements(true, 'system:placements')['add']); } catch (Throwable $e) { error_log('[engage] placements: ' . $e->getMessage()); }
            try { $out['appt_reviews'] = Appointments::remindReviews($today); } catch (Throwable $e) { error_log('[engage] appointment reviews: ' . $e->getMessage()); }
            try { $out['aspire_reminded'] = Aspirations::remindReviews($today); } catch (Throwable $e) { error_log('[engage] aspirations: ' . $e->getMessage()); }
            try { $out['goal_steps'] = GoalCoach::nudge($today); } catch (Throwable $e) { error_log('[engage] goal steps: ' . $e->getMessage()); }
            try { $out['goal_quiet'] = GoalCoach::nudgeQuiet($today); } catch (Throwable $e) { error_log('[engage] quiet goals: ' . $e->getMessage()); }
            Database::metaSet('engage_levels_day', $today);
        }
        $broadcasts = EngageBroadcasts::active();
        $bSent = [];
        $out['broadcast'] = 0; $out['winback'] = 0;

        $budget = ['left' => self::BATCH];
        EngageGuard::$emailTick = 0;
        /* Emails the mail server refused before this rule are tried again once it lets us back in. */
        try { $out['email_requeued'] = EngageGuard::requeueSmtp(); } catch (Throwable $e) {}
        /* A send the host killed half-way (the row written, no answer logged) is tried again, once, instead of never. */
        try { $out['orphans_retried'] = self::retryOrphans(); } catch (Throwable $e) { error_log('[engage] orphans: ' . $e->getMessage()); }
        $deadline = self::deadline();
        $out['errors'] = 0;
        foreach ($members as $m) {
            if ($budget['left'] <= 0) { $out['stopped'] = 'batch full: the next run carries on'; break; }
            if (microtime(true) >= $deadline) { $out['stopped'] = 'time: the next run carries on'; break; }
            $uid = (int) $m['id'];
            /* One member's trouble (a bad number, a provider error, odd data) is logged and skipped:
               it must never stop the run for every member after them, tick after tick. */
            try {
            $p = self::prefs($uid);
            $local = self::at($p['tz']);
            $day = $local->format('Y-m-d');
            /* The season's greeting (ADR 0129): EVERY member, on 25 December from 08:00 their time, once a
               year, whatever they chose and even while paused. WhatsApp to a phone; email to a member with
               none, or when WhatsApp is not set up or their number cannot take it; the portal bell for all. */
            if ($local->format('m-d') === self::SEASON_DAY && $local->format('H:i') >= self::BIRTHDAY_AT) {
                $sy = $local->format('Y');
                $sLate = isset(($seasonLate ??= self::lateEmails())[strtolower(trim((string) $m['email']))]);
                $sCh = self::seasonChannels($uid, $sy, (string) $p['phone']);
                if (self::pending('season', $sy, $uid, $sCh)) {
                    /* Someone who has passed: the remembrance, to their family's phone and inbox; no bell. */
                    $sMsg = $sLate ? self::rememberMessage((string) $m['name']) : ['portal' => true] + self::seasonMessage($uid, $sy);
                    $n = self::deliver('season', $sy, $m, ['channels' => array_values(array_diff($sCh, ['portal']))] + $p,
                        $sMsg, $budget, EngageLevels::levelOf($uid), $local, true);
                    $budget['left'] -= $n; $out['season'] = ($out['season'] ?? 0) + $n;
                }
            }
            if (self::paused($p, $day)) continue;
            $level = EngageLevels::levelOf($uid);
            $pol = EngageLevels::policy($level);
            $ctx = null;   // the member's facts, read only when a message needs them
            $context = static function () use (&$ctx, $uid): array { return $ctx ??= EngagePersonal::context($uid); };

            /* Their birthday: a WhatsApp greeting, always, once, from 08:00 in their own time zone (ADR 0109).
               Whatever channels they chose and past the weekly cap: it is one message a year. Not while
               they have paused messages, and never to a number WhatsApp refuses. */
            if ($p['phone'] !== '' && $local->format('H:i') >= self::BIRTHDAY_AT && class_exists('Birthdays') && Birthdays::isOn($uid, $day)
                && self::pending('birthday', $day, $uid, ['whatsapp'])) {
                $n = self::deliver('birthday', $day, $m, ['channels' => ['whatsapp']] + $p, self::birthdayMessage($uid, $day), $budget, $level, $local, true);
                $budget['left'] -= $n; $out['birthday'] = ($out['birthday'] ?? 0) + $n;
            }
            /* The holiday gift reminder (ADR 0137): on GIFT_DAYS, to a member who has not claimed while gifts are
               left. WhatsApp to a phone, email, and the bell; past the weekly cap. */
            $gTime = $local->format('H:i');
            if (self::giftDue($uid, $day, $gTime)) {
                /* WhatsApp and email both (28 December): the site learns only that the provider accepted a
                   WhatsApp, not that Meta delivered it, and Meta drops some marketing messages unseen. */
                $gCh = array_values(array_unique(array_merge(self::seasonChannels($uid, $day, (string) $p['phone'], 'gift'), ['email'])));
                if (self::pending('gift', $day, $uid, $gCh)) {
                    $n = self::deliver('gift', $day, $m, ['channels' => array_values(array_diff($gCh, ['portal']))] + $p, self::giftMessage($uid, $day), $budget, $level, $local, true);
                    $budget['left'] -= $n; $out['gift'] = ($out['gift'] ?? 0) + $n;
                }
            }
            /* The affirmation: at their time, the edition of their day (never one Lagos has not published yet).
               It goes on WhatsApp every day to every member who has WhatsApp (ADR 0155). Members who have gone quiet
               get it less often by email and SMS; it is on Today every day. */
            $affCadence = self::cadenceDay((string) $pol['affirm'], $local);
            $affCh = $affCadence ? $p['channels'] : array_values(array_intersect($p['channels'], ['whatsapp']));
            if ($p['affirm'] && $affCh && $local->format('H:i') >= $p['affirm_at']) {
                $edDay = min($day, $today);
                if ($edDay < $today || $hq->format('H:i') >= self::PUBLISH_AT) {
                    $ed = self::edition($edDay, $edDay === $today);
                    if ($ed && ($ed['published_at'] ?? '') !== '' && self::pending('affirm', $edDay, $uid, $affCh)) {
                        $n = self::deliver('affirm', $edDay, $m, ['channels' => $affCh] + $p, self::affirmMessage(class_exists('Alignment') ? Alignment::forSend($ed, $uid) : $ed, $uid, EngagePersonal::line($context(), 'affirm')), $budget, $level, $local, false);
                        $budget['left'] -= $n; $out['affirm'] += $n;
                    }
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
                    $n = self::deliver('onboard', 'd' . $step[0], $m, $p, self::onboardMessage($step, $uid), $budget, $level, $local, true);
                    $budget['left'] -= $n; $out['onboarding'] += $n;
                    break;   // one step per tick per member: never three welcome emails in one minute
                }
            }
            /* The digest: Monday from DIGEST_AT in their time zone, once approved; monthly (first Monday) for quiet members. */
            if ($digest && $p['digest'] && $local->format('D') === self::DIGEST_DAY && $local->format('H:i') >= self::DIGEST_AT && $day === $digest['week']
                && self::cadenceDay((string) $pol['digest'], $local) && self::pending('digest', $digest['week'], $uid, array_merge(['portal'], $p['channels']))) {
                $n = self::deliver('digest', $digest['week'], $m, $p, self::digestMessage($digest, $uid, EngagePersonal::line($context(), 'digest')), $budget, $level, $local, true);
                $budget['left'] -= $n; $out['digest'] += $n;
            }
            /* Win-back: two gentle notes, a fortnight apart, to a member who has gone quiet. Nobody is ever cut off. */
            if (!empty($pol['winback']) && $local->format('H:i') >= '10:00') {
                $w1 = self::sendRow('winback', 'w1', $uid, 'portal');
                $step = !$w1 ? 1 : 0;
                if ($w1 && !self::sendRow('winback', 'w2', $uid, 'portal')) {
                    $st = Database::pdo()->prepare("SELECT sent_at FROM engage_sends WHERE kind = 'winback' AND ref = 'w1' AND user_id = ? AND channel = 'portal'"); $st->execute([$uid]);
                    if ((string) $st->fetchColumn() <= gmdate('Y-m-d H:i:s', self::nowTs() - 14 * 86400)) $step = 2;
                }
                if ($step && self::pending('winback', 'w' . $step, $uid, array_merge(['portal'], $p['channels']))) {
                    $n = self::deliver('winback', 'w' . $step, $m, $p, self::winbackMessage($step, $uid, $context()), $budget, $level, $local, true);
                    $budget['left'] -= $n; $out['winback'] += $n;
                }
            }
            /* Broadcasts the team approved for a list this member is on. */
            foreach ($broadcasts as $b) {
                if ($budget['left'] <= 0) break;
                if (!isset($b['ids'][$uid]) || !EngageBroadcasts::dueFor($b, $local, $hq, EngageSmart::sendAt($b, $uid, $local->getTimezone()))) continue;
                $bCh = array_values(array_intersect(array_merge(['portal'], $p['channels']), $b['channels']));
                $todo = self::todo('bcast', (string) $b['id'], $uid, $bCh);
                if (!$todo || !self::couldGo($todo, $p, $local)) continue;
                /* After a campaign's first message: a member who already did what it asked gets no more of it. */
                if (empty($b['first']) && EngageSmart::acted((int) $b['campaign_id'], $uid, (string) $b['exit_on'], (string) $b['since'])) {
                    EngageSmart::skipActed((int) $b['id'], $uid, $bCh);
                    continue;
                }
                /* The member's AI-written copy is made once and kept with their portal copy, never asked for again. */
                $b['ai_cache'] = self::aiCopy((string) $b['id'], $uid);
                $bm = EngageBroadcasts::message($b, $uid, $context(), $p);
                $n = self::deliver('bcast', (string) $b['id'], $m, $p, $bm, $budget, $level, $local, true);
                if (($bm['ai'] ?? '') !== '' && $b['ai_cache'] === '') self::keepAiCopy((string) $b['id'], $uid, (string) $bm['ai']);
                $budget['left'] -= $n; $out['broadcast'] += $n; $bSent[$b['id']] = ($bSent[$b['id']] ?? 0) + $n;
            }
            } catch (Throwable $e) {
                $out['errors']++;
                error_log('[engage] member ' . $uid . ': ' . $e->getMessage());
            }
        }
        EngageBroadcasts::settle($bSent);
        /* The season's greeting also reaches the team directory's people with no member account (ADR 0129):
           after the members, so they never wait behind the directory. */
        try { $out['season_team'] = self::seasonTeam($hq, $members, $budget); } catch (Throwable $e) { error_log('[engage] season team: ' . $e->getMessage()); }
        /* WhatsApp for People-page members with no account (ADR 0166): the affirmation and their birthday. */
        try { if (class_exists('EngageContacts')) $out['contacts'] = EngageContacts::run($hq, $budget); } catch (Throwable $e) { error_log('[engage] contacts: ' . $e->getMessage()); }
        try { $out['gift_report'] = self::giftReport($hq, $budget); } catch (Throwable $e) { error_log('[engage] gift report: ' . $e->getMessage()); }
        if ($digest && $out['digest'] > 0 && $digest['sent_at'] === '') Database::pdo()->prepare('UPDATE engage_digests SET sent_at = ? WHERE id = ?')->execute([self::stamp(), $digest['id']]);
        if ($digest && $digest['status'] === 'approved') {
            /* "sent" once Monday has passed in every time zone (Lagos is a day on by then). */
            if ($today > (new DateTimeImmutable($digest['week']))->modify('+1 day')->format('Y-m-d')) {
                $up = Database::pdo()->prepare("UPDATE engage_digests SET status = 'sent' WHERE id = ? AND status = 'approved'");
                $up->execute([$digest['id']]);
                if ($up->rowCount() > 0 && class_exists('Webhooks')) {
                    $st = Database::pdo()->prepare("SELECT COUNT(DISTINCT user_id) FROM engage_sends WHERE kind = 'digest' AND ref = ? AND ok = 1"); $st->execute([$digest['week']]);
                    try { Webhooks::dispatch('engage.digest.sent', ['digest_id' => (int) $digest['id'], 'week' => (string) $digest['week'], 'subject' => (string) $digest['subject'], 'recipients' => (int) $st->fetchColumn(), 'sent_at' => (string) ($digest['sent_at'] ?: self::stamp())]); } catch (Throwable $e) {}
                }
            }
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
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $by[] = ['kind' => (string) $r['kind'], 'channel' => (string) $r['channel'], 'sent' => (int) $r['ok'], 'failed' => (int) $r['n'] - (int) $r['ok'], 'why' => ''];
        /* Each row's commonest failure, in words, beside its count (ADR 0168): the reason is where staff look. */
        $st = $db->prepare('SELECT kind, channel, error, code, COUNT(*) AS n FROM engage_sends WHERE ok = 0 AND sent_at >= ? GROUP BY kind, channel, error, code ORDER BY n DESC');
        $st->execute([$since . ' 00:00:00']);
        $why = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $k = $r['kind'] . '|' . $r['channel'];
            if (isset($why[$k])) continue;
            $mean = (string) $r['code'] !== '' ? EngageChannels::waCodeMeaning((string) $r['code']) : '';
            $why[$k] = trim(($r['code'] !== '' ? $r['code'] . ': ' : '') . ($mean !== '' ? $mean . ' (' . mb_substr((string) $r['error'], 0, 120) . ')' : mb_substr((string) $r['error'], 0, 200)));
        }
        foreach ($by as &$b) $b['why'] = $why[$b['kind'] . '|' . $b['channel']] ?? '';
        unset($b);
        $st = $db->prepare('SELECT channel, error, COUNT(*) AS n FROM engage_sends WHERE ok = 0 AND sent_at >= ? GROUP BY channel, error ORDER BY n DESC LIMIT 5');
        $st->execute([$since . ' 00:00:00']);
        return ['days' => $days, 'editions' => $editions, 'reliability' => $days ? round($editions / $days * 100) : 0, 'reserve_days' => $reserveDays,
            'sends' => $by, 'top_errors' => $st->fetchAll(PDO::FETCH_ASSOC)];
    }
}
