<?php
/**
 * tests/coidashboard.test.php — the COI overview (lib/CoiDashboard.php, ADR 0154).
 * The database is shared, so the test reads the overview before and after adding
 * its own circle and checks the difference, and its own circle's and Lead's rows.
 * Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$sfx = bin2hex(random_bytes(3));
$db = Database::pdo();
Circles::ensure(); CircleSessions::ensure(); Commitments::ensure(); InfluenceReports::ensure(); LeadFeedback::ensure();
$now = (new DateTimeImmutable('2026-12-30 12:00:00', new DateTimeZone('UTC')))->getTimestamp();
$at = static fn(int $daysAgo): string => gmdate('Y-m-d H:i:s', $now - $daysAgo * 86400);
$user = static function (string $name) use ($db, $sfx): int {
    $db->prepare("INSERT INTO lms_users (name, email, password_hash, role, status, created_at) VALUES (?, ?, 'x', 'member', 'active', '2026-01-01 00:00:00')")
       ->execute([$name, strtolower(str_replace(' ', '.', $name)) . '.coi' . $sfx . '@example.test']);
    return (int) $db->lastInsertId();
};

$before = CoiDashboard::overview('external', 30, $now);
ck('coi: the overview answers', !empty($before['ok']) && $before['days'] === 30 && count($before['weeks']) === CoiDashboard::WEEKS);
ck('coi: an unknown period falls back to 30 days', CoiDashboard::overview('external', 45, $now)['days'] === 30);

$lead = $user('Lola Lead ' . $sfx);
$m = [$user('Ade One ' . $sfx), $user('Bisi Two ' . $sfx), $user('Chidi Three ' . $sfx), $user('Dupe Four ' . $sfx)];
$db->prepare("INSERT INTO circles (name, lead_id, level, segment, status, created_at) VALUES (?, ?, '', 'external', 'open', ?)")->execute(['COI Test ' . $sfx, $lead, $at(60)]);
$cid = (int) $db->lastInsertId();
foreach ($m as $u) $db->prepare("INSERT INTO circle_members (circle_id, user_id, status, created_at, joined_at) VALUES (?, ?, 'active', ?, ?)")->execute([$cid, $u, $at(60), $at(60)]);

/* Sessions: two held in the last 30 days, one held in the 30 before, one planned 5 days ago and never marked held. */
$sess = static function (int $daysAgo, string $status) use ($db, $cid, $lead, $at): int {
    $db->prepare('INSERT INTO circle_sessions (circle_id, lead_id, scheduled_at, status, created_at) VALUES (?, ?, ?, ?, ?)')->execute([$cid, $lead, $at($daysAgo), $status, $at($daysAgo + 2)]);
    return (int) $db->lastInsertId();
};
$s1 = $sess(1, 'held'); $s2 = $sess(10, 'held'); $s0 = $sess(40, 'held'); $sess(5, 'scheduled');
/* Attendance: 7 of 8 places in the period; 1 of 4 in the period before. */
$mark = static function (int $csId, array $attended) use ($db, $m): void {
    foreach ($m as $i => $u) $db->prepare("INSERT INTO mentor_sessions (mentorship_id, circle_session_id, attendance, status, created_at) VALUES (0, ?, ?, 'done', '')")->execute([$csId, $attended[$i] ? 'attended' : 'missed']);
};
$mark($s1, [1, 1, 1, 1]); $mark($s2, [1, 1, 1, 0]); $mark($s0, [1, 0, 0, 0]);
$db->prepare("INSERT INTO mentor_sessions (mentorship_id, circle_session_id, attendance, status, created_at) VALUES (0, ?, 'scheduled', 'scheduled', '')")->execute([$s2]); // not marked: not counted
/* Commitments from this period's sessions: 3 kept, 1 missed, 1 open and past its date. */
foreach ([['done', ''], ['done', ''], ['done', ''], ['missed', ''], ['open', '2026-12-20'], ['cancelled', '']] as $i => [$st, $due])
    $db->prepare("INSERT INTO commitments (source_kind, source_id, dedupe_key, title, member_id, due, status, created_at) VALUES ('circle', ?, ?, 'Visit two shops', ?, ?, ?, ?)")->execute([$s1, 'coi-test-' . $sfx . '-' . $i, $m[$i % 4], $due, $st, $at(3)]);
/* Two members answered about their Lead: too few to show a rating; one does not yet feel safe. */
$ans = static fn(string $v, string $safe): string => json_encode(['listens' => $v, 'prepared' => $v, 'fair' => $v, 'followup' => $v, 'safe' => $safe, 'growth' => $v]);
foreach ([[$m[0], 'yes', 'yes'], [$m[1], 'mostly', 'not_yet']] as [$u, $v, $safe])
    $db->prepare("INSERT INTO lead_feedback (lead_id, circle_id, member_id, session_id, answers_json, created_at) VALUES (?, ?, ?, ?, ?, ?)")->execute([$lead, $cid, $u, 'cs' . $s1, $ans($v, $safe), $at(2)]);
$db->prepare("INSERT INTO influence_reports (member_id, lead_id, circle_id, session_id, status, finalised_at, created_at) VALUES (?, ?, ?, 'r1', 'final', ?, ?)")->execute([$m[0], $lead, $cid, $at(4), $at(9)]);

$o = CoiDashboard::overview('external', 30, $now);
$d = static fn(string $k, string $f = 'now') => ($o['kpis'][$k][$f] ?? 0) - ($before['kpis'][$k][$f] ?? 0);
$row = null; foreach ($o['circles'] as $c) if ($c['id'] === $cid) $row = $c;
$lr = null; foreach ($o['leads'] as $l) if ($l['lead_id'] === $lead) $lr = $l;

ck('coi: the new circle and its four members are counted', $d('circles') === 1 && $d('members') === 4);
ck('coi: sessions held in the period (2), not the one before it', $d('sessions') === 2 && $row['held'] === 2);
ck('coi: …and the period before is counted for the comparison', $d('sessions', 'prev') === 1);
ck('coi: a planned session never marked held is counted and named for attention', $row['lapsed'] === 1
    && (bool) array_filter($o['attention'], static fn($a) => str_contains($a['text'], 'COI Test ' . $sfx) && str_contains($a['text'], 'not marked held')));
ck('coi: the circle’s attendance is 7 of 8 places (88%)', $row['attendance'] === 88);
ck('coi: commitments kept is 3 of 4 decided (75%), the open one left out', $row['kept'] === 75 && $row['open_commitments'] === 1);
ck('coi: one Influence Report finalised in the period', $d('reports') === 1);
ck('coi: a Lead with two answers shows no rating, so no member can be picked out', $lr && $lr['rating'] === null && $lr['feedback'] === 2);
ck('coi: …but “not yet safe” is counted, and listed first as urgent', $lr['unsafe'] === 1 && ($o['attention'][0]['level'] ?? '') === 'critical');
ck('coi: nothing in the overview says which member gave which answer', !str_contains(json_encode($o), 'Bisi Two ' . $sfx));
$w = $o['weeks'][CoiDashboard::WEEKS - 1]; $wb = $before['weeks'][CoiDashboard::WEEKS - 1];
ck('coi: this week’s bar (from Monday 28 December) counts the session held yesterday', $w['held'] - $wb['held'] === 1 && $w['week'] === '2026-12-28');

/* A third answer: now the rating shows (6 statements × 3 answers; yes = 6 + 0 + 6 of 18 = 67%). */
$db->prepare("INSERT INTO lead_feedback (lead_id, circle_id, member_id, session_id, answers_json, created_at) VALUES (?, ?, ?, ?, ?, ?)")->execute([$lead, $cid, $m[2], 'cs' . $s1, $ans('yes', 'yes'), $at(1)]);
$o2 = CoiDashboard::overview('external', 30, $now);
$lr2 = null; foreach ($o2['leads'] as $l) if ($l['lead_id'] === $lead) $lr2 = $l;
ck('coi: from three answers the Lead’s rating shows (67%)', $lr2['rating'] === 67);
ck('coi: a circle in the other pool is not counted here', !in_array($cid, array_map(static fn($c) => $c['id'], CoiDashboard::overview('org', 30, $now)['circles']), true));

$csv = CoiDashboard::csvRows($o);
ck('coi: the CSV has a header and the circle', $csv[0][0] === 'Circle' && (bool) array_filter($csv, static fn($r) => $r[0] === 'COI Test ' . $sfx && $r[5] === 2));

/* Wiring: management-only, the export is audited, the tab is there. */
$api = (string) file_get_contents(AV_ROOT . '/admin/api.php');
$mo = (int) strpos($api, '$managementOnly = ['); $mgmt = substr($api, $mo, (int) strpos($api, "\n    ];", $mo) - $mo);
ck('coi: both actions are management-only', str_contains($mgmt, "'coi_dashboard', 'coi_dashboard_export'"));
$cut = substr($api, (int) strpos($api, "case 'coi_dashboard_export':"), 900);
ck('coi: the export is written to the audit trail before any row is sent', ($a = strpos($cut, "\n            AdminAudit::log('mentorship', 'coi_dashboard_export'")) !== false && $a < (int) strpos($cut, 'fputcsv'));
ck('coi: the CSV defuses spreadsheet formulas', str_contains($cut, "preg_match('/^[=+\\-@\\t\\r]/'"));
$js = (string) file_get_contents(AV_ROOT . '/admin/app.js');
ck('coi: the Overview tab opens first and has a table view of the charts', str_contains($js, "mtTab = 'overview'") && str_contains($js, 'coiWeeksTable('));


/* The invitation funnel (ADR 0162): counts, never names. */
Engage::ensure(); EngageLevels::ensure();
$iv0 = CoiDashboard::overview('external', 30, $now)['invites']; $ivOrg0 = CoiDashboard::overview('org', 30, $now)['invites'];
$i1 = $user('Invited One'); $i2 = $user('Invited Two'); $i3 = $user('Invited Three');
foreach ([[$i1, '2026-12-20'], [$i1, '2026-12-23'], [$i2, '2026-12-21'], [$i3, '2026-12-22']] as [$u, $d]) $db->prepare('INSERT INTO coi_invites (user_id, day) VALUES (?, ?)')->execute([$u, $d]);
EngageLevels::record($i1, 'click', 'coi:2026-12-23');
EngageLevels::record($i2, 'click', 'affirm:2026-12-21');   /* not the invitation link */
$db->prepare("INSERT INTO circle_members (circle_id, user_id, status, created_at) VALUES (?, ?, 'pending', ?)")->execute([$cid, $i1, '2026-12-24 09:00:00']);
$db->prepare("INSERT INTO circle_members (circle_id, user_id, status, created_at) VALUES (?, ?, 'active', ?)")->execute([$cid, $i3, '2026-12-25 09:00:00']);
$db->prepare("INSERT INTO circle_members (circle_id, user_id, status, created_at) VALUES (?, ?, 'pending', ?)")->execute([$cid, $i2, '2026-12-01 09:00:00']);   /* asked before being invited */
$iv = CoiDashboard::overview('external', 30, $now)['invites'];
ck('invites: members invited and invitations sent', $iv['invited'] - $iv0['invited'] === 3 && $iv['sent'] - $iv0['sent'] === 4);
ck('invites: only a tap on the invitation link counts', $iv['tapped'] - $iv0['tapped'] === 1);
ck('invites: asked to join counts only requests made after the first invitation', $iv['asked'] - $iv0['asked'] === 2 && $iv['joined'] - $iv0['joined'] === 1);
ck('invites: the Overview shows the funnel', str_contains($js, 'Circle invitations') && str_contains($js, 'Tapped the link') && str_contains($js, 'Asked to join'));
ck('invites: an invitation in the other pool is not counted here', CoiDashboard::overview('org', 30, $now)['invites']['invited'] === $ivOrg0['invited']);

$db->prepare('DELETE FROM circle_members WHERE circle_id = ?')->execute([$cid]);
$db->prepare("UPDATE circles SET status = 'closed' WHERE id = ?")->execute([$cid]);
$db->prepare("DELETE FROM commitments WHERE dedupe_key LIKE ?")->execute(['coi-test-' . $sfx . '-%']);
