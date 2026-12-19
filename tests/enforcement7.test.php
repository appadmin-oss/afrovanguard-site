<?php
/**
 * tests/enforcement7.test.php — members are mostly adults.
 *
 *   • An adult faced a fine or a sanction alone: there was no way to have
 *     somebody they trust told alongside them. Now the MEMBER may name one
 *     support person, and only the member can.
 *   • A guardian is copied only for a child: an adult's guarantor, and the
 *     parent of somebody who has turned 18, are never told.
 *   • Quest conduct cases now keep the same floors as every other sanction:
 *     at least a day's notice, and an appeal open at least a week.
 *
 * Behaviour only. Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$e7 = Database::pdo();
SupportPerson::ensure();
$e7->exec('DELETE FROM av_support_persons');
NgvDb::pdo()->exec("DELETE FROM ngv_applications WHERE email LIKE '%@p7.test'");

$e7User = static function (string $name) use ($e7): int {
    $e7->prepare('INSERT INTO lms_users (name, email, password_hash, role, status) VALUES (?, ?, ?, ?, ?)')
       ->execute([$name, strtolower(str_replace(' ', '.', $name)) . '.' . bin2hex(random_bytes(3)) . '@p7.test', 'x', 'member', 'active']);
    return (int) $e7->lastInsertId();
};
$e7Email = static fn(int $id): string => (string) $e7->query('SELECT email FROM lms_users WHERE id = ' . $id)->fetchColumn();
$e7Enrol = static function (int $id): void {
    NgvDb::pdo()->prepare("INSERT INTO ngv_participants (member_id, name, email, status, start_date, created_at, updated_at) VALUES (?, ?, ?, 'active', '2026-01-05', '2026-01-05', '2026-01-05')")
        ->execute([$id, 'P' . $id, 'p' . $id . '@p7.test']);
};
$e7Apply = static function (int $id, string $dob, array $extra) : void {
    $cols = ['name' => 'Applicant ' . $id, 'email' => 'app' . $id . '@p7.test', 'dob' => $dob, 'member_id' => $id, 'status' => 'enrolled', 'created_at' => '2026-01-01'] + $extra;
    NgvDb::pdo()->prepare('INSERT INTO ngv_applications (' . implode(',', array_keys($cols)) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')')
        ->execute(array_values($cols));
};
$admin = $e7User('Admin Seven');

$sent = [];
$cap = static function (array $m) use (&$sent): bool { $sent[] = $m; return true; };
$mailWas = getenv('AV_MAIL_DISABLED');
putenv('AV_MAIL_DISABLED=0');
Mailer::fakeRoads(['smtp' => $cap, 'resend' => $cap, 'relay' => $cap, 'host' => $cap]);
$to = static function (string $addr) use (&$sent): int {
    return count(array_filter($sent, static fn($m) => str_contains(strtolower(json_encode($m['to'] ?? '')), strtolower($addr))));
};

/* ── A support person, chosen by the member ──────────────────────────── */
$ada = $e7User('Ada Adult'); $e7Enrol($ada);
ck('enforcement P7: nobody is copied until the member names somebody', SupportPerson::of($ada) === null);
ck('enforcement P7: a support person needs a name', !SupportPerson::set($ada, '', 'friend@p7.test')['ok']);
ck('enforcement P7: …and a working email', !SupportPerson::set($ada, 'Friend', 'not-an-email')['ok']);
ck('enforcement P7: …and is not the member themselves', !SupportPerson::set($ada, 'Me', $e7Email($ada))['ok']);
$sent = [];
ck('enforcement P7: the member names a support person', SupportPerson::set($ada, 'Tunde Friend', 'tunde@p7.test')['ok']
   && (SupportPerson::of($ada)['email'] ?? '') === 'tunde@p7.test');
ck('enforcement P7: the support person is asked, by email', $to('tunde@p7.test') === 1);
$e7Link = preg_match('/support-person\.php\?m=(\d+)&(?:amp;)?t=([a-f0-9]{40})/', stripslashes(json_encode($sent, JSON_UNESCAPED_SLASHES)), $mm) ? [(int) $mm[1], $mm[2]] : [0, ''];
$sent = [];
SupportPerson::set($ada, 'Tunde Friend', 'tunde@p7.test');
ck('enforcement P7: …once, not again when nothing changed', $to('tunde@p7.test') === 0);
ck('enforcement P7: they agree from the link', !empty(SupportPerson::confirm($e7Link[0], $e7Link[1])['ok']) && SupportPerson::of($ada)['confirmed']);

$sent = [];
NgvFines::issue($ada, 'conduct', 1000, 'Phone out during the session', gmdate('Y-m-d'), true, $admin);
ck('enforcement P7: a fine is copied to the support person', $to('tunde@p7.test') === 1);
$sent = [];
NgvDamage::report($ada, ['item' => 'Chair', 'description' => 'A leg broke while stacking them after class.', 'occurred_on' => gmdate('Y-m-d')], $admin, false);
ck('enforcement P7: …and a damage record', $to('tunde@p7.test') === 1);
$sent = [];
$w = Sanctions::propose('withdrawal', $ada, 'Did not attend any session for six weeks and did not answer three calls.', $admin);
ck('enforcement P7: …and a sanction', $w['ok'] && $to('tunde@p7.test') >= 1);

$ben = $e7User('Ben Adult'); $e7Enrol($ben);
$sent = [];
NgvFines::issue($ben, 'conduct', 1000, 'Phone out during the session', gmdate('Y-m-d'), true, $admin);
ck('enforcement P7: a member who named nobody: only they are written to', count($sent) === 1 && $to('p' . $ben . '@p7.test') === 1);

$sent = [];
ck('enforcement P7: the member removes them', SupportPerson::clear($ada)['ok'] && SupportPerson::of($ada) === null);
ck('enforcement P7: …and they are told', $to('tunde@p7.test') === 1);
$sent = [];
NgvFines::issue($ada, 'conduct', 1000, 'Phone out again', gmdate('Y-m-d'), true, $admin);
ck('enforcement P7: …and no more copies go', $to('tunde@p7.test') === 0);

/* ── A guardian is for children only ─────────────────────────────────── */
$y = (int) date('Y');
$grown = $e7User('Grown Up');   $e7Apply($grown, ($y - 25) . '-01-01', ['g_email' => 'guarantor@p7.test', 'g_present_at' => '2026-01-02 10:00:00']);
$today18 = $e7User('Just Eighteen'); $e7Apply($today18, date('Y-m-d', strtotime('-18 years')), ['guardian_email' => 'mum18@p7.test', 'guardian_confirmed_at' => '2026-01-02 10:00:00']);
$still17 = $e7User('Still Seventeen'); $e7Apply($still17, date('Y-m-d', strtotime('-18 years +1 day')), ['guardian_email' => 'mum17@p7.test', 'guardian_confirmed_at' => '2026-01-02 10:00:00']);
ck('enforcement P7: an adult\'s guarantor, seen at the desk, is never told', Guardians::emailsFor($grown) === []);
ck('enforcement P7: on their 18th birthday the copies to a parent stop', Guardians::emailsFor($today18) === []);
ck('enforcement P7: the day before, they still go', Guardians::emailsFor($still17) === ['mum17@p7.test']);

/* ── Quest conduct cases keep the same floors ────────────────────────── */
AvRules::save(['quest.notice_days' => '0', 'quest.appeal_days' => '1'], 'test');
Conduct::$nowForTests = null;
$fresh = ['kind' => 'fine', 'response' => '', 'created_at' => gmdate('Y-m-d H:i:s')];
ck('enforcement P7: a Quest fine waits at least a day for the member\'s answer, whatever the rule says', Conduct::noticeLeft($fresh) !== '');
$decided = ['kind' => 'deduction', 'status' => 'approved', 'mentor_kind' => 'mentor', 'decided_at' => gmdate('Y-m-d H:i:s', time() - 3 * 86400)];
ck('enforcement P7: a Quest decision can be appealed for at least a week, whatever the rule says', Conduct::appealOpenUntil($decided) !== '');
ck('enforcement P7: appeals cannot be switched off', empty(AvRules::save(['quest.appeals_enabled' => '0'], 'test')['ok']));
AvRules::reset('quest.notice_days', 'test'); AvRules::reset('quest.appeal_days', 'test');

Mailer::fakeRoads(null);
if ($mailWas === false) putenv('AV_MAIL_DISABLED'); else { putenv('AV_MAIL_DISABLED=' . $mailWas); $_ENV['AV_MAIL_DISABLED'] = $mailWas; }
