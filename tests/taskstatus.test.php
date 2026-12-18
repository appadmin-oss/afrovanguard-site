<?php
/**
 * tests/taskstatus.test.php — the framework's ten task statuses (lib/TaskStatus.php,
 * lib/Collab.php: startReview, cancelTask, statusCounts; ADR 0061).
 *
 *   A  each of the ten statuses is read from the row, one rule everywhere
 *   B  under review: only whoever gave finished work opens it; the owner is told
 *   C  withdrawing: only the giver, only open work, only with a reason; kept, never deleted
 *   D  a withdrawn task leaves every open and finished count, and cannot be ticked
 *   E  the personal dashboard numbers
 *   F  the portal wiring
 *
 * Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$fp = Database::pdo();
Collab::myTasks(0, 1);
TaskLedger::ensure();
Notifications::ensure();
$ids = [9971, 9972, 9973];
$fp->exec('DELETE FROM collab_tasks WHERE creator_id IN (9971,9972,9973) OR assignee_id IN (9971,9972,9973)');
$fp->exec('DELETE FROM user_notifications WHERE user_id IN (9971,9972,9973)');
$fp->exec('DELETE FROM task_assign_log WHERE user_id IN (9971,9972,9973)');
$fp->exec('DELETE FROM lms_users WHERE id IN (9971,9972,9973)');
foreach ([9971 => 'Gift Giver', 9972 => 'Ola Owner', 9973 => 'Tomi Third'] as $id => $n) {
    $fp->prepare('INSERT INTO lms_users (id, name, email, password_hash, role, status) VALUES (?,?,?,?,?,?)')->execute([$id, $n, 'ts' . $id . '-' . bin2hex(random_bytes(3)) . '@example.org', 'x', 'member', 'active']);
}
$row = static function (int $id) use ($fp): array { $st = $fp->prepare('SELECT * FROM collab_tasks WHERE id = ?'); $st->execute([$id]); return $st->fetch(PDO::FETCH_ASSOC) ?: []; };
$status = static fn(int $id, int $uid = 9972) => (string) (Collab::oneTask($uid, $id)['status'] ?? '');
$day = static fn(int $off) => gmdate('Y-m-d', strtotime(TaskReport::today() . ' 12:00 UTC') + $off * 86400);
$notes = static fn(int $uid, string $like) => (int) $fp->query("SELECT COUNT(*) FROM user_notifications WHERE user_id = $uid AND title LIKE " . $fp->quote($like))->fetchColumn();

/* ── A: the ten statuses ──────────────────────────────────────────────── */
ck('A: there are exactly ten', count(TaskStatus::LABELS) === 10);
$pool = Collab::addPoolTask(9971, 'Sweep the hall ' . bin2hex(random_bytes(2)));
ck('A: in the pool, nobody has it: New', TaskStatus::of($row($pool), TaskReport::today()) === 'new');
$t = Collab::addTask(9971, 'Book the venue', 9972, $day(5), mayAllocate: true);
ck('A: given, waiting for a yes: Assigned', $status($t) === 'assigned');
Collab::acceptTask(9972, $t);
ck('A: said yes: Acknowledged', $status($t) === 'acknowledged');
Collab::setState(9972, $t, 'doing');
ck('A: doing: In progress', $status($t) === 'in_progress');
Collab::setState(9972, $t, 'blocked', 'Waiting for the deposit');
ck('A: blocked is still In progress (the block shows with it)', $status($t) === 'in_progress');
Collab::setState(9972, $t, 'doing');
Collab::setTaskDone(9972, $t, true);
ck('A: finished, giver has not opened it: Submitted', $status($t) === 'submitted');
Collab::startReview(9971, $t);
ck('A: giver opened it: Under review', $status($t) === 'under_review' && $row($t)['review_state'] === 'reviewing');
Collab::sendBack(9971, $t, 'The deposit receipt is missing');
ck('A: sent back: Returned', $status($t) === 'returned');
Collab::setTaskDone(9972, $t, true);
Collab::thankTask(9971, $t);
ck('A: thanked: Completed', $status($t) === 'completed');
$own = Collab::addTask(9972, 'Read chapter one');
Collab::setTaskDone(9972, $own, true);
ck('A: one\'s own task, finished: Completed (nobody reviews it)', $status($own) === 'completed');
$late = Collab::addTask(9971, 'File the report', 9972, $day(3), mayAllocate: true);
Collab::acceptTask(9972, $late);
$fp->prepare('UPDATE collab_tasks SET due = ? WHERE id = ?')->execute([$day(-2), $late]);
ck('A: open and past its date: Overdue', $status($late) === 'overdue');
$fp->prepare('UPDATE collab_tasks SET review_state = ? WHERE id = ?')->execute(['sent_back', $late]);
ck('A: overdue outranks Returned (the date is what matters now)', $status($late) === 'overdue');
ck('A: the label travels with the status', (Collab::oneTask(9972, $late)['status_label'] ?? '') === 'Overdue');

/* ── B: under review ─────────────────────────────────────────────────── */
$b = Collab::addTask(9971, 'Draft the letter', 9972, $day(4), mayAllocate: true);
Collab::acceptTask(9972, $b);
ck('B: open work cannot be put under review', Collab::startReview(9971, $b) === null && $row($b)['review_state'] === '');
Collab::setTaskDone(9972, $b, true);
ck('B: the owner cannot review their own work', Collab::startReview(9972, $b) === null && $status($b) === 'submitted');
ck('B: a third person cannot review it', Collab::startReview(9973, $b) === null && $status($b) === 'submitted');
$fp->exec('DELETE FROM user_notifications WHERE user_id = 9972');
ck('B: the giver can', is_array(Collab::startReview(9971, $b)) && $status($b) === 'under_review');
ck('B: and the owner is told it is being checked', $notes(9972, 'Being reviewed:%') === 1);
ck('B: while under review the giver still sees Thanks / Send back', (Collab::oneTask(9971, $b)['needs_me'] ?? '') === 'review');
Collab::startReview(9971, $b);
ck('B: opening it twice tells the owner once', $notes(9972, 'Being reviewed:%') === 1);
Collab::thankTask(9971, $b);
Collab::startReview(9971, $b);
ck('B: thanked work does not go back under review', $status($b) === 'completed');

/* ── C: withdrawing ──────────────────────────────────────────────────── */
$c = Collab::addTask(9971, 'Print the programme', 9972, $day(6), mayAllocate: true);
Collab::acceptTask(9972, $c);
ck('C: without a reason it is refused', Collab::cancelTask(9971, $c, '  no ') === null && (int) $row($c)['done'] === 0 && str_contains(Collab::$lastError, 'why'));
ck('C: the owner cannot withdraw what was given to them', Collab::cancelTask(9972, $c, 'I do not want it') === null && (int) $row($c)['done'] === 0);
ck('C: a third person cannot', Collab::cancelTask(9973, $c, 'Not needed any more') === null && (int) $row($c)['done'] === 0);
$mine = Collab::addTask(9971, 'Call the printer');
ck('C: one\'s own task is deleted, not withdrawn', Collab::cancelTask(9971, $mine, 'Not needed any more') === null);
ck('C: a pool task is not withdrawn this way', Collab::cancelTask(9971, $pool, 'Not needed any more') === null);
$fp->exec('DELETE FROM user_notifications WHERE user_id = 9972');
$cc = Collab::cancelTask(9971, $c, 'The event moved online');
ck('C: the giver can, with a reason', is_array($cc) && (int) $row($c)['done'] === Collab::CANCELLED);
ck('C: kept, with when and why', $row($c)['cancel_reason'] === 'The event moved online' && $row($c)['cancelled_at'] !== '');
ck('C: it reads Cancelled', TaskStatus::of($row($c), TaskReport::today()) === 'cancelled');
ck('C: the owner is told, with the reason', $notes(9972, 'Withdrawn:%') === 1
   && (int) $fp->query("SELECT COUNT(*) FROM user_notifications WHERE user_id = 9972 AND body LIKE '%moved online%'")->fetchColumn() === 1);
ck('C: the ledger records it', (int) $fp->query("SELECT COUNT(*) FROM task_assign_log WHERE task_id = $c AND event = 'cancelled'")->fetchColumn() === 1);
ck('C: withdrawing twice is refused', Collab::cancelTask(9971, $c, 'The event moved online') === null);
$fin = Collab::addTask(9971, 'Send the invites', 9972, $day(2), mayAllocate: true);
Collab::acceptTask(9972, $fin); Collab::setTaskDone(9972, $fin, true);
ck('C: finished work cannot be withdrawn, and the giver is told why', Collab::cancelTask(9971, $fin, 'Changed my mind') === null && (int) $row($fin)['done'] === 1 && str_contains(Collab::$lastError, 'Only an open task'));

/* ── D: out of every count ───────────────────────────────────────────── */
$listed = array_column(Collab::myTasks(9972, 200), 'id');
ck('D: a withdrawn task leaves the owner\'s list', !in_array($c, $listed, true) && in_array($late, $listed, true));
ck('D: and the giver\'s list', !in_array($c, array_column(Collab::myTasks(9971, 200), 'id'), true));
ck('D: it is in the withdrawn history for both', in_array($c, array_column(Collab::cancelledTasks(9972), 'id'), true) && in_array($c, array_column(Collab::cancelledTasks(9971), 'id'), true));
ck('D: but not in a stranger\'s', !in_array($c, array_column(Collab::cancelledTasks(9973), 'id'), true));
ck('D: it cannot be ticked done', Collab::setTaskDone(9972, $c, true) === null && (int) $row($c)['done'] === Collab::CANCELLED);
ck('D: nor reopened', Collab::setTaskDone(9972, $c, false) === null && (int) $row($c)['done'] === Collab::CANCELLED);
ck('D: nor reviewed', Collab::startReview(9971, $c) === null);

/* ── E: the personal dashboard ───────────────────────────────────────── */
$w = Collab::addTask(9971, 'Count the chairs', 9972, $day(8), mayAllocate: true);
$sc = Collab::statusCounts(9972);
ck('E: every status is counted, cancelled included', count($sc['by_status']) === 10 && $sc['by_status']['cancelled'] === 1);
ck('E: overdue', $sc['overdue'] === 1 && $sc['by_status']['overdue'] === 1);
ck('E: waiting for a yes', $sc['waiting_for_yes'] === 1);
ck('E: outstanding is open and owned (not waiting, not withdrawn)', $sc['outstanding'] === 1);
ck('E: completed counts finished work', $sc['completed'] === 4);
ck('E: the giver counts only what they hold (their own open task), not what they gave', Collab::statusCounts(9971)['outstanding'] === 1);

/* ── F: portal wiring ────────────────────────────────────────────────── */
$api = (string) file_get_contents(AV_ROOT . '/portal/collab.php');
$js = (string) file_get_contents(AV_ROOT . '/portal/tasks.js');
ck('F: the endpoint routes review and withdraw', str_contains($api, "'task_review'") && str_contains($api, 'Collab::startReview') && str_contains($api, "'task_cancel'") && str_contains($api, 'Collab::cancelTask'));
ck('F: the endpoint sends the dashboard numbers and the history', str_contains($api, 'Collab::statusCounts') && str_contains($api, 'Collab::cancelledTasks'));
ck('F: the page shows the status, the strip, and asks why before withdrawing', str_contains($js, 'status_label') && str_contains($js, 'taskStatusStrip') && str_contains($js, "act='task_cancel'") && str_contains($js, 'body.reason=cr'));
ck('F: the buttons say verb + object', str_contains($js, '>Start review') && str_contains($js, '>Withdraw task') && !str_contains($js, '>Drop\''));

$fp->exec('DELETE FROM collab_tasks WHERE creator_id IN (9971,9972,9973) OR assignee_id IN (9971,9972,9973)');
$fp->exec('DELETE FROM user_notifications WHERE user_id IN (9971,9972,9973)');
$fp->exec('DELETE FROM task_assign_log WHERE user_id IN (9971,9972,9973)');
$fp->exec('DELETE FROM lms_users WHERE id IN (9971,9972,9973)');
