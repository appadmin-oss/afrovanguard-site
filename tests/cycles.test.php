<?php
/**
 * tests/cycles.test.php — Cycles of Influence (lib/Cycles.php, framework §6, ADR 0063).
 *
 *   A  forming a cycle: an area, a purpose; never coordinating oneself
 *   B  where cycles are needed: counts of goals by area, never names or words
 *   C  inviting by goals tells the members, not staff; joining is the member's choice
 *   D  membership: join, decline, leave, full; the coordinator stays
 *   E  activities: the coordinator or staff only; meetings start the cycle and tell members
 *   F  closing: with an outcome, kept; and Daily Alignment follows the member's cycle
 *   G  the Studio and the portal wiring
 *
 * Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$db = Database::pdo();
(new ReflectionMethod('AdminAudit', 'ensure'))->invoke(null);
Cycles::ensure(); Aspirations::ensure(); Notifications::ensure(); Prefs::ensure();
$sfx = bin2hex(random_bytes(4));
$mk = static function (string $name) use ($db, $sfx): int {
    $db->prepare("INSERT INTO lms_users (name, email, password_hash, role, status, email_verified) VALUES (?,?,'x','member','active',1)")
        ->execute([$name . ' ' . $sfx, strtolower(str_replace(' ', '.', $name)) . ".$sfx@example.org"]);
    return (int) $db->lastInsertId();
};
$notes = static function (int $uid, string $like) use ($db): int {
    $st = $db->prepare('SELECT COUNT(*) FROM user_notifications WHERE user_id = ? AND title LIKE ?');
    $st->execute([$uid, $like]);
    return (int) $st->fetchColumn();
};
$staff = $mk('Staff Cycle'); $co = $mk('Coord Cycle');
$m = []; foreach (range(1, 6) as $i) $m[$i] = $mk('Member' . $i . ' Cycle');
$other = $mk('Other Cycle');
$actor = "staff.$sfx@afrovanguard.org.ng";
/* Members 1–6 have private technology goals; "other" a creative one. */
foreach ($m as $i => $u) Aspirations::add($u, ['text' => "Secret tech goal $i of $sfx", 'category' => 'technology']);
Aspirations::add($other, ['text' => "Secret art goal of $sfx", 'category' => 'creativity']);

/* ── A: forming ──────────────────────────────────────────────────────── */
ck('A: an area of growth is required', !Cycles::create(['purpose' => 'Grow together in tech this year.'], $actor, $staff)['ok']);
ck('A: a purpose is required', !Cycles::create(['category' => 'technology', 'purpose' => 'Tech'], $actor, $staff)['ok']);
ck('A: nobody makes themselves its coordinator', Cycles::create(['category' => 'technology', 'purpose' => 'Grow together in tech this year.', 'coordinator_id' => $staff], $actor, $staff)['code'] === 'own_record');
ck('A: the coordinator must be an active member', Cycles::create(['category' => 'technology', 'purpose' => 'Grow together in tech this year.', 'coordinator_id' => 999999999], $actor, $staff)['code'] === 'not_found');
$r = Cycles::create(['category' => 'technology', 'purpose' => 'Build and ship small tools for our community, together.', 'objectives' => 'Git, a first web app', 'meets' => 'Saturdays 10:00', 'coordinator_id' => $co], $actor, $staff);
ck('A: a cycle is formed, named after the framework\'s example when no name is given', ($r['ok'] ?? false) && $r['cycle']['name'] === 'Technology & Innovation' && $r['cycle']['status'] === 'forming');
$id = (int) $r['id'];
ck('A: its coordinator is in it, and told', $r['cycle']['members'] === 1 && $notes($co, 'You coordinate a Cycle of Influence') === 1);
ck('A: forming it is audited', (int) $db->query("SELECT COUNT(*) FROM lms_audit WHERE action = 'cycle_create' AND target = 'cycle:$id'")->fetchColumn() === 1);

/* ── B: where cycles are needed ──────────────────────────────────────── */
$sg = array_column(Cycles::suggestions(), null, 'category');
ck('B: counts of members with goals by area', $sg['technology']['with_goals'] >= 6 && $sg['creativity']['with_goals'] >= 1);
ck('B: a cycle is suggested where enough members are in none', $sg['technology']['not_in_cycle'] >= 6 && $sg['technology']['suggest']);
ck('B: counts only: no names, no words', !str_contains(json_encode(Cycles::suggestions()), 'Secret') && !str_contains(json_encode(Cycles::suggestions()), 'Member1'));

/* ── C: inviting by goals ────────────────────────────────────────────── */
$inv = Cycles::inviteByGoals($id, $actor);
ck('C: the members whose goals match are told', ($inv['ok'] ?? false) && $inv['invited'] >= 6 && $notes($m[1], 'A Cycle of Influence for you') === 1);
ck('C: staff learn how many, never who', array_keys($inv) === ['ok', 'invited']);
ck('C: members with other goals are not told', $notes($other, 'A Cycle of Influence for you') === 0);
ck('C: the invitation never quotes the goal', (int) $db->query("SELECT COUNT(*) FROM user_notifications WHERE body LIKE '%Secret tech goal%'")->fetchColumn() === 0);
ck('C: invited is not joined: the member\'s name is not on the cycle yet', !in_array($m[1], array_column(Cycles::find($id, true)['member_list'], 'id'), true));
ck('C: inviting again asks nobody twice', Cycles::inviteByGoals($id, $actor)['invited'] === 0 && $notes($m[1], 'A Cycle of Influence for you') === 1);

/* ── D: membership ───────────────────────────────────────────────────── */
$fm = Cycles::forMember($m[1]);
ck('D: the member sees the invitation', count($fm['mine']) === 1 && $fm['mine'][0]['my_status'] === 'invited');
ck('D: an invitation does not show who else is in it', !isset($fm['mine'][0]['member_list']));
ck('D: joining is their choice', Cycles::join($m[1], $id)['ok'] && Cycles::forMember($m[1])['mine'][0]['my_status'] === 'joined');
ck('D: the coordinator hears of it', $notes($co, 'Someone joined your cycle') === 1);
ck('D: once joined, members see one another', in_array($m[1], array_column(Cycles::forMember($m[1])['mine'][0]['member_list'], 'id'), true));
ck('D: declining an invitation', Cycles::leave($m[2], $id)['ok'] && $db->query("SELECT status FROM cycle_members WHERE cycle_id = $id AND user_id = {$m[2]}")->fetchColumn() === 'declined');
ck('D: anyone may join an open cycle, invited or not', Cycles::join($other, $id)['ok']);
ck('D: and leave it', Cycles::leave($other, $id)['ok'] && $db->query("SELECT status FROM cycle_members WHERE cycle_id = $id AND user_id = $other")->fetchColumn() === 'left');
ck('D: the coordinator does not leave their own cycle', Cycles::leave($co, $id)['code'] === 'coordinator');
ck('D: a cycle no member joined is in "can join"', in_array($id, array_column(Cycles::forMember($other)['open'], 'id'), true));
$full = Cycles::create(['category' => 'technology', 'name' => 'Full tech ' . $sfx, 'purpose' => 'A cycle filled to test the limit.'], $actor, $staff);
$fid = (int) $full['id'];
$db->beginTransaction();
for ($i = 0; $i < Cycles::MAX_MEMBERS; $i++) $db->prepare("INSERT INTO cycle_members (cycle_id, user_id, status, joined_at) VALUES (?,?,'joined','x')")->execute([$fid, 900000000 + $i]);
$db->commit();
ck('D: a full cycle refuses one more', Cycles::join($m[3], $fid)['code'] === 'full');
ck('D: and is not offered', !in_array($fid, array_column(Cycles::forMember($m[3])['open'], 'id'), true));

/* ── E: activities ───────────────────────────────────────────────────── */
ck('E: a member who is not the coordinator cannot record', Cycles::addActivity($id, ['kind' => 'meeting', 'title' => 'Kick-off'], $m[1])['code'] === 'forbidden');
ck('E: nor can anyone with no name at all', Cycles::addActivity($id, ['kind' => 'meeting', 'title' => 'Kick-off'], 0, '')['code'] === 'forbidden');
ck('E: a kind from the list', !Cycles::addActivity($id, ['kind' => 'party', 'title' => 'Kick-off'], $co)['ok']);
ck('E: a real date', !Cycles::addActivity($id, ['kind' => 'meeting', 'title' => 'Kick-off', 'on_day' => '2026-02-31'], $co)['ok']);
$a = Cycles::addActivity($id, ['kind' => 'meeting', 'title' => 'Kick-off: what we will build'], $co);
ck('E: the coordinator records a meeting', $a['ok'] ?? false);
ck('E: the first meeting starts the cycle', Cycles::find($id)['status'] === 'active');
ck('E: members hear of meetings', $notes($m[1], 'Meeting in %') === 1 && $notes($co, 'Meeting in %') === 0);
ck('E: members who left do not', $notes($other, 'Meeting in %') === 0);
ck('E: staff can record too, and it is audited', Cycles::addActivity($id, ['kind' => 'reading', 'title' => 'Read: the Git book, ch. 1'], 0, $actor)['ok']
   && (int) $db->query("SELECT COUNT(*) FROM lms_audit WHERE action = 'cycle_activity' AND target = 'cycle:$id'")->fetchColumn() === 1);
ck('E: members see the activities', count(Cycles::forMember($m[1])['mine'][0]['activities']) === 2);

/* ── F: coordinator, closing, alignment ──────────────────────────────── */
ck('F: nobody names themselves coordinator later either', Cycles::setCoordinator($id, $staff, $actor, $staff)['code'] === 'own_record' && Cycles::find($id)['coordinator_id'] === $co);
ck('F: naming a coordinator is audited and they join', Cycles::setCoordinator($id, $m[4], $actor, $staff)['ok'] && Cycles::find($id)['coordinator_id'] === $m[4]
   && (int) $db->query("SELECT COUNT(*) FROM lms_audit WHERE action = 'cycle_coordinator' AND target = 'cycle:$id'")->fetchColumn() === 1);
Prefs::set($m[1], Alignment::PREF_FOCUS, '');
ck('F: Daily Alignment follows the member\'s cycle when they chose no focus', Alignment::focusOf($m[1]) === ['technology', 'cycle']);
ck('F: closing needs what it achieved', !Cycles::close($id, 'Done', $actor)['ok']);
$cl = Cycles::close($id, 'Twelve members shipped a first web app; two now help on the portal.', $actor);
ck('F: closed with its outcome, and kept', ($cl['ok'] ?? false) && Cycles::find($id)['status'] === 'closed' && Cycles::find($id)['outcome'] !== '' && Cycles::find($id)['closed_on'] !== '');
ck('F: open invitations lapse', (int) $db->query("SELECT COUNT(*) FROM cycle_members WHERE cycle_id = $id AND status = 'invited'")->fetchColumn() === 0);
ck('F: it moves to the member\'s past cycles', in_array($id, array_column(Cycles::forMember($m[1])['past'], 'id'), true) && !in_array($id, array_column(Cycles::forMember($m[1])['mine'], 'id'), true));
ck('F: a closed cycle takes no members, activities or changes', Cycles::join($m[5], $id)['code'] === 'not_found' && Cycles::addActivity($id, ['kind' => 'progress', 'title' => 'Late note'], 0, $actor)['code'] === 'closed' && Cycles::update($id, ['purpose' => 'Something else entirely'], $actor)['code'] === 'closed');
ck('F: and no longer sets the alignment focus', Alignment::focusOf($m[1])[0] === 'technology' && Alignment::focusOf($m[1])[1] === 'goals');
$sum = Cycles::summary();
ck('F: the dashboard counts', $sum['by_status']['closed'] >= 1 && isset($sum['open'], $sum['members']));

/* ── G: wiring ───────────────────────────────────────────────────────── */
$api = (string) file_get_contents(AV_ROOT . '/admin/api.php');
ck('G: the Studio actions are management-only', (bool) preg_match("/\\\$managementOnly\s*=\s*\[[^;]*'cycle_list', 'cycle_create', 'cycle_update', 'cycle_coordinator', 'cycle_invite', 'cycle_close', 'cycle_activity'/", $api));
ck('G: the Studio passes the signed-in admin\'s own member id for the own-record check', str_contains($api, 'Cycles::create((array) $body, $cyActor, $cySelf)') && str_contains($api, 'Cycles::setCoordinator($cyId, (int) ($body[\'user_id\'] ?? 0), $cyActor, $cySelf)'));
$ep = (string) file_get_contents(AV_ROOT . '/portal/cycles.php');
ck('G: the portal endpoint is members-only, CSRF-checked, and acts as the signed-in member', str_contains($ep, 'LmsAuth::isOrgMember') && str_contains($ep, "av_require_write(\$uid, 'cycles'") && str_contains($ep, 'Cycles::join($uid, $id)') && str_contains($ep, 'Cycles::addActivity($id, (array) $body, $uid)'));
ck('G: the portal has My cycles', isset(PortalNav::SECTIONS['cycles']) && is_file(AV_ROOT . '/portal/views/cycles.php') && str_contains((string) file_get_contents(AV_ROOT . '/portal/index.php'), '/portal/cycles.js'));
ck('G: the Studio has the screen', str_contains((string) file_get_contents(AV_ROOT . '/lib/StudioSections.php'), "'id' => 'cycles'") && str_contains((string) file_get_contents(AV_ROOT . '/admin/index.php'), 'id="cyclesView"'));

/* Clean up. */
foreach ([$id, $fid] as $c) foreach (['cycle_members', 'cycle_activities'] as $t) $db->prepare("DELETE FROM $t WHERE cycle_id = ?")->execute([$c]);
$db->prepare('DELETE FROM cycles WHERE id IN (?, ?)')->execute([$id, $fid]);
foreach (array_merge([$staff, $co, $other], array_values($m)) as $u) {
    foreach (['aspirations', 'user_notifications', 'user_prefs', 'cycle_members'] as $t) { try { $db->prepare("DELETE FROM $t WHERE user_id = ?")->execute([$u]); } catch (Throwable $e) {} }
    $db->prepare('DELETE FROM lms_users WHERE id = ?')->execute([$u]);
}
