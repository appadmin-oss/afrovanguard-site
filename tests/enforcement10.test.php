<?php
/**
 * tests/enforcement10.test.php — audit fixes, batch 3: what a safeguarding
 * report keeps, and who sees it.
 *
 *   • An anonymous report kept the reporter's account with it, hidden only on
 *     the screen. Now it keeps none. Mentors can report anonymously too.
 *   • A mentor's case number had 65,536 possibilities a month, and a clash
 *     meant the report silently never reached the lead while the mentor was
 *     given a case number for it. Now numbers are longer, a clash is retried,
 *     and a report that cannot be sent says so.
 *   • The admin audit log, which every admin reads and which records the IP of
 *     each request, recorded each report (who made it, where it was routed),
 *     each opening and each retaliation check. Now that record is the
 *     safeguarding desk's own, shown only to those who may read the concern.
 *
 * Behaviour only. Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$e10 = Database::pdo();
Safeguarding::ensure(); Sanctions::ensure(); MentorPortal::ensure();
AdminAudit::recent("", 1);
$rolesWere = Safeguarding::roles();
$e10User = static function (string $name, string $role = 'member') use ($e10): int {
    $e10->prepare('INSERT INTO lms_users (name, email, password_hash, role, status) VALUES (?, ?, ?, ?, ?)')
       ->execute([$name, 'u' . bin2hex(random_bytes(4)) . '@p10.test', 'x', $role, 'active']);
    return (int) $e10->lastInsertId();
};
$super = $e10User('Root Ten', 'superadmin');
$lead  = $e10User('Kemi Lead');
$as = ['id' => $super, 'role' => 'superadmin'];
Safeguarding::setRole('lead', $lead, $as); Safeguarding::setRole('deputy', 0, $as); Safeguarding::setRole('director', 0, $as);
$auditMax = (int) $e10->query('SELECT COALESCE(MAX(id), 0) FROM lms_audit')->fetchColumn();

/* ── Anonymous means nothing kept ────────────────────────────────────── */
$member = $e10User('Signed In Member');
$a = Safeguarding::report(['category' => 'home', 'facts' => 'A girl in my group says her stepfather hits her when he drinks.', 'anonymous' => 1], $member, 'portal');
$ca = Safeguarding::get((int) $a['id']);
ck('enforcement P10: an anonymous report from somebody signed in keeps no account with it', $a['ok'] && (int) $ca['anonymous'] === 1 && (int) $ca['reporter_id'] === 0);
$signed = Safeguarding::report(['category' => 'home', 'facts' => 'A boy in my group has had no lunch all week and fell asleep twice.'], $member, 'portal');
ck('enforcement P10: a signed report still keeps who made it, so they are protected', (int) Safeguarding::get((int) $signed['id'])['reporter_id'] === $member && Safeguarding::protectedUntil($member) !== '');

/* ── Mentors: anonymous if they choose, and never a number for nothing ── */
$mentor = $e10User('Mentor Ten'); $mentee = $e10User('Mentee Ten');
$e10->prepare("INSERT INTO mentorships (mentor_id, mentee_id, status, created_at, updated_at) VALUES (?,?,'active',?,?)")->execute([$mentor, $mentee, '2026-01-01', '2026-01-01']);
$mp = (new MentorPortal($mentor))->reportConcern('self', 'My mentee told me she has stopped eating to punish herself.', 0, true);
$mc = $e10->prepare('SELECT * FROM safeguarding_concerns WHERE case_no = ?'); $mc->execute([$mp['case_no'] ?? '']); $mc = $mc->fetch(PDO::FETCH_ASSOC) ?: [];
$copy = $e10->prepare('SELECT COUNT(*) FROM mentor_concerns WHERE mentor_id = ?'); $copy->execute([$mentor]);
ck('enforcement P10: a mentor can report anonymously, and nothing ties it to them', !empty($mp['ok']) && (int) ($mc['anonymous'] ?? 0) === 1 && (int) ($mc['reporter_id'] ?? -1) === 0
   && (int) $copy->fetchColumn() === 0);
ck('enforcement P10: case numbers are long enough not to clash', preg_match('/^AVS-\d{4}-[0-9A-F]{6}$/', (string) ($mp['case_no'] ?? '')) === 1);
$taken = (string) $ca['case_no'];
Safeguarding::$caseNosForTests = [$taken, 'AVS-' . gmdate('ym') . '-T10' . strtoupper(bin2hex(random_bytes(1)))];
$mp2 = (new MentorPortal($mentor))->reportConcern('self', 'My mentee says an older boy keeps following her home.', 0);
$sameNo = $e10->prepare('SELECT COUNT(*) FROM safeguarding_concerns WHERE case_no = ?'); $sameNo->execute([$taken]);
ck('enforcement P10: a case number already taken is replaced, and the report still reaches the lead', !empty($mp2['ok']) && ($mp2['case_no'] ?? '') !== $taken
   && (int) $sameNo->fetchColumn() === 1 && in_array((string) $mp2['case_no'], array_map(static fn($c) => (string) $c['case_no'], Safeguarding::queueFor($lead)), true));
Safeguarding::$caseNosForTests = [];

/* ── Kept on the desk, not in the admin log ───────────────────────────── */
Safeguarding::open((int) $a['id'], $lead);
Safeguarding::act((int) $a['id'], $lead, 'referred', 'Referred to the state social welfare office today.');
Sanctions::propose('probation', $member, 'Missed four Saturdays in a row without sending word to anybody.', $super, ['payload' => ['until' => '']]);
$leak = $e10->prepare("SELECT COUNT(*) FROM lms_audit WHERE id > ? AND (area = 'safeguarding' AND action <> 'role')");
$leak->execute([$auditMax]);
ck('enforcement P10: reports, openings, actions and retaliation checks are not in the admin audit log', (int) $leak->fetchColumn() === 0);
$trail = Safeguarding::trail((int) $a['id'], $lead);
ck('enforcement P10: the desk keeps them, for whoever may read the concern', count($trail) >= 3
   && in_array('open', array_column($trail, 'action'), true) && in_array('referred', array_column($trail, 'action'), true));
ck('enforcement P10: …and the anonymous reporter is not in it', !in_array($member, array_map('intval', array_column($trail, 'actor_id')), true));
ck('enforcement P10: somebody else cannot read that record', Safeguarding::trail((int) $a['id'], $member) === []);

foreach ($rolesWere as $r => $id) Safeguarding::setRole($r, (int) $id, $as);
