<?php
/**
 * academy/ngv/attendance.php — NextGen Vanguard attendance, for staff.
 *
 * The day's register as the CACENTRE gate reported it (lib/GateAttendance),
 * every active participant not in yet, the excuses waiting on a decision,
 * and member ID cards. It replaces the admin screens of the two Apps Script
 * attendance systems, and unlike them it is behind the admin sign-in.
 *
 * Nothing here takes a passage: arrivals only ever come from the gate,
 * signed. What staff do here is decide — excuse a day, answer a request,
 * give a member their card — and every one of those lands on the audit
 * trail. Fines are the NGV ledger's, on the Fines page (fines.php).
 *
 * Admin-gated exactly like members.php. JSON actions POST to this same URL,
 * guarded by admin + same-origin + CSRF.
 */
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/lib/bootstrap.php';

$role    = function_exists('av_admin_role') ? av_admin_role() : '';
/* Money and the roster: fees, payments, waivers, fines, enrolment, cards.
   Administrators only, as admin/api.php keeps offline payments ("they move
   money"). `editor` is a content role and used to pass this page's check. */
$isAdmin = NgvAccess::canView();   // admins, Super Admins and the read-only auditor; each action asks for its own trust
$by      = (int) (LmsAuth::user()['id'] ?? 0);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!$isAdmin) json_out(['ok' => false, 'error' => 'Admin sign-in required.'], 403);
    require_same_origin();
    av_named_staff_required();
    av_csrf_require();
    /* Which NGV trust this action needs (lib/NgvAccess). Multipart actions name themselves in $_POST. */
    if (isset($_POST['action'])) NgvAccess::require('attendance', (string) $_POST['action']);
    $in  = json_decode((string) file_get_contents('php://input'), true);
    if (!is_array($in)) $in = [];
    $act = (string) ($in['action'] ?? '');
    NgvAccess::require('attendance', $act);
    /* An officer's look at a card photo (lib/CardPhoto): a vanguard's own face, clear, fit for the card. */
    if ($act === 'photo_ok') json_out(CardPhoto::confirm((int) ($in['member_id'] ?? 0), function_exists('av_admin_actor') ? (string) av_admin_actor() : 'staff'));
    if ($act === 'photo_reject') json_out(CardPhoto::reject((int) ($in['member_id'] ?? 0), (string) ($in['reason'] ?? ''), function_exists('av_admin_actor') ? (string) av_admin_actor() : 'staff'));
    if ($act === 'excuse_day') json_out(GateAttendance::excuseDay((int) ($in['member_id'] ?? 0), (string) ($in['day'] ?? ''), (string) ($in['why'] ?? ''), $by));
    if ($act === 'held') json_out(GateAttendance::decideHeldDay((string) ($in['day'] ?? ''), (string) ($in['how'] ?? ''), (string) ($in['note'] ?? ''), $by));
    if ($act === 'decide') json_out(GateAttendance::decideExcuse((int) ($in['id'] ?? 0), !empty($in['approve']), (string) ($in['outcome'] ?? ''), $by,
                                                              (string) ($in['terms'] ?? ''), (string) ($in['terms_note'] ?? '')));
    if ($act === 'card' || $act === 'withdraw' || $act === 'probation' || $act === 'lift' || $act === 'birthday' || $act === 'correct') {
        $who = trim((string) ($in['member'] ?? ''));
        $st = Database::pdo()->prepare(ctype_digit($who) ? 'SELECT id FROM lms_users WHERE id = ?' : 'SELECT id FROM lms_users WHERE email = ?');
        $st->execute([ctype_digit($who) ? (int) $who : strtolower($who)]);
        $mid = (int) ($st->fetchColumn() ?: 0);
        if ($mid <= 0) json_out(['ok' => false, 'error' => 'No member with that email or number.'], 404);
        if ($act === 'card') json_out(GateAttendance::assignCard($mid, (string) ($in['code'] ?? ''), $by));
        /* Probation is proposed here and decided by the compliance committee
           after the member has had notice (docs/enforcement.md, phase 2). */
        if ($act === 'probation') {
            if ($mid === $by && !AdminRoles::solo($by)) json_out(['ok' => false, 'code' => 'own_record', 'error' => 'This is about you, so somebody else must raise it.'], 403);
            $until = (string) ($in['until'] ?? '');
            if ($until !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $until)) json_out(['ok' => false, 'error' => 'Give the end date as YYYY-MM-DD.'], 422);
            $r = Sanctions::propose('probation', $mid, (string) ($in['reason'] ?? ''), $by, ['payload' => ['until' => $until], 'source' => 'probation:' . $mid]);
            json_out($r + (!empty($r['ok']) ? ['proposed' => true] : []), empty($r['ok']) ? 422 : 200);
        }
        if ($act === 'lift') json_out(GateAttendance::liftProbation($mid, $by));
        /* A wrong mark corrected takes every fine it caused with it (phase 3). */
        if ($act === 'correct') {
            $r = GateAttendance::correctDay($mid, (string) ($in['day'] ?? ''), (string) ($in['to'] ?? ''), (string) ($in['why'] ?? ''), $by);
            json_out($r, empty($r['ok']) ? 422 : 200);
        }
        if ($act === 'birthday') {
            $r = Birthdays::set($mid, (string) ($in['birthday'] ?? ''));
            if ($r['ok'] && class_exists('AdminAudit')) AdminAudit::log('attendance', 'member.birthday', 'member:' . $mid, 'Birthday set by staff');
            json_out($r);
        }
        /* A lost phone: every pass issued so far stops at the gate. Their next
           visit to /gate-pass makes a good one. */
        $r = GatePass::revoke($mid);
        if (!empty($r['ok']) && class_exists('AdminAudit')) AdminAudit::log('attendance', 'gate.revoke', 'member:' . $mid, 'Gate passes withdrawn');
        json_out($r);
    }
    json_out(['ok' => false, 'error' => 'Unknown action.'], 400);
}

$today = function_exists('av_today_tz') ? av_today_tz() : date('Y-m-d');
$day   = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_GET['day'] ?? '')) ? (string) $_GET['day'] : $today;
$reg   = $isAdmin ? GateAttendance::register($day) : null;
$asks  = $isAdmin ? GateAttendance::pendingExcuses() : [];
$held  = $isAdmin ? GateAttendance::heldDays() : [];
$board = $isAdmin ? GateAttendance::leaderboard(substr($day, 0, 7)) : [];
$csrf  = av_csrf_token();
$e     = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
$hm    = static function (string $iso): string {
    if ($iso === '' || ($t = strtotime($iso)) === false) return '';
    try { return (new DateTime('@' . $t))->setTimezone(new DateTimeZone(defined('AV_TZ') ? AV_TZ : 'Africa/Lagos'))->format('H:i'); }
    catch (Throwable $x) { return gmdate('H:i', $t); }
};
$label = ['present' => 'On time', 'late' => 'Late', 'absent' => 'Absent', 'excused' => 'Excused'];
$prev  = date('Y-m-d', strtotime($day . ' -1 day'));
$next  = date('Y-m-d', strtotime($day . ' +1 day'));
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Attendance · NGV staff</title>
  <link href="<?= e(av_asset('/assets/site/fonts.css')) ?>" rel="stylesheet" />
<style>
:root{--red:#e4162b;--orange:#ff6a1a;--gold:#ffb703;--ink:#15120e;--line:#e7e9ee;--muted:#5f6874;--bg:#f5f6f8;--card:#fff;
  --green:#137a3a;--green-bg:#e6f7ec;--amber:#9a5b00;--amber-bg:#fffaf0;--danger:#c0322b;--danger-bg:#fdecec;--r:14px}
*{box-sizing:border-box}
body{margin:0;font-family:'Source Sans 3',system-ui,sans-serif;background:var(--bg);color:var(--ink);line-height:1.5}
a{color:var(--red)}
h1,h2{margin:0;font-weight:800;letter-spacing:-.01em}
:focus-visible{outline:3px solid var(--orange);outline-offset:2px}
.top{position:sticky;top:0;z-index:20;background:rgba(21,18,14,.97);color:#fff;display:flex;gap:12px;align-items:center;padding:10px 20px;flex-wrap:wrap}
.top h1{font-size:.95rem}.top h1 b{color:var(--gold)}.top h1 span{font-weight:600;color:rgba(255,255,255,.7)}
.top .sp{flex:1}.top a{color:rgba(255,255,255,.85);text-decoration:none;font-weight:600;font-size:.86rem}
.msg{font-size:.85rem;font-weight:700}
.wrap{max-width:1100px;margin:22px auto 56px;padding:0 16px;display:flex;flex-direction:column;gap:18px}
.gatebox{max-width:520px;margin:12vh auto;background:#fff;border:1px solid var(--line);border-radius:18px;padding:36px;text-align:center}
.card{background:var(--card);border:1px solid var(--line);border-radius:var(--r);overflow:hidden}
.card>header{padding:13px 18px;border-bottom:1px solid var(--line);display:flex;gap:10px;align-items:center;flex-wrap:wrap}
.card>header h2{font-size:1rem}.card>header .sp{flex:1}
.card>.body{padding:14px 18px 18px}
.stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:12px}
.stat{background:#fff;border:1px solid var(--line);border-radius:var(--r);padding:12px 16px}
.stat .k{font-size:.75rem;color:var(--muted);font-weight:700;text-transform:uppercase;letter-spacing:.04em}
.stat .v{font-size:1.6rem;font-weight:800;font-variant-numeric:tabular-nums}
table{width:100%;border-collapse:collapse;font-size:.9rem}
th,td{text-align:left;padding:.5rem .6rem;border-top:1px solid var(--line);vertical-align:top}
th{font-size:.75rem;color:var(--muted);text-transform:uppercase;letter-spacing:.04em;border-top:0}
td.num{font-variant-numeric:tabular-nums}
.pill{display:inline-block;border-radius:999px;padding:.05rem .55rem;font-size:.78rem;font-weight:700}
.p-present{background:var(--green-bg);color:var(--green)}.p-late{background:var(--amber-bg);color:var(--amber)}
.p-absent{background:var(--danger-bg);color:var(--danger)}.p-excused{background:#eef0f3;color:var(--muted)}
.btn{font:inherit;font-size:.82rem;font-weight:700;border:1px solid var(--line);background:#fff;border-radius:9px;padding:.35rem .7rem;cursor:pointer}
.btn.primary{background:var(--ink);color:#fff;border-color:var(--ink)}
.row{display:flex;gap:8px;flex-wrap:wrap;align-items:end}
.row label{font-size:.8rem;font-weight:700;color:var(--muted);display:flex;flex-direction:column;gap:4px}
input{font:inherit;padding:.45rem .6rem;border:1px solid var(--line);border-radius:9px}
.sub{color:var(--muted);font-size:.84rem}
.note{background:var(--amber-bg);border:1px solid #f2c98a;border-radius:12px;padding:.7rem .9rem;font-size:.9rem;margin:0}
.scroll{overflow-x:auto}
</style>
<?php require __DIR__ . '/_in-studio.php'; /* opened inside the Studio: drop the second navigation */ ?>
  <?php if (class_exists('UploadLimit')): ?><meta name="av-upload-max" content="<?= (int) UploadLimit::maxBytes() ?>"><?php endif; ?>
  <script src="/assets/site/busy.js?v=<?= (int) @filemtime(__DIR__ . '/../../assets/site/busy.js') ?>" defer></script>
</head>
<body>
<?php if (!$isAdmin): ?>
  <div class="gatebox">
    <h1>Admin sign-in required</h1>
    <p>This page shows NextGen Vanguard attendance at the CACENTRE gate. Sign in to the Studio, then come back.</p>
    <p><a href="/admin/">Sign in to the Studio →</a></p>
  </div>
<?php else: $c = $reg['counts']; ?>
<header class="top">
  <h1><b>NextGen Vanguard</b> <span>· attendance</span></h1>
  <span class="sp"></span>
  <a href="/academy/ngv/members.php">Vanguards</a>
  <a href="/academy/ngv/fines.php">Fines</a>
  <a href="/academy/ngv/books.php">Book list</a>
  <a href="/academy/ngv/courses.php">Course list</a>
  <a href="/admin/#rules">Rules (Studio)</a>
  <span class="msg" id="msg" role="status" aria-live="polite"></span>
</header>
<main class="wrap">
  <?php if (!GatePass::ready()): ?><p class="note">The CACENTRE gate is not connected: GATE_PASS_SECRET is not set, so no passes are issued and nothing is reported here.</p><?php endif; ?>
  <?php if (!GateAttendance::marksAbsent()): ?><p class="note">Absences are not being marked — turn on <b>Mark absences</b> under Attendance in the Studio rules. Until then this page shows who came, and attendance rates count only those days.</p><?php endif; ?>

  <form class="row" method="get" aria-label="Choose a day">
    <a class="btn" href="?day=<?= $e($prev) ?>" aria-label="Previous day">‹</a>
    <label>Day <input type="date" name="day" value="<?= $e($day) ?>"></label>
    <button class="btn" type="submit">Show this day</button>
    <a class="btn" href="?day=<?= $e($next) ?>" aria-label="Next day">›</a>
    <?php if ($day !== $today): ?><a class="btn" href="?">Today</a><?php endif; ?>
    <span class="sub"><?= $e(date('l j F Y', strtotime($day . 'T12:00:00'))) ?><?= $reg['programme_day'] ? '' : ' · not a programme day' ?></span>
  </form>

  <section class="stats" aria-label="The day at a glance">
    <div class="stat"><div class="k">On time</div><div class="v"><?= (int) $c['present'] ?></div></div>
    <div class="stat"><div class="k">Late</div><div class="v"><?= (int) $c['late'] ?></div></div>
    <div class="stat"><div class="k">Absent</div><div class="v"><?= (int) $c['absent'] ?></div></div>
    <div class="stat"><div class="k">Excused</div><div class="v"><?= (int) $c['excused'] ?></div></div>
    <div class="stat"><div class="k">Not in<?= $day === $today ? ' yet' : '' ?></div><div class="v"><?= count($reg['not_in']) ?></div><?php if ($reg['not_in']): ?><a href="#h-not">See who</a><?php endif; ?></div>
  </section>

  <?php $cel = $isAdmin && class_exists('Milestones') ? Milestones::upcomingForStaff(7) : []; if ($cel): ?>
  <section class="card" aria-labelledby="h-cel">
    <header><h2 id="h-cel">Celebrations this week</h2><span class="sp"></span><span class="sub">birthdays and programme milestones in the next 7 days — say something on the day</span></header>
    <div class="body scroll"><table>
      <thead><tr><th>Day</th><th>Who</th><th>What</th></tr></thead>
      <tbody>
      <?php foreach (array_slice($cel, 0, 60) as $cx): ?>
        <tr><td class="num"><?= $e(date('D j M', (int) strtotime($cx['on'] . ' 12:00:00'))) ?></td><td><?= $e($cx['name'] !== '' ? $cx['name'] : '#' . $cx['uid']) ?></td><td><?= $e($cx['emoji'] . ' ' . $cx['what']) ?></td></tr>
      <?php endforeach; ?>
      </tbody></table></div>
  </section>
  <?php endif; ?>
  <?php if ($held): ?>
  <section class="card" aria-labelledby="h-held">
    <header><h2 id="h-held">Days held: the gate may have failed</h2><span class="sp"></span><span class="sub"><?= count($held) ?> waiting</span></header>
    <p class="sub">Almost nobody came through the gate on these days, so nobody has been marked absent or fined. Count a day if the gate worked; close it if it did not.</p>
    <div class="body scroll"><table><thead><tr><th scope="col">Day</th><th scope="col">Came through</th><th scope="col">Decide</th></tr></thead><tbody>
      <?php foreach ($held as $hd): ?>
      <tr><td><?= $e(date('D j M Y', strtotime((string) $hd['day'] . 'T12:00:00'))) ?></td>
          <td><?= (int) $hd['seen'] ?> of <?= (int) $hd['expected'] ?></td>
          <td><button class="btn" type="button" data-held="<?= $e((string) $hd['day']) ?>" data-how="count">Count it</button>
              <button class="btn" type="button" data-held="<?= $e((string) $hd['day']) ?>" data-how="close">Close it</button></td></tr>
      <?php endforeach; ?>
    </tbody></table></div>
  </section>
  <?php endif; ?>
  <?php if ($asks): ?>
  <section class="card" aria-labelledby="h-asks">
    <header><h2 id="h-asks">Asked to be excused</h2><span class="sp"></span><span class="sub"><?= count($asks) ?> waiting</span></header>
    <div class="body scroll"><table>
      <thead><tr><th>Member</th><th>Away</th><th>Days</th><th>Kind</th><th>Why</th><th>Terms if approved</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($asks as $a):
          /* What each set of terms would do to their programme end, so the
             terms are agreed knowing the effect (NgvClock::preview). */
          $np = (int) $a['days'] > 1 ? NgvMember::participant((int) $a['member_id']) : null;
          $pv = $np ? NgvClock::preview($np, $a) : null;
          $lk = NgvClock::kindOf($a); ?>
        <tr><td><?= $e((string) ($a['name'] ?? ('#' . $a['member_id']))) ?></td><td class="num"><?= $e((string) $a['from']) ?><?= (string) $a['to'] !== (string) $a['from'] ? ' – ' . $e((string) $a['to']) : '' ?></td><td class="num"><?= (int) $a['days'] ?></td>
            <td><?= $e(NgvClock::LEAVE_KINDS[$lk]['label']) ?><?= (string) ($a['institution'] ?? '') !== '' ? '<br><span class="sub">' . $e((string) $a['institution']) . '</span>' : '' ?><?= (string) ($a['evidence'] ?? '') !== '' ? '<br><span class="sub">Proof: ' . $e((string) $a['evidence']) . '</span>' : (NgvClock::LEAVE_KINDS[$lk]['evidence'] !== '' ? '<br><span class="sub">Ask for: ' . $e(NgvClock::LEAVE_KINDS[$lk]['evidence']) . '</span>' : '') ?></td>
            <td><?= $e((string) $a['reason']) ?></td>
            <td><?php if ($pv): ?><select data-terms="<?= (int) $a['id'] ?>" aria-label="Terms">
              <?php foreach (NgvClock::TERMS as $tk => $tl): $t = $pv['terms'][$tk]; ?><option value="<?= $e($tk) ?>"><?= $e($tl) ?> — <?= (int) $t['counted'] ?> count, +<?= (int) $t['added'] ?> days, ends <?= $e($t['end']) ?></option><?php endforeach; ?>
            </select><br><span class="sub">Ends <?= $e($pv['before']) ?> now</span><?php else: ?><span class="sub">—</span><?php endif; ?></td>
            <td><button class="btn primary" data-decide="<?= (int) $a['id'] ?>" data-approve="1">Excuse the days asked</button> <button class="btn" data-decide="<?= (int) $a['id'] ?>" data-approve="0">Decline request</button></td></tr>
      <?php endforeach; ?>
      </tbody></table></div>
  </section>
  <?php endif; ?>

  <section class="card" aria-labelledby="h-reg">
    <header><h2 id="h-reg">Through the gate</h2><span class="sp"></span><span class="sub"><?= count($reg['rows']) ?> recorded</span></header>
    <div class="body scroll">
    <?php if (!$reg['rows']): ?><p class="sub">Nobody recorded for this day.</p><?php else: ?>
    <table>
      <thead><tr><th>Member</th><th>Status</th><th>In</th><th>Out</th><th>Where</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($reg['rows'] as $r): $s = (string) $r['status']; ?>
        <tr><td><?= $e((string) ($r['name'] ?? ('#' . $r['member_id']))) ?></td>
            <td><span class="pill p-<?= $e($s) ?>"><?= $e($label[$s] ?? $s) ?><?= $s === 'late' ? ' · ' . (int) $r['late_minutes'] . ' min' : '' ?></span><?= (int) $r['fine_id'] > 0 ? ' <span class="sub">fined</span>' : '' ?><?= GateAttendance::expected((int) $r['member_id']) && GateAttendance::onProbation((int) $r['member_id'], $day) ? ' <span class="sub">probation</span>' : '' ?></td>
            <td class="num"><?= $e($hm((string) $r['in_at'])) ?></td><td class="num"><?= $e($hm((string) $r['out_at'])) ?></td>
            <td class="sub"><?= $e(trim((string) $r['centre'] . ((string) $r['method'] !== '' ? ' · ' . $r['method'] : ''), ' ·')) ?></td>
            <td><?php if ($s === 'absent'): ?><button class="btn" data-excuse="<?= (int) $r['member_id'] ?>">Excuse this absence</button><?php endif; ?></td></tr>
      <?php endforeach; ?>
      </tbody></table>
    <?php endif; ?>
    </div>
  </section>

  <?php if ($reg['not_in']): ?>
  <section class="card" aria-labelledby="h-not">
    <header><h2 id="h-not">Active participants not in<?= $day === $today ? ' yet' : '' ?></h2></header>
    <div class="body scroll"><table><tbody>
      <?php foreach ($reg['not_in'] as $p): ?>
        <tr><td><?= $e($p['name'] !== '' ? $p['name'] : '#' . $p['member_id']) ?></td><td style="text-align:right"><button class="btn" data-excuse="<?= (int) $p['member_id'] ?>">Excuse this day</button></td></tr>
      <?php endforeach; ?>
    </tbody></table></div>
  </section>
  <?php endif; ?>

  <?php if ($board): ?>
  <section class="card" aria-labelledby="h-board">
    <header><h2 id="h-board">Points this month</h2><span class="sp"></span><span class="sub"><?= $e(date('F Y', strtotime(substr($day, 0, 7) . '-01'))) ?></span></header>
    <div class="body scroll"><table><tbody>
      <?php foreach ($board as $i => $b): ?>
        <tr><td class="num" style="width:2.5rem"><?= $i + 1 ?></td><td><?= $e((string) ($b['name'] ?? ('#' . $b['member_id']))) ?></td><td class="num" style="text-align:right"><?= number_format((int) $b['points']) ?></td></tr>
      <?php endforeach; ?>
    </tbody></table></div>
  </section>
  <?php endif; ?>

  <section class="card" aria-labelledby="h-prob">
    <header><h2 id="h-prob">Probation</h2></header>
    <div class="body">
      <p class="sub" style="margin-top:0">Members at level<?= count(GateAttendance::probationLevels()) === 1 ? '' : 's' ?> <b><?= $e(implode(', ', GateAttendance::probationLevels()) ?: 'none') ?></b> are on probation by the rules<?= GateAttendance::lateFineProbation() > 0 ? '; a late arrival on probation is fined ₦' . number_format(GateAttendance::lateFineProbation()) : '; no probation fine is set' ?>. Propose probation for somebody by name here, with what was seen. They are told and can answer; the compliance committee decides.</p>
      <div class="row">
        <label>Member (email or number) <input id="p_member" autocomplete="off"></label>
        <label>Until (optional) <input id="p_until" type="date"></label>
        <label style="flex:1;min-width:14rem">Why <input id="p_reason" autocomplete="off"></label>
        <button class="btn primary" id="p_go" type="button">Propose probation</button>
        <button class="btn" id="p_lift" type="button">Lift probation</button>
      </div>
      <p class="sub" id="p_out" role="status"></p>
    </div>
  </section>

  <section class="card" aria-labelledby="h-fix">
    <header><h2 id="h-fix">Correct a mark</h2></header>
    <div class="body">
      <p class="sub" style="margin-top:0">When a day was marked wrongly — the scanner missed them, or they were late for a reason the office accepts — correct it here. Every fine that came from that day goes with it: lateness, absence and the card left at home. Say why; it stays on the record.</p>
      <div class="row">
        <label>Member (email or number) <input id="x_member" autocomplete="off"></label>
        <label>Day <input id="x_day" type="date" value="<?= $e($day) ?>"></label>
        <label>Should be <select id="x_to"><option value="present">Present, on time</option><option value="excused">Excused</option></select></label>
        <label style="flex:1;min-width:14rem">Why <input id="x_why" autocomplete="off"></label>
        <button class="btn primary" id="x_go" type="button">Correct</button>
      </div>
      <p class="sub" id="x_out" role="status"></p>
    </div>
  </section>

  <?php $phWait = $isAdmin ? CardPhoto::waiting(60) : []; if ($phWait): ?>
  <section class="card" aria-labelledby="h-photos">
    <header><h2 id="h-photos">Card photos waiting for an officer</h2><span class="sp"></span><span class="sub"><?= count($phWait) ?> · is it them, their face clear and plain, fit to print?</span></header>
    <div class="body" style="display:flex;flex-wrap:wrap;gap:14px">
      <?php foreach ($phWait as $pw): ?>
      <figure style="margin:0;width:170px" data-photo-row="<?= (int) $pw['member_id'] ?>">
        <img src="<?= $e($pw['photo']) ?>" alt="Card photo of <?= $e($pw['name']) ?>" width="170" height="127" loading="lazy" style="border-radius:8px;object-fit:cover;background:#eee">
        <figcaption class="sub"><?= $e($pw['name'] !== '' ? $pw['name'] : '#' . $pw['member_id']) ?><br>
          <button class="btn primary" type="button" data-photo-ok="<?= (int) $pw['member_id'] ?>">It is them</button>
          <button class="btn" type="button" data-photo-no="<?= (int) $pw['member_id'] ?>">Turn down</button></figcaption>
      </figure>
      <?php endforeach; ?>
    </div>
  </section>
  <?php endif; ?>
  <section class="card" aria-labelledby="h-cards">
    <header><h2 id="h-cards">Member ID cards, passes and birthdays</h2></header>
    <div class="body">
      <p class="sub" style="margin-top:0">A printed card works at the desk scanned or typed, for a member whose phone is flat. Enter the number on a card they already hold — cards from the spreadsheet days keep working — or leave it empty for the next free one. Their earlier card stops working.</p>
      <div class="row">
        <label>Member (email or number) <input id="c_member" autocomplete="off"></label>
        <label>Card number <input id="c_code" placeholder="A-NGV-25-0001" autocapitalize="characters" autocomplete="off"></label>
        <button class="btn primary" id="c_go" type="button">Give card</button>
        <button class="btn" id="c_withdraw" type="button" title="For a lost or stolen phone">Withdraw their passes</button>
        <label>Birthday <input id="c_bday" maxlength="10" placeholder="YYYY-MM-DD or MM-DD" title="MM-DD when the year is not known. Blank removes it."></label>
        <button class="btn" id="c_bday_go" type="button">Save birthday</button>
      </div>
      <p class="sub" id="c_out" role="status"></p>
    </div>
  </section>
</main>
<script>
(function () {
  var CSRF = <?= json_encode($csrf) ?>, DAY = <?= json_encode($day) ?>;
  var msg = document.getElementById('msg'), mt;
  function toast(t, good) { msg.textContent = t; msg.style.color = good === false ? '#ffb4ab' : '#9be7b4'; clearTimeout(mt); mt = setTimeout(function () { msg.textContent = ''; }, 3000); }
  function post(body) {
    return fetch(location.pathname, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF }, body: JSON.stringify(body) })
      .then(function (r) { return r.json().catch(function () { return { ok: false, error: 'Unreadable reply.' }; }); });
  }
  document.querySelectorAll('[data-photo-ok]').forEach(function (b) {
    b.addEventListener('click', function () {
      post({ action: 'photo_ok', member_id: +b.getAttribute('data-photo-ok') }).then(function (r) { if (r.ok) location.reload(); else toast(r.error || 'Not saved.', false); });
    });
  });
  document.querySelectorAll('[data-photo-no]').forEach(function (b) {
    b.addEventListener('click', function () {
      var why = prompt('What is wrong with it? They are told, so they can take a better one.'); if (why === null) return;
      post({ action: 'photo_reject', member_id: +b.getAttribute('data-photo-no'), reason: why }).then(function (r) { if (r.ok) location.reload(); else toast(r.error || 'Not saved.', false); });
    });
  });
  document.querySelectorAll('[data-excuse]').forEach(function (b) {
    b.addEventListener('click', function () {
      var why = prompt('Why is this day excused?'); if (why === null) return;
      post({ action: 'excuse_day', member_id: +b.getAttribute('data-excuse'), day: DAY, why: why }).then(function (r) { if (r.ok) location.reload(); else toast(r.error || 'Not saved.', false); });
    });
  });
  document.querySelectorAll('[data-held]').forEach(function (b) {
    b.addEventListener('click', function () {
      var how = b.getAttribute('data-how');
      var note = prompt(how === 'count' ? 'The gate worked that day. What happened?' : 'What went wrong at the gate that day?'); if (note === null) return;
      post({ action: 'held', day: b.getAttribute('data-held'), how: how, note: note }).then(function (r) { if (r.ok) location.reload(); else toast(r.error || 'Not saved.', false); });
    });
  });
  document.querySelectorAll('[data-decide]').forEach(function (b) {
    b.addEventListener('click', function () {
      var yes = b.getAttribute('data-approve') === '1';
      var note = prompt(yes ? 'A note for the member (optional)' : 'Why not? The member will see this.'); if (note === null) return;
      var sel = document.querySelector('[data-terms="' + b.getAttribute('data-decide') + '"]');
      var terms = sel ? sel.value : '', tnote = '';
      if (yes && terms === 'all') { tnote = prompt('Counting all of it is an exception. What was agreed, and why?'); if (tnote === null) return; }
      post({ action: 'decide', id: +b.getAttribute('data-decide'), approve: yes, outcome: note, terms: terms, terms_note: tnote }).then(function (r) { if (r.ok) location.reload(); else toast(r.error || 'Not saved.', false); });
    });
  });
  ['p_go', 'p_lift'].forEach(function (id) {
    document.getElementById(id).addEventListener('click', function () {
      var out = document.getElementById('p_out'), lift = id === 'p_lift';
      post(lift ? { action: 'lift', member: document.getElementById('p_member').value }
                : { action: 'probation', member: document.getElementById('p_member').value, until: document.getElementById('p_until').value, reason: document.getElementById('p_reason').value })
        .then(function (r) { out.textContent = r.ok ? (lift ? 'Probation lifted.' : 'Probation proposed. The member is told, and the compliance committee decides.') : (r.error || 'Not saved.'); });
    });
  });
  document.getElementById('x_go').addEventListener('click', function () {
    var out = document.getElementById('x_out');
    post({ action: 'correct', member: document.getElementById('x_member').value, day: document.getElementById('x_day').value,
           to: document.getElementById('x_to').value, why: document.getElementById('x_why').value })
      .then(function (r) { out.textContent = r.ok ? (r.already ? 'Already marked that way.' : 'Corrected. ' + r.voided + ' fine' + (r.voided === 1 ? '' : 's') + ' voided.') : (r.error || 'Not saved.'); });
  });
  document.getElementById('c_bday_go').addEventListener('click', function () {
    var out = document.getElementById('c_out');
    post({ action: 'birthday', member: document.getElementById('c_member').value, birthday: document.getElementById('c_bday').value.trim() })
      .then(function (r) { out.textContent = r.ok ? (r.birthday ? 'Birthday saved.' : 'Birthday removed.') : (r.error || 'Not saved.'); });
  });
  document.getElementById('c_withdraw').addEventListener('click', function () {
    var out = document.getElementById('c_out');
    if (!confirm('Every gate pass this member has been issued stops working now. Continue?')) return;
    post({ action: 'withdraw', member: document.getElementById('c_member').value }).then(function (r) {
      out.textContent = r.ok ? 'Withdrawn. Their next visit to /gate-pass makes a good one.' : (r.error || 'Not withdrawn.');
    });
  });
  document.getElementById('c_go').addEventListener('click', function () {
    var out = document.getElementById('c_out');
    post({ action: 'card', member: document.getElementById('c_member').value, code: document.getElementById('c_code').value }).then(function (r) {
      out.textContent = r.ok ? (r.already ? r.code + ' is already theirs.' : 'Card ' + r.code + ' given.') : (r.error || 'Not saved.');
      toast(r.ok ? 'Saved' : 'Not saved', !!r.ok);
    });
  });
})();
</script>
<?php endif; ?>
</body>
</html>
