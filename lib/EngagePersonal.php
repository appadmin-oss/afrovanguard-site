<?php
/**
 * lib/EngagePersonal.php — what makes a message this person's, not "Hi {name}".
 *
 * context($uid) gathers only facts the site already holds about the member:
 * first name, centre, member level, months with Afrovanguard, message level,
 * a volunteer project, check-ins this month, NGV track, open commitments,
 * a birthday this week, the next step of their own goal, days on the site this month,
 * and the tenet their recent activity shows most.
 *
 * line($ctx, $kind) picks ONE true, specific, encouraging sentence from those
 * facts: rule-based, free, and always available. It never invents, never
 * shames (no "you missed…"), and says nothing at all when nothing fits.
 *
 * render($text, $ctx) fills {first} {centre} {project} {months} {track}, and {year}
 * (the member's year in one line, in the year-end season; YearLetter::lineFor).
 * Unknown tokens are removed, never shown to the member.
 *
 * The AI rewrite (lib/EngageAi.php::personalise) starts from the same context,
 * so it can only use facts that are here.
 */
declare(strict_types=1);

final class EngagePersonal
{
    public static function context(int $uid): array
    {
        $db = Database::pdo();
        $c = ['uid' => $uid, 'first' => '', 'centre' => '', 'level' => '', 'months' => 0, 'engagement' => 'active',
              'project' => '', 'checkins_month' => 0, 'track' => '', 'commitments' => 0, 'birthday_week' => false, 'tz' => Engage::HQ_TZ, 'step' => '', 'days_30' => 0, 'trait' => ''];
        try {
            $st = $db->prepare('SELECT u.name, u.level, u.birthday, u.created_at, p.centre, p.joined_on FROM lms_users u LEFT JOIN member_profiles p ON p.user_id = u.id WHERE u.id = ?');
            $st->execute([$uid]);
            if ($r = $st->fetch(PDO::FETCH_ASSOC)) {
                $f = Engage::firstName((string) $r['name']); $c['first'] = $f === 'friend' ? '' : $f;   /* a title typed into the name is skipped (ADR 0137) */
                $c['centre'] = trim((string) ($r['centre'] ?? ''));
                $c['level'] = (string) ($r['level'] ?? '');
                $start = MemberRoster::joined($uid, $r)['date'];   /* the recorded date, else the year in their ID, else the account */
                if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $start)) {
                    $d = (new DateTimeImmutable($start))->diff(new DateTimeImmutable(Engage::hqToday()));
                    $c['months'] = max(0, $d->y * 12 + $d->m);
                }
                $bd = (string) ($r['birthday'] ?? '');   // MM-DD, never the year
                if (preg_match('/^\d{2}-\d{2}$/', $bd)) {
                    $today = new DateTimeImmutable(Engage::hqToday());
                    for ($i = 0; $i < 7; $i++) if ($today->modify("+$i day")->format('m-d') === $bd) { $c['birthday_week'] = true; break; }
                }
            }
        } catch (Throwable $e) {}
        $c['tz'] = function_exists('av_user_tz') ? av_user_tz($uid) : Engage::HQ_TZ;
        if (class_exists('EngageLevels')) $c['engagement'] = EngageLevels::levelOf($uid);
        try {
            $st = $db->prepare("SELECT p.name FROM vol_assignments a JOIN vol_projects p ON p.id = a.project_id WHERE a.user_id = ? AND a.status = 'active' ORDER BY a.id DESC LIMIT 1");
            $st->execute([$uid]);
            $c['project'] = (string) ($st->fetchColumn() ?: '');
        } catch (Throwable $e) {}
        try {
            $st = $db->prepare("SELECT COUNT(*) FROM gate_attendance WHERE member_id = ? AND day >= ? AND status IN ('present','late')");
            $st->execute([$uid, substr(Engage::hqToday(), 0, 8) . '01']);
            $c['checkins_month'] = (int) $st->fetchColumn();
        } catch (Throwable $e) {}
        try {
            if (class_exists('NgvDb')) {
                $st = NgvDb::pdo()->prepare("SELECT track FROM ngv_participants WHERE member_id = ? AND status = 'active' LIMIT 1");
                $st->execute([$uid]);
                $c['track'] = (string) ($st->fetchColumn() ?: '');
            }
        } catch (Throwable $e) {}
        try {
            $st = $db->prepare("SELECT COUNT(*) FROM commitments WHERE member_id = ? AND status = 'open'");
            $st->execute([$uid]);
            $c['commitments'] = (int) $st->fetchColumn();
        } catch (Throwable $e) {}
        /* The next step of the member's own open goal (GoalCoach), and their days on the site (MemberVisits, ADR 0091/0092).
           Both are for the member's own messages only: factsForAi() leaves them out, as the goal is private. */
        try {
            if (class_exists('GoalCoach')) {
                GoalCoach::ensure();
                $st = $db->prepare("SELECT s.title FROM aspiration_steps s JOIN aspirations a ON a.id = s.aspiration_id WHERE s.user_id = ? AND s.done_at = '' AND a.status = 'open' ORDER BY s.due_on = '', s.due_on, s.seq, s.id LIMIT 1");
                $st->execute([$uid]);
                $c['step'] = (string) ($st->fetchColumn() ?: '');
            }
        } catch (Throwable $e) {}
        /* One trait the site works out from the birthday (Alignment::traitOf). Never the sign. */
        if (class_exists('Alignment')) { try { $c['trait'] = Alignment::traitOf($uid); } catch (Throwable $e) {} }
        if (class_exists('MemberVisits')) { try { $c['days_30'] = (int) MemberVisits::summary($uid)['days_30']; } catch (Throwable $e) {} }
        return $c;
    }

    /** Fill tokens; drop any the member has no value for, and tidy what that leaves. */
    /** The members' portal, as a full link: what {portal} becomes. */
    public static function portalUrl(): string
    {
        return (defined('SITE_URL') ? rtrim((string) SITE_URL, '/') : '') . '/portal/';
    }

    public static function render(string $text, array $ctx): string
    {
        $map = ['{first}' => $ctx['first'] !== '' ? $ctx['first'] : 'friend', '{centre}' => $ctx['centre'], '{project}' => $ctx['project'],
                '{months}' => (string) $ctx['months'], '{track}' => $ctx['track']];
        /* {year}: one true line about the member's year, in the year-end season only (lib/YearLetter.php, ADR 0097). */
        if (str_contains($text, '{year}') && class_exists('YearLetter')) $map['{year}'] = YearLetter::lineFor((int) ($ctx['uid'] ?? 0));
        /* {portal}: the link to the member's portal, from the site's own address, so a template never holds a hard-coded link. */
        $map['{portal}'] = self::portalUrl();
        $out = strtr($text, $map);
        $out = (string) preg_replace('/\{[a-z_]+\}/', '', $out);
        return trim((string) preg_replace(['/\s+([,.;:!?])/', '/ {2,}/', '/\(\s*\)/'], ['$1', ' ', ''], $out));
    }

    /**
     * One sentence that could only be about this person, or '' when nothing true fits.
     * $kind: affirm | digest | broadcast | winback. Order: a moment first, then what they do, then belonging.
     */
    public static function line(array $c, string $kind = 'affirm'): string
    {
        $first = $c['first'] !== '' ? $c['first'] : '';
        $opts = [];
        if ($c['birthday_week'] && $kind !== 'winback') $opts[] = 'It is your birthday week' . ($first ? ', ' . $first : '') . ', and all of us at Afrovanguard are celebrating you.';
        if ($c['checkins_month'] >= 3) $opts[] = $c['checkins_month'] . ' check-ins' . ($c['centre'] !== '' ? ' at ' . $c['centre'] : '') . ' this month. Thank you for showing up so often.';
        if ($c['project'] !== '') $opts[] = 'Your ' . $c['project'] . ' team is better because you are in it.';
        if ($c['track'] !== '') $opts[] = 'Every day you put into the ' . $c['track'] . ' track counts.';
        if ($c['commitments'] > 0 && $kind === 'affirm') $opts[] = 'You have ' . $c['commitments'] . ' promise' . ($c['commitments'] === 1 ? '' : 's') . ' in progress. Today is a good day to keep one.';
        if (($c['step'] ?? '') !== '' && in_array($kind, ['affirm', 'digest'], true)) $opts[] = 'Your next step toward your goal: “' . (mb_strlen($c['step']) > 70 ? rtrim(mb_substr($c['step'], 0, 69)) . '…' : $c['step']) . '”.';
        if (($c['days_30'] ?? 0) >= 8 && $kind !== 'winback') $opts[] = 'You were on the site ' . $c['days_30'] . ' days this month. That steadiness shows.';
        if (($c['trait'] ?? '') !== '' && in_array($kind, ['affirm', 'digest'], true)) $opts[] = 'Bring ' . $c['trait'] . ' to ' . ($kind === 'digest' ? 'the week ahead' : 'whatever you do today') . '.';
        if (in_array($c['months'], [1, 3, 6, 12, 24, 36], true)) $opts[] = ($c['months'] >= 12 ? intdiv($c['months'], 12) . ' year' . ($c['months'] >= 24 ? 's' : '') : $c['months'] . ' month' . ($c['months'] === 1 ? '' : 's')) . ' with Afrovanguard. Thank you for staying the course.';
        if ($kind === 'winback') $opts[] = $c['centre'] !== '' ? 'Your people at ' . $c['centre'] . ' would love to see you.' : 'Your people would love to see you.';
        if (!$opts && $c['centre'] !== '' && $kind !== 'digest') $opts[] = $c['centre'] . ' is stronger with you in it.';
        if (!$opts) return '';
        /* Stable for the day, different tomorrow. */
        return $opts[crc32($c['uid'] . Engage::hqToday() . $kind) % count($opts)];
    }

    /** The facts the AI may use, as plain lines; nothing else about the member is sent to it. */
    public static function factsForAi(array $c): string
    {
        $f = [];
        if ($c['first'] !== '') $f[] = 'First name: ' . $c['first'];
        if ($c['centre'] !== '') $f[] = 'Centre: ' . $c['centre'];
        if ($c['months'] > 0) $f[] = 'Months with Afrovanguard: ' . $c['months'];
        if ($c['project'] !== '') $f[] = 'Volunteers on: ' . $c['project'];
        if ($c['track'] !== '') $f[] = 'NextGen Vanguard track: ' . $c['track'];
        if ($c['checkins_month'] > 0) $f[] = 'Centre check-ins this month: ' . $c['checkins_month'];
        if ($c['commitments'] > 0) $f[] = 'Open commitments: ' . $c['commitments'];
        if ($c['birthday_week']) $f[] = 'Birthday this week: yes';
        if (($c['trait'] ?? '') !== '') $f[] = 'A strength to name: ' . $c['trait'];
        $f[] = 'Engagement: ' . (EngageLevels::LABELS[$c['engagement']] ?? 'Active');
        return implode("\n", $f);
    }
}
