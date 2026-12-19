<?php
/**
 * lib/TaskStatus.php — the framework's ten task statuses (section 9.6, ADR 0061),
 * read from where a task already is.
 *
 * Collab's tasks already record every step: given and waiting for a yes,
 * accepted, doing or blocked, finished, the giver told, thanked or sent back.
 * A second, stored status would drift from those. So the status is worked out
 * from the row, the same way everywhere, and only "under review" (the giver
 * opened it) and "cancelled" (withdrawn, done = 2) are new facts.
 *
 *   new           in the pool, nobody has it
 *   assigned      given to somebody, waiting for their yes (or a date answer)
 *   acknowledged  they said yes; not started
 *   in_progress   doing, or blocked (the block is shown with it)
 *   submitted     finished, and whoever gave it has not opened it yet
 *   under_review  whoever gave it is checking it
 *   completed     finished and thanked, or a task of one's own finished
 *   returned      sent back with what is missing; open again
 *   overdue       open, held by somebody, and past its date
 *   cancelled     withdrawn by whoever gave it, with why
 */
declare(strict_types=1);

final class TaskStatus
{
    public const LABELS = [
        'new' => 'New', 'assigned' => 'Assigned', 'acknowledged' => 'Acknowledged', 'in_progress' => 'In progress',
        'submitted' => 'Submitted', 'under_review' => 'Under review', 'completed' => 'Completed', 'returned' => 'Returned',
        'overdue' => 'Overdue', 'cancelled' => 'Cancelled',
    ];

    /** The status of a raw collab_tasks row on $today (Y-m-d, Lagos). */
    public static function of(array $r, string $today): string
    {
        $done = (int) ($r['done'] ?? 0);
        if ($done === Collab::CANCELLED) return 'cancelled';
        $owner = (int) ($r['assignee_id'] ?? 0);
        $given = $owner > 0 && Collab::giverOf($r) !== $owner;
        $review = (string) ($r['review_state'] ?? '');
        if ($done === 1) {
            if (!$given) return 'completed';
            return match ($review) { 'reviewing' => 'under_review', 'thanked' => 'completed', default => 'submitted' };
        }
        if ($owner === 0) return 'new';
        $due = (string) ($r['due'] ?? '');
        if ($due !== '' && $due < $today) return 'overdue';
        if (in_array((string) ($r['accept_state'] ?? ''), Collab::WAITING, true)) return 'assigned';
        if ($review === 'sent_back') return 'returned';
        if (in_array((string) ($r['state'] ?? ''), ['doing', 'blocked'], true)) return 'in_progress';
        return 'acknowledged';
    }
}
