<?php
/**
 * tests/engagementboard.test.php — every member's engagement on one board (lib/EngagementBoard.php, ADR 0131):
 *   · members only (verified or a member role), active accounts only;
 *   · journey steps from MemberJourney (seam here), the next step, per-step totals;
 *   · days and pages in the last 30 days, last seen from visits, else the last sign-in; the standing from it;
 *   · filters (centre, level, standing, step not done, name) choose rows, totals stay for everyone; sorts;
 *   · CSV with a column per step, formula-safe; the Studio actions are management-only and the export audited.
 * Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);
require_once AV_ROOT . '/lib/StudioSections.php';

$db = Database::pdo();
MemberVisits::ensure(); MemberSetup::ensure();
$sfx = bin2hex(random_bytes(3));
$mk = function (string $name, string $role, string $level, string $centre, string $status = 'active', string $lastLogin = '') use ($db, $sfx): int {
    $db->prepare('INSERT INTO lms_users (name, email, password_hash, role, status, last_login, created_at) VALUES (?,?,?,?,?,?,?)')
       ->execute([$name, strtolower(str_replace(' ', '.', $name)) . '.' . $sfx . '@eb.test', 'x', $role, $status, $lastLogin === '' ? null : $lastLogin, '2026-01-01 00:00:00']);
    $id = (int) $db->lastInsertId();
    Levels::set($id, $level, 'test');
    if ($centre !== '') {
        $db->prepare('DELETE FROM member_profiles WHERE user_id = ?')->execute([$id]);
        $db->prepare('INSERT INTO member_profiles (user_id, centre) VALUES (?, ?)')->execute([$id, $centre]);
    }
    return $id;
};
$visit = function (int $uid, string $day, int $hits) use ($db): void {
    $db->prepare('INSERT INTO member_visits (user_id, day, first_at, last_at, hits, sections) VALUES (?,?,?,?,?,?)')->execute([$uid, $day, $day . ' 09:00:00', $day . ' 10:30:00', $hits, 'portal']);
};
$centre = 'EBC ' . $sfx;
$ada  = $mk('Ada ' . $sfx, 'member', 'A', $centre);
$bola = $mk('Bola ' . $sfx, 'member', 'B', $centre, 'active', '2026-11-20 08:00:00');   // signed in, no visit recorded
$chi  = $mk('Chi ' . $sfx, 'member', 'A', $centre, 'active', '2026-07-01 08:00:00');
$dan  = $mk('Dan ' . $sfx, 'member', 'A', $centre);                                     // never seen
$lea  = $mk('Learner ' . $sfx, 'learner', 'O', $centre);                               // not a member
$gone = $mk('Gone ' . $sfx, 'member', 'A', $centre, 'suspended');
$evil = $mk('=HYPERLINK("x") ' . $sfx, 'member', 'A', $centre);
$visit($ada, '2026-12-20', 4); $visit($ada, '2026-12-24', 2); $visit($ada, '2026-11-01', 9);   // the last is outside 30 days

$keys = array_keys(MemberJourney::STEPS);
$have = [$ada => $keys, $bola => ['identity', 'discovery'], $chi => ['identity'], $dan => [], $evil => []];
EngagementBoard::$stepsFor = static function (int $uid) use (&$have, $keys): array {
    $d = array_fill_keys($keys, false); foreach ($have[$uid] ?? [] as $k) $d[$k] = true; return $d;
};
EngagementBoard::$today = '2026-12-26';

$b = EngagementBoard::board(['centre' => $centre]);
$row = static function (array $b, int $id): array { foreach ($b['rows'] as $r) if ($r['id'] === $id) return $r; return []; };
$ids = array_column($b['rows'], 'id');
ck('board: members only, active accounts only', in_array($ada, $ids, true) && !in_array($lea, $ids, true) && !in_array($gone, $ids, true) && count($b['rows']) === 5);
ck('board: steps done and the next one', $row($b, $ada)['steps_done'] === 12 && $row($b, $ada)['next'] === '' && $row($b, $bola)['steps_done'] === 2
    && $row($b, $bola)['next'] === 'vision' && $row($b, $bola)['next_label'] === MemberJourney::STEPS['vision'][0]);
ck('board: days and pages in the last 30 days only; last seen from visits', $row($b, $ada)['days_30'] === 2 && $row($b, $ada)['pages_30'] === 6 && $row($b, $ada)['last_seen'] === '2026-12-24 10:30');
ck('board: with no visit, last seen is the last sign-in', $row($b, $bola)['last_seen'] === '2026-11-20 08:00' && $row($b, $bola)['days_30'] === 0);
ck('board: standing active, quiet, gone quiet, never', $row($b, $ada)['standing'] === 'active' && $row($b, $bola)['standing'] === 'quiet'
    && $row($b, $chi)['standing'] === 'gone' && $row($b, $dan)['standing'] === 'never');
ck('standing: the edges are 30 and 90 days', EngagementBoard::standing('2026-11-26', '2026-12-26') === 'active' && EngagementBoard::standing('2026-11-25', '2026-12-26') === 'quiet'
    && EngagementBoard::standing('2026-09-27', '2026-12-26') === 'quiet' && EngagementBoard::standing('2026-09-26', '2026-12-26') === 'gone');

/* Totals are for every member; filters choose the rows. */
$all = EngagementBoard::board();
$f = EngagementBoard::board(['centre' => $centre, 'level' => 'B']);
ck('filter: by level, totals unchanged', array_column($f['rows'], 'id') === [$bola] && $f['totals']['members'] === $all['totals']['members']);
ck('filter: by standing', array_column(EngagementBoard::board(['centre' => $centre, 'standing' => 'never'])['rows'], 'id') === [$dan, $evil]
    || array_column(EngagementBoard::board(['centre' => $centre, 'standing' => 'never'])['rows'], 'id') === [$evil, $dan]);
$nv = array_column(EngagementBoard::board(['centre' => $centre, 'step' => 'vision'])['rows'], 'id'); sort($nv);
$exp = [$bola, $chi, $dan, $evil]; sort($exp);
ck('filter: those who have not done a step', $nv === $exp);
ck('filter: by part of a name', array_column(EngagementBoard::board(['centre' => $centre, 'q' => 'ADA ' . $sfx])['rows'], 'id') === [$ada]);
$disc = array_values(array_filter($all['steps'], static fn($s) => $s['key'] === 'discovery'))[0];
$vis  = array_values(array_filter($all['steps'], static fn($s) => $s['key'] === 'vision'))[0];
ck('totals: how many did each step, so stalls show', $disc['done'] - $vis['done'] >= 1 && count($all['steps']) === 12);
ck('totals: standings add up to the members', $all['totals']['active'] + $all['totals']['quiet'] + $all['totals']['gone'] + $all['totals']['never'] === $all['totals']['members']);

/* Sorts */
$nudge = array_column(EngagementBoard::board(['centre' => $centre])['rows'], 'id');
ck('sort: needs a nudge first, active before quiet before gone before never', $nudge[0] === $ada && $nudge[1] === $bola && $nudge[2] === $chi);
ck('sort: most steps first', array_column(EngagementBoard::board(['centre' => $centre, 'sort' => 'steps'])['rows'], 'id')[0] === $ada
    && array_column(EngagementBoard::board(['centre' => $centre, 'sort' => 'steps'])['rows'], 'id')[1] === $bola);
ck('sort: seen most recently', array_slice(array_column(EngagementBoard::board(['centre' => $centre, 'sort' => 'recent'])['rows'], 'id'), 0, 3) === [$ada, $bola, $chi]);

/* CSV */
$csv = EngagementBoard::csv(['centre' => $centre]);
ck('CSV: a column per step, and a row per member', str_contains($csv, 'Steps done (of 12)') && str_contains($csv, MemberJourney::STEPS['legacy'][0]) && substr_count($csv, "\n") === 6);
ck('CSV: a name cannot run as a spreadsheet formula', str_contains($csv, "'=HYPERLINK") && !preg_match('/(^|\n|,)"?=HYPERLINK/', $csv));

/* The Studio */
$api = (string) file_get_contents(AV_ROOT . '/admin/api.php');
ck('studio: the board and the export are management-only', (bool) preg_match("~managementOnly = \[.*'engagement_board', 'engagement_export',.*?\];~s", $api));
ck('studio: the export is audited, every time, before the file is sent', (bool) preg_match("~case 'engagement_export': \\{\\s*\\\$f = [^\\n]+\\n\\s*\\\$csv = EngagementBoard::csv\\(\\\$f\\);\\s*/\\*[^*]*\\*/\\s*AdminAudit::log\\('people', 'engagement\\.export'~", $api));
ck('studio: the board is under People', (bool) array_filter(StudioSections::all(), static fn($s) => $s['id'] === 'engagementboard' && $s['group'] === 'People' && $s['min'] === 'admin'));

EngagementBoard::$stepsFor = null; EngagementBoard::$today = null;
