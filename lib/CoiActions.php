<?php
/**
 * lib/CoiActions.php — what a person can do in COI right now, as actions, not words.
 *
 * Read from their real state (Circles::standing, CircleSessions): every item names
 * one thing, says why in one line, and links to the form that does it (the Lead's
 * card #circle-N, My circle #my-circle, Find a circle). Nothing here writes; the
 * forms keep their own guards. Most urgent first; at most MAX.
 */
declare(strict_types=1);

final class CoiActions
{
    public const MAX = 6;

    /** @return list<array{key:string, title:string, detail:string, action:string, href:string, tone:string}> */
    public static function for(int $uid, ?int $now = null): array
    {
        if ($uid <= 0 || !class_exists('Circles')) return [];
        $now = $now ?? time();
        $st = Circles::standing($uid);
        $out = [];
        $hasSessions = class_exists('CircleSessions');

        /* As a Lead: answer, mark, record, schedule. */
        foreach ($st['led'] as $c) {
            $cid = (int) $c['id']; $name = (string) $c['name']; $href = '#circle-' . $cid;
            $nReq = count($c['requests']);
            if ($nReq) $out[] = self::item('answer-' . $cid, 'urgent', 'Answer ' . $nReq . ' request' . ($nReq === 1 ? '' : 's') . ' to join ' . $name,
                'They are waiting on you. Accept to give them a seat, or decline so they can ask elsewhere.', 'Answer requests', '#coiRequests');
            if (!$hasSessions) continue;
            $held = null;
            foreach (CircleSessions::forCircle($cid, 4) as $x) if ($x['past']) { $held = $x; break; }
            if ($held) {
                $unmarked = count(array_filter($held['members'], static fn($m) => !in_array($m['attendance'], ['attended', 'missed'], true)));
                $noCommit = count(array_filter($held['members'], static fn($m) => $m['attendance'] === 'attended' && !$m['commitment']));
                $when = CircleSessions::local($held['scheduled_at'], 'D j M');
                if ($unmarked) $out[] = self::item('mark-' . $cid, 'urgent', 'Mark who came on ' . $when,
                    $unmarked . ' of ' . count($held['members']) . ' not marked yet. Attendance counts toward every member’s record.', 'Mark attendance', $href);
                elseif ($noCommit) $out[] = self::item('commit-' . $cid, 'urgent', 'Record ' . $noCommit . ' commitment' . ($noCommit === 1 ? '' : 's') . ' from ' . $when,
                    'Every member leaves with one commitment; their partner checks in on it.', 'Record commitments', $href);
            }
            if ($c['members'] && !CircleSessions::next($cid)) $out[] = self::item('schedule-' . $cid, 'now', 'Schedule the next session of ' . $name,
                'Nothing is booked. One invite goes to every member, with the time and the link.', 'Schedule a session', $href);
            if (!$c['members']) $out[] = self::item('fill-' . $cid, 'later', $name . ' has no members yet',
                'Members at ' . (string) ($c['level_label'] ?? 'its level') . ' can ask to join it from Find a circle, and the office places members who are waiting.', 'Open my circle', $href);
        }

        /* As a member: the session, the partner, their own commitment. */
        if ($st['state'] === 'member' && $hasSessions) {
            $mv = CircleSessions::memberView($uid);
            foreach ($mv['partners'] as $p) foreach ($p['commitments'] as $cm) {
                if ($cm['i_checked_in']) continue;
                $out[] = self::item('checkin-' . $cm['id'], 'now', 'Check in on ' . $p['name'],
                    'Their commitment: “' . $cm['title'] . '”' . ($cm['due'] !== '' ? ', due ' . date('j M', strtotime($cm['due']) ?: $now) : '') . '. Ask how it is going, then say you did.', 'Check in', '#my-circle');
            }
            $next = $mv['next'];
            if ($next) {
                $t = strtotime($next['scheduled_at'] . ' UTC') ?: $now;
                if ($t - $now <= 7 * 86400) {
                    $soon = $t - $now <= 2 * 3600 && $next['meet_url'] !== '';
                    $out[] = self::item('session-' . $next['id'], $soon ? 'urgent' : 'now', 'Come to the session, ' . CircleSessions::local($next['scheduled_at'], 'l j M, g:ia'),
                        $next['subject'] !== '' ? 'This week: ' . $next['subject'] . '. Bring one thing you did on your commitment.' : 'Bring one thing you did on your commitment.',
                        $soon ? 'Join the session' : 'See the session', $soon ? $next['meet_url'] : '#my-circle');
                }
            }
            foreach ($mv['mine'] as $cm) {
                $out[] = self::item('mine-' . $cm['id'], 'later', 'Keep your commitment: “' . $cm['title'] . '”',
                    ($cm['due'] !== '' ? 'Due ' . date('j M', strtotime($cm['due']) ?: $now) . '. ' : '') . 'Your partner will check in on it.', 'See my commitment', '#my-circle');
                break;
            }
        }

        /* A Lead below the top keeps growing under someone further on. Never the top. */
        if ($st['needs_above']) $out[] = self::item('above', 'later', 'Join a circle led from a level above',
            'You lead your circle. A Lead keeps growing under someone further on: that is the Rule of Continuity.', 'Find a circle', '#find-a-circle');

        $rank = ['urgent' => 0, 'now' => 1, 'later' => 2];
        usort($out, static fn($a, $b) => $rank[$a['tone']] <=> $rank[$b['tone']]);
        return array_slice($out, 0, self::MAX);
    }

    private static function item(string $key, string $tone, string $title, string $detail, string $action, string $href): array
    {
        return ['key' => $key, 'tone' => $tone, 'title' => $title, 'detail' => $detail, 'action' => $action, 'href' => $href];
    }
}
