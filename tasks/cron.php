<?php
/**
 * tasks/cron.php — web-triggerable maintenance runner for hosts WITHOUT shell
 * cron (shared cPanel, no SSH). Authenticate with a secret key, then it drives
 * the webhook delivery/retry queue (and any future periodic jobs).
 *
 * Why this exists: db/webhooks_run.php is CLI-only and db/ is web-denied, so a
 * site with no SSH/cron had no way to retry failed webhook deliveries. Point a
 * scheduler at THIS url every few minutes — either:
 *   • a free external cron (cron-job.org, UptimeRobot, EasyCron), or
 *   • a cPanel "Cron Jobs" entry (every ~5 min) that curls it:
 *       curl -fsS "https://your-site/tasks/cron.php?key=YOUR_KEY"
 *
 *   GET /tasks/cron.php?key=SECRET[&max=50]   →  {ok:true, webhooks:{processed,ok}}
 *   (the key may also be sent as the header  X-AV-Cron-Key: SECRET)
 *
 * The key: AV_CRON_KEY, else one derived from the site's secret (av_cron_key();
 * a superadmin sees it, with the whole command, in the Studio → Meeting Recorder
 * page). The admin token is NOT accepted any more: a cron key ends up in
 * scheduler commands and server logs, and the admin token is a superadmin login.
 * Prefer the header (it stays out of access logs):
 *   curl -fsS -H "X-AV-Cron-Key: SECRET" https://site/tasks/cron.php
 * CLI still works:  php tasks/cron.php [max]
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';

$cli = PHP_SAPI === 'cli';
if (!$cli) {
    header('Content-Type: application/json; charset=utf-8');
    header('X-Robots-Tag: noindex');
    header('X-Content-Type-Options: nosniff');
    $want = (string) av_cron_key()['key'];
    if (strlen($want) < 8) {
        http_response_code(503);
        echo json_encode(['ok' => false, 'error' => 'Cron key not configured. Set AV_CRON_KEY to a random 8+ char string, or set APP_KEY so one can be derived.']);
        exit;
    }
    $key = (string) ($_SERVER['HTTP_X_AV_CRON_KEY'] ?? ($_GET['key'] ?? ''));
    /* Counted BEFORE the key is compared: after it, the limit only ever saw
       correct keys and guessing an 8-character key was unlimited. */
    if (function_exists('av_rate_ok') && !av_rate_ok('cron_web', 30, 60)) { http_response_code(429); echo json_encode(['ok' => false, 'error' => 'Rate limited.']); exit; }
    if (!hash_equals($want, $key)) {
        // Say why, once, to a scheduler still sending the old admin token — so the cron does not just go quiet.
        $old = defined('ADMIN_TOKEN') && (string) ADMIN_TOKEN !== '' && hash_equals((string) ADMIN_TOKEN, $key);
        if ($old) error_log('[cron] refused the admin token as a cron key; the scheduler needs the new key (Studio → Meeting Recorder)');
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => $old ? 'The admin token is no longer accepted as the cron key. A superadmin finds the new cron command in the Studio → Meeting Recorder page.' : 'Forbidden.']);
        exit;
    }
}

/* A web cron that hangs up must not kill the run half-way through a send, and the sends need longer
   than a short host default where the host allows it. Engage stops starting new members before the
   limit (Engage::deadline) and the next run carries on. */
ignore_user_abort(true);
if (function_exists('set_time_limit')) @set_time_limit(120);

$max = $cli
    ? (isset($argv[1]) && ctype_digit((string) $argv[1]) ? (int) $argv[1] : 50)
    : ((isset($_GET['max']) && ctype_digit((string) $_GET['max'])) ? max(1, min(200, (int) $_GET['max'])) : 50);

$result = ['ok' => true, 'at' => gmdate('c')];
/* The schema ladder (lib/Migrations.php) first: whatever runs after it may need what a new migration adds.
   A deploy runs `php tools/migrate.php up` too; this catches a deploy that forgot. */
try {
    require_once AV_ROOT . '/lib/Migrations.php';
    $mig = Migrations::up();
    $result['migrations'] = $mig['ok'] ? ['ran' => count($mig['ran'])] : ['ok' => false, 'error' => $mig['error']];
    if (!$mig['ok']) error_log('[cron] migrations: ' . $mig['error']);
} catch (Throwable $e) { $result['migrations'] = ['ok' => false, 'error' => $e->getMessage()]; error_log('[cron] migrations: ' . $e->getMessage()); }
/* The heartbeat: health.php reads it, and a long gap is reported to the Super Admins (lib/CronHeartbeat.php). */
try { require_once AV_ROOT . '/lib/CronHeartbeat.php'; $result['heartbeat'] = CronHeartbeat::beat(); }
catch (Throwable $e) { error_log('[cron] heartbeat: ' . $e->getMessage()); }
if (class_exists('Webhooks')) {
    try { $result['webhooks'] = Webhooks::runQueue($max); }
    catch (Throwable $e) { $result['ok'] = false; $result['error'] = $e->getMessage(); error_log('[cron] webhooks: ' . $e->getMessage()); }
}

/* Content the Studio scheduled (lib/Cms.php): published when its time comes. */
if (class_exists('Cms')) {
    try { $due = Cms::runDue(); if ($due) $result['content_published'] = $due; }
    catch (Throwable $e) { error_log('[cron] content: ' . $e->getMessage()); }
}

/* Every tick: finish the payments CACENTRE's checkout took that nobody came
   back to tell us about. Our own Paystack retries a webhook until it is
   acknowledged; CACENTRE's checkout is a pull API and pushes nothing, so a
   payer who pays and closes the tab would otherwise be left with the money
   taken and the account still asking for it. It only reads and every
   finaliser it calls is idempotent. */
if (class_exists('LmsRepository') && class_exists('CfisCheckout') && CfisCheckout::configured()) {
    try { $result['hosted_payments'] = (new LmsRepository())->sweepHostedPayments($max); }
    catch (Throwable $e) { error_log('[cron] hosted payments: ' . $e->getMessage()); }
}

/* Every tick: finance requests members made while finance was not connected
   or not answering go now, if it can take them (lib/CfisRequests.php). */
if (class_exists('CfisRequests') && CfisRequests::configured()) {
    try { $result['finance_requests'] = CfisRequests::sendPending(); }
    catch (Throwable $e) { error_log('[cron] finance requests: ' . $e->getMessage()); }
}

// Every tick: turn due reminders + imminent sessions into notifications
// (idempotent via dedupe keys; emails too when a Mailer is configured).
if (class_exists('Notifications')) {
    try { $result['notifications'] = Notifications::dispatchDue(); }
    catch (Throwable $e) { error_log('[cron] notifications: ' . $e->getMessage()); }
}

// Every tick: the VanQuest onboarding mail, fifteen minutes after a seat is confirmed.
try { $result['vanquest'] = VanQuest::tick(50); }
catch (Throwable $e) { error_log('[cron] vanquest: ' . $e->getMessage()); }

// Every tick: send the AI notetaker into meetings that are about to start.
// Covers providers that cannot be told to join later, and retries any dispatch
// that failed when the meeting was scheduled — otherwise a bot that could not be
// created (provider down, link not yet provisioned) would simply never arrive.
if (class_exists('Meetings')) {
    try { $result['meeting_bots'] = Meetings::dispatchDueBots(); }
    catch (Throwable $e) { error_log('[cron] meeting bots: ' . $e->getMessage()); }
}
// The Meeting Recorder extension: transcribe uploaded segments, one at a time
// within the tick's budget (a shared host's web-cron is short), then write the
// minutes for recordings that are complete and delete audio past retention.
if (class_exists('Recorder')) {
    try { $result['recorder'] = Recorder::sweep(20); }
    catch (Throwable $e) { error_log('[cron] recorder: ' . $e->getMessage()); }
}
// Collect transcripts from bots that have finished. Polling rather than waiting
// for a webhook means a site on shared hosting needs no public callback URL.
if (class_exists('Meetings')) {
    try { $result['bot_transcripts'] = Meetings::pollBotTranscripts(); }
    catch (Throwable $e) { error_log('[cron] bot transcripts: ' . $e->getMessage()); }
}

// NextGen Vanguard money: bring charges up to date, chase what is outstanding,
// and say once a month if the amounts have gone a year without a review. All
// three are bounded per tick and idempotent — the accrual cannot charge the same
// month twice, and the per-participant cadence gate decides who is reminded, not
// this schedule. No-ops entirely while NGV fees are switched off.
if (class_exists('NgvLedger')) {
    try { $result['ngv_fees'] = NgvLedger::cronTick(); }
    catch (Throwable $e) { error_log('[cron] ngv fees: ' . $e->getMessage()); }
}

// Finish any appeal update still part-way through its donor mailing. The
// console sends the first batch so staff see it working; the rest drains here,
// because a shared host meters outbound mail by the hour and a nonprofit that
// spends the whole allowance announcing a milestone has also stopped its own
// password resets. Deduped per (update, recipient), so this never writes to
// anybody twice however often it runs.
if (class_exists('Appeals')) {
    try { $result['appeals'] = Appeals::cronTick(); }
    catch (Throwable $e) { error_log('[cron] appeals: ' . $e->getMessage()); }
}

/* The Academy's reminders. These used to sit inside the donor-mailing (Appeals)
   block above, so they would have stopped if that class failed to load. */
if (class_exists('LmsDrip')) {
    /* The Academy's time-driven emails: a lesson unlocking, a course left
       sitting for a week, a live class tomorrow. Each records what it has
       sent, so running this every five minutes still mails each learner
       once (lib/LmsDrip.php). */
    try { $result['academy_drip'] = LmsDrip::cronTick(); }
    catch (Throwable $e) { $result['academy_drip_error'] = $e->getMessage(); error_log('[cron] academy drip: ' . $e->getMessage()); }

    /* Academy grading (lib/GradingWork.php): each course team's daily digest
       of work waiting to be marked, and the day-before reminder for a booked
       live assessment. Both are claimed in the database before they send
       (grading_digests per course per Lagos day; live_bookings.reminded_at),
       so a five-minute cron sends each once. */
    try { $result['academy_grading'] = GradingWork::cronTick(); }
    catch (Throwable $e) { error_log('[cron] academy grading: ' . $e->getMessage()); }

    /* Instructors being assessed: the one "give feedback on your course"
       reminder per learner per course (claimed in feedback_prompts) and the day-before
       reminder of an observation's follow-up (claimed in
       teaching_observations.followup_reminded_at). Both send once. */
    try { $result['academy_feedback_reminders'] = LearnerFeedback::remind(); }
    catch (Throwable $e) { error_log('[cron] academy feedback reminders: ' . $e->getMessage()); }
    try { $result['academy_observation_followups'] = Observations::remindFollowUps(); }
    catch (Throwable $e) { error_log('[cron] academy observation follow-ups: ' . $e->getMessage()); }

}

/* Reminders (lib/Nudges.php): dues ending, an offline exception running out,
   and the daily list of what is waiting for staff. Each sent once. */
if (class_exists('Nudges')) {
    try { $result['nudges'] = Nudges::cronTick(); }
    catch (Throwable $e) { error_log('[cron] nudges: ' . $e->getMessage()); }
}

/* Member messages (lib/Engage.php): fix today's affirmation, send it to those who
   asked at their own time, the onboarding steps and Monday's approved digest, each
   once; warn both publishers when the queue runs short. */
if (class_exists('Engage')) {
    /* Meta's decisions on our WhatsApp templates, once a day, before sending: an approved new wording is used at once. */
    try { $result['wa_templates'] = EngageTemplates::dailyMetaCheck(); } catch (Throwable $e) { error_log('[cron] wa templates: ' . $e->getMessage()); }
    try { $result['member_messages'] = Engage::cronTick(); }
    catch (Throwable $e) { error_log('[cron] member messages: ' . $e->getMessage()); }
}

// Taking a break (lib/MemberBreak.php, ADR 0034): once a day, after the engagement levels
// are recomputed — the re-engagement message at 75 quiet days, the break at 90, and the
// end of an automatic break once the member is active again.
if (class_exists('MemberBreak') && class_exists('Engage')) {
    $breakDay = Engage::hqToday();
    if ((string) Database::metaGet('member_break_day') !== $breakDay && date('H') >= '11') {
        try { $result['member_breaks'] = MemberBreak::tick($breakDay); Database::metaSet('member_break_day', $breakDay); }
        catch (Throwable $e) { error_log('[cron] member breaks: ' . $e->getMessage()); }
    }
}

// The CACENTRE gate: mark the absences of programme days that have ended.
// Remembers how far it has swept, so every tick after the first of a day is a
// no-op, and does nothing at all until "Mark absences" is switched on.
if (class_exists('GateAttendance')) {
    try { $result['gate_absences'] = GateAttendance::sweep(); }
    catch (Throwable $e) { error_log('[cron] gate absences: ' . $e->getMessage()); }
}

// G-1: chase overdue commitments. Deduped per commitment per day inside
// Commitments::sweepOverdue(), so a stuck commitment nudges once daily rather than
// on every tick. Independent of Mentorship — commitments also come from meetings.
if (class_exists('Commitments')) {
    try { $result['commitments_overdue'] = Commitments::sweepOverdue(); }
    catch (Throwable $e) { error_log('[cron] commitments: ' . $e->getMessage()); }
}

// COI Phase 2: once per held Influence Session, a mid-week reminder to check in
// on a COI partner's commitment (CircleSessions::nudgePartners()).
if (class_exists('CircleSessions')) {
    try { $result['circle_nudges'] = CircleSessions::nudgePartners(); }
    catch (Throwable $e) { error_log('[cron] circle nudges: ' . $e->getMessage()); }
}

// The generational COI model (ADR 0141): once a day the site places everyone
// waiting in a circle, and hands a circle with no session in three half-months
// to its most consistent member.
if (class_exists('Circles')) {
    try { $result['circles_daily'] = Circles::daily(); }
    catch (Throwable $e) { $result['circles_daily'] = 'error'; error_log('[cron] circles daily: ' . $e->getMessage()); }
}
// A circle member who has stalled on their first five steps gets one reminder a
// week for the next step, at most three times for the same step (ADR 0039).
if (class_exists('CoiOnboarding')) {
    try { $result['coi_onboarding_nudges'] = CoiOnboarding::nudge(); }
    catch (Throwable $e) { $result['coi_onboarding_nudges'] = 'error: ' . $e->getMessage(); }
}

// COI Phase 5: open Influence Reports when a programme session ends, and make
// final the ones whose 14-day review is over with no open correction.
if (class_exists('InfluenceReports')) {
    try { $result['influence_reports'] = InfluenceReports::sweep(); }
    catch (Throwable $e) { error_log('[cron] influence reports: ' . $e->getMessage()); }
}

// Mentorship sessions run their own Meet links, so they need the same sweep.
if (class_exists('Mentorship')) {
    try { $result['session_bots'] = Mentorship::dispatchDueSessionBots(); }
    catch (Throwable $e) { error_log('[cron] session bots: ' . $e->getMessage()); }
    // And their transcripts are collected by polling, as meetings' are. Without a
    // notetaker configured both calls return 0 at once.
    try { $result['session_transcripts'] = Mentorship::pollSessionBotTranscripts(); }
    catch (Throwable $e) { error_log('[cron] session transcripts: ' . $e->getMessage()); }
    /* A session on Google Meet transcribes itself; its transcript is read back as its minutes. */
    try { $result['session_google_transcripts'] = Mentorship::pullGoogleTranscripts(); }
    catch (Throwable $e) { error_log('[cron] session google transcripts: ' . $e->getMessage()); }
}

// The accountability pass (report §13, §14): remind the meetings coming due,
// chase the pairings with nothing booked, and walk the escalation ladder for
// meetings nobody recorded. Self-limiting to one run per UTC day, so it is safe
// on a five-minute tick; pass force only from the Studio.
// AiOps::run() wraps each rung with the heartbeat the AI Ops board reads, and
// keeps the try/catch that stops one broken rung ending the tick. It is the only
// way these are called so that a rung added later cannot arrive without one —
// every feature below is silent and self-limiting by design, which means a dead
// cron and a quiet week are indistinguishable without this.
if (class_exists('Accountability')) {
    $result['accountability'] = AiOps::run('accountability', static fn() => Accountability::sweep());
}

// Report §7: propose an agenda for any meeting that has none. Files a draft for
// the chair and asks once — it never writes the agenda itself.
if (class_exists('Agenda')) {
    $result['agendas'] = AiOps::run('agendas', static fn() => Agenda::sweep());
}

// Report §10: warn a running meeting as it nears its scheduled end. Only fires
// a mark inside its tolerance window — a late "5 minutes left" is worse than
// none. The portal countdown is the exact channel; this reaches people who are
// not looking at it.
if (class_exists('MeetingClock')) {
    $result['meeting_clock'] = AiOps::run('meeting_clock', static fn() => MeetingClock::sweep());
}

// Meetings run themselves: who is in the call (Google Meet) while it is on,
// the transcript and attendance once it ends, the day-before and hour-before
// reminders, the minutes drafted for the secretary and chased when late.
if (class_exists('MeetingMinutes')) {
    $result['meetings_live'] = AiOps::run('meetings_live', static fn() => MeetingMinutes::sweep());
}
// Google Meet upkeep: a Meet link Calendar had not made yet, Google's own
// recording/transcript/notes switched on where it is not yet; Google's live
// events drained from Pub/Sub, and the events subscription kept alive.
if (class_exists('Meetings')) {
    try { $result['meet_upkeep'] = Meetings::meetUpkeep(); } catch (Throwable $e) { $result['meet_upkeep'] = ['error' => $e->getMessage()]; }
}
if (class_exists('MeetEvents') && MeetEvents::configured()) {
    try { $result['meet_events_sub'] = MeetEvents::renewIfDue(); $result['meet_events'] = MeetEvents::drain(); }
    catch (Throwable $e) { $result['meet_events'] = ['error' => $e->getMessage()]; }
}

// The CACENTRE CRM's Audience: subscribers, givers and enquiries pushed (signed).
if (class_exists('CrmAudiencePush')) {
    try { $result['crm_audience'] = CrmAudiencePush::run(); } catch (Throwable $e) { $result['crm_audience'] = ['ok' => false, 'error' => $e->getMessage()]; }
}

// Volunteers: NGG's list refreshed every six hours; tomorrow's opportunities reminded.
if (class_exists('NggVolunteers')) {
    try { $result['ngg_volunteers'] = NggVolunteers::syncIfDue(); } catch (Throwable $e) { $result['ngg_volunteers'] = ['ok' => false, 'error' => $e->getMessage()]; }
}
/* CACENTRE's goals: mirrored here, their steps planned and counted toward the owner's week (lib/CacGoals.php). */
if (class_exists('CacGoals')) {
    try { $cg = CacGoals::syncIfDue(); if ($cg !== null) $result['cac_goals'] = $cg; }
    catch (Throwable $e) { error_log('[cron] cac goals: ' . $e->getMessage()); }
}
/* Tasks come from goals: an open goal with nothing open under it is planned (lib/GoalPlanner.php). */
if (class_exists('GoalPlanner')) {
    try { $gp = GoalPlanner::sweep(); if (!empty($gp['planned'])) $result['goals_planned'] = $gp; }
    catch (Throwable $e) { error_log('[cron] goal planner: ' . $e->getMessage()); }
}
/* A pool task nobody took in tasks.auto_assign_hours goes to whoever fits it best (lib/TaskMatch.php). */
if (class_exists('TaskMatch')) {
    try { $aa = TaskMatch::autoAssign(); if (!empty($aa['assigned']) || !empty($aa['left'])) $result['tasks_auto_assigned'] = $aa; }
    catch (Throwable $e) { error_log('[cron] auto-assign: ' . $e->getMessage()); }
}
/* The day's tasks — done, undone, unclaimed — to whoever hands out work, once each evening (lib/TaskReport.php). */
if (class_exists('TaskReport')) {
    try { $tr = TaskReport::sendIfDue(); if ($tr !== null) $result['task_report'] = $tr; }
    catch (Throwable $e) { error_log('[cron] task report: ' . $e->getMessage()); }
}
/* Ticks on tasks that count toward a CACENTRE commitment, not sent at the time (lib/CacWeek.php). */
if (class_exists('CacWeek') && CacWeek::ready()) {
    try { $result['cac_week_retried'] = CacWeek::retryPending(); } catch (Throwable $e) { $result['cac_week_retried'] = $e->getMessage(); }
}
if (class_exists('VolunteerWork')) {
    try { $result['opportunity_reminders'] = VolunteerWork::sweep(); } catch (Throwable $e) {}
}

// Report §20: write the case for anyone the rules engine now rates as ready,
// and tell leadership. One review per member per target level.
if (class_exists('Promotion')) {
    $result['promotions'] = AiOps::run('promotions', static fn() => Promotion::sweep());
}
/* The Pyramid Manual's "loss of current level" for 30 days' inactivity — raised
   as a suggestion for the committee, once a day (lib/QuestLadder.php). */
if (class_exists('QuestLadder')) {
    $result['quest_ladder'] = AiOps::run('quest_ladder', static fn() => QuestLadder::sweep());
}
/* The Pyramid Manual's Section 3: a balance past its day brings a suspension and
   a fine — suggested, once a day, while the reconciliation is switched on. */
if (class_exists('QuestMoney')) {
    $result['quest_money'] = AiOps::run('quest_money', static fn() => QuestMoney::sweep());
}
/* Sanctions waiting past their notice and decision window go to the
   superadmins, so nothing waits for ever (docs/enforcement.md, phase 2). */
/* A safeguarding concern unopened for 24 hours goes to the director and the
   superadmins not named in it (lib/Safeguarding.php). */
if (class_exists('Safeguarding')) {
    try { $result['safeguarding'] = Safeguarding::sweep(); } catch (Throwable $e) { $result['safeguarding_error'] = $e->getMessage(); }
}
if (class_exists('Sanctions')) {
    try { $result['sanctions'] = Sanctions::sweep() + Sanctions::sweepReviews(); } catch (Throwable $e) { $result['sanctions_error'] = $e->getMessage(); }
}

// The Wi-Fi: CACENTRE runs it, and this sends it our members and our say about
// each (lib/CacWifi.php), so a member who leaves loses Wi-Fi there. Every
// quarter hour — the first tick in each 15-minute slot — not every tick.
if (class_exists('CacWifi')) {
    $result['wifi'] = AiOps::run('wifi', static fn() => (int) date('i') % 15 < 5 ? CacWifi::push() + ['startMail' => CacWifi::mailStartCodes()] : ['skipped' => 'not this quarter hour']);
}

// The leadership brief (report §21). Weekly and monthly, each self-limiting to
// one per period, so a five-minute tick produces one brief a week — not 2,016.
if (class_exists('Brief')) {
    // One heartbeat for both periods: the board asks "is the brief running",
    // not "did the monthly one skip", and a skip is recorded in the detail.
    AiOps::run('brief', static function () use (&$result) {
        $wrote = [];
        foreach (['week', 'month'] as $bp) {
            $r = Brief::generate($bp);
            if (!empty($r['skipped'])) continue;
            $result['brief_' . $bp] = (int) ($r['id'] ?? 0);
            $wrote[] = $bp === 'week' ? 'the weekly brief' : 'the monthly brief';
        }
        // A run that happened and found nothing due is not the same as a run
        // that did not happen. Both are recorded; only one reads as activity.
        return $wrote
            ? ['wrote' => implode(' and ', $wrote), 'skipped' => false]
            : ['skipped' => true, 'why' => 'no brief was due'];
    });
}

/* Google Workspace. Both of these were reachable only from tools/gws-*.php on
   the command line, on a host with no shell: push channels Google expires
   after about a week were never renewed, so real-time Calendar/Drive updates
   stopped seven days after anybody connected, and the directory sync the docs
   describe as nightly never ran at all. */
if (class_exists('GoogleWatch') && class_exists('GoogleWorkspaceUser') && GoogleWorkspaceUser::configured()) {
    try { $w = GoogleWatch::renewExpiring(); if ($w['renewed'] || $w['failed']) $result['google_watch'] = $w; }
    catch (Throwable $e) { error_log('[cron] google watch: ' . $e->getMessage()); }
}
if (class_exists('GoogleWorkspace') && GoogleWorkspace::directorySyncDue()) {
    try { $result['google_directory'] = GoogleWorkspace::runDirectorySync(); }
    catch (Throwable $e) { error_log('[cron] google directory: ' . $e->getMessage()); }
}

// Every tick: one page of this site's roster to CACENTRE's person directory —
// the portal members and the Studio admins, so one human is one record across
// the estate's five apps instead of twelve unrelated rows. We push; CACENTRE
// reads nothing of ours (CFIS ADR 22's posture, applied to people instead of
// money). Bounded to one batch per tick and idempotent: every row upserts on
// its source key, and the cursor only advances on a push that was accepted.
//
// No heartbeat wrapper here, unlike the AI rungs below, and deliberately: a
// push that silently stops is detected on the RECEIVING side, where
// DirectorySync already marks an app that has gone quiet for ten days and
// names it on the directory's own screen. A property cannot reliably report
// its own silence; the thing waiting to hear from it can.
//
// Does nothing at all until DIR_PUSH_SECRET_AVG is set.
if (class_exists('DirectoryPush') && DirectoryPush::ready()) {
    try { $result['directory_push'] = DirectoryPush::tick(); }
    catch (Throwable $e) { error_log('[cron] directory push: ' . $e->getMessage()); }
}

// Every tick: send a few of whatever CACENTRE handed us.
//
// The two sites are metered separately by their hosts, so this is the half of
// the organisation's outbound allowance that used to go unused while CACENTRE
// spent its own. A queue that drains rather than a send in one request, for
// Appeals' reason: a shared host meters by the hour, and a job that spends the
// whole window has also stopped this site's password resets and receipts.
//
// Everything here goes out under THIS SITE's name, which is the name the
// recipient signed up under. Nothing happens until CACENTRE offers a batch.
if (class_exists('CacMail')) {
    try { $result['cac_mail'] = CacMail::drain(); }
    catch (Throwable $e) { error_log('[cron] cac mail: ' . $e->getMessage()); }
}

// Daily: email today's birthday people (idempotent — safe to run every tick).
if (is_file(AV_ROOT . '/lib/people.php')) {
    require_once AV_ROOT . '/lib/people.php';
    if (function_exists('av_birthday_emails_run')) {
        try { $result['birthdays'] = av_birthday_emails_run(Database::pdo()); }
        catch (Throwable $e) { error_log('[cron] birthdays: ' . $e->getMessage()); }
    }
}
// …and members' (lib/Birthdays): once each per day, and never a second letter
// to somebody the team email above has already written to.
if (class_exists('Birthdays')) {
    try { $result['member_birthdays'] = Birthdays::emailToday(); }
    catch (Throwable $e) { error_log('[cron] member birthdays: ' . $e->getMessage()); }
    /* Birthday wishes the AI could not check when sent: ask again (ADR 0109). */
    try { $result['birthday_wishes_checked'] = BirthdayGifts::moderateHeld(); }
    catch (Throwable $e) { error_log('[cron] wish moderation: ' . $e->getMessage()); }
    /* Profile changes the AI could not read when sent: ask again (ADR 0146). */
    try { $result['profile_changes_checked'] = ProfileReview::retryHeld(); }
    catch (Throwable $e) { error_log('[cron] profile changes: ' . $e->getMessage()); }
}
/* …and the other days worth celebrating (lib/Milestones): once a day, not every tick. */
if (class_exists('Milestones')) {
    try {
        $msDay = function_exists('av_today_tz') ? av_today_tz() : gmdate('Y-m-d');
        if ((string) (Database::metaGet('milestones_swept') ?? '') !== $msDay) {
            Database::metaSet('milestones_swept', $msDay);
            $result['milestones'] = Milestones::sweep($msDay);
        }
    } catch (Throwable $e) { error_log('[cron] milestones: ' . $e->getMessage()); }
}
/* Quarterly commitment certificates (lib/MeetingDiary.php, ADR 0024): once a quarter
   has ended, everyone whose commitment (meetings plus tasks) reached 50% — CPI 500 —
   gets its certificate. Once a day it checks the quarter just gone; issuing is
   once per member and quarter, so a second run adds only the newly eligible. */
if (class_exists('MeetingDiary')) {
    try {
        $mdDay = function_exists('av_today_tz') ? av_today_tz() : gmdate('Y-m-d');
        if ((string) (Database::metaGet('commitment_certs_day') ?? '') !== $mdDay) {
            Database::metaSet('commitment_certs_day', $mdDay);
            $result['commitment_certificates'] = MeetingDiary::issueQuarter(MeetingDiary::previousQuarter($mdDay), $mdDay);
        }
    } catch (Throwable $e) { error_log('[cron] commitment certificates: ' . $e->getMessage()); }
}
/* People profiles in search engines (lib/PersonImpact.php, ADR 0026), once a day:
   changed profiles to IndexNow (Bing, Yandex, Naver, Seznam), the sitemap for Google,
   and a monthly nudge to members whose profile is too thin to be indexed. */
if (class_exists('PersonImpact')) {
    $result['people_search'] = AiOps::run('people_search', static fn() => PersonImpact::sweep(Database::pdo(), gmdate('Y-m-d')));
}
/* NGV referees who have not answered are sent the link again a week after
   the last one, three emails at most (lib/NgvReferees). Once a day. */
/* Audit L5: once a day, compare Paystack's successful charges with what this
   site recorded (lib/Reconcile.php), and make the finance and board packs
   whose period has ended (lib/ReportPacks.php). */
if (class_exists('Reconcile')) {
    try {
        $rcDay = function_exists('av_today_tz') ? av_today_tz() : gmdate('Y-m-d');
        if ((string) (Database::metaGet('reconcile_swept') ?? '') !== $rcDay) {
            Database::metaSet('reconcile_swept', $rcDay);
            if (defined('PAYSTACK_SECRET_KEY') && PAYSTACK_SECRET_KEY) $result['reconcile_sweep'] = Reconcile::sweep();
            $result['report_packs'] = ReportPacks::due();
        }
    } catch (Throwable $e) { error_log('[cron] reconcile/packs: ' . $e->getMessage()); }
}

/* Audit L4: chain the day's activity rows and verify the whole trail once a
   day; a break goes to every Super Admin (AdminAudit::dailyCheck). */
if (class_exists('AdminAudit')) {
    try {
        $auDay = function_exists('av_today_tz') ? av_today_tz() : gmdate('Y-m-d');
        if ((string) (Database::metaGet('audit_chain_checked') ?? '') !== $auDay) {
            Database::metaSet('audit_chain_checked', $auDay);
            $auV = AdminAudit::dailyCheck();
            $result['audit_chain'] = $auV['ok'] ? 'ok (' . $auV['checked'] . ')' : 'BROKEN: ' . $auV['reason'];
        } else {
            $result['audit_sealed'] = AdminAudit::seal();
        }
    } catch (Throwable $e) { error_log('[cron] audit chain: ' . $e->getMessage()); }
}

if (class_exists('NgvReferees')) {
    try {
        $rfDay = function_exists('av_today_tz') ? av_today_tz() : gmdate('Y-m-d');
        if ((string) (Database::metaGet('ngv_referees_chased') ?? '') !== $rfDay) {
            Database::metaSet('ngv_referees_chased', $rfDay);
            $result['ngv_referees_chased'] = NgvReferees::chase();
        }
    } catch (Throwable $e) { error_log('[cron] ngv referees: ' . $e->getMessage()); }
}

/* Form protection (lib/FormGuard.php): decisions and the IPs in them are kept 30 days.
   Pruning also happens on 1 in 50 submissions, which a quiet site may not reach, so
   once a day here as well. */
if (class_exists('FormGuard')) {
    try {
        $fgDay = function_exists('av_today_tz') ? av_today_tz() : gmdate('Y-m-d');
        if ((string) (Database::metaGet('formguard_pruned') ?? '') !== $fgDay) {
            Database::metaSet('formguard_pruned', $fgDay);
            FormGuard::prune();
            $result['formguard_pruned'] = true;
        }
    } catch (Throwable $e) { error_log('[cron] formguard prune: ' . $e->getMessage()); }
}

/* Team Chat's own emails (lib/CommunityMail.php): welcome new members to everyone,
   and the week's messages every Monday from 08:00 Lagos. Each is claimed in meta
   before it sends, so overlapping runs do not send twice. */
try {
    require_once AV_ROOT . '/lib/Community.php';
    require_once AV_ROOT . '/lib/CommunityMail.php';
    $result['community_welcome'] = CommunityMail::welcomeTick();
    $result['community_digest'] = CommunityMail::digestTick();
} catch (Throwable $e) { error_log('[cron] community mail: ' . $e->getMessage()); }

/* Daily: both databases copied, encrypted and sent off-site (lib/Backups.php). */
if (class_exists('Backups')) {
    try { $result['backup'] = Backups::runIfDue(); }
    catch (Throwable $e) { $result['backup'] = ['ok' => false, 'error' => $e->getMessage()]; error_log('[cron] backup: ' . $e->getMessage()); }
}

if ($cli) { fwrite(STDOUT, $result['at'] . ' ' . json_encode($result) . "\n"); }
else { echo json_encode($result); }
exit(0);
