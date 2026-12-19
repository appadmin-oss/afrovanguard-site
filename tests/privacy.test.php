<?php
/**
 * tests/privacy.test.php — audit L6, finding 15: a member's copy of their
 * data, correction and erasure requests with a deadline, and an audited,
 * two-person erasure that keeps money records without the person's identity.
 *
 * Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);
require_once AV_ROOT . '/lib/StudioSections.php';

$pv = Database::pdo();
$pn = NgvDb::pdo();
PrivacyRequests::ensure(); Notifications::ensure(); MemberRoster::ensure(); QueueOwners::ensure(); Sanctions::ensure(); Safeguarding::ensure(); AdminRoles::ensure();
$pv->exec('DELETE FROM privacy_requests');
$pS = bin2hex(random_bytes(3));
$T0 = strtotime('2026-12-01 10:00:00 UTC');
PrivacyRequests::$now = $T0;
$mk = static function (string $name, string $email, string $role = 'member') use ($pv): int {
    $pv->prepare("INSERT INTO lms_users (name, email, password_hash, role, status, birthday) VALUES (?, ?, ?, ?, 'active', '2001-04-09')")->execute([$name, $email, password_hash('pw', PASSWORD_DEFAULT), $role]);
    return (int) $pv->lastInsertId();
};
$email = 'Ada.' . $pS . '@Example.TEST';
$uid = $mk('Ada Obi', $email);
$other = $mk('Bola Other', 'bola.' . $pS . '@example.test');
$pv->prepare("INSERT INTO member_profiles (user_id, phone, centre, notes) VALUES (?, '08031234567', 'Egbeda', 'Likes football')")->execute([$uid]);
$pv->prepare("INSERT INTO member_profiles (user_id, phone, centre, notes) VALUES (?, '08039999999', 'Egbeda', 'Other notes')")->execute([$other]);
$pv->prepare("INSERT INTO payments (reference, user_id, kind, amount_kobo, status, paid_at) VALUES (?, ?, 'membership', 500000, 'paid', '2026-11-01 10:00:00')")->execute(['PRV-' . $pS, $uid]);
Notifications::push($uid, 'reminder', 'Hello Ada', 'body', '/', 'prv-' . $pS);
$pn->prepare("INSERT INTO ngv_participants (member_id, name, email, status, start_date, created_at, updated_at, focus_note) VALUES (?, 'Ada Obi', ?, 'active', '2026-01-05', '2026-01-05', '2026-01-05', 'Shy, encourage')")->execute([$uid, strtolower($email)]);
$pn->prepare("INSERT INTO ngv_payments (member_id, kind, amount, method, reference, credit_kind) VALUES (?, 'commitment', 1000, 'paystack', ?, 'payment')")->execute([$uid, 'PRVN-' . $pS]);

$pv->exec('CREATE TABLE IF NOT EXISTS zz_prv_contacts (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT, name TEXT, pin_hash TEXT, topic TEXT)');
$pv->exec('DELETE FROM zz_prv_contacts');
$pv->prepare("INSERT INTO zz_prv_contacts (email, name, pin_hash, topic) VALUES (?, 'Ada O.', 'h4sh', 'volunteering')")->execute([strtolower($email)]);

/* ── a copy ────────────────────────────────────────────────────────────────── */
$x = PrivacyRequests::export($uid);
$t = $x['export']['tables'] ?? [];
ck('privacy: the copy holds the account, profile, payments and NGV records, from both databases',
   !empty($x['ok']) && isset($t['lms_users'], $t['member_profiles'], $t['payments'], $t['user_notifications'], $t['ngv.ngv_participants'], $t['ngv.ngv_payments'])
   && $t['member_profiles'][0]['phone'] === '08031234567' && $t['ngv.ngv_participants'][0]['focus_note'] === 'Shy, encourage');
ck('privacy: …only theirs', count($t['member_profiles']) === 1 && !str_contains((string) json_encode($x), 'Other notes') && !str_contains((string) json_encode($x), 'Bola Other'));
ck('privacy: passwords, hashes and tokens never leave', !array_key_exists('password_hash', $t['lms_users'][0]) && !array_key_exists('verify_hash', $t['lms_users'][0]) && array_key_exists('birthday', $t['lms_users'][0]));
ck('privacy: the activity trail and the request log are not part of the copy', !isset($t['lms_audit']) && !isset($t['privacy_requests']));
ck('privacy: rows linked only by email address are found; a column holding a hash is not', ($t['zz_prv_contacts'][0]['topic'] ?? '') === 'volunteering' && !array_key_exists('pin_hash', $t['zz_prv_contacts'][0]));
$pv->prepare("INSERT INTO lms_users (name, email, password_hash, role, status) VALUES ('No Mail', ?, 'x', 'student', 'active')")->execute(['']);
$noMail = (int) $pv->lastInsertId();
ck('privacy: an account with no email address is still found by its number', (PrivacyRequests::export($noMail)['export']['tables']['lms_users'][0]['name'] ?? '') === 'No Mail');
$pv->exec('DELETE FROM lms_users WHERE id = ' . $noMail);
ck('privacy: no such member, no copy', empty(PrivacyRequests::export(99999999)['ok']));
$se = PrivacyRequests::selfExport($uid);
$log = $pv->query("SELECT kind, status, outcome, opened_by FROM privacy_requests WHERE user_id = $uid")->fetch(PDO::FETCH_ASSOC);
ck('privacy: a copy the member takes is logged as answered at once, and audited',
   !empty($se['ok']) && $log === ['kind' => 'access', 'status' => 'closed', 'outcome' => 'done', 'opened_by' => 'self']
   && (int) $pv->query("SELECT COUNT(*) FROM lms_audit WHERE action = 'privacy_export' AND target = 'user#$uid'")->fetchColumn() === 1);
ck('privacy: the request log is never in a copy, even once it holds their rows', !isset(PrivacyRequests::export($uid)['export']['tables']['privacy_requests']));

/* ── requests ──────────────────────────────────────────────────────────────── */
ck('privacy: the kind is checked', empty(PrivacyRequests::open($uid, 'delete-everything', '')['ok']));
ck('privacy: a correction says what is wrong', empty(PrivacyRequests::open($uid, 'correct', 'wrong')['ok']));
$c = PrivacyRequests::open($uid, 'correct', 'My birthday is 9 May, not 9 April.');
$cr = PrivacyRequests::get($c['id']);
ck('privacy: a request is due in 30 days and is audited', !empty($c['ok']) && $cr['due_at'] === '2026-12-31 10:00:00' && $cr['days_left'] === 30 && $cr['status'] === 'open'
   && (int) $pv->query("SELECT COUNT(*) FROM lms_audit WHERE action = 'privacy_request' AND target = 'privacy#{$c['id']}'")->fetchColumn() === 1);
ck('privacy: the member is told when to expect an answer', (int) $pv->query("SELECT COUNT(*) FROM user_notifications WHERE user_id = $uid AND title LIKE 'We have your request%'")->fetchColumn() === 1);
ck('privacy: asking twice does not open a second case', !empty(PrivacyRequests::open($uid, 'correct', 'Again: my birthday is wrong.')['existing']));
ck('privacy: an open request is an owned queue item, and on Studio Today', in_array($c['id'], array_column(QueueOwners::openItems('privacy'), 'id'), true)
   && (QueueOwners::QUEUES['privacy']['go'] ?? '') === 'privacy');
PrivacyRequests::$now = $T0 + 35 * 86400;
ck('privacy: past the deadline shows as days negative', PrivacyRequests::get($c['id'])['days_left'] === -5);
PrivacyRequests::$now = $T0;
ck('privacy: closing needs done or refused, and a note the member reads', empty(PrivacyRequests::close($c['id'], 'maybe', 'A long enough note.', 'x')['ok']) && empty(PrivacyRequests::close($c['id'], 'done', 'short', 'x')['ok']));
$cl = PrivacyRequests::close($c['id'], 'done', 'Corrected your birthday to 9 May.', 'staff@afrovanguard.org.ng');
ck('privacy: a closed request records who, when and what, tells the member and is audited',
   !empty($cl['ok']) && PrivacyRequests::get($c['id'])['status'] === 'closed' && PrivacyRequests::get($c['id'])['closed_by'] === 'staff@afrovanguard.org.ng'
   && (int) $pv->query("SELECT COUNT(*) FROM user_notifications WHERE user_id = $uid AND body = 'Corrected your birthday to 9 May.'")->fetchColumn() === 1
   && (int) $pv->query("SELECT COUNT(*) FROM lms_audit WHERE action = 'privacy_done' AND target = 'privacy#{$c['id']}'")->fetchColumn() === 1);
ck('privacy: a closed request cannot be closed again', empty(PrivacyRequests::close($c['id'], 'refused', 'Changed my mind about it.', 'x')['ok']));
ck('privacy: the member sees their requests', count(PrivacyRequests::forUser($uid)) === 2 && count(PrivacyRequests::list('open')) === 0 && count(PrivacyRequests::list('closed')) === 2);

/* ── erasure ───────────────────────────────────────────────────────────────── */
$e = PrivacyRequests::open($uid, 'erase', '');
ck('privacy: only an open erasure request erases', (function () use ($c, $uid, $pv): bool { $pv->exec("UPDATE privacy_requests SET status = 'open' WHERE id = " . (int) $c['id']); $r = PrivacyRequests::erase((int) $c['id'], 'prv.one.' . 'x'); $pv->exec("UPDATE privacy_requests SET status = 'closed' WHERE id = " . (int) $c['id']); return empty($r['ok']) && str_contains((string) $r['error'], 'not an open erasure'); })());
ck('privacy: an erasure is not "marked done"', empty(PrivacyRequests::close($e['id'], 'done', 'Did it by hand somehow.', 'x')['ok']));
$s1 = 'prv.one.' . $pS . '@afrovanguard.org.ng'; $s2 = 'prv.two.' . $pS . '@afrovanguard.org.ng'; $ad = 'prv.adm.' . $pS . '@afrovanguard.org.ng';
AdminRoles::add($s1, 'superadmin', 'test'); AdminRoles::add($ad, 'admin', 'test');
ck('privacy: only a Super Admin erases', (PrivacyRequests::erase($e['id'], $ad)['code'] ?? '') === 'superadmin');

/* Held for a case. */
$pv->prepare("INSERT INTO av_sanctions (kind, subject_id, evidence, status, created_at) VALUES ('warning', ?, 'x', 'proposed', '2026-11-30 10:00:00')")->execute([$uid]);
$sid = (int) $pv->lastInsertId();
ck('privacy: an open conduct case holds the records', (PrivacyRequests::erase($e['id'], $s1)['code'] ?? '') === 'blocked' && str_contains(PrivacyRequests::blocker($uid), 'conduct case'));
$pv->prepare("UPDATE av_sanctions SET status = 'withdrawn' WHERE id = ?")->execute([$sid]);
$pv->prepare("INSERT INTO safeguarding_concerns (case_no, reporter_id, named_ids, facts, status, created_at) VALUES (?, ?, ?, 'x', 'open', '2026-11-30')")->execute(['SG-' . $pS, $other, '[' . $uid . ']']);
$sgid = (int) $pv->lastInsertId();
ck('privacy: an open safeguarding concern naming them holds the records', str_contains(PrivacyRequests::blocker($uid), 'safeguarding'));
$pv->prepare("UPDATE safeguarding_concerns SET named_ids = ? WHERE id = ?")->execute(['[' . ($uid * 10 + 7) . ']', $sgid]);
ck('privacy: …but not one naming somebody else whose id merely contains theirs', !str_contains(PrivacyRequests::blocker($uid), 'safeguarding'));
$pv->prepare("UPDATE safeguarding_concerns SET status = 'closed' WHERE id = ?")->execute([$sgid]);
$staffUid = $mk('Staff Member', 'staff.' . $pS . '@afrovanguard.org.ng');
AdminRoles::add('staff.' . $pS . '@afrovanguard.org.ng', 'editor', 'test');
ck('privacy: somebody on the Studio team is not erased until their access is removed', str_contains(PrivacyRequests::blocker($staffUid), 'Studio team'));
ck('privacy: nothing blocks Ada now', PrivacyRequests::blocker($uid) === '');

/* Two Super Admins: held for the second. */
AdminRoles::add($s2, 'superadmin', 'test');
$h = PrivacyRequests::erase($e['id'], $s1);
ck('privacy: with a second Super Admin, an erasure waits for them', !empty($h['held']) && $pv->query("SELECT name FROM lms_users WHERE id = $uid")->fetchColumn() === 'Ada Obi');

/* The second person's run. */
$done = PrivacyRequests::erase($e['id'], $s1 . ' (approved by ' . $s2 . ')', true);
$acct = $pv->query("SELECT name, email, status, birthday, password_hash FROM lms_users WHERE id = $uid")->fetch(PDO::FETCH_ASSOC);
ck('privacy: the account is anonymised and can never sign in', !empty($done['ok']) && $acct['name'] === 'Erased member' && str_ends_with($acct['email'], '@erased.invalid') && $acct['status'] === 'erased'
   && (string) $acct['birthday'] === '' && (string) $acct['password_hash'] !== '' && !password_verify('pw', (string) $acct['password_hash']));
$zc = $pv->query('SELECT email, name, topic FROM zz_prv_contacts')->fetch(PDO::FETCH_ASSOC);
ck('privacy: rows linked by email are anonymised too', str_ends_with($zc['email'], '@erased.invalid') && $zc['name'] === 'Erased member' && $zc['topic'] === 'volunteering');
$prof = $pv->query("SELECT phone, notes, centre FROM member_profiles WHERE user_id = $uid")->fetch(PDO::FETCH_ASSOC);
ck('privacy: contact details and personal notes are blanked; the rest of the row stays', $prof['phone'] === '' && (string) $prof['notes'] === '' && $prof['centre'] === 'Egbeda');
$np = $pn->query("SELECT name, email, focus_note, status FROM ngv_participants WHERE member_id = $uid")->fetch(PDO::FETCH_ASSOC);
ck('privacy: the NGV record is anonymised too', $np['name'] === 'Erased member' && str_ends_with($np['email'], '@erased.invalid') && (string) $np['focus_note'] === '' && $np['status'] === 'active');
ck('privacy: money records stay, for the accounts', (int) $pv->query("SELECT amount_kobo FROM payments WHERE reference = 'PRV-$pS'")->fetchColumn() === 500000
   && (int) $pn->query("SELECT amount FROM ngv_payments WHERE reference = 'PRVN-$pS'")->fetchColumn() === 1000);
ck('privacy: notifications are deleted', (int) $pv->query("SELECT COUNT(*) FROM user_notifications WHERE user_id = $uid")->fetchColumn() === 0);
ck('privacy: nobody else is touched', $pv->query("SELECT name FROM lms_users WHERE id = $other")->fetchColumn() === 'Bola Other'
   && $pv->query("SELECT phone FROM member_profiles WHERE user_id = $other")->fetchColumn() === '08039999999');
$er = PrivacyRequests::get($e['id']);
ck('privacy: the request is closed as done and keeps no address', $er['status'] === 'closed' && $er['outcome'] === 'done' && $er['email'] === '' && (string) $pv->query("SELECT COUNT(*) FROM privacy_requests WHERE user_id = $uid AND email <> ''")->fetchColumn() === '0');
ck('privacy: the erasure is audited with what was done', str_contains((string) $pv->query("SELECT detail FROM lms_audit WHERE action = 'privacy_erased' AND target = 'user#$uid'")->fetchColumn(), 'member_profiles: anonymised 1'));
ck('privacy: an erased account cannot be erased twice', str_contains(PrivacyRequests::blocker($uid), 'Already erased') && empty(PrivacyRequests::erase($e['id'], $s1)['ok']));
ck('privacy: the erased person\'s copy says nothing about them', !str_contains((string) json_encode(PrivacyRequests::export($uid)), 'Ada'));

/* The held erasure runs through Approvals. */
$approvalsSrc = (string) file_get_contents(AV_ROOT . '/lib/Approvals.php');
ck('privacy: an approved erasure runs the erasure', str_contains($approvalsSrc, "case 'privacy_erase': return class_exists('PrivacyRequests') ? PrivacyRequests::erase((int) (\$args['request_id'] ?? 0), \$actor, true)"));

/* ── the API, the Studio and the portal ────────────────────────────────────── */
$api = (string) file_get_contents(AV_ROOT . '/admin/api.php');
$sup = preg_match('/\$superadminOnly\s*=\s*\[(.*?)\];/s', $api, $m1) ? $m1[1] : '';
$mgmt = preg_match('/\$managementOnly\s*=\s*\[(.*?)\];/s', $api, $m2) ? $m2[1] : '';
ck('api: privacy is management-only; erasing is a Super Admin\'s', str_contains($mgmt, "'privacy_list'") && str_contains($mgmt, "'privacy_close'") && str_contains($mgmt, "'privacy_export'") && str_contains($sup, "'privacy_erase'"));
ck('api: a staff copy needs an open copy request and is audited', str_contains($api, "if (!\$r || \$r['kind'] !== 'access' || \$r['status'] !== 'open')") && str_contains($api, "'privacy_export_staff'"));
ck('ui: the Studio has a Privacy requests screen', isset(StudioSections::all()['privacy']) || in_array('privacy', array_column(StudioSections::all(), 'id'), true));
$pp = (string) file_get_contents(AV_ROOT . '/portal/privacy.php');
ck('portal: a member downloads their own copy, and can only ask for a correction or erasure', str_contains($pp, 'PrivacyRequests::selfExport($uid)') && str_contains($pp, "in_array(\$kind, ['correct', 'erase'], true)") && str_contains($pp, "av_require_write(\$uid, 'privacy_request'"));
ck('portal: the membership page has the Your data card', str_contains((string) file_get_contents(AV_ROOT . '/portal/views/membership.php'), 'id="privacyCard"'));
$pv->prepare('DELETE FROM admin_users WHERE email IN (?, ?, ?, ?)')->execute([$s1, $s2, $ad, 'staff.' . $pS . '@afrovanguard.org.ng']);
PrivacyRequests::$now = null;
$pv->exec('DROP TABLE IF EXISTS zz_prv_contacts');
