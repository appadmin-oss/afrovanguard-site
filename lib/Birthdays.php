<?php
/**
 * lib/Birthdays.php — members' birthdays.
 *
 * The team directory (lib/people.php) has always had birthdays, for the
 * people on the public Team page. Members' accounts did not, so nothing that
 * knows a member — the portal, the CACENTRE gate — could wish them a happy
 * birthday. This is that, kept small:
 *
 *   lms_users.birthday    'MM-DD' — the day that is celebrated
 *   lms_users.birth_year  optional; 0 when the member would rather not say
 *
 * Month and day are stored apart from the year on purpose: a celebration
 * needs only the day, and a member can give that without giving their age.
 * Somebody born on 29 February is celebrated on the 28th in other years.
 *
 * The office records it: in the Studio's Members list, and for NGV
 * participants on the NGV console (Enrolment, or the attendance page). A
 * member may also give the day and month once, when they join (claim(), ADR
 * 0082). Once a birthday is recorded only the office changes it: the gate
 * gives points on the day, so a date a member could move would be points on
 * demand. A member sees what was recorded on their Account card. It is never shown to other members and never sent to
 * the CACENTRE gate: the gate is told only that today is somebody's birthday,
 * by the points.
 */
declare(strict_types=1);

final class Birthdays
{
    private const SENT_META = 'member_bday_sent';
    private static bool $ready = false;

    public static function ensure(): void
    {
        if (self::$ready) return; self::$ready = true;
        $pdo = Database::pdo();
        foreach (['birthday' => "VARCHAR(5) NOT NULL DEFAULT ''", 'birth_year' => 'INTEGER NOT NULL DEFAULT 0'] as $col => $decl) {
            if (!Database::columnExists('lms_users', $col)) {
                try { $pdo->exec('ALTER TABLE lms_users ADD COLUMN ' . $col . ' ' . $decl); }
                catch (Throwable $e) { /* raced or already present */ }
            }
        }
        try { Database::execSchema($pdo, 'CREATE INDEX IF NOT EXISTS idx_lms_users_birthday ON lms_users(birthday)'); } catch (Throwable $e) { /* already there */ }
    }

    /** @return array{birthday:string, year:int}|null */
    public static function of(int $userId): ?array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT birthday, birth_year FROM lms_users WHERE id = ?');
        $st->execute([$userId]);
        $r = $st->fetch();
        if (!$r || (string) $r['birthday'] === '') return null;
        return ['birthday' => (string) $r['birthday'], 'year' => (int) $r['birth_year']];
    }

    /**
     * Set or clear a birthday. Takes 'YYYY-MM-DD' (from a date picker) or
     * 'MM-DD' (no year), and an empty string to remove it.
     */
    public static function set(int $userId, string $value, bool $keepYear = true): array
    {
        self::ensure();
        $value = trim($value);
        if ($value === '') {
            Database::pdo()->prepare("UPDATE lms_users SET birthday = '', birth_year = 0 WHERE id = ?")->execute([$userId]);
            return ['ok' => true, 'birthday' => null];
        }
        $year = 0;
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m)) { $year = (int) $m[1]; $md = $m[2] . '-' . $m[3]; }
        elseif (preg_match('/^(\d{2})-(\d{2})$/', $value, $m)) { $md = $m[1] . '-' . $m[2]; }
        else return ['ok' => false, 'error' => 'Give the date, like 1998-07-14 — or 07-14 without the year.'];
        [$mm, $dd] = array_map('intval', explode('-', $md));
        if (!checkdate($mm, $dd, 2024)) return ['ok' => false, 'error' => 'That is not a real date.'];   // 2024: a leap year, so 29 Feb is allowed
        $nowY = (int) gmdate('Y');
        if ($year !== 0 && ($year < $nowY - 110 || $year > $nowY - 5 || !checkdate($mm, $dd, $year))) return ['ok' => false, 'error' => 'Check the year.'];
        if (!$keepYear) $year = 0;
        Database::pdo()->prepare('UPDATE lms_users SET birthday = ?, birth_year = ? WHERE id = ?')->execute([$md, $year, $userId]);
        return ['ok' => true, 'birthday' => $md, 'year' => $year];
    }

    /**
     * The member's own answer when they join: day and month, no year, both or
     * neither. Only while nothing is recorded; the same date again is fine, any
     * other date is the office's to change. Empty is "rather not say".
     */
    public static function checkClaim(int $userId, int $month, int $day): ?string
    {
        if ($month === 0 && $day === 0) return null;
        if ($month < 1 || $month > 12 || $day < 1 || $day > 31) return 'Choose both the day and the month, or leave both empty.';
        if (!checkdate($month, $day, 2024)) return 'That is not a real date.';
        $cur = self::of($userId);
        if ($cur !== null && $cur['birthday'] !== sprintf('%02d-%02d', $month, $day)) return 'Your birthday is already recorded as ' . self::label(['birthday' => $cur['birthday'], 'year' => 0]) . '. Ask the office to change it.';
        return null;
    }

    public static function claim(int $userId, int $month, int $day): array
    {
        if (($e = self::checkClaim($userId, $month, $day)) !== null) return ['ok' => false, 'error' => $e];
        if (($month === 0 && $day === 0) || self::of($userId) !== null) return ['ok' => true, 'birthday' => self::of($userId)['birthday'] ?? null];
        return self::set($userId, sprintf('%02d-%02d', $month, $day));
    }

    /** Is $day (Y-m-d) this member's birthday? 29 February falls on the 28th in other years. */
    public static function isOn(int $userId, string $day): bool
    {
        $b = self::of($userId);
        return $b !== null && self::matches($b['birthday'], $day);
    }

    public static function matches(string $md, string $day): bool
    {
        if (!preg_match('/^(\d{4})-(\d{2}-\d{2})$/', $day, $m)) return false;
        if ($md === $m[2]) return true;
        $leap = checkdate(2, 29, (int) $m[1]);
        return $md === '02-29' && !$leap && $m[2] === '02-28';
    }

    /** Members whose birthday is $day. @return array<int, array{id:int,name:string,email:string}> */
    public static function on(string $day): array
    {
        self::ensure();
        $mds = [substr($day, 5)];
        if (substr($day, 5) === '02-28' && !checkdate(2, 29, (int) substr($day, 0, 4))) $mds[] = '02-29';
        $in = implode(',', array_fill(0, count($mds), '?'));
        $st = Database::pdo()->prepare("SELECT id, name, email FROM lms_users WHERE status = 'active' AND birthday IN ({$in})");
        $st->execute($mds);
        /* Never someone who has passed (ADR 0117): no email, wishes, gift or card. */
        $late = self::lateEmails();
        return array_values(array_filter($st->fetchAll() ?: [], static fn($r) => !in_array(strtolower(trim((string) ($r['email'] ?? ''))), $late, true)));
    }

    /** The emails of people marked late on the People page (ADR 0117). */
    public static function lateEmails(): array
    {
        try {
            if (!function_exists('av_team_late_emails')) require_once AV_ROOT . '/lib/people.php';
            return av_team_late_emails(Database::pdo());
        } catch (Throwable $e) { error_log('[birthdays] late list: ' . $e->getMessage()); return []; }
    }

    /** How a birthday reads to its owner: "14 July 1998", or "14 July". */
    public static function label(?array $b): string
    {
        if (!$b) return '';
        [$mm, $dd] = array_map('intval', explode('-', $b['birthday']));
        $s = $dd . ' ' . date('F', mktime(0, 0, 0, $mm, 1, 2024));
        return $b['year'] ? $s . ' ' . $b['year'] : $s;
    }

    /** A failed birthday email is tried again on later cron runs, this many times a day. */
    public const EMAIL_TRIES = 3;

    /**
     * Email today's birthday members the birthday letter (Notify::birthday, ADR 0113),
     * once each per day. Somebody also on the Team page is left to that email, so
     * nobody gets two. A member counts as done only when the email went: one that
     * failed is tried again on the next run, up to EMAIL_TRIES a day. Safe on every tick.
     */
    public static function emailToday(?string $day = null): int
    {
        $day = $day ?? (function_exists('av_today_tz') ? av_today_tz() : date('Y-m-d'));
        $people = self::on($day);
        if (!$people) return 0;
        $sent = []; $tries = [];
        try {
            $d = json_decode((string) (Database::metaGet(self::SENT_META) ?? ''), true);
            if (is_array($d) && ($d['date'] ?? '') === $day) {
                $sent = array_map('intval', (array) ($d['ids'] ?? []));
                foreach ((array) ($d['tries'] ?? []) as $k => $v) $tries[(int) $k] = (int) $v;
            }
        } catch (Throwable $e) { /* start fresh */ }
        $team = [];
        try { if (function_exists('av_birthdays_on')) foreach (av_birthdays_on(Database::pdo(), substr($day, 5)) as $t) $team[] = strtolower(trim((string) ($t['email'] ?? ''))); }
        catch (Throwable $e) { /* no team table */ }
        $n = 0;
        foreach ($people as $p) {
            $id = (int) $p['id'];
            if (in_array($id, $sent, true) || ($tries[$id] ?? 0) >= self::EMAIL_TRIES) continue;
            if (in_array(strtolower((string) $p['email']), $team, true)) { $sent[] = $id; continue; }
            $ok = class_exists('Notify') && Notify::birthday(['uid' => $id, 'name' => (string) $p['name'], 'email' => (string) $p['email']], $day);
            if ($ok) { $sent[] = $id; $n++; unset($tries[$id]); }
            else $tries[$id] = ($tries[$id] ?? 0) + 1;
        }
        try { Database::metaSet(self::SENT_META, json_encode(['date' => $day, 'ids' => array_values(array_unique($sent)), 'tries' => (object) $tries])); } catch (Throwable $e) { /* best effort */ }
        return $n;
    }
}
