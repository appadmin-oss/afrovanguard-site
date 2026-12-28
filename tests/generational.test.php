<?php
/**
 * tests/generational.test.php — the generational COI model (ADR 0141):
 *   · the site forms circles: everyone waiting is placed oldest account first, whatever their level;
 *   · a circle fills first; then the next five go to a new circle led by its first member, then its
 *     second, and so on: every member leads the next generation, with no mentor profile needed;
 *   · members cannot open circles or ask to join one; only the site opens a circle for a member;
 *   · once a UTC day, from cron (Circles::daily), and missed sessions count only from the day it first ran;
 *   · a Lead with no session held for lead_missed_limit - 1 half-months is warned once per half-month;
 *     at the limit the circle passes to its most consistent member, ties to whoever joined first;
 *   · a hand-over moves the members' mentorships and the sessions still to come, and refuses: yourself,
 *     a non-member, no reason, a closed circle; staff do it through a management-only, CSRF-checked,
 *     audited Studio action.
 * Run via tests/run.php (provides ck() and reset_users()).
 */
declare(strict_types=1);

AvRules::save(['circles.generational' => '1', 'circles.lead_missed_limit' => '3', 'circles.size' => '5', 'circles.max_led' => '1', 'circles.register_auto' => '0'], 'test');   // the site's own register load: coiregisterauto
Database::metaSet(CoiRegister::PENDING, '');

reset_users();
$db = Database::pdo();
CircleSessions::ensure();
foreach (['circles', 'circle_members', 'circle_sessions', 'circle_move_requests', 'mentorships', 'mentor_sessions', 'mentor_profiles'] as $t) {
    try { $db->exec('DELETE FROM ' . $t); } catch (Throwable $e) {}
}
Database::metaSet('circles_daily_run', '');
Database::metaSet('circles_generational_since', '');
MemberVerification::state(1);
$dom = defined('AV_ORG_DOMAIN') ? AV_ORG_DOMAIN : 'afrovanguard.org.ng';
$sfx = random_int(1000, 9999);
$user = function (int $id, string $name, string $level, string $role = 'member') use ($db, $dom, $sfx): int {
    $db->prepare("INSERT INTO lms_users (id,name,email,password_hash,role,created_at) VALUES (?,?,?,?,?,?)")
       ->execute([$id, $name, 'g' . $id . '.' . $sfx . '@' . $dom, 'x', $role, gmdate('Y-m-d H:i:s', time() - (3000 - $id) * 60)]);
    Levels::set($id, $level, 'test');
    return $id;
};

/* The root: an approved mentor at the top of the ladder, so never waiting themselves. */
$root = $user(1400, 'Root Lead', 'G', 'mentor');
Mentorship::becomeMentor($root, ['headline' => 'Lead', 'focus' => '', 'bio' => '', 'capacity' => 10, 'accepting' => true]);
$db->prepare("UPDATE mentor_profiles SET approval = 'approved' WHERE user_id = ?")->execute([$root]);
$o = Circles::open($root, ['name' => 'Root Circle', 'level' => '']);
$cRoot = (int) ($o['id'] ?? 0);
ck('setup: the root circle opens', $cRoot > 0);

/* Twelve waiting, oldest account first. Levels differ on purpose: the oldest (A) is placed before a higher level (E). */
$levels = ['A', 'B', 'E', 'A', 'C', 'B', 'A', 'D', 'A', 'B', 'C', 'A'];
$u = [];
foreach ($levels as $i => $lv) $u[$i + 1] = $user(1410 + $i, 'Gen Member ' . ($i + 1), $lv);

/* ── members cannot open or ask ───────────────────────────────────────── */
$r = Circles::memberOpen($root, ['name' => 'Mine', 'level' => '']);
ck('refusal: an approved mentor cannot open a circle from the COI page', empty($r['ok']) && str_contains((string) $r['error'], 'formed by the site'));
$r = Circles::memberAsk($u[1], $cRoot, 'please');
ck('refusal: a member cannot ask to join; the site places them', empty($r['ok']) && str_contains((string) $r['error'], 'places everyone'));
ck('refusal: outside the site, a member still needs a mentor profile to lead', Circles::whyCannotLead($u[1], '') !== null && Circles::whyCannotLead($u[1], '', true) === null);
$api = (string) file_get_contents(AV_ROOT . '/coi/api.php');
ck('coi api: the page goes through memberOpen and memberAsk', str_contains($api, 'Circles::memberOpen(') && str_contains($api, 'Circles::memberAsk(') && !str_contains($api, "=> Circles::open("));

/* ── the plan ──────────────────────────────────────────────────────────── */
AvRules::save(['circles.size' => '2'], 'test');
$small = Circles::formPlan('org', 0);
$sl = [];
foreach ($small['circles'] as $c) $sl[$c['lead_id']] = $c;
ck('plan: members of circles formed in the same run lead the next generation too (third generation)',
    isset($sl[$u[3]]) && ($sl[$u[3]]['generation'] ?? 0) === 3 && array_map(static fn($m) => $m['id'], $sl[$u[3]]['members']) === [$u[7], $u[8]]);
AvRules::save(['circles.size' => '5'], 'test');
$plan = Circles::formPlan('org', 0);
$byLead = [];
foreach ($plan['circles'] as $c) $byLead[$c['lead_id']] = $c;
$ids = static fn(array $c): array => array_map(static fn($m) => $m['id'], $c['members']);
ck('plan: the root circle fills first, with the five oldest accounts', isset($byLead[$root]) && $ids($byLead[$root]) === [$u[1], $u[2], $u[3], $u[4], $u[5]]);
ck('plan: the next five go to a circle led by the root circle\'s first member', isset($byLead[$u[1]]) && $ids($byLead[$u[1]]) === [$u[6], $u[7], $u[8], $u[9], $u[10]] && $byLead[$u[1]]['circle_id'] === 0);
ck('plan: the rest go to the second member, not a mentor', isset($byLead[$u[2]]) && $ids($byLead[$u[2]]) === [$u[11], $u[12]]);
ck('plan: those circles are the second generation', ($byLead[$u[1]]['generation'] ?? 0) === 2 && ($byLead[$u[2]]['generation'] ?? 0) === 2);
ck('plan: nobody is left waiting', $plan['waiting'] === []);
ck('plan: the preview saves nothing', (int) $db->query("SELECT COUNT(*) FROM circles WHERE status = 'open'")->fetchColumn() === 1);

/* ── the daily run ─────────────────────────────────────────────────────── */
$regWas = (string) (Database::metaGet(CoiRegister::META) ?? '');
Database::metaSet(CoiRegister::META, '');
$wait = Circles::daily();
ck('daily: waits for the COI register: nothing formed', !empty($wait['register_waiting']) && $wait['opened'] === 0 && (int) $db->query("SELECT COUNT(*) FROM circles WHERE status = 'open'")->fetchColumn() === 1);
Database::metaSet('circles_daily_run', '');
Database::metaSet(CoiRegister::META, $regWas !== '' ? $regWas : '2026-12-28 00:00:00');
$day = Circles::daily();
ck('daily: forms and places everyone', !empty($day['ran']) && $day['opened'] === 2 && $day['placed'] === 12 && $day['waiting'] === 0);
ck('daily: once a UTC day', (Circles::daily()['why'] ?? '') === 'done today');
ck('daily: records when the model first ran', (string) Database::metaGet('circles_generational_since') !== '');
$c1 = (int) $db->query("SELECT id FROM circles WHERE lead_id = {$u[1]} AND status = 'open'")->fetchColumn();
$c2 = (int) $db->query("SELECT id FROM circles WHERE lead_id = {$u[2]} AND status = 'open'")->fetchColumn();
ck('daily: members lead with no mentor profile', $c1 > 0 && $c2 > 0 && !Mentorship::profile($u[1]));
ck('daily: the new Lead keeps their own seat above (the line)', Circles::heldFromAbove($u[1]));
ck('daily: the change is in the activity log as the site', (int) $db->query("SELECT COUNT(*) FROM lms_audit WHERE action = 'circles_auto_form'")->fetchColumn() >= 1);
AvRules::save(['circles.generational' => '0'], 'test');
Database::metaSet('circles_daily_run', '');
ck('daily: off when the model is off', (Circles::daily()['why'] ?? '') === 'off');
AvRules::save(['circles.generational' => '1'], 'test');

/* ── missed sessions ──────────────────────────────────────────────────── */
$now = gmmktime(12, 0, 0, 3, 20, 2027);                     // 20 March 2027: the half-month running is 16–31 March
$t = static fn(string $d): string => $d . ' 10:00:00';
Database::metaSet('circles_generational_since', '2027-01-01 00:00:00');
$db->exec("UPDATE circles SET created_at = '2026-12-01 00:00:00', lead_since = '', lead_warned_at = ''");
$db->exec("UPDATE circle_members SET joined_at = '2026-12-02 00:00:00' WHERE status = 'active'");
$db->prepare("UPDATE circles SET lead_since = '2027-03-01 00:00:00' WHERE id IN (?, ?)")->execute([$c1, $c2]);
$db->prepare("UPDATE circle_members SET joined_at = '2026-12-04 00:00:00' WHERE user_id = ? AND status = 'active'")->execute([$u[11]]);   // u12 joined a day before u11: the join date decides, not the row order
$db->prepare("UPDATE circle_members SET joined_at = '2026-12-03 00:00:00' WHERE user_id = ? AND status = 'active'")->execute([$u[12]]);   // the young circles count one half-month only
$held = function (int $cid, string $when) use ($db, $root): int {
    $db->prepare("INSERT INTO circle_sessions (circle_id, lead_id, scheduled_at, status, created_at, held_at) VALUES (?,?,?,'held',?,?)")->execute([$cid, $root, $when, $when, $when]);
    return (int) $db->lastInsertId();
};
$s = Circles::leadStreak($cRoot, $now);
ck('streak: counted from the day the model began, not before', $s['counted'] === 5 && $s['missed'] === 5);
Database::metaSet('circles_generational_since', '');
ck('streak: nothing counts before the model has run', Circles::leadStreak($cRoot, $now)['missed'] === 0);
Database::metaSet('circles_generational_since', '2027-01-01 00:00:00');
$hFeb20 = $held($cRoot, $t('2027-02-20'));
ck('streak: a session held stops the count', Circles::leadStreak($cRoot, $now)['missed'] === 1);
$db->exec('DELETE FROM circle_sessions WHERE id = ' . $hFeb20);
$hFeb5 = $held($cRoot, $t('2027-02-05'));
ck('streak: two half-months with no session', Circles::leadStreak($cRoot, $now)['missed'] === 2);
$db->exec("INSERT INTO circle_sessions (circle_id, lead_id, scheduled_at, status, created_at) VALUES ($cRoot, $root, '2027-03-05 10:00:00', 'cancelled', '2027-03-01')");
ck('streak: a cancelled session does not count as held', Circles::leadStreak($cRoot, $now)['missed'] === 2);

$r = Circles::checkLeads($now);
ck('warning: one half-month short of the limit, the Lead is warned', $r['warned'] === 1 && $r['handed_over'] === 0);
ck('warning: once per half-month', Circles::checkLeads($now)['warned'] === 0);
ck('warning: the Lead still leads', (int) Circles::get($cRoot)['lead_id'] === $root);
$acts = CoiActions::for($root, $now);
ck('warning: the Lead sees it first among their actions', ($acts[0]['key'] ?? '') === 'keep-' . $cRoot);

/* Consistency: u3 came twice, u4 once, the rest never. */
$db->exec('DELETE FROM circle_sessions WHERE id = ' . $hFeb5);
$ms = static fn(int $uid) => (int) $db->query("SELECT mentorship_id FROM circle_members WHERE user_id = $uid AND circle_id = $cRoot AND status = 'active'")->fetchColumn();
foreach ([[$u[3], '2026-12-05'], [$u[3], '2026-12-12'], [$u[4], '2026-12-05']] as [$who, $d]) {
    $cs = $held($cRoot, $t($d));
    $db->prepare("INSERT INTO mentor_sessions (mentorship_id, title, scheduled_at, attendance, circle_session_id, created_at) VALUES (?,?,?,?,?,?)")->execute([$ms($who), 'S', $t($d), 'attended', $cs, $t($d)]);
}
ck('consistency: the member who came most often', Circles::mostConsistent($cRoot, $root) === $u[3]);
ck('consistency: a tie goes to whoever joined first', Circles::mostConsistent($c2, $u[2]) === $u[12]);
$future = (int) $db->query("SELECT COUNT(*) FROM circle_sessions")->fetchColumn();
$db->exec("INSERT INTO circle_sessions (circle_id, lead_id, scheduled_at, status, created_at) VALUES ($cRoot, $root, '2027-04-02 10:00:00', 'scheduled', '2027-03-01')");
$upcoming = (int) $db->lastInsertId();

AvRules::save(['circles.lead_missed_limit' => '0'], 'test');
ck('hand-over: off at 0', Circles::checkLeads($now) === ['warned' => 0, 'handed_over' => 0]);
AvRules::save(['circles.lead_missed_limit' => '3'], 'test');
$now2 = gmmktime(12, 0, 0, 4, 2, 2027);                     // 2 April: 1–15 Jan … 16–31 Mar, none held since the model began
$r = Circles::checkLeads($now2);
$c = Circles::get($cRoot);
ck('hand-over: at the limit the circle passes to its most consistent member', $r['handed_over'] === 1 && (int) $c['lead_id'] === $u[3] && (string) $c['lead_since'] !== '');
ck('hand-over: their seat ends, as promoted', (string) $db->query("SELECT status FROM circle_members WHERE circle_id = $cRoot AND user_id = {$u[3]} ORDER BY id DESC LIMIT 1")->fetchColumn() === 'promoted');
ck('hand-over: every member\'s mentorship moves to the new Lead', (int) $db->query("SELECT COUNT(*) FROM mentorships WHERE circle_id = $cRoot AND status = 'active' AND mentor_id <> {$u[3]}")->fetchColumn() === 0
    && (int) $db->query("SELECT COUNT(*) FROM mentorships WHERE circle_id = $cRoot AND status = 'active'")->fetchColumn() === 4);
ck('hand-over: sessions still to come are the new Lead\'s', (int) $db->query("SELECT lead_id FROM circle_sessions WHERE id = $upcoming")->fetchColumn() === $u[3]);
ck('hand-over: in the activity log', (int) $db->query("SELECT COUNT(*) FROM lms_audit WHERE action = 'circles_hand_over' AND target = '$cRoot'")->fetchColumn() === 1);
ck('hand-over: the young circles are left alone', (int) Circles::get($c1)['lead_id'] === $u[1] && (int) Circles::get($c2)['lead_id'] === $u[2]);

/* Staff hand back, and every refusal. */
$r = Circles::handOver($cRoot, $u[4], 'Back by staff decision.', 'Staff', $u[4]);
ck('refusal: staff never make themselves Lead', empty($r['ok']));
$r = Circles::handOver($cRoot, $u[4], 'Back by staff decision.', 'Staff', $u[3]);
ck('refusal: staff never hand over their own circle', empty($r['ok']));
$r = Circles::handOver($cRoot, $u[9], 'Back by staff decision.', 'Staff', $root);
ck('refusal: the new Lead must be a member of the circle', empty($r['ok']) && str_contains((string) $r['error'], 'member of this circle'));
$r = Circles::handOver($cRoot, $u[4], 'no', 'Staff', $root);
ck('refusal: a reason is needed', empty($r['ok']));
$r = Circles::handOver(999999, $u[4], 'Back by staff decision.', 'Staff', $root);
ck('refusal: only an open circle', empty($r['ok']));
$r = Circles::handOver($cRoot, $u[4], 'Back by staff decision.', 'Staff', $root);
ck('hand-over by staff: allowed for someone else, with a reason', !empty($r['ok']) && (int) Circles::get($cRoot)['lead_id'] === $u[4]);

$adm = (string) file_get_contents(AV_ROOT . '/admin/api.php');
ck('studio: hand-over is management-only, CSRF-checked and audited',
    (bool) preg_match("~managementOnly = \[.*'circles_hand_over',.*?\];~s", $adm)
    && (bool) preg_match("~\\\$writing = in_array\(\\\$action, \[.*'circles_hand_over'~s", $adm)
    && str_contains($adm, "AdminAudit::log('mentorship', 'circles_hand_over'"));
$js = (string) file_get_contents(AV_ROOT . '/admin/app.js');
ck('studio: the board has a Hand over the circle form', str_contains($js, "post('circles_hand_over'") && str_contains($js, 'Hand over the circle'));
$cron = (string) file_get_contents(AV_ROOT . '/tasks/cron.php');
ck('cron: the daily run is wired', str_contains($cron, 'Circles::daily()'));

AvRules::save(['circles.generational' => '0', 'circles.lead_missed_limit' => '3', 'circles.register_auto' => '1'], 'test');
