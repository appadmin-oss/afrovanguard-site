<?php
/**
 * tests/referenceletters.test.php — volunteer reference letters, record first (ADR 0036).
 *
 * Pinned: a letter needs the check code from the record (no record, no letter; a
 * changed record, no letter); never your own record, including as the approver;
 * below the standard needs a reason and goes to a second person (Approvals); the
 * letter states only facts from the record; issue and revoke are audited; the
 * public check shows the name, date and status and nothing from the record.
 */
declare(strict_types=1);

$pdo = Database::pdo();
ReferenceLetters::ensure();
MeetingDiary::ensure();
Notifications::ensure();
(new ReflectionMethod('AdminAudit', 'ensure'))->invoke(null);
$sfx = bin2hex(random_bytes(4));
$today = '2031-05-10';   // window: 2031-Q1, 2030-Q4, 2030-Q3, 2030-Q2
$mk = static function (string $name, string $email) use ($pdo): array {
    $pdo->prepare("INSERT INTO lms_users (name, email, password_hash, role, status, created_at) VALUES (?,?,'','member','active','2029-03-01 09:00:00')")->execute([$name, $email]);
    $id = (int) $pdo->lastInsertId();
    return $pdo->query("SELECT * FROM lms_users WHERE id = $id")->fetch(PDO::FETCH_ASSOC);
};
$good  = $mk("Good Volunteer $sfx", "good.$sfx@example.org");
$quiet = $mk("Quiet Member $sfx", "quiet.$sfx@example.org");
$staff = $mk("Staff Person $sfx", "staff.$sfx@example.org");
$pdo->prepare("INSERT INTO commitment_certificates (user_id, quarter, serial, commitment_pct, cpi, detail, status, issued_at) VALUES (?,?,?,?,?,?,?,?)")
    ->execute([(int) $good['id'], '2030-Q3', "AVC-T$sfx-2030Q3", 62, 620, '', 'valid', '2030-10-01 08:00:00']);
$pdo->prepare("INSERT INTO commitment_certificates (user_id, quarter, serial, commitment_pct, cpi, detail, status, issued_at) VALUES (?,?,?,?,?,?,?,?)")
    ->execute([(int) $quiet['id'], '2029-Q2', "AVC-Q$sfx-2029Q2", 70, 700, '', 'valid', '2029-07-01 08:00:00']);
$audits = static function (string $action, int $uid) use ($pdo): int {
    $st = $pdo->prepare('SELECT COUNT(*) FROM lms_audit WHERE action = ? AND target = ?');
    $st->execute([$action, 'user:' . $uid]);
    return (int) $st->fetchColumn();
};
$actor = "staff.$sfx@example.org";

/* ── The record ── */
$rec = ReferenceLetters::record((int) $good['id'], $today);
ck('ref: the record names the member and the standard it meets', $rec && $rec['name'] === "Good Volunteer $sfx" && $rec['meets'] && str_contains($rec['why'], 'certificate'));
ck('ref: certificates in the last four quarters are listed', count($rec['certificates']) === 1 && $rec['certificates'][0]['quarter'] === '2030-Q3');
$qrec = ReferenceLetters::record((int) $quiet['id'], $today);
ck('ref: a certificate older than four quarters does not meet the standard', !$qrec['meets'] && $qrec['certificates_total'] === 1 && $qrec['certificates'] === []);
ck('ref: no record for a member who does not exist', ReferenceLetters::record(99999999, $today) === null);
ck('ref: the check code is stable for the same record and day, and changes with the day',
   ReferenceLetters::record((int) $good['id'], $today)['check'] === $rec['check'] && ReferenceLetters::record((int) $good['id'], '2031-05-11')['check'] !== $rec['check']);

/* ── Record first ── */
$in = ['addressed_to' => 'The Admissions Office', 'purpose' => 'A volunteer placement in community health'];
$r = ReferenceLetters::issue((int) $good['id'], $in, $actor, $today);
ck('ref: refused without the record\'s check code', !$r['ok'] && $r['code'] === 'record_not_checked');
$r = ReferenceLetters::issue((int) $good['id'], $in + ['check' => str_repeat('0', 32)], $actor, $today);
ck('ref: refused with a wrong check code', !$r['ok'] && $r['code'] === 'record_not_checked');
$r = ReferenceLetters::issue((int) $good['id'], $in + ['check' => $rec['check']], $actor, '2031-05-11');
ck('ref: refused with yesterday\'s check code', !$r['ok'] && $r['code'] === 'record_not_checked');

/* ── Never your own ── */
$own = ReferenceLetters::record((int) $staff['id'], $today);
$r = ReferenceLetters::issue((int) $staff['id'], ['addressed_to' => 'Me', 'purpose' => 'My own job', 'check' => $own['check'], 'reason' => 'I would like one please'], $actor, $today);
ck('ref: refused on your own record', !$r['ok'] && $r['code'] === 'own_record');
$r = ReferenceLetters::issue((int) $good['id'], $in, "other@example.org (approved by good.$sfx@example.org)", $today, true);
ck('ref: refused when the member approves their own letter', !$r['ok'] && $r['code'] === 'own_record');

/* ── Validation ── */
$r = ReferenceLetters::issue((int) $good['id'], ['addressed_to' => '', 'purpose' => 'x', 'check' => $rec['check']], $actor, $today);
ck('ref: who it is for is required', !$r['ok'] && $r['code'] === 'invalid');

/* ── Meets the standard: issued at once ── */
$r = ReferenceLetters::issue((int) $good['id'], $in + ['check' => $rec['check']], $actor, $today);
ck('ref: a member who meets the standard gets the letter, with a number', $r['ok'] && preg_match(ReferenceLetters::SERIAL_RE, $r['serial']));
$gid = (int) $r['id']; $gserial = $r['serial'];
ck('ref: the issue is audited', $audits('reference_letter_issue', (int) $good['id']) === 1);
ck('ref: the member is told', (int) $pdo->query("SELECT COUNT(*) FROM user_notifications WHERE user_id = " . (int) $good['id'] . " AND kind = 'reference'")->fetchColumn() === 1);
$row = ReferenceLetters::get($gid);
ck('ref: the letter states facts from the record and its check link',
   str_contains($row['text'], "Good Volunteer $sfx has been a member of Afrovanguard since March 2029")
   && str_contains($row['text'], '2030 Q3 with a CPI of 620 of 1,000 (Gold)')
   && str_contains($row['text'], '/certificates/reference.php?serial=' . $gserial)
   && str_contains($row['text'], 'community health'));
ck('ref: the record is kept with the letter, without the check code', isset($row['record']['meets']) && !isset($row['record']['check']));
$rec2 = ReferenceLetters::record((int) $good['id'], $today);
ck('ref: a letter changes the record, so the old check code no longer works',
   $rec2['letters'] === 1 && $rec2['check'] !== $rec['check'] && ReferenceLetters::issue((int) $good['id'], $in + ['check' => $rec['check']], $actor, $today)['code'] === 'record_not_checked');

/* ── Below the standard: a reason, then a second person ── */
$r = ReferenceLetters::issue((int) $quiet['id'], $in + ['check' => $qrec['check']], $actor, $today);
ck('ref: below the standard, a reason is required', !$r['ok'] && $r['code'] === 'reason_needed');
$r = ReferenceLetters::issue((int) $quiet['id'], $in + ['check' => $qrec['check'], 'reason' => 'Served faithfully before a long illness'], $actor, $today);
ck('ref: with a reason, it is not issued but sent for approval, with a summary naming the shortfall',
   !$r['ok'] && $r['code'] === 'needs_approval' && str_contains($r['summary'], 'below the standard') && ($r['args']['user_id'] ?? 0) === (int) $quiet['id']);
ck('ref: nothing was written before approval', (int) $pdo->query('SELECT COUNT(*) FROM reference_letters WHERE user_id = ' . (int) $quiet['id'])->fetchColumn() === 0);
$held = Approvals::runHeld('reference_letter', $r['args'], "$actor (approved by second.$sfx@example.org)", []);
ck('ref: once approved, the held letter is issued and marked below the standard',
   $held['ok'] && ReferenceLetters::get((int) $held['id'])['meets'] === false && str_contains((string) ReferenceLetters::get((int) $held['id'])['reason'], 'illness'));
$api = (string) file_get_contents(AV_ROOT . '/admin/api.php');
ck('ref: the Studio holds a below-standard letter for a second person',
   str_contains($api, "Approvals::hold('reference_letter'") && preg_match("~'ref_find', 'ref_record', 'ref_issue', 'ref_list', 'ref_get', 'ref_revoke'~", $api));

/* ── Revoke and the public check ── */
$v = ReferenceLetters::verify($gserial);
ck('ref: the public check shows name, recipient, date and status', $v && $v['valid'] && $v['name'] === "Good Volunteer $sfx" && $v['addressed_to'] === 'The Admissions Office');
ck('ref: …and nothing from the record', !isset($v['record']) && !isset($v['purpose']) && !isset($v['reason']));
ck('ref: a malformed number is not looked up', ReferenceLetters::verify("x' OR 1=1 --") === null);
ck('ref: revoking needs a reason', ReferenceLetters::revoke($gid, '', $actor)['code'] === 'invalid');
ck('ref: you cannot revoke your own', ReferenceLetters::revoke($gid, 'Testing this', "good.$sfx@example.org")['code'] === 'own_record');
ck('ref: a letter is revoked, audited, and the check says so',
   ReferenceLetters::revoke($gid, 'Issued in error', $actor)['ok'] && $audits('reference_letter_revoke', (int) $good['id']) === 1 && !ReferenceLetters::verify($gserial)['valid']);
ck('ref: a revoked letter cannot be revoked again', ReferenceLetters::revoke($gid, 'Again please', $actor)['code'] === 'revoked');
$page = render_page(AV_ROOT . '/certificates/reference.php', ['serial' => $gserial]);
ck('ref: the check page says a revoked letter must not be relied on', str_contains($page, 'Do not rely on it'));

/* ── Finding a member ── */
ck('ref: find matches a name and an email, case-insensitively',
   in_array((int) $good['id'], array_column(ReferenceLetters::find("GOOD VOLUNTEER $sfx"), 'id'), true) && in_array((int) $quiet['id'], array_column(ReferenceLetters::find("quiet.$sfx@"), 'id'), true));
ck('ref: a wildcard on its own finds nobody', ReferenceLetters::find('%%') === [] && ReferenceLetters::find('a') === []);
