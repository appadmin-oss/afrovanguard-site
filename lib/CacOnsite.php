<?php
/**
 * lib/CacOnsite.php — the members who work at CACENTRE day to day (ADR 0087).
 *
 * Most Afrovanguard members never set foot in CACENTRE. They should get
 * Afrovanguard work only. CACENTRE's own work (its tasks, its week of
 * commitments, its Goalspace, and the steps of a goal mirrored from CACENTRE)
 * goes only to the people who are there, the on-site class.
 *
 * Who is on site, in order:
 *
 *   staff 'off'  a staff member said no. The gate cannot overrule them.
 *   staff 'on'   a staff member said yes, whether or not the gate sees them.
 *   the gate     no staff row: they came through the CACENTRE gate (present
 *                or late, lib/GateAttendance.php) on at least
 *                tasks.cac_onsite_gate_days different days in the last
 *                GATE_WINDOW days. The gate is CACENTRE's own record of who
 *                is in the building, so this reuses what CACENTRE knows
 *                instead of asking staff to type it again. 0 turns the gate
 *                route off: staff decide alone.
 *
 * A goal's owner can always work on their own goal's steps: CACENTRE linked
 * them to it.
 *
 * Staff set the mode in the Studio (admin/api.php member_onsite_set): CSRF,
 * the members capability, never their own record, audited.
 */
declare(strict_types=1);

final class CacOnsite
{
    public const MODES = ['on' => 'On site at CACENTRE', 'off' => 'Not on site', 'auto' => 'The gate decides'];
    /** How far back the gate is read. */
    public const GATE_WINDOW = 14;
    public const NOTE_MAX = 300;

    private static bool $ready = false;
    /** @var array<int, array{on:bool, why:string}> */
    private static array $memo = [];
    /** @var array<int, array{cac:bool, author:int}> */
    private static array $goals = [];

    public static function ensure(): void
    {
        if (self::$ready) return;
        self::$ready = true;
        require_once AV_ROOT . '/lib/Migrations.php';
        Migrations::runSql(Database::pdo(), AV_ROOT . '/db/migrations/0049_cac_onsite.main.sql');
    }

    /** For tests and after a change: forget what was read. */
    public static function forget(): void { self::$memo = []; self::$goals = []; }

    /** How many gate days in the window make someone on site. 0: staff decide alone. */
    public static function gateDays(): int
    {
        return class_exists('AvRules') ? max(0, AvRules::int('tasks.cac_onsite_gate_days')) : 3;
    }

    /** True when this member is in the on-site class. */
    public static function is(int $uid, ?int $now = null): bool
    {
        return self::state($uid, $now)['on'];
    }

    /** ['on' => bool, 'why' => 'staff'|'gate'|'off'|'', 'mode' => on|off|auto, 'gate_days' => int, 'note' => string] */
    public static function state(int $uid, ?int $now = null): array
    {
        if ($uid <= 0) return ['on' => false, 'why' => '', 'mode' => 'auto', 'gate_days' => 0, 'note' => ''];
        if ($now === null && isset(self::$memo[$uid])) return self::$memo[$uid];
        self::ensure();
        $st = Database::pdo()->prepare('SELECT mode, note FROM member_cac_onsite WHERE user_id = ?');
        $st->execute([$uid]);
        $row = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        $mode = $row ? (string) $row['mode'] : 'auto';
        $days = self::gateCount($uid, $now);
        $need = self::gateDays();
        $out = match ($mode) {
            'on'  => ['on' => true, 'why' => 'staff'],
            'off' => ['on' => false, 'why' => 'off'],
            default => ($need > 0 && $days >= $need) ? ['on' => true, 'why' => 'gate'] : ['on' => false, 'why' => ''],
        };
        $out += ['mode' => $mode, 'gate_days' => $days, 'note' => (string) ($row['note'] ?? '')];
        if ($now === null) self::$memo[$uid] = $out;
        return $out;
    }

    /** Days in the window the gate saw them in (present or late). */
    public static function gateCount(int $uid, ?int $now = null): int
    {
        if (!class_exists('GateAttendance')) return 0;
        try {
            GateAttendance::ensure();
            $to = gmdate('Y-m-d', $now ?? time());
            $from = gmdate('Y-m-d', ($now ?? time()) - (self::GATE_WINDOW - 1) * 86400);
            $st = Database::pdo()->prepare("SELECT COUNT(DISTINCT day) FROM gate_attendance WHERE member_id = ? AND status IN ('present','late') AND day >= ? AND day <= ?");
            $st->execute([$uid, $from, $to]);
            return (int) $st->fetchColumn();
        } catch (Throwable $e) { return 0; }
    }

    /** Is this a goal mirrored from CACENTRE, and whose is it. */
    public static function goal(int $goalId): array
    {
        if ($goalId <= 0) return ['cac' => false, 'author' => 0];
        if (isset(self::$goals[$goalId])) return self::$goals[$goalId];
        $out = ['cac' => false, 'author' => 0];
        try {
            if (Database::tableExists('team_goals') && Database::columnExists('team_goals', 'cac_goal_id')) {
                $st = Database::pdo()->prepare('SELECT cac_goal_id, author_id FROM team_goals WHERE id = ?');
                $st->execute([$goalId]);
                if ($r = $st->fetch(PDO::FETCH_ASSOC)) $out = ['cac' => (int) $r['cac_goal_id'] > 0, 'author' => (int) $r['author_id']];
            }
        } catch (Throwable $e) {}
        return self::$goals[$goalId] = $out;
    }

    /**
     * May this person be given (or take, or see in the pool) a task under this goal?
     * Afrovanguard work: anybody. CACENTRE work: the on-site class, and the goal's owner.
     */
    public static function mayWork(int $uid, int $goalId): bool
    {
        $g = self::goal($goalId);
        if (!$g['cac']) return true;
        return $uid > 0 && ($uid === $g['author'] || self::is($uid));
    }

    /** The refusal a person sees when CACENTRE work is not theirs. */
    public static function refusal(string $name = ''): string
    {
        return ($name !== '' ? $name . ' does' : 'You do') . ' not work at CACENTRE day to day, so CACENTRE tasks do not go to ' . ($name !== '' ? 'them' : 'you') . '. Staff can add people to the on-site list in the Studio.';
    }

    /**
     * Staff set someone's mode. Never their own record. Returns ['ok', 'state'] or a refusal.
     */
    public static function set(int $uid, string $mode, string $note, string $actor, int $actorUid): array
    {
        self::ensure();
        if (!isset(self::MODES[$mode])) return ['ok' => false, 'code' => 'invalid', 'error' => 'Choose on site, not on site, or let the gate decide.'];
        if ($uid <= 0) return ['ok' => false, 'code' => 'invalid', 'error' => 'Choose a member.'];
        if ($actorUid > 0 && $actorUid === $uid && !AdminRoles::alone($actorUid, 'cac', 'Set their own on-site mode: ' . $mode, 'user:' . $uid)) return ['ok' => false, 'code' => 'own_record', 'error' => 'This is your own record. Another member of staff sets it.'];
        $u = Database::pdo()->prepare('SELECT name FROM lms_users WHERE id = ?');
        $u->execute([$uid]);
        $name = $u->fetchColumn();
        if ($name === false) return ['ok' => false, 'code' => 'not_found', 'error' => 'That member is not here any more.'];
        $note = mb_substr(trim((string) preg_replace('/\s+/u', ' ', strip_tags($note))), 0, self::NOTE_MAX);
        $was = self::state($uid)['mode'];
        $pdo = Database::pdo();
        if ($mode === 'auto') {
            $pdo->prepare('DELETE FROM member_cac_onsite WHERE user_id = ?')->execute([$uid]);
        } else {
            $now = gmdate('Y-m-d H:i:s');
            $up = $pdo->prepare('UPDATE member_cac_onsite SET mode = ?, note = ?, set_by = ?, set_at = ? WHERE user_id = ?');
            $up->execute([$mode, $note, mb_substr($actor, 0, 191), $now, $uid]);
            if ($up->rowCount() === 0) {
                $pdo->prepare('INSERT INTO member_cac_onsite (user_id, mode, note, set_by, set_at) VALUES (?,?,?,?,?)')->execute([$uid, $mode, $note, mb_substr($actor, 0, 191), $now]);
            }
        }
        unset(self::$memo[$uid]);
        if (class_exists('TaskMatch')) TaskMatch::forget();
        AdminAudit::log('people', 'cac_onsite_set', 'user:' . $uid, trim((string) $name) . ': ' . self::MODES[$mode] . ($note !== '' ? ' (' . $note . ')' : ''), null, $actor,
            AdminAudit::changes(['mode' => $was], ['mode' => $mode]));
        return ['ok' => true, 'state' => self::state($uid)];
    }

    /** The on-site class now, for the Studio: [['id','name','why','gate_days','mode','note']]. */
    public static function roster(?int $now = null): array
    {
        self::ensure();
        $ids = array_map('intval', Database::pdo()->query("SELECT user_id FROM member_cac_onsite")->fetchAll(PDO::FETCH_COLUMN) ?: []);
        if (self::gateDays() > 0 && class_exists('GateAttendance')) {
            try {
                GateAttendance::ensure();
                $st = Database::pdo()->prepare("SELECT DISTINCT member_id FROM gate_attendance WHERE status IN ('present','late') AND day >= ?");
                $st->execute([gmdate('Y-m-d', ($now ?? time()) - (self::GATE_WINDOW - 1) * 86400)]);
                $ids = array_merge($ids, array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN) ?: []));
            } catch (Throwable $e) {}
        }
        $out = [];
        $nm = Database::pdo()->prepare('SELECT name FROM lms_users WHERE id = ?');
        foreach (array_unique($ids) as $id) {
            $s = self::state($id, $now);
            if ($s['mode'] === 'auto' && !$s['on']) continue;
            $nm->execute([$id]);
            $out[] = ['id' => $id, 'name' => trim((string) $nm->fetchColumn()), 'on' => $s['on'], 'why' => $s['why'], 'mode' => $s['mode'], 'gate_days' => $s['gate_days'], 'note' => $s['note']];
        }
        usort($out, static fn($a, $b) => [$b['on'], $a['name']] <=> [$a['on'], $b['name']]);
        return $out;
    }
}
