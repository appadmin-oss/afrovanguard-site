<?php
/**
 * tests/coistart.test.php — getting started in the COI (/coi/start/, ADR 0037).
 *
 * Pinned: each of the five steps is read from records, never ticked by hand,
 * and the first one not done is "now" (a pending ask is "waiting"); the page
 * takes the seat count and the agenda from the code that enforces them; a
 * signed-in page is personal and never cached; /coi/ shows the progress strip;
 * the sitemap lists the page and no /mentorship/ path is left.
 */
declare(strict_types=1);

/* These checks are about circles for one level, exactly (ADR 0132 lets one also take the levels below; circleform tests that). */
AvRules::save(['circles.reach_below' => '0'], 'test');
AvRules::save(['circles.generational' => '0'], 'test');   // this file proves the model where members open and ask (ADR 0132); generational.test.php proves ADR 0141

$pdo = Database::pdo();
Circles::ensure(); CircleSessions::ensure(); Commitments::ensure();
$sfx = bin2hex(random_bytes(4));
$mk = static function (string $name, string $email) use ($pdo): array {
    $pdo->prepare("INSERT INTO lms_users (name, email, password_hash, role, status, created_at) VALUES (?,?,'','member','active',?)")->execute([$name, $email, gmdate('Y-m-d H:i:s')]);
    $id = (int) $pdo->lastInsertId();
    return $pdo->query("SELECT * FROM lms_users WHERE id = $id")->fetch(PDO::FETCH_ASSOC);
};
$as = static function (?array $u): void {
    $r = new ReflectionClass('LmsAuth');
    foreach (['checked' => $u !== null, 'cache' => $u] as $k => $v) { $p = $r->getProperty($k); $p->setAccessible(true); $p->setValue(null, $v); }
};
$states = static fn(array $plan): array => array_column($plan['steps'], 'state', 'key');
$now = gmdate('Y-m-d H:i:s');

$lead = $mk("Circle Lead $sfx", "lead.$sfx@coi.test");
$ada  = $mk("Ada New $sfx", "ada.$sfx@coi.test");
$bola = $mk("Bola Partner $sfx", "bola.$sfx@coi.test");

/* ── Nothing done ── */
$p = CoiOnboarding::forMember((int) $ada['id']);
ck('coi start: a new member has done nothing, and the profile is next', $p['done'] === 0 && $p['next'] === 'profile' && $states($p)['profile'] === 'now' && $states($p)['circle'] === 'later');
ck('coi start: signed out, nothing is done and nothing is personal', CoiOnboarding::forMember(0)['done'] === 0);

/* ── Profile, then a pending ask ── */
av_test_profile_done((int) $ada['id'], (string) $ada['email']);
$pdo->prepare("INSERT INTO circles (name, lead_id, level, segment, status, created_at) VALUES (?,?,?,?, 'open', ?)")->execute(["Test Circle $sfx", (int) $lead['id'], 'O', 'org', $now]);
$cid = (int) $pdo->lastInsertId();
$pdo->prepare("INSERT INTO circle_members (circle_id, user_id, status, created_at) VALUES (?,?, 'pending', ?)")->execute([$cid, (int) $ada['id'], $now]);
$p = CoiOnboarding::forMember((int) $ada['id']);
ck('coi start: a finished profile ticks itself', $states($p)['profile'] === 'done' && $p['done'] === 1);
ck('coi start: before committing, the principle is next, and a pending ask still shows as waiting for the Lead', $p['next'] === 'charter' && $states($p)['charter'] === 'now' && $states($p)['circle'] === 'waiting' && $p['steps'][1]['url'] === '/portal/#coi-welcome');
CoiCharter::accept((int) $ada['id']);
$p = CoiOnboarding::forMember((int) $ada['id']);
ck('coi start: committing ticks the principle; the pending ask is then "waiting for the Lead", not done', $states($p)['charter'] === 'done' && $states($p)['circle'] === 'waiting' && $p['next'] === 'circle' && str_contains($p['steps'][2]['detail'], 'Lead accepts'));

/* ── In the circle, paired ── */
$pdo->prepare("INSERT INTO mentorships (mentor_id, mentee_id, status, created_at) VALUES (?,?, 'active', ?)")->execute([(int) $lead['id'], (int) $ada['id'], $now]);
$msid = (int) $pdo->lastInsertId();
$pdo->prepare("UPDATE circle_members SET status = 'active', pair_no = 1, joined_at = ?, mentorship_id = ? WHERE circle_id = ? AND user_id = ?")->execute([$now, $msid, $cid, (int) $ada['id']]);
$pdo->prepare("INSERT INTO circle_members (circle_id, user_id, status, pair_no, created_at, joined_at) VALUES (?,?, 'active', 1, ?, ?)")->execute([$cid, (int) $bola['id'], $now, $now]);
$p = CoiOnboarding::forMember((int) $ada['id']);
ck('coi start: joining and a partner tick themselves, and the partner is named', $states($p)['circle'] === 'done' && $states($p)['partner'] === 'done' && str_contains($p['steps'][3]['detail'], "Bola Partner $sfx"));
ck('coi start: the first session is next', $p['next'] === 'session' && $p['done'] === 4);

/* ── A session marked attended, then a commitment ── */
$pdo->prepare("INSERT INTO mentor_sessions (mentorship_id, title, scheduled_at, created_at, attendance, circle_session_id) VALUES (?,?,?,?, 'missed', 7)")->execute([$msid, 'Session', $now, $now]);
ck('coi start: a session they missed does not count', $states(CoiOnboarding::forMember((int) $ada['id']))['session'] === 'now');
$pdo->prepare("INSERT INTO mentor_sessions (mentorship_id, title, scheduled_at, created_at, attendance, circle_session_id) VALUES (?,?,?,?, 'attended', 0)")->execute([$msid, 'One to one', $now, $now]);
ck('coi start: a one-to-one session is not a circle session', $states(CoiOnboarding::forMember((int) $ada['id']))['session'] === 'now');
$pdo->prepare("INSERT INTO mentor_sessions (mentorship_id, title, scheduled_at, created_at, attendance, circle_session_id) VALUES (?,?,?,?, 'attended', 8)")->execute([$msid, 'Session', $now, $now]);
ck('coi start: a circle session they were marked at counts', $states(CoiOnboarding::forMember((int) $ada['id']))['session'] === 'done');
$pdo->prepare("INSERT INTO commitments (source_kind, source_id, dedupe_key, title, member_id, status) VALUES ('meeting', 1, ?, 'Not a circle one', ?, 'open')")->execute(["t-m-$sfx", (int) $ada['id']]);
ck('coi start: a commitment from elsewhere does not count', $states(CoiOnboarding::forMember((int) $ada['id']))['commitment'] === 'now');
$pdo->prepare("INSERT INTO commitments (source_kind, source_id, dedupe_key, title, member_id, status) VALUES ('circle', 8, ?, 'Read a book', ?, 'open')")->execute(["t-c-$sfx", (int) $ada['id']]);
$p = CoiOnboarding::forMember((int) $ada['id']);
ck('coi start: a circle commitment completes the first steps', $p['complete'] && $p['done'] === 6 && $p['next'] === null);

/* ── The page ── */
$as(null);
$html = render_page(AV_ROOT . '/coi/start/index.php');
$seats = Circles::size();
ck('coi start: renders with its headline', str_contains($html, '<h1>Getting started in your Circle of Influence</h1>'));
ck('coi start: signed out, it offers sign-in and marks no step done', str_contains($html, 'Sign in to start') && !str_contains($html, 'cs-step--done'));
ck('coi start: the circle size comes from Circles::size()', str_contains($html, 'A circle of ' . ($seats + 1) . '</h2>') && str_contains($html, 'up to ' . $seats . ' Vanguards'));
ck('coi start: the diagram draws one node per seat', substr_count($html, 'class="cs-ring-v"') === $seats);
$agenda = CircleSessions::AGENDA;
ck('coi start: every agenda part comes from CircleSessions::AGENDA, in order, with its minutes',
   (static function () use ($html, $agenda): bool { $at = 0; foreach ($agenda as [$part, $min]) { $i = strpos($html, e($part)); if ($i === false || $i < $at) return false; $at = $i; } return true; })()
   && substr_count($html, 'class="cs-bar-seg') === count($agenda));
ck('coi start: the session length is the sum of the agenda', str_contains($html, 'The ' . array_sum(array_column($agenda, 1)) . '-minute Influence Session'));
ck('coi start: concerns go to the safeguarding desk', str_contains($html, 'href="/safeguarding/"'));
ck('coi start: no accountability-partner wording', stripos($html, 'accountability partner') === false);

$as($ada);
$mine = render_page(AV_ROOT . '/coi/start/index.php');
$as(null);
ck('coi start: signed in, it shows their own progress and steps', str_contains($mine, '6</b>/6') && substr_count($mine, 'cs-step--done') === 6 && str_contains($mine, 'Go to my circle'));
ck('coi start: …and is never stored in a shared cache', str_contains((string) file_get_contents(AV_ROOT . '/coi/start/index.php'), "if (\$u) header('Cache-Control: private, no-store')"));

$coi = (string) file_get_contents(AV_ROOT . '/coi/_hub.php') . (string) file_get_contents(AV_ROOT . '/portal/views/mentorship.php');
ck('coi start: the COI view links to it and shows the progress strip until all five are done',
   str_contains($coi, 'href="/coi/start/"') && str_contains($coi, 'CoiOnboarding::forMember') && str_contains($coi, "if (\$coiPlan && !\$coiPlan['complete'])"));
ck('coi start: site search finds it for "how coi works"',
   in_array('/coi/start/', array_slice(array_column(SiteSearch::query('how coi works'), 'url'), 0, 3), true));

$sm = (string) file_get_contents(AV_ROOT . '/lib/Sitemap.php');
ck('sitemap: lists coi/start/', str_contains($sm, "['coi/start/'"));
ck('sitemap: no mentorship/ path left', !preg_match("~\\['mentorship/~", $sm));
