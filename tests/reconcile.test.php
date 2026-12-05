<?php
/**
 * tests/reconcile.test.php — audit L5: money that was not applied is a queue
 * item with an owner and a reason; a daily sweep finds charges whose webhook
 * never came; NGV money and attendance leave as files; finance and board packs
 * are counted from the records and made on time.
 *
 * Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);
require_once AV_ROOT . '/lib/StudioSections.php';

$rp = Database::pdo();
$rn = NgvDb::pdo();
Reconcile::ensure(); ReportPacks::ensure(); QueueOwners::ensure(); Notifications::ensure();
$rp->exec('DELETE FROM unapplied_money');
$rp->exec('DELETE FROM report_packs');
$rp->exec("DELETE FROM queue_owners WHERE queue = 'unapplied'");
Reconcile::$fetch = null;
$rSfx = bin2hex(random_bytes(3));
$rAudits = static function (string $action, string $target) use ($rp): int {
    $st = $rp->prepare('SELECT COUNT(*) FROM lms_audit WHERE action = ? AND target = ?');
    $st->execute([$action, $target]);
    return (int) $st->fetchColumn();
};

$rp->prepare("INSERT INTO lms_users (name, email, password_hash, role, status) VALUES ('Payer', ?, 'x', 'member', 'active')")->execute(['rec.payer.' . $rSfx . '@x.test']);
$rUid = (int) $rp->lastInsertId();

/* ── record / dedupe / resolved stays resolved ─────────────────────────────── */
$ref1 = 'REC-' . $rSfx . '-1';
$tx1 = ['reference' => $ref1, 'amount' => 750000, 'currency' => 'ngn', 'customer' => ['email' => 'Payer@Example.TEST'],
        'authorization' => ['last4' => '4081', 'bin' => '408408'], 'metadata' => ['ngv_member' => 5]];
$id1 = Reconcile::record($tx1, 'ngv', 'not recorded', 'This site could not record it.');
$it = Reconcile::get($id1);
ck('reconcile: a charge not applied becomes an open item with amount, currency and payer',
   $id1 > 0 && $it['status'] === 'open' && $it['amount_ngn'] == 7500 && $it['currency'] === 'NGN' && $it['email'] === 'payer@example.test' && $it['seen'] === 1 && $it['source'] === 'webhook');
$payload = (string) $rp->query('SELECT payload FROM unapplied_money WHERE id = ' . $id1)->fetchColumn();
ck('reconcile: the item keeps what traces the charge and never card details',
   str_contains($payload, $ref1) && !str_contains($payload, '4081') && !str_contains($payload, '408408'));
ck('reconcile: recording is audited', $rAudits('unapplied_recorded', $ref1) === 1);
ck('reconcile: a reference-less charge is not recorded', Reconcile::record(['amount' => 100], 'x', 'c', 'r') === 0);

$again = Reconcile::record($tx1, 'ngv', 'handler failed', 'Failed again.');
$it = Reconcile::get($id1);
ck('reconcile: a redelivery bumps the same item, takes the newest reason, and is not audited twice',
   $again === $id1 && $it['seen'] === 2 && $it['reason_code'] === 'handler failed' && $it['reason'] === 'Failed again.'
   && $rAudits('unapplied_recorded', $ref1) === 1 && (int) $rp->query('SELECT COUNT(*) FROM unapplied_money')->fetchColumn() === 1);

/* ── resolve ───────────────────────────────────────────────────────────────── */
$bad = Reconcile::resolve($id1, 'vanished', 'Long enough note here.', 'fin@x.test');
ck('reconcile: resolving needs a known outcome', empty($bad['ok']) && Reconcile::get($id1)['status'] === 'open');
$bad = Reconcile::resolve($id1, 'refunded', '  short   ', 'fin@x.test');
ck('reconcile: resolving needs a real note (at least 10 characters, trimmed)', empty($bad['ok']) && str_contains($bad['error'], '10 characters'));
$ok9 = Reconcile::resolve($id1, 'refunded', '123456789', 'fin@x.test');
ck('reconcile: …nine characters is still too short', empty($ok9['ok']));
$ok = Reconcile::resolve($id1, 'refunded', 'Refunded on Paystack, ref RF-22.', 'fin@x.test');
$it = Reconcile::get($id1);
ck('reconcile: a resolved item records outcome, note, who and when',
   !empty($ok['ok']) && $it['status'] === 'resolved' && $it['outcome'] === 'refunded' && $it['note'] === 'Refunded on Paystack, ref RF-22.' && $it['resolved_by'] === 'fin@x.test' && $it['resolved_at'] !== '');
$diff = (string) $rp->query("SELECT diff FROM lms_audit WHERE action = 'unapplied_resolved' AND target = " . $rp->quote($ref1) . ' ORDER BY id DESC LIMIT 1')->fetchColumn();
ck('reconcile: resolving is audited with old → new', str_contains($diff, '"to":"resolved"') && str_contains($diff, 'refunded'));
$twice = Reconcile::resolve($id1, 'other', 'Trying to resolve this again.', 'x@x.test');
ck('reconcile: an item is resolved once', empty($twice['ok']) && Reconcile::get($id1)['outcome'] === 'refunded');
ck('reconcile: no such item cannot be resolved', empty(Reconcile::resolve(999999, 'other', 'No such item at all.', 'x')['ok']));

Reconcile::record($tx1, 'ngv', 'handler failed', 'Late redelivery.');
$it = Reconcile::get($id1);
ck('reconcile: a late redelivery does not reopen settled money', $it['status'] === 'resolved' && $it['seen'] === 2 && $it['reason'] === 'Failed again.');

/* ── settle ────────────────────────────────────────────────────────────────── */
$ref2 = 'REC-' . $rSfx . '-2';
$id2 = Reconcile::record(['reference' => $ref2, 'amount' => 200000], 'lms', 'handler failed', 'x');
ck('reconcile: settle closes an open item as applied', Reconcile::settle($ref2) && Reconcile::get($id2)['status'] === 'resolved' && Reconcile::get($id2)['outcome'] === 'applied');
ck('reconcile: settle does not touch a resolved one', !Reconcile::settle($ref1) && Reconcile::get($id1)['outcome'] === 'refunded');
ck('reconcile: settle of nothing is false', !Reconcile::settle('') && !Reconcile::settle('NOPE-' . $rSfx));

/* ── list / totals ─────────────────────────────────────────────────────────── */
$ref3 = 'REC-' . $rSfx . '-3';
$id3 = Reconcile::record(['reference' => $ref3, 'amount' => 123450, 'currency' => 'USD'], 'donation', 'currency', 'y');
$tot = Reconcile::openTotals();
ck('reconcile: open totals count only open items', $tot['count'] === 1 && $tot['amount_ngn'] == 1234.5);
ck('reconcile: list filters by status',
   count(Reconcile::list('open')) === 1 && Reconcile::list('open')[0]['id'] === $id3 && count(Reconcile::list('resolved')) === 2 && count(Reconcile::list('all')) === 3);

/* ── known ─────────────────────────────────────────────────────────────────── */
$kp = 'KNOWN-P-' . $rSfx;
$rp->prepare("INSERT INTO payments (reference, user_id, kind, amount_kobo, status, paid_at) VALUES (?, $rUid, 'membership', 500000, 'paid', ?)")->execute([$kp, gmdate('Y-m-d H:i:s')]);
$kpPending = 'KNOWN-Q-' . $rSfx;
$rp->prepare("INSERT INTO payments (reference, user_id, kind, amount_kobo, status) VALUES (?, $rUid, 'membership', 500000, 'pending')")->execute([$kpPending]);
ck('reconcile: known — a paid payment is known, a pending one is not', Reconcile::known($kp) && !Reconcile::known($kpPending));
$rn->prepare("INSERT INTO ngv_payments (member_id, kind, amount, method, reference, credit_kind) VALUES (?, 'commitment', 5000, 'paystack', ?, 'payment')")->execute([880000 + random_int(1, 9999), 'KNOWN-N-' . $rSfx]);
ck('reconcile: known — an NGV payment is known', Reconcile::known('KNOWN-N-' . $rSfx));
ck('reconcile: known — an item already in the queue is known', Reconcile::known($ref1) && Reconcile::known($ref3));
ck('reconcile: known — a stranger is not', !Reconcile::known('STRANGER-' . $rSfx));

/* ── sweep ─────────────────────────────────────────────────────────────────── */
$asked = [];
Reconcile::$fetch = static function (string $from, string $to, int $page) use (&$asked, $kp, $rSfx): array {
    $asked[] = [$from, $to, $page];
    if ($page === 1) return ['ok' => true, 'pages' => 2, 'data' => [
        ['reference' => $kp, 'status' => 'success', 'amount' => 500000],
        ['reference' => 'SWEEP-A-' . $rSfx, 'status' => 'success', 'amount' => 300000, 'customer' => ['email' => 'lost@x.test']],
        ['reference' => 'SWEEP-F-' . $rSfx, 'status' => 'failed', 'amount' => 100],
    ]];
    return ['ok' => true, 'pages' => 2, 'data' => [['reference' => 'SWEEP-B-' . $rSfx, 'status' => 'success', 'amount' => 400000], 'junk']];
};
$sw = Reconcile::sweep(strtotime('2026-12-05 10:00:00 UTC'));
ck('reconcile: the sweep reads every page for yesterday and today',
   count($asked) === 2 && $asked[0][0] === '2026-12-04T00:00:00Z' && $asked[0][1] === '2026-12-05T23:59:59Z' && $asked[1][2] === 2);
$swA = $rp->query("SELECT source, kind, reason_code FROM unapplied_money WHERE reference = 'SWEEP-A-$rSfx'")->fetch(PDO::FETCH_ASSOC);
ck('reconcile: the sweep queues charges this site has no record of, and skips known, failed and junk rows',
   $sw['ok'] && $sw['checked'] === 3 && $sw['new'] === 2 && $swA && $swA['source'] === 'sweep' && $swA['reason_code'] === 'not_found'
   && Reconcile::known('SWEEP-B-' . $rSfx) && !Reconcile::known('SWEEP-F-' . $rSfx));
ck('reconcile: the sweep notes when it ran', str_contains((string) Database::metaGet('reconcile_swept_at'), '3 checked · 2 new'));
$sw2 = Reconcile::sweep(strtotime('2026-12-05 11:00:00 UTC'));
ck('reconcile: a second sweep adds nothing new', $sw2['ok'] && $sw2['new'] === 0 && (int) $rp->query("SELECT seen FROM unapplied_money WHERE reference = 'SWEEP-A-$rSfx'")->fetchColumn() === 1);
Reconcile::$fetch = static fn() => ['ok' => false, 'error' => 'timeout'];
$sw3 = Reconcile::sweep();
ck('reconcile: a sweep Paystack does not answer says so, and records nothing', !$sw3['ok'] && $sw3['error'] === 'timeout' && $sw3['new'] === 0);
$pagesSeen = 0;
Reconcile::$fetch = static function ($f, $t, int $p) use (&$pagesSeen): array { $pagesSeen = $p; return ['ok' => true, 'pages' => 999, 'data' => []]; };
Reconcile::sweep();
ck('reconcile: the sweep stops at 50 pages', $pagesSeen === 50);
Reconcile::$fetch = null;

/* ── the webhook queues what it could not apply, and settles it later ──────── */
$whRef = 'WHQ-' . $rSfx;
PaymentWebhook::handle(['event' => 'charge.success', 'data' => ['reference' => $whRef, 'amount' => 13000, 'currency' => 'USD',
    'customer' => ['email' => 'bisi@ngvpay.test'], 'metadata' => ['ngv_member' => 801]]]);
$wh = $rp->query("SELECT kind, reason_code, reason, status FROM unapplied_money WHERE reference = '$whRef'")->fetch(PDO::FETCH_ASSOC);
ck('reconcile: a webhook charge in the wrong currency is queued with a plain reason',
   $wh && $wh['kind'] === PaymentWebhook::NGV && $wh['reason_code'] === 'currency' && str_contains($wh['reason'], 'naira') && $wh['status'] === 'open');
$whRef2 = 'WHQ2-' . $rSfx;
PaymentWebhook::handle(['event' => 'charge.success', 'data' => ['reference' => $whRef2, 'amount' => 500000, 'currency' => 'NGN',
    'customer' => ['email' => 'nobody@ngvpay.test'], 'metadata' => ['ngv_member' => 999999]]]);
ck('reconcile: a webhook charge for nobody is queued', Reconcile::known($whRef2) && $rp->query("SELECT status FROM unapplied_money WHERE reference = '$whRef2'")->fetchColumn() === 'open');
$rfQ = new ReflectionMethod(PaymentWebhook::class, 'queue');
$rfQ->setAccessible(true);
$rfQ->invoke(null, ['ok' => true], ['reference' => $whRef2], PaymentWebhook::NGV);
ck('reconcile: when the same charge later goes through, its item closes itself as applied',
   $rp->query("SELECT outcome FROM unapplied_money WHERE reference = '$whRef2'")->fetchColumn() === 'applied');
$rfQ->invoke(null, ['ok' => true, 'error' => 'short'], ['reference' => 'WHS-' . $rSfx, 'amount' => 100], 'renewal');
ck('reconcile: a short dues renewal is queued even though it was recorded',
   $rp->query("SELECT reason_code FROM unapplied_money WHERE reference = 'WHS-$rSfx'")->fetchColumn() === 'short');
$rfQ->invoke(null, ['ok' => false, 'error' => 'weird thing.'], ['reference' => 'WHW-' . $rSfx], 'lms');
ck('reconcile: an unlisted failure still gets a reason',
   $rp->query("SELECT reason FROM unapplied_money WHERE reference = 'WHW-$rSfx'")->fetchColumn() === 'Not applied: weird thing.');

/* ── the queue and Studio Today ────────────────────────────────────────────── */
$openIds = array_map(static fn($r) => (int) $r['id'], Reconcile::list('open'));
$qItems = array_map(static fn($r) => (int) $r['id'], QueueOwners::openItems('unapplied'));
sort($openIds); sort($qItems);
ck('reconcile: the unapplied queue holds exactly the open items', $openIds === $qItems && in_array($id3, $qItems, true) && !in_array($id1, $qItems, true));
ck('reconcile: the unapplied queue goes to the finance screen', (QueueOwners::QUEUES['unapplied']['go'] ?? '') === 'finance');
$tMoney = StudioToday::for('admin', ['money'], 'fin.' . $rSfx . '@x.test');
$tNone = StudioToday::for('admin', [], 'fin.' . $rSfx . '@x.test');
$hasRow = static function (array $t): bool { foreach ((array) ($t['items'] ?? []) as $r) if (is_array($r) && ($r['key'] ?? '') === 'unapplied') return true; return false; };
ck('reconcile: Studio Today shows unapplied money to the money trust only', $hasRow($tMoney) && !$hasRow($tNone));

/* ── NGV exports ───────────────────────────────────────────────────────────── */
ck('exports: cells that a spreadsheet would run are defused, numbers are not',
   NgvExports::cell('=HYPERLINK("x")') === '"\'=HYPERLINK(""x"")"' && NgvExports::cell('-5000') === '"-5000"' && NgvExports::cell('+234') === '"\'+234"' && NgvExports::cell('@a') === '"\'@a"' && NgvExports::cell('-x') === '"\'-x"' && NgvExports::cell('ok') === '"ok"');
ck('exports: a bad day falls back', NgvExports::day('2026-13-45', 'F') === 'F' && NgvExports::day('2026-02-03', 'F') === '2026-02-03' && NgvExports::day('x', 'F') === 'F');

$em = 770000 + random_int(1, 9999);
$rn->prepare("INSERT INTO ngv_participants (member_id, name, email, cohort, status, start_date, created_at, updated_at) VALUES (?, '=cmd Bad', ?, 'C1', 'active', '2019-01-01', '2019-01-01', '2019-01-01')")->execute([$em, 'exp' . $rSfx . '@x.test']);
$rn->prepare("INSERT INTO ngv_charges (member_id, kind, amount, period, reason, note, created_at) VALUES (?, 'commitment', 5000, '2019-03', '', 'March', '2019-03-02 09:00:00')")->execute([$em]);
$rn->prepare("INSERT INTO ngv_charges (member_id, kind, amount, period, reason, note, voided, void_reason, created_at) VALUES (?, 'fine', 500, '2019-03-04', 'late', 'gate', 1, 'register fixed', '2019-03-04 09:00:00')")->execute([$em]);
$rn->prepare("INSERT INTO ngv_payments (member_id, kind, amount, method, reference, credit_kind, created_at) VALUES (?, 'commitment', 3000, 'paystack', 'EXP-$rSfx', 'payment', '2019-03-03 09:00:00')")->execute([$em]);
$rn->prepare("INSERT INTO ngv_payments (member_id, kind, amount, method, credit_kind, note, created_at) VALUES (?, 'commitment', 2000, 'office', 'waiver', 'hardship', '2019-03-05 09:00:00')")->execute([$em]);
$rn->prepare("INSERT INTO ngv_charges (member_id, kind, amount, period, created_at) VALUES (?, 'commitment', 5000, '2019-05', '2019-05-02 09:00:00')")->execute([$em]);
$led = NgvExports::ledger('2019-03-01', '2019-03-31');
$lines = array_values(array_filter(explode("\r\n", $led)));
ck('exports: the ledger has a header and every charge and credit in range, oldest first',
   count($lines) === 5 && str_starts_with($lines[0], '"when_utc","type"') && str_contains($lines[1], '"charge"') && str_contains($lines[2], '"payment"') && str_contains($lines[4], '"waiver"'));
ck('exports: credits are negative, voided rows are marked with their reason, names are defused',
   str_contains($lines[2], '"-3000"') && str_contains($lines[2], '"EXP-' . $rSfx . '"') && str_contains($lines[3], '"yes","register fixed"') && str_contains($lines[3], '"late: gate"') && str_contains($lines[1], '"\'=cmd Bad"'));
ck('exports: out-of-range rows stay out', !str_contains($led, '2019-05'));

GateAttendance::ensure();
$rp->prepare('DELETE FROM gate_attendance WHERE member_id = ?')->execute([$em]);
foreach ([['2019-03-04', 'present'], ['2019-03-05', 'late'], ['2019-03-06', 'absent'], ['2019-03-07', 'excused'], ['2019-03-08', 'excused'], ['2019-03-09', 'holiday']] as [$d, $s]) {
    $rp->prepare('INSERT INTO gate_attendance (member_id, day, status) VALUES (?, ?, ?)')->execute([$em, $d, $s]);
}
$rp->prepare("INSERT INTO gate_attendance (member_id, day, status) VALUES (?, '2019-03-04', 'present')")->execute([$em + 1000000]);  // not a vanguard
$att = NgvExports::attendance('2019-03-01', '2019-03-31');
ck('exports: the register has one row per day per vanguard, and no one else',
   count(array_filter(explode("\r\n", $att))) === 7 && !str_contains($att, (string) ($em + 1000000)));
$sum = array_values(array_filter(explode("\r\n", NgvExports::attendance('2019-03-01', '2019-03-31', true))));
ck('exports: the summary counts each status, and excused days are not counted against anybody',
   count($sum) === 2 && str_contains($sum[1], '"1","1","1","2","1","66.7"'));
$sumNone = NgvExports::attendance('2019-03-07', '2019-03-08', true);
ck('exports: a person with only excused days has no rate rather than 0%', str_ends_with(trim($sumNone), '"2","0",""'));

/* ── report packs: periods ─────────────────────────────────────────────────── */
ck('packs: month and quarter ranges', ReportPacks::range('2026-02') === ['2026-02-01', '2026-02-28'] && ReportPacks::range('2024-02') === ['2024-02-01', '2024-02-29']
   && ReportPacks::range('2026-Q4') === ['2026-10-01', '2026-12-31'] && ReportPacks::range('2026-Q1') === ['2026-01-01', '2026-03-31'] && ReportPacks::range('2026-13') === null && ReportPacks::range('2026-Q5') === null);
$jan = strtotime('2027-01-10 UTC'); $may = strtotime('2026-05-01 UTC'); $apr = strtotime('2026-04-01 UTC'); $mar = strtotime('2026-03-31 UTC');
ck('packs: the period just ended', ReportPacks::lastPeriod('finance', $jan) === '2026-12' && ReportPacks::lastPeriod('finance', $may) === '2026-04'
   && ReportPacks::lastPeriod('board', $jan) === '2026-Q4' && ReportPacks::lastPeriod('board', $apr) === '2026-Q1' && ReportPacks::lastPeriod('board', $mar) === '2025-Q4');
ck('packs: the period before', ReportPacks::previous('2026-Q1') === '2025-Q4' && ReportPacks::previous('2026-Q3') === '2026-Q2' && ReportPacks::previous('2026-01') === '2025-12' && ReportPacks::previous('2026-10') === '2026-09');

/* ── figures ───────────────────────────────────────────────────────────────── */
$rp->prepare("INSERT INTO payments (reference, user_id, kind, amount_kobo, status, paid_at) VALUES (?, $rUid, 'membership', 1000000, 'paid', '2019-03-10 10:00:00')")->execute(['FIG-D-' . $rSfx]);
$rp->prepare("INSERT INTO payments (reference, user_id, kind, amount_kobo, status, paid_at) VALUES (?, $rUid, 'course', 250000, 'paid', '2019-03-11 10:00:00')")->execute(['FIG-C-' . $rSfx]);
$rp->prepare("INSERT INTO payments (reference, user_id, kind, amount_kobo, status, paid_at) VALUES (?, $rUid, 'course', 999900, 'pending', '2019-03-11 10:00:00')")->execute(['FIG-P-' . $rSfx]);
$rp->prepare("INSERT INTO payments (reference, user_id, kind, amount_kobo, status, paid_at) VALUES (?, $rUid, 'membership', 777700, 'failed', '2019-03-12 10:00:00')")->execute(['FIG-F-' . $rSfx]);
$fg = ReportPacks::figures('2019-03-01', '2019-03-31');
$F = $fg['figures'];
ck('packs: money in is counted from paid payments only', $F['in_dues']['value'] === 10000 && $F['in_courses']['value'] === 2500);
ck('packs: NGV fees count payments, not waivers', $F['in_ngv']['value'] === 3000 && $F['ngv_waived']['value'] === 2000);
ck('packs: the total adds the sources', $F['in_total']['value'] == 10000 + 2500 + $F['in_gifts']['value'] + 3000);
ck('packs: NGV charges leave out voided ones; voids in the period are counted', $F['ngv_charged']['value'] === 5000 && $F['ngv_fines']['value'] === 0);
ck('packs: a finance pack has no board figures', !isset($F['members_active']) && !isset($F['att_rate']) && $fg['uncounted'] === []);
$fb = ReportPacks::figures('2019-03-01', '2019-03-31', true);
ck('packs: a board pack adds people, attendance, conduct and operations', isset($fb['figures']['members_active'], $fb['figures']['att_rate'], $fb['figures']['cases_opened'], $fb['figures']['audit_ok'], $fb['figures']['queues_late']));
$rp->exec('ALTER TABLE unapplied_money RENAME TO unapplied_money_x');
$fx = ReportPacks::figures('2019-03-01', '2019-03-31');
$rp->exec('ALTER TABLE unapplied_money_x RENAME TO unapplied_money');
ck('packs: a figure that cannot be counted is listed as not counted, never shown as zero',
   !isset($fx['figures']['unapplied_new']) && in_array('Charges not applied, found in the period', $fx['uncounted'], true) && isset($fx['figures']['in_dues']));

/* ── make / remake / compare ───────────────────────────────────────────────── */
ck('packs: the kind and period are checked', empty(ReportPacks::make('weekly', '2019-03')['ok']) && empty(ReportPacks::make('board', '2019-03')['ok'])
   && empty(ReportPacks::make('finance', '2019-Q1')['ok']) && empty(ReportPacks::make('finance', '2099-01')['ok']));
$m1 = ReportPacks::make('finance', '2019-03', 'fin@x.test');
$g1 = ReportPacks::get('finance', '2019-03');
ck('packs: a pack is made, kept and audited', !empty($m1['ok']) && !$m1['remade'] && $g1['versions'] === 1 && $g1['made_by'] === 'fin@x.test' && $g1['complete'] === true && $g1['figures']['in_dues']['value'] === 10000
   && $rAudits('pack_made', 'finance:2019-03') === 1);
$m2 = ReportPacks::make('finance', '2019-03', 'other@x.test');
ck('packs: remaking keeps one pack and counts versions', $m2['remade'] && $m2['id'] === $m1['id'] && ReportPacks::get('finance', '2019-03')['versions'] === 2 && $rAudits('pack_remade', 'finance:2019-03') === 1);
$mb = ReportPacks::make('board', '2019-Q2', 'b@x.test');
ck('packs: a board pack compares with the quarter before', ($mb['pack']['compare']['period'] ?? '') === '2019-Q1' && $mb['pack']['compare']['figures']['in_dues']['value'] === 10000 && $mb['pack']['figures']['in_dues']['value'] === 0);
ck('packs: list shows what was made', count(ReportPacks::list()) === 2);

/* ── csv / html ────────────────────────────────────────────────────────────── */
$bp = ReportPacks::get('board', '2019-Q2');
$bp['uncounted'] = ['<b>Gifts</b>'];
$csv = ReportPacks::csv($bp);
ck('packs: the CSV has both periods and lists what was not counted', str_starts_with($csv, '"group","figure","unit","2019-Q2","2019-Q1"') && str_contains($csv, '"Not counted","<b>Gifts</b>"')
   && str_contains($csv, '"Dues paid","₦","0","10000"'));
$bp['figures']['in_dues']['label'] = '<script>alert(1)</script>';
$html = ReportPacks::html($bp);
ck('packs: the printable page escapes everything', !str_contains($html, '<script>') && str_contains($html, '&lt;script&gt;') && !str_contains($html, '<b>Gifts') && str_contains($html, '2019-Q1'));
ck('packs: figures show with their unit', ReportPacks::show(['value' => 1500, 'unit' => '₦']) === '₦1,500' && ReportPacks::show(['value' => 12.5, 'unit' => '₦']) === '₦12.50' && ReportPacks::show(['value' => 66.7, 'unit' => '%']) === '66.7%' && ReportPacks::show(['value' => 1200, 'unit' => '']) === '1,200');

/* ── due ───────────────────────────────────────────────────────────────────── */
$rp->exec('DELETE FROM report_packs');
$boss = 'pk.boss.' . $rSfx . '@x.test';
$rp->prepare("INSERT INTO lms_users (name, email, password_hash, role, status) VALUES ('Boss', ?, 'x', 'superadmin', 'active')")->execute([$boss]);
$bossId = (int) $rp->lastInsertId();
$moneyEm = 'pk.money.' . $rSfx . '@afrovanguard.org.ng';
AdminRoles::add($moneyEm, 'admin', 'test');
AdminRoles::setCaps($moneyEm, ['money']);
$rp->prepare("INSERT INTO lms_users (name, email, password_hash, role, status) VALUES ('Money', ?, 'x', 'admin', 'active')")->execute([$moneyEm]);
$moneyId = (int) $rp->lastInsertId();
$plainEm = 'pk.plain.' . $rSfx . '@afrovanguard.org.ng';
AdminRoles::add($plainEm, 'admin', 'test');
$rp->prepare("INSERT INTO lms_users (name, email, password_hash, role, status) VALUES ('Plain', ?, 'x', 'admin', 'active')")->execute([$plainEm]);
$plainId = (int) $rp->lastInsertId();
$bells = static function (int $uid) use ($rp): int { $st = $rp->prepare("SELECT COUNT(*) FROM user_notifications WHERE user_id = ? AND title LIKE '%for 2026-%is ready'"); $st->execute([$uid]); return (int) $st->fetchColumn(); };
$due = ReportPacks::due(strtotime('2026-10-03 UTC'));
ck('packs: the cron makes last month\'s and last quarter\'s packs', $due === ['finance:2026-09', 'board:2026-Q3'] && ReportPacks::get('board', '2026-Q3') !== null);
ck('packs: the Super Admins and the money trust are told, nobody else', $bells($bossId) === 2 && $bells($moneyId) === 2 && $bells($plainId) === 0);
ck('packs: the notice carries the headline figures', str_contains((string) $rp->query("SELECT body FROM user_notifications WHERE user_id = $bossId AND title LIKE 'Finance pack%' ORDER BY id DESC LIMIT 1")->fetchColumn(), 'Money in, all sources'));
ck('packs: the cron makes each pack once', ReportPacks::due(strtotime('2026-10-04 UTC')) === [] && ReportPacks::get('finance', '2026-09')['versions'] === 1 && $bells($bossId) === 2);

/* ── the API and the screen ────────────────────────────────────────────────── */
$api = (string) file_get_contents(AV_ROOT . '/admin/api.php');
$moneyList = preg_match('/\$moneyOnly\s*=\s*\[(.*?)\];/s', $api, $mm) ? $mm[1] : '';
$mgmtList = preg_match('/\$managementOnly\s*=\s*\[(.*?)\];/s', $api, $mg) ? $mg[1] : '';
$allFin = true;
foreach (['fin_overview', 'fin_resolve', 'fin_sweep', 'fin_pack_make', 'fin_pack'] as $a) $allFin = $allFin && str_contains($moneyList, "'$a'") && str_contains($mgmtList, "'$a'");
ck('api: every finance action needs the money trust and management', $allFin);
ck('api: NGV exports are management-only and not open to every money holder', str_contains($mgmtList, "'ngv_export'") && !str_contains($moneyList, "'ngv_export'"));
ck('api: NGV exports check the trust the file needs and are audited', str_contains($api, 'NgvExports::KINDS') && preg_match("/'ngv_export'.*?AdminAudit::log/s", $api) === 1);
$js = (string) file_get_contents(AV_ROOT . '/admin/app.js');
ck('ui: the finance screen is registered and loads', str_contains($js, "finance: \$('#financeView')") && str_contains($js, 'loadFinance()')
   && (isset(StudioSections::all()['finance']) || in_array('finance', array_column(StudioSections::all(), 'id'), true)));
