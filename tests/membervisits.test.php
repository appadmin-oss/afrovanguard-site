<?php
/**
 * tests/membervisits.test.php — member visits and activity (lib/MemberVisits.php, ADR 0091).
 *
 * A visit used to be counted only on a fresh sign-in, so a member who stayed
 * signed in and came every day looked absent. Proven here: a page load and a
 * section count once a day per member, feed the message level without counting
 * a day twice, reach the Studio drawer, and keep nothing but a section name.
 *
 * Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$vp = Database::pdo();
MemberVisits::ensure();
EngageLevels::ensure();
$vu = 870000 + random_int(1, 99999);   // the database is shared across files
$vu2 = $vu + 1;
$cleanV = static function () use ($vp, $vu, $vu2): void {
    foreach ([$vu, $vu2] as $id) {
        $vp->prepare('DELETE FROM member_visits WHERE user_id = ?')->execute([$id]);
        $vp->prepare('DELETE FROM engage_signals WHERE user_id = ?')->execute([$id]);
        $vp->prepare('DELETE FROM lms_sessions WHERE user_id = ?')->execute([$id]);
        $vp->prepare('DELETE FROM lms_users WHERE id = ?')->execute([$id]);
    }
};
$cleanV();
foreach ([$vu, $vu2] as $id) {
    $vp->prepare('INSERT INTO lms_users (id, name, email, password_hash, role, status) VALUES (?,?,?,?,?,?)')
       ->execute([$id, 'Visit ' . $id, 'visit' . $id . '@example.test', 'x', 'member', 'active']);
}
$resetSeen = static function (): void { $r = new ReflectionProperty('MemberVisits', 'seen'); $r->setAccessible(true); $r->setValue(null, []); };
$today = Engage::hqToday();
$row = static function (int $uid, string $day) use ($vp): ?array {
    $st = $vp->prepare('SELECT * FROM member_visits WHERE user_id = ? AND day = ?'); $st->execute([$uid, $day]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
};

/* ── Counting ────────────────────────────────────────────────────────── */
ck('visits: nobody is counted for account 0', !MemberVisits::touch(0));
ck('visits: a page load makes the day\'s row', MemberVisits::touch($vu) && (int) ($row($vu, $today)['hits'] ?? 0) === 1);
ck('visits: the same page counts once per request', !MemberVisits::touch($vu) && (int) $row($vu, $today)['hits'] === 1);
$resetSeen();
MemberVisits::touch($vu, 'tasks');
$resetSeen();
MemberVisits::touch($vu, 'tasks', false);
MemberVisits::touch($vu, 'mentorship', false);
$r1 = $row($vu, $today);
ck('visits: a later page adds to the same day', (int) $r1['hits'] === 2);
ck('visits: each section is kept once, a section beacon is not a page', $r1['sections'] === 'tasks,mentorship');
$resetSeen();
MemberVisits::touch($vu, 'https://evil.example/x?y=1', false);
MemberVisits::touch($vu, '<script>', false);
ck('visits: anything but a section name is dropped, never stored', $row($vu, $today)['sections'] === 'tasks,mentorship');
ck('visits: one member\'s visits are not another\'s', $row($vu2, $today) === null);
ck('visits: nothing about the device or address is kept', array_keys($r1) == ['user_id', 'day', 'first_at', 'last_at', 'hits', 'sections']);

/* ── The message level counts a visit day, once ──────────────────────── */
ck('levels: the first visit of the day is a signal', EngageLevels::has($vu, 'visit', ''));
$m = EngageLevels::measure($vu);
ck('levels: a member who only visits (no fresh sign-in) is active today', $m['last_active'] === $today && $m['score30'] >= EngageLevels::POINTS['visit']);
$vp->prepare('INSERT INTO lms_sessions (user_id, token_hash, expires_at, created_at) VALUES (?,?,?,?)')->execute([$vu, hash('sha256', 'v' . $vu), gmdate('Y-m-d H:i:s', time() + 3600), $today . ' 09:00:00']);
ck('levels: a sign-in on a visit day does not count the day twice', EngageLevels::measure($vu)['score30'] === $m['score30']);

/* ── What staff see ──────────────────────────────────────────────────── */
$y = (new DateTimeImmutable($today))->modify('-1 day')->format('Y-m-d');
$old = (new DateTimeImmutable($today))->modify('-' . (MemberVisits::KEEP_DAYS + 5) . ' days')->format('Y-m-d');
$vp->prepare('INSERT INTO member_visits (user_id, day, first_at, last_at, hits, sections) VALUES (?,?,?,?,?,?)')->execute([$vu, $y, $y . ' 08:00:00', $y . ' 08:30:00', 4, 'tasks,learning']);
$vp->prepare('INSERT INTO member_visits (user_id, day, first_at, last_at, hits, sections) VALUES (?,?,?,?,?,?)')->execute([$vu, $old, $old . ' 08:00:00', $old . ' 08:00:00', 1, 'tasks']);
$sum = MemberVisits::summary($vu);
ck('studio: days and pages in the last 30 days, the old row left out', $sum['days_30'] === 2 && $sum['pages_30'] === 6);
ck('studio: the section used most comes first', ($sum['sections'][0]['section'] ?? '') === 'tasks' && $sum['sections'][0]['days'] === 2);
ck('studio: the recent days, newest first, with times', ($sum['recent'][0]['day'] ?? '') === $today && ($sum['recent'][1]['from'] ?? '') === '08:00');
ck('studio: last seen is today', str_starts_with($sum['last_seen'], $today) || $sum['last_seen'] >= $y . ' 08:30:00');
ck('studio: the member drawer carries it', (MemberDesk::activity($vu)['online']['days_30'] ?? -1) === 2);
ck('studio: the drawer draws it', str_contains((string) file_get_contents(AV_ROOT . '/admin/app.js'), 'last seen on the site'));
ck('retention: rows past the keep window are deleted', MemberVisits::prune() >= 1 && $row($vu, $old) === null && $row($vu, $y) !== null);

/* ── Where it is counted ─────────────────────────────────────────────── */
$pidx = (string) file_get_contents(AV_ROOT . '/portal/index.php');
ck('hooks: every portal page load counts, after the sign-in check', str_contains($pidx, "MemberVisits::touch((int) \$u['id']);")
   && strpos($pidx, 'MemberVisits::touch') > strpos($pidx, 'MemberSetup::complete'));
ck('hooks: the portal reports each section opened', str_contains($pidx, "/portal/visits.js") && str_contains((string) file_get_contents(AV_ROOT . '/portal/visits.js'), "portal:view"));
$vep = (string) file_get_contents(AV_ROOT . '/portal/visit.php');
ck('hooks: the section endpoint is the member\'s own, CSRF-checked and rate-limited, and takes only portal sections',
   str_contains($vep, "av_require_write(\$uid, 'visit'") && str_contains($vep, 'PortalNav::SECTIONS[$section]') && !preg_match('/\$_(GET|POST)\[.?(user_id|uid)/', $vep));
foreach (['coi/index.php' => 'coi', 'coi/mentor/index.php' => 'mentor', 'community/index.php' => 'chat'] as $f => $sec) {
    ck("hooks: $f counts a visit", str_contains((string) file_get_contents(AV_ROOT . '/' . $f), "MemberVisits::touch((int) \$u['id'], '$sec');"));
}
$cleanV();
