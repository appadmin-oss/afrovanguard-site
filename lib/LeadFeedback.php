<?php
/**
 * lib/LeadFeedback.php — COI Phase 6: members give their Circle Lead confidential
 * feedback once a programme session, and a concern about a circle goes to the
 * safeguarding desk, never to the Lead (ADR 0018).
 *
 * ── THE RULES, STATED ONCE ──────────────────────────────────────────────────
 *  • WHO: an active member of a circle, about its Lead, who attended at least
 *    one Influence Session with that circle in the programme session.
 *  • WHAT: an answer (Yes / Mostly / Not yet) to each of six statements, and an
 *    optional comment for the Lead. Not a score: answers are only ever counted.
 *  • WHEN: from the member's first attended session until CLOSE_DAYS after the
 *    programme session ends. One per member, Lead and session; it can be changed
 *    until the window closes.
 *  • THE LEAD sees nothing until the window has closed, and then only totals,
 *    and only from MIN_MEMBERS or more members. Comments reach the Lead only once
 *    staff have approved them, under the same threshold, in no order, with no
 *    name or date. Below the threshold the Lead is told only that there were
 *    not enough answers. The Lead never sees who answered or who did not.
 *  • STAFF see counts and totals per Lead and the comments to moderate, never
 *    who wrote what. Any "Not yet" to "I feel safe and respected" is counted for
 *    staff at once, whatever the threshold: safety is not held back.
 *  • A CONCERN about the circle goes through the safeguarding desk with the
 *    Lead named in it, so the Lead can never read it (Safeguarding::report).
 */
declare(strict_types=1);

final class LeadFeedback
{
    public const STATEMENTS = [
        'listens'  => 'My Lead listens to me.',
        'prepared' => 'Our sessions are well run and start on time.',
        'fair'     => 'My Lead treats everyone in the circle fairly.',
        'followup' => 'My Lead follows up on my commitments and helps me keep them.',
        'safe'     => 'I feel safe and respected in this circle.',
        'growth'   => 'I am growing because of this circle.',
    ];
    public const ANSWERS = ['yes' => 'Yes', 'mostly' => 'Mostly', 'not_yet' => 'Not yet'];
    public const MIN_MEMBERS = 3;
    public const CLOSE_DAYS = 14;
    public const MAX_COMMENT = 1200;
    public const HIDE_REASONS = ['identifying' => 'It could identify who wrote it', 'abusive' => 'It is abusive', 'off_topic' => 'It is not about the Lead or the circle'];

    private static bool $ready = false;

    public static function ensure(): void
    {
        if (self::$ready) return; self::$ready = true;
        CircleSessions::ensure();
        $pdo = Database::pdo();
        Database::execSchema($pdo, "CREATE TABLE IF NOT EXISTS lead_feedback (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            lead_id INTEGER NOT NULL DEFAULT 0,
            circle_id INTEGER NOT NULL DEFAULT 0,
            member_id INTEGER NOT NULL DEFAULT 0,
            session_id VARCHAR(24) NOT NULL DEFAULT '',
            session_label VARCHAR(120) NOT NULL DEFAULT '',
            closes_on VARCHAR(10) NOT NULL DEFAULT '',
            answers_json VARCHAR(400) NOT NULL DEFAULT '',
            comment TEXT,
            comment_status VARCHAR(10) NOT NULL DEFAULT 'none',
            hide_reason VARCHAR(16) NOT NULL DEFAULT '',
            moderated_by VARCHAR(191) NOT NULL DEFAULT '',
            created_at VARCHAR(32) NOT NULL DEFAULT '',
            updated_at VARCHAR(32) NOT NULL DEFAULT ''
        )");
        foreach (['CREATE UNIQUE INDEX IF NOT EXISTS ux_leadfb_member ON lead_feedback(member_id, lead_id, session_id)',
                  'CREATE INDEX IF NOT EXISTS ix_leadfb_lead ON lead_feedback(lead_id, session_id)',
                  'CREATE INDEX IF NOT EXISTS ix_leadfb_comment ON lead_feedback(comment_status)'] as $ix) {
            try { Database::execSchema($pdo, $ix); } catch (Throwable $e) {}
        }
    }

    private static function now(?int $t = null): string { return gmdate('Y-m-d H:i:s', $t ?? time()); }

    private static function closesOn(array $s): string { return date('Y-m-d', strtotime($s['end_date'] . ' 12:00 UTC') + self::CLOSE_DAYS * 86400); }

    /** The programme session feedback is open for today: started, and not past end + CLOSE_DAYS. The latest such. */
    public static function openSession(?int $now = null): ?array
    {
        $today = ProgrammeSessions::today($now);
        $best = null;
        foreach (ProgrammeSessions::calendar()['sessions'] as $r) {
            if ($r['start_date'] > $today) continue;
            if (self::closesOn($r) < $today) continue;
            if (!$best || $r['start_date'] > $best['start_date']) $best = $r;
        }
        return $best ? ProgrammeSessions::shape($best, $today) : null;
    }

    /** Whether $uid may give feedback now, and about whom. */
    public static function eligibility(int $uid, ?int $now = null): array
    {
        self::ensure();
        $s = self::openSession($now);
        if (!$s) return ['ok' => false, 'error' => 'Feedback opens during a programme session.'];
        $place = Circles::placeOf($uid);
        if (!$place || $place['status'] !== 'active') return ['ok' => false, 'error' => 'Feedback is for members of a circle.'];
        $c = Circles::get((int) $place['circle_id']);
        if (!$c || (int) $c['lead_id'] === $uid) return ['ok' => false, 'error' => 'Feedback is for members of a circle.'];
        $st = Database::pdo()->prepare("SELECT COUNT(*) FROM mentor_sessions s JOIN mentorships m ON m.id = s.mentorship_id
            WHERE m.mentee_id = ? AND m.mentor_id = ? AND s.circle_session_id > 0 AND s.attendance = 'attended' AND s.scheduled_at BETWEEN ? AND ?");
        $st->execute([$uid, (int) $c['lead_id'], $s['start_date'] . ' 00:00:00', $s['end_date'] . ' 23:59:59']);
        if ((int) $st->fetchColumn() === 0) return ['ok' => false, 'error' => 'You can give feedback once you have been to an Influence Session this programme session.'];
        return ['ok' => true, 'lead_id' => (int) $c['lead_id'], 'circle_id' => (int) $c['id'], 'session' => $s, 'closes_on' => self::closesOn($s)];
    }

    /** The member's own feedback for the open session, to show their form filled in. */
    public static function mine(int $uid, ?int $now = null): array
    {
        $e = self::eligibility($uid, $now);
        if (empty($e['ok'])) return ['can' => false, 'reason' => (string) $e['error']];
        $st = Database::pdo()->prepare('SELECT * FROM lead_feedback WHERE member_id = ? AND lead_id = ? AND session_id = ?');
        $st->execute([$uid, $e['lead_id'], $e['session']['session_id']]);
        $r = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        return ['can' => true, 'session' => $e['session']['label'], 'closes_on' => $e['closes_on'], 'given' => (bool) $r,
                'answers' => $r ? (json_decode((string) $r['answers_json'], true) ?: []) : [], 'comment' => $r ? (string) $r['comment'] : '',
                'comment_status' => $r ? (string) $r['comment_status'] : 'none'];
    }

    /** Give or change feedback. Every statement needs an answer; the comment is optional. */
    public static function give(int $uid, array $answers, string $comment = '', ?int $now = null): array
    {
        $e = self::eligibility($uid, $now);
        if (empty($e['ok'])) return ['ok' => false, 'error' => (string) $e['error']];
        $clean = [];
        foreach (self::STATEMENTS as $k => $_) {
            $a = (string) ($answers[$k] ?? '');
            if (!isset(self::ANSWERS[$a])) return ['ok' => false, 'error' => 'Answer every statement.'];
            $clean[$k] = $a;
        }
        $comment = mb_substr(trim(str_replace("\r\n", "\n", strip_tags($comment))), 0, self::MAX_COMMENT);
        $pdo = Database::pdo();
        $sid = $e['session']['session_id'];
        $st = $pdo->prepare('SELECT * FROM lead_feedback WHERE member_id = ? AND lead_id = ? AND session_id = ?');
        $st->execute([$uid, $e['lead_id'], $sid]);
        $old = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        /* A changed comment waits for staff again; an unchanged one keeps its decision. */
        $cstatus = $comment === '' ? 'none' : (($old && (string) $old['comment'] === $comment) ? (string) $old['comment_status'] : 'pending');
        $hide = $cstatus === 'hidden' && $old ? (string) $old['hide_reason'] : '';
        $t = self::now($now);
        if ($old) {
            $pdo->prepare('UPDATE lead_feedback SET answers_json = ?, comment = ?, comment_status = ?, hide_reason = ?, updated_at = ? WHERE id = ?')
                ->execute([json_encode($clean), $comment, $cstatus, $hide, $t, (int) $old['id']]);
        } else {
            $pdo->prepare('INSERT INTO lead_feedback (lead_id, circle_id, member_id, session_id, session_label, closes_on, answers_json, comment, comment_status, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$e['lead_id'], $e['circle_id'], $uid, $sid, $e['session']['label'], $e['closes_on'], json_encode($clean), $comment, $cstatus, $t, $t]);
        }
        return ['ok' => true, 'safety_prompt' => $clean['safe'] === 'not_yet'];
    }

    /** Totals per statement over a set of rows. */
    private static function totals(array $rows): array
    {
        $out = [];
        foreach (self::STATEMENTS as $k => $label) $out[$k] = ['label' => $label, 'yes' => 0, 'mostly' => 0, 'not_yet' => 0];
        foreach ($rows as $r) {
            $a = json_decode((string) $r['answers_json'], true) ?: [];
            foreach ($out as $k => $_) if (isset(self::ANSWERS[$a[$k] ?? ''])) $out[$k][$a[$k]]++;
        }
        return $out;
    }

    /**
     * What the Lead sees, one entry per session they had feedback for. Released
     * only after the window closed, from MIN_MEMBERS or more; nothing else.
     */
    public static function forLead(int $leadId, ?int $now = null): array
    {
        self::ensure();
        $today = ProgrammeSessions::today($now);
        $st = Database::pdo()->prepare('SELECT * FROM lead_feedback WHERE lead_id = ? ORDER BY closes_on DESC, id');
        $st->execute([$leadId]);
        $by = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) $by[(string) $r['session_id']][] = $r;
        $out = [];
        foreach ($by as $sid => $rows) {
            $closes = (string) $rows[0]['closes_on'];
            $e = ['session_id' => $sid, 'session' => (string) $rows[0]['session_label'], 'closes_on' => $closes];
            if ($closes >= $today) { $out[] = $e + ['released' => false, 'why' => 'collecting']; continue; }
            if (count($rows) < self::MIN_MEMBERS) { $out[] = $e + ['released' => false, 'why' => 'too_few']; continue; }
            $comments = [];
            foreach ($rows as $r) if ($r['comment_status'] === 'approved' && trim((string) $r['comment']) !== '') $comments[] = (string) $r['comment'];
            sort($comments, SORT_STRING); /* in no order that follows who wrote first */
            $out[] = $e + ['released' => true, 'count' => count($rows), 'totals' => self::totals($rows), 'comments' => $comments];
        }
        return $out;
    }

    /* ── staff ─────────────────────────────────────────────────── */

    /** Per Lead and session: counts and, from MIN_MEMBERS, totals; safety flags always. Never who answered. */
    public static function staffBoard(): array
    {
        self::ensure();
        $rows = Database::pdo()->query('SELECT f.lead_id, f.session_id, f.session_label, f.closes_on, f.answers_json, u.name AS lead FROM lead_feedback f LEFT JOIN lms_users u ON u.id = f.lead_id ORDER BY f.closes_on DESC, f.lead_id')->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $by = [];
        foreach ($rows as $r) $by[$r['lead_id'] . '|' . $r['session_id']][] = $r;
        $leads = [];
        foreach ($by as $set) {
            $safety = 0;
            foreach ($set as $r) { $a = json_decode((string) $r['answers_json'], true) ?: []; if (($a['safe'] ?? '') === 'not_yet') $safety++; }
            $leads[] = ['lead_id' => (int) $set[0]['lead_id'], 'lead' => (string) ($set[0]['lead'] ?? ''), 'session' => (string) $set[0]['session_label'],
                        'closes_on' => (string) $set[0]['closes_on'], 'count' => count($set), 'safety_flags' => $safety,
                        'totals' => count($set) >= self::MIN_MEMBERS ? self::totals($set) : null];
        }
        $pending = [];
        $st = Database::pdo()->query("SELECT f.id, f.comment, f.session_label, u.name AS lead FROM lead_feedback f LEFT JOIN lms_users u ON u.id = f.lead_id WHERE f.comment_status = 'pending' ORDER BY f.id LIMIT 100");
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) $pending[] = ['id' => (int) $r['id'], 'lead' => (string) ($r['lead'] ?? ''), 'session' => (string) $r['session_label'], 'comment' => (string) $r['comment']];
        return ['leads' => $leads, 'pending' => $pending, 'min' => self::MIN_MEMBERS, 'hide_reasons' => self::HIDE_REASONS];
    }

    /** Staff approve a comment, or hide it with a reason. Nobody moderates feedback about themselves. */
    public static function moderate(int $id, string $decision, string $reason, string $actor, int $actorUid = 0): array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT * FROM lead_feedback WHERE id = ?'); $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r || $r['comment_status'] !== 'pending') return ['ok' => false, 'error' => 'That comment is not waiting for a decision.'];
        if ($actorUid > 0 && (int) $r['lead_id'] === $actorUid && !AdminRoles::alone($actorUid, 'people', 'Moderated feedback about themselves (' . $decision . ')', 'lead_feedback:' . $id)) return ['ok' => false, 'error' => 'Feedback about you is decided by someone else.'];
        if ($decision === 'approve') {
            Database::pdo()->prepare("UPDATE lead_feedback SET comment_status = 'approved', hide_reason = '', moderated_by = ? WHERE id = ?")->execute([mb_substr($actor, 0, 191), $id]);
        } elseif ($decision === 'hide') {
            if (!isset(self::HIDE_REASONS[$reason])) return ['ok' => false, 'error' => 'Choose why it is hidden.'];
            Database::pdo()->prepare("UPDATE lead_feedback SET comment_status = 'hidden', hide_reason = ?, moderated_by = ? WHERE id = ?")->execute([$reason, mb_substr($actor, 0, 191), $id]);
        } else {
            return ['ok' => false, 'error' => 'Approve or hide it.'];
        }
        return ['ok' => true];
    }

    /* ── concerns ──────────────────────────────────────────────── */

    /**
     * A concern from a circle member goes to the safeguarding desk with their
     * Lead named in it, whatever it is about, so the Lead can never read it.
     */
    public static function concern(int $uid, array $in): array
    {
        self::ensure();
        $place = Circles::placeOf($uid);
        if (!$place || $place['status'] !== 'active' || (int) $place['mentorship_id'] <= 0) return ['ok' => false, 'error' => 'Use the safeguarding page to tell us about this.'];
        return Safeguarding::report([
            'category' => (string) ($in['category'] ?? ''), 'facts' => (string) ($in['facts'] ?? ''),
            'named' => (string) ($in['named'] ?? ''), 'anonymous' => !empty($in['anonymous']),
            'contact' => (string) ($in['contact'] ?? ''), 'mentorship_id' => (int) $place['mentorship_id'],
        ], $uid, 'circle');
    }
}
