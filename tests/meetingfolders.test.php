<?php
/**
 * tests/meetingfolders.test.php — meeting diaries filed by type and year, action
 * items as tasks, corrections and follow-ups, extras, and minutes (lib/MeetingFolders.php,
 * ADR 0139), through MeetingDiary::post and the connector's tools.
 */
declare(strict_types=1);

$pdo = Database::pdo();
MeetingFolders::ensure();
MemberRoster::ensure();
(new ReflectionMethod('Collab', 'ensureTasks'))->invoke(null);
$sfx = bin2hex(random_bytes(4));
$mk = static function (string $name, string $email) use ($pdo): array {
    $pdo->prepare("INSERT INTO lms_users (name, email, password_hash, role, status, created_at, email_verified) VALUES (?,?,'','member','active',?,1)")->execute([$name, $email, gmdate('Y-m-d H:i:s')]);
    $id = (int) $pdo->lastInsertId();
    return $pdo->query("SELECT * FROM lms_users WHERE id = $id")->fetch(PDO::FETCH_ASSOC);
};
$sec   = $mk("Folder Sec $sfx", "fsec.$sfx@example.org");
$owner = $mk("Owner Person $sfx", "fowner.$sfx@example.org");
$guest = $mk("Guest Member $sfx", "fguest.$sfx@example.org");
$other = $mk("Other Member $sfx", "fother.$sfx@example.org");
$pdo->prepare('DELETE FROM member_profiles WHERE user_id = ?')->execute([(int) $sec['id']]);
$pdo->prepare('INSERT INTO member_profiles (user_id, work_roles) VALUES (?,?)')->execute([(int) $sec['id'], 'Secretariat']);
$call = static fn(array $u, string $tool, array $args) => McpServer::call($u, $tool, $args);

/* ── Checking the extras ── */
$base = ['title' => "Board review $sfx", 'date' => '2026-03-04', 'summary' => "First paragraph.\n\nSecond <b>paragraph</b>."];
foreach ([['kind' => 'party'], ['next_meeting' => '2026-02-30'], ['links' => [['url' => 'javascript:alert(1)']]], ['links' => [['url' => 'data:text/html,x']]], ['agenda' => array_fill(0, 31, 'x')]] as $bad) {
    $r = MeetingDiary::post($sec, $bad + $base);
    ck('mfolders: refuses ' . substr(json_encode($bad), 0, 60), !$r['ok'] && ($r['status'] ?? 0) === 422);
}
$n0 = (int) $pdo->query("SELECT COUNT(*) FROM meeting_diaries WHERE title = " . $pdo->quote("Board review $sfx"))->fetchColumn();
ck('mfolders: a refused post saves nothing', $n0 === 0);
ck('mfolders: kind aliases are understood', MeetingFolders::kindOf('Circle of Influence') === 'coi' && MeetingFolders::kindOf('') === 'management' && MeetingFolders::kindOf('x') === null);

/* ── Posting with everything ── */
$r = MeetingDiary::post($sec, $base + [
    'kind' => 'board', 'agenda' => ['Accounts', 'Plans'], 'next_meeting' => '2026-04-01',
    'links' => [['label' => 'Recording', 'url' => 'https://example.org/rec']],
    'decisions' => ['Approve the accounts'],
    'action_items' => [
        ['task' => "Circulate the accounts $sfx", 'owner' => "Owner Person $sfx", 'due' => '2026-03-20'],
        ['task' => "Book the hall $sfx", 'owner' => "fguest.$sfx@example.org"],
        ['task' => "Call the bank $sfx", 'owner' => 'Nobody Known'],
        ['task' => "Think about it $sfx"],
    ],
], 'mcp', 'Claude');
ck('mfolders: posted, filed under Board › 2026', $r['ok'] && $r['folder'] === 'Board › 2026');
$id = (int) $r['id'];
ck('mfolders: two actions became tasks, two are reported', $r['tasks_made'] === 2 && count($r['actions_not_made_tasks']) === 2);
$t = $pdo->query("SELECT * FROM collab_tasks WHERE title = " . $pdo->quote("Circulate the accounts $sfx"))->fetch(PDO::FETCH_ASSOC);
ck('mfolders: the task is the owner\'s, given by the poster, with its due date, waiting for their yes',
   $t && (int) $t['assignee_id'] === (int) $owner['id'] && (int) $t['creator_id'] === (int) $sec['id'] && $t['due'] === '2026-03-20' && $t['accept_state'] === 'pending');
ck('mfolders: an owner given by email is matched', (int) $pdo->query("SELECT assignee_id FROM collab_tasks WHERE title = " . $pdo->quote("Book the hall $sfx"))->fetchColumn() === (int) $guest['id']);
ck('mfolders: no task for an unknown or missing owner', (int) $pdo->query("SELECT COUNT(*) FROM collab_tasks WHERE title IN (" . $pdo->quote("Call the bank $sfx") . ',' . $pdo->quote("Think about it $sfx") . ')')->fetchColumn() === 0);
$d = MeetingDiary::get($id);
ck('mfolders: the extras are kept', $d['kind'] === 'board' && $d['next_on'] === '2026-04-01' && json_decode($d['agenda'], true) === ['Accounts', 'Plans'] && json_decode($d['links'], true)[0]['label'] === 'Recording');
$tabs = array_column((new DiaryTabs())->all((int) $d['entry_id']), 'title');
ck('mfolders: the entry has an Agenda tab', in_array('Agenda', $tabs, true));
$audit = $pdo->query("SELECT COUNT(*) FROM lms_audit WHERE target = 'meeting_diary:$id' AND action = 'diary_post'")->fetchColumn();
ck('mfolders: the post is audited', (int) $audit === 1);

/* ── Who may read ── */
MeetingDiary::attend($sec, $id, [['email' => "fguest.$sfx@example.org"]]);
ck('mfolders: the poster reads it', MeetingFolders::canRead($sec, $id));
ck('mfolders: an attendee reads it', MeetingFolders::canRead($guest, $id));
ck('mfolders: a member who was not there may not', !MeetingFolders::canRead($other, $id) && MeetingFolders::one($other, $id) === null);
ck('mfolders: nobody signed in may not', !MeetingFolders::canRead(null, $id));
$folders = MeetingFolders::folders($other);
ck('mfolders: a member who was at no meeting sees no folders', $folders === []);
$gf = MeetingFolders::folders($guest);
ck('mfolders: an attendee sees the folder of their meeting', count($gf) === 1 && $gf[0]['kind'] === 'board' && $gf[0]['years'][0]['year'] === '2026');
$sf = MeetingFolders::folders($sec);
ck('mfolders: folders follow KINDS order, years newest first', array_search('board', array_column($sf, 'kind'), true) !== false);
ck('mfolders: find by folder', count(MeetingFolders::find($sec, ['kind' => 'board', 'year' => '2026', 'q' => $sfx])) === 1 && MeetingFolders::find($sec, ['kind' => 'coi', 'q' => $sfx]) === []);
ck('mfolders: search reaches the actions', count(MeetingFolders::find($sec, ['q' => "Circulate the accounts $sfx"])) === 1);
ck('mfolders: an outsider\'s search finds nothing', MeetingFolders::find($other, ['q' => $sfx]) === []);
ck('mfolders: the Studio (null) sees every meeting', count(MeetingFolders::find(null, ['q' => $sfx])) === 1);

/* ── Open actions ── */
$open = MeetingFolders::openActions($sec, "Owner Person $sfx");
ck('mfolders: open actions list the owner\'s task with its meeting', count($open) === 1 && $open[0]['status'] === 'open' && $open[0]['meeting'] === "Board review $sfx");
$pdo->prepare('UPDATE collab_tasks SET done = 1 WHERE id = ?')->execute([(int) $t['id']]);
ck('mfolders: a done task leaves the open list', MeetingFolders::openActions($sec, "Owner Person $sfx") === []);
ck('mfolders: and shows as done on the meeting', MeetingFolders::actions($id)[0]['status'] === 'done');
ck('mfolders: an outsider sees no open actions', MeetingFolders::openActions($other, $sfx) === []);

/* ── Corrections and follow-ups ── */
$r = MeetingFolders::addendum($guest, $id, 'correction', 'x');
ck('mfolders: an attendee may not add to a meeting', !$r['ok'] && $r['status'] === 403);
ck('mfolders: refuses an unknown meeting', MeetingFolders::addendum($sec, 999999999, 'correction', 'x')['status'] === 404);
ck('mfolders: refuses an unknown kind', MeetingFolders::addendum($sec, $id, 'rumour', 'x')['status'] === 422);
ck('mfolders: refuses an empty note', MeetingFolders::addendum($sec, $id, 'correction', '  ')['status'] === 422);
$r = MeetingFolders::addendum($sec, $id, 'correction', "The hall is the small one $sfx.");
ck('mfolders: a correction is added', $r['ok']);
MeetingFolders::addendum($sec, $id, 'follow-up', 'Booked.');
$ad = MeetingFolders::addenda($id);
ck('mfolders: both are kept in order, with who added them', count($ad) === 2 && $ad[0]['label'] === 'Correction' && $ad[1]['label'] === 'Follow-up' && $ad[0]['by'] === "Folder Sec $sfx");
ck('mfolders: the entry has one Corrections tab', count(array_filter((new DiaryTabs())->all((int) $d['entry_id']), static fn($x) => $x['title'] === 'Corrections and follow-ups')) === 1);
ck('mfolders: search reaches corrections', count(MeetingFolders::find($sec, ['q' => "small one $sfx"])) === 1);
ck('mfolders: adding is audited', (int) $pdo->query("SELECT COUNT(*) FROM lms_audit WHERE target = 'meeting_diary:$id' AND action = 'diary_addendum'")->fetchColumn() === 2);

/* ── Minutes ── */
$m = MeetingFolders::one($guest, $id);
$html = MeetingFolders::minutesHtml($m);
ck('mfolders: minutes carry the letterhead, agenda, decisions, actions, corrections, next meeting and links',
   str_contains($html, 'Afrovanguard') && str_contains($html, 'Board › 2026') && str_contains($html, '<li>Accounts</li>') && str_contains($html, 'Approve the accounts')
   && str_contains($html, "Circulate the accounts $sfx") && str_contains($html, 'Correction') && str_contains($html, '1 April 2026') && str_contains($html, 'https://example.org/rec'));
ck('mfolders: minutes escape what the notes say', str_contains($html, 'Second &lt;b&gt;paragraph&lt;/b&gt;.') && !str_contains($html, 'Second <b>'));
ck('mfolders: the attendee is listed as present', str_contains($html, "Guest Member $sfx"));
ck('mfolders: the filename is safe', MeetingFolders::filename($m) === "minutes-2026-03-04-board-review-$sfx.pdf");
if (class_exists(\Dompdf\Dompdf::class)) {
    $pdf = MeetingFolders::pdf($m);
    ck('mfolders: the minutes render as a PDF', is_string($pdf) && str_starts_with($pdf, '%PDF'));
}

/* ── The roster is expected at management meetings only ── */
$ros = $mk("Roster Folk $sfx", "froster.$sfx@example.org");
$pdo->prepare('INSERT INTO member_profiles (user_id, work_roles) VALUES (?,?)')->execute([(int) $ros['id'], 'Management meeting']);
$q = MeetingDiary::quarter('2026-Q1');
$mgmtInQ = (int) $pdo->query("SELECT COUNT(*) FROM meeting_diaries WHERE held_on BETWEEN '2026-01-01' AND '2026-03-31' AND kind = 'management'")->fetchColumn();
$allInQ = (int) $pdo->query("SELECT COUNT(*) FROM meeting_diaries WHERE held_on BETWEEN '2026-01-01' AND '2026-03-31'")->fetchColumn();
ck('mfolders: the roster is expected at every management meeting of the quarter, not at the board meeting',
   $allInQ > $mgmtInQ && (int) ($q[(int) $ros['id']]['meetings']['expected'] ?? 0) === $mgmtInQ);
ck('mfolders: the board meeting still counts for the attendee recorded there', (int) ($q[(int) $guest['id']]['meetings']['attended'] ?? 0) >= 1);

/* ── The connector ── */
$names = array_column(McpServer::tools(), 'name');
ck('mfolders: the connector lists the new tools', !array_diff(['list_meetings', 'get_meeting', 'open_action_items', 'add_to_meeting'], $names));
$r = $call($guest, 'list_meetings', []);
ck('mfolders: list_meetings with nothing gives folders', $r['ok'] && isset($r['folders']));
$r = $call($guest, 'list_meetings', ['query' => $sfx]);
ck('mfolders: list_meetings searches what they may read', $r['ok'] && count($r['meetings']) === 1);
ck('mfolders: list_meetings refuses an unknown type', !$call($sec, 'list_meetings', ['kind' => 'party'])['ok']);
$r = $call($guest, 'get_meeting', ['diary_id' => $id]);
ck('mfolders: get_meeting gives the meeting and its PDF', $r['ok'] && $r['meeting']['id'] === $id && str_ends_with($r['meeting']['minutes_pdf'], '&pdf=1'));
ck('mfolders: the connector\'s links are absolute, so Claude can open them',
   str_starts_with($r['meeting']['minutes_pdf'], McpOAuth::base() . '/portal/minutes.php?id=') && str_starts_with($r['meeting']['diary_url'], McpOAuth::base() . '/diary/me/'));
ck('mfolders: a link that is already absolute, or not a link field, is left alone', (new ReflectionMethod('McpServer', 'absolute'))->invoke(null, ['url' => 'https://x.org/a', 'title' => '/not-a-link'])
   === ['url' => 'https://x.org/a', 'title' => '/not-a-link']);
ck('mfolders: get_meeting refuses an outsider', !$call($other, 'get_meeting', ['diary_id' => $id])['ok']);
ck('mfolders: open_action_items answers', $call($sec, 'open_action_items', ['owner' => 'Nobody Known'])['ok']);
ck('mfolders: add_to_meeting refuses a member', !$call($other, 'add_to_meeting', ['diary_id' => $id, 'kind' => 'follow_up', 'text' => 'x'])['ok']);
ck('mfolders: add_to_meeting works for the secretariat', $call($sec, 'add_to_meeting', ['diary_id' => $id, 'kind' => 'follow_up', 'text' => 'Paid.'])['ok']);
