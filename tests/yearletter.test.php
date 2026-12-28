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
MemberRoster::ensure();
$pdo->prepare('DELETE FROM member_profiles WHERE user_id = ?')->execute([$A]);
$pdo->prepare("INSERT INTO member_profiles (user_id, joined_on, updated_at) VALUES (?, '2017-06-01', '')")->execute([$A]);
ck('letter: a member who joined years ago is not "new this year" because their account is', YearLetter::facts($A, 2026)['joined'] === '');
$pdo->prepare("UPDATE member_profiles SET joined_on = '2026-09-15' WHERE user_id = ?")->execute([$A]);
ck('letter: the recorded join date gives the month', YearLetter::facts($A, 2026)['joined'] === 'September');
$pdo->prepare('DELETE FROM member_profiles WHERE user_id = ?')->execute([$A]);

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

/* ── Smarter: the word, together, a next step, and a content for everyone ── */
ck('letter: their word follows where most of their year went (3 tasks → Builder)', YearLetter::word($f) === 'Builder' && $l['word'] === 'Builder' && str_contains($all, 'it would be Builder'));
ck('letter: a member with nothing counted has no word, and no claim of one', YearLetter::word(YearLetter::facts($Z, 2026)) === '' && !str_contains($zAll, 'one word'));
$tog = ['tasks' => 1200, 'meetings' => 85, 'joined' => 40, 'lessons' => 0];
$zt = implode(' ', YearLetter::compose('Zero', YearLetter::facts($Z, 2026), 2026, $tog)['paras']);
ck('letter: everyone gets the together paragraph, true for all (zeros left out)', str_contains($zt, 'Together, Afrovanguard members finished 1,200 tasks, held 85 meetings and welcomed 40 new members in 2026.') && !str_contains($zt, '0 lessons'));
ck('letter: the quiet member is invited, not told what they missed', str_contains($zt, 'waiting for you to join in') && str_contains($zt, 'Choose one thing for 2027') && str_contains($zt, 'your place at Afrovanguard is the same') && !preg_match('/missed|did not|didn\'t|only /i', $zt));
$gf = $f; $gf['goals'] = 1; $gf['goal'] = 'Open a reading club in Ibadan'; $gf['next_step'] = 'Book the hall';
$gl = YearLetter::compose('Ada', $gf, 2026);
ck('letter: their own goal and next step are in the letter', str_contains(implode(' ', $gl['paras']), 'you reached your goal: “Open a reading club in Ibadan”') && str_contains(implode(' ', $gl['paras']), '“Book the hall”'));
ck('letter: the public line and the share caption never carry a goal or a step', !str_contains($gl['line'] . YearWrapped::caption($gf, 2026, 'Builder'), 'reading club') && !str_contains($gl['line'] . YearWrapped::caption($gf, 2026, 'Builder'), 'hall'));
ck('letter: the public line, with and without facts', YearLetter::summaryLine($f, 2026) === 'In 2026 you finished 3 tasks and were on time to 1 meeting.' && YearLetter::summaryLine(YearLetter::facts($Z, 2026), 2026) === 'Your seat at the table is ready for 2027.');
ck('letter: {year} is empty out of season', YearLetter::lineFor($A, '2026-07-01') === '' && YearLetter::lineFor($A, '2026-12-20') === YearLetter::summaryLine($f, 2026));
$ctx = ['uid' => $A, 'first' => 'Ada', 'centre' => '', 'project' => '', 'months' => 9, 'track' => ''];
$r = EngagePersonal::render('Dear {first}. {year}', $ctx);
ck('broadcast: {year} is filled with their own line, never shown raw', !str_contains($r, '{year}') && str_contains($r, 'Dear Ada.') && (YearLetter::lineFor($A) === '' || str_contains($r, YearLetter::lineFor($A))));

/* ── The Wrapped card ───────────────────────────────────────────────────── */
$png = YearWrapped::png('Ada', 2026, 'Builder', YearLetter::stats($f, 4), $tog, null);
$sz = $png ? getimagesizefromstring($png) : false;
ck('wrapped: a 1080 × 1920 PNG, the shape of a Status', $sz && $sz[0] === 1080 && $sz[1] === 1920 && $sz['mime'] === 'image/png');
$fitOk = true;
foreach (['Builder', 'Beginning', 'Extraordinarily'] as $ww) { $bb = imagettfbbox(YearWrapped::wordSize($ww), 0, AV_ROOT . '/assets/site/fonts/CormorantGaramond-700.ttf', $ww); $fitOk = $fitOk && ($bb[2] - $bb[0]) <= YearWrapped::W - 2 * YearWrapped::MARGIN; }
ck('card: the word always fits between the margins, however long', $fitOk && YearWrapped::wordSize('Builder') === 150);
$png0 = YearWrapped::png('Zero', 2026, '', [], $tog, null);
ck('wrapped: a member with nothing counted still gets a whole card', is_string($png0) && strlen($png0) > 10000);
$wc = (string) file_get_contents(AV_ROOT . '/portal/wrapped-card.php');
ck('wrapped endpoint: the signed-in member\'s own year only, in season, never another id', str_contains($wc, '$uid = $u ? (int) $u[\'id\'] : 0;') && str_contains($wc, 'if ($uid <= 0 || $year === null)') && !preg_match('/\$_(GET|POST)\[.?(user_id|uid|id|u)\b/', $wc) && str_contains($wc, 'Cache-Control: private'));
ck('wrapped endpoint: its card shows no goal words or next step', !str_contains($wc, 'next_step') && !str_contains($wc, "['goal']"));
$part2 = (string) file_get_contents(AV_ROOT . '/portal/_year-letter.php');
ck('letter page: Share my year turns the letter over to the Wrapped card', str_contains($part2, 'data-yl-wrap>Share my year') && str_contains($part2, 'data-yl-share>Share on WhatsApp') && str_contains($part2, 'Download my card') && !str_contains($part2, 'data-hv-pulse'));

/* ── WhatsApp templates for the Studio ─────────────────────────────────── */
$okT = true;
foreach (YearLetter::TEMPLATES as $k => $tp) {
    foreach (['label', 'title', 'body', 'sms', 'url', 'cta'] as $fld) if (trim((string) ($tp[$fld] ?? '')) === '') $okT = false;
    if (mb_strlen($tp['sms']) > 300 || !str_contains($tp['sms'], '{first}') || preg_match('/missed you this year.*only/i', $tp['sms'])) $okT = false;
}
ck('templates: each has every field, a WhatsApp text short enough for one parameter, and the member\'s name', $okT && count(YearLetter::TEMPLATES) >= 3);
$adm = (string) file_get_contents(AV_ROOT . '/admin/app.js');
$hs = (int) strpos($adm, "t.id === 'engBcUseTpl'"); $hook = substr($adm, $hs, (int) strpos($adm, "return;\n    }", $hs) - $hs);
ck('templates: choosing one only fills the form (saving still needs a second person to approve)', str_contains($hook, "\$('#engBcBody').value = tp.body") && !str_contains($hook, 'post('));
ck('templates: the guide for sending by hand is in the repository', is_file(AV_ROOT . '/docs/templates/whatsapp-member-engagement.md'));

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
   && str_contains((string) file_get_contents(AV_ROOT . '/portal/index.php'), "'/portal/yearletter.css',") && str_contains((string) file_get_contents(AV_ROOT . '/portal/index.php'), "'/portal/shell.css', '/portal/system.css'],")
   && str_contains((string) file_get_contents(AV_ROOT . '/portal/index.php'), "/portal/yearletter.js"));
$js = (string) file_get_contents(AV_ROOT . '/portal/yearletter.js');
ck('letter script: closing it marks it read, with the CSRF token', str_contains($js, "dlg.addEventListener('close', function () { finish(); seen();") && str_contains($js, "'X-CSRF-Token': csrf"));


$css = (string) file_get_contents(AV_ROOT . '/portal/yearletter.css');
/* The opening (owner, 2026-12-22: "make people feel Wow!"). An earlier version hid the letter until a click: never again. */
ck('opening: the stylesheet never hides the letter (no keyframes, no CSS motion; the script plays it)', !str_contains($css, '@keyframes') && str_contains($css, '.yl-dlg, .yl-dlg * { animation: none !important; transition: none !important; }') && !preg_match('/\.yl-(paper|p|greet|gift|acts)\b[^{]*\{[^}]*(opacity:\s*0|visibility:\s*hidden)/', $css));
ck('opening: it starts at once, with no delay before the letter opens', str_contains($js, "if (h === '' || h === 'overview') open(null);") && !preg_match('/setTimeout\(\s*function\s*\(\)\s*\{\s*open/', $js));
ck('opening: a tap or a key skips it (a tap on a button still works), and a safety stop ends it whatever happens', str_contains($js, "if (playing) { finish(); if (!e.target.closest('button, a')) { e.preventDefault(); e.stopPropagation(); return; } }") && str_contains($js, "if (playing && e.key !== 'Tab') { finish();") && str_contains($js, 'later(finish, T.end);') && str_contains($js, 'later(finish, T.stop);'));
preg_match('/var T = \{([^}]*)\};/', $js, $tm); preg_match_all('/(\w+): (\d+)/', $tm[1] ?? '', $tp);
$steps = array_combine($tp[1] ?: ['x'], array_map('intval', $tp[2] ?: [0])); $order = ['arrive', 'seal', 'flap', 'out', 'leave', 'gift', 'stamp', 'end', 'stop'];
$inOrder = array_keys($steps) === $order; foreach (array_slice($order, 1) as $n => $k) $inOrder = $inOrder && $steps[$k] > $steps[$order[$n]];
ck('opening: logical (owner: "it needs to be logical"): the envelope arrives, the seal breaks, the flap opens, the letter comes out, the envelope leaves, then the gift and the stamp, in that order', $inOrder);
ck('opening: when it ends nothing is left behind: the seal\'s halves are removed and the letter is never left cut off', str_contains($js, "extras.forEach(function (el) { if (el.parentNode) el.parentNode.removeChild(el); }); extras = [];") && str_contains($js, "if (paper) paper.style.clipPath = '';"));
ck('opening: still short: it ends by 2.6 s and the safety stop is within 3.6 s', $inOrder && $steps['end'] <= 2600 && $steps['stop'] <= 3600);
ck('opening: the letter itself comes out of the envelope (no stand-in to swap), with no confetti or dimmed room', str_contains($js, "play(paper, [{ transform: up(inside + below)") && !preg_match('/yl-env-letter|sparks|confetti/', $js . $part . $css) && !str_contains($js, '::backdrop'));
ck('opening: the envelope is decoration only: hidden from screen readers, never shown without the script, and hidden again when it ends', str_contains($part, '<div class="yl-env-front" aria-hidden="true" hidden><svg') && str_contains($part, '<div class="yl-env-flap" aria-hidden="true" hidden><svg') && str_contains($part, '<div class="yl-env-back" aria-hidden="true" hidden></div>') && str_contains($js, 'ENV.forEach(function (sel) { var el = q(sel); if (el) el.hidden = true; });'));
ck('opening: none for people who ask for reduced motion, and a failure lands on the letter', str_contains($js, "prefers-reduced-motion: reduce") && str_contains($js, 'catch (err) { finish(); }'));
ck('opening: the full envelope only the first time; after that a short rise', str_contains($js, 'played ? rise() : opening();'));
ck('opening: the seal\'s ripple is decoration only, hidden from screen readers and invisible unless played', str_contains($part, '<span class="yl-seal-wrap" aria-hidden="true"><span class="yl-ripple"></span>') && str_contains($css, '.yl-ripple { position: absolute; inset: 0; border-radius: 50%; border: 2px solid #E0A82E; opacity: 0;'));

/* "It should not say Afrovanguard Wrapped, it must flow" (owner, 2026-12-22). */
$partSeen = (string) preg_replace(['~/\*.*?\*/~s', '~<\?php.*?\?>~s'], '', $part);   /* what a member sees: no comments, no code */
$tplText = json_encode(YearLetter::TEMPLATES) . $partSeen . YearWrapped::caption($f, 2026, 'Builder') . (string) file_get_contents(AV_ROOT . '/docs/templates/whatsapp-member-engagement.md');
ck('wording: no member ever reads "Wrapped"', !str_contains($tplText, 'Wrapped'));

/* {portal}: the portal link, filled in for each copy (owner, 2026-12-22). */
$site = defined('SITE_URL') ? rtrim((string) SITE_URL, '/') : '';
ck('{portal}: becomes the link to the portal', EngagePersonal::render('Open {portal} now', ['first' => 'Ada', 'centre' => '', 'project' => '', 'months' => 0, 'track' => '', 'uid' => $A]) === 'Open ' . $site . '/portal/ now');
$clean = new ReflectionMethod('EngageBroadcasts', 'clean'); $clean->setAccessible(true);
$base = ['title' => 'Hello {first}', 'body' => 'A sentence long enough for a broadcast, {first}.', 'list_id' => 0];
$e1 = $clean->invoke(null, $base + ['sms_body' => 'Hi {first}. {year} Read it: {portal}', 'url' => '{portal}'])['err'];
$e2 = $clean->invoke(null, $base + ['sms_body' => 'Hi {portallink}', 'url' => ''])['err'];
$e3 = $clean->invoke(null, $base + ['sms_body' => '', 'url' => 'javascript:alert(1)'])['err'];
ck('{portal} and {year}: a broadcast using them gets past the placeholder and link checks', !str_contains($e1, 'placeholder') && !str_contains($e1, 'link'));
ck('placeholders: an unknown one is still refused, and so is a link that is not {portal}, / or https://', str_contains($e2, 'Unknown placeholder {portallink}') && str_contains($e3, 'The link must be {portal}'));
$msg = EngageBroadcasts::message(['id' => 1, 'title' => 'Hi', 'body' => 'Body text {portal}', 'sms_body' => '', 'url' => '{portal}', 'cta' => '', 'personalise' => 0, 'season' => '', 'channels' => 'portal'], $A, ['first' => 'Ada', 'centre' => '', 'project' => '', 'months' => 0, 'track' => '', 'uid' => $A, 'checkins_month' => 0, 'commitments' => 0, 'birthday_week' => false], []);
ck('{portal}: the button and the text both reach the portal', str_contains($msg['sms'], $site . '/portal/') && str_contains(rawurldecode($msg['url']), '/portal/') && !str_contains($msg['url'], '%7Bportal'));
$okP = true; foreach (YearLetter::TEMPLATES as $t) $okP = $okP && $t['url'] === '{portal}' && str_contains($t['sms'], '{portal}');
ck('templates: every year-end template carries {portal}, not a hard-coded link', $okP);
$hk = (string) file_get_contents(AV_ROOT . '/admin/app.js');
ck('Studio: "Insert the portal link" only edits the form', str_contains((string) file_get_contents(AV_ROOT . '/admin/index.php'), 'id="engBcPortal">Insert the portal link</button>') && str_contains($hk, "if (t.id === 'engBcPortal')"));

$ylClean();
