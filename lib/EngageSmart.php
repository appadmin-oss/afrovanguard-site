<?php
/**
 * lib/EngageSmart.php — what makes broadcasts and campaigns respond to members (ADR 0151).
 *
 *   Stop once they act   A campaign has a "done when" rule (EXITS). After its first message, a member who
 *                        has done it since the campaign began gets nothing more from it. Their skipped
 *                        message is logged with code 'acted', so the send log shows why.
 *   Best time            A broadcast with zone 'best' goes to each member at the hour they usually act on
 *                        messages (EngageLevels best_hour, in UTC), in their own zone, kept between 08:00
 *                        and 19:00; a member with too little history gets the broadcast's own time.
 *   Results              Per broadcast: members reached, who clicked (and on which channel: tracked links
 *                        carry it, "bcast:ID@channel"), who signed in within 7 days, who checked in at a
 *                        centre within 14 days, and who was left out because they had already acted.
 *   Lessons              The best and worst recent broadcasts by click rate, given to the AI when it
 *                        drafts the next campaign. Facts only: titles, channels, timing, rates.
 */
declare(strict_types=1);

final class EngageSmart
{
    /** What ends a campaign for a member: what they did since it began. */
    public const EXITS = ['click' => 'clicked a link in it', 'login' => 'signed in to the portal', 'attend' => 'checked in at a centre', 'none' => 'never: everyone gets every message'];
    public const EARLIEST = 8;
    public const LATEST = 19;
    /** Results need this many members reached before a broadcast teaches the AI anything. */
    public const LESSON_MIN = 10;

    /* ── Stop once they act ──────────────────────────────────────────── */

    /** The ids of a campaign's broadcasts, in send order. */
    public static function campaignBroadcasts(int $campaignId): array
    {
        $st = Database::pdo()->prepare('SELECT id FROM engage_broadcasts WHERE campaign_id = ? ORDER BY send_on, id');
        $st->execute([$campaignId]);
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    /** Whether this member has done what ends the campaign, on or after $since (Y-m-d, Lagos). */
    public static function acted(int $campaignId, int $uid, string $exitOn, string $since): bool
    {
        if ($uid <= 0 || $exitOn === 'none' || !isset(self::EXITS[$exitOn])) return false;
        $db = Database::pdo();
        try {
            if ($exitOn === 'click') {
                $ids = self::campaignBroadcasts($campaignId);
                if (!$ids) return false;
                $or = implode(' OR ', array_fill(0, count($ids), '(ref = ? OR ref LIKE ?)'));
                $args = [$uid];
                foreach ($ids as $id) { $args[] = 'bcast:' . $id; $args[] = 'bcast:' . $id . '@%'; }
                $st = $db->prepare("SELECT 1 FROM engage_signals WHERE user_id = ? AND kind = 'click' AND ($or) LIMIT 1");
                $st->execute($args);
                return (bool) $st->fetchColumn();
            }
            if ($exitOn === 'login') {
                $st = $db->prepare('SELECT 1 FROM lms_sessions WHERE user_id = ? AND created_at >= ? LIMIT 1');
                $st->execute([$uid, $since . ' 00:00:00']);
                return (bool) $st->fetchColumn();
            }
            $st = $db->prepare("SELECT 1 FROM gate_attendance WHERE member_id = ? AND day >= ? AND status IN ('present','late') LIMIT 1");
            $st->execute([$uid, $since]);
            return (bool) $st->fetchColumn();
        } catch (Throwable $e) { return false; }
    }

    /**
     * Log a member's skipped campaign message on each channel it would have used, with code 'acted',
     * so it is never tried again and the results can count it.
     */
    public static function skipActed(int $broadcastId, int $uid, array $channels): void
    {
        $db = Database::pdo();
        foreach (array_unique($channels) as $ch) {
            try {
                $db->prepare("INSERT INTO engage_sends (kind, ref, user_id, channel, ok, attempts, code, error, sent_at) VALUES ('bcast', ?, ?, ?, 0, 0, 'acted', 'Already acted on the campaign.', ?)")
                   ->execute([(string) $broadcastId, $uid, $ch, Engage::stamp()]);
            } catch (Throwable $e) { /* a row already there: nothing to do */ }
        }
    }

    /* ── Best time ───────────────────────────────────────────────────── */

    /**
     * The time this member gets a broadcast, as H:i in their own zone. Zone 'best' uses their best hour
     * (UTC, from EngageLevels) moved into their zone and kept between EARLIEST and LATEST; otherwise,
     * or with no history, the broadcast's own time.
     */
    public static function sendAt(array $b, int $uid, DateTimeZone $tz): string
    {
        if (($b['zone'] ?? '') !== 'best') return (string) $b['send_at'];
        $l = class_exists('EngageLevels') ? EngageLevels::get($uid) : null;
        $h = (int) ($l['best_hour'] ?? -1);
        if ($h < 0 || $h > 23) return (string) $b['send_at'];
        $day = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($b['send_on'] ?? '')) ? $b['send_on'] : gmdate('Y-m-d');
        $local = (int) (new DateTimeImmutable($day . sprintf(' %02d:00:00', $h), new DateTimeZone('UTC')))->setTimezone($tz)->format('G');
        return sprintf('%02d:00', max(self::EARLIEST, min(self::LATEST, $local)));
    }

    /* ── Results ─────────────────────────────────────────────────────── */

    /** Results for each broadcast id: reached, clicked (with channels), signed_in, attended, stopped. */
    public static function results(array $ids): array
    {
        $out = [];
        $db = Database::pdo();
        foreach (array_unique(array_map('intval', $ids)) as $id) {
            if ($id <= 0) continue;
            $r = ['reached' => 0, 'clicked' => 0, 'by_channel' => [], 'signed_in' => 0, 'attended' => 0, 'stopped' => 0];
            try {
                $st = $db->prepare("SELECT user_id, MIN(sent_at) AS at FROM engage_sends WHERE kind = 'bcast' AND ref = ? AND ok = 1 GROUP BY user_id");
                $st->execute([(string) $id]);
                $reached = [];
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $x) $reached[(int) $x['user_id']] = (string) $x['at'];
                $r['reached'] = count($reached);
                $st = $db->prepare("SELECT COUNT(DISTINCT user_id) FROM engage_sends WHERE kind = 'bcast' AND ref = ? AND code = 'acted'");
                $st->execute([(string) $id]);
                $r['stopped'] = (int) $st->fetchColumn();
                $st = $db->prepare("SELECT user_id, ref FROM engage_signals WHERE kind = 'click' AND (ref = ? OR ref LIKE ?)");
                $st->execute(['bcast:' . $id, 'bcast:' . $id . '@%']);
                $who = []; $ch = [];
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $x) {
                    $u = (int) $x['user_id'];
                    if (isset($who[$u])) continue;
                    $who[$u] = true;
                    $c = str_contains((string) $x['ref'], '@') ? substr((string) $x['ref'], strpos((string) $x['ref'], '@') + 1) : 'unknown';
                    $ch[$c] = ($ch[$c] ?? 0) + 1;
                }
                $r['clicked'] = count($who); $r['by_channel'] = $ch;
                if ($reached) {
                    $login = $db->prepare('SELECT 1 FROM lms_sessions WHERE user_id = ? AND created_at >= ? AND created_at <= ? LIMIT 1');
                    $att = $db->prepare("SELECT 1 FROM gate_attendance WHERE member_id = ? AND day >= ? AND day <= ? AND status IN ('present','late') LIMIT 1");
                    foreach ($reached as $u => $at) {
                        $t = strtotime($at . ' UTC') ?: time();
                        try { $login->execute([$u, $at, gmdate('Y-m-d H:i:s', $t + 7 * 86400)]); if ($login->fetchColumn()) $r['signed_in']++; } catch (Throwable $e) {}
                        try { $att->execute([$u, gmdate('Y-m-d', $t), gmdate('Y-m-d', $t + 14 * 86400)]); if ($att->fetchColumn()) $r['attended']++; } catch (Throwable $e) {}
                    }
                }
            } catch (Throwable $e) { /* a table not there yet: zeros */ }
            $out[$id] = $r;
        }
        return $out;
    }

    /** A campaign's results: its members reached, and how many acted on any message, or stopped early. */
    public static function campaignResults(int $campaignId): array
    {
        $ids = self::campaignBroadcasts($campaignId);
        $each = self::results($ids);
        $sum = ['reached' => 0, 'clicked' => 0, 'signed_in' => 0, 'attended' => 0, 'stopped' => 0, 'messages' => $each];
        if (!$ids) return $sum;
        $db = Database::pdo();
        $in = implode(',', array_map(static fn($i) => "'" . (int) $i . "'", $ids));
        try {
            $sum['reached'] = (int) $db->query("SELECT COUNT(DISTINCT user_id) FROM engage_sends WHERE kind = 'bcast' AND ref IN ($in) AND ok = 1")->fetchColumn();
            $sum['stopped'] = (int) $db->query("SELECT COUNT(DISTINCT user_id) FROM engage_sends WHERE kind = 'bcast' AND ref IN ($in) AND code = 'acted'")->fetchColumn();
            $or = implode(' OR ', array_map(static fn($i) => "ref = 'bcast:" . (int) $i . "' OR ref LIKE 'bcast:" . (int) $i . "@%'", $ids));
            $sum['clicked'] = (int) $db->query("SELECT COUNT(DISTINCT user_id) FROM engage_signals WHERE kind = 'click' AND ($or)")->fetchColumn();
        } catch (Throwable $e) {}
        foreach ($each as $r) { $sum['signed_in'] = max($sum['signed_in'], $r['signed_in']); $sum['attended'] = max($sum['attended'], $r['attended']); }
        return $sum;
    }

    /* ── Lessons for the AI ──────────────────────────────────────────── */

    /**
     * Up to six lines on how recent finished broadcasts did, best click rate first, then the weakest:
     * "“Title” (email, whatsapp; each member's best time): 120 reached, 18% clicked, 9% signed in". Facts only.
     */
    public static function lessons(int $limit = 6): array
    {
        try {
            $rows = Database::pdo()->query("SELECT id, title, channels, zone, send_at FROM engage_broadcasts WHERE status = 'sent' ORDER BY finished_at DESC, id DESC LIMIT 30")->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) { return []; }
        if (!$rows) return [];
        $res = self::results(array_column($rows, 'id'));
        $scored = [];
        foreach ($rows as $b) {
            $r = $res[(int) $b['id']] ?? null;
            if (!$r || $r['reached'] < self::LESSON_MIN) continue;
            $pc = static fn(int $n) => (int) round(100 * $n / max(1, $r['reached']));
            $when = $b['zone'] === 'best' ? "each member's best time" : ($b['zone'] === 'lagos' ? $b['send_at'] . ' Lagos' : $b['send_at'] . ' member time');
            $scored[] = ['rate' => $r['clicked'] / max(1, $r['reached']),
                'line' => '“' . mb_substr((string) $b['title'], 0, 80) . '” (' . str_replace(',', ', ', (string) $b['channels']) . '; ' . $when . '): ' . $r['reached'] . ' reached, '
                    . $pc($r['clicked']) . '% clicked, ' . $pc($r['signed_in']) . '% signed in within a week'];
        }
        if (!$scored) return [];
        usort($scored, static fn($a, $b) => $b['rate'] <=> $a['rate']);
        /* The better half (at most half the lines) did well; of the rest, the weakest did poorly. One broadcast alone did well. */
        $nTop = min((int) ceil($limit / 2), (int) ceil(count($scored) / 2));
        $top = array_slice($scored, 0, $nTop);
        $low = array_slice(array_reverse(array_slice($scored, $nTop)), 0, (int) floor($limit / 2));
        return array_merge(array_map(static fn($s) => 'did well: ' . $s['line'], $top), array_map(static fn($s) => 'did poorly: ' . $s['line'], $low));
    }
}
