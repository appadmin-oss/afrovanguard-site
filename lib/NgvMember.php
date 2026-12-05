<?php
/**
 * lib/NgvMember.php — NextGen Vanguard participant domain (over NgvDb).
 *
 * The real data behind the member dashboard and the staff console: enrolment
 * (one participant row per member), certifications, applications, and the
 * money. All reads/writes go to the SEPARATE NGV database (lib/NgvDb.php).
 *
 * MONEY LIVES IN lib/NgvLedger.php, not here. This file used to compute fee
 * status by comparing recorded payments against two constants, which answered
 * "have they paid this month" and nothing else — no charges, no fines, no
 * waivers, no arrears list, no audit trail, and two figures that quietly
 * disagreed with the ones on the public page. Everything money-shaped below is
 * now a thin, back-compatible pass-through to the ledger so the dashboard and
 * the staff console read one model.
 */
declare(strict_types=1);

final class NgvMember
{
    /* Kept only so anything still reading them gets a sane number. They are NOT
     * the source of truth any more: `NgvLedger::amounts()` reads the figures off
     * the public page, which is where an admin actually edits them, and pins an
     * override when the page cannot express what is charged. Two hard-coded
     * constants and an editable page are how a participant ends up holding a
     * receipt that disagrees with the website. */
    public const MEMBERSHIP_YEARLY   = NgvLedger::MEMBERSHIP_FALLBACK;
    public const COMMITMENT_MONTHLY  = NgvLedger::COMMITMENT_FALLBACK;

    public const STATUSES = ['applicant', 'active', 'completed', 'paused', 'withdrawn'];

    /** The programme runs a year from the start date. One person's can be
     *  extended or shortened by staff (`end_date`); the standard is this. */
    public const PROGRAMME_MONTHS = 12;
    /** Completions per cron tick — bounded like every other batch. */
    public const COMPLETE_BATCH = 200;
    public const PHASES   = ['', '1', '2', 'done'];
    public const KINDS    = ['membership', 'commitment', 'programme', 'other'];
    private const AMOUNT_MAX = 100000000; // ₦100m per row — a sane ceiling

    /* ── helpers ─────────────────────────────────────────────────────── */
    private static function today(string $fmt = 'Y-m-d'): string
    {
        if (function_exists('av_today_tz') && $fmt === 'Y-m-d') return av_today_tz();
        if (function_exists('av_now_tz')) return av_now_tz($fmt);
        return date($fmt);
    }
    private static function trackNames(): array
    {
        $out = [];
        if (class_exists('Ngv')) { foreach ((Ngv::get()['tracks'] ?? []) as $t) { if (!empty($t['name'])) $out[] = (string) $t['name']; } }
        return $out;
    }
    private static function money(int $n): string { return '₦' . number_format(max(0, $n)); }

    /* ── participants ────────────────────────────────────────────────── */
    /**
     * Is this member a NextGen Vanguard?
     *
     * Told apart by their NGV record, never by their email: vanguards and staff
     * alike sign in with @afrovanguard.org.ng, so the address says "one of us"
     * and nothing more. An NGV is somebody enrolled in the programme (a
     * participant row) or holding an NGV ID card (X-NGV-YY-NNNN).
     */
    public static function isVanguard(int $memberId): bool
    {
        if ($memberId <= 0) return false;
        try {
            $p = self::participant($memberId);
            /* The record decides when there is one: an applicant has not
               started, and a withdrawn vanguard is not one any more — whatever
               card they once held. */
            if ($p) return in_array((string) $p['status'], self::MEMBER_STATUSES, true);
        } catch (Throwable $e) {}
        /* No record: a card from before the NGV database existed. */
        return class_exists('GateAttendance') && GateAttendance::cardFor($memberId) !== null;
    }

    /** The statuses that make somebody a vanguard, and so an Afrovanguard
     *  member: on the programme, on a break, or through it. */
    public const MEMBER_STATUSES = ['active', 'paused', 'completed'];

    /**
     * Attach the NGV side of somebody to their account, by email: applications
     * made under that address before the account existed (or by somebody who
     * never signed in) are linked to it. Only ones not linked to anybody — an
     * application already on another account is that account's. Returns how
     * many were linked.
     */
    public static function linkByEmail(int $memberId, string $email): int
    {
        $email = strtolower(trim($email));
        if ($memberId <= 0 || $email === '') return 0;
        try {
            $st = NgvDb::pdo()->prepare('UPDATE ngv_applications SET member_id = ? WHERE member_id = 0 AND LOWER(email) = ?');
            $st->execute([$memberId, $email]);
            return $st->rowCount();
        } catch (Throwable $e) { return 0; }
    }

    public static function participant(int $memberId): ?array
    {
        if ($memberId <= 0) return null;
        $st = NgvDb::pdo()->prepare('SELECT * FROM ngv_participants WHERE member_id = ?');
        $st->execute([$memberId]);
        $r = $st->fetch();
        return $r ?: null;
    }

    /**
     * Return the participant row, creating it on first sight. $seed may carry
     * name/email (snapshot for staff lists) and initial self-tracked values
     * (track/phase/books/focus_note) — used to migrate a member's prior
     * Prefs-based state into the NGV DB exactly once, at enrolment.
     */
    /** Refresh the name/email snapshot of an EXISTING participant. Never creates one. */
    public static function refreshSnapshot(int $memberId, string $name, string $email): void
    {
        if (self::participant($memberId)) self::ensureParticipant($memberId, ['name' => $name, 'email' => $email]);
    }

    /**
     * Staff and intake only (members.php, NgvIntake): this ENROLS. Nothing a
     * member does may reach it — see saveSelf() and dashboard.php.
     */
    public static function ensureParticipant(int $memberId, array $seed = []): array
    {
        $p = self::participant($memberId);
        /* First enrolment: carry across what the member tracked before the NGV
           database existed (the old Prefs keys), once, as before. */
        if (!$p && class_exists('Prefs')) {
            foreach (['track' => 'ngv_track', 'phase' => 'ngv_phase', 'books' => 'ngv_books', 'focus_note' => 'ngv_note'] as $k => $pref) {
                if (!isset($seed[$k])) { try { $seed[$k] = (string) Prefs::get($memberId, $pref, ''); } catch (Throwable $e) {} }
            }
        }
        if ($p) {
            /* Name and email are SNAPSHOTS taken at enrolment, and the email is
               where receipts, reminders and statements go. A member who changes
               it on the main site would otherwise keep a dead address here for
               good — every letter silently delivered nowhere. So the snapshot is
               refreshed whenever the member is present with a fresher one, which
               is the only moment we can be sure the newer value is theirs. */
            $freshName  = mb_substr(trim((string) ($seed['name'] ?? '')), 0, 120);
            $freshEmail = mb_substr(trim((string) ($seed['email'] ?? '')), 0, 160);
            $set = []; $args = [];
            if ($freshName !== '' && $freshName !== (string) $p['name'])   { $set[] = 'name = ?';  $args[] = $freshName; }
            if ($freshEmail !== '' && $freshEmail !== (string) $p['email']) { $set[] = 'email = ?'; $args[] = $freshEmail; }
            if ($set) {
                $args[] = $memberId;
                try {
                    NgvDb::pdo()->prepare('UPDATE ngv_participants SET ' . implode(', ', $set)
                        . ', updated_at = ' . NgvDb::nowExpr() . ' WHERE member_id = ?')->execute($args);
                    $p = self::participant($memberId) ?: $p;
                } catch (Throwable $e) { error_log('[ngv] snapshot refresh: ' . $e->getMessage()); }
            }
            return $p;
        }

        $track = self::validTrack((string) ($seed['track'] ?? '')) ?? '';
        $plan  = self::validPlan((string) ($seed['plan'] ?? '')) ?? '';   // nothing to preserve on a new row
        $phaseIn = (string) ($seed['phase'] ?? '');
        $phase = in_array($phaseIn, self::PHASES, true) ? $phaseIn : '';
        /* Still seeded at enrolment, from the member's prior Prefs rather than
           from anything they posted — a one-time migration of what they had
           already recorded before this existed. Those are unverified by
           definition, which is why `readingLocked()` below reports them as
           legacy rather than counting them as confirmed. */
        $books = self::validBooks((string) ($seed['books'] ?? ''));
        $note  = mb_substr(trim((string) ($seed['focus_note'] ?? '')), 0, 300);
        $now   = NgvDb::nowExpr();
        $sql = "INSERT INTO ngv_participants (member_id,name,email,track,plan,phase,books,focus_note,status,start_date,created_at,updated_at)
                VALUES (?,?,?,?,?,?,?,?, 'active', ?, {$now}, {$now})";
        try {
            NgvDb::pdo()->prepare($sql)->execute([
                $memberId,
                mb_substr(trim((string) ($seed['name'] ?? '')), 0, 120),
                mb_substr(trim((string) ($seed['email'] ?? '')), 0, 160),
                $track, $plan, $phase, $books, $note, self::today(),
            ]);
            if (class_exists('NgvProgrammeFee')) NgvProgrammeFee::logStatus($memberId, 'active', self::today());
        } catch (Throwable $e) {
            // Unique race: another request created it — just read it back.
            error_log('[ngv] ensureParticipant: ' . $e->getMessage());
        }
        return self::participant($memberId) ?? [
            'member_id' => $memberId, 'track' => $track, 'plan' => $plan, 'phase' => $phase,
            'books' => $books, 'focus_note' => $note, 'status' => 'active',
        ];
    }

    /**
     * Member-editable self fields: track, plan, phase, books, focus_note.
     *
     * Only for somebody already enrolled. This used to create the participant
     * — as ACTIVE — for whoever saved, so opening the dashboard enrolled any
     * signed-in account: fees accrued, the gate expected them, and the
     * programme's approval step was skipped. Enrolment is staff's (members.php)
     * or NGG's (NgvIntake), never a side effect of looking.
     */
    public static function saveSelf(int $memberId, array $patch): void
    {
        $was = self::participant($memberId);
        if (!$was || !in_array((string) $was['status'], self::MEMBER_STATUSES, true)) return;
        $set = [];
        $args = [];
        /* Track, plan and phase are NOT the member's to set. They were, from
           the dashboard, and the plan is what prices the training fee — so a
           participant could move themselves onto a free plan, or onto a track
           nobody had placed them in, with one click. The programme is what
           staff enrolled them on (setAdmin); the dashboard shows it, read-only.
           Anything in $patch for those keys is ignored, not an error, so an
           old open tab does nothing worse than fail to change it. */
        /* `books` is DELIBERATELY not settable here any more. It used to be,
           and one POST of twenty-four ones marked the whole reading challenge
           complete — which made every check in NgvReading theatre, since the
           thing those checks protect could be written around them. It is a
           DERIVED column now: NgvReading::syncBitstring() is the only writer,
           and it writes only what a reviewer has verified. */
        if (array_key_exists('focus_note', $patch)) { $set[] = 'focus_note = ?'; $args[] = mb_substr(trim((string) $patch['focus_note']), 0, 300); }
        if (!$set) return;
        $set[] = 'updated_at = ' . NgvDb::nowExpr();
        $args[] = $memberId;
        NgvDb::pdo()->prepare('UPDATE ngv_participants SET ' . implode(', ', $set) . ' WHERE member_id = ?')->execute($args);
    }

    private static function tellStatus(int $memberId, array $msg): void
    {
        [$title, $body] = $msg;
        if (class_exists('Notifications')) {
            try { Notifications::push($memberId, 'info', $title, $body, '/portal/', 'ngv-status:' . md5($title . self::today())); } catch (Throwable $e) {}
        }
        if (!class_exists('Mailer')) return;
        try {
            $p = self::participant($memberId);
            $h = static fn(string $x): string => htmlspecialchars($x, ENT_QUOTES, 'UTF-8');
            $html = '<p>Hello ' . $h(trim(explode(' ', trim((string) ($p['name'] ?? '')))[0]) ?: 'there') . ',</p><p><b>' . $h($title) . '</b></p><p>' . $h($body) . '</p>';
            if ($p && filter_var((string) $p['email'], FILTER_VALIDATE_EMAIL)) Mailer::send((string) $p['email'], $title, $html);
            if (class_exists('Guardians')) Guardians::copy($memberId, $title, $html);
            if (class_exists('SupportPerson')) SupportPerson::copy($memberId, $title, $html);
        } catch (Throwable $e) { error_log('[ngv] status mail: ' . $e->getMessage()); }
    }

    /**
     * Staff-editable fields: status, cohort, track, phase, plan.
     *
     * Track, plan and phase are ONLY settable here — not by the participant.
     * The plan prices the training fee, and staff confirming it is the step the
     * fee is raised from. `end_date` extends or shortens one person's year.
     */
    /**
     * The part of an enrolment change that moves money and so waits for a
     * second admin (Batch L1): a status to paused or completed, and any real
     * change of plan, start or end date. Empty when nothing of that kind changes.
     */
    public static function moneyFields(int $memberId, array $patch): array
    {
        $p = self::participant($memberId) ?? [];
        $out = [];
        $st = $patch['status'] ?? null;
        if (is_string($st) && in_array($st, ['paused', 'completed'], true) && $st !== (string) ($p['status'] ?? '')) $out['status'] = $st;
        if (array_key_exists('plan', $patch) && ($v = self::validPlan((string) $patch['plan'])) !== null && $v !== (string) ($p['plan'] ?? '')) $out['plan'] = $v;
        foreach (['start_date', 'end_date'] as $k) {
            if (!array_key_exists($k, $patch)) continue;
            $v = substr(trim((string) $patch[$k]), 0, 10);
            if ($v !== substr((string) ($p[$k] ?? ''), 0, 10)) $out[$k] = $v;
        }
        return $out;
    }

    public static function describeMoneyPatch(int $memberId, array $m): string
    {
        $p = self::participant($memberId) ?? [];
        $name = trim((string) ($p['name'] ?? '')) ?: 'member #' . $memberId;
        $bits = [];
        $labels = ['status' => 'status', 'plan' => 'plan', 'start_date' => 'start date', 'end_date' => 'end date'];
        foreach ($m as $k => $v) $bits[] = $labels[$k] . ' ' . ((string) ($p[$k] ?? '') !== '' ? substr((string) $p[$k], 0, 10) : '(none)') . ' → ' . ($v !== '' ? $v : '(standard)');
        return 'NGV ' . $name . ': ' . implode(', ', $bits);
    }

    public static function setAdmin(int $memberId, array $patch): void
    {
        $before = self::ensureParticipant($memberId);
        $set = []; $args = [];
        /* A status change moves money, so it is handled here rather than left
           to the accrual to guess:
             leaving 'active' → charges are brought up to today first, so the
               months they WERE on the programme are not lost;
             returning to 'active' → accrual resumes from today, not from
               start_date, so the months away are not back-charged;
             withdrawn → their NGV card stops opening the door. */
        $newStatus = isset($patch['status']) && in_array((string) $patch['status'], self::STATUSES, true) ? (string) $patch['status'] : null;
        $oldStatus = (string) ($before['status'] ?? '');
        if ($newStatus !== null && $newStatus !== $oldStatus) {
            if ($oldStatus === 'active' && class_exists('NgvLedger')) {
                try { NgvLedger::accrueParticipant($before); } catch (Throwable $e) { error_log('[ngv] accrue before status change: ' . $e->getMessage()); }
            }
            if ($newStatus === 'active' && $oldStatus !== '' && $oldStatus !== 'applicant') {
                $set[] = 'accrue_from = ?'; $args[] = self::today();
            }
            if ($newStatus === 'withdrawn' && class_exists('GateAttendance')) {
                try {
                    GateAttendance::ensure();
                    Database::pdo()->prepare("UPDATE gate_member_cards SET status = 'void' WHERE member_id = ? AND status = 'active'")->execute([$memberId]);
                } catch (Throwable $e) { error_log('[ngv] void card on withdrawal: ' . $e->getMessage()); }
            }
        }
        if (isset($patch['status']) && in_array((string) $patch['status'], self::STATUSES, true)) { $set[] = 'status = ?'; $args[] = (string) $patch['status']; }
        /* The day it changed, for the programme fee: it is worked off only on
           active days, and a current status cannot say which days those were. */
        if ($newStatus !== null && $newStatus !== $oldStatus && class_exists('NgvProgrammeFee')) NgvProgrammeFee::logStatus($memberId, $newStatus);
        if (array_key_exists('plan', $patch) && ($p = self::validPlan((string) $patch['plan'])) !== null) { $set[] = 'plan = ?'; $args[] = $p; }
        if (array_key_exists('cohort', $patch)) { $set[] = 'cohort = ?'; $args[] = mb_substr(trim((string) $patch['cohort']), 0, 60); }
        if (array_key_exists('track', $patch) && ($t = self::validTrack((string) $patch['track'])) !== null) { $set[] = 'track = ?'; $args[] = $t; }
        if (array_key_exists('phase', $patch) && in_array((string) $patch['phase'], self::PHASES, true)) { $set[] = 'phase = ?'; $args[] = (string) $patch['phase']; }
        /* The enrolment date. It decides what the accrual charges from, when the
           training schedule starts, and which side of the rollout guard somebody
           falls — and until this was here, a wrong one at enrolment could not be
           corrected at all. Charges already posted keep their figures, which is
           the ledger's rule everywhere: fixing the date changes what happens
           NEXT, and the console says so. */
        if (array_key_exists('start_date', $patch)) {
            $sd = substr(trim((string) $patch['start_date']), 0, 10);
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $sd) && $sd <= self::today()) { $set[] = 'start_date = ?'; $args[] = $sd; }
        }
        /* One person's programme end — an extension, or an early finish.
           Empty puts it back to the standard year from the start. An end on
           or before the start is refused (ignored): it would make the
           programme zero days long and complete them on the next tick. */
        if (array_key_exists('end_date', $patch)) {
            $ed = substr(trim((string) $patch['end_date']), 0, 10);
            $at = array_search('start_date = ?', $set, true);
            $sd = (string) ($at !== false ? $args[$at] : ($before['start_date'] ?? ''));
            if ($ed === '') { $set[] = 'end_date = ?'; $args[] = ''; }
            elseif (preg_match('/^\d{4}-\d{2}-\d{2}$/', $ed) && ($sd === '' || $ed > substr($sd, 0, 10))) { $set[] = 'end_date = ?'; $args[] = $ed; }
        }
        if (!$set) return;
        $set[] = 'updated_at = ' . NgvDb::nowExpr();
        $args[] = $memberId;
        NgvDb::pdo()->prepare('UPDATE ngv_participants SET ' . implode(', ', $set) . ' WHERE member_id = ?')->execute($args);
        /* A pause stops the fees, and also stops the programme fee being worked
           off — and that time is never credited back (docs/ngv-fees.md). So the
           member is told, whoever paused them, and so is the return. */
        /* Only a pause, and a return from one to active, are told here: leaving a
           pause for anywhere else (withdrawn by a case, completed) has its own
           notice, and must not be told as "active again". */
        if ($newStatus === 'paused' && $oldStatus !== 'paused') {
            self::tellStatus($memberId, ['Your NextGen Vanguard place is paused', 'From today your place is paused. While it is paused no fees are charged, and the programme fee is not worked off: those days are not credited back. If you did not ask for this, or think it is wrong, tell the NGV office.']);
        } elseif ($oldStatus === 'paused' && $newStatus === 'active') {
            self::tellStatus($memberId, ['Your NextGen Vanguard place is active again', 'From today your place is active again: fees are charged from today, not for the time away, and the programme fee is worked off again.']);
        }
    }

    /* ── the programme's length ───────────────────────────────────────────
     * NGV is a one-year programme. The platform has to KNOW when somebody's
     * year is up — to stop charging for time on it, to complete them, and to
     * tell them — rather than leave an "active" row accruing for ever. */

    /** The day somebody's programme ends: their own end_date if staff set one,
     *  otherwise PROGRAMME_MONTHS after the start. '' when there is no start. */
    public static function programmeEnd(array $p): string
    {
        $own = substr(trim((string) ($p['end_date'] ?? '')), 0, 10);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $own)) return $own;
        $start = NgvLedger::startDate($p);
        if ($start === '') return '';
        $t = strtotime($start . ' 00:00:00 UTC +' . self::PROGRAMME_MONTHS . ' months');
        return $t === false ? '' : gmdate('Y-m-d', $t);
    }

    /**
     * Where somebody stands in their programme year — for the dashboard, the
     * console and the completion sweep, so all three say the same thing.
     *
     * @return array{start:string,end:string,elapsed:bool,daysLeft:int,monthsIn:int,extended:bool}
     */
    public static function programmeWindow(array $p, ?string $asOf = null): array
    {
        $today = $asOf ?: self::today();
        $start = NgvLedger::startDate($p);
        /* The end is NgvClock's: twelve months ON the programme, so time
           suspended, paused, withdrawn, away without word, or on leave beyond
           what its agreed terms count, moves it out. A staff-set end_date still
           wins. Fees do not follow it (programmeEnd above is the fee year). */
        $r = class_exists('NgvClock') ? NgvClock::reading($p, $today) : null;
        $end = $r ? $r['end'] : self::programmeEnd($p);
        $days = $end === '' ? 0 : (int) floor((strtotime($end . ' 00:00:00 UTC') - strtotime($today . ' 00:00:00 UTC')) / 86400);
        return [
            'start'    => $start,
            'end'      => $end,
            'elapsed'  => $end !== '' && $end <= $today,
            'daysLeft' => max(0, $days),
            'monthsIn' => $start === '' ? 0 : min(self::PROGRAMME_MONTHS, NgvLedger::monthsBetween($start, $today)),
            'extended' => trim((string) ($p['end_date'] ?? '')) !== '' || ($r && $r['end'] !== $r['standardEnd']),
            'override' => trim((string) ($p['end_date'] ?? '')) !== '',
            'standardEnd' => $r['standardEnd'] ?? self::programmeEnd(['start_date' => $start, 'created_at' => $p['created_at'] ?? '']),
            'away'     => $r['away'] ?? [],
            'awayDays' => $r['awayDays'] ?? 0,
            'leaveCounted' => $r['leaveCounted'] ?? 0,
            'served'   => $r['served'] ?? 0,
            'required' => $r['required'] ?? 0,
            'percent'  => $r['percent'] ?? 0,
            'now'      => $r['now'] ?? (string) ($p['status'] ?? ''),
            'completedOn' => $r['completedOn'] ?? '',
            'leave'    => $r['leave'] ?? null,
        ];
    }

    /**
     * Complete everybody whose programme year is up. Run by the cron.
     *
     * Charges for their time on it are brought up to date FIRST (the accrual
     * stops at the end date by itself, so this cannot over-charge), then the
     * status moves to `completed`, which keeps them a vanguard
     * (MEMBER_STATUSES) — they finished; they did not leave. An agreed training
     * schedule keeps running afterwards: it is owed, and it is not for time.
     * Paused participants are left alone; whether a paused year still ends is
     * a conversation for staff, not a sweep.
     */
    public static function completeElapsed(?string $asOf = null, int $limit = self::COMPLETE_BATCH): array
    {
        $today = $asOf ?: self::today();
        /* Narrowed in SQL (dates are stored Y-m-d, so text order is date
           order), and every candidate is still checked by programmeWindow()
           below — the query only has to not miss anybody. */
        $cut = gmdate('Y-m-d', (int) strtotime($today . ' 00:00:00 UTC -' . self::PROGRAMME_MONTHS . ' months'));
        $st = NgvDb::pdo()->prepare("SELECT * FROM ngv_participants WHERE status = 'active' AND (
                                        (end_date <> '' AND end_date <= ?)
                                     OR (end_date = '' AND start_date <> '' AND start_date <= ?)
                                     OR (end_date = '' AND start_date = '' AND created_at <= ?))
                                     ORDER BY id LIMIT " . max(1, min(2000, $limit)));
        $st->execute([$today, $cut, $cut . ' 23:59:59']);
        $done = [];
        foreach ($st->fetchAll() ?: [] as $p) {
            if (count($done) >= $limit) break;
            $w = self::programmeWindow($p, $today);
            if (!$w['elapsed']) continue;
            try { NgvLedger::accrueParticipant($p, $today); } catch (Throwable $e) { error_log('[ngv] accrue before completion: ' . $e->getMessage()); }
            $up = NgvDb::pdo()->prepare("UPDATE ngv_participants SET status = 'completed', phase = 'done', updated_at = " . NgvDb::nowExpr()
                                      . " WHERE id = ? AND status = 'active'");
            $up->execute([(int) $p['id']]);
            if ($up->rowCount() < 1) continue;
            $done[] = (int) $p['member_id'];
            /* Finished: the programme fee is discharged, on the record as a
               write-off, and the day goes in the status history. */
            if (class_exists('NgvProgrammeFee')) {
                NgvProgrammeFee::logStatus((int) $p['member_id'], 'completed', $w['end'] < $today ? $w['end'] : $today);
                try { NgvProgrammeFee::discharge((int) $p['member_id']); } catch (Throwable $e) { error_log('[ngv] discharge: ' . $e->getMessage()); }
            }
            /* They are told, and their guardian copied: it is the day they finished. */
            $on = $w['end'] < $today ? $w['end'] : $today;
            self::tellStatus((int) $p['member_id'], ['You have completed NextGen Vanguard',
                'Congratulations. Your programme year ended on ' . $on . ($w['awayDays'] > 0 ? ' (' . $w['awayDays'] . ' days away from the programme were added to the year: '
                . NgvClock::reasonText($w['away']) . ')' : '') . '. You remain a vanguard. Your certificate and record are on your dashboard.']);
            if (class_exists('AdminAudit')) {
                try {
                    AdminAudit::log('ngv', 'ngv_programme_complete', 'ngv:member:' . (int) $p['member_id'],
                        'Programme year ended ' . $w['end'] . ($w['end'] !== $w['standardEnd'] ? ' (standard end ' . $w['standardEnd'] . '; ' . NgvClock::reasonText($w['away']) . ')' : '') . ' — marked completed', null, 'cron');
                } catch (Throwable $e) {}
            }
        }
        return ['completed' => count($done), 'members' => $done];
    }

    /* ── money (delegated to NgvLedger) ──────────────────────────────────
     * These keep their old names and shapes so existing callers do not change,
     * but every one of them now goes through the ledger — which means a payment
     * recorded here is allocated to a fee line, audited with the amount and the
     * line, and reflected in the arrears list and the reminder sweep. None of
     * that was true when this file owned the money. */

    /** Record money received, allocated to the fee line it pays. */
    public static function recordPayment(int $memberId, array $p, int $byUid): bool
    {
        if ($memberId <= 0) return false;
        self::ensureParticipant($memberId);
        $line = in_array((string) ($p['kind'] ?? ''), self::KINDS, true) ? (string) $p['kind'] : 'commitment';
        $r = NgvLedger::payment($memberId, $line, $p['amount'] ?? 0, [
            'period' => $p['period'] ?? '', 'method' => $p['method'] ?? '',
            'reference' => $p['reference'] ?? '', 'note' => $p['note'] ?? '',
        ], $byUid);
        return !empty($r['ok']);
    }

    /**
     * Void a payment. A reason is REQUIRED — the old signature let a payment
     * disappear from the arithmetic with nothing on the row saying who removed
     * it or why, which is exactly the question an account has to answer.
     */
    public static function voidPayment(int $id, string $reason, int $byUid): array
    {
        return NgvLedger::void('credit', $id, $reason, $byUid);
    }

    /** Non-void payment rows, newest first. */
    public static function payments(int $memberId): array
    {
        return NgvLedger::credits($memberId);
    }

    /** Secret backing the unforgeable, storage-free certificate verification code. '' when there is none. */
    private static function certSecret(): string
    {
        return function_exists('av_secret') ? (string) av_secret() : '';
    }

    /**
     * A short, shareable verification code derived from the cert id (HMAC) —
     * and '' when there is no key, as receipts do. A fixed fallback string was
     * public in the source, so anybody could have minted a valid certificate link.
     */
    public static function certCode(int $id): string
    {
        $key = self::certSecret();
        if ($key === '') return '';
        return 'NGV-' . strtoupper(substr(hash_hmac('sha256', 'ngv-cert:' . $id, $key), 0, 10));
    }

    /** Certifications, newest first — each row carries its verification `code`. */
    public static function certifications(int $memberId, bool $withRevoked = false): array
    {
        $sql = 'SELECT * FROM ngv_certifications WHERE member_id = ?';
        if (!$withRevoked) $sql .= " AND (revoked_at IS NULL OR revoked_at = '')";
        $sql .= ' ORDER BY issued_on DESC, id DESC';
        $st = NgvDb::pdo()->prepare($sql);
        $st->execute([$memberId]);
        $rows = $st->fetchAll() ?: [];
        foreach ($rows as &$r) {
            $r['code'] = self::certCode((int) $r['id']);
            $r['revoked'] = trim((string) ($r['revoked_at'] ?? '')) !== '';
        }
        return $rows;
    }

    /**
     * Withdraw a certificate. Revoked, never deleted.
     *
     * The link is public and somebody may already have given it to an employer.
     * Deleting the row turns that working link into "not verified", which reads
     * as a forgery rather than as a withdrawal — so the link keeps working and
     * says it was revoked, with the reason, exactly like a cancelled receipt.
     *
     * A reason is required for the same reason it is on a void: without one this
     * is a deletion with extra steps, and "why is my certificate gone" has to be
     * answerable from the record.
     */
    /**
     * Revoking a certificate takes something from the holder that an employer
     * may already rely on, so it is a case (lib/Sanctions.php): the holder is
     * told, can answer, and somebody else confirms it before it is revoked.
     * Confirmed, it is revoked by applyRevocation(); overturned, restored.
     */
    public static function revokeCertification(int $certId, string $reason, int $byUid): array
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 10) return ['ok' => false, 'error' => 'Say why — the holder can see this.'];
        $c = self::certRow($certId);
        if (!$c) return ['ok' => false, 'error' => 'No such certificate.'];
        if ($no = NgvLedger::selfDealing((int) $c['member_id'], $byUid, 'revokes it')) return ['ok' => false, 'code' => 'own_account', 'error' => $no];
        if (trim((string) ($c['revoked_at'] ?? '')) !== '') return ['ok' => false, 'error' => 'That certificate is already revoked.'];
        if (!class_exists('Sanctions')) return self::applyRevocation($certId, $reason, $byUid);
        $src = 'cert:' . $certId;
        if (($was = Sanctions::bySource($src)) && $was['status'] === 'proposed') return ['ok' => false, 'error' => 'A revocation of that certificate is already waiting for a decision.'];
        $r = Sanctions::propose('cert_revocation', (int) $c['member_id'],
            'Certificate "' . mb_substr((string) $c['title'], 0, 100) . '" — ' . $reason, $byUid,
            ['source' => $src, 'payload' => ['cert_id' => $certId, 'title' => mb_substr((string) $c['title'], 0, 100), 'reason' => mb_substr($reason, 0, 240)]]);
        if (empty($r['ok'])) return $r;
        return ['ok' => true, 'proposed' => true, 'case_id' => (int) $r['id']];
    }

    private static function certRow(int $certId): ?array
    {
        $st = NgvDb::pdo()->prepare('SELECT * FROM ngv_certifications WHERE id = ?');
        $st->execute([$certId]);
        return $st->fetch() ?: null;
    }

    /** The revocation itself, once a case is confirmed (Sanctions::apply). */
    public static function applyRevocation(int $certId, string $reason, int $byUid): array
    {
        $c = self::certRow($certId);
        if (!$c) return ['ok' => false, 'error' => 'No such certificate.'];
        if (trim((string) ($c['revoked_at'] ?? '')) !== '') return ['ok' => false, 'error' => 'That certificate is already revoked.'];
        NgvDb::pdo()->prepare('UPDATE ngv_certifications SET revoked_at = ?, revoked_by = ?, revoke_reason = ? WHERE id = ?')
            ->execute([gmdate('Y-m-d H:i:s'), max(0, $byUid), mb_substr(trim($reason), 0, 240), $certId]);
        if (class_exists('AdminAudit')) {
            try {
                AdminAudit::log('ngv', 'ngv_cert_revoke', 'ngv:member:' . (int) $c['member_id'],
                    'Revoked "' . mb_substr((string) $c['title'], 0, 100) . '" — ' . mb_substr(trim($reason), 0, 160));
            } catch (Throwable $e) { error_log('[ngv] cert revoke audit: ' . $e->getMessage()); }
        }
        return ['ok' => true];
    }

    /** A revocation overturned on appeal: the certificate verifies again. */
    public static function restoreCertification(int $certId): void
    {
        NgvDb::pdo()->prepare("UPDATE ngv_certifications SET revoked_at = '', revoked_by = 0, revoke_reason = '' WHERE id = ?")->execute([$certId]);
    }

    /**
     * Verify + fetch a certificate for the public certificate page. Returns the
     * cert row + the holder's name only when the code matches the id (constant
     * time). Null otherwise — an invalid or tampered link reveals nothing.
     */
    public static function certForVerify(int $id, string $code): ?array
    {
        if ($id <= 0) return null;
        $want = self::certCode($id);
        if ($want === '' || !hash_equals($want, strtoupper(trim($code)))) return null;
        $st = NgvDb::pdo()->prepare('SELECT * FROM ngv_certifications WHERE id = ?');
        $st->execute([$id]);
        $cert = $st->fetch();
        if (!$cert) return null;
        $p = self::participant((int) $cert['member_id']);
        $cert['code'] = self::certCode($id);
        /* Returned even when revoked, flagged. "Not verified" would tell somebody
           holding a real link that it was a forgery; the truth is that it was
           issued and then withdrawn, and the page can say so. */
        $cert['revoked'] = trim((string) ($cert['revoked_at'] ?? '')) !== '';
        return ['cert' => $cert, 'revoked' => $cert['revoked'],
                'revokeReason' => (string) ($cert['revoke_reason'] ?? ''),
                'name' => $p ? (string) ($p['name'] ?: '') : '', 'cohort' => $p ? (string) ($p['cohort'] ?? '') : ''];
    }

    public static function addCertification(int $memberId, array $c): bool
    {
        if ($memberId <= 0) return false;
        $title = mb_substr(trim((string) ($c['title'] ?? '')), 0, 120);
        if ($title === '') return false;
        self::ensureParticipant($memberId);
        $now = NgvDb::nowExpr();
        NgvDb::pdo()->prepare(
            "INSERT INTO ngv_certifications (member_id,title,issued_on,issued_by,reference,created_at) VALUES (?,?,?,?,?,{$now})"
        )->execute([
            $memberId, $title,
            mb_substr(trim((string) ($c['issued_on'] ?? '')), 0, 20),
            mb_substr(trim((string) ($c['issued_by'] ?? '')), 0, 80),
            mb_substr(trim((string) ($c['reference'] ?? '')), 0, 80),
        ]);
        return true;
    }

    /**
     * Fee status in the shape the older callers read: display-ready lines plus
     * the total received. Now computed from the ledger rather than from two
     * constants, so what it reports is what has actually been charged.
     */
    public static function feeStatus(int $memberId): array
    {
        $a = NgvLedger::account($memberId);
        return ['lines' => $a['lines'], 'total' => (int) $a['total'],
                'count' => (int) $a['count'], 'has_any' => (bool) $a['has_any']];
    }

    /* ── staff roster + overview ─────────────────────────────────────── */
    /**
     * The roster, filterable.
     *
     * A flat list of everybody was fine for one cohort and unusable at three:
     * "who in 2026 Alpha is paused" was a Ctrl-F on a 300-row table. Filtering
     * happens in SQL rather than in the template so the row cap applies to the
     * MATCHES — a limit that truncates before the filter shows an empty result
     * for somebody who is definitely on the roster.
     */
    public static function roster(string $status = '', int $limit = 200, string $q = '', string $cohort = ''): array
    {
        $limit = max(1, min(1000, $limit));
        /* `payment` only. A waiver and a write-off are credits too, and counting
           them here reported money the programme never received as money it did
           — on the one column staff scan down. */
        $sql = "SELECT p.*,
                  (SELECT COALESCE(SUM(x.amount),0) FROM ngv_payments x
                    WHERE x.member_id = p.member_id AND x.voided = 0 AND x.credit_kind = 'payment') AS paid_total,
                  (SELECT COUNT(*) FROM ngv_certifications c WHERE c.member_id = p.member_id
                     AND (c.revoked_at IS NULL OR c.revoked_at = '')) AS cert_count
                FROM ngv_participants p";
        $args = []; $where = [];
        if ($status !== '' && in_array($status, self::STATUSES, true)) { $where[] = 'p.status = ?'; $args[] = $status; }
        if (trim($cohort) !== '') { $where[] = 'p.cohort = ?'; $args[] = mb_substr(trim($cohort), 0, 60); }
        $q = trim($q);
        if ($q !== '') {
            /* Wildcards stripped rather than escaped: ESCAPE needs a different
               literal on each of the three engines NGV runs on, and a name with
               a % in it is not a thing anybody searches for. */
            $like = '%' . str_replace(['%', '_'], '', $q) . '%';
            $where[] = '(p.name LIKE ? OR p.email LIKE ? OR p.track LIKE ?)';
            array_push($args, $like, $like, $like);
        }
        if ($where) $sql .= ' WHERE ' . implode(' AND ', $where);
        $sql .= ' ORDER BY p.updated_at DESC, p.id DESC LIMIT ' . $limit;
        $st = NgvDb::pdo()->prepare($sql);
        $st->execute($args);
        return $st->fetchAll() ?: [];
    }

    /** Cohorts actually in use, for the roster filter. Read from the data rather
     *  than from a list somebody has to remember to maintain. */
    public static function cohorts(): array
    {
        try {
            $out = [];
            foreach (NgvDb::pdo()->query("SELECT DISTINCT cohort FROM ngv_participants WHERE cohort <> '' ORDER BY cohort")->fetchAll() ?: [] as $r) {
                $out[] = (string) $r['cohort'];
            }
            return $out;
        } catch (Throwable $e) { return []; }
    }

    /**
     * How many match a filter, so the console can say "showing 50 of 214"
     * instead of quietly truncating.
     *
     * A real COUNT. This used to call `roster(1000)` and count the array, which
     * fetched up to a thousand full rows and ran two correlated subqueries on
     * every one of them — to produce a single integer, on every page load.
     */
    public static function rosterCount(string $status = '', string $q = '', string $cohort = ''): int
    {
        $sql = 'SELECT COUNT(*) FROM ngv_participants p';
        $args = []; $where = [];
        if ($status !== '' && in_array($status, self::STATUSES, true)) { $where[] = 'p.status = ?'; $args[] = $status; }
        if (trim($cohort) !== '') { $where[] = 'p.cohort = ?'; $args[] = mb_substr(trim($cohort), 0, 60); }
        $q = trim($q);
        if ($q !== '') {
            $like = '%' . str_replace(['%', '_'], '', $q) . '%';
            $where[] = '(p.name LIKE ? OR p.email LIKE ? OR p.track LIKE ?)';
            array_push($args, $like, $like, $like);
        }
        if ($where) $sql .= ' WHERE ' . implode(' AND ', $where);
        try { $st = NgvDb::pdo()->prepare($sql); $st->execute($args); return (int) $st->fetchColumn(); }
        catch (Throwable $e) { error_log('[ngv] rosterCount: ' . $e->getMessage()); return 0; }
    }

    public static function stats(): array
    {
        $pdo = NgvDb::pdo();
        $byStatus = [];
        foreach ($pdo->query('SELECT status, COUNT(*) c FROM ngv_participants GROUP BY status')->fetchAll() ?: [] as $r) {
            $byStatus[(string) $r['status']] = (int) $r['c'];
        }
        $total     = (int) $pdo->query('SELECT COUNT(*) FROM ngv_participants')->fetchColumn();
        $collected = (int) $pdo->query('SELECT COALESCE(SUM(amount),0) FROM ngv_payments WHERE voided = 0')->fetchColumn();
        $certs     = (int) $pdo->query("SELECT COUNT(*) FROM ngv_certifications WHERE revoked_at IS NULL OR revoked_at = ''")->fetchColumn();
        $appsNew   = (int) $pdo->query("SELECT COUNT(*) FROM ngv_applications WHERE status IN ('new','reviewing')")->fetchColumn();
        $appsTotal = (int) $pdo->query('SELECT COUNT(*) FROM ngv_applications')->fetchColumn();
        /* `collected` is every credit ever recorded, which is what the console
           has always shown. The ledger's own totals separate money RECEIVED from
           money WAIVED and written off — three very different facts that one
           "collected" figure was hiding. */
        $money = NgvLedger::totals();
        return ['total' => $total, 'by_status' => $byStatus, 'collected' => $collected, 'certs' => $certs,
                'apps_pending' => $appsNew, 'apps_total' => $appsTotal, 'money' => $money];
    }

    /* ── applications (public registration intake) ───────────────────── */
    /* `invited` → `booked` → `attended` (documents outstanding) → `enrolled`
       is registration at a CACENTRE (lib/NgvRegistration.php). `accepted` is
       kept for applications decided before it; `lapsed` is an invitation
       nobody took up. */
    public const APP_STATUSES = ['new', 'reviewing', 'invited', 'booked', 'attended', 'enrolled', 'accepted', 'rejected', 'withdrawn', 'lapsed'];

    /**
     * Store a public registration. Returns the new id, or 0 on invalid input
     * (missing name/email). Callers own spam/rate defenses; this validates and
     * sanitises. track/plan are accepted only when they match live content.
     */
    /** Did the last submitApplication() find one already open (true) or file a new one? */
    public static bool $repeat = false;

    public static function submitApplication(array $d): int
    {
        self::$repeat = false;
        /* A repeat from the same address while one is still unanswered UPDATES
           it rather than filing a second. Somebody who submits the form twice is
           almost always correcting a typo or unsure it went through — treating
           that as two applicants gives staff a queue of duplicates to sort out
           and the applicant no signal either way. Once an application has been
           acted on (accepted, rejected, enrolled) a new one is a new
           application, and is filed as one. */
        $email = mb_strtolower(trim((string) ($d['email'] ?? '')));
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            try {
                /* Still in the registration journey (invited, booked, came in)
                   counts as open too: a second form then filed a second
                   application with a new reference, and the applicant had two.
                   They get the link to the one they have (register.php). */
                $st = NgvDb::pdo()->prepare("SELECT id FROM ngv_applications
                                              WHERE LOWER(email) = ? AND status IN ('new','reviewing','invited','booked','attended')
                                              ORDER BY id DESC LIMIT 1");
                $st->execute([$email]);
                $open = $st->fetchColumn();
                if ($open !== false) { self::updateApplication((int) $open, $d); self::$repeat = true; return (int) $open; }
            } catch (Throwable $e) { error_log('[ngv] application dedupe: ' . $e->getMessage()); }
        }
        return self::insertApplication($d);
    }

    /**
     * A resubmission of an unanswered application.
     *
     * It FILLS what the first left blank and never replaces what is there.
     * Anything it would change is recorded under the message, marked
     * unverified, for the reviewer. The form has no email verification, so
     * overwriting let anybody who knew an address rewrite somebody else's
     * application anonymously — their name, phone and message — while the
     * confirmation still went to the real applicant.
     */
    /**
     * Male, Female, or '' when not given. The programme records sex as Male or
     * Female (owner, 2026-11-05), as Van Quest and the NGG forms already do;
     * nothing else is stored, whatever a caller sends.
     */
    public static function sex(string $v): string
    {
        $s = strtolower(trim($v));
        if (in_array($s, ['m', 'male', 'boy', 'man'], true)) return 'Male';
        if (in_array($s, ['f', 'female', 'girl', 'woman'], true)) return 'Female';
        return '';
    }

    private static function updateApplication(int $id, array $d): void
    {
        if (array_key_exists('gender', $d)) $d['gender'] = self::sex((string) $d['gender']);
        $cur = self::application($id);
        if (!$cur) return;
        $set = []; $args = []; $differs = [];
        foreach (['name' => 120, 'phone' => 40, 'age' => 12, 'dob' => 10, 'gender' => 24, 'location' => 120,
                  'education' => 120, 'guardian_name' => 120, 'guardian_phone' => 40, 'guardian_email' => 160,
                  'centre' => 120, 'availability' => 300, 'g_name' => 120, 'g_relationship' => 24, 'g_relationship_other' => 80,
                  'g_phone' => 40, 'g_email' => 160, 'ec_name' => 120, 'ec_phone' => 40, 'ec_relation' => 60,
                  'institution' => 160, 'course' => 120, 'study_level' => 40] as $f => $max) {
            if (!array_key_exists($f, $d)) continue;
            $v = mb_substr(trim((string) $d[$f]), 0, $max);
            if ($v === '') continue;                       // never blank a field by resubmitting a shorter form
            $was = trim((string) ($cur[$f] ?? ''));
            if ($was === '') { $set[] = $f . ' = ?'; $args[] = $v; }
            elseif (mb_strtolower($was) !== mb_strtolower($v)) $differs[] = $f . ': ' . $v;
        }
        /* Same rule: a resubmission that names a track or plan we cannot
           recognise leaves the recorded one standing, and a recorded one is
           not replaced. */
        foreach (['track' => self::validTrack((string) ($d['track'] ?? '')), 'plan' => self::validPlan((string) ($d['plan'] ?? ''))] as $f => $v) {
            if (!array_key_exists($f, $d) || $v === null || $v === '') continue;
            if (trim((string) ($cur[$f] ?? '')) === '') { $set[] = $f . ' = ?'; $args[] = $v; }
            elseif ((string) $cur[$f] !== $v) $differs[] = $f . ': ' . $v;
        }
        $msg = mb_substr(trim((string) ($d['message'] ?? '')), 0, 600);
        if ($msg !== '' && $msg !== trim((string) ($cur['message'] ?? ''))) $differs[] = 'message: ' . $msg;
        if ($differs) {
            $set[] = 'message = ?';
            $args[] = mb_substr(trim((string) ($cur['message'] ?? '') . "\n\n— Resubmitted " . self::today()
                . ' (unverified — check with the applicant): ' . implode('; ', $differs)), 0, 4000);
        }
        if (!$set) return;
        $args[] = $id;
        try { NgvDb::pdo()->prepare('UPDATE ngv_applications SET ' . implode(', ', $set) . ' WHERE id = ?')->execute($args); }
        catch (Throwable $e) { error_log('[ngv] application update: ' . $e->getMessage()); }
    }

    private static function insertApplication(array $d): int
    {
        $name  = mb_substr(trim((string) ($d['name'] ?? '')), 0, 120);
        /* Lowercased, as accounts are (LmsAuth::register): a phone that
           capitalised "Ada.Obi@Gmail.com" made enrolment answer "no account"
           while ada.obi@gmail.com existed. */
        $email = mb_strtolower(mb_substr(trim((string) ($d['email'] ?? '')), 0, 160));
        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) return 0;
        $now = NgvDb::nowExpr();
        $st = NgvDb::pdo()->prepare(
            "INSERT INTO ngv_applications (name,email,phone,age,gender,location,track,plan,education,message,status,source,
                                           consent_at,guardian_name,guardian_phone,guardian_consent,dob,guardian_email,
                                           ref,centre,availability,understood_at,g_name,g_relationship,g_relationship_other,g_phone,g_email,created_at)
             VALUES (?,?,?,?,?,?,?,?,?,?, 'new', ?, ?,?,?,?,?,?, ?,?,?,?,?,?,?,?,?, {$now})"
        );
        $cut = static fn(string $k, int $n) => mb_substr(trim((string) ($d[$k] ?? '')), 0, $n);
        $dob = self::cleanDob((string) ($d['dob'] ?? ''));
        $ageN = $dob !== '' ? self::ageFromDob($dob) : null;
        $st->execute([
            $name, $email,
            mb_substr(trim((string) ($d['phone'] ?? '')), 0, 40),
            $ageN !== null ? (string) $ageN : mb_substr(trim((string) ($d['age'] ?? '')), 0, 12),
            self::sex((string) ($d['gender'] ?? '')),
            mb_substr(trim((string) ($d['location'] ?? '')), 0, 120),
            self::validTrack((string) ($d['track'] ?? '')) ?? '',
            self::validPlan((string) ($d['plan'] ?? '')) ?? '',
            mb_substr(trim((string) ($d['education'] ?? '')), 0, 80),
            mb_substr(trim((string) ($d['message'] ?? '')), 0, 1500),
            mb_substr(trim((string) ($d['source'] ?? 'web')), 0, 24),
            !empty($d['consent']) ? self::today() . ' ' . date('H:i:s') : '',
            mb_substr(trim((string) ($d['guardian_name'] ?? '')), 0, 120),
            mb_substr(trim((string) ($d['guardian_phone'] ?? '')), 0, 40),
            /* Set only by the guardian's own confirmation (confirmGuardian) or a
               consent the office records. A box the applicant ticks is not it. */
            0,
            $dob,
            mb_strtolower(mb_substr(trim((string) ($d['guardian_email'] ?? '')), 0, 160)),
            class_exists('NgvRegistration') ? NgvRegistration::newRef() : '',
            $cut('centre', 120), $cut('availability', 300),
            !empty($d['understood']) ? self::today() . ' ' . date('H:i:s') : '',
            $cut('g_name', 120),
            isset(NgvRegistration::RELATIONSHIPS[(string) ($d['g_relationship'] ?? '')]) ? (string) $d['g_relationship'] : '',
            $cut('g_relationship_other', 80), $cut('g_phone', 40), mb_strtolower($cut('g_email', 160)),
        ]);
        $id = (int) NgvDb::pdo()->lastInsertId();
        if ($id > 0) {
            NgvDb::pdo()->prepare('UPDATE ngv_applications SET ec_name = ?, ec_phone = ?, ec_relation = ?, institution = ?, course = ?, study_level = ?, consent_version = ?, consent_sha = ? WHERE id = ?')
                ->execute([$cut('ec_name', 120), $cut('ec_phone', 40), $cut('ec_relation', 60), $cut('institution', 160), $cut('course', 120), $cut('study_level', 40),
                           !empty($d['consent']) ? $cut('consent_version', 40) : '',
                           !empty($d['consent']) && preg_match('/^[a-f0-9]{64}$/', (string) ($d['consent_sha'] ?? '')) ? (string) $d['consent_sha'] : '', $id]);
        }
        return $id;
    }

    public static function applications(string $status = '', int $limit = 300): array
    {
        $limit = max(1, min(1000, $limit));
        $sql = 'SELECT * FROM ngv_applications';
        $args = [];
        if ($status !== '' && in_array($status, self::APP_STATUSES, true)) { $sql .= ' WHERE status = ?'; $args[] = $status; }
        $sql .= ' ORDER BY created_at DESC, id DESC LIMIT ' . $limit;
        $st = NgvDb::pdo()->prepare($sql); $st->execute($args);
        return $st->fetchAll() ?: [];
    }

    public static function application(int $id): ?array
    {
        $st = NgvDb::pdo()->prepare('SELECT * FROM ngv_applications WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch() ?: null;
    }

    /**
     * If the applicant already has a member (lms_users) account with the same
     * email, link the application to it — without enrolling. Reduces later
     * friction: staff can enrol in one click and the "no account yet" case is
     * pre-resolved. Keeps status 'new' so a human still reviews. Returns whether
     * a link was made.
     */
    public static function autolinkApplication(int $id): bool
    {
        $app = self::application($id);
        if (!$app || (int) ($app['member_id'] ?? 0) > 0) return false;
        $email = mb_strtolower(trim((string) ($app['email'] ?? '')));
        if ($email === '' || !class_exists('Database')) return false;
        try {
            $st = Database::pdo()->prepare('SELECT id FROM lms_users WHERE LOWER(email) = ?');
            $st->execute([$email]);
            $m = $st->fetch();
        } catch (Throwable $e) { return false; }
        if (!$m) return false;
        NgvDb::pdo()->prepare('UPDATE ngv_applications SET member_id = ? WHERE id = ?')->execute([(int) $m['id'], $id]);
        return true;
    }

    /* ── Age, and a parent's or guardian's consent ─────────────────────────
     *
     * An applicant under 18 is a child (NDPA 2023 s.31): their place needs a
     * parent's or guardian's consent, and the consent has to come FROM that
     * person. It used to be a box the applicant ticked beside a name and number
     * they typed themselves. Now the form takes the guardian's email, the
     * guardian is sent a link, and they agree on a page that says what they are
     * agreeing to. Where the guardian answers some other way (a signed form, in
     * person, a call), the office records it — with how, and by whom.
     * Enrolment refuses a child until one or the other has happened. */

    public const GUARDIAN_LINK_DAYS = 14;
    public const GUARDIAN_METHODS = ['email_link', 'signed_form', 'in_person', 'phone'];

    /** A real calendar date in YYYY-MM-DD, not in the future; '' otherwise. */
    public static function cleanDob(string $dob): string
    {
        $dob = trim($dob);
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $dob, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) return '';
        return $dob <= self::today() ? $dob : '';
    }

    /** Whole years old today, on the programme's own date. */
    public static function ageFromDob(string $dob): ?int
    {
        if (self::cleanDob($dob) === '') return null;
        [$y, $m, $d] = array_map('intval', explode('-', $dob));
        [$ty, $tm, $td] = array_map('intval', explode('-', self::today()));
        return $ty - $y - (($tm < $m || ($tm === $m && $td < $d)) ? 1 : 0);
    }

    /** Under 18 — from the date of birth, or, on an application from before it was asked, the age typed. */
    public static function applicantIsMinor(array $app): bool
    {
        $age = self::ageFromDob((string) ($app['dob'] ?? ''));
        if ($age === null && preg_match('/^\s*(\d{1,3})\s*$/', (string) ($app['age'] ?? ''), $m)) $age = (int) $m[1];
        return $age !== null && $age < 18;
    }

    /**
     * Under 18 today, not on the day they applied. With a date of birth that is
     * exact. With only a typed age, a year is added for each full year since
     * the application, so a 17-year-old who applied two years ago is no longer
     * treated as a child. (Before, the typed age never grew up.)
     */
    public static function isMinorNow(array $app): bool
    {
        if (self::ageFromDob((string) ($app['dob'] ?? '')) !== null) return self::applicantIsMinor($app);
        if (!preg_match('/^\s*(\d{1,3})\s*$/', (string) ($app['age'] ?? ''), $m)) return false;
        $at = strtotime(substr((string) ($app['created_at'] ?? ''), 0, 10) . ' 00:00:00 UTC');
        $years = 0;
        if ($at !== false && $at > 0) {
            $years = max(0, (int) ((new DateTimeImmutable('@' . $at))->diff(new DateTimeImmutable('now', new DateTimeZone('UTC')))->y));
        }
        return (int) $m[1] + $years < 18;
    }

    public static function guardianConfirmed(array $app): bool
    {
        return trim((string) ($app['guardian_confirmed_at'] ?? '')) !== '';
    }

    /**
     * Email the guardian a link to confirm. A new link replaces the last, so a
     * forwarded old one stops working. Best effort on the mail; the link is
     * stored either way, and the office can resend it.
     *
     * @return array{ok:bool, sent?:bool, error?:string}
     */
    public static function askGuardian(int $id): array
    {
        $app = self::application($id);
        if (!$app) return ['ok' => false, 'error' => 'Application not found.'];
        if (!self::applicantIsMinor($app)) return ['ok' => false, 'error' => 'The applicant is not under 18.'];
        if (self::guardianConfirmed($app)) return ['ok' => false, 'error' => 'Their parent or guardian has already confirmed.'];
        $to = mb_strtolower(trim((string) ($app['guardian_email'] ?? '')));
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) return ['ok' => false, 'error' => 'There is no email for their parent or guardian. Record their consent another way.'];
        $token = bin2hex(random_bytes(20));
        NgvDb::pdo()->prepare('UPDATE ngv_applications SET guardian_token = ?, guardian_asked_at = ? WHERE id = ?')
            ->execute([hash('sha256', $token), self::today() . ' ' . date('H:i:s'), $id]);
        $sent = false;
        if (class_exists('Mailer')) {
            try {
                $site = defined('SITE_URL') ? rtrim((string) SITE_URL, '/') : '';
                $esc = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
                $child = trim((string) $app['name']) ?: 'Your child';
                $guardian = trim((string) ($app['guardian_name'] ?? ''));
                $html = Mailer::shell(
                    'Please confirm ' . $child . '’s application',
                    [
                        'Hello' . ($guardian !== '' ? ' ' . $esc($guardian) : '') . ',',
                        '<b>' . $esc($child) . '</b> has applied to <b>NextGen Vanguard</b>, Afrovanguard Academy’s skills and leadership programme, and named you as their parent or guardian.',
                        'Because they are under 18, we need your agreement before we can offer them a place. The link shows what they applied for and what you are agreeing to. It works for ' . self::GUARDIAN_LINK_DAYS . ' days.',
                        'If you do not know about this application, ignore this email and nothing will happen.',
                    ],
                    ['text' => 'Review and confirm', 'url' => $site . '/academy/ngv/guardian.php?a=' . $id . '&t=' . $token],
                    $child . ' has applied to NextGen Vanguard and needs your agreement.',
                    ['eyebrow' => 'NextGen Vanguard']
                );
                $sent = (bool) @Mailer::send($to, 'Please confirm ' . $child . '’s NextGen Vanguard application', $html);
            } catch (Throwable $e) { error_log('[ngv] guardian email: ' . $e->getMessage()); }
        }
        /* `sent` is what the applicant is told: "we have emailed them" only when
           we have. The link is stored either way, and the office can resend it. */
        return ['ok' => true, 'sent' => $sent];
    }

    /** The application a guardian's link opens, or null when the link is wrong, used or expired. */
    public static function guardianRequest(int $id, string $token): ?array
    {
        $app = self::application($id);
        if (!$app || $token === '' || (string) $app['guardian_token'] === '') return null;
        if (!hash_equals((string) $app['guardian_token'], hash('sha256', $token))) return null;
        $asked = strtotime((string) $app['guardian_asked_at']);
        if ($asked === false || $asked < time() - self::GUARDIAN_LINK_DAYS * 86400) return null;
        return $app;
    }

    /** The guardian agrees, on the page their link opens. One use. */
    public static function confirmGuardian(int $id, string $token): array
    {
        $app = self::guardianRequest($id, $token);
        if (!$app) return ['ok' => false, 'error' => 'This link has expired or has already been used.'];
        self::markGuardian($id, 'email_link');
        return ['ok' => true, 'application' => self::application($id)];
    }

    /** The office has the guardian's consent another way. Never by email link — that is the guardian's own. */
    public static function recordGuardianConsent(int $id, string $method, int $byUid): array
    {
        $app = self::application($id);
        if (!$app) return ['ok' => false, 'error' => 'Application not found.'];
        if (!in_array($method, ['signed_form', 'in_person', 'phone'], true)) return ['ok' => false, 'error' => 'Say how the parent or guardian consented.'];
        if (trim((string) ($app['guardian_name'] ?? '')) === '') return ['ok' => false, 'error' => 'The application names no parent or guardian.'];
        if (self::guardianConfirmed($app)) return ['ok' => true, 'already' => true];
        self::markGuardian($id, $method);
        NgvDb::pdo()->prepare('UPDATE ngv_applications SET reviewed_by = ? WHERE id = ?')->execute([max(0, $byUid), $id]);
        return ['ok' => true];
    }

    private static function markGuardian(int $id, string $method): void
    {
        NgvDb::pdo()->prepare("UPDATE ngv_applications SET guardian_consent = 1, guardian_confirmed_at = ?, guardian_method = ?, guardian_token = '' WHERE id = ?")
            ->execute([self::today() . ' ' . date('H:i:s'), $method, $id]);
    }

    public static function setApplicationStatus(int $id, string $status, int $byUid): bool
    {
        if ($id <= 0 || !in_array($status, self::APP_STATUSES, true)) return false;
        NgvDb::pdo()->prepare('UPDATE ngv_applications SET status = ?, reviewed_by = ? WHERE id = ?')
            ->execute([$status, max(0, $byUid), $id]);
        return true;
    }

    /**
     * Turn an application into an enrolled participant.
     *
     * The account is found by email in the MAIN db, or MADE here. It used to be
     * the applicant's job: apply, then create an account with exactly the same
     * address, then wait — and an application whose account never appeared, or
     * appeared under another address, sat at "accepted" for ever with nothing to
     * chase it. The NGG promotion path (NgvIntake) has always made the account;
     * this does the same, through the same MemberRoster::create. Sign-in needs no
     * password first: the sign-in page emails a code or a reset link.
     *
     * A child is not enrolled until their parent or guardian has consented.
     */
    public static function enrollApplication(int $id, int $byUid): array
    {
        $app = self::application($id);
        if (!$app) return ['ok' => false, 'error' => 'Application not found.'];
        $email = mb_strtolower(trim((string) $app['email']));
        $member = null;
        if (class_exists('Database') && $email !== '') {
            try {
                $st = Database::pdo()->prepare('SELECT id, name, email FROM lms_users WHERE LOWER(email) = ?');
                $st->execute([$email]);
                $member = $st->fetch() ?: null;
            } catch (Throwable $e) { error_log('[ngv] enrollApplication lookup: ' . $e->getMessage()); }
        }
        if (self::applicantIsMinor($app) && !self::guardianConfirmed($app)) {
            return ['ok' => false, 'code' => 'needs_guardian',
                    'error' => 'Under 18: their parent or guardian has not confirmed yet. Resend the email to them, or record their consent if you have it another way.'];
        }
        $made = false;
        if (!$member) {
            if (!filter_var($email, FILTER_VALIDATE_EMAIL) || !class_exists('MemberRoster')) {
                return ['ok' => false, 'error' => 'The application has no usable email address, so no account can be made for it.'];
            }
            $dob = self::cleanDob((string) ($app['dob'] ?? ''));
            $r = MemberRoster::create(array_filter([
                'name' => trim((string) $app['name']), 'email' => $email,
                'phone' => trim((string) ($app['phone'] ?? '')), 'birthday' => $dob,
                'notes' => 'Applied to NextGen Vanguard (application #' . $id . ').',
            ], static fn($v) => $v !== ''), 'ngv:application', 'ngv');
            /* Usually a phone typed in a shape the roster does not take. The
               account matters more than the phone: try with the name and email. */
            if (!$r['ok']) $r = MemberRoster::create(['name' => trim((string) $app['name']), 'email' => $email], 'ngv:application', 'ngv');
            if (!$r['ok']) return ['ok' => false, 'error' => 'Could not make their account: ' . (string) ($r['error'] ?? 'unknown reason') . '.'];
            $member = ['id' => (int) $r['id'], 'name' => trim((string) $app['name']), 'email' => $email];
            $made = empty($r['linked']);
        }
        $mid = (int) $member['id'];
        self::ensureParticipant($mid, ['name' => (string) $member['name'], 'email' => $email]);
        /* The application's choices carry across, but an empty one never
           blanks what an existing participant already has. */
        $patch = ['status' => 'active'];
        if (trim((string) $app['track']) !== '') $patch['track'] = (string) $app['track'];
        if (trim((string) ($app['plan'] ?? '')) !== '') $patch['plan'] = (string) $app['plan'];
        self::setAdmin($mid, $patch);
        /* The NGV ID card — enrolment from NGG always issued one; this path
           did not, so an applicant enrolled here could not be scanned in. */
        if (class_exists('GateAttendance') && GateAttendance::cardFor($mid) === null) {
            try { GateAttendance::assignCard($mid, '', max(0, $byUid)); } catch (Throwable $e) { error_log('[ngv] enrol card: ' . $e->getMessage()); }
        }
        NgvDb::pdo()->prepare('UPDATE ngv_applications SET status = ?, member_id = ?, reviewed_by = ? WHERE id = ?')
            ->execute(['enrolled', $mid, max(0, $byUid), $id]);
        self::tellApplicant($app, 'Welcome to NextGen Vanguard',
            array_merge(['You are enrolled in NextGen Vanguard.',
                         'Your programme, fees and reading challenge are in your member portal.'],
                $made ? ['We have made your Afrovanguard account with this email address (' . $email . '). '
                         . 'To sign in, enter it on the sign-in page and we will email you a code. You do not need to set a password first.'] : []),
            ['url' => $made ? '/login?next=' . rawurlencode('/portal/#ngv') : '/portal/#ngv', 'text' => $made ? 'Sign in' : 'Open your portal']);
        return ['ok' => true, 'member_id' => $mid, 'account_created' => $made];
    }

    /** One email to an applicant. Best effort: a mail failure never undoes the decision. */
    private static function tellApplicant(array $app, string $subject, array $rows, ?array $cta = null): void
    {
        $to = mb_strtolower(trim((string) ($app['email'] ?? '')));
        if (!filter_var($to, FILTER_VALIDATE_EMAIL) || !class_exists('Mailer')) return;
        try {
            $site = defined('SITE_URL') ? rtrim((string) SITE_URL, '/') : '';
            if ($cta && str_starts_with((string) $cta['url'], '/')) $cta['url'] = $site . $cta['url'];
            $html = Mailer::shell('NextGen Vanguard', array_map(static fn($r) => htmlspecialchars((string) $r, ENT_QUOTES, 'UTF-8'), $rows), $cta, $subject);
            @Mailer::send($to, $subject, $html);
        } catch (Throwable $e) { error_log('[ngv] applicant email: ' . $e->getMessage()); }
    }

    /* ── validation ──────────────────────────────────────────────────── */
    /**
     * A plan somebody may CHOOSE: the name, '' for a deliberate none, or null
     * meaning "refused — do not touch the stored one".
     *
     * `Ngv::activePlans()`, not `plans`: an admin who retires a plan from the
     * public page has withdrawn it, and a member picking it from a stale tab
     * would then be priced against something the programme no longer offers.
     * Choosing is the only thing this gates; a participant ALREADY on a retired
     * plan keeps it, and `planCatalogue()` still prices it, or their running
     * schedule and their account line would break the day somebody tidied the
     * page.
     *
     * The three return states are genuinely different and collapsing them loses
     * data. Refusing has to mean leaving the field alone rather than blanking
     * it: the plan is what prices the training fee, so a stale form or a
     * hand-crafted POST would otherwise stop somebody's instalments over a typo.
     */
    private static function validPlan(string $p): ?string
    {
        $p = trim($p);
        if ($p === '') return '';
        $names = [];
        if (class_exists('Ngv')) { foreach (Ngv::activePlans() as $pl) { if (!empty($pl['name'])) $names[] = (string) $pl['name']; } }
        return ($names === [] || in_array($p, $names, true)) ? mb_substr($p, 0, 80) : null;
    }

    /** A track name, or null meaning "leave the stored one alone" — same three
     *  states, and the same reasoning, as validPlan() above. */
    private static function validTrack(string $t): ?string
    {
        $t = trim($t);
        if ($t === '') return '';
        $names = self::trackNames();
        return ($names === [] || in_array($t, $names, true)) ? mb_substr($t, 0, 80) : null;
    }
    private static function validBooks(string $b): string
    {
        if (!preg_match('/^[01]{0,24}$/', $b)) return str_repeat('0', 24);
        return str_pad(substr($b, 0, 24), 24, '0');
    }

    /* ── plans (the programme / training fee) ────────────────────────────
     * Since 29 Oct 2026 there is one plan, "Full Programme"; the two free
     * half-year plans were retired, and a participant who registers carries the
     * programme fee as signed (NgvProgrammeFee), not a plan price. A plan still
     * matters for anybody from before. The catalogue and its prices are
     * parsed from the live public page so the dashboard and the page can never
     * quote different money — the parser lives in NgvLedger, which is also what
     * prices a charge, so there is exactly one of it. */
    public static function planNames(): array { return array_keys(NgvLedger::planCatalogue()); }
    /** Plan options for the dashboard picker: only the ones an admin has left
     *  switched on, so the picker cannot offer what `validPlan()` will refuse. */
    public static function planOptions(): array
    {
        return array_values(array_filter(NgvLedger::planCatalogue(), static fn($p) => !empty($p['enabled'])));
    }

    /**
     * The member's account: one plain figure of what is outstanding, the fee
     * lines it is made of, and the full ledger behind it.
     *
     * Read-only and non-destructive. Unlike NGG there is no earn-off here —
     * NGV's Phase 2 is a *paid* internship with weekly stipends, so writing the
     * training fee down as service is served would be paying twice. Where a fee
     * should not be collected that is a WAIVER: somebody's decision, with their
     * name and their reason on it.
     */
    public static function account(int $memberId): array
    {
        return NgvLedger::account($memberId);
    }
}
