<?php
/**
 * tests/onlyadmin.test.php — the only admin is not held for a second admin who does not exist (ADR 0106).
 *
 * An action waits for a second person only when somebody else could approve it. With one
 * admin (an Admin or a Super Admin) it runs at once and the log says it was done alone. The
 * moment a second admin exists, every hold comes back. Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$pdo = Database::pdo();
AdminRoles::ensure(); Approvals::ensure(); Levels::ensure();
(new ReflectionMethod('AdminAudit', 'ensure'))->invoke(null);
$sfx = bin2hex(random_bytes(4));
$dom = AdminRoles::domain();
$aloneEmail = "only.$sfx@$dom"; $secondEmail = "second.$sfx@$dom";
$mk = static fn(string $n, string $e) => (int) MemberRoster::create(['name' => $n, 'email' => $e], 'tester')['id'];
$memberA = $mk("Member A $sfx", "a.$sfx@onlyadmin.test");
$memberB = $mk("Member B $sfx", "b.$sfx@onlyadmin.test");
$aloneUid = $mk("Only Admin $sfx", $aloneEmail);
$aloneLog = static fn() => (int) $pdo->query("SELECT COUNT(*) FROM lms_audit WHERE action = 'approval.alone' AND detail LIKE " . $pdo->quote('%' . $sfx . '%'))->fetchColumn();

/* The shared test database holds admins from other files: set them aside, put them back at the end. */
$keptStudio = $pdo->query('SELECT email, role, caps, centres, added_by, created_at FROM admin_users')->fetchAll(PDO::FETCH_ASSOC);
$keptStaff = array_map('intval', $pdo->query("SELECT id FROM lms_users WHERE role IN ('admin','superadmin')")->fetchAll(PDO::FETCH_COLUMN));
$keptRoles = [];
foreach ($keptStaff as $id) { $s = $pdo->prepare('SELECT role FROM lms_users WHERE id = ?'); $s->execute([$id]); $keptRoles[$id] = (string) $s->fetchColumn(); }
$setTeam = static function (array $team) use ($pdo): void {
    $pdo->exec('DELETE FROM admin_users');
    foreach ($team as $em => $role) $pdo->prepare("INSERT INTO admin_users (email, role, added_by, created_at) VALUES (?, ?, 'test', ?)")->execute([$em, $role, gmdate('Y-m-d H:i:s')]);
};
try {
    if ($keptStaff) $pdo->exec("UPDATE lms_users SET role = 'member' WHERE id IN (" . implode(',', $keptStaff) . ')');

    /* ── One Admin, nobody else ── */
    $setTeam([$aloneEmail => 'admin']);
    ck('only admin: an Admin with nobody else to ask is not held', Approvals::needsFor('admin', $aloneEmail) === null && !Approvals::bound('admin', $aloneEmail));
    $suspend = ['ids' => [$memberA, $memberB], 'action' => 'status', 'value' => ['status' => 'suspended']];
    $before = $aloneLog();
    ck('only admin: suspending members runs now instead of waiting', Approvals::intercept('roster_bulk', $suspend, ['studio_role' => 'admin', 'self_id' => $aloneUid], $aloneEmail) === null);
    ck('only admin: …and the log says it was done alone', $aloneLog() === $before + 1);
    ck('only admin: the money desks count them as alone too', AdminRoles::aloneId($aloneUid));

    /* ── One Super Admin: a level change no longer waits for nobody ── */
    $setTeam([$aloneEmail => 'superadmin']);
    Levels::set($memberA, 'O', 'test');
    $lv = ['id' => $memberA, 'level' => 'B'];
    ck('only admin: the only Super Admin changes a level without a second person who does not exist',
       Approvals::intercept('roster_update', $lv, ['studio_role' => 'superadmin', 'self_id' => $aloneUid], $aloneEmail) === null);

    /* ── A second admin exists: every hold comes back ── */
    $setTeam([$aloneEmail => 'superadmin', $secondEmail => 'admin']);
    $held = Approvals::intercept('roster_update', $lv, ['studio_role' => 'superadmin', 'self_id' => $aloneUid], $aloneEmail);
    ck('two admins: a level change waits for the other admin, even for a Super Admin', ($held['code'] ?? '') === 'approval_pending' && ($held['needs_role'] ?? 'x') === '' && Levels::of($memberA) === 'O');
    $setTeam([$aloneEmail => 'admin', $secondEmail => 'admin']);
    ck('two admins: an Admin waits for the other admin', Approvals::needsFor('admin', $aloneEmail) === '');
    $held2 = Approvals::intercept('roster_bulk', $suspend, ['studio_role' => 'admin', 'self_id' => $aloneUid], $aloneEmail);
    ck('two admins: a suspension is held again', ($held2['code'] ?? '') === 'approval_pending');
    ck('two admins: nobody is alone on the money desks', !AdminRoles::aloneId($aloneUid));
    ck('two admins: the one who asked still cannot approve their own request',
       (Approvals::decide((int) $held2['approval_id'], 'approve', '', $aloneEmail, static fn() => ['ok' => true])['code'] ?? '') === 'own_request');
    $setTeam([$aloneEmail => 'superadmin', $secondEmail => 'admin']);
    ck('two admins: a Super Admin still acts alone on what only another Super Admin may approve', Approvals::needsFor('superadmin', $aloneEmail) === null);
    $setTeam([$aloneEmail => 'admin', "outside.$sfx@example.com" => 'admin', "editor.$sfx@$dom" => 'editor']);
    ck('the rule: an off-domain admin row or an editor is not an approver, so the only real admin is still alone',
       AdminRoles::otherApprovers($aloneEmail) === [] && Approvals::needsFor('admin', $aloneEmail) === null);
    $setTeam([$aloneEmail => 'superadmin', $secondEmail => 'admin']);
    ck('the rule: the approvers are the other admins, never the one asking', AdminRoles::otherApprovers($aloneEmail) === [$secondEmail]);

    /* ── A token sign-in names nobody (ADR 0118): on a one-admin team it is that admin ── */
    $setTeam([$aloneEmail => 'superadmin']);
    ck('token: the only Super Admin signed in with the token is not held for themselves',
       Approvals::needsFor('superadmin', 'superadmin (token)') === null && AdminRoles::otherApprovers('superadmin (token)', 'superadmin') === []);
    $before = $aloneLog();
    ck('token: what they do runs now, and the log says it was done alone',
       Approvals::intercept('roster_bulk', $suspend, ['studio_role' => 'superadmin', 'self_id' => 0], 'superadmin (token)') === null && $aloneLog() === $before + 1);
    $setTeam([$aloneEmail => 'admin', "editor.$sfx@$dom" => 'editor']);
    ck('token: an editor is not a second approver', Approvals::needsFor('admin', 'admin (token)') === null);
    $setTeam([$aloneEmail => 'superadmin', $secondEmail => 'superadmin']);
    ck('token: with two Super Admins a token sign-in is still held for a second person',
       Approvals::needsFor('superadmin', 'superadmin (token)') === 'superadmin' && count(AdminRoles::otherApprovers('superadmin (token)', 'superadmin')) === 2);
    $setTeam([$aloneEmail => 'admin', $secondEmail => 'admin']);
    ck('token: with two Admins an admin token sign-in is still held', Approvals::needsFor('admin', 'admin (token)') === '');
    $setTeam([$secondEmail => 'superadmin']);
    ck('token: a named person off the team is someone else, so the one admin approves', Approvals::needsFor('superadmin', "outsider.$sfx@example.org") === 'superadmin');
} finally {
    $pdo->exec('DELETE FROM admin_users');
    foreach ($keptStudio as $r) $pdo->prepare('INSERT INTO admin_users (email, role, caps, centres, added_by, created_at) VALUES (?,?,?,?,?,?)')
        ->execute([$r['email'], $r['role'], $r['caps'], $r['centres'], $r['added_by'], $r['created_at']]);
    foreach ($keptRoles as $id => $role) $pdo->prepare('UPDATE lms_users SET role = ? WHERE id = ?')->execute([$role, $id]);
}
