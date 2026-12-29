<?php
/**
 * lib/EngageLists.php — who a message goes to.
 *
 * A list is a saved filter plus people added or taken off by hand, so it stays
 * current as members join, move centre or change level:
 *   centres      any of these centres (member_profiles.centre)
 *   levels       any of these member levels (O, A, B … — lms_users.level)
 *   engagement   any of these message levels (lib/EngageLevels.php)
 *   who          'vanguards' (NGV participants) | 'volunteers' (an active placement) | '' everyone
 *   joined_from / joined_to   first day on or between (Y-m-d)
 *   include / exclude          member ids added or taken off by hand (exclude wins)
 * The built-in list "All members" (id 0) needs no row. Resolution always starts
 * from Engage::members(), so a suspended or departed member is never on a list.
 */
declare(strict_types=1);

final class EngageLists
{
    private static bool $ready = false;

    public static function ensure(): void
    {
        if (self::$ready) return; self::$ready = true;
        Database::execSchema(Database::pdo(), "CREATE TABLE IF NOT EXISTS engage_lists (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name VARCHAR(80) NOT NULL DEFAULT '',
            description VARCHAR(300) NOT NULL DEFAULT '',
            rules TEXT,
            include_ids TEXT,
            exclude_ids TEXT,
            created_by VARCHAR(160) NOT NULL DEFAULT '',
            updated_at VARCHAR(32) NOT NULL DEFAULT ''
        )");
    }

    private static function ids(mixed $v): array
    {
        $a = is_array($v) ? $v : preg_split('/[\s,;]+/', (string) $v);
        return array_values(array_unique(array_filter(array_map('intval', (array) $a), static fn($i) => $i > 0)));
    }

    private static function row(array $r): array
    {
        return ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'description' => (string) $r['description'],
            'rules' => json_decode((string) ($r['rules'] ?? '{}'), true) ?: [], 'include' => self::ids((string) ($r['include_ids'] ?? '')),
            'exclude' => self::ids((string) ($r['exclude_ids'] ?? '')), 'created_by' => (string) $r['created_by'], 'updated_at' => (string) $r['updated_at']];
    }

    public static function all(): array
    {
        self::ensure();
        $rows = array_map([self::class, 'row'], Database::pdo()->query('SELECT * FROM engage_lists ORDER BY name')->fetchAll(PDO::FETCH_ASSOC));
        array_unshift($rows, ['id' => 0, 'name' => 'All members', 'description' => 'Every active member.', 'rules' => [], 'include' => [], 'exclude' => [], 'created_by' => '', 'updated_at' => '']);
        return $rows;
    }

    public static function get(int $id): ?array
    {
        if ($id === 0) return self::all()[0];
        self::ensure();
        $st = Database::pdo()->prepare('SELECT * FROM engage_lists WHERE id = ?');
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ? self::row($r) : null;
    }

    private static function cleanRules(array $in): array
    {
        $list = static fn($v) => array_values(array_filter(array_map(static fn($s) => trim(mb_substr((string) $s, 0, 60)), is_array($v) ? $v : explode(',', (string) $v)), static fn($s) => $s !== ''));
        $r = [];
        if ($c = $list($in['centres'] ?? [])) $r['centres'] = $c;
        if ($l = $list($in['levels'] ?? [])) $r['levels'] = array_map('strtoupper', $l);
        if ($e = array_values(array_intersect(EngageLevels::LEVELS, $list($in['engagement'] ?? [])))) $r['engagement'] = $e;
        if (in_array($in['who'] ?? '', ['vanguards', 'volunteers', 'gift_unclaimed'], true)) $r['who'] = $in['who'];
        foreach (self::DATE_RULES as $k) if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($in[$k] ?? '')) && checkdate((int) substr((string) $in[$k], 5, 2), (int) substr((string) $in[$k], 8, 2), (int) substr((string) $in[$k], 0, 4))) $r[$k] = $in[$k];
        if (in_array($in['has_phone'] ?? '', ['yes', 'no'], true)) $r['has_phone'] = $in['has_phone'];
        return $r;
    }

    /**
     * Rules that take a date (ADR 0151 adds the last five): joined; checked in at a centre between two days;
     * no check-in since a day; active (a click, reply, read, sign-in, visit or check-in) since a day; quiet since a day.
     */
    public const DATE_RULES = ['joined_from', 'joined_to', 'attended_from', 'attended_to', 'not_attended_since', 'active_since', 'quiet_since'];

    /** The rules a list can hold, for the AI that turns a description into rules (EngageAi::audience). */
    public static function ruleKeys(): array
    {
        return ['centres' => 'list of centre names', 'levels' => 'list of membership levels', 'engagement' => 'list of: ' . implode(', ', EngageLevels::LEVELS),
            'who' => 'one of: vanguards, volunteers, gift_unclaimed', 'joined_from' => 'date', 'joined_to' => 'date',
            'attended_from' => 'date: checked in at a centre on or after', 'attended_to' => 'date: checked in at a centre on or before (with attended_from: between)',
            'not_attended_since' => 'date: no check-in at a centre on or after', 'active_since' => 'date: did anything (click, reply, sign-in, visit, check-in) on or after',
            'quiet_since' => 'date: did nothing on or after', 'has_phone' => 'yes or no'];
    }

    /** Ids from one query, as a set; empty when the table is not there yet. */
    private static function idSet(string $sql, array $args): array
    {
        try { $st = Database::pdo()->prepare($sql); $st->execute($args); return array_flip(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN))); }
        catch (Throwable $e) { return []; }
    }

    /** Add (id 0) or change a list. */
    public static function save(int $id, array $in, string $by): array
    {
        self::ensure();
        $name = trim(mb_substr((string) ($in['name'] ?? ''), 0, 80));
        if (mb_strlen($name) < 2) return ['ok' => false, 'error' => 'Give the list a name.'];
        if (mb_strtolower($name) === 'all members') return ['ok' => false, 'error' => '“All members” is built in. Choose another name.'];
        $dup = Database::pdo()->prepare('SELECT id FROM engage_lists WHERE LOWER(name) = LOWER(?) AND id <> ?');
        $dup->execute([$name, $id]);
        if ($dup->fetchColumn()) return ['ok' => false, 'error' => 'There is already a list called “' . $name . '”. Edit that one, or choose another name.'];
        $rules = self::cleanRules((array) ($in['rules'] ?? []));
        $inc = implode(',', self::ids($in['include'] ?? $in['include_ids'] ?? [])); $exc = implode(',', self::ids($in['exclude'] ?? $in['exclude_ids'] ?? []));
        $desc = trim(mb_substr((string) ($in['description'] ?? ''), 0, 300));
        $db = Database::pdo();
        if ($id > 0) {
            $old = self::get($id);
            if (!$old) return ['ok' => false, 'error' => 'No such list.'];
            /* Who a message reaches was part of what was approved (ADR 0152): a list going out now cannot change,
               and an approved message on a changed list goes back for approval. */
            $changed = $old['rules'] != $rules || implode(',', $old['include']) !== $inc || implode(',', $old['exclude']) !== $exc;
            if ($changed) {
                $st = $db->prepare("SELECT COUNT(*) FROM engage_broadcasts WHERE list_id = ? AND status = 'sending'");
                try { $st->execute([$id]); if ((int) $st->fetchColumn() > 0) return ['ok' => false, 'error' => 'A broadcast is going out to this list now. Change the list once it has finished, or make a new list.']; } catch (Throwable $e) {}
            }
            $db->prepare('UPDATE engage_lists SET name = ?, description = ?, rules = ?, include_ids = ?, exclude_ids = ?, updated_at = ? WHERE id = ?')
               ->execute([$name, $desc, json_encode($rules), $inc, $exc, Engage::stamp(), $id]);
        } else {
            $db->prepare('INSERT INTO engage_lists (name, description, rules, include_ids, exclude_ids, created_by, updated_at) VALUES (?,?,?,?,?,?,?)')
               ->execute([$name, $desc, json_encode($rules), $inc, $exc, mb_substr($by, 0, 160), Engage::stamp()]);
            $id = (int) $db->lastInsertId();
        }
        $back = 0;
        if (!empty($changed)) {
            $up = $db->prepare("UPDATE engage_broadcasts SET status = 'draft', approved_by = '', approved_at = '' WHERE list_id = ? AND status = 'approved'");
            try { $up->execute([$id]); $back = $up->rowCount(); } catch (Throwable $e) {}

        }
        if (class_exists('AdminAudit')) AdminAudit::log('engage', 'list.save', '#' . $id, $name . ' ' . json_encode($rules) . ($back ? ' · ' . $back . ' approved message(s) back to draft' : ''), null, $by);
        return ['ok' => true, 'list' => self::get($id), 'count' => count(self::members($id)), 'unapproved' => $back];
    }

    public static function delete(int $id, string $by): array
    {
        self::ensure();
        if ($id <= 0) return ['ok' => false, 'error' => '“All members” cannot be removed.'];
        $st = Database::pdo()->prepare("SELECT COUNT(*) FROM engage_broadcasts WHERE list_id = ? AND status IN ('draft','approved','sending')");
        try { $st->execute([$id]); if ((int) $st->fetchColumn() > 0) return ['ok' => false, 'error' => 'A broadcast waiting to go out uses this list. Change or remove the broadcast first.']; } catch (Throwable $e) {}
        Database::pdo()->prepare('DELETE FROM engage_lists WHERE id = ?')->execute([$id]);
        if (class_exists('AdminAudit')) AdminAudit::log('engage', 'list.delete', '#' . $id, '', null, $by);
        return ['ok' => true];
    }

    /** The members on a list now: rows from Engage::members(). */
    public static function members(int $id): array
    {
        $l = self::get($id);
        if (!$l) return [];
        if ($id === 0) return Engage::members();
        return self::filter($l);
    }

    /**
     * Who a set of rules would reach, before anything is saved (ADR 0151): the cleaned rules, the count,
     * and up to eight names for staff to check. Staff screens only.
     */
    public static function preview(array $rules): array
    {
        $clean = self::cleanRules($rules);
        if (!$clean) return ['ok' => false, 'error' => 'Those rules would match every member. Use “All members”, or describe the list more narrowly.', 'rules' => []];
        $m = self::filter(['rules' => $clean, 'include' => [], 'exclude' => []]);
        return ['ok' => true, 'rules' => $clean, 'count' => count($m), 'sample' => array_map(static fn($x) => (string) $x['name'], array_slice($m, 0, 8))];
    }

    /** The members a list's rules, additions and leavings-out give. */
    private static function filter(array $l): array
    {
        $all = Engage::members();
        $r = $l['rules'];
        $vanguards = ($r['who'] ?? '') === 'vanguards' && class_exists('MemberRoster') ? MemberRoster::vanguardIds() : [];
        $volunteers = [];
        if (($r['who'] ?? '') === 'volunteers') {
            try { $volunteers = array_flip(array_map('intval', Database::pdo()->query("SELECT DISTINCT user_id FROM vol_assignments WHERE status = 'active'")->fetchAll(PDO::FETCH_COLUMN))); } catch (Throwable $e) {}
        }
        /* Members who have not claimed this season's holiday gift (lib/HolidayGift.php, ADR 0124): the reminders. */
        $claimed = ($r['who'] ?? '') === 'gift_unclaimed' && class_exists('HolidayGift') ? HolidayGift::claimedIds() : [];
        $extra = [];
        if (!empty($r['centres']) || !empty($r['levels'])) {
            try {
                foreach (Database::pdo()->query('SELECT u.id, u.level, p.centre FROM lms_users u LEFT JOIN member_profiles p ON p.user_id = u.id')->fetchAll(PDO::FETCH_ASSOC) as $x) $extra[(int) $x['id']] = $x;
            } catch (Throwable $e) {}
        }
        /* Attendance, activity and phone rules (ADR 0151), each one query. */
        $attended = null; $attendedSince = null; $lastActive = null; $phones = null;
        if (!empty($r['attended_from']) || !empty($r['attended_to'])) {
            $attended = self::idSet("SELECT DISTINCT member_id FROM gate_attendance WHERE status IN ('present','late') AND day >= ? AND day <= ?", [$r['attended_from'] ?? '0000-00-00', $r['attended_to'] ?? '9999-12-31']);
        }
        if (!empty($r['not_attended_since'])) $attendedSince = self::idSet("SELECT DISTINCT member_id FROM gate_attendance WHERE status IN ('present','late') AND day >= ?", [$r['not_attended_since']]);
        if (!empty($r['active_since']) || !empty($r['quiet_since'])) {
            $lastActive = [];
            try { foreach (Database::pdo()->query('SELECT user_id, last_active FROM engage_levels')->fetchAll(PDO::FETCH_ASSOC) as $x) $lastActive[(int) $x['user_id']] = (string) $x['last_active']; } catch (Throwable $e) {}
        }
        /* A phone that would actually send (EngageChannels::e164), not any text in the box. */
        if (!empty($r['has_phone'])) {
            $phones = [];
            try { foreach (Database::pdo()->query("SELECT user_id, phone FROM member_profiles WHERE phone <> ''")->fetchAll(PDO::FETCH_NUM) as [$pu, $ph]) if (EngageChannels::e164((string) $ph) !== null) $phones[(int) $pu] = true; } catch (Throwable $e) {}
        }
        $inc = array_flip($l['include']); $exc = array_flip($l['exclude']);
        $hasRules = $r !== [];
        $out = [];
        foreach ($all as $m) {
            $uid = (int) $m['id'];
            if (isset($exc[$uid])) continue;
            if (isset($inc[$uid])) { $out[] = $m; continue; }
            if (!$hasRules) continue;   // a list of hand-picked people only
            if (!empty($r['centres']) && !in_array(mb_strtolower((string) ($extra[$uid]['centre'] ?? '')), array_map('mb_strtolower', $r['centres']), true)) continue;
            if (!empty($r['levels']) && !in_array(strtoupper((string) ($extra[$uid]['level'] ?? '')), $r['levels'], true)) continue;
            if (!empty($r['engagement']) && !in_array(EngageLevels::levelOf($uid), $r['engagement'], true)) continue;
            if (($r['who'] ?? '') === 'vanguards' && !isset($vanguards[$uid])) continue;
            if (($r['who'] ?? '') === 'volunteers' && !isset($volunteers[$uid])) continue;
            if (($r['who'] ?? '') === 'gift_unclaimed' && isset($claimed[$uid])) continue;
            if ($attended !== null && !isset($attended[$uid])) continue;
            if ($attendedSince !== null && isset($attendedSince[$uid])) continue;
            if (!empty($r['active_since']) && ($lastActive[$uid] ?? '') < $r['active_since']) continue;
            if (!empty($r['quiet_since']) && ($lastActive[$uid] ?? '') >= $r['quiet_since']) continue;
            if ($phones !== null && (($r['has_phone'] === 'yes') !== isset($phones[$uid]))) continue;
            $first = MemberRoster::joined($uid, $m)['date'];   /* the recorded date, else the year in their ID, else the account */
            if (!empty($r['joined_from']) && $first < $r['joined_from']) continue;
            if (!empty($r['joined_to']) && $first > $r['joined_to']) continue;
            $out[] = $m;
        }
        return $out;
    }
}
