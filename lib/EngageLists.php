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
        foreach (['joined_from', 'joined_to'] as $k) if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($in[$k] ?? ''))) $r[$k] = $in[$k];
        return $r;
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
            $db->prepare('UPDATE engage_lists SET name = ?, description = ?, rules = ?, include_ids = ?, exclude_ids = ?, updated_at = ? WHERE id = ?')
               ->execute([$name, $desc, json_encode($rules), $inc, $exc, Engage::stamp(), $id]);
        } else {
            $db->prepare('INSERT INTO engage_lists (name, description, rules, include_ids, exclude_ids, created_by, updated_at) VALUES (?,?,?,?,?,?,?)')
               ->execute([$name, $desc, json_encode($rules), $inc, $exc, mb_substr($by, 0, 160), Engage::stamp()]);
            $id = (int) $db->lastInsertId();
        }
        if (class_exists('AdminAudit')) AdminAudit::log('engage', 'list.save', '#' . $id, $name . ' ' . json_encode($rules), null, $by);
        return ['ok' => true, 'list' => self::get($id), 'count' => count(self::members($id))];
    }

    public static function delete(int $id, string $by): array
    {
        self::ensure();
        if ($id <= 0) return ['ok' => false, 'error' => '“All members” cannot be removed.'];
        $st = Database::pdo()->prepare("SELECT COUNT(*) FROM engage_broadcasts WHERE list_id = ? AND status IN ('draft','approved')");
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
        $all = Engage::members();
        if ($id === 0) return $all;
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
            $first = MemberRoster::joined($uid, $m)['date'];   /* the recorded date, else the year in their ID, else the account */
            if (!empty($r['joined_from']) && $first < $r['joined_from']) continue;
            if (!empty($r['joined_to']) && $first > $r['joined_to']) continue;
            $out[] = $m;
        }
        return $out;
    }
}
