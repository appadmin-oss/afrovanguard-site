<?php
/**
 * lib/CoiOnboarding.php — a new member's first five steps in the Circle of
 * Influence, read from their records (ADR 0037).
 *
 * /coi/start/ used to say the same five steps to everybody. A member who had
 * already joined a circle was still told to find one. Each step is now read
 * from what the site holds, never ticked by hand:
 *
 *   profile     MemberSetup::complete()
 *   circle      an active place (a pending ask shows as "waiting for the Lead")
 *   partner     Circles::partnersOf() is not empty
 *   session     a circle session the Lead marked them at (mentor_sessions)
 *   commitment  a circle commitment in their name (commitments, source 'circle')
 *
 * The first step not done is "now"; the ones after it are "later". Read-only.
 */
declare(strict_types=1);

final class CoiOnboarding
{
    public const STEPS = ['profile', 'circle', 'partner', 'session', 'commitment'];

    /**
     * @return array{steps:list<array{key:string,title:string,state:string,detail:string,url:string,action:string}>,
     *               done:int, total:int, complete:bool, next:?string}
     */
    public static function forMember(int $uid): array
    {
        $place = $uid > 0 ? Circles::placeOf($uid) : null;
        $active = $place && $place['status'] === 'active';
        $pending = $place && $place['status'] === 'pending';
        $mine = $active ? Circles::mine($uid) : null;
        $partners = $active ? Circles::partnersOf($uid) : [];
        $next = $active ? CircleSessions::next((int) $place['circle_id']) : null;

        $done = [
            'profile'    => $uid > 0 && MemberSetup::complete($uid),
            'circle'     => $active,
            'partner'    => $partners !== [],
            'session'    => $uid > 0 && self::attended($uid),
            'commitment' => $uid > 0 && self::committed($uid),
        ];
        $partnerNames = implode(' and ', array_map(static fn($p) => (string) $p['name'], $partners));
        $text = [
            'profile' => ['Finish your profile',
                $done['profile'] ? 'Your Lead and partner can see who you are.' : 'Your Lead and partner see your name, photo and what you do.',
                '/portal/#membership', 'Finish my profile'],
            'circle' => ['Join a circle',
                $active ? 'You are in ' . ($mine['name'] ?? 'a circle') . ', led by ' . ($mine['lead_name'] ?? 'your Lead') . '.'
                    : ($pending ? 'You asked to join. The Lead accepts or declines; you will be told.' : 'Pick an open circle at your level and ask to join with a short note.'),
                '/coi/#find', $pending ? 'See my request' : 'Find a circle'],
            'partner' => ['Meet your COI partner',
                $done['partner'] ? 'Your partner is ' . $partnerNames . '. Say hello before the session.' : 'You are paired as soon as the circle has two members.',
                '/coi/', 'See my partner'],
            'session' => ['Come to your first session',
                $done['session'] ? 'You have been marked at a session. Keep coming.'
                    : ($next ? 'Next session: ' . CircleSessions::local((string) $next['scheduled_at']) . '. Arrive before time.' : 'Your Lead schedules it; the invite has the time and the link.'),
                '/coi/', 'See the next session'],
            'commitment' => ['Set your first commitment',
                $done['commitment'] ? 'You have made a commitment. Your partner checks in on it.' : 'One thing you will do before the next session, in one of the ten territories.',
                '/coi/', 'Set my commitment'],
        ];

        $steps = []; $nextKey = null; $count = 0;
        foreach (self::STEPS as $k) {
            if ($done[$k]) { $state = 'done'; $count++; }
            elseif ($k === 'circle' && $pending && $nextKey === null) { $state = 'waiting'; $nextKey = $k; }
            elseif ($nextKey === null) { $state = 'now'; $nextKey = $k; }
            else $state = 'later';
            [$title, $detail, $url, $action] = $text[$k];
            $steps[] = ['key' => $k, 'title' => $title, 'state' => $state, 'detail' => $detail, 'url' => $url, 'action' => $action];
        }
        return ['steps' => $steps, 'done' => $count, 'total' => count(self::STEPS), 'complete' => $count === count(self::STEPS), 'next' => $nextKey];
    }

    private static function attended(int $uid): bool
    {
        if (!Database::tableExists('mentor_sessions') || !Database::columnExists('mentor_sessions', 'circle_session_id')) return false;
        $st = Database::pdo()->prepare("SELECT 1 FROM mentor_sessions s JOIN mentorships m ON m.id = s.mentorship_id
            WHERE m.mentee_id = ? AND s.circle_session_id > 0 AND s.attendance = 'attended' LIMIT 1");
        $st->execute([$uid]);
        return (bool) $st->fetchColumn();
    }

    private static function committed(int $uid): bool
    {
        if (!Database::tableExists('commitments')) return false;
        $st = Database::pdo()->prepare("SELECT 1 FROM commitments WHERE source_kind = 'circle' AND member_id = ? LIMIT 1");
        $st->execute([$uid]);
        return (bool) $st->fetchColumn();
    }
}
