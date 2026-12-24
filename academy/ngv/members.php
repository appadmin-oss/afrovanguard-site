<?php
/**
 * academy/ngv/members.php — NextGen Vanguard staff console.
 *
 * The write path that makes the member dashboard's account + certifications
 * real: staff enrol members, set status/cohort/track/plan, run the accrual,
 * record payments, issue fines, waive what should not be collected, chase
 * arrears, and add certifications.
 *
 * The money all goes through lib/NgvLedger.php — nothing on this page does its
 * own arithmetic, and every mutating action lands on the admin audit trail with
 * the amount and the reason on it. Participant data lives in the SEPARATE NGV
 * database (lib/NgvDb.php); this page never touches the main site tables except
 * to look up a member by email at enrolment time and to write that trail.
 *
 * Admin-gated exactly like edit.php (av_admin_role). JSON actions POST to this
 * same URL, guarded by admin + same-origin + CSRF.
 */
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/lib/bootstrap.php';

$role    = function_exists('av_admin_role') ? av_admin_role() : '';
/* Money and the roster: fees, payments, waivers, fines, enrolment, cards.
   Administrators only, as admin/api.php keeps offline payments ("they move
   money"). `editor` is a content role and used to pass this page's check. */
$isAdmin = NgvAccess::canView();   // admins, Super Admins and the read-only auditor; each action asks for its own trust

/** One line on the audit trail, saying who. */
if (!function_exists('ngv_console_audit')) {
    function ngv_console_audit(string $action, string $target, string $detail): void
    {
        if (!class_exists('AdminAudit')) return;
        $who = function_exists('av_admin_actor') ? (string) av_admin_actor() : 'admin';
        try { AdminAudit::log('ngv', 'ngv.' . $action, $target, $detail, null, $who !== '' ? $who : 'admin'); }
        catch (Throwable $e) { error_log('[ngv] console audit: ' . $e->getMessage()); }
    }
}
$method  = $_SERVER['REQUEST_METHOD'] ?? 'GET';

/* ── JSON actions ─────────────────────────────────────────────────────── */
if ($method === 'POST') {
    if (!$isAdmin) json_out(['ok' => false, 'error' => 'Admin sign-in required.'], 403);
    require_same_origin();
    av_named_staff_required();
    av_csrf_require();
    /* Which NGV trust this action needs (lib/NgvAccess). Multipart actions name themselves in $_POST. */
    if (isset($_POST['action'])) NgvAccess::require('members', (string) $_POST['action']);

    /* Photos come as multipart/form-data, so this branch runs BEFORE the JSON
       body is read — php://input is empty on a multipart request, and parsing it
       first would turn every upload into "Unknown action". */
    if (!empty($_FILES['photos']) && (string) ($_POST['action'] ?? '') === 'damage_photos') {
        $r = NgvDamage::addPhotos((int) ($_POST['damage_id'] ?? 0), $_FILES['photos'],
                                  (int) (LmsAuth::user()['id'] ?? 0));
        json_out($r, empty($r['ok']) ? 400 : 200);
    }

    /* An offline payment, with its receipt: multipart, like the photos. It is
       credited only once the receipt is read and checked (lib/OfflinePayments). */
    if ((string) ($_POST['action'] ?? '') === 'payment_offline') {
        $f = $_FILES['evidence'] ?? null;
        $bytes = ($f && (int) ($f['error'] ?? 1) === UPLOAD_ERR_OK) ? (string) file_get_contents((string) $f['tmp_name']) : '';
        $r = OfflinePayments::submit((int) ($_POST['member_id'] ?? 0), [
            'purpose' => 'ngv', 'line' => (string) ($_POST['kind'] ?? ''), 'period' => (string) ($_POST['period'] ?? ''),
            'amount_ngn' => $_POST['amount'] ?? 0, 'method' => (string) ($_POST['method'] ?? ''),
            'reference' => (string) ($_POST['reference'] ?? ''), 'paid_on' => (string) ($_POST['paid_on'] ?? ''),
        ], $bytes, $bytes !== '' ? (string) (Storage::mime((string) $f['tmp_name']) ?: '') : '', av_admin_actor(), 'staff');
        json_out($r, empty($r['ok']) ? 400 : 200);
    }

    $in  = json_decode((string) file_get_contents('php://input'), true);
    if (!is_array($in)) $in = [];
    $act = (string) ($in['action'] ?? '');
    NgvAccess::require('members', $act);
    $adminUid = (int) (LmsAuth::user()['id'] ?? 0);

    /* Enrolment is the registration desk's alone (docs/enforcement.md, phase 1):
       it is where the guarantor, the MoU, a minor's guardian consent and the
       fee freeze are checked. Enrolling straight from here skipped all four, so
       the action is retired; an attempt is refused and recorded. */
    if ($act === 'enroll') {
        ngv_console_audit('enroll', mb_substr(trim((string) ($in['email'] ?? '')), 0, 160), 'refused: enrol at the registration desk');
        json_out(['ok' => false, 'code' => 'use_the_desk', 'error' => 'Enrol at the registration desk, where the guarantor, MoU and consent are checked.'], 410);
    }

    $mid = (int) ($in['member_id'] ?? 0);
    /* Nobody decides their own enrolment or money. The ledger already refused a
       waiver, a write-off or a void on your own account; an admin who is also a
       participant could still set their own status and plan, agree or stop
       their own training fee, mute their own reminders or fine themselves. */
    if ($mid > 0 && in_array($act, ['admin', 'training', 'training_stop', 'remind_off', 'charge', 'damage', 'cert', 'journey_set'], true)
        && ($no = NgvLedger::selfDealing($mid, $adminUid, 'makes this change'))) {
        json_out(['ok' => false, 'code' => 'own_account', 'error' => $no], 403);
    }
    /* Changing someone's enrolment or certifying them presumes they were
       enrolled at the desk; neither quietly enrols them any more. */
    if (in_array($act, ['admin', 'cert'], true) && $mid > 0 && !NgvMember::participant($mid)) {
        json_out(['ok' => false, 'code' => 'not_enrolled', 'error' => 'Not an NGV participant. Enrol them at the registration desk first.'], 404);
    }
    if ($act === 'admin') {
        if ($mid <= 0) json_out(['ok' => false, 'error' => 'Missing member.'], 400);
        $patch = ['status' => $in['status'] ?? null, 'cohort' => $in['cohort'] ?? null,
                  'track'  => $in['track'] ?? null,  'phase'  => $in['phase'] ?? null];
        foreach (['plan', 'start_date', 'end_date'] as $k) { if (array_key_exists($k, $in)) $patch[$k] = $in[$k]; }
        /* Withdrawing a participant is a sanction (docs/enforcement.md, phase 2):
           it is proposed here with what was seen, the participant is told and can
           answer, and the compliance committee decides. Everything else on the
           form is saved as before. */
        $case = null;
        if (($patch['status'] ?? null) === 'withdrawn' && (string) (NgvMember::participant($mid)['status'] ?? '') !== 'withdrawn') {
            $patch['status'] = null;
            $case = Sanctions::propose('withdrawal', $mid, (string) ($in['reason'] ?? ''), $adminUid, ['source' => 'ngv_withdraw:' . $mid]);
            if (empty($case['ok'])) json_out($case + ['code' => 'reason_required'], 422);
        }
        /* The birthday is the office's to record (lib/Birthdays), on the member's
           account so the portal, the gate and the birthday email all read one. */
        if (array_key_exists('birthday', $in)) {
            $was = Birthdays::of($mid);
            $br = Birthdays::set($mid, (string) $in['birthday']);
            if (empty($br['ok'])) json_out(['ok' => false, 'error' => $br['error'] ?? 'Not a birthday.'], 422);
            if (Birthdays::of($mid) !== $was) AdminAudit::log('ngv', 'member.birthday', 'ngv:member:' . $mid, $br['birthday'] === null ? 'Birthday removed' : 'Birthday recorded');
        }
        /* The fields that move money — a pause or completion, the plan, the
           start, the end — wait for a second admin (Batch L1): an early end or
           a completion can write off the programme fee, a pause stops the fees.
           Everything else saves now. A return to active only resumes charges. */
        $held = null;
        $moneyPatch = NgvMember::moneyFields($mid, $patch);
        if ($moneyPatch) {
            foreach (array_keys($moneyPatch) as $k) unset($patch[$k]);
            $held = Approvals::hold('ngv_enrolment', ['member_id' => $mid, 'patch' => $moneyPatch],
                NgvMember::describeMoneyPatch($mid, $moneyPatch), av_admin_actor(), (string) $role, $adminUid, '');
        }
        NgvMember::setAdmin($mid, $patch);
        if ($held && !array_filter($patch, static fn($v) => $v !== null)) json_out(['ok' => true, 'held' => true, 'message' => 'Held for a second admin: ' . $held['summary'] . '. Nothing has moved yet.']);
        AdminAudit::log('ngv', 'ngv_enrolment', 'ngv:member:' . $mid,
            'Enrolment updated — ' . trim(implode(' · ', array_filter([
                (string) ($in['status'] ?? ''), (string) ($in['cohort'] ?? ''),
                (string) ($in['track'] ?? ''), (string) ($in['plan'] ?? ''),
                ($in['start_date'] ?? '') !== '' ? 'from ' . (string) $in['start_date'] : '',
                ($in['end_date'] ?? '') !== '' ? 'ends ' . (string) $in['end_date'] : '',
            ]))));
        if ($held) json_out(['ok' => true, 'held' => true, 'message' => 'Saved, except: ' . $held['summary'] . ' — held for a second admin.']);
        json_out($case ? ['ok' => true, 'case' => (int) $case['id'], 'message' => 'Withdrawal proposed. The participant is told, and the compliance committee decides.'] : ['ok' => true]);
    }
    if ($act === 'payment') {
        /* Typed-in money is no longer credited: an offline payment comes with
           its receipt and is checked first (payment_offline, above). */
        json_out(['ok' => false, 'code' => 'evidence_required', 'error' => 'Attach the receipt — an offline payment is credited once its evidence is checked and the money confirmed.'], 400);
    }
    /* Send (or re-send) a receipt for one payment. Needed more often than it
       sounds: a bounced address that has since been fixed, a participant who
       deleted the email, and every payment recorded before receipts existed. */
    if ($act === 'receipt') {
        $r = NgvLedger::sendReceipt((int) ($in['payment_id'] ?? 0));
        json_out($r, empty($r['ok']) ? 400 : 200);
    }
    /* A fine or an adjustment. The reason vocabulary and the "say why" rule live
       in the ledger, so this route cannot post one without them. */
    if ($act === 'charge') {
        if ($mid <= 0) json_out(['ok' => false, 'error' => 'Missing member.'], 400);
        $kind = (string) ($in['kind'] ?? 'fine');
        if ($kind === 'fine') {
            /* A fine from this desk is a fine like any other: it goes through the
               fines desk, so the member is told and can ask for a review. */
            if (NgvLedger::money($in['amount'] ?? 0) <= 0) json_out(['ok' => false, 'error' => 'Enter an amount.'], 400);
            $r = NgvFines::issue($mid, (string) ($in['reason'] ?? ''), $in['amount'] ?? 0, (string) ($in['note'] ?? ''),
                (string) ($in['occurred_on'] ?? ''), true, $adminUid);
        } else {
            $r = NgvLedger::charge($mid, $kind, $in['amount'] ?? 0, (string) ($in['reason'] ?? ''), (string) ($in['note'] ?? ''), $adminUid);
        }
        json_out($r, empty($r['ok']) ? 400 : 200);
    }
    /* Two different sentences, so two different operations. A WAIVER says "this
       is owed and we are not asking for it"; a WRITE-OFF says "the programme has
       stopped carrying this" — what a withdrawal leaves behind. Recording one as
       the other loses the only part anybody reads back later. */
    if ($act === 'waive' || $act === 'writeoff') {
        if ($mid <= 0) json_out(['ok' => false, 'error' => 'Missing member.'], 400);
        $line = (string) ($in['kind'] ?? 'commitment');
        /* Up to ₦5,000 at once; above it a second admin approves (NgvLedger::HOLD_ABOVE). */
        $r = NgvLedger::staffForgive($mid, $act === 'waive' ? 'waiver' : 'writeoff', $line, $in['amount'] ?? 0, (string) ($in['reason'] ?? ''), $adminUid);
        json_out($r, empty($r['ok']) ? 400 : 200);
    }
    /* Agree a training fee, or stop one. Two operations because they are two
       decisions: stopping leaves every instalment already posted on the account,
       and whether those should still be asked for is a waiver's question. */
    if ($act === 'training') {
        if ($mid <= 0) json_out(['ok' => false, 'error' => 'Missing member.'], 400);
        $r = NgvLedger::startTrainingFee($mid, (int) ($in['months'] ?? 1), $adminUid, $in['amount'] ?? null);
        json_out($r, empty($r['ok']) ? 400 : 200);
    }
    if ($act === 'training_stop') {
        if ($mid <= 0) json_out(['ok' => false, 'error' => 'Missing member.'], 400);
        $r = NgvLedger::stopTrainingFee($mid);
        json_out($r, empty($r['ok']) ? 400 : 200);
    }
    if ($act === 'remind_off') {
        if ($mid <= 0) json_out(['ok' => false, 'error' => 'Missing member.'], 400);
        $r = NgvLedger::setRemindOff($mid, !empty($in['off']));
        json_out($r, empty($r['ok']) ? 400 : 200);
    }
    /* Void either side of the ledger. Nothing is deleted and nothing is edited:
       the row stays, flagged, with the reason on it. */
    if ($act === 'void') {
        $side = ((string) ($in['side'] ?? 'credit')) === 'charge' ? 'charge' : 'credit';
        $r = NgvLedger::staffVoid($side, (int) ($in['entry_id'] ?? ($in['payment_id'] ?? 0)),
            (string) ($in['reason'] ?? ''), $adminUid);
        json_out($r, empty($r['ok']) ? 400 : 200);
    }

    /* A second admin approves or declines a held waiver, write-off or void. */
    if ($act === 'hold_decide') {
        $r = NgvLedger::decideHold((int) ($in['hold_id'] ?? 0), !empty($in['approve']), (string) ($in['note'] ?? ''), $adminUid);
        json_out($r, empty($r['ok']) ? 400 : 200);
    }

    /* Answer a participant who asked. This does NOT move money — where the
       answer is a waiver, that is posted separately with its own reason. */
    if ($act === 'request') {
        $r = NgvLedger::resolveRequest((int) ($in['request_id'] ?? 0), (string) ($in['status'] ?? 'resolved'),
            (string) ($in['outcome'] ?? ''), $adminUid);
        json_out($r, empty($r['ok']) ? 400 : 200);
    }

    /* ── Damage ──────────────────────────────────────────────────────────
       Recording damage charges nothing. Only `advance` with status `charged`
       moves money, and it does it through the ledger as a fine, so it lands on
       the fines line and is voided or waived by the same paths as any other. */
    if ($act === 'damage') {
        if ($mid <= 0) json_out(['ok' => false, 'error' => 'Missing member.'], 400);
        $r = NgvDamage::report($mid, $in, $adminUid, false);
        json_out($r, empty($r['ok']) ? 400 : 200);
    }
    if ($act === 'damage_advance') {
        $r = NgvDamage::advance((int) ($in['damage_id'] ?? 0), (string) ($in['status'] ?? ''), $in, $adminUid);
        json_out($r, empty($r['ok']) ? 400 : 200);
    }
    if ($act === 'damage_notify') {
        $r = NgvDamage::setNotify((int) ($in['damage_id'] ?? 0), !empty($in['on']), $adminUid);
        json_out($r, empty($r['ok']) ? 400 : 200);
    }

    /* ── Statements ──────────────────────────────────────────────────────
       Not a reminder. A reminder chases money and only goes to somebody who
       owes; a statement says where you stand and goes to anybody — including
       somebody square with the programme, who the reminder rules could never
       tell so. */
    if ($act === 'statement') {
        if ($mid <= 0) json_out(['ok' => false, 'error' => 'Missing member.'], 400);
        $r = NgvLedger::sendStatement($mid, false);
        json_out($r, empty($r['ok']) ? 400 : 200);
    }
    if ($act === 'statement_run') {
        json_out(NgvLedger::sendStatements(NgvLedger::STATEMENT_BATCH));
    }
    /* Receipts for payments recorded before receipts existed. One digest per
       person, not one email per payment — see NgvLedger::backfillReceipts. */
    if ($act === 'backfill_preview') {
        json_out(NgvLedger::backfillReceipts(NgvLedger::BACKFILL_BATCH, true));
    }
    if ($act === 'backfill_run') {
        json_out(NgvLedger::backfillReceipts(NgvLedger::BACKFILL_BATCH, false));
    }

    /* ── Programme-wide ── */
    if ($act === 'fees_settings') {
        /* What every member is charged: a Super Admin's, under their own name. */
        if ($role !== 'superadmin') json_out(['ok' => false, 'code' => 'superadmin_only', 'error' => 'Only a Super Admin changes the fee settings.'], 403);
        $cfg = NgvLedger::saveSettings(is_array($in['settings'] ?? null) ? $in['settings'] : [], function_exists('av_admin_actor') ? ((string) av_admin_actor() ?: 'superadmin') : 'superadmin');
        if (isset($cfg['error'])) json_out(['ok' => false, 'error' => (string) $cfg['error']], 400);
        json_out(['ok' => true, 'settings' => $cfg]);
    }
    if ($act === 'fees_reviewed') {
        json_out(['ok' => true, 'settings' => NgvLedger::markReviewed('admin')]);
    }
    if ($act === 'accrue') {
        $r = NgvLedger::accrueAll(NgvLedger::ACCRUE_BATCH);
        if (empty($r['ok'])) json_out(['ok' => false, 'error' => 'Switch fees on first.'], 400);
        AdminAudit::log('ngv', 'ngv_fee_accrue', 'ngv:fees',
            'Accrual run — ' . $r['accrued']['membership'] . ' membership, ' . $r['accrued']['commitment']
            . ' commitment, ' . $r['accrued']['programme'] . ' training across ' . $r['accrued']['participants'] . ' participant(s)');
        json_out($r);
    }
    /* Offered before the button that sends, because a send is not undoable: a
       message to sixty people cannot be recalled, and "how many, and to whom" is
       the question worth answering first. */
    if ($act === 'remind_preview') {
        $c = NgvLedger::reminderCandidates();
        json_out(['ok' => true, 'count' => count($c['due']), 'everyDays' => $c['everyDays'],
                  'skipped' => $c['skipped'],
                  'due' => array_map(static fn($x) => ['name' => $x['name'], 'email' => $x['email'],
                                                       'payable' => $x['payable'], 'last' => $x['lastRemindedAt']], $c['due'])]);
    }
    if ($act === 'remind_run') {
        $r = NgvLedger::runReminders(NgvLedger::REMIND_BATCH);
        if (empty($r['ok'])) json_out(['ok' => false, 'error' => 'Reminders are switched off.'], 400);
        json_out($r);
    }
    /* The Programme view's figures (lib/NgvJourney.php). Validated whole
       before anything is written; an empty box is left as it was. */
    if ($act === 'journey_set') {
        if ($mid <= 0) json_out(['ok' => false, 'error' => 'Missing member.'], 400);
        $vals = [];
        foreach ((array) ($in['values'] ?? []) as $k => $v) {
            if (!is_array($v) || !isset($v['value']) || trim((string) $v['value']) === '') continue;
            $vals[(string) $k] = [$v['value'], (string) ($v['note'] ?? '')];
        }
        if (!$vals) json_out(['ok' => false, 'error' => 'Nothing to save.'], 400);
        $r = NgvJourney::set($mid, $vals, $adminUid);
        if (!empty($r['ok'])) ngv_console_audit('journey', 'member#' . $mid, count($vals) . ' figures');
        json_out($r, empty($r['ok']) ? 400 : 200);
    }
    if ($act === 'cert') {
        if ($mid <= 0) json_out(['ok' => false, 'error' => 'Missing member.'], 400);
        $ok = NgvMember::addCertification($mid, [
            'title' => $in['title'] ?? '', 'issued_on' => $in['issued_on'] ?? '',
            'issued_by' => $in['issued_by'] ?? '', 'reference' => $in['reference'] ?? '',
        ]);
        if ($ok) ngv_console_audit('cert', 'member#' . $mid, mb_substr((string) ($in['title'] ?? ''), 0, 120));
        json_out(['ok' => $ok, 'error' => $ok ? '' : 'A title is required.']);
    }
    /* Revoked, never deleted — the link is public and somebody may already have
       given it to an employer. Proposed here, decided as a case: see
       NgvMember::revokeCertification. */
    if ($act === 'cert_revoke') {
        $r = NgvMember::revokeCertification((int) ($in['cert_id'] ?? 0), (string) ($in['reason'] ?? ''), $adminUid);
        json_out($r, empty($r['ok']) ? 400 : 200);
    }
    /* Courses are checked on the same desk, by the same people. */
    if ($act === 'course_review') {
        $r = NgvCourses::review((int) ($in['claim_id'] ?? 0), (string) ($in['verdict'] ?? ''),
                                $adminUid, (string) ($in['note'] ?? ''));
        json_out($r, empty($r['ok']) ? 400 : 200);
    }
    if ($act === 'course_reopen') {
        $r = NgvCourses::reopen((int) ($in['claim_id'] ?? 0), $adminUid, (string) ($in['note'] ?? ''));
        json_out($r, empty($r['ok']) ? 400 : 200);
    }
    if ($act === 'book_spot') {
        $r = NgvReading::spotRecord((int) ($in['spot_id'] ?? 0), (string) ($in['outcome'] ?? ''),
                                    $adminUid, (string) ($in['note'] ?? ''));
        json_out($r, empty($r['ok']) ? 400 : 200);
    }
    if ($act === 'book_review') {
        $r = NgvReading::review((int) ($in['claim_id'] ?? 0), (string) ($in['verdict'] ?? ''),
                                $adminUid, (string) ($in['note'] ?? ''));
        json_out($r, empty($r['ok']) ? 400 : 200);
    }
    if ($act === 'app_status') {
        /* Only the review states by hand. `invited` goes through Invite (it
           mails them and starts the clock), `enrolled` only through the desk. */
        if (!in_array((string) ($in['status'] ?? ''), ['reviewing', 'rejected'], true)) json_out(['ok' => false, 'error' => 'That status is not set by hand.'], 400);
        $ok = NgvMember::setApplicationStatus((int) ($in['app_id'] ?? 0), (string) ($in['status'] ?? ''), $adminUid);
        if ($ok) ngv_console_audit('app_status', 'application#' . (int) ($in['app_id'] ?? 0), (string) ($in['status'] ?? ''));
        json_out(['ok' => $ok, 'error' => $ok ? '' : 'Bad application/status.']);
    }
    if ($act === 'app_guardian_resend') {
        $r = NgvMember::askGuardian((int) ($in['app_id'] ?? 0));
        if (!empty($r['ok'])) ngv_console_audit('app_guardian_resend', 'application#' . (int) ($in['app_id'] ?? 0), 'guardian emailed');
        json_out($r + ['ok' => false], empty($r['ok']) ? 400 : 200);
    }
    if ($act === 'app_guardian_record') {
        $method = (string) ($in['method'] ?? '');
        $r = NgvMember::recordGuardianConsent((int) ($in['app_id'] ?? 0), $method, $adminUid);
        if (!empty($r['ok'])) ngv_console_audit('app_guardian_record', 'application#' . (int) ($in['app_id'] ?? 0), 'guardian consent recorded (' . $method . ')');
        json_out($r + ['ok' => false], empty($r['ok']) ? 400 : 200);
    }
    if ($act === 'app_invite') {
        $r = NgvRegistration::invite((int) ($in['app_id'] ?? 0), $adminUid);
        if (!empty($r['ok'])) ngv_console_audit('app_invite', 'application#' . (int) ($in['app_id'] ?? 0), 'invited to register (' . (string) $r['ref'] . ')');
        json_out($r + ['ok' => false], empty($r['ok']) ? 400 : 200);
    }
    /* References (lib/NgvReferees) and the guarantor every vanguard needs (lib/NgvGuarantor). */
    if ($act === 'ref_resend') {
        $r = NgvReferees::request((int) ($in['ref_id'] ?? 0), function_exists('av_admin_actor') ? (string) av_admin_actor() : 'staff');
        if (!empty($r['ok'])) ngv_console_audit('ref_resend', 'ngv_referee#' . (int) ($in['ref_id'] ?? 0), 'reference link sent (' . (int) $r['sends'] . ')');
        unset($r['token']);
        json_out($r + ['ok' => false], empty($r['ok']) ? 400 : 200);
    }
    if ($act === 'ref_offline') {
        $r = NgvReferees::recordOffline((int) ($in['ref_id'] ?? 0), (string) ($in['how'] ?? ''), (string) ($in['summary'] ?? ''), !empty($in['concern']),
                                       function_exists('av_admin_actor') ? (string) av_admin_actor() : 'staff');
        if (!empty($r['ok'])) ngv_console_audit('ref_offline', 'ngv_referee#' . (int) ($in['ref_id'] ?? 0), 'reference recorded (' . (string) ($in['how'] ?? '') . ')');
        json_out($r + ['ok' => false], empty($r['ok']) ? 400 : 200);
    }
    if ($act === 'guarantor_save') {
        $mid = (int) ($in['member_id'] ?? 0);
        $r = NgvGuarantor::record($mid, ['g_name' => (string) ($in['g_name'] ?? ''), 'g_relationship' => (string) ($in['g_relationship'] ?? ''),
                                         'g_relationship_other' => (string) ($in['g_relationship_other'] ?? ''), 'g_phone' => (string) ($in['g_phone'] ?? ''),
                                         'g_email' => (string) ($in['g_email'] ?? '')], (string) ($in['id_seen'] ?? ''),
                                  function_exists('av_admin_actor') ? (string) av_admin_actor() : 'staff');
        if (!empty($r['ok'])) ngv_console_audit('guarantor_save', 'member#' . $mid, 'guarantor recorded, seen in person');
        json_out($r + ['ok' => false], empty($r['ok']) ? 400 : 200);
    }
    /* Enrolment from the inbox is retired (29 Oct 2026): a vanguard is
       registered in person at a CACENTRE, with their guarantor and the signed
       MoU, at the desk — which is where the account is made. */
    if ($act === 'app_enroll') {
        json_out(['ok' => false, 'error' => 'Applicants are registered at the CACENTRE desk now: invite them, then complete it at /academy/ngv/desk.php.'], 400);
    }
    json_out(['ok' => false, 'error' => 'Unknown action.'], 400);
}

header('Content-Type: text/html; charset=utf-8');
header('X-Robots-Tag: noindex, nofollow');
$e = 'e';
$csrf = $isAdmin && function_exists('av_csrf_token') ? av_csrf_token() : '';

/* Data for the view */
$stats = $isAdmin ? NgvMember::stats() : ['total' => 0, 'by_status' => [], 'collected' => 0, 'certs' => 0, 'apps_pending' => 0, 'apps_total' => 0];
/* Roster filters, from the query string so a filtered view is a shareable URL —
 * "the paused people in 2026 Alpha" is a thing one coordinator sends another. */
$fStatus = (string) ($_GET['s'] ?? '');
$fCohort = (string) ($_GET['c'] ?? '');
$fQuery  = (string) ($_GET['r'] ?? '');
$roster  = $isAdmin ? NgvMember::roster($fStatus, 300, $fQuery, $fCohort) : [];
$rosterAll = $isAdmin ? NgvMember::rosterCount($fStatus, $fQuery, $fCohort) : 0;
$cohorts = $isAdmin ? NgvMember::cohorts() : [];
$filtered = $fStatus !== '' || $fCohort !== '' || trim($fQuery) !== '';
$apps   = $isAdmin ? NgvMember::applications('', 100) : [];
$sel = null; $selAcct = null; $selCerts = [];
$mid = (int) ($_GET['m'] ?? 0);
if ($isAdmin && $mid > 0) {
    $sel = NgvMember::participant($mid);
    /* Staff see revoked certificates too — a withdrawn one is part of the record,
       and hiding it means nobody can tell a revoked certificate from one that was
       never issued. */
    if ($sel) { $selAcct = NgvLedger::account($mid); $selCerts = NgvMember::certifications($mid, true); }
}
$trackNames = [];
foreach ((Ngv::get()['tracks'] ?? []) as $t) { if (!empty($t['name'])) $trackNames[] = (string) $t['name']; }

/* ── Money ─────────────────────────────────────────────────────────────────
 * Everything here is read straight off the ledger. The amounts row is worth
 * showing rather than assuming: `source` says whether a figure came from the
 * public page, from a pinned override, or from the built-in fallback, so staff
 * can see WHERE what they are charging comes from instead of trusting it. */
$fees    = $isAdmin ? NgvLedger::settings() : [];
$amounts = $isAdmin ? NgvLedger::amounts() : [];
$money   = $isAdmin ? NgvLedger::totals() : [];
$arrears = $isAdmin && !empty($fees['enabled']) ? NgvLedger::arrears(50) : ['rows' => [], 'matched' => 0, 'truncated' => false, 'totalPayable' => 0];
$review  = $isAdmin ? NgvLedger::reviewDue() : ['due' => false];
$look    = $isAdmin ? NgvLedger::lookup((string) ($_GET['q'] ?? '')) : ['rows' => [], 'q' => '', 'tooShort' => true];
/* The training-fee watch — everybody's schedule at once. Filter, search and
 * sort ride in the query string like the roster's, so "who is behind on the
 * training fee" is a URL one coordinator can send another. */
$tf = (string) ($_GET['tf'] ?? 'all'); $tq = (string) ($_GET['tq'] ?? ''); $ts = (string) ($_GET['ts'] ?? 'behind');
$train   = $isAdmin ? NgvLedger::trainingWatch($tf, $tq, $ts, 200) : ['rows' => [], 'matched' => 0, 'truncated' => false, 'totals' => [], 'counts' => [], 'filter' => 'all', 'sort' => 'behind', 'q' => ''];
/* People who have asked for consideration or queried a figure. Above the
 * arrears list on purpose: somebody who wrote to say they cannot pay is not a
 * debtor to chase, and answering them is the more urgent of the two jobs. */
$reqs    = $isAdmin ? NgvLedger::requests(false, 60) : [];
$reqOpen = 0;
foreach ($reqs as $rq) { if ($rq['status'] === 'open') $reqOpen++; }
/* Damage. An incident record, not a charge: a report costs nothing until
 * somebody decides on an amount, which is a separate and audited step. */
$dmgAll  = $isAdmin ? NgvDamage::all(false, 60) : [];
$dmgTot  = $isAdmin ? NgvDamage::totals() : ['records' => 0, 'open' => 0, 'assessed' => 0, 'charged' => 0, 'absorbed' => 0];
$selDmg  = $sel ? NgvDamage::forMember($mid) : [];
$B       = NgvLedger::bounds();
$srcWord = ['page' => 'from the public page', 'pinned' => 'pinned here', 'fallback' => 'built-in fallback'];
$planCat = NgvLedger::planCatalogue();
/* The catalogue prices everything ever published, because somebody already on a
   retired plan must keep accruing at the price they agreed. What staff may
   CHOOSE is narrower — `setAdmin()` refuses a plan the admin has switched off,
   so offering one here would be a dropdown that silently does nothing. */
$planOn = array_filter($planCat, static fn($p) => !empty($p['enabled']));
$kindLabel = ['membership' => 'Membership', 'commitment' => 'Monthly commitment',
              'programme' => 'Training fee', 'fine' => 'Fine', 'adjustment' => 'Adjustment', 'other' => 'Unallocated'];
$creditWord = ['payment' => 'Payment', 'waiver' => 'Waived', 'writeoff' => 'Written off'];
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Vanguards · NGV staff</title>
  <link href="<?= e(av_asset('/assets/site/fonts.css')) ?>" rel="stylesheet" />
<style>
/* ── Book claims awaiting review ─────────────────────────────────────────
   Flagged claims carry a red edge, because the queue puts them first and the
   reviewer should see why without reading the list of reasons twice. */
.bkq{border:1px solid var(--line,#e5e7eb);border-radius:12px;padding:14px 16px;margin-bottom:12px}
.bkq--flagged{border-left:3px solid #b91c1c;background:rgba(220,38,38,.04)}
.bkq-head{display:flex;justify-content:space-between;gap:14px;flex-wrap:wrap}
.bkq-who{font-weight:800}
.bkq-book{margin-top:2px}
.bkq-flags{margin:10px 0 0;padding-left:18px;font-size:13px;color:#b91c1c;line-height:1.5}
.bkq-read{margin-top:10px}
.bkq-read summary{cursor:pointer;font-weight:700;font-size:13px}
.bkq-read summary:focus-visible{outline:3px solid #E0A82E;outline-offset:2px}
.bkq-text{margin-top:10px;font-size:14px;line-height:1.65;max-width:70ch}
.bkq-take{margin-top:10px;font-size:14px;line-height:1.6;max-width:70ch}
.bkq-chapters{margin:10px 0 0;padding-left:1.4rem;font-size:14px;line-height:1.6;max-width:70ch}
.bkq-chapters li{margin-bottom:8px}
.bkq-act{display:flex;gap:8px;margin-top:12px;flex-wrap:wrap;align-items:center}
.bkq-note{flex:1 1 260px;min-width:260px;min-height:40px;padding:9px 11px;border:1px solid var(--line,#e5e7eb);border-radius:9px;font:inherit}
.bkq-sits{font-size:.86rem;margin:.35rem 0;color:var(--muted,#5f6874)}
.bkq-sits strong{color:var(--ink,#15120e)}
.bkq-sits-none{color:var(--danger,#c0322b);font-weight:700}
.bkq-val{display:inline-block;margin-left:6px;padding:0 8px;border-radius:999px;background:#fff3cd;color:#6b4e00;font-size:.76rem;font-weight:800}
.bkq-note:focus{outline:3px solid #E0A82E;outline-offset:1px}
.spq{border:1px solid var(--line,#e5e7eb);border-left:3px solid #1d4ed8;border-radius:12px;padding:14px 16px;margin-bottom:12px;background:rgba(29,78,216,.03)}
.spq-who{font-weight:800}
.spq-ask{margin:8px 0 0;font-size:15px;line-height:1.55;max-width:66ch}
.spq-ask strong{font-weight:800}
.spq-prompts{margin:10px 0 0;padding-left:18px;font-size:13.5px;line-height:1.6;color:var(--muted,#4b5563);max-width:66ch}
.spq-act{display:flex;gap:8px;margin-top:12px;flex-wrap:wrap;align-items:center}
.spq-note{flex:1 1 260px;min-height:40px;padding:9px 11px;border:1px solid var(--line,#e5e7eb);border-radius:9px;font:inherit}
.spq-note:focus{outline:3px solid #E0A82E;outline-offset:1px}

/* ── Tokens ──────────────────────────────────────────────────────────────── */
:root{
  --red:#e4162b;--orange:#ff6a1a;--gold:#ffb703;--ink:#15120e;--line:#e7e9ee;--muted:#5f6874;
  --bg:#f5f6f8;--card:#fff;--grad:linear-gradient(100deg,#e4162b,#ff6a1a 55%,#ffb703);
  --green:#137a3a;--green-bg:#e6f7ec;--green-line:#a9dcbd;
  --blue:#274690;--blue-bg:#eef2fb;--blue-line:#a9c6ef;
  --amber:#9a5b00;--amber-bg:#fffaf0;--amber-line:#f2c98a;
  --danger:#c0322b;--danger-bg:#fdecec;--danger-line:#f0b4b0;
  --r:14px;
  /* Everything that has to clear the sticky bar measures from here: the bar's
     own height, an in-page anchor's scroll offset, the sticky roster's top. */
  --topbar:54px;
}
*{box-sizing:border-box}
body{margin:0;font-family:'Source Sans 3',system-ui,sans-serif;background:var(--bg);color:var(--ink);line-height:1.5}
a{color:var(--red)}
h1,h2,h3{margin:0;font-weight:800;letter-spacing:-.01em}
:focus-visible{outline:3px solid var(--orange);outline-offset:2px}

/* ── Page frame ──────────────────────────────────────────────────────────── */
.top{position:sticky;top:0;z-index:20;min-height:var(--topbar);background:rgba(21,18,14,.97);color:#fff;
  display:flex;gap:12px;align-items:center;padding:10px 20px;flex-wrap:wrap}
.top h1{font-size:.95rem;font-weight:800}
.top h1 b{color:var(--gold)}
.top h1 span{font-weight:600;color:rgba(255,255,255,.7)}
.top .sp{flex:1}
.top a{color:rgba(255,255,255,.85);text-decoration:none;font-weight:600;font-size:.86rem}
.top a:hover{color:#fff}
.msg{font-size:.85rem;font-weight:700;margin-left:auto}
.wrap{max-width:1180px;margin:22px auto 56px;padding:0 18px;
  /* One rhythm for the whole page, instead of a margin typed onto each card. */
  display:flex;flex-direction:column;gap:18px}
.gate{max-width:520px;margin:12vh auto;background:#fff;border:1px solid var(--line);border-radius:18px;padding:36px;text-align:center}
.gate h1{font-size:1.4rem;margin-bottom:.4em}

/* ── Sections ────────────────────────────────────────────────────────────── */
.card{background:var(--card);border:1px solid var(--line);border-radius:var(--r);overflow:hidden;
  /* An in-page jump (#damage, #waive) otherwise lands under the sticky bar. */
  scroll-margin-top:calc(var(--topbar) + 14px)}
.card>header{padding:13px 18px;border-bottom:1px solid var(--line);display:flex;gap:10px;align-items:center;flex-wrap:wrap}
.card>header h2{font-size:1rem}
.card>header .sp{flex:1}
.card>.body{padding:16px 18px 18px}
/* A block of related controls inside a card: a heading, then its fields. */
.sect{padding-top:16px;margin-top:16px;border-top:1px solid var(--line);
  /* #waive and #damage are linked to from the queues above. */
  scroll-margin-top:calc(var(--topbar) + 14px)}
.sect:first-child{padding-top:0;margin-top:0;border-top:0}
.sect>h3{font-size:.86rem;font-weight:800;text-transform:uppercase;letter-spacing:.05em;color:var(--muted);
  margin-bottom:9px;display:flex;gap:8px;align-items:center;flex-wrap:wrap}
.sect>h3 .pill{text-transform:none;letter-spacing:.04em}
.sect>p:last-child,.card>.body>p:last-child{margin-bottom:0}

/* ── Overview tiles ──────────────────────────────────────────────────────── */
.stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(196px,1fr));gap:12px}
.stat{background:#fff;border:1px solid var(--line);border-radius:var(--r);padding:14px 16px}
.stat .k{font-size:.72rem;font-weight:700;color:var(--muted);text-transform:uppercase;letter-spacing:.04em}
.stat .v{font-size:1.5rem;font-weight:800;line-height:1.2}
.stat--ask{border-color:var(--blue-line);background:var(--blue-bg)}

/* ── Two-column layouts ──────────────────────────────────────────────────── */
/* Roster beside the record it opens. The roster sticks because it is the
   navigation: picking the next person should not mean scrolling a long form
   back to the top. The record itself flows — trapping a ledger inside a
   second scrollbar is worse than a long page. */
.shell{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1.25fr);gap:18px;align-items:start}
.cols{display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:18px;align-items:start}
@media(min-width:1000px){
  .shell>.roster{position:sticky;top:calc(var(--topbar) + 18px);max-height:calc(100vh - var(--topbar) - 36px);
    display:flex;flex-direction:column}
  .shell>.roster>.body{overflow:auto}
}

/* ── Tables ──────────────────────────────────────────────────────────────── */
/* .card clips its corners, so a wide table has to scroll inside a wrapper of
   its own or its last column is simply cut off on a narrow screen. */
.tbl{overflow-x:auto}
table{width:100%;border-collapse:collapse;font-size:.88rem}
th,td{text-align:left;padding:8px;border-bottom:1px solid var(--line);vertical-align:middle}
th{font-size:.72rem;text-transform:uppercase;letter-spacing:.03em;color:var(--muted);font-weight:700}
tbody tr:last-child td{border-bottom:0}
td.num,th.num{text-align:right;white-space:nowrap}
tr.on{background:#fff6f2}

/* ── Badges, pills, notes ────────────────────────────────────────────────── */
.badge{font-size:.72rem;font-weight:800;padding:2px 9px;border-radius:999px;text-transform:capitalize;white-space:nowrap}
.b-active{background:var(--green-bg);color:var(--green)}
.b-applicant{background:var(--blue-bg);color:var(--blue)}
.b-completed{background:#fff4e0;color:var(--amber)}
.b-paused{background:#f1f3f6;color:var(--muted)}
.b-withdrawn{background:var(--danger-bg);color:var(--danger)}
.pill{font-size:.68rem;font-weight:800;padding:2px 9px;border-radius:999px;text-transform:uppercase;letter-spacing:.04em;white-space:nowrap}
.pill-on{background:var(--green-bg);color:var(--green)}
.pill-off{background:#f1f3f6;color:var(--muted)}
.pill-open{background:var(--blue-bg);color:var(--blue)}
.note{border:1.5px solid var(--line);border-radius:11px;padding:11px 13px;font-size:.88rem}
.note-warn{border-color:var(--amber-line);background:var(--amber-bg)}
.note-ask{border-color:var(--blue-line);background:var(--blue-bg)}
.note .sub{display:block;margin-top:4px}
.sub{font-size:.82rem;color:var(--muted)}
p.sub{margin:5px 0 0}

/* ── Controls ────────────────────────────────────────────────────────────── */
.btn{border:1.5px solid var(--line);background:#fff;border-radius:9px;padding:7px 12px;font:inherit;font-weight:700;
  cursor:pointer;color:var(--ink);text-decoration:none;display:inline-block}
.btn:hover{border-color:var(--orange)}
.btn[disabled]{opacity:.55;cursor:progress}
.btn.primary{background:var(--grad);color:#fff;border-color:transparent}
.btn.sm{padding:5px 10px;font-size:.82rem}
.btns{display:flex;gap:8px;flex-wrap:wrap;margin-top:10px}
input,select,textarea{width:100%;border:1.5px solid var(--line);border-radius:9px;padding:9px;font:inherit}
input:focus,select:focus,textarea:focus{outline:3px solid var(--ink);outline-offset:1px;border-color:var(--orange)}
textarea{min-height:60px;resize:vertical}
.fld{margin-bottom:12px}
.fld:last-child{margin-bottom:0}
.fld>label{display:block;font-size:.78rem;font-weight:700;color:var(--muted);margin-bottom:5px}
.grid2{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:10px}
.grid2+.grid2,.grid2+input,.grid2+select,input+input,input+select,select+input{margin-top:10px}
.chk{display:flex;gap:8px;align-items:center;font-weight:600;font-size:.88rem;margin-bottom:6px}
.chk input{width:auto}
.enroll{display:flex;gap:8px}
.enroll input{flex:1}
.rfilter{display:flex;gap:8px;flex-wrap:wrap}
.rfilter input{flex:1;min-width:140px}
.rfilter select{width:auto;min-width:0;max-width:100%}

/* ── Money figures ───────────────────────────────────────────────────────── */
.amts{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:10px}
.amt-box{border:1px solid var(--line);border-radius:11px;padding:10px 12px}
.amt-box .k{font-size:.72rem;font-weight:700;color:var(--muted);text-transform:uppercase;letter-spacing:.04em}
.amt-box .v{font-size:1.15rem;font-weight:800}
.figure{font-size:1.7rem;font-weight:800;line-height:1.1}
.figure.clear{color:var(--green)}
.figure .sub{display:block;font-size:.78rem;font-weight:600}
.insts{display:flex;flex-wrap:wrap;gap:5px;margin:8px 0 2px}
.inst{width:26px;height:26px;border-radius:7px;display:inline-flex;align-items:center;justify-content:center;
  font-size:.72rem;font-weight:800;border:1.5px solid var(--line);color:var(--muted);cursor:default}
.inst--charged{background:var(--green-bg);border-color:var(--green-line);color:var(--green)}
.inst--due{background:var(--danger-bg);border-color:var(--danger-line);color:var(--danger)}
/* The training-fee watch: the programme-wide table, and one person's months. */
.sr-only{position:absolute;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0}
.tw-filters{display:flex;flex-wrap:wrap;gap:6px;margin:14px 0 10px}
.tw-bar{height:6px;border-radius:999px;background:var(--line);overflow:hidden;margin-top:5px;max-width:160px}
.tw-bar span{display:block;height:100%;background:var(--green)}
.tw-bar--lg{height:8px;max-width:none;margin:8px 0}
.tw-sched{list-style:none;margin:8px 0 4px;padding:0;display:grid;gap:2px}
.tw-inst{display:grid;grid-template-columns:2.2em 1fr auto;gap:2px 10px;align-items:baseline;padding:6px 0;border-bottom:1px dashed var(--line);font-size:.86rem}
.tw-inst .n{font-weight:800;color:var(--muted)}
.tw-inst .amt{font-weight:800;font-variant-numeric:tabular-nums}
.tw-inst .st{grid-column:2/-1;font-size:.74rem;font-weight:700;text-transform:uppercase;letter-spacing:.04em;color:var(--muted)}
.tw-inst--charged .st{color:var(--green)}
.tw-inst--due .st{color:var(--danger)}
.tw-inst--upcoming{opacity:.7}

/* ── Ledger rows ─────────────────────────────────────────────────────────── */
.pay-row{display:flex;gap:8px;align-items:flex-start;font-size:.86rem;padding:7px 0;border-bottom:1px dashed var(--line)}
.pay-row .sp{flex:1}
.pay-row:last-of-type{border-bottom:0}
.pay-row.voided{opacity:.55}
.pay-row.voided b{text-decoration:line-through}
.dir{display:inline-block;width:16px;font-weight:800;text-align:center}
.dir.charge{color:var(--danger)}
.dir.credit{color:var(--green)}

/* ── Requests + damage ───────────────────────────────────────────────────── */
.reqs{display:grid;gap:10px}
.req{border:1px solid var(--line);border-radius:11px;padding:10px 12px;background:#fff}
.req--done{opacity:.8}
.req-who{display:flex;gap:8px;align-items:baseline;flex-wrap:wrap;font-weight:700}
.req .req-out{margin-bottom:8px}
.dmg{border:1px solid var(--line);border-radius:11px;padding:11px 13px;margin-bottom:10px}
.dmg-head{display:flex;gap:8px;align-items:center;flex-wrap:wrap}
.dmg-head .sp{flex:1}
.req blockquote,.dmg blockquote{margin:6px 0;padding-left:10px;border-left:3px solid var(--line);color:var(--muted);font-size:.88rem}
.shots{display:flex;gap:8px;flex-wrap:wrap;margin:8px 0}
.shots img{width:96px;height:96px;object-fit:cover;border-radius:9px;border:1px solid var(--line);display:block}
details>summary{cursor:pointer;font-weight:700}
details.sect>summary{margin-bottom:8px}
.recdmg{margin-top:12px}
.addshot{display:block;margin-top:8px}
.addshot input{margin-top:4px}
.out{margin-top:8px}
.d-outcome{margin-top:8px}

/* ── Responsive ──────────────────────────────────────────────────────────── */
@media(max-width:1000px){
  .shell{grid-template-columns:1fr}
}
@media(max-width:560px){
  .wrap{padding:0 14px;margin-bottom:36px}
  .card>.body{padding:14px}
  .enroll{flex-wrap:wrap}
  .enroll input{min-width:100%}
}
</style>
<?php require __DIR__ . '/_in-studio.php'; /* opened inside the Studio: drop the second navigation */ ?>
  <?php if (class_exists('UploadLimit')): ?><meta name="av-upload-max" content="<?= (int) UploadLimit::maxBytes() ?>"><?php endif; ?>
  <script src="/assets/site/busy.js?v=<?= (int) @filemtime(__DIR__ . '/../../assets/site/busy.js') ?>" defer></script>
</head>
<body>
<?php if (!$isAdmin): ?>
  <div class="gate">
    <h1>Admin sign-in required</h1>
    <p>This console manages NextGen Vanguard participants, fees and certifications. Sign in to the Studio, then come back.</p>
    <p class="btns"><a class="btn primary" href="/admin/">Sign in to the Studio →</a></p>
    <p><a href="/academy/ngv/">Open the public NGV page</a></p>
  </div>
<?php else: ?>
<header class="top">
  <h1><b>NextGen Vanguard</b> <span>· staff console</span></h1>
  <span class="sp"></span>
  <a href="#training">Training fees</a>
  <a href="/academy/ngv/attendance.php">Attendance</a>
  <a href="/academy/ngv/fines.php">Fines</a>
  <a href="/academy/ngv/books.php">Book list</a>
  <a href="/academy/ngv/courses.php">Course list</a>
  <a href="/academy/ngv/edit.php">Edit page</a>
  <a href="/academy/ngv/" target="_blank" rel="noopener">Public ↗</a>
  <span class="msg" id="msg" role="status" aria-live="polite"></span>
</header>
<main class="wrap">

  <!-- ══ 1. Where the programme stands ═════════════════════════════════════ -->
  <section class="stats" aria-label="The programme at a glance">
    <div class="stat"><div class="k">Participants</div><div class="v"><?= (int)$stats['total'] ?></div>
      <?php if ((int)($money['charged'] ?? 0) > 0): ?><div class="sub">₦<?= number_format((int)$money['charged']) ?> charged</div><?php endif; ?></div>
    <div class="stat"><div class="k">Active</div><div class="v"><?= (int)($stats['by_status']['active'] ?? 0) ?></div></div>
    <div class="stat"><div class="k">Received</div><div class="v">₦<?= number_format((int)($money['received'] ?? 0)) ?></div>
      <?php if ((int)($money['waived'] ?? 0) > 0): ?><div class="sub">₦<?= number_format((int)$money['waived']) ?> waived</div><?php endif; ?></div>
    <div class="stat<?= $reqOpen > 0 ? ' stat--ask' : '' ?>"><div class="k">Outstanding</div><div class="v">₦<?= number_format((int)($money['outstanding'] ?? 0)) ?></div>
      <div class="sub">
        <?php if ((int)($arrears['matched'] ?? 0) > 0): ?><a href="#arrears">See the <?= (int)$arrears['matched'] ?> behind</a><?php endif; ?>
        <?php if ($reqOpen > 0): ?><?= (int)($arrears['matched'] ?? 0) > 0 ? ' · ' : '' ?><b><a href="#requests">Answer <?= $reqOpen ?> who asked for help</a></b><?php endif; ?>
      </div></div>
  </section>

  <!-- ══ 2. Anything waiting on a decision, before any list of work ═════════
       A ledger, not a payment processor: nothing on this page takes money. It
       records what is owed and what staff confirm arrived. -->
  <?php if (empty($fees['enabled'])): ?>
    <p class="note note-warn">Fees are switched off — nothing is being charged, and nobody can be behind.
      Turn them on under <a href="#fees">Fees &amp; amounts</a>.</p>
  <?php endif; ?>

  <?php if ($review['due']): ?>
    <div class="note note-warn">
      These amounts have not been reviewed
      <?= $review['lastAt'] === '' ? 'since fees were switched on' : 'since ' . $e((string)$review['lastAt']) ?>.
      Naira inflation erodes a fixed figure fast — check <a href="/academy/ngv/edit.php" target="_blank" rel="noopener">the public page</a>
      against what you are charging, then
      <button class="btn sm" data-act="fees_reviewed">mark them reviewed</button>.
      <span class="sub">Nothing here ever changes an amount on its own.</span>
    </div>
  <?php endif; ?>

  <?php $done = array_values(array_filter($reqs, static fn($r) => $r['status'] !== 'open')); ?>
  <?php if ($reqOpen > 0 || $done): ?>
  <section class="card" id="requests" aria-labelledby="h-requests">
    <header><h2 id="h-requests">Asked for help</h2>
      <?php if ($reqOpen > 0): ?><span class="pill pill-open"><?= $reqOpen ?> open</span><?php endif; ?>
      <span class="sp"></span>
      <span class="sub">answering comes before chasing</span>
    </header>
    <div class="body">
      <?php if ($reqOpen > 0): ?>
        <p class="sub"><b><?= $reqOpen ?> <?= $reqOpen === 1 ? 'person has' : 'people have' ?> written about their
          account.</b> Somebody who said they cannot pay is not a debtor to chase.</p>
        <div class="reqs">
        <?php foreach ($reqs as $rq): if ($rq['status'] !== 'open') continue; ?>
          <div class="req">
            <div class="req-who">
              <a href="?m=<?= (int)$rq['member_id'] ?>"><?= $e((string)($rq['name'] ?: ('#'.$rq['member_id']))) ?></a>
              <span class="sub"><?= $e((string)$rq['kindLabel']) ?> · <?= $e(substr((string)$rq['created_at'], 0, 10)) ?></span>
            </div>
            <blockquote><?= $e((string)$rq['message']) ?></blockquote>
            <input class="req-out" data-for="<?= (int)$rq['id'] ?>" placeholder="What you are telling them — they see this">
            <div>
              <button class="btn sm primary" data-act="request" data-req="<?= (int)$rq['id'] ?>" data-status="resolved">Mark sorted and tell them</button>
              <button class="btn sm" data-act="request" data-req="<?= (int)$rq['id'] ?>" data-status="declined">Reply, no change to account</button>
              <a class="btn sm" href="?m=<?= (int)$rq['member_id'] ?>#waive">Open their account</a>
            </div>
          </div>
        <?php endforeach; ?>
        </div>
      <?php endif; ?>
      <?php $done = array_values(array_filter($reqs, static fn($r) => $r['status'] !== 'open')); ?>
      <?php if ($done): ?>
      <details class="sect"><summary class="sub">Answered requests (<?= count($done) ?>)</summary>
        <div class="reqs">
        <?php foreach (array_slice($done, 0, 12) as $rq): ?>
          <div class="req req--done">
            <div class="req-who"><a href="?m=<?= (int)$rq['member_id'] ?>"><?= $e((string)($rq['name'] ?: ('#'.$rq['member_id']))) ?></a>
              <span class="sub"><?= $e((string)$rq['kindLabel']) ?> · <?= $rq['status'] === 'declined' ? 'no change' : 'sorted' ?>
                · <?= $e(substr((string)$rq['handled_at'], 0, 10)) ?></span></div>
            <blockquote><?= $e((string)$rq['message']) ?></blockquote>
            <p class="sub"><?= $e((string)$rq['outcome']) ?></p>
          </div>
        <?php endforeach; ?>
        </div>
      </details>
      <?php endif; ?>
    </div>
  </section>
  <?php endif; ?>

  <!-- ══ 3. The queues ═════════════════════════════════════════════════════ -->
  <section class="card" id="arrears" aria-labelledby="h-arrears">
    <header><h2 id="h-arrears">Behind</h2>
      <?php if ((int)$arrears['matched'] > 0): ?>
        <span class="pill pill-open"><?= (int)$arrears['matched'] ?></span>
      <?php endif; ?>
      <span class="sp"></span>
      <span class="sub">₦<?= number_format((int)$arrears['totalPayable']) ?> outstanding · ranked by what is actually payable</span>
    </header>
    <div class="body">
      <div class="sect">
        <?php if (empty($fees['enabled'])): ?>
          <p class="sub">Fees are switched off, so nothing is being charged and nobody is behind.</p>
        <?php elseif (!$arrears['rows']): ?>
          <p class="sub">Nobody is behind. </p>
        <?php else: ?>
        <div class="tbl">
        <table>
          <thead><tr><th>Who</th><th>Outstanding</th><th>Made up of</th><th><span class="sr-only">Action</span></th></tr></thead>
          <tbody>
          <?php foreach ($arrears['rows'] as $r): ?>
            <tr>
              <td><a href="?m=<?= (int)$r['member_id'] ?>"><?= $e((string)($r['name'] ?: ('#'.$r['member_id']))) ?></a>
                  <?php if ($r['remindOff']): ?><br><span class="sub">not being chased</span><?php endif; ?>
                  <?php if ($r['atCap']): ?><br><span class="sub">at the ceiling</span><?php endif; ?></td>
              <td><b>₦<?= number_format((int)$r['payable']) ?></b></td>
              <td class="sub"><?php
                  $bits = [];
                  foreach ($r['due'] as $k => $v) { if ((int)$v > 0) $bits[] = ($kindLabel[$k] ?? $k) . ' ₦' . number_format((int)$v); }
                  echo $e(implode(' · ', $bits)); ?></td>
              <td><a class="btn sm" href="?m=<?= (int)$r['member_id'] ?>#pay">Record payment or waive</a></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
        </div>
        <?php if (!empty($arrears['truncated'])): ?><p class="sub">Showing the 50 largest.</p><?php endif; ?>
        <?php endif; ?>
      </div>
      <div class="sect"><h3>Find anybody's account</h3>
        <form method="get" class="enroll">
          <?php if ($mid > 0): ?><input type="hidden" name="m" value="<?= $mid ?>"><?php endif; ?>
          <input name="q" value="<?= $e((string)($_GET['q'] ?? '')) ?>" placeholder="Name or email…">
          <button class="btn">Find account</button>
        </form>
        <p class="sub">The arrears list only holds people who owe. This is how you answer “has Ada paid?” for somebody who has.</p>
        <?php if (!empty($look['rows'])): ?>
          <div class="tbl">
          <table>
            <tbody>
            <?php foreach ($look['rows'] as $r): ?>
              <tr><td><a href="?m=<?= (int)$r['member_id'] ?>"><?= $e((string)$r['name']) ?></a><br><span class="sub"><?= $e((string)$r['email']) ?></span></td>
                  <td class="sub"><?= $e((string)$r['status']) ?></td>
                  <td><?= (int)$r['payable'] > 0 ? '<b>₦' . number_format((int)$r['payable']) . '</b> due' : '<span class="sub">square</span>' ?>
                      <br><span class="sub">₦<?= number_format((int)$r['charged']) ?> charged</span></td>
                  <td><a class="btn sm" href="?m=<?= (int)$r['member_id'] ?>#pay"><?= (int)$r['payable'] > 0 ? 'Record payment' : 'Open account' ?></a></td></tr>
            <?php endforeach; ?>
            </tbody>
          </table>
          </div>
          <?php if (!empty($look['truncated'])): ?><p class="sub">More than <?= (int)$look['max'] ?> matched — narrow the search.</p><?php endif; ?>
        <?php elseif (!empty($look['q']) && empty($look['tooShort'])): ?>
          <p class="sub">Nobody matched “<?= $e((string)$look['q']) ?>”.</p>
        <?php endif; ?>
      </div>
    </div>
  </section>

  <!-- The training fee, watched across everybody. The participant sees their
       own schedule month by month; this is the same schedule for every one of
       them, so "who has fallen behind on the training fee, and by how much" has
       an answer on one screen instead of one record at a time. -->
  <?php $TT = $train['totals'] + ['people' => 0, 'agreed' => 0, 'charged' => 0, 'received' => 0, 'setAside' => 0, 'unpaid' => 0, 'toCharge' => 0];
        $TC = $train['counts'] + ['all' => 0, 'behind' => 0, 'running' => 0, 'stopped' => 0, 'complete' => 0];
        $trainQs = static function (array $over) use ($train, $mid): string {
            $q = array_merge(['tf' => $train['filter'], 'tq' => $train['q'], 'ts' => $train['sort'], 'm' => $mid > 0 ? $mid : ''], $over);
            return '?' . http_build_query(array_filter($q, static fn($v) => $v !== '' && $v !== null)) . '#training';
        }; ?>
  <section class="card" id="training" aria-labelledby="h-training">
    <header><h2 id="h-training">Training fees</h2>
      <?php if ($TC['behind'] > 0): ?><span class="pill pill-open"><?= (int)$TC['behind'] ?> behind</span><?php endif; ?>
      <span class="sp"></span>
      <span class="sub"><?= (int)$TC['all'] ?> on a training fee</span>
    </header>
    <div class="body">
      <?php if (!$TC['all']): ?>
        <p class="sub">Nobody has a training fee agreed yet. Agree one from a participant's record, under <b>Training fee</b> — <a href="#roster">pick somebody from the roster</a>.</p>
      <?php else: ?>
      <div class="amts" role="status">
        <div class="amt-box"><div class="k">Agreed</div><div class="v">₦<?= number_format((int)$TT['agreed']) ?></div></div>
        <div class="amt-box"><div class="k">Charged so far</div><div class="v">₦<?= number_format((int)$TT['charged']) ?></div></div>
        <div class="amt-box"><div class="k">Received</div><div class="v">₦<?= number_format((int)$TT['received']) ?></div>
          <?php if ((int)$TT['setAside'] > 0): ?><div class="sub">+ ₦<?= number_format((int)$TT['setAside']) ?> waived or written off</div><?php endif; ?></div>
        <div class="amt-box"><div class="k">Charged, unpaid</div><div class="v">₦<?= number_format((int)$TT['unpaid']) ?></div></div>
        <div class="amt-box"><div class="k">Still to charge</div><div class="v">₦<?= number_format((int)$TT['toCharge']) ?></div></div>
      </div>
      <nav class="tw-filters" aria-label="Filter the training fees">
        <?php foreach (['all' => 'Everybody', 'behind' => 'Behind', 'running' => 'Running', 'complete' => 'Complete', 'stopped' => 'Stopped'] as $k => $lbl): ?>
          <a class="btn sm<?= $train['filter'] === $k ? ' primary' : '' ?>" href="<?= $e($trainQs(['tf' => $k])) ?>"<?= $train['filter'] === $k ? ' aria-current="true"' : '' ?>><?= $e($lbl) ?> (<?= (int)$TC[$k] ?>)</a>
        <?php endforeach; ?>
      </nav>
      <form method="get" class="rfilter" action="#training" role="search">
        <?php if ($mid > 0): ?><input type="hidden" name="m" value="<?= $mid ?>"><?php endif; ?>
        <input type="hidden" name="tf" value="<?= $e($train['filter']) ?>">
        <input name="tq" value="<?= $e($train['q']) ?>" placeholder="Name, email or cohort…" aria-label="Search the training fees">
        <select name="ts" aria-label="Sort by">
          <?php foreach (['behind' => 'Most unpaid first', 'remaining' => 'Most still to come', 'received' => 'Most received', 'name' => 'Name'] as $k => $lbl): ?>
            <option value="<?= $e($k) ?>" <?= $train['sort'] === $k ? 'selected' : '' ?>><?= $e($lbl) ?></option>
          <?php endforeach; ?>
        </select>
        <button class="btn">Show training fees</button>
      </form>
      <?php if (!$train['rows']): ?>
        <p class="sub">Nobody matches that. <a href="<?= $e($trainQs(['tf' => 'all', 'tq' => ''])) ?>">Show everybody</a>.</p>
      <?php else: ?>
      <div class="tbl">
      <table>
        <caption class="sr-only">Training fee by participant</caption>
        <thead><tr><th scope="col">Who</th><th scope="col">Schedule</th><th scope="col">Received</th><th scope="col">Unpaid</th><th scope="col">Next</th><th scope="col"><span class="sr-only">Action</span></th></tr></thead>
        <tbody>
        <?php foreach ($train['rows'] as $r): ?>
          <tr>
            <td><a href="?m=<?= (int)$r['member_id'] ?>#record"><?= $e((string)($r['name'] ?: ('#'.$r['member_id']))) ?></a>
              <br><span class="sub"><?= $e((string)$r['status']) ?><?= $r['cohort'] !== '' ? ' · ' . $e((string)$r['cohort']) : '' ?></span></td>
            <td>₦<?= number_format((int)$r['total']) ?><?= $r['state'] === 'stopped' ? ' <span class="sub">charged before it stopped</span>' : '' ?>
              <br><span class="sub"><?= $r['state'] === 'stopped'
                  ? (int)$r['chargedN'] . ' charged · schedule stopped'
                  : (int)$r['chargedN'] . ' of ' . (int)$r['months'] . ' charged' . ($r['state'] === 'complete' ? ' · complete' : '') ?></span>
              <div class="tw-bar" aria-hidden="true"><span style="width:<?= (int)$r['paidPct'] ?>%"></span></div></td>
            <td>₦<?= number_format((int)$r['received']) ?><?php if ((int)$r['setAside'] > 0): ?><br><span class="sub">+ ₦<?= number_format((int)$r['setAside']) ?> set aside</span><?php endif; ?></td>
            <td><?php if ((int)$r['unpaid'] > 0): ?><b>₦<?= number_format((int)$r['unpaid']) ?></b><br><span class="sub"><?= (int)$r['behindN'] ?> instalment<?= (int)$r['behindN'] === 1 ? '' : 's' ?></span>
                <?php else: ?><span class="sub">up to date</span><?php endif; ?></td>
            <td><?php if ($r['next']): ?>₦<?= number_format((int)$r['next']['amount']) ?><br><span class="sub"><?= $e(date('M Y', (int) strtotime($r['next']['period'] . '-01'))) ?><?= $r['next']['overdue'] ? ' · not yet posted' : '' ?></span>
                <?php else: ?><span class="sub">—</span><?php endif; ?></td>
            <td><a class="btn sm" href="?m=<?= (int)$r['member_id'] ?>#<?= (int)$r['unpaid'] > 0 ? 'pay' : 'tfee' ?>"><?= (int)$r['unpaid'] > 0 ? 'Record payment' : 'Open training fee' ?></a></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      </div>
      <?php if (!empty($train['truncated'])): ?><p class="sub">Showing the first <?= count($train['rows']) ?> of <?= (int)$train['matched'] ?> — narrow it to see the rest.</p><?php endif; ?>
      <p class="sub">Payments are counted against the oldest instalment first, the way the participant reads it. “Not yet posted” is a month that has arrived and goes on at the next ledger run.</p>
      <?php endif; ?>
      <?php endif; ?>
    </div>
  </section>

  <section class="card" id="damage-register" aria-labelledby="h-damage">
    <!-- A report costs nothing. The status is the product: somebody who broke a
         laptop screen needs to know it is being priced, not to wonder for three
         weeks whether a bill is coming. -->
    <header><h2 id="h-damage">Damage</h2>
      <?php if ((int)$dmgTot['open'] > 0): ?><span class="pill pill-open"><?= (int)$dmgTot['open'] ?> open</span><?php endif; ?>
      <span class="sp"></span>
      <span class="sub"><?= (int)$dmgTot['records'] ?> recorded</span>
    </header>
    <div class="body">
      <p class="sub">
        <?= (int)$dmgTot['records'] ?> recorded · ₦<?= number_format((int)$dmgTot['assessed']) ?> assessed ·
        ₦<?= number_format((int)$dmgTot['charged']) ?> charged ·
        <b>₦<?= number_format((int)$dmgTot['absorbed']) ?> absorbed by the programme</b>.
        Record damage on somebody's own page below; every move emails them.
      </p>
      <?php if (!$dmgAll): ?>
        <p class="sub">Nothing recorded. To record damage, <a href="#roster">open the person's record</a> and use <b>Record damage</b>.</p>
      <?php else: ?>
      <div class="tbl">
      <table>
        <thead><tr><th>What &amp; when</th><th>Who</th><th>Status</th><th>Cost / charged</th><th><span class="sr-only">Action</span></th></tr></thead>
        <tbody>
        <?php foreach ($dmgAll as $d): ?>
          <tr>
            <td><b><?= $e((string)$d['item']) ?></b><br>
                <span class="sub"><?= $e((string)$d['occurred_on']) ?><?= $d['place'] !== '' ? ' · ' . $e((string)$d['place']) : '' ?>
                · <?= $e((string)$d['severityLabel']) ?></span></td>
            <td><a href="?m=<?= (int)$d['member_id'] ?>"><?= $e((string)($d['name'] ?: ('#'.$d['member_id']))) ?></a>
                <?php if ($d['selfReport']): ?><br><span class="pill pill-on">told us themselves</span><?php endif; ?></td>
            <td><span class="badge <?= $d['open'] ? 'b-applicant' : ($d['status']==='charged' ? 'b-withdrawn' : 'b-active') ?>">
                  <?= $e((string)$d['statusLabel']) ?></span>
                <?php if (!$d['notify']): ?><br><span class="sub">emails off</span><?php endif; ?></td>
            <td class="sub"><?= (int)$d['assessed'] > 0 ? '₦' . number_format((int)$d['assessed']) : '—' ?>
                <?= (int)$d['charged'] > 0 ? '<br><b>₦' . number_format((int)$d['charged']) . '</b> charged' : '' ?></td>
            <td><a class="btn sm" href="?m=<?= (int)$d['member_id'] ?>#damage"><?= $d['open'] ? 'Assess or charge' : 'Open damage record' ?></a></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      </div>
      <?php endif; ?>
    </div>
  </section>

  <?php /* The reading review desk — the queue, the reopen list and the
           spoken checks — is academy/ngv/_reading-review.php, so a track lead
           can be given it (academy/ngv/reading-review.php) without the
           roster, the fines desk and the ledger coming with it. */
  require __DIR__ . '/_reading-review.php'; ?>

  <!-- Applications inbox -->
  <section class="card" id="applications" aria-labelledby="h-apps">
    <header><h2 id="h-apps">Applications</h2> <span class="sp"></span><span class="sub"><?= count($apps) ?> shown · <a href="/academy/ngv/desk.php">registration desk</a> · <a href="/academy/ngv/register.php" target="_blank" rel="noopener">registration page ↗</a></span></header>
    <div class="body">
      <?php if (!$apps): ?>
        <p class="sub">No applications yet. Share the <a href="/academy/ngv/register.php" target="_blank" rel="noopener">registration page</a> to start collecting them.</p>
      <?php else: ?>
      <div class="tbl">
      <table>
        <thead><tr><th>Applicant</th><th>Interest</th><th>Status</th><th>When</th><th>Next step</th></tr></thead>
        <tbody>
        <?php foreach ($apps as $a): $st = (string)$a['status']; ?>
          <tr>
            <?php $minorA = NgvMember::applicantIsMinor($a); $gOk = NgvMember::guardianConfirmed($a); ?>
            <td><b><?= $e((string)($a['name'] ?: '—')) ?></b><br><span class="sub"><?= $e((string)$a['email']) ?><?= !empty($a['phone']) ? ' · '.$e((string)$a['phone']) : '' ?></span>
              <?php if ($minorA): ?>
                <br><span class="sub">Under 18 · <?= $e((string)($a['guardian_name'] ?: 'no guardian named')) ?><?= !empty($a['guardian_phone']) ? ' · '.$e((string)$a['guardian_phone']) : '' ?>:
                <?php if ($gOk): ?><b>consent confirmed</b> (<?= $e(str_replace('_', ' ', (string)$a['guardian_method'])) ?>, <?= $e(substr((string)$a['guardian_confirmed_at'],0,10)) ?>)
                <?php elseif ((string)$a['guardian_asked_at'] !== ''): ?><b>waiting for them to confirm</b> (emailed <?= $e(substr((string)$a['guardian_asked_at'],0,10)) ?>)
                <?php else: ?><b>no consent yet</b> — <?= filter_var((string)$a['guardian_email'], FILTER_VALIDATE_EMAIL) ? 'email them again, or ' : '' ?>invite them: the parent or guardian consents in person at the desk<?php endif; ?></span>
              <?php endif; ?>
              <?php $refList = NgvReferees::forApp((int)$a['id']); include __DIR__ . '/_references.php'; ?></td>
            <td class="sub"><?= $e(trim(((string)($a['track'] ?: '')).' '.((string)($a['plan'] ? '· '.$a['plan'] : '')), ' ·')) ?: '—' ?><?= !empty($a['location']) ? '<br>'.$e((string)$a['location']) : '' ?></td>
            <td><span class="badge b-<?= $st==='enrolled'?'active':($st==='rejected'?'withdrawn':($st==='accepted'?'completed':'applicant')) ?>"><?= $e($st) ?></span></td>
            <td class="sub"><?= $e(substr((string)$a['created_at'],0,10)) ?></td>
            <td>
              <?php if ($st !== 'enrolled'): ?>
                <?php /* No Enrol here any more: an applicant is invited, comes to a
                         CACENTRE with their guarantor and the signed MoU, and is
                         registered at the desk. */ ?>
                <?php if (in_array($st, ['new', 'reviewing', 'accepted', 'lapsed'], true)): ?><button class="btn sm primary" data-act="app_invite" data-app="<?= (int)$a['id'] ?>">Invite to register</button><?php endif; ?>
                <?php if (in_array($st, NgvRegistration::DESK_STATUSES, true)): ?><a class="btn sm primary" href="/academy/ngv/desk.php?id=<?= (int)$a['id'] ?>">Open at the desk</a><?php endif; ?>
                <?php if ($minorA && !$gOk && in_array($st, ['new', 'reviewing'], true)): ?>
                  <?php if (filter_var((string)$a['guardian_email'], FILTER_VALIDATE_EMAIL)): ?><button class="btn sm" data-act="app_guardian_resend" data-app="<?= (int)$a['id'] ?>">Email guardian again</button><?php endif; ?>
                <?php endif; ?>
                <?php if ($st === 'new'): ?><button class="btn sm" data-act="app_status" data-app="<?= (int)$a['id'] ?>" data-status="reviewing">Mark as reviewing</button><?php endif; ?>
                <?php if ($st === 'rejected'): ?><button class="btn sm" data-act="app_status" data-app="<?= (int)$a['id'] ?>" data-status="reviewing" data-reopen="1">Reopen for review</button><?php endif; ?>
                <?php if (!in_array($st, ['rejected', 'withdrawn'], true)): ?><button class="btn sm" data-act="app_status" data-app="<?= (int)$a['id'] ?>" data-status="rejected">Reject application</button><?php endif; ?>
              <?php else: ?>
                <?php if ((int)$a['member_id'] > 0): ?><a class="btn sm" href="?m=<?= (int)$a['member_id'] ?>#record">Open their record</a><?php endif; ?>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      </div>
      <?php endif; ?>
    </div>
  </section>

  <?php $guMissing = $isAdmin ? NgvGuarantor::missing(200) : []; if ($guMissing): ?>
  <section class="card" id="no-guarantor" aria-labelledby="h-nog">
    <header><h2 id="h-nog">Vanguards without a guarantor seen</h2><span class="sp"></span><span class="sub"><?= count($guMissing) ?> · everyone on the programme needs one, seen in person with their ID</span></header>
    <div class="body"><p class="sub">
      <?php foreach ($guMissing as $i => $gm): ?><?= $i ? ' · ' : '' ?><a href="?m=<?= (int) $gm['member_id'] ?>#guarantor"><?= $e($gm['name'] !== '' ? $gm['name'] : '#' . $gm['member_id']) ?></a><?= $gm['state'] === 'named' ? ' <span class="sub">(named, not seen)</span>' : '' ?><?php endforeach; ?>
    </p></div>
  </section>
  <?php endif; ?>

  <!-- ══ 4. The people, and one person's record ════════════════════════════ -->
  <div class="shell">
    <!-- The roster is the navigation, so on a wide screen it stays put while a
         record is read; the record itself flows rather than sitting in a second
         scrollbar of its own. -->
    <section class="card roster" id="roster" aria-labelledby="h-roster">
      <header><h2 id="h-roster">Vanguards</h2> <span class="sp"></span><span class="sub">
        <?= count($roster) ?><?= $rosterAll > count($roster) ? ' of ' . $rosterAll : '' ?> shown<?php
          if ($filtered): ?> · <a href="?<?= $mid > 0 ? 'm=' . $mid : '' ?>">clear filter</a><?php endif; ?></span></header>
      <div class="body">
        <div class="enroll">
          <input id="enrollEmail" type="email" placeholder="Enrol by member email…">
          <button class="btn primary" id="enrollBtn">Enrol member</button>
        </div>
        <!-- Filters in the query string, so a filtered view is a URL a
             coordinator can send to another one. -->
        <form method="get" class="rfilter">
          <?php if ($mid > 0): ?><input type="hidden" name="m" value="<?= $mid ?>"><?php endif; ?>
          <input name="r" value="<?= $e($fQuery) ?>" placeholder="Name, email or track…">
          <select name="s">
            <option value="">Any status</option>
            <?php foreach (NgvMember::STATUSES as $st): ?>
              <option value="<?= $e($st) ?>" <?= $fStatus === $st ? 'selected' : '' ?>><?= $e(ucfirst($st)) ?></option>
            <?php endforeach; ?>
          </select>
          <?php if ($cohorts): ?>
          <select name="c">
            <option value="">Any cohort</option>
            <?php foreach ($cohorts as $co): ?>
              <option value="<?= $e($co) ?>" <?= $fCohort === $co ? 'selected' : '' ?>><?= $e($co) ?></option>
            <?php endforeach; ?>
          </select>
          <?php endif; ?>
          <button class="btn">Filter roster</button>
        </form>
        <div class="tbl">
        <table>
          <thead><tr><th>Name</th><th>Track</th><th>Status</th><th>Received</th><th>Certs</th></tr></thead>
          <tbody>
          <?php foreach ($roster as $r): $on = $sel && (int)$r['member_id'] === (int)$sel['member_id']; ?>
            <tr class="<?= $on ? 'on' : '' ?>">
              <td><a href="?m=<?= (int)$r['member_id'] ?>"><?= $e((string)($r['name'] ?: ('#'.$r['member_id']))) ?></a><br><span class="sub"><?= $e((string)$r['email']) ?></span></td>
              <td><?= $e((string)($r['track'] ?: '—')) ?><?= !empty($r['cohort']) ? '<br><span class="sub">'.$e((string)$r['cohort']).'</span>' : '' ?></td>
              <td><span class="badge b-<?= $e((string)$r['status']) ?>"><?= $e((string)$r['status']) ?></span></td>
              <td>₦<?= number_format((int)($r['paid_total'] ?? 0)) ?></td>
              <td><?= (int)($r['cert_count'] ?? 0) ?></td>
            </tr>
          <?php endforeach; ?>
          <?php if (!$roster): ?><tr><td colspan="5" class="sub"><?= $filtered
              ? 'Nobody matches that filter. <a href="?' . ($mid > 0 ? 'm=' . $mid : '') . '">Show everybody</a>.'
              : 'No participants yet — enrol a member by email above.' ?></td></tr><?php endif; ?>
          </tbody>
        </table>
        </div>
      </div>
    </section>

    <!-- Detail -->
    <section class="card" id="record" aria-labelledby="h-record">
      <header><h2 id="h-record">Participant record<?= $sel ? ' · ' . $e((string)($sel['name'] ?: ('#'.$sel['member_id']))) : '' ?></h2></header>
      <div class="body">
      <?php if (!$sel): ?>
        <p class="sub">Select a vanguard on the left to record fees, add certifications, or change their status.</p>
      <?php else: $m = (int)$sel['member_id']; ?>
        <div class="fld"><span class="sub"><?= $e((string)$sel['email']) ?> · member #<?= $m ?> · joined <?= $e(substr((string)($sel['start_date'] ?: $sel['created_at']),0,10)) ?></span></div>

        <div class="sect"><h3>Enrolment</h3>
          <div class="grid2">
            <select id="f_status">
              <?php foreach (NgvMember::STATUSES as $s): ?><option value="<?= $e($s) ?>" <?= $sel['status']===$s?'selected':'' ?>><?= $e(ucfirst($s)) ?></option><?php endforeach; ?>
            </select>
            <select id="f_track">
              <option value="">— No track —</option>
              <?php foreach ($trackNames as $tn): ?><option value="<?= $e($tn) ?>" <?= $sel['track']===$tn?'selected':'' ?>><?= $e($tn) ?></option><?php endforeach; ?>
            </select>
          </div>
          <div class="grid2">
            <select id="f_plan">
              <option value="">— No plan —</option>
              <?php
              /* Switched-on plans, plus this member's own if it has since been
                 retired — dropping it would show them as having no plan, and
                 saving the form would then clear the field that prices their
                 fee. It is labelled so staff can see why it is there. */
              $cur  = (string) ($sel['plan'] ?? '');
              $offer = $planOn;
              if ($cur !== '' && !isset($offer[$cur])) {
                  $offer[$cur] = $planCat[$cur] ?? ['priceLabel' => ''];
                  $offer[$cur]['priceLabel'] = trim((string) ($offer[$cur]['priceLabel'] ?? '') . ' · no longer offered', ' ·');
              }
              foreach ($offer as $pn => $pl): ?>
                <option value="<?= $e((string)$pn) ?>" <?= $cur === (string)$pn ? 'selected' : '' ?>>
                  <?= $e((string)$pn) ?> · <?= $e((string)$pl['priceLabel']) ?></option>
              <?php endforeach; ?>
            </select>
            <input id="f_cohort" placeholder="Cohort (e.g. 2026 Alpha)" value="<?= $e((string)$sel['cohort']) ?>">
          </div>
          <div class="grid2">
            <label class="sub">Enrolled from
              <input id="f_start" type="date" value="<?= $e(substr((string)($sel['start_date'] ?: $sel['created_at']), 0, 10)) ?>"
                     max="<?= $e(function_exists('av_today_tz') ? av_today_tz() : gmdate('Y-m-d')) ?>"></label>
            <?php $win = NgvMember::programmeWindow($sel); ?>
            <label class="sub">Programme ends<?= $win['override'] ? ' (set for this person)' : ' (twelve months on the programme)' ?>
              <input id="f_end" type="date" value="<?= $e($win['override'] ? (string) $win['end'] : '') ?>"
                     placeholder="<?= $e((string) $win['end']) ?>"
                     title="Leave empty to let the programme clock decide (<?= $e((string) $win['end']) ?>: the standard year plus time that did not count). Set a date only to override it."></label>
          </div>
          <?php $clk = $win; $clkFor = 'staff'; $clkAllowance = NgvClock::allowanceLeft($sel); include __DIR__ . '/_programme-clock.php'; ?>
          <?php $gu = NgvGuarantor::of($m); $guMinor = NgvGuarantor::isMinor($m); ?>
          <div class="fld" id="guarantor" style="border:1px solid <?= $gu['state'] === 'seen' ? '#cfe9d8' : '#f3c9c4' ?>;border-radius:12px;padding:12px;margin-top:12px">
            <b>Guarantor</b> <span class="badge b-<?= $gu['state'] === 'seen' ? 'active' : 'withdrawn' ?>"><?= $e(NgvGuarantor::STATES[$gu['state']]) ?></span>
            <?php if ($gu['name'] !== ''): ?><br><span class="sub"><?= $e($gu['name']) ?> · <?= $e($gu['relationship']) ?> · <?= $e($gu['phone']) ?><?= $gu['email'] !== '' ? ' · ' . $e($gu['email']) : '' ?><?= $gu['seen_at'] !== '' ? ' · seen ' . $e(substr($gu['seen_at'], 0, 10)) : '' ?></span><?php endif; ?>
            <p class="sub">Every vanguard needs a guarantor, seen in person with their ID<?= $guMinor ? ' — and as they are under 18, it must be their parent or guardian, with an email' : '' ?>. Record one here when they come in<?= $gu['state'] === 'seen' ? ', or to replace this one' : '' ?>.</p>
            <details<?= $gu['state'] !== 'seen' ? ' open' : '' ?>><summary class="sub">Record a guarantor seen in person</summary>
              <div class="row" style="display:flex;flex-wrap:wrap;gap:6px;margin-top:6px">
                <input id="gu_name" placeholder="Full name" aria-label="Guarantor's full name">
                <select id="gu_rel" aria-label="How they know the vanguard"><option value="">How they know them</option><?php foreach (NgvRegistration::RELATIONSHIPS as $rk => $rl): ?><option value="<?= $e($rk) ?>"><?= $e($rl) ?></option><?php endforeach; ?></select>
                <input id="gu_rel_other" placeholder="If other, what" aria-label="If other, what they are to the vanguard">
                <input id="gu_phone" type="tel" placeholder="Phone" aria-label="Guarantor's phone">
                <input id="gu_email" type="email" placeholder="Email<?= $guMinor ? ' (required)' : '' ?>" aria-label="Guarantor's email">
                <input id="gu_id" placeholder="ID seen (e.g. NIN slip)" aria-label="Which ID of theirs you saw">
                <button class="btn sm primary" data-act="guarantor_save" data-m="<?= $m ?>">Save guarantor</button>
              </div>
            </details>
          </div>
          <?php $refList = NgvReferees::forMember($m); if ($refList): ?><div class="fld"><?php include __DIR__ . '/_references.php'; ?></div><?php endif; ?>
          <p class="sub"><?= $win['end'] === '' ? 'No start date, so no programme year yet.'
              : ($win['elapsed'] ? 'Programme year ended ' . $e((string) $win['end']) . '.'
                 : 'Programme year ends ' . $e((string) $win['end']) . ' — ' . (int) $win['daysLeft'] . ' day(s) left. Completed automatically then; membership and commitment stop, an agreed training fee does not.') ?></p>
          <div class="grid2">
            <select id="f_phase">
              <option value="" <?= $sel['phase']===''?'selected':'' ?>>Phase — not set</option>
              <option value="1" <?= $sel['phase']==='1'?'selected':'' ?>>Phase 1</option>
              <option value="2" <?= $sel['phase']==='2'?'selected':'' ?>>Phase 2</option>
              <option value="done" <?= $sel['phase']==='done'?'selected':'' ?>>Completed</option>
            </select>
          </div>
          <?php $bdRec = Birthdays::of($m); ?>
          <div class="grid2">
            <label class="sub">Birthday <span class="sub">(YYYY-MM-DD, or MM-DD if the year is not known)</span>
              <input id="f_bday" maxlength="10" placeholder="2009-07-14" value="<?= $e($bdRec ? ($bdRec['year'] ? $bdRec['year'] . '-' : '') . $bdRec['birthday'] : '') ?>"></label>
          </div>
          <div class="btns"><button class="btn primary sm" data-act="admin" data-m="<?= $m ?>">Save enrolment</button></div>
          <p class="sub"><b>Enrolled from</b> decides what the accrual charges from and when a training schedule starts.
             Changing it moves what happens NEXT — charges already posted keep the figures they were posted at, like
             everything else here. Void them if they should not have existed.</p>
        </div>

        <!-- ── Their account ──────────────────────────────────────────────
             One figure, then the lines it is made of, then every entry behind
             it. Nothing here is computed in the template. -->
        <?php $A = $selAcct; ?>
        <div class="sect"><h3>Account</h3>
          <?php if (empty($A['enabled'])): ?>
            <p class="sub">Fees are switched off, so nothing is being charged. Turn them on under
               <a href="#fees">Fees &amp; amounts</a>.</p>
          <?php endif; ?>
          <div class="figure <?= (int)$A['payable'] > 0 ? '' : 'clear' ?>">
            <?= (int)$A['payable'] > 0 ? '₦' . number_format((int)$A['payable']) : 'All clear' ?>
            <span class="sub"><?= (int)$A['payable'] > 0 ? 'outstanding' : 'nothing outstanding' ?></span>
          </div>
          <?php if ((int)$A['payable'] > 0): ?>
            <p class="btns"><a class="btn sm primary" href="#pay">Record a payment</a> <a class="btn sm" href="#waive">Waive or write off</a></p>
          <?php endif; ?>
          <?php if ((int)$A['paidAhead'] > 0): ?>
            <p class="sub">₦<?= number_format((int)$A['paidAhead']) ?> paid ahead on a line that is already settled — it is
               reported rather than netted off, so it cannot hide arrears somewhere else.</p>
          <?php endif; ?>
          <?php if ((int)$A['unallocated'] > 0): ?>
            <p class="sub">₦<?= number_format((int)$A['unallocated']) ?> received without a fee line against it. It reduces the
               account, not a line.</p>
          <?php endif; ?>
          <?php if (!empty($A['atCap'])): ?>
            <p class="sub">This account is at the ₦<?= number_format((int)$A['cap']) ?> ceiling — accrual has stopped.</p>
          <?php endif; ?>

          <table>
            <tbody>
            <?php foreach ($A['lines'] as $ln): ?>
              <tr>
                <td><b><?= $e((string)$ln['label']) ?></b><br><span class="sub"><?= $e((string)$ln['detail']) ?></span></td>
                <td class="num">
                  <?php if (!empty($ln['free'])): ?><span class="badge b-active">Free</span>
                  <?php elseif ((int)$ln['due'] > 0): ?><b>₦<?= number_format((int)$ln['due']) ?></b><br><span class="sub">due</span>
                  <?php elseif ((int)$ln['charged'] > 0): ?><span class="badge b-active">Settled</span>
                  <?php else: ?><span class="sub">—</span><?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>

          <div class="btns">
            <button class="btn sm" data-act="statement" data-m="<?= $m ?>">Email them a statement</button>
            <button class="btn sm" data-act="remind_off" data-m="<?= $m ?>" data-off="<?= !empty($A['remindOff']) ? '0' : '1' ?>">
              <?= !empty($A['remindOff']) ? 'Start chasing again' : 'Stop chasing this person' ?></button>
          </div>
          <p class="sub">A statement says where they stand — fee lines, instalments, fines with their reasons, and any
             damage. Safe to send to somebody who owes nothing.</p>
        </div>

        <!-- The training fee, as a commitment with a shape. ₦240,000 posted as
             one charge is a wall: the same fact shouted every fortnight, and a
             reminder quoting a figure nobody could pay this month. -->
        <div class="sect" id="tfee"><h3>Training fee</h3>
          <?php $T = is_array($A['training'] ?? null) && !empty($A['training']) ? $A['training'] : null; ?>
          <?php if ($T): ?>
            <p class="sub"><b>₦<?= number_format((int)$T['total']) ?></b>
               <?= (int)$T['months'] > 1 ? 'over ' . (int)$T['months'] . ' months from ' . $e((string)$T['from']) : 'in full' ?>
               · <?= (int)$T['settled'] ?> charged · ₦<?= number_format((int)$T['paid']) ?> paid</p>
            <div class="tw-bar tw-bar--lg" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-label="Training fee paid"
                 aria-valuenow="<?= (int)$T['total'] > 0 ? min(100, (int) floor(100 * (int)$T['paid'] / (int)$T['total'])) : 0 ?>"><span style="width:<?= (int)$T['total'] > 0 ? min(100, (int) floor(100 * (int)$T['paid'] / (int)$T['total'])) : 0 ?>%"></span></div>
            <!-- Month by month — the same rows the participant sees on their
                 dashboard, so a question about one has the answer in front of
                 both people. -->
            <ol class="tw-sched">
              <?php foreach ($T['instalments'] as $i): ?>
                <li class="tw-inst tw-inst--<?= $e((string)$i['state']) ?>">
                  <span class="n"><?= (int)$i['n'] ?></span>
                  <span class="mo"><?= $e(date('M Y', (int) strtotime($i['period'] . '-01'))) ?></span>
                  <span class="amt">₦<?= number_format((int)$i['amount']) ?></span>
                  <span class="st"><?= $i['state'] === 'charged' ? 'charged' : ($i['state'] === 'due' ? 'due — goes on at the next run' : 'to come') ?></span>
                </li>
              <?php endforeach; ?>
            </ol>
            <p class="sub">Each instalment lands on the account as its month arrives. Whether a charged one is paid shows in the ledger below.</p>
            <div class="btns"><button class="btn sm" data-act="training_stop" data-m="<?= $m ?>">Stop future instalments</button></div>
            <p class="sub">Stopping leaves what has already been charged on the account — that happened. Whether the rest
               should still be asked for is a separate decision: waive it, or write it off.</p>
          <?php else: ?>
            <div class="grid2">
              <input id="t_amount" type="number" min="0" step="1000"
                     value="<?= (int)$A['planFee'] > 0 ? (int)$A['planFee'] : '' ?>"
                     placeholder="Total (₦)<?= (int)$A['planFee'] > 0 ? '' : ' — no paid plan chosen' ?>">
              <select id="t_months">
                <?php foreach ([1 => 'In full', 3 => 'Over 3 months', 6 => 'Over 6 months', 12 => 'Over 12 months'] as $mo => $lbl): ?>
                  <option value="<?= $mo ?>" <?= (int)($fees['trainingInstalments'] ?? 12) === $mo ? 'selected' : '' ?>><?= $e($lbl) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="btns"><button class="btn sm" data-act="training" data-m="<?= $m ?>">Agree this training fee</button></div>
            <p class="sub">Prefilled from their plan (<?= $A['planLabel'] !== '' ? $e((string)$A['planLabel']) : 'none chosen yet' ?>), and
               the total is frozen once agreed — a later price edit on the public page moves what the next person is quoted, not this.</p>
          <?php endif; ?>
        </div>

        <div class="sect" id="pay"><h3>Record a payment</h3>
          <div class="grid2">
            <select id="p_kind">
              <?php foreach (NgvLedger::CREDIT_LINES as $k): ?><option value="<?= $e($k) ?>" <?= $k==='commitment'?'selected':'' ?>><?= $e($kindLabel[$k] ?? $k) ?></option><?php endforeach; ?>
            </select>
            <input id="p_amount" type="number" min="0" step="100" placeholder="Amount (₦)">
          </div>
          <div class="grid2">
            <input id="p_period" placeholder="For which period: 2026 or 2026-08">
            <input id="p_method" placeholder="Method (transfer, cash…)">
          </div>
          <div class="grid2">
            <input id="p_ref" placeholder="Reference on the receipt (optional)">
            <input id="p_paid_on" type="date" aria-label="Day it was paid">
          </div>
          <label class="sub">The receipt, transfer slip or bank alert — required<input id="p_evidence" type="file" accept="image/*,application/pdf"></label>
          <div class="btns"><button class="btn primary sm" data-act="payment_offline" data-m="<?= $m ?>">Check and record payment</button></div>
          <p class="sub" id="p_result" role="status"></p>
          <p class="sub">Allocated to the line it pays, so “square on membership, two months behind on commitment” survives
             into the figure instead of being flattened into one total. Somebody who handed over cash has no other proof it
             arrived, so the receipt goes immediately — untick it only when typing in a backlog.</p>
        </div>

        <!-- A fine is the one charge somebody will dispute, so the reason is
             part of the row rather than a note somebody may or may not write. -->
        <div class="sect"><h3>Issue a fine or an adjustment</h3>
          <div class="grid2">
            <select id="x_kind"><option value="fine">Fine</option><option value="adjustment">Adjustment</option></select>
            <input id="x_amount" type="number" min="0" step="100" placeholder="Amount (₦)">
          </div>
          <select id="x_reason">
            <?php foreach (NgvLedger::FINE_REASONS as $k => $lbl): ?><option value="<?= $e($k) ?>"><?= $e($lbl) ?></option><?php endforeach; ?>
          </select>
          <input id="x_note" placeholder="What happened (required for “Other” and for adjustments)">
          <div class="btns"><button class="btn sm" data-act="charge" data-m="<?= $m ?>">Post fine or adjustment</button></div>
          <p class="sub">“Late four times in August” is answerable later. “Misconduct” is not.</p>
        </div>

        <!-- No one is turned away for lack: the page says so, so the ledger has
             to be able to act on it, and to record who did. -->
        <div class="sect" id="waive"><h3>Stop asking for part of what is owed</h3>
          <div class="grid2">
            <select id="w_kind">
              <?php foreach (['commitment','membership','programme','fine','other'] as $k): ?><option value="<?= $e($k) ?>"><?= $e($kindLabel[$k] ?? $k) ?></option><?php endforeach; ?>
            </select>
            <input id="w_amount" type="number" min="0" step="100" placeholder="Amount (₦)">
          </div>
          <input id="w_reason" placeholder="Why (required — this is the part worth reading later)">
          <div class="btns">
            <button class="btn sm" data-act="waive" data-m="<?= $m ?>">Waive it</button>
            <button class="btn sm" data-act="writeoff" data-m="<?= $m ?>">Write it off</button>
          </div>
          <p class="sub"><b>Waive</b> when this person should not be asked — no one is turned away for lack.
             <b>Write off</b> when the programme has stopped carrying the balance at all, which is usually what a
             withdrawal leaves behind. Either way the charge stays on the record: voiding would say it should never
             have existed, which is a different and usually untrue thing.</p>
        </div>

        <?php if (!empty($A['entries'])): ?>
        <div class="sect"><h3>Ledger (<?= count($A['entries']) ?>)</h3>
          <?php foreach ($A['entries'] as $en): ?>
          <div class="pay-row<?= $en['void'] ? ' voided' : '' ?>">
            <span>
              <span class="dir <?= $en['side'] ?>"><?= $en['side'] === 'charge' ? '+' : '−' ?></span>
              ₦<?= number_format((int)$en['amount']) ?>
              <b><?= $e($en['side'] === 'credit' ? ($creditWord[$en['creditKind']] ?? 'Payment') . ' · ' . ($kindLabel[$en['kind']] ?? $en['kind'])
                                                 : ($kindLabel[$en['kind']] ?? $en['kind'])) ?></b>
              <?= $en['period'] !== '' ? '<span class="sub">(' . $e((string)$en['period']) . ')</span>' : '' ?>
              <?php if ($en['note'] !== ''): ?><br><span class="sub"><?= $e((string)$en['note']) ?></span><?php endif; ?>
              <?php if ($en['reference'] !== '' || $en['method'] !== ''): ?><br><span class="sub"><?= $e(trim($en['method'] . ' ' . $en['reference'])) ?></span><?php endif; ?>
              <?php if ($en['side'] === 'credit' && $en['creditKind'] === 'payment'):
                        $rc = NgvLedger::receiptFor((int) $en['id']); ?>
                <?php if ($rc): ?>
                <br><span class="sub">Receipt
                  <a href="/academy/ngv/receipt.php?id=<?= (int)$rc['id'] ?>&amp;c=<?= urlencode($rc['code']) ?>"
                     target="_blank" rel="noopener"><?= $e($rc['no']) ?></a>
                  <?= $rc['issuedAt'] !== '' ? '· emailed ' . $e(substr((string)$rc['issuedAt'], 0, 10)) : '· not emailed yet' ?></span>
                <?php endif; ?>
              <?php endif; ?>
              <?php if ($en['void']): ?><br><span class="sub">Void — <?= $e((string)$en['voidReason']) ?></span><?php endif; ?>
            </span>
            <span class="sp"></span>
            <span class="sub"><?= $e(substr((string)$en['created_at'], 0, 10)) ?></span>
            <?php if (!$en['void'] && $en['side'] === 'credit' && $en['creditKind'] === 'payment'): ?>
              <button class="btn sm" data-act="receipt" data-pid="<?= (int)$en['id'] ?>">Email receipt</button>
            <?php endif; ?>
            <?php if (!$en['void']): ?>
              <button class="btn sm" data-act="void" data-side="<?= $e($en['side']) ?>" data-eid="<?= (int)$en['id'] ?>">Void entry</button>
            <?php endif; ?>
          </div>
          <?php endforeach; ?>
          <p class="sub">Nothing is ever deleted. A corrected mistake stays here with its reason, because “why is this
             different from last month” is the question an account has to be able to answer.</p>
        </div>
        <?php endif; ?>

        <!-- ══ Damage ═══════════════════════════════════════════════════════
             The incident, then — separately, later, and only if somebody decides
             — the money. `assessed` is what it cost; `charged` is what this
             person is being asked for. They are allowed to differ, and a
             programme that bills a nineteen-year-old retail for an accident
             should have to type that number rather than get it by default. -->
        <div class="sect" id="damage"><h3>Damage</h3>
          <?php if ($selDmg): ?>
            <?php foreach ($selDmg as $d): ?>
              <div class="dmg">
                <div class="dmg-head">
                  <b><?= $e((string)$d['item']) ?></b>
                  <span class="badge <?= $d['open'] ? 'b-applicant' : ($d['status']==='charged' ? 'b-withdrawn' : 'b-active') ?>"><?= $e((string)$d['statusLabel']) ?></span>
                  <?php if ($d['selfReport']): ?><span class="pill pill-on">told us themselves</span><?php endif; ?>
                  <span class="sp"></span>
                  <span class="sub"><?= $e((string)$d['occurred_on']) ?></span>
                </div>
                <p class="sub"><?= $e((string)$d['severityLabel']) ?><?= $d['place'] !== '' ? ' · ' . $e((string)$d['place']) : '' ?>
                  <?php if ((int)$d['estimate'] > 0): ?> · first guess ₦<?= number_format((int)$d['estimate']) ?><?php endif; ?>
                  <?php if ((int)$d['assessed'] > 0): ?> · assessed <b>₦<?= number_format((int)$d['assessed']) ?></b><?php endif; ?>
                  <?php if ((int)$d['charged'] > 0): ?> · charged <b>₦<?= number_format((int)$d['charged']) ?></b><?php endif; ?>
                </p>
                <blockquote><?= $e((string)$d['description']) ?></blockquote>
                <?php if (!empty($d['photos'])): ?>
                  <div class="shots">
                    <?php foreach ($d['photos'] as $ph): ?>
                      <a href="<?= $e((string)$ph) ?>" target="_blank" rel="noopener">
                        <img src="<?= $e((string)$ph) ?>" alt="Photo of the reported damage to <?= $e((string)$d['item']) ?>" loading="lazy"></a>
                    <?php endforeach; ?>
                  </div>
                <?php endif; ?>
                <?php /* Staff can attach to a CLOSED record too — evidence often turns up
                         after the fact, and the file should be able to hold it. The member
                         side deliberately cannot: offering somebody an upload on a record
                         nobody will look at again implies an action that is not coming. */ ?>
                <?php if (count($d['photos']) < NgvDamage::PHOTOS_MAX): ?>
                  <label class="sub addshot">Add a photo
                    <input type="file" class="d-photo" data-for="<?= (int)$d['id'] ?>" accept="image/*" multiple></label>
                  <button class="btn sm" data-act="damage_photos" data-dmg="<?= (int)$d['id'] ?>">Attach photos</button>
                <?php endif; ?>
                <?php if ($d['outcome'] !== ''): ?><p class="sub"><b>Told them:</b> <?= $e((string)$d['outcome']) ?></p><?php endif; ?>
                <?php if ($d['open']): ?>
                  <div class="grid2">
                    <input class="d-assessed" data-for="<?= (int)$d['id'] ?>" type="number" min="0" step="500"
                           value="<?= (int)$d['assessed'] > 0 ? (int)$d['assessed'] : '' ?>" placeholder="What it costs (₦)">
                    <input class="d-charged" data-for="<?= (int)$d['id'] ?>" type="number" min="0" step="500"
                           placeholder="What to ask them for (₦)">
                  </div>
                  <input class="d-outcome" data-for="<?= (int)$d['id'] ?>"
                         placeholder="What you are telling them — they get this by email">
                  <div class="btns">
                    <button class="btn sm" data-act="damage_advance" data-dmg="<?= (int)$d['id'] ?>" data-status="assessing">Mark as being assessed</button>
                    <button class="btn sm" data-act="damage_advance" data-dmg="<?= (int)$d['id'] ?>" data-status="charged">Charge it</button>
                    <button class="btn sm" data-act="damage_advance" data-dmg="<?= (int)$d['id'] ?>" data-status="waived">Waive it</button>
                    <button class="btn sm" data-act="damage_advance" data-dmg="<?= (int)$d['id'] ?>" data-status="closed">Close, nothing owed</button>
                  </div>
                  <p class="sub">Each of these emails them. “Charge it” raises a fine with reason <i>equipment</i> on their
                     account — it shows in the fines line and is voided or waived like any other charge.</p>
                <?php else: ?>
                  <p class="sub">Closed <?= $e(substr((string)$d['updated_at'], 0, 10)) ?>.
                    <?php if ((int)$d['assessed'] > (int)$d['charged']): ?>
                      The programme carried ₦<?= number_format((int)$d['assessed'] - (int)$d['charged']) ?> of this.
                    <?php endif; ?></p>
                <?php endif; ?>
                <button class="btn sm" data-act="damage_notify" data-dmg="<?= (int)$d['id'] ?>" data-on="<?= $d['notify'] ? '0' : '1' ?>">
                  <?= $d['notify'] ? 'Stop emailing about this' : 'Email them about this again' ?></button>
              </div>
            <?php endforeach; ?>
          <?php endif; ?>

          <details class="recdmg">
            <summary class="sub">Record damage</summary>
            <div class="grid2">
              <input id="dm_item" placeholder="What was damaged (required)">
              <input id="dm_when" type="date" value="<?= $e(function_exists('av_today_tz') ? av_today_tz() : gmdate('Y-m-d')) ?>">
            </div>
            <div class="grid2">
              <select id="dm_sev">
                <?php foreach (NgvDamage::SEVERITIES as $k => $lbl): ?><option value="<?= $e($k) ?>"><?= $e($lbl) ?></option><?php endforeach; ?>
              </select>
              <input id="dm_place" placeholder="Where (optional)">
            </div>
            <textarea id="dm_desc" rows="2" placeholder="What happened (required)"></textarea>
            <input id="dm_est" type="number" min="0" step="500" placeholder="First guess at the cost, if you have one (₦)">
            <div class="btns"><button class="btn sm" data-act="damage" data-m="<?= $m ?>">Record damage</button></div>
            <p class="sub">This charges nothing. It emails them to say it has been recorded, that nothing is on their
               account, and that they will be told the cost before anything is.</p>
          </details>
        </div>

        <!-- ══ Journey ══════════════════════════════════════════════════════
             What the member's Programme view draws (lib/NgvJourney.php). Every
             figure is set here against evidence, and the note says which — the
             member sees the note under the number. Knowledge, left blank, is
             verified books × 4. -->
        <?php $jr = NgvJourney::raw($m); $jc = Ngv::get(); $jLevels = array_values(array_filter(array_map('strval', (array) ($jc['j_levels'] ?? [])), 'strlen'));
              $jRow = static function (string $k, string $label, int $max) use ($jr, $e): string {
                  $has = isset($jr[$k]);
                  return '<div class="grid2"><label>' . $e($label) . ' (0–' . $max . ')<input type="number" min="0" max="' . $max . '" class="j-in" data-k="' . $e($k) . '" value="' . ($has ? (int) $jr[$k]['value'] : '') . '" placeholder="not set"></label>'
                       . '<label>What it rests on<input class="j-note" data-k="' . $e($k) . '" maxlength="200" value="' . $e($has ? $jr[$k]['note'] : '') . '" placeholder="e.g. 2 peer commendations"></label></div>';
              }; ?>
        <div class="sect" id="journey"><h3>Journey</h3>
          <p class="sub">The level, the 8-point Vanguard score and the five engines on this member's Programme page. Score each area out of 100 against evidence; leave a box empty to leave it unset.</p>
          <details open><summary class="sub">Level and the evidence for Vanguard</summary>
            <div class="grid2">
              <label>Level<select class="j-in" data-k="level">
                <?php foreach ($jLevels as $li => $ln): ?><option value="<?= $li ?>"<?= (int) ($jr['level']['value'] ?? 0) === $li ? ' selected' : '' ?>><?= $e($ln) ?></option><?php endforeach; ?>
              </select></label>
              <label>Community project contributed<select class="j-in" data-k="need:project">
                <option value="0"<?= empty($jr['need:project']['value']) ? ' selected' : '' ?>>Not yet</option>
                <option value="1"<?= !empty($jr['need:project']['value']) ? ' selected' : '' ?>>Done</option>
              </select></label>
            </div>
            <div class="grid2">
              <label>Members mentored<input type="number" min="0" max="50" class="j-in" data-k="need:mentor" value="<?= isset($jr['need:mentor']) ? (int) $jr['need:mentor']['value'] : '' ?>" placeholder="0"></label>
              <label>Chapter sessions led<input type="number" min="0" max="50" class="j-in" data-k="need:lead" value="<?= isset($jr['need:lead']) ? (int) $jr['need:lead']['value'] : '' ?>" placeholder="0"></label>
            </div>
          </details>
          <details><summary class="sub">The 8-point Vanguard score</summary>
            <?php foreach (NgvJourney::SCORE as $sk => $sl) echo $jRow('score:' . $sk, $sl, 100); ?>
          </details>
          <details><summary class="sub">The five engines (this term, %)</summary>
            <?php foreach (NgvJourney::ENGINES as $ek => $el) echo $jRow('engine:' . $ek, $el, 100); ?>
          </details>
          <?php $jSchools = array_values((array) ($jc['j_schools'] ?? [])); if ($jSchools): ?>
          <details><summary class="sub">Academy modules completed</summary>
            <div class="grid2">
            <?php foreach ($jSchools as $si => $sc): if (!is_array($sc) || trim((string) ($sc['name'] ?? '')) === '') continue; $of = max(1, (int) ($sc['modules'] ?? 6)); ?>
              <label><?= $e((string) $sc['name']) ?> (of <?= $of ?>)<input type="number" min="0" max="<?= $of ?>" class="j-in" data-k="school:<?= (int) $si ?>" value="<?= isset($jr['school:' . $si]) ? (int) $jr['school:' . $si]['value'] : '' ?>" placeholder="0"></label>
            <?php endforeach; ?>
            </div>
          </details>
          <?php endif; ?>
          <div class="btns"><button class="btn primary sm" data-act="journey_set" data-m="<?= $m ?>">Save journey</button></div>
        </div>

        <div class="sect"><h3>Add a certification</h3>
          <input id="c_title" placeholder="Certificate title (required)">
          <div class="grid2">
            <input id="c_by" placeholder="Issued by">
            <input id="c_on" type="date">
          </div>
          <div class="btns"><button class="btn primary sm" data-act="cert" data-m="<?= $m ?>">Add certification</button></div>
        </div>

        <?php if ($selCerts): ?>
        <div class="sect"><h3>Certifications</h3>
          <?php foreach ($selCerts as $cert): ?>
          <div class="pay-row<?= !empty($cert['revoked']) ? ' voided' : '' ?>">
            <span>🏅 <b><?= $e((string)$cert['title']) ?></b>
              <span class="sub"><?= $e((string)$cert['issued_by']) ?></span>
              <br><span class="sub">
                <a href="/academy/ngv/certificate.php?id=<?= (int)$cert['id'] ?>&amp;c=<?= urlencode((string)$cert['code']) ?>"
                   target="_blank" rel="noopener">open verify link</a>
                <?php if (!empty($cert['revoked'])): ?>
                  · revoked <?= $e(substr((string)$cert['revoked_at'], 0, 10)) ?>
                  <?= (string)$cert['revoke_reason'] !== '' ? '— ' . $e((string)$cert['revoke_reason']) : '' ?>
                <?php endif; ?>
              </span>
            </span>
            <span class="sp"></span>
            <span class="sub"><?= $e(substr((string)($cert['issued_on'] ?: $cert['created_at']),0,10)) ?></span>
            <?php if (empty($cert['revoked'])): ?>
              <button class="btn sm" data-act="cert_revoke" data-cert="<?= (int)$cert['id'] ?>">Revoke certificate</button>
            <?php endif; ?>
          </div>
          <?php endforeach; ?>
          <p class="sub">Revoked, never deleted. The link is public and may already be with an employer — deleting it
             would make a real link read as a forgery, so it keeps working and says it was withdrawn.</p>
        </div>
        <?php endif; ?>
      <?php endif; ?>
      </div>
    </section>
  </div>

  <!-- ══ 5. What the programme charges, and the runs that act on it ════════
       Last because it is settled rarely and read often: the queues above are
       what a coordinator opens this page for. -->
  <?php $moneyHolds = NgvLedger::holds('pending'); if ($moneyHolds): ?>
  <section class="card" id="holds" aria-labelledby="h-holds">
    <header><h2 id="h-holds">Waiting for a second approver</h2><span class="sp"></span>
      <span class="sub">waivers, write-offs and voids over ₦<?= number_format(NgvLedger::HOLD_ABOVE) ?></span></header>
    <div class="body">
      <?php foreach ($moneyHolds as $h): $mine = (int) $h['requested_by'] === (int) (LmsAuth::user()['id'] ?? 0); ?>
        <div class="row">
          <div><b><?= $e(ucfirst((string) $h['action'])) ?> ₦<?= number_format((int) $h['amount']) ?></b> · <?= $e((string) $h['line']) ?> · member #<?= (int) $h['member_id'] ?>
            <div class="sub"><?= $e((string) $h['reason']) ?> — asked by user #<?= (int) $h['requested_by'] ?>, <?= $e(substr((string) $h['requested_at'], 0, 10)) ?></div></div>
          <div class="btns">
            <button class="btn sm primary" data-act="hold_decide" data-hold="<?= (int) $h['id'] ?>" data-approve="1"<?= $mine ? ' disabled title="You asked for this. Another admin approves it."' : '' ?>>Approve and apply</button>
            <button class="btn sm" data-act="hold_decide" data-hold="<?= (int) $h['id'] ?>" data-approve="0"<?= $mine ? ' disabled' : '' ?>>Decline it</button>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  </section>
  <?php endif; ?>
  <div class="cols">
    <section class="card" id="fees" aria-labelledby="h-fees">
      <header><h2 id="h-fees">Fees &amp; amounts</h2>
        <span class="pill <?= !empty($fees['enabled']) ? 'pill-on' : 'pill-off' ?>"><?= !empty($fees['enabled']) ? 'On' : 'Off' ?></span>
        <span class="sp"></span>
        <span class="sub">membership · commitment · training · fines</span>
      </header>
      <div class="body">
        <div class="sect"><h3>What is being charged</h3>
          <div class="amts">
            <?php foreach (['membership' => 'Membership', 'commitment' => 'Monthly commitment'] as $k => $lbl):
                  $a = $amounts[$k] ?? ['amount' => 0, 'cadence' => '', 'source' => '']; ?>
              <div class="amt-box">
                <div class="k"><?= $e($lbl) ?></div>
                <div class="v">₦<?= number_format((int)$a['amount']) ?> <span class="sub">/ <?= $e((string)$a['cadence']) ?></span></div>
                <div class="sub"><?= $e($srcWord[(string)$a['source']] ?? (string)$a['source']) ?></div>
              </div>
            <?php endforeach; ?>
            <div class="amt-box">
              <div class="k">Programme fee</div>
              <?php $pT = NgvProgrammeFee::terms(); ?>
              <div class="v"><?= $pT['rate'] !== null ? '₦' . number_format((int) $pT['rate']) : 'Not set' ?>
                <span class="sub"><?= $e(NgvProgrammeFee::BASIS_LABEL[$pT['basis']]) ?></span></div>
              <div class="sub"><?= $e(['page' => 'the plan price on the page', 'pinned' => 'set below', 'fallback' => 'default — no price on the page', 'unset' => 'set a rate below'][$pT['source']] ?? '') ?></div>
            </div>
          </div>
          <p class="sub">
            The figures come from <a href="/academy/ngv/edit.php" target="_blank" rel="noopener">the public NGV page</a> — edit them
            there and the ledger follows, so a receipt can never disagree with the website. Pin one below only when the page cannot say it.
          </p>
        </div>
        <div class="sect"><h3>How it runs</h3>
          <label class="chk"><input type="checkbox" id="s_enabled" <?= !empty($fees['enabled']) ? 'checked' : '' ?>> Charge membership and monthly commitment</label>
          <label class="chk"><input type="checkbox" id="s_trainingAuto" <?= !empty($fees['trainingAuto']) ? 'checked' : '' ?>> Also raise the training fee automatically</label>
          <p class="sub">The plan is set by staff here (participants see it read-only). Left off, the training fee is raised by you
             from their record — one press, priced from the plan — so nobody can give themselves a ₦240,000 debt by clicking about.</p>
          <div class="grid2">
            <div class="fld"><label for="s_accrueFrom">Charge nothing before</label>
              <input id="s_accrueFrom" type="date" value="<?= $e((string)($fees['accrueFrom'] ?? '')) ?>">
              <p class="sub">The rollout guard. Set to the month you switched fees on, so turning the ledger on for a
                 programme with history does not back-charge a year on the first run.</p></div>
            <div class="fld"><label for="s_balanceCap">Stop an account at</label>
              <input id="s_balanceCap" type="number" min="0" step="1000" value="<?= (int)($fees['balanceCap'] ?? 0) ?>">
              <p class="sub">Accrual stops here rather than growing into a figure nobody will pay. 0 = no ceiling.</p></div>
          </div>
          <div class="grid2">
            <div class="fld"><label for="s_membershipYearly">Pin membership (₦/year)</label>
              <input id="s_membershipYearly" type="number" min="0" step="500" placeholder="auto — read off the page"
                     value="<?= $fees['membershipYearly'] === null ? '' : (int)$fees['membershipYearly'] ?>"></div>
            <div class="fld"><label for="s_commitmentMonthly">Pin commitment (₦/month)</label>
              <input id="s_commitmentMonthly" type="number" min="0" step="100" placeholder="auto — read off the page"
                     value="<?= $fees['commitmentMonthly'] === null ? '' : (int)$fees['commitmentMonthly'] ?>"></div>
          </div>
        </div>

        <div class="sect"><h3>Programme fee</h3>
          <p class="sub">Worked off through the internship, never asked for while somebody is on the programme, written off when they
             finish; what is left becomes owed only if they withdraw. Each participant keeps the terms on the MoU they signed —
             changing these changes what the <b>next</b> person signs.</p>
          <div class="grid2">
            <div class="fld"><label for="s_programmeBasis">Charged</label>
              <select id="s_programmeBasis">
                <?php foreach (NgvProgrammeFee::BASES as $bs): ?>
                  <option value="<?= $e($bs) ?>" <?= ($fees['programmeBasis'] ?? 'total') === $bs ? 'selected' : '' ?>><?= $e(ucfirst(NgvProgrammeFee::BASIS_LABEL[$bs])) ?></option>
                <?php endforeach; ?>
              </select>
              <p class="sub">"Per term" counts the terms their CACENTRE runs; "per meeting day" and "per week" count the days it meets.
                 Only days they are active are charged.</p></div>
            <div class="fld"><label for="s_programmeRate">Amount (₦)</label>
              <input id="s_programmeRate" type="number" min="0" step="500" placeholder="for the year: read off the page"
                     value="<?= ($fees['programmeRate'] ?? null) === null ? '' : (int)$fees['programmeRate'] ?>">
              <p class="sub">For the year, or per term, day or week, to match. Changing how it is charged needs the amount
                 changed with it, so the old figure is never carried to the new basis.</p></div>
          </div>
          <div class="grid2">
            <div class="fld"><label for="s_trainingMonths">Training half (months)</label>
              <input id="s_trainingMonths" type="number" min="1" max="<?= (int) NgvProgrammeFee::MONTHS_MAX ?>" value="<?= (int)($fees['trainingMonths'] ?? 6) ?>"></div>
            <div class="fld"><label for="s_internshipMonths">Internship half (months)</label>
              <input id="s_internshipMonths" type="number" min="1" max="<?= (int) NgvProgrammeFee::MONTHS_MAX ?>" value="<?= (int)($fees['internshipMonths'] ?? 6) ?>">
              <p class="sub">The fee is worked off, day by active day, across this half.</p></div>
          </div>
        </div>

        <div class="sect"><h3>Reminders</h3>
          <label class="chk"><input type="checkbox" id="s_remindEnabled" <?= !empty($fees['remindEnabled']) ? 'checked' : '' ?>> Remind people what is outstanding</label>
          <div class="grid2">
            <div class="fld"><label for="s_remindEveryDays">Days between reminders</label>
              <input id="s_remindEveryDays" type="number" min="<?= (int)$B['remindMinDays'] ?>" max="<?= (int)$B['remindMaxDays'] ?>"
                     value="<?= (int)($fees['remindEveryDays'] ?? 21) ?>"></div>
            <div class="fld"><label for="s_remindMinBalance">Do not chase below (₦)</label>
              <input id="s_remindMinBalance" type="number" min="0" step="100" value="<?= (int)($fees['remindMinBalance'] ?? 1) ?>"></div>
          </div>
          <p class="sub">Days apart, then the smallest balance worth a message. The floor is <?= (int)$B['remindMinDays'] ?> days —
             anything tighter is how a programme gets its sender blocked and its people to stop reading anything it sends.</p>
        </div>
        <?php if ($role === 'superadmin'): ?>
        <div class="btns"><button class="btn primary" data-act="fees_settings">Save fee settings</button></div>
        <?php else: ?>
        <p class="sub">Only a Super Admin changes the fee settings.</p>
        <?php endif; ?>
      </div>
    </section>

    <section class="card" id="runs" aria-labelledby="h-runs">
      <header><h2 id="h-runs">Run the ledger</h2>
        <span class="sp"></span><span class="sub">accrual · reminders · statements</span></header>
      <div class="body">
        <div class="sect"><h3>Bring charges up to date</h3>
          <p class="sub">Adds any membership and monthly commitment not yet charged. Safe to press twice — it cannot
             charge the same month twice — and the cron does it too.</p>
          <button class="btn" data-act="accrue">Run accrual</button>
          <span id="accrueOut" class="sub"></span>
        </div>
        <div class="sect"><h3>Chase what is outstanding</h3>
          <p class="sub">Preview first: a message to sixty people cannot be recalled.</p>
          <button class="btn" data-act="remind_preview">Preview who would be reminded</button>
          <button class="btn" data-act="remind_run">Send reminders</button>
          <div id="remindOut" class="sub out"></div>
        </div>

        <div class="sect"><h3>Tell everybody where they stand</h3>
          <p class="sub">A statement, not a reminder: every fee line, the training instalments month by month, each fine
             with the reason it was issued, anything set aside, and any damage report and its status. It goes to people
             who owe nothing too — under the reminder rules they could never be told they were square.</p>
          <button class="btn" data-act="statement_run">Send statements</button>
          <span id="stmtOut" class="sub"></span>
        </div>

        <?php $bf = NgvLedger::backfillReceipts(1, true); ?>
        <?php if ((int)$bf['pending'] > 0): ?>
        <div class="sect"><h3>Receipts for older payments
            <span class="pill pill-open"><?= (int)$bf['pending'] ?> waiting</span></h3>
          <p class="sub">
            <?= (int)$bf['sendablePayments'] ?> payment<?= (int)$bf['sendablePayments'] === 1 ? '' : 's' ?>
            across <?= (int)$bf['sendable'] ?> <?= (int)$bf['sendable'] === 1 ? 'person' : 'people' ?>
            <?= (int)$bf['sendablePayments'] === 1 ? 'has' : 'have' ?> no receipt out yet<?= $bf['oldest'] !== '' ? ', going back to ' . $e((string)$bf['oldest']) : '' ?>.
            <?php if ((int)$bf['noEmail'] > 0): ?>
              A further <?= (int)$bf['noEmailPayments'] ?> belong to <?= (int)$bf['noEmail'] ?> without an email address —
              they stay in the queue until one is added, rather than being marked done.
            <?php endif; ?>
          </p>
          <p class="sub"><b>One email per person, not per payment.</b> Somebody eighteen months in has a membership
             payment and a dozen commitments behind them; thirteen separate emails would read as something having gone
             wrong with their account, not as good record-keeping. Each digest says plainly that nothing has changed and
             nothing is being asked for.</p>
          <button class="btn" data-act="backfill_preview">Preview who would get receipts</button>
          <button class="btn" data-act="backfill_run">Send <?= (int)$bf['sendable'] > (int)NgvLedger::BACKFILL_BATCH
              ? 'the first ' . (int)NgvLedger::BACKFILL_BATCH . ' receipts' : 'receipts to ' . (int)$bf['sendable'] ?></button>
          <div id="bfOut" class="sub out"></div>
          <p class="sub">Safe to press again — the queue is “no receipt sent yet”, so a run that stops halfway picks up
             exactly where it left off.</p>
        </div>
        <?php endif; ?>
      </div>
    </section>
  </div>
</main>

<script>
(function(){
  var CSRF = <?= json_encode($csrf) ?>;
  var msg = document.getElementById('msg'), mt;
  function toast(t, good){ if(!msg) return; msg.textContent = t; msg.style.color = good===false ? '#ffb4ab' : '#9be7b4'; clearTimeout(mt); mt=setTimeout(function(){msg.textContent='';},2500); }
  function post(body){
    return fetch(location.pathname, {method:'POST', headers:{'Content-Type':'application/json','X-CSRF-Token':CSRF}, credentials:'same-origin', body:JSON.stringify(body)})
      .then(function(r){ return r.json().catch(function(){return {ok:false};}); });
  }
  var val = function(id){ var el=document.getElementById(id); return el?el.value:''; };
  var eb = document.getElementById('enrollBtn');
  if(eb) eb.addEventListener('click', function(){
    var email = val('enrollEmail').trim(); if(!email){ toast('Enter an email', false); return; }
    post({action:'enroll', email:email}).then(function(j){ if(j.ok){ toast('Enrolled ✓ — opening their record'); location.href='?m='+j.member_id+'#record'; } else toast(j.error||'Not enrolled — the server gave no reason', false); });
  });

  var chk = function(id){ var el=document.getElementById(id); return !!(el && el.checked); };
  var money = function(n){ return '₦' + (n||0).toLocaleString('en-NG'); };
  var out = function(id, html){ var el=document.getElementById(id); if(el) el.innerHTML = html; };

  /* An offline payment goes with its receipt, as multipart. The answer is shown
     in full: credited, or held with each reason the receipt did not pass. */
  document.querySelectorAll('[data-act="payment_offline"]').forEach(function(btn){
    btn.addEventListener('click', function(ev){
      ev.stopImmediatePropagation();
      var input = document.getElementById('p_evidence');
      if(!val('p_amount')){ toast('Enter an amount', false); return; }
      if(!val('p_method')){ toast('Say how it was paid (transfer, cash, pos, deposit)', false); return; }
      if(!input || !input.files || !input.files.length){ toast('Attach the receipt — it is checked before anything is credited', false); return; }
      var fd = new FormData();
      fd.append('action','payment_offline'); fd.append('member_id', btn.getAttribute('data-m'));
      fd.append('kind', val('p_kind')); fd.append('amount', val('p_amount')); fd.append('period', val('p_period'));
      fd.append('method', val('p_method').toLowerCase().trim()); fd.append('reference', val('p_ref')); fd.append('paid_on', val('p_paid_on'));
      fd.append('evidence', input.files[0]);
      btn.disabled = true; toast('Checking the receipt…');
      fetch(location.pathname, {method:'POST', headers:{'X-CSRF-Token':CSRF}, credentials:'same-origin', body:fd})
        .then(function(r){ return r.json().catch(function(){return {ok:false, error:'Upload rejected — the file may be too large for this server.'};}); })
        .then(function(j){
          btn.disabled = false;
          var res = document.getElementById('p_result');
          if(j.ok && j.status==='verified'){ toast('Receipt checked — payment recorded ✓'); setTimeout(function(){location.reload();}, 600); return; }
          if(j.ok && j.status==='held'){ res.textContent = 'Held, not credited: ' + (j.reasons||[]).join(' '); toast('Held — the receipt did not pass', false); return; }
          toast(j.error||'Could not record that', false);
        })
        .catch(function(){ btn.disabled = false; toast('Offline — nothing was recorded.', false); });
    });
  });

  /* Photos go as multipart, so they cannot ride post(), which sends JSON. Its
     own handler, with the same disable-in-flight and always-recover rules. */
  document.querySelectorAll('[data-act="damage_photos"]').forEach(function(btn){
    btn.addEventListener('click', function(ev){
      ev.stopImmediatePropagation();
      var id = parseInt(btn.getAttribute('data-dmg')||'0',10);
      var input = document.querySelector('.d-photo[data-for="' + id + '"]');
      if(!input || !input.files || !input.files.length){ toast('Choose a photo first', false); return; }
      var fd = new FormData();
      fd.append('action','damage_photos'); fd.append('damage_id', String(id));
      for(var i=0;i<input.files.length;i++) fd.append('photos[]', input.files[i]);
      btn.disabled = true; toast('Uploading…');
      fetch(location.pathname, {method:'POST', headers:{'X-CSRF-Token':CSRF}, credentials:'same-origin', body:fd})
        .then(function(r){ return r.json().catch(function(){return {ok:false, error:'Upload rejected — the file may be too large for this server.'};}); })
        .then(function(j){
          btn.disabled = false;
          if(j.ok){ toast(j.warning ? 'Attached ' + j.added + ' — ' + j.warning : 'Attached ✓', !j.warning);
                    setTimeout(function(){location.reload();}, j.warning ? 1800 : 400); }
          else toast(j.error||'Could not attach that', false);
        })
        .catch(function(){ btn.disabled = false; toast('Offline — nothing was attached.', false); });
    });
  });

  document.querySelectorAll('[data-act]').forEach(function(btn){
    btn.addEventListener('click', function(){
      var act = btn.getAttribute('data-act'), m = parseInt(btn.getAttribute('data-m')||'0',10), body={action:act, member_id:m};
      if(act==='damage_photos' || act==='payment_offline') return;   // handled above, as multipart
      // Actions that render their own result rather than reloading the page.
      var quiet = {remind_preview:1, remind_run:1, accrue:1, backfill_preview:1, backfill_run:1};
      /* What actually happened, said in the toast rather than a generic "Saved":
         the operator should not have to infer from a reload whether anybody
         was emailed. Each line matches what the server action does. */
      var done = {
        admin:'Enrolment saved ✓', cert:'Certification added ✓', cert_revoke:'Revocation proposed — the holder is told and can answer; the compliance committee decides',
        charge:'Posted to their account ✓', waive:'Waived — kept on the record with your reason',
        writeoff:'Written off — kept on the record with your reason', training:'Training fee agreed ✓',
        training_stop:'Future instalments stopped — what was charged stays', journey_set:'Journey saved ✓',
        void:'Entry voided — it stays on the account with your reason', fees_settings:'Fee settings saved ✓',
        hold_decide: btn.getAttribute('data-approve')==='1' ? 'Approved — applied, with both your names on it' : 'Declined — nothing moved',
        fees_reviewed:'Amounts marked as reviewed ✓', damage:'Damage recorded — they have been emailed; nothing charged',
        damage_advance:'Updated — they are emailed unless emails are off for this record', damage_notify:'Email setting changed ✓',
        request:'Answered — they can read your reply on their account', remind_off: btn.getAttribute('data-off')==='1' ? 'They will not be chased' : 'They will be chased again',
        app_status: (btn.getAttribute('data-status')==='rejected' ? 'Application rejected — not emailed' : 'Marked as reviewing — invite them when ready'),
        app_guardian_record:'Guardian consent recorded',
        ref_resend:'Link sent to the referee ✓', ref_offline:'Reference recorded ✓', guarantor_save:'Guarantor recorded, seen in person ✓',
      };
      if(act==='admin'){ body.status=val('f_status'); if(body.status==='withdrawn'){ var why=prompt('Withdrawing is decided by the compliance committee. Write what was seen: what, when and how it is known (at least 30 characters).'); if(why===null) return; body.reason=why; } body.track=val('f_track'); body.cohort=val('f_cohort'); body.phase=val('f_phase'); body.plan=val('f_plan'); body.start_date=val('f_start'); body.end_date=val('f_end'); body.birthday=val('f_bday').trim(); }
      else if(act==='cert_revoke'){
        body.cert_id = parseInt(btn.getAttribute('data-cert')||'0',10);
        var why = prompt('Propose revoking this certificate — why? The holder is told and can answer, and the compliance committee decides. Once revoked, anyone with the link can see the reason.');
        if(why===null || !why.trim()) return;
        body.reason = why;
      }
      else if(act==='payment'){ body.kind=val('p_kind'); body.amount=val('p_amount'); body.period=val('p_period'); body.method=val('p_method'); body.reference=val('p_ref'); body.receipt=chk('p_receipt'); if(!body.amount){ toast('Enter an amount', false); return; } }
      else if(act==='receipt'){ body.payment_id=parseInt(btn.getAttribute('data-pid')||'0',10); }
      else if(act==='charge'){ body.kind=val('x_kind'); body.amount=val('x_amount'); body.reason=val('x_reason'); body.note=val('x_note');
                               if(!body.amount){ toast('Enter an amount', false); return; }
                               if(!confirm('Post a ' + body.kind + ' of ₦' + body.amount + '?')) return; }
      else if(act==='waive' || act==='writeoff'){ body.kind=val('w_kind'); body.amount=val('w_amount'); body.reason=val('w_reason');
                              if(!body.amount){ toast('Enter an amount', false); return; }
                              if(!body.reason){ toast('Say why — it is the part worth reading later', false); return; }
                              if(act==='writeoff' && !confirm('Write off ₦' + body.amount + '? Use “waive” if this person simply should not be asked.')) return; }
      else if(act==='training'){ body.amount=val('t_amount'); body.months=parseInt(val('t_months')||'1',10);
                                 if(!body.amount){ toast('Enter a total', false); return; }
                                 if(!confirm('Agree ₦' + body.amount + (body.months>1 ? ' over ' + body.months + ' months?' : ' in full?'))) return; }
      else if(act==='training_stop'){ if(!confirm('Stop future instalments? What is already charged stays on the account.')) return; }
      else if(act==='remind_off'){ body.off = btn.getAttribute('data-off')==='1'; }
      else if(act==='journey_set'){
        body.values = {};
        document.querySelectorAll('#journey .j-in').forEach(function(el){
          var k = el.getAttribute('data-k'), n = document.querySelector('#journey .j-note[data-k="'+k+'"]');
          body.values[k] = {value: el.value, note: n ? n.value : ''};
        });
      }
      else if(act==='cert'){ body.title=val('c_title'); body.issued_by=val('c_by'); body.issued_on=val('c_on'); if(!body.title){ toast('Title required', false); return; } }
      else if(act==='hold_decide'){
        body.hold_id=parseInt(btn.getAttribute('data-hold')||'0',10); body.approve=btn.getAttribute('data-approve')==='1';
        if(!body.approve){ var no=prompt('Why is it declined? Whoever asked reads this.'); if(no===null||!no.trim()) return; body.note=no; }
      }
      else if(act==='void'){ body.side=btn.getAttribute('data-side')||'credit'; body.entry_id=parseInt(btn.getAttribute('data-eid')||'0',10);
                             // Voiding a receipted payment emails a cancellation — say so before, not after.
                             if(!confirm('Void this entry? If a receipt went out for it, they will be emailed to say it is cancelled.')) return;
                             // A void needs a reason: without one it is a deletion, and the
                             // server refuses it anyway — better to ask here than to fail there.
                             var why = prompt('Void this entry — why? (it stays on the account with this reason)');
                             if(why===null || !why.trim()){ return; } body.reason = why; }
      else if(act==='app_status'){ body.app_id=parseInt(btn.getAttribute('data-app')||'0',10); body.status=btn.getAttribute('data-status')||''; if(body.status==='reviewing' && btn.hasAttribute('data-reopen') && !confirm('Reopen this rejected application for review?\n\nIt goes back to “reviewing”, where it can be invited. They are not emailed.')) return; if(body.status==='rejected' && !confirm('Reject this application?\n\nIt leaves the invite queue. They are NOT emailed — if they should hear it from us, tell them yourself.')) return; }
      else if(act==='app_invite'){ body.app_id=parseInt(btn.getAttribute('data-app')||'0',10); if(!confirm('Invite them to register? They (and their guarantor) are emailed the MoU and what to bring.')) return; }
      else if(act==='app_guardian_resend'){ body.app_id=parseInt(btn.getAttribute('data-app')||'0',10); if(!confirm('Email their parent or guardian a new link? The old one stops working.')) return; }
      else if(act==='ref_resend'){ body.ref_id=parseInt(btn.getAttribute('data-ref')||'0',10); if(!confirm('Email this referee their link? Any older link stops working.')) return; }
      else if(act==='ref_offline'){ body.ref_id=parseInt(btn.getAttribute('data-ref')||'0',10);
                                    var how=prompt('Did they give it on paper or by phone? Type paper or phone.'); if(how===null) return; body.how=how.trim().toLowerCase();
                                    var sm=prompt('What did they say? A sentence or two: how they know them, and whether they recommend them.'); if(sm===null) return; body.summary=sm;
                                    body.concern=confirm('Does it raise a concern (safety, honesty, discipline, or not recommended)? OK for yes, Cancel for no.'); }
      else if(act==='guarantor_save'){ body.g_name=val('gu_name'); body.g_relationship=val('gu_rel'); body.g_relationship_other=val('gu_rel_other');
                                       body.g_phone=val('gu_phone'); body.g_email=val('gu_email'); body.id_seen=val('gu_id');
                                       if(!body.id_seen){ toast('Say which ID of theirs you saw — a guarantor is recorded only once seen', false); return; } }
      else if(act==='app_guardian_record'){ body.app_id=parseInt(btn.getAttribute('data-app')||'0',10);
                                            var gm=document.getElementById('gm-'+body.app_id); body.method=gm?gm.value:'';
                                            if(!body.method){ toast('Say how the parent or guardian consented', false); return; }
                                            if(!confirm('Record that their parent or guardian has consented ('+body.method.replace('_',' ')+')? It is logged with your name.')) return; }
      else if(act==='fees_settings'){
        body.settings = {
          enabled: chk('s_enabled'), trainingAuto: chk('s_trainingAuto'),
          accrueFrom: val('s_accrueFrom'), balanceCap: val('s_balanceCap'),
          membershipYearly: val('s_membershipYearly'), commitmentMonthly: val('s_commitmentMonthly'),
          remindEnabled: chk('s_remindEnabled'), remindEveryDays: val('s_remindEveryDays'),
          remindMinBalance: val('s_remindMinBalance'),
          programmeBasis: val('s_programmeBasis'), programmeRate: val('s_programmeRate'),
          trainingMonths: val('s_trainingMonths'), internshipMonths: val('s_internshipMonths')
        };
      }
      else if(act==='remind_run'){ if(!confirm('Send reminders now? This cannot be recalled.')) return; }
      else if(act==='statement'){ if(!confirm('Email them a statement of where their account stands?')) return; }
      else if(act==='statement_run'){ if(!confirm('Send a statement to everybody with an account? This cannot be recalled.')) return; }
      else if(act==='backfill_run'){ if(!confirm('Send receipts for older payments? One email per person. This cannot be recalled.')) return; }
      else if(act==='damage'){
        body.item=val('dm_item'); body.occurred_on=val('dm_when'); body.severity=val('dm_sev');
        body.place=val('dm_place'); body.description=val('dm_desc'); body.estimate=val('dm_est');
        if(!body.item){ toast('What was damaged?', false); return; }
        if(!body.description){ toast('What happened?', false); return; }
      }
      else if(act==='damage_advance'){
        body.damage_id = parseInt(btn.getAttribute('data-dmg')||'0',10);
        body.status = btn.getAttribute('data-status')||'';
        var pick = function(cls){ var el=document.querySelector(cls+'[data-for="'+body.damage_id+'"]'); return el?el.value:''; };
        body.assessed = pick('.d-assessed'); body.charged = pick('.d-charged'); body.outcome = pick('.d-outcome');
        if(body.status==='charged'){
          if(!body.charged){ toast('Enter what they are being asked for', false); return; }
          if(!confirm('Put ₦' + body.charged + ' on their account as a fine, and email them?')) return;
        }
        if(body.status==='waived' && !body.outcome.trim()){ toast('Say why — they see this', false); return; }
      }
      else if(act==='damage_notify'){ body.damage_id=parseInt(btn.getAttribute('data-dmg')||'0',10); body.on = btn.getAttribute('data-on')==='1'; }
      else if(act==='request'){
        body.request_id = parseInt(btn.getAttribute('data-req')||'0',10);
        body.status = btn.getAttribute('data-status')||'resolved';
        var box = document.querySelector('.req-out[data-for="' + body.request_id + '"]');
        body.outcome = box ? box.value : '';
        // They see this. An empty reply is the "request into a void" this exists to stop.
        if(!body.outcome.trim()){ toast('Say what you are telling them', false); if(box) box.focus(); return; }
      }

      /* Every one of these can send email or move money, and a second click
         before the first returns sends it twice. Re-enabled in the same place
         the response is handled, including the failure path. */
      btn.disabled = true;
      var release = function(){ btn.disabled = false; };
      post(body).then(function(j){
        release();
        if(!j.ok){ toast(j.error||'Nothing changed — the server gave no reason', false); return; }
        if(j.held){ toast(j.message||'Held for a second admin to approve — nothing has moved yet'); setTimeout(function(){location.reload();}, 1600); return; }
        if(act==='accrue'){
          var a = j.accrued||{};
          out('accrueOut', ' Charged ' + (a.membership||0) + ' membership, ' + (a.commitment||0) + ' commitment and '
              + (a.programme||0) + ' training across ' + (a.participants||0) + ' participant(s).'
              + ((a.atCap||0) ? ' ' + a.atCap + ' at the ceiling.' : '')
              + ((a.noStartDate||0) ? ' ' + a.noStartDate + ' with no start date.' : ''));
          toast('Accrual run ✓'); return;
        }
        if(act==='remind_preview'){
          // Every exclusion is named: "it would send 4 of 60" is not checkable.
          var s = j.skipped||{}, names = (j.due||[]).map(function(d){ return d.name + ' (' + money(d.payable) + ')'; });
          out('remindOut', '<b>' + j.count + '</b> would be sent, ' + j.everyDays + ' days apart.'
              + (names.length ? '<br>' + names.join(' · ') : '')
              + '<br>Not sent: ' + [
                  s.notCharged ? s.notCharged + ' have nothing charged yet' : '',
                  s.optedOut ? s.optedOut + ' asked not to be chased' : '',
                  s.notActive ? s.notActive + ' not currently enrolled' : '',
                  s.nothingPayable ? s.nothingPayable + ' owe nothing' : '',
                  s.underMinimum ? s.underMinimum + ' below the minimum' : '',
                  s.tooSoon ? s.tooSoon + ' reminded recently' : '',
                  s.noEmail ? s.noEmail + ' have no email' : '',
                  s.off ? 'reminders are switched off' : ''
                ].filter(Boolean).join(' · '));
          return;
        }
        if(act==='remind_run'){
          out('remindOut', 'Sent ' + j.sent + ' of ' + j.due + (j.failed ? ' — ' + j.failed + ' could not be delivered.' : '.'));
          toast('Sent ✓'); return;
        }
        if(act==='statement_run'){
          out('stmtOut', 'Sent ' + j.sent + ' of ' + j.considered + '.'
              + (j.failed ? ' ' + j.failed + ' could not be delivered.' : '')
              + (j.noEmail ? ' ' + j.noEmail + ' have no email.' : '')
              + (j.notActive ? ' ' + j.notActive + ' not currently enrolled.' : ''));
          toast('Sent ✓'); return;
        }
        if(act==='backfill_preview'){
          var who = (j.who||[]).map(function(w){ return w.name + ' (' + w.payments + ' · ' + money(w.total) + ')'; });
          out('bfOut', '<b>' + j.sendable + '</b> ' + (j.sendable === 1 ? 'person' : 'people')
              + ' would be emailed, covering ' + j.sendablePayments + ' payment(s).'
              + (who.length ? '<br>' + who.join(' · ') + (j.sendable > who.length ? ' …' : '') : '')
              + (j.noEmail ? '<br>' + j.noEmail + ' skipped — no email address (kept in the queue).' : '')
              + (j.orphan ? '<br>' + j.orphan + ' payment group(s) have no participant record.' : ''));
          return;
        }
        if(act==='backfill_run'){
          out('bfOut', 'Sent ' + j.sent + ' of ' + (j.sent + j.failed) + '. '
              + j.stamped + ' payment(s) receipted.'
              + (j.failed ? ' ' + j.failed + ' could not be delivered — re-send from the person\u2019s record.' : '')
              + (j.remaining ? ' ' + j.remaining + ' still to do — press again.' : ' Nothing left in the queue.'));
          toast('Sent ✓'); return;
        }
        if(act==='app_invite'){ toast('Invited — reference ' + (j.ref||'') + ' and the MoU emailed to them (and their guarantor, if they gave an email)'); setTimeout(function(){location.reload();}, 1600); return; }
        if(act==='app_guardian_resend'){ toast(j.sent ? 'A new consent link has gone to their parent or guardian ✓' : 'Link made, but the email did not go out — record consent at the desk instead', !!j.sent); setTimeout(function(){location.reload();}, 1600); return; }
        if(act==='statement'){ toast(j.delivered ? 'Statement sent ✓' : 'Recorded, but delivery failed', j.delivered); return; }
        if(act==='receipt'){ toast(j.delivered ? 'Receipt ' + j.no + ' sent ✓' : 'Receipt ' + j.no + ' issued, but delivery failed', j.delivered); return; }
        if(act==='payment' && j.receipt){ toast(j.receipt.delivered ? 'Recorded · receipt ' + j.receipt.no + ' sent ✓'
                                                                    : 'Recorded · receipt ' + j.receipt.no + ' (email failed)', j.receipt.delivered);
                                          setTimeout(function(){location.reload();}, 1400); return; }
        if(j.receiptCancelled){ toast('Voided — they have been emailed that the receipt is cancelled'); setTimeout(function(){location.reload();}, 1400); return; }
        if(j.clamped){ toast('Waived ' + money(j.waived) + ' — that is all that was outstanding'); }
        else if(j.overCap){ toast('Posted — this account is now over the ceiling'); }
        else { toast(done[act] || 'Saved ✓'); }
        if(!quiet[act]) setTimeout(function(){location.reload();}, j.clamped||j.overCap ? 1400 : 350);
      }).catch(function(){
        /* A dropped connection rejects the promise outright, so without this the
           button stays disabled for good and the staff member is stuck with no
           way to retry and nothing on screen saying why. */
        release();
        toast('Offline — nothing was saved. Try again.', false);
      });
    });
  });
})();
</script>
<?php endif; ?>
</body>
</html>
