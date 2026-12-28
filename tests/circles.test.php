<?php
/**
 * tests/circles.test.php — Circles of Influence (lib/Circles.php, ADR 0013).
 *
 * ── WHAT IS WORTH PINNING HERE ──────────────────────────────────────────────
 *   • A place in a circle IS a mentorship with the Lead. If the row is not
 *     made on accept and ended on leave, every engine that reads mentorships
 *     (levels, promotion, consistency) silently stops counting circles.
 *   • Every refusal: who may lead, who may ask, the seat limit, one circle at
 *     a time, the level and pool a circle is for.
 *   • Accountability partners in joining order, re-made when someone leaves,
 *     and the Lead's own groups kept.
 *
 * Run via tests/run.php (provides ck() and reset_users()).
 */
declare(strict_types=1);

/* These checks are about circles for one level, exactly (ADR 0132 lets one also take the levels below; circleform tests that). */
AvRules::save(['circles.reach_below' => '0'], 'test');
AvRules::save(['circles.generational' => '0'], 'test');   // this file proves the model where members open and ask (ADR 0132); generational.test.php proves ADR 0141

reset_users();
$db = Database::pdo();
Circles::ensure();
foreach (['circles', 'circle_members', 'mentorships', 'mentor_profiles'] as $t) {
    try { $db->exec('DELETE FROM ' . $t); } catch (Throwable $e) {}
}

$dom = defined('AV_ORG_DOMAIN') ? AV_ORG_DOMAIN : 'afrovanguard.org.ng';
$user = function (int $id, string $name, string $level, bool $org = true) use ($db, $dom): int {
    $db->prepare('INSERT INTO lms_users (id,name,email,password_hash) VALUES (?,?,?,?)')
       ->execute([$id, $name, 'c' . $id . '@' . ($org ? $dom : 'example.com'), 'x']);
    Levels::set($id, $level, 'test');
    return $id;
};
$approve = function (int $id) use ($db): void {
    Mentorship::becomeMentor($id, ['headline' => 'Circle Lead', 'focus' => '', 'bio' => '', 'capacity' => 10, 'accepting' => true]);
    $db->prepare("UPDATE mentor_profiles SET approval = 'approved' WHERE user_id = ?")->execute([$id]);
};
$pairOf = function (int $circle, int $uid) use ($db): int {
    $st = $db->prepare("SELECT pair_no FROM circle_members WHERE circle_id = ? AND user_id = ? AND status = 'active'");
    $st->execute([$circle, $uid]);
    return (int) $st->fetchColumn();
};
$rowOf = function (int $circle, int $uid) use ($db): int {
    $st = $db->prepare("SELECT id FROM circle_members WHERE circle_id = ? AND user_id = ? AND status = 'pending'");
    $st->execute([$circle, $uid]);
    return (int) $st->fetchColumn();
};

$lead  = $user(500, 'Lead Bisi', 'B');
$peer  = $user(501, 'Peer Lead', 'A');      // same level as the members
$nolic = $user(502, 'Unapproved', 'C');     // high level, no approved profile
$approve($lead); $approve($peer);
Mentorship::becomeMentor($nolic, ['headline' => 'Not yet', 'focus' => '', 'bio' => '', 'capacity' => 3, 'accepting' => true]);

/* ── who may lead ───────────────────────────────────────────────────────── */
ck('lead: an unapproved mentor cannot open a circle', !Circles::open($nolic, ['name' => 'X', 'level' => 'A'])['ok']);
ck('lead: a Lead must be a level above the members', !Circles::open($peer, ['name' => 'Same level', 'level' => 'A'])['ok']);
ck('lead: a level that is not on the ladder is refused', !Circles::open($lead, ['name' => 'Bad', 'level' => 'Z'])['ok']);
ck('lead: a circle needs a name', !Circles::open($lead, ['name' => '  ', 'level' => 'A'])['ok']);
$o = Circles::open($lead, ['name' => 'Ikeja Builders', 'level' => 'A', 'meets' => 'Saturdays', 'focus' => 'leadership, civics']);
ck('lead: an approved mentor a level up opens a circle', !empty($o['ok']));
$cid = (int) ($o['id'] ?? 0);
ck('lead: one open circle each by default', !Circles::open($lead, ['name' => 'Second', 'level' => 'A'])['ok']);

/* ── who may ask ────────────────────────────────────────────────────────── */
$m = [];
foreach ([1, 2, 3, 4, 5, 6] as $i) $m[$i] = $user(510 + $i, 'Member ' . $i, 'A');
$wrongLevel = $user(530, 'Wrong Level', 'O');
$outsider   = $user(531, 'Outside Pool', 'A', false);

ck('find: the circle shows for a member at its level', count(array_filter(Circles::findFor($m[1]), fn($c) => $c['id'] === $cid)) === 1);
ck('find: not shown to a member at another level', !array_filter(Circles::findFor($wrongLevel), fn($c) => $c['id'] === $cid));
ck('find: not shown outside the pool', !array_filter(Circles::findFor($outsider), fn($c) => $c['id'] === $cid));
ck('ask: refused at another level', !Circles::ask($wrongLevel, $cid, '')['ok']);
ck('ask: refused outside the pool', !Circles::ask($outsider, $cid, '')['ok']);
ck('ask: the Lead cannot ask to join their own circle', !Circles::ask($lead, $cid, '')['ok']);
ck('ask: a circle that does not exist is refused', !Circles::ask($m[1], 99999, '')['ok']);
ck('ask: a member asks to join', Circles::ask($m[1], $cid, 'I want to grow')['ok']);
ck('ask: asking twice is refused', !Circles::ask($m[1], $cid, '')['ok']);
ck('mine: a request shows as pending', (Circles::mine($m[1])['my_status'] ?? '') === 'pending');
/* The portal's Circle of Influence page and Today show these (Circles::waiting). */
$cw = Circles::waiting($lead);
ck('waiting: the Lead sees the join request, with who asked and the note', count($cw['to_answer']['circle']) === 1
   && $cw['to_answer']['circle'][0]['circle_id'] === $cid && $cw['to_answer']['circle'][0]['note'] === 'I want to grow' && $cw['total'] >= 1);
$cwm = Circles::waiting($m[1]);
ck('waiting: the member sees the circle they are waiting on, and has nothing to answer', ($cwm['asked']['circle']['id'] ?? 0) === $cid && $cwm['to_answer']['circle'] === [] && $cwm['total'] === 0);
ck('waiting: somebody else sees none of it', Circles::waiting($wrongLevel)['to_answer']['circle'] === [] && Circles::waiting($wrongLevel)['asked']['circle'] === null);

/* ── answering ──────────────────────────────────────────────────────────── */
$r1 = $rowOf($cid, $m[1]);
ck('respond: only the Lead may answer', !Circles::respond($peer, $r1, true)['ok']);
$acc = Circles::respond($lead, $r1, true);
ck('respond: the Lead accepts', !empty($acc['ok']));
$ms = $db->prepare('SELECT * FROM mentorships WHERE id = ?'); $ms->execute([(int) ($acc['mentorship_id'] ?? 0)]);
$row = $ms->fetch(PDO::FETCH_ASSOC) ?: [];
ck('mentorship: accepting makes an active mentorship with the Lead', ($row['status'] ?? '') === 'active' && (int) $row['mentor_id'] === $lead && (int) $row['mentee_id'] === $m[1]);
ck('mentorship: it is marked as a circle place', ($row['origin'] ?? '') === 'circle' && (int) $row['circle_id'] === $cid);
ck('mentorship: the member sees it among their mentors, marked circle', count(array_filter(Mentorship::myMentors($m[1]), fn($x) => $x['origin'] === 'circle' && $x['circle_id'] === $cid)) === 1);
ck('respond: an answered request cannot be answered again', !Circles::respond($lead, $r1, true)['ok']);
ck('partners: one member alone has no partner', $pairOf($cid, $m[1]) === 0 && Circles::partnersOf($m[1]) === []);

/* Decline. */
Circles::ask($m[6], $cid, '');
ck('respond: the Lead declines', Circles::respond($lead, $rowOf($cid, $m[6]), false)['ok']);
ck('respond: a declined member has no place', Circles::placeOf($m[6]) === null);

/* Fill to five, pairing in joining order. */
foreach ([2, 3, 4, 5] as $i) { Circles::ask($m[$i], $cid, ''); Circles::respond($lead, $rowOf($cid, $m[$i]), true); }
ck('partners: 1 and 2 are partners', $pairOf($cid, $m[1]) === $pairOf($cid, $m[2]) && $pairOf($cid, $m[1]) > 0);
ck('partners: 3 and 4 are partners', $pairOf($cid, $m[3]) === $pairOf($cid, $m[4]) && $pairOf($cid, $m[3]) !== $pairOf($cid, $m[1]));
ck('partners: the fifth makes the last pair a three', $pairOf($cid, $m[5]) === $pairOf($cid, $m[3]));
ck('partners: partnersOf names the others in the group', array_column(Circles::partnersOf($m[5]), 'id') === [$m[3], $m[4]]);

/* Seat limit. */
ck('ask: a full circle is refused', !Circles::ask($m[6], $cid, '')['ok']);
$db->prepare("INSERT INTO circle_members (circle_id,user_id,status,note,created_at) VALUES (?,?,'pending','',?)")->execute([$cid, $m[6], gmdate('Y-m-d H:i:s')]);
ck('respond: accepting into a full circle is refused', !Circles::respond($lead, $rowOf($cid, $m[6]), true)['ok']);
$db->prepare("DELETE FROM circle_members WHERE circle_id = ? AND user_id = ? AND status = 'pending'")->execute([$cid, $m[6]]);

/* One circle at a time. */
$lead2 = $user(540, 'Second Lead', 'C'); $approve($lead2);
$o2 = Circles::open($lead2, ['name' => 'Yaba Circle', 'level' => 'A']);
$cid2 = (int) ($o2['id'] ?? 0);
ck('one circle: a member already in a circle cannot ask another', !Circles::ask($m[1], $cid2, '')['ok']);
ck('one circle: a waiting member cannot ask a second', Circles::ask($m[6], $cid2, '')['ok'] && !Circles::ask($m[6], $cid, '')['ok']);
ck('leave: a waiting member withdraws', !empty(Circles::leave($m[6])['withdrawn']) && Circles::placeOf($m[6]) === null);

/* ── the Lead sets partners by hand ─────────────────────────────────────── */
ck('pairs: a group of one is refused', !Circles::setPairs($lead, $cid, [$m[1] => 1, $m[2] => 2, $m[3] => 2, $m[4] => 3, $m[5] => 3])['ok']);
ck('pairs: leaving a member out is refused', !Circles::setPairs($lead, $cid, [$m[1] => 1, $m[2] => 1])['ok']);
ck('pairs: a non-member is refused', !Circles::setPairs($lead, $cid, [$m[1] => 1, $m[2] => 1, $m[3] => 2, $m[4] => 2, $m[6] => 2])['ok']);
ck('pairs: only the Lead may set them', !Circles::setPairs($peer, $cid, [$m[1] => 1, $m[5] => 1, $m[2] => 2, $m[3] => 2, $m[4] => 2])['ok']);
ck('pairs: the Lead sets 1+5 and 2+3+4', Circles::setPairs($lead, $cid, [$m[1] => 1, $m[5] => 1, $m[2] => 2, $m[3] => 2, $m[4] => 2])['ok']);
ck('pairs: the hand-set groups hold', $pairOf($cid, $m[1]) === $pairOf($cid, $m[5]) && $pairOf($cid, $m[2]) === $pairOf($cid, $m[4]));

/* ── leaving and removal ────────────────────────────────────────────────── */
$msId = function (int $uid) use ($db, $cid): int {
    $st = $db->prepare('SELECT mentorship_id FROM circle_members WHERE circle_id = ? AND user_id = ? ORDER BY id DESC LIMIT 1');
    $st->execute([$cid, $uid]); return (int) $st->fetchColumn();
};
$status = function (int $id) use ($db): string { $st = $db->prepare('SELECT status FROM mentorships WHERE id = ?'); $st->execute([$id]); return (string) $st->fetchColumn(); };

$leaver = $msId($m[1]);
ck('leave: a member leaves', Circles::leave($m[1], 'Moving city')['ok']);
ck('leave: their mentorship with the Lead ends', $status($leaver) === 'ended');
ck('leave: their former partner is not left alone', $pairOf($cid, $m[5]) > 0 && count(Circles::partnersOf($m[5])) >= 1);
ck('leave: they take the latest joiner of the three', array_column(Circles::partnersOf($m[5]), 'id') === [$m[4]]);
ck('leave: the rest of the three stays a pair', $pairOf($cid, $m[2]) === $pairOf($cid, $m[3]) && $pairOf($cid, $m[2]) !== $pairOf($cid, $m[5]));
ck('leave: a member not in a circle is told so', !Circles::leave($m[1])['ok']);

ck('remove: a reason is required', !Circles::remove($lead, $cid, $m[2], '')['ok']);
ck('remove: only the Lead may remove', !Circles::remove($peer, $cid, $m[2], 'Missed every session')['ok']);
$gone = $msId($m[2]);
ck('remove: the Lead removes with a reason', Circles::remove($lead, $cid, $m[2], 'Missed every session')['ok']);
ck('remove: the mentorship ends', $status($gone) === 'ended');
$st = $db->prepare("SELECT status, reason FROM circle_members WHERE circle_id = ? AND user_id = ? ORDER BY id DESC LIMIT 1"); $st->execute([$cid, $m[2]]);
$rm = $st->fetch(PDO::FETCH_ASSOC) ?: [];
ck('remove: the reason is kept', ($rm['status'] ?? '') === 'removed' && ($rm['reason'] ?? '') === 'Missed every session');
ck('remove: a non-member cannot be removed', !Circles::remove($lead, $cid, $m[6], 'Not here at all')['ok']);

/* ── closing ────────────────────────────────────────────────────────────── */
Circles::ask($m[1], $cid, '');   // pending at close time
$left = array_map($msId, [$m[3], $m[4], $m[5]]);
ck('close: only the Lead may close', !Circles::close($peer, $cid)['ok']);
ck('close: the Lead closes', Circles::close($lead, $cid, 'Term over')['ok']);
ck('close: every place ends', array_map($status, $left) === ['ended', 'ended', 'ended']);
ck('close: waiting requests are declined', Circles::placeOf($m[1]) === null);
ck('close: a closed circle refuses requests', !Circles::ask($m[6], $cid, '')['ok']);
ck('close: a closed circle is not listed', !array_filter(Circles::findFor($m[6]), fn($c) => $c['id'] === $cid));
ck('close: the Lead may open a new circle', Circles::open($lead, ['name' => 'Next term', 'level' => 'A'])['ok']);

/* ── rules ──────────────────────────────────────────────────────────────── */
ck('rules: default size is 5', Circles::size() === 5);
ck('rules: default lead gap is 1', Circles::leadGap() === 1);
ck('rules: one circle per member by default', Circles::oneCircle());

/* ── the page ───────────────────────────────────────────────────────────── */
$page = (string) file_get_contents(AV_ROOT . '/coi/_hub.php');   // /coi/ now lives in the portal (ADR 0095)
ck('page: "Find a circle" replaces "Find a mentor"', str_contains($page, "'Find a circle'") && !str_contains($page, 'Find a mentor'));
ck('page: a member sees their COI partner', str_contains($page, 'COI partner'));
foreach (['how-it-works.php', 'portal/views/coi.php', 'lib/SiteSearch.php'] as $f) {
    ck('copy: no "Find a mentor" left in ' . $f, !str_contains((string) file_get_contents(AV_ROOT . '/' . $f), 'Find a mentor'));
}

/* ── the page renders, for a member, a Lead and someone with no circle ─── */
$actAs = function (?int $id) use ($db): void {
    $r = new ReflectionClass('LmsAuth');
    $u = null;
    if ($id !== null) { $st = $db->prepare('SELECT * FROM lms_users WHERE id = ?'); $st->execute([$id]); $u = $st->fetch(PDO::FETCH_ASSOC) ?: null; }
    $r->setStaticPropertyValue('checked', true);
    $r->setStaticPropertyValue('cache', $u);
};
$cid3 = (int) (Circles::open($lead2, ['name' => 'Page Circle', 'level' => 'A', 'meets' => 'Sundays'])['id'] ?? 0);
if ($cid3 === 0) {   // lead2 already leads Yaba Circle; use it
    $st = $db->prepare("SELECT id FROM circles WHERE lead_id = ? AND status = 'open'"); $st->execute([$lead2]); $cid3 = (int) $st->fetchColumn();
}
foreach ([$m[3], $m[4]] as $x) { Circles::ask($x, $cid3, 'Page test'); Circles::respond($lead2, $rowOf($cid3, $x), true); }
Circles::ask($m[5], $cid3, 'Waiting');

$actAs($m[3]);
$html = render_page(AV_ROOT . '/coi/_hub.php');
ck('render: a member sees "Your circle"', str_contains($html, 'Your circle'));
ck('render: a member sees their partner by name', str_contains($html, 'COI partner') && str_contains($html, 'Member 4'));
ck('render: a member has a Leave circle button', str_contains($html, '>Leave circle<'));
ck('render: the circle place is not listed again under "Your mentors"', !str_contains($html, 'Your mentors'));

$actAs($lead2);
$html = render_page(AV_ROOT . '/coi/_hub.php');
ck('render: the Lead sees their circle', str_contains($html, 'You lead:'));
ck('render: the Lead can accept a waiting request', str_contains($html, '>Accept request<') && str_contains($html, '>Decline request<'));
ck('render: the Lead can remove a member and close the circle', str_contains($html, '>Remove member<') && str_contains($html, '>Close circle<'));

$actAs($m[6]);
$html = render_page(AV_ROOT . '/coi/_hub.php');
ck('render: someone with no circle sees Find a circle', str_contains($html, 'id="find-a-circle"') && str_contains($html, '>Find a circle<'));

$actAs($lead);
$html = render_page(AV_ROOT . '/coi/_hub.php');
ck('render: a Lead at their limit is told why, with no form', str_contains($html, '>Start a circle<') && str_contains($html, 'the most one person may lead') && !str_contains($html, '>Start circle<'));
$st = $db->prepare("SELECT id FROM circles WHERE lead_id = ? AND status = 'open'"); $st->execute([$lead]);
Circles::close($lead, (int) $st->fetchColumn());
$html = render_page(AV_ROOT . '/coi/_hub.php');
ck('render: an approved mentor under the limit gets the form', str_contains($html, '>Start circle<') && str_contains($html, '<option value="A">'));
$actAs($m[6]);
ck('render: a member who is not an approved mentor gets no form', !str_contains(render_page(AV_ROOT . '/coi/_hub.php'), '>Start circle<'));
$actAs(null);

/* The requests were only on /coi/: the portal's Circle of Influence page and Today now show them. */
$mvSrc = (string) file_get_contents(AV_ROOT . '/portal/views/mentorship.php');
ck('portal: the Circle of Influence page lists the requests, with Accept and Decline', str_contains($mvSrc, 'Circles::waiting($coiUid)') && str_contains($mvSrc, '$coiUid  = (int) $u[\'id\']')
   && str_contains($mvSrc, 'data-coi-respond') && str_contains($mvSrc, 'Accept request'));
/* A mentor request is answered on the page. It used to link to /coi/mentor/?v=requests, which
   a member with no mentor profile cannot open: they were shown "Become a mentor" instead. */
ck('portal: a mentor request is answered in place, not sent to the mentor portal', str_contains($mvSrc, 'data-mentor-respond') && !str_contains($mvSrc, '/coi/mentor/?v=requests')
   && str_contains((string) file_get_contents(AV_ROOT . '/portal/coi-requests.js'), "'respond'"));
ck('portal: Today counts them under Needs you', str_contains((string) file_get_contents(AV_ROOT . '/portal/views/today.php'), "Circles::waiting((int) \$u['id'])"));
ck('portal: answering posts the same call /coi/ makes', str_contains((string) file_get_contents(AV_ROOT . '/portal/coi-requests.js'), "'/coi/api.php?action=' + (mentor ? 'respond' : 'circle_respond')"));
