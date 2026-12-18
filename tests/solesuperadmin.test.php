<?php
/**
 * tests/solesuperadmin.test.php — the only Super Admin acts alone (ADR 0068).
 *
 * With one Super Admin there is nobody to give a "second person" decision to, so every such
 * rule gives way for them: adding and deciding a project they are on, a money waiver above
 * NgvLedger::HOLD_ABOVE, approving their own broadcast. The moment a second Super Admin
 * exists, every rule holds again. Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$pdo = Database::pdo();
AdminRoles::ensure(); Notifications::ensure(); WorkProjects::ensure(); ProjectActivity::ensure(); PublicProjects::ensure();
(new ReflectionMethod('AdminAudit', 'ensure'))->invoke(null);
$sfx = bin2hex(random_bytes(4));
$dom = AdminRoles::domain();
$user = static function (string $name, string $email) use ($pdo): int {
    $pdo->prepare("INSERT INTO lms_users (name, email, password_hash, role, status, created_at) VALUES (?,?,'x','member','active',?)")->execute([$name, $email, gmdate('Y-m-d H:i:s')]);
    return (int) $pdo->lastInsertId();
};
$saEmail = "sole.$sfx@$dom"; $twoEmail = "second.$sfx@$dom";
$sa = $user("Sole Admin $sfx", $saEmail); $two = $user("Second Admin $sfx", $twoEmail);

/* The shared test database may hold Super Admins from other files: set them aside, put them back at the end. */
$kept = $pdo->query("SELECT email, role, added_by, created_at FROM admin_users WHERE role = 'superadmin'")->fetchAll(PDO::FETCH_ASSOC);
$pdo->exec("DELETE FROM admin_users WHERE role = 'superadmin'");
$setSA = static function (array $emails) use ($pdo): void {
    $pdo->exec("DELETE FROM admin_users WHERE role = 'superadmin'");
    foreach ($emails as $em) $pdo->prepare("INSERT INTO admin_users (email, role, added_by, created_at) VALUES (?, 'superadmin', 'test', ?)")->execute([$em, gmdate('Y-m-d H:i:s')]);
};
try {
    $setSA([$saEmail]);
    ck('sole: the only Super Admin is recognised, by email and by account', AdminRoles::soleSuperadmin($saEmail) && AdminRoles::soleSuperadmin(strtoupper($saEmail)) && AdminRoles::soleSuperadminId($sa));
    ck('sole: nobody else is', !AdminRoles::soleSuperadmin($twoEmail) && !AdminRoles::soleSuperadmin('') && !AdminRoles::soleSuperadminId(0));

    /* Projects: add one they lead, and publish it. */
    $p = WorkProjects::createFor($pdo, $sa, $sa, ['title' => "Alone project $sfx", 'summary' => 'A project the only Super Admin leads and adds from the Studio, with enough words to be published.', 'kind' => 'solo']);
    $pid = (int) ($p['id'] ?? 0);
    ck('sole: the only Super Admin adds a project they lead', !empty($p['ok']) && $pid > 0);
    ck('sole: and is not blocked from deciding it', PublicProjects::own($pdo, $pid, $saEmail) && !PublicProjects::ownBlocks($pdo, $pid, $saEmail));

    /* Money: above HOLD_ABOVE applies at once. */
    $ngvOk = class_exists('NgvDb') && class_exists('NgvLedger');
    if ($ngvOk) {
        $m = $user("Owing $sfx", "owing.$sfx@example.org");
        NgvDb::pdo()->prepare("INSERT INTO ngv_participants (member_id, name, email, status, start_date, created_at, updated_at) VALUES (?, ?, ?, 'active', '2026-01-05', '2026-01-05', '2026-01-05')")->execute([$m, "P$m", "p$m@example.org"]);
        NgvLedger::charge($m, 'adjustment', 20000, '', 'Replacement kit', $two);
        $w = NgvLedger::staffForgive($m, 'writeoff', 'other', 9000, 'Left the programme; we are not carrying it.', $sa);
        ck('sole: a waiver above the hold limit applies at once, not held', !empty($w['ok']) && empty($w['held']) && (int) NgvLedger::balance($m)['payable'] === 11000);
        ck('sole: still nobody waives their own account', (NgvLedger::staffForgive($sa, 'waiver', 'other', 100, 'Own account test.', $sa)['code'] ?? '') === 'own_account');
    }

    /* Broadcasts: they approve what they wrote. */
    $l = EngageLists::save(0, ['name' => "Sole list $sfx", 'include' => [$two]], $saEmail);
    $b = EngageBroadcasts::save(0, ['title' => 'Hello', 'body' => 'The summit is coming soon, and we hope to see you there.', 'list_id' => (int) ($l['list']['id'] ?? 0), 'send_on' => '2027-01-20'], $saEmail);
    $bid = (int) ($b['id'] ?? ($b['broadcast']['id'] ?? 0));
    ck('sole: they approve a broadcast they wrote', $bid > 0 && !empty(EngageBroadcasts::approve($bid, $saEmail)['ok']));

    /* A second Super Admin: every rule holds again. */
    $setSA([$saEmail, $twoEmail]);
    ck('two: neither is the only one', !AdminRoles::soleSuperadmin($saEmail) && !AdminRoles::soleSuperadminId($sa));
    ck('two: a project they are on is someone else\'s to decide', PublicProjects::ownBlocks($pdo, $pid, $saEmail)
       && (PublicProjects::decide($pdo, $pid, 'publish', '', $saEmail)['code'] ?? '') === 'own_record');
    ck('two: they cannot add a project they lead from the Studio', (WorkProjects::createFor($pdo, $sa, $sa, ['title' => "Not alone $sfx", 'summary' => 'Another project for the test, long enough to be valid.', 'kind' => 'solo'])['code'] ?? '') === 'own_record');
    if ($ngvOk) {
        $m2 = $user("Owing2 $sfx", "owing2.$sfx@example.org");
        NgvDb::pdo()->prepare("INSERT INTO ngv_participants (member_id, name, email, status, start_date, created_at, updated_at) VALUES (?, ?, ?, 'active', '2026-01-05', '2026-01-05', '2026-01-05')")->execute([$m2, "P$m2", "p$m2@example.org"]);
        NgvLedger::charge($m2, 'adjustment', 20000, '', 'Replacement kit', $two);
        $h = NgvLedger::staffForgive($m2, 'writeoff', 'other', 9000, 'Left the programme; we are not carrying it.', $sa);
        ck('two: above the limit it is held again', !empty($h['held']) && (int) NgvLedger::balance($m2)['payable'] === 20000);
        ck('two: and whoever asked cannot approve it', (NgvLedger::decideHold((int) $h['hold_id'], true, '', $sa)['code'] ?? '') === 'same_person');
    }
    $b2 = EngageBroadcasts::save(0, ['title' => 'Hello again', 'body' => 'The summit is coming soon, and we hope to see you there.', 'list_id' => (int) ($l['list']['id'] ?? 0), 'send_on' => '2027-01-21'], $saEmail);
    $bid2 = (int) ($b2['id'] ?? ($b2['broadcast']['id'] ?? 0));
    ck('two: the writer cannot approve their own broadcast', $bid2 > 0 && empty(EngageBroadcasts::approve($bid2, $saEmail)['ok']));
} finally {
    $pdo->exec("DELETE FROM admin_users WHERE role = 'superadmin'");
    foreach ($kept as $k) $pdo->prepare('INSERT INTO admin_users (email, role, added_by, created_at) VALUES (?,?,?,?)')->execute([$k['email'], $k['role'], $k['added_by'], $k['created_at']]);
}
