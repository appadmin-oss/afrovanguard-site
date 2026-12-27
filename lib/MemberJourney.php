<?php
/**
 * lib/MemberJourney.php — the 2027 framework's twelve steps of engagement, read
 * from records the member already has (ADR 0125).
 *
 * It owns no table and stores no tick: each step is done when the record that
 * proves it exists, the way COI's first steps tick themselves (ADR 0037) and
 * My Afrovanguard's tiles count (ADR 0064). Nobody can tick a step by saying
 * so, and a step comes undone only when its record does.
 *
 *   1  Identity        account essentials and a profile at least 70% filled
 *   2  Discovery       strengths chosen ("Discover my potential") and skills
 *   3  Vision          a personal vision and a goal for the planning year
 *   4  Accountability  an active seat in a Circle of Influence
 *   5  Wallet          the wallet turned on (MemberWallet)
 *   6  Celebrations    a birthday or another special date the member chose to share
 *                      (the date of birth is on every account since ADR 0107, so a
 *                      date alone proves nothing; sharing it is the step)
 *   7  Belonging       a centre, and a project chosen or placed on
 *   8  Responsibility  an appointment, or a role pick staff confirmed
 *   9  Productivity    a task completed
 *   10 Development     a certificate or a verified book
 *   11 Influence       someone introduced, or an active mentee
 *   12 Legacy          a published project they lead, or verified impact
 *
 * The levels stay the Quest's O–G and its points (lib/Levels, lib/QuestPoints):
 * these steps are what to do next, not a second ladder or a second score.
 * "Next best actions" are the first steps not yet done, in order.
 */
declare(strict_types=1);

final class MemberJourney
{
    /** key => [stage, call to action (the button), what it opens, portal section, what proves it] */
    public const STEPS = [
        'identity'       => ['Identity', 'Complete my profile', 'Your Digital Vanguard ID', 'growth', 'Your details, education, vision and strengths filled in'],
        'discovery'      => ['Discovery', 'Discover my potential', 'Opportunities matched to you', 'growth', 'Your strengths and skills chosen'],
        'vision'         => ['Vision', 'Plan my year', 'Your personal growth dashboard', 'growth', 'Your vision written and a goal set for the year'],
        'accountability' => ['Accountability', 'Join my circle', 'Accountability partners', 'mentorship', 'A seat in a Circle of Influence'],
        'wallet'         => ['Wallet', 'Activate my wallet', 'Eligible community financial benefits', 'wallet', 'Your wallet turned on'],
        'celebrations'   => ['Celebrations', 'Register my celebrations', 'Community showers and celebrations', 'growth', 'Your birthday or another special date shared with the community'],
        'belonging'      => ['Belonging', 'Find my place', 'Community membership', 'growth', 'A centre and a project'],
        'responsibility' => ['Responsibility', 'Accept a responsibility', 'Leadership development', 'growth', 'A role you hold'],
        'productivity'   => ['Productivity', 'View my tasks', 'Impact points and recognition', 'tasks', 'A task completed'],
        'development'    => ['Development', 'Start learning', 'Certificates and advancement', 'learning', 'A certificate or a verified book'],
        'influence'      => ['Influence', 'Multiply my influence', 'Influence recognition', 'mentorship', 'Someone you introduced, or a mentee'],
        'legacy'         => ['Legacy', 'Record my impact', 'Leadership and legacy awards', 'growth', 'Impact someone else has checked, or a published project you lead'],
    ];
    public const PROFILE_PCT = 70;
    public const NEXT = 3;

    /** The twelve steps for a member, each with done. */
    public static function for(int $uid): array
    {
        $done = self::done($uid);
        $out = []; $n = 0;
        foreach (self::STEPS as $key => [$stage, $cta, $reward, $section, $proof]) {
            $out[] = ['n' => ++$n, 'key' => $key, 'stage' => $stage, 'cta' => $cta, 'reward' => $reward,
                      'section' => $section, 'proof' => $proof, 'done' => !empty($done[$key])];
        }
        return $out;
    }

    /** [steps, done count, the next steps to take]. */
    public static function summary(int $uid): array
    {
        $steps = self::for($uid);
        $todo = array_values(array_filter($steps, static fn($s) => !$s['done']));
        return ['steps' => $steps, 'done' => count($steps) - count($todo), 'total' => count($steps),
                'next' => array_slice($todo, 0, self::NEXT)];
    }

    /** Which steps the records prove. Each source is read only where it exists, so a missing table is "not yet". */
    public static function done(int $uid): array
    {
        $d = [];
        $det = self::try(static fn() => MemberDetails::of($uid), []);
        $pct = (int) self::try(static fn() => MemberDetails::completeness($uid), 0);
        $essentials = (bool) self::try(static fn() => MemberSetup::complete($uid), false);
        $d['identity'] = $essentials && $pct >= self::PROFILE_PCT;
        $d['discovery'] = !empty($det['strengths']) && !empty($det['skills']);
        $year = (int) self::try(static fn() => Aspirations::planningYear(), (int) gmdate('Y'));
        $d['vision'] = trim((string) ($det['vision'] ?? '')) !== '' && self::n("SELECT COUNT(*) FROM aspirations WHERE user_id = ? AND year = ? AND status != 'dropped'", [$uid, $year]) > 0;
        /* A Lead's own circle is their circle (Circles::standing), not only a seat in someone else's. */
        $d['accountability'] = (bool) (self::try(static fn() => Circles::standing($uid), ['in_circle' => false])['in_circle'] ?? false);
        $d['wallet'] = class_exists('MemberWallet') && MemberWallet::isActive($uid);
        $d['celebrations'] = (bool) self::try(static fn() => BirthdayGifts::shares($uid), false)
            || (class_exists('MemberOccasions') && self::try(static fn() => MemberOccasions::sharedCount($uid), 0) > 0);
        $picks = self::try(static fn() => MemberPicks::forMember($uid), []);
        $centre = class_exists('HolidayGift') ? HolidayGift::centreOf($uid) : '';
        $placed = self::n("SELECT COUNT(*) FROM vol_assignments WHERE user_id = ? AND status = 'active'", [$uid]) > 0;
        $d['belonging'] = $centre !== '' && (!empty($picks['project']) || $placed);
        $roles = self::try(static fn() => count(Appointments::forUser($uid)), 0);
        $d['responsibility'] = $roles > 0 || (($picks['role']['status'] ?? '') === 'confirmed');
        $d['productivity'] = self::n('SELECT COUNT(*) FROM collab_tasks WHERE assignee_id = ? AND done = 1', [$uid]) > 0;
        $certs = self::n('SELECT COUNT(*) FROM certificates WHERE user_id = ?' . (self::try(static fn() => Database::columnExists('certificates', 'revoked_at'), false) ? " AND (revoked_at IS NULL OR revoked_at = '')" : ''), [$uid]);
        $books = 0;
        if ($certs === 0 && class_exists('NgvReading')) {
            foreach ((array) self::try(static fn() => NgvReading::shelf($uid), []) as $b) if (($b['status'] ?? '') === 'verified') { $books++; break; }
        }
        $d['development'] = $certs > 0 || $books > 0;
        $refs = (int) self::try(static fn() => Levels::referralCount($uid), 0);
        $mentees = (int) self::try(static fn() => QuestRecord::activeMentees($uid), 0);
        $d['influence'] = $refs > 0 || $mentees > 0;
        $led = self::n("SELECT COUNT(*) FROM work_project_people pp JOIN work_project_public x ON x.project_id = pp.project_id AND x.state = 'published' WHERE pp.user_id = ? AND pp.role = 'lead'", [$uid]);
        $impact = class_exists('MemberImpact') ? (int) self::try(static fn() => MemberImpact::verifiedCount($uid), 0) : 0;
        $d['legacy'] = $led > 0 || $impact > 0;
        return $d;
    }

    private static function n(string $sql, array $args): int
    {
        try { $st = Database::pdo()->prepare($sql); $st->execute($args); return (int) $st->fetchColumn(); }
        catch (Throwable $e) { return 0; }
    }

    private static function try(callable $f, $default)
    {
        try { return $f(); } catch (Throwable $e) { return $default; }
    }
}
