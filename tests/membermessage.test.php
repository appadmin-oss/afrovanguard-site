<?php
/**
 * tests/membermessage.test.php — the "for you today" line (lib/MemberMessage.php, ADR 0092).
 *
 * Proven: each status gets its own kind of line; the line names the member's own
 * task or goal step; it never shames (MemberMessage::NEVER, on every branch); a
 * member without My growth is never sent there; facts() reads only their own
 * goals, steps, tasks and visits; Today shows it in the hero; and the member's
 * messages (EngagePersonal) can name the goal step, but the AI facts never do.
 *
 * Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$base = ['level' => 'active', 'today' => '2026-12-20', 'grow' => true, 'goals' => 0, 'goal' => '', 'step' => '', 'step_due' => '', 'step_waiting' => 0,
         'task' => '', 'tasks_today' => 0, 'tasks_waiting' => 0, 'tasks_open' => 0, 'days_30' => 0, 'last_seen' => '', 'checkins' => 0];
$P = static fn(array $over): array => MemberMessage::pick($over + $base);

/* ── Each status speaks differently ──────────────────────────────────── */
ck('message: a new member with no goal is asked for one goal', $P(['level' => 'new'])['kind'] === 'new-goal' && $P(['level' => 'new'])['goto'] === 'growth');
ck('message: a new member with a goal gets its first step', $P(['level' => 'new', 'goals' => 1, 'step' => 'Enrol at Khan Academy'])['kind'] === 'new-step');
ck('message: a quiet member is welcomed back to their task, no count of days away', ($r = $P(['level' => 'dormant', 'task' => 'Draft the newsletter', 'tasks_waiting' => 3]))['kind'] === 'back-task'
   && str_contains($r['text'], 'Welcome back') && !preg_match('/\d/', $r['text']));
ck('message: a resting member gets the same kindness', $P(['level' => 'sunset'])['kind'] === 'back');
ck('message: at risk asks for one small thing', ($r = $P(['level' => 'at_risk', 'task' => 'Call the venue', 'tasks_waiting' => 2]))['kind'] === 'light-task' && str_contains($r['text'], 'One small thing'));
ck('message: active names today\'s task first', ($r = $P(['task' => 'Print the flyers', 'tasks_today' => 1, 'step' => 'Read chapter 1']))['kind'] === 'today-task' && str_contains($r['text'], 'Print the flyers'));
ck('message: more than one due today says how many and where to start', str_contains($P(['task' => 'A', 'tasks_today' => 3])['text'], '3 tasks are due today. Start with'));
ck('message: a waiting task is offered gently', ($r = $P(['task' => 'Send the report', 'tasks_waiting' => 1]))['kind'] === 'task-waiting' && str_contains($r['text'], 'waiting for you'));
ck('message: with no task due, the next goal step', ($r = $P(['goals' => 1, 'step' => 'Open a savings account', 'step_due' => '2026-12-20']))['kind'] === 'goal-step' && str_contains($r['text'], 'It is for today'));
ck('message: a step past its day asks for a new day, not an apology', str_contains($P(['goals' => 1, 'step' => 'X', 'step_due' => '2026-12-01', 'step_waiting' => 1])['text'], 'Pick a new day'));
ck('message: a champion is thanked with what they did, then the next thing', ($r = $P(['level' => 'champion', 'checkins' => 5, 'task' => 'Lead the session', 'tasks_today' => 1]))['kind'] === 'today-task'
   && str_starts_with($r['text'], '5 check-ins this month. Thank you'));
ck('message: a champion\'s days on the site count when check-ins are few', str_starts_with($P(['level' => 'champion', 'days_30' => 12, 'goals' => 1])['text'], 'You were here 12 days'));
ck('message: active with nothing open is asked for a goal', $P([])['kind'] === 'goal-none');
ck('message: a clear list points to the circle', $P(['goals' => 1])['kind'] === 'clear' && $P(['goals' => 1])['goto'] === 'mentorship');
ck('message: a long title is cut at a word', mb_strlen($P(['task' => str_repeat('very long words ', 20), 'tasks_today' => 1])['text']) < 110);

/* ── Never sends a member where they cannot go ───────────────────────── */
$noGrow = ['grow' => false, 'goals' => 0, 'step' => 'Hidden step'];
$gone = false;
foreach (['new', 'active', 'champion', 'at_risk', 'dormant', 'sunset'] as $lv) if ($P(['level' => $lv] + $noGrow)['goto'] === 'growth' || str_contains($P(['level' => $lv] + $noGrow)['text'], 'Hidden step')) $gone = true;
ck('message: without My growth, no goal link and no goal step', !$gone);

/* ── Tone: every branch, no shaming word ─────────────────────────────── */
$bad = [];
foreach (['new', 'active', 'champion', 'at_risk', 'dormant', 'sunset'] as $lv) {
    foreach ([[], ['task' => 'T'], ['task' => 'T', 'tasks_today' => 2], ['task' => 'T', 'tasks_waiting' => 4], ['goals' => 1, 'step' => 'S', 'step_due' => '2026-12-01', 'step_waiting' => 2],
              ['goals' => 1], ['days_30' => 20, 'checkins' => 9], ['grow' => false]] as $o) {
        $r = $P(['level' => $lv] + $o);
        if ($r['text'] === '' || ($r['goto'] === '') !== ($r['cta'] === '')) $bad[] = $lv . ':empty';
        foreach (MemberMessage::NEVER as $w) if (stripos($r['text'], $w) !== false) $bad[] = $lv . ':' . $w;
        if (str_contains($r['text'], '!')) $bad[] = $lv . ':!';
        if ($r['goto'] !== '' && !isset(PortalNav::SECTIONS[$r['goto']])) $bad[] = $lv . ':goto ' . $r['goto'];
    }
}
ck('message: no branch shames, shouts or links nowhere', $bad === [], implode(', ', array_unique($bad)));

/* ── facts(): the member's own record only ───────────────────────────── */
$mp = Database::pdo();
$mu = 880000 + random_int(1, 99999);
$other = $mu + 1;
$year = (int) substr(Engage::hqToday(), 0, 4);
$today = Engage::hqToday();
$mmClean = static function () use ($mp, $mu, $other): void {
    foreach ([$mu, $other] as $id) {
        foreach (['aspiration_steps' => 'user_id', 'aspirations' => 'user_id', 'member_visits' => 'user_id', 'engage_levels' => 'user_id', 'engage_signals' => 'user_id'] as $t => $c) {
            try { $mp->prepare("DELETE FROM $t WHERE $c = ?")->execute([$id]); } catch (Throwable $e) {}
        }
        $mp->prepare('DELETE FROM lms_users WHERE id = ?')->execute([$id]);
    }
};
GoalCoach::ensure(); MemberVisits::ensure(); EngageLevels::ensure();
$mmClean();
foreach ([$mu, $other] as $id) $mp->prepare('INSERT INTO lms_users (id, name, email, password_hash, role, status) VALUES (?,?,?,?,?,?)')->execute([$id, 'Msg ' . $id, 'msg' . $id . '@example.test', 'x', 'member', 'active']);
$g = Aspirations::add($mu, ['year' => $year, 'category' => 'education', 'text' => 'Finish my diploma in accounting', 'share' => 'private']);
$g2 = Aspirations::add($other, ['year' => $year, 'category' => 'career', 'text' => 'Someone else entirely', 'share' => 'private']);
$ins = $mp->prepare('INSERT INTO aspiration_steps (aspiration_id, user_id, seq, title, due_on, done_at, created_at) VALUES (?,?,?,?,?,?,?)');
$ins->execute([$g['id'], $mu, 1, 'Collect my transcripts', '2000-01-03', '2000-01-02 10:00:00', $today]);   // done: never named
$ins->execute([$g['id'], $mu, 2, 'Book a talk with a mentor', $today, '', $today]);
$ins->execute([$g2['id'], $other, 1, 'Not yours', '2000-01-01', '', $today]);
$mf = MemberMessage::facts($mu, [
    ['title' => 'Done one', 'done' => true, 'due' => $today],
    ['title' => 'Later one', 'done' => false, 'due' => '2999-01-01'],
    ['title' => 'Today one', 'done' => false, 'due' => $today],
    ['title' => 'Waiting one', 'done' => false, 'due' => '2000-01-01'],
]);
ck('facts: the member\'s own open goal and its next step, not a done one, not another member\'s', $mf['goals'] === 1 && $mf['step'] === 'Book a talk with a mentor' && $mf['step_waiting'] === 0, json_encode($mf));
ck('facts: tasks counted and today\'s named first; done ones left out', $mf['tasks_open'] === 3 && $mf['tasks_today'] === 1 && $mf['tasks_waiting'] === 1 && $mf['task'] === 'Today one');
MemberVisits::touch($mu);
ck('facts: days on the site come from MemberVisits', MemberMessage::facts($mu, [])['days_30'] >= 1);
ck('facts: nobody for account 0', MemberMessage::facts(0)['goals'] === 0);

/* ── The member's own messages, and what the AI never gets ───────────── */
$ctx = EngagePersonal::context($mu);
ck('personal: the context carries the next goal step and visit days', $ctx['step'] === 'Book a talk with a mentor' && $ctx['days_30'] >= 1);
$seen = false;
for ($i = 0; $i < 40 && !$seen; $i++) { $c2 = $ctx; $c2['uid'] = $mu + $i * 7919; $c2['centre'] = ''; $seen = str_contains(EngagePersonal::line($c2, 'affirm'), 'Book a talk with a mentor'); }
ck('personal: an affirmation or digest can name the step', $seen);
$wb = false;
for ($i = 0; $i < 40; $i++) { $c2 = $ctx; $c2['uid'] = $mu + $i * 7919; $c2['centre'] = ''; if (str_contains(EngagePersonal::line($c2, 'winback'), 'Book a talk')) $wb = true; }
ck('personal: a winback never names the step', !$wb);
ck('personal: the goal step never goes to the AI', !str_contains(EngagePersonal::factsForAi($ctx), 'Book a talk') && !str_contains(EngagePersonal::factsForAi($ctx), 'diploma'));

/* ── Today shows it ──────────────────────────────────────────────────── */
$tv = (string) file_get_contents(AV_ROOT . '/portal/views/today.php');
$heroEnd = strpos($tv, '</section>', strpos($tv, 'class="hv-hero"'));
ck('today: the line sits in the greeting, under the name, with its one link', ($p = strpos($tv, 'id="hvForMe"')) !== false && $p > strpos($tv, 'class="hv-hero"') && $p < $heroEnd
   && substr_count($tv, 'id="hvForMe"') === 1);
ck('today: it is built from the member\'s own tasks, and growth only for members who have it', str_contains($tv, 'MemberMessage::facts((int) $u[\'id\'], $isOrg ? $myTasks : [], $isOrg)'));
$mmClean();
