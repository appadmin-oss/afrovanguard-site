<?php
/**
 * tests/enforcement28.test.php — management audit, batch L2: who may do what.
 *
 *   • Every admin ran every NGV desk. Now four trusts (desk, attendance, money,
 *     reading), granted per person; the admins already on the team kept theirs.
 *   • An admin may be confined to some centres; money acts outside them refused.
 *   • A read-only auditor sees what an admin sees and changes nothing.
 *   • Months of dues with no money, and lifetime memberships, waited for nobody.
 *   • A Super Admin's sensitive member acts waited for nobody.
 *
 * Behaviour, plus route checks. Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$e28 = Database::pdo();
AdminRoles::ensure(); Approvals::ensure(); Membership::ensure(); MemberRoster::ensure();
$dom = AdminRoles::domain();
$saved28 = $e28->query('SELECT * FROM admin_users')->fetchAll(PDO::FETCH_ASSOC);
$e28->exec('DELETE FROM admin_users');
$e28->exec('DELETE FROM av_approvals');
$e28->exec("DELETE FROM member_profiles WHERE user_id IN (SELECT id FROM lms_users WHERE email LIKE '%28@" . $dom . "' OR email LIKE '%@e28.test')");
$e28->exec("DELETE FROM memberships WHERE user_id IN (SELECT id FROM lms_users WHERE email LIKE '%28@" . $dom . "' OR email LIKE '%@e28.test')");
$e28->exec("DELETE FROM lms_users WHERE email LIKE '%28@" . $dom . "' OR email LIKE '%@e28.test'");

$mk = static fn(string $n, string $e) => (int) MemberRoster::create(['name' => $n, 'email' => $e], 'tester')['id'];
$SA = 'sade28@' . $dom; $SB = 'sola28@' . $dom; $AD = 'ade28@' . $dom; $AU = 'audu28@' . $dom; $AN = 'ngozi28@' . $dom;
$uSA = $mk('Sade Super', $SA); $uSB = $mk('Sola Super', $SB); $uAD = $mk('Ade Admin', $AD); $uAU = $mk('Audu Auditor', $AU); $uAN = $mk('Ngozi New', $AN);
$kid = $mk('Kemi Vanguard', 'kemi@e28.test'); $tobi = $mk('Tobi Vanguard', 'tobi@e28.test');
MemberRoster::update($kid, ['centre' => 'Yaba'], 'tester');
MemberRoster::update($tobi, ['centre' => 'Ikeja'], 'tester');

/* Sign in as a member who holds a Studio role, factor passed. */
$reset = static function (): void {
    $r = new ReflectionClass('LmsAuth');
    foreach (['cache' => null, 'checked' => false] as $k => $v) { $p = $r->getProperty($k); $p->setAccessible(true); $p->setValue(null, $v); }
};
$as = static function (?int $uid, string $role) use ($e28, $reset): void {
    unset($_COOKIE[AV_ADMIN_COOKIE], $_COOKIE[LmsAuth::COOKIE]);
    if ($uid) {
        $tok = bin2hex(random_bytes(20));
        $e28->prepare('INSERT INTO lms_sessions (token_hash, user_id, ip, ua, expires_at) VALUES (?,?,?,?,?)')
            ->execute([hash('sha256', $tok), $uid, '', '', gmdate('Y-m-d H:i:s', time() + 3600)]);
        $_COOKIE[LmsAuth::COOKIE] = $tok;
    }
    $reset();
    if ($role !== '') $_COOKIE[AV_ADMIN_COOKIE] = av_admin_cookie_value(time() + 3600, 'n28', $role, 'm', av_secret(), true);
};

/* ── The trusts, and the admins who kept theirs ─────────────────────── */
ck('L2 P28: four NGV trusts exist, beside money', array_diff(['ngv_desk', 'ngv_attendance', 'ngv_money', 'ngv_reading'], array_keys(AdminRoles::CAPS)) === []);
AdminRoles::add($SA, 'superadmin', 'seed');
AdminRoles::add($AD, 'admin', 'seed');
$e28->prepare("DELETE FROM admin_meta WHERE k = 'ngv_caps_granted'")->execute();
$rr = new ReflectionClass('AdminRoles'); $rp = $rr->getProperty('ready'); $rp->setAccessible(true); $rp->setValue(null, false);
AdminRoles::ensure();
ck('L2 P28: an admin on the team when the trusts arrived keeps every NGV desk', array_diff(AdminRoles::NGV_CAPS, AdminRoles::capsForEmail($AD)) === []);
AdminRoles::add($AN, 'admin', 'seed');
$rp->setValue(null, false); AdminRoles::ensure();
ck('L2 P28: …once: an admin added after holds none until granted', AdminRoles::capsForEmail($AN) === []);
AdminRoles::setCaps($AD, ['ngv_attendance']);
$rp->setValue(null, false); AdminRoles::ensure();
ck('L2 P28: …and a trust withdrawn stays withdrawn', AdminRoles::capsForEmail($AD) === ['ngv_attendance']);

/* ── Each action asks for its own trust ─────────────────────────────── */
$as($uAD, 'admin');
ck('L2 P28: (signed in as the admin)', av_admin_role() === 'admin' && AdminRoles::email() === $AD);
ck('L2 P28: the register is theirs', NgvAccess::mayAct('attendance', 'correct') && NgvAccess::refusal('attendance', 'excuse_day') === null);
$no = NgvAccess::refusal('members', 'waive');
ck('L2 P28: a waiver is not — and the refusal names the trust', !NgvAccess::mayAct('members', 'waive') && ($no['code'] ?? '') === 'ngv_cap' && ($no['cap'] ?? '') === 'ngv_money' && str_contains($no['error'], 'NGV money'));
ck('L2 P28: nor the desk, nor the reading', !NgvAccess::mayAct('desk', 'complete') && !NgvAccess::mayAct('books', 'save') && !NgvAccess::mayAct('fines', 'issue'));
ck('L2 P28: an action nobody listed is a Super Admin\'s', (NgvAccess::refusal('members', 'brand_new_button')['code'] ?? '') === 'superadmin_only');
ck('L2 P28: reviewing reading needs the reading trust (or the review grant itself)', !NgvReading::canReview($uAD));
AdminRoles::setCaps($AD, ['ngv_attendance', 'ngv_reading']);
ck('L2 P28: …granted, they review', NgvReading::canReview($uAD) && NgvAccess::mayAct('reading-review', 'book_review'));
$as($uSA, 'superadmin');
ck('L2 P28: a Super Admin holds every desk', NgvAccess::mayAct('members', 'waive') && NgvAccess::mayAct('desk', 'complete') && NgvAccess::mayAct('members', 'brand_new_button'));
$as($uAN, 'admin');
ck('L2 P28: the new admin can open the pages but run nothing', NgvAccess::canView() && !NgvAccess::mayAct('attendance', 'correct'));

/* ── Every button on every NGV page is listed, and nothing listed is invented ── */
$unmapped = []; $ghost = [];
foreach (array_keys(NgvAccess::MAP) as $pg) {
    $src = (string) file_get_contents(AV_ROOT . "/academy/ngv/$pg.php");
    preg_match_all("/\\\$act === '([a-z_]+)'/", $src, $m1);
    preg_match_all("/\\\$_POST\\['action'\\] \\?\\? ''\\) === '([a-z_]+)'/", $src, $m2);
    $acts = array_unique(array_merge($m1[1], $m2[1]));
    foreach ($acts as $a) if ($a !== '__refused' && NgvAccess::capFor($pg, $a) === '') $unmapped[] = "$pg:$a";
    foreach (array_keys(NgvAccess::MAP[$pg]) as $a) if (!in_array($a, $acts, true)) $ghost[] = "$pg:$a";
    $gated = $pg === 'desk' ? str_contains($src, "NgvAccess::refusal('desk', \$act)") : ($pg === 'reading-review' ? true : substr_count($src, "NgvAccess::require('$pg'") === 2);
    if (!$gated) $unmapped[] = "$pg:(not gated)";
}
ck('L2 P28: every NGV page action needs a named trust' . ($unmapped ? ' — ' . implode(', ', $unmapped) : ''), $unmapped === []);
ck('L2 P28: every listed action is a real button' . ($ghost ? ' — ' . implode(', ', $ghost) : ''), $ghost === []);
$rv = (string) file_get_contents(AV_ROOT . '/academy/ngv/reading-review.php');
ck('L2 P28: the review desk is gated by canReview, which asks for the trust', str_contains($rv, 'NgvReading::canReview($uid)'));

/* ── Centre scope ───────────────────────────────────────────────────── */
ck('L2 P28: a Super Admin is never confined', (AdminRoles::setCentres($SA, ['Ikeja'])['code'] ?? '') === 'superadmin');
AdminRoles::setCentres($AD, ['Ikeja']);
ck('L2 P28: an admin confined to Ikeja cannot move money for a Yaba participant', str_contains(NgvLedger::selfDealing($kid, $uAD, 'x'), 'Yaba'));
ck('L2 P28: …but can for an Ikeja one', NgvLedger::selfDealing($tobi, $uAD, 'x') === '');
ck('L2 P28: an unconfined admin acts everywhere; the system (uid 0) always may', NgvLedger::selfDealing($kid, $uAN, 'x') === '' && NgvLedger::selfDealing($kid, 0, 'x') === '');
ck('L2 P28: their own account is still refused first', str_contains(NgvLedger::selfDealing($uAD, $uAD, 'x'), 'own account'));

/* ── The auditor ────────────────────────────────────────────────────── */
AdminRoles::add($AU, 'auditor', 'seed');
ck('L2 P28: an auditor is a role, below an editor', AdminRoles::roleForEmail($AU) === 'auditor' && AdminRoles::RANK['auditor'] < AdminRoles::RANK['editor']);
ck('L2 P28: an auditor holds no trust, and none can be granted', (AdminRoles::setCaps($AU, ['money'])['code'] ?? '') === 'auditor');
$as($uAU, 'auditor');
ck('L2 P28: (signed in as the auditor)', av_admin_role() === 'auditor');
ck('L2 P28: they see the NGV pages', NgvAccess::canView());
ck('L2 P28: …and run nothing on them, told why', (NgvAccess::refusal('attendance', 'correct')['code'] ?? '') === 'read_only' && !AdminRoles::hasCap('money') && !AdminRoles::can('editor'));
$boot = (string) file_get_contents(AV_ROOT . '/lib/bootstrap.php');
$api = (string) file_get_contents(AV_ROOT . '/admin/api.php');
ck('L2 P28: every admin endpoint refuses an auditor\'s writes at require_admin', str_contains($boot, "av_admin_role() === 'auditor' && !in_array(\$_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)"));
ck('L2 P28: …and the Studio refuses them again by name', str_contains($api, "if (\$role === 'auditor' && (\$writing || \$method !== 'GET'))"));
$hz = Approvals::hold('dues_grant', ['user_id' => $kid], 'probe', $AD, 'admin');
ck('L2 P28: an auditor cannot decide a request, nor is offered it', (Approvals::decide((int) $hz['approval_id'], 'approve', '', $AU, static fn() => ['ok' => true])['code'] ?? '') === 'not_approver'
   && !array_filter(Approvals::list('pending', $AU)['approvals'], static fn($x) => !empty($x['can_decide'])));
Approvals::withdraw((int) $hz['approval_id'], $AD);
/* A trust written into the row by hand still grants an auditor nothing. */
$e28->prepare('UPDATE admin_users SET caps = ? WHERE email = ?')->execute(['money,ngv_attendance', $AU]);
ck('L2 P28: an auditor with trusts forced into their row still holds none', !AdminRoles::hasCap('money') && !NgvAccess::mayAct('attendance', 'correct'));
/* …nor an editor: the NGV desks are an admin's. */
$ED = 'edet28@' . $dom; $uED = $mk('Edet Editor', $ED);
AdminRoles::add($ED, 'editor', 'seed');
$e28->prepare('UPDATE admin_users SET caps = ? WHERE email = ?')->execute(['ngv_attendance', $ED]);
$as($uED, 'editor');
ck('L2 P28: an editor runs no NGV desk, whatever their row says', av_admin_role() === 'editor' && !NgvAccess::mayAct('attendance', 'correct') && !NgvAccess::canView());
$as(null, '');

/* ── A gift of dues waits for a second person ───────────────────────── */
$run = static function (string $op, array $args, string $actor, array $ctx): array {
    if ($op === 'roster_bulk') return MemberRoster::bulk((array) ($args['ids'] ?? []), (string) ($args['action'] ?? ''), (array) ($args['value'] ?? []), $actor, $ctx);
    return Approvals::runHeld($op, $args, $actor, $ctx);
};
ck('L2 P28: an admin\'s acts wait for any other admin', Approvals::needsFor('admin', $AD) === '');
ck('L2 P28: a sole Super Admin acts alone', Approvals::needsFor('superadmin', $SA) === null);
AdminRoles::add($SB, 'superadmin', 'seed');
ck('L2 P28: with a second Super Admin, a Super Admin waits for that one', Approvals::needsFor('superadmin', $SA) === 'superadmin');
ck('L2 P28: an editor or an auditor is not bound — they cannot reach these acts at all', Approvals::needsFor('editor', 'x') === null && Approvals::needsFor('auditor', 'x') === null);
ck('L2 P28: a waiver with no reason or method is refused before it is queued',
   (Membership::heldGrantSummary(['user_id' => $kid, 'do' => 'grant', 'months' => 3, 'method' => '', 'note' => ''])['code'] ?? '') === 'reason_required'
   && (Membership::heldGrantSummary(['user_id' => $kid, 'do' => 'lifetime', 'note' => ''])['code'] ?? '') === 'reason_required');
$args = ['user_id' => $kid, 'do' => 'grant', 'months' => 3, 'method' => 'waiver', 'note' => 'Hardship'];
$sum = Membership::heldGrantSummary($args);
ck('L2 P28: the request names the member, the months and the reason', !empty($sum['ok']) && str_contains($sum['summary'], 'Kemi Vanguard') && str_contains($sum['summary'], '3 months') && str_contains($sum['summary'], 'Hardship'));
$h = Approvals::hold('dues_grant', $args, $sum['summary'], $AD, 'admin', $uAD, '');
ck('L2 P28: held, nothing given yet', !empty($h['held']) && Membership::live($kid) === null);
ck('L2 P28: the member cannot approve a gift to themselves', (Membership::runHeldGrant($args, $AD . ' (approved by kemi@e28.test)')['code'] ?? '') === 'own_account' && Membership::live($kid) === null);
$ok = Approvals::decide((int) $h['approval_id'], 'approve', '', $SA, $run);
ck('L2 P28: approved by somebody else, the months are given, as the requester and approver', ($ok['status'] ?? '') === 'approved' && Membership::live($kid) !== null
   && str_contains((string) Membership::live($kid)['granted_by'], '(approved by ' . $SA . ')'));
$lt = Approvals::hold('dues_grant', ['user_id' => $tobi, 'do' => 'lifetime', 'note' => 'Founder'], 'lifetime', $SA, 'superadmin', $uSA, 'superadmin');
ck('L2 P28: a Super Admin\'s lifetime grant waits for another Super Admin, not an admin', (Approvals::decide((int) $lt['approval_id'], 'approve', '', $AD, $run)['code'] ?? '') === 'superadmin_only');
Approvals::decide((int) $lt['approval_id'], 'approve', '', $SB, $run);
ck('L2 P28: …who approves it, and it never expires', ($l = Membership::live($tobi)) !== null && $l['expires_at'] === null);
ck('L2 P28: the Studio route holds a waiver and a lifetime grant before running them',
   str_contains($api, "if (\$do === 'lifetime' || (\$do === 'grant' && (int) (\$body['amount_ngn'] ?? 0) === 0))")
   && str_contains($api, "Approvals::hold('dues_grant', \$args"));
$bulk = Approvals::intercept('roster_bulk', ['ids' => [$kid, $tobi], 'action' => 'membership_grant', 'value' => ['months' => 2, 'method' => 'waiver', 'note' => 'Promo']], ['studio_role' => 'admin', 'self_id' => $uAD], $AD);
ck('L2 P28: a bulk grant of unpaid months waits too, naming who', ($bulk['code'] ?? '') === 'approval_pending' && str_contains($bulk['summary'], '2 months') && str_contains($bulk['summary'], 'Tobi Vanguard'));

/* ── Super Admins are bound on the member desk ──────────────────────── */
$sus = Approvals::intercept('roster_update', ['id' => $tobi, 'status' => 'suspended'], ['studio_role' => 'superadmin', 'self_id' => $uSA], $SA);
ck('L2 P28: a Super Admin suspending a member waits for another Super Admin', ($sus['code'] ?? '') === 'approval_pending' && ($sus['needs_role'] ?? '') === 'superadmin'
   && (string) MemberRoster::get($tobi)['status'] === 'active');
ck('L2 P28: …an admin cannot decide it', (Approvals::decide((int) $sus['approval_id'], 'approve', '', $AD, $run)['code'] ?? '') === 'superadmin_only');
$e28->exec("DELETE FROM admin_users WHERE email = '" . $SB . "'");
ck('L2 P28: alone again, a Super Admin acts at once', Approvals::intercept('roster_update', ['id' => $tobi, 'status' => 'suspended'], ['studio_role' => 'superadmin', 'self_id' => $uSA], $SA) === null);

/* ── The Team screen ────────────────────────────────────────────────── */
$js = (string) file_get_contents(AV_ROOT . '/admin/app.js');
preg_match('/var CAP_LABELS = \{([^}]*)\}/', $js, $cm);
preg_match_all('/([a-z_]+):/', $cm[1] ?? '', $ck);
ck('L2 P28: the Team screen offers every trust the server knows, and no other', ($k = $ck[1]) && !array_diff($k, array_keys(AdminRoles::CAPS)) && !array_diff(array_keys(AdminRoles::CAPS), $k));
ck('L2 P28: ticking one trust sends the person\'s whole set — it used to send only money, wiping the rest', !str_contains($js, "caps: give ? ['money'] : []") && str_contains($js, "post('admin_caps_save', { email: em, caps: all })"));
ck('L2 P28: an auditor can be added from the Team screen, and the Studio shows them what an admin sees',
   str_contains((string) file_get_contents(AV_ROOT . '/admin/index.php'), '<option value="auditor">') && str_contains($js, "currentRole === 'auditor' ? ROLE_RANK.admin"));
ck('L2 P28: confining an admin to centres is a Super Admin\'s act, and recorded', (bool) preg_match("/'admin_caps_save', 'admin_centres_save'/", $api) && str_contains($api, "AdminAudit::log('admins', 'admin_centres'"));

/* ── Put things back ────────────────────────────────────────────────── */
$as(null, '');
unset($_COOKIE[AV_ADMIN_COOKIE], $_COOKIE[LmsAuth::COOKIE]); $reset();
$e28->exec('DELETE FROM av_approvals');
$e28->exec('DELETE FROM admin_users');
foreach ($saved28 as $r) $e28->prepare('INSERT INTO admin_users (' . implode(',', array_keys($r)) . ') VALUES (' . implode(',', array_fill(0, count($r), '?')) . ')')->execute(array_values($r));
