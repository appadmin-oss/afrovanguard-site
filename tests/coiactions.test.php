<?php
/**
 * tests/coiactions.test.php — the COI as actions, and a Lead's circle as theirs (ADR 0101).
 *
 * The owner: "The COI just seems like a bunch of words from the brief, no action.
 * Also, a member is considered with no circle when they are in a circle created by them."
 * Pinned: Circles::standing (a Lead's circle is theirs; the top is never sent to find a
 * circle above, never on the waiting list), partners paired however members came in,
 * a Lead's own first steps, and CoiActions: real actions linked to the forms.
 */
declare(strict_types=1);

/* These checks are about circles for one level, exactly (ADR 0132 lets one also take the levels below; circleform tests that). */
AvRules::save(['circles.reach_below' => '0'], 'test');
AvRules::save(['circles.generational' => '0'], 'test');   // this file proves the model where members open and ask (ADR 0132); generational.test.php proves ADR 0141

$db = Database::pdo();
Circles::ensure(); CircleSessions::ensure();
$sfx = random_int(100000, 999999);
$ladder = Levels::order(); $topL = (string) end($ladder);
$mk = function (string $name, string $level) use ($db, $sfx): int {
    $db->prepare('INSERT INTO lms_users (name, email, password_hash, status, email_verified) VALUES (?,?,?,?,1)')->execute([$name, strtolower(str_replace(' ', '.', $name)) . ".$sfx@example.com", 'x', 'active']);
    $id = (int) $db->lastInsertId(); Levels::set($id, $level, 'test'); return $id;
};
$circle = function (string $name, string $level, int $lead) use ($db): int {
    $db->prepare("INSERT INTO circles (name, lead_id, level, segment, status, created_at) VALUES (?,?,?,'org','open',?)")->execute([$name, $lead, $level, gmdate('Y-m-d H:i:s')]);
    return (int) $db->lastInsertId();
};
$seat = function (int $cid, int $uid, int $lead) use ($db): void {   /* a place put in by hand, as an import or old data would: no pairing run */
    $now = gmdate('Y-m-d H:i:s');
    $db->prepare("INSERT INTO mentorships (mentor_id, mentee_id, status, message, created_at, updated_at, segment, origin, circle_id) VALUES (?,?,'active','',?,?,'org','circle',?)")->execute([$lead, $uid, $now, $now, $cid]);
    $ms = (int) $db->lastInsertId();
    $db->prepare("INSERT INTO circle_members (circle_id, user_id, status, mentorship_id, joined_at, created_at) VALUES (?,?,'active',?,?,?)")->execute([$cid, $uid, $ms, $now, $now]);
};

$top   = $mk("Top Founder", $topL);
$lead  = $mk("Mid Lead", 'D');
$m1    = $mk("Seat One", 'C'); $m2 = $mk("Seat Two", 'C');
$nobody = $mk("No Circle", 'C');
$topC  = $circle("Founders $sfx", 'E', $top);
$midC  = $circle("Builders $sfx", 'C', $lead);

/* ── Standing ─────────────────────────────────────────────────────────── */
$s = Circles::standing($lead);
ck('standing: a Lead in no other circle is in a circle: their own', $s['state'] === 'lead' && $s['in_circle'] && (int) $s['led'][0]['id'] === $midC);
ck('standing: a Lead below the top is shown the circle above as their next step', $s['needs_above'] && !$s['top']);
$t = Circles::standing($top);
ck('standing: the top of the ladder leads, and is never sent to find a circle above', $t['top'] && $t['state'] === 'lead' && !$t['needs_above']);
ck('standing: someone in no circle and leading none has no circle', Circles::standing($nobody)['state'] === 'none' && !Circles::standing($nobody)['in_circle']);
$wait = function (string $name, string $level) use ($db, $sfx): int {   /* a member in the external pool, leading nothing */
    $db->prepare("INSERT INTO lms_users (name, email, password_hash, role, status, email_verified, created_at) VALUES (?,?,?,'member','active',1,?)")->execute([$name, strtolower(str_replace(' ', '.', $name)) . ".$sfx@example.com", 'x', gmdate('Y-m-d H:i:s')]);
    $id = (int) $db->lastInsertId(); Levels::set($id, $level, 'test'); return $id;
};
$topFree = $wait('Top Unled', $topL); $cFree = $wait('Waiting Member', 'C');
$unp = array_column(Circles::unplaced('external', 5000), 'id');
ck('waiting list: an ordinary member with no circle is on it; the top of the ladder never is (nobody can lead a circle for them)', in_array($cFree, $unp, true) && !in_array($topFree, $unp, true));

/* ── The top of the ladder leads at any level below (the owner: "The highest level can lead circles at any level below") */
Mentorship::becomeMentor($top, ['headline' => 'Founder', 'focus' => '', 'bio' => '', 'capacity' => 10, 'accepting' => true]);
$db->prepare("UPDATE mentor_profiles SET approval = 'approved' WHERE user_id = ?")->execute([$top]);
$db->prepare("UPDATE circles SET status = 'closed' WHERE id = ?")->execute([$topC]);   /* the one-circle cap is a separate rule */
$below = array_slice($ladder, 0, -1);
$why = array_map(static fn($l) => Circles::whyCannotLead($top, $l), $below);
ck('top: the level rule lets the top lead a circle at every level below theirs, the lowest included',
   count($below) > 1 && $why === array_fill(0, count($below), null));
ck('top: …and never at their own level (nobody can lead their peers)', str_contains((string) Circles::whyCannotLead($top, $topL), 'above the members'));
$db->prepare("UPDATE circles SET status = 'open' WHERE id = ?")->execute([$topC]);

/* ── Partners, however the members came in ─────────────────────────────── */
$seat($midC, $m1, $lead); $seat($midC, $m2, $lead);
ck('partners: two members seated by hand are paired the moment either looks', array_column(Circles::partnersOf($m1), 'id') === [$m2] && array_column(Circles::partnersOf($m2), 'id') === [$m1]);
ck('standing: a seated member is a member', Circles::standing($m1)['state'] === 'member');

/* ── A Lead's first steps ──────────────────────────────────────────────── */
$p = CoiOnboarding::forMember($top);
ck('first steps: a Lead gets the Lead\'s six, not "Join a circle"', ($p['role'] ?? '') === 'lead' && array_column($p['steps'], 'key') === CoiOnboarding::LEAD_STEPS && !in_array('Join a circle', array_column($p['steps'], 'title'), true));
$byKey = array_column($p['steps'], null, 'key');
ck('first steps: their circle counts as opened; seats come next, linked to their circle', $byKey['circle']['state'] === 'done' && $byKey['members']['url'] === '#circle-' . $topC);
ck('first steps: a member still gets the member\'s six', (CoiOnboarding::forMember($m1)['role'] ?? '') === 'member');

/* ── Actions ───────────────────────────────────────────────────────────── */
$keys = static fn(int $uid): array => array_column(CoiActions::for($uid), 'href', 'key');
$a = $keys($lead);
ck('actions: a Lead with members and nothing booked is asked to schedule, linked to the form', ($a['schedule-' . $midC] ?? '') === '#circle-' . $midC);
ck('actions: a Lead below the top is offered a circle above', ($a['above'] ?? '') === '#find-a-circle');
$ta = $keys($top);
ck('actions: the top Lead with no members is told so, and never sent to find a circle', isset($ta['fill-' . $topC]) && !isset($ta['above']) && !in_array('#find-a-circle', $ta, true));
$past = gmdate('Y-m-d H:i:s', time() - 2 * 86400);
$db->prepare("INSERT INTO circle_sessions (circle_id, lead_id, scheduled_at, duration_min, subject, created_at) VALUES (?,?,?,60,'Integrity',?)")->execute([$midC, $lead, $past, $past]);
$cs = (int) $db->lastInsertId();
foreach ($db->query("SELECT mentorship_id FROM circle_members WHERE circle_id = $midC AND status = 'active'")->fetchAll(PDO::FETCH_COLUMN) as $ms)
    $db->prepare("INSERT INTO mentor_sessions (mentorship_id, title, scheduled_at, circle_session_id, created_at) VALUES (?,?,?,?,?)")->execute([(int) $ms, 'Influence Session', $past, $cs, $past]);
$al = CoiActions::for($lead);
ck('actions: a held session nobody marked comes first, linked to the roll', ($al[0]['key'] ?? '') === 'mark-' . $midC && $al[0]['href'] === '#circle-' . $midC && $al[0]['tone'] === 'urgent');
$db->prepare("UPDATE mentor_sessions SET attendance = 'attended' WHERE circle_session_id = ?")->execute([$cs]);
$ak = $keys($lead);
ck('actions: once marked, the commitments to record come next', isset($ak['commit-' . $midC]) && !isset($ak['mark-' . $midC]));
$r = CircleSessions::commit($lead, $cs, $m2, 'Call two mentees before Friday', '');
$chk = array_values(array_filter(CoiActions::for($m1), static fn($x) => str_starts_with($x['key'], 'checkin-')));
ck('actions: a partner\'s open commitment asks the member to check in on it, by name', ($r['ok'] ?? false) && count($chk) === 1 && str_contains($chk[0]['title'], 'Seat Two') && str_contains($chk[0]['detail'], 'Call two mentees') && $chk[0]['href'] === '#my-circle');
ck('actions: the member whose commitment it is gets no check-in on themselves', !array_filter(CoiActions::for($m2), static fn($x) => str_starts_with($x['key'], 'checkin-')));
ck('actions: never more than six, most urgent first', count(CoiActions::for($lead)) <= CoiActions::MAX);

/* ── The pages ─────────────────────────────────────────────────────────── */
$view = (string) file_get_contents(AV_ROOT . '/portal/views/mentorship.php');
$hub  = (string) file_get_contents(AV_ROOT . '/coi/_hub.php');
ck('page: "What to do now" draws the actions, each a link to its form', str_contains($view, 'CoiActions::for($coiUid)') && str_contains($view, 'id="coiDoH">What to do now') && str_contains($view, 'href="<?= e($da[\'href\']) ?>"'));
ck('page: a Lead\'s own circle is "Your circle", with Manage and Post', str_contains($view, "elseif (\$coiLeadOnly)") && str_contains($view, 'Manage my circle') && str_contains($view, 'Post to my circle'));
ck('page: a Lead with nothing booked gets "Schedule a session", not "your Lead sends it"', str_contains($view, '>Schedule a session</a>'));
ck('hub: Find a circle does not tell the top they can join one', str_contains($hub, '<?php if (!$hubStand[\'top\'] && !Circles::generational()): ?> You can join any circle open to you.'));
ck('hub: My circle names the Lead\'s circle; the top is told why they lead', str_contains($hub, "Your circle: <?= e(\$hl['name']) ?>") && str_contains($hub, 'you can open circles at any level below yours'));
