<?php
/**
 * lib/MemberSetup.php — everyone gives a profile when they join (ADR 0030).
 *
 * Every account, however it was made (the sign-in code, Google, an invitation, the
 * Studio's import), completes its profile before using the portal: what they do for a
 * living, where they are, and a few lines about themselves. The phone is optional.
 * The portal shows this step, and nothing else, until it is done (portal/index.php).
 *
 * It lives on the account (member_profiles), not on the public People page: a profile
 * here is never published. The profession comes from a fixed list (PROFESSIONS). When
 * the person also has a People profile (a team row on the same email), an empty
 * profession or location there is filled, and a People profession that matches the list
 * flows back here; the public page still needs their own yes (ADR 0027).
 *
 * Their own account only: the id comes from the session. Every save is audited.
 */
declare(strict_types=1);

final class MemberSetup
{
    public const LIMITS = ['profession' => [2, 120], 'location' => [2, 120], 'about' => [20, Bio::MAX]];

    /**
     * What a member does for a living, picked from one fixed list (ADR 0079). Broad on
     * purpose, so everyone finds a line without an "Other" box. Profiles saved before the
     * list keep their typed text and still count as complete; the next save picks from here.
     */
    public const PROFESSIONS = [
        'Student',
        'Teaching and education',
        'Health and care',
        'Technology and software',
        'Engineering and construction',
        'Science and research',
        'Business, sales and marketing',
        'Finance, banking and accounting',
        'Law, government and public service',
        'Arts, media and entertainment',
        'Farming, food and agriculture',
        'Skilled trades and crafts',
        'Transport and logistics',
        'Hospitality, travel and events',
        'Religious and community work',
        'Running my own business',
        'Looking for work',
        'Caring for family or home',
        'Retired',
    ];

    public static function isProfession(string $v): bool
    {
        return in_array($v, self::PROFESSIONS, true);
    }
    private static bool $ready = false;

    public static function ensure(): void
    {
        if (self::$ready) return;
        self::$ready = true;
        MemberRoster::ensure();
        $pdo = Database::pdo();
        foreach (['profession' => "VARCHAR(120) NOT NULL DEFAULT ''", 'location' => "VARCHAR(120) NOT NULL DEFAULT ''", 'setup_at' => "VARCHAR(32) NOT NULL DEFAULT ''"] as $c => $decl) {
            try { if (!Database::columnExists('member_profiles', $c)) Database::execSchema($pdo, "ALTER TABLE member_profiles ADD COLUMN $c $decl"); } catch (Throwable $e) {}
        }
    }

    /** @return array{profession:string, location:string, about:string, phone:string, complete:bool, missing:list<string>} */
    public static function state(int $uid): array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT profession, location, about, phone, setup_at FROM member_profiles WHERE user_id = ?');
        $st->execute([$uid]);
        $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        $out = ['profession' => (string) ($r['profession'] ?? ''), 'location' => (string) ($r['location'] ?? ''),
                'about' => (string) ($r['about'] ?? ''), 'phone' => (string) ($r['phone'] ?? '')];
        $missing = [];
        foreach (self::LIMITS as $k => [$min]) if (mb_strlen(trim($out[$k])) < $min) $missing[] = $k;
        return $out + ['complete' => $missing === [], 'missing' => $missing];
    }

    public static function complete(int $uid): bool
    {
        return $uid > 0 && self::state($uid)['complete'];
    }

    /** What is wrong with the profile as typed, or null. */
    public static function check(array $in): ?string
    {
        $names = ['profession' => 'your profession', 'location' => 'where you are', 'about' => 'a few lines about you'];
        foreach (self::LIMITS as $k => [$min, $max]) {
            $v = $k === 'about' ? Bio::tidy((string) ($in[$k] ?? '')) : self::clean((string) ($in[$k] ?? ''));
            if (mb_strlen($v) < $min) return 'Add ' . $names[$k] . ($k === 'about' ? ' (at least ' . $min . ' characters)' : '') . '.';
            if (mb_strlen($v) > $max) return ucfirst($names[$k]) . ' is too long: at most ' . $max . ' characters.';
            if ($k !== 'about' && preg_match('~https?://|www\.|@~i', $v)) return 'Keep links and email addresses out of ' . $names[$k] . '.';
        }
        if (!self::isProfession(self::clean((string) ($in['profession'] ?? '')))) return 'Choose your profession from the list.';
        $phone = trim((string) ($in['phone'] ?? ''));
        if ($phone !== '' && MemberRoster::cleanPhone($phone) === '') return 'That phone number is not right. Leave it empty if you prefer.';
        return null;
    }

    /** Save one's own profile. $uid and $email come from the session, never from the request. */
    public static function save(int $uid, string $email, array $in): array
    {
        self::ensure();
        if ($uid <= 0) return ['ok' => false, 'code' => 'not_found', 'error' => 'Please sign in.'];
        if ($e = self::check($in)) return ['ok' => false, 'code' => 'invalid', 'error' => $e];
        $pdo = Database::pdo();
        $was = self::state($uid);
        $v = ['profession' => self::clean((string) $in['profession']), 'location' => self::clean((string) $in['location']), 'about' => Bio::tidy((string) $in['about'])];
        $phone = trim((string) ($in['phone'] ?? '')) === '' ? $was['phone'] : MemberRoster::cleanPhone((string) $in['phone']);
        $now = gmdate('Y-m-d H:i:s');
        $up = $pdo->prepare("UPDATE member_profiles SET profession = ?, location = ?, about = ?, phone = ?, updated_at = ?, setup_at = CASE WHEN setup_at = '' THEN ? ELSE setup_at END WHERE user_id = ?");
        $up->execute([$v['profession'], $v['location'], $v['about'], $phone, $now, $now, $uid]);
        $has = $pdo->prepare('SELECT 1 FROM member_profiles WHERE user_id = ?');
        $has->execute([$uid]);
        if (!$has->fetchColumn()) {
            $pdo->prepare("INSERT INTO member_profiles (user_id, phone, centre, joined_on, notes, work_roles, about, source, updated_at, profession, location, setup_at) VALUES (?,?,'','','','',?,'self',?,?,?,?)")
                ->execute([$uid, $phone, $v['about'], $now, $v['profession'], $v['location'], $now]);
        }
        self::syncTeam($pdo, $email, $v['profession'], $v['location']);
        $diff = AdminAudit::changes(array_intersect_key($was, $v + ['phone' => 1]), $v + ['phone' => $phone]);
        AdminAudit::log('people', $was['complete'] ? 'profile_setup_edit' : 'profile_setup', 'user:' . $uid,
            ($was['complete'] ? 'Changed their member profile: ' : 'Completed their member profile: ') . (implode(', ', array_keys($diff)) ?: 'no change'), null, strtolower(trim($email)), $diff);
        return ['ok' => true] + self::state($uid);
    }

    /** Their profession changed on their People profile: keep the account's in step (ProfileAdmin::saveOwn). */
    public static function syncProfession(PDO $pdo, string $email, string $profession): void
    {
        self::ensure();
        $uid = class_exists('PersonRecord') ? PersonRecord::accountId($pdo, $email) : 0;
        if ($uid <= 0 || !self::isProfession($profession)) return;
        $pdo->prepare('UPDATE member_profiles SET profession = ? WHERE user_id = ?')->execute([$profession, $uid]);
    }

    private static function syncTeam(PDO $pdo, string $email, string $profession, string $location): void
    {
        $email = strtolower(trim($email));
        if ($email === '' || !Database::tableExists('team') || !Database::columnExists('team', 'profession')) return;
        // The People page keeps its own wording; the list only fills an empty one.
        $pdo->prepare("UPDATE team SET profession = ? WHERE LOWER(email) = ? AND profession = ''")->execute([$profession, $email]);
        $pdo->prepare("UPDATE team SET location = ? WHERE LOWER(email) = ? AND location = ''")->execute([$location, $email]);
        if (function_exists('av_team_changed')) av_team_changed();
    }

    private static function clean(string $s): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', strip_tags($s)));
    }
}
