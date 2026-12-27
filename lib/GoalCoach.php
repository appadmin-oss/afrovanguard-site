<?php
/**
 * lib/GoalCoach.php — helps a member reach their own goal (lib/Aspirations.php, ADR 0086).
 *
 * When a member writes a goal (at joining, or later under My growth), the coach turns it
 * into four to six dated steps, each with a line saying when it is done and, where one
 * fits, a free resource to use. Then it keeps them going: a bell on the day a step is due,
 * and one more if it slips by three days. Nothing else is sent.
 *
 *   RESOURCES  only from FREE, a short list of free, well-known courses and services, plus
 *              Afrovanguard's own (the Academy, mentors, the Career Hub). The AI may only
 *              point at an entry in that list, never a link it made up.
 *   AI         when it is switched on (Collab::aiAvailable), it writes the steps for this
 *              goal; its answer is checked and anything off the list is dropped. Without
 *              it, or when its answer does not pass, a plan by the goal's kind is used.
 *   DATES      a step falls on a day the member said they can give time (MemberDetails
 *              days), never on a Sunday when they gave no days, and inside the year.
 *   PRIVATE    steps are the member's own, like the goal. Only they tick or re-plan them.
 */
declare(strict_types=1);

final class GoalCoach
{
    public const STEPS = [3, 6];
    /** Days between re-plans of the same goal. */
    public const REPLAN_DAYS = 7;
    /** A step this many days overdue gets one more bell. */
    public const SLIP_DAYS = 3;
    /** Most steps one goal holds, the member's own included (ADR 0133). */
    public const MAX_STEPS = 12;
    /** A goal with nothing ticked, checked in or changed for this long gets one "how is it going?" (ADR 0133). */
    public const QUIET_DAYS = 14;

    /** key => [label, url, the kinds of goal it serves]. Free to use; check yearly. */
    public const FREE = [
        'academy'    => ['Afrovanguard Academy', '/academy/', ['education', 'technology', 'leadership', 'career', 'creativity', 'community', 'enterprise', 'personal']],
        'mentor'     => ['An Afrovanguard mentor', '/portal/#mentorship', ['education', 'career', 'enterprise', 'technology', 'leadership', 'creativity', 'community', 'personal']],
        'careerhub'  => ['Afrovanguard Career Hub', '/projects/career-hub/', ['career', 'education']],
        'khan'       => ['Khan Academy', 'https://www.khanacademy.org/', ['education', 'technology']],
        'openstax'   => ['OpenStax free textbooks', 'https://openstax.org/', ['education']],
        'edx'        => ['edX (audit for free)', 'https://www.edx.org/', ['education', 'technology', 'leadership', 'career']],
        'coursera'   => ['Coursera (audit for free)', 'https://www.coursera.org/', ['education', 'career', 'technology', 'enterprise', 'leadership']],
        'alison'     => ['Alison free courses', 'https://alison.com/', ['career', 'education', 'enterprise', 'personal']],
        'googleafr'  => ['Google Digital Skills for Africa', 'https://learndigital.withgoogle.com/digitalskills', ['technology', 'career', 'enterprise']],
        'fcc'        => ['freeCodeCamp', 'https://www.freecodecamp.org/', ['technology']],
        'cs50'       => ['Harvard CS50 (free)', 'https://cs50.harvard.edu/x/', ['technology']],
        'mslearn'    => ['Microsoft Learn', 'https://learn.microsoft.com/training/', ['technology', 'career']],
        'tef'        => ['Tony Elumelu Foundation Entrepreneurship Programme', 'https://www.tefconnect.com/', ['enterprise']],
        'smedan'     => ['SMEDAN business support', 'https://smedan.gov.ng/', ['enterprise']],
        'yali'       => ['YALI Network online courses', 'https://yali.state.gov/courses/', ['leadership', 'community', 'enterprise']],
        'sdg'        => ['SDG Academy', 'https://sdgacademy.org/', ['community', 'leadership']],
        'canva'      => ['Canva Design School', 'https://www.canva.com/designschool/', ['creativity', 'enterprise']],
        'wellbeing'  => ['The Science of Well-Being (Coursera, free to audit)', 'https://www.coursera.org/learn/the-science-of-well-being', ['personal']],
    ];

    /** The plan used without AI: [title, done when, resource key, days from today]. */
    private const PLAN = [
        ['Write what reaching this goal looks like, and by when', 'You have one sentence with a date in it', '', 3],
        ['Start the first lesson or step on {res}', 'You finished one lesson or one first task', '{res}', 10],
        ['Talk to a mentor about your plan', 'You had one conversation and noted one tip', 'mentor', 21],
        ['Finish one small piece of work towards it', 'You can show something you made, learnt or sent', '{res}', 42],
        ['Look back: what moved, what is next', 'You updated your goal with what changed', '', 84],
    ];

    private static bool $ready = false;

    public static function ensure(): void
    {
        if (self::$ready) return;
        self::$ready = true;
        Aspirations::ensure();
        require_once AV_ROOT . '/lib/Migrations.php';
        Migrations::runSql(Database::pdo(), AV_ROOT . '/db/migrations/0048_goal_steps.main.sql');
    }

    /** The free resources that suit a kind of goal: outside ones first, the most specific first. */
    public static function resourcesFor(string $category): array
    {
        $out = [];
        foreach (self::FREE as $k => [$label, $url, $cats]) if (in_array($category, $cats, true)) $out[$k] = ['key' => $k, 'label' => $label, 'url' => $url, 'n' => count($cats)];
        uasort($out, static fn($a, $b) => [(int) str_starts_with($a['url'], '/'), $a['n']] <=> [(int) str_starts_with($b['url'], '/'), $b['n']]);
        return array_map(static fn($r) => array_diff_key($r, ['n' => 1]), $out);
    }

    /** A member's steps for one goal, in order. */
    public static function steps(int $uid, int $aspirationId): array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT * FROM aspiration_steps WHERE user_id = ? AND aspiration_id = ? ORDER BY seq, id');
        $st->execute([$uid, $aspirationId]);
        return array_map([self::class, 'shape'], $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /**
     * Draw the steps for a goal. Their own goal only; re-planning replaces the steps not
     * yet done, at most once every REPLAN_DAYS.
     */
    public static function plan(int $uid, int $aspirationId, ?string $today = null, bool $useAi = true): array
    {
        self::ensure();
        $today ??= self::today();
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT * FROM aspirations WHERE id = ? AND user_id = ? AND status = 'open'");
        $st->execute([$aspirationId, $uid]);
        $goal = $st->fetch(PDO::FETCH_ASSOC);
        if (!$goal) return ['ok' => false, 'code' => 'not_found', 'error' => 'That goal is not yours or is closed.'];
        $last = $pdo->prepare("SELECT MAX(created_at) FROM aspiration_steps WHERE aspiration_id = ? AND done_at = ''");
        $last->execute([$aspirationId]);
        $at = (string) $last->fetchColumn();
        if ($at !== '' && substr($at, 0, 10) > (new DateTimeImmutable($today))->modify('-' . self::REPLAN_DAYS . ' days')->format('Y-m-d')) {
            return ['ok' => false, 'code' => 'too_soon', 'error' => 'You planned this goal in the last week. Work the steps you have first.'];
        }
        $days = class_exists('MemberDetails') ? (MemberDetails::of($uid)['days'] ?? []) : [];
        $res = self::resourcesFor((string) $goal['category']);
        $steps = $useAi ? self::fromAi($goal, $res, $today) : null;
        $source = $steps ? 'ai' : 'plan';
        $steps ??= self::fromPlan($res);
        /* A goal with a deadline (ADR 0133): the steps fit before it, in the same order. */
        $target = (string) ($goal['target_on'] ?? '');
        if ($target !== '' && $steps) {
            $span = (int) (new DateTimeImmutable($today))->diff(new DateTimeImmutable($target))->format('%r%a');
            $far = max(array_map(static fn($x) => (int) $x['days'], $steps));
            if ($span > 0 && $far > $span) foreach ($steps as $k => $x) $steps[$k]['days'] = max(1, (int) floor((int) $x['days'] * $span / $far));
        }
        $pdo->prepare("DELETE FROM aspiration_steps WHERE aspiration_id = ? AND user_id = ? AND done_at = ''")->execute([$aspirationId, $uid]);
        $seq = (int) $pdo->query('SELECT COALESCE(MAX(seq),0) FROM aspiration_steps WHERE aspiration_id = ' . (int) $aspirationId)->fetchColumn();
        $ins = $pdo->prepare('INSERT INTO aspiration_steps (aspiration_id, user_id, seq, title, done_when, resource_label, resource_url, due_on, source, created_at) VALUES (?,?,?,?,?,?,?,?,?,?)');
        $now = gmdate('Y-m-d H:i:s');
        foreach ($steps as $s) {
            $r = $s['res'] !== '' ? (self::FREE[$s['res']] ?? null) : null;
            $ins->execute([$aspirationId, $uid, ++$seq, mb_substr($s['title'], 0, 200), mb_substr($s['done_when'], 0, 300),
                $r[0] ?? '', $r[1] ?? '', self::dueOn($today, (int) $s['days'], $days), $source, $now]);
        }
        return ['ok' => true, 'source' => $source, 'steps' => self::steps($uid, $aspirationId)];
    }

    /** Tick a step done, or undo it. Their own step only. */
    public static function tick(int $uid, int $stepId, bool $done = true): array
    {
        self::ensure();
        $st = Database::pdo()->prepare('UPDATE aspiration_steps SET done_at = ? WHERE id = ? AND user_id = ?');
        $st->execute([$done ? gmdate('Y-m-d H:i:s') : '', $stepId, $uid]);
        if ($st->rowCount() !== 1) return ['ok' => false, 'code' => 'not_found', 'error' => 'That step is not yours.'];
        return ['ok' => true];
    }

    /**
     * Bells for steps due today, and once more for a step SLIP_DAYS late. Each key is sent
     * once (Notifications::push refuses a key it has seen). Run daily from Engage's tick.
     */
    public static function nudge(?string $today = null): int
    {
        self::ensure();
        $today ??= self::today();
        $slip = (new DateTimeImmutable($today))->modify('-' . self::SLIP_DAYS . ' days')->format('Y-m-d');
        $st = Database::pdo()->prepare("SELECT s.* FROM aspiration_steps s JOIN aspirations a ON a.id = s.aspiration_id
            WHERE s.done_at = '' AND a.status = 'open' AND (s.due_on = ? OR s.due_on = ?) ORDER BY s.user_id, s.seq");
        $st->execute([$today, $slip]);
        $n = 0;
        $seen = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $uid = (int) $r['user_id'];
            if (isset($seen[$uid])) continue; // one bell a day per member
            $late = $r['due_on'] !== $today;
            $title = $late ? 'Still on your list: ' . $r['title'] : 'Today, one step on your goal';
            $body = $late ? 'Tick it if it is done, or move the date under My growth. Small steps count.' : $r['title'] . ($r['done_when'] !== '' ? '. Done when: ' . $r['done_when'] . '.' : '.');
            if (class_exists('Notifications') && Notifications::push($uid, 'aspirations', $title, $body, '/portal/#growth', 'goalstep:' . ($late ? 'late:' : 'due:') . (int) $r['id'])) $n++;
            $seen[$uid] = true;
        }
        return $n;
    }

    /** A step of the member's own on their own open goal (ADR 0133): a title, and a date from today to a year ahead. */
    public static function addStep(int $uid, int $aspirationId, string $title, string $date, ?string $today = null): array
    {
        self::ensure();
        $today ??= self::today();
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT id FROM aspirations WHERE id = ? AND user_id = ? AND status = 'open'");
        $st->execute([$aspirationId, $uid]);
        if (!$st->fetchColumn()) return ['ok' => false, 'code' => 'not_found', 'error' => 'That goal is not yours or is closed.'];
        $title = trim((string) preg_replace('/\s+/u', ' ', strip_tags($title)));
        if (mb_strlen($title) < 3 || mb_strlen($title) > 200) return ['ok' => false, 'code' => 'invalid', 'error' => 'Write the step in a few words (up to 200 characters).'];
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $date < $today || $date > (new DateTimeImmutable($today))->modify('+1 year')->format('Y-m-d')) {
            return ['ok' => false, 'code' => 'invalid', 'error' => 'Choose a date from today to a year ahead.'];
        }
        $n = $pdo->prepare('SELECT COUNT(*), COALESCE(MAX(seq), 0) FROM aspiration_steps WHERE aspiration_id = ?');
        $n->execute([$aspirationId]);
        [$count, $seq] = array_map('intval', $n->fetch(PDO::FETCH_NUM) ?: [0, 0]);
        if ($count >= self::MAX_STEPS) return ['ok' => false, 'code' => 'limit', 'error' => 'A goal holds up to ' . self::MAX_STEPS . ' steps. Remove one first.'];
        $pdo->prepare('INSERT INTO aspiration_steps (aspiration_id, user_id, seq, title, done_when, resource_label, resource_url, due_on, source, created_at) VALUES (?,?,?,?,?,?,?,?,?,?)')
            ->execute([$aspirationId, $uid, $seq + 1, $title, '', '', '', $date, 'own', gmdate('Y-m-d H:i:s')]);
        return ['ok' => true, 'id' => (int) $pdo->lastInsertId()];
    }

    /** Remove a step not yet done. Their own step only. */
    public static function removeStep(int $uid, int $stepId): array
    {
        self::ensure();
        $st = Database::pdo()->prepare("DELETE FROM aspiration_steps WHERE id = ? AND user_id = ? AND done_at = ''");
        $st->execute([$stepId, $uid]);
        if ($st->rowCount() !== 1) return ['ok' => false, 'code' => 'not_found', 'error' => 'That step is not yours, or it is done.'];
        return ['ok' => true];
    }

    /**
     * One bell for a goal gone quiet (ADR 0133): open, and nothing ticked, checked in or
     * changed in QUIET_DAYS (a goal set this fortnight was changed when it was set).
     * At most one bell per member per QUIET_DAYS.
     */
    public static function nudgeQuiet(?string $today = null): int
    {
        self::ensure();
        $today ??= self::today();
        $cut = (new DateTimeImmutable($today))->modify('-' . self::QUIET_DAYS . ' days')->format('Y-m-d');
        $pdo = Database::pdo();
        $rows = $pdo->prepare("SELECT a.id, a.user_id, a.text, a.updated_at, a.checkin_at,
                (SELECT MAX(s.done_at) FROM aspiration_steps s WHERE s.aspiration_id = a.id) AS ticked
            FROM aspirations a WHERE a.status = 'open' ORDER BY a.user_id, a.id");
        $rows->execute();
        $window = intdiv((int) ((new DateTimeImmutable($today))->getTimestamp() / 86400), self::QUIET_DAYS);
        $seen = []; $n = 0;
        foreach ($rows->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $uid = (int) $r['user_id'];
            if (isset($seen[$uid])) continue;
            $last = max(substr((string) $r['updated_at'], 0, 10), substr((string) $r['checkin_at'], 0, 10), substr((string) ($r['ticked'] ?? ''), 0, 10));
            if ($last >= $cut) continue;
            $seen[$uid] = true;
            $goal = mb_strimwidth((string) $r['text'], 0, 80, '…');
            if (class_exists('Notifications') && Notifications::push($uid, 'aspirations', 'How is your goal going?',
                '“' . $goal . '”: one tap to say on track, stuck or that you need help. Small steps count.', '/portal/#growth', 'goalquiet:' . $uid . ':' . $window)) $n++;
        }
        return $n;
    }

    /** Move a step's date. Their own step; a date from today to a year ahead. */
    public static function move(int $uid, int $stepId, string $date, ?string $today = null): array
    {
        self::ensure();
        $today ??= self::today();
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $date < $today || $date > (new DateTimeImmutable($today))->modify('+1 year')->format('Y-m-d')) {
            return ['ok' => false, 'code' => 'invalid', 'error' => 'Choose a date from today to a year ahead.'];
        }
        $st = Database::pdo()->prepare("UPDATE aspiration_steps SET due_on = ? WHERE id = ? AND user_id = ? AND done_at = ''");
        $st->execute([$date, $stepId, $uid]);
        if ($st->rowCount() !== 1) return ['ok' => false, 'code' => 'not_found', 'error' => 'That step is not yours, or it is done.'];
        return ['ok' => true];
    }

    /* ══ How steps are drawn ═══════════════════════════════════════════════ */

    private static function fromPlan(array $res): array
    {
        $first = array_key_first(array_filter($res, static fn($r) => !in_array($r['key'], ['mentor'], true))) ?? 'academy';
        $out = [];
        foreach (self::PLAN as [$t, $w, $r, $d]) {
            $key = $r === '{res}' ? $first : $r;
            $out[] = ['title' => str_replace('{res}', self::FREE[$first][0], $t), 'done_when' => $w, 'res' => $key, 'days' => $d];
        }
        return $out;
    }

    /** The AI's steps, checked; null when AI is off or its answer does not pass. */
    private static function fromAi(array $goal, array $res, string $today): ?array
    {
        if (!class_exists('Collab') || !Collab::aiAvailable() || !class_exists('AvAgent')) return null;
        $list = implode("\n", array_map(static fn($r) => '- ' . $r['key'] . ': ' . $r['label'], $res));
        $system = 'You are a kind, practical coach for members of Afrovanguard, a Nigerian nonprofit. Turn the member\'s goal into '
            . self::STEPS[0] . ' to ' . self::STEPS[1] . ' small steps they can really do with little money. Each step starts with a verb, '
            . 'says in "done_when" how they will know it is done, and gives "days" from today (' . $today . ', 1 to 180). '
            . 'For "res" use only a key from the list, or "" when none fits. Never invent links. '
            . 'Reply with ONLY a JSON array: [{"title":"...","done_when":"...","res":"key or empty","days":7}]';
        $prompt = 'GOAL (' . (Aspirations::CATEGORIES[$goal['category']] ?? $goal['category']) . '): ' . $goal['text'] . "\n\nFREE RESOURCES:\n" . $list;
        try { $r = AvAgent::complete($system, $prompt, ['max_tokens' => 700, 'temperature' => 0.3, 'actor' => 'goal.coach']); } catch (Throwable $e) { return null; }
        if (empty($r['ok'])) return null;
        return self::checkAi((string) ($r['text'] ?? ''), $res);
    }

    /** Keep only well-formed steps that point at the list. Public for the tests. */
    public static function checkAi(string $text, array $res): ?array
    {
        if (!preg_match('/\[.*\]/s', $text, $m)) return null;
        $rows = json_decode($m[0], true);
        if (!is_array($rows)) return null;
        $out = [];
        foreach ($rows as $r) {
            if (!is_array($r)) continue;
            $t = trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) ($r['title'] ?? ''))));
            if (mb_strlen($t) < 8 || preg_match('~https?://|www\.~i', $t)) continue;
            $key = (string) ($r['res'] ?? '');
            $out[] = ['title' => $t, 'done_when' => trim(strip_tags((string) ($r['done_when'] ?? ''))),
                      'res' => isset($res[$key]) ? $key : '', 'days' => max(1, min(180, (int) ($r['days'] ?? 7)))];
            if (count($out) >= self::STEPS[1]) break;
        }
        if (count($out) < self::STEPS[0]) return null;
        usort($out, static fn($a, $b) => $a['days'] <=> $b['days']);
        return $out;
    }

    /** $plus days from today, moved forward to a day they can give time (or off a Sunday). */
    public static function dueOn(string $today, int $plus, array $days): string
    {
        $d = (new DateTimeImmutable($today))->modify('+' . max(0, $plus) . ' days');
        $ok = $days !== [] ? $days : ['mon', 'tue', 'wed', 'thu', 'fri', 'sat'];
        for ($i = 0; $i < 7 && !in_array(strtolower($d->format('D')), $ok, true); $i++) $d = $d->modify('+1 day');
        return $d->format('Y-m-d');
    }

    private static function today(): string { return class_exists('Engage') ? Engage::hqToday() : gmdate('Y-m-d'); }

    private static function shape(array $r): array
    {
        return ['id' => (int) $r['id'], 'title' => (string) $r['title'], 'done_when' => (string) $r['done_when'],
                'resource_label' => (string) $r['resource_label'], 'resource_url' => (string) $r['resource_url'],
                'due_on' => (string) $r['due_on'], 'done' => (string) $r['done_at'] !== '', 'source' => (string) $r['source']];
    }
}
