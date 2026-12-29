<?php
/**
 * lib/MemberStatus.php — one membership status per person, from one rule (ADR 0060).
 *
 * "Inactive" used to mean five things (EngageLevels, MemberBreak's 75/90 days,
 * the roster's dormant segment, the People desk's 30/90 days, the Quest's 30
 * days). The status here has ONE source: the engagement level EngageLevels
 * works out every morning from sign-ins, check-ins and replies. Nothing else
 * decides whether somebody is active.
 *
 *   new        joined in the last fortnight
 *   active     active or a champion
 *   at_risk    quiet for a month or more
 *   inactive   quiet for two months or more (the level's dormant or resting)
 *   returning  active again after being inactive, for RETURNING_DAYS
 *   alumni     moved on, and still part of the community: set by staff, never by the rule
 *
 * Mentor, instructor and the rest are not statuses: they are appointments
 * (lib/Appointments.php). A person is "inactive" and "a mentor on STS" at once.
 *
 * Every change is logged (member_status_log), so "how many came back this
 * quarter" is a count, not a guess.
 */
declare(strict_types=1);

final class MemberStatus
{
    public const STATUSES = [
        'new'       => 'New member',
        'active'    => 'Active',
        'at_risk'   => 'Going quiet',
        'inactive'  => 'Inactive',
        'returning' => 'Returning',
        'alumni'    => 'Alumni & partner',
    ];
    /** How long somebody who came back counts as returning. */
    public const RETURNING_DAYS = 60;
    public const NOTE_MAX = 300;

    private static bool $ready = false;

    public static function ensure(): void
    {
        if (self::$ready) return;
        self::$ready = true;
        Appointments::ensure();   // one schema file for the spine
        EngageLevels::ensure();
    }

    /** The status an engagement level gives, after $prev (held since $prevSince). */
    public static function derive(string $level, string $prev = '', string $prevSince = '', string $today = ''): string
    {
        $today = $today !== '' ? $today : self::today();
        switch ($level) {
            case 'new': return 'new';
            case 'at_risk': return 'at_risk';
            case 'dormant':
            case 'sunset': return 'inactive';
        }
        /* active or champion */
        if ($prev === 'inactive') return 'returning';
        if ($prev === 'returning' && $prevSince !== '' && self::daysBetween($prevSince, $today) < self::RETURNING_DAYS) return 'returning';
        return 'active';
    }

    /** One person's status: the kept one, else worked out now. */
    public static function of(int $uid): string
    {
        $r = self::row($uid);
        if ($r) return (string) $r['status'];
        return self::derive(class_exists('EngageLevels') ? EngageLevels::levelOf($uid) : 'active');
    }

    public static function label(string $status): string { return self::STATUSES[$status] ?? self::STATUSES['active']; }

    /** Every member with an engagement level, once a day after the levels (lib/Engage.php's tick). */
    public static function sweep(?string $today = null): array
    {
        self::ensure();
        $today ??= self::today();
        $pdo = Database::pdo();
        $rows = $pdo->query('SELECT e.user_id, e.level, s.status, s.since, s.manual FROM engage_levels e LEFT JOIN member_status s ON s.user_id = e.user_id')->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $changed = 0;
        foreach ($rows as $r) {
            if ((int) ($r['manual'] ?? 0) === 1) continue;   // alumni: staff decided
            $uid = (int) $r['user_id'];
            $prev = (string) ($r['status'] ?? '');
            $next = self::derive((string) $r['level'], $prev, (string) ($r['since'] ?? ''), $today);
            if ($next === $prev) continue;
            self::write($uid, $prev, $next, $today, false, '', 'system:engagement');
            $changed++;
        }
        return ['ok' => true, 'checked' => count($rows), 'changed' => $changed, 'counts' => self::counts()];
    }

    /**
     * Mark somebody as alumni (moved on, still part of the community), or take it off.
     * Never on your own record; a few words of why, either way.
     */
    public static function setAlumni(int $uid, bool $on, string $note, string $actor, int $actorUid = 0): array
    {
        self::ensure();
        if ($actorUid > 0 && $uid === $actorUid && !AdminRoles::alone($actorUid, 'members', ($on ? 'Marked themselves alumni' : 'Took alumni off their own record'), 'user:' . $uid)) return self::no('own_record', 'Somebody else changes your own membership status.');
        $st = Database::pdo()->prepare('SELECT id, name FROM lms_users WHERE id = ?');
        $st->execute([$uid]);
        $u = $st->fetch(PDO::FETCH_ASSOC);
        if (!$u) return self::no('not_found', 'No such member.');
        $note = mb_substr(trim((string) preg_replace('/\s+/u', ' ', strip_tags($note))), 0, self::NOTE_MAX + 1);
        if (mb_strlen($note) < 5) return self::no('invalid', $on ? 'Say a few words about them (what they did, when they moved on).' : 'Say why they are no longer alumni.');
        if (mb_strlen($note) > self::NOTE_MAX) return self::no('invalid', 'Keep the note under ' . self::NOTE_MAX . ' characters.');
        $r = self::row($uid);
        $prev = $r ? (string) $r['status'] : self::of($uid);
        $isAlumni = $r && (int) $r['manual'] === 1;
        if ($on === $isAlumni) return ['ok' => true, 'unchanged' => true, 'status' => $prev];
        $next = $on ? 'alumni' : self::derive(EngageLevels::levelOf($uid), '', '', self::today());
        self::write($uid, $prev, $next, self::today(), $on, $note, $actor);
        AdminAudit::log('people', $on ? 'alumni_on' : 'alumni_off', 'member:' . $uid,
            ($on ? 'Marked ' . $u['name'] . ' as alumni & partner: ' : 'Took ' . $u['name'] . ' off alumni & partner: ') . $note, null, $actor,
            AdminAudit::changes(['status' => $prev], ['status' => $next]));
        return ['ok' => true, 'status' => $next];
    }

    /** How many in each status. */
    public static function counts(): array
    {
        self::ensure();
        $out = array_fill_keys(array_keys(self::STATUSES), 0);
        foreach (Database::pdo()->query('SELECT status, COUNT(*) AS n FROM member_status GROUP BY status')->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            if (isset($out[$r['status']])) $out[$r['status']] = (int) $r['n'];
        }
        return $out;
    }

    /** People who moved from inactive to returning since $from (Y-m-d): the reactivation count. */
    public static function returnedSince(string $from): int
    {
        self::ensure();
        $st = Database::pdo()->prepare("SELECT COUNT(DISTINCT user_id) FROM member_status_log WHERE from_status = 'inactive' AND to_status = 'returning' AND day >= ?");
        $st->execute([$from]);
        return (int) $st->fetchColumn();
    }

    /** A person's status history, newest first. */
    public static function history(int $uid, int $limit = 20): array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT from_status, to_status, day, by_who, note FROM member_status_log WHERE user_id = ? ORDER BY id DESC LIMIT ' . max(1, min(200, $limit)));
        $st->execute([$uid]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    private static function row(int $uid): ?array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT * FROM member_status WHERE user_id = ?');
        $st->execute([$uid]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    }

    private static function write(int $uid, string $from, string $to, string $day, bool $manual, string $note, string $by): void
    {
        $pdo = Database::pdo();
        $pdo->prepare('DELETE FROM member_status WHERE user_id = ?')->execute([$uid]);
        $pdo->prepare('INSERT INTO member_status (user_id, status, since, manual, note, updated_at) VALUES (?,?,?,?,?,?)')
            ->execute([$uid, $to, $day, $manual ? 1 : 0, $note, gmdate('Y-m-d H:i:s')]);
        $pdo->prepare('INSERT INTO member_status_log (user_id, from_status, to_status, day, by_who, note) VALUES (?,?,?,?,?,?)')
            ->execute([$uid, $from, $to, $day, mb_substr($by, 0, 191), $note]);
    }

    private static function daysBetween(string $a, string $b): int
    {
        try { return (int) floor(((new DateTimeImmutable($b))->getTimestamp() - (new DateTimeImmutable($a))->getTimestamp()) / 86400); }
        catch (Throwable $e) { return 0; }
    }

    private static function today(): string { return class_exists('Engage') ? Engage::hqToday() : gmdate('Y-m-d'); }
    private static function no(string $code, string $error): array { return ['ok' => false, 'code' => $code, 'error' => $error]; }
}
