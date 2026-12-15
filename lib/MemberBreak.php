<?php
/**
 * lib/MemberBreak.php — taking a break, and coming back (ADR 0034; the Member Engagement
 * Framework: "Taking a break or returning: a way to pause invitations, retain their
 * participation history and choose a manageable step when ready to return").
 *
 *   WARN_DAYS    75 days with no activity (lib/EngageLevels.php last_active): one
 *                re-engagement message, in the portal and by email, with one small step
 *                back and the date the break would start. Once per quiet spell.
 *   CUTOFF_DAYS  90 days: the member is moved to "Taking a break" (source auto). Nothing
 *                is deleted; their history stays. They are told, and how to come back.
 *   self         a member takes a break themselves, from today, open-ended or until a
 *                date at most MAX_DAYS ahead, and ends it whenever they like.
 *
 * While on a break a member is not expected at management meetings held in it, so the
 * quarter's CPI (lib/MeetingDiary.php) does not count those against them. Tasks given to
 * them stay theirs. An automatic break ends by itself on their next activity; a self break
 * ends on its date or when they say they are back. Every start and end is audited.
 */
declare(strict_types=1);

final class MemberBreak
{
    public const WARN_DAYS = 75;
    public const CUTOFF_DAYS = 90;
    public const MAX_DAYS = 183;
    public const STEPS = [
        ['Read Today’s affirmation', '/portal/#today'],
        ['Check in with your COI circle', '/portal/#mentorship'],
        ['Pick up a project', '/portal/#projects'],
        ['Take a volunteer assignment', '/portal/#volunteer'],
    ];
    private static bool $ready = false;

    public static function ensure(): void
    {
        if (self::$ready) return;
        self::$ready = true;
        require_once AV_ROOT . '/lib/Migrations.php';
        Migrations::runSql(Database::pdo(), AV_ROOT . '/db/migrations/0022_member_breaks.main.sql');
    }

    /** The break running on $day, or null. */
    public static function current(int $uid, string $day): ?array
    {
        self::ensure();
        $st = Database::pdo()->prepare("SELECT * FROM member_breaks WHERE user_id = ? AND starts_on <= ? AND (ended_on = '' OR ended_on > ?) AND (until_on = '' OR until_on >= ?) ORDER BY id DESC LIMIT 1");
        $st->execute([$uid, $day, $day, $day]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ? ['id' => (int) $r['id'], 'source' => (string) $r['source'], 'starts_on' => (string) $r['starts_on'], 'until_on' => (string) $r['until_on']] : null;
    }

    public static function onBreak(int $uid, string $day): bool
    {
        return self::current($uid, $day) !== null;
    }

    /** Everyone on a break at some point between two days: [uid => [[from, to], …]], to '' for open-ended. */
    public static function spans(string $from, string $to): array
    {
        self::ensure();
        $st = Database::pdo()->prepare("SELECT user_id, starts_on, until_on, ended_on FROM member_breaks WHERE starts_on <= ? AND (ended_on = '' OR ended_on > ?) AND (until_on = '' OR until_on >= ?)");
        $st->execute([$to, $from, $from]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $end = (string) $r['until_on'];
            if ($r['ended_on'] !== '') { $e = date('Y-m-d', strtotime($r['ended_on'] . ' -1 day')); $end = $end === '' ? $e : min($end, $e); }
            $out[(int) $r['user_id']][] = [(string) $r['starts_on'], $end];
        }
        return $out;
    }

    public static function covers(array $spans, int $uid, string $day): bool
    {
        foreach ($spans[$uid] ?? [] as [$a, $b]) if ($day >= $a && ($b === '' || $day <= $b)) return true;
        return false;
    }

    /** A member takes a break, from today. $until '' is open-ended. */
    public static function take(int $uid, string $email, string $until, string $note, string $today): array
    {
        self::ensure();
        if ($uid <= 0) return self::no('auth', 'Please sign in.');
        if (self::onBreak($uid, $today)) return self::no('invalid', 'You are already taking a break.');
        if ($until !== '') {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $until) || !checkdate((int) substr($until, 5, 2), (int) substr($until, 8, 2), (int) substr($until, 0, 4))) return self::no('invalid', 'Give the date as YYYY-MM-DD.');
            if ($until <= $today) return self::no('invalid', 'Choose a day after today.');
            if ($until > date('Y-m-d', strtotime($today . ' +' . self::MAX_DAYS . ' days'))) return self::no('invalid', 'A break can be set for up to six months. You can always extend it.');
        }
        $note = trim(mb_substr((string) preg_replace('/\s+/u', ' ', strip_tags($note)), 0, 300));
        Database::pdo()->prepare("INSERT INTO member_breaks (user_id, source, starts_on, until_on, note, created_at) VALUES (?, 'self', ?, ?, ?, ?)")
            ->execute([$uid, $today, $until, $note, gmdate('Y-m-d H:i:s')]);
        AdminAudit::log('people', 'break_start', 'user:' . $uid, 'Took a break' . ($until !== '' ? ' until ' . $until : ''), null, strtolower(trim($email)));
        return ['ok' => true, 'break' => self::current($uid, $today)];
    }

    /** They are back. */
    public static function end(int $uid, string $email, string $today): array
    {
        self::ensure();
        $b = self::current($uid, $today);
        if (!$b) return self::no('invalid', 'You are not on a break.');
        Database::pdo()->prepare('UPDATE member_breaks SET ended_on = ? WHERE id = ?')->execute([$today, $b['id']]);
        AdminAudit::log('people', 'break_end', 'user:' . $uid, 'Came back from a break (' . $b['source'] . ', from ' . $b['starts_on'] . ')', null, strtolower(trim($email)));
        return ['ok' => true];
    }

    /**
     * Once a day from the cron: warn at WARN_DAYS, start the break at CUTOFF_DAYS, end an
     * automatic break once they are active again. $idle: [uid => last active day (Y-m-d)].
     * @return array{warned:int, paused:int, returned:int}
     */
    public static function tick(string $today, ?array $idle = null): array
    {
        self::ensure();
        $pdo = Database::pdo();
        $idle ??= self::lastActive();
        $out = ['warned' => 0, 'paused' => 0, 'returned' => 0];
        foreach ($idle as $uid => $last) {
            $uid = (int) $uid;
            if ($uid <= 0 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $last)) continue;
            $days = (int) floor((strtotime($today) - strtotime((string) $last)) / 86400);
            $b = self::current($uid, $today);
            if ($b) {
                if ($b['source'] === 'auto' && (string) $last >= $b['starts_on']) {
                    $pdo->prepare('UPDATE member_breaks SET ended_on = ? WHERE id = ?')->execute([$today, $b['id']]);
                    AdminAudit::log('people', 'break_end', 'user:' . $uid, 'Back after an automatic break: active on ' . $last, null, 'system');
                    $out['returned']++;
                }
                continue;
            }
            if ($days >= self::CUTOFF_DAYS) {
                $pdo->prepare("INSERT INTO member_breaks (user_id, source, starts_on, note, created_at) VALUES (?, 'auto', ?, ?, ?)")
                    ->execute([$uid, $today, 'No activity since ' . $last, gmdate('Y-m-d H:i:s')]);
                AdminAudit::log('people', 'break_start', 'user:' . $uid, 'Moved to taking a break after ' . $days . ' days with no activity', null, 'system');
                self::tell($uid, 'break_started', 'We have marked you as taking a break',
                    'Nothing is lost: your record and history stay. Meeting invitations pause, and missed meetings do not count against you. Come back any time, with one small step.', $last);
                $out['paused']++;
            } elseif ($days >= self::WARN_DAYS) {
                $ins = $pdo->prepare('INSERT INTO member_break_warnings (user_id, idle_since, sent_on) SELECT ?, ?, ? WHERE NOT EXISTS (SELECT 1 FROM member_break_warnings WHERE user_id = ? AND idle_since = ?)');
                $ins->execute([$uid, $last, $today, $uid, $last]);
                if ($ins->rowCount() < 1) continue;
                $on = date('j F', strtotime($last . ' +' . self::CUTOFF_DAYS . ' days'));
                self::tell($uid, 'break_warning', 'We miss you at Afrovanguard',
                    'It has been a while. One small step keeps you with us: read today’s affirmation, check in with your COI circle or pick up a project. If we do not hear from you by ' . $on . ', we will mark you as taking a break, and you can come back whenever you are ready.', $last);
                $out['warned']++;
            }
        }
        return $out;
    }

    /** What the portal shows: the break, and the steps back. */
    public static function state(int $uid, string $today): array
    {
        return ['break' => self::current($uid, $today), 'steps' => array_map(static fn($s) => ['label' => $s[0], 'url' => $s[1]], self::STEPS), 'max_until' => date('Y-m-d', strtotime($today . ' +' . self::MAX_DAYS . ' days'))];
    }

    public static function status(array $r): int
    {
        return match ((string) ($r['code'] ?? '')) { 'auth' => 401, default => 422 };
    }

    /* ── inside ─────────────────────────────────────────────────────────── */

    /** Members' last active day, from the engagement levels (recomputed daily). */
    private static function lastActive(): array
    {
        if (!Database::tableExists('engage_levels')) return [];
        $out = [];
        foreach (Database::pdo()->query("SELECT l.user_id, l.last_active, u.created_at FROM engage_levels l JOIN lms_users u ON u.id = l.user_id WHERE u.status = 'active'")->fetchAll(PDO::FETCH_ASSOC) as $r)
            $out[(int) $r['user_id']] = (string) ($r['last_active'] !== '' ? $r['last_active'] : substr((string) $r['created_at'], 0, 10));
        return $out;
    }

    private static function tell(int $uid, string $kind, string $title, string $body, string $since): void
    {
        try { Notifications::push($uid, $kind, $title, $body, '/portal/#membership', $kind . '_' . $since); } catch (Throwable $e) {}
        try {
            $st = Database::pdo()->prepare('SELECT name, email FROM lms_users WHERE id = ?');
            $st->execute([$uid]);
            $u = $st->fetch(PDO::FETCH_ASSOC);
            if ($u && filter_var((string) $u['email'], FILTER_VALIDATE_EMAIL) && class_exists('Mailer')) {
                $site = defined('SITE_URL') ? rtrim(SITE_URL, '/') : '';
                $first = trim(explode(' ', trim((string) $u['name']))[0]) ?: 'there';
                Mailer::send((string) $u['email'], $title, Mailer::shell($title, ['Hi ' . htmlspecialchars($first, ENT_QUOTES) . ',', htmlspecialchars($body, ENT_QUOTES)], ['text' => 'Open your portal', 'url' => $site . '/portal/']));
            }
        } catch (Throwable $e) { error_log('[break] mail: ' . $e->getMessage()); }
    }

    private static function no(string $code, string $error): array
    {
        return ['ok' => false, 'code' => $code, 'error' => $error];
    }
}
