<?php
/**
 * tests/circleboard.test.php — running circles from the Studio (lib/Circles.php,
 * COI Phase 3, ADR 0015).
 *
 * ── WHAT IS WORTH PINNING HERE ──────────────────────────────────────────────
 *   • Staff place and move only into an open circle, in the member's pool and
 *     level, with a seat. A refused move leaves the member where they were.
 *   • A move needs a reason; the old Lead is told the member moved, never why.
 *   • A member's request to move is for staff only, one at a time, and is
 *     closed by the move or by a note to the member.
 *   • The board's three flags, and the unplaced list (verified members only,
 *     not leading, not placed, not waiting).
 *
 * Run via tests/run.php (provides ck() and reset_users()).
 */
declare(strict_types=1);

/* These checks are about circles for one level, exactly (ADR 0132 lets one also take the levels below; circleform tests that). */
AvRules::save(['circles.reach_below' => '0'], 'test');

reset_users();
$db = Database::pdo();
CircleSessions::ensure();
foreach (['circles', 'circle_members', 'circle_sessions', 'circle_move_requests', 'mentorships', 'mentor_sessions', 'mentor_profiles'] as $t) {
    try { $db->exec('DELETE FROM ' . $t); } catch (Throwable $e) {}
}
// Another file may have left verification rows for these ids; this file decides who is a member.
// The one-off grandfathering backfill runs on first use: let it run now, before these users exist.
try { $db->exec('DELETE FROM member_profiles WHERE user_id BETWEEN 700 AND 799'); } catch (Throwable $e) {}
MemberVerification::state(1);
$dom = defined('AV_ORG_DOMAIN') ? AV_ORG_DOMAIN : 'afrovanguard.org.ng';
$user = function (int $id, string $name, string $level, string $role = 'member', bool $org = true) use ($db, $dom): int {
    $db->prepare("INSERT INTO lms_users (id,name,email,password_hash,role,created_at) VALUES (?,?,?,?,?,?)")
       ->execute([$id, $name, 'b' . $id . '@' . ($org ? $dom : 'example.com'), 'x', $role, gmdate('Y-m-d H:i:s', time() - (1000 - $id) * 60)]);
    Levels::set($id, $level, 'test');
    return $id;
};
$lead = function (int $id, string $name, string $level) use ($db, $user): int {
    $user($id, $name, $level, 'mentor');
    Mentorship::becomeMentor($id, ['headline' => 'Lead', 'focus' => '', 'bio' => '', 'capacity' => 10, 'accepting' => true]);
    $db->prepare("UPDATE mentor_profiles SET approval = 'approved' WHERE user_id = ?")->execute([$id]);
    return $id;
};
$join = function (int $uid, int $cid) use ($db): void {
    Circles::ask($uid, $cid, '');
    $st = $db->prepare("SELECT c.lead_id, m.id FROM circle_members m JOIN circles c ON c.id = m.circle_id WHERE m.circle_id = ? AND m.user_id = ? AND m.status = 'pending'");
    $st->execute([$cid, $uid]); $r = $st->fetch(PDO::FETCH_ASSOC);
    Circles::respond((int) $r['lead_id'], (int) $r['id'], true);
};
$ladder = Levels::order();
$L1 = $lead(700, 'Lead One', 'B');
$L2 = $lead(701, 'Lead Two', 'B');
$L3 = $lead(702, 'Lead Three', 'C');
$c1 = (int) Circles::open($L1, ['name' => 'Circle One', 'level' => 'A'])['id'];
$c2 = (int) Circles::open($L2, ['name' => 'Circle Two', 'level' => 'A'])['id'];
$cB = (int) Circles::open($L3, ['name' => 'Circle for B', 'level' => 'B'])['id'];
$a = []; foreach (range(1, 6) as $i) $a[$i] = $user(710 + $i, 'Member ' . $i, 'A');
foreach ([1, 2, 3] as $i) $join($a[$i], $c1);
$join($a[4], $c2);
$join($L1, $cB);                         // Lead One sits in a circle above; Lead Two does not
$learner = $user(730, 'Just A Learner', 'A', 'learner');
$outside = $user(731, 'External Member', 'A', 'member', false);
$levelO  = $user(732, 'Level O Member', 'O');

/* ── a member asks to move ──────────────────────────────────────────────── */
ck('request: someone with no circle cannot ask to move', !Circles::requestMove($a[6], 'x')['ok']);
ck('request: a member asks to move, with a reason', Circles::requestMove($a[1], 'I find it hard to speak up with my Lead')['ok']);
ck('request: one open request at a time', !Circles::requestMove($a[1], 'again')['ok']);
$mv = Circles::moveRequests();
ck('request: staff see it with the reason and the circle', count($mv) === 1 && $mv[0]['reason'] === 'I find it hard to speak up with my Lead' && $mv[0]['circle_id'] === $c1);
ck('request: nothing about it reaches the Lead\'s view', !str_contains(json_encode(Circles::led($L1)), 'speak up'));

/* ── staff place ────────────────────────────────────────────────────────── */
ck('place: into a closed or missing circle is refused', !Circles::staffPlace($a[5], 99999, 'staff')['ok']);
ck('place: at another level is refused', !Circles::staffPlace($levelO, $c2, 'staff')['ok']);
ck('place: into the other pool is refused', !Circles::staffPlace($outside, $c2, 'staff')['ok']);
ck('place: someone already in a circle is refused (use Move)', !Circles::staffPlace($a[1], $c2, 'staff')['ok']);
ck('place: the Lead into their own circle is refused', !Circles::staffPlace($L2, $c2, 'staff')['ok']);
Circles::ask($a[5], $c1, 'waiting');
$p = Circles::staffPlace($a[5], $c2, 'staff@test');
ck('place: staff place a member with no circle', !empty($p['ok']));
ck('place: it is an active place with a mentorship to the Lead', (Circles::placeOf($a[5])['circle_id'] ?? 0) == $c2 && Circles::placeOf($a[5])['status'] === 'active');
$ms = $db->query('SELECT mentor_id, origin, status FROM mentorships WHERE id = ' . (int) $p['mentorship_id'])->fetch(PDO::FETCH_ASSOC);
ck('place: the mentorship is with the Lead and marked circle', (int) $ms['mentor_id'] === $L2 && $ms['origin'] === 'circle' && $ms['status'] === 'active');
ck('place: the request waiting elsewhere is withdrawn', (int) $db->query("SELECT COUNT(*) FROM circle_members WHERE user_id = {$a[5]} AND status = 'pending'")->fetchColumn() === 0);
ck('place: partners are re-made (4 and 5 now partners)', array_column(Circles::partnersOf($a[5]), 'id') === [$a[4]]);

/* ── staff move ─────────────────────────────────────────────────────────── */
ck('move: a reason is required', !Circles::staffMove($a[1], $c2, '', 'staff')['ok']);
ck('move: into the same circle is refused', !Circles::staffMove($a[1], $c1, 'Because', 'staff')['ok']);
ck('move: someone with no circle is refused (use Place)', !Circles::staffMove($a[6], $c2, 'Because', 'staff')['ok']);
ck('move: into a circle at another level is refused', !Circles::staffMove($a[1], $cB, 'Because', 'staff')['ok']);
ck('move: a refused move leaves the member where they were', (Circles::placeOf($a[1])['circle_id'] ?? 0) == $c1 && Circles::placeOf($a[1])['status'] === 'active');
$oldMs = (int) Circles::placeOf($a[1])['mentorship_id'];
$m = Circles::staffMove($a[1], $c2, 'Asked to move; Lead Two meets nearer home', 'staff@test');
ck('move: staff move a member with a reason', !empty($m['ok']));
ck('move: they are now in the new circle', (int) (Circles::placeOf($a[1])['circle_id'] ?? 0) === $c2);
ck('move: the old mentorship ended, a new one with the new Lead', $db->query("SELECT status FROM mentorships WHERE id = $oldMs")->fetchColumn() === 'ended'
    && (int) $db->query('SELECT mentor_id FROM mentorships WHERE id = ' . (int) $m['mentorship_id'])->fetchColumn() === $L2);
$why = (string) $db->query("SELECT reason FROM circle_members WHERE user_id = {$a[1]} AND circle_id = $c1 ORDER BY id DESC LIMIT 1")->fetchColumn();
ck('move: the reason is kept on the old place', str_contains($why, 'Moved by staff') && str_contains($why, 'nearer home'));
ck('move: the open request is closed as moved', Circles::moveRequests() === [] && $db->query("SELECT status FROM circle_move_requests WHERE user_id = {$a[1]}")->fetchColumn() === 'moved');
ck('move: the old circle\'s partners are re-made (2 and 3)', array_column(Circles::partnersOf($a[2]), 'id') === [$a[3]]);
// Fill circle two to the seat limit, then a move into it is refused.
$extra = []; foreach (range(1, Circles::size()) as $i) $extra[] = $user(760 + $i, 'Extra ' . $i, 'A');
foreach ($extra as $x) { if (count(Circles::members($c2)) >= Circles::size()) break; Circles::staffPlace($x, $c2, 'staff'); }
ck('move: into a full circle is refused', !Circles::staffMove($a[2], $c2, 'Because it is closer', 'staff')['ok']);
ck('place: into a full circle is refused', !Circles::staffPlace($a[6], $c2, 'staff')['ok']);

/* ── closing a request with a note ──────────────────────────────────────── */
Circles::requestMove($a[2], '');
$rid = (int) (Circles::moveRequests()[0]['id'] ?? 0);
ck('close: a note is required', !Circles::closeMoveRequest($rid, '', 'staff')['ok']);
ck('close: staff close with a note to the member', Circles::closeMoveRequest($rid, 'We spoke; you are staying for now.', 'staff')['ok']);
ck('close: a closed request cannot be closed again', !Circles::closeMoveRequest($rid, 'Again and again', 'staff')['ok']);
ck('close: the member can ask again later', Circles::requestMove($a[2], 'Still unhappy')['ok']);

/* ── the unplaced list ──────────────────────────────────────────────────── */
$un = array_column(Circles::unplaced('org'), 'id');
ck('unplaced: a member with no circle is listed', in_array($a[6], $un, true));
ck('unplaced: a placed member is not', !in_array($a[3], $un, true) && !in_array($a[5], $un, true));
ck('unplaced: a Lead of an open circle is not', !in_array($L2, $un, true));
ck('unplaced: a learner who is not a verified member is not', !in_array($learner, $un, true));
ck('unplaced: an external member is not in the org pool', !in_array($outside, $un, true) && in_array($outside, array_column(Circles::unplaced('external'), 'id'), true));
$rowO = array_values(array_filter(Circles::unplaced('org'), fn($u) => $u['id'] === $levelO))[0] ?? [];
ck('unplaced: says when no circle at their level has a seat', ($rowO['circles_with_seats'] ?? ['x']) === []);
$row6 = array_values(array_filter(Circles::unplaced('org'), fn($u) => $u['id'] === $a[6]))[0] ?? [];
ck('unplaced: lists circles at their level with a seat', in_array($c1, $row6['circles_with_seats'] ?? [], true) && !in_array($c2, $row6['circles_with_seats'] ?? [], true));
ck('unplaced: oldest account first', array_search($a[6], $un, true) < array_search($levelO, $un, true));

/* ── the board and its flags ────────────────────────────────────────────── */
$flags = function (int $cid, ?int $now = null): array {
    foreach (Circles::board('org', $now) as $c) if ($c['id'] === $cid) return array_column($c['flags'], 'key');
    return ['missing'];
};
ck('board: a new circle has no "quiet" or "small" flag', !array_intersect(['no_session', 'small'], $flags($c1)));
ck('board: a Lead not in a circle above is flagged', in_array('lead_unheld', $flags($c2), true));
ck('board: a Lead who is in a circle above is not', !in_array('lead_unheld', $flags($c1), true));
$top = (string) end($ladder);
$Ltop = $lead(740, 'Top Lead', $top);
$cTop = (int) Circles::open($Ltop, ['name' => 'Top Circle', 'level' => 'A'])['id'];
ck('board: a Lead at the top of the ladder is not flagged for that', !in_array('lead_unheld', $flags($cTop), true));
$later = time() + 35 * 86400;
ck('board: no session in 21 days is flagged', in_array('no_session', $flags($c1, $later), true));
ck('board: under 3 members after a month is flagged', in_array('small', $flags($c1, $later), true));
ck('board: a full circle is not flagged small', !in_array('small', $flags($c2, $later), true));
// A held session recently clears "no session".
$h = (int) CircleSessions::schedule($L1, $c1, ['when' => gmdate('Y-m-d H:i', time() + 3600)])['id'];
$past = gmdate('Y-m-d H:i:s', $later - 5 * 86400);
$db->prepare('UPDATE circle_sessions SET scheduled_at = ? WHERE id = ?')->execute([$past, $h]);
$db->prepare('UPDATE mentor_sessions SET scheduled_at = ? WHERE circle_session_id = ?')->execute([$past, $h]);
$db->prepare("UPDATE circle_sessions SET status = 'held' WHERE id = ?")->execute([$h]);
$db->prepare("UPDATE mentor_sessions SET attendance = 'attended' WHERE circle_session_id = ? AND id = (SELECT MIN(id) FROM mentor_sessions WHERE circle_session_id = ?)")->execute([$h, $h]);
$db->prepare("UPDATE mentor_sessions SET attendance = 'missed' WHERE circle_session_id = ? AND attendance = 'scheduled'")->execute([$h]);
ck('board: a session held 5 days ago clears the quiet flag', !in_array('no_session', $flags($c1, $later), true));
$b1 = array_values(array_filter(Circles::board('org', $later), fn($c) => $c['id'] === $c1))[0] ?? [];
ck('board: attendance over 8 weeks is counted from the members\' rows', ($b1['attendance'] ?? null) === 50 && ($b1['sessions_held'] ?? 0) === 1);
ck('board: flagged circles come first', (Circles::board('org', $later)[0]['flags'] ?? []) !== []);
ck('board: the external pool is separate', Circles::board('external') === []);

/* ── review fixes (Dec 2026) ─────────────────────────────────────────────── */
// Finding 7: staff never act on their own place (CLAUDE.md: an own-record refusal).
$reqA2 = (int) (Circles::openMoveRequest($a[2])['id'] ?? 0);
$L5 = $lead(745, 'Lead Five', 'B');
$c5 = (int) Circles::open($L5, ['name' => 'Circle Five', 'level' => 'A'])['id'];   // a circle with room, so only the own-record rule can refuse
ck('own record: staff cannot move themselves', !Circles::staffMove($a[2], $c5, 'I would like to move', 'staff', $a[2])['ok'] && (int) Circles::placeOf($a[2])['circle_id'] === $c1);
ck('own record: staff cannot place themselves', !Circles::staffPlace($a[6], $c1, 'staff', $a[6])['ok'] && Circles::placeOf($a[6]) === null);
ck('own record: staff cannot answer their own move request', $reqA2 > 0 && !Circles::closeMoveRequest($reqA2, 'Answering my own request', 'staff', $a[2])['ok']);
// Finding 4: a move request ends with the place it was about.
ck('leave: an open move request closes with the place', !empty(Circles::leave($a[2], 'Moving on')['ok'])
    && Circles::openMoveRequest($a[2]) === null && !in_array($a[2], array_column(Circles::moveRequests(), 'user_id'), true));
// Finding 3: accepting a request checks the member still fits.
Circles::ask($a[6], $c1, 'Please');
$p6 = Circles::placeOf($a[6]);
Levels::set($a[6], 'B', 'test');
ck('respond: a member promoted while waiting cannot be accepted', ($p6['status'] ?? '') === 'pending' && !Circles::respond($L1, (int) $p6['id'], true)['ok']
    && (Circles::placeOf($a[6])['status'] ?? '') === 'pending');
ck('respond: they can still be declined', !empty(Circles::respond($L1, (int) $p6['id'], false)['ok']));
Levels::set($a[6], 'A', 'test');
$db->prepare("INSERT INTO circle_members (circle_id, user_id, status, created_at) VALUES (?,?,'pending',?)")->execute([$c1, $a[4], gmdate('Y-m-d H:i:s')]);
$row4 = (int) $db->lastInsertId();
ck('respond: a member now in another circle cannot be accepted', !Circles::respond($L1, $row4, true)['ok'] && (int) Circles::placeOf($a[4])['circle_id'] === $c2);
// Finding 6, as ADR 0132 has it: a Lead who sits in a circle led by another Lead is held, whatever the levels.
Levels::set($L1, 'C', 'test');
ck('board: a Lead in a circle led by another Lead is not flagged, even at their own level', !in_array('lead_unheld', $flags($c1), true));
Levels::set($L1, 'B', 'test');
