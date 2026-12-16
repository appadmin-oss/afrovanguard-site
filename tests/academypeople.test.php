<?php
/**
 * tests/academypeople.test.php — the Studio's Learners list (lib/AcademyPeople.php):
 * one row per person, filters, sorting and pagination done in SQL, the CSV
 * export's formula guard, the person record, and the Members drawer summary.
 * Runbook: docs/academy/people-and-certificates.md.
 */
declare(strict_types=1);

$apDb = Database::pdo();
$apTag = 'ap' . getmypid();
$apUser = static function (string $name, string $role = 'learner') use ($apDb, $apTag): int {
    static $n = 0; $n++;
    $apDb->prepare("INSERT INTO lms_users (name, email, password_hash, role, status, email_verified) VALUES (?,?,'x',?,'active',1)")
        ->execute([$name, strtolower(preg_replace('/[^a-z]/i', '', $name)) . '.' . $apTag . '.' . $n . '@test.invalid', $role]);
    return (int) $apDb->lastInsertId();
};
$apAc = new AcademyRepository(); $apLms = new LmsRepository();
$apCourse = static function (string $title) use ($apAc): int {
    $slug = $apAc->save(['title' => $title, 'summary' => 's', 'status' => 'published', 'access_type' => 'open', 'outcomes' => "Plan a meeting\nKeep minutes"]);
    return (int) $apAc->bySlug($slug, true)['id'];
};
$apLesson = static function (int $cid, string $slug, int $mins = 30) use ($apLms): array {
    $mid = $apLms->addModule($cid, 'M ' . $slug);
    $id = $apLms->saveLesson(['module_id' => $mid, 'slug' => $slug, 'title' => 'L ' . $slug, 'body_html' => '<p>x</p>', 'video_url' => '', 'duration_min' => $mins]);
    return $apLms->lessonById($id);
};

$c1 = $apCourse('People Course A ' . $apTag);
$c2 = $apCourse('People Course B ' . $apTag);
$l1 = $apLesson($c1, 'pa1-' . $apTag); $l2 = $apLesson($c1, 'pa2-' . $apTag);
$lb = $apLesson($c2, 'pb1-' . $apTag);

/* Five people, each in one state, all sharing the tag so the search isolates them. */
$active  = $apUser('Zara Active ' . $apTag);              // in progress, active today
$stalled = $apUser('Yemi Stalled ' . $apTag, 'member');   // in progress, nothing for 30 days
$done    = $apUser('Xavier Done ' . $apTag);              // completed (certificate)
$fresh   = $apUser('Wale Fresh ' . $apTag);               // enrolled, not started, enrolled today
$evil    = $apUser('=HYPERLINK("http://evil.example","x") ' . $apTag);   // a formula for a name
foreach ([$active, $stalled, $done, $fresh, $evil] as $u) $apLms->enrol($u, $c1);
$apLms->enrol($done, $c2);
$apLms->markComplete($active, $l1);
$apLms->markComplete($stalled, $l1);
$old = gmdate('Y-m-d H:i:s', time() - 30 * 86400);
$apDb->prepare('UPDATE lesson_progress SET completed_at = ? WHERE user_id = ?')->execute([$old, $stalled]);
$apDb->prepare('UPDATE course_enrolment SET created_at = ? WHERE user_id = ?')->execute([$old, $stalled]);
$apLms->markComplete($done, $l1); $apLms->markComplete($done, $l2);
av_test_presented($done, $c1);   // every course requires the panel presentation (ADR 0047)
ck('people: the finished learner earns the certificate the usual way', $apLms->issueCertificate($done, $c1) !== null);

$q = ['q' => $apTag];
$all = AcademyPeople::list($q);
ck('people: one row per person, nobody twice', $all['total'] === 5 && count(array_unique(array_column($all['rows'], 'id'))) === 5);
$byId = array_column($all['rows'], null, 'id');
ck('people: counts per person (enrolled / in progress / completed)',
   $byId[$done]['enrolled'] === 2 && $byId[$done]['completed'] === 1 && $byId[$active]['in_progress'] === 1 && $byId[$fresh]['in_progress'] === 0);
ck('people: membership is joined by user id — a member role reads as a member, a learner as not',
   str_starts_with($byId[$stalled]['membership'], 'Member') && $byId[$active]['membership'] === 'Not a member');
ck('people: last activity is the latest lesson', (string) $byId[$stalled]['last_activity'] === $old && $byId[$fresh]['last_activity'] === null);

$ids = static fn(array $r): array => array_map('intval', array_column($r['rows'], 'id'));
ck('people filter: status in progress = active in the last 14 days', $ids(AcademyPeople::list($q + ['status' => 'in_progress'])) === [$active]);
ck('people filter: status stalled = an open course with nothing for 14+ days', $ids(AcademyPeople::list($q + ['status' => 'stalled'])) === [$stalled]);
ck('people filter: status completed = a valid certificate', $ids(AcademyPeople::list($q + ['status' => 'completed'])) === [$done]);
ck('people filter: not started', in_array($fresh, $ids(AcademyPeople::list($q + ['status' => 'not_started'])), true)
   && !in_array($active, $ids(AcademyPeople::list($q + ['status' => 'not_started'])), true));
ck('people filter: role', $ids(AcademyPeople::list($q + ['role' => 'member'])) === [$stalled]);
ck('people filter: member / non-member', $ids(AcademyPeople::list($q + ['member' => 'member'])) === [$stalled]
   && count(AcademyPeople::list($q + ['member' => 'non'])['rows']) === 4);
ck('people filter: course', $ids(AcademyPeople::list($q + ['course' => $c2])) === [$done]);
ck('people filter: an unknown role is ignored, not an error', AcademyPeople::list($q + ['role' => "x' OR 1=1 --"])['total'] === 5);
ck('people search: a LIKE wildcard is literal', AcademyPeople::list(['q' => '%' . $apTag])['total'] === 0);

/* Sorting and pagination, on the server. */
$p1 = AcademyPeople::list($q + ['sort' => 'name', 'dir' => 'asc', 'per' => 2, 'page' => 1]);
$p2 = AcademyPeople::list($q + ['sort' => 'name', 'dir' => 'asc', 'per' => 2, 'page' => 2]);
$p3 = AcademyPeople::list($q + ['sort' => 'name', 'dir' => 'asc', 'per' => 2, 'page' => 3]);
ck('people pages: 2 per page over 5 people is 3 pages', $p1['pages'] === 3 && count($p1['rows']) === 2 && count($p3['rows']) === 1);
ck('people pages: pages do not overlap and cover everyone', count(array_unique(array_merge($ids($p1), $ids($p2), $ids($p3)))) === 5);
$names = array_column(array_merge($p1['rows'], $p2['rows'], $p3['rows']), 'name');
$sorted = $names; usort($sorted, static fn($a, $b) => strcmp(mb_strtolower($a), mb_strtolower($b)));
ck('people sort: by name ascending across pages', $names === $sorted);
ck('people sort: descending reverses it', array_column(AcademyPeople::list($q + ['sort' => 'name', 'dir' => 'desc'])['rows'], 'name') === array_reverse($sorted));
ck('people sort: last activity, never-active last', end(AcademyPeople::list($q + ['sort' => 'last_activity', 'dir' => 'desc'])['rows'])['last_activity'] === null);
ck('people sort: an unknown sort falls back to name, never into the SQL', AcademyPeople::list($q + ['sort' => 'id; DROP TABLE lms_users'])['total'] === 5);
ck('people pages: a page past the end is the last page', AcademyPeople::list($q + ['per' => 2, 'page' => 99])['page'] === 3);
ck('people pages: per is capped at 100', AcademyPeople::list($q + ['per' => 100000])['per'] === 100);

/* CSV: every cell through the formula guard. */
$csv = AcademyPeople::csvRows($q);
ck('people csv: a header and one row per person', count($csv) === 6 && $csv[0][0] === 'Name');
$fh = fopen('php://memory', 'w+'); foreach ($csv as $r) Csv::put($fh, $r); rewind($fh); $raw = stream_get_contents($fh); fclose($fh);
ck('people csv: a name that is a formula is written as text (leading apostrophe)', str_contains($raw, "'=HYPERLINK") && !preg_match('/(^|,)"?=HYPERLINK/m', $raw));
ck('people csv: the export goes through Csv:: and is audited before streaming',
   (bool) preg_match("~case 'people_export':.*?AdminAudit::log\\('academy', 'people_export'.*?header\\('Content-Type: text/csv.*?Csv::put~s", (string) file_get_contents(AV_ROOT . '/admin/api.php')));

/* The person record. */
$pr = AcademyPeople::person($done);
$pc = array_column($pr['courses'], null, 'id');
ck('person: every course with lessons x/y', $pc[$c1]['lessons_done'] === 2 && $pc[$c1]['lessons_total'] === 2 && $pc[$c2]['lessons_total'] === 1);
ck('person: the completed course carries its certificate', ($pc[$c1]['certificate']['status'] ?? '') === 'valid' && $pc[$c1]['state'] === 'completed');
ck('person: membership info is there', array_key_exists('member', $pr['membership']));
ck('person: no phone or birthday in the record (data minimisation)', !str_contains((string) json_encode($pr), 'phone') && !str_contains((string) json_encode($pr), 'birthday'));
ck('person: an unknown id is null', AcademyPeople::person(99999999) === null);
ck('person: opening it is logged', (bool) preg_match("~case 'people_get':.*?AdminAudit::log\\('academy', 'people_view'~s", (string) file_get_contents(AV_ROOT . '/admin/api.php')));
$sum = AcademyPeople::summary($done);
ck('roster drawer: the Academy summary', $sum['enrolled'] === 2 && $sum['completed'] === 1 && $sum['revoked'] === 0);
ck('roster drawer: roster_get carries it', str_contains((string) file_get_contents(AV_ROOT . '/admin/api.php'), "\$m['academy'] = AcademyPeople::summary("));
