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
 * ESSENTIALS (ADR 0107). Every account, learners too, also gives the details the office
 * needs to reach and look after them: first and last name, a phone (WhatsApp) number, the
 * full date of birth, gender (Male or Female) and an emergency contact (name, how they are
 * related, phone). An account that finished the old profile is asked for only these, once,
 * at its next sign-in. The date of birth lives with the birthday (lms_users.birthday and
 * birth_year, lib/Birthdays.php): a member who gave only the day adds the year, and a
 * different day is still the office's to change, because the birthday gift hangs on it.
 * None of it is ever public; the audit names the fields saved, never their values.
 *
 * Their own account only: the id comes from the session. Every save is audited.
 */
declare(strict_types=1);

final class MemberSetup
{
    public const LIMITS = ['profession' => [2, 120], 'location' => [2, 120], 'about' => [20, Bio::MAX]];

    /** The details every account gives (ADR 0107), in the order the form asks for them, with how a refusal names them. */
    public const ESSENTIALS = ['first_name' => 'your first name', 'last_name' => 'your last name', 'gender' => 'your gender', 'dob' => 'your date of birth',
                               'phone' => 'your phone number', 'ec_name' => 'your emergency contact\'s name', 'ec_relation' => 'how your emergency contact is related to you',
                               'ec_phone' => 'your emergency contact\'s phone number'];
    /** Male or Female: the owner's choice, no third answer (ADR 0107). */
    public const GENDERS = ['male' => 'Male', 'female' => 'Female'];
    /**
     * How a member likes to be addressed, chosen by them (ADR 0137). Optional, and used only to greet
     * them in the season's and gift messages: never in the portal, on cards or in lists. No "Miss":
     * "Ms." is for every woman, as the office asked.
     */
    public const TITLES = ['Mr' => 'Mr.', 'Ms' => 'Ms.', 'Mrs' => 'Mrs.', 'Dr' => 'Dr.', 'Prof' => 'Prof.', 'Engr' => 'Engr.', 'Barr' => 'Barr.', 'Arc' => 'Arc.', 'Chief' => 'Chief'];
    public const RELATIONS = ['Parent', 'Guardian', 'Spouse', 'Sibling', 'Child', 'Other relative', 'Friend'];
    public const NAME_MAX = 60;
    /** The youngest and oldest a date of birth may make someone, as Birthdays::set() allows. */
    public const AGE = [5, 110];

    /**
     * What a member does for a living, picked from one fixed list (ADR 0086). Broad on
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
        Birthdays::ensure();
        foreach (['profession' => "VARCHAR(120) NOT NULL DEFAULT ''", 'location' => "VARCHAR(120) NOT NULL DEFAULT ''", 'setup_at' => "VARCHAR(32) NOT NULL DEFAULT ''",
                  'first_name' => "VARCHAR(60) NOT NULL DEFAULT ''", 'last_name' => "VARCHAR(60) NOT NULL DEFAULT ''", 'gender' => "VARCHAR(6) NOT NULL DEFAULT ''",
                  'ec_name' => "VARCHAR(120) NOT NULL DEFAULT ''", 'ec_relation' => "VARCHAR(30) NOT NULL DEFAULT ''", 'ec_phone' => "VARCHAR(24) NOT NULL DEFAULT ''", 'title' => "VARCHAR(8) NOT NULL DEFAULT ''"] as $c => $decl) {
            try { if (!Database::columnExists('member_profiles', $c)) Database::execSchema($pdo, "ALTER TABLE member_profiles ADD COLUMN $c $decl"); } catch (Throwable $e) {}
        }
    }

    /**
     * The profile and the essentials. `missing` lists every field still to give; `profile_done`
     * says the older profile (profession, place, about) is given, so only `essentials_missing`
     * is left to ask for.
     */
    public static function state(int $uid): array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT profession, location, about, phone, setup_at, first_name, last_name, gender, ec_name, ec_relation, ec_phone, title FROM member_profiles WHERE user_id = ?');
        $st->execute([$uid]);
        $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        $out = [];
        foreach (['profession', 'location', 'about', 'phone', 'first_name', 'last_name', 'gender', 'ec_name', 'ec_relation', 'ec_phone', 'title'] as $k) $out[$k] = (string) ($r[$k] ?? '');
        $b = $uid > 0 ? Birthdays::of($uid) : null;
        $out['dob'] = $b && $b['year'] > 0 ? sprintf('%04d-%s', $b['year'], $b['birthday']) : '';
        $missing = [];
        foreach (self::LIMITS as $k => [$min]) if (mb_strlen(trim($out[$k])) < $min) $missing[] = $k;
        $profileDone = $missing === [];
        $ess = [];
        foreach (array_keys(self::ESSENTIALS) as $k) {
            $v = trim($out[$k]);
            $bad = $v === '' || (in_array($k, ['phone', 'ec_phone'], true) && !self::phoneOk($v))
                || ($k === 'gender' && !isset(self::GENDERS[$v])) || ($k === 'ec_relation' && !in_array($v, self::RELATIONS, true));
            if ($bad) $ess[] = $k;
        }
        return $out + ['complete' => $profileDone && $ess === [], 'missing' => array_merge($missing, $ess), 'profile_done' => $profileDone, 'essentials_missing' => $ess];
    }

    /** A number someone can be called or messaged on: 10 to 15 digits once spaces and dashes are gone. */
    public static function phoneOk(string $raw): bool
    {
        $p = MemberRoster::cleanPhone($raw);
        $n = strlen((string) preg_replace('/\D/', '', $p));
        return $p !== '' && $n >= 10 && $n <= 15 && !preg_match('/[^\d+]|.\+/', $p);
    }

    /** Their chosen title ("Ms."), or '' (ADR 0137). */
    public static function titleOf(int $uid): string
    {
        if ($uid <= 0) return '';
        self::ensure();
        $st = Database::pdo()->prepare('SELECT title FROM member_profiles WHERE user_id = ?');
        $st->execute([$uid]);
        return self::TITLES[(string) ($st->fetchColumn() ?: '')] ?? '';
    }

    /** Set or clear one's own title (Settings). $uid comes from the session; '' clears it. */
    public static function setTitle(int $uid, string $title): array
    {
        self::ensure();
        if ($uid <= 0) return ['ok' => false, 'code' => 'not_found', 'error' => 'Please sign in.'];
        if ($title !== '' && !isset(self::TITLES[$title])) return ['ok' => false, 'code' => 'invalid', 'error' => 'Choose a title from the list, or no title.'];
        $pdo = Database::pdo();
        $was = self::state($uid)['title'];
        $has = $pdo->prepare('SELECT 1 FROM member_profiles WHERE user_id = ?');
        $has->execute([$uid]);
        if (!$has->fetchColumn()) {
            $pdo->prepare("INSERT INTO member_profiles (user_id, phone, centre, joined_on, notes, work_roles, about, source, updated_at) VALUES (?,'','','','','','','self',?)")->execute([$uid, gmdate('Y-m-d H:i:s')]);
        }
        $pdo->prepare('UPDATE member_profiles SET title = ?, updated_at = ? WHERE user_id = ?')->execute([$title, gmdate('Y-m-d H:i:s'), $uid]);
        if ($was !== $title) AdminAudit::log('people', 'profile_title', 'user:' . $uid, $title === '' ? 'cleared' : $title);
        return ['ok' => true, 'title' => $title];
    }

    /** The account's name, split for the form: what they gave, else a guess from the account name. */
    public static function nameParts(int $uid, string $accountName): array
    {
        $st = self::state($uid);
        if ($st['first_name'] !== '' || $st['last_name'] !== '') return [$st['first_name'], $st['last_name']];
        $w = preg_split('/\s+/u', trim($accountName)) ?: [];
        $first = (string) array_shift($w);
        return [$first, trim(implode(' ', $w))];
    }

    /** What is wrong with the essentials as typed, or null. $uid lets a date of birth be checked against a birthday already recorded. */
    public static function checkEssentials(array $in, int $uid = 0): ?string
    {
        foreach (['first_name', 'last_name'] as $k) {
            $v = self::clean((string) ($in[$k] ?? ''));
            if ($v === '') return 'Add ' . self::ESSENTIALS[$k] . '.';
            if (mb_strlen($v) > self::NAME_MAX) return ucfirst(self::ESSENTIALS[$k]) . ' is too long: at most ' . self::NAME_MAX . ' characters.';
            if (!preg_match("/^\p{L}[\p{L}\p{M}' .\-]*$/u", $v) || preg_match('/\.\p{L}/u', $v)) return 'Write ' . self::ESSENTIALS[$k] . ' in letters only.';
        }
        if (($t = (string) ($in['title'] ?? '')) !== '' && !isset(self::TITLES[$t])) return 'Choose a title from the list, or no title.';
        if (!isset(self::GENDERS[(string) ($in['gender'] ?? '')])) return 'Choose Male or Female.';
        $dob = trim((string) ($in['dob'] ?? ''));
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $dob, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) return 'Add your date of birth: the day, month and year.';
        $age = (int) date_diff(date_create($dob), date_create('today'))->format('%r%y');
        if ($dob > gmdate('Y-m-d') || $age < self::AGE[0] || $age > self::AGE[1]) return 'Check the year of your date of birth.';
        if ($uid > 0 && ($b = Birthdays::of($uid)) !== null
            && ($b['birthday'] !== $m[2] . '-' . $m[3] || ($b['year'] > 0 && $b['year'] !== (int) $m[1]))) {
            return 'Your birthday is already recorded as ' . Birthdays::label(['birthday' => $b['birthday'], 'year' => $b['year']]) . '. If that is wrong, ask the office to correct it.';
        }
        if (!self::phoneOk((string) ($in['phone'] ?? ''))) return 'Add your phone number, the one you use for WhatsApp, like 0803 123 4567.';
        $ec = self::clean((string) ($in['ec_name'] ?? ''));
        if (mb_strlen($ec) < 2) return 'Add ' . self::ESSENTIALS['ec_name'] . '.';
        if (mb_strlen($ec) > 120 || preg_match('~https?://|www\.|@~i', $ec)) return 'Write your emergency contact\'s name only.';
        if (!in_array((string) ($in['ec_relation'] ?? ''), self::RELATIONS, true)) return 'Choose how your emergency contact is related to you.';
        if (!self::phoneOk((string) ($in['ec_phone'] ?? ''))) return 'Add your emergency contact\'s phone number.';
        $digits = static fn(string $p) => substr((string) preg_replace('/\D/', '', $p), -10);
        if ($digits((string) $in['ec_phone']) === $digits((string) $in['phone'])) return 'Your emergency contact needs their own number, not yours.';
        return null;
    }

    /**
     * Save the essentials alone: the step an account that finished the older profile sees
     * (ADR 0107). The account name becomes "First Last". $uid and $email come from the session.
     */
    public static function saveEssentials(int $uid, string $email, array $in): array
    {
        self::ensure();
        if ($uid <= 0) return ['ok' => false, 'code' => 'not_found', 'error' => 'Please sign in.'];
        if ($e = self::checkEssentials($in, $uid)) return ['ok' => false, 'code' => 'invalid', 'part' => 1, 'error' => $e];
        self::writeEssentials($uid, $email, $in, gmdate('Y-m-d H:i:s'));
        return ['ok' => true] + self::state($uid);
    }

    private static function writeEssentials(int $uid, string $email, array $in, string $now): void
    {
        $pdo = Database::pdo();
        $was = self::state($uid);
        $v = ['first_name' => self::clean((string) $in['first_name']), 'last_name' => self::clean((string) $in['last_name']), 'gender' => (string) $in['gender'],
              'phone' => MemberRoster::cleanPhone((string) $in['phone']), 'ec_name' => self::clean((string) $in['ec_name']), 'ec_relation' => (string) $in['ec_relation'],
              'ec_phone' => MemberRoster::cleanPhone((string) $in['ec_phone'])];
        $has = $pdo->prepare('SELECT 1 FROM member_profiles WHERE user_id = ?');
        $has->execute([$uid]);
        if (!$has->fetchColumn()) {
            $pdo->prepare("INSERT INTO member_profiles (user_id, phone, centre, joined_on, notes, work_roles, about, source, updated_at) VALUES (?,'','','','','','','self',?)")->execute([$uid, $now]);
        }
        $pdo->prepare('UPDATE member_profiles SET first_name = ?, last_name = ?, gender = ?, phone = ?, ec_name = ?, ec_relation = ?, ec_phone = ?, updated_at = ? WHERE user_id = ?')
            ->execute([$v['first_name'], $v['last_name'], $v['gender'], $v['phone'], $v['ec_name'], $v['ec_relation'], $v['ec_phone'], $now, $uid]);
        $pdo->prepare('UPDATE lms_users SET name = ? WHERE id = ?')->execute([$v['first_name'] . ' ' . $v['last_name'], $uid]);
        if (array_key_exists('title', $in)) $pdo->prepare('UPDATE member_profiles SET title = ? WHERE user_id = ?')->execute([(string) $in['title'], $uid]);
        /* The date of birth: recorded when there was none, or the year added to the same day. checkEssentials() refused any other. */
        $b = Birthdays::of($uid);
        if ($b === null || $b['year'] === 0) Birthdays::set($uid, trim((string) $in['dob']));
        $changed = [];
        foreach ($v + ['dob' => trim((string) $in['dob'])] as $k => $val) if ((string) ($was[$k] ?? '') !== $val) $changed[] = $k;
        /* Field names only: a date of birth or a relative's number does not belong in the audit log. */
        AdminAudit::log('people', $was['essentials_missing'] ? 'profile_essentials' : 'profile_essentials_edit', 'user:' . $uid,
            'Gave their essential details: ' . ($changed ? implode(', ', $changed) : 'no change'), null, strtolower(trim($email)));
    }

    public static function complete(int $uid): bool
    {
        return $uid > 0 && self::state($uid)['complete'];
    }

    /** What is wrong with the profile as typed, or null. */
    public static function check(array $in, int $uid = 0): ?string
    {
        if (($e = self::checkEssentials($in, $uid)) !== null) return $e;
        $names = ['profession' => 'your profession', 'location' => 'where you are', 'about' => 'a few lines about you'];
        foreach (self::LIMITS as $k => [$min, $max]) {
            $v = $k === 'about' ? Bio::tidy((string) ($in[$k] ?? '')) : self::clean((string) ($in[$k] ?? ''));
            if (mb_strlen($v) < $min) return 'Add ' . $names[$k] . ($k === 'about' ? ' (at least ' . $min . ' characters)' : '') . '.';
            if (mb_strlen($v) > $max) return ucfirst($names[$k]) . ' is too long: at most ' . $max . ' characters.';
            if ($k !== 'about' && preg_match('~https?://|www\.|@~i', $v)) return 'Keep links and email addresses out of ' . $names[$k] . '.';
        }
        if (!self::isProfession(self::clean((string) ($in['profession'] ?? '')))) return 'Choose your profession from the list.';
        return null;
    }

    /** Save one's own profile. $uid and $email come from the session, never from the request. */
    public static function save(int $uid, string $email, array $in): array
    {
        self::ensure();
        if ($uid <= 0) return ['ok' => false, 'code' => 'not_found', 'error' => 'Please sign in.'];
        if ($e = self::check($in, $uid)) return ['ok' => false, 'code' => 'invalid', 'error' => $e];
        $pdo = Database::pdo();
        $was = self::state($uid);
        $v = ['profession' => self::clean((string) $in['profession']), 'location' => self::clean((string) $in['location']), 'about' => Bio::tidy((string) $in['about'])];
        $phone = MemberRoster::cleanPhone((string) $in['phone']);
        $now = gmdate('Y-m-d H:i:s');
        $up = $pdo->prepare("UPDATE member_profiles SET profession = ?, location = ?, about = ?, phone = ?, updated_at = ?, setup_at = CASE WHEN setup_at = '' THEN ? ELSE setup_at END WHERE user_id = ?");
        $up->execute([$v['profession'], $v['location'], $v['about'], $phone, $now, $now, $uid]);
        $has = $pdo->prepare('SELECT 1 FROM member_profiles WHERE user_id = ?');
        $has->execute([$uid]);
        if (!$has->fetchColumn()) {
            $pdo->prepare("INSERT INTO member_profiles (user_id, phone, centre, joined_on, notes, work_roles, about, source, updated_at, profession, location, setup_at) VALUES (?,?,'','','','',?,'self',?,?,?,?)")
                ->execute([$uid, $phone, $v['about'], $now, $v['profession'], $v['location'], $now]);
        }
        self::writeEssentials($uid, $email, $in, $now);
        self::syncTeam($pdo, $email, $v['profession'], $v['location']);
        $diff = AdminAudit::changes(array_intersect_key($was, $v + ['phone' => 1]), $v + ['phone' => $phone]);
        AdminAudit::log('people', $was['profile_done'] ? 'profile_setup_edit' : 'profile_setup', 'user:' . $uid,
            ($was['profile_done'] ? 'Changed their member profile: ' : 'Completed their member profile: ') . (implode(', ', array_keys($diff)) ?: 'no change'), null, strtolower(trim($email)), array_diff_key($diff, ['phone' => 1]));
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
