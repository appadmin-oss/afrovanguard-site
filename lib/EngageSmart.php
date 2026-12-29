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
                /* A sign-in or a portal visit since the campaign began. Sessions alone miss members who signed out
                   (the row is deleted) or who were still signed in from before, so the visit log and last sign-in count too. */
                $t = $since . ' 00:00:00';
                foreach (["SELECT 1 FROM engage_signals WHERE user_id = ? AND kind IN ('visit','login') AND at >= ? LIMIT 1",
                          'SELECT 1 FROM lms_users WHERE id = ? AND last_login >= ? LIMIT 1',
                          'SELECT 1 FROM lms_sessions WHERE user_id = ? AND created_at >= ? LIMIT 1'] as $sql) {
                    try { $st = $db->prepare($sql); $st->execute([$uid, $t]); if ($st->fetchColumn()) return true; } catch (Throwable $e) {}
                }
                return false;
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
        /* Outside 08:00–19:00, the nearer end: a night owl active at 01:00 gets it at 19:00, not 08:00. */
        if ($local < self::EARLIEST || $local > self::LATEST) {
            $toLate = ($local - self::LATEST + 24) % 24; $toEarly = (self::EARLIEST - $local + 24) % 24;
            $local = $toLate <= $toEarly ? self::LATEST : self::EARLIEST;
        }
        return sprintf('%02d:00', $local);
    }

    /* ── Results ─────────────────────────────────────────────────────── */

    /** Results for each broadcast id: reached, clicked (with channels), signed_in, attended, stopped. */
    public static function results(array $ids): array
    {
        $out = [];
        foreach (self::resultSets($ids) as $id => $r) {
            foreach (['reached', 'outside', 'clicked', 'signed_in', 'attended', 'stopped'] as $k) $r[$k] = count($r[$k]);
            $out[$id] = $r;
        }
        return $out;
    }

    /**
     * Who each broadcast reached, and who acted, as sets of member ids: a handful of grouped queries per
     * broadcast (never one per member), so the screen and the cron stay fast with thousands of members.
     * "Signed in" is a sign-in or a portal visit within 7 days of their copy; "checked in" a centre check-in within 14.
     */
    private static function resultSets(array $ids): array
    {
        $out = [];
        $db = Database::pdo();
        foreach (array_unique(array_map('intval', $ids)) as $id) {
            if ($id <= 0) continue;
            $r = ['reached' => [], 'outside' => [], 'clicked' => [], 'by_channel' => [], 'signed_in' => [], 'attended' => [], 'stopped' => []];
            try {
                $at = [];
                $st = $db->prepare("SELECT user_id, channel, ok, code, sent_at FROM engage_sends WHERE kind = 'bcast' AND ref = ?");
                $st->execute([(string) $id]);
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $x) {
                    $u = (int) $x['user_id'];
                    if ((string) $x['code'] === 'acted') { $r['stopped'][$u] = true; continue; }
                    if ((int) $x['ok'] !== 1) continue;
                    $r['reached'][$u] = true;
                    if ((string) $x['channel'] !== 'portal') $r['outside'][$u] = true;
                    $t = (string) $x['sent_at'];
                    if (!isset($at[$u]) || $t < $at[$u]) $at[$u] = $t;
                }
                $st = $db->prepare("SELECT user_id, ref FROM engage_signals WHERE kind = 'click' AND (ref = ? OR ref LIKE ?) ORDER BY at");
                $st->execute(['bcast:' . $id, 'bcast:' . $id . '@%']);
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $x) {
                    $u = (int) $x['user_id'];
                    if (isset($r['clicked'][$u])) continue;
                    $r['clicked'][$u] = true;
                    $ref = (string) $x['ref'];
                    $c = str_contains($ref, '@') ? substr($ref, strpos($ref, '@') + 1) : 'unknown';
                    $r['by_channel'][$c] = ($r['by_channel'][$c] ?? 0) + 1;
                }
                if ($at) {
                    $from = min($at); $to = gmdate('Y-m-d H:i:s', (strtotime(max($at) . ' UTC') ?: time()) + 14 * 86400);
                    $win = static function (int $u, string $when, int $days) use ($at): bool {
                        if (!isset($at[$u])) return false;
                        $t = strtotime($at[$u] . ' UTC') ?: 0;
                        $w = strtotime((strlen($when) === 10 ? $when . ' 12:00:00' : $when) . ' UTC') ?: 0;
                        return $w >= $t - (strlen($when) === 10 ? 43200 : 0) && $w <= $t + $days * 86400;
                    };
                    $rows = [];
                    try { $q = $db->prepare("SELECT user_id, at FROM engage_signals WHERE kind IN ('visit','login') AND at >= ? AND at <= ?"); $q->execute([$from, $to]); $rows = $q->fetchAll(PDO::FETCH_NUM); } catch (Throwable $e) {}
                    try { $q = $db->prepare('SELECT user_id, created_at FROM lms_sessions WHERE created_at >= ? AND created_at <= ?'); $q->execute([$from, $to]); $rows = array_merge($rows, $q->fetchAll(PDO::FETCH_NUM)); } catch (Throwable $e) {}
                    foreach ($rows as [$u, $w]) if ($win((int) $u, (string) $w, 7)) $r['signed_in'][(int) $u] = true;
                    try {
                        $q = $db->prepare("SELECT member_id, day FROM gate_attendance WHERE status IN ('present','late') AND day >= ? AND day <= ?");
                        $q->execute([substr($from, 0, 10), substr($to, 0, 10)]);
                        foreach ($q->fetchAll(PDO::FETCH_NUM) as [$u, $d]) if ($win((int) $u, (string) $d, 14)) $r['attended'][(int) $u] = true;
                    } catch (Throwable $e) {}
                }
            } catch (Throwable $e) { /* a table not there yet: zeros */ }
            $out[$id] = $r;
        }
        return $out;
    }

    /** A campaign's results: each member counted once across all its messages. */
    public static function campaignResults(int $campaignId): array
    {
        $ids = self::campaignBroadcasts($campaignId);
        $sets = self::resultSets($ids);
        $sum = ['reached' => [], 'outside' => [], 'clicked' => [], 'signed_in' => [], 'attended' => [], 'stopped' => []];
        $by = [];
        foreach ($sets as $r) {
            foreach ($sum as $k => $_) $sum[$k] += $r[$k];
            foreach ($r['by_channel'] as $c => $n) $by[$c] = ($by[$c] ?? 0) + $n;
        }
        $out = array_map('count', $sum);
        $out['by_channel'] = $by;
        $out['messages'] = self::results($ids);
        return $out;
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
