<?php
/**
 * tests/accessreview.test.php — audit L6, finding 13: last used, dormant
 * admins, no recent second factor, orphan Super Admins, the quarterly
 * attestation, and cover while away.
 *
 * Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$ar = Database::pdo();
AccessReview::ensure(); AdminRoles::ensure(); AdminMfa::ensure(); Notifications::ensure(); QueueOwners::ensure(); MemberRequests::ensure();
$ar->exec('DELETE FROM admin_last_seen'); $ar->exec('DELETE FROM access_reviews'); $ar->exec('DELETE FROM admin_away');
$ar->exec('DELETE FROM admin_users'); $ar->exec('DELETE FROM queue_owners'); $ar->exec('DELETE FROM av_member_requests');
$aS = bin2hex(random_bytes(3));
$T0 = strtotime('2026-11-20 12:00:00 UTC');
AccessReview::$now = $T0;
$em = static fn(string $n) => 'ar.' . $n . '.' . $aS . '@afrovanguard.org.ng';
$aUser = static function (string $email, string $role, string $status = 'active') use ($ar): int {
    $ar->prepare('INSERT INTO lms_users (name, email, password_hash, role, status) VALUES (?, ?, \'x\', ?, ?)')->execute([$email, $email, $role, $status]);
    return (int) $ar->lastInsertId();
};
$boss = $em('boss'); $boss2 = $em('boss2'); $ghost = $em('ghost'); $ed = $em('editor'); $adm = $em('admin'); $newb = $em('new');
foreach ([[$boss, 'superadmin'], [$boss2, 'superadmin'], [$ghost, 'superadmin'], [$ed, 'editor'], [$adm, 'admin'], [$newb, 'admin']] as [$e, $r]) AdminRoles::add($e, $r, 'test');
$ar->prepare('UPDATE admin_users SET created_at = ?')->execute(['2026-01-01 00:00:00']);
$ar->prepare('UPDATE admin_users SET created_at = ? WHERE email = ?')->execute(['2026-11-15 00:00:00', $newb]);
$bossId = $aUser($boss, 'superadmin'); $boss2Id = $aUser($boss2, 'superadmin'); $aUser($ghost, 'superadmin', 'suspended');
$edId = $aUser($ed, 'editor'); $admId = $aUser($adm, 'admin'); $aUser($newb, 'admin', 'suspended');

/* ── last used ─────────────────────────────────────────────────────────────── */
AccessReview::touch(strtoupper($boss));
ck('access: a Studio request stamps the person (case ignored)', AccessReview::lastUsed($boss) === '2026-11-20 12:00:00');
AccessReview::$now = $T0 + 300; AccessReview::touch($boss);
ck('access: …at most every ten minutes', AccessReview::lastUsed($boss) === '2026-11-20 12:00:00');
AccessReview::$now = $T0 + 601; AccessReview::touch($boss);
ck('access: …and again after ten minutes', AccessReview::lastUsed($boss) === '2026-11-20 12:10:01');
AccessReview::$now = $T0;
AccessReview::touch('');
ck('access: an empty address is not stamped', (int) $ar->query("SELECT COUNT(*) FROM admin_last_seen WHERE email = ''")->fetchColumn() === 0);
$ar->prepare("INSERT INTO lms_audit (actor, action, target, detail, created_at) VALUES (?, 'x', 't', 'd', '2026-11-01 09:00:00')")->execute([strtoupper($ed)]);
$ar->prepare("INSERT INTO lms_audit (actor, action, target, detail, created_at) VALUES (?, 'x', 't', 'd', '2026-09-01 09:00:00')")->execute([$adm]);
ck('access: the activity trail counts as use', AccessReview::lastUsed($ed) === '2026-11-01 09:00:00');
AccessReview::touch($boss2);
$ar->prepare('UPDATE admin_last_seen SET last_at = ? WHERE email = ?')->execute(['2026-08-01 00:00:00', $boss2]);
$ar->prepare("INSERT INTO lms_audit (actor, action, target, detail, created_at) VALUES (?, 'x', 't', 'd', '2026-11-10 09:00:00')")->execute([$boss2]);
ck('access: the later of the two counts', AccessReview::lastUsed($boss2) === '2026-11-10 09:00:00');
ck('access: never used is empty', AccessReview::lastUsed($ghost) === '');

/* ── flags ─────────────────────────────────────────────────────────────────── */
$ar->prepare("INSERT INTO admin_mfa (email, secret, enrolled_at, last_used) VALUES (?, 'S', '2026-01-01', '2026-11-19 08:00:00')")->execute([$boss]);
$ar->prepare("INSERT INTO admin_mfa (email, secret, enrolled_at, last_used) VALUES (?, 'S', '2026-01-01', '2026-09-01 08:00:00')")->execute([$boss2]);
$rep = AccessReview::report();
$by = array_column($rep['rows'], null, 'email');
ck('access: the review is for this quarter', $rep['quarter'] === '2026-Q4' && count($rep['rows']) === 6);
ck('access: used recently is not idle; 81 days is', !$by[$boss]['dormant'] && $by[$adm]['dormant'] && $by[$adm]['days_idle'] === 80);
ck('access: 19 days is not idle', !$by[$ed]['dormant'] && $by[$ed]['days_idle'] === 19);
ck('access: never used and on the team since January is idle; added five days ago is not yet', $by[$ghost]['dormant'] && $by[$ghost]['days_idle'] === null && !$by[$newb]['dormant']);
ck('access: a factor used yesterday is fine; one used 80 days ago, or none, is flagged',
   !$by[$boss]['mfa_stale'] && $by[$boss2]['mfa_stale'] && $by[$ed]['mfa_stale'] && !$by[$ed]['mfa_enrolled'] && $by[$boss]['mfa_enrolled']);
ck('access: a Super Admin whose account is not active cannot sign in; an admin is never called that', $by[$ghost]['orphan'] && !$by[$boss]['orphan'] && !$by[$adm]['orphan'] && !$by[$newb]['orphan']);
ck('access: nobody is attested at the start of a quarter', count(AccessReview::pending()) === 6);

/* ── attestation ───────────────────────────────────────────────────────────── */
ck('access: only a Super Admin confirms', (AccessReview::attest($ed, 'keep', '', $adm)['code'] ?? '') === 'superadmin');
ck('access: the decision is keep or remove', empty(AccessReview::attest($ed, 'maybe', '', $boss)['ok']));
ck('access: nobody confirms their own access when another Super Admin exists', (AccessReview::attest($boss, 'keep', '', $boss)['code'] ?? '') === 'own_account');
ck('access: someone not on the team cannot be confirmed', empty(AccessReview::attest($em('nobody'), 'keep', '', $boss)['ok']));
$k = AccessReview::attest($ed, 'keep', 'Still edits the site.', $boss);
ck('access: keeping is recorded for the quarter, with what they held', !empty($k['ok']) && $k['quarter'] === '2026-Q4'
   && $ar->query("SELECT decision || '|' || role || '|' || by_email FROM access_reviews WHERE email = " . $ar->quote($ed))->fetchColumn() === 'keep|editor|' . $boss);
ck('access: …and audited', (int) $ar->query("SELECT COUNT(*) FROM lms_audit WHERE action = 'access_review_keep' AND target = " . $ar->quote($ed))->fetchColumn() === 1);
ck('access: once a quarter', empty(AccessReview::attest($ed, 'keep', '', $boss2)['ok']));
ck('access: removing needs a reason', empty(AccessReview::attest($adm, 'remove', 'no', $boss)['ok']) && AdminRoles::roleForEmail($adm) === 'admin');
$rm = AccessReview::attest($adm, 'remove', 'Left the organisation in September.', $boss);
ck('access: removing takes them off the team and is audited with the old role',
   !empty($rm['ok']) && AdminRoles::roleForEmail($adm) === ''
   && str_contains((string) $ar->query("SELECT diff FROM lms_audit WHERE action = 'access_review_remove' AND target = " . $ar->quote($adm))->fetchColumn(), '"from":"admin"'));
$held = AccessReview::attest($ghost, 'remove', 'Account suspended; nobody uses it.', $boss);
ck('access: removing a Super Admin waits for a second Super Admin, and nothing is attested meanwhile',
   !empty($held['held']) && AdminRoles::roleForEmail($ghost) === 'superadmin' && (int) $ar->query('SELECT COUNT(*) FROM access_reviews WHERE email = ' . $ar->quote($ghost))->fetchColumn() === 0);
$kb = AccessReview::attest($boss, 'keep', '', $boss2);
ck('access: another Super Admin confirms a Super Admin', !empty($kb['ok']));
ck('access: pending lists who is left', AccessReview::pending() === array_values(array_diff([$boss2, $ghost, $newb], [])) || count(array_intersect(AccessReview::pending(), [$boss2, $ghost, $newb])) === 3 && count(AccessReview::pending()) === 3);
AccessReview::$now = strtotime('2027-01-02 12:00:00 UTC');
ck('access: a new quarter asks again', AccessReview::report()['quarter'] === '2027-Q1' && count(AccessReview::pending()) === 5);
AccessReview::$now = $T0;

/* ── cover while away ──────────────────────────────────────────────────────── */
ck('access: you set your own cover, not somebody else\'s', (AccessReview::setAway($boss, $ed, '2026-11-20', '2026-11-25', '', $ed)['code'] ?? '') === 'forbidden');
ck('access: the cover must be someone else on the team', empty(AccessReview::setAway($ed, $ed, '2026-11-20', '2026-11-25', '', $ed)['ok'])
   && empty(AccessReview::setAway($ed, $em('nobody'), '2026-11-20', '2026-11-25', '', $ed)['ok']));
ck('access: the days are checked', empty(AccessReview::setAway($ed, $boss, '2026-11-25', '2026-11-20', '', $ed)['ok']) && empty(AccessReview::setAway($ed, $boss, '2026-11-01', '2026-11-05', '', $ed)['ok'])
   && empty(AccessReview::setAway($ed, $boss, 'soon', '2026-11-25', '', $ed)['ok']));
$aw = AccessReview::setAway($ed, $boss, '2026-11-19', '2026-11-25', 'Leave', $ed);
ck('access: time away is set, audited, and names the cover today', !empty($aw['ok']) && AccessReview::coverFor($ed) === $boss && AccessReview::coverFor($boss) === ''
   && (int) $ar->query("SELECT COUNT(*) FROM lms_audit WHERE action = 'away_set' AND target = " . $ar->quote($ed))->fetchColumn() === 1);
ck('access: the person covering cannot be away then too', empty(AccessReview::setAway($boss, $ed, '2026-11-21', '2026-11-22', '', $boss)['ok']));
ck('access: a Super Admin sets anybody\'s cover', !empty(AccessReview::setAway($newb, $boss2, '2026-12-01', '2026-12-03', '', $boss)['ok']) && AccessReview::coverFor($newb) === '');
ck('access: the report and the list show who is away', ((array_column(AccessReview::report()['rows'], null, 'email')[$ed]['away']['delegate']) ?? '') === $boss && count(AccessReview::awayList()) === 2);
AccessReview::$now = strtotime('2026-11-26 12:00:00 UTC');
ck('access: cover ends after the last day', AccessReview::coverFor($ed) === '');
AccessReview::$now = $T0;

/* The cover is told what of the absent person's is late. */
$ar->prepare("INSERT INTO av_member_requests (user_id, kind, status, created_at) VALUES (?, 'contact', 'pending', '2026-11-01 00:00:00')")->execute([$edId]);
$reqId = (int) $ar->lastInsertId();
QueueOwners::$now = $T0;
QueueOwners::assign('requests', $reqId, $ed, '2026-11-21', $boss);
$T1 = strtotime('2026-11-23 12:00:00 UTC');
QueueOwners::$now = $T1; AccessReview::$now = $T1;
$bellsFor = static function (int $uid, string $like) use ($ar): string { $st = $ar->prepare('SELECT body FROM user_notifications WHERE user_id = ? AND title LIKE ? ORDER BY id DESC LIMIT 1'); $st->execute([$uid, $like]); return (string) $st->fetchColumn(); };
$rfT = new ReflectionProperty(Nudges::class, 'nowForTests'); $rfT->setAccessible(true); $rfT->setValue(null, $T1);
Nudges::staffDigest();
AccessReview::$now = $T0; QueueOwners::$now = $T0;
ck('access: the person covering is told of the absent owner\'s late items, and whose they are', str_contains($bellsFor($bossId, '%queue item%late'), '(covering for ' . $ed . ')'));
ck('access: …and the owner is still told', $bellsFor($edId, '%queue item%late') !== '');
$endId = (int) $aw['id'];
ck('access: only they or a Super Admin end it', (AccessReview::endAway($endId, $adm)['code'] ?? '') === 'forbidden' && !empty(AccessReview::endAway($endId, $ed)['ok']) && AccessReview::coverFor($ed) === '' && empty(AccessReview::endAway($endId, $ed)['ok']));

/* ── the Super Admins' daily list ──────────────────────────────────────────── */
$lines = implode("\n", AccessReview::digestLines());
ck('access: the daily list names those nobody can sign in as, the idle, those without a factor, and the reviews left',
   str_contains($lines, 'nobody can sign in as (1): ' . $ghost) && str_contains($lines, 'Not used for 45 days') && str_contains($lines, $ghost . ' (superadmin, never used)')
   && str_contains($lines, 'No second factor') && str_contains($lines, $ed . ' (not set up)') && str_contains($lines, 'Access review 2026-Q4: 3 of 5 still to confirm — overdue'));
AccessReview::$now = strtotime('2026-10-05 12:00:00 UTC');
ck('access: early in the quarter it is not yet overdue', !str_contains(implode("\n", AccessReview::digestLines()), 'overdue'));
AccessReview::$now = $T0;
$rfT->setValue(null, $T0);
$sent = Nudges::accessDigest();
$ghostId = (int) $ar->query('SELECT id FROM lms_users WHERE email = ' . $ar->quote($ghost))->fetchColumn();
ck('access: the daily list goes to the active Super Admins only, once a day', $sent >= 2 && $bellsFor($bossId, 'Studio access%') !== '' && $bellsFor($boss2Id, 'Studio access%') !== ''
   && $bellsFor($ghostId, 'Studio access%') === '' && $bellsFor($edId, 'Studio access%') === '' && Nudges::accessDigest() === 0);

/* ── the API and the screen ────────────────────────────────────────────────── */
$api = (string) file_get_contents(AV_ROOT . '/admin/api.php');
$sup = preg_match('/\$superadminOnly\s*=\s*\[(.*?)\];/s', $api, $m1) ? $m1[1] : '';
$mgmt = preg_match('/\$managementOnly\s*=\s*\[(.*?)\];/s', $api, $m2) ? $m2[1] : '';
ck('api: the review is a Super Admin\'s; cover is management\'s', str_contains($sup, "'access_review'") && str_contains($sup, "'access_attest'") && str_contains($mgmt, "'away_set'") && str_contains($mgmt, "'away_end'"));
ck('api: every Studio request stamps last used', str_contains($api, 'AccessReview::touch(AdminRoles::email())'));
$js = (string) file_get_contents(AV_ROOT . '/admin/app.js');
ck('ui: Team & roles loads the review and the cover list', str_contains($js, 'loadAdmins(); loadAccessReview(); loadAway();'));
ck('access: the daily list runs with the other reminders', str_contains((string) file_get_contents(AV_ROOT . '/lib/Nudges.php'), "'queueEscalation', 'accessDigest'] as \$rule"));
$ar->exec('DELETE FROM admin_users');
$rfT->setValue(null, $T0 + 86400);
ck('access: a quiet day sends nothing', AccessReview::digestLines() === [] && Nudges::accessDigest() === 0);
$rfT->setValue(null, null); AccessReview::$now = null; QueueOwners::$now = null; $ar->exec('DELETE FROM admin_away'); $ar->exec('DELETE FROM queue_owners');
