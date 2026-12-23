<?php
/**
 * tests/joindate.test.php — when a member joined, one answer everywhere (MemberRoster::joined).
 *
 * Pinned: the date staff recorded wins; then the year in the printed ID (the
 * ID card's own reading: "E-AVM-17-0001" joined in 2017), month unknown; then
 * the account. Every screen and message that asks uses it, the profile shows
 * no month it does not know, and dues keep their own anchor (an earlier date
 * there would bill months nobody owes).
 */
declare(strict_types=1);

$pdo = Database::pdo();
MemberRoster::ensure(); MemberCards::ensure();
$sfx = bin2hex(random_bytes(4));
$f = static fn(string $r, string $id, string $c): array => MemberRoster::joinedFrom($r, $id, $c);

ck('rule: the recorded date wins, exactly', $f('2018-02-03', 'E-AVM-17-0001', '2026-01-01 09:00:00') === ['date' => '2018-02-03', 'year' => '2018', 'exact' => true, 'source' => 'recorded']);
ck('rule: with none recorded, the year in the ID; the month is not known', $f('', 'E-AVM-17-0001', '2026-05-01 10:00:00') === ['date' => '2017-01-01', 'year' => '2017', 'exact' => false, 'source' => 'id']);
ck('rule: an NGV number counts the same way', $f('', 'B-NGV-25-0005', '2026-02-01')['year'] === '2025');
ck('rule: ID and account in the same year: the account date is the better guess', $f('', 'B-NGV-25-0005', '2025-09-02 08:00:00') === ['date' => '2025-09-02', 'year' => '2025', 'exact' => true, 'source' => 'id']);
ck('rule: with neither, the account', $f('', '', '2026-03-01 10:00:00') === ['date' => '2026-03-01', 'year' => '2026', 'exact' => true, 'source' => 'account']);
ck('rule: a recorded date that is not a real date, and an ID year in the future, are not used', $f('2019-02-30', '', '2026-03-01')['source'] === 'account'
    && $f('', 'E-AVM-' . substr((string) ((int) gmdate('Y') + 1), 2) . '-0001', '2026-03-01')['source'] === 'account');
ck('rule: something that only looks like an ID is not read', $f('', 'AVM-17-0001', '2026-03-01')['source'] === 'account' && $f('', 'E-AVM-17', '2026-03-01')['source'] === 'account');

/* A real member: an account made this year, a printed ID from 2017. */
$pdo->prepare("INSERT INTO lms_users (name, email, password_hash, role, status, created_at) VALUES (?,?,'','member','active','2026-04-02 10:00:00')")->execute(["Old Hand $sfx", "old.$sfx@afrovanguard.org.ng"]);
$id = (int) $pdo->lastInsertId();
$pdo->prepare("INSERT INTO av_member_cards (member_id, kind, code, format, status, source, issued_by, issued_at) VALUES (?, 'printed', ?, 'id-test', 'active', 'test', 'test', ?)")->execute([$id, "E-AVM-17-9" . hexdec(substr($sfx, 0, 5)), gmdate('Y-m-d H:i:s')]);
$j = MemberRoster::joined($id);
ck('member: their printed ID says 2017, so that is when they joined', IdCard::printedId($id) === "E-AVM-17-9" . hexdec(substr($sfx, 0, 5)) && $j['year'] === '2017' && $j['source'] === 'id');
$rec = PersonRecord::forMember($pdo, ['name' => "Old Hand $sfx", 'email' => "old.$sfx@afrovanguard.org.ng", 'created_at' => '2026-04-02 10:00:00']);
ck('profile: member since 2017, with no month it does not know', $rec['since'] === '2017-01-01' && $rec['since_exact'] === false);
ck('profile: the page shows the year, and its tooltip no month', str_contains((string) file_get_contents(AV_ROOT . '/people/index.php'), "date(!empty(\$rec['since_exact']) ? 'F Y' : 'Y'"));
ck('the ID card and everything else agree on the year', (string) (IdCard::forMember($id)['member_since'] ?? '') === $j['year']);
ck('letter: not "new this year" because the account is', YearLetter::facts($id, 2026)['joined'] === '');
ck('letter: in the year of their ID it names no month, because none is known', YearLetter::facts($id, 2017)['joined'] === '');
$pdo->prepare('DELETE FROM member_profiles WHERE user_id = ?')->execute([$id]);
$pdo->prepare("INSERT INTO member_profiles (user_id, joined_on, updated_at) VALUES (?, '2016-11-20', '')")->execute([$id]);
ck('member: once staff record a date, it wins over the ID', MemberRoster::joined($id)['date'] === '2016-11-20' && PersonRecord::memberSince($pdo, $id, '2026-04-02') === '2016-11-20');

/* Who asks. */
$uses = ['lib/PersonRecord.php', 'lib/YearLetter.php', 'lib/Engage.php', 'lib/EngageLists.php', 'lib/EngageLevels.php', 'lib/EngagePersonal.php', 'lib/MemberEvaluation.php'];
$missing = array_values(array_filter($uses, static fn($p) => !str_contains((string) file_get_contents(AV_ROOT . '/' . $p), 'MemberRoster::joined(')));
ck('everything that asks when a member joined uses the one answer', $missing === [], implode(', ', $missing));
ck('dues keep their own anchor: an earlier join date must never bill months nobody owes', !str_contains((string) file_get_contents(AV_ROOT . '/lib/Membership.php'), 'MemberRoster::joined('));

/* ── The owner: a profile read "Member since 2026" beside "Volunteer of the Month, November 2017" (ADR 0103) ── */
$sfx3 = random_int(100000, 999999);
$pdo->prepare("INSERT INTO lms_users (name, email, password_hash, role, status, created_at) VALUES (?,?,'','member','active','2026-03-10 09:00:00')")->execute(["Gate First $sfx3", "gate.$sfx3@afrovanguard.org.ng"]);
$gid = (int) $pdo->lastInsertId();
GateAttendance::ensure();
$pdo->prepare("INSERT INTO gate_member_cards (member_id, code, status, created_at) VALUES (?, ?, 'active', ?)")->execute([$gid, 'GATE-' . $sfx3, gmdate('Y-m-d H:i:s')]);
$pdo->prepare("INSERT INTO av_member_cards (member_id, kind, code, format, status, source, issued_by, issued_at) VALUES (?, 'printed', ?, 'id-test', 'active', 'test', 'test', ?)")->execute([$gid, 'E-AVM-18-' . $sfx3, gmdate('Y-m-d H:i:s')]);
$jg = MemberRoster::joined($gid);
ck('ids: a gate card in another format does not hide the printed member ID that carries the year', $jg['source'] === 'id' && $jg['year'] === '2018');

$pdo->prepare("INSERT INTO lms_users (name, email, password_hash, role, status, created_at) VALUES (?,?,'','member','active','2026-01-05 09:00:00')")->execute(["Late Account $sfx3", "late.$sfx3@afrovanguard.org.ng"]);
$lid = (int) $pdo->lastInsertId();
$rec = PersonRecord::forMember($pdo, ['email' => "late.$sfx3@afrovanguard.org.ng", 'name' => "Late Account $sfx3", 'votm_month' => '2017-11', 'created_at' => '2026-01-05']);
ck('profile: Volunteer of the Month in November 2017 means "Member since 2017", not the account\'s 2026', substr($rec['since'], 0, 4) === '2017' && empty($rec['since_exact']));
$pdo->prepare("INSERT INTO member_profiles (user_id, joined_on, updated_at) VALUES (?, '2019-05-01', '')")->execute([$lid]);
$rec2 = PersonRecord::forMember($pdo, ['email' => "late.$sfx3@afrovanguard.org.ng", 'name' => "Late Account $sfx3", 'votm_month' => '2017-11', 'created_at' => '2026-01-05']);
ck('profile: a date staff recorded still stands, even after the earliest fact (they correct the record, not the page)', $rec2['since'] === '2019-05-01');
