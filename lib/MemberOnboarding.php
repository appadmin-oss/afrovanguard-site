<?php
/**
 * lib/MemberOnboarding.php — the joining step, in four parts (ADR 0079).
 *
 *   1 ABOUT YOU   profession (a fixed list), where they are, a few lines, phone,  MemberSetup
 *                 and the day and month of their birthday if they like (once)     Birthdays
 *   2 YOUR TIME   skills, interests, days and hours, in person or online,          MemberDetails
 *                 education; saved only with their agreement to the consent text,
 *                 and skippable (agreement must be free)
 *   3 YOUR GOAL   one goal for the year in their own words, private by default,    Aspirations
 *                 turned into dated steps with free resources                       GoalCoach
 *   4 SERVE       the role they would like and the project they volunteer for     MemberPicks
 *                 this session, and an idea if they have one; staff confirm
 *
 * Parts 2 to 4 are for Afrovanguard members (LmsAuth::isOrgMember); a learner gives part 1.
 * Everything is checked before anything is saved, so a refusal names the part to fix and
 * saves nothing. The account comes from the session, never the request.
 */
declare(strict_types=1);

final class MemberOnboarding
{
    public const PARTS = [1 => 'About you', 2 => 'Your time and skills', 3 => 'Your goal', 4 => 'How you will serve'];

    /** What is wrong, with the part to go back to, or null. */
    public static function check(int $uid, array $in, bool $org, ?int $now = null): ?array
    {
        if (($e = MemberSetup::check($in)) !== null) return ['part' => 1, 'error' => $e];
        if (($e = Birthdays::checkClaim($uid, (int) ($in['birth_month'] ?? 0), (int) ($in['birth_day'] ?? 0))) !== null) return ['part' => 1, 'error' => $e];
        if (!$org) return null;
        $d = is_array($in['details'] ?? null) ? $in['details'] : null;
        if ($d !== null && empty($d['consent']) && !MemberDetails::of($uid)['consented']) return ['part' => 2, 'error' => 'Tick the box to agree, or choose Skip this part.'];
        $g = is_array($in['goal'] ?? null) ? $in['goal'] : [];
        if (!Aspirations::mine($uid)) {
            if (!isset(Aspirations::CATEGORIES[(string) ($g['category'] ?? '')])) return ['part' => 3, 'error' => 'Choose what kind of goal it is.'];
            $t = trim((string) ($g['text'] ?? ''));
            if (mb_strlen($t) < 5) return ['part' => 3, 'error' => 'Write your goal in a few words.'];
            if (mb_strlen($t) > Aspirations::TEXT_MAX) return ['part' => 3, 'error' => 'Keep your goal under ' . Aspirations::TEXT_MAX . ' characters.'];
        }
        if (($e = MemberPicks::checkSetup($uid, $in, $now)) !== null) return ['part' => 4, 'error' => $e];
        return null;
    }

    /** Check, then save every part. */
    public static function submit(int $uid, string $email, array $in, bool $org, ?int $now = null): array
    {
        if ($uid <= 0) return ['ok' => false, 'code' => 'not_found', 'error' => 'Please sign in.'];
        if (($c = self::check($uid, $in, $org, $now)) !== null) return ['ok' => false, 'code' => 'invalid'] + $c;
        if ($org && is_array($in['details'] ?? null)) {
            $cur = MemberDetails::of($uid);
            $r = MemberDetails::save($uid, $in['details'] + ['birthday_show' => $cur['birthday_show'], 'history' => $cur['history'], 'consent_version' => MemberDetails::CONSENT_VERSION]);
            if (!$r['ok']) return $r + ['part' => 2];
        }
        $r = MemberSetup::save($uid, $email, $in);
        if (!$r['ok']) return $r + ['part' => 1];
        Birthdays::claim($uid, (int) ($in['birth_month'] ?? 0), (int) ($in['birth_day'] ?? 0));
        if (!$org) return $r;
        $steps = [];
        if (!Aspirations::mine($uid)) {
            $g = (array) $in['goal'];
            $a = Aspirations::add($uid, ['category' => $g['category'], 'text' => $g['text'], 'share' => ($g['share'] ?? '') === 'mentor' ? 'mentor' : 'private']);
            if ($a['ok']) $steps = (GoalCoach::plan($uid, (int) $a['id'])['steps'] ?? []);
        }
        if (($e = MemberPicks::applySetup($uid, $in, $now)) !== null) return ['ok' => false, 'code' => 'invalid', 'part' => 4, 'error' => $e] + MemberSetup::state($uid);
        return $r + ['steps' => $steps];
    }
}
