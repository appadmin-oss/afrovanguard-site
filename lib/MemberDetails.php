<?php
/**
 * lib/MemberDetails.php — the parts of a member's profile the framework asks for
 * that the account did not hold (ADR 0060): education, when they can give time,
 * what they have done before, skills and interests from one fixed list, and who
 * may see their birthday.
 *
 * NDPA: nothing here is saved until the member agrees to the current consent
 * text (CONSENT_VERSION). Changing the text means a new version, and members
 * are asked again before their next save.
 *
 * Skills come from SKILLS, a short fixed list, never free text: "who can do
 * video editing on STS?" has to be a lookup, and free-text tags drift into
 * "video", "Video Editing", "vid edit".
 *
 * Birthdays: the date is in lib/Birthdays (the member may give the day and
 * month once when they join; after that the office keeps it). Here the
 * member only chooses who sees it: the office (default), their team, or the
 * community.
 */
declare(strict_types=1);

final class MemberDetails
{
    public const CONSENT_VERSION = '2027-01';
    public const CONSENT_TEXT = 'Afrovanguard keeps these details to match you with roles, projects, mentors and learning. '
        . 'Only staff who place people and your mentors see them; they are never sold or shared outside Afrovanguard. '
        . 'You can change or clear them at any time here.';

    public const SKILLS = [
        'writing' => 'Writing', 'editing' => 'Editing & proofreading', 'translation' => 'Translation',
        'public_speaking' => 'Public speaking', 'facilitation' => 'Facilitation & training', 'teaching' => 'Teaching & tutoring',
        'mentoring' => 'Mentoring', 'counselling' => 'Counselling & care', 'event_planning' => 'Event planning',
        'project_management' => 'Project management', 'fundraising' => 'Fundraising', 'grant_writing' => 'Grant writing',
        'partnerships' => 'Partnerships & outreach', 'community_mobilising' => 'Community mobilising', 'research' => 'Research',
        'data_analysis' => 'Data analysis', 'accounting' => 'Accounting & bookkeeping', 'procurement' => 'Procurement & logistics',
        'administration' => 'Administration', 'law' => 'Law & compliance', 'hr' => 'People & HR',
        'photography' => 'Photography', 'videography' => 'Videography', 'video_editing' => 'Video editing',
        'graphic_design' => 'Graphic design', 'social_media' => 'Social media', 'journalism' => 'Journalism & reporting',
        'music' => 'Music', 'drama' => 'Drama & performance', 'web_development' => 'Web development',
        'software' => 'Software & apps', 'it_support' => 'IT support', 'ai_tools' => 'AI tools',
        'health' => 'Health & first aid', 'agriculture' => 'Agriculture', 'environment' => 'Environment & climate',
        'entrepreneurship' => 'Entrepreneurship', 'sales' => 'Sales & marketing', 'crafts' => 'Crafts & making',
        'driving' => 'Driving',
    ];
    public const SKILLS_MAX = 12;
    public const INTERESTS_MAX = 8;
    public const DAYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];
    public const HOURS = ['1-2' => '1–2 hours a week', '3-5' => '3–5 hours a week', '6-10' => '6–10 hours a week', '10+' => 'More than 10 hours a week'];
    public const MODES = ['onsite' => 'In person', 'remote' => 'Online', 'either' => 'Either'];
    public const BIRTHDAY_SHOW = ['office' => 'Only the office', 'team' => 'My team and circle', 'community' => 'The whole community'];
    public const TEXT_MAX = 300;
    public const HISTORY_MAX = 600;

    public static function ensure(): void { Appointments::ensure(); }

    /** The member's own details (defaults when none saved yet). */
    public static function of(int $uid): array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT * FROM member_details WHERE user_id = ?');
        $st->execute([$uid]);
        $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        return [
            'education' => (string) ($r['education'] ?? ''),
            'days' => array_values(array_filter(explode(',', (string) ($r['days'] ?? '')))),
            'hours' => (string) ($r['hours'] ?? ''),
            'mode' => (string) ($r['mode'] ?? ''),
            'history' => (string) ($r['history'] ?? ''),
            'birthday_show' => (string) ($r['birthday_show'] ?? 'office') ?: 'office',
            'consented' => ($r['consent_version'] ?? '') === self::CONSENT_VERSION,
            'consent_at' => (string) ($r['consent_at'] ?? ''),
            'skills' => self::tags($uid, 'skill'),
            'interests' => self::tags($uid, 'interest'),
        ];
    }

    /** Save the member's own details. Refused without agreement to the current consent text. */
    public static function save(int $uid, array $in): array
    {
        self::ensure();
        $cur = self::of($uid);
        $agree = !empty($in['consent']) && (string) ($in['consent_version'] ?? '') === self::CONSENT_VERSION;
        if (!$agree && !$cur['consented']) return self::no('consent', 'Agree to how we keep these details before saving them.');
        $edu = self::text((string) ($in['education'] ?? ''));
        $hist = self::text((string) ($in['history'] ?? ''));
        if (mb_strlen($edu) > self::TEXT_MAX) return self::no('invalid', 'Keep education under ' . self::TEXT_MAX . ' characters.');
        if (mb_strlen($hist) > self::HISTORY_MAX) return self::no('invalid', 'Keep past experience under ' . self::HISTORY_MAX . ' characters.');
        $days = array_values(array_intersect(self::DAYS, array_map('strval', (array) ($in['days'] ?? []))));
        $hours = (string) ($in['hours'] ?? '');
        if ($hours !== '' && !isset(self::HOURS[$hours])) return self::no('invalid', 'Choose how many hours.');
        $mode = (string) ($in['mode'] ?? '');
        if ($mode !== '' && !isset(self::MODES[$mode])) return self::no('invalid', 'Choose in person, online or either.');
        $bshow = (string) ($in['birthday_show'] ?? 'office');
        if (!isset(self::BIRTHDAY_SHOW[$bshow])) return self::no('invalid', 'Choose who sees your birthday.');
        $skills = array_values(array_unique(array_map('strval', (array) ($in['skills'] ?? []))));
        $interests = array_values(array_unique(array_map('strval', (array) ($in['interests'] ?? []))));
        foreach ($skills as $s) if (!isset(self::SKILLS[$s])) return self::no('invalid', 'Pick skills from the list.');
        foreach ($interests as $s) if (!isset(Aspirations::CATEGORIES[$s])) return self::no('invalid', 'Pick interests from the list.');
        if (count($skills) > self::SKILLS_MAX) return self::no('invalid', 'Pick up to ' . self::SKILLS_MAX . ' skills: the ones you would be asked for.');
        if (count($interests) > self::INTERESTS_MAX) return self::no('invalid', 'Pick up to ' . self::INTERESTS_MAX . ' interests.');

        $pdo = Database::pdo();
        $now = gmdate('Y-m-d H:i:s');
        $cat = $agree ? $now : $cur['consent_at'];
        $pdo->beginTransaction();
        try {
            $pdo->prepare('DELETE FROM member_details WHERE user_id = ?')->execute([$uid]);
            $pdo->prepare('INSERT INTO member_details (user_id, education, days, hours, mode, history, birthday_show, consent_version, consent_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?)')
                ->execute([$uid, $edu, implode(',', $days), $hours, $mode, $hist, $bshow, self::CONSENT_VERSION, $cat, $now]);
            $pdo->prepare('DELETE FROM member_tags WHERE user_id = ?')->execute([$uid]);
            $ins = $pdo->prepare('INSERT INTO member_tags (user_id, kind, tag) VALUES (?,?,?)');
            foreach ($skills as $s) $ins->execute([$uid, 'skill', $s]);
            foreach ($interests as $s) $ins->execute([$uid, 'interest', $s]);
            $pdo->commit();
        } catch (Throwable $e) { $pdo->rollBack(); throw $e; }
        return ['ok' => true, 'details' => self::of($uid)];
    }

    /** Clear everything here: the member's right to erase. */
    public static function clear(int $uid): array
    {
        self::ensure();
        $pdo = Database::pdo();
        $pdo->prepare('DELETE FROM member_details WHERE user_id = ?')->execute([$uid]);
        $pdo->prepare('DELETE FROM member_tags WHERE user_id = ?')->execute([$uid]);
        return ['ok' => true];
    }

    /** Members who list a skill (staff placing people). Only those who consented are ever stored. */
    public static function withSkill(string $skill, int $limit = 100): array
    {
        self::ensure();
        if (!isset(self::SKILLS[$skill])) return [];
        $st = Database::pdo()->prepare("SELECT u.id, u.name FROM member_tags t JOIN lms_users u ON u.id = t.user_id WHERE t.kind = 'skill' AND t.tag = ? ORDER BY u.name LIMIT " . max(1, min(500, $limit)));
        $st->execute([$skill]);
        return array_map(static fn($r) => ['id' => (int) $r['id'], 'name' => (string) $r['name']], $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /** How complete the profile is, 0–100, from the parts that help place a person. */
    public static function completeness(int $uid): int
    {
        $d = self::of($uid);
        if (!$d['consented']) return 0;
        $parts = [$d['education'] !== '', $d['days'] !== [], $d['hours'] !== '', $d['mode'] !== '', $d['history'] !== '', $d['skills'] !== [], $d['interests'] !== []];
        return (int) round(100 * count(array_filter($parts)) / count($parts));
    }

    /** For the Studio summary: how many members have saved details, and the most listed skills. */
    public static function summary(): array
    {
        self::ensure();
        $pdo = Database::pdo();
        $n = (int) $pdo->query("SELECT COUNT(*) FROM member_details WHERE consent_version != ''")->fetchColumn();
        $top = [];
        foreach ($pdo->query("SELECT tag, COUNT(*) AS n FROM member_tags WHERE kind = 'skill' GROUP BY tag ORDER BY n DESC, tag LIMIT 8")->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $top[] = ['tag' => (string) $r['tag'], 'label' => self::SKILLS[$r['tag']] ?? $r['tag'], 'n' => (int) $r['n']];
        }
        return ['with_details' => $n, 'top_skills' => $top];
    }

    private static function tags(int $uid, string $kind): array
    {
        $st = Database::pdo()->prepare('SELECT tag FROM member_tags WHERE user_id = ? AND kind = ? ORDER BY tag');
        $st->execute([$uid, $kind]);
        return array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN) ?: []);
    }

    private static function text(string $s): string { return trim((string) preg_replace('/\s+/u', ' ', strip_tags($s))); }
    private static function no(string $code, string $error): array { return ['ok' => false, 'code' => $code, 'error' => $error]; }
}
