<?php
/**
 * tests/enforcement11.test.php — audit fixes, batch 4: a support person agrees
 * first, and a copy carries no evidence.
 *
 *   • Copies went to whatever address the member typed, at once: a typo, or
 *     a stranger, got every notice. Now the person agrees first, from a link,
 *     by a button (a link that agreed on opening would be agreed by mail
 *     scanners).
 *   • The invitation's subject carried the member's own name, so the form
 *     could send a stranger a subject line of the member's choosing, as often
 *     as they liked. Now the subject is fixed and there is a daily cap.
 *   • Removing somebody told nobody, though the page said it did.
 *   • A copy carried 600 characters of "what was seen", which can name a
 *     victim, a witness, or the staff member who acted. Now a copy says what
 *     the notice is and where to read it.
 *
 * Behaviour only. Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$e11 = Database::pdo();
SupportPerson::ensure();
$e11User = static function (string $name) use ($e11): int {
    $e11->prepare('INSERT INTO lms_users (name, email, password_hash, role, status) VALUES (?, ?, ?, ?, ?)')
       ->execute([$name, 'u' . bin2hex(random_bytes(4)) . '@p11.test', 'x', 'member', 'active']);
    return (int) $e11->lastInsertId();
};
$e11Enrol = static function (int $id): void {
    NgvDb::pdo()->prepare("INSERT INTO ngv_participants (member_id, name, email, status, start_date, created_at, updated_at) VALUES (?, ?, ?, 'active', '2026-01-05', '2026-01-05', '2026-01-05')")
        ->execute([$id, 'P' . $id, 'p' . $id . '@p11.test']);
};
$admin = $e11User('Admin Eleven');

$sent = [];
$cap = static function (array $m) use (&$sent): bool { $sent[] = $m; return true; };
$mailWas = getenv('AV_MAIL_DISABLED');
putenv('AV_MAIL_DISABLED=0');
Mailer::fakeRoads(['smtp' => $cap, 'resend' => $cap, 'relay' => $cap, 'host' => $cap]);
$to = static function (string $addr) use (&$sent): array {
    return array_values(array_filter($sent, static fn($m) => str_contains(strtolower(json_encode($m['to'] ?? '')), strtolower($addr))));
};
$link = static function (array $msgs): array {
    return preg_match('/support-person\.php\?m=(\d+)&(?:amp;)?t=([a-f0-9]{40})/', stripslashes(json_encode($msgs, JSON_UNESCAPED_SLASHES)), $m) ? [(int) $m[1], $m[2]] : [0, ''];
};

/* ── Nothing is copied until they agree ──────────────────────────────── */
$ola = $e11User('Click here to claim N1,000,000 now'); $e11Enrol($ola);
$sent = [];
SupportPerson::set($ola, 'Wrong Address', 'typo@p11.test');
$inv = $to('typo@p11.test');
ck('enforcement P11: the person named is asked, once', count($inv) === 1);
ck('enforcement P11: the subject is fixed, never the member\'s own words', !str_contains(json_encode($inv[0]['subject'] ?? ''), 'claim'));
$sent = [];
NgvFines::issue($ola, 'conduct', 1000, 'Phone out during the session', gmdate('Y-m-d'), true, $admin);
ck('enforcement P11: until they agree, no notice is copied to them', $to('typo@p11.test') === []);

[$m1, $t1] = $link($inv);
$page = render_page(AV_ROOT . '/support-person.php', ['m' => (string) $m1, 't' => $t1]);
ck('enforcement P11: opening the link shows who asked and a button, and agrees to nothing', str_contains($page, 'I agree') && !SupportPerson::of($ola)['confirmed']);
ck('enforcement P11: a wrong token does not agree', empty(SupportPerson::confirm($m1, str_repeat('a', 40))['ok']));
ck('enforcement P11: …nor shows who asked', !str_contains(render_page(AV_ROOT . '/support-person.php', ['m' => (string) $m1, 't' => str_repeat('a', 40)]), 'claim'));
ck('enforcement P11: the right one does, once', !empty(SupportPerson::confirm($m1, $t1)['ok']) && empty(SupportPerson::confirm($m1, $t1)['ok']));
$sent = [];
NgvFines::issue($ola, 'conduct', 1000, 'Phone out again', gmdate('Y-m-d'), true, $admin);
ck('enforcement P11: after agreeing, they get copies', count($to('typo@p11.test')) === 1);

/* ── A copy carries no evidence ──────────────────────────────────────── */
$sent = [];
$seen = 'Seen striking Bola Adeyemi with a ruler in the corridor, reported by Mrs Ekong.';
Sanctions::propose('probation', $ola, $seen, $admin, ['payload' => ['until' => '']]);
$mine = $to('p' . $ola . '@p11.test') ?: $to((string) $e11->query('SELECT email FROM lms_users WHERE id = ' . $ola)->fetchColumn());
$theirs = $to('typo@p11.test');
ck('enforcement P11: the member is told what was seen', $mine && str_contains(json_encode($mine), 'Bola Adeyemi'));
ck('enforcement P11: the support person is told it happened, not who was named in it', count($theirs) === 1 && !str_contains(json_encode($theirs), 'Adeyemi')
   && !str_contains(json_encode($theirs), 'Ekong'));

/* …nor of a Quest conduct case. */
Conduct::ensure(); MentorPortal::ensure();
$tayo = $e11User('Tayo Mentee'); $e11Enrol($tayo);
$mentor = $e11User('Mentor Eleven');
$e11->prepare("INSERT INTO mentorships (mentor_id, mentee_id, status, created_at, updated_at) VALUES (?,?,'active',?,?)")->execute([$mentor, $tayo, gmdate('Y-m-d H:i:s'), gmdate('Y-m-d H:i:s')]);
$tPair = (int) $e11->lastInsertId();
$sent = [];
SupportPerson::set($tayo, 'Tayo Friend', 'tayofriend@p11.test');
[$m3, $t3] = $link($to('tayofriend@p11.test'));
SupportPerson::confirm($m3, $t3);
$sent = [];
$cp = Conduct::propose($mentor, $tPair, ['kind' => 'fine', 'reason' => 'conduct', 'amount' => '1000', 'occurred_on' => date('Y-m-d'), 'evidence' => $seen]);
$tc = $to('tayofriend@p11.test');
ck('enforcement P11: a Quest conduct case is copied without what was seen', !empty($cp['ok']) && count($tc) === 1 && !str_contains(json_encode($tc), 'Adeyemi'));

/* ── Removing tells them; a daily cap ────────────────────────────────── */
$sent = [];
SupportPerson::set($tayo, 'Another Friend', 'another@p11.test');
ck('enforcement P11: somebody who agreed is told when the member names somebody else', count($to('tayofriend@p11.test')) === 1);
$sent = [];
SupportPerson::clear($ola);
ck('enforcement P11: …or removes them', count($to('typo@p11.test')) === 1);
$sent = [];
SupportPerson::set($ola, 'Second', 'second@p11.test');
SupportPerson::set($ola, 'Third', 'third@p11.test');
$fourth = SupportPerson::set($ola, 'Fourth', 'fourth@p11.test');
ck('enforcement P11: at most three invitations a day', empty($fourth['ok']) && $to('fourth@p11.test') === []);
ck('enforcement P11: somebody asked but who never agreed is not written to again when replaced', count($to('second@p11.test')) === 1);

/* ── An old link has expired ─────────────────────────────────────────── */
$bimpe = $e11User('Bimpe Member');
$sent = [];
SupportPerson::set($bimpe, 'Late Friend', 'late@p11.test');
[$m2, $t2] = $link($to('late@p11.test'));
$e11->prepare('UPDATE av_support_persons SET created_at = ? WHERE member_id = ?')->execute([gmdate('Y-m-d H:i:s', time() - (SupportPerson::LINK_DAYS + 1) * 86400), $bimpe]);
ck('enforcement P11: a link older than ' . SupportPerson::LINK_DAYS . ' days no longer agrees', empty(SupportPerson::confirm($m2, $t2)['ok']));

Mailer::fakeRoads(null);
if ($mailWas === false) putenv('AV_MAIL_DISABLED'); else { putenv('AV_MAIL_DISABLED=' . $mailWas); $_ENV['AV_MAIL_DISABLED'] = $mailWas; }
