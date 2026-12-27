<?php
/**
 * tests/goals.test.php — a member's own goals, made easier to set and to keep going (ADR 0133):
 *   · the area is optional (the words choose it); a deadline and "done when" are optional and checked;
 *   · "how is it going?": on track, stuck, or help, which tells only their mentors and circle lead, with
 *     the goal's words only when it is shared with them;
 *   · the member's own steps, added and removed on their own open goal only; the plan fits a deadline;
 *   · one bell for a goal gone quiet, never for an active one, never twice in the window;
 *   · the page: no pop-up alerts, the actions wired, every write the member's own.
 * Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$pdo = Database::pdo();
Notifications::ensure(); Mentorship::ensure(); GoalCoach::ensure();
$sfx = bin2hex(random_bytes(4));
$mk = static function (string $name) use ($pdo, $sfx): int {
    $pdo->prepare("INSERT INTO lms_users (name, email, password_hash, role, status, email_verified) VALUES (?,?,'x','member','active',1)")
        ->execute([$name . ' ' . $sfx, strtolower(str_replace(' ', '.', $name)) . ".g$sfx@example.org"]);
    return (int) $pdo->lastInsertId();
};
$bells = static function (int $uid, string $like = '%') use ($pdo): array {
    $st = $pdo->prepare('SELECT title, body FROM user_notifications WHERE user_id = ? AND dedupe_key LIKE ?');
    $st->execute([$uid, $like]);
    return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
};
$ada = $mk('Ada Goal'); $chi = $mk('Chi Other'); $men = $mk('Mo Mentor');
$pdo->prepare("INSERT INTO mentorships (mentor_id, mentee_id, status, created_at, updated_at) VALUES (?,?,'active',?,?)")->execute([$men, $ada, '2026-01-01', '2026-01-01']);
$today = Engage::hqToday();
$year = Aspirations::planningYear();

/* ══ Setting one ══ */
ck('area: left empty, the words choose it', Aspirations::guess('Pass my WAEC exams') === 'education' && Aspirations::guess('Save ₦50,000 for rent') === 'financial'
    && Aspirations::guess('Grow my shop to 20 customers') === 'enterprise' && Aspirations::guess('Be kinder') === 'personal');
$g = Aspirations::add($ada, ['text' => 'Get a full-time job as a data analyst', 'year' => $year]);
$row = array_values(array_filter(Aspirations::mine($ada), static fn($a) => $a['id'] === ($g['id'] ?? 0)))[0] ?? [];
ck('add: no area, no deadline, still added, with the area guessed', !empty($g['ok']) && in_array($row['category'] ?? '', ['career', 'technology'], true));
ck('add: with no deadline, it is due at the end of its year', ($row['target_on'] ?? 'x') === '' && ($row['deadline'] ?? '') === $year . '-12-31');
$past = (new DateTimeImmutable($today))->modify('-1 day')->format('Y-m-d');
$far = (new DateTimeImmutable($today))->modify('+4 years')->format('Y-m-d');
$soon = (new DateTimeImmutable($today))->modify('+30 days')->format('Y-m-d');
ck('add: a deadline in the past is refused', !Aspirations::add($ada, ['text' => 'Something good', 'target_on' => $past])['ok']);
ck('add: a deadline more than three years ahead is refused', !Aspirations::add($ada, ['text' => 'Something good', 'target_on' => $far])['ok']);
ck('add: a date that is not real is refused', !Aspirations::add($ada, ['text' => 'Something good', 'target_on' => '2027-02-30'])['ok']);
ck('add: "done when" is kept short', !Aspirations::add($ada, ['text' => 'Something good', 'done_when' => str_repeat('x', 301)])['ok']);
$d = Aspirations::add($ada, ['text' => 'Pass my final exams', 'category' => 'education', 'target_on' => $soon, 'done_when' => 'I have my results', 'share' => 'mentor']);
$drow = array_values(array_filter(Aspirations::mine($ada), static fn($a) => $a['id'] === ($d['id'] ?? 0)))[0] ?? [];
ck('add: deadline and "done when" are saved', ($drow['target_on'] ?? '') === $soon && ($drow['done_when'] ?? '') === 'I have my results' && $drow['deadline'] === $soon);
$pdo->prepare('UPDATE aspirations SET target_on = ? WHERE id = ?')->execute([$past, $d['id']]);
ck('edit: a deadline that has since passed is kept when other things change', !empty(Aspirations::update($ada, $d['id'], ['text' => 'Pass my final exams well'])['ok']));
ck('edit: but a new past deadline is refused', !Aspirations::update($ada, $d['id'], ['target_on' => (new DateTimeImmutable($past))->modify('-1 day')->format('Y-m-d')])['ok']);
$pdo->prepare('UPDATE aspirations SET target_on = ? WHERE id = ?')->execute([$soon, $d['id']]);
ck('edit: another member cannot edit it', !Aspirations::update($chi, $d['id'], ['text' => 'Hijacked goal'])['ok']);

/* ══ The plan fits the deadline ══ */
$st = GoalCoach::plan($ada, (int) $d['id'], $today, false);
$dues = array_column($st['steps'] ?? [], 'due_on');
ck('plan: every step falls by the deadline (moved at most to the next day they give time)', $dues && max($dues) <= (new DateTimeImmutable($soon))->modify('+6 days')->format('Y-m-d'));
ck('plan: without a deadline, the plan keeps its usual spread', ($w = GoalCoach::plan($ada, (int) $g['id'], $today, false)) && max(array_column($w['steps'], 'due_on')) > $soon);

/* ══ Their own steps ══ */
$s = GoalCoach::addStep($ada, (int) $d['id'], 'Ask two people for feedback', $soon, $today);
ck('step: a member adds a step of their own', !empty($s['ok']) && in_array('own', array_column(GoalCoach::steps($ada, (int) $d['id']), 'source'), true));
ck('step: never on someone else\'s goal', !GoalCoach::addStep($chi, (int) $d['id'], 'Sneaky step', $soon, $today)['ok']);
ck('step: never dated in the past', !GoalCoach::addStep($ada, (int) $d['id'], 'Late step', $past, $today)['ok']);
ck('step: never a blank title', !GoalCoach::addStep($ada, (int) $d['id'], ' ', $soon, $today)['ok']);
for ($i = count(GoalCoach::steps($ada, (int) $d['id'])); $i < GoalCoach::MAX_STEPS; $i++) GoalCoach::addStep($ada, (int) $d['id'], 'Filler step ' . $i, $soon, $today);
ck('step: a goal holds at most ' . GoalCoach::MAX_STEPS, GoalCoach::addStep($ada, (int) $d['id'], 'One too many', $soon, $today)['code'] === 'limit');
ck('step: another member cannot remove it', !GoalCoach::removeStep($chi, (int) $s['id'])['ok']);
GoalCoach::tick($ada, (int) $s['id'], true);
ck('step: a step done cannot be removed', !GoalCoach::removeStep($ada, (int) $s['id'])['ok']);
GoalCoach::tick($ada, (int) $s['id'], false);
ck('step: the member removes one not done', !empty(GoalCoach::removeStep($ada, (int) $s['id'])['ok']) && !in_array((int) $s['id'], array_column(GoalCoach::steps($ada, (int) $d['id']), 'id'), true));

/* ══ How is it going ══ */
ck('check-in: another member cannot check in on it', !Aspirations::checkIn($chi, (int) $d['id'], 'on_track')['ok']);
ck('check-in: only the three answers', !Aspirations::checkIn($ada, (int) $d['id'], 'great')['ok']);
$c = Aspirations::checkIn($ada, (int) $d['id'], 'on_track', 'Two papers done');
$drow = array_values(array_filter(Aspirations::mine($ada), static fn($a) => $a['id'] === $d['id']))[0];
ck('check-in: on track is saved with the note, counts as the look back, and tells nobody', $c['ok'] && $c['told'] === 0 && $drow['checkin'] === 'on_track'
    && $drow['progress'] === 'Two papers done' && !$drow['review_due'] && $bells($men, 'goalhelp:%') === []);
$h = Aspirations::checkIn($ada, (int) $d['id'], 'help', 'Maths is hard');
$mb = $bells($men, 'goalhelp:' . $d['id'] . ':%');
ck('help: their mentor is told, with the shared goal\'s words', $h['told'] === 1 && count($mb) === 1 && str_contains($mb[0]['body'], 'Pass my final exams') && str_contains($mb[0]['body'], 'Maths is hard'));
ck('help: nobody else is told', $bells($chi, 'goalhelp:%') === []);
$h2 = Aspirations::checkIn($ada, (int) $g['id'], 'help', 'Secret detail');
$pb = $bells($men, 'goalhelp:' . $g['id'] . ':%');
ck('help: for a private goal, the mentor learns only that they asked', $h2['told'] === 1 && count($pb) === 1 && !str_contains($pb[0]['body'], 'data analyst') && !str_contains($pb[0]['body'], 'Secret detail') && str_contains($pb[0]['body'], 'private'));
Aspirations::review($ada, (int) $g['id'], '', 'dropped');
ck('check-in: not on a goal set aside', !Aspirations::checkIn($ada, (int) $g['id'], 'on_track')['ok']);

/* ══ A goal gone quiet ══ */
$q = Aspirations::add($ada, ['text' => 'Read twelve books this year', 'year' => $year]);
$old = gmdate('Y-m-d H:i:s', time() - 30 * 86400);
$pdo->prepare("UPDATE aspirations SET created_at = ?, updated_at = ?, checkin_at = '' WHERE user_id = ?")->execute([$old, $old, $ada]);
$pdo->prepare("UPDATE aspiration_steps SET done_at = '' WHERE user_id = ?")->execute([$ada]);
$pdo->prepare("DELETE FROM user_notifications WHERE user_id = ? AND dedupe_key LIKE 'goalquiet:%'")->execute([$ada]);
GoalCoach::nudgeQuiet($today);
ck('quiet: one bell for a member whose goals went quiet', count($bells($ada, 'goalquiet:%')) === 1);
GoalCoach::nudgeQuiet($today);
ck('quiet: never twice in the same window', count($bells($ada, 'goalquiet:%')) === 1);
$pdo->prepare("DELETE FROM user_notifications WHERE user_id = ? AND dedupe_key LIKE 'goalquiet:%'")->execute([$ada]);
Aspirations::checkIn($ada, (int) $q['id'], 'on_track');
$pdo->prepare("UPDATE aspirations SET checkin_at = ?, updated_at = ? WHERE id <> ? AND user_id = ?")->execute([$old, $old, (int) $q['id'], $ada]);
$pdo->prepare("UPDATE aspirations SET status = 'dropped' WHERE id <> ? AND user_id = ?")->execute([(int) $q['id'], $ada]);
GoalCoach::nudgeQuiet($today);
ck('quiet: no bell after a recent check-in', $bells($ada, 'goalquiet:%') === []);
$pdo->prepare("UPDATE aspirations SET checkin_at = '', updated_at = ? WHERE id = ?")->execute([$old, (int) $q['id']]);
$qs = GoalCoach::plan($ada, (int) $q['id'], $today, false);
$pdo->prepare('UPDATE aspirations SET updated_at = ? WHERE id = ?')->execute([$old, (int) $q['id']]);
GoalCoach::tick($ada, (int) $qs['steps'][0]['id'], true);
GoalCoach::nudgeQuiet($today);
ck('quiet: no bell after a step was ticked', $bells($ada, 'goalquiet:%') === []);
$new = $mk('Nell New');
Aspirations::add($new, ['text' => 'Learn to swim this year']);
GoalCoach::nudgeQuiet($today);
ck('quiet: never for a goal set this fortnight', $bells($new, 'goalquiet:%') === []);
ck('quiet: the daily round runs it', str_contains((string) file_get_contents(AV_ROOT . '/lib/Engage.php'), 'GoalCoach::nudgeQuiet($today)'));

/* ══ The page ══ */
$js = (string) file_get_contents(AV_ROOT . '/portal/growth.js');
$api = (string) file_get_contents(AV_ROOT . '/portal/growth.php');
ck('page: no pop-up alerts; messages show on the page', !str_contains($js, 'window.alert') && str_contains($js, "gsay("));
ck('page: progress bar, next step, check-in, edit, own steps', str_contains($js, 'role="progressbar"') && str_contains($js, 'data-gr-done') && str_contains($js, 'data-gr-checkin')
    && str_contains($js, 'data-gr-edit') && str_contains($js, 'data-gr-addstep') && str_contains($js, 'data-gr-ex'));
ck('api: the new actions are wired, each for the signed-in member only', str_contains($api, "case 'checkin': \$r = Aspirations::checkIn(\$uid,")
    && str_contains($api, "case 'step_add': \$r = GoalCoach::addStep(\$uid,") && str_contains($api, "case 'step_remove': \$r = GoalCoach::removeStep(\$uid,")
    && str_contains($api, "av_require_write(\$uid, 'growth'"));
ck('migration: 0072 adds the columns', str_contains((string) file_get_contents(AV_ROOT . '/db/migrations/0072_goal_deadline_checkin.php'), 'Aspirations::ensure()'));
