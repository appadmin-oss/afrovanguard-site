<?php
/**
 * tests/personrecord.test.php — a People profile fills itself in (lib/PersonRecord.php,
 * ADR 0023), Project Directors sit on the Board, and the spotlight is "Trustees".
 *
 * Pinned: member since (earliest evidence), tasks completed, projects executed as
 * led / collaborative / solo, the summary sentence for a profile with no bio, counts
 * only (no goal or task title reaches the page), the person's "hide my activity", and
 * nothing of the kind for anyone under 18.
 */
declare(strict_types=1);

require_once AV_ROOT . '/lib/people.php';

$pdo = Database::pdo();
av_team_ensure($pdo);
Goals::ensure();
VolunteerProjects::ensure();
(new ReflectionMethod('Collab', 'ensureTasks'))->invoke(null);

$sfx = bin2hex(random_bytes(4));
$dom = defined('AV_ORG_DOMAIN') ? AV_ORG_DOMAIN : 'afrovanguard.org.ng';
$user = static function (string $name, string $email, string $created) use ($pdo): int {
    $pdo->prepare("INSERT INTO lms_users (name, email, password_hash, status, created_at) VALUES (?,?,'','active',?)")->execute([$name, $email, $created]);
    return (int) $pdo->lastInsertId();
};
$me   = $user('Record Tester', "record.$sfx@$dom", '2025-06-01 09:00:00');
$peer = $user('Record Peer', "peer.$sfx@example.org", '2025-01-01 09:00:00');

$pdo->prepare("INSERT INTO team (name, role, tier, email, body, office, active, listed_consent_at, listed_consent_text, created_at) VALUES (?,?,?,?,?,?,1,?,?,?)")
    ->execute(["Record Tester$sfx", 'Project Director', 'director', "record.$sfx@$dom", 'sts', 'project-director', gmdate('Y-m-d H:i:s'), AV_TEAM_LISTING_CONSENT, '2026-12-01 00:00:00']);
$tid = (int) $pdo->lastInsertId();

$goal = static function (string $title, int $author) use ($pdo): int {
    $pdo->prepare("INSERT INTO team_goals (author_id, title, progress, closed, created_at, updated_at) VALUES (?,?,100,1,'2026-01-01','2026-06-01')")->execute([$author, $title]);
    return (int) $pdo->lastInsertId();
};
$task = static function (int $goalId, int $who, int $n, int $done = 1) use ($pdo): void {
    for ($i = 0; $i < $n; $i++) $pdo->prepare("INSERT INTO collab_tasks (creator_id, assignee_id, title, done, goal_id, created_at) VALUES (?,?,?,?,?,'2026-02-01')")->execute([$who, $who, "Secret task $i", $done, $goalId]);
};
$led1 = $goal("Secret goal led $sfx", $me);    $task($led1, $me, 2); $task($led1, $peer, 1);
$led2 = $goal("Secret goal led2 $sfx", $me);   $task($led2, $peer, 3);
$solo = $goal("Secret goal solo $sfx", $me);   $task($solo, $me, 4);
$coll = $goal("Secret goal collab $sfx", $peer); $task($coll, $me, 1); $task($coll, $peer, 2);
$open = $goal("Secret goal open $sfx", $me);   $pdo->prepare('UPDATE team_goals SET closed = 0, progress = 40 WHERE id = ?')->execute([$open]); $task($open, $me, 1);
$task(0, $me, 5);       // standalone tasks, done
$task(0, $me, 3, 0);    // not done: never counted
$proj = (int) $pdo->query("SELECT id FROM vol_projects WHERE active = 1 ORDER BY id LIMIT 1")->fetchColumn();
if ($proj) $pdo->prepare("INSERT INTO vol_assignments (user_id, project_id, type, status, since) VALUES (?,?,'coordinator','active','2023-04-10')")->execute([$me, $proj]);

/* ══ The record ═════════════════════════════════════════════════════════ */
$ex = PersonRecord::executed($pdo, $me);
ck('record: projects executed are counted by how: 2 led, 1 collaborative, 1 solo', $ex === ['led' => 2, 'solo' => 1, 'collab' => 1, 'total' => 4]);
ck('record: an unfinished goal is not "executed"', $ex['total'] === 4);
ck('record: the peer sees the same goals from their side (led their own, collaborated on two of mine)', PersonRecord::executed($pdo, $peer) === ['led' => 1, 'solo' => 0, 'collab' => 2, 'total' => 3]);
ck('record: tasks completed counts finished tasks only (2+4+1+1+5)', PersonRecord::tasksDone($pdo, $me) === 13);
ck('record: member since is the earliest evidence (a project joined before the account)', PersonRecord::memberSince($pdo, $me, '2026-12-01 00:00:00') === ($proj ? '2023-04-10' : '2025-06-01'));
MemberRoster::ensure();
$pdo->prepare('DELETE FROM member_profiles WHERE user_id = ?')->execute([$me]);
$pdo->prepare("INSERT INTO member_profiles (user_id, joined_on, updated_at) VALUES (?, '2017-03-05', '')")->execute([$me]);
ck('record: member since is the join date staff recorded, even before any other evidence', PersonRecord::memberSince($pdo, $me, '2026-12-01 00:00:00') === '2017-03-05');
$pdo->prepare("UPDATE member_profiles SET joined_on = '2019-02-30' WHERE user_id = ?")->execute([$me]);
ck('record: a recorded date that is not a real date is not used', MemberRoster::joinedOn($me) === '' && PersonRecord::memberSince($pdo, $me, '2026-12-01 00:00:00') !== '2019-02-30');
$pdo->prepare('DELETE FROM member_profiles WHERE user_id = ?')->execute([$me]);
ck('record: under 18 is worked out from a full birthday only', PersonRecord::isMinor('2012-05-01', '2026-12-13') && !PersonRecord::isMinor('2000-05-01', '2026-12-13') && !PersonRecord::isMinor('05-01', '2026-12-13'));
ck('record: the summary says the post, where, and the projects, without repeating the counts', PersonRecord::summary('Ada Okafor', 'Project Director', 'Street-to-Stardom (STS)', ['Techome', 'MediaPro'])
   === 'Ada serves as Project Director in Street-to-Stardom (STS), and works across Techome and MediaPro.');
ck('record: no role, no summary', PersonRecord::summary('Ada Okafor', '', 'The Executive', []) === '');

/* ══ The profile ════════════════════════════════════════════════════════ */
$html = render_page(AV_ROOT . '/people/index.php', ['id' => (string) $tid]);
ck('profile: shows member since, tasks completed and projects executed',
   (bool) preg_match('~<dt>Member since</dt><dd><time datetime="\d{4}-\d{2}-\d{2}"~', $html) && (bool) preg_match('~<dt>Tasks completed</dt><dd class="av-num">13</dd>~', $html)
   && (bool) preg_match('~<dt>Projects executed</dt><dd class="av-num">4</dd>~', $html) && str_contains($html, '<span>2 led</span> · <span>1 collaborative</span> · <span>1 solo</span>'));
ck('profile: with no bio, the summary stands in for it', str_contains($html, 'class="ppl-pbio ppl-pbio--auto"') && str_contains($html, 'serves as Project Director in Street-to-Stardom (STS)') && !str_contains($html, 'completed 13 tasks'));
ck('profile: counts only: no goal or task title reaches the page', !str_contains($html, 'Secret goal') && !str_contains($html, 'Secret task'));
ck('profile: the journey lists dated steps', !$proj || (str_contains($html, 'class="ppl-tl"') && str_contains($html, '<time datetime="2023-04-10">')));

/* Quarterly commitment certificates (ADR 0032) show on the profile, with the check link. */
MeetingDiary::ensure();
$ccSerial = 'AVC-' . strtoupper(substr($sfx . '00000000', 0, 10)) . '-2026Q3';
$pdo->prepare("INSERT INTO commitment_certificates (user_id, quarter, serial, commitment_pct, cpi, detail, status, issued_at) VALUES (?, '2026-Q3', ?, 61, 612, '{}', 'valid', '2026-10-02 08:00:00')")->execute([$me, $ccSerial]);
$cc = render_page(AV_ROOT . '/people/index.php', ['id' => (string) $tid]);
ck('profile: commitment certificates show, latest with its CPI and check link', str_contains($cc, '<dt>Commitment certificates</dt>') && str_contains($cc, 'commitment.php?serial=' . rawurlencode($ccSerial)) && str_contains($cc, '2026 Q3, CPI 612'));

$pdo->prepare('UPDATE team SET activity_hidden = 1 WHERE id = ?')->execute([$tid]);
$hid = render_page(AV_ROOT . '/people/index.php', ['id' => (string) $tid]);
ck('profile: "hide my activity" leaves member since and drops tasks, projects, certificates and the journey',
   str_contains($hid, '<dt>Member since</dt>') && !str_contains($hid, '<dt>Commitment certificates</dt>') && !str_contains($hid, '<dt>Tasks completed</dt>') && !str_contains($hid, 'class="ppl-tl"') && !str_contains($hid, 'completed 13 tasks'));
$pdo->prepare("UPDATE team SET activity_hidden = 0, birthday = '2011-03-03' WHERE id = ?")->execute([$tid]);
$kid = render_page(AV_ROOT . '/people/index.php', ['id' => (string) $tid]);
ck('profile: under 18, no tasks or projects whatever the setting', !str_contains($kid, '<dt>Tasks completed</dt>') && !str_contains($kid, '<dt>Projects executed</dt>'));
$pdo->prepare("UPDATE team SET birthday = '' WHERE id = ?")->execute([$tid]);

/* The directory keeps birthdays as "MM-DD" (av_team_save), so age must come from elsewhere. */
Birthdays::ensure();
$keep = $pdo->query("SELECT * FROM team WHERE id = $tid")->fetch(PDO::FETCH_ASSOC);
$kidHtml = static fn(): string => render_page(AV_ROOT . '/people/index.php', ['id' => (string) $tid]);
$noWork = static fn(string $h): bool => !str_contains($h, '<dt>Tasks completed</dt>') && !str_contains($h, '<dt>Projects executed</dt>') && !str_contains($h, 'class="ppl-tl"');
av_team_save($pdo, ['id' => $tid, 'name' => 'Record Tester', 'birthday' => '2011-03-03', 'email' => "record.$sfx@$dom", 'active' => 1, 'listed' => 1]);
ck('directory: a full birthday is still not stored by the Studio (why minorFor reads elsewhere)', (string) $pdo->query("SELECT birthday FROM team WHERE id = $tid")->fetchColumn() === '');
$pdo->prepare("UPDATE lms_users SET birthday = '03-03', birth_year = 2011 WHERE id = ?")->execute([$me]);
ck('minor: the account birth year hides tasks, projects and the journey', $noWork($kidHtml()));
$pdo->prepare("UPDATE lms_users SET birthday = '', birth_year = 2010 WHERE id = ?")->execute([$me]);
ck('minor: a birth year with no day counts as the youngest it could be', PersonRecord::minorFor($pdo, ['email' => "record.$sfx@$dom"], $me, '2028-06-01'));
$pdo->prepare("UPDATE lms_users SET birthday = '', birth_year = 0 WHERE id = ?")->execute([$me]);
ck('minor: with no year anywhere the profile shows as before', !$noWork($kidHtml()));
NgvDb::pdo()->prepare("INSERT INTO ngv_applications (name, email, age, created_at) VALUES ('Record Tester', ?, '15', ?)")->execute(["record.$sfx@$dom", gmdate('Y-m-d H:i:s', strtotime('-1 year'))]);
ck('minor: an NGV application\'s typed age, aged by the years since, hides the work', $noWork($kidHtml()));
NgvDb::pdo()->prepare('DELETE FROM ngv_applications WHERE LOWER(email) = ?')->execute(["record.$sfx@$dom"]);
NgvDb::pdo()->prepare("INSERT INTO ngv_applications (name, email, dob) VALUES ('Record Tester', ?, '2000-01-01')")->execute(["record.$sfx@$dom"]);
ck('minor: an adult date of birth on an NGV application changes nothing', !$noWork($kidHtml()));
NgvDb::pdo()->prepare('DELETE FROM ngv_applications WHERE LOWER(email) = ?')->execute(["record.$sfx@$dom"]);

/* The Studio must not wipe links a member set in the portal. */
av_team_set_socials($pdo, "record.$sfx@$dom", ['fb' => 'facebook.com/rt', 'tt' => 'https://www.tiktok.com/@rt', 'yt' => 'https://youtube.com/@rt']);
av_team_save($pdo, ['id' => $tid, 'name' => 'Record Tester', 'email' => "record.$sfx@$dom", 'active' => 1]);
$soc = json_decode((string) $pdo->query("SELECT socials FROM team WHERE id = $tid")->fetchColumn(), true) ?: [];
ck('studio: a save that sends no socials keeps the member\'s own', ($soc['fb'] ?? '') === 'https://facebook.com/rt' && isset($soc['tt'], $soc['yt']));
$js = (string) file_get_contents(AV_ROOT . '/admin/app.js'); $form = (string) file_get_contents(AV_ROOT . '/admin/index.php');
$keys = array_keys(AV_TEAM_SOCIALS + ['email' => 1]);
ck('studio: the member editor reads and writes every network a member can set',
   (bool) array_product(array_map(fn($k) => (int) (str_contains($form, 'id="p_' . $k . '"') && preg_match("~SOCIAL_KEYS = \\[[^\\]]*'$k'~", $js)), $keys)));
av_team_set_socials($pdo, "record.$sfx@$dom", []);
unset($keep['id']);
$pdo->prepare('UPDATE team SET ' . implode(', ', array_map(fn($k) => "$k = :$k", array_keys($keep))) . ' WHERE id = :id')->execute($keep + ['id' => $tid]);

ck('own switch: av_team_set_activity hides and shows, and refuses an address with no row',
   av_team_set_activity($pdo, "record.$sfx@$dom", false) && (int) $pdo->query("SELECT activity_hidden FROM team WHERE id = $tid")->fetchColumn() === 1
   && av_team_set_activity($pdo, "record.$sfx@$dom", true) && (int) $pdo->query("SELECT activity_hidden FROM team WHERE id = $tid")->fetchColumn() === 0
   && !av_team_set_activity($pdo, "nobody.$sfx@$dom", true));
$api = (string) file_get_contents(AV_ROOT . '/portal/people-listing.php');
ck('own switch: the endpoint takes the address from the session, checks CSRF and logs', str_contains($api, "\$email = strtolower(trim((string) (\$u['email'] ?? '')));")
   && strpos($api, 'av_csrf_require();') < strpos($api, "if (\$action === 'activity_show'") && str_contains($api, "AdminAudit::log('people', \$show ? 'activity_show' : 'activity_hide'"));

/* ══ The directory: Project Directors on the Board; the spotlight is Trustees ══ */
$dir = render_page(AV_ROOT . '/people/index.php');
$src = (string) file_get_contents(AV_ROOT . '/people/index.php');
ck('directory: one section is headed "Trustees", with no separate Registered Trustees or Leadership section', substr_count($src, '>Trustees</h2>') === 1 && str_contains($src, '<h2 id="ppl-g-trustees-h">Trustees</h2>')
   && !str_contains($src, 'Registered Trustees</h2>') && !str_contains($dir, 'Registered Trustees</h2>') && !str_contains($dir, '>Leadership</h2>'));
preg_match('~id="ppl-g-board".*?</ul>~s', $dir, $bm);
ck('directory: a Project Director is listed under the Board of Directors', isset($bm[0]) && str_contains($bm[0], "Record Tester$sfx"));
$tdict = av_team_member_dict($pdo->query("SELECT * FROM team WHERE id = $tid")->fetch(PDO::FETCH_ASSOC));
$tf = av_people_facets($tdict, []);
ck('directory: …and the Board filter finds them (they are filed under both groups)', in_array('board', $tf, true) && in_array('directorates', $tf, true));
$bd = render_page(AV_ROOT . '/people/index.php', ['g' => 'board']);
ck('directory: …so ?g=board lists them', str_contains($bd, "Record Tester$sfx"));
ck('directory: the script filter reads the list of groups', str_contains((string) file_get_contents(AV_ROOT . '/people/people.js'), 'p.f.indexOf(st.g) !== -1'));
$h = Organogram::holders(array_map('av_team_member_dict', $pdo->query("SELECT * FROM team WHERE id = $tid")->fetchAll(PDO::FETCH_ASSOC)));
ck('organogram: a Project Director also holds a Board seat', isset($h['board/director']) && isset($h['sts/project-director']));

/* ══ Clean up (shared database) ═════════════════════════════════════════ */
$pdo->prepare('DELETE FROM collab_tasks WHERE creator_id IN (?, ?)')->execute([$me, $peer]);
$pdo->prepare('DELETE FROM team_goals WHERE author_id IN (?, ?)')->execute([$me, $peer]);
$pdo->prepare('DELETE FROM vol_assignments WHERE user_id = ?')->execute([$me]);
$pdo->prepare('DELETE FROM team WHERE id = ?')->execute([$tid]);
$pdo->prepare('DELETE FROM lms_users WHERE id IN (?, ?)')->execute([$me, $peer]);

/* ══ Social links (own, validated) and the profile layout ══════════════ */
$pdo->prepare("INSERT INTO team (name, role, tier, email, active, listed_consent_at, listed_consent_text) VALUES (?,?,?,?,1,?,?)")
    ->execute(["Social Tester$sfx", 'Volunteer', 'volunteer', "social.$sfx@$dom", gmdate('Y-m-d H:i:s'), AV_TEAM_LISTING_CONSENT]);
$sid = (int) $pdo->lastInsertId();
ck('socials: a link must be on its network (https, its own host or a subdomain)', av_team_social_ok('li', 'https://www.linkedin.com/in/ada') && av_team_social_ok('tw', 'https://x.com/ada')
   && !av_team_social_ok('li', 'https://evil.example/linkedin.com') && !av_team_social_ok('ig', 'https://notinstagram.com/x') && !av_team_social_ok('fb', 'http://facebook.com/x')
   && !av_team_social_ok('web', 'javascript:alert(1)') && av_team_social_ok('web', 'https://ada.example'));
$bad = av_team_set_socials($pdo, "social.$sfx@$dom", ['li' => 'https://example.com/ada']);
ck('socials: a wrong link is refused, naming the network, and nothing is saved', empty($bad['ok']) && str_contains((string) $bad['error'], 'LinkedIn')
   && (string) $pdo->query("SELECT socials FROM team WHERE id = $sid")->fetchColumn() === '');
$good = av_team_set_socials($pdo, "social.$sfx@$dom", ['li' => 'linkedin.com/in/ada', 'tt' => 'https://www.tiktok.com/@ada', 'email' => 'Ada@Example.org', 'xx' => 'https://x.example']);
ck('socials: "linkedin.com/in/…" is completed to https, unknown keys dropped, email kept', !empty($good['ok'])
   && $good['socials'] === ['li' => 'https://linkedin.com/in/ada', 'tt' => 'https://www.tiktok.com/@ada', 'email' => 'ada@example.org']);
ck('socials: only your own row: an address with no row is refused', empty(av_team_set_socials($pdo, "nobody.$sfx@$dom", [])['ok']));
$sp = render_page(AV_ROOT . '/people/index.php', ['id' => (string) $sid]);
ck('profile: the record sits in the hero, beside who they are', (bool) preg_match('~<header class="ppl-phero">.*<dl class="ppl-pstats".*</header>~s', $html));
ck('profile: the links show as icons under the name (email included)', (bool) preg_match('~<ul class="ppl-soc ppl-soc--hero">.*href="https://linkedin\.com/in/ada".*href="https://www\.tiktok\.com/@ada".*href="mailto:ada@example\.org"~s', $sp));
ck('profile: "Get in touch" is the email button, and the links are not listed a second time', str_contains($sp, '<h2 class="ppl-pcard-h" id="ppl-next-h">Get in touch</h2>')
   && str_contains($sp, 'href="mailto:ada@example.org">Email Social</a>') && !str_contains($sp, 'ppl-soc--named') && substr_count($sp, 'href="https://www.tiktok.com/@ada"') === 1);
ck('profile: the body is two parts: About and the journey, then the record and contact', str_contains($sp, '<div class="ppl-wrap ppl-pmain">') && str_contains($sp, '<aside class="ppl-paside"')
   && str_contains($sp, 'id="ppl-about-h">About Social</h2>'));
$pdo->prepare("UPDATE team SET socials = ? WHERE id = ?")->execute([json_encode(['li' => 'https://evil.example/in/x', 'ig' => 'http://instagram.com/old']), $sid]);
$sp2 = render_page(AV_ROOT . '/people/index.php', ['id' => (string) $sid]);
ck('profile: a link the Studio stored off its network is not shown; an old http one is shown as https', !str_contains($sp2, 'evil.example') && str_contains($sp2, 'href="https://instagram.com/old"'));
$api2 = (string) file_get_contents(AV_ROOT . '/portal/people-listing.php');
ck('socials endpoint: CSRF first, rate-limited, logged', strpos($api2, 'av_csrf_require();') < strpos($api2, "if (\$action === 'socials')") && str_contains($api2, "av_rate_ok('ppl_socials_'") && str_contains($api2, "AdminAudit::log('people', 'socials_set'"));
ck('trustees: the top trustees are the President, the Council Chair, the COO and the CFO', AV_PEOPLE_TOP_TRUSTEES === [['executive', 'president'], ['council', 'chair'], ['executive', 'coo'], ['executive', 'cfo']]);
$pdo->prepare('DELETE FROM team WHERE id = ?')->execute([$sid]);
