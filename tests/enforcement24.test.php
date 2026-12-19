<?php
/**
 * tests/enforcement24.test.php — reminders, part 1: the engine, money, staff.
 *
 *   • Nothing reminded a member that their dues were ending or had lapsed,
 *     or that an offline exception was about to close.
 *   • Nothing told staff that a waiver was waiting for a second approver, or
 *     that receipts, approvals, excuses, applications and book claims were
 *     waiting. Now: a bell when a waiver is held, and one list a day.
 *   • Reminder emails promised a settings page that did not exist.
 *   • The Academy's reminders ran inside the fundraising block of the cron.
 *
 * Behaviour, plus route checks. Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$e24 = Database::pdo();
Notifications::ensure(); Membership::ensure(); OfflinePayments::ensure(); Prefs::ensure();
$sent = [];
$cap = static function (array $m) use (&$sent): bool { $sent[] = $m; return true; };
Mailer::fakeRoads(['smtp' => $cap, 'resend' => $cap, 'relay' => $cap, 'host' => $cap]);
$mailWas = getenv('AV_MAIL_DISABLED');
putenv('AV_MAIL_DISABLED=0'); unset($_ENV['AV_MAIL_DISABLED'], $_SERVER['AV_MAIL_DISABLED']);
$e24User = static function (string $name, string $role = 'member') use ($e24): int {
    $e24->prepare('INSERT INTO lms_users (name, email, password_hash, role, status) VALUES (?, ?, ?, ?, ?)')
       ->execute([$name, 'u' . bin2hex(random_bytes(4)) . '@p24.test', 'x', $role, 'active']);
    return (int) $e24->lastInsertId();
};
$e24Email = static function (int $id) use ($e24): string { $st = $e24->prepare('SELECT email FROM lms_users WHERE id = ?'); $st->execute([$id]); return (string) $st->fetchColumn(); };
$bells = static function (int $id, string $like = '%') use ($e24): int {
    $st = $e24->prepare('SELECT COUNT(*) FROM user_notifications WHERE user_id = ? AND title LIKE ?'); $st->execute([$id, $like]); return (int) $st->fetchColumn();
};
$mailedTo = static function (int $id) use (&$sent, $e24Email): int {
    $em = $e24Email($id); return count(array_filter($sent, static fn($m) => str_contains((string) json_encode($m), $em)));
};

/* ── The engine: once, bell and email, settings ──────────────────────── */
$a = $e24User('Engine TwentyFour');
ck('reminders P24: a reminder rings the bell and is emailed', Nudges::send($a, 'learning', 'p24-one', 'Test reminder', 'Body.', '/portal/') && $bells($a, 'Test reminder') === 1 && $mailedTo($a) === 1);
ck('reminders P24: the same reminder is sent once', !Nudges::send($a, 'learning', 'p24-one', 'Test reminder', 'Body.', '/portal/') && $bells($a, 'Test reminder') === 1 && $mailedTo($a) === 1);
ck('reminders P24: a member can switch email off for a kind of reminder', !empty(Nudges::setPref($a, 'learning', false)['ok']));
Nudges::send($a, 'learning', 'p24-two', 'Second reminder', 'Body.', '/portal/');
ck('reminders P24: …then the bell rings and no email goes', $bells($a, 'Second reminder') === 1 && $mailedTo($a) === 1);
ck('reminders P24: deadline reminders cannot be switched off', (Nudges::setPref($a, 'deadlines', false)['code'] ?? '') === 'essential' && Nudges::emailOn($a, 'deadlines'));
Prefs::set($a, 'nudge_mail:deadlines', '0');
ck('reminders P24: …even if the setting was written some other way', Nudges::emailOn($a, 'deadlines'));

/* ── Dues ────────────────────────────────────────────────────────────── */
$d = $e24User('Dues TwentyFour');
$e24->prepare("INSERT INTO memberships (user_id, tier, status, started_at, expires_at) VALUES (?, 'member', 'active', ?, ?)")
    ->execute([$d, gmdate('Y-m-d H:i:s', time() - 300 * 86400), gmdate('Y-m-d H:i:s', time() + 10 * 86400)]);
Nudges::dues();
ck('reminders P24: dues ending within 14 days: the member is reminded', $bells($d, 'Your membership dues end on%') === 1);
Nudges::dues();
ck('reminders P24: …once per stage', $bells($d, 'Your membership dues end on%') === 1);
Nudges::$nowForTests = time() + 8 * 86400;
Nudges::dues();
ck('reminders P24: …and again 3 days before', $bells($d, 'Your membership dues end on%') === 2);
Nudges::$nowForTests = time() + 12 * 86400;
Nudges::dues();
ck('reminders P24: lapsed dues: told once', $bells($d, 'Your membership has lapsed') === 1);
Nudges::$nowForTests = null;
$tick = Nudges::cronTick();
ck('reminders P24: the daily run checks dues, offline exceptions and the staff list', array_slice(array_keys($tick), 0, 3) === ['dues', 'offlineExpiring', 'staffDigest']);
$life = $e24User('Lifetime TwentyFour');
$e24->prepare("INSERT INTO memberships (user_id, tier, status, started_at, expires_at) VALUES (?, 'member', 'active', ?, NULL)")->execute([$life, gmdate('Y-m-d H:i:s')]);
$e24->prepare("INSERT INTO memberships (user_id, tier, status, started_at, expires_at) VALUES (?, 'member', 'active', ?, ?)")->execute([$life, gmdate('Y-m-d H:i:s'), gmdate('Y-m-d H:i:s', time() + 5 * 86400)]);
Nudges::dues();
ck('reminders P24: a lifetime member is not reminded', $bells($life) === 0);

/* ── Offline exception ending ────────────────────────────────────────── */
$o = $e24User('Offline TwentyFour');
$g = OfflinePayments::grantException($o, 'dues', 'Pays at the branch in cash.', 'boss@p24.test', 'superadmin');
Nudges::offlineExpiring();
ck('reminders P24: an exception far from its end sends nothing', $bells($o, 'Offline payment closes%') === 0);
$e24->prepare('UPDATE offline_exceptions SET expires_at = ? WHERE id = ?')->execute([gmdate('Y-m-d H:i:s', time() + 3 * 86400), (int) $g['exception']['id']]);
Nudges::offlineExpiring();
ck('reminders P24: 5 days or less before it closes, the member is told', $bells($o, 'Offline payment closes%') === 1);

/* ── Staff ───────────────────────────────────────────────────────────── */
$s1 = $e24User('Admin One TwentyFour', 'admin'); $s2 = $e24User('Admin Two TwentyFour', 'admin');
$m = $e24User('Held TwentyFour');
NgvDb::pdo()->prepare("INSERT INTO ngv_participants (member_id, name, email, status, start_date, created_at, updated_at) VALUES (?, ?, ?, 'active', '2026-01-05', '2026-01-05', '2026-01-05')")
    ->execute([$m, 'P' . $m, 'p' . $m . '@p24.test']);
NgvLedger::charge($m, 'adjustment', 20000, '', 'Kit', $s1);
$h = NgvLedger::staffForgive($m, 'waiver', 'other', 9000, 'Hardship, agreed with the lead.', $s1);
ck('reminders P24: when a waiver is held, the other admins are told at once', !empty($h['held']) && $bells($s2, 'To approve:%') === 1);
ck('reminders P24: …not whoever asked', $bells($s1, 'To approve:%') === 0);
$w = Nudges::waiting();
ck('reminders P24: the staff list names what is waiting', in_array('Waivers, write-offs and voids held for a second approver', array_column($w, 'label'), true));
Nudges::staffDigest(); Nudges::staffDigest();
ck('reminders P24: each admin gets the list once a day', $bells($s2, '%waiting for staff') === 1);

/* ── Letters, settings page, cron ────────────────────────────────────── */
$ledger = (string) file_get_contents(AV_ROOT . '/lib/NgvLedger.php');
ck('reminders P24: fee reminders and statements no longer print the bank account to everyone',
   !str_contains($ledger, "\$rows[] = self::esc((string) \$a['payTo']);") && substr_count($ledger, 'self::howToPay(') === 2);
$nobody = $e24User('Nobody TwentyFour');
$withEx = $e24User('Exception TwentyFour');
OfflinePayments::grantException($withEx, 'ngv', 'Family pays at the centre in cash.', 'boss@p24.test', 'superadmin');
ck('reminders P24: …only to a member with an open offline exception for NGV',
   !str_contains(NgvLedger::howToPay($nobody, 'UBA 0000000000'), 'UBA') && !str_contains(NgvLedger::howToPay($o, 'UBA 0000000000'), 'UBA')
   && str_contains(NgvLedger::howToPay($withEx, 'UBA 0000000000'), 'UBA'));
$view = (string) file_get_contents(AV_ROOT . '/portal/views/membership.php');
ck('reminders P24: the portal has the Reminders settings the emails point to', str_contains($view, 'id="reminderPrefs"') && is_file(AV_ROOT . '/portal/reminder-prefs.php')
   && !str_contains((string) file_get_contents(AV_ROOT . '/lib/email/_layout.php'), '/portal/#settings'));
$cron = (string) file_get_contents(AV_ROOT . '/tasks/cron.php');
$appealsBlock = substr($cron, (int) strpos($cron, "if (class_exists('Appeals')) {"), 200);
ck('reminders P24: the cron runs the reminders, and the Academy ones are no longer inside the fundraising block',
   str_contains($cron, 'Nudges::cronTick()') && !str_contains($appealsBlock, 'LmsDrip') && str_contains($cron, "if (class_exists('LmsDrip')) {"));

/* Every link in the staff and committee lists leads somewhere: a page that exists, a Studio screen and tab that exist. */
$nsrc = (string) file_get_contents(AV_ROOT . '/lib/Nudges.php');
preg_match_all("~\\\$add\\('[^']+', '(/[^']+)'~", $nsrc, $mm);
$appjs = (string) file_get_contents(AV_ROOT . '/admin/app.js');
$broken = [];
foreach (array_unique($mm[1]) as $link) {
    if (preg_match('~^/admin/#([a-z]+)(?:/([a-z]+))?$~', $link, $h)) {
        if (!str_contains($appjs, $h[1] . ": $('#" . $h[1] . "View')") || (isset($h[2]) && !str_contains($appjs, "which === '" . $h[2] . "'"))) $broken[] = $link;
        continue;
    }
    $file = AV_ROOT . preg_replace('~[?#].*$~', '', $link);
    if (!is_file($file) && !is_file(rtrim($file, '/') . '/index.php')) $broken[] = $link;
}
ck('reminders P24: every link in the staff and committee lists opens a real page or Studio tab (' . implode(', ', $broken) . ')', count($mm[1]) >= 10 && !$broken);

Mailer::fakeRoads(null);
putenv($mailWas === false ? 'AV_MAIL_DISABLED' : 'AV_MAIL_DISABLED=' . $mailWas);
