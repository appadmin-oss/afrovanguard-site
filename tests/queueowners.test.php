<?php
/**
 * tests/queueowners.test.php — every queue item has an owner and a due date;
 * late ones are named daily and escalate (audit L3, findings 8 and 11).
 *
 * Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);
require_once AV_ROOT . '/lib/StudioSections.php';

$qo = Database::pdo();
$qn = NgvDb::pdo();
QueueOwners::ensure(); MemberRequests::ensure(); Notifications::ensure(); NgvReferees::ensure();
$qo->exec('DELETE FROM queue_owners');
$qo->exec("DELETE FROM av_member_requests");
$qn->exec("UPDATE ngv_applications SET status = 'declined' WHERE status IN ('new','reviewing')");
QueueOwners::$now = null;

$qSfx = bin2hex(random_bytes(3));
$qA = 'qo.admin.' . $qSfx . '@afrovanguard.org.ng';
$qB = 'qo.other.' . $qSfx . '@afrovanguard.org.ng';
$qAud = 'qo.aud.' . $qSfx . '@afrovanguard.org.ng';
AdminRoles::add($qA, 'admin', 'test');
AdminRoles::add($qB, 'admin', 'test');
AdminRoles::add($qAud, 'auditor', 'test');
$qUser = static function (string $name, string $email, string $role = 'member') use ($qo): int {
    $qo->prepare("INSERT INTO lms_users (name, email, password_hash, role, status) VALUES (?, ?, 'x', ?, 'active')")->execute([$name, $email, $role]);
    return (int) $qo->lastInsertId();
};
$qUidB = $qUser('Other Admin', $qB, 'admin');
$qUidA = $qUser('First Admin', $qA, 'admin');
$qBoss = $qUser('Boss ' . $qSfx, 'qo.boss.' . $qSfx . '@example.test', 'superadmin');
$qBells = static function (int $uid, string $like = '%') use ($qo): int {
    $st = $qo->prepare('SELECT COUNT(*) FROM user_notifications WHERE user_id = ? AND title LIKE ?');
    $st->execute([$uid, $like]);
    return (int) $st->fetchColumn();
};
$qLast = static function (int $uid) use ($qo): string {
    $st = $qo->prepare('SELECT body FROM user_notifications WHERE user_id = ? ORDER BY id DESC LIMIT 1');
    $st->execute([$uid]);
    return (string) $st->fetchColumn();
};

/* Two member requests, one older than the turnaround. */
$old = gmdate('Y-m-d H:i:s', time() - 6 * 86400);
$qo->prepare("INSERT INTO av_member_requests (user_id, kind, payload, message, status, created_at) VALUES (1, 'name', '{}', 'Spell my name right', 'pending', ?)")->execute([$old]);
$r1 = (int) $qo->lastInsertId();
$qo->prepare("INSERT INTO av_member_requests (user_id, kind, payload, message, status, created_at) VALUES (1, 'phone', '{}', 'New phone', 'pending', ?)")->execute([gmdate('Y-m-d H:i:s')]);
$r2 = (int) $qo->lastInsertId();

$items = QueueOwners::openItems('requests');
ck('owners: a queue lists its open items, oldest first, each named', array_column($items, 'id') === [$r1, $r2] && str_contains($items[0]['what'], 'Spell my name right'));

$b = QueueOwners::board('requests', $qA);
ck('owners: an unowned item past the queue’s turnaround is late; a fresh one is not',
   $b[0]['assignee'] === '' && $b[0]['late'] === true && $b[1]['late'] === false);

/* Assigning: only a Studio admin who can act, a real day, not past, not far. */
ck('owners: an item cannot be given to someone who is not a Studio admin', !QueueOwners::assign('requests', $r2, 'stranger@example.test', '', $qA)['ok']);
ck('owners: …nor to an auditor (they look, they do not act)', !QueueOwners::assign('requests', $r2, $qAud, '', $qA)['ok']);
ck('owners: an unknown queue is refused', !QueueOwners::assign('nope', $r2, $qA, '', $qA)['ok']);
ck('owners: an item that is not waiting cannot be owned', !QueueOwners::assign('requests', 999999, $qA, '', $qA)['ok']);
ck('owners: a due date in the past is refused', !QueueOwners::assign('requests', $r2, $qA, gmdate('Y-m-d', time() - 3 * 86400), $qA)['ok']);
ck('owners: a due date beyond 60 days is refused', !QueueOwners::assign('requests', $r2, $qA, gmdate('Y-m-d', time() + 90 * 86400), $qA)['ok']);
ck('owners: a malformed due date is refused', !QueueOwners::assign('requests', $r2, $qA, 'next week', $qA)['ok']);

$a = QueueOwners::assign('requests', $r2, strtoupper($qA), '', $qA);
ck('owners: taking an item with no date sets the queue’s turnaround (3 days for requests)',
   $a['ok'] && $a['assignee'] === $qA && $a['due_by'] === gmdate('Y-m-d', time() + 3600 + 3 * 86400), json_encode($a));
$g = QueueOwners::assign('requests', $r1, $qB, gmdate('Y-m-d', time() + 3600 + 86400), $qA, 'Check the ID first');
ck('owners: giving an item to another admin tells them, with the note', $g['ok'] && $qBells($qUidB, 'Given to you:%') === 1 && str_contains($qLast($qUidB), 'Check the ID first'));
QueueOwners::assign('requests', $r2, $qA, '', $qA);
ck('owners: taking your own item does not notify anybody', $qBells($qUidB, 'Given to you:%') === 1 && $qBells($qUidA, 'Given to you:%') === 0);

$mine = QueueOwners::board('requests', $qA, 'mine');
$un = QueueOwners::board('requests', $qA, 'unassigned');
ck('owners: “mine” shows only what is mine', array_column($mine, 'id') === [$r2] && $mine[0]['mine'] === true);
ck('owners: “unassigned” is empty once both are owned', $un === []);
$c = QueueOwners::counts($qA)['requests'] ?? [];
ck('owners: counts say open, mine, unassigned and late', $c === ['open' => 2, 'mine' => 1, 'unassigned' => 0, 'late' => 0], json_encode($c));

/* An item that leaves its queue drops off on its own. */
$qo->prepare("UPDATE av_member_requests SET status = 'approved' WHERE id = ?")->execute([$r1]);
ck('owners: a decided item leaves the board without any clean-up', array_column(QueueOwners::board('requests', $qA), 'id') === [$r2]);
$qo->prepare("UPDATE av_member_requests SET status = 'pending' WHERE id = ?")->execute([$r1]);

/* Late and escalation. */
QueueOwners::$now = time() + 10 * 86400;
$late = QueueOwners::late();
$lr = array_values(array_filter($late, static fn($r) => $r['queue'] === 'requests'));
ck('owners: past their due dates both items are late, the latest first, with days late',
   count($lr) === 2 && $lr[0]['days_late'] >= $lr[1]['days_late'] && $lr[0]['days_late'] >= 3);
ck('owners: the line for a late item names the queue, the item and its owner',
   str_contains(QueueOwners::line($lr[0]), 'Member requests #') && (str_contains(QueueOwners::line($lr[0]), $qA) || str_contains(QueueOwners::line($lr[0]), $qB)));
$e = QueueOwners::escalate();
$qEsc = static fn(int $id): string => (string) $qo->query("SELECT escalated_on FROM queue_owners WHERE queue = 'requests' AND item_id = " . $id)->fetchColumn();
ck('owners: items 3+ days late go to every Super Admin in one message, saying how many',
   $e >= 2 && $qBells($qBoss, $e . ' queue item% days late') === 1 && $qEsc($r1) === QueueOwners::today() && $qEsc($r2) === QueueOwners::today());
ck('owners: the message names the worst six (or as many as fit) and counts the rest',
   (function () use ($e, $qLast, $qBoss): bool { $b = $qLast($qBoss);
     $n = count(array_filter(explode("\n", $b), static fn($l) => !str_starts_with($l, 'and '))); return $n >= 1 && $n <= 6 && mb_strlen($b) <= 600
     && ($e === $n ? !str_contains($b, 'more —') : str_contains($b, 'and ' . ($e - $n) . ' more')); })());
ck('owners: an escalated item is not escalated again the next day', QueueOwners::escalate() === 0);
QueueOwners::$now = time() + 11 * 86400;
QueueOwners::assign('requests', $r2, $qB, gmdate('Y-m-d', QueueOwners::$now + 3600), $qA);
ck('owners: re-giving an item clears its escalation (and it is no longer late)', !in_array($r2, array_column(array_filter(QueueOwners::late(), static fn($r) => $r['queue'] === 'requests'), 'id'), true));
QueueOwners::$now = time() + 20 * 86400;
QueueOwners::escalate();
ck('owners: …so, late again, it escalates again (and only it: the other was escalated already)',
   $qBells($qBoss, '%days late') === 2 && $qEsc($r2) === QueueOwners::today() && $qEsc($r1) !== QueueOwners::today());
/* Many long items: the notice still fits and still says how many it left out. */
$qLong = [];
for ($i = 0; $i < 9; $i++) {
    $qo->prepare("INSERT INTO av_member_requests (user_id, kind, payload, message, status, created_at) VALUES (1, 'name', '{}', ?, 'pending', ?)")
       ->execute([str_repeat('A long request that keeps going on and on ', 3) . $i, gmdate('Y-m-d H:i:s', time() - 2 * 86400)]);
    $qLong[] = (int) $qo->lastInsertId();
}
QueueOwners::$now = time() + 30 * 86400;
$eL = QueueOwners::escalate();
$bL = $qLast($qBoss);
$nL = count(array_filter(explode("\n", $bL), static fn($l) => !str_starts_with($l, 'and ')));
ck('owners: when the six worst do not fit, fewer are named and the rest are counted — the count is never cut off',
   $eL >= 9 && mb_strlen($bL) <= 600 && $nL < 6 && str_contains($bL, 'and ' . ($eL - $nL) . ' more — see Studio'));
$qo->exec('DELETE FROM av_member_requests WHERE id IN (' . implode(',', $qLong) . ')');
$qo->exec("DELETE FROM queue_owners WHERE queue = 'requests' AND item_id IN (" . implode(',', $qLong) . ')');
QueueOwners::$now = null;

/* Hand back. */
$rel = QueueOwners::release('requests', $r2, $qB);
ck('owners: handing an item back leaves it unowned', $rel['ok'] && QueueOwners::board('requests', $qB, 'unassigned') !== [] && in_array($r2, array_column(QueueOwners::board('requests', $qB, 'unassigned'), 'id'), true));
ck('owners: handing back an unowned item changes nothing', !empty(QueueOwners::release('requests', $r2, $qB)['unchanged']));
$qAud3 = $qo->query("SELECT action, COUNT(*) FROM lms_audit WHERE area = 'queues' GROUP BY action")->fetchAll(PDO::FETCH_KEY_PAIR);
ck('owners: assigning, handing back and escalating are in the audit log', ($qAud3['assign'] ?? 0) >= 3 && ($qAud3['release'] ?? 0) >= 1 && ($qAud3['escalate'] ?? 0) >= 1, json_encode($qAud3));

/* The daily list names late items, and each owner is told theirs. */
QueueOwners::assign('requests', $r1, $qB, '', $qA);
$qo->prepare("UPDATE queue_owners SET due_by = ? WHERE queue = 'requests' AND item_id = ?")->execute([gmdate('Y-m-d', time() - 2 * 86400), $r1]);
$qo->exec("DELETE FROM user_notifications WHERE dedupe_key LIKE 'nudge:staff-digest:%' OR dedupe_key LIKE 'nudge:queue-late:%'");
Nudges::staffDigest();
$st = $qo->prepare("SELECT body FROM user_notifications WHERE user_id = ? AND title LIKE '%waiting for staff' ORDER BY id DESC LIMIT 1");
$st->execute([$qUidB]);
$dig = (string) $st->fetchColumn();
ck('owners: the daily staff list has a “Late” section naming the item and its owner', str_contains($dig, 'Late (') && str_contains($dig, 'Member requests #' . $r1) && str_contains($dig, $qB), $dig);
ck('owners: the owner is told, by name, what of theirs is late', $qBells($qUidB, '%queue item%late') === 1);
ck('owners: the daily run escalates', in_array('queueEscalation', array_keys(Nudges::cronTick()), true));

/* Studio Today: owned queues say whose; NGV queues are there; what is mine and late comes first. */
$qn->prepare("INSERT INTO ngv_applications (name, email, track, status, created_at) VALUES ('Tobi Queue', ?, 'leadership', 'new', ?)")->execute(['tobi.' . $qSfx . '@example.test', gmdate('Y-m-d H:i:s')]);
$app = (int) $qn->lastInsertId();
$td = StudioToday::for('admin', [], $qB);
$byKey = array_column($td['items'], null, 'key');
ck('today: NGV applications are on Studio Today, opening the NGV console', isset($byKey['ngv_apps']) && $byKey['ngv_apps']['go'] === 'ngv' && $byKey['ngv_apps']['queue'] === 'ngv_apps');
ck('today: an owned queue says how many are yours, unassigned and late',
   isset($byKey['requests']) && $byKey['requests']['mine'] === 1 && $byKey['requests']['unassigned'] === 1 && $byKey['requests']['late'] >= 1, json_encode($byKey['requests'] ?? null));
ck('today: what is given to you and late is listed first', ($td['items'][0]['key'] ?? '') === 'late_mine' && $td['items'][0]['n'] === 1);
ck('today: …and is not counted twice in the total', $td['total'] === array_sum(array_column(array_filter($td['items'], static fn($i) => $i['key'] !== 'late_mine'), 'n')));
ck('today: someone with nothing late of theirs has no such row', !isset(array_column(StudioToday::for('admin', [], $qA)['items'], null, 'key')['late_mine']));
$qn->prepare("INSERT INTO ngv_referees (application_id, slot, name, status, concern, created_at) VALUES (?, 1, 'Ref One', 'answered', 1, ?)")->execute([$app, gmdate('Y-m-d H:i:s')]);
$qn->prepare("INSERT INTO ngv_applications (name, email, track, status, created_at) VALUES ('Kemi Clear', ?, 'leadership', 'new', ?)")->execute(['kemi.' . $qSfx . '@example.test', gmdate('Y-m-d H:i:s')]);
$app2 = (int) $qn->lastInsertId();
$qn->prepare("INSERT INTO ngv_referees (application_id, slot, name, status, concern, created_at) VALUES (?, 1, 'Ref Fine', 'answered', 0, ?)")->execute([$app2, gmdate('Y-m-d H:i:s')]);
ck('today: an NGV reference that raises a concern is on Studio Today (one that does not, is not)', (array_column(StudioToday::for('admin', [], $qB)['items'], 'n', 'key')['ngv_refs'] ?? 0) === 1);
ck('today: NGV money holds need the money trust (canSee)', !StudioToday::canSee('admin', [], 'ngv_holds') && StudioToday::canSee('admin', ['money'], 'ngv_holds') && StudioToday::canSee('superadmin', [], 'ngv_holds'));
ck('today: an editor cannot open an owned queue', !StudioToday::canSee('editor', [], 'requests') && !StudioToday::canSee('editor', [], 'ngv_apps'));
$tdMin = StudioSections::minRoles();
ck('today: every item still points at a real section', !array_filter($td['items'], static fn($i) => !isset($tdMin[$i['go']])));

/* The Studio wiring. */
$api = (string) file_get_contents(AV_ROOT . '/admin/api.php');
$js = (string) file_get_contents(AV_ROOT . '/admin/app.js');
$idx = (string) file_get_contents(AV_ROOT . '/admin/index.php');
ck('studio: the board, assign and hand-back are management actions, each gated on the queue',
   str_contains($api, "'queue_board', 'queue_assign', 'queue_release'") && substr_count($api, 'StudioToday::canSee($role, AdminRoles::currentCaps(), $qk)') === 2);
ck('studio: the Overview has All / Mine / Unassigned / Late and an owners panel per queue',
   str_contains($idx, 'data-today-filter="mine"') && str_contains($idx, 'data-today-filter="unassigned"') && str_contains($idx, 'data-today-filter="late"')
   && str_contains($js, "api('queue_board&queue='") && str_contains($js, "'queue_assign'") && str_contains($js, "'queue_release'") && str_contains($js, "openNgv(tab || 'members')"));

/* Clean up. */
foreach ([$app, $app2] as $ax) {
    $qn->prepare('DELETE FROM ngv_referees WHERE application_id = ?')->execute([$ax]);
    $qn->prepare('DELETE FROM ngv_applications WHERE id = ?')->execute([$ax]);
}
$qo->exec('DELETE FROM av_member_requests');
$qo->exec('DELETE FROM queue_owners');
foreach ([$qA, $qB, $qAud] as $em) $qo->prepare('DELETE FROM admin_users WHERE email = ?')->execute([$em]);
