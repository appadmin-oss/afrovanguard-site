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
 *   charter     CoiCharter::acceptedAt(): they read why the circle exists and
 *               committed to its principle (ADR 0098), their own act
 *   circle      an active place (a pending ask shows as "waiting for the Lead")
 *   partner     Circles::partnersOf() is not empty
 *   session     a circle session the Lead marked them at (mentor_sessions)
 *   commitment  a circle commitment in their name (commitments, source 'circle')
 *
 * The first step not done is "now"; the ones after it are "later".
 *
 * A Lead who sits in no circle (Circles::standing 'lead': the circle they lead is
 * theirs, never "no circle") gets a Lead's six steps instead (LEAD_STEPS): profile,
 * charter, the circle opened, two members, the first session, the roll marked.
 *
 * nudge() (daily cron, ADR 0039) emails a member who is in a circle and has
 * stalled: one email for their next step, at most once a week, and at most
 * NUDGE_MAX times for the same step. After that the Lead, who sees each
 * member's progress, takes it up in person. Nobody waiting on their Lead,
 * on a break, or without an email address is written to.
 */
declare(strict_types=1);

final class CoiOnboarding
{
    public const STEPS = ['profile', 'charter', 'circle', 'partner', 'session', 'commitment'];
    public const LEAD_STEPS = ['profile', 'charter', 'circle', 'members', 'session', 'roll'];
    public const NUDGE_EVERY_DAYS = 7;
    public const NUDGE_MAX = 3;

    private static bool $ready = false;

    public static function ensure(): void
    {
        if (self::$ready) return; self::$ready = true;
        $pdo = Database::pdo();
        Database::execSchema($pdo, "CREATE TABLE IF NOT EXISTS coi_onboarding_nudges (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            step VARCHAR(16) NOT NULL DEFAULT '',
            sent_at VARCHAR(32) NOT NULL DEFAULT ''
        )");
        Database::ensureIndex($pdo, 'idx_coi_onboarding_nudges_user', 'coi_onboarding_nudges', 'user_id');
    }

    /**
     * Email each active circle member their next step, if they have stalled.
     * @return array{sent:int, skipped:int}
     */
    public static function nudge(?int $now = null): array
    {
        self::ensure();
        $now = $now ?? time();
        $pdo = Database::pdo();
        $out = ['sent' => 0, 'skipped' => 0];
        if (!Database::tableExists('circle_members')) return $out;
        $ids = $pdo->query("SELECT DISTINCT cm.user_id FROM circle_members cm JOIN circles c ON c.id = cm.circle_id
            WHERE cm.status = 'active' AND c.status = 'open'")->fetchAll(PDO::FETCH_COLUMN) ?: [];
        $today = gmdate('Y-m-d', $now);
        $site = defined('SITE_URL') ? rtrim((string) SITE_URL, '/') : 'https://afrovanguard.org.ng';
        foreach ($ids as $uid) {
            $uid = (int) $uid;
            $plan = self::forMember($uid);
            if ($plan['complete'] || $plan['next'] === null) continue;
            $step = null; foreach ($plan['steps'] as $s) if ($s['key'] === $plan['next']) $step = $s;
            if (!$step || $step['state'] !== 'now') { $out['skipped']++; continue; }
            if (class_exists('MemberBreak') && MemberBreak::onBreak($uid, $today)) { $out['skipped']++; continue; }
            $q = $pdo->prepare('SELECT COUNT(*) AS n, MAX(sent_at) AS last FROM coi_onboarding_nudges WHERE user_id = ? AND step = ?');
            $q->execute([$uid, $step['key']]);
            $h = $q->fetch(PDO::FETCH_ASSOC) ?: ['n' => 0, 'last' => ''];
            if ((int) $h['n'] >= self::NUDGE_MAX) { $out['skipped']++; continue; }
            $q = $pdo->prepare('SELECT MAX(sent_at) FROM coi_onboarding_nudges WHERE user_id = ?'); $q->execute([$uid]);
            $last = (string) ($q->fetchColumn() ?: '');
            if ($last !== '' && strtotime($last . ' UTC') > $now - self::NUDGE_EVERY_DAYS * 86400) { $out['skipped']++; continue; }
            $q = $pdo->prepare("SELECT name, email FROM lms_users WHERE id = ? AND status = 'active'"); $q->execute([$uid]);
            $u = $q->fetch(PDO::FETCH_ASSOC);
            if (!$u || trim((string) $u['email']) === '') { $out['skipped']++; continue; }
            $pdo->prepare('INSERT INTO coi_onboarding_nudges (user_id, step, sent_at) VALUES (?,?,?)')->execute([$uid, $step['key'], gmdate('Y-m-d H:i:s', $now)]);
            if (class_exists('Mailer')) {
                try {
                    $html = Mailer::shell('Circle of Influence', [
                        'Hi ' . htmlspecialchars((string) $u['name'], ENT_QUOTES, 'UTF-8') . ',',
                        'You have done ' . $plan['done'] . ' of the ' . $plan['total'] . ' first steps in your circle. Next: ' . htmlspecialchars($step['title'], ENT_QUOTES, 'UTF-8') . '.',
                        htmlspecialchars($step['detail'], ENT_QUOTES, 'UTF-8'),
                    ], ['text' => $step['action'], 'url' => $site . $step['url']]);
                    Mailer::send((string) $u['email'], 'Your next step: ' . $step['title'], $html);
                } catch (Throwable $e) { error_log('[coi-onboarding] nudge: ' . $e->getMessage()); }
            }
            $out['sent']++;
        }
        return $out;
    }

    /**
     * Each member's progress, for their Lead's view. member id => [done, total, next title|null].
     * @param list<int> $memberIds
     * @return array<int, array{done:int,total:int,next:?string}>
     */
    public static function progressFor(array $memberIds): array
    {
        $out = [];
        foreach ($memberIds as $id) {
            $p = self::forMember((int) $id);
            $next = null; foreach ($p['steps'] as $s) if ($s['key'] === $p['next']) $next = $s['title'];
            $out[(int) $id] = ['done' => $p['done'], 'total' => $p['total'], 'next' => $next];
        }
        return $out;
    }

    /**
     * @return array{steps:list<array{key:string,title:string,state:string,detail:string,url:string,action:string}>,
     *               done:int, total:int, complete:bool, next:?string}
     */
    public static function forMember(int $uid): array
    {
        if ($uid > 0) { $standing = Circles::standing($uid); if ($standing['state'] === 'lead') return self::forLead($uid, $standing['led']); }
        $place = $uid > 0 ? Circles::placeOf($uid) : null;
        $active = $place && $place['status'] === 'active';
        $pending = $place && $place['status'] === 'pending';
        $mine = $active ? Circles::mine($uid) : null;
        $partners = $active ? Circles::partnersOf($uid) : [];
        $next = $active ? CircleSessions::next((int) $place['circle_id']) : null;

        $done = [
            'profile'    => $uid > 0 && MemberSetup::complete($uid),
            'charter'    => $uid > 0 && CoiCharter::acceptedAt($uid) !== null,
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
            'charter' => ['Commit to the circle’s principle',
                $done['charter'] ? 'You have committed to integrity, reciprocity, confidentiality, consistent participation and measurable commitments.'
                    : 'Read what a circle gives you and what it asks of you, then commit to it. A few minutes.',
                '/portal/#coi-welcome', 'Read and commit'],
            'circle' => ['Join a circle',
                $active ? 'You are in ' . ($mine['name'] ?? 'a circle') . ', led by ' . ($mine['lead_name'] ?? 'your Lead') . '.'
                    : (Circles::generational() ? (Circles::isPatron($uid) ? 'As a patron, you stand outside the circles: the site does not place you in one.' : 'The site places you in a circle within a day, oldest account first. You will get an email.')
                        : ($pending ? 'You asked to join. The Lead accepts or declines; you will be told.' : 'Pick an open circle at your level and ask to join with a short note.')),
                '/coi/#find-a-circle', $pending ? 'See my request' : 'Find a circle'],
            'partner' => ['Meet your COI partner',
                $done['partner'] ? 'Your partner is ' . $partnerNames . '. Say hello before the session.' : 'You are paired as soon as the circle has two members.',
                '/coi/#my-circle', 'See my partner'],
            'session' => ['Come to your first session',
                $done['session'] ? 'You have been marked at a session. Keep coming.'
                    : ($next ? 'Next session: ' . CircleSessions::local((string) $next['scheduled_at']) . '. Arrive before time.' : 'Your Lead schedules it; the invite has the time and the link.'),
                '/coi/#my-circle', 'See the next session'],
            'commitment' => ['Set your first commitment',
                $done['commitment'] ? 'You have made a commitment. Your partner checks in on it.' : 'One thing you will do before the next session, in one of the ten territories.',
                '/coi/#my-circle', 'Set my commitment'],
        ];

        /* Patrons stand outside the circles (ADR 0142): only the steps that are theirs. */
        $keys = self::STEPS;
        if (!$active && !$pending && $uid > 0 && Circles::generational() && Circles::isPatron($uid)) $keys = ['profile', 'charter'];
        $steps = []; $nextKey = null; $count = 0;
        foreach ($keys as $k) {
            if ($done[$k]) { $state = 'done'; $count++; }
            elseif ($k === 'circle' && $pending) { $state = 'waiting'; $nextKey = $nextKey ?? $k; }   /* waiting on the Lead shows as such, even with an earlier step still to do */
            elseif ($nextKey === null) { $state = 'now'; $nextKey = $k; }
            else $state = 'later';
            [$title, $detail, $url, $action] = $text[$k];
            $steps[] = ['key' => $k, 'title' => $title, 'state' => $state, 'detail' => $detail, 'url' => $url, 'action' => $action];
        }
        return ['steps' => $steps, 'done' => $count, 'total' => count($keys), 'complete' => $count === count($keys), 'next' => $nextKey, 'role' => $keys === self::STEPS ? 'member' : 'patron'];
    }

    /** A Lead's first steps, read from the circles they lead (at least one). */
    private static function forLead(int $uid, array $led): array
    {
        $first = $led[0];
        $href = '#circle-' . (int) $first['id'];
        $names = implode(' and ', array_map(static fn($c) => (string) $c['name'], $led));
        $members = max(array_map(static fn($c) => count($c['members']), $led));
        $sessions = []; $held = null; $marked = false;
        foreach ($led as $c) foreach (class_exists('CircleSessions') ? CircleSessions::forCircle((int) $c['id'], 6) : [] as $x) {
            $sessions[] = $x;
            if ($x['past'] && $x['members'] && !array_filter($x['members'], static fn($m) => !in_array($m['attendance'], ['attended', 'missed'], true))) $marked = true;
            if ($x['past'] && !$held) $held = $x;
        }
        $done = [
            'profile' => MemberSetup::complete($uid),
            'charter' => CoiCharter::acceptedAt($uid) !== null,
            'circle'  => true,
            'members' => $members >= 2,
            'session' => $sessions !== [],
            'roll'    => $marked,
        ];
        $text = [
            'profile' => ['Finish your profile', $done['profile'] ? 'Your members can see who you are.' : 'Your members see your name, photo and what you do.', '/portal/#membership', 'Finish my profile'],
            'charter' => ['Commit to the circle’s principle', $done['charter'] ? 'You have committed to it; your members commit to it too.' : 'Read what a circle gives and asks, then commit to it, as your members will.', '/portal/#coi-welcome', 'Read and commit'],
            'circle'  => ['Open your circle', 'You lead ' . $names . '.', $href, 'Open my circle'],
            'members' => ['Fill at least two seats', $members . ' member' . ($members === 1 ? '' : 's') . ' so far. Members at its level ask to join from Find a circle; accept them from your requests. The office places members who are waiting.', $href, 'See my circle'],
            'session' => ['Schedule the first session', $done['session'] ? 'A session is booked or held.' : 'Pick a time: one invite goes to every member, with the link and the agenda.', $href, 'Schedule a session'],
            'roll'    => ['Mark who came, and their commitments', $done['roll'] ? 'Attendance is marked. Every member left with a commitment.' : ($held ? 'Your session on ' . CircleSessions::local($held['scheduled_at'], 'D j M') . ' is not marked yet.' : 'After the session, mark who came and write each member’s commitment.'), $href, 'Mark attendance'],
        ];
        $steps = []; $nextKey = null; $count = 0;
        foreach (self::LEAD_STEPS as $k) {
            if ($done[$k]) { $state = 'done'; $count++; }
            elseif ($nextKey === null) { $state = 'now'; $nextKey = $k; }
            else $state = 'later';
            [$title, $detail, $url, $action] = $text[$k];
            $steps[] = ['key' => $k, 'title' => $title, 'state' => $state, 'detail' => $detail, 'url' => $url, 'action' => $action];
        }
        return ['steps' => $steps, 'done' => $count, 'total' => count(self::LEAD_STEPS), 'complete' => $count === count(self::LEAD_STEPS), 'next' => $nextKey, 'role' => 'lead'];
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
