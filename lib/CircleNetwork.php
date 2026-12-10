<?php
/**
 * lib/CircleNetwork.php — the network view (COI Phase 8, ADR 0020).
 *
 *   COI Network         the chain of circles, generation by generation. A circle's
 *                       parent is the circle its Lead belongs to as a member; when
 *                       the Lead is in no circle, the circle they were nominated
 *                       from (LeadershipPath deployment). A circle with neither is a
 *                       first-generation root. Shows circle names, Leads, levels and
 *                       how many members: never a member's name.
 *   Africa 2040 Impact  totals only: circles, Vanguards in them, sessions held,
 *                       commitments kept by territory, community solutions, and
 *                       shareable stories. Never a name, never a private or
 *                       Lead-only journal entry, and any count below
 *                       MIN_COUNT is shown as "fewer than 3", so a small group
 *                       cannot be picked out.
 *
 * Read-only. Nothing here writes.
 */
declare(strict_types=1);

final class CircleNetwork
{
    public const MIN_COUNT = 3;
    /** "Community solutions" in the framework's report: commitments kept in these territories. */
    public const SOLUTION_TERRITORIES = ['community', 'africa'];

    /* ── COI Network ─────────────────────────────────────────────── */

    /**
     * Every open circle in $segment with its parent and generation.
     * Returns ['circles' => [id => row], 'roots' => [ids], 'generations' => [n => [circles, members, leads]]].
     */
    public static function tree(string $segment = 'org'): array
    {
        Circles::ensure(); LeadershipPath::ensure();
        $segment = $segment === 'external' ? 'external' : 'org';
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT c.id, c.name, c.lead_id, c.level, c.created_at, u.name AS lead_name,
                (SELECT COUNT(*) FROM circle_members m WHERE m.circle_id = c.id AND m.status = 'active') AS members
            FROM circles c LEFT JOIN lms_users u ON u.id = c.lead_id WHERE c.status = 'open' AND c.segment = ? ORDER BY c.id");
        $st->execute([$segment]);
        $circles = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $circles[(int) $r['id']] = ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'lead_id' => (int) $r['lead_id'],
                'lead_name' => (string) ($r['lead_name'] ?? ''), 'level' => (string) $r['level'], 'level_label' => Levels::labelOf((string) $r['level']),
                'members' => (int) $r['members'], 'since' => substr((string) $r['created_at'], 0, 10), 'parent' => 0, 'children' => [], 'generation' => 0];
        }
        if (!$circles) return ['circles' => [], 'roots' => [], 'generations' => []];
        // Parent 1: the open circle the Lead sits in as an active member.
        $in = implode(',', array_fill(0, count($circles), '?'));
        $leads = array_values(array_unique(array_column($circles, 'lead_id')));
        $li = implode(',', array_fill(0, count($leads), '?'));
        $st = $pdo->prepare("SELECT user_id, circle_id FROM circle_members WHERE status = 'active' AND user_id IN ($li) AND circle_id IN ($in)");
        $st->execute(array_merge($leads, array_keys($circles)));
        $memberOf = [];
        foreach ($st->fetchAll(PDO::FETCH_NUM) ?: [] as [$uid, $cid]) $memberOf[(int) $uid] = (int) $cid;
        // Parent 2: the circle a deployed Lead was nominated from.
        $st = $pdo->prepare("SELECT deployed_circle_id, circle_id FROM circle_nominations WHERE status = 'deployed' AND deployed_circle_id IN ($in)");
        $st->execute(array_keys($circles));
        $from = [];
        foreach ($st->fetchAll(PDO::FETCH_NUM) ?: [] as [$d, $c]) $from[(int) $d] = (int) $c;
        foreach ($circles as $id => &$c) {
            $p = $memberOf[$c['lead_id']] ?? ($from[$id] ?? 0);
            if ($p !== $id && isset($circles[$p])) $c['parent'] = $p;
        }
        unset($c);
        // Break any loop (two Leads in each other's circles): the older circle becomes a root.
        foreach (array_keys($circles) as $id) {
            $seen = [$id => true]; $at = $circles[$id]['parent'];
            while ($at !== 0) {
                if (isset($seen[$at])) { $circles[$id]['parent'] = 0; break; }
                $seen[$at] = true; $at = $circles[$at]['parent'];
            }
        }
        foreach ($circles as $id => $c) if ($c['parent'] !== 0) $circles[$c['parent']]['children'][] = $id;
        $roots = array_values(array_filter(array_keys($circles), static fn($id) => $circles[$id]['parent'] === 0));
        // Generations, breadth first.
        $gens = []; $queue = array_map(static fn($r) => [$r, 1], $roots);
        while ($queue) {
            [$id, $g] = array_shift($queue);
            $circles[$id]['generation'] = $g;
            $gens[$g] ??= ['circles' => 0, 'members' => 0, 'leads' => []];
            $gens[$g]['circles']++; $gens[$g]['members'] += $circles[$id]['members']; $gens[$g]['leads'][$circles[$id]['lead_id']] = true;
            foreach ($circles[$id]['children'] as $ch) $queue[] = [$ch, $g + 1];
        }
        foreach ($gens as $g => $row) $gens[$g]['leads'] = count($row['leads']);
        ksort($gens);
        return ['circles' => $circles, 'roots' => $roots, 'generations' => $gens];
    }

    /** The circle ids on $uid's chain: their own circle and every circle above it. */
    public static function chainOf(int $uid, array $tree): array
    {
        $p = Circles::placeOf($uid);
        $ids = [];
        $at = $p && $p['status'] === 'active' ? (int) $p['circle_id'] : 0;
        while ($at !== 0 && isset($tree['circles'][$at]) && !isset($ids[$at])) { $ids[$at] = true; $at = $tree['circles'][$at]['parent']; }
        foreach (Circles::led($uid) as $c) $ids[(int) $c['id']] = true;
        return array_map('intval', array_keys($ids));
    }

    /* ── Africa 2040 Impact ──────────────────────────────────────── */

    /** A count, or null when it is above zero but below MIN_COUNT. */
    public static function safe(int $n): ?int
    {
        return ($n > 0 && $n < self::MIN_COUNT) ? null : $n;
    }

    /**
     * Totals for the organisation, from $from (Y-m-d, '' = all time) to today.
     * Every number is a count; small ones come back as null ("fewer than 3").
     */
    public static function impact(string $from = ''): array
    {
        Circles::ensure(); LeadershipPath::ensure(); InfluenceJournal::ensure();
        $pdo = Database::pdo();
        $a = $from !== '' ? $from . ' 00:00:00' : '0000-00-00 00:00:00';
        $one = static function (string $sql, array $args = []) use ($pdo): int {
            $st = $pdo->prepare($sql); $st->execute($args); return (int) $st->fetchColumn();
        };
        $circles = $one("SELECT COUNT(*) FROM circles WHERE status = 'open'");
        $members = $one("SELECT COUNT(DISTINCT user_id) FROM circle_members WHERE status = 'active'");
        $leads = $one("SELECT COUNT(DISTINCT lead_id) FROM circles WHERE status = 'open'");
        $sessions = $one("SELECT COUNT(DISTINCT s.circle_session_id) FROM mentor_sessions s WHERE s.circle_session_id > 0 AND s.attendance = 'attended' AND s.scheduled_at >= ?", [$a]);
        $deployed = $one("SELECT COUNT(*) FROM circle_nominations WHERE status = 'deployed' AND updated_at >= ?", [$a]);
        // Commitments kept, and shareable stories, by territory (only circle commitments carry a territory).
        $terr = [];
        foreach (InfluenceJournal::TERRITORIES as $k => $label) $terr[$k] = ['key' => $k, 'label' => $label, 'kept' => 0, 'stories' => 0];
        $st = $pdo->prepare("SELECT territory, COUNT(*) FROM commitments WHERE status = 'done' AND territory <> '' AND (CASE WHEN closed_at <> '' THEN closed_at ELSE updated_at END) >= ? GROUP BY territory");
        $st->execute([$a]);
        foreach ($st->fetchAll(PDO::FETCH_NUM) ?: [] as [$t, $n]) if (isset($terr[$t])) $terr[$t]['kept'] = (int) $n;
        $st = $pdo->prepare("SELECT territory, COUNT(*) FROM influence_journal WHERE kind = 'shareable' AND territory <> '' AND created_at >= ? GROUP BY territory");
        $st->execute([$a]);
        foreach ($st->fetchAll(PDO::FETCH_NUM) ?: [] as [$t, $n]) if (isset($terr[$t])) $terr[$t]['stories'] = (int) $n;
        $kept = array_sum(array_column($terr, 'kept'));
        $stories = $one("SELECT COUNT(*) FROM influence_journal WHERE kind = 'shareable' AND created_at >= ?", [$a]);
        $solutions = 0;
        foreach (self::SOLUTION_TERRITORIES as $t) $solutions += $terr[$t]['kept'] ?? 0;
        $rows = [];
        foreach ($terr as $t) $rows[] = ['key' => $t['key'], 'label' => $t['label'], 'kept' => self::safe($t['kept']), 'stories' => self::safe($t['stories'])];
        return [
            'from' => $from, 'counted_at' => gmdate('Y-m-d H:i:s'),
            'circles' => self::safe($circles), 'vanguards' => self::safe($members), 'leads' => self::safe($leads),
            'sessions' => self::safe($sessions), 'deployed' => self::safe($deployed),
            'kept' => self::safe($kept), 'solutions' => self::safe($solutions), 'stories' => self::safe($stories),
            'territories' => $rows,
        ];
    }
}
