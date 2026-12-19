<?php
/**
 * lib/TaskQuality.php — is a drafted task one a person can act on? (ADR 0087)
 *
 * The planner's output is checked here before it becomes anybody's work. A
 * task passes when:
 *
 *   · its title starts with a verb that names an action ("Draft", "Call",
 *     "Book"), not a noun, a pronoun or an -ing word ("Planning", "Outreach")
 *   · it is specific: 12 to 200 characters, and none of the phrases that mean
 *     "somebody should think about this" (work on, look into, handle, various,
 *     etc.)
 *   · it says when it is done: a "done when" line of at least 10 characters
 *     that names something you could check
 *
 * A draft that fails is dropped, not repaired: a vague task given to a
 * volunteer is worse than no task, because it looks like work and is not.
 * The checks are rules, so they are the same whichever model answered.
 */
declare(strict_types=1);

final class TaskQuality
{
    public const TITLE = [12, 200];
    public const OUTCOME_MIN = 10;

    /** Words a title may not start with: not actions. */
    private const NOT_VERBS = ['a', 'an', 'the', 'this', 'that', 'these', 'those', 'it', 'we', 'i', 'you', 'they', 'our', 'my', 'your', 'their',
        'task', 'step', 'phase', 'goal', 'project', 'plan', 'planning', 'strategy', 'outreach', 'meeting', 'research', 'marketing',
        'some', 'various', 'all', 'more', 'other', 'general', 'misc', 'miscellaneous', 'todo', 'to', 'and', 'or', 'new', 'next', 'initial', 'final',
        'continue', 'try', 'help', 'support', 'assist', 'consider', 'think', 'explore', 'brainstorm', 'focus', 'keep', 'ensure', 'maintain'];

    /** Phrases that leave the work undefined. */
    private const VAGUE = ['work on', 'look into', 'deal with', 'handle ', 'think about', 'take care of', 'follow up on things', 'various', 'etc', 'stuff', 'things',
        'as needed', 'as necessary', 'and so on', 'tbd', 'to be decided', 'if possible', 'try to', 'some ', 'misc'];

    /** What is wrong with this draft, in plain words, or null when it is a task someone can act on. */
    public static function problem(string $title, string $outcome): ?string
    {
        $t = trim((string) preg_replace('/\s+/u', ' ', $title));
        $len = mb_strlen($t);
        if ($len < self::TITLE[0]) return 'The task is too short to act on.';
        if ($len > self::TITLE[1]) return 'The task is too long: say one thing to do.';
        $first = mb_strtolower((string) preg_replace('/[^\p{L}\'-].*$/u', '', $t));
        if ($first === '' || !preg_match('/^\p{Lu}/u', $t)) return 'Start the task with a capital and a verb.';
        if (in_array($first, self::NOT_VERBS, true)) return 'Start the task with what to do, such as Draft, Call or Book.';
        if (preg_match('/(ing|tion|sion|ment|ness|ity|ism)$/u', $first) && !in_array($first, ['bring', 'sing', 'ring', 'string', 'audition', 'position', 'commission', 'document', 'implement', 'comment', 'segment', 'ration'], true)) {
            return 'Start the task with what to do, such as Draft, Call or Book.';
        }
        $lc = ' ' . mb_strtolower($t) . ' ';
        foreach (self::VAGUE as $v) if (str_contains($lc, ' ' . $v)) return 'Say exactly what to do: "' . trim($v) . '" leaves it open.';
        $o = trim((string) preg_replace('/\s+/u', ' ', $outcome));
        if (mb_strlen($o) < self::OUTCOME_MIN) return 'Say what done looks like.';
        $olc = ' ' . mb_strtolower($o) . ' ';
        foreach (['when it is done', 'task is complete', 'task is done', 'it is finished', 'completed successfully'] as $v) {
            if (str_contains($olc, $v)) return 'Say what done looks like, in something you could check.';
        }
        return null;
    }
}
