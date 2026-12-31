<?php
/**
 * tests/meetingdiary.test.php — meeting notes posted from Claude (ADR 0024):
 * lib/MeetingDiary.php, lib/McpOAuth.php, lib/McpServer.php, the API and /mcp.
 *
 * Pinned: only admins and the secretariat post; a diary is a private Diary entry
 * with Decisions / Action items / Attendance tabs, shared with matched attendees;
 * matching is email first, then an exact unique name; only on-time attendance
 * counts, and never one's own; quarters count management meetings, Circle of
 * Influence sessions and tasks; CPI = commitment x 10; certificates at 50% once
 * the quarter has ended, once each; the OAuth server's registration, PKCE,
 * code reuse, refresh rotation and replay; the MCP handshake and tools.
 */
declare(strict_types=1);

$pdo = Database::pdo();
MeetingDiary::ensure();
McpOAuth::ensure();
MemberRoster::ensure();
(new ReflectionMethod('Collab', 'ensureTasks'))->invoke(null);
$sfx = bin2hex(random_bytes(4));
$mk = static function (string $name, string $email, string $role = 'member', int $verified = 1) use ($pdo): array {
    $pdo->prepare("INSERT INTO lms_users (name, email, password_hash, role, status, created_at, email_verified) VALUES (?,?,'',?,'active',?,?)")->execute([$name, $email, $role, gmdate('Y-m-d H:i:s'), $verified]);
    $id = (int) $pdo->lastInsertId();
    return $pdo->query("SELECT * FROM lms_users WHERE id = $id")->fetch(PDO::FETCH_ASSOC);
};
$giveRole = static function (int $uid, string $roles) use ($pdo): void {
    $pdo->prepare('DELETE FROM member_profiles WHERE user_id = ?')->execute([$uid]);
    $pdo->prepare('INSERT INTO member_profiles (user_id, work_roles) VALUES (?,?)')->execute([$uid, $roles]);
};
$sec   = $mk("Sec Retary $sfx", "sec.$sfx@example.org");
$sec2  = $mk("Second Sec $sfx", "sec2.$sfx@example.org");
$boss  = $mk("Account Admin $sfx", "boss.$sfx@example.org", 'admin');
$plain = $mk("Plain Member $sfx", "plain.$sfx@example.org");
$ada   = $mk("Ada Unique $sfx", "ada.$sfx@example.org");
$twinA = $mk("Twin Name $sfx", "twin1.$sfx@example.org");
$twinB = $mk("Twin Name $sfx", "twin2.$sfx@example.org");
$roster = $mk("Roster Absent $sfx", "roster.$sfx@example.org");
$unv   = $mk("Unverified $sfx", "unv.$sfx@example.org", 'member', 0);
$guest = $mk("Public Signup $sfx", "guest.$sfx@example.org", 'learner');
$staffer = $mk("Org Address $sfx", "staff.$sfx@afrovanguard.org.ng", 'learner');
$staffUnc = $mk("Org Unconfirmed $sfx", "staffu.$sfx@afrovanguard.org.ng", 'learner', 0);
$giveRole((int) $sec['id'], 'Secretariat');
$giveRole((int) $sec2['id'], 'Secretariat');
$giveRole((int) $roster['id'], 'Management meeting');

/* ── Who may post ── */
ck('meetdiary: a plain member may not post', !MeetingDiary::canPost($plain));
ck('meetdiary: the Secretariat role may post', MeetingDiary::canPost($sec));
ck('meetdiary: an account admin may post', MeetingDiary::canPost($boss));
ck('meetdiary: a suspended secretariat member may not', !MeetingDiary::canPost(['status' => 'suspended'] + $sec));
/* ADR 0167: any verified member may post their own meeting; unverified and public accounts may not. */
ck('meetdiary: a verified member may write, an unverified or public account may not', MeetingDiary::canWrite($plain) && !MeetingDiary::canWrite($unv) && !MeetingDiary::canWrite($guest) && !MeetingDiary::canWrite(['status' => 'suspended'] + $plain));
/* A new org address made after the one-time grandfathering: not a verified member, yet may post. */
MemberVerification::state((int) $staffer['id']);
$pdo->prepare("UPDATE member_profiles SET verified_state = '' WHERE user_id IN (?, ?)")->execute([(int) $staffer['id'], (int) $staffUnc['id']]);
MemberVerification::forget();
ck('meetdiary: the new org address is not a verified member', !LmsAuth::isOrgMember($staffer));
ck('meetdiary: any confirmed @afrovanguard.org.ng address may write, even unverified; an unconfirmed one may not', MeetingDiary::canWrite($staffer) && !MeetingDiary::canWrite($staffUnc));
MemberVerification::decline((int) $staffer['id'], 'Left in 2025', 'test');
ck('meetdiary: an org address an admin declined may not', !MeetingDiary::canWrite($staffer));
$r = MeetingDiary::post($unv, ['title' => 'X', 'date' => '2025-05-06', 'summary' => 'Y']);
ck('meetdiary: post refuses an unverified account with 403 and says how to qualify', !$r['ok'] && ($r['status'] ?? 0) === 403 && str_contains($r['error'], '@afrovanguard.org.ng'));
ck('meetdiary: search and attend refuse a public account too', !MeetingDiary::search($guest, 'Ada')['ok'] && !MeetingDiary::attend($guest, 1, [['name' => 'x']])['ok']);

/* ── Validation ── */
$base = ['title' => "Management meeting $sfx", 'date' => '2025-05-06', 'start_time' => '10:00', 'summary' => "We met.\n\nWe decided things."];
foreach ([['title' => ''], ['date' => '2025-02-30'], ['date' => '06/05/2025'], ['date' => gmdate('Y-m-d', time() + 5 * 86400)], ['start_time' => '25:00'], ['summary' => '']] as $bad) {
    $r = MeetingDiary::post($sec, $bad + $base);
    ck('meetdiary: refuses ' . json_encode($bad), !$r['ok'] && ($r['status'] ?? 0) === 422);
}

/* ── Posting ── */
$r = MeetingDiary::post($sec, $base + ['decisions' => ['Adopt the budget', ''], 'action_items' => [['task' => 'Send minutes', 'owner' => 'Ada', 'due' => '2025-05-10'], ['task' => '']], 'source' => 'Meet transcript'], 'mcp', 'Claude');
ck('meetdiary: a secretariat post saves, counting only non-empty items', $r['ok'] && $r['decisions'] === 1 && $r['action_items'] === 1 && $r['id'] > 0);
$did = (int) $r['id']; $eid = (int) $r['entry_id'];
$entry = $pdo->query("SELECT * FROM diary_entries WHERE id = $eid")->fetch(PDO::FETCH_ASSOC);
ck('meetdiary: the entry is private, in the poster\'s diary, on the meeting date', $entry && $entry['kind'] === 'private' && (int) $entry['author_id'] === (int) $sec['id'] && str_starts_with((string) $entry['entry_date'], '2025-05-06'));
$tabs = array_column((new DiaryTabs())->all($eid), 'title');
ck('meetdiary: Decisions and Action items are tabs', in_array('Decisions', $tabs, true) && in_array('Action items', $tabs, true));
$row = MeetingDiary::get($did);
ck('meetdiary: who posted it, how and from where are kept', (int) $row['poster_id'] === (int) $sec['id'] && $row['via'] === 'mcp' && $row['client'] === 'Claude' && $row['starts_at'] === '10:00');
ck('meetdiary: the post is in the audit log under the poster', (int) $pdo->query("SELECT COUNT(*) FROM lms_audit WHERE action = 'diary_post' AND target = 'meeting_diary:$did'")->fetchColumn() === 1);

/* ── Attendance ── */
ck('meetdiary: attendance for a diary that does not exist is refused', (MeetingDiary::attend($sec, 999999, [['name' => 'x']])['status'] ?? 0) === 404);
ck('meetdiary: an empty list is refused', !MeetingDiary::attend($sec, $did, [])['ok']);
$r = MeetingDiary::attend($sec, $did, [
    ['email' => strtoupper("ada.$sfx@example.org"), 'name' => 'Whatever'],
    ['name' => "  account   ADMIN $sfx"],
    ['name' => "Twin Name $sfx"],
    ['name' => 'Nobody Known', 'email' => "ghost.$sfx@example.org"],
    ['email' => "plain.$sfx@example.org", 'on_time' => false],
    ['email' => "sec.$sfx@example.org"],
]);
$byId = array_column($r['matched'], null, 'member_id');
ck('meetdiary: email matches first, case-insensitively', ($byId[(int) $ada['id']]['matched_by'] ?? '') === 'email');
ck('meetdiary: a unique name matches, whatever its spacing and case', ($byId[(int) $boss['id']]['matched_by'] ?? '') === 'name');
$un = array_column($r['unmatched'], 'reason', 'name');
ck('meetdiary: a name two members share is not guessed', isset($un["Twin Name $sfx"]) && str_contains($un["Twin Name $sfx"], 'More than one'));
ck('meetdiary: an unknown person is returned unmatched', isset($un['Nobody Known']));
ck('meetdiary: a late arrival is recorded but not counted', isset($byId[(int) $plain['id']]) && $byId[(int) $plain['id']]['counted'] === false);
ck('meetdiary: the poster\'s own attendance is kept but not counted', isset($byId[(int) $sec['id']]) && $byId[(int) $sec['id']]['counted'] === false && isset($byId[(int) $sec['id']]['note']));
ck('meetdiary: on-time attendees are counted', $byId[(int) $ada['id']]['counted'] === true && $byId[(int) $boss['id']]['counted'] === true);
$shared = array_map('intval', $pdo->query("SELECT user_id FROM diary_shares WHERE entry_id = $eid")->fetchAll(PDO::FETCH_COLUMN));
ck('meetdiary: the entry is shared with matched attendees, and not with strangers', in_array((int) $ada['id'], $shared, true) && in_array((int) $boss['id'], $shared, true) && !in_array((int) $twinA['id'], $shared, true));
$tabs = (new DiaryTabs())->all($eid);
$att = array_values(array_filter($tabs, fn($t) => $t['title'] === 'Attendance'))[0] ?? null;
ck('meetdiary: an Attendance tab lists them, marking the late and the unmatched', $att && str_contains($att['body'], 'joined late') && str_contains($att['body'], 'not matched'));
$r = MeetingDiary::attend($sec, $did, [['email' => "twin2.$sfx@example.org", 'name' => "Twin Name $sfx"], ['name' => 'Nobody Known', 'email' => "ghost.$sfx@example.org"]]);
$lines = (int) $pdo->query("SELECT COUNT(*) FROM meeting_diary_attendance WHERE diary_id = $did AND member_id = 0")->fetchColumn();
ck('meetdiary: recording again by email replaces the unmatched line, and never duplicates one', $r['ok'] && $lines === 1 && count(array_filter($r['matched'], fn($m) => $m['member_id'] === (int) $twinB['id'])) === 1);
$r = MeetingDiary::attend($sec2, $did, [['email' => "sec.$sfx@example.org"]]);
$counted = (int) $pdo->query("SELECT counted FROM meeting_diary_attendance WHERE diary_id = $did AND member_id = " . (int) $sec['id'])->fetchColumn();
ck('meetdiary: another secretariat member recording the poster makes it count, once', $r['ok'] && $counted === 1 && (int) $pdo->query("SELECT COUNT(*) FROM meeting_diary_attendance WHERE diary_id = $did AND member_id = " . (int) $sec['id'])->fetchColumn() === 1);
ck('meetdiary: the attendance is in the audit log', (int) $pdo->query("SELECT COUNT(*) FROM lms_audit WHERE action = 'diary_attendance' AND target = 'meeting_diary:$did'")->fetchColumn() >= 2);

/* ── Search ── */
ck('meetdiary: search needs two letters', (MeetingDiary::search($sec, 'a')['status'] ?? 0) === 422);
$s = MeetingDiary::search($sec, "ada unique $sfx");
ck('meetdiary: search finds by name and returns the email to match with', $s['ok'] && count($s['members']) === 1 && $s['members'][0]['email'] === "ada.$sfx@example.org");
ck('meetdiary: a wildcard typed in the query matches nothing extra', count(MeetingDiary::search($sec, '%%%' . $sfx)['members']) === count(MeetingDiary::search($sec, $sfx)['members']));

/* ── A quarter: meetings, circles, tasks; commitment and CPI ── */
$r2 = MeetingDiary::post($sec, ['title' => "Second $sfx", 'date' => '2025-06-03', 'summary' => 'Again.']);
MeetingDiary::attend($sec, (int) $r2['id'], [['email' => "ada.$sfx@example.org", 'on_time' => false]]);
$pdo->prepare("INSERT INTO collab_tasks (creator_id, assignee_id, title, done, due, done_at) VALUES (?,?,?,?,?,?)")->execute([(int) $sec['id'], (int) $ada['id'], 'kept', 1, '2025-05-20', '2025-05-19 10:00:00']);
$pdo->prepare("INSERT INTO collab_tasks (creator_id, assignee_id, title, done, due, done_at) VALUES (?,?,?,?,?,?)")->execute([(int) $sec['id'], (int) $ada['id'], 'late', 1, '2025-05-20', '2025-05-25 10:00:00']);
$pdo->prepare("INSERT INTO collab_tasks (creator_id, assignee_id, title, done, due, done_at) VALUES (?,?,?,?,?,?)")->execute([(int) $sec['id'], (int) $ada['id'], 'next quarter', 0, '2025-08-01', '']);
$coi = false;
if (class_exists('Mentorship')) {
    Mentorship::ensure();
    if (Database::columnExists('mentor_sessions', 'circle_session_id') && Database::columnExists('mentor_sessions', 'attendance')) {
        $pdo->prepare("INSERT INTO mentorships (mentor_id, mentee_id, status, created_at) VALUES (?,?, 'active', ?)")->execute([(int) $sec['id'], (int) $ada['id'], gmdate('Y-m-d H:i:s')]);
        $msid = (int) $pdo->lastInsertId();
        foreach (['attended', 'missed'] as $i => $a)
            $pdo->prepare("INSERT INTO mentor_sessions (mentorship_id, title, scheduled_at, circle_session_id, attendance) VALUES (?,?,?,?,?)")->execute([$msid, 'Circle', '2025-04-1' . $i . ' 09:00:00', 77, $a]);
        $coi = true;
    }
}
$q = MeetingDiary::quarter('2025-Q2');
$a = $q[(int) $ada['id']] ?? null;
ck('meetdiary: management meetings — expected at both she was recorded at, attended the on-time one', $a && $a['meetings']['expected'] === 2 && $a['meetings']['attended'] === 1);
ck('meetdiary: tasks — due in the quarter by the agreed date, kept only if done by it', $a && $a['tasks']['due'] === 2 && $a['tasks']['kept'] === 1);
if ($coi) ck('meetdiary: Circle of Influence sessions count as meetings', $a['coi']['expected'] === 2 && $a['coi']['attended'] === 1 && $a['attendance_pct'] === 50.0);
ck('meetdiary: CPI is 45% attendance + 55% delivery, out of 1000', $a && $a['cpi'] === 500 && $a['attendance_points'] === 225 && $a['delivery_points'] === 275);
ck('meetdiary: commitment is CPI / 10, and 500 (50%) passes', $a && $a['commitment_pct'] === 50.0 && $a['passed'] && MeetingDiary::cpi(50.0) === 500);
$sp = MeetingDiary::cpiSplit(1.0, 0.0);
ck('meetdiary: every meeting and no task kept is 450, below the line', $sp['cpi'] === 450 && $sp['attendance_points'] === 450 && $sp['delivery_points'] === 0);
$sp = MeetingDiary::cpiSplit(0.0, 1.0);
ck('meetdiary: every task kept and no meeting is 550, over it', $sp['cpi'] === 550);
$sp = MeetingDiary::cpiSplit(0.6, null);
ck('meetdiary: with no task due, attendance carries the whole weight', $sp['cpi'] === 600 && $sp['delivery_points'] === 0);
ck('meetdiary: nothing expected has no CPI', MeetingDiary::cpiSplit(null, null) === null);
$sp = MeetingDiary::cpiSplit(1 / 3, 2 / 3);
ck('meetdiary: the halves always add up to the total', $sp['attendance_points'] + $sp['delivery_points'] === $sp['cpi']);
ck('meetdiary: the GATES tiers, lower bound inclusive', MeetingDiary::tier(850) === 'diamond' && MeetingDiary::tier(849) === 'platinum' && MeetingDiary::tier(500) === 'gold' && MeetingDiary::tier(250) === 'silver' && MeetingDiary::tier(99) === 'unranked');
$ro = $q[(int) $roster['id']] ?? null;
ck('meetdiary: the management roster is expected at every meeting, attended or not', $ro && $ro['meetings']['expected'] === 2 && $ro['meetings']['attended'] === 0 && $ro['cpi'] === 0 && !$ro['passed']);
ck('meetdiary: quarters read right', MeetingDiary::quarterRange('2025-Q2') === ['2025-04-01', '2025-06-30'] && MeetingDiary::quarterOf('2025-11-30') === '2025-Q4' && MeetingDiary::previousQuarter('2026-01-15') === '2025-Q4' && MeetingDiary::quarterRange('2025-Q5') === null);

/* ── Certificates ── */
ck('meetdiary: no certificates for a quarter that has not ended', MeetingDiary::issueQuarter('2025-Q2', '2025-06-15') === 0);
$pdo->prepare("INSERT INTO collab_tasks (creator_id, assignee_id, title, done, due, done_at) VALUES (?,?,?,?,?,?)")->execute([(int) $sec['id'], (int) $boss['id'], 'boss kept', 1, '2025-05-02', '2025-05-01 10:00:00']);
$n = MeetingDiary::issueQuarter('2025-Q2', '2025-07-02');
$certBoss = $pdo->query("SELECT * FROM commitment_certificates WHERE quarter = '2025-Q2' AND user_id = " . (int) $boss['id'])->fetch(PDO::FETCH_ASSOC);
ck('meetdiary: a member at 50% or more gets the quarter\'s certificate', $n >= 1 && $certBoss && (int) $certBoss['cpi'] >= 500 && preg_match('/^AVC-[0-9A-F]{10}-2025Q2$/', (string) $certBoss['serial']));
ck('meetdiary: a member under 50% does not', !$pdo->query("SELECT 1 FROM commitment_certificates WHERE quarter = '2025-Q2' AND user_id = " . (int) $roster['id'])->fetchColumn());
ck('meetdiary: issuing again adds nothing', MeetingDiary::issueQuarter('2025-Q2', '2025-07-03') === 0);
ck('meetdiary: the member is told', (int) $pdo->query("SELECT COUNT(*) FROM user_notifications WHERE user_id = " . (int) $boss['id'] . " AND kind = 'certificate'")->fetchColumn() === 1);
$cron = (string) file_get_contents(AV_ROOT . '/tasks/cron.php');
ck('meetdiary: the cron job issues the quarter just gone, once a day', str_contains($cron, 'MeetingDiary::issueQuarter(MeetingDiary::previousQuarter($mdDay), $mdDay)') && str_contains($cron, "metaSet('commitment_certs_day'"));

/* ── OAuth ── */
ck('oauth: a redirect must be https, or http on localhost', McpOAuth::redirectOk('https://claude.ai/api/mcp/auth_callback') && McpOAuth::redirectOk('http://localhost:6274/cb')
   && !McpOAuth::redirectOk('http://evil.example/cb') && !McpOAuth::redirectOk('javascript:alert(1)') && !McpOAuth::redirectOk('https://x.example/cb#frag'));
ck('oauth: registration refuses a bad redirect, an unknown auth method and no redirect', isset(McpOAuth::register(['redirect_uris' => ['http://evil.example/cb']])['error'])
   && isset(McpOAuth::register(['redirect_uris' => ['https://claude.ai/cb'], 'token_endpoint_auth_method' => 'private_key_jwt'])['error']) && isset(McpOAuth::register([])['error']));
$cl = McpOAuth::register(['client_name' => "Claude $sfx", 'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback']]);
ck('oauth: a public client registers', str_starts_with((string) ($cl['client_id'] ?? ''), 'avc_') && $cl['token_endpoint_auth_method'] === 'none');
$verifier = rtrim(strtr(base64_encode(random_bytes(40)), '+/', '-_'), '=');
$challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
$req = ['response_type' => 'code', 'client_id' => $cl['client_id'], 'redirect_uri' => 'https://claude.ai/api/mcp/auth_callback', 'state' => 's1', 'code_challenge' => $challenge, 'code_challenge_method' => 'S256', 'resource' => McpOAuth::resource()];
ck('oauth: a good request passes', McpOAuth::checkRequest($req)['ok']);
ck('oauth: an unregistered redirect is refused without redirecting there', ($c = McpOAuth::checkRequest(['redirect_uri' => 'https://evil.example/cb'] + $req)) && !$c['ok'] && empty($c['redirect']));
ck('oauth: plain PKCE, no PKCE, another resource are refused', !McpOAuth::checkRequest(['code_challenge_method' => 'plain'] + $req)['ok'] && !McpOAuth::checkRequest(['code_challenge' => ''] + $req)['ok']
   && McpOAuth::checkRequest(['resource' => 'https://other.example/mcp'] + $req)['error'] === 'invalid_target');
$code = McpOAuth::issueCode((int) $sec['id'], $cl['client_id'], $req['redirect_uri'], $challenge);
[$st, $b] = McpOAuth::token(['grant_type' => 'authorization_code', 'client_id' => $cl['client_id'], 'code' => $code, 'redirect_uri' => $req['redirect_uri'], 'code_verifier' => $verifier . 'x']);
ck('oauth: the wrong verifier is refused', $st === 400 && $b['error'] === 'invalid_grant');
[$st, $tok] = McpOAuth::token(['grant_type' => 'authorization_code', 'client_id' => $cl['client_id'], 'code' => $code, 'redirect_uri' => $req['redirect_uri'], 'code_verifier' => $verifier]);
ck('oauth: the right verifier gets an access and a refresh token', $st === 200 && str_starts_with($tok['access_token'], 'avat_') && str_starts_with($tok['refresh_token'], 'avrt_'));
$who = McpOAuth::userFor((string) ($tok['access_token'] ?? ''));
ck('oauth: the token speaks for the person who allowed it, naming the app', $who && (int) $who['id'] === (int) $sec['id'] && $who['oauth_client'] === "Claude $sfx");
[$st] = McpOAuth::token(['grant_type' => 'authorization_code', 'client_id' => $cl['client_id'], 'code' => $code, 'redirect_uri' => $req['redirect_uri'], 'code_verifier' => $verifier]);
ck('oauth: a code used twice is refused, and what it gave is revoked', $st === 400 && McpOAuth::userFor((string) ($tok['access_token'] ?? '')) === null);
/* Confidential clients (ADR 0138): Claude registers with a secret; only its hash is stored, and the token endpoint wants it. */
$cc = McpOAuth::register(['client_name' => "Claude c $sfx", 'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'], 'token_endpoint_auth_method' => 'client_secret_post']);
ck('oauth: a client_secret_post client gets a secret, and only its hash is stored', str_starts_with((string) ($cc['client_secret'] ?? ''), 'avs_')
   && ($row = $pdo->query("SELECT auth_method, secret_hash FROM oauth_clients WHERE client_id = " . $pdo->quote((string) $cc['client_id']))->fetch(PDO::FETCH_ASSOC))
   && $row['auth_method'] === 'client_secret_post' && $row['secret_hash'] === hash('sha256', $cc['client_secret']) && !str_contains(json_encode($row), $cc['client_secret']));
$ccode = McpOAuth::issueCode((int) $sec['id'], $cc['client_id'], $req['redirect_uri'], $challenge);
$cin = ['grant_type' => 'authorization_code', 'client_id' => $cc['client_id'], 'code' => $ccode, 'redirect_uri' => $req['redirect_uri'], 'code_verifier' => $verifier];
[$st] = McpOAuth::token($cin);
ck('oauth: a confidential client without its secret is refused', $st === 401);
[$st] = McpOAuth::token($cin + ['client_secret' => 'avs_wrong']);
ck('oauth: a wrong secret is refused', $st === 401);
[$st, $ctok] = McpOAuth::token($cin + ['client_secret' => $cc['client_secret']]);
ck('oauth: the right secret in the body gets a token', $st === 200 && McpOAuth::userFor((string) ($ctok['access_token'] ?? '')) !== null);
[$st, $ctok2] = McpOAuth::token(['grant_type' => 'refresh_token', 'refresh_token' => (string) ($ctok['refresh_token'] ?? ''), '_basic' => base64_encode($cc['client_id'] . ':' . $cc['client_secret'])]);
ck('oauth: the secret in a Basic header works for refresh', $st === 200 && !empty($ctok2['access_token']));
[$st] = McpOAuth::token(['grant_type' => 'refresh_token', 'refresh_token' => (string) ($ctok2['refresh_token'] ?? ''), '_basic' => base64_encode($cc['client_id'] . ':avs_wrong')]);
ck('oauth: a wrong secret in a Basic header is refused', $st === 401);
ck('oauth: metadata lists the three auth methods', McpOAuth::AUTH_METHODS === ['none', 'client_secret_post', 'client_secret_basic']);
$code = McpOAuth::issueCode((int) $sec['id'], $cl['client_id'], $req['redirect_uri'], $challenge);
[, $tok] = McpOAuth::token(['grant_type' => 'authorization_code', 'client_id' => $cl['client_id'], 'code' => $code, 'redirect_uri' => $req['redirect_uri'], 'code_verifier' => $verifier]);
[$st, $tok2] = McpOAuth::token(['grant_type' => 'refresh_token', 'client_id' => $cl['client_id'], 'refresh_token' => $tok['refresh_token']]);
ck('oauth: a refresh gives new tokens and retires the old ones', $st === 200 && McpOAuth::userFor((string) ($tok['access_token'] ?? '')) === null && McpOAuth::userFor((string) ($tok2['access_token'] ?? '')) !== null);
[$st] = McpOAuth::token(['grant_type' => 'refresh_token', 'client_id' => $cl['client_id'], 'refresh_token' => $tok['refresh_token']]);
ck('oauth: a retired refresh token, replayed, revokes the set', $st === 400 && McpOAuth::userFor((string) ($tok2['access_token'] ?? '')) === null);
[$st] = McpOAuth::token(['grant_type' => 'password', 'client_id' => $cl['client_id']]);
ck('oauth: other grants and unknown clients are refused', $st === 400 && McpOAuth::token(['grant_type' => 'refresh_token', 'client_id' => 'nope'])[0] === 401);
$code = McpOAuth::issueCode((int) $sec['id'], $cl['client_id'], $req['redirect_uri'], $challenge);
[, $tok3] = McpOAuth::token(['grant_type' => 'authorization_code', 'client_id' => $cl['client_id'], 'code' => $code, 'redirect_uri' => $req['redirect_uri'], 'code_verifier' => $verifier]);
$pdo->prepare("UPDATE oauth_tokens SET access_expires = '2000-01-01 00:00:00' WHERE access_hash = ?")->execute([hash('sha256', $tok3['access_token'])]);
ck('oauth: an expired access token is refused', McpOAuth::userFor((string) ($tok3['access_token'] ?? '')) === null);
$code = McpOAuth::issueCode((int) $sec['id'], $cl['client_id'], $req['redirect_uri'], $challenge);
[, $tok4] = McpOAuth::token(['grant_type' => 'authorization_code', 'client_id' => $cl['client_id'], 'code' => $code, 'redirect_uri' => $req['redirect_uri'], 'code_verifier' => $verifier]);
$pdo->prepare("UPDATE lms_users SET status = 'suspended' WHERE id = ?")->execute([(int) $sec['id']]);
ck('oauth: a suspended account\'s token stops working', McpOAuth::userFor((string) ($tok4['access_token'] ?? '')) === null);
$pdo->prepare("UPDATE lms_users SET status = 'active' WHERE id = ?")->execute([(int) $sec['id']]);
ck('oauth: disconnecting revokes the app\'s tokens', McpOAuth::disconnect((int) $sec['id'], $cl['client_id']) >= 1 && McpOAuth::userFor((string) ($tok4['access_token'] ?? '')) === null);
$meta = McpOAuth::serverMetadata();
ck('oauth: metadata advertises S256 only, and public and secret clients (ADR 0138)', $meta['code_challenge_methods_supported'] === ['S256'] && $meta['token_endpoint_auth_methods_supported'] === ['none', 'client_secret_post', 'client_secret_basic'] && McpOAuth::resourceMetadata()['authorization_servers'] === [McpOAuth::base()]);

/* ── MCP ── */
$init = McpServer::handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-03-26']], $sec);
ck('mcp: initialize agrees a version it knows, and offers tools', $init['result']['protocolVersion'] === '2025-03-26' && isset($init['result']['capabilities']['tools']));
ck('mcp: an unknown version gets the newest', McpServer::handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '1999-01-01']], $sec)['result']['protocolVersion'] === McpServer::VERSIONS[0]);
ck('mcp: a notification gets no answer', McpServer::handle(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], $sec) === null);
$names = array_column(McpServer::handle(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'], $sec)['result']['tools'], 'name');
ck('mcp: the seven tools are listed, posting first', $names === ['create_diary', 'record_attendance', 'find_member', 'list_meetings', 'get_meeting', 'open_action_items', 'add_to_meeting']);   /* ADR 0139 */
$c = McpServer::handle(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => ['name' => 'create_diary', 'arguments' => ['title' => 'T', 'date' => '2025-05-06', 'summary' => 'S']]], $unv);
ck('mcp: an unverified account\'s create_diary is a tool error saying why', $c['result']['isError'] === true && str_contains($c['result']['content'][0]['text'], 'member'));
$c = McpServer::handle(['jsonrpc' => '2.0', 'id' => 4, 'method' => 'tools/call', 'params' => ['name' => 'create_diary', 'arguments' => ['title' => "Via MCP $sfx", 'date' => '2025-05-07', 'summary' => 'S']]], ['oauth_client' => 'Claude'] + $sec);
ck('mcp: create_diary posts as the token\'s member, recording the connector', $c['result']['isError'] === false && ($d = MeetingDiary::get((int) $c['result']['structuredContent']['id'])) && $d['via'] === 'mcp' && (int) $d['poster_id'] === (int) $sec['id']);
$c = McpServer::handle(['jsonrpc' => '2.0', 'id' => 5, 'method' => 'tools/call', 'params' => ['name' => 'find_member', 'arguments' => ['query' => "Ada Unique $sfx"]]], $sec);
ck('mcp: find_member finds', $c['result']['structuredContent']['members'][0]['id'] === (int) $ada['id']);
ck('mcp: an unknown tool and an unknown method are protocol errors', McpServer::handle(['jsonrpc' => '2.0', 'id' => 6, 'method' => 'tools/call', 'params' => ['name' => 'drop_tables']], $sec)['error']['code'] === -32602
   && McpServer::handle(['jsonrpc' => '2.0', 'id' => 7, 'method' => 'resources/list'], $sec)['error']['code'] === -32601);

/* ── The HTTP doors (each in its own PHP process: they exit) ── */
$door = static function (string $file, string $method, array $get = [], string $auth = '', string $body = ''): string {
    $boot = '$_SERVER["REMOTE_ADDR"]="10.' . random_int(1, 250) . '.' . random_int(1, 250) . '.' . random_int(1, 250) . '";$_SERVER["REQUEST_METHOD"]=' . var_export($method, true) . ';$_GET=' . var_export($get, true) . ';'
          . ($auth !== '' ? '$_SERVER["HTTP_AUTHORIZATION"]=' . var_export($auth, true) . ';' : '')
          . 'chdir(' . var_export(dirname($file), true) . ');require ' . var_export($file, true) . ';';
    $p = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', '-r', $boot], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    fwrite($pipes[0], $body); fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]); $err = (string) stream_get_contents($pipes[2]);
    if (str_contains($err, 'Fatal')) $out .= "\n[stderr] " . $err;
    proc_close($p);
    return (string) $out;
};
ck('mcp: no token, no tools: the sign-in error', str_contains($door(AV_ROOT . '/mcp.php', 'POST'), 'Sign in to Afrovanguard'));
ck('mcp: GET opens no stream', !str_contains($door(AV_ROOT . '/mcp.php', 'GET', [], 'Bearer ' . $tok2['access_token']), '"result"'));
foreach (['/oauth/authorize.php', '/oauth/connections.php', '/oauth/register.php', '/oauth/token.php'] as $f)
    ck("oauth: $f runs without a fatal error", !str_contains($door(AV_ROOT . $f, $f === '/oauth/authorize.php' || $f === '/oauth/connections.php' ? 'GET' : 'POST'), 'Fatal'));
ck('api: a bad token is refused', str_contains($door(AV_ROOT . '/integrations/meetings.php', 'POST', ['route' => 'diaries'], 'Bearer avat_nottoken'), 'access token'));
ck('api: an unknown route is a 404', str_contains($door(AV_ROOT . '/integrations/meetings.php', 'GET', ['route' => 'drop']), 'No such endpoint'));
ck('oauth: the metadata page serves both documents', str_contains($door(AV_ROOT . '/oauth/metadata.php', 'GET', ['kind' => 'as']), '"code_challenge_methods_supported":["S256"]')
   && str_contains($door(AV_ROOT . '/oauth/metadata.php', 'GET', ['kind' => 'resource']), '"resource":'));
$page = $door(AV_ROOT . '/certificates/commitment.php', 'GET', ['serial' => strtolower((string) $certBoss['serial'])]);
ck('meetdiary: the certificate can be checked by its number', str_contains($page, "Account Admin $sfx") && str_contains($page, '2025 Q2') && str_contains($page, 'Valid'));
ck('meetdiary: a wrong number is said to be wrong', str_contains($door(AV_ROOT . '/certificates/commitment.php', 'GET', ['serial' => 'AVC-0000000000-2025Q2']), 'No certificate has that number'));
$ht = (string) file_get_contents(AV_ROOT . '/.htaccess');
ck('routes: .htaccess passes the token and routes discovery before the .well-known pass-through, plus /api and /mcp',
   str_contains($ht, 'E=HTTP_AUTHORIZATION:%{HTTP:Authorization}') && strpos($ht, 'oauth-protected-resource') < strpos($ht, 'RewriteRule ^\.well-known/ - [L]')
   && str_contains($ht, 'integrations/meetings.php?route=$1') && str_contains($ht, 'RewriteRule ^mcp/?$ mcp.php'));
$rt = (string) file_get_contents(AV_ROOT . '/router.php');
ck('routes: the dev router mirrors them', str_contains($rt, "'/integrations/meetings.php'") && str_contains($rt, "'/mcp.php'") && str_contains($rt, "'/oauth/metadata.php'"));

/* ── The Studio ── */
$api = (string) file_get_contents(AV_ROOT . '/admin/api.php');
ck('studio: the meeting diary list and quarter are admin-only', (bool) preg_match("/managementOnly = \\[.*'meetdiary_list', 'meetdiary_quarter'/s", $api));
$list = MeetingDiary::recent();
$mine = array_values(array_filter($list, fn($x) => $x['id'] === $did))[0] ?? null;
ck('studio: the list shows who posted, how, and the counts', $mine && $mine['poster'] === "Sec Retary $sfx" && $mine['via'] === 'mcp' && $mine['counted'] >= 3 && $mine['unmatched'] === 1);

/* ── A break (lib/MemberBreak.php, ADR 0034): the roster is not expected at a meeting held in it ── */
MemberBreak::ensure();
$pdo->prepare("INSERT INTO member_breaks (user_id, source, starts_on, until_on, created_at) VALUES (?, 'self', '2025-05-01', '2025-05-31', ?)")->execute([(int) $roster['id'], gmdate('Y-m-d H:i:s')]);
$ro = MeetingDiary::quarter('2025-Q2')[(int) $roster['id']] ?? null;
ck('meetdiary: on a break, the roster is not expected at the May meeting, still at June\'s', $ro && $ro['meetings']['expected'] === 1);
$pdo->prepare('DELETE FROM member_breaks WHERE user_id = ?')->execute([(int) $roster['id']]);

/* ── A member's own standing and certificate (portal/commitment.php) ── */
$st = MeetingDiary::standing((int) $ada['id'], '2025-07-10');
ck('meetdiary: standing shows last quarter with its points', $st['previous']['quarter'] === '2025-Q2' && $st['previous']['cpi'] === 500 && $st['previous']['attendance_points'] + $st['previous']['delivery_points'] === 500);
ck('meetdiary: …and the certificate the cron issued, so no second one is offered', in_array('2025-Q2', array_column($st['certificates'], 'quarter'), true) && !$st['may_issue']);
ck('meetdiary: issuing it again is refused', MeetingDiary::issueOwn((int) $ada['id'], 'ada@x', '2025-07-10')['code'] === 'exists');
$pdo->prepare("DELETE FROM commitment_certificates WHERE user_id = ? AND quarter = '2025-Q2'")->execute([(int) $ada['id']]);
ck('meetdiary: without one, a member who qualified is offered it', MeetingDiary::standing((int) $ada['id'], '2025-07-10')['may_issue']);
$r = MeetingDiary::issueOwn((int) $ada['id'], 'ada@example.org', '2025-07-10');
ck('meetdiary: …and issues their own', $r['ok'] && $r['quarter'] === '2025-Q2' && MeetingDiary::certificate($r['serial'])['user_id'] == $ada['id']);
ck('meetdiary: …audited', (int) $pdo->query("SELECT COUNT(*) FROM lms_audit WHERE action = 'commitment_certificate_self' AND target = 'user:" . (int) $ada['id'] . "'")->fetchColumn() === 1);
ck('meetdiary: a member under 500 issues none', MeetingDiary::issueOwn((int) $roster['id'], 'r@x', '2025-07-10')['code'] === 'not_qualified');
ck('meetdiary: nobody signed in issues none', MeetingDiary::issueOwn(0, '', '2025-07-10')['code'] === 'auth');
ck('meetdiary: only the quarter that has ended: in June, Q2 is not issuable', MeetingDiary::issueOwn((int) $roster['id'], 'r@x', '2025-06-20')['ok'] === false);

/* ── A member posts their own meeting (ADR 0167) ── */
$mine = MeetingDiary::post($plain, ['title' => "Member meeting $sfx", 'date' => '2024-01-10', 'summary' => 'We met.']);
ck('member: a verified member posts their own meeting', $mine['ok'] && $mine['id'] > 0 && (int) MeetingDiary::get((int) $mine['id'])['poster_id'] === (int) $plain['id']);
$r = MeetingDiary::attend($plain, (int) $mine['id'], [['email' => "ada.$sfx@example.org"]]);
ck('member: their attendance record is kept but does not count until the secretariat records it', $r['ok'] && $r['matched'] && $r['matched'][0]['counted'] === false
    && (int) $pdo->query('SELECT counted FROM meeting_diary_attendance WHERE diary_id = ' . (int) $mine['id'] . ' AND member_id = ' . (int) $ada['id'])->fetchColumn() === 0);
$r = MeetingDiary::attend($sec, (int) $mine['id'], [['email' => "ada.$sfx@example.org"]]);
ck('member: the secretariat recording it makes it count', $r['ok'] && $r['matched'][0]['counted'] === true);
ck('member: they may not record attendance on a meeting someone else posted', (MeetingDiary::attend($plain, $did, [['name' => 'x']])['status'] ?? 0) === 403);
ck('member: nor add to it, but may add to their own', (MeetingFolders::addendum($plain, $did, 'follow_up', 'x')['status'] ?? 0) === 403 && MeetingFolders::addendum($plain, (int) $mine['id'], 'follow_up', 'Sent the slides.')['ok']);
$other = MeetingDiary::post($sec, ['title' => "Not theirs $sfx", 'date' => '2024-02-10', 'summary' => 'Closed.']);
ck('member: they read the meeting they posted, and the one they attended, not one they were not at', MeetingFolders::canRead($plain, (int) $mine['id']) && MeetingFolders::canRead($plain, $did) && !MeetingFolders::canRead($plain, (int) $other['id']));
$ids = array_map(static fn($m) => (int) ($m['id'] ?? 0), MeetingFolders::find($plain, ['query' => "Member meeting $sfx"])['meetings'] ?? MeetingFolders::find($plain, ['query' => "Member meeting $sfx"]));
ck('member: their own meeting shows in their list of meetings', in_array((int) $mine['id'], $ids, true));
$f = MeetingDiary::search($plain, "Ada Unique $sfx");
ck('member: search finds by name without emails, and not by email', $f['ok'] && $f['members'] && !isset($f['members'][0]['email']) && MeetingDiary::search($plain, "ada.$sfx@")['members'] === []);
$f = MeetingDiary::search($sec, "ada.$sfx@");
ck('member: the secretariat still searches by email and sees it', $f['ok'] && ($f['members'][0]['email'] ?? '') === "ada.$sfx@example.org");
$page = (string) file_get_contents(AV_ROOT . '/oauth/authorize.php');
ck('oauth: the way back to the app is a page, not a redirect a form CSP blocks', substr_count($page, '$back(McpOAuth::redirectWith') === 2 && !preg_match("/header\('Location: ' \. McpOAuth::redirectWith\(\\\$req\['redirect_uri'\], \['code'/", $page) && str_contains($page, 'http-equiv="refresh"'));

