<?php
/**
 * tests/alignment.test.php — Daily Alignment (lib/Alignment.php, framework §7, ADR 0062).
 *
 *   A  the week's themes, and every member's morning from the day's approved affirmation
 *   B  a version for a focus reaches members only once a second person approves it;
 *      nobody approves a version they wrote, edited or asked the AI for
 *   C  the member's focus: chosen, else their goals; never another member's
 *   D  "I affirm. I act. I grow.": once a day, with the member's own action
 *   E  the weekly reflection is the member's alone
 *   F  zodiac: worked out from the birthday, secret, only tailors wording; saved signs kept
 *   G  the AI drafts, never publishes; the calendar and the counts staff see
 *   H  the morning message carries the member's version and the action; the site wiring
 *
 * Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$db = Database::pdo();
(new ReflectionMethod('AdminAudit', 'ensure'))->invoke(null);
Engage::ensure(); Alignment::ensure(); Aspirations::ensure(); Prefs::ensure();
$sfx = bin2hex(random_bytes(4));
$mk = static function (string $name) use ($db, $sfx): int {
    $db->prepare("INSERT INTO lms_users (name, email, password_hash, role, status, email_verified) VALUES (?,?,'x','member','active',1)")
        ->execute([$name . ' ' . $sfx, strtolower(str_replace(' ', '.', $name)) . ".$sfx@example.org"]);
    return (int) $db->lastInsertId();
};
$ada = $mk('Ada Align'); $bayo = $mk('Bayo Align'); $chi = $mk('Chi Align');
$writer = "writer.$sfx@afrovanguard.org.ng"; $approver = "approver.$sfx@afrovanguard.org.ng";

/* A fixed clock in 2031, away from other tests' days: Monday 3 March, 07:00 Lagos. */
$at = static function (string $utc): void { Engage::$now = (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->getTimestamp(); };
$at('2031-03-03 06:00:00');
$day = '2031-03-03';
$db->prepare('DELETE FROM engage_editions WHERE day >= ?')->execute(['2031-01-01']);
$db->prepare("DELETE FROM engage_affirmations WHERE publish_on >= ?")->execute(['2031-01-01']);
$aff = Engage::addAffirmation('I am a builder of my community, and today I finish what I start.', $day, '', $writer)['affirmation'];
Engage::approveAffirmation($aff['id'], $approver);
$ed = Engage::today();

/* ── A: themes and the base morning ──────────────────────────────────── */
ck('A: seven themes, Monday to Sunday, as the framework sets them', count(Alignment::WEEK) === 7 && Alignment::WEEK[1][0] === 'Purpose & vision' && Alignment::WEEK[5][0] === 'Love & communal spirit' && Alignment::WEEK[7][0] === 'Reflection & renewal');
ck('A: Monday is purpose and vision', Alignment::theme($day)['theme'] === 'Purpose & vision' && Alignment::theme('2031-03-09')['theme'] === 'Reflection & renewal');
ck('A: a week is keyed by its Monday', Alignment::weekOf('2031-03-09') === $day && Alignment::weekOf($day) === $day);
ck('A: today\'s edition is the approved affirmation', ($ed['id'] ?? 0) === $aff['id']);
$m = Alignment::forMember($ada, $ed);
ck('A: with no focus, everyone gets the day\'s words', $m['statement'] === $aff['body'] && !$m['personal'] && $m['focus'] === '');
ck('A: with the theme\'s reflection and action', $m['reflection'] === Alignment::WEEK[1][1] && $m['action'] === Alignment::WEEK[1][2] && $m['theme'] === 'Purpose & vision');
ck('A: and the acknowledgement words', $m['ack'] === 'I affirm. I act. I grow.' && !$m['acked']);
ck('A: no edition, no alignment', Alignment::forMember($ada, null) === null);

/* ── B: versions for a focus, two people ─────────────────────────────── */
$v = Alignment::addVariant($aff['id'], 'technology', ['body' => 'I build tools that serve my community, and today I ship one small thing.', 'reflection' => 'What could you automate this week?', 'action' => 'Fix one bug or finish one lesson.'], $writer);
ck('B: a version is written for a focus', ($v['ok'] ?? false) && $v['variant']['status'] === 'draft');
$vid = (int) $v['variant']['id'];
ck('B: an unknown focus is refused', !Alignment::addVariant($aff['id'], 'astrology', ['body' => str_repeat('I grow every day. ', 3)], $writer)['ok']);
ck('B: a version too short is refused', !Alignment::addVariant($aff['id'], 'career', ['body' => 'I win'], $writer)['ok']);
ck('B: a version of an affirmation that does not exist is refused', Alignment::addVariant(999999999, 'career', ['body' => str_repeat('I grow every day. ', 3)], $writer)['code'] === 'not_found');
Prefs::set($ada, Alignment::PREF_FOCUS, 'technology');
$libFor = static fn(int $u): string => (string) (Alignment::libraryVersion(Alignment::focusOf($u)[0], $day)['body'] ?? $aff['body']);
ck('B: a draft never reaches a member: they get the library version for their focus', Alignment::forMember($ada, $ed)['statement'] === $libFor($ada) && Alignment::forMember($ada, $ed)['version_source'] === 'library');
$own = Alignment::approveVariant($vid, $writer);
ck('B: the writer cannot approve it', !$own['ok'] && $own['code'] === 'own' && Alignment::variant($vid)['status'] === 'draft');
ck('B: …in any capitals', !Alignment::approveVariant($vid, strtoupper($writer))['ok']);
ck('B: a second person approves it', Alignment::approveVariant($vid, $approver)['ok'] && Alignment::variant($vid)['status'] === 'approved');
$m = Alignment::forMember($ada, $ed);
ck('B: then a member with that focus gets it', $m['personal'] && str_starts_with($m['statement'], 'I build tools') && $m['reflection'] === 'What could you automate this week?' && $m['action'] === 'Fix one bug or finish one lesson.');
ck('B: a member with another focus still gets the day\'s words', Alignment::forMember($bayo, $ed)['statement'] === $aff['body']);
ck('B: approving it twice is refused', !Alignment::approveVariant($vid, $approver)['ok']);
$e2 = Alignment::editVariant($vid, ['body' => 'I build tools that serve my community, and today I finish one small thing.'], $approver);
ck('B: an edit sends it back to draft', ($e2['ok'] ?? false) && Alignment::variant($vid)['status'] === 'draft' && Alignment::forMember($ada, $ed)['statement'] === $libFor($ada));
ck('B: whoever edited it cannot then approve it', !Alignment::approveVariant($vid, $approver)['ok'] && Alignment::approveVariant($vid, $writer)['ok']);
$v2 = Alignment::addVariant($aff['id'], 'technology', ['body' => 'Today I learn one new thing and teach it to someone else in my circle.'], $writer);
Alignment::approveVariant((int) $v2['variant']['id'], $approver);
ck('B: one approved version per focus: a newer one replaces the older', Alignment::variant($vid)['status'] === 'retired' && str_starts_with(Alignment::forMember($ada, $ed)['statement'], 'Today I learn'));
ck('B: an empty reflection or action falls back to the theme', Alignment::forMember($ada, $ed)['action'] === Alignment::WEEK[1][2]);
Alignment::retireVariant((int) $v2['variant']['id'], $approver);
ck('B: a removed version stops reaching members', Alignment::forMember($ada, $ed)['statement'] === $libFor($ada));
$st = $db->prepare("SELECT COUNT(*) FROM lms_audit WHERE target = ? AND action LIKE 'alignment.%'");
$st->execute(['variant:' . $vid]);
ck('B: every step is audited', (int) $st->fetchColumn() >= 3);

/* ── C: whose focus ──────────────────────────────────────────────────── */
$keep = Alignment::addVariant($aff['id'], 'leadership', ['body' => 'I lead by serving, and today I lift someone else\'s work.'], $writer);
Alignment::approveVariant((int) $keep['variant']['id'], $approver);
$asp = Aspirations::add($bayo, ['text' => 'Lead a study circle this year', 'category' => 'leadership']);
ck('C: setup: a goal', $asp['ok'] ?? false);
[$f, $src] = Alignment::focusOf($bayo);
ck('C: with no choice made, the focus follows the member\'s newest goal', $f === 'leadership' && $src === 'goals');
ck('C: and the member gets that version', str_starts_with(Alignment::forMember($bayo, $ed)['statement'], 'I lead by serving'));
ck('C: the goal\'s words are never in what they see', !str_contains(json_encode(Alignment::forMember($bayo, $ed)), 'study circle'));
ck('C: another member\'s goals never set my focus', Alignment::focusOf($chi) === ['', 'none']);
Alignment::saveSettings($bayo, ['focus' => 'career']);
ck('C: a choice wins over goals', Alignment::focusOf($bayo) === ['career', 'chosen']);
ck('C: an unknown focus is refused and nothing changes', !Alignment::saveSettings($bayo, ['focus' => 'stars'])['ok'] && Alignment::focusOf($bayo)[0] === 'career');
Alignment::saveSettings($bayo, ['focus' => '']);
ck('C: clearing the choice goes back to goals', Alignment::focusOf($bayo) === ['leadership', 'goals']);

/* ── D: acknowledging ────────────────────────────────────────────────── */
$r = Alignment::acknowledge($ada, $day, '  Finish the  grant draft before noon ');
ck('D: a member affirms the day, with their action', $r['ok'] && Alignment::forMember($ada, $ed)['acked'] && Alignment::forMember($ada, $ed)['my_action'] === 'Finish the grant draft before noon');
ck('D: it counts towards their engagement', EngageLevels::has($ada, 'declare', 'affirm:' . $day));
Alignment::acknowledge($ada, $day, 'Finish the grant draft and send it');
ck('D: affirming again changes the action, not the count', (int) $db->query("SELECT COUNT(*) FROM alignment_acks WHERE user_id = $ada")->fetchColumn() === 1 && Alignment::forMember($ada, $ed)['my_action'] === 'Finish the grant draft and send it');
ck('D: an action over the limit is refused', !Alignment::acknowledge($ada, $day, str_repeat('x', Alignment::ACTION_MAX + 1))['ok']);
ck('D: a day not yet come is refused', !Alignment::acknowledge($ada, '2031-03-04')['ok']);
ck('D: a day long gone is refused', !Alignment::acknowledge($ada, '2031-02-20')['ok']);
ck('D: a malformed day is refused', !Alignment::acknowledge($ada, 'monday')['ok']);
ck('D: one member\'s action is not another\'s', Alignment::forMember($bayo, $ed)['my_action'] === '' && !Alignment::forMember($bayo, $ed)['acked']);

/* ── E: the weekly reflection ────────────────────────────────────────── */
ck('E: this week\'s reflection is saved', Alignment::reflect($ada, $day, 'This week I kept every promise but one.')['ok'] && Alignment::reflectionOf($ada, $day) === 'This week I kept every promise but one.');
ck('E: last week\'s can still be written', Alignment::reflect($ada, '2031-02-24', 'Last week was slow.')['ok']);
ck('E: an older week cannot', !Alignment::reflect($ada, '2031-02-17', 'Too late')['ok']);
ck('E: a week that is not a Monday cannot', !Alignment::reflect($ada, '2031-03-04', 'Wrong key')['ok']);
ck('E: it is the member\'s alone', Alignment::reflectionOf($bayo, $day) === '' && Alignment::forMember($ada, $ed)['week_reflection'] === 'This week I kept every promise but one.');
ck('E: emptying it clears it', Alignment::reflect($ada, $day, '  ')['ok'] && Alignment::reflectionOf($ada, $day) === '');
ck('E: over the limit is refused', !Alignment::reflect($ada, $day, str_repeat('x', Alignment::REFLECTION_MAX + 1))['ok']);

/* ── F: the site works the zodiac out from the birthday; nobody sees it (owner, 2026-12-20) ── */
$signCases = ['01-19' => 'capricorn', '01-20' => 'aquarius', '02-29' => 'pisces', '03-21' => 'aries', '07-22' => 'cancer', '07-23' => 'leo',
              '11-21' => 'scorpio', '11-22' => 'sagittarius', '12-21' => 'sagittarius', '12-22' => 'capricorn', '12-31' => 'capricorn'];
$signBad = [];
foreach ($signCases as $md => $want) if (Alignment::signFor($md) !== $want) $signBad[] = "$md=" . Alignment::signFor($md);
ck('F: the sign comes from the birthday, at the edges too', $signBad === [], implode(', ', $signBad));
ck('F: not a real day, no sign', Alignment::signFor('02-30') === '' && Alignment::signFor('13-01') === '' && Alignment::signFor('') === '');
Prefs::set($chi, 'alignment.zodiac', '');
Birthdays::set($chi, '');
ck('F: no birthday and nothing saved, no nudge', Alignment::signOf($chi) === '' && Alignment::forMember($chi, $ed)['nudge'] === '');
Birthdays::set($chi, '07-30');
ck('F: a birthday gives the sign and its trait', Alignment::signOf($chi) === 'leo' && Alignment::traitOf($chi) === 'your warmth');
$fa = Alignment::forMember($chi, $ed);
ck('F: the nudge is tailored and never names a sign', str_starts_with($fa['nudge'], 'Bring your warmth to today’s theme of ') && !preg_match('/' . implode('|', Alignment::SIGNS) . '|zodiac/i', $fa['nudge']));
ck('F: a member\'s payloads carry no sign', !array_key_exists('zodiac', $fa) && !array_key_exists('zodiac', Alignment::settings($chi)) && !array_key_exists('signs', Alignment::settings($chi))
   && !preg_match('/leo|zodiac/i', json_encode([$fa, Alignment::settings($chi)])));
Birthdays::set($chi, '');
Prefs::set($chi, 'alignment.zodiac', 'aries');
ck('F: a sign saved earlier counts only when there is no birthday', Alignment::traitOf($chi) === 'your boldness');
Birthdays::set($chi, '05-01');
ck('F: the birthday wins over a saved sign', Alignment::signOf($chi) === 'taurus');
ck('F: a member cannot set a sign', Alignment::saveSettings($chi, ['zodiac' => 'leo'])['ok'] && Alignment::signOf($chi) === 'taurus'
   && str_contains((string) file_get_contents(AV_ROOT . '/portal/alignment.php'), "array_intersect_key(\$in, ['focus' => 1])"));
$pc = EngagePersonal::context($chi);
ck('F: the member\'s messages can use the trait, never the sign', $pc['trait'] === 'your steadiness' && !preg_match('/taurus|zodiac/i', EngagePersonal::factsForAi($pc)));
$tSeen = false;
for ($i = 0; $i < 40 && !$tSeen; $i++) { $c2 = $pc; $c2['uid'] = $chi + $i * 7919; $tSeen = str_contains(EngagePersonal::line($c2, 'affirm'), 'Bring your steadiness'); }
ck('F: an affirmation message can carry the trait', $tSeen);
Prefs::set($chi, 'alignment.zodiac', 'leo');
$zm = require AV_ROOT . '/db/migrations/0052_remove_zodiac.php';
$zm['up'](Database::pdo(), Database::pdo(), 'sqlite');
ck('F: migration 0052 keeps the saved signs', Prefs::get($chi, 'alignment.zodiac', 'gone') === 'leo');
/* A server that ran 0052's first body (which deleted signs) takes the reissued one instead of stopping; any other edit still stops. */
$mdb = Database::pdo();
Migrations::ensureTable($mdb);
$keep = $mdb->query('SELECT * FROM schema_migrations WHERE version = 52')->fetch(PDO::FETCH_ASSOC) ?: null;
$now52 = Migrations::checksum(AV_ROOT . '/db/migrations/0052_remove_zodiac.php');
$put52 = static function (string $sum) use ($mdb): void {
    $mdb->exec('DELETE FROM schema_migrations WHERE version = 52');
    $mdb->prepare('INSERT INTO schema_migrations (version, name, checksum, applied_at, ms) VALUES (52, ?, ?, ?, 0)')->execute(['remove_zodiac', $sum, gmdate('Y-m-d H:i:s')]);
};
$sum52 = static fn(): string => (string) $mdb->query('SELECT checksum FROM schema_migrations WHERE version = 52')->fetchColumn();
$put52(Migrations::REISSUED[52][1]);
Migrations::reconcile($mdb);
ck('F: the old 0052 in a ledger is accepted as reissued', $sum52() === $now52 && !in_array(52, array_column(Migrations::status($mdb)['edited'], 'version'), true));
$put52(str_repeat('a', 64));
Migrations::reconcile($mdb);
ck('F: any other edit of 0052 is still refused', $sum52() === str_repeat('a', 64) && in_array(52, array_column(Migrations::status($mdb)['edited'], 'version'), true));
ck('F: the reissued body is not the old one', $now52 !== Migrations::REISSUED[52][1]);
$mdb->exec('DELETE FROM schema_migrations WHERE version = 52');
if ($keep) $mdb->prepare('INSERT INTO schema_migrations (version, name, checksum, applied_at, ms) VALUES (?,?,?,?,?)')->execute([$keep['version'], $keep['name'], $keep['checksum'], $keep['applied_at'], $keep['ms']]);
$zHits = '';
foreach (['portal/views/today.php', 'portal/affirmation.js', 'portal/home.css', 'portal/index.php', 'portal/alignment.php', 'admin/app.js', 'admin/api.php'] as $zf) {
    if (preg_match('/zodiac|Alignment::SIGNS|hvAffSign|signOf|traitOf/i', (string) file_get_contents(AV_ROOT . '/' . $zf))) $zHits .= $zf . ' ';
}
ck('F: no member or staff screen shows or asks for a sign' . ($zHits !== '' ? ' (' . trim($zHits) . ')' : ''), $zHits === '');
Prefs::set($chi, 'alignment.zodiac', '');
Birthdays::set($chi, '');

/* ── The library's focus versions (ADR 0109) ─────────────────────────── */
$lib = (array) require AV_ROOT . '/lib/alignment_versions.php';
$all = [];
foreach (Aspirations::FOCUSES as $f => $_) for ($w = 1; $w <= 7; $w++) if (isset($lib[$f][$w]) && count($lib[$f][$w]) === 3) $all[] = $lib[$f][$w];
ck('library: a version for every focus on every day of the week (56)', count($all) === 56 && array_keys($lib) === array_keys(Aspirations::FOCUSES));
$bad = array_filter($all, static function ($v) { $t = ' ' . mb_strtolower(implode(' ', $v));
    foreach (EngageAi::BANNED as $b) if (str_contains($t, $b)) return true;
    return preg_match('/[—–]|\b(behind|missed|overdue|failed)\b/u', $t) === 1 || mb_strlen($v[0]) > EngageAi::LIMITS['affirm']; });
ck('library: none uses a banned or blaming word, a dash, or runs over the affirmation limit', $bad === []);
ck('library: the version follows the day\'s theme (Monday is purpose)', Alignment::libraryVersion('career', '2031-03-03')['body'] === $lib['career'][1][0] && Alignment::libraryVersion('career', '2031-03-09')['body'] === $lib['career'][7][0]);
ck('library: no focus, no version', Alignment::libraryVersion('', $day) === null && Alignment::libraryVersion('nonsense', $day) === null);

/* ── G: AI drafts, the calendar, the counts ──────────────────────────── */
$calls = 0;
Alignment::$drafter = static function (string $base, string $focus, string $theme) use (&$calls): ?array {
    $calls++;
    return $focus === 'Personal & wellbeing' ? null : ['body' => "For $focus: $base", 'reflection' => 'A question for ' . $theme, 'action' => 'One step today.'];
};
$dr = Alignment::draftVariants($aff['id'], $writer);
ck('G: the AI drafts only the focuses with no version (leadership has one)', ($dr['ok'] ?? false) && $calls === 7 && count($dr['drafted']) === 6 && $dr['failed'] === 1);
ck('G: every AI draft waits as a draft', array_filter($dr['drafted'], fn($x) => $x['status'] !== 'draft' || $x['source'] !== 'ai') === []);
$aiId = (int) $dr['drafted'][0]['id'];
ck('G: whoever asked for the drafts cannot approve them', !Alignment::approveVariant($aiId, $writer)['ok']);
ck('G: a draft never reaches a member before approval', !str_starts_with(Alignment::forMember($ada, $ed)['statement'], 'For '));
$pending = Engage::addAffirmation('I am patient with growth, mine and other people\'s, all day long.', '2031-03-05', '', $writer)['affirmation'];
ck('G: an affirmation not yet approved gets no drafts', !Alignment::draftVariants($pending['id'], $writer)['ok']);
/* In rounds (ADR 0109): a round stops when its time is up, after at least one; failed focuses are skipped next time, with the reason. */
$rAff = Engage::addAffirmation('I build with patience, one honest brick at a time.', '2031-03-25', '', $writer)['affirmation'];
Engage::approveAffirmation($rAff['id'], $approver);
Alignment::$drafter = static fn(string $b, string $f, string $t) => $f === 'Career' ? 'Rate limit reached (groq)' : ['body' => "For $f: $b", 'reflection' => 'Why?', 'action' => 'Do it.'];
$r1 = Alignment::draftVariants($rAff['id'], $writer, [], 0.0);
ck('rounds: with no time left a round still drafts one, and says how many are left', $r1['tried'] === 1 && count($r1['drafted']) === 1 && $r1['left'] === 7);
$skip = []; $errs = []; $rounds = 1;
while ($rounds < 12) { $rx = Alignment::draftVariants($rAff['id'], $writer, $skip, 0.0); $rounds++; $skip = array_merge($skip, $rx['failed_focuses']); $errs = array_merge($errs, $rx['errors']); if ($rx['left'] === 0) break; }
ck('rounds: the rounds finish every focus, skipping the one that failed', $rounds === 8 && $skip === ['career'] && count(Alignment::variantsOf($rAff['id'])) === 7);
ck('rounds: the reason the AI gave is passed on', $errs === ['Rate limit reached (groq)']);
ck('rounds: the Studio sends the skip list', str_contains((string) file_get_contents(AV_ROOT . '/admin/api.php'), "Alignment::draftVariants((int) (\$body['affirmation_id'] ?? 0), \$alBy, array_map('strval', (array) (\$body['skip'] ?? [])))"));
$db->prepare('DELETE FROM alignment_variants WHERE affirmation_id = ?')->execute([$rAff['id']]);
Alignment::$drafter = null;
$cal = Alignment::calendar(14);
ck('G: the calendar covers two weeks from today', count($cal) === 14 && $cal[0]['day'] === $day && $cal[0]['theme'] === 'Purpose & vision');
$lf = array_column(Alignment::libraryFor($aff['id'], $day), 'focus');
ck('library: the Studio lists library versions only for focuses with no approved version (leadership has one)', count($lf) === 7 && !in_array('leadership', $lf, true));
ck('G: with today\'s affirmation and how many versions are approved', $cal[0]['affirmation_id'] === $aff['id'] && $cal[0]['versions'] === 1 && $cal[0]['drafts'] === 6 && $cal[0]['focuses'] === 8);
/* The calendar shows what each open day will really get (the screenshot: every future day said
   "Nothing approved", with nothing to open). Other files' reserve lines are set aside, then restored. */
$parked = $db->query("SELECT id FROM engage_affirmations WHERE status = 'approved' AND publish_on = ''")->fetchAll(PDO::FETCH_COLUMN);
if ($parked) $db->exec("UPDATE engage_affirmations SET status = 'parked_test' WHERE id IN (" . implode(',', array_map('intval', $parked)) . ')');
$cal = array_column(Alignment::calendar(14), null, 'day');
ck('G: with no reserve, an open day shows the library line it will get, not "nothing"', $cal['2031-03-04']['source'] === 'library' && $cal['2031-03-04']['body'] !== '' && $cal['2031-03-04']['affirmation_id'] === 0);
ck('G: a library day cannot be scheduled in the past or more than a month ahead', !Alignment::scheduleLibrary('2031-03-02', $writer)['ok'] && !Alignment::scheduleLibrary('2031-04-10', $writer)['ok'] && !Alignment::scheduleLibrary('soon', $writer)['ok']);
ck('G: a day that has its affirmation cannot be scheduled over', !Alignment::scheduleLibrary($day, $writer)['ok']);
$sch = Alignment::scheduleLibrary('2031-03-04', $writer);
$cal = array_column(Alignment::calendar(14), null, 'day');
ck('G: scheduling the library line gives the day an affirmation, so its versions can be opened', $sch['ok'] && $cal['2031-03-04']['affirmation_id'] === $sch['affirmation_id'] && $cal['2031-03-04']['source'] === 'scheduled');
ck('G: …once', !Alignment::scheduleLibrary('2031-03-04', $writer)['ok']);
$au = $db->prepare("SELECT COUNT(*) FROM lms_audit WHERE action = 'alignment.schedule_library' AND target = ?");
$au->execute(['affirmation:' . $sch['affirmation_id']]);
ck('G: scheduling is audited', (int) $au->fetchColumn() === 1);
ck('G: the morning uses the scheduled line', (Engage::edition('2031-03-04', false)['id'] ?? 0) === $sch['affirmation_id']);
$r1 = Engage::addAffirmation('I lend my hands where they are needed today.', '', '', $writer)['affirmation']; Engage::approveAffirmation($r1['id'], $approver);
$r2 = Engage::addAffirmation('I speak with care and listen with patience.', '', '', $writer)['affirmation']; Engage::approveAffirmation($r2['id'], $approver);
$cal = array_column(Alignment::calendar(14), null, 'day');
ck('G: open days take the reserve in turn, not the first line every day', $cal['2031-03-05']['affirmation_id'] === $r1['id'] && $cal['2031-03-06']['affirmation_id'] === $r2['id'] && $cal['2031-03-07']['affirmation_id'] === $r1['id']);
ck('G: a reserve day has nothing to schedule', !Alignment::scheduleLibrary('2031-03-05', $writer)['ok']);
$api = (string) file_get_contents(AV_ROOT . '/admin/api.php');
ck('G: scheduling is a POST staff action in the Studio\'s capability list', str_contains($api, "'engage_align_draft', 'engage_align_schedule',") && preg_match("~case 'engage_align_schedule': \{\s*if \(\\\$method !== 'POST'\)~", $api) === 1);
$db->prepare('DELETE FROM engage_affirmations WHERE id IN (?,?)')->execute([$r1['id'], $r2['id']]);
if ($parked) $db->exec("UPDATE engage_affirmations SET status = 'approved' WHERE id IN (" . implode(',', array_map('intval', $parked)) . ')');
$ac = Alignment::ackCounts(7);
ck('G: staff see how many affirmed, never who or what they wrote', $ac !== [] && array_keys($ac[count($ac) - 1]) === ['day', 'n'] && !str_contains(json_encode($ac), 'grant'));

/* ── H: the morning message and the site ─────────────────────────────── */
Prefs::set($ada, Alignment::PREF_FOCUS, 'leadership');
$s = Alignment::forSend($ed, $ada);
ck('H: the morning message carries the member\'s version', str_starts_with($s['body'], 'I lead by serving'));
ck('H: and the day\'s action', ($s['action_line'] ?? '') === 'Today’s action: ' . Alignment::WEEK[1][2]);
$eng = (string) file_get_contents(AV_ROOT . '/lib/Engage.php');
ck('H: the send uses it', str_contains($eng, 'Alignment::forSend($ed, $uid)') && str_contains($eng, "\$ed['action_line']"));
$api = (string) file_get_contents(AV_ROOT . '/admin/api.php'); $ep = (string) file_get_contents(AV_ROOT . '/portal/alignment.php');
ck('H: the member endpoint is CSRF-checked and rate-limited, and handles only the member\'s own record', str_contains($ep, "av_require_write(\$uid, 'alignment'") && str_contains($ep, 'Alignment::acknowledge($uid') && !preg_match('/user_id\'?\]?\s*\?\?/', $ep));
ck('H: the Studio actions are an editor\'s, like the affirmations', (bool) preg_match("/'engage_align', 'engage_align_add', 'engage_align_edit', 'engage_align_approve'/", $api));
$tv = (string) file_get_contents(AV_ROOT . '/portal/views/today.php');
ck('H: Today shows the alignment, the reflection and the focus', str_contains($tv, 'Alignment::forMember') && str_contains($tv, 'id="hvAffRefl"') && str_contains($tv, 'id="hvAffFocus"'));
/* The owner's ask (2026-12-20): the first thing after the gold hero, and shareable. */
$heroEnd = strpos($tv, '<section class="hv-hero"'); $affAt = strpos($tv, '<section class="hv-aff"'); $askAt = strpos($tv, '<div class="hv-ask">');
/* ADR 0137: straight after the greeting, on a phone and a desktop, as ONE slim line that opens in
   place (the line from candidate A); shown once, so never again in the side column. */
$heroClose = $heroEnd === false ? false : strpos($tv, '</section>', $heroEnd);
ck('H: the alignment is the one line straight after the greeting, before the task bar and the list', $heroEnd !== false && $affAt > $heroClose && $affAt < $askAt
   && $affAt < strpos($tv, 'id="hvTodayH"') && $affAt < strpos($tv, 'id="hvJourneyH"')
   && !str_contains(substr($tv, (int) $heroClose + 10, $affAt - (int) $heroClose - 10), '<section')
   && substr_count($tv, '<section class="hv-aff"') === 1 && !str_contains(substr($tv, (int) strpos($tv, '<div class="hv-side">')), 'hv-aff'));
ck('H: the card is whole, as it always was: the label, the day and theme, the words, then the buttons (owner, 2026-12-27)',
   str_contains($tv, '<section class="hv-aff" aria-labelledby="hvAffH"') && !str_contains($tv, 'hv-aff-fold') && !str_contains($tv, 'hv-aff-peek')
   && strpos($tv, 'id="hvAffH"') < strpos($tv, 'id="hvAffText"') && strpos($tv, 'id="hvAffText"') < strpos($tv, 'id="hvAffAckBtn"'));
ck('H: two buttons on the card, affirm and share; copying waits in the share menu',
   str_contains($tv, 'id="hvAffShare"') && str_contains($tv, '<span class="hv-wide">Share the affirmation</span><span class="hv-narrow">Share the card</span>')
   && strpos($tv, 'data-aff-copy="hvAffText"') > strpos($tv, 'id="hvAffShareMenu"') && substr_count($tv, 'data-aff-copy="hvAffText"') === 1);
ck('H: the greeting and the card make one picture to post: the card tucks under the band, and nothing floats over it',
   str_contains($css = (string) file_get_contents(AV_ROOT . '/portal/home.css'), '.hv .hv-aff { position:relative; z-index:1; margin-top:-32px;')
   && str_contains($css, 'body.hv-poster .chioma-root, body.hv-poster .tdp { opacity:0; pointer-events:none;')
   && str_contains((string) file_get_contents(AV_ROOT . '/portal/home.js'), "document.body.classList.toggle('hv-poster', es[0].isIntersecting);"));
ck('H: it can be shared: the share sheet, WhatsApp, X, Facebook, the picture and the link', str_contains($tv, 'id="hvAffShare"') && str_contains($tv, 'https://wa.me/?text=')
   && str_contains($tv, 'twitter.com/intent/tweet') && str_contains($tv, 'facebook.com/sharer') && str_contains($tv, 'download="afrovanguard-alignment-') && str_contains($tv, 'id="hvAffLink"')
   && str_contains((string) file_get_contents(AV_ROOT . '/portal/affirmation.js'), 'navigator.share'));

/* The public page and card a share links to (lib/AffirmationCard.php). */
Engage::$now = null;
$pub = AffirmationCard::published('2999-01-01');
ck('H: a future day is never shown; the latest published one is', $pub === null || $pub['day'] <= Engage::hqToday());
$pdoA = Database::pdo();
$pdoA->prepare("INSERT INTO engage_affirmations (body, card_url, publish_on, status, created_by, created_at, approved_by, approved_at) VALUES (?, '', '', 'draft', 'a@x.co', ?, '', '')")->execute(['An unapproved draft nobody may see.', Engage::stamp()]);
$draftId = (int) $pdoA->lastInsertId();
$pdoA->prepare('INSERT INTO engage_affirmations (body, card_url, publish_on, status, created_by, created_at, approved_by, approved_at) VALUES (?, \'\', \'2001-02-03\', \'approved\', \'a@x.co\', ?, \'b@x.co\', ?)')->execute(['I keep my word, in small things first.', Engage::stamp(), Engage::stamp()]);
$pubId = (int) $pdoA->lastInsertId();
$pdoA->prepare('INSERT INTO engage_editions (day, affirmation_id, source, published_at) VALUES (?,?,?,?)')->execute(['2001-02-03', $pubId, 'scheduled', Engage::stamp()]);
$pubD = AffirmationCard::published('2001-02-03');
ck('H: a published day is shareable, with its theme', $pubD !== null && $pubD['body'] === 'I keep my word, in small things first.' && $pubD['theme'] === Alignment::theme('2001-02-03')['theme']);
ck('H: a day with no edition falls back to a published one, never to a draft', ($x = AffirmationCard::published('2001-02-04')) === null || $x['body'] !== 'An unapproved draft nobody may see.');
ck('H: a malformed day is not read', ($y = AffirmationCard::published("2001-02-03' OR 1=1")) === null || $y['day'] !== "2001-02-03' OR 1=1");
$png = AffirmationCard::png($pubD);
ck('H: the card is a 1080-pixel square PNG', $png === null || (str_starts_with($png, "\x89PNG") && (getimagesizefromstring($png)[0] ?? 0) === 1080 && (getimagesizefromstring($png)[1] ?? 0) === 1080));
ck('H: the share text carries the words, the motto and the public link', str_contains(AffirmationCard::shareText('I rise.', '2001-02-03'), '“I rise.”') && str_contains(AffirmationCard::shareText('I rise.', '2001-02-03'), 'I affirm. I act. I grow.') && str_ends_with(AffirmationCard::shareText('I rise.', '2001-02-03'), '/affirmation/?d=2001-02-03'));
$pdoA->prepare('DELETE FROM engage_editions WHERE day = ?')->execute(['2001-02-03']);
$pdoA->prepare('DELETE FROM engage_affirmations WHERE id IN (?,?)')->execute([$draftId, $pubId]);
ck('H: the Studio has the calendar', str_contains((string) file_get_contents(AV_ROOT . '/admin/index.php'), 'id="engAlignCal"'));

/* Clean up. */
Engage::$now = null;
$db->prepare('DELETE FROM engage_editions WHERE day >= ?')->execute(['2031-01-01']);
foreach ([$aff['id'], $pending['id']] as $a) $db->prepare('DELETE FROM alignment_variants WHERE affirmation_id = ?')->execute([$a]);
$db->prepare("DELETE FROM engage_affirmations WHERE publish_on >= ?")->execute(['2031-01-01']);
foreach ([$ada, $bayo, $chi] as $u) {
    foreach (['alignment_acks', 'alignment_reflections', 'aspirations', 'user_prefs'] as $t) { try { $db->prepare("DELETE FROM $t WHERE user_id = ?")->execute([$u]); } catch (Throwable $e) {} }
    $db->prepare('DELETE FROM lms_users WHERE id = ?')->execute([$u]);
}
