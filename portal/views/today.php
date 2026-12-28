<?php
/**
 * portal/views/today.php — Today, "one list for now" (ADR 0137). Its components are
 * portal/home.css (hv-) and portal/home.js; nothing here borrows the older avp- card styles.
 *
 * The first phone screen answers "what should I do now?", like Slack's Activity,
 * Linear's Inbox and Things' Today: a short greeting, the task bar, then ONE list.
 *
 *   Greeting      avatar in its level ring, the greeting (lib/Greeting.php), the week
 *                 and session, level / verified / programme in one line; on a desktop,
 *                 the day's motto in one serif line
 *   Alignment     the Daily Alignment as ONE line; it opens in place to a pull quote
 *   Celebrations  a birthday or occasion, only on the day
 *   Task bar      "What are you working on today?": Enter adds a task for today
 *   Up next       one list, ranked by what matters to the member, not by feature: late,
 *                 refused or live; the one growth step; what they started; what is due;
 *                 community; the rest. Five rows, the rest behind "Show N more". Only the
 *                 first row has a button (gold); the others are links with a chevron.
 *                 Then their own calendar this week and the programme's next events.
 *   Beside it     (under it on a phone) one slim row each for Your progress, Your growth
 *                 and Google, then the holiday gift and the year-end letter, so the page
 *                 ends warm. Each row opens in place; nothing is more than one tap away.
 *
 * Colour means something or it isn't there: gold for the one next thing to press,
 * gold for the member and their progress, amber due, red late, green live, indigo
 * learning, and every colour has its word beside it.
 *
 * No fact is printed twice. The online count lives in the top bar; today's
 * date is in the week line; mentorship hours are in the record only.
 *
 * Live parts: #hvAsk (composer), #hvWeek (calendar feed), #hvNotice, #hvPulse (share
 * dialog): portal/home.js; #openMeetModal (portal/meet-modal.js); the Google card's
 * ids (portal/google.js); #hvBday, #hvGift, .hv-aff (their own scripts).
 */
declare(strict_types=1);

$hvTz  = new DateTimeZone(defined('AV_TZ') ? (string) AV_TZ : 'Africa/Lagos');
$hvNow = new DateTimeImmutable('now', $hvTz);
$todayKey = $hvNow->format('Y-m-d');

/* The programme session running now, or the next to start (lib/ProgrammeSessions.php). */
$prog = null;
try { $pn = ProgrammeSessions::now(); $prog = $pn['current'] ?: $pn['next']; } catch (Throwable $e) { error_log('[portal] sessions: ' . $e->getMessage()); }

/* ── Reading: where the member is in the 24 ─────────────────────────── */
$hvReads = $isNgv || !empty($mayRead);
$hvBook = null; $hvBooksDone = 0; $hvLastVerified = '';
if ($hvReads && class_exists('NgvReading')) {
    try {
        foreach (NgvReading::shelf((int) $u['id']) as $slot => $c) {
            $st = (string) ($c['status'] ?? 'empty');
            if ($st === 'verified') {
                $hvBooksDone++;
                if ((string) ($c['reviewed_at'] ?? '') > $hvLastVerified) $hvLastVerified = (string) $c['reviewed_at'];
            } elseif ($hvBook === null && in_array($st, ['draft', 'resubmit', 'submitted'], true)) {
                $hvBook = $c;
            } elseif ($hvBook === null && $st === 'empty') {
                $hvBook = $c;   /* the next slot to start */
            }
        }
    } catch (Throwable $e) { error_log('[today] reading: ' . $e->getMessage()); }
}
$hvBookPct = 0; $hvSittings = 0;
if ($hvBook && (int) ($hvBook['chapters'] ?? 0) > 0) {
    $hvTo = 0;
    foreach ($hvBook['sessions'] ?? [] as $s) $hvTo = max($hvTo, (int) ($s['chapter_to'] ?? 0));
    $hvBookPct = min(100, (int) round(100 * $hvTo / (int) $hvBook['chapters']));
}
if ($hvBook) $hvSittings = count($hvBook['sessions'] ?? []);
$hvReadGoto = $isNgv ? 'ngv' : 'reading';

/* ── The greeting (lib/Greeting.php): picked, not stored ────────────── */
$hvGreet = Greeting::pick([
    'id' => (int) $u['id'], 'first' => $first, 'date' => $todayKey, 'hour' => (int) $hvNow->format('G'),
    'volunteer' => !empty($isVol),
    /* On their birthday the pop-up and the birthday section greet them (owner, 2026-12-21:
       "cut it to the pop-up and section"), so the hero keeps its everyday greeting. */
    'birthday' => false,
    'session_day_one' => $prog && !empty($prog['live']) && (string) ($prog['start_date'] ?? '') === $todayKey,
    'session_final_week' => $prog && !empty($prog['live']) && (int) $prog['week_of'] === (int) $prog['total_weeks'] && (int) $prog['total_weeks'] > 1,
    'reading' => $hvBook !== null && (string) ($hvBook['status'] ?? '') === 'draft',
    'formal' => !empty($billsUnanswered),
]);
$hvWeekLine = Greeting::sublineParts($todayKey, $prog);

/* ── You: the ring is the way to the next level ─────────────────────── */
$jNeedPts = $journey['next_points'] ?? null;
$jHavePts = max(0, (int) ($journey['quest_points'] ?? 0));
$hvLevelPct = $journey['next'] === null ? 100
    : ($jNeedPts !== null && (int) $jNeedPts > 0 ? min(100, (int) round(100 * $jHavePts / (int) $jNeedPts)) : $jPct);
$hvLevelLabel = (string) ($journey['label'] ?? 'Member');
$hvPhoto = '';
if (class_exists('CardPhoto')) { try { $hvPhoto = CardPhoto::deliver((string) (CardPhoto::of((int) $u['id'])['photo'] ?? '')); } catch (Throwable $e) {} }
$hvVerified = class_exists('MemberVerification') && MemberVerification::isVerified((int) $u['id']);
$hvTrack = $isNgv ? trim((string) ($ngvVars['myTrack'] ?? '')) : '';
/* The printed ID, as on the card (lib/IdCard.php) — the desktop board shows it after the programme. */
$hvIdNo = '';
if (class_exists('IdCard')) { try { $hvIdNo = IdCard::printedId((int) $u['id']); } catch (Throwable $e) {} }
$hvAbout = $isNgv ? 'NGV' . ($hvTrack !== '' ? ' · ' . $hvTrack : '') : (!empty($isVol) ? 'Volunteer' : ($isOrg ? (string) $accessLevel : 'Learner'));

/* Today's plan: the tasks due today, on both sides of the CACENTRE bridge.
   No plan, no ring — an empty ring reads as a failing grade. */
$hvPlanAll = 0; $hvPlanDone = 0; $hvPlanNext = '';
foreach ($myTasks as $t) {
    if ((string) ($t['due'] ?? '') !== $todayKey) continue;
    $hvPlanAll++;
    if (!empty($t['done'])) $hvPlanDone++; elseif ($hvPlanNext === '') $hvPlanNext = (string) $t['title'];
}
foreach ($cacTasks as $t) {
    if ((string) ($t['due'] ?? '') !== $todayKey) continue;
    $hvPlanAll++;
    if ($hvPlanNext === '') $hvPlanNext = (string) ($t['title'] ?? '');
}
$hvPlanPct = $hvPlanAll ? (int) round(100 * $hvPlanDone / $hvPlanAll) : 0;
$hvPlanLeft = $hvPlanAll - $hvPlanDone;

/* ── Needs you: what genuinely needs this member now ────────────────── */
/* tone: warn (due, not late) · bad (late, refused) · ok (live) · info (learning) · n (plain).
   Titles and subs are escaped here, once, because the row prints them as markup. */
$hvIcons = [
    'card'  => '<rect x="3" y="5" width="18" height="14" rx="2"/><circle cx="9" cy="12" r="2.5"/><path d="M14 10h4M14 14h4"/>',
    'alert' => '<path d="M12 8v5M12 16.5h.01"/><circle cx="12" cy="12" r="9"/>',
    'check' => '<path d="M9 11l3 3 8-8"/><path d="M20 12v7a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h9"/>',
    'video' => '<rect x="2" y="6" width="14" height="12" rx="2"/><path d="M16 10l6-3v10l-6-3"/>',
    'scale' => '<path d="M12 3v18M5 7h14M7 7l-3 7h6zM17 7l-3 7h6z"/>',
    'naira' => '<path d="M12 3v18M16 7H10a3 3 0 0 0 0 6h4a3 3 0 0 1 0 6H8"/>',
    'path'  => '<path d="M5 12h14M13 6l6 6-6 6"/>',
    'hands' => '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20a6.5 6.5 0 0 1 13 0"/><path d="M16 4.5a3.5 3.5 0 0 1 0 7M18 14a6.5 6.5 0 0 1 3.5 6"/>',
    'chat'  => '<path d="M21 12a8 8 0 0 1-11.6 7.1L4 20l1-4.6A8 8 0 1 1 21 12z"/>',
    'book'  => '<path d="M3 5a2 2 0 0 1 2-2h5a2 2 0 0 1 2 2v16a2 2 0 0 0-2-2H3zM21 5a2 2 0 0 0-2-2h-5a2 2 0 0 0-2 2v16a2 2 0 0 1 2-2h7z"/>',
    'cap'   => '<path d="M2 9l10-5 10 5-10 5z"/><path d="M6 11v5c3 2 9 2 12 0v-5"/>',
    'tasks' => '<path d="M9 11l3 3 8-8"/><path d="M20 12v7a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h9"/>',
    'cal'   => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/>',
    'mentor'=> '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20a6.5 6.5 0 0 1 13 0"/><path d="M16 4.5a3.5 3.5 0 0 1 0 7"/>',
    'wallet'=> '<rect x="3" y="6" width="18" height="14" rx="2"/><path d="M3 10h18"/>',
    'user'  => '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>',
    'megaphone' => '<path d="M3 11v2l13 5V6zM16 9a3 3 0 0 1 0 6M6 14l1 5h3l-1-4"/>',
    'share' => '<circle cx="18" cy="5" r="3"/><circle cx="6" cy="12" r="3"/><circle cx="18" cy="19" r="3"/><path d="M8.6 13.5l6.8 4M15.4 6.5l-6.8 4"/>',
    'shield'=> '<path d="M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6z"/>',
    'medal' => '<path d="M12 15l-3 6 3-1.5 3 1.5z"/><circle cx="12" cy="9" r="6"/>',
    'target'=> '<circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="5"/><circle cx="12" cy="12" r="1"/>',
    'gift'  => '<rect x="3" y="8" width="18" height="4" rx="1"/><path d="M5 12v8h14v-8M12 8v12M12 8c-2-4-6-4-6-1.5S10 8 12 8zM12 8c2-4 6-4 6-1.5S14 8 12 8z"/>',
    'google'=> '<path d="M20 12.2c0-.6-.1-1.2-.2-1.7H12v3.3h4.5a3.9 3.9 0 0 1-1.7 2.5v2.1h2.7c1.6-1.5 2.5-3.6 2.5-6.2z"/><path d="M12 20.5c2.3 0 4.2-.8 5.5-2.1l-2.7-2.1c-.7.5-1.7.8-2.8.8a4.9 4.9 0 0 1-4.6-3.4H4.6v2.1A8.5 8.5 0 0 0 12 20.5zM7.4 13.7a5 5 0 0 1 0-3.4V8.2H4.6a8.5 8.5 0 0 0 0 7.6zM12 6.9c1.3 0 2.4.4 3.3 1.3l2.4-2.4A8.5 8.5 0 0 0 4.6 8.2l2.8 2.1A4.9 4.9 0 0 1 12 6.9z"/>',
];
$hvSvg = static fn(string $k, int $s = 18): string => '<svg width="' . $s . '" height="' . $s . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . ($hvIcons[$k] ?? '') . '</svg>';

$attn = [];
if ($dues && $duesState !== 'active' && empty($dues['lifetime'])) {
    $attn[] = ['ico' => 'card', 'tone' => 'warn', 'chip' => 'Due',
        'title' => 'Membership dues', 'sub' => 'Renew to stay a verified member · card or transfer', 'cta' => 'Pay my dues', 'goto' => 'membership'];
}
if (!empty($billsUnanswered)) {
    $b0 = $billsUnanswered[0];
    $bLeft = Conduct::noticeLeft($b0);
    $attn[] = ['ico' => 'scale', 'tone' => 'bad', 'chip' => 'Waiting for you',
        'title' => count($billsUnanswered) === 1
            ? ($b0['kind'] === 'fine' ? 'A fine of ₦' . number_format((int) $b0['amount']) : 'A deduction of ' . (int) $b0['points'] . ' points') . ' has been proposed'
            : count($billsUnanswered) . ' fines or deductions are waiting for your answer',
        'sub' => 'Accept it or give your side' . ($bLeft !== '' ? ' — the committee may decide after ' . $bLeft : ''),
        'cta' => 'Give my answer', 'goto' => 'bills'];
}
if ($isOrg && ($tasksDue || $cacDue)) {
    $n = count($tasksDue) + $cacDue;
    $attn[] = ['ico' => $tasksOverdue ? 'alert' : 'check', 'tone' => $tasksOverdue ? 'bad' : 'n',
        'chip' => $tasksOverdue ? $tasksOverdue . ' overdue' : 'Today',
        'title' => $n . ' task' . ($n === 1 ? '' : 's') . ' due',
        /* Named when some of it is in the console, so "Open" does not land
           somebody on a list shorter than the row just counted. */
        'sub' => $cacDue ? 'Due today or earlier · ' . $cacDue . ' in the console' : 'Due today or earlier',
        'cta' => 'See my tasks', 'goto' => 'tasks'];
}
if ($nextSession) {
    $ns = $nextSession;
    $live = !empty($ns['live']);
    $attn[] = ['ico' => 'video', 'tone' => $live ? 'ok' : 'info', 'chip' => $live ? 'Live now' : date('D g:ia', strtotime((string) $ns['when'] . ' UTC') ?: time()),
        'title' => ($live ? 'Meeting live — ' : 'Next meeting — ') . e($ns['title']),
        'sub' => e($ns['role']) . ' ' . e($ns['with']), 'cta' => $live ? 'Join the meeting' : 'See the meeting', 'goto' => 'mentorship'];
}
/* The Quest's decision whose appeal window is closing. The decision is the member's; Today says so. */
if (!empty($billsClosing)) {
    $attn[] = ['ico' => 'scale', 'tone' => 'warn', 'chip' => 'Closes ' . Conduct::appealOpenUntil($billsClosing[0]),
        'title' => count($billsClosing) === 1 ? 'You can appeal ' . e(Conduct::caseLabel($billsClosing[0]))
            : count($billsClosing) . ' decisions can be appealed for three more days at most',
        'sub' => 'Only if you think it is wrong. Somebody new hears it.', 'cta' => 'See the decision', 'goto' => 'bills'];
}
if ($isNgv && $ngvOwed > 0) {
    $attn[] = ['ico' => 'naira', 'tone' => 'warn', 'chip' => 'Owed',
        'title' => '₦' . number_format($ngvOwed) . ' outstanding on your NGV account',
        'sub' => 'See what it is for, pay, or ask about it', 'cta' => 'See my account', 'goto' => 'ngv-account'];
}
$mrq = CfisRequests::summaryFor((int) $u['id']);
if ($mrq['unsent'] > 0) {
    /* We know this one for certain without asking finance: we are the
       ones who could not send it. Everything else about a request is
       finance's to say, and is fetched when the card is drawn. */
    $attn[] = ['ico' => 'alert', 'tone' => 'bad', 'chip' => 'Not sent',
        'title' => $mrq['unsent'] . ' money request' . ($mrq['unsent'] === 1 ? '' : 's') . ' did not reach finance',
        'sub' => 'Still saved here — send ' . ($mrq['unsent'] === 1 ? 'it' : 'them') . ' again',
        'cta' => 'Send it again', 'goto' => 'requests'];
}
if ($gateWhy !== '' && GatePass::ready()) {
    $attn[] = ['ico' => 'shield', 'tone' => 'bad', 'chip' => 'Refused', 'title' => 'The CACENTRE gate cannot let you in',
        'sub' => e($gateWhy), 'cta' => 'See why', 'goto' => 'attendance'];
}
if ($isNgv && $hvTrack === '') {
    $attn[] = ['ico' => 'path', 'tone' => 'info', 'chip' => 'To choose', 'title' => 'Choose your NGV track and plan',
        'sub' => 'It sets your path and your training fee', 'cta' => 'Choose my track', 'goto' => 'ngv'];
}
if (!empty($isVol) && !empty($volWaiting)) {
    $attn[] = ['ico' => 'hands', 'tone' => 'info', 'chip' => 'Waiting',
        'title' => $volWaiting . ' thing' . ($volWaiting === 1 ? '' : 's') . ' waiting in your Volunteer hub',
        'sub' => 'Meetings to answer, minutes to write or approve, actions overdue', 'cta' => 'Open the hub', 'goto' => 'volunteer'];
}
/* COI requests waiting on this member (Circles::waiting): a Lead's join requests, a mentor's. */
$hvCoi = class_exists('Circles') ? Circles::waiting((int) $u['id']) : null;
if ($hvCoi && $hvCoi['total'] > 0) {
    $nc = count($hvCoi['to_answer']['circle']); $nm = count($hvCoi['to_answer']['mentor']);
    $attn[] = ['ico' => 'mentor', 'tone' => 'warn', 'chip' => 'Waiting for you',
        'title' => $hvCoi['total'] . ' Circle of Influence request' . ($hvCoi['total'] === 1 ? '' : 's') . ' to answer',
        'sub' => implode(' · ', array_filter([$nc ? $nc . ' to join your circle' : '', $nm ? $nm . ' asking you to mentor them' : ''])),
        'cta' => 'Answer requests', 'goto' => 'mentorship'];
}
if ($postsToday) {
    $attn[] = ['ico' => 'chat', 'tone' => 'ok', 'chip' => 'New',
        'title' => $postsToday . ' new community post' . ($postsToday === 1 ? '' : 's') . ' today',
        'sub' => 'From members of the community', 'cta' => 'Read the posts', 'goto' => 'community'];
}

/* ── The announcement: the latest from the Announcements space, a fortnight at most ── */
$hvNotice = null;
if (class_exists('Community')) {
    try {
        foreach (Community::feed('announcements', 'latest', 1, 0, (int) $u['id']) as $p) {
            if (strtotime((string) $p['created_at']) >= time() - 14 * 86400) $hvNotice = $p;
        }
    } catch (Throwable $e) { error_log('[today] notice: ' . $e->getMessage()); }
}

/* ── Events (lib/SiteEvents.php): ours this member may see — members-only
   and team ones included — and Africa GATES', soonest first. Never fails the page. */
$todayEvents = [];
try { $todayEvents = SiteEvents::listFor($u, 'upcoming', 3); } catch (Throwable $e) { error_log('[today] events: ' . $e->getMessage()); }

/* ── Your growth ────────────────────────────────────────────────────── */
$hvCoursesDone = count(array_filter($courses, static fn($c) => !empty($c['complete'])));
$hvCourseNow = null; $hvCourseLast = null;
foreach ($courses as $c) {
    if (empty($c['complete'])) { if (!$hvCourseNow || (int) $c['pct'] > (int) $hvCourseNow['pct']) $hvCourseNow = $c; }
    elseif (!$hvCourseLast) $hvCourseLast = $c;
}
$hvSig = GrowthSignature::compute([
    'books_verified' => $hvBooksDone, 'books_total' => $hvReads ? NgvReading::TOTAL : 0,
    'courses' => count($courses), 'courses_done' => $hvCoursesDone, 'courses_certified' => $certs,
    'tasks' => $myTasks, 'today' => $todayKey,
    'attendance_rate' => $gateSum && $gateSum['counted'] ? (int) $gateSum['rate'] : null,
    'mentor_rate' => $mentorStats['rate'] !== null ? (int) $mentorStats['rate'] : null,
    'mentees' => (int) ($journey['active_mentees'] ?? 0),
    'mentees_needed' => $journey['next'] !== null ? (int) ($journey['mentees_needed'] ?? 0) : 0,
]);
$hvSigRows = ['knowledge' => ['Knowledge', 'books, courses', 'book'], 'competence' => ['Competence', 'assessments passed', 'medal'],
              'responsibility' => ['Responsibility', 'tasks on time', 'shield'], 'consistency' => ['Consistency', 'attendance, sessions', 'cal'],
              'impact' => ['Impact', 'mentees', 'target']];
$hvMentees = (int) ($journey['active_mentees'] ?? 0);
$hvMeetings = (int) $mentorStats['attended'];
$hvMentor = null;
if (class_exists('Mentorship')) { try { foreach (Mentorship::myMentors((int) $u['id']) as $m) if ($m['status'] === 'active') { $hvMentor = $m; break; } } catch (Throwable $e) {} }

$hvRing = static function (int $size, int $r, int $w, int $pct, string $track = 'hv-ring-track'): string {
    $c = 2 * M_PI * $r; $h = $size / 2;
    return '<svg width="' . $size . '" height="' . $size . '" viewBox="0 0 ' . $size . ' ' . $size . '" aria-hidden="true">'
        . '<circle class="' . $track . '" cx="' . $h . '" cy="' . $h . '" r="' . $r . '" fill="none" stroke-width="' . $w . '"/>'
        . ($pct > 0 ? '<circle class="hv-ring-fill" cx="' . $h . '" cy="' . $h . '" r="' . $r . '" fill="none" stroke-width="' . $w . '" stroke-dasharray="' . round($c * $pct / 100, 1) . ' ' . round($c, 1) . '" stroke-linecap="round" transform="rotate(-90 ' . $h . ' ' . $h . ')"/>' : '')
        . '</svg>';
};
?>
<?php
/* ── Before the markup: the rest of what the page says, worked out once ── */

/* The motto changes each day (lib/engage_messages.php 'mottos', EngageLibrary::motto). One serif
   italic line in the greeting on a desktop (from candidate C); a phone leaves it out. */
$hvMotto = 'Your life is becoming the evidence of your leadership.';
try { if (class_exists('EngageLibrary')) $hvMotto = EngageLibrary::motto(class_exists('Engage') ? Engage::hqToday() : date('Y-m-d')); } catch (Throwable $e) {}
/* For you today (lib/MemberMessage.php, ADR 0092): one line from the member's status, goals,
   tasks and days on the site. Never "overdue", never a list. It is a row of the Today list. */
$hvForMe = null;
try { if (class_exists('MemberMessage')) $hvForMe = MemberMessage::pick(MemberMessage::facts((int) $u['id'], $isOrg ? $myTasks : [], $isOrg)); } catch (Throwable $e) { $hvForMe = null; }
/* The twelve steps of engagement (lib/MemberJourney.php, ADR 0125), read from the member's records.
   The first open step is a row of the Today list; the rest fold into "Your progress". Org members only. */
$hvSteps = null;
if ($isOrg && isset($u['id'])) { try { $hvSteps = MemberJourney::summary((int) $u['id']); } catch (Throwable $e) { error_log('[today] journey: ' . $e->getMessage()); } }
$hvStepNext = null;
if ($hvSteps) foreach ($hvSteps['next'] as $st) { if (PortalNav::visible($st['section'], $portalCtx)) { $hvStepNext = $st; break; } }
$hvBdayMine = class_exists('BirthdayGifts') ? BirthdayGifts::mine((int) $u['id']) : null;
$hvGift = null; try { $hvGift = class_exists('HolidayGift') ? HolidayGift::mine((int) $u['id']) : null; } catch (Throwable $e) {}

/* One row of the list: a tinted icon, one line (two at most), one action.
   Only the first row's action is strong (gold, normal width): the one on the page. */
$hvRowN = 0;
$hvChevSm = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg>';
$hvRow = static function (string $icon, string $title, string $sub, string $cta, string $href, bool $goto, string $extra = '', bool $lead = true) use (&$hvRowN, $hvChevSm): string {
    /* A row that may not lead (a bill that is only due) never takes the gold, and does not use it up. */
    $first = $lead && $cta !== '' && $hvRowN === 0;
    if ($lead && $cta !== '') $hvRowN++;
    $go = $goto ? ' data-goto="' . e(ltrim($href, '#')) . '"' : '';
    $text = '<span class="hv-item-t"><b>' . $title . '</b>' . ($sub !== '' ? '<span class="hv-item-s">' . $sub . '</span>' : '') . '</span>';
    if ($cta === '') return '<li class="hv-item"' . $extra . '>' . $icon . $text . '</li>';
    /* The first row: its one strong button, in gold. */
    if ($first) return '<li class="hv-item"' . $extra . '>' . $icon . $text . '<a href="' . e($href) . '"' . $go . ' class="hv-btn hv-btn--sm hv-btn--gold">' . e($cta) . '</a></li>';
    /* Every other row is a link as a whole, with a chevron; a screen reader hears the verb and object. */
    return '<li class="hv-item hv-item--go"' . $extra . '><a class="hv-row" href="' . e($href) . '"' . $go . '>' . $icon . $text
        . '<span class="hv-go"><span class="hv-sr">' . e($cta) . '</span>' . $hvChevSm . '</span></a></li>';
};
?>
      <section class="pview avp-view hv" id="view-overview" data-view="overview" aria-labelledby="hvHello">

<?php
/* Something to celebrate today: a birthday, years with Afrovanguard, a
   programme milestone (lib/Milestones.php). One line, and the way to more. */
$hvCel = class_exists('Milestones') ? array_values(array_filter(Milestones::today((int) $u['id']), static fn($c) => ($c['key'] ?? '') !== 'birthday')) : [];   // the birthday has its own section
if ($hvCel): $hvC = $hvCel[0]; ?>
        <a class="hv-cel" href="#<?= $isNgv ? 'ngv-year' : 'membership' ?>" data-goto="<?= $isNgv ? 'ngv-year' : 'membership' ?>">
          <span aria-hidden="true"><?= e($hvC['emoji']) ?></span>
          <span><b><?= e($hvC['label']) ?></b>: <?= e($hvC['line']) ?></span>
        </a>
<?php endif; ?>
        <section class="hv-hero" aria-label="You">
          <div class="hv-hero-me">
            <a href="#membership" data-goto="membership" class="hv-ring" style="width:120px;height:120px" aria-label="Your profile. Level <?= e($stageCode) ?>, <?= e($hvLevelLabel) ?>.<?= $journey['next'] !== null ? ' ' . $hvLevelPct . '% of the way to ' . e($jNextLabel) . '.' : '' ?>">
              <?= $hvRing(120, 56, 5, $hvLevelPct) ?>
              <span class="hv-avatar"><?php if ($hvPhoto !== ''): ?><img src="<?= e($hvPhoto) ?>" alt=""><?php else: ?><?= e($pInitials) ?><?php endif; ?></span>
              <span class="hv-level" aria-hidden="true"><?= e($stageCode) ?></span>
            </a>
            <div class="hv-hero-t">
              <p class="hv-hero-week" id="hvWeekLine"><?= str_replace(' · ', '<span class="hv-sep"> · </span>', e($hvWeekLine['main'])) ?><?php if ($hvWeekLine['tail'] !== ''): ?><span class="hv-wide"><span class="hv-sep"> · </span><?= e($hvWeekLine['tail']) ?></span><?php endif; ?></p>
              <div class="hv-hello"><h1 id="hvHello" data-kind="<?= e($hvGreet['kind']) ?>"><?= e($hvGreet['text']) ?></h1></div>
              <p class="hv-tags">
                <span class="hv-tag hv-tag--you"><span class="hv-wide">Vanguard </span>Level <?= e($stageCode) ?><span class="hv-wide"> —</span><span class="hv-narrow"> ·</span> <?= e($hvLevelLabel) ?></span>
<?php if ($hvVerified): ?>                <span class="hv-tag hv-tag--ok">Verified<span class="hv-wide"> member</span></span>
<?php endif; ?><?php if ($hvBdayMine): ?>                <span class="hv-tag hv-tag--bday" id="hvBdayBadge">🎂 Birthday<span class="hv-wide"> today</span></span>
<?php endif; ?><?php if ($hvGift && $hvGift['status'] !== 'cancelled'): ?>                <span class="hv-tag hv-tag--gift">🎁 <?= e(HolidayGift::LABEL) ?></span>
<?php endif; ?>                <span class="hv-tag hv-tag--n"><?= e($hvAbout) ?><?php if ($hvIdNo !== ''): ?><span class="hv-wide"> · ID <?= e($hvIdNo) ?></span><?php endif; ?></span>
              </p>
              <p class="hv-motto"><?= e($hvMotto) ?></p>
<?php if ($hvForMe && $hvForMe['text'] !== ''): ?>
              <p class="hv-forme" id="hvForMe" data-kind="<?= e($hvForMe['kind']) ?>"><span><?= e($hvForMe['text']) ?></span><?php if ($hvForMe['goto'] !== ''): ?> <a href="#<?= e($hvForMe['goto']) ?>" data-goto="<?= e($hvForMe['goto']) ?>"><?= e($hvForMe['cta']) ?></a><?php endif; ?></p>
<?php endif; ?>
            </div>
          </div>
<?php if ($hvPlanAll): ?>
          <a href="#tasks" data-goto="tasks" class="hv-plan" aria-label="Today: <?= $hvPlanDone ?> of <?= $hvPlanAll ?> done, <?= $hvPlanPct ?>% of today’s plan">
            <svg width="156" height="156" viewBox="0 0 156 156" aria-hidden="true"><circle class="hv-ring-track" cx="78" cy="78" r="70" fill="none" stroke-width="6"/><?php if ($hvPlanPct > 0): ?><circle class="hv-ring-fill" cx="78" cy="78" r="70" fill="none" stroke-width="6" stroke-dasharray="<?= round(2 * M_PI * 70 * $hvPlanPct / 100, 1) ?> <?= round(2 * M_PI * 70, 1) ?>" stroke-linecap="round" transform="rotate(-90 78 78)"/><?php endif; ?></svg>
            <span class="hv-plan-t"><b><?= $hvPlanPct ?>%</b><span>of today’s plan</span></span>
          </a>
          <a href="#tasks" data-goto="tasks" class="hv-plan-row">
            <span><?= $hvRing(44, 19, 5, $hvPlanPct) ?><b class="n"><?= $hvPlanDone ?>/<?= $hvPlanAll ?></b></span>
            <span class="hv-stack"><b>Today’s plan</b><span class="hv-small hv-muted"><?= $hvPlanLeft ? ($hvPlanLeft === 1 ? 'One left: ' . e($hvPlanNext) : $hvPlanLeft . ' left · next: ' . e($hvPlanNext)) : 'All done for today' ?></span></span>
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#8C9096" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg>
          </a>
<?php endif; ?>
        </section>

<?php
/* Daily Alignment (lib/Alignment.php, ADR 0062): straight after the greeting, as the owner asked
   (2026-12-20), but as ONE slim line (from candidate A): a gold dot, its name, the first line of the
   day's statement and whether it is affirmed. It opens in place to the whole of it, the statement
   set as a centred pull quote (from candidate C). The day's approved
   affirmation (or the approved version for this member's focus), "I affirm. I act. I grow.", and a
   way to share it: the phone's share sheet with the card picture, else WhatsApp, X, Facebook, the
   picture, the words or the link (lib/AffirmationCard.php, /affirmation/). Reflecting and planning fold away. */
$hvAff = null;
try { if (class_exists('Engage')) $hvAff = Engage::today(); } catch (Throwable $e) { $hvAff = null; }
$hvAl = null;
if ($hvAff && isset($u['id'])) {
    try {
        if (class_exists('EngageLevels')) EngageLevels::record((int) $u['id'], 'read', 'affirm:' . $hvAff['day']);
        $hvAl = Alignment::forMember((int) $u['id'], $hvAff);
    } catch (Throwable $e) { $hvAl = null; }
}
if ($hvAff && $hvAl):
    $hvShareUrl = AffirmationCard::pageUrl($hvAl['day']);
    $hvShareText = AffirmationCard::shareText($hvAl['statement'], $hvAl['day']);
    $hvCardImg = '/affirmation/card.php?d=' . rawurlencode($hvAl['day']); ?>
        <section class="hv-aff" aria-labelledby="hvAffH" data-csrf="<?= e(function_exists('av_csrf_token') ? av_csrf_token() : '') ?>" data-day="<?= e($hvAl['day']) ?>"
          data-share-text="<?= e($hvShareText) ?>" data-share-url="<?= e($hvShareUrl) ?>" data-card="<?= e($hvCardImg) ?>">
          <div class="hv-aff-head">
            <h2 id="hvAffH">Daily Alignment</h2>
            <span class="hv-aff-day"><?= e((new DateTimeImmutable($hvAl['day']))->format('l j F')) ?> · <?= e($hvAl['theme']) ?></span>
          </div>
          <p class="hv-aff-text" id="hvAffText"><?= nl2br(e($hvAl['statement'])) ?></p>
<?php if ($hvAl['personal']): ?>          <p class="hv-aff-why">Written for your focus: <?= e($hvAl['focus_label']) ?>.</p>
<?php endif; ?>
          <div class="hv-aff-acts">
            <button type="button" class="hv-btn hv-btn-solid" id="hvAffAckBtn" aria-pressed="<?= $hvAl['acked'] ? 'true' : 'false' ?>"><?= $hvAl['acked'] ? 'Affirmed today ✓' : e(Alignment::ACK) ?></button>
            <button type="button" class="hv-btn" id="hvAffShare" aria-haspopup="true" aria-expanded="false" aria-controls="hvAffShareMenu" ><span class="hv-wide">Share the affirmation</span><span class="hv-narrow">Share the card</span></button>
            <span class="hv-aff-msg" role="status" aria-live="polite"><?= $hvAl['acked'] ? 'You affirmed today.' : '' ?></span>
          </div>
          <div class="hv-aff-share" id="hvAffShareMenu" hidden>
            <a class="hv-btn" href="https://wa.me/?text=<?= e(rawurlencode($hvShareText)) ?>" target="_blank" rel="noopener">Share on WhatsApp<span class="hv-sr"> (opens in a new tab)</span></a>
            <a class="hv-btn" href="https://twitter.com/intent/tweet?text=<?= e(rawurlencode('“' . $hvAl['statement'] . '” I affirm. I act. I grow.')) ?>&amp;url=<?= e(rawurlencode($hvShareUrl)) ?>" target="_blank" rel="noopener">Share on X<span class="hv-sr"> (opens in a new tab)</span></a>
            <a class="hv-btn" href="https://www.facebook.com/sharer/sharer.php?u=<?= e(rawurlencode($hvShareUrl)) ?>" target="_blank" rel="noopener">Share on Facebook<span class="hv-sr"> (opens in a new tab)</span></a>
            <a class="hv-btn" href="<?= e($hvCardImg) ?>" download="afrovanguard-alignment-<?= e($hvAl['day']) ?>.png">Download the picture</a>
            <button type="button" class="hv-btn" data-aff-copy="hvAffText">Copy the affirmation</button>
            <button type="button" class="hv-btn" id="hvAffLink">Copy the link</button>
<?php if ($hvAl['card_url'] !== ''): ?>            <a class="hv-btn" href="<?= e($hvAl['card_url']) ?>" target="_blank" rel="noopener">Open the designed card<span class="hv-sr"> (opens in a new tab)</span></a>
<?php endif; ?>
          </div>
          <details class="hv-aff-more"<?= $hvAl['weekday'] === 7 ? ' data-sunday="1"' : '' ?>>
            <summary>Reflect and plan today</summary>
            <dl class="hv-aff-grid">
              <div><dt>Reflect</dt><dd><?= e($hvAl['reflection']) ?></dd></div>
              <div><dt>Act today</dt><dd><?= e($hvAl['action']) ?><?php if (($hvAl['nudge'] ?? '') !== ''): ?> <?= e($hvAl['nudge']) ?><?php endif; ?></dd></div>
            </dl>
            <form class="hv-aff-ack" id="hvAffAck" autocomplete="off">
              <label for="hvAffMine">What will you do today? <span class="hv-aff-opt">(optional, only you see it)</span></label>
              <input id="hvAffMine" maxlength="300" value="<?= e($hvAl['my_action']) ?>" placeholder="e.g. Finish the proposal draft before noon" />
              <button type="submit" class="hv-btn">Save my action</button>
            </form>
            <form class="hv-aff-refl" id="hvAffRefl" data-week="<?= e($hvAl['reflection_week']) ?>">
              <label for="hvAffReflText">This week’s reflection <span class="hv-aff-opt">(only you can read it)</span></label>
              <textarea id="hvAffReflText" rows="3" maxlength="1500" placeholder="What went well this week? What will you do differently?"><?= e($hvAl['week_reflection']) ?></textarea>
              <button type="submit" class="hv-btn">Save my reflection</button>
            </form>
            <div class="hv-aff-set-body">
              <label for="hvAffFocus">My focus</label>
              <select id="hvAffFocus"><option value="">Follow my goals and cycle</option><?php foreach (Aspirations::CATEGORIES as $k => $l): ?><option value="<?= e($k) ?>"<?= Prefs::get((int) $u['id'], Alignment::PREF_FOCUS, '') === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select>
              <button type="button" class="hv-btn" id="hvAffSave">Save my focus</button>
              <a class="hv-aff-set" href="#membership" data-goto="membership">Get it sent to you each morning</a>
            </div>
          </details>
        </section>
        <script src="<?= e(av_asset('/portal/affirmation.js')) ?>" defer></script>
<?php endif; ?>
<?php
/* For you (the owner, 2026-12-27): what is waiting for this member — the holiday gift and the
   year-end letter — as cards of their own straight after the Daily Alignment, so nobody misses
   them. Each partial prints nothing outside its season; then the row is not drawn at all. */
ob_start(); ?>
<?php
/* The holiday gift (lib/HolidayGift.php, ADR 0124, ADR 0135): claim it while claims are open; once
   claimed, the card and where the gift is. Its steps are steps of the journey above. */
$hvGiftOpen = class_exists('HolidayGift') && HolidayGift::isOpen();
if ($hvGiftOpen || ($hvGift ?? null)):
    $hvGiftWin = HolidayGift::window(); $hvGiftCentre = HolidayGift::centreOf((int) $u['id']);
    $hvGiftPhone = ''; try { $hvGiftPhone = (string) (MemberSetup::state((int) $u['id'])['phone'] ?? ''); } catch (Throwable $e) {}
    $hvG = $hvGift ?? null;
    $hvGiftNeeds = []; $hvGiftLeft = 0; try { if (!$hvG) { $hvGiftNeeds = HolidayGift::needs((int) $u['id']); $hvGiftLeft = HolidayGift::left(); } } catch (Throwable $e) { error_log('[today] gift: ' . $e->getMessage()); }
    $hvGiftReady = $hvGiftNeeds && !array_filter($hvGiftNeeds, static fn($n) => !$n['done']);
    $hvGiftCard = '/portal/holiday-card.php?v=' . substr(md5(BirthdayGifts::photoUrl((int) $u['id'])), 0, 10); ?>
          <section class="hv-sum hv-gift" id="hvGift" aria-labelledby="hvGiftH" data-csrf="<?= e(function_exists('av_csrf_token') ? av_csrf_token() : '') ?>">
<?php if ($hvG && $hvG['status'] !== 'cancelled'): ?>
            <div class="hv-sum-row">
              <a class="hv-ico hv-gift-thumb" href="<?= e($hvGiftCard) ?>" download="afrovanguard-holidays.png" aria-label="Download my holiday card"><img src="<?= e($hvGiftCard) ?>" alt="" width="40" height="40" loading="lazy"></a>
              <span class="hv-item-t"><b><span class="hv-sum-h" id="hvGiftH">Your holiday gift is claimed</span></b><span class="hv-item-s"><?php
                if ($hvG['status'] === 'handed') echo 'You have received it. Thank you for this year with us.';
                elseif ($hvG['status'] === 'ready') echo $hvG['how'] === 'pickup' ? 'It is ready for you at ' . e($hvG['centre']) . '. Bring your member card when you collect it.' : 'It is on its way to you. We will call ' . e($hvG['phone']) . ' when it arrives.';
                else echo $hvG['how'] === 'pickup' ? 'We are packing it. You collect it at ' . e($hvG['centre']) . ', and we will call ' . e($hvG['phone']) . ' when it is ready.' : 'We are packing it for delivery to ' . e($hvG['city']) . '. We will call ' . e($hvG['phone']) . ' before it comes.'; ?></span></span>
            </div>
            <p class="hv-sum-acts"><a class="hv-btn hv-btn--sm" href="<?= e($hvGiftCard) ?>" download="afrovanguard-holidays.png">Download my card</a>
<?php if ($hvG['status'] === 'claimed' && $hvGiftOpen): ?>              <button type="button" class="hv-link" id="hvGiftChange">Change how I get it</button>
<?php endif; ?></p>
<?php elseif ($hvG): ?>
            <div class="hv-sum-row">
              <span class="hv-ico hv-ico--you"><?= $hvSvg('gift') ?></span>
              <span class="hv-item-t"><b><span class="hv-sum-h" id="hvGiftH">Your holiday gift</span></b><span class="hv-item-s">This claim was cancelled<?= $hvG['staff_note'] !== '' ? ': ' . e($hvG['staff_note']) : '' ?>. Ask the office if you have a question.</span></span>
            </div>
<?php elseif ($hvGiftLeft <= 0): ?>
            <div class="hv-sum-row">
              <span class="hv-ico hv-ico--you"><?= $hvSvg('gift') ?></span>
              <span class="hv-item-t"><b><span class="hv-sum-h" id="hvGiftH">Our holiday gifts</span></b><span class="hv-item-s">All <?= HolidayGift::GIFTS ?> gifts have been claimed. Thank you for every step you took with us this year, <?= e($first) ?>.</span></span>
            </div>
<?php else: $hvGiftDone = count(array_filter($hvGiftNeeds, static fn($g) => $g['done'])); $hvGiftAll = count($hvGiftNeeds); ?>
            <div class="hv-sum-row">
              <span class="hv-ico hv-ico--you"><?= $hvSvg('gift') ?></span>
              <span class="hv-item-t"><b><span class="hv-sum-h" id="hvGiftH">A holiday gift, <?= e($first) ?></span></b><span class="hv-item-s"><?= $hvGiftDone > 0 ? ($hvGiftAll - $hvGiftDone) . ' more step' . ($hvGiftAll - $hvGiftDone === 1 ? '' : 's') . ' to claim yours' : 'Finish ' . $hvGiftAll . ' of your steps to claim one' ?> · <?= $hvGiftLeft ?> still to give</span>
<?php if ($hvGiftDone > 0): ?>                <span class="hv-gift-sum"><span class="hv-gift-bar" role="progressbar" aria-valuemin="0" aria-valuemax="<?= $hvGiftAll ?>" aria-valuenow="<?= $hvGiftDone ?>" aria-label="Gift steps done"><i style="width:<?= $hvGiftAll ? round(100 * $hvGiftDone / $hvGiftAll) : 0 ?>%"></i></span><b><?= $hvGiftDone ?> of <?= $hvGiftAll ?> done</b></span>
<?php endif; ?></span>
            </div>
            <details class="hv-gift-fold"><summary>See my <?= $hvGiftAll ?> steps</summary>
            <p class="hv-cap">They are among your 12 steps: each one you finish counts for both.</p>
            <ul class="hv-steps-all hv-gift-steps">
<?php foreach ($hvGiftNeeds as $gn): $gnLink = !$gn['done'] && PortalNav::visible($gn['section'], $portalCtx); ?>
              <li class="<?= $gn['done'] ? 'is-done' : '' ?>"><b><?= $gn['done'] ? '✓ ' : '' ?><?= e($gn['stage']) ?></b><?php if ($gnLink): ?> <a class="hv-link" href="#<?= e($gn['section']) ?>" data-goto="<?= e($gn['section']) ?>"><?= e($gn['cta']) ?></a><?php endif; ?><span class="hv-cap"><?= e($gn['proof']) ?><?= $gn['done'] ? ': done' : '' ?></span></li>
<?php endforeach; ?>
            </ul>
            </details>
<?php endif; ?>
<?php if ($hvGiftOpen && ($hvG ? $hvG['status'] === 'claimed' : ($hvGiftReady && $hvGiftLeft > 0))): ?>
            <form class="hv-gift-form" id="hvGiftForm"<?= $hvG ? ' hidden' : '' ?>>
              <fieldset class="hv-gift-how"><legend>How would you like it?</legend>
<?php if ($hvGiftCentre !== ''): ?>                <label><input type="radio" name="how" value="pickup"<?= !$hvG || $hvG['how'] === 'pickup' ? ' checked' : '' ?>> Collect it at <?= e($hvGiftCentre) ?></label>
<?php endif; ?>                <label><input type="radio" name="how" value="delivery"<?= ($hvG && $hvG['how'] === 'delivery') || $hvGiftCentre === '' ? ' checked' : '' ?>> Deliver it to me</label>
              </fieldset>
              <div class="hv-gift-addr"<?= ($hvG && $hvG['how'] === 'delivery') || $hvGiftCentre === '' ? '' : ' hidden' ?>>
                <label class="hv-bday-lbl" for="hvGiftAddr">Delivery address (house number, street, a landmark)</label>
                <textarea id="hvGiftAddr" name="address" rows="2" maxlength="<?= HolidayGift::ADDRESS_MAX ?>"><?= e($hvG['address'] ?? '') ?></textarea>
                <div class="hv-bday-row">
                  <label class="hv-gift-f"><span class="hv-bday-lbl">Town or city</span><input name="city" maxlength="80" value="<?= e($hvG['city'] ?? '') ?>"></label>
                  <label class="hv-gift-f"><span class="hv-bday-lbl">State</span><input name="state" maxlength="40" value="<?= e($hvG['state'] ?? '') ?>"></label>
                </div>
              </div>
              <label class="hv-gift-f"><span class="hv-bday-lbl">Phone we call when it is ready</span><input name="phone" type="tel" maxlength="32" value="<?= e($hvG['phone'] ?? $hvGiftPhone) ?>" required></label>
              <div class="hv-bday-row"><button type="submit" class="hv-btn"><?= $hvG ? 'Save the change' : 'Claim my gift' ?></button></div>
              <p class="hv-bday-msg" aria-live="polite"></p>
            </form>
<?php endif; ?>
          </section>
          <script src="<?= e(av_asset('/portal/holiday.js')) ?>" defer></script>
<?php endif; ?>
<?php /* The year-end letter, 15 December to 6 January (lib/YearLetter.php, ADR 0097): one row of the summaries. */
if (is_file(AV_ROOT . '/portal/_year-letter.php')) require AV_ROOT . '/portal/_year-letter.php'; ?>
<?php $hvForYou = trim((string) ob_get_clean());
if ($hvForYou !== ''): ?>
        <section class="hv-foryou" aria-labelledby="hvForYouH">
          <h2 class="hv-h2" id="hvForYouH">For you</h2>
          <div class="hv-foryou-grid">
<?= $hvForYou ?>
          </div>
        </section>
<?php endif; ?>
        <div class="hv-cols">
        <div class="hv-main">

<?php
/* Birthdays (lib/BirthdayGifts.php, ADR 0093). The member's own day: their card, wishes and gifts.
   Someone near them on theirs: a wish, or a gift into their wallet (from ₦200). Shown only for a
   member who chose to share their birthday, and only to their circle, mentors and centre.
   On the day it is the news, so it sits straight under the greeting. */
$hvBdayNear = []; $hvOccMine = [];
try { if (class_exists('BirthdayGifts') && isset($u['id'])) $hvOccMine = BirthdayGifts::mineOccasions((int) $u['id']); } catch (Throwable $e) { $hvOccMine = []; }
try { if (class_exists('BirthdayGifts') && isset($u['id'])) $hvBdayNear = BirthdayGifts::celebrating((int) $u['id']); } catch (Throwable $e) { $hvBdayNear = []; }
$hvGiftFlash = (string) ($_GET['gift'] ?? '');
$hvBdayCsrf = function_exists('av_csrf_token') ? av_csrf_token() : '';
if ($hvBdayMine || $hvOccMine || $hvBdayNear || $hvGiftFlash !== ''): ?>
        <section class="hv-bday" id="hvBday" aria-labelledby="hvBdayH" data-csrf="<?= e($hvBdayCsrf) ?>">
<?php if ($hvGiftFlash === 'sent'): ?>          <p class="hv-bday-flash" role="status">Thank you. Your gift is on its way to their wallet.</p>
<?php elseif ($hvGiftFlash === 'pending'): ?>          <p class="hv-bday-flash" role="status">We have not had word of your payment yet. If you paid, it will reach them once it is confirmed.</p>
<?php endif; ?>
<?php if ($hvBdayMine): ?>
<?php $hvBdayMsg = ''; try { $hvBdayMsg = (string) BirthdayMessage::forMember((int) $u['id'])['today']; } catch (Throwable $e) {}
      $hvBdayCard = '/portal/birthday-card.php?v=' . substr(md5(BirthdayGifts::photoUrl((int) $u['id']) . '|' . $hvBdayMsg), 0, 10); $hvBdayWishN = count($hvBdayMine['wishes']); ?>
          <div class="hv-bday-me">
            <a class="hv-bday-thumb" href="<?= e($hvBdayCard) ?>" download="afrovanguard-birthday-<?= (int) $hvBdayMine['year'] ?>.png" aria-label="Download my birthday card">
              <img src="<?= e($hvBdayCard) ?>" alt="Your birthday card" width="140" height="140" loading="lazy">
            </a>
            <div class="hv-bday-body">
              <h2 id="hvBdayH" class="hv-bday-h">Happy birthday, <?= e($first) ?> 🎂</h2>
<?php if ($hvBdayMsg !== ''): ?>              <p class="hv-bday-lead"><?= e($hvBdayMsg) ?></p>
<?php endif; ?>
              <p class="hv-bday-meta"><?= $hvBdayWishN ?> wish<?= $hvBdayWishN === 1 ? '' : 'es' ?><?php if ($hvBdayMine['gifts'] > 0): ?> · <?= e(BirthdayGifts::naira($hvBdayMine['gifts_kobo'])) ?> in gifts, in your <a href="#wallet" data-goto="wallet">wallet</a><?php endif; ?></p>
              <a class="hv-btn" href="<?= e($hvBdayCard) ?>" download="afrovanguard-birthday-<?= (int) $hvBdayMine['year'] ?>.png">Download my card</a>
<?php if (!BirthdayGifts::hasPhoto((int) $u['id'])): ?>              <p class="hv-bday-note">Your card has no photo yet. <a href="#membership" data-goto="membership">Add one to your member card</a> to put your face on it.</p>
<?php endif; ?>
            </div>
          </div>
<?php if (!$hvBdayMine['shares']): ?>
          <p class="hv-bday-share"><label><input type="checkbox" id="hvBdayShare"> Let my circle, mentors and centre celebrate with me today</label> <span class="hv-bday-msg" aria-live="polite"></span></p>
<?php endif; ?>
<?php if ($hvBdayMine['wishes']): ?>
          <details class="hv-bday-fold"<?= $hvBdayWishN <= 3 ? ' open' : '' ?>>
            <summary>Wishes for you (<?= $hvBdayWishN ?>)</summary>
            <ul class="hv-bday-wishes">
<?php foreach ($hvBdayMine['wishes'] as $w): ?>              <li><b><?= e($w['from']) ?></b> <?= e($w['body']) ?></li>
<?php endforeach; ?>
            </ul>
          </details>
<?php endif; ?>
<?php endif; ?>
<?php foreach ($hvOccMine as $hvO): $hvOWishN = count($hvO['wishes']); ?>
          <div class="hv-bday-me hv-bday-me--occ">
            <div class="hv-bday-body">
              <h2 class="hv-bday-h"<?= ($hvBdayMine || $hvO !== $hvOccMine[0]) ? '' : ' id="hvBdayH"' ?>>Happy <?= e($hvO['what']) ?>, <?= e($first) ?> 🎉</h2>
<?php if ($hvO['years'] > 0): ?>              <p class="hv-bday-lead"><?= (int) $hvO['years'] ?> year<?= $hvO['years'] === 1 ? '' : 's' ?> today. Your circle, mentors and centre are celebrating with you.</p>
<?php endif; ?>
              <p class="hv-bday-meta"><?= $hvOWishN ?> wish<?= $hvOWishN === 1 ? '' : 'es' ?><?php if ($hvO['gifts'] > 0): ?> · <?= e(BirthdayGifts::naira($hvO['gifts_kobo'])) ?> in gifts, in your <a href="#wallet" data-goto="wallet">wallet</a><?php endif; ?></p>
            </div>
          </div>
<?php if ($hvO['wishes']): ?>
          <details class="hv-bday-fold"<?= $hvOWishN <= 3 ? ' open' : '' ?>>
            <summary>Wishes for you (<?= $hvOWishN ?>)</summary>
            <ul class="hv-bday-wishes">
<?php foreach ($hvO['wishes'] as $w): ?>              <li><b><?= e($w['from']) ?></b> <?= e($w['body']) ?></li>
<?php endforeach; ?>
            </ul>
          </details>
<?php endif; ?>
<?php endforeach; ?>
<?php if (($hvBdayMine || $hvOccMine) && $hvBdayNear): ?>          <p class="hv-bday-also">Also celebrating today</p>
<?php endif; ?>
<?php foreach ($hvBdayNear as $b): ?>
<?php $hvOcc = (int) $b['occasion']; $hvKey = (int) $b['id'] . ($hvOcc > 0 ? '-' . $hvOcc : '');
      $hvSugg = []; if (!$b['wished']) { try { $hvSugg = $hvOcc > 0 ? MemberOccasions::suggestions((string) $b['first'], (string) (MemberOccasions::get($hvOcc)['kind'] ?? ''), (string) $b['what'])
                                                                 : BirthdayMessage::suggestions((int) $u['id'], (int) $b['id'], (string) $b['first']); } catch (Throwable $e) {} } ?>
          <div class="hv-bday-near" data-to="<?= (int) $b['id'] ?>" data-occ="<?= $hvOcc ?>">
            <h2 class="hv-bday-h hv-bday-h--near"<?= ($hvBdayMine || $hvOccMine || $b !== $hvBdayNear[0]) ? '' : ' id="hvBdayH"' ?>>It is <?= e($b['first']) ?>’s <?= e($b['what']) ?> <?= $hvOcc > 0 ? '🎉' : '🎂' ?></h2>
<?php if ($b['wished']): ?>            <p class="hv-bday-meta">You sent a wish. Thank you.</p>
<?php else: ?>
            <form class="hv-bday-wish" data-to="<?= (int) $b['id'] ?>" data-occ="<?= $hvOcc ?>">
              <label class="hv-bday-lbl" for="hvWish<?= $hvKey ?>">Your wish for <?= e($b['first']) ?></label>
              <textarea id="hvWish<?= $hvKey ?>" rows="2" maxlength="<?= BirthdayGifts::WISH_MAX ?>" required data-sugg="<?= e((string) json_encode($hvSugg, JSON_UNESCAPED_UNICODE)) ?>"><?= e($hvSugg[0] ?? '') ?></textarea>
              <div class="hv-bday-row">
                <button type="submit" class="hv-btn">Send my wish</button>
<?php if (count($hvSugg) > 1): ?>                <button type="button" class="hv-bday-link hv-bday-next">Suggest another</button>
<?php endif; ?>
              </div>
            </form>
<?php endif; ?>
<?php if ($b['can_give']): ?>
            <details class="hv-bday-fold hv-bday-give">
              <summary><?= $b['gave'] ? 'Give another gift' : 'Add a gift to their wallet' ?></summary>
              <form class="hv-bday-gift" data-to="<?= (int) $b['id'] ?>" data-occ="<?= $hvOcc ?>">
<?php foreach ([200, 500, 1000, 2000] as $amt): ?>                <button type="button" class="hv-btn hv-bday-amt" data-naira="<?= $amt ?>">₦<?= number_format($amt) ?></button>
<?php endforeach; ?>
                <label class="hv-sr" for="hvGiftAmt<?= $hvKey ?>">Another amount in naira</label>
                <input id="hvGiftAmt<?= $hvKey ?>" type="number" min="<?= BirthdayGifts::MIN_NAIRA ?>" max="<?= BirthdayGifts::MAX_NAIRA ?>" step="1" placeholder="Other ₦">
                <button type="submit" class="hv-btn">Give this amount</button>
              </form>
            </details>
<?php endif; ?>
            <p class="hv-bday-msg" aria-live="polite"></p>
          </div>
<?php endforeach; ?>
        </section>
        <script src="<?= e(av_asset('/portal/birthday.js')) ?>" defer></script>
<?php endif; ?>

<?php /* The task bar: the way to add to the list under it. */ ?>
        <div class="hv-ask">
<?php if ($isOrg): ?>
          <form class="hv-composer" id="hvAsk" data-csrf="<?= e($collabCsrf) ?>" data-today="<?= e($todayKey) ?>" autocomplete="off" aria-label="Add a task">
            <label class="hv-sr" for="hvAskTitle">What are you working on today?</label>
            <input id="hvAskTitle" type="text" maxlength="200" placeholder="What are you working on today?" required>
            <span class="hv-composer-hint">Enter adds it · <kbd class="hv-kbd">Ctrl K</kbd> jumps</span>
            <button type="submit" aria-label="Add the task" class="hv-btn hv-btn--icon hv-composer-go"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg></button>
          </form>
          <p class="hv-ask-msg" id="hvAskMsg" role="status" aria-live="polite" hidden></p>
<?php endif; ?>
        </div>

<?php
/* ── Today: ONE list (Slack's Activity, Linear's Inbox, Things' Today) ──────────
   What is late or refused comes first; otherwise the member's next step of the twelve
   leads (a growth step before a bill that is only due), then today's plan, the rest of
   what needs them, the line written for them, the announcement, their own calendar for
   the week (portal/home.js) and the programme's next events. Each row: an icon, one
   line, one action. The first row's action is the page's one strong button, in gold. */
$hvNeedN = count($attn);
$hvAttnRow = static fn(array $a, bool $lead = true): string => $hvRow('<span class="hv-ico hv-ico--' . e($a['tone']) . '">' . $hvSvg($a['ico']) . '</span>', $a['title'],
    '<span class="hv-word hv-word--' . e($a['tone']) . '">' . e($a['chip']) . '</span> · ' . $a['sub'], $a['cta'], '#' . $a['goto'], true, '', $lead);
?>
        <section class="hv-today" aria-labelledby="hvTodayH">
          <div class="hv-today-hd">
            <h2 class="hv-h2" id="hvTodayH">Up next</h2>
<?php if ($hvNeedN): ?>            <span class="hv-cap"><?= $hvNeedN ?> need<?= $hvNeedN === 1 ? 's' : '' ?> you</span>
<?php endif; ?>
          </div>
          <ul class="hv-list" aria-label="Up next, most urgent first">
<?php
/* ── The order of the list follows what matters to the member, not which feature a row comes from
   (ADR 0137, the owner's ask of 2026-12-27). Each row gets a rank; the list is sorted on it:
     1  late, refused or happening now        (it cannot wait)
     2  the ONE growth step                   (who they are becoming moves people more than chores)
     2.5 something they started and left open (an unfinished thing pulls; it ranks above new things)
     3  what is due soon                      (a bill that is only due is 3.5 and never takes the gold)
     4  community and the people around them
     5  the rest
   Five rows show; the rest wait behind "Show N more" (fewer choices, a faster first tap). */
$hvUp = [];
foreach ($attn as $a) {
    $live = ($a['chip'] ?? '') === 'Live now';
    $social = in_array($a['goto'], ['community'], true) || $a['ico'] === 'mentor';
    $onlyDue = $a['goto'] === 'membership' && $a['tone'] !== 'bad';
    $hvUp[] = ['rank' => $a['tone'] === 'bad' || $live ? 1 : ($social ? 4 : ($onlyDue ? 3.5 : 3)),
        'row' => static fn() => $hvAttnRow($a, !$onlyDue)];
}
if ($hvStepNext) {
    /* Nearness, not distance: "1 step to your Digital Vanguard ID", and how far they have come only once it is not 0. */
    $hvReward = (string) preg_replace('/^Your\b/', 'your', (string) $hvStepNext['reward']);
    $hvUp[] = ['rank' => 2, 'row' => static fn() => $hvRow('<span class="hv-ico hv-ico--you"><b>' . (int) $hvStepNext['n'] . '</b></span>',
        e($hvStepNext['stage']),
        '<span class="hv-word hv-word--you">1 step to ' . e($hvReward) . '</span>' . ((int) $hvSteps['done'] > 0 ? ' · ' . (int) $hvSteps['done'] . ' of ' . (int) $hvSteps['total'] . ' done' : ''),
        (string) $hvStepNext['cta'], '#' . $hvStepNext['section'], true)];
}
/* Today's plan sits in the hero, as it always did (owner, 2026-12-27). */
if ($hvNotice) {
    /* The headline only: the post's first line, cut at its first sentence. The rest,
       and who wrote it, are on the reading page. */
    $hvNTitle = trim((string) strtok(trim((string) $hvNotice['body']), "\n"));
    if (preg_match('/^(.{12,}?[.!?])(?:\s|$)/u', $hvNTitle, $hvNm)) $hvNTitle = rtrim($hvNm[1], '.');
    $hvNTitle = mb_strlen($hvNTitle) > 120 ? rtrim(mb_substr($hvNTitle, 0, 118)) . '…' : $hvNTitle;
    $hvUp[] = ['rank' => 4, 'row' => static function () use ($hvNotice, $hvNTitle, $hvSvg, &$hvRowN): string { $hvRowN++; ob_start(); ?>
            <li class="hv-item hv-notice" id="hvNotice" data-id="<?= (int) $hvNotice['id'] ?>" aria-label="Announcement">
              <span class="hv-ico hv-ico--n"><?= $hvSvg('megaphone') ?></span>
              <a class="hv-item-t" href="/portal/announcement.php?id=<?= (int) $hvNotice['id'] ?>" title="<?= e($hvNTitle) ?>"><span class="hv-notice-t"><span class="hv-marq"><b><?= e($hvNTitle) ?></b><b class="hv-marq-copy" aria-hidden="true"><?= e($hvNTitle) ?></b></span></span><span class="hv-item-s"><span class="hv-word">Announcement</span> · for every member</span></a>
              <span class="hv-item-acts"><button type="button" class="hv-btn hv-btn--ghost hv-btn--icon" data-hv-dismiss aria-label="Dismiss announcement"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg></button></span>
            </li>
<?php return trim((string) ob_get_clean()); }];
}
usort($hvUp, static fn($x, $y) => $x['rank'] <=> $y['rank']);   // stable: equal ranks keep their order
$hvUpTop = array_slice($hvUp, 0, 5); $hvUpMore = array_slice($hvUp, 5);
foreach ($hvUpTop as $r) echo '            ', $r['row'](), "\n";
if (!$attn && !$hvPlanAll && !$hvStepNext): ?>
            <li class="hv-clear"><span class="hv-ico hv-ico--ok"><?= $hvSvg('check') ?></span>Nothing needs you right now.</li>
<?php endif; ?>
          </ul>
<?php if ($hvUpMore): ?>
          <details class="hv-more-rows">
            <summary class="hv-link"><span class="hv-more-n">Show <?= count($hvUpMore) ?> more</span><span class="hv-more-less">Show fewer</span></summary>
            <ul class="hv-list" aria-label="More, in the same order">
<?php foreach ($hvUpMore as $r) echo '              ', $r['row'](), "\n"; ?>
            </ul>
          </details>
<?php endif; ?>
<?php if ($isOrg): ?>
          <p class="hv-today-ft" aria-label="Shortcuts">
            <a href="#tasks" data-goto="tasks" class="hv-link">All tasks</a>
            <a href="#meetings" data-goto="meetings" class="hv-link">Calendar</a>
            <button type="button" class="hv-link" id="openMeetModal" aria-haspopup="dialog">Schedule a meeting</button>
          </p>
<?php endif; ?>
<?php if ($isOrg): ?>
          <?php /* The member's OWN calendar for the week: meetings and sessions (portal/home.js).
                   Nothing in it adds nothing; the programme's events below come from elsewhere. */ ?>
          <ol class="hv-list" id="hvWeek" data-today="<?= e($todayKey) ?>"<?= $todayEvents ? ' data-has-events="1"' : '' ?> aria-label="Your calendar this week" aria-live="polite" hidden></ol>
<?php endif; ?>
<?php /* Events come with the people taking part, so they close the column, not a row of links. */ ?>
          <div class="hv-today-hd hv-ev-hd"><h2 class="hv-h2" id="hvEvH">Coming up</h2><a href="/events/" class="hv-link">All events<span class="hv-sr"> with the community</span></a></div>
<?php if ($todayEvents): ?>
          <ol class="hv-list" aria-labelledby="hvEvH">
<?php
    /* Each event does one thing: Join from half an hour before, else Reserve, else Add to
       calendar. Its name opens the event, where the rest is; a flier shows as its picture. */
    $evTomorrow = $hvNow->modify('+1 day')->format('Y-m-d');
    foreach ($todayEvents as $ev):
        $evUrl = (string) $ev['url'];
        $evExt = ($ev['source'] ?? '') === 'gates' || preg_match('~^https?://~', $evUrl) && !str_starts_with($evUrl, rtrim((string) (defined('SITE_URL') ? SITE_URL : ''), '/') . '/');
        $evTgt = $evExt ? ' target="_blank" rel="noopener"' : '';
        $evOff = !empty($ev['cancelled']);
        $evFlag = $evOff ? 'Cancelled' : (!empty($ev['ongoing']) ? 'On now' : ((string) ($ev['date'] ?? '') === $todayKey ? 'Today' : ((string) ($ev['date'] ?? '') === $evTomorrow ? 'Tomorrow' : '')));
        $evWho = ($ev['host'] ?? '') !== 'Afrovanguard' ? (string) ($ev['host'] ?? '') : (($ev['audience'] ?? 'public') === 'org' ? 'Team only' : (($ev['audience'] ?? 'public') === 'members' ? 'Members only' : ''));
        $evImg = (string) ($ev['image'] ?? '');
        /* A time of midnight is no time at all: the date is enough. */
        $evWhen = trim((string) preg_replace('/\s*·?\s*(?:12:00\s*am|00:00)\b/i', '', (string) $ev['when'])); ?>
            <li class="hv-item hv-ag<?= $evOff ? ' is-off' : '' ?>">
<?php if ($evImg !== ''): ?>
              <a class="hv-ico hv-ag-art" href="<?= e($evUrl) ?>"<?= $evTgt ?> tabindex="-1" aria-hidden="true"><img src="<?= e($evImg) ?>" alt="" width="40" height="40" loading="lazy" decoding="async"></a>
<?php else: ?>
              <span class="hv-ico hv-ag-when<?= $evFlag === 'On now' ? ' is-live' : '' ?>" aria-hidden="true"><b><?= e((string) $ev['day']) ?></b><span><?= e((string) $ev['month']) ?></span></span>
<?php endif; ?>
              <a class="hv-item-t" href="<?= e($evUrl) ?>"<?= $evTgt ?>><b><?= e((string) $ev['title']) ?></b><span class="hv-item-s"><?php if ($evFlag !== ''): ?><span class="hv-word hv-word--<?= $evOff ? 'bad' : ($evFlag === 'On now' ? 'ok' : 'warn') ?>"><?= e($evFlag) ?></span> · <?php endif; ?><time datetime="<?= e((string) ($ev['iso'] ?? '')) ?>"><?= e($evWhen) ?></time><?= ($ev['location'] ?? '') !== '' ? ' · ' . e((string) $ev['location']) : '' ?><?= $evWho !== '' ? ' · ' . e($evWho) : '' ?></span></a>
<?php if ($evOff): ?>
              <span></span>
<?php elseif (!empty($ev['join_open'])): ?>
              <a class="hv-link hv-ev-act" href="<?= e((string) $ev['online']) ?>" target="_blank" rel="noopener">Join now<span class="hv-sr">: <?= e((string) $ev['title']) ?>, opens the call</span></a>
<?php elseif (($ev['rsvp'] ?? '') !== ''): ?>
              <a class="hv-link hv-ev-act" href="<?= e((string) $ev['rsvp']) ?>" target="_blank" rel="noopener">Reserve<span class="hv-sr">: <?= e((string) $ev['title']) ?></span></a>
<?php elseif (($ev['calendar'] ?? '') !== ''): ?>
              <a class="hv-link hv-ev-act" href="<?= e((string) $ev['calendar']) ?>" target="_blank" rel="noopener">Add to calendar<span class="hv-sr">: <?= e((string) $ev['title']) ?></span></a>
<?php else: ?>
              <span></span>
<?php endif; ?>
            </li>
<?php endforeach; ?>
          </ol>
<?php endif; ?>
        </section>
        </div>

        <div class="hv-side">

<?php
/* ── The summaries: one slim row each, the detail one tap away ─────────────────
   Your progress (the 12 steps, the record, the growth signature), Your growth (reading,
   courses, achievements), the holiday gift while it runs, and Google for those who have it. */
$hvJoin = isset($u['id']) && class_exists('MemberRoster') ? MemberRoster::joined((int) $u['id']) : ['year' => !empty($u['created_at']) ? date('Y', strtotime((string) $u['created_at']) ?: time()) : ''];
$hvCounts = array_filter([
    [$hvBooksDone, 'book read', 'books read'], [$hvCoursesDone, 'course completed', 'courses completed'],
    [$hvMentees, 'mentee guided', 'mentees guided'], [$hvMeetings, 'meeting attended', 'meetings attended'],
], static fn($c) => (int) $c[0] > 0);
$hvStepPct = $hvSteps ? (int) round(100 * $hvSteps['done'] / max(1, $hvSteps['total'])) : $hvLevelPct;
/* Said only when there is something to say: no "0 of 12", no "0 Quest points". */
/* Nearness first (the goal gradient): what the next step brings, then how far they have come. */
$hvProgNext = $hvStepNext ? '1 step to ' . preg_replace('/^Your\b/', 'your', (string) $hvStepNext['reward']) : '';
$hvProgSub = $hvSteps && $hvSteps['done'] > 0 ? (int) $hvSteps['done'] . ' of ' . (int) $hvSteps['total'] . ' steps done' . ($hvProgNext !== '' ? ' · ' . $hvProgNext : '')
    : ($hvProgNext !== '' ? ucfirst($hvProgNext) : ($hvSteps ? 'Twelve steps, each one unlocks something' : 'Level ' . $stageCode . ' · ' . $hvLevelLabel));
if ($jHavePts > 0) $hvProgSub .= ' · ' . number_format($jHavePts) . ' Quest points';
$hvChev = '<svg class="hv-chev" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg>';
?>
        <div class="hv-sums">
          <?php /* One progress row (ADR 0100): the growth signature, the 12 steps and the record were
             three blocks saying much the same. Counts of 0 are left out; the signature folds away.
             "Since" is when they joined (MemberRoster::joined, ADR 0099). */ ?>
          <details class="hv-sum hv-progress" aria-labelledby="hvJourneyH">
            <summary>
              <span class="hv-ico hv-ico--you"><?= $hvSvg('path') ?></span>
              <span class="hv-item-t"><b><span class="hv-sum-h" id="hvJourneyH">Your progress</span></b><span class="hv-item-s"><?= e($hvProgSub) ?></span><?php if ($hvStepPct > 0): ?><span class="hv-bar" aria-hidden="true"><i style="width:<?= $hvStepPct ?>%"></i></span><?php endif; ?></span>
              <?= $hvChev ?>
            </summary>
            <div class="hv-sum-body">
<?php if ((string) $hvJoin['year'] !== ''): ?>              <p class="hv-cap">Member since <?= e((string) $hvJoin['year']) ?></p>
<?php endif; ?>
<?php if ($hvSteps): ?>
              <div class="hv-steps">
                <p class="hv-steps-top"><b id="hvStepsH">Your 12 steps</b><span class="hv-cap"><?= (int) $hvSteps['done'] ?> of <?= (int) $hvSteps['total'] ?> done</span></p>
                <span class="hv-bar" role="progressbar" aria-labelledby="hvStepsH" aria-valuemin="0" aria-valuemax="<?= (int) $hvSteps['total'] ?>" aria-valuenow="<?= (int) $hvSteps['done'] ?>"><i style="width:<?= $hvStepPct ?>%"></i></span>
<?php if ($hvSteps['next']): ?>
                <ul class="hv-list hv-steps-next" aria-label="Your next best actions">
<?php foreach ($hvSteps['next'] as $st): $stLink = PortalNav::visible($st['section'], $portalCtx); ?>
                  <li class="hv-item"><span class="hv-ico hv-ico--you"><b><?= (int) $st['n'] ?></b></span><span class="hv-item-t"><b><?= e($st['stage']) ?></b><span class="hv-item-s">Unlocks: <?= e($st['reward']) ?></span></span><?php if ($stLink): ?><a class="hv-btn hv-btn--sm" href="#<?= e($st['section']) ?>" data-goto="<?= e($st['section']) ?>"><?= e($st['cta']) ?></a><?php else: ?><span></span><?php endif; ?></li>
<?php endforeach; ?>
                </ul>
<?php else: ?>
                <p>All twelve done. Keep raising people who raise others.</p>
<?php endif; ?>
                <details class="hv-how">
                  <summary>See all 12 steps</summary>
                  <ol class="hv-steps-all">
<?php foreach ($hvSteps['steps'] as $st): ?>
                    <li class="<?= $st['done'] ? 'is-done' : '' ?>"><b><?= e($st['stage']) ?></b><?= $st['done'] ? ' <span class="hv-ok-t">Done</span>' : '' ?><span class="hv-cap"><?= e($st['proof']) ?> · <?= e($st['reward']) ?></span></li>
<?php endforeach; ?>
                  </ol>
                  <p class="hv-cap">Each step ticks itself from your record. Your level stays your Quest level.</p>
                </details>
              </div>
<?php endif; ?>
<?php if ($hvCounts): ?>
              <dl class="hv-counts">
<?php foreach ($hvCounts as [$cn, $c1, $cm]): ?>
                <div><dt><?= e((int) $cn === 1 ? $c1 : $cm) ?></dt><dd class="hv-num"><?= (int) $cn ?></dd></div>
<?php endforeach; ?>
              </dl>
<?php endif; ?>
              <div class="hv-record" aria-label="Your record">
                <div class="hv-rec">
                  <span class="hv-lbl">Quest points</span>
<?php if ($jHavePts > 0): ?>                  <span class="hv-rec-n"><span class="hv-num"><?= number_format($jHavePts) ?></span><?php if ($questMonth > 0): ?><span class="hv-you-t">+<?= number_format((int) $questMonth) ?> this month</span><?php endif; ?></span>
<?php endif; ?>
<?php if ($jNeedPts !== null && $journey['next'] !== null): ?>
                  <span class="hv-bar" role="progressbar" aria-label="Quest points toward <?= e($jNextLabel) ?>" aria-valuemin="0" aria-valuemax="<?= (int) $jNeedPts ?>" aria-valuenow="<?= min((int) $jNeedPts, $jHavePts) ?>"><i style="width:<?= min(100, (int) round(100 * $jHavePts / max(1, (int) $jNeedPts))) ?>%"></i></span>
                  <span class="hv-cap"><?= $jHavePts >= (int) $jNeedPts ? 'Points reached for ' . e($jNextLabel) : '<b>' . number_format((int) $jNeedPts - $jHavePts) . '</b> to ' . e($jNextLabel) ?><?= $journey['level'] === $jBase && $hvMentees < (int) ($journey['mentees_needed'] ?? 2) ? ' · plus ' . ((int) ($journey['mentees_needed'] ?? 2) - $hvMentees) . ' more active mentee' . (((int) ($journey['mentees_needed'] ?? 2) - $hvMentees) === 1 ? '' : 's') : '' ?></span>
<?php elseif ($journey['next'] === null): ?>
                  <span class="hv-cap">The top of the pyramid</span>
<?php endif; ?>
                </div>
<?php if ($gateSum && $gateSum['counted']): ?>
                <div class="hv-rec">
                  <span class="hv-lbl">Attendance<?= $prog && !empty($prog['live']) ? ' · ' . e((string) $prog['label']) : '' ?></span>
                  <span class="hv-num"><?= (int) $gateSum['rate'] ?>%</span>
                  <span class="hv-cap hv-split"><span><b><?= (int) $gateSum['present'] ?></b> present</span><span><b class="<?= (int) $gateSum['late'] ? 'is-bad' : '' ?>"><?= (int) $gateSum['late'] ?></b> late</span><span><b><?= (int) $gateSum['excused'] ?></b> excused</span><span><b><?= (int) $gateSum['absent'] ?></b> absent</span></span>
                </div>
<?php endif; ?>
<?php if ($hvMeetings > 0 || $hvMentor): ?>
                <div class="hv-rec">
                  <span class="hv-lbl">Mentorship</span>
                  <span class="hv-num"><?= e($mentorHoursLabel) ?></span>
                  <span class="hv-cap"><?= $hvMeetings ?> session<?= $hvMeetings === 1 ? '' : 's' ?><?= $mentorStats['rate'] !== null ? ' · <span class="hv-ok-t">' . (int) $mentorStats['rate'] . '% consistent</span>' : '' ?><?= $hvMentor ? ' · ' . e((string) $hvMentor['name']) : '' ?></span>
                </div>
<?php endif; ?>
              </div>
<?php if ($hvSig): ?>
              <details class="hv-how hv-sigbox">
                <summary id="hvSigH">How you grow: your growth signature</summary>
                <ul>
<?php foreach ($hvSig as $sk => $sv): [$sl, $ss, $si] = $hvSigRows[$sk]; ?>
                  <li class="hv-sig"><i aria-hidden="true"><?= $hvSvg($si, 16) ?></i><span class="hv-sig-l"><b><?= e($sl) ?></b><span class="hv-cap"><?= e($ss) ?></span></span><span class="hv-bar" role="img" aria-label="<?= e($sl) ?> <?= $sv ?>%"><i style="width:<?= $sv ?>%"></i></span><b><?= $sv ?>%</b></li>
<?php endforeach; ?>
                </ul>
                <details class="hv-how">
                  <summary>How it’s worked out</summary>
                  <dl>
<?php foreach ($hvSig as $sk => $sv): ?>
                    <dt><?= e($hvSigRows[$sk][0]) ?></dt><dd><?= e(GrowthSignature::HOW[$sk]) ?></dd>
<?php endforeach; ?>
                  </dl>
                </details>
                <p class="hv-cap">Counted from your verified record: what was done, not a judgement of who you are.</p>
              </details>
<?php endif; ?>
              <p class="hv-sum-acts"><button type="button" class="hv-btn hv-btn--sm" data-hv-pulse aria-haspopup="dialog"><?= $hvSvg('share', 16) ?>Share my growth</button><a href="#quest" data-goto="quest" class="hv-link">See my full record</a></p>
              <p class="hv-cap">Sharing makes your Vanguard Pulse card. You check it before it goes to WhatsApp or anywhere else.</p>
            </div>
          </details>

<?php /* Your growth: reading, courses and achievements, one row each. */
$hvBookN = $hvBook ? (int) $hvBook['slot'] : 0; $hvStarted = $hvBook && (string) ($hvBook['status'] ?? 'empty') !== 'empty';
$hvGrowSub = array_filter([
    $hvCourseNow ? 'Continue your course, ' . (int) $hvCourseNow['pct'] . '% done' : '',
    $hvReads && $hvBook ? ($hvStarted ? 'Continue book ' . $hvBookN . ' of ' . NgvReading::TOTAL : 'Pick your next book') : '',
    !$hvCourseNow && $hvCoursesDone ? $hvCoursesDone . ' course' . ($hvCoursesDone === 1 ? '' : 's') . ' completed' : '',
    $hvBooksDone ? $hvBooksDone . ' book' . ($hvBooksDone === 1 ? '' : 's') . ' read' : ($certs ? $certs . ' certificate' . ($certs === 1 ? '' : 's') : ''),
]);
if (!$hvGrowSub) $hvGrowSub[] = 'Books, courses and what you achieve'; ?>
          <details class="hv-sum hv-growth" aria-labelledby="hvGrowH">
            <summary>
              <span class="hv-ico hv-ico--info"><?= $hvSvg('book') ?></span>
              <span class="hv-item-t"><b><span class="hv-sum-h" id="hvGrowH">Your growth</span></b><span class="hv-item-s"><?= e(implode(' · ', $hvGrowSub)) ?></span></span>
              <?= $hvChev ?>
            </summary>
            <ul class="hv-list hv-sum-body">
<?php ob_start(); /* the book row; printed after an unfinished course when the book is not begun */ ?>
<?php if ($hvReads && $hvBook): ?>
              <li class="hv-item" aria-labelledby="hvReadH">
                <span class="hv-ico hv-ico--info hv-cover" aria-hidden="true"><b><?= $hvBookN ?></b></span>
                <span class="hv-item-t"><b id="hvReadH">Reading: <?= $hvStarted && (string) $hvBook['title'] !== '' ? e((string) $hvBook['title']) : 'your next book' ?></b><span class="hv-item-s"><?= $hvStarted ? (((string) ($hvBook['author'] ?? '') !== '' ? e((string) $hvBook['author']) . ' · ' : '') . $hvSittings . ' sitting' . ($hvSittings === 1 ? '' : 's') . ((int) ($hvBook['chapters'] ?? 0) > 0 ? ' · ' . $hvBookPct . '% read' : '')) : 'Book ' . $hvBookN . ' of ' . NgvReading::TOTAL . ' · choose it from the list' ?></span></span>
                <a href="#<?= e($hvReadGoto) ?>" data-goto="<?= e($hvReadGoto) ?>" class="hv-btn hv-btn--sm"><?= $hvStarted ? 'Continue my book' : 'Choose a book' ?></a>
              </li>
<?php endif; $hvLiBook = (string) ob_get_clean(); if (!($hvCourseNow && !$hvStarted)) echo $hvLiBook; ?>
              <li class="hv-item" aria-labelledby="hvCourseH">
                <span class="hv-ico hv-ico--info"><?= $hvSvg('cap') ?></span>
<?php if ($hvCourseNow): ?>
                <span class="hv-item-t"><b id="hvCourseH">Course: <?= e((string) $hvCourseNow['title']) ?></b><span class="hv-item-s"><?= (int) $hvCourseNow['pct'] ?>% done · <?= $hvCoursesDone ?> completed<?= $hvCourseLast ? ', last: ' . e((string) $hvCourseLast['title']) . (!empty($hvCourseLast['certified']) ? ' with a certificate' : '') : '' ?></span></span>
                <a href="/academy/<?= e((string) $hvCourseNow['slug']) ?>/learn/" class="hv-btn hv-btn--sm">Continue the course</a>
<?php else: ?>
                <span class="hv-item-t"><b id="hvCourseH">Courses</b><span class="hv-item-s"><?= $hvCourseLast ? $hvCoursesDone . ' completed, last: ' . e((string) $hvCourseLast['title']) . (!empty($hvCourseLast['certified']) ? ' with a certificate' : '') : 'You haven’t joined a course yet.' ?></span></span>
                <a href="/academy/" class="hv-btn hv-btn--sm">Browse the Academy</a>
<?php endif; ?>
              </li>
<?php if ($hvCourseNow && !$hvStarted) echo $hvLiBook; ?>
<?php if ($hvBooksDone || $certs): ?>
              <li class="hv-item" aria-labelledby="hvAchH">
                <span class="hv-ico hv-ico--you"><?= $hvSvg('medal') ?></span>
                <span class="hv-item-t"><b id="hvAchH">Achievements: <?= $hvBooksDone ? $hvBooksDone . ' book' . ($hvBooksDone === 1 ? '' : 's') . ' read' : $certs . ' certificate' . ($certs === 1 ? '' : 's') ?><?php if ($hvLastVerified !== '' && strtotime($hvLastVerified) >= time() - 14 * 86400): ?> <span class="hv-word hv-word--you">New</span><?php endif; ?></b><span class="hv-item-s"><?= $hvBooksDone ? 'Verified' . ($hvLastVerified !== '' ? ' ' . e(date('j M', strtotime($hvLastVerified))) : '') . ' by ' . ($isNgv ? 'your track lead' : 'the reading checker') : 'From the Academy' ?> · you see the card before anything is shared</span></span>
                <button type="button" class="hv-btn hv-btn--sm" data-hv-pulse aria-haspopup="dialog">Share my card</button>
              </li>
<?php endif; ?>
              <li class="hv-sum-more"><a href="#learning" data-goto="learning" class="hv-link">All courses</a><?php if ($hvReads): ?><a href="#<?= e($hvReadGoto) ?>" data-goto="<?= e($hvReadGoto) ?>" class="hv-link">The reading shelf</a><?php endif; ?><a href="#quest" data-goto="quest" class="hv-link">All achievements</a></li>
            </ul>
          </details>

<?php if ($isOrg && ($google['oauth'] || $google['org'])):
    /* Google, on Today (lib/GoogleHub.php). Filled by portal/google.js
       from /portal/workspace.php?action=me once connected. */
    $gDomain = (string) $google['domain'];
    $gAct = [
        ['Compose', av_ws_link('AV_WS_MAIL_URL', 'https://mail.google.com/a/' . $gDomain) . '#compose'],
        ['New doc', 'https://docs.google.com/document/create'],
        ['New event', 'https://calendar.google.com/calendar/u/0/r/eventedit'],
        ['Start a Meet', 'https://meet.google.com/new'],
    ];
?>
          <details class="hv-sum" id="avpGoogleCard" aria-labelledby="avpGoogleH">
            <summary>
              <span class="hv-ico hv-ico--n"><?= $hvSvg('google') ?></span>
              <span class="hv-item-t"><b><span class="hv-sum-h" id="avpGoogleH">Google</span></b><span class="hv-item-s"><?= $google['connected'] ? '<span class="hv-word hv-word--ok">Connected</span> · ' . e($google['email']) : 'Mail, calendar, Drive and Chat' ?></span></span>
              <?= $hvChev ?>
            </summary>
            <div class="hv-sum-body">
<?php if ($google['connected']): ?>
              <div class="hv-g-kpis" id="gKpis">
                <div><span>Unread mail</span><b class="av-num" id="gUnread">—</b></div>
                <div><span>Next event</span><b id="gNext">—</b><small id="gNextWhen"></small></div>
                <div><span>Recent files</span><b class="av-num" id="gFileCount">—</b></div>
              </div>
              <div class="hv-g-cols">
                <div><h3>Inbox</h3><ul class="avp-g-list" id="gMail" aria-live="polite"><li class="avp-g-empty">Loading…</li></ul></div>
                <div><h3>Coming up</h3><ul class="avp-g-list" id="gEvents"><li class="avp-g-empty">Loading…</li></ul></div>
                <div><h3>Recent files</h3><ul class="avp-g-list" id="gFiles"><li class="avp-g-empty">Loading…</li></ul></div>
              </div>
              <div class="hv-acts">
<?php foreach ($gAct as [$gl, $gu]): ?>
                <a class="hv-btn hv-btn--sm" href="<?= e($gu) ?>" target="_blank" rel="noopener noreferrer"><?= e($gl) ?> <span aria-hidden="true">↗</span></a>
<?php endforeach; ?>
                <a class="hv-btn hv-btn--sm" href="#chat" data-goto="chat">Google Chat in Team Chat</a>
              </div>
<?php elseif ($google['oauth']): ?>
              <p>Connect your Google account to see your inbox, what is coming up in your calendar and your recent Drive files here, and your Google Chat spaces in Team Chat. You sign in with Google once and can disconnect at any time.</p>
              <p><a class="hv-btn hv-btn--sm" href="<?= e($google['connect']) ?>">Connect Google</a></p>
<?php else: ?>
              <p>Your own Google account cannot be connected here yet<?= $google['admin'] ? ': ' . e($google['problem']) : '. An administrator needs to switch it on' ?>. The Google apps are in the Suite.</p>
              <p><a class="hv-btn hv-btn--sm" href="#tools" data-goto="tools">Open the Suite</a></p>
<?php endif; ?>
            </div>
          </details>
<?php endif; ?>

        </div>
        </div>
        </div>

<?php
$pulse = [
    'name' => trim((string) $u['name']), 'initials' => $pInitials, 'photo' => $hvPhoto,
    'level' => $stageCode, 'level_label' => $hvLevelLabel, 'pct' => $hvLevelPct, 'next_label' => $journey['next'] !== null ? $jNextLabel : '',
    'week' => 'Week ' . (int) $hvNow->format('W') . ' · ' . $hvNow->format('M Y'),
    'books' => $hvBooksDone, 'books_total' => NgvReading::TOTAL, 'courses' => $hvCoursesDone,
    'meetings' => $hvMeetings, 'meet_rate' => $mentorStats['rate'] !== null ? (int) $mentorStats['rate'] : null,
    'mentees' => $hvMentees, 'invite' => (string) ($journey['invite_url'] ?? ''),
];
require dirname(__DIR__) . '/_pulse-card.php';
?>
      </section>
