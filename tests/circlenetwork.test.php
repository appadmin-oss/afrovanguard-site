<?php
/**
 * tests/circlenetwork.test.php — the network view (lib/CircleNetwork.php, COI Phase 8, ADR 0020).
 *
 * ── WHAT IS WORTH PINNING HERE ──────────────────────────────────────────────
 *   • A circle's parent is the circle its Lead sits in; else the one they were
 *     nominated from; else it is a first-generation root. Loops never hang.
 *   • The network names circles and Leads, never a member.
 *   • Impact is totals only: no names, nothing from private or Lead-only entries,
 *     and every count from 1 to 2 comes back as "fewer than 3".
 *
 * Run via tests/run.php (provides ck() and reset_users()).
 */
declare(strict_types=1);

/* These checks are about circles for one level, exactly (ADR 0132 lets one also take the levels below; circleform tests that). */
AvRules::save(['circles.reach_below' => '0'], 'test');
AvRules::save(['circles.generational' => '0'], 'test');   // this file proves the model where members open and ask (ADR 0132); generational.test.php proves ADR 0141

reset_users();
$db = Database::pdo();
LeadershipPath::ensure(); InfluenceJournal::ensure(); Commitments::ensure();
foreach (['circles', 'circle_members', 'circle_sessions', 'mentorships', 'mentor_sessions', 'mentor_profiles', 'circle_nominations', 'influence_journal', 'commitments'] as $t) {
    try { $db->exec('DELETE FROM ' . $t); } catch (Throwable $e) {}
}
MemberVerification::state(1);
$dom = defined('AV_ORG_DOMAIN') ? AV_ORG_DOMAIN : 'afrovanguard.org.ng';
$user = function (int $id, string $name, string $level) use ($db, $dom): int {
    $db->prepare("INSERT INTO lms_users (id,name,email,password_hash,role,status,created_at) VALUES (?,?,?,?,'member','active',?)")
       ->execute([$id, $name, 'cn' . $id . '@' . $dom, 'x', gmdate('Y-m-d H:i:s', time() - 86400 * 100)]);
    Levels::set($id, $level, 'test');
    return $id;
};
$lead = function (int $id, string $name, string $level) use ($user, $db): int {
    $user($id, $name, $level);
    Mentorship::becomeMentor($id, ['headline' => 'Lead', 'focus' => '', 'bio' => '', 'capacity' => 10, 'accepting' => true]);
    $db->prepare("UPDATE mentor_profiles SET approval = 'approved' WHERE user_id = ?")->execute([$id]);
    return $id;
};

/* Generation 1: Root (D) leads a circle at C with two Leads in it.
   Generation 2: those two Leads (C) lead circles at B.
   Generation 3: a Lead (B) in one of them leads a circle at A.
   A separate root with nobody above it. */
$root = $lead(1001, 'Root Lead', 'D');
$g1 = (int) Circles::open($root, ['name' => 'First Circle', 'level' => 'C'])['id'];
$l2a = $lead(1002, 'Second A', 'C'); $l2b = $lead(1003, 'Second B', 'C');
Circles::staffPlace($l2a, $g1, 'test'); Circles::staffPlace($l2b, $g1, 'test');
$g2a = (int) Circles::open($l2a, ['name' => 'Second Circle A', 'level' => 'B'])['id'];
$g2b = (int) Circles::open($l2b, ['name' => 'Second Circle B', 'level' => 'B'])['id'];
$l3 = $lead(1004, 'Third Lead', 'B');
Circles::staffPlace($l3, $g2a, 'test');
$g3 = (int) Circles::open($l3, ['name' => 'Third Circle', 'level' => 'A'])['id'];
$kids = [];
foreach ([1011, 1012, 1013] as $k) { $kids[] = $user($k, 'Private Member ' . $k, 'A'); Circles::staffPlace($k, $g3, 'test'); }
$other = $lead(1005, 'Other Root', 'C');
$solo = (int) Circles::open($other, ['name' => 'Separate Circle', 'level' => 'B'])['id'];

$t = CircleNetwork::tree('org');
$c = $t['circles'];
ck('tree: every open circle is in it', count($c) === 5);
ck('tree: a circle\'s parent is the circle its Lead sits in', $c[$g2a]['parent'] === $g1 && $c[$g2b]['parent'] === $g1 && $c[$g3]['parent'] === $g2a);
ck('tree: a Lead in no circle makes a root', $c[$g1]['parent'] === 0 && $c[$solo]['parent'] === 0 && count($t['roots']) === 2);
ck('tree: generations count down the chain', $c[$g1]['generation'] === 1 && $c[$g2a]['generation'] === 2 && $c[$g3]['generation'] === 3 && $c[$solo]['generation'] === 1);
ck('tree: totals per generation', $t['generations'][1]['circles'] === 2 && $t['generations'][2]['circles'] === 2 && $t['generations'][2]['members'] === 1 && $t['generations'][3]['members'] === 3);
ck('tree: children listed under their parent', $c[$g1]['children'] === [$g2a, $g2b]);
$json = json_encode($t);
ck('tree: no member is named', !str_contains($json, 'Private Member') && !str_contains($json, '@'));
ck('tree: Leads are named', str_contains($json, 'Third Lead'));
ck('chain: a member sees their own circle and every one above', CircleNetwork::chainOf($kids[0], $t) === [$g3, $g2a, $g1]);
ck('chain: a Lead also sees the circle they lead', in_array($g2a, CircleNetwork::chainOf($l3, $t), true) && in_array($g3, CircleNetwork::chainOf($l3, $t), true));

/* Reach, the viewer panel and highlights. */
ck('reach: circles and members that grew from a circle', $c[$g1]['reach'] === 3 && $c[$g1]['reach_members'] === 4 && $c[$g2a]['reach'] === 1 && $c[$g3]['reach'] === 0);
$v = CircleNetwork::forViewer($kids[0], $t);
ck('viewer: a member sees the path from the first circle down to theirs', $v['circle'] === $g3 && $v['path'] === [$g1, $g2a, $g3] && $v['generation'] === 3);
ck('viewer: a member in a circle is pointed to their journey', $v['led'] === [] && $v['open_to_me'] === [] && str_contains($v['next']['href'], '#journey'));
ck('viewer: no member is named', !str_contains(json_encode($v), 'Private Member'));
$v = CircleNetwork::forViewer($l3, $t);
ck('viewer: a Lead with free seats is pointed to their circle', $v['led'] === [$g3] && $v['next']['href'] === '/coi/#circle-' . $g3 && str_contains($v['next']['text'], '2 open seats'));
$v = CircleNetwork::forViewer($root, $t);
ck('viewer: a Lead\'s reach counts every circle and member below', $v['reach_circles'] === 3 && $v['reach_members'] === 6);
$seeker = $user(1020, 'Seeker', 'B');
$v = CircleNetwork::forViewer($seeker, $t);
ck('viewer: circles at your level with room are open to you', count($v['open_to_me']) === 3 && !in_array($g1, $v['open_to_me'], true) && str_contains($v['next']['text'], '3 circles') && str_contains($v['next']['href'], '#find-a-circle'));
Circles::ask($seeker, $solo, 'Hello');
$v = CircleNetwork::forViewer($seeker, CircleNetwork::tree('org'));
ck('viewer: a pending request is shown, nothing else offered', $v['pending'] === $solo && $v['open_to_me'] === [] && str_contains($v['next']['text'], 'Separate Circle'));
$v = CircleNetwork::forViewer($user(1021, 'Nobody Fits', 'F'), $t);
ck('viewer: with nothing open, the member is told staff will place them', $v['open_to_me'] === [] && str_contains($v['next']['text'], 'No circle open to you'));
$hl = CircleNetwork::highlights($t, ['kept' => 0, 'solutions' => 0, 'territories' => []]);
ck('highlights: how far the chain has grown', str_contains($hl[0], '3 of 5 circles grew from another circle, 3 generations deep'));
ck('highlights: circles with room', in_array('5 circles have room for new members.', $hl, true));
$hl = CircleNetwork::highlights($t, ['kept' => 20, 'solutions' => 5, 'territories' => [
    ['label' => 'Family', 'kept' => 4], ['label' => 'Community', 'kept' => 9], ['label' => 'School', 'kept' => null]]]);
ck('highlights: the top territories, hidden counts left out', in_array('Most commitments were kept in Community, then Family.', $hl, true));
ck('highlights: share of community solutions', in_array('5 of 20 kept commitments (25%) were community solutions.', $hl, true));
ck('highlights: hidden totals give no share', !array_filter(CircleNetwork::highlights($t, ['kept' => null, 'solutions' => null, 'territories' => []]), static fn($h) => str_contains($h, '%')));

/* A deployed Lead outside any circle hangs under the circle they were nominated from. */
$dep = $lead(1006, 'Deployed Lead', 'B');
$gd = (int) Circles::open($dep, ['name' => 'Deployed Circle', 'level' => 'A'])['id'];
$db->prepare("INSERT INTO circle_nominations (member_id, lead_id, circle_id, from_level, to_level, status, deployed_circle_id, created_at, updated_at) VALUES (?,?,?,?,?,'deployed',?,?,?)")
   ->execute([$dep, $l2b, $g2b, 'A', 'B', $gd, gmdate('Y-m-d H:i:s'), gmdate('Y-m-d H:i:s')]);
$t = CircleNetwork::tree('org');
ck('tree: a deployed Lead in no circle hangs under the circle they were nominated from', $t['circles'][$gd]['parent'] === $g2b && $t['circles'][$gd]['generation'] === 3);
Circles::staffPlace($dep, $solo, 'test');
$t = CircleNetwork::tree('org');
ck('tree: once the Lead is in a circle, that circle is the parent', $t['circles'][$gd]['parent'] === $solo);

/* A loop never hangs. Levels make one impossible through the site, so force it in the data. */
$db->prepare("INSERT INTO circle_members (circle_id, user_id, status, created_at, joined_at) VALUES (?,?,'active',?,?)")->execute([$g2b, $root, gmdate('Y-m-d H:i:s'), gmdate('Y-m-d H:i:s')]);
$t = CircleNetwork::tree('org');
ck('tree: a loop is broken, nothing is lost', count($t['circles']) === 6 && array_sum(array_column($t['generations'], 'circles')) === 6 && count($t['roots']) >= 1);
ck('tree: other pools are not shown', CircleNetwork::tree('external')['circles'] === []);

/* ── Africa 2040 Impact ─────────────────────────────────────────────────── */
ck('safe: 0 stays 0', CircleNetwork::safe(0) === 0);
ck('safe: 1 and 2 are hidden', CircleNetwork::safe(1) === null && CircleNetwork::safe(2) === null);
ck('safe: 3 and over shown', CircleNetwork::safe(3) === 3 && CircleNetwork::safe(40) === 40);

$now = gmdate('Y-m-d H:i:s');
$commit = function (int $who, string $terr, string $status) use ($db, $now): void {
    $db->prepare("INSERT INTO commitments (source_kind, source_id, dedupe_key, title, member_id, due, status, territory, created_at, updated_at, closed_at) VALUES ('circle',0,?,?,?,?,?,?,?,?,?)")
       ->execute([bin2hex(random_bytes(6)), 'A commitment', $who, gmdate('Y-m-d'), $status, $terr, $now, $now, $status === 'open' ? '' : $now]);
};
foreach ($kids as $k) { $commit($k, 'community', 'done'); $commit($k, 'family', 'done'); }
$commit($kids[0], 'africa', 'done');
$commit($kids[0], 'school', 'done');
$commit($kids[1], 'school', 'missed');
$commit($kids[2], 'community', 'open');
$entry = function (int $who, string $kind, string $terr) use ($db, $now): void {
    $db->prepare('INSERT INTO influence_journal (author_id, kind, lead_id, territory, commitment_id, body, consent_at, created_at, updated_at) VALUES (?,?,?,?,0,?,?,?,?)')
       ->execute([$who, $kind, 0, $terr, 'Private Member wrote this about the clean-up', $kind === 'shareable' ? $now : '', $now, $now]);
};
foreach ($kids as $k) $entry($k, 'shareable', 'community');
$entry($kids[0], 'private', 'family'); $entry($kids[1], 'private', 'family'); $entry($kids[2], 'private', 'family');
$entry($kids[0], 'lead', 'school'); $entry($kids[1], 'lead', 'school'); $entry($kids[2], 'lead', 'school');

$i = CircleNetwork::impact();
$by = array_column($i['territories'], null, 'key');
ck('impact: commitments kept, by territory', $by['community']['kept'] === 3 && $by['family']['kept'] === 3);
ck('impact: missed and open commitments are not counted', $i['kept'] === 8);
ck('impact: small counts are hidden', $by['school']['kept'] === null && $by['africa']['kept'] === null);
ck('impact: community solutions are kept commitments in Community and Africa', $i['solutions'] === 4);
ck('impact: only shareable stories count', $i['stories'] === 3 && $by['community']['stories'] === 3);
ck('impact: private and Lead-only entries are never counted', $by['family']['stories'] === 0 && $by['school']['stories'] === 0);
ck('impact: circles, Leads and Vanguards in them', $i['circles'] === 6 && $i['leads'] === 6 && $i['vanguards'] === 8);
$ij = json_encode($i);
ck('impact: no name, no email, no text', !str_contains($ij, 'Private Member') && !str_contains($ij, '@') && !str_contains($ij, 'clean-up') && !str_contains($ij, 'Lead'));
$db->exec("UPDATE commitments SET closed_at = '2020-01-01 00:00:00', updated_at = '2020-01-01 00:00:00'");
$db->exec("UPDATE influence_journal SET created_at = '2020-01-01 00:00:00'");
$y = CircleNetwork::impact(date('Y') . '-01-01');
ck('impact: a period counts only what happened in it', $y['kept'] === 0 && $y['stories'] === 0);
