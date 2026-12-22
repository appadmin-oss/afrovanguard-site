<?php
/**
 * lib/CoiCharter.php — why the Circle of Influence exists, and the principle a
 * member commits to on joining (owner, 2026-12-22: "ensure this is highlighted
 * to all members just joining the COI"; ADR 0098).
 *
 * The owner's "10 Compelling Reasons" text, restructured to be read in a few
 * minutes:
 *   1. why     the ten reasons in three themes: Grow, Belong, Multiply
 *   2. compare alone, and within a functional circle
 *   3. principle  what a circle is not, what the benefits are earned through,
 *              what to come with, and the commitment itself
 *
 * One source for every place it is shown: the welcome in the portal
 * (portal/_coi-welcome.php, which opens by itself for a member who has joined
 * or asked to join a circle and has not committed yet), the public Getting
 * started page (/coi/start/) and the step in CoiOnboarding.
 *
 * A member's commitment is their own act, recorded once (accept()); the Lead
 * sees it as one of the first steps. VERSION is raised only if the principle
 * itself changes, which asks everyone to commit again.
 */
declare(strict_types=1);

final class CoiCharter
{
    public const VERSION = 1;

    public const OPENING = 'Your vision may be personal, but its actualisation does not have to be solitary.';

    /** The ten reasons, in three themes. Each: title, the line to remember, what it means, how the circle makes it real, and where (a portal anchor or a page; tests/coicharter.test.php checks every one exists). */
    public const THEMES = [
        'grow' => ['Grow', 'Become more than you would alone', [
            ['Radical accountability', 'Never allow your excuses to become your reality.',
             'People who challenge your complacency, follow your commitments and push you to deliver on your promises.',
             'One commitment between sessions, and your COI partner checks in on it.', '#my-circle'],
            ['Vision acceleration', 'What could take you years alone may take far less time with the right people.',
             'The intelligence, experience, relationships and resources of the circle, put to work on your personal vision.',
             'Your goals, and an accountability report to the circle every session.', '#growth'],
            ['Character refinement', 'A circle that only validates you may eventually destroy you.',
             'People courageous enough to challenge your assumptions, confront your inconsistencies and hold you to a higher standard.',
             'An ethical dilemma every session, and honest feedback you give your Lead.', '#lead-feedback'],
        ]],
        'belong' => ['Belong', 'You do not have to carry it alone', [
            ['Trusted relationships', 'The greatest wealth is not always what you possess, but whom you can depend on.',
             'Relationships whose integrity and reliability are proven week after week, not assumed.',
             'A COI partner who checks in on you every week.', '#my-circle'],
            ['Collective intelligence', 'Your ignorance costs less when you learn from the experience of others.',
             'Diverse perspectives, honest criticism, practical knowledge, and lessons from other people\'s successes and failures.',
             'Share a lesson on your circle’s board; a subject of Afrovanguardism every session.', '#circle-board'],
            ['Communal resilience', 'You should not have to fight every battle alone.',
             'A circle that sees your struggles, celebrates your victories and rallies support in hard seasons.',
             'Ask for support on your circle’s board; every session opens with wellbeing and victories.', '#circle-board'],
        ]],
        'multiply' => ['Multiply', 'Let your influence outlive you', [
            ['Opportunity multiplication', 'Many opportunities are never advertised; they travel through relationships.',
             'Connections, referrals, career openings, collaborations and partnerships.',
             'Share an opportunity on your circle’s board; an opportunity exchange every session.', '#circle-board'],
            ['Generational mentorship', 'Never outgrow the need to be taught, or underestimate your duty to teach.',
             'Leaders above you to learn from, and the growing ability to mentor and raise leaders yourself.',
             'Mentors to learn from, and the path to lead a circle of your own.', '#journey'],
            ['Compounded influence', 'Your influence alone is limited; together it multiplies across generations.',
             'Impact beyond your own abilities, through a growing network of intentional, value-driven leaders.',
             'Your circle is part of a Cycle of Influence and the COI Network.', '#cycles'],
            ['Transgenerational legacy', 'Success is what you achieve. Legacy is what continues because you lived.',
             'A part in raising one million incorruptible African leaders by 2040.',
             'Every session held and commitment kept counts towards Africa 2040.', '/coi/network/#impact'],
        ]],
    ];

    /** Alone, and within a functional circle. */
    public const COMPARE = [
        ['Personal discipline', 'Collective accountability'],
        ['Individual intelligence', 'Collective intelligence'],
        ['Limited connections', 'Expanded networks'],
        ['Isolated struggles', 'Communal resilience'],
        ['Personal ambition', 'Shared opportunities'],
        ['Individual success', 'Generational significance'],
        ['Personal influence', 'Multiplied influence'],
    ];

    public const NOT_THIS = 'A circle is not another WhatsApp group, social gathering, religious fellowship or networking club where people exchange pleasantries without producing results.';
    public const IS_THIS = 'It is a deliberate commitment to mutual actualisation.';

    /** None of the benefits comes with membership; each is earned. What each one means in a circle. */
    public const EARNED_BY = [
        ['Integrity', 'Tell the truth about yourself and your progress.'],
        ['Reciprocity', 'Give as much as you receive: check in on your partner every week.'],
        ['Confidentiality', 'What is shared in the circle stays in the circle.'],
        ['Consistent participation', 'Come to every weekly session, on time.'],
        ['Measurable commitments', 'Set one commitment between sessions, and report on it honestly.'],
    ];

    public const COME_WITH = [
        'Come with a vision.',
        'Come willing to grow.',
        'Come with something to contribute.',
        'Come prepared to become the answer to someone else\'s prayers.',
    ];

    public const MOTTO = 'Six lives. Shared strength. Generational influence.';
    public const CREED = 'Your growth is our concern. Our growth is your responsibility.';
    public const SIGN = 'Afrovanguard — The Force for Good.';

    private static bool $ready = false;

    public static function ensure(): void
    {
        if (self::$ready) return; self::$ready = true;
        $db = Database::pdo();
        Database::execSchema($db, "CREATE TABLE IF NOT EXISTS coi_charter_accepts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            version INTEGER NOT NULL DEFAULT 1,
            circle_id INTEGER NOT NULL DEFAULT 0,
            accepted_at VARCHAR(32) NOT NULL DEFAULT ''
        )");
        try { Database::execSchema($db, 'CREATE UNIQUE INDEX IF NOT EXISTS ux_coi_charter_user ON coi_charter_accepts(user_id)'); } catch (Throwable $e) {}
    }

    /** How many people a circle holds: its Lead and the members (Circles::size()). */
    public static function lives(): int { return Circles::size() + 1; }

    /** When the member committed to the current principle, or null. */
    public static function acceptedAt(int $uid): ?string
    {
        if ($uid <= 0) return null;
        self::ensure();
        $st = Database::pdo()->prepare('SELECT accepted_at FROM coi_charter_accepts WHERE user_id = ? AND version >= ?');
        $st->execute([$uid, self::VERSION]);
        $at = $st->fetchColumn();
        return $at === false ? null : (string) $at;
    }

    /** In a circle, or asked to join one, and not yet committed: the welcome opens by itself. */
    public static function needsWelcome(int $uid): bool
    {
        if ($uid <= 0 || self::acceptedAt($uid) !== null) return false;
        $place = Circles::placeOf($uid);
        return $place !== null && in_array($place['status'], ['active', 'pending'], true);
    }

    /**
     * The member commits to the principle: their own act, on their own record only. Saying it again changes nothing.
     * @return array{ok:bool, error:string, accepted_at:string}
     */
    public static function accept(int $uid): array
    {
        if ($uid <= 0) return ['ok' => false, 'error' => 'Please sign in.', 'accepted_at' => ''];
        $st = Database::pdo()->prepare("SELECT 1 FROM lms_users WHERE id = ? AND status = 'active'");
        $st->execute([$uid]);
        if (!$st->fetchColumn()) return ['ok' => false, 'error' => 'Only an active member can commit to a circle.', 'accepted_at' => ''];
        $had = self::acceptedAt($uid);
        if ($had !== null) return ['ok' => true, 'error' => '', 'accepted_at' => $had];
        $place = Circles::placeOf($uid);
        $at = gmdate('Y-m-d H:i:s');
        $db = Database::pdo();
        $db->prepare('DELETE FROM coi_charter_accepts WHERE user_id = ?')->execute([$uid]);   /* an older version's commitment */
        $db->prepare('INSERT INTO coi_charter_accepts (user_id, version, circle_id, accepted_at) VALUES (?,?,?,?)')
           ->execute([$uid, self::VERSION, (int) ($place['circle_id'] ?? 0), $at]);
        if (class_exists('Events')) { try { Events::emit('coi.charter_accepted', ['user_id' => $uid, 'circle_id' => (int) ($place['circle_id'] ?? 0)]); } catch (Throwable $e) {} }
        return ['ok' => true, 'error' => '', 'accepted_at' => $at];
    }

    /** One line for the acceptance email. */
    public static function emailLine(): string
    {
        return 'Before your first session, open your portal: a short welcome explains what your circle gives you and what it asks of you, and you commit to it there.';
    }
}
