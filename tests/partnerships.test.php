<?php
/**
 * tests/partnerships.test.php — partnership enquiries from /partner/ to the Studio inbox
 * (lib/Partnerships.php, ADR 0048).
 *
 * Pinned: what an enquiry must say; the honeypot keeps nothing; a double send is one
 * enquiry; the sender gets a reference and the team an alert; it is an item in the owned
 * queue; staff take it, note it, reply to it (emailed, kept, and moving it to "in
 * conversation") and end it only with a reason; nobody handles an enquiry from their own
 * address (taking, being given, noting, replying, moving it); a reply that could not be
 * sent records nothing; every step is audited. And the site: every "write to us about
 * partnering" now goes to /partner/, the Studio has the screen, and the actions are gated.
 *
 * Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);
require_once AV_ROOT . '/lib/StudioSections.php';

$pdo = Database::pdo();
(new ReflectionMethod('AdminAudit', 'ensure'))->invoke(null);
Partnerships::ensure(); QueueOwners::ensure(); Notifications::ensure();
QueueOwners::$now = null;
$sfx = bin2hex(random_bytes(4));
$staff = "pn.staff.$sfx@afrovanguard.org.ng";
$other = "pn.other.$sfx@afrovanguard.org.ng";
AdminRoles::add($staff, 'admin', 'test');
AdminRoles::add($other, 'admin', 'test');
$sent = [];
Partnerships::$send = static function (string $to, string $subject, string $html, array $opt) use (&$sent): bool { $sent[] = compact('to', 'subject', 'html', 'opt'); return true; };
$ip = static function (): void { $_SERVER['REMOTE_ADDR'] = '2001:db8:9a::' . bin2hex(random_bytes(2)) . ':' . bin2hex(random_bytes(2)); };
$audits = static function (string $action, string $ref) use ($pdo): int {
    $st = $pdo->prepare("SELECT COUNT(*) FROM lms_audit WHERE action = ? AND target = ?");
    $st->execute([$action, $ref]);
    return (int) $st->fetchColumn();
};
$good = static fn(array $o = []): array => $o + [
    'org' => "Bright Futures Ltd $sfx", 'org_kind' => 'company', 'name' => 'Adaeze Obi', 'role' => 'CSR lead',
    'email' => "adaeze.$sfx@example.org", 'phone' => '+234 803 000 0000', 'website' => 'https://example.org',
    'initiative' => 'techhome', 'ways' => ['funding', 'skills', 'nonsense'], 'ms' => 9000,
    'message' => 'We would like to sponsor a coding bootcamp for 40 young people in Alimosho next quarter, and lend two engineers.',
];

/* ── sending ─────────────────────────────────────────────────────────── */
$ip();
$r = Partnerships::submit($good());
$id = (int) ($r['id'] ?? 0);
$e = $id ? Partnerships::find($id) : null;
ck('partnerships: a complete enquiry is accepted with a reference', $r['ok'] && $id > 0 && preg_match('/^PE-\d{4}-\d{4,}$/', (string) $r['ref']) && $e['ref'] === $r['ref']);
ck('partnerships: …it waits as "not answered yet", for the initiative chosen', $e['status'] === 'new' && $e['initiative'] === 'techhome' && $e['initiative_label'] === 'Techome');
ck('partnerships: …only the ways on the list are kept', $e['ways'] === ['funding', 'skills']);
ck('partnerships: …the team is alerted and the sender gets the reference',
   count(array_filter($sent, static fn($m) => $m['to'] === Partnerships::teamAddress() && str_contains($m['subject'], $r['ref']))) === 1
   && count(array_filter($sent, static fn($m) => $m['to'] === "adaeze.$sfx@example.org" && str_contains($m['html'], $r['ref']) && ($m['opt']['replyTo'] ?? '') === Partnerships::teamAddress())) === 1);
ck('partnerships: …it is audited', $audits('received', $r['ref']) === 1);
ck('partnerships: …and it is an item in the owned queue', in_array($id, array_column(QueueOwners::openItems('partners'), 'id'), true));
$ip();
$again = Partnerships::submit($good());
ck('partnerships: the same enquiry sent twice is kept once', !$again['ok'] && $again['code'] === 'duplicate' && str_contains($again['error'], $r['ref']));

$bad = static function (array $o) use ($good, $ip): string { $ip(); $x = Partnerships::submit($good($o + ['email' => 'b' . bin2hex(random_bytes(3)) . '@example.org'])); return $x['ok'] ? 'ok' : (string) $x['code']; };
ck('partnerships: refused without an organisation', $bad(['org' => 'x']) === 'invalid');
ck('partnerships: …without a kind of organisation from the list', $bad(['org_kind' => 'pirate', 'org' => "K $sfx"]) === 'invalid');
ck('partnerships: …without a name', $bad(['name' => '', 'org' => "N $sfx"]) === 'invalid');
ck('partnerships: …without a real email', $bad(['email' => 'not-an-email', 'org' => "E $sfx"]) === 'invalid');
ck('partnerships: …with a phone that is not a phone', $bad(['phone' => 'call me maybe', 'org' => "P $sfx"]) === 'invalid');
ck('partnerships: …with a website that is not a web address', $bad(['website' => 'javascript:alert(1)', 'org' => "W $sfx"]) === 'invalid'
   && $bad(['website' => 'javascript://example.org/%0Aalert(1)', 'org' => "W $sfx"]) === 'invalid');
ck('partnerships: …with an initiative that does not exist', $bad(['initiative' => 'moonbase', 'org' => "I $sfx"]) === 'invalid');
ck('partnerships: …with no way to partner ticked', $bad(['ways' => ['nonsense'], 'org' => "Y $sfx"]) === 'invalid');
ck('partnerships: …with a message too short to act on', $bad(['message' => 'Call us.', 'org' => "M $sfx"]) === 'invalid');
$cnt = $pdo->prepare("SELECT COUNT(*) FROM partner_enquiries WHERE org_name IN (?,?,?,?,?,?,?,?)");
$cnt->execute(["K $sfx", "N $sfx", "E $sfx", "P $sfx", "W $sfx", "I $sfx", "Y $sfx", "M $sfx"]);
ck('partnerships: …and a refused one keeps nothing', (int) $cnt->fetchColumn() === 0);
$ip();
$hp = Partnerships::submit($good(['hp' => 'http://spam.example', 'org' => "Honeypot $sfx", 'email' => "bot.$sfx@example.org"]));
$cnt = $pdo->prepare('SELECT COUNT(*) FROM partner_enquiries WHERE org_name = ?'); $cnt->execute(["Honeypot $sfx"]);
ck('partnerships: the honeypot is answered as sent, and nothing is kept', $hp['ok'] && (int) $cnt->fetchColumn() === 0);
ck('partnerships: "any" is a choice, the seven are, the cross-cutting bucket is not', isset(Partnerships::initiatives()['any']) && count(Partnerships::initiatives()) === 8 && !isset(Partnerships::initiatives()['org']));

/* ── the inbox ───────────────────────────────────────────────────────── */
$list = Partnerships::staffList('open');
ck('partnerships: the inbox lists open enquiries with counts', in_array($id, array_column($list['rows'], 'id'), true) && $list['counts']['new'] >= 1);
$t = Partnerships::take($id, '', '', $staff);
ck('partnerships: a member of staff takes an enquiry, with a due date', $t['ok'] && $t['assignee'] === $staff && $t['due_by'] !== '');
$own = array_values(array_filter(QueueOwners::board('partners', $staff, 'mine'), static fn($b) => $b['id'] === $id));
ck('partnerships: …and the queue says it is theirs', count($own) === 1 && $own[0]['mine']);

ck('partnerships: a note needs words', Partnerships::note($id, ' ', $staff)['code'] === 'invalid');
$n = Partnerships::note($id, 'Spoke to their CSR team; they want a proposal.', $staff);
ck('partnerships: …a note is kept, for the team', $n['ok'] && end($n['enquiry']['log'])['kind'] === 'note' && $audits('note', $r['ref']) === 1);

$sentBefore = count($sent);
$rep = Partnerships::reply($id, "Thank you for writing.\n\nCould we meet on Tuesday to plan the bootcamp?", $staff);
$mail = $sent[$sentBefore] ?? [];
ck('partnerships: a reply is emailed to the sender, answers coming back to the team',
   $rep['ok'] && ($mail['to'] ?? '') === "adaeze.$sfx@example.org" && str_contains((string) ($mail['subject'] ?? ''), $r['ref']) && ($mail['opt']['replyTo'] ?? '') === Partnerships::teamAddress()
   && str_contains((string) $mail['html'], 'Could we meet on Tuesday'));
ck('partnerships: …it is kept on the enquiry and moves it to "in conversation"', $rep['enquiry']['status'] === 'talking' && end($rep['enquiry']['log'])['kind'] === 'reply');
ck('partnerships: …and it is audited', $audits('reply', $r['ref']) === 1);
Partnerships::$send = static fn(): bool => false;
$fail = Partnerships::reply($id, 'This one will not go out at all, sadly.', $staff);
ck('partnerships: a reply that could not be sent records nothing', !$fail['ok'] && $fail['code'] === 'mail' && count(Partnerships::find($id)['log']) === count($rep['enquiry']['log']));
Partnerships::$send = static function (string $to, string $subject, string $html, array $opt) use (&$sent): bool { $sent[] = compact('to', 'subject', 'html', 'opt'); return true; };
ck('partnerships: a reply needs words', Partnerships::reply($id, 'Hi', $staff)['code'] === 'invalid');

ck('partnerships: a status from outside the list is refused', Partnerships::setStatus($id, 'won', '', $staff)['code'] === 'invalid');
ck('partnerships: ending one needs a reason', Partnerships::setStatus($id, 'declined', '', $staff)['code'] === 'invalid'
   && Partnerships::setStatus($id, 'closed', 'no', $staff)['code'] === 'invalid');
$ag = Partnerships::setStatus($id, 'agreed', 'MoU signed for the Q2 bootcamp.', $staff);
ck('partnerships: staff record an agreed partnership', $ag['ok'] && $ag['enquiry']['status'] === 'agreed');
$au = $pdo->prepare("SELECT diff FROM lms_audit WHERE action = 'status' AND target = ? ORDER BY id DESC LIMIT 1"); $au->execute([$r['ref']]);
ck('partnerships: …audited with the old and new status', str_contains((string) $au->fetchColumn(), 'agreed'));
ck('partnerships: …and it leaves the queue', !in_array($id, array_column(QueueOwners::openItems('partners'), 'id'), true));
ck('partnerships: a status moves back, so nothing here needs a second admin', Partnerships::setStatus($id, 'talking', '', $staff)['ok']);

/* ── own record ──────────────────────────────────────────────────────── */
$ip();
$mine = Partnerships::submit($good(['org' => "Staff side project $sfx", 'email' => $other]));
$mid = (int) $mine['id'];
$ownCode = static fn(array $x): string => $x['ok'] ? 'ok' : (string) $x['code'];
ck('partnerships: nobody takes an enquiry sent from their own address', $ownCode(Partnerships::take($mid, '', '', $other)) === 'own_record');
ck('partnerships: …nor do they hand it to somebody else', $ownCode(Partnerships::take($mid, $staff, '', $other)) === 'own_record');
ck('partnerships: …nor is it given to them by somebody else', $ownCode(Partnerships::take($mid, $other, '', $staff)) === 'own_record');
ck('partnerships: …nor do they note it', $ownCode(Partnerships::note($mid, 'Looks good to me.', $other)) === 'own_record');
ck('partnerships: …nor reply to it', $ownCode(Partnerships::reply($mid, 'Yes, we accept our own offer.', $other)) === 'own_record');
ck('partnerships: …nor move it', $ownCode(Partnerships::setStatus($mid, 'agreed', 'Agreed with myself.', $other)) === 'own_record');
ck('partnerships: …and it stays untouched', Partnerships::find($mid)['status'] === 'new' && count(Partnerships::find($mid)['log']) === 1);
ck('partnerships: somebody else may take it', Partnerships::take($mid, '', '', $staff)['ok']);
ck('partnerships: an enquiry that does not exist is not found', $ownCode(Partnerships::setStatus(999999999, 'closed', 'Gone away now.', $staff)) === 'not_found');

/* ── the Studio and the site ─────────────────────────────────────────── */
$api = (string) file_get_contents(AV_ROOT . '/admin/api.php');
ck('partnerships: the Studio actions are management-only',
   (bool) preg_match("~managementOnly = \\[.*'partner_list', 'partner_take', 'partner_status', 'partner_note', 'partner_reply',~s", $api));
ck('partnerships: …the general queue assignment goes through the own-record rule for this queue',
   str_contains($api, "if (\$action === 'queue_assign' && \$qk === 'partners') {\n                \$r = Partnerships::take("));
ck('partnerships: …each write needs a named member of staff', (bool) preg_match("~case 'partner_reply': \\{\\s+if \\(\\\$method !== 'POST'\\)[^\\n]+\\n\\s+av_named_staff_required\\(\\);~", $api));
ck('partnerships: …the screen is in the Studio, under People', (bool) array_filter(StudioSections::all(), static fn($s) => $s['id'] === 'partners' && $s['group'] === 'People' && $s['min'] === 'admin')
   && str_contains((string) file_get_contents(AV_ROOT . '/admin/index.php'), 'id="partnersView"'));
ck('partnerships: …and open enquiries show on Studio Today', StudioToday::canSee('admin', [], 'partners'));

$page = (string) file_get_contents(AV_ROOT . '/partner/index.php');
ck('partnerships: /partner/ checks CSRF and a rate limit before anything is kept',
   strpos($page, 'av_csrf_valid(') !== false && strpos($page, "av_rate_ok('partnership'") !== false && strpos($page, 'av_csrf_valid(') < strpos($page, 'Partnerships::submit('));
ck('partnerships: …has a honeypot and the page timer', str_contains($page, 'name="company_site"') && str_contains($page, "'hp' => (string) (\$_POST['company_site']") && str_contains($page, 'avshield.js'));
$partnersPage = (string) file_get_contents(AV_ROOT . '/projects/partners/index.php');
ck('partnerships: the partner page sends people to the form, not to a mailbox',
   str_contains($partnersPage, "\$ask = '/partner/';") && substr_count($partnersPage, '>Send a partnership enquiry</a>') === 2 && !str_contains($partnersPage, 'mailto:'));
ck('partnerships: …a project page asks to partner through the form, with its initiative',
   str_contains((string) file_get_contents(AV_ROOT . '/projects/_detail.php'), 'href="/partner/?initiative=<?= e(rawurlencode($slug)) ?>">Ask to partner with'));
ck('partnerships: …and so does sponsoring a programme on the donate page', str_contains((string) file_get_contents(AV_ROOT . '/donate.html'), '<a href="/partner/"><span class="avdn-k">Corporate</span>'));
ck('partnerships: …and the menu has "Partner with us"', substr_count((string) file_get_contents(AV_ROOT . '/partials/avh-chrome.php'), '<a href="/partner/">Partner with us</a>') === 5 && !str_contains((string) file_get_contents(AV_ROOT . '/partials/avh-chrome.php'), '<a href="/contact.html">Partner with us</a>'));

Partnerships::$send = null;
unset($_SERVER['REMOTE_ADDR']);
