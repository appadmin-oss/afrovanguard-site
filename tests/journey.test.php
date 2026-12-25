<?php
/**
 * tests/journey.test.php — the 2027 framework's profile and twelve steps (ADR 0125):
 *   · the profile's vision, qualifications, business and strengths, saved under the same consent,
 *     each refused when wrong, and kept when a save leaves them out (the joining wizard);
 *   · four more goal areas, while Daily Alignment stays on its eight focuses;
 *   · the wallet turned on and off by the member, the account never in the audit trail;
 *   · the twelve steps tick from records only, in order, with the next three to do.
 * Run via tests/run.php (provides ck()). No network.
 */
declare(strict_types=1);

$sfx = bin2hex(random_bytes(3));
$db = Database::pdo();
try { Collab::myTasks(0); } catch (Throwable $e) {} VolunteerProjects::ensure(); WorkProjects::ensure(); PublicProjects::ensure(); MemberRoster::ensure(); MemberSetup::ensure(); MemberDetails::ensure(); MemberWallet::ensure(); Circles::ensure(); Appointments::ensure(); MemberPicks::ensure(); Levels::ensure(); Birthdays::ensure();

$mk = static function (string $name, string $centre) use ($db, $sfx): int {
    $email = strtolower(strtok($name, ' ')) . '.jr' . $sfx . '@av.test';
    $db->prepare("INSERT INTO lms_users (name, email, password_hash, role, status) VALUES (?, ?, 'x', 'member', 'active')")->execute([$name, $email]);
    $id = (int) $db->lastInsertId();
    $db->prepare('INSERT INTO member_profiles (user_id, centre) VALUES (?, ?)')->execute([$id, $centre]);
    av_test_profile_done($id, $email);
    return $id;
};
$ada = $mk('Ada Journey', 'Alimosho');
$bo = $mk('Bo Journey', 'Ikeja');
$base = ['consent' => 1, 'consent_version' => MemberDetails::CONSENT_VERSION, 'education' => 'BSc Accounting', 'days' => ['sat'], 'hours' => '3-5',
         'mode' => 'either', 'history' => 'Led a reading club', 'skills' => ['writing'], 'interests' => ['career']];

/* ── The profile ── */
$no = static fn(array $extra) => MemberDetails::save($ada, $base + $extra);
ck('profile: a vision over 600 characters is refused', !$no(['vision' => str_repeat('a', 601)])['ok']);
ck('profile: no links in the vision or business', !$no(['vision' => 'See www.example.com'])['ok'] && !$no(['business_about' => 'https://shop.example'])['ok']);
ck('profile: a sector not on the list is refused', !$no(['business_sector' => 'mining'])['ok']);
ck('profile: listing a business needs its name and sector', !$no(['business_listed' => 1, 'business_name' => 'Ada Foods'])['ok']);
ck('profile: strengths only from the list', !$no(['strengths' => ['flying']])['ok']);
ck('profile: at most five strengths and three to develop', !$no(['strengths' => ['leading', 'organising', 'teaching', 'listening', 'encouraging', 'speaking']])['ok']
    && !$no(['develop' => ['writing', 'creating', 'solving', 'analysing']])['ok']);
ck('profile: a strength is not also one to develop', !$no(['strengths' => ['leading'], 'develop' => ['leading']])['ok']);
$r = $no(['vision' => 'Run a profitable bakery that trains ten young people.', 'qualifications' => 'ICAN (2023)', 'business_name' => 'Ada Foods',
          'business_sector' => 'agriculture', 'business_about' => 'Bread and pastries in Alimosho', 'business_listed' => 1,
          'strengths' => ['organising', 'finishing'], 'develop' => ['speaking']]);
$d = MemberDetails::of($ada);
ck('profile: saved, all of it', $r['ok'] && $d['vision'] !== '' && $d['qualifications'] === 'ICAN (2023)' && $d['business_listed'] && $d['business_sector'] === 'agriculture'
    && $d['strengths'] === ['finishing', 'organising'] && $d['develop'] === ['speaking']);
MemberDetails::save($ada, ['skills' => ['writing', 'editing']] + $base);
$d = MemberDetails::of($ada);
ck('profile: a save that leaves them out keeps them (the joining wizard)', $d['vision'] !== '' && $d['business_name'] === 'Ada Foods' && $d['strengths'] === ['finishing', 'organising'] && in_array('editing', $d['skills'], true));
ck('profile: vision and strengths count toward completeness', MemberDetails::completeness($ada) === 100);
MemberDetails::save($bo, $base);
ck('profile: without them it is not complete', MemberDetails::completeness($bo) < 100 && MemberDetails::completeness($bo) >= MemberJourney::PROFILE_PCT);

/* ── Goal areas ── */
ck('goals: the four new areas exist', isset(Aspirations::CATEGORIES['spiritual'], Aspirations::CATEGORIES['financial'], Aspirations::CATEGORIES['family'], Aspirations::CATEGORIES['intellectual']));
ck('goals: Daily Alignment keeps its eight focuses', count(Aspirations::FOCUSES) === 8 && !isset(Aspirations::FOCUSES['spiritual']));
ck('goals: each new area reads as an alignment focus', Aspirations::focusFor('financial') === 'enterprise' && Aspirations::focusFor('family') === 'personal'
    && Aspirations::focusFor('career') === 'career' && Aspirations::focusFor('nonsense') === '');
$ga = Aspirations::add($bo, ['category' => 'spiritual', 'text' => 'Read through one devotional book each quarter', 'share' => 'private']);
ck('goals: a goal in a new area is accepted', $ga['ok']);
ck('goals: alignment follows it to the nearest focus', Alignment::focusOf($bo) === ['personal', 'goals']);

/* ── The wallet ── */
$terms = ['agree' => 1, 'terms_version' => MemberWallet::TERMS_VERSION];
ck('wallet: off to begin with', !MemberWallet::isActive($ada));
ck('wallet: must agree to how it works', !MemberWallet::activate($ada, ['bank' => 'GTBank', 'account_no' => '0123456789', 'account_name' => 'Ada J'])['ok']);
ck('wallet: old terms are not agreement', !MemberWallet::activate($ada, ['bank' => 'GTBank', 'account_no' => '0123456789', 'account_name' => 'Ada J', 'agree' => 1, 'terms_version' => '2026-01'])['ok']);
ck('wallet: ten digits', !MemberWallet::activate($ada, $terms + ['bank' => 'GTBank', 'account_no' => '12345', 'account_name' => 'Ada J'])['ok']);
ck('wallet: a bank and a name', !MemberWallet::activate($ada, $terms + ['bank' => '', 'account_no' => '0123456789', 'account_name' => 'Ada J'])['ok']
    && !MemberWallet::activate($ada, $terms + ['bank' => 'GTBank', 'account_no' => '0123456789', 'account_name' => ''])['ok']);
ck('wallet: nobody signed in', !MemberWallet::activate(0, $terms + ['bank' => 'GTBank', 'account_no' => '0123456789', 'account_name' => 'Ada J'])['ok']);
ck('wallet: none of those turned it on', !MemberWallet::isActive($ada));
$r = MemberWallet::activate($ada, $terms + ['bank' => 'GTBank', 'account_no' => '012-345-6789', 'account_name' => 'Ada Journey']);
ck('wallet: turned on, shown back as the last four only', $r['ok'] && $r['wallet']['active'] && $r['wallet']['account_last4'] === '6789' && !isset($r['wallet']['account_no']));
ck('wallet: the full account only for the member\'s own form', (MemberWallet::accountFor($ada)['account_no'] ?? '') === '0123456789' && MemberWallet::accountFor($bo) === null);
$aud = (string) $db->query("SELECT detail FROM lms_audit WHERE action = 'wallet_activated' AND target = 'user:" . $ada . "' ORDER BY id DESC LIMIT 1")->fetchColumn();
ck('wallet: audited without the account number', $aud !== '' && !str_contains($aud, '0123456789') && str_contains($aud, '6789'));
MemberWallet::deactivate($ada);
ck('wallet: turned off deletes the account', !MemberWallet::isActive($ada) && MemberWallet::accountFor($ada) === null);

/* ── The twelve steps ── */
$steps = static fn(int $u): array => MemberJourney::done($u);
$s = MemberJourney::summary($bo);
ck('steps: twelve, in the framework\'s order', count($s['steps']) === 12 && $s['steps'][0]['key'] === 'identity' && $s['steps'][11]['key'] === 'legacy');
ck('steps: a profile at 70% with essentials is Identity', $steps($bo)['identity']);
ck('steps: no strengths, no Discovery; no vision, no Vision', !$steps($bo)['discovery'] && !$steps($bo)['vision']);
ck('steps: next best actions are the first three not done', array_column($s['next'], 'key') === ['discovery', 'vision', 'accountability']);
$a = $steps($ada);
ck('steps: strengths and skills are Discovery', $a['discovery']);
ck('steps: a vision without a goal is not Vision yet', !$a['vision']);
Aspirations::add($ada, ['category' => 'enterprise', 'text' => 'Open a second bakery outlet in Ikotun', 'share' => 'private']);
ck('steps: vision and a goal for the year is Vision', $steps($ada)['vision']);
$db->prepare("INSERT INTO circles (name, lead_id, level, status, created_at) VALUES ('Jr circle', ?, 'B', 'open', ?)")->execute([$bo, gmdate('Y-m-d H:i:s')]);
$cid = (int) $db->lastInsertId();
$db->prepare("INSERT INTO circle_members (circle_id, user_id, status, created_at) VALUES (?, ?, 'pending', ?)")->execute([$cid, $ada, gmdate('Y-m-d H:i:s')]);
ck('steps: asking to join a circle is not Accountability', !$steps($ada)['accountability']);
$db->prepare("UPDATE circle_members SET status = 'active' WHERE circle_id = ? AND user_id = ?")->execute([$cid, $ada]);
ck('steps: an active seat is Accountability', $steps($ada)['accountability']);
MemberWallet::activate($ada, $terms + ['bank' => 'GTBank', 'account_no' => '0123456789', 'account_name' => 'Ada Journey']);
ck('steps: an active wallet is Wallet', $steps($ada)['wallet']);
ck('steps: a date of birth on record is not Celebrations (every account has one)', Birthdays::of($ada) !== null && !$steps($ada)['celebrations']);
Prefs::set($ada, Milestones::PREF_BIRTHDAY, '1');
ck('steps: sharing the birthday is Celebrations', $steps($ada)['celebrations']);
$db->prepare("INSERT INTO vol_assignments (user_id, project_id, status, since) VALUES (?, 1, 'active', ?)")->execute([$ada, gmdate('Y-m-d H:i:s')]);
ck('steps: a project and a centre is Belonging', $steps($ada)['belonging']);
$db->prepare("UPDATE member_profiles SET centre = '' WHERE user_id = ?")->execute([$ada]);
ck('steps: a project without a centre is not', !$steps($ada)['belonging']);
$db->prepare("UPDATE member_profiles SET centre = 'Alimosho' WHERE user_id = ?")->execute([$ada]);
$db->prepare("INSERT INTO member_role_picks (user_id, role_key, status, created_at) VALUES (?, 'volunteer', 'pending', ?)")->execute([$ada, gmdate('Y-m-d H:i:s')]);
ck('steps: a role asked for but not confirmed is not Responsibility', !$steps($ada)['responsibility']);
$db->prepare("UPDATE member_role_picks SET status = 'confirmed' WHERE user_id = ?")->execute([$ada]);
ck('steps: a confirmed role is Responsibility', $steps($ada)['responsibility']);
$db->prepare("INSERT INTO collab_tasks (creator_id, assignee_id, title, done, created_at) VALUES (?, ?, 'Draft the bakery budget', 0, ?)")->execute([$bo, $ada, gmdate('Y-m-d H:i:s')]);
ck('steps: an open task is not Productivity', !$steps($ada)['productivity']);
$db->prepare("UPDATE collab_tasks SET done = 1 WHERE assignee_id = ?")->execute([$ada]);
ck('steps: a completed task is Productivity', $steps($ada)['productivity']);
$db->prepare("INSERT INTO certificates (user_id, course_id, serial) VALUES (?, 1, ?)")->execute([$ada, 'JR-' . $sfx]);
ck('steps: a certificate is Development', $steps($ada)['development']);
ck('steps: no introduction or mentee, no Influence', !$steps($ada)['influence']);
Levels::recordReferral($ada, $bo);
ck('steps: someone introduced is Influence', $steps($ada)['influence']);
ck('steps: nothing published, no Legacy', !$steps($ada)['legacy']);
$db->prepare("INSERT INTO work_projects (title, status, created_by, created_at) VALUES ('Bakery skills', 'active', ?, ?)")->execute([$ada, gmdate('Y-m-d H:i:s')]);
$pid = (int) $db->lastInsertId();
$db->prepare("INSERT INTO work_project_people (project_id, user_id, role) VALUES (?, ?, 'lead')")->execute([$pid, $ada]);
$db->prepare("INSERT INTO work_project_public (project_id, state) VALUES (?, 'asked')")->execute([$pid]);
ck('steps: a project still waiting for review is not Legacy', !$steps($ada)['legacy']);
$db->prepare("UPDATE work_project_public SET state = 'published' WHERE project_id = ?")->execute([$pid]);
ck('steps: a published project they lead is Legacy', $steps($ada)['legacy']);
$s = MemberJourney::summary($ada);
ck('steps: all twelve, nothing next', $s['done'] === 12 && $s['next'] === []);
ck('steps: nobody else\'s record counts for Bo', MemberJourney::summary($bo)['done'] < 4);

/* The published project is org-wide; leave the shared database as we found it for the directory tests. */
$db->prepare('DELETE FROM work_project_public WHERE project_id = ?')->execute([$pid]);
$db->prepare('DELETE FROM work_project_people WHERE project_id = ?')->execute([$pid]);
$db->prepare('DELETE FROM work_projects WHERE id = ?')->execute([$pid]);
