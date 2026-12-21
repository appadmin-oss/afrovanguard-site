<?php
/**
 * tests/birthdaymessage.test.php — the birthday message and suggested wishes (lib/BirthdayMessage.php, ADR 0093 addendum).
 *
 * Proven: the message is about the member's own year (goals reached, tasks, check-ins,
 * project, time with us) and the year ahead (their next step, or a strength); a quiet
 * year gets welcome and no numbers; the card line holds nothing private; it never says
 * the age, the sign or a shaming word; the AI gets counts, never goal titles, and an AI
 * line with an invented number, the sign or a banned word is dropped for the rules; the
 * message is kept for the year; suggested wishes come from what the two people share.
 *
 * Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$base = ['first' => 'Kemi', 'centre' => 'Alimosho', 'months' => 0, 'project' => '', 'track' => '', 'trait' => '', 'level' => 'active',
         'tasks_done' => 0, 'steps_done' => 0, 'goals_reached' => 0, 'goal_reached' => '', 'checkins' => 0, 'next_step' => '', 'day' => '2026-12-20'];
$M = static fn(array $over): array => BirthdayMessage::compose($over + $base);
$never = static function (string $t): bool {
    $low = ' ' . mb_strtolower($t) . ' ';
    foreach (BirthdayMessage::NEVER as $w) if (preg_match('/\b' . preg_quote($w, '/') . '\b/u', $low)) return false;
    foreach (array_keys(Alignment::SIGNS) as $s) if (preg_match('/\b' . $s . '\b/u', $low)) return false;
    return true;
};

/* ── The member's own year ───────────────────────────────────────────── */
$busy = $M(['months' => 26, 'goals_reached' => 2, 'goal_reached' => 'Finish my diploma', 'tasks_done' => 14, 'checkins' => 22, 'next_step' => 'Apply to two firms', 'trait' => 'your warmth']);
ck('bday msg: names the goal they reached, and how many more', str_contains($busy['today'], 'This year you reached “Finish my diploma” and 1 more goal.'));
ck('bday msg: counts the tasks and the check-ins at their centre', str_contains($busy['today'], 'You finished 14 tasks for the team and checked in at Alimosho 22 times this year.'));
ck('bday msg: looks ahead to their own next step', str_contains($busy['today'], 'your next step toward your goal is “Apply to two firms”'));
ck('bday msg: thanks them by name, without repeating the heading\'s greeting', str_contains($busy['today'], 'Thank you, Kemi.') && !str_contains($busy['today'], 'Happy birthday'));
ck('bday msg: the card says how long they have been with us', str_starts_with($busy['card'], '2 years with Afrovanguard'));
ck('bday msg: the card names a strength, never the sign', str_contains($busy['card'], 'your warmth') && $never($busy['card']));
ck('bday msg: the card holds nothing private (no goal, no step, no counts)', !str_contains($busy['card'], 'diploma') && !str_contains($busy['card'], 'firms') && !preg_match('/\b(14|22)\b/', $busy['card']));
ck('bday msg: a strength reads once, not "your your"', !str_contains($busy['card'] . $busy['today'], 'your your'));
ck('bday msg: the card fits', mb_strlen($busy['card']) <= BirthdayMessage::CARD_MAX && mb_strlen($busy['today']) <= BirthdayMessage::TODAY_MAX);
ck('bday msg: one year reads as a year', str_starts_with($M(['months' => 13])['card'], 'A year with Afrovanguard'));
ck('bday msg: their project, when under a year', str_starts_with($M(['months' => 5, 'project' => 'Clean Alimosho'])['card'], 'The Clean Alimosho team'));
ck('bday msg: their track, when no project', str_contains($M(['months' => 5, 'track' => 'Tech'])['card'], 'Tech track'));
ck('bday msg: a first birthday with us', str_contains($M(['months' => 4])['card'], 'first birthday with the Afrovanguard family'));
ck('bday msg: check-ins alone are counted', str_contains($M(['checkins' => 9])['today'], 'You checked in at Alimosho 9 times this year.'));
ck('bday msg: goal steps count when there is room', str_contains($M(['steps_done' => 6])['today'], 'You took 6 steps toward your goals.'));
ck('bday msg: a long project name drops the second sentence so the card fits', !str_contains($M(['months' => 5, 'project' => str_repeat('Community ', 9) . 'Drive', 'trait' => 'your warmth'])['card'], 'warmth'));
ck('bday msg: small numbers are not paraded', !preg_match('/\d/', $M(['tasks_done' => 1, 'checkins' => 2, 'steps_done' => 1])['today']));

/* ── A quiet year: welcome, no numbers ───────────────────────────────── */
foreach (['dormant', 'sunset', 'at_risk'] as $lv) {
    $qm = $M(['level' => $lv, 'tasks_done' => 9, 'checkins' => 12, 'goals_reached' => 1, 'goal_reached' => 'X goal', 'next_step' => 'Y step']);
    ck("bday msg: $lv gets welcome and no numbers", str_contains($qm['today'], 'we are glad you are part of us') && !preg_match('/\d/', $qm['today']) && !str_contains($qm['today'], 'Y step'));
}

/* ── Never shames, never the age or sign, on every branch ────────────── */
$all = true;
foreach (['new', 'active', 'champion', 'at_risk', 'dormant', 'sunset'] as $lv) foreach ([0, 4, 13, 40] as $mo) foreach (['', 'your courage'] as $tr) {
    $r = $M(['level' => $lv, 'months' => $mo, 'trait' => $tr, 'tasks_done' => 5, 'checkins' => 6, 'project' => $mo === 4 ? 'Reading Club' : '']);
    if (!$never($r['card']) || !$never($r['today'])) $all = false;
}
ck('bday msg: no shaming word, no age, no sign on any branch', $all);

/* ── The AI: counts only, checked, and dropped on any doubt ──────────── */
$ff = $base + [];
$ff = array_merge($ff, ['goals_reached' => 1, 'goal_reached' => 'Secret goal title', 'next_step' => 'Secret step title', 'tasks_done' => 7, 'trait' => 'your courage']);
$fa = BirthdayMessage::factsForAi($ff);
ck('bday ai: facts carry counts, never a goal or step title', str_contains($fa, 'Team tasks finished in the past year: 7') && !str_contains($fa, 'Secret'));
ck('bday ai: a quiet year sends no activity', !str_contains(BirthdayMessage::factsForAi(array_merge($ff, ['level' => 'dormant'])), '7'));
ck('bday ai: a line with an invented number is refused', !BirthdayMessage::safe('Happy birthday, Kemi. 40 tasks done!', 400, $ff));
ck('bday ai: a line with a number from the facts passes', BirthdayMessage::safe('Happy birthday, Kemi. 7 tasks finished for the team this year. Thank you.', 400, $ff));
ck('bday ai: the sign is refused', !BirthdayMessage::safe('Happy birthday, Kemi, our bold Leo.', 400, $ff));
ck('bday ai: the age is refused', !BirthdayMessage::safe('Happy birthday, Kemi. 7 years old in spirit.', 400, $ff) && !BirthdayMessage::safe('Happy birthday, Kemi, turning wiser.', 400, $ff));
ck('bday ai: shaming is refused', !BirthdayMessage::safe('Happy birthday, Kemi. Never mind the tasks you missed.', 400, $ff));
ck('bday ai: house checks apply (religious words, dashes)', !BirthdayMessage::safe('Happy birthday, Kemi. Be blessed.', 400, $ff) && !BirthdayMessage::safe("Happy birthday, Kemi \u{2014} thank you.", 400, $ff));
ck('bday ai: a quiet year takes no numbers from the AI either', BirthdayMessage::safe('Happy birthday, Kemi. 26 months with us.', 400, array_merge($ff, ['months' => 26])) && !BirthdayMessage::safe('Happy birthday, Kemi. 26 months with us.', 400, array_merge($ff, ['level' => 'dormant', 'months' => 26])));
ck('bday ai: too long is refused', !BirthdayMessage::safe(str_repeat('Happy birthday Kemi. ', 10), BirthdayMessage::CARD_MAX, $ff));

/* ── forMember: their real facts, AI when on, kept for the year ──────── */
$pdo = Database::pdo();
MemberRoster::ensure(); Birthdays::ensure(); BirthdayGifts::ensure(); BirthdayMessage::ensure(); Appointments::ensure(); GoalCoach::ensure(); try { Collab::myTasks(0); } catch (Throwable $e) {} Circles::ensure(); VolunteerProjects::ensure();
$bm = 880000 + random_int(1, 9999) * 10;
[$K, $L, $N] = [$bm + 1, $bm + 2, $bm + 3];
$circleName = 'Circle' . $bm;
$projSlug = 'p' . $bm;
$bmClean = static function () use ($pdo, $K, $L, $N, $circleName, $projSlug): void {
    $in = "$K,$L,$N";
    foreach (["DELETE FROM collab_tasks WHERE assignee_id IN ($in) OR creator_id IN ($in)", "DELETE FROM aspiration_steps WHERE user_id IN ($in)", "DELETE FROM aspirations WHERE user_id IN ($in)",
              "DELETE FROM circle_members WHERE user_id IN ($in)", "DELETE FROM circles WHERE name = '$circleName'", "DELETE FROM vol_assignments WHERE user_id IN ($in)",
              "DELETE FROM vol_projects WHERE slug = '$projSlug'", "DELETE FROM member_profiles WHERE user_id IN ($in)", "DELETE FROM birthday_messages WHERE user_id IN ($in)", "DELETE FROM user_prefs WHERE user_id IN ($in)", "DELETE FROM lms_users WHERE id IN ($in)"] as $q) {
        try { $pdo->exec($q); } catch (Throwable $e) {}
    }
};
$bmClean();
foreach ([$K => 'Kemi Year', $L => 'Lola Friend', $N => 'Nobody Shared'] as $id => $nm) {
    $pdo->prepare('INSERT INTO lms_users (id, name, email, password_hash, role, status, created_at) VALUES (?,?,?,?,?,?,?)')->execute([$id, $nm, 'bm' . $id . '@example.test', 'x', 'member', 'active', '2024-01-10 10:00:00']);
}
foreach ([$K => 'Centre' . $bm, $L => 'Centre' . $bm, $N => 'Other' . $bm] as $id => $c) $pdo->prepare('INSERT INTO member_profiles (user_id, centre) VALUES (?, ?)')->execute([$id, $c]);
$today = Engage::hqToday();
$recent = (new DateTimeImmutable($today))->modify('-20 days')->format('Y-m-d') . ' 10:00:00';
$old = (new DateTimeImmutable($today))->modify('-500 days')->format('Y-m-d') . ' 10:00:00';
$ins = $pdo->prepare('INSERT INTO collab_tasks (creator_id, assignee_id, title, done, due, created_at, done_at) VALUES (?,?,?,?,?,?,?)');
for ($i = 0; $i < 4; $i++) $ins->execute([$L, $K, 'Task ' . $i, 1, '', $recent, $recent]);
$ins->execute([$L, $K, 'Old task', 1, '', $old, $old]);
$ins->execute([$N, $N, 'Not hers', 1, '', $recent, $recent]);
$pdo->prepare('INSERT INTO aspirations (user_id, year, category, text, share, status, progress, reviewed_at, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?)')
    ->execute([$K, (int) substr($today, 0, 4), 'career', 'Run a 10k', 'private', 'achieved', '', '', $recent, $recent]);
$f = BirthdayMessage::facts($K, $today);
ck('bday facts: tasks finished in the past year, their own only', $f['tasks_done'] === 4);
ck('bday facts: the goal they reached', $f['goals_reached'] === 1 && $f['goal_reached'] === 'Run a 10k');
ck('bday facts: their name and how long with us', $f['first'] === 'Kemi' && $f['months'] >= 12);

putenv('AV_ENGAGE_AI=personalise');
$aiCalls = 0; $aiPrompt = '';
EngageAi::$complete = static function (string $j, string $p, array $o) use (&$aiCalls, &$aiPrompt): array {
    $aiCalls++; $aiPrompt = $p;
    return ['ok' => true, 'error' => null, 'text' => '{"card":"Two years of showing up for Alimosho, our Leo.","today":"Happy birthday, Kemi. You finished 4 tasks for the team this year and reached a goal you set yourself. Thank you, and here is to the year ahead."}'];
};
$fm = BirthdayMessage::forMember($K, $today);
ck('bday ai: the AI never sees the goal title', $aiCalls === 1 && !str_contains($aiPrompt, 'Run a 10k') && str_contains($aiPrompt, 'Team tasks finished in the past year: 4'));
ck('bday ai: a good AI message is used, without the greeting the heading already gives', $fm['source'] === 'ai' && str_starts_with($fm['today'], 'You finished 4 tasks'));
ck('bday ai: a bad AI card line (the sign) falls back to the rules', !str_contains($fm['card'], 'Leo') && $fm['card'] === BirthdayMessage::compose($f)['card']);
$fm2 = BirthdayMessage::forMember($K, $today);
ck('bday: kept for the year, so the card and Today agree and the AI is asked once', $aiCalls === 1 && $fm2['today'] === $fm['today'] && $fm2['card'] === $fm['card']);
$pdo->prepare('DELETE FROM birthday_messages WHERE user_id = ?')->execute([$K]);
EngageAi::$complete = static fn(string $j, string $p, array $o): array => ['ok' => true, 'error' => null, 'text' => '{"card":"Happy birthday!","today":"Happy birthday, Kemi. 99 wins this year."}'];
$fm3 = BirthdayMessage::forMember($K, $today);
ck('bday ai: an invented number sends the Today message back to the rules', $fm3['today'] === BirthdayMessage::compose($f)['today']);
$pdo->prepare('DELETE FROM birthday_messages WHERE user_id = ?')->execute([$K]);
EngageAi::$complete = null; putenv('AV_ENGAGE_AI');
ck('bday: AI off, the rules write it', BirthdayMessage::forMember($K, $today)['source'] === 'rules');

/* ── Suggested wishes from what they share ───────────────────────────── */
$s0 = BirthdayMessage::suggestions($L, $K, 'Kemi');
ck('bday wish: same centre suggests the centre', (bool) array_filter($s0, static fn($s) => str_contains($s, 'Centre' . $bm)));
$pdo->prepare("INSERT INTO circles (name, lead_id, status, created_at) VALUES (?, ?, 'open', ?)")->execute([$circleName, 0, $recent]);
$cid = (int) $pdo->lastInsertId();
foreach ([$K, $L] as $id) $pdo->prepare("INSERT INTO circle_members (circle_id, user_id, status, created_at) VALUES (?, ?, 'active', ?)")->execute([$cid, $id, $recent]);
$pdo->prepare("INSERT INTO vol_projects (slug, name) VALUES (?, ?)")->execute([$projSlug, 'Project ' . $bm]);
$pid = (int) $pdo->lastInsertId();
foreach ([$K, $L] as $id) $pdo->prepare("INSERT INTO vol_assignments (user_id, project_id, status) VALUES (?, ?, 'active')")->execute([$id, $pid]);
$s1 = BirthdayMessage::suggestions($L, $K, 'Kemi');
ck('bday wish: a shared circle is named', str_contains($s1[0] ?? '', $circleName));
ck('bday wish: a shared project is named', (bool) array_filter($s1, static fn($s) => str_contains($s, 'Project ' . $bm)));
ck('bday wish: at most three, each fits a wish, each names them', count($s1) <= 3 && !array_filter($s1, static fn($s) => mb_strlen($s) > BirthdayGifts::WISH_MAX || !str_contains($s, 'Kemi')));
$sN = BirthdayMessage::suggestions($N, $K, 'Kemi');
ck('bday wish: nothing shared, only a kind general wish', count($sN) === 1 && !str_contains($sN[0], $circleName) && !str_contains($sN[0], 'Centre'));
ck('bday wish: never to oneself', BirthdayMessage::suggestions($K, $K, 'Kemi') === []);
$bmClean();

/* ── Wiring ──────────────────────────────────────────────────────────── */
$tv = (string) file_get_contents(AV_ROOT . '/portal/views/today.php');
ck('wiring: Today shows the member\'s own birthday message', str_contains($tv, "BirthdayMessage::forMember((int) \$u['id'])['today']") && str_contains($tv, 'hv-bday-lead'));
ck('wiring: Today offers suggested wishes from the viewer to the birthday member', str_contains($tv, "BirthdayMessage::suggestions((int) \$u['id'], (int) \$b['id']"));
ck('wiring: the card carries the card line', str_contains((string) file_get_contents(AV_ROOT . '/portal/birthday-card.php'), "BirthdayMessage::forMember((int) \$u['id'], \$day)['card']"));
ck('wiring: the wish box starts with the best suggestion and offers another', str_contains($tv, "e(\$hvSugg[0] ?? '')") && str_contains((string) file_get_contents(AV_ROOT . '/portal/birthday.js'), '.hv-bday-next'));
