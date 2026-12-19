<?php
/**
 * tests/enforcement4.test.php — docs/enforcement.md, phase 4: safeguarding.
 *
 *   • "Report a concern — it goes straight to the safeguarding lead" wrote a
 *     row nothing read. Nobody was told and no lead existed in code.
 *   • Only mentors had a form; nobody else could report, and nobody anonymously.
 *   • Nothing stopped a person named in a concern from reading it, and
 *     allegations against post-holders had no route of their own.
 *   • "The safeguarding lead can see these messages" was not true.
 *   • A reporter had no protection from what came after.
 *
 * Behaviour only. Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$sg = Database::pdo();
Safeguarding::ensure(); Sanctions::ensure(); MentorPortal::ensure();
Safeguarding::$nowForTests = null;
$sg->exec('DELETE FROM safeguarding_concerns');
foreach (['lead', 'deputy', 'director'] as $r) Database::metaSet('safeguarding.' . $r, '0');

$sgUser = static function (string $name, string $role = 'member') use ($sg): int {
    $sg->prepare('INSERT INTO lms_users (name, email, password_hash, role, status) VALUES (?, ?, ?, ?, ?)')
       ->execute([$name, strtolower(str_replace(' ', '.', $name)) . '.' . bin2hex(random_bytes(3)) . '@safe.test', 'x', $role, 'active']);
    return (int) $sg->lastInsertId();
};
$sgEmail = static function (int $id) use ($sg): string {
    return (string) $sg->query('SELECT email FROM lms_users WHERE id = ' . $id)->fetchColumn();
};
$sgTold = static function (int $id, string $like) use ($sg): bool {
    $st = $sg->prepare('SELECT COUNT(*) FROM user_notifications WHERE user_id = ? AND title LIKE ?');
    $st->execute([$id, $like]);
    return (int) $st->fetchColumn() > 0;
};
$sgIds = static fn(array $rows): array => array_map(static fn($c) => (int) $c['id'], $rows);

$super  = $sgUser('Safe Super', 'superadmin');
$lead   = $sgUser('Safe Lead');
$deputy = $sgUser('Safe Deputy');
$dir    = $sgUser('Safe Director');
$staff  = $sgUser('Safe Coordinator', 'coordinator');
$mentor = $sgUser('Safe Mentor');
$mentee = $sgUser('Safe Mentee');
$parent = $sgUser('Safe Parent');
$stranger = $sgUser('Safe Stranger');

/* ── Named people, named by a superadmin ──────────────────────────────── */
ck('safeguarding: only a superadmin names the lead', !Safeguarding::setRole('lead', $lead, ['id' => $staff, 'role' => 'coordinator'])['ok']);
ck('safeguarding: a superadmin names the lead, deputy and director',
   Safeguarding::setRole('lead', $lead, ['id' => $super, 'role' => 'superadmin'])['ok']
   && Safeguarding::setRole('deputy', $deputy, ['id' => $super, 'role' => 'superadmin'])['ok']
   && Safeguarding::setRole('director', $dir, ['id' => $super, 'role' => 'superadmin'])['ok']
   && Safeguarding::roles() === ['lead' => $lead, 'deputy' => $deputy, 'director' => $dir]);

/* ── Anybody reports, and the lead and deputy are told at once ────────── */
ck('safeguarding: a report needs what it is about and what happened', !Safeguarding::report(['category' => 'nope', 'facts' => 'Something long enough.'], 0)['ok']
   && !Safeguarding::report(['category' => 'harm', 'facts' => 'short'], 0)['ok']);
$a = Safeguarding::report(['category' => 'home', 'facts' => 'A participant said she is afraid to go home after sessions.'], 0, 'public');
$ca = Safeguarding::get($a['id']);
ck('safeguarding: somebody not signed in can report, and gets a case number', $a['ok'] && str_starts_with($a['case_no'], 'AVS-') && (int) $ca['anonymous'] === 1);
ck('safeguarding: the lead and deputy are told, and only they can read it', $sgTold($lead, 'A safeguarding concern%') && $sgTold($deputy, 'A safeguarding concern%')
   && in_array($a['id'], $sgIds(Safeguarding::queueFor($lead)), true) && !in_array($a['id'], $sgIds(Safeguarding::queueFor($stranger)), true)
   && !in_array($a['id'], $sgIds(Safeguarding::queueFor($super)), true));
ck('safeguarding: somebody else cannot open it, and the attempt changes nothing', Safeguarding::open($a['id'], $stranger) === null
   && (string) Safeguarding::get($a['id'])['opened_at'] === '');

/* ── Mentors' "Report a concern" now reaches the lead ─────────────────── */
$sg->prepare("INSERT INTO mentorships (mentor_id, mentee_id, status, created_at, updated_at) VALUES (?,?,'active',?,?)")->execute([$mentor, $mentee, '2026-01-01', '2026-01-01']);
$pair = (int) $sg->lastInsertId();
$mp = (new MentorPortal($mentor))->reportConcern('self', 'My mentee said she has been thinking about hurting herself.', 0);
$mc = $sg->prepare('SELECT * FROM safeguarding_concerns WHERE case_no = ?'); $mc->execute([$mp['case_no'] ?? '']); $mc = $mc->fetch(PDO::FETCH_ASSOC);
ck('safeguarding: a mentor\'s report reaches the lead\'s desk under the same case number', $mp['ok'] && $mc && $mc['source'] === 'mentor'
   && in_array((int) $mc['id'], $sgIds(Safeguarding::queueFor($lead)), true));

/* ── Nobody reads a concern that names them ───────────────────────────── */
$b = Safeguarding::report(['category' => 'conduct', 'facts' => 'The lead shouted at a child and grabbed her arm.', 'named' => $sgEmail($lead)], $parent, 'portal');
ck('safeguarding: a concern naming the lead goes to the director, never the lead or their deputy', in_array($b['id'], $sgIds(Safeguarding::queueFor($dir)), true)
   && !in_array($b['id'], $sgIds(Safeguarding::queueFor($deputy)), true)
   && !in_array($b['id'], $sgIds(Safeguarding::queueFor($lead)), true) && Safeguarding::open($b['id'], $lead) === null);
$c = Safeguarding::report(['category' => 'conduct', 'facts' => 'The coordinator asked a participant for money to keep her place.', 'named' => (string) $staff], $parent, 'portal');
$cc = Safeguarding::get($c['id']);
ck('safeguarding: a concern about somebody who holds a post goes to the director alone', $cc['route'] === 'director'
   && $sgIds(Safeguarding::queueFor($dir)) !== [] && in_array($c['id'], $sgIds(Safeguarding::queueFor($dir)), true)
   && !in_array($c['id'], $sgIds(Safeguarding::queueFor($lead)), true) && !in_array($c['id'], $sgIds(Safeguarding::queueFor($staff)), true));
$d = Safeguarding::report(['category' => 'conduct', 'facts' => 'The mentor keeps messaging a mentee late at night outside the portal.', 'mentorship_id' => $pair], $parent, 'portal');
ck('safeguarding: a concern about a pairing\'s conduct is never read by its mentor', in_array($mentor, array_map('intval', explode(',', (string) Safeguarding::get($d['id'])['named_ids'])), true)
   && Safeguarding::open($d['id'], $mentor) === null);

/* Belt and braces: even on a reader list (say, edited by hand), a person the
   concern names cannot open it. */
$sg->prepare('UPDATE safeguarding_concerns SET readers = ? WHERE id = ?')->execute([$dir . ',' . $staff, $c['id']]);
ck('safeguarding: a person it names cannot open it even if listed as a reader', Safeguarding::open($c['id'], $staff) === null
   && !in_array($c['id'], $sgIds(Safeguarding::queueFor($staff)), true));
$sg->prepare('UPDATE safeguarding_concerns SET readers = ? WHERE id = ?')->execute([(string) $dir, $c['id']]);

/* ── Opening, acting ──────────────────────────────────────────────────── */
$o = Safeguarding::open($a['id'], $lead);
ck('safeguarding: opening is recorded, once', $o && (int) $o['opened_by'] === $lead && $o['status'] === 'seen'
   && Safeguarding::open($a['id'], $deputy)['opened_by'] == $lead);
ck('safeguarding: an action needs a note', !Safeguarding::act($a['id'], $lead, 'closed', 'ok')['ok']);
ck('safeguarding: the lead refers it, and it is kept', Safeguarding::act($a['id'], $lead, 'referred', 'Referred to the state social welfare office; the mother is aware.')['ok']
   && Safeguarding::get($a['id'])['status'] === 'referred' && str_contains((string) Safeguarding::get($a['id'])['log'], 'social welfare'));
ck('safeguarding: somebody it was not sent to cannot act on it', !Safeguarding::act($a['id'], $stranger, 'closed', 'Closing this one now.')['ok']);

/* ── Nothing sits unread ──────────────────────────────────────────────── */
Safeguarding::$nowForTests = time() + 23 * 3600;
ck('safeguarding: not escalated within the day', Safeguarding::sweep()['escalated'] === 0);
Safeguarding::$nowForTests = time() + 25 * 3600;
$sw = Safeguarding::sweep();
ck('safeguarding: unread after a day, it goes to the director and the superadmins', $sw['escalated'] >= 1
   && in_array($b['id'], $sgIds(Safeguarding::queueFor($super)), true) && $sgTold($super, 'Unread for%'));
ck('safeguarding: an opened concern is not escalated', (string) Safeguarding::get($a['id'])['escalated_at'] === '');
ck('safeguarding: escalating never shows it to somebody it names', !in_array($b['id'], $sgIds(Safeguarding::queueFor($lead)), true));
ck('safeguarding: …and it happens once', Safeguarding::sweep()['escalated'] === 0);
Safeguarding::$nowForTests = null;

/* ── The lead can read a pairing's messages, with a reason ────────────── */
$sg->prepare('INSERT INTO mentor_messages (mentorship_id, sender_id, body, created_at) VALUES (?,?,?,?)')->execute([$pair, $mentor, 'See you Thursday at the centre.', gmdate('Y-m-d H:i:s')]);
ck('safeguarding: nobody but the lead or deputy reads a pairing\'s messages', !Safeguarding::messages($pair, $super, 'Checking for the concern raised.')['ok']);
ck('safeguarding: the lead needs a reason', !Safeguarding::messages($pair, $lead, '')['ok']);
$m = Safeguarding::messages($pair, $lead, 'Concern ' . $d['case_no'] . ' about late messages.');
ck('safeguarding: with a reason the lead reads them', $m['ok'] && count($m['messages']) === 1);

/* ── Reporters are protected for 90 days ──────────────────────────────── */
ck('safeguarding: a signed reporter is protected for 90 days', Safeguarding::protectedUntil($parent) === gmdate('Y-m-d', time() + 90 * 86400));
ck('safeguarding: an anonymous report protects nobody by name, and nobody else is protected', Safeguarding::protectedUntil($stranger) === '');
$sg->exec('DELETE FROM user_notifications WHERE user_id = ' . $lead);
$san = Sanctions::propose('probation', $parent, 'Late to the gate on four days this month, each by more than half an hour.', $staff, ['payload' => ['until' => '']]);
ck('safeguarding: a sanction proposed against a reporter is flagged for a retaliation check', !empty(Sanctions::get($san['id'])['payload']['retaliation_check']));
ck('safeguarding: …not to the lead their concern was about, nor the deputy, but the director', !$sgTold($lead, 'Check for retaliation%') && !$sgTold($deputy, 'Check for retaliation%') && $sgTold($dir, 'Check for retaliation%'));
$san2 = Sanctions::propose('probation', $stranger, 'Late to the gate on four days this month, each by more than half an hour.', $staff, ['payload' => ['until' => '']]);
ck('safeguarding: …and one against anybody else is not', empty(Sanctions::get($san2['id'])['payload']['retaliation_check']));
Safeguarding::$nowForTests = time() + 91 * 86400;
ck('safeguarding: the protection ends after 90 days', Safeguarding::protectedUntil($parent) === '');
Safeguarding::$nowForTests = null;
Sanctions::withdraw($san['id'], $staff, 'Test over.'); Sanctions::withdraw($san2['id'], $staff, 'Test over.');

/* ── The pages ────────────────────────────────────────────────────────── */
$page = render_page(AV_ROOT . '/safeguarding/index.php');
ck('safeguarding: the report page works signed out, with every category and the 112 line', str_contains($page, 'Report a concern') && str_contains($page, 'call 112')
   && substr_count($page, 'name="category"') === count(Safeguarding::CATEGORIES));
