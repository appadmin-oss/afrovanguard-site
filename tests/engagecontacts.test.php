<?php
/**
 * tests/engagecontacts.test.php — WhatsApp for People-page members with no account (ADR 0166).
 *
 * Who is a contact (active, alive, a readable phone, no account, not an account's number, not
 * stopped, one per number); what they get (the published affirmation from 06:30 Lagos, a birthday
 * greeting from 08:00) once, with a signed stop link; the stop link stops only with a good key and
 * only on POST; the send log keeps them apart from member accounts.
 */
declare(strict_types=1);

$pdo = Database::pdo();
EngageContacts::ensure();
if (!function_exists('av_team_ensure')) require_once AV_ROOT . '/lib/people.php';
av_team_ensure($pdo); MemberRoster::ensure();
$sfx = random_int(100000, 999999);
$num = static fn(int $i): string => '0803' . substr((string) ($sfx * 10 + $i), -7);
$e164 = static fn(int $i): string => (string) EngageChannels::e164('0803' . substr((string) ($sfx * 10 + $i), -7));
$team = static function (string $name, string $email, string $phone, array $x = []) use ($pdo): int {
    $pdo->prepare('INSERT INTO team (name, email, phone, birthday, active, late) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$name, $email, $phone, $x['birthday'] ?? '', $x['active'] ?? 1, $x['late'] ?? 0]);
    return (int) $pdo->lastInsertId();
};
$pdo->prepare("INSERT INTO lms_users (name, email, password_hash, role, status) VALUES (?, ?, 'x', 'member', 'active')")->execute(['Acct ' . $sfx, "acct$sfx@av.test"]);
$acct = (int) $pdo->lastInsertId();
$pdo->prepare("INSERT INTO member_profiles (user_id, phone, centre, joined_on, notes, work_roles, about, source, updated_at) VALUES (?, ?, '', '', '', '', '', 'self', ?)")->execute([$acct, $num(6), gmdate('Y-m-d H:i:s')]);

$tOk = $team("Ada Contact$sfx", "ada$sfx@av.test", $num(1), ['birthday' => '06-15']);
$tNoEmail = $team("Bola Contact$sfx", '', $num(2));
$tDup = $team("Ada Again$sfx", "ada2$sfx@av.test", $num(1));
$tAcct = $team("Has Account$sfx", "ACCT$sfx@av.test", $num(3));
$tSameNum = $team("Shares Member Number$sfx", "share$sfx@av.test", $num(6));
$tOff = $team("Inactive$sfx", "off$sfx@av.test", $num(4), ['active' => 0]);
$tLate = $team("Late$sfx", "late$sfx@av.test", $num(5), ['late' => 1]);
$tBad = $team("Bad Number$sfx", "bad$sfx@av.test", '12345');

$ids = array_column(EngageContacts::list(), 'id');
ck('who: an active People record with a readable phone and no account is a contact, with or without an email', in_array($tOk, $ids, true) && in_array($tNoEmail, $ids, true));
ck('who: one per number (a second record with the same number is not messaged twice)', !in_array($tDup, $ids, true));
ck('who: not someone with an account (email matched without case), nor anyone using an account member\'s number', !in_array($tAcct, $ids, true) && !in_array($tSameNum, $ids, true));
ck('who: not inactive, not passed, not an unreadable number', !array_intersect([$tOff, $tLate, $tBad], $ids));

/* ── Sending ───────────────────────────────────────────────────────────── */
putenv('AV_KAPSO_API_KEY=k' . $sfx); putenv('AV_KAPSO_PHONE_NUMBER_ID=p' . $sfx); putenv('AV_ENGAGE_DELIVERY=site'); putenv('AV_ENGAGE_WA_DAILY=1000000');
$sent = [];
EngageChannels::$transport = static function (string $m, string $u, array $h, string $b) use (&$sent): array {
    $j = json_decode($b, true); $sent[] = $j;
    return ['status' => 200, 'body' => '{"messages":[{"id":"wamid.t"}]}', 'error' => ''];
};
$mine = static function () use (&$sent, $e164): array { return array_values(array_filter($sent, static fn($j) => in_array(($j['to'] ?? ''), [ltrim($e164(1), '+'), ltrim($e164(2), '+')], true))); };
$day = '2027-06-15';
$pdo->prepare('DELETE FROM engage_affirmations WHERE publish_on = ?')->execute([$day]);
$has = Database::columnExists('engage_affirmations', 'published_at');
$pdo->prepare('INSERT INTO engage_affirmations (body, publish_on, status, card_url' . ($has ? ', published_at' : '') . ') VALUES (?, ?, ?, ?' . ($has ? ', ?' : '') . ')')
    ->execute(array_merge(['I rise bold today ' . $sfx, $day, 'approved', ''], $has ? [$day . ' 04:00:00'] : []));
$only = new ReflectionProperty(Engage::class, 'only'); $only->setAccessible(true); $wasOnly = $only->getValue(); $only->setValue(null, []);
Engage::$now = (new DateTimeImmutable($day . ' 06:00', new DateTimeZone(Engage::HQ_TZ)))->getTimestamp();
$b = ['left' => 1000];
EngageContacts::run(new DateTimeImmutable($day . ' 06:00', new DateTimeZone(Engage::HQ_TZ)), $b);
ck('time: nothing before 06:30 Lagos', $mine() === []);
Engage::$now = (new DateTimeImmutable($day . ' 09:00', new DateTimeZone(Engage::HQ_TZ)))->getTimestamp();
$b = ['left' => 1000];
EngageContacts::run(new DateTimeImmutable($day . ' 09:00', new DateTimeZone(Engage::HQ_TZ)), $b);
ck('pace: one message per person per tick (WhatsApp\'s six-second rule), so Ada\'s second waits', count($mine()) === 2);
Engage::$now += 60; $b = ['left' => 1000];
EngageContacts::run(new DateTimeImmutable($day . ' 09:01', new DateTimeZone(Engage::HQ_TZ)), $b);
$got = $mine();
$texts = array_map(static fn($j) => json_encode($j['template']['components'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $got);
$aff = array_filter($texts, static fn($t) => str_contains($t, 'I rise bold today ' . $sfx));
$bd = array_filter($texts, static fn($t) => str_contains($t, 'Happy birthday, Ada'));
ck('send: both contacts get today\'s affirmation; only Ada (birthday 06-15) gets the greeting', count($aff) === 2 && count($bd) === 1);
ck('send: every message carries the stop link', count(array_filter($texts, static fn($t) => str_contains($t, '/portal/wa-stop.php?t='))) === count($got) && count($got) === 3);
ck('log: kept under −team.id, apart from member accounts', (int) $pdo->query("SELECT COUNT(*) FROM engage_sends WHERE kind IN ('affirm_team','bday_team') AND user_id = " . (-$tOk) . " AND ok = 1")->fetchColumn() === 2);
Engage::$now += 3600; $b = ['left' => 1000];
EngageContacts::run(new DateTimeImmutable($day . ' 10:00', new DateTimeZone(Engage::HQ_TZ)), $b);
ck('once: a second tick sends nothing again', count($mine()) === 3);
$tB1 = $team("Budget One$sfx", '', $num(7)); $tB2 = $team("Budget Two$sfx", '', $num(8));
$b = ['left' => 1];
ck('budget: a tick with room for one sends exactly one', EngageContacts::run(new DateTimeImmutable($day . ' 10:30', new DateTimeZone(Engage::HQ_TZ)), $b) === 1 && $b['left'] === 0);
$pdo->prepare('UPDATE team SET active = 0 WHERE id IN (?, ?)')->execute([$tB1, $tB2]);
$b = ['left' => 0];
ck('budget: nothing when the tick\'s budget is spent', EngageContacts::run(new DateTimeImmutable($day . ' 11:00', new DateTimeZone(Engage::HQ_TZ)), $b) === 0);

/* ── Stop ──────────────────────────────────────────────────────────────── */
$tok = EngageContacts::token($tNoEmail, $e164(2));
ck('stop: a forged or altered key does nothing', !EngageContacts::stop($tNoEmail . '.' . str_repeat('a', 32)) && !EngageContacts::stop(EngageContacts::token($tOk, $e164(2))) && in_array($tNoEmail, array_column(EngageContacts::list(), 'id'), true));
ck('stop: the signed key stops that number, and again is fine', EngageContacts::stop($tok) && EngageContacts::stop($tok) && !in_array($tNoEmail, array_column(EngageContacts::list(), 'id'), true));
$tSame = $team("Bola Twin$sfx", "bola2$sfx@av.test", $num(2));
ck('stop: a new People record with the stopped number does not start them again', !in_array($tSame, array_column(EngageContacts::list(), 'id'), true));
$page = (string) file_get_contents(AV_ROOT . '/portal/wa-stop.php');
ck('stop page: opening the link only shows a button; only POST stops (link previews open links)', preg_match('/elseif \(\$post\) \{.{0,200}EngageContacts::stop\(/s', $page) === 1 && str_contains($page, '<form method="post"') && substr_count($page, 'EngageContacts::stop(') === 1);

Engage::$now = null; $only->setValue(null, $wasOnly);
EngageChannels::$transport = null; putenv('AV_KAPSO_API_KEY'); putenv('AV_KAPSO_PHONE_NUMBER_ID'); putenv('AV_ENGAGE_DELIVERY'); putenv('AV_ENGAGE_WA_DAILY');
ck('run: Engage::run calls the contacts after the members', str_contains((string) file_get_contents(AV_ROOT . '/lib/Engage.php'), "EngageContacts::run(\$hq, \$budget)"));
