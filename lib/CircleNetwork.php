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
                'lead_name' => (string) ($r['lead_name'] ?? ''), 'level' => (string) $r['level'], 'level_label' => Circles::levelLabel((string) $r['level']),
                'members' => (int) $r['members'], 'since' => substr((string) $r['created_at'], 0, 10), 'parent' => 0, 'children' => [], 'generation' => 0, 'reach' => 0, 'reach_members' => 0];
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
        // Reach: how many circles, and members in them, grew from each circle.
        $reach = static function (int $id) use (&$reach, &$circles): array {
            $n = 0; $m = 0;
            foreach ($circles[$id]['children'] as $ch) { [$a, $b] = $reach($ch); $n += 1 + $a; $m += $circles[$ch]['members'] + $b; }
            $circles[$id]['reach'] = $n; $circles[$id]['reach_members'] = $m;
            return [$n, $m];
        };
        foreach ($roots as $r) $reach($r);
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

    /**
     * What the page says to one viewer: where they sit, how far their influence
     * reaches, which circles they could join, and one next step.
     * Counts and circle names only; never another member's name.
     */
    public static function forViewer(int $uid, array $tree): array
    {
        $c = $tree['circles'];
        $p = Circles::placeOf($uid);
        $mine = $p && $p['status'] === 'active' && isset($c[(int) $p['circle_id']]) ? (int) $p['circle_id'] : 0;
        $pending = $p && $p['status'] === 'pending' ? (int) $p['circle_id'] : 0;
        $path = [];
        for ($at = $mine; $at !== 0 && !in_array($at, $path, true); $at = $c[$at]['parent'] ?? 0) $path[] = $at;
        $led = array_values(array_filter(array_map(static fn($r) => (int) $r['id'], Circles::led($uid)), static fn($id) => isset($c[$id])));
        $reachC = 0; $reachM = 0; $openSeats = 0;
        foreach ($led as $id) { $reachC += $c[$id]['reach']; $reachM += $c[$id]['members'] + $c[$id]['reach_members']; $openSeats += max(0, Circles::size() - $c[$id]['members']); }
        $openToMe = [];
        if (!$mine && !$pending) foreach (Circles::findFor($uid) as $f) if ($f['seats_left'] > 0 && isset($c[$f['id']])) $openToMe[] = $f['id'];
        if ($led && $openSeats > 0) {
            $next = ['text' => 'Your circle has ' . $openSeats . ' open seat' . ($openSeats === 1 ? '' : 's') . '. ' . (Circles::generational() ? 'The site fills them once a day from members waiting, oldest first.' : 'Staff fill them from members waiting, oldest first; you can also accept requests.') . '', 'href' => '/coi/#circle-' . $led[0], 'label' => 'Open your circle'];
        } elseif ($mine) {
            $next = ['text' => 'Keep your commitments and attend each session. That is what moves you along your leadership journey.', 'href' => '/coi/#journey', 'label' => 'My leadership journey'];
        } elseif ($pending) {
            $next = ['text' => 'Your request to join ' . ($c[$pending]['name'] ?? 'a circle') . ' is with its Lead.', 'href' => '/coi/#find-a-circle', 'label' => 'See your request'];
        } elseif (Circles::generational()) {
            $next = ['text' => 'The site places you in a circle within a day, oldest account first, and emails you when it does.', 'href' => '/coi/#find-a-circle', 'label' => 'How you are placed'];
        } elseif ($openToMe) {
            $n = count($openToMe);
            $next = ['text' => $n . ' circle' . ($n === 1 ? ' open to you has' : 's open to you have') . ' room. Ask to join one; they are marked "Open to you" below.', 'href' => '/coi/#find-a-circle', 'label' => 'Find a circle'];
        } else {
            $next = ['text' => 'No circle open to you has room right now. Staff place members waiting, oldest first, as circles open.', 'href' => '/coi/#find-a-circle', 'label' => 'Find a circle'];
        }
        return [
            'circle' => $mine, 'pending' => $pending, 'path' => array_reverse($path),
            'generation' => $mine ? $c[$mine]['generation'] : 0,
            'led' => $led, 'reach_circles' => $reachC, 'reach_members' => $reachM,
            'open_to_me' => $openToMe, 'next' => $next,
        ];
    }

    /** A few plain sentences about the network and the period's impact. */
    public static function highlights(array $tree, array $impact): array
    {
        $out = [];
        $c = $tree['circles'];
        if ($c) {
            $depth = count($tree['generations']);
            $room = count(array_filter($c, static fn($r) => $r['members'] < Circles::size()));
            $grew = count(array_filter($c, static fn($r) => $r['parent'] !== 0));
            $out[] = $depth > 1
                ? $grew . ' of ' . count($c) . ' circles grew from another circle, ' . $depth . ' generations deep.'
                : 'Every circle is still first generation. The chain grows as members are promoted and lead circles of their own.';
            if ($room) $out[] = $room . ' circle' . ($room === 1 ? ' has' : 's have') . ' room for new members.';
        }
        $terr = array_values(array_filter($impact['territories'], static fn($t) => (int) ($t['kept'] ?? 0) > 0));
        usort($terr, static fn($a, $b) => $b['kept'] <=> $a['kept']);
        if ($terr) $out[] = 'Most commitments were kept in ' . $terr[0]['label'] . (isset($terr[1]) ? ', then ' . $terr[1]['label'] : '') . '.';
        if ($impact['kept'] && $impact['solutions']) $out[] = $impact['solutions'] . ' of ' . $impact['kept'] . ' kept commitments (' . round(100 * $impact['solutions'] / $impact['kept']) . '%) were community solutions.';
        if ($impact['kept'] === 0) $out[] = 'No commitments with a territory have been kept in this period yet.';
        return $out;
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
