<?php
/**
 * tests/solesuperadmin.test.php — the only Super Admin acts alone (ADR 0068).
 *
 * With one Super Admin there is nobody to give a "second person" decision to, so every such
 * rule gives way for them: adding and deciding a project they are on, a money waiver above
 * NgvLedger::HOLD_ABOVE, approving their own broadcast. The moment a second Super Admin
 * exists, every rule holds again. Run via tests/run.php (provides ck()).
 *
 * ADR 0153 widened it to every "somebody else must…" refusal (AdminRoles::solo / alone): the
 * only Super Admin decides their own request, acts on their own account and record, decides a
 * case they proposed and counts their own attendance — each written to the audit trail as done
 * alone. An ordinary admin, and either of two Super Admins, is still refused; and nobody, the
 * only Super Admin included, changes their own role.
 */
declare(strict_types=1);

$pdo = Database::pdo();
AdminRoles::ensure(); Notifications::ensure(); WorkProjects::ensure(); ProjectActivity::ensure(); PublicProjects::ensure();
Approvals::ensure(); MemberStatus::ensure(); MeetingDiary::ensure(); OfflinePayments::ensure(); MemberRoster::ensure();
if (class_exists('Sanctions')) Sanctions::ensure();
(new ReflectionMethod('AdminAudit', 'ensure'))->invoke(null);
$sfx = bin2hex(random_bytes(4));
$dom = AdminRoles::domain();
$user = static function (string $name, string $email) use ($pdo): int {
    $pdo->prepare("INSERT INTO lms_users (name, email, password_hash, role, status, created_at, email_verified) VALUES (?,?,'x','member','active',?,1)")->execute([$name, $email, gmdate('Y-m-d H:i:s')]);
    return (int) $pdo->lastInsertId();
};
$saEmail = "sole.$sfx@$dom"; $twoEmail = "second.$sfx@$dom";
$sa = $user("Sole Admin $sfx", $saEmail); $two = $user("Second Admin $sfx", $twoEmail);
$admEmail = "plainadmin.$sfx@$dom"; $adm = $user("Plain Admin $sfx", $admEmail);
$pdo->prepare("INSERT INTO admin_users (email, role, added_by, created_at) VALUES (?, 'admin', 'test', ?)")->execute([$admEmail, gmdate('Y-m-d H:i:s')]);
$saRow = ['id' => $sa, 'email' => $saEmail, 'role' => 'member', 'status' => 'active', 'name' => "Sole Admin $sfx"];
$admRow = ['id' => $adm, 'email' => $admEmail, 'role' => 'member', 'status' => 'active', 'name' => "Plain Admin $sfx"];
/* How many "done alone" lines the audit trail holds for this person (ADR 0153). */
$aloneLines = static function (string $actor, string $like = '') use ($pdo): int {
    $st = $pdo->prepare("SELECT COUNT(*) FROM lms_audit WHERE action = 'alone' AND actor = ? AND detail LIKE ?");
    $st->execute([$actor, '[alone: only Super Admin]%' . $like . '%']);
    return (int) $st->fetchColumn();
};
$run = static fn(string $op, array $args, string $actor, array $ctx): array => ['ok' => true, 'summary' => 'ran'];
$ngvOk = class_exists('NgvDb') && class_exists('NgvLedger');
$participant = static function (int $m) use ($pdo): void {
    NgvDb::pdo()->prepare("INSERT INTO ngv_participants (member_id, name, email, status, start_date, created_at, updated_at) VALUES (?, ?, ?, 'active', '2026-01-05', '2026-01-05', '2026-01-05')")->execute([$m, "P$m", "p$m@example.org"]);
};
/* The six acts the test proves, each as one call: [ok, code]. */
$acts = [];
$acts['approval'] = static function (string $email, int $uid, string $tag) use ($run, $sfx): array {
    $h = Approvals::hold('roster_import_undo', ['run_id' => random_int(1, 1 << 30), 'tag' => $tag], "Undo an import ($tag $sfx)", $email, 'superadmin', $uid, '');
    $r = Approvals::decide((int) ($h['approval_id'] ?? 0), 'approve', '', $email, $run);
    return [!empty($r['ok']) && ($r['status'] ?? '') === 'approved', (string) ($r['code'] ?? '')];
};
$acts['ledger'] = static function (string $email, int $uid, string $tag) use ($ngvOk, $participant): array {
    if (!$ngvOk) return [false, 'no_ngv'];
    if (!NgvMember::participant($uid)) $participant($uid);
    NgvLedger::charge($uid, 'adjustment', 3000, '', 'Kit ' . $tag, 0);
    $r = NgvLedger::staffForgive($uid, 'waiver', 'other', 1000, 'Own account, ' . $tag, $uid);
    return [!empty($r['ok']) && empty($r['held']), (string) ($r['code'] ?? '')];
};
$acts['record'] = static function (string $email, int $uid, string $tag): array {
    $r = MemberRoster::update($uid, ['notes' => 'Own note ' . $tag], $email, ['studio_role' => 'superadmin', 'self_id' => $uid]);
    return [!empty($r['ok']), (string) ($r['code'] ?? '')];
};
$acts['status'] = static function (string $email, int $uid, string $tag): array {
    $on = MemberStatus::of($uid) !== 'alumni';
    $r = MemberStatus::setAlumni($uid, $on, 'Own status, ' . $tag, $email, $uid);
    return [!empty($r['ok']) && empty($r['unchanged']), (string) ($r['code'] ?? '')];
};
$acts['payment'] = static function (string $email, int $uid, string $tag): array {
    $r = OfflinePayments::grantException($uid, 'dues', 'No card on me this month; paying at the office (' . $tag . ').', $email, 'superadmin');
    return [!empty($r['ok']) && empty($r['unchanged']), (string) ($r['code'] ?? '')];
};
$acts['diary'] = static function (array $row, string $tag) use ($sfx): array {
    $d = MeetingDiary::post($row, ['title' => "Management meeting $tag $sfx", 'date' => '2025-05-06', 'start_time' => '10:00', 'summary' => "We met ($tag)."]);
    if (empty($d['ok'])) return [false, 'post'];
    $r = MeetingDiary::attend($row, (int) $d['id'], [['email' => (string) $row['email']]]);
    $mine = array_values(array_filter($r['matched'] ?? [], static fn($m) => (int) $m['member_id'] === (int) $row['id']))[0] ?? null;
    return [$mine !== null && $mine['counted'] === true, $mine && isset($mine['note']) ? 'own' : ''];
};
$acts['sanction'] = static function (array $row, int $subject, string $tag): array {
    if (!class_exists('Sanctions')) return [false, 'no_sanctions'];
    $c = Sanctions::propose('probation', $subject, 'Seen late at the gate on three days running this month (' . $tag . ').', (int) $row['id'], ['payload' => ['until' => '']]);
    if (empty($c['ok'])) return [false, 'propose'];
    $r = Sanctions::decide((int) $c['id'], $row, 'reject', 'Not enough to go on (' . $tag . ').');
    return [!empty($r['ok']), (string) ($r['code'] ?? '')];
};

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
        $before = $aloneLines($saEmail, 'own NGV account');
        [$ok] = $acts['ledger']($saEmail, $sa, 'sole');
        ck('sole: they waive on their own NGV account (ADR 0153), and the trail says it was done alone', $ok && $aloneLines($saEmail, 'own NGV account') === $before + 1);
    }

    /* Broadcasts: they approve what they wrote. */
    $l = EngageLists::save(0, ['name' => "Sole list $sfx", 'include' => [$two]], $saEmail);
    $b = EngageBroadcasts::save(0, ['title' => 'Hello', 'body' => 'The summit is coming soon, and we hope to see you there.', 'list_id' => (int) ($l['list']['id'] ?? 0), 'send_on' => '2027-01-20'], $saEmail);
    $bid = (int) ($b['id'] ?? ($b['broadcast']['id'] ?? 0));
    ck('sole: they approve a broadcast they wrote', $bid > 0 && !empty(EngageBroadcasts::approve($bid, $saEmail)['ok']));

    /* ADR 0153: every other "somebody else must…" refusal gives way too, each recorded as done alone. */
    ck('helper: solo() knows them by email, by account and in a held act\'s actor', AdminRoles::solo($saEmail) && AdminRoles::solo($sa) && AdminRoles::solo((string) $sa)
       && AdminRoles::solo("$saEmail (approved by $saEmail)") && !AdminRoles::solo("$admEmail (approved by $saEmail)") && !AdminRoles::solo('superadmin (token)') && !AdminRoles::solo($admEmail) && !AdminRoles::solo($adm));
    $b0 = $aloneLines($saEmail, 'their own request');
    [$ok] = $acts['approval']($saEmail, $sa, 'sole');
    ck('sole: they decide their own held request, recorded as alone', $ok && $aloneLines($saEmail, 'their own request') === $b0 + 1);
    $b0 = $aloneLines($saEmail, 'Changed their own notes');
    [$ok] = $acts['record']($saEmail, $sa, 'sole');
    ck('sole: they change the notes on their own member record, recorded as alone', $ok && $aloneLines($saEmail, 'Changed their own notes') === $b0 + 1);
    $b0 = $aloneLines($saEmail, 'themselves alumni');
    [$ok] = $acts['status']($saEmail, $sa, 'sole');
    ck('sole: they change their own membership status, recorded as alone', $ok && $aloneLines($saEmail, 'themselves alumni') === $b0 + 1);
    $b0 = $aloneLines($saEmail, 'Opened offline payment');
    [$ok] = $acts['payment']($saEmail, $sa, 'sole');
    ck('sole: they open offline payment on their own account, recorded as alone', $ok && $aloneLines($saEmail, 'Opened offline payment') === $b0 + 1);
    $b0 = $aloneLines($saEmail, 'their own attendance');
    [$ok] = $acts['diary']($saRow, 'sole');
    ck('sole: their own meeting attendance counts at once, recorded as alone', $ok && $aloneLines($saEmail, 'their own attendance') === $b0 + 1);
    $subject = $user("Late One $sfx", "late.$sfx@example.org");
    $b0 = $aloneLines($saEmail, 'You proposed this');
    [$ok] = $acts['sanction']($saRow, $subject, 'sole');
    ck('sole: they decide a sanction case they proposed, recorded as alone', $ok && $aloneLines($saEmail, 'You proposed this') === $b0 + 1);
    ck('sole: the compliance screen no longer bars them from a case they proposed', class_exists('Sanctions') && Sanctions::conflict(['subject_id' => $subject, 'proposed_by' => $sa, 'excluded' => '', 'decided_by' => 0], $sa) === '');

    /* Kept: nobody changes their own role or access, the only Super Admin included — a slip locks the organisation out. */
    ck('kept: the only Super Admin cannot change their own admin role', (AdminRoles::grant($saEmail, 'admin', $saEmail)['code'] ?? '') === 'own_account' && AdminRoles::roleForEmail($saEmail) === 'superadmin');
    ck('kept: nor remove themselves from the team', (AdminRoles::revoke($saEmail, $saEmail)['code'] ?? '') === 'own_account' && AdminRoles::roleForEmail($saEmail) === 'superadmin');
    ck('kept: nor change their own account role or status at the member desk', (MemberRoster::update($sa, ['status' => 'suspended'], $saEmail, ['studio_role' => 'superadmin', 'self_id' => $sa])['code'] ?? '') === 'own_account'
       && (MemberRoster::update($sa, ['role' => 'instructor'], $saEmail, ['studio_role' => 'superadmin', 'self_id' => $sa])['code'] ?? '') === 'own_account');

    /* An ordinary admin, with the only Super Admin still in place: every refusal still holds, and nothing is written as alone. */
    $a0 = (int) $pdo->query("SELECT COUNT(*) FROM lms_audit WHERE action = 'alone'")->fetchColumn();
    ck('admin: an ordinary admin cannot decide their own request', ($acts['approval']($admEmail, $adm, 'admin')[1]) === 'own_request');
    if ($ngvOk) ck('admin: nor waive on their own NGV account', ($acts['ledger']($admEmail, $adm, 'admin')[1]) === 'own_account');
    ck('admin: nor change their own member record', ($acts['record']($admEmail, $adm, 'admin')[1]) === 'own_account');
    ck('admin: nor their own membership status', ($acts['status']($admEmail, $adm, 'admin')[1]) === 'own_record');
    ck('admin: nor open offline payment on their own account', ($acts['payment']($admEmail, $adm, 'admin')[1]) === 'own_account');
    $d = $acts['diary']($admRow, 'admin');
    ck('admin: nor count their own attendance', !$d[0] && $d[1] === 'own');
    ck('admin: none of that is written as done alone', (int) $pdo->query("SELECT COUNT(*) FROM lms_audit WHERE action = 'alone'")->fetchColumn() === $a0);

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

    /* ADR 0153, both ways: with a second Super Admin the same acts are refused again, and nothing is written as alone. */
    $a0 = (int) $pdo->query("SELECT COUNT(*) FROM lms_audit WHERE action = 'alone'")->fetchColumn();
    ck('two: solo() is false for both', !AdminRoles::solo($saEmail) && !AdminRoles::solo($sa) && !AdminRoles::solo($twoEmail) && !AdminRoles::alone($saEmail, 'test', 'x'));
    ck('two: they cannot decide their own request', ($acts['approval']($saEmail, $sa, 'two')[1]) === 'own_request');
    if ($ngvOk) ck('two: nor waive on their own NGV account', ($acts['ledger']($saEmail, $sa, 'two')[1]) === 'own_account');
    ck('two: nor change their own member record', ($acts['record']($saEmail, $sa, 'two')[1]) === 'own_account');
    ck('two: nor their own membership status', ($acts['status']($saEmail, $sa, 'two')[1]) === 'own_record');
    ck('two: nor open offline payment on their own account', ($acts['payment']($saEmail, $sa, 'two')[1]) === 'own_account');
    $d = $acts['diary']($saRow, 'two');
    ck('two: nor count their own attendance', !$d[0] && $d[1] === 'own');
    if (class_exists('Sanctions')) {
        ck('two: nor decide a sanction case they proposed', ($acts['sanction']($saRow, $subject, 'two')[1]) === 'conflict');
        ck('two: and the compliance screen bars them again', Sanctions::conflict(['subject_id' => $subject, 'proposed_by' => $sa, 'excluded' => '', 'decided_by' => 0], $sa) !== '');
    }
    ck('two: none of that is written as done alone', (int) $pdo->query("SELECT COUNT(*) FROM lms_audit WHERE action = 'alone'")->fetchColumn() === $a0);
} finally {
    $pdo->exec("DELETE FROM admin_users WHERE role = 'superadmin'");
    $pdo->prepare('DELETE FROM admin_users WHERE email = ?')->execute([$admEmail]);
    foreach ($kept as $k) $pdo->prepare('INSERT INTO admin_users (email, role, added_by, created_at) VALUES (?,?,?,?)')->execute([$k['email'], $k['role'], $k['added_by'], $k['created_at']]);
}
