<?php
/**
 * lib/GateAttendance.php — members' attendance at the CACENTRE gate.
 *
 * The gate (a Cloudflare Worker at CACENTRE's door) keeps a log of who came
 * in and when, judged against the desk's calendar, and sends each passage to
 * whoever issued the card. For Afrovanguard's members that is this site:
 * integrations/cacentre-gate.php hands the passages to report() here, and
 * this is where they turn into a member's register, for the member to see
 * and for NGV staff to act on.
 *
 * ── WHAT THIS REPLACES ──────────────────────────────────────────────────────
 * Two Google Apps Script systems ("CACENTRE Attendance" v3 and "AFROVANGUARD
 * Attendance" v5) kept NGV attendance in a spreadsheet: a 7:00 resumption,
 * Monday to Friday, X-NGV-YY-NNNN ID cards, a late fine, an absence fine,
 * check-in refused for fines more than fourteen days unpaid, excused days and
 * a punctuality grade. Those rules carry over — but as AvRules, so leadership
 * sets them, and with every one that costs money OFF until somebody sets a
 * figure. Fines post to the NGV ledger (lib/NgvLedger.php) like any other,
 * where staff can see, waive and void them.
 *
 * What does NOT carry over is the spreadsheet's trust model: anybody could
 * check anybody in by typing their ID, and the admin screens were open to
 * the internet. Here a passage arrives only from the gate, signed.
 *
 * ── WHO IS EXPECTED ─────────────────────────────────────────────────────────
 * Any member may come through the gate, and every passage is recorded. Only
 * active NGV participants are EXPECTED: only they are marked absent, and
 * only they can be fined, because only they have an account to fine.
 */
declare(strict_types=1);

final class GateAttendance
{
    public const STATUSES = ['present', 'late', 'absent', 'excused'];
    /** A printed NGV member ID card, as the spreadsheet days issued them. */
    public const CARD_PATTERN = '/^[A-Z]-NGV-\d{2}-\d{4}$/';
    private const SWEPT_META = 'gate_absent_swept_through';
    private const SWEEP_MAX_DAYS = 14;

    /**
     * The attendance settings, in the order somebody actually sets them up:
     * when people are expected, when they count as late, what an absence is,
     * then what it all costs and earns. One list, read by the Studio's
     * Attendance screen; every Attendance rule must be in exactly one group
     * (tests/attendance-settings.test.php). `who` is the least role that may
     * change the group: times and days are an office's; money and points are
     * the organisation's rules, a Super Admin's, as all rules were before.
     */
    public const SETTING_GROUPS = [
        ['key' => 'when', 'title' => 'When people are expected', 'who' => 'admin', 'rules' => ['gate.programme_days', 'gate.holidays']],
        ['key' => 'late', 'title' => 'Lateness', 'who' => 'admin', 'rules' => ['gate.lateness_on', 'gate.resumption_ngv', 'gate.resumption_member', 'gate.grace_minutes']],
        ['key' => 'absent', 'title' => 'Absence', 'who' => 'admin', 'rules' => ['gate.mark_absent']],
        ['key' => 'fines', 'title' => 'Fines and the gate pass', 'who' => 'superadmin', 'rules' => ['gate.late_fine', 'gate.late_fine_probation', 'gate.absent_fine', 'gate.block_overdue_days', 'gate.fine_phone_signin', 'gate.probation_levels']],
        ['key' => 'points', 'title' => 'Points', 'who' => 'superadmin', 'rules' => ['gate.points_on_time', 'gate.points_streak3', 'gate.points_streak5', 'gate.points_perfect_week', 'gate.points_birthday']],
    ];

    /** The rules a role may change from the Attendance screen. */
    public static function settableBy(string $role): array
    {
        $rank = AdminRoles::RANK[$role] ?? 0; $out = [];
        foreach (self::SETTING_GROUPS as $g) if ($rank >= (AdminRoles::RANK[$g['who']] ?? 99)) $out = array_merge($out, $g['rules']);
        return $out;
    }

    /** The settings screen: each group with its rules as the Rules screen describes them, and whether this role may change it. */
    public static function settingsFor(string $role): array
    {
        $byKey = [];
        foreach ((AvRules::describe()['groups'] ?? []) as $rows) foreach ((array) $rows as $r) if (is_array($r) && isset($r['key'])) $byKey[$r['key']] = $r;
        $rank = AdminRoles::RANK[$role] ?? 0; $out = [];
        foreach (self::SETTING_GROUPS as $g) {
            $out[] = ['key' => $g['key'], 'title' => $g['title'], 'editable' => $rank >= (AdminRoles::RANK[$g['who']] ?? 99), 'who' => $g['who'],
                      'rules' => array_values(array_filter(array_map(static fn($k) => $byKey[$k] ?? null, $g['rules'])))];
        }
        return $out;
    }

    private static bool $ready = false;

    public static function ensure(): void
    {
        if (self::$ready) return; self::$ready = true;
        $pdo = Database::pdo();
        Database::execSchema($pdo, "CREATE TABLE IF NOT EXISTS gate_attendance (
            id           INTEGER PRIMARY KEY AUTOINCREMENT,
            member_id    INTEGER NOT NULL,
            day          VARCHAR(10) NOT NULL,
            status       VARCHAR(10) NOT NULL DEFAULT 'present',
            late_minutes INTEGER NOT NULL DEFAULT 0,
            in_at        VARCHAR(32) NOT NULL DEFAULT '',
            out_at       VARCHAR(32) NOT NULL DEFAULT '',
            centre       VARCHAR(60) NOT NULL DEFAULT '',
            desk         VARCHAR(40) NOT NULL DEFAULT '',
            method       VARCHAR(16) NOT NULL DEFAULT '',
            gate_in_id   VARCHAR(64) NOT NULL DEFAULT '',
            gate_out_id  VARCHAR(64) NOT NULL DEFAULT '',
            fine_id      INTEGER NOT NULL DEFAULT 0,
            note         VARCHAR(255) NOT NULL DEFAULT '',
            created_at   VARCHAR(32) NOT NULL DEFAULT '',
            updated_at   VARCHAR(32) NOT NULL DEFAULT ''
        )");
        /* Somebody the gate turned away, by day: the sweep does not then fine
           them for not being there (markDay). */
        Database::execSchema($pdo, "CREATE TABLE IF NOT EXISTS gate_refusals (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            member_id  INTEGER NOT NULL,
            day        VARCHAR(10) NOT NULL,
            reason     VARCHAR(255) NOT NULL DEFAULT '',
            created_at VARCHAR(32) NOT NULL DEFAULT ''
        )");
        Database::ensureIndex($pdo, 'idx_gate_refusal_day', 'gate_refusals', 'member_id, day', true);
        Database::execSchema($pdo, "CREATE TABLE IF NOT EXISTS gate_member_cards (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            member_id  INTEGER NOT NULL,
            code       VARCHAR(20) NOT NULL,
            status     VARCHAR(10) NOT NULL DEFAULT 'active',
            issued_by  INTEGER NOT NULL DEFAULT 0,
            created_at VARCHAR(32) NOT NULL DEFAULT ''
        )");
        /* One row per day away, so the sweep and the unique index keep asking
           one question of one day. A leave of several days is those rows
           sharing a leave_key — asked for, shown and decided as one. */
        $excusesDdl = "CREATE TABLE IF NOT EXISTS gate_excuses (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            member_id   INTEGER NOT NULL,
            day         VARCHAR(10) NOT NULL,
            reason      VARCHAR(300) NOT NULL DEFAULT '',
            status      VARCHAR(10) NOT NULL DEFAULT 'pending',
            decided_by  INTEGER NOT NULL DEFAULT 0,
            decided_at  VARCHAR(32) NOT NULL DEFAULT '',
            outcome     VARCHAR(300) NOT NULL DEFAULT '',
            created_at  VARCHAR(32) NOT NULL DEFAULT '',
            leave_key   VARCHAR(40) NOT NULL DEFAULT '',
            kind        VARCHAR(12) NOT NULL DEFAULT 'personal',
            terms       VARCHAR(12) NOT NULL DEFAULT '',
            terms_note  VARCHAR(300) NOT NULL DEFAULT '',
            institution VARCHAR(160) NOT NULL DEFAULT '',
            evidence    VARCHAR(300) NOT NULL DEFAULT ''
        )";
        Database::execSchema($pdo, $excusesDdl);
        /* A table made before leave had a duration has no leave_key yet. */
        Database::syncTablesFromDdl($pdo, $excusesDdl . ';', null, 'gate');
        Database::execSchema($pdo, "CREATE TABLE IF NOT EXISTS gate_probation (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            member_id  INTEGER NOT NULL,
            since      VARCHAR(10) NOT NULL DEFAULT '',
            until      VARCHAR(10) NOT NULL DEFAULT '',
            reason     VARCHAR(300) NOT NULL DEFAULT '',
            status     VARCHAR(10) NOT NULL DEFAULT 'active',
            set_by     INTEGER NOT NULL DEFAULT 0,
            lifted_by  INTEGER NOT NULL DEFAULT 0,
            created_at VARCHAR(32) NOT NULL DEFAULT ''
        )");
        /* A day the gate clearly failed (docs/enforcement.md, phase 1): held, not
           marked, until a person says it counts or closes it. */
        Database::execSchema($pdo, "CREATE TABLE IF NOT EXISTS gate_held_days (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            day         VARCHAR(10) NOT NULL,
            expected    INTEGER NOT NULL DEFAULT 0,
            seen        INTEGER NOT NULL DEFAULT 0,
            status      VARCHAR(10) NOT NULL DEFAULT 'held',
            decided_by  INTEGER NOT NULL DEFAULT 0,
            decided_at  VARCHAR(32) NOT NULL DEFAULT '',
            note        VARCHAR(300) NOT NULL DEFAULT '',
            created_at  VARCHAR(32) NOT NULL DEFAULT ''
        )");
        Database::execSchema($pdo, "CREATE TABLE IF NOT EXISTS gate_points (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            member_id  INTEGER NOT NULL,
            day        VARCHAR(10) NOT NULL,
            period     VARCHAR(40) NOT NULL,
            points     INTEGER NOT NULL DEFAULT 0,
            note       VARCHAR(160) NOT NULL DEFAULT '',
            created_at VARCHAR(32) NOT NULL DEFAULT ''
        )");
        /* The register's one-row-per-member-per-day is the database's promise,
           not the code's: a passage delivered twice, or two desks racing, can
           only ever land on the same row. */
        foreach (['CREATE UNIQUE INDEX IF NOT EXISTS idx_gate_att_day ON gate_attendance(member_id, day)',
                  'CREATE INDEX IF NOT EXISTS idx_gate_att_on ON gate_attendance(day)',
                  'CREATE UNIQUE INDEX IF NOT EXISTS idx_gate_card_code ON gate_member_cards(code)',
                  'CREATE INDEX IF NOT EXISTS idx_gate_card_member ON gate_member_cards(member_id)',
                  'CREATE UNIQUE INDEX IF NOT EXISTS idx_gate_excuse_day ON gate_excuses(member_id, day)',
                  /* An award is once per period — a day, a run, a week — however
                     often the passage that earned it is delivered. */
                  'CREATE UNIQUE INDEX IF NOT EXISTS idx_gate_points_once ON gate_points(member_id, period)',
                  'CREATE INDEX IF NOT EXISTS idx_gate_points_day ON gate_points(day)',
                  'CREATE INDEX IF NOT EXISTS idx_gate_probation_member ON gate_probation(member_id)',
                  'CREATE UNIQUE INDEX IF NOT EXISTS idx_gate_held_day ON gate_held_days(day)'] as $ix) {
            try { $pdo->exec($ix); } catch (Throwable $e) { /* already there */ }
        }
    }

    private static function now(): string { return gmdate('Y-m-d\TH:i:s\Z'); }
    /** Tests pin "today" so a check written about fixed days keeps passing as the calendar moves on. */
    public static ?string $todayForTests = null;
    private static function today(): string { return self::$todayForTests ?? (function_exists('av_today_tz') ? av_today_tz() : date('Y-m-d')); }
    private static function rule(string $k, $fallback)
    {
        try { return class_exists('AvRules') ? AvRules::get($k) : $fallback; } catch (Throwable $e) { return $fallback; }
    }
    public static function lateFine(): int       { return max(0, (int) self::rule('gate.late_fine', 0)); }
    public static function absentFine(): int     { return max(0, (int) self::rule('gate.absent_fine', 0)); }
    public static function lateFineProbation(): int { return max(0, (int) self::rule('gate.late_fine_probation', 0)); }
    public static function finesPhoneSignin(): bool { return (bool) self::rule('gate.fine_phone_signin', false); }
    /** @return string[] level codes */
    public static function probationLevels(): array
    {
        $v = self::rule('gate.probation_levels', 'none');
        $list = is_array($v) ? $v : explode(',', (string) $v);
        /* "none" rather than empty: an empty rule reads as unset, and falls back to the default. */
        return array_values(array_filter(array_map(static fn($l) => strtoupper(trim((string) $l)), $list), static fn($l) => $l !== '' && $l !== 'NONE'));
    }
    /** @return array{on_time:int, streak3:int, streak5:int, week:int, birthday:int} */
    public static function pointRules(): array
    {
        return ['on_time' => max(0, (int) self::rule('gate.points_on_time', 5)), 'streak3' => max(0, (int) self::rule('gate.points_streak3', 15)),
                'streak5' => max(0, (int) self::rule('gate.points_streak5', 30)), 'week' => max(0, (int) self::rule('gate.points_perfect_week', 30)),
                'birthday' => max(0, (int) self::rule('gate.points_birthday', 50))];
    }
    public static function marksAbsent(): bool   { return (bool) self::rule('gate.mark_absent', false); }
    public static function latenessOn(): bool    { return (bool) self::rule('gate.lateness_on', true); }
    public static function graceMinutes(): int   { return max(0, min(180, (int) self::rule('gate.grace_minutes', 10))); }
    private static function hhmm(string $k, string $fallback): string
    {
        $v = (string) self::rule($k, $fallback);
        return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v) ? $v : $fallback;
    }
    /** @return array{ngv:string, member:string} */
    public static function resumptionTimes(): array
    {
        return ['ngv' => self::hhmm('gate.resumption_ngv', '07:00'), 'member' => self::hhmm('gate.resumption_member', '09:00')];
    }

    /**
     * Afrovanguard's own rule for when this member is late today, for the gate
     * to judge the scan by — so the desk says what Afrovanguard will record,
     * not what the location's hours would say. The same contract NGG answers
     * (gate_person_punctuality): null means no lateness for them today
     * (lateness off, or not one of their programme days), and they are shown
     * in, on time.
     *
     * @return array{resumption:string, grace_minutes:int}|null
     */
    public static function punctualityFor(array $u, ?string $day = null): ?array
    {
        if (!self::latenessOn()) return null;
        $mid = (int) ($u['id'] ?? 0);
        $day = $day ?? self::today();
        /* A day their centre meets (or the portal's programme days, for a centre with no calendar), never a holiday. */
        if (!self::isProgrammeDayFor($mid, $day)) return null;
        $t = self::resumptionTimes();
        return ['resumption' => self::expected($mid) ? $t['ngv'] : $t['member'], 'grace_minutes' => self::graceMinutes()];
    }
    public static function blockOverdueDays(): int { return max(0, (int) self::rule('gate.block_overdue_days', 0)); }
    /** @return string[] three-letter days */
    public static function programmeDays(): array
    {
        $v = self::rule('gate.programme_days', 'mon,tue,wed,thu,fri');
        $list = is_array($v) ? $v : explode(',', (string) $v);
        return array_values(array_filter(array_map(static fn($d) => strtolower(trim((string) $d)), $list)));
    }
    /** @return string[] YYYY-MM-DD */
    public static function holidays(): array
    {
        $v = self::rule('gate.holidays', '');
        $list = is_array($v) ? $v : explode(',', (string) $v);
        return array_values(array_filter(array_map('trim', $list), static fn($d) => (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)));
    }
    public static function isProgrammeDay(string $day): bool
    {
        $t = strtotime($day . 'T12:00:00Z');
        if ($t === false) return false;
        return in_array(strtolower(gmdate('D', $t)), self::programmeDays(), true) && !in_array($day, self::holidays(), true);
    }

    /** @var array<int,string> member id => centre, for one request */
    private static array $centreOf = [];

    /**
     * A programme day for THIS member: by their centre's calendar from
     * CACENTRE — the days that location meets, inside the terms it runs, not
     * on its holidays — and never on one of the portal's own holidays. A
     * member at no centre, or at one with no calendar, keeps the portal's
     * days (isProgrammeDay). So a member at a location that meets on
     * Saturdays is never marked absent on a Friday, nor out of term.
     */
    public static function isProgrammeDayFor(int $memberId, string $day): bool
    {
        if (in_array($day, self::holidays(), true)) return false;
        $cal = class_exists('Centres') ? Centres::calendarFor(self::centreOf($memberId)) : null;
        return $cal ? self::meetsOn($cal, $day) : self::isProgrammeDay($day);
    }

    /** Does a CACENTRE location's calendar meet on $day? */
    public static function meetsOn(array $cal, string $day): bool
    {
        $t = strtotime($day . 'T12:00:00Z');
        if ($t === false) return false;
        if (!in_array((int) gmdate('N', $t), array_map('intval', (array) ($cal['weekdays'] ?? [])), true)) return false;
        if (in_array($day, (array) ($cal['holidays'] ?? []), true)) return false;
        $terms = (array) ($cal['terms'] ?? []);
        if ($terms) {
            foreach ($terms as $tm) if ($day >= (string) ($tm['start'] ?? '9') && $day <= (string) ($tm['end'] ?? '0')) return true;
            return false;
        }
        if ((string) ($cal['term_start'] ?? '') !== '' && $day < (string) $cal['term_start']) return false;
        if ((string) ($cal['term_end'] ?? '') !== '' && $day > (string) $cal['term_end']) return false;
        return true;
    }

    /** A member's centre, read once per request — the sweep asks for every member on every day. */
    private static function centreOf(int $memberId): string
    {
        if (!array_key_exists($memberId, self::$centreOf)) {
            if (!self::$centreOf) {
                try { foreach (Database::pdo()->query("SELECT user_id, centre FROM member_profiles WHERE centre <> ''")->fetchAll() as $r) self::$centreOf[(int) $r['user_id']] = (string) $r['centre']; }
                catch (Throwable $e) { /* no profiles table: nobody has a centre */ }
            }
            self::$centreOf[$memberId] = self::$centreOf[$memberId] ?? '';
        }
        return self::$centreOf[$memberId];
    }

    /** For tests, and after a member's centre changes in the same request. */
    public static function forgetCentres(): void { self::$centreOf = []; }

    /* ══ Who somebody is, to the gate ═══════════════════════════════════════ */

    private static function user(int $id): ?array
    {
        if ($id <= 0) return null;
        $st = Database::pdo()->prepare('SELECT id, name, email, role, status FROM lms_users WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch() ?: null;
    }

    private static function participant(int $memberId): ?array
    {
        if (!class_exists('NgvDb')) return null;
        try {
            $st = NgvDb::pdo()->prepare('SELECT * FROM ngv_participants WHERE member_id = ?');
            $st->execute([$memberId]);
            return $st->fetch() ?: null;
        } catch (Throwable $e) { return null; }
    }

    /** An active NGV participant: expected on programme days, and finable. */
    public static function expected(int $memberId): bool
    {
        $p = self::participant($memberId);
        return $p !== null && (string) $p['status'] === 'active';
    }

    /**
     * Why this member may not come in through the gate, in words for the
     * person at the desk — or null when they may.
     */
    public static function whyNot(?array $u): ?string
    {
        if (!$u) return 'Not an Afrovanguard member.';
        if ((string) ($u['status'] ?? 'active') !== 'active') return 'This account is suspended. Ask at the office.';
        if (class_exists('GatePass') && !GatePass::roleAllowed($u)) {
            return 'Gate passes are for Afrovanguard members.';
        }
        /* A confirmed Quest suspension bites at the gate and the gate pass
           (docs/enforcement.md, phase 3), not only on the week's points. Held
           while it is under appeal, like everything else. */
        if (($until = self::questSuspendedUntil((int) $u['id'])) !== '') {
            return 'Suspended from the Quest until ' . date('j M', (int) strtotime($until . 'T12:00:00')) . '. Your portal says why, and how to appeal.';
        }
        $overdue = self::overdueFine((int) $u['id']);
        if ($overdue > 0) {
            return 'A fine of ₦' . number_format($overdue) . ' has been unpaid for more than ' . self::blockOverdueDays() . ' days. Settle it with the NGV office to come in.';
        }
        return null;
    }

    /** The last day (a Sunday) of a Quest suspension in force this week, or ''. */
    public static function questSuspendedUntil(int $memberId): string
    {
        if (!class_exists('QuestLadder') || !class_exists('QuestMoney')) return '';
        $week = QuestMoney::weekOf(self::today());
        if (!QuestLadder::suspendedIn($memberId, $week)) return '';
        if (class_exists('Conduct') && Conduct::hasOpenAppeal($memberId)) return '';
        return QuestMoney::weekRange($week)[1];
    }

    /**
     * What the door is told when somebody may not come in: that, and nothing
     * of why (docs/enforcement.md, principle 5). The member reads the reason on
     * their own gate-pass page and portal; the desk sends them to the office.
     */
    public const DOOR_REFUSED = 'Not admitted today. Please see the office.';

    /**
     * How much of this participant's fines is older than the overdue limit
     * and still unpaid. Payments settle the oldest fines first, so whatever is
     * owed beyond the fines raised inside the window is owed on older ones.
     */
    public static function overdueFine(int $memberId): int
    {
        $days = self::blockOverdueDays();
        if ($days <= 0 || !class_exists('NgvLedger') || !self::participant($memberId)) return 0;
        /* An appeal that could change what is owed holds the consequence until it
           is heard — as the Quest overdue sweep already does (QuestMoney). */
        if (class_exists('Conduct') && Conduct::hasOpenAppeal($memberId)) return 0;
        try {
            $b = NgvLedger::balance($memberId);
            $due = (int) ($b['chargedBy']['fine'] ?? 0) - (int) ($b['paidBy']['fine'] ?? 0) - (int) ($b['unallocated'] ?? 0);
            /* A fine whose review is waiting to be heard is not enforced; the rest still is. */
            if (class_exists('Sanctions')) $due -= Sanctions::underReview($memberId);
            if ($due <= 0) return 0;
            $cut = gmdate('Y-m-d H:i:s', time() - $days * 86400);
            $recent = 0;
            foreach (NgvLedger::charges($memberId) as $c) {
                if ((string) $c['kind'] !== 'fine') continue;
                $at = str_replace('T', ' ', substr((string) $c['created_at'], 0, 19));
                if ($at > $cut) $recent += (int) $c['amount'];
            }
            return max(0, $due - $recent);
        } catch (Throwable $e) {
            error_log('[gate] overdueFine: ' . $e->getMessage());
            return 0;
        }
    }

    /** What the gate is told about a member: the least a desk needs. */
    public static function personFor(array $u): array
    {
        $why = self::whyNot($u);
        $p = self::participant((int) $u['id']);
        $detail = $p ? trim('NextGen Vanguard' . ((string) $p['track'] !== '' ? ' · ' . $p['track'] : '')) : ucfirst(strtolower((string) $u['role']));
        return ['ref' => (string) (int) $u['id'], 'name' => (string) $u['name'], 'kind' => 'member',
                'status' => $why === null ? 'active' : self::DOOR_REFUSED, 'detail' => $detail,
                /* Always said, so the gate never falls back to the location's hours for an Afrovanguard member. */
                'punctuality' => self::punctualityFor($u)];
    }

    public static function resolveCard(string $code): array
    {
        $code = strtoupper(trim($code));
        if (!preg_match(self::CARD_PATTERN, $code)) return ['ok' => false, 'code' => 'unknown', 'error' => 'That is not an Afrovanguard member card.'];
        self::ensure();
        $st = Database::pdo()->prepare('SELECT member_id, status FROM gate_member_cards WHERE code = ?');
        $st->execute([$code]);
        $c = $st->fetch();
        if (!$c) return ['ok' => false, 'code' => 'unknown', 'error' => 'Afrovanguard has no member card ' . $code . '.'];
        if ((string) $c['status'] !== 'active') return ['ok' => false, 'code' => 'void_card', 'error' => 'Card ' . $code . ' has been replaced. Use the newer card or the gate pass.'];
        $u = self::user((int) $c['member_id']);
        if (!$u) return ['ok' => false, 'code' => 'unknown', 'error' => 'This card’s holder is no longer a member.'];
        return ['ok' => true, 'person' => self::presented($u)];
    }

    public static function resolveRef(string $ref): array
    {
        $u = ctype_digit($ref) ? self::user((int) $ref) : null;
        return $u ? ['ok' => true, 'person' => self::presented($u)] : ['ok' => false, 'code' => 'unknown', 'error' => 'Afrovanguard does not know member ' . $ref . '.'];
    }

    /**
     * Somebody presented a card or pass at the gate. If they were turned away,
     * that is written down for the day, so they are not also fined as absent:
     * the gate kept them out, they did not stay away. (Not on a name search:
     * a search is the desk looking, not the member at the door.)
     */
    private static function presented(array $u): array
    {
        $p = self::personFor($u);
        if ($p['status'] !== 'active' && self::participant((int) $u['id'])) {
            try {
                Database::pdo()->prepare(Database::insertIgnore('gate_refusals', ['member_id', 'day', 'reason', 'created_at']))
                    ->execute([(int) $u['id'], self::today(), mb_substr((string) (self::whyNot($u) ?? ''), 0, 255), self::now()]);
            } catch (Throwable $e) { error_log('[gate] refusal: ' . $e->getMessage()); }
        }
        return $p;
    }

    /** Whether the gate turned this member away on this day. */
    public static function refusedOn(int $memberId, string $day): bool
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT 1 FROM gate_refusals WHERE member_id = ? AND day = ?');
        $st->execute([$memberId, $day]);
        return (bool) $st->fetchColumn();
    }

    /**
     * Why this member was not to come in on this day at all, or ''. A member
     * suspended — their account, or from the Quest that week — was told to
     * stay away; that day is not an absence. (An appeal holds a Quest
     * suspension at the gate, so it holds it here too.)
     */
    private static function suspendedOn(int $memberId, string $day): string
    {
        /* As it stood ON THAT DAY, not now: the sweep, a held day counted later
           and a declined excuse can all reach a day long after it. An account
           suspension is a case (Sanctions), so its dates say when it was in
           force; one suspended outside any case (a directory sync) is read from
           the account as it is, there being nothing else to go by. */
        if (class_exists('Sanctions')) {
            Sanctions::ensure();
            $st = Database::pdo()->prepare("SELECT status, interim, appeal_status, created_at, decided_at, heard_at FROM av_sanctions WHERE kind = 'account_suspension' AND subject_id = ?");
            $st->execute([$memberId]);
            $cases = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
            foreach ($cases as $c) {
                /* In force from when it took effect: at once if interim, else on confirmation. */
                if ((int) $c['interim'] === 1) $from = substr((string) $c['created_at'], 0, 10);
                elseif ((string) $c['status'] === 'confirmed') $from = substr((string) $c['decided_at'], 0, 10);
                else continue;
                if ($from === '' || $from > $day) continue;
                $ended = '';
                if (in_array((string) $c['status'], ['rejected', 'withdrawn'], true)) $ended = substr((string) $c['decided_at'], 0, 10);
                elseif ((string) $c['appeal_status'] === 'overturned') $ended = substr((string) $c['heard_at'], 0, 10);
                if ($ended === '' || $ended > $day) return 'Account suspended';
            }
            if ($cases) $u = null; else $u = self::user($memberId);
        } else {
            $u = self::user($memberId);
        }
        if ($u && (string) ($u['status'] ?? 'active') !== 'active') return 'Account suspended';
        if (class_exists('QuestLadder') && class_exists('QuestMoney') && QuestLadder::suspendedIn($memberId, QuestMoney::weekOf($day))
            && !(class_exists('Conduct') && Conduct::hasOpenAppeal($memberId))) return 'Suspended from the Quest';
        return '';
    }

    /** Find members by name, for one who left card and phone at home. Eight at most; nobody who may not come in. */
    public static function search(string $q): array
    {
        $q = trim($q);
        if (mb_strlen($q) < 2) return [];
        /* Wildcards dropped rather than escaped: LIKE escaping differs between
           SQLite, MySQL and Postgres, and nobody's name needs a % in it. */
        $like = '%' . str_replace(['%', '_', '\\'], '', mb_strtolower($q)) . '%';
        /* Members only, in the query — filtering afterwards meant 25 learners
           called Ade could hide the one member called Ade. With GATE_PASS_ROLES
           set the roles decide, as they do for a pass (GatePass::roleAllowed). */
        $members = class_exists('MemberRoster') && !(class_exists('GatePass') && GatePass::rolesSet()) ? ' AND ' . MemberRoster::memberWhere() : '';
        $st = Database::pdo()->prepare("SELECT u.id, u.name, u.email, u.role, u.status FROM lms_users u WHERE u.status = 'active' AND (LOWER(u.name) LIKE ? OR LOWER(u.email) LIKE ?){$members} ORDER BY u.name LIMIT 25");
        $st->execute([$like, $like]);
        $out = [];
        foreach ($st->fetchAll() as $u) {
            $p = self::personFor($u);
            if ($p['status'] === 'active') $out[] = $p;
            if (count($out) >= 8) break;
        }
        return $out;
    }

    /* ══ Member ID cards ═════════════════════════════════════════════════════ */

    public static function cardFor(int $memberId): ?string
    {
        self::ensure();
        $st = Database::pdo()->prepare("SELECT code FROM gate_member_cards WHERE member_id = ? AND status = 'active' ORDER BY id DESC LIMIT 1");
        $st->execute([$memberId]);
        $c = $st->fetchColumn();
        return $c === false ? null : (string) $c;
    }

    /**
     * Give a member an ID card number: the one printed on a card they already
     * hold (cards from the spreadsheet days keep working), or the next free one
     * when $code is empty. Any earlier card of theirs stops working.
     */
    public static function assignCard(int $memberId, string $code, int $by, bool $revive = true): array
    {
        self::ensure();
        if (!self::user($memberId)) return ['ok' => false, 'error' => 'No such member.'];
        $code = strtoupper(trim($code));
        if ($code === '') $code = self::nextCode();
        if (!preg_match(self::CARD_PATTERN, $code)) return ['ok' => false, 'error' => 'A member card reads like A-NGV-25-0001.'];
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT member_id, status FROM gate_member_cards WHERE code = ?');
        $st->execute([$code]);
        $held = $st->fetch();
        if ($held && (int) $held['member_id'] !== $memberId) return ['ok' => false, 'error' => $code . ' belongs to somebody else.'];
        if ($held && (string) $held['status'] === 'active') return ['ok' => true, 'code' => $code, 'already' => true];
        if ($held && !$revive) return ['ok' => false, 'code' => $code, 'error' => $code . ' was withdrawn. Issue it again from the member desk if that is meant.'];
        $pdo->prepare("UPDATE gate_member_cards SET status = 'void' WHERE member_id = ? AND status = 'active'")->execute([$memberId]);
        if ($held) $pdo->prepare("UPDATE gate_member_cards SET status = 'active' WHERE code = ?")->execute([$code]);
        else $pdo->prepare('INSERT INTO gate_member_cards (member_id, code, status, issued_by, created_at) VALUES (?, ?, ?, ?, ?)')
                 ->execute([$memberId, $code, 'active', $by, self::now()]);
        self::audit('gate.card', $memberId, 'Member card ' . $code);
        return ['ok' => true, 'code' => $code];
    }

    private static function nextCode(): string
    {
        $yy = gmdate('y');
        $st = Database::pdo()->prepare('SELECT code FROM gate_member_cards WHERE code LIKE ?');
        $st->execute(['A-NGV-' . $yy . '-%']);
        $max = 0;
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $c) $max = max($max, (int) substr((string) $c, -4));
        return sprintf('A-NGV-%s-%04d', $yy, $max + 1);
    }

    /* ══ Passages from the gate ══════════════════════════════════════════════ */

    /**
     * Passages the gate reports. One result per passage, in order, with the
     * passage id: `recorded`, `duplicate` (delivered before — the gate stops),
     * `unknown` (not a member — the gate stops), `not_checked_in` (a
     * departure ahead of its arrival — the gate tries again), `bad_event`.
     */
    public static function report(array $passages): array
    {
        self::ensure();
        $out = [];
        foreach (array_slice($passages, 0, 200) as $p) {
            $id = is_array($p) ? substr((string) ($p['id'] ?? ''), 0, 64) : '';
            try {
                $out[] = ['id' => $id, 'status' => is_array($p) ? self::one($p) : 'bad_event'];
            } catch (Throwable $e) {
                error_log('[gate] report: ' . $e->getMessage());
                $out[] = ['id' => $id, 'status' => 'retry'];
            }
        }
        return $out;
    }

    private static function one(array $p): string
    {
        $id = substr((string) ($p['id'] ?? ''), 0, 64);
        $day = (string) ($p['day'] ?? '');
        $ref = (string) ($p['ref'] ?? '');
        $action = (string) ($p['action'] ?? 'in');
        if ($id === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) || !in_array($action, ['in', 'out'], true)) return 'bad_event';
        if (!ctype_digit($ref) || !self::user((int) $ref)) return 'unknown';
        $mid = (int) $ref;
        $at = (string) ($p['at'] ?? self::now());
        $pdo = Database::pdo();
        $row = self::row($mid, $day);

        if ($action === 'out') {
            if (!$row || (in_array((string) $row['status'], ['absent', 'excused'], true) && (string) $row['in_at'] === '')) return 'not_checked_in';
            /* The same departure, later: at a terminal the check-out is the last
               punch of the day, and the gate re-sends the passage as it moves. */
            if ((string) $row['gate_out_id'] === $id) {
                if ((string) $row['out_at'] !== '' && strtotime($at) > strtotime((string) $row['out_at'])) {
                    $pdo->prepare('UPDATE gate_attendance SET out_at = ?, updated_at = ? WHERE id = ?')->execute([$at, self::now(), $row['id']]);
                    return 'recorded';
                }
                return 'duplicate';
            }
            if ((string) $row['out_at'] !== '') return 'duplicate';
            $pdo->prepare('UPDATE gate_attendance SET out_at = ?, gate_out_id = ?, updated_at = ? WHERE id = ?')->execute([$at, $id, self::now(), $row['id']]);
            return 'recorded';
        }

        $status = (string) ($p['status'] ?? '') === 'late' ? 'late' : 'present';
        $late = $status === 'late' ? max(0, (int) ($p['late_minutes'] ?? 0)) : 0;
        $vals = [$status, $late, $at, mb_substr((string) ($p['centre'] ?? ''), 0, 60), mb_substr((string) ($p['desk'] ?? ''), 0, 40), mb_substr((string) ($p['method'] ?? ''), 0, 16), $id];
        if ($row) {
            if ((string) $row['gate_in_id'] === $id || (string) $row['in_at'] !== '') return 'duplicate';
            /* Marked absent (or excused) before the arrival reached us — a
               delivery held up by an outage. The arrival is the truth, and an
               absence fine for a day they were in is voided. */
            $pdo->prepare('UPDATE gate_attendance SET status = ?, late_minutes = ?, in_at = ?, centre = ?, desk = ?, method = ?, gate_in_id = ?, note = ?, updated_at = ? WHERE id = ?')
                ->execute(array_merge($vals, ['', self::now(), $row['id']]));
            if ((int) $row['fine_id'] > 0) self::voidFine((int) $row['fine_id'], 'The gate recorded them in that day.');
            $pdo->prepare('UPDATE gate_attendance SET fine_id = 0 WHERE id = ?')->execute([$row['id']]);
        } else {
            $sql = Database::insertIgnore('gate_attendance', ['member_id', 'day', 'status', 'late_minutes', 'in_at', 'centre', 'desk', 'method', 'gate_in_id', 'created_at', 'updated_at']);
            $pdo->prepare($sql)->execute(array_merge([$mid, $day], $vals, [self::now(), self::now()]));
            $row = self::row($mid, $day);
            if (!$row || (string) $row['gate_in_id'] !== $id) return 'duplicate';   // a racing delivery got there first
        }
        if ($status === 'late') self::fineLate($mid, $day, $late);
        else self::award($mid, $day);
        /* The gate reports a phone pass as method 'pass' (cacentre-site gate,
           src/index.ts): the member came in without the printed card. */
        if ((string) ($p['method'] ?? '') === 'pass') self::fineNoCard($mid, $day);
        self::birthday($mid, $day);
        return 'recorded';
    }

    private static function row(int $memberId, string $day): ?array
    {
        $st = Database::pdo()->prepare('SELECT * FROM gate_attendance WHERE member_id = ? AND day = ?');
        $st->execute([$memberId, $day]);
        return $st->fetch() ?: null;
    }

    /* ══ Consequences ════════════════════════════════════════════════════════ */

    private static function fineLate(int $memberId, string $day, int $minutes): void
    {
        /* On probation the probation figure, where one is set; otherwise the
           ordinary one. The note says which, so the member reading their
           account can see why this fine is bigger than a friend's. */
        $prob = self::onProbation($memberId, $day);
        $amount = $prob && self::lateFineProbation() > 0 ? self::lateFineProbation() : self::lateFine();
        if ($amount <= 0 || !class_exists('NgvLedger') || !self::expected($memberId)) return;
        $fid = NgvLedger::postCharge($memberId, 'fine', $amount, 'late:' . $day,
            ['reason' => 'late', 'note' => 'Late arrival' . ($prob && self::lateFineProbation() > 0 ? ' on probation' : '') . ' — ' . $day . ', ' . $minutes . ' min (CACENTRE gate)', 'source' => 'accrual']);
        if ($fid) { Database::pdo()->prepare('UPDATE gate_attendance SET fine_id = ? WHERE member_id = ? AND day = ?')->execute([$fid, $memberId, $day]); self::toldOfFine($memberId, $fid, 'late', $amount, 'Late arrival, ' . $minutes . ' min', $day); }
    }

    /* A gate fine is a fine like any other: the member is told, and can ask
       for a review from their portal (Sanctions::review). */
    private static function toldOfFine(int $memberId, int $chargeId, string $reason, int $amount, string $note, string $day): void
    {
        if ($chargeId <= 0 || !class_exists('NgvFines')) return;
        try { NgvFines::tell($memberId, $chargeId, $reason, $amount, $note, $day); } catch (Throwable $e) { error_log('[gate] tell fine #' . $chargeId . ': ' . $e->getMessage()); }
    }

    /**
     * Came in on the phone pass: the printed card was left at home (owner,
     * 2026-10-09). Only somebody who HAS a card can forget it, so a member with
     * no active secure card is not charged; and, like every gate fine, only an
     * expected NGV participant. The amount is the Fines desk's "Uniform or ID
     * card" figure — one price for one offence, set in one place. Once a day:
     * the ledger refuses a second charge for the same period.
     */
    private static function fineNoCard(int $memberId, string $day): void
    {
        if (!self::finesPhoneSignin() || !class_exists('NgvLedger') || !class_exists('NgvFines') || !self::expected($memberId)) return;
        if (!class_exists('MemberCards') || MemberCards::secure($memberId) === null) return;
        $amount = (int) (NgvFines::catalogue()['uniform']['amount'] ?? 0);
        if ($amount <= 0) return;
        $fid = NgvLedger::postCharge($memberId, 'fine', $amount, 'nocard:' . $day,
            ['reason' => 'uniform', 'note' => 'Signed in with the phone, ID card not brought — ' . $day . ' (CACENTRE gate)', 'source' => 'accrual']);
        if ($fid) self::toldOfFine($memberId, (int) $fid, 'uniform', $amount, 'ID card not brought', $day);
    }

    /* $by is the person whose decision voids it (0 only when the gate itself
       did, e.g. a late passage beating the absence): the ledger's own-account
       check then sees who really acted. */
    private static function voidFine(int $chargeId, string $why, int $by = 0): void
    {
        if ($chargeId <= 0 || !class_exists('NgvLedger')) return;
        try { NgvLedger::void('charge', $chargeId, $why, $by); } catch (Throwable $e) { error_log('[gate] voidFine: ' . $e->getMessage()); }
    }

    /**
     * Mark the absences of every programme day since the last sweep, up to
     * yesterday: an active NGV participant with no passage and no approved
     * excuse. A pending excuse holds the fine back until it is decided. Catches
     * up a fortnight at most per run, so a long outage is one bounded write.
     */
    public static function sweep(?string $asOf = null): array
    {
        self::ensure();
        if (!self::marksAbsent()) return ['ok' => true, 'off' => true, 'days' => 0, 'absences' => 0];
        $today = $asOf ?? self::today();
        $through = date('Y-m-d', strtotime($today . ' -1 day'));
        $from = (string) (Database::metaGet(self::SWEPT_META) ?? '');
        $from = $from !== '' ? date('Y-m-d', strtotime($from . ' +1 day')) : $through;
        if ($from > $through) return ['ok' => true, 'days' => 0, 'absences' => 0];
        $days = [];
        for ($d = $from; $d <= $through && count($days) < self::SWEEP_MAX_DAYS; $d = date('Y-m-d', strtotime($d . ' +1 day'))) $days[] = $d;
        $members = [];
        try { $members = array_map('intval', NgvDb::pdo()->query("SELECT member_id FROM ngv_participants WHERE status = 'active'")->fetchAll(PDO::FETCH_COLUMN)); }
        catch (Throwable $e) { error_log('[gate] sweep: ' . $e->getMessage()); }
        $n = 0; $held = [];
        foreach ($days as $d) {
            if (self::holdIfBroken($d, $members)) { $held[] = $d; continue; }
            $n += self::markDay($d, $members);
        }
        Database::metaSet(self::SWEPT_META, end($days));
        return ['ok' => true, 'days' => count($days), 'absences' => $n, 'held' => $held, 'through' => end($days)];
    }

    /** Mark one programme day's absences; returns how many were marked. */
    private static function markDay(string $d, array $members): int
    {
        $pdo = Database::pdo(); $n = 0;
        foreach ($members as $mid) {
            /* By the member's own location's calendar (isProgrammeDayFor). */
            if (!self::isProgrammeDayFor($mid, $d)) continue;
            if (self::row($mid, $d)) continue;
            $ex = self::excuse($mid, $d);
            $status = $ex && (string) $ex['status'] === 'approved' ? 'excused' : 'absent';
            $note = $status === 'excused' ? 'Excused' : 'No passage on a programme day';
            /* Kept away, not staying away: a suspended member was told not to
               come, and one the gate turned back tried to. Neither is fined for
               the absence — the suspension or the unpaid fine that kept them
               out is already its own consequence, with its own appeal. */
            if ($status === 'absent') {
                if (($why = self::suspendedOn($mid, $d)) !== '') { $status = 'excused'; $note = $why . ' — not counted'; }
                elseif (self::refusedOn($mid, $d)) $note = 'Not admitted at the gate — no absence fine';
            }
            $pdo->prepare(Database::insertIgnore('gate_attendance', ['member_id', 'day', 'status', 'note', 'created_at', 'updated_at']))
                ->execute([$mid, $d, $status, $note, self::now(), self::now()]);
            /* No request, or one already declined: fined now. A request still
               pending waits for its decision, and decideExcuse() fines on a
               decline. A declined request used to count as "notice given". */
            if ($status === 'absent') { $n++; if (!$ex || (string) $ex['status'] === 'declined') self::fineAbsent($mid, $d); }
        }
        return $n;
    }

    /* ══ The outage brake ════════════════════════════════════════════════════
       NGG's rule, as CACENTRE's register has it: when the gate plainly did not
       work — enough people were expected and nobody, or almost nobody, came
       through — the day is not anybody's absence. It is held, and a person
       decides whether it counts (marked as usual) or is closed (nobody marked,
       nobody fined). A day already decided is not held again. */
    public const HOLD_MIN_EXPECTED = 3;      // fewer expected than this: never held
    public const HOLD_MIN_SHARE    = 10;     // per cent of the expected who must have come through

    private static function holdIfBroken(string $d, array $members): bool
    {
        $h = self::heldDay($d);
        if ($h) return (string) $h['status'] !== 'counted';   // held or closed: skip; counted: mark
        $expected = 0; $seen = 0;
        foreach ($members as $mid) {
            if (!self::isProgrammeDayFor($mid, $d)) continue;
            $expected++;
            $r = self::row($mid, $d);
            if ($r && in_array((string) $r['status'], ['present', 'late'], true)) $seen++;
        }
        if ($expected < self::HOLD_MIN_EXPECTED || $seen * 100 >= $expected * self::HOLD_MIN_SHARE) return false;
        Database::pdo()->prepare(Database::insertIgnore('gate_held_days', ['day', 'expected', 'seen', 'status', 'created_at']))
            ->execute([$d, $expected, $seen, 'held', self::now()]);
        self::audit('gate.hold', 0, 'Held ' . $d . ': ' . $seen . ' of ' . $expected . ' came through the gate');
        if (class_exists('Mailer') && class_exists('Config') && ($to = trim((string) Config::get('ADMIN_EMAIL', ''))) !== '') {
            try { Mailer::send($to, 'NGV attendance held for ' . $d,
                '<p>Only ' . $seen . ' of ' . $expected . ' expected participants came through the gate on ' . htmlspecialchars($d) . '. '
                . 'The day has been held: nobody has been marked absent or fined for it.</p>'
                . '<p>Decide on the NGV attendance page whether it counts or is closed.</p>'); }
            catch (Throwable $e) { error_log('[gate] hold mail: ' . $e->getMessage()); }
        }
        return true;
    }

    public static function heldDay(string $d): ?array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT * FROM gate_held_days WHERE day = ?');
        $st->execute([$d]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    }

    /** Days held and waiting on a person. */
    public static function heldDays(): array
    {
        self::ensure();
        return Database::pdo()->query("SELECT * FROM gate_held_days WHERE status = 'held' ORDER BY day")->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** A person decides a held day: 'count' marks it as usual, 'close' marks nobody. A reason is required. */
    public static function decideHeldDay(string $d, string $how, string $note, int $by): array
    {
        self::ensure();
        if (!in_array($how, ['count', 'close'], true)) return ['ok' => false, 'error' => 'Count the day or close it.'];
        $note = trim($note);
        if (mb_strlen($note) < 5) return ['ok' => false, 'error' => 'Say what happened at the gate that day.'];
        if ($by <= 0) return ['ok' => false, 'error' => 'Sign in to decide.'];
        /* Somebody on the register that day decides their own attendance (and
           whether they are fined for it) by counting or closing it. Somebody else does. */
        if (self::expected($by) && !AdminRoles::alone($by, 'gate', 'Decided a held day they are on the register for: ' . $d . ' (' . $how . ')', 'day:' . $d)) return ['ok' => false, 'code' => 'own_account', 'error' => 'You are on the register for that day, so somebody else decides it.'];
        $st = Database::pdo()->prepare("UPDATE gate_held_days SET status = ?, decided_by = ?, decided_at = ?, note = ? WHERE day = ? AND status = 'held'");
        $st->execute([$how === 'count' ? 'counted' : 'closed', $by, self::now(), mb_substr($note, 0, 300), $d]);
        if ($st->rowCount() !== 1) return ['ok' => false, 'error' => 'That day is not held.'];
        $marked = 0;
        if ($how === 'count') {
            $members = array_map('intval', NgvDb::pdo()->query("SELECT member_id FROM ngv_participants WHERE status = 'active'")->fetchAll(PDO::FETCH_COLUMN));
            $marked = self::markDay($d, $members);
        }
        self::audit('gate.hold.' . $how, 0, ($how === 'count' ? 'Counted ' : 'Closed ') . $d . ': ' . $note);
        return ['ok' => true, 'marked' => $marked];
    }

    private static function fineAbsent(int $memberId, string $day): void
    {
        $amount = self::absentFine();
        if ($amount <= 0 || !class_exists('NgvLedger')) return;
        /* Kept out, not staying away (markDay): also when an excuse for the day is declined later. */
        if (self::refusedOn($memberId, $day) || self::suspendedOn($memberId, $day) !== '') return;
        $fid = NgvLedger::postCharge($memberId, 'fine', $amount, 'absent:' . $day,
            ['reason' => 'absent', 'note' => 'Absent without notice — ' . $day, 'source' => 'accrual']);
        if ($fid) { Database::pdo()->prepare('UPDATE gate_attendance SET fine_id = ? WHERE member_id = ? AND day = ?')->execute([$fid, $memberId, $day]); self::toldOfFine($memberId, (int) $fid, 'absent', $amount, 'Absent without notice', $day); }
    }

    /* ══ Excuses ═════════════════════════════════════════════════════════════ */

    private static function excuse(int $memberId, string $day): ?array
    {
        $st = Database::pdo()->prepare('SELECT * FROM gate_excuses WHERE member_id = ? AND day = ?');
        $st->execute([$memberId, $day]);
        return $st->fetch() ?: null;
    }

    /** The longest leave a member can ask for in one request. Longer than this
     *  is a conversation with the NGV office, not a form. */
    public const LEAVE_MAX_DAYS = 31;

    /** A member says they will be, or were, away for one day. */
    public static function requestExcuse(int $memberId, string $day, string $reason): array
    {
        return self::requestLeave($memberId, $day, $day, $reason);
    }

    /**
     * A member asks for leave: from one day to another, both included. A
     * message, never a decision. Every day in the range is checked before any
     * is written, so a leave is asked for whole or not at all.
     */
    public static function requestLeave(int $memberId, string $from, string $to, string $reason, string $kind = 'personal', array $extra = []): array
    {
        self::ensure();
        $reason = trim($reason);
        $to = trim($to) === '' ? $from : $to;
        /* The kind of leave sets how long and how far ahead it may be asked for
           (NgvClock::LEAVE_KINDS): academic leave covers a school term or an
           exam season, so it may be long and planned well ahead. */
        $kinds = class_exists('NgvClock') ? NgvClock::LEAVE_KINDS : ['personal' => ['max' => self::LEAVE_MAX_DAYS, 'ahead' => 90, 'label' => 'Personal']];
        if (!isset($kinds[$kind])) $kind = 'personal';
        $max = (int) ($kinds[$kind]['max'] ?? self::LEAVE_MAX_DAYS);
        $ahead = (int) ($kinds[$kind]['ahead'] ?? 90);
        $institution = mb_substr(trim((string) ($extra['institution'] ?? '')), 0, 160);
        $evidence = mb_substr(trim((string) ($extra['evidence'] ?? '')), 0, 300);
        foreach ([$from, $to] as $d) {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) || strtotime($d) === false) return ['ok' => false, 'error' => 'Choose the day.'];
        }
        if ($to < $from) return ['ok' => false, 'error' => 'The last day comes before the first.'];
        if (mb_strlen($reason) < 3) return ['ok' => false, 'error' => 'Say why, in a few words.'];
        if ($kind === 'academic' && mb_strlen($institution) < 3) return ['ok' => false, 'code' => 'institution', 'error' => 'Name your school, college or university for academic leave.'];
        if ($from < date('Y-m-d', strtotime(self::today() . ' -14 days'))) return ['ok' => false, 'error' => 'That day is more than two weeks ago. Speak to the NGV office.'];
        if ($to > date('Y-m-d', strtotime(self::today() . ' +' . $ahead . ' days'))) return ['ok' => false, 'error' => 'That is too far ahead for ' . strtolower((string) $kinds[$kind]['label']) . ' leave (up to ' . $ahead . ' days ahead).'];
        $days = self::daysBetween($from, $to, $max + 1);
        if (count($days) > $max) return ['ok' => false, 'code' => 'too_long', 'error' => 'That is more than ' . $max . ' days. Speak to the NGV office.'];
        foreach ($days as $day) {
            $row = self::row($memberId, $day);
            if ($row && in_array((string) $row['status'], ['present', 'late'], true)) return ['ok' => false, 'error' => 'The gate has you in on ' . self::dayLabel($day) . '.'];
            if (self::excuse($memberId, $day)) return ['ok' => false, 'error' => count($days) === 1 ? 'You have already asked about that day.' : 'You have already asked about ' . self::dayLabel($day) . '.'];
        }
        $key = count($days) > 1 ? 'lv' . bin2hex(random_bytes(8)) : '';
        $pdo = Database::pdo();
        $ins = $pdo->prepare('INSERT INTO gate_excuses (member_id, day, reason, status, created_at, leave_key, kind, institution, evidence) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $pdo->beginTransaction();
        try {
            foreach ($days as $day) $ins->execute([$memberId, $day, mb_substr($reason, 0, 300), 'pending', self::now(), $key, $kind, $institution, $evidence]);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'That could not be saved. Try again.'];
        }
        return ['ok' => true, 'days' => count($days), 'kind' => $kind];
    }

    /** Every date from $from to $to, both included (at most $cap of them). */
    private static function daysBetween(string $from, string $to, int $cap = 400): array
    {
        $out = [];
        for ($d = $from; $d <= $to && count($out) < $cap; $d = date('Y-m-d', strtotime($d . ' +1 day'))) $out[] = $d;
        return $out;
    }

    private static function dayLabel(string $day): string
    {
        return date('D j M', (int) strtotime($day . 'T12:00:00'));
    }

    /**
     * Rows of gate_excuses as leaves: one entry per request, with its first
     * and last day and how long it is. A one-day excuse is a leave of one day.
     * Rows arrive in any order; each leave keeps the id of its first day, which
     * is the id a decision is made on.
     */
    public static function asLeaves(array $rows): array
    {
        $by = [];
        foreach ($rows as $r) {
            $k = (string) ($r['leave_key'] ?? '') !== '' ? 'k:' . $r['leave_key'] : 'i:' . $r['id'];
            if (!isset($by[$k])) { $by[$k] = $r + ['from' => (string) $r['day'], 'to' => (string) $r['day'], 'days' => 0]; }
            $L = &$by[$k];
            $L['days']++;
            if ((string) $r['day'] < $L['from']) { $L['from'] = (string) $r['day']; $L['id'] = $r['id']; }
            if ((string) $r['day'] > $L['to']) $L['to'] = (string) $r['day'];
            unset($L);
        }
        return array_values($by);
    }

    /** "Mon 6 Oct", or "Mon 6 Oct – Fri 10 Oct · 5 days". */
    public static function leaveLabel(array $leave): string
    {
        $from = (string) ($leave['from'] ?? $leave['day'] ?? '');
        $to = (string) ($leave['to'] ?? $from);
        if ($to === $from) return self::dayLabel($from);
        $n = (int) ($leave['days'] ?? count(self::daysBetween($from, $to)));
        return self::dayLabel($from) . ' – ' . self::dayLabel($to) . ' · ' . $n . ' days';
    }

    /** Staff decide. Approving excuses the day and voids an absence fine on it; declining charges one that was held back. */
    public static function decideExcuse(int $id, bool $approve, string $outcome, int $by, string $terms = '', string $termsNote = ''): array
    {
        self::ensure();
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT * FROM gate_excuses WHERE id = ?');
        $st->execute([$id]);
        $ex = $st->fetch();
        if (!$ex) return ['ok' => false, 'error' => 'No such request.'];
        if ((string) $ex['status'] !== 'pending') return ['ok' => false, 'error' => 'That request has already been decided.'];
        if ($by > 0 && $by === (int) $ex['member_id'] && !AdminRoles::alone($by, 'gate', 'Decided their own excuse request', 'user:' . (int) $ex['member_id'])) return ['ok' => false, 'code' => 'own_account', 'error' => 'This is about you, so somebody else must decide it.'];
        /* The terms the leave is approved on decide how much of it counts as
           time on the programme (NgvClock). 'allowance' is the default; counting
           all of it, beyond the allowance, is an agreed exception and needs its
           reason written down. */
        $termsList = class_exists('NgvClock') ? NgvClock::TERMS : ['allowance' => ''];
        if ($terms === '' || !isset($termsList[$terms])) $terms = 'allowance';
        $termsNote = mb_substr(trim($termsNote), 0, 300);
        if ($approve && $terms === 'all' && mb_strlen($termsNote) < 5) return ['ok' => false, 'code' => 'terms_note', 'error' => 'Counting all of it is an exception: write down what was agreed and why.'];
        /* A leave is decided whole: every day still waiting in it. */
        $rows = [$ex];
        if ((string) ($ex['leave_key'] ?? '') !== '') {
            $st = $pdo->prepare("SELECT * FROM gate_excuses WHERE member_id = ? AND leave_key = ? AND status = 'pending' ORDER BY day");
            $st->execute([(int) $ex['member_id'], (string) $ex['leave_key']]);
            $rows = $st->fetchAll() ?: [$ex];
        }
        $mid = (int) $ex['member_id'];
        $upd = $pdo->prepare('UPDATE gate_excuses SET status = ?, decided_by = ?, decided_at = ?, outcome = ?, terms = ?, terms_note = ? WHERE id = ?');
        foreach ($rows as $r) {
            $upd->execute([$approve ? 'approved' : 'declined', $by, self::now(), mb_substr(trim($outcome), 0, 300), $approve ? $terms : '', $approve ? $termsNote : '', $r['id']]);
            $day = (string) $r['day'];
            $row = self::row($mid, $day);
            if ($approve && $row && in_array((string) $row['status'], ['absent', 'late'], true)) {
                self::voidDayFines($mid, $day, $row, 'Day excused.', $by);
                $pdo->prepare("UPDATE gate_attendance SET status = 'excused', late_minutes = 0, fine_id = 0, note = 'Excused', updated_at = ? WHERE id = ?")->execute([self::now(), $row['id']]);
            } elseif (!$approve && $row && (string) $row['status'] === 'absent' && (int) $row['fine_id'] === 0) {
                self::fineAbsent($mid, $day);
            }
        }
        $leave = self::asLeaves($rows)[0];
        $what = self::leaveLabel($leave);
        self::audit('gate.excuse', $mid, ($approve ? 'Excused ' : 'Declined excuse for ') . $what . ($approve && count($rows) > 1 ? ' on terms: ' . $terms . ($termsNote !== '' ? ' (' . mb_substr($termsNote, 0, 120) . ')' : '') : ''));
        $out = ['ok' => true, 'days' => count($rows)];
        /* A leave of more than a day: the member (and their guardian) are told
           how much of it counts and where their programme now ends. */
        if (count($rows) > 1) $out += self::tellLeave($mid, $leave + ['terms' => $terms], $approve, trim($outcome));
        return $out;
    }

    /** Tell the member how a leave was decided, with the programme end it gives them. */
    private static function tellLeave(int $mid, array $leave, bool $approve, string $outcome): array
    {
        $what = self::leaveLabel($leave);
        $kindLabel = class_exists('NgvClock') ? (string) (NgvClock::LEAVE_KINDS[NgvClock::kindOf($leave)]['label'] ?? 'Leave') : 'Leave';
        $extra = [];
        $line = '';
        if ($approve && class_exists('NgvMember') && class_exists('NgvClock') && ($p = NgvMember::participant($mid))) {
            $r = NgvClock::reading($p);
            $extra = ['programme_end' => $r['end']];
            $line = ' Terms: ' . (NgvClock::TERMS[(string) $leave['terms']] ?? '') . '. Your programme is now expected to end on ' . $r['end']
                  . ($r['end'] !== $r['standardEnd'] ? ' (the standard end was ' . $r['standardEnd'] . ')' : '') . '.';
        }
        $title = $approve ? $kindLabel . ' leave approved' : $kindLabel . ' leave declined';
        $body = $what . '.' . ($outcome !== '' ? ' ' . $outcome : '') . $line;
        try {
            if (class_exists('Notifications')) Notifications::push($mid, 'info', $title, mb_substr($body, 0, 590), '/gate-pass.php', 'leave:' . md5($what . $title));
            if (class_exists('Mailer')) {
                $u = self::user($mid);
                $h = static fn(string $x): string => htmlspecialchars($x, ENT_QUOTES, 'UTF-8');
                $html = '<p><b>' . $h($title) . '</b></p><p>' . $h($body) . '</p>';
                if ($u && filter_var((string) ($u['email'] ?? ''), FILTER_VALIDATE_EMAIL)) Mailer::send((string) $u['email'], $title, $html);
                if (class_exists('Guardians')) Guardians::copy($mid, $title, $html);
            }
        } catch (Throwable $e) { error_log('[gate] tell leave #' . $mid . ': ' . $e->getMessage()); }
        return $extra;
    }

    /**
     * Every fine that came from one day at the gate: the lateness or absence
     * fine on the row, and the no-card fine (keyed by the day). Voided when the
     * mark behind them is corrected (docs/enforcement.md, phase 3).
     */
    private static function voidDayFines(int $memberId, string $day, ?array $row, string $why, int $by): int
    {
        $n = 0;
        if ($row && (int) $row['fine_id'] > 0) { self::voidFine((int) $row['fine_id'], $why, $by); $n++; }
        if (class_exists('NgvDb')) {
            try {
                $st = NgvDb::pdo()->prepare("SELECT id FROM ngv_charges WHERE member_id = ? AND kind = 'fine' AND period = ? AND voided = 0");
                $st->execute([$memberId, 'nocard:' . $day]);
                foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $cid) { self::voidFine((int) $cid, $why, $by); $n++; }
            } catch (Throwable $e) { error_log('[gate] voidDayFines: ' . $e->getMessage()); }
        }
        if ($row) Database::pdo()->prepare('UPDATE gate_attendance SET fine_id = 0 WHERE id = ?')->execute([$row['id']]);
        return $n;
    }

    /**
     * Staff correct a day's mark: they were in on time ('present'), or the day
     * should not count ('excused'). Every fine derived from the day goes with
     * the mark — lateness, absence and the card left at home. A reason is
     * required and recorded; nobody corrects their own.
     */
    public static function correctDay(int $memberId, string $day, string $to, string $why, int $by): array
    {
        self::ensure();
        if ($by > 0 && $by === $memberId && !AdminRoles::alone($by, 'gate', 'Corrected their own attendance mark', 'user:' . $memberId)) return ['ok' => false, 'code' => 'own_account', 'error' => 'This is about you, so somebody else must decide it.'];
        if (!in_array($to, ['present', 'excused'], true)) return ['ok' => false, 'error' => 'Correct it to present or excused.'];
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) return ['ok' => false, 'error' => 'Give the day as YYYY-MM-DD.'];
        $why = trim($why);
        if (mb_strlen($why) < 5) return ['ok' => false, 'error' => 'Say why the mark is wrong — it is kept on the record.'];
        $row = self::row($memberId, $day);
        if (!$row) return ['ok' => false, 'error' => 'There is no mark for them that day.'];
        if ((string) $row['status'] === $to && (int) $row['late_minutes'] === 0) return ['ok' => true, 'already' => true, 'voided' => 0];
        $voided = self::voidDayFines($memberId, $day, $row, 'Mark corrected: ' . $why, $by);
        Database::pdo()->prepare('UPDATE gate_attendance SET status = ?, late_minutes = 0, fine_id = 0, note = ?, updated_at = ? WHERE id = ?')
            ->execute([$to, mb_substr('Corrected: ' . $why, 0, 300), self::now(), $row['id']]);
        self::audit('gate.correct', $memberId, $day . ': ' . (string) $row['status'] . ' → ' . $to . ' (' . $voided . ' fine' . ($voided === 1 ? '' : 's') . ' voided) — ' . mb_substr($why, 0, 200));
        return ['ok' => true, 'voided' => $voided];
    }

    /** Staff excuse a day directly, for a member who told them in person. */
    public static function excuseDay(int $memberId, string $day, string $why, int $by): array
    {
        self::ensure();
        if ($by > 0 && $by === $memberId && !AdminRoles::alone($by, 'gate', 'Excused their own day', 'user:' . $memberId)) return ['ok' => false, 'code' => 'own_account', 'error' => 'This is about you, so somebody else must decide it.'];
        if (!self::excuse($memberId, $day)) {
            Database::pdo()->prepare('INSERT INTO gate_excuses (member_id, day, reason, status, created_at) VALUES (?, ?, ?, ?, ?)')
                ->execute([$memberId, $day, mb_substr(trim($why) ?: 'Excused by staff', 0, 300), 'pending', self::now()]);
        }
        $ex = self::excuse($memberId, $day);
        return (string) $ex['status'] === 'pending' ? self::decideExcuse((int) $ex['id'], true, $why, $by) : ['ok' => true, 'already' => true];
    }

    /** A member's recent requests, as leaves — newest first. */
    public static function excusesFor(int $memberId): array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT * FROM gate_excuses WHERE member_id = ? ORDER BY day DESC LIMIT 200');
        $st->execute([$memberId]);
        $leaves = self::asLeaves($st->fetchAll());
        usort($leaves, fn($a, $b) => strcmp((string) $b['from'], (string) $a['from']));
        return array_slice($leaves, 0, 30);
    }

    /** Requests waiting for staff, as leaves — the soonest first. */
    public static function pendingExcuses(): array
    {
        self::ensure();
        $leaves = self::asLeaves(Database::pdo()->query("SELECT e.*, u.name FROM gate_excuses e LEFT JOIN lms_users u ON u.id = e.member_id WHERE e.status = 'pending' ORDER BY e.day LIMIT 1000")->fetchAll());
        usort($leaves, fn($a, $b) => strcmp((string) $a['from'], (string) $b['from']));
        return array_slice($leaves, 0, 200);
    }

    /* ══ Probation ═══════════════════════════════════════════════════════════ */

    /**
     * On probation on a day: put there by name (from `since`, until `until`
     * when one is set), or at a level the rules name — O, the first level, as
     * the spreadsheet had it.
     */
    public static function onProbation(int $memberId, ?string $day = null): bool
    {
        return self::probationWhy($memberId, $day) !== null;
    }

    /** Why a member is on probation, in words — or null. */
    public static function probationWhy(int $memberId, ?string $day = null): ?string
    {
        self::ensure();
        $day = $day ?? self::today();
        $p = self::probationFor($memberId);
        if ($p && (string) $p['since'] <= $day && ((string) $p['until'] === '' || (string) $p['until'] >= $day)) {
            return 'On probation' . ((string) $p['until'] !== '' ? ' until ' . $p['until'] : '') . ((string) $p['reason'] !== '' ? ' — ' . $p['reason'] : '');
        }
        $levels = self::probationLevels();
        if ($levels && class_exists('Levels')) {
            try {
                $lv = Levels::of($memberId);
                if (in_array(strtoupper($lv), $levels, true)) return 'On probation at level ' . $lv;
            } catch (Throwable $e) { /* no levels: nobody by level */ }
        }
        return null;
    }

    public static function probationFor(int $memberId): ?array
    {
        self::ensure();
        $st = Database::pdo()->prepare("SELECT * FROM gate_probation WHERE member_id = ? AND status = 'active' ORDER BY id DESC LIMIT 1");
        $st->execute([$memberId]);
        return $st->fetch() ?: null;
    }

    /** Put a member on probation by name, from today, until a day or until lifted. */
    public static function setProbation(int $memberId, string $until, string $reason, int $by): array
    {
        if ($by > 0 && $by === $memberId && !AdminRoles::alone($by, 'gate', 'Put themselves on probation', 'user:' . $memberId)) return ['ok' => false, 'code' => 'own_account', 'error' => 'This is about you, so somebody else must decide it.'];
        self::ensure();
        if (!self::user($memberId)) return ['ok' => false, 'error' => 'No such member.'];
        $until = trim($until);
        if ($until !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $until) || $until < self::today())) return ['ok' => false, 'error' => 'The end date must be today or later — or leave it empty.'];
        if (mb_strlen(trim($reason)) < 3) return ['ok' => false, 'error' => 'Say why — the member sees it.'];
        $pdo = Database::pdo();
        $pdo->prepare("UPDATE gate_probation SET status = 'lifted', lifted_by = ? WHERE member_id = ? AND status = 'active'")->execute([$by, $memberId]);
        $pdo->prepare('INSERT INTO gate_probation (member_id, since, until, reason, status, set_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$memberId, self::today(), $until, mb_substr(trim($reason), 0, 300), 'active', $by, self::now()]);
        self::audit('gate.probation', $memberId, 'On probation' . ($until !== '' ? ' until ' . $until : '') . ': ' . trim($reason));
        return ['ok' => true];
    }

    public static function liftProbation(int $memberId, int $by): array
    {
        if ($by > 0 && $by === $memberId && !AdminRoles::alone($by, 'gate', 'Lifted their own probation', 'user:' . $memberId)) return ['ok' => false, 'code' => 'own_account', 'error' => 'This is about you, so somebody else must decide it.'];
        self::ensure();
        $st = Database::pdo()->prepare("UPDATE gate_probation SET status = 'lifted', lifted_by = ? WHERE member_id = ? AND status = 'active'");
        $st->execute([$by, $memberId]);
        if ($st->rowCount() === 0) return ['ok' => false, 'error' => 'Not on probation by name.' . (self::probationWhy($memberId) ? ' Their level puts them on probation — that is changed by promoting them.' : '')];
        self::audit('gate.probation', $memberId, 'Probation lifted');
        return ['ok' => true];
    }

    /* ══ Points ══════════════════════════════════════════════════════════════ */

    /**
     * Points for an on-time arrival, as the spreadsheet gave them: for the
     * day, for a run of three and of five programme days on time, and for a
     * week with every programme day on time. Each is once per day, run or
     * week — the unique index sees to it — so a passage delivered twice, or a
     * week re-checked on every arrival in it, never pays twice. An excused day
     * neither breaks a run nor counts in it; a late or missed one breaks it.
     */
    public static function award(int $memberId, string $day): void
    {
        if (!self::isProgrammeDayFor($memberId, $day)) return;
        $r = self::pointRules();
        if ($r['on_time'] > 0) self::give($memberId, $day, 'day:' . $day, $r['on_time'], 'On time');
        [$run, $start] = self::runEndingOn($memberId, $day);
        if ($run >= 3 && $r['streak3'] > 0) self::give($memberId, $day, 'run3:' . $start, $r['streak3'], 'Three days on time in a row');
        if ($run >= 5 && $r['streak5'] > 0) self::give($memberId, $day, 'run5:' . $start, $r['streak5'], 'Five days on time in a row');
        if ($r['week'] > 0 && self::perfectWeek($memberId, $day)) {
            $t = strtotime($day . 'T12:00:00Z');
            self::give($memberId, $day, 'week:' . gmdate('o-\WW', $t), $r['week'], 'A perfect week');
        }
    }

    /** Coming in on your birthday: once a year, on time or not, programme day or not. */
    private static function birthday(int $memberId, string $day): void
    {
        $pts = self::pointRules()['birthday'];
        if ($pts > 0 && class_exists('Birthdays') && Birthdays::isOn($memberId, $day)) {
            self::give($memberId, $day, 'birthday:' . substr($day, 0, 4), $pts, 'Happy birthday');
        }
    }

    /**
     * Points granted by a decision rather than earned at the gate — an award a
     * mentor proposed and the compliance committee approved (lib/Conduct.php).
     * The period names the decision ("award:<case>"), so it is granted once.
     */
    public static function grant(int $memberId, string $day, string $period, int $points, string $note): void
    {
        if ($memberId <= 0 || $points <= 0 || $period === '') return;
        self::ensure();
        self::give($memberId, $day, $period, $points, mb_substr($note, 0, 190));
    }

    private static function give(int $memberId, string $day, string $period, int $points, string $note): void
    {
        Database::pdo()->prepare(Database::insertIgnore('gate_points', ['member_id', 'day', 'period', 'points', 'note', 'created_at']))
            ->execute([$memberId, $day, $period, $points, $note, self::now()]);
    }

    /** @return array<string,string> day => status, for a span */
    private static function statuses(int $memberId, string $from, string $to): array
    {
        $st = Database::pdo()->prepare('SELECT day, status FROM gate_attendance WHERE member_id = ? AND day BETWEEN ? AND ?');
        $st->execute([$memberId, $from, $to]);
        $out = [];
        foreach ($st->fetchAll() as $r) $out[(string) $r['day']] = (string) $r['status'];
        return $out;
    }

    /** How many programme days on time end on $day, and the first of them. @return array{0:int,1:string} */
    private static function runEndingOn(int $memberId, string $day): array
    {
        $from = date('Y-m-d', strtotime($day . ' -60 days'));
        $s = self::statuses($memberId, $from, $day);
        $n = 0; $start = $day;
        for ($d = $day; $d >= $from; $d = date('Y-m-d', strtotime($d . ' -1 day'))) {
            if (!self::isProgrammeDayFor($memberId, $d)) continue;
            $v = $s[$d] ?? '';
            if ($v === 'excused') continue;
            if ($v !== 'present') break;
            $n++; $start = $d;
        }
        return [$n, $start];
    }

    /** Every programme day of $day's week on time (excused aside), with at least one of them. */
    private static function perfectWeek(int $memberId, string $day): bool
    {
        $t = strtotime($day . 'T12:00:00Z');
        $mon = gmdate('Y-m-d', $t - ((int) gmdate('N', $t) - 1) * 86400);
        $sun = date('Y-m-d', strtotime($mon . ' +6 days'));
        $s = self::statuses($memberId, $mon, $sun);
        $any = false;
        for ($d = $mon; $d <= $sun; $d = date('Y-m-d', strtotime($d . ' +1 day'))) {
            if (!self::isProgrammeDayFor($memberId, $d)) continue;
            $v = $s[$d] ?? '';
            if ($v === 'excused') continue;
            if ($v !== 'present') return false;
            $any = true;
        }
        return $any;
    }

    /** A member's points: in all, this month, and the latest awards. */
    public static function points(int $memberId): array
    {
        self::ensure();
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT COALESCE(SUM(points), 0) FROM gate_points WHERE member_id = ?');
        $st->execute([$memberId]);
        $total = (int) $st->fetchColumn();
        $st = $pdo->prepare('SELECT COALESCE(SUM(points), 0) FROM gate_points WHERE member_id = ? AND day >= ?');
        $st->execute([$memberId, substr(self::today(), 0, 7) . '-01']);
        $month = (int) $st->fetchColumn();
        $st = $pdo->prepare('SELECT day, points, note FROM gate_points WHERE member_id = ? ORDER BY day DESC, id DESC LIMIT 8');
        $st->execute([$memberId]);
        return ['total' => $total, 'month' => $month, 'recent' => $st->fetchAll()];
    }

    /** The month's most points, for the staff register. */
    public static function leaderboard(?string $month = null, int $limit = 10): array
    {
        self::ensure();
        $m = $month ?? substr(self::today(), 0, 7);
        $st = Database::pdo()->prepare('SELECT p.member_id, u.name, SUM(p.points) AS points FROM gate_points p LEFT JOIN lms_users u ON u.id = p.member_id
                                        WHERE p.day BETWEEN ? AND ? GROUP BY p.member_id, u.name ORDER BY points DESC, u.name LIMIT ' . max(1, min(50, $limit)));
        $st->execute([$m . '-01', $m . '-31']);
        return $st->fetchAll();
    }

    /* ══ Reading it back ═════════════════════════════════════════════════════ */

    public static function history(int $memberId, int $days = 90): array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT * FROM gate_attendance WHERE member_id = ? AND day >= ? ORDER BY day DESC');
        $st->execute([$memberId, date('Y-m-d', strtotime(self::today() . ' -' . max(1, $days) . ' days'))]);
        return $st->fetchAll();
    }

    /**
     * The numbers a member is shown about themselves. Excused days count for
     * nothing either way. The rate is days in over days counted; punctuality
     * is days on time over days counted; the grade is the spreadsheet's
     * (A+ 95, A 85, B 75, C 65, D 50) applied to punctuality.
     */
    public static function summary(int $memberId, int $days = 30): array
    {
        $rows = self::history($memberId, $days);
        $c = ['present' => 0, 'late' => 0, 'absent' => 0, 'excused' => 0, 'late_minutes' => 0];
        foreach ($rows as $r) { $s = (string) $r['status']; if (isset($c[$s])) $c[$s]++; if ($s === 'late') $c['late_minutes'] += (int) $r['late_minutes']; }
        $counted = $c['present'] + $c['late'] + $c['absent'];
        $rate = $counted ? (int) round(100 * ($c['present'] + $c['late']) / $counted) : null;
        $punct = $counted ? (int) round(100 * $c['present'] / $counted) : null;
        $streak = 0;
        foreach ($rows as $r) { if ((string) $r['status'] === 'present') $streak++; elseif ((string) $r['status'] !== 'excused') break; }
        return $c + ['days' => $days, 'counted' => $counted, 'rate' => $rate, 'punctuality' => $punct,
                     'grade' => $punct === null ? null : self::grade($punct), 'streak' => $streak];
    }

    public static function grade(int $pct): string
    {
        foreach ([95 => 'A+', 85 => 'A', 75 => 'B', 65 => 'C', 50 => 'D'] as $min => $g) if ($pct >= $min) return $g;
        return 'F';
    }

    /** One day, for NGV staff: everybody recorded, and every expected participant not yet. */
    public static function register(string $day): array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT a.*, u.name FROM gate_attendance a LEFT JOIN lms_users u ON u.id = a.member_id WHERE a.day = ? ORDER BY a.in_at, u.name');
        $st->execute([$day]);
        $rows = $st->fetchAll();
        $seen = array_map(static fn($r) => (int) $r['member_id'], $rows);
        $missing = [];
        try {
            foreach (NgvDb::pdo()->query("SELECT member_id, name FROM ngv_participants WHERE status = 'active' ORDER BY name")->fetchAll() as $p) {
                /* Expected only where their location meets that day. */
                if (!in_array((int) $p['member_id'], $seen, true) && self::isProgrammeDayFor((int) $p['member_id'], $day)) $missing[] = ['member_id' => (int) $p['member_id'], 'name' => (string) $p['name']];
            }
        } catch (Throwable $e) { /* no NGV database: nobody is expected */ }
        $n = ['present' => 0, 'late' => 0, 'absent' => 0, 'excused' => 0];
        foreach ($rows as $r) if (isset($n[(string) $r['status']])) $n[(string) $r['status']]++;
        return ['day' => $day, 'programme_day' => self::isProgrammeDay($day), 'rows' => $rows, 'not_in' => $missing, 'counts' => $n];
    }

    private static function audit(string $action, int $memberId, string $what): void
    {
        try { if (class_exists('AdminAudit')) AdminAudit::log('attendance', $action, 'member:' . $memberId, $what); } catch (Throwable $e) { /* best effort */ }
    }
}
