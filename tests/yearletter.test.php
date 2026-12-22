<?php
/**
 * tests/yearletter.test.php — the year-end letter (lib/YearLetter.php, ADR 0097).
 *
 * It only appears in its season; it counts only this year; it never states a
 * number that is zero or that it did not count; it opens by itself once;
 * and the endpoint that marks it read is the member's own.
 */
declare(strict_types=1);

$pdo = Database::pdo();
try { Collab::myTasks(0); } catch (Throwable $e) {}
QuestPoints::ensure(); MeetingDiary::ensure(); Circles::ensure(); CircleSessions::ensure();

$sfx = random_int(100000, 999999);
$A = 8800000 + random_int(0, 99999); $Z = $A + 1;
$ylClean = static function () use ($pdo, $A, $Z, $sfx): void {
    foreach (["DELETE FROM collab_tasks WHERE title LIKE 'yl$sfx%'", "DELETE FROM quest_points WHERE member_id IN ($A,$Z)",
              "DELETE FROM meeting_diary_attendance WHERE member_id IN ($A,$Z)", "DELETE FROM meeting_diaries WHERE title LIKE 'yl$sfx%'",
              "DELETE FROM user_prefs WHERE user_id IN ($A,$Z)", "DELETE FROM lms_users WHERE id IN ($A,$Z)"] as $q) {
        try { $pdo->exec($q); } catch (Throwable $e) {}
    }
};
$ylClean();
$pdo->prepare('INSERT INTO lms_users (id, name, email, password_hash, role, status, created_at) VALUES (?,?,?,?,?,?,?)')->execute([$A, 'Ada Year', "yl$sfx.a@example.test", 'x', 'member', 'active', '2026-03-04 10:00:00']);
$pdo->prepare('INSERT INTO lms_users (id, name, email, password_hash, role, status, created_at) VALUES (?,?,?,?,?,?,?)')->execute([$Z, 'Zero Year', "yl$sfx.z@example.test", 'x', 'member', 'active', '2024-01-10 10:00:00']);

/* ── The season ────────────────────────────────────────────────────────── */
ck('letter: in season from 15 December, about that year', YearLetter::yearFor('2026-12-15') === 2026 && YearLetter::yearFor('2026-12-31') === 2026);
ck('letter: still in season to 6 January, about the year that ended', YearLetter::yearFor('2027-01-01') === 2026 && YearLetter::yearFor('2027-01-06') === 2026);
ck('letter: out of season on 14 December and 7 January', YearLetter::yearFor('2026-12-14') === null && YearLetter::yearFor('2027-01-07') === null && YearLetter::yearFor('2026-06-01') === null);
ck('letter: a malformed date is no season', YearLetter::yearFor('yesterday') === null);

/* ── What it counts ────────────────────────────────────────────────────── */
$t = $pdo->prepare('INSERT INTO collab_tasks (creator_id, assignee_id, title, done, due, created_at, done_at) VALUES (?,?,?,?,?,?,?)');
for ($i = 0; $i < 3; $i++) $t->execute([$A, $A, "yl$sfx task $i", 1, '', '2026-05-01 10:00:00', '2026-05-02 10:00:00']);
$t->execute([$A, $A, "yl$sfx last year", 1, '', '2025-05-01 10:00:00', '2025-05-02 10:00:00']);
$t->execute([$A, $A, "yl$sfx open", 0, '', '2026-05-01 10:00:00', '']);
$q = $pdo->prepare('INSERT INTO quest_points (member_id, day, period, points, reason, value_key, note, granted_by, created_at) VALUES (?,?,?,?,?,?,?,?,?)');
$q->execute([$A, '2026-04-01', '2026-04', 40, 'yl', '', '', 0, '2026-04-01 10:00:00']);
$q->execute([$A, '2026-09-01', '2026-09', 15, 'yl', '', '', 0, '2026-09-01 10:00:00']);
$q->execute([$A, '2026-10-01', '2026-10', -20, 'yl fine', '', '', 0, '2026-10-01 10:00:00']);
$q->execute([$A, '2025-10-01', '2025-10', 99, 'yl old', '', '', 0, '2025-10-01 10:00:00']);
$pdo->prepare('INSERT INTO meeting_diaries (entry_id, poster_id, title, held_on, created_at) VALUES (?,?,?,?,?)')->execute([0, $A, "yl$sfx meet", '2026-06-10', '2026-06-10 10:00:00']);
$did = (int) $pdo->lastInsertId();
$pdo->prepare('INSERT INTO meeting_diary_attendance (diary_id, member_id, name, email, matched_by, on_time, counted, recorded_by, recorded_at) VALUES (?,?,?,?,?,?,?,?,?)')->execute([$did, $A, 'Ada', '', 'id', 1, 1, $Z, '2026-06-10 11:00:00']);

$f = YearLetter::facts($A, 2026);
ck('letter: tasks finished this year only, not last year\'s or open ones', $f['tasks'] === 3);
ck('letter: Quest points earned this year, gains only (a fine is not earned)', $f['points'] === 55);
ck('letter: meetings joined on time this year', $f['meetings'] === 1);
ck('letter: the month they joined, when it was this year', $f['joined'] === 'March' && YearLetter::facts($Z, 2026)['joined'] === '');

$l = YearLetter::compose('Ada', $f, 2026);
$all = implode(' ', $l['paras']);
ck('letter: addressed by first name', $l['greeting'] === 'Dear Ada,');
ck('letter: says what they did, in words', str_contains($all, 'finished 3 tasks') && str_contains($all, 'were on time to 1 meeting') && str_contains($all, 'earned 55 Quest points'));
ck('letter: the gift card carries the same numbers', array_column($l['stats'], 'n') === ['3', '1', '55']);
$z = YearLetter::compose('Zero', YearLetter::facts($Z, 2026), 2026);
$zAll = implode(' ', $z['paras']);
ck('letter: with nothing counted it still thanks them, and claims nothing', $z['stats'] === [] && !preg_match('/\d+ (tasks?|meetings?|Quest points?|circle sessions?)/', $zAll) && str_contains($zAll, 'Thank you for spending 2026 with us'));
ck('letter: no zero ever appears as a fact', !str_contains($zAll, ' 0 ') && !str_contains($all, ' 0 '));
ck('letter: with no name it does not say "Dear ,"', YearLetter::compose('  ', $f, 2026)['greeting'] === 'Dear friend,');

/* ── Read once ─────────────────────────────────────────────────────────── */
ck('letter: not yet read', !YearLetter::seen($A, 2026));
ck('letter: marking it read outside the season is refused', !YearLetter::markSeen($A, '2026-11-30') && !YearLetter::seen($A, 2026));
ck('letter: marked read in season, for that year only', YearLetter::markSeen($A, '2027-01-02') && YearLetter::seen($A, 2026) && !YearLetter::seen($A, 2027) && !YearLetter::seen($Z, 2026));
ck('letter: nobody cannot mark it', !YearLetter::markSeen(0, '2026-12-20'));

/* ── The endpoint and the page ─────────────────────────────────────────── */
$ep = (string) file_get_contents(AV_ROOT . '/portal/yearletter.php');
ck('letter endpoint: signed in, POST, same-origin, CSRF-checked and rate-limited',
   str_contains($ep, "if (!\$u) json_out(") && str_contains($ep, "!== 'POST') json_out(") && str_contains($ep, "av_require_write(\$uid, 'yearletter'"));
ck('letter endpoint: the member\'s own record only (the id is the session\'s)', !preg_match('/\$(_GET|_POST|in)\[.?(user_id|uid|id)/', $ep) && str_contains($ep, 'YearLetter::markSeen($uid,'));
$part = (string) file_get_contents(AV_ROOT . '/portal/_year-letter.php');
ck('letter page: outside the season nothing is drawn', str_contains($part, 'if ($ylYear !== null):'));
ck('letter page: it opens by itself only when unread and not on their birthday', str_contains($part, '$ylAuto = !$ylSeen && !$ylBday;') && str_contains($part, "' data-auto' : ''"));
ck('letter page: every word from the record is escaped', !preg_match('/<\?= \$(yl|st|p)\b/', $part));
ck('letter page: Today draws it, and the portal loads its style and script',
   str_contains((string) file_get_contents(AV_ROOT . '/portal/views/today.php'), "require AV_ROOT . '/portal/_year-letter.php'")
   && str_contains((string) file_get_contents(AV_ROOT . '/portal/index.php'), "'/portal/yearletter.css', '/portal/shell.css'")
   && str_contains((string) file_get_contents(AV_ROOT . '/portal/index.php'), "/portal/yearletter.js"));
$js = (string) file_get_contents(AV_ROOT . '/portal/yearletter.js');
ck('letter script: closing it marks it read, with the CSRF token', str_contains($js, "dlg.addEventListener('close', function () { seen();") && str_contains($js, "'X-CSRF-Token': csrf"));


$css = (string) file_get_contents(AV_ROOT . '/portal/yearletter.css');
ck('letter: nothing moves (owner, 2026-12-22): no keyframes, motion switched off inside the dialog', !str_contains($css, '@keyframes') && str_contains($css, '.yl-dlg, .yl-dlg * { animation: none !important; transition: none !important; }'));
ck('letter: it opens at once, with no delay', !str_contains($js, 'setTimeout') && str_contains($js, "if (h === '' || h === 'overview') open(null);"));

$ylClean();
