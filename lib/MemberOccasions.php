<?php
/**
 * lib/MemberOccasions.php — the special dates a member registers beyond their birthday,
 * each shared or not by the member's own choice (the 2027 framework's "Register your
 * special moments"; ADR 0126).
 *
 * The birthday is already on every account (ADR 0107) and shared only when the member
 * turns it on (Milestones::PREF_BIRTHDAY, ADR 0093). Other occasions work the same way:
 *
 *   · Nothing is shared unless the member ticks it. Shared means the people near them
 *     (circle, mentors and mentees, centre: BirthdayGifts::nearness) see it on the day,
 *     exactly as a shared birthday. Nobody else learns the date.
 *   · On the day, those people can send a wish, which the AI checks before it reaches
 *     the member (ADR 0109), through BirthdayGifts with the occasion as its key.
 *   · The shower occasions (wedding and business anniversaries, graduation) also take a
 *     gift into the member's wallet through the same checkout and the same two-person
 *     payouts; never for a member under 18 (BirthdayGifts::canReceiveMoney). The others
 *     are celebrated with wishes: recognition, patronage or promotion, not money.
 *   · The volunteer anniversary is not entered here: it is the join date, which the site
 *     already celebrates every year (Milestones member_y{n}).
 *
 * Only the member writes their own rows; the id always comes from the session.
 */
declare(strict_types=1);

final class MemberOccasions
{
    /** kind => [label, the community benefit, takes gifts (a shower)] */
    public const KINDS = [
        'wedding_anniversary'  => ['Wedding anniversary', 'Anniversary Shower', true],
        'business_anniversary' => ['Business anniversary', 'Business Shower', true],
        'graduation'           => ['Graduation', 'Achievement Celebration', true],
        'certification'        => ['Professional certification', 'Professional Recognition', false],
        'business_launch'      => ['Business launch', 'Community Patronage', false],
        'book_launch'          => ['Book or product launch', 'Community Promotion', false],
        'milestone'            => ['Personal milestone', 'Achievement Spotlight', false],
    ];
    public const MAX = 10;
    public const TITLE_MAX = 80;
    public const KEY_PREFIX = 'occ:';

    private static bool $ready = false;

    public static function ensure(): void
    {
        if (self::$ready) return; self::$ready = true;
        $db = Database::pdo();
        Database::execSchema($db, "CREATE TABLE IF NOT EXISTS member_occasions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL DEFAULT 0,
            kind VARCHAR(24) NOT NULL DEFAULT '',
            title VARCHAR(80) NOT NULL DEFAULT '',
            month INTEGER NOT NULL DEFAULT 0,
            day INTEGER NOT NULL DEFAULT 0,
            year INTEGER NOT NULL DEFAULT 0,
            shared INTEGER NOT NULL DEFAULT 0,
            created_at VARCHAR(32) NOT NULL DEFAULT '',
            updated_at VARCHAR(32) NOT NULL DEFAULT ''
        )");
        Database::ensureIndex($db, 'ix_member_occasions_user', 'member_occasions', 'user_id');
        Database::ensureIndex($db, 'ix_member_occasions_md', 'member_occasions', 'month, day');
    }

    public static function key(int $id): string { return self::KEY_PREFIX . $id; }

    /** The occasion id in a celebration key ('occ:12' → 12), 0 for the birthday or anything else. */
    public static function idOf(string $key): int
    {
        return str_starts_with($key, self::KEY_PREFIX) && ctype_digit(substr($key, strlen(self::KEY_PREFIX))) ? (int) substr($key, strlen(self::KEY_PREFIX)) : 0;
    }

    /** The member's own occasions, in calendar order. */
    public static function forMember(int $uid): array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT * FROM member_occasions WHERE user_id = ? ORDER BY month, day, id');
        $st->execute([$uid]);
        return array_map([self::class, 'shape'], $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    public static function get(int $id): ?array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT * FROM member_occasions WHERE id = ?');
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ? self::shape($r) : null;
    }

    public static function sharedCount(int $uid): int
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT COUNT(*) FROM member_occasions WHERE user_id = ? AND shared = 1');
        $st->execute([$uid]);
        return (int) $st->fetchColumn();
    }

    /** Add one, or change one of the member's own (in['id']). */
    public static function save(int $uid, array $in): array
    {
        self::ensure();
        if ($uid <= 0) return self::no('Please sign in.');
        $id = (int) ($in['id'] ?? 0);
        $kind = (string) ($in['kind'] ?? '');
        if (!isset(self::KINDS[$kind])) return self::no('Choose what the occasion is.');
        $m = (int) ($in['month'] ?? 0); $d = (int) ($in['day'] ?? 0); $y = (int) ($in['year'] ?? 0);
        if ($m < 1 || $m > 12 || $d < 1 || !checkdate($m, $d, 2024)) return self::no('Choose a real day and month.');
        $thisYear = (int) gmdate('Y');
        if ($y !== 0 && ($y < 1900 || $y > $thisYear + 1)) return self::no('Give a year from 1900, or leave it out.');
        if ($y !== 0 && !checkdate($m, $d, $y)) return self::no('That day is not in that year.');
        $title = trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) ($in['title'] ?? ''))));
        if (mb_strlen($title) > self::TITLE_MAX) return self::no('Keep the name to ' . self::TITLE_MAX . ' characters.');
        if (preg_match('~https?://|www\.|@~i', $title)) return self::no('Leave links and emails out of the name.');
        $shared = !empty($in['shared']) ? 1 : 0;
        $now = gmdate('Y-m-d H:i:s');
        $pdo = Database::pdo();
        if ($id > 0) {
            $cur = self::get($id);
            if (!$cur || $cur['user_id'] !== $uid) return self::no('No such occasion.', 'not_found');
            $pdo->prepare('UPDATE member_occasions SET kind = ?, title = ?, month = ?, day = ?, year = ?, shared = ?, updated_at = ? WHERE id = ? AND user_id = ?')
                ->execute([$kind, $title, $m, $d, $y, $shared, $now, $id, $uid]);
        } else {
            if (count(self::forMember($uid)) >= self::MAX) return self::no('You can keep up to ' . self::MAX . ' occasions. Remove one first.', 'limit');
            $pdo->prepare('INSERT INTO member_occasions (user_id, kind, title, month, day, year, shared, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?)')
                ->execute([$uid, $kind, $title, $m, $d, $y, $shared, $now, $now]);
            $id = (int) $pdo->lastInsertId();
        }
        return ['ok' => true, 'occasion' => self::get($id)];
    }

    public static function remove(int $uid, int $id): array
    {
        self::ensure();
        $st = Database::pdo()->prepare('DELETE FROM member_occasions WHERE id = ? AND user_id = ?');
        $st->execute([$id, $uid]);
        return $st->rowCount() === 1 ? ['ok' => true] : self::no('No such occasion.', 'not_found');
    }

    /** Shared occasions on a Lagos day (Y-m-d). 29 February is kept on 28 February in other years, like birthdays. */
    public static function on(string $day): array
    {
        self::ensure();
        $m = (int) substr($day, 5, 2); $d = (int) substr($day, 8, 2);
        $leap = checkdate(2, 29, (int) substr($day, 0, 4));
        $sql = 'SELECT o.*, u.name FROM member_occasions o JOIN lms_users u ON u.id = o.user_id WHERE o.shared = 1 AND ((o.month = ? AND o.day = ?)'
             . (!$leap && $m === 2 && $d === 28 ? ' OR (o.month = 2 AND o.day = 29)' : '') . ") AND u.status = 'active' ORDER BY o.id";
        $st = Database::pdo()->prepare($sql);
        $st->execute([$m, $d]);
        return array_map(static fn($r) => self::shape($r) + ['name' => (string) $r['name']], $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /** Is occasion $id $uid's, shared, and today? The one check every wish or gift for it makes. */
    public static function isOn(int $id, int $uid, string $day): bool
    {
        foreach (self::on($day) as $o) if ($o['id'] === $id && $o['user_id'] === $uid) return true;
        return false;
    }

    /** The member's own occasions today (shared or not), for their Today. */
    public static function mineToday(int $uid, string $day): array
    {
        $m = (int) substr($day, 5, 2); $d = (int) substr($day, 8, 2);
        return array_values(array_filter(self::forMember($uid), static fn($o) => $o['month'] === $m && $o['day'] === $d));
    }

    /** What to call it in a sentence: "business anniversary (Ada Foods)", the member's own name after the kind. */
    public static function what(array $o): string
    {
        $label = self::KINDS[$o['kind']][0] ?? 'Special day';
        $label = strtolower($label[0]) . substr($label, 1);
        return $o['title'] !== '' ? $label . ' (' . $o['title'] . ')' : $label;
    }

    /** A few ready wishes for someone near, in plain words (no religious wording, like every wish). */
    public static function suggestions(string $first, string $kind, string $what): array
    {
        $n = $first !== '' ? $first : 'friend';
        $by = [
            'wedding_anniversary'  => ["Happy anniversary, $n! Wishing you both many more years of love and laughter.", "Congratulations on another year together, $n. Proud to celebrate with you."],
            'business_anniversary' => ["Happy business anniversary, $n! Another year of building something real. Keep going.", "Congratulations, $n. Here is to many more years of growth for the business."],
            'graduation'           => ["Congratulations on your graduation, $n! The work paid off.", "Well done, $n. This is only the beginning."],
            'certification'        => ["Congratulations on your certification, $n! Well earned.", "Proud of you, $n. On to the next one."],
            'business_launch'      => ["Congratulations on the launch, $n! I am rooting for you.", "Happy launch anniversary, $n. Keep building."],
            'book_launch'          => ["Congratulations on the launch, $n! Telling everyone about it.", "Well done, $n. Proud to know you."],
        ];
        return $by[$kind] ?? ["Congratulations on your $what, $n!", "Celebrating with you today, $n. Well done."];
    }

    private static function shape(array $r): array
    {
        $k = (string) $r['kind'];
        return ['id' => (int) $r['id'], 'user_id' => (int) $r['user_id'], 'kind' => $k, 'label' => self::KINDS[$k][0] ?? $k,
                'benefit' => self::KINDS[$k][1] ?? '', 'shower' => (bool) (self::KINDS[$k][2] ?? false), 'title' => (string) $r['title'],
                'month' => (int) $r['month'], 'day' => (int) $r['day'], 'year' => (int) $r['year'], 'shared' => (bool) $r['shared']];
    }

    private static function no(string $error, string $code = 'invalid'): array { return ['ok' => false, 'code' => $code, 'error' => $error]; }
}
