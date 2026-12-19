<?php
/**
 * portal/collab.php — the collaboration API behind the portal workspace.
 *
 *   GET  ?action=bootstrap  → { online:[…], count, activity:[…], tasks:[…] }
 *   POST ?action=heartbeat  → record presence (body: {status})
 *   POST ?action=task_add   → { task }           (body: {title, due})
 *   POST ?action=task_toggle→ { id, done }        (body: {id})
 *   POST ?action=task_delete→ { id }              (body: {id})
 *   POST ?action=task_suggest → { suggestions }  (body: {title, kind?}) — who it fits
 *   POST ?action=task_assign  → { task }         (body: {id, assignee})
 *   GET  ?action=todo         → the to-do pop-up's list (lib/Todo.php)
 *   POST ?action=todo_take    → { task }         (body: {id}) — take a suggested pool task
 *
 * Signed-in members only. Writes require same-origin + a valid CSRF token
 * (X-CSRF-Token header), matching the rest of the portal's endpoints.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';
require_once AV_ROOT . '/lib/Goals.php';   // for AI goal → tasks

header('Content-Type: application/json; charset=utf-8');

$u = LmsAuth::user();
if (!$u) json_out(['ok' => false, 'error' => 'Please sign in.'], 401);

$uid    = (int) $u['id'];
$isOrg  = LmsAuth::isOrgMember($u);
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = (string) ($_GET['action'] ?? 'bootstrap');
$body   = json_decode((string) file_get_contents('php://input'), true) ?: [];

/** Guard state-changing calls. */
$writeGuard = function () use ($method) {
    if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
    require_same_origin();
    av_csrf_require();
};

/** The task pool + goal AI are org-member features. */
$orgGuard = function () use ($isOrg) {
    if (!$isOrg) json_out(['ok' => false, 'error' => 'The task pool is for Afrovanguard members.'], 403);
};
/* CACENTRE's own work (its tasks, its week, its Goalspace) is for the people there day to day (lib/CacOnsite.php). */
$onsite = !class_exists('CacOnsite') || CacOnsite::is($uid);
$cacGuard = function () use ($onsite) {
    if (!$onsite) json_out(['ok' => false, 'error' => CacOnsite::refusal()], 403);
};
/* Who hands out work: organisation members and volunteer coordinators. */
$allocates = Collab::mayAllocate($u);

try {
    switch ($action) {
        case 'bootstrap':
            // A heartbeat on every load keeps presence fresh without a write call.
            Collab::heartbeat($uid);
            json_out([
                'ok'       => true,
                'online'   => Collab::onlineUsers(40),
                'count'    => Collab::onlineCount(),
                'activity' => Collab::recentActivity(18),
                'tasks'    => Collab::myTasks($uid),
                'task_counts' => Collab::statusCounts($uid),
                'cancelled'   => Collab::cancelledTasks($uid, 10),
                'pool'     => $isOrg ? Collab::poolTasks(60, $uid) : [],
                'roster'   => Collab::roster(200, $allocates),
                'allocates'=> $allocates,
                'org'      => $isOrg,   // may post to the pool (task_add_pool)
                /* Not taking new tasks until this date (TaskLedger), and the reasons a task can be handed back with. */
                'away_until' => class_exists('TaskLedger') ? TaskLedger::awayUntil($uid) : '',
                'handback_reasons' => class_exists('TaskLedger') ? TaskLedger::REASONS : [],
                /* The same list answers "can't, because…" when a task is given (Collab::declineTask). */
                'decline_reasons' => class_exists('TaskLedger') ? TaskLedger::REASONS : [],
                'ai'       => $isOrg && Collab::aiAvailable(),
                'goals'    => $isOrg ? array_values(array_filter(Goals::listGoals($uid, 40), fn($g) => empty($g['closed']))) : [],
                /* Where CACENTRE's goals stand, so an empty list says why; and an
                   administrator may read them now (cac_goals_sync). */
                'cac_goals'=> $isOrg && class_exists('CacGoals') ? CacGoals::status() + ['can_sync' => LmsAuth::atLeast($u, 'admin')] : null,
            ]);

        case 'roster':
            json_out(['ok' => true, 'roster' => Collab::roster(200, $allocates)]);

        /* An administrator reads CACENTRE's goals now, rather than waiting for the hour. */
        case 'cac_goals_sync':
            $writeGuard();
            if (!LmsAuth::atLeast($u, 'admin')) json_out(['ok' => false, 'error' => 'Administrators only.'], 403);
            if (!class_exists('CacGoals') || !CacGoals::ready()) json_out(['ok' => false, 'error' => 'The CACENTRE link is not set up here.'], 503);
            $r = CacGoals::sync();
            json_out(['ok' => true, 'result' => $r, 'cac_goals' => CacGoals::status() + ['can_sync' => true],
                      'goals' => array_values(array_filter(Goals::listGoals($uid, 40), fn($g) => empty($g['closed'])))]);

        case 'pool':
            $orgGuard();
            json_out(['ok' => true, 'pool' => Collab::poolTasks(60, $uid)]);

        case 'goals':
            $orgGuard();
            json_out(['ok' => true, 'goals' => array_values(array_filter(Goals::listGoals($uid, 40), fn($g) => empty($g['closed']))), 'ai' => Collab::aiAvailable()]);

        case 'heartbeat':
            $writeGuard();
            if (!av_rate_ok('collab_hb_' . $uid, 60, 300)) json_out(['ok' => true]); // silently ignore floods
            Collab::heartbeat($uid, (string) ($body['status'] ?? 'online'));
            json_out(['ok' => true, 'count' => Collab::onlineCount()]);

        case 'task_add':
            $writeGuard();
            if (!av_rate_ok('collab_task_' . $uid, 40, 600)) json_out(['ok' => false, 'error' => 'Slow down a moment.'], 429);
            $to = (int) ($body['assignee'] ?? 0);
            $id = Collab::addTask($uid, (string) ($body['title'] ?? ''), $to, (string) ($body['due'] ?? ''), (string) ($body['priority'] ?? 'normal'), 0, (string) ($body['size'] ?? ''), 'person', $allocates, (string) ($body['outcome'] ?? ''));
            if (!$id) json_out(['ok' => false, 'error' => Collab::$lastError ?: 'Enter a task.'], Collab::$lastError === 'You cannot give a task to somebody else.' ? 403 : (Collab::$lastError === '' || Collab::$lastError === 'Enter a task.' ? 400 : 422));
            /* The task itself, not a search of the first 50 of mine: with a long
               list, a new undated task was not among them and came back as an
               id with no title. */
            json_out(['ok' => true, 'task' => Collab::oneTask($uid, $id) ?? ['id' => $id]]);

        case 'task_add_pool':
            $orgGuard();
            $writeGuard();
            if (!av_rate_ok('collab_task_' . $uid, 40, 600)) json_out(['ok' => false, 'error' => 'Slow down a moment.'], 429);
            $id = Collab::addPoolTask($uid, (string) ($body['title'] ?? ''), (string) ($body['due'] ?? ''), (string) ($body['priority'] ?? 'normal'), (int) ($body['goal_id'] ?? 0));
            if (!$id) json_out(['ok' => false, 'error' => 'Enter a task.'], 400);
            json_out(['ok' => true, 'task' => Collab::oneTask($uid, $id)]);

        case 'task_claim':
            $orgGuard();
            $writeGuard();
            $task = Collab::claimTask($uid, (int) ($body['id'] ?? 0));
            if ($task === null && Collab::$lastError !== '') json_out(['ok' => false, 'error' => Collab::$lastError], 403);
            if ($task === null) json_out(['ok' => false, 'error' => 'Too late — someone already took this one.'], 409);
            json_out(['ok' => true, 'task' => $task]);

        case 'task_release':
            $orgGuard();
            $writeGuard();
            if (!Collab::releaseTask($uid, (int) ($body['id'] ?? 0), (string) ($body['reason'] ?? ''))) json_out(['ok' => false, 'error' => 'Could not return this task to the pool.'], 400);
            json_out(['ok' => true, 'id' => (int) $body['id']]);

        /* The day's tasks: done, undone, unclaimed — for whoever hands out work. */
        case 'task_report':
            if (!$allocates) json_out(['ok' => false, 'error' => 'The daily report is for whoever hands out work.'], 403);
            $d = (string) ($_GET['day'] ?? '');
            json_out(['ok' => true, 'report' => TaskReport::build(preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) ? $d : null)]);

        /* Away until a date: no task is given or suggested to them until then. */
        case 'task_away':
            $writeGuard();
            json_out(TaskLedger::setAway($uid, (string) ($body['until'] ?? '')));

        case 'ai_from_goal':
            $orgGuard();
            $writeGuard();
            if (!av_rate_ok('collab_ai_' . $uid, 8, 600)) json_out(['ok' => false, 'error' => 'You’ve generated a lot just now — give it a minute.'], 429);
            // AI failures are soft — returned as ok:false with a message the UI
            // shows inline, not an HTTP error (nothing is broken server-side).
            json_out(Collab::aiTasksFromGoal($uid, (int) ($body['goal_id'] ?? 0), (int) ($body['max'] ?? 6), !empty($body['auto_assign']) && $allocates));

        /* ── The to-do pop-up (lib/Todo.php, portal/todo.js) ─────────── */
        case 'todo':
            $td = Todo::for($u);
            json_out(['ok' => true, 'enabled' => $td['enabled'], 'role' => $td['role'], 'sections' => Todo::sections($td), 'all' => $td['role']['member'] || $td['role']['volunteer'] ? '/portal/#tasks' : '/portal/']);

        case 'todo_take':
            $writeGuard();
            if (!Todo::mayTake($u)) json_out(['ok' => false, 'error' => 'Taking pool tasks is for members and volunteers.'], 403);
            $task = Collab::claimTask($uid, (int) ($body['id'] ?? 0));
            if ($task === null && Collab::$lastError !== '') json_out(['ok' => false, 'error' => Collab::$lastError], 403);
            if ($task === null) json_out(['ok' => false, 'error' => 'Somebody took that one a moment ago.'], 409);
            json_out(['ok' => true, 'task' => $task]);

        /* Who a task fits, from people's labels; AI picks from that shortlist when it is configured. */
        case 'task_suggest':
            if (!$allocates) json_out(['ok' => false, 'error' => 'Only people who hand out work see suggestions.'], 403);
            if (!av_rate_ok('collab_suggest_' . $uid, 30, 600)) json_out(['ok' => false, 'error' => 'Slow down a moment.'], 429);
            json_out(TaskMatch::suggest((string) ($body['title'] ?? $_GET['title'] ?? ''), 3, (string) ($body['kind'] ?? ''),
                ['due' => (string) ($body['due'] ?? ''), 'priority' => (string) ($body['priority'] ?? ''), 'size' => (string) ($body['size'] ?? '')]));

        case 'task_assign':
            $writeGuard();
            $task = Collab::assignTask($uid, (int) ($body['id'] ?? 0), (int) ($body['assignee'] ?? 0), $allocates);
            if ($task === null) json_out(['ok' => false, 'error' => Collab::$lastError ?: 'You cannot give this task to them.'], 422);
            json_out(['ok' => true, 'task' => $task]);

        case 'task_toggle':
            $writeGuard();
            $done = Collab::toggleTask($uid, (int) ($body['id'] ?? 0));
            if ($done === null) json_out(['ok' => false, 'error' => 'Task not found.'], 404);
            json_out(['ok' => true, 'id' => (int) $body['id'], 'done' => $done]);

        /* The tick, as a state rather than a flip: safe to send twice (a retry after a bad connection). */
        case 'task_done':
            $writeGuard();
            $done = Collab::setTaskDone($uid, (int) ($body['id'] ?? 0), !empty($body['done']));
            if ($done === null) json_out(['ok' => false, 'error' => 'Task not found.'], 404);
            json_out(['ok' => true, 'id' => (int) $body['id'], 'done' => $done]);

        /* Where a task is: to do, doing, blocked (on what), done — and how big. */
        case 'task_state':
            $writeGuard();
            $r = Collab::setState($uid, (int) ($body['id'] ?? 0), (string) ($body['state'] ?? ''), (string) ($body['reason'] ?? ''));
            if (isset($r['error'])) json_out(['ok' => false, 'error' => $r['error']], 422);
            json_out(['ok' => true, 'task' => $r]);

        case 'task_size':
            $writeGuard();
            $t = Collab::setSize($uid, (int) ($body['id'] ?? 0), (string) ($body['size'] ?? ''));
            if ($t === null) json_out(['ok' => false, 'error' => 'Task not found.'], 404);
            json_out(['ok' => true, 'task' => $t]);

        /* ── Given work is a request: accept · propose a date · can't, because…;
           finished work is told: thanks · send back; a date moved says why. ── */
        case 'task_accept':
        case 'task_propose':
        case 'task_answer':
        case 'task_decline':
        case 'task_thanks':
        case 'task_sendback':
        case 'task_review':
        case 'task_cancel':
        case 'task_update':
            $writeGuard();
            if (!av_rate_ok('collab_flow_' . $uid, 60, 600)) json_out(['ok' => false, 'error' => 'Slow down a moment.'], 429);
            $tid = (int) ($body['id'] ?? 0);
            $t = match ($action) {
                'task_accept'   => Collab::acceptTask($uid, $tid),
                'task_propose'  => Collab::proposeDate($uid, $tid, (string) ($body['date'] ?? ''), (string) ($body['why'] ?? '')),
                'task_answer'   => Collab::answerDate($uid, $tid, !empty($body['agree'])),
                'task_decline'  => Collab::declineTask($uid, $tid, (string) ($body['reason'] ?? ''), (string) ($body['note'] ?? '')),
                'task_thanks'   => Collab::thankTask($uid, $tid),
                'task_sendback' => Collab::sendBack($uid, $tid, (string) ($body['reason'] ?? '')),
                'task_review'   => Collab::startReview($uid, $tid),
                'task_cancel'   => Collab::cancelTask($uid, $tid, (string) ($body['reason'] ?? '')),
                default         => Collab::updateTask($uid, $tid, array_intersect_key($body, ['due' => 1, 'priority' => 1, 'outcome' => 1, 'reason' => 1])),
            };
            if ($t === null) json_out(['ok' => false, 'error' => Collab::$lastError ?: 'That task is not yours to change.'], 422);
            json_out(['ok' => true, 'task' => $t ?: null, 'id' => $tid]);

        case 'task_delete':
            $writeGuard();
            if (($why = Collab::deleteRefused($uid, (int) ($body['id'] ?? 0))) !== '') json_out(['ok' => false, 'error' => $why], 409);
            if (!Collab::deleteTask($uid, (int) ($body['id'] ?? 0))) json_out(['ok' => false, 'error' => 'Task not found.'], 404);
            json_out(['ok' => true, 'id' => (int) $body['id']]);

        /* ── Goalspace at CACENTRE, worked here (lib/CacGoalspace.php) ──
           CACENTRE acts as this member through Goalspace's own rules; this
           only passes their request and its answer, in words. */
        case 'gs':
            if (!$isOrg && !(class_exists('Volunteers') && Volunteers::canRunTeams($u)) && !(class_exists('Todo') && Todo::mayTake($u)))
                json_out(['ok' => true, 'enabled' => false, 'workspaces' => []]);
            if (!CacGoalspace::ready()) json_out(['ok' => true, 'enabled' => false, 'workspaces' => []]);
            /* CACENTRE's workspaces are for the people at CACENTRE day to day (lib/CacOnsite.php). */
            if (class_exists('CacOnsite') && !CacOnsite::is($uid)) json_out(['ok' => true, 'enabled' => false, 'onsite' => false, 'workspaces' => []]);
            json_out(['enabled' => true] + CacGoalspace::forMember($u));
        /* Who among a goal's members fits a task its lead is giving (CacGoalspace::fits). */
        case 'gs_fit':
            $cacGuard();
            if (!av_rate_ok('collab_gsfit_' . $uid, 30, 600)) json_out(['ok' => false, 'error' => 'Slow down a moment.'], 429);
            json_out(['ok' => true, 'fits' => CacGoalspace::fits($u, (int) ($body['ws'] ?? $_GET['ws'] ?? 0), (string) ($body['title'] ?? $_GET['title'] ?? ''))]);
        case 'gs_do':
            $cacGuard();
            $writeGuard();
            if (!av_rate_ok('collab_gs_' . $uid, 60, 600)) json_out(['ok' => false, 'error' => 'Slow down a moment.'], 429);
            $r = CacGoalspace::act($u, (string) ($body['path'] ?? ''), is_array($body['body'] ?? null) ? $body['body'] : []);
            json_out($r, $r['ok'] ? 200 : 422);

        /* ── This week at CACENTRE (lib/CacWeek.php) ─────────────────────
           The member's commitments for the week and the goals they feed; a
           task here can count toward one of them. */
        case 'cac_week':
            /* Not on site: the panel stays hidden, as it does where CACENTRE is not set up. */
            if (!$onsite) json_out(['ok' => false, 'linked' => false, 'week' => null, 'commitments' => [], 'error' => 'not-configured', 'url' => '', 'attached' => (object) []]);
            /* CACENTRE's goals arrive from the cron (CacGoals::syncIfDue, hourly at
               most). Where the host's cron is not running they never would; so the
               Tasks page also asks — after its answer has gone out, so nobody waits. */
            if (class_exists('CacGoals')) register_shutdown_function(static function (): void {
                if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
                elseif (function_exists('litespeed_finish_request')) litespeed_finish_request();
                try { CacGoals::syncIfDue(); } catch (Throwable $e) { error_log('[cac-goals] from tasks: ' . $e->getMessage()); }
            });
            $w = CacWeek::forMember($u, isset($_GET['on']) ? (string) $_GET['on'] : null);
            json_out($w + ['attached' => (object) CacWeek::attachedFor($uid)]);

        case 'cac_count':
            $cacGuard();
            $writeGuard();
            if (!av_rate_ok('collab_cac_' . $uid, 30, 600)) json_out(['ok' => false, 'error' => 'Slow down a moment.'], 429);
            $r = CacWeek::attach($u, (int) ($body['id'] ?? 0), max(0, (int) ($body['commitment_id'] ?? 0)));
            if ($r['ok']) json_out(['ok' => true, 'week' => $r['week'], 'attached' => (object) CacWeek::attachedFor($uid)]);
            json_out(['ok' => false, 'error' => match ($r['error']) {
                'not-yours'      => 'That commitment is not one of yours on CACENTRE.',
                'unreachable'    => 'CACENTRE is not available right now. Nothing was changed, and the administrators have been told.',
                'not-configured' => 'The link to CACENTRE is not set up here.',
                default          => $r['error'] !== '' ? $r['error'] : 'CACENTRE refused that.',
            }], 503);

        /* ── A CACENTRE task, changed over there ───────────────────────
           Not stored here. The change is sent to CACENTRE, which holds the
           row and checks the task's owner against it before touching it. One
           task, edited from two places, rather than two that will disagree. */
        case 'cac_toggle':
        case 'cac_update':
            $cacGuard();
            $writeGuard();
            if (!class_exists('CacTasks')) json_out(['ok' => false, 'error' => 'The console is not linked.'], 503);

            $fields = [];
            if (array_key_exists('due', $body))      $fields['due'] = (string) $body['due'];
            if (array_key_exists('priority', $body)) $fields['priority'] = (string) $body['priority'];
            /* Moving the date of work somebody else gave you needs a reason, on
               both sites (19 Nov 2026): CACENTRE answers 422 reason-required
               without one, and the giver is told why. The reason travels as
               typed; CACENTRE trims and bounds it. */
            if (array_key_exists('reason', $body))   $fields['reason'] = mb_substr(trim((string) $body['reason']), 0, 500);

            $r = CacTasks::write($uid, $action === 'cac_toggle' ? 'toggle' : 'update',
                                 (int) ($body['id'] ?? 0), $fields);
            if ($r['ok']) json_out(['ok' => true] + $r['data']);
            /* Not a failure of the link: the screen asks for the reason and
               sends the same change again, so it needs the code, not a sentence
               about the console refusing. */
            if ($r['error'] === 'reason-required') json_out(['ok' => false, 'code' => 'reason-required',
                'error' => 'Somebody gave you this task, so moving its date needs a reason. They will be told.'], 422);
            json_out(['ok' => false, 'error' => match ($r['error']) {
                'not-yours'      => 'That task is not yours.',
                'bad-due'        => 'The console will not take that date.',
                'unreachable'    => 'CACENTRE is not available right now. Nothing was changed, and the administrators have been told.',
                'not-configured' => 'The link to the console is not set up here.',
                default          => 'The console refused that change.',
            }], 503);

        default:
            json_out(['ok' => false, 'error' => 'Unknown action.'], 400);
    }
} catch (Throwable $e) {
    error_log('[portal collab] ' . $e->getMessage());
    json_out(['ok' => false, 'error' => 'Server error.'], 500);
}
