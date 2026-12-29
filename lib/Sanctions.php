<?php
/**
 * lib/Sanctions.php — due process for every sanction that is not a mentor's
 * fine or deduction (docs/enforcement.md, phase 2).
 *
 * Conduct (lib/Conduct.php) already gives a mentor's fine notice, an answer, a
 * decider who is neither proposer nor subject, and one appeal. Everything else
 * was one person's word: a Quest demotion, suspension or fine accepted from a
 * suggestion; an integrity finding; an NGV withdrawal or probation; an account
 * suspension; a fine the gate or the desk posted. Constitution Art. XVII §6
 * promises notice, a reply, impartial consideration and an appeal for all of
 * them. This is that, once, for every kind.
 *
 * THE LIFE OF A CASE
 *   propose   somebody asks for a sanction, with evidence. The member is told
 *             at once and has at least NOTICE_DAYS_MIN days (quest.notice_days,
 *             never less) to accept it or give their side.
 *   decide    a member of the compliance committee or a superadmin confirms or
 *             rejects it. Never the proposer, never the subject, and never
 *             somebody upstream of it (who proposed or approved the deduction
 *             that raised a demotion). Confirming waits for the answer or the
 *             notice; rejecting needs a reason and may happen at any time. The
 *             case is claimed atomically; if its effect cannot be applied, the
 *             claim is released.
 *   appeal    once, within quest.appeal_days (at least APPEAL_DAYS_MIN), on
 *             written grounds. Appeals cannot be switched off here: the
 *             constitution does not make them optional.
 *   hear      somebody who had no part in it — not the subject, the proposer,
 *             the decider, or anybody upstream — upholds it, overturns it (its
 *             effect is undone) or reduces it (a fine).
 *   sweep     a case nobody has decided DECIDE_DAYS after its notice ended is
 *             escalated to every superadmin, once, and stays open.
 *
 * AN INTERIM MEASURE
 *   An account suspension may be needed at once, for safety. It takes effect
 *   when proposed (interim = 1) and the case decides whether it stands; if it
 *   is rejected or overturned the account is reactivated. A finding likewise
 *   holds a promotion while it is decided; it is not a penalty in itself.
 *
 * A FINE ALREADY POSTED
 *   A fine from the gate or the desk is posted by the rules, not proposed. The
 *   member may ask for it to be reviewed (review()): that is its appeal, heard
 *   by somebody who did not post it. While it is open the fine neither blocks
 *   the gate nor comes out of NGG pay (Conduct::hasOpenAppeal reads this too).
 */
declare(strict_types=1);

final class Sanctions
{
    public const KINDS = [
        'demotion'           => 'Move down one level',
        'suspension'         => 'Quest suspension for a week',
        'ladder_fine'        => 'Quest fine',
        'finding'            => 'Integrity finding',
        'withdrawal'         => 'Withdrawal from NGV',
        'probation'          => 'Gate probation',
        'account_suspension' => 'Account suspension',
        'cert_revocation'    => 'Certificate revoked',
        'fine_review'        => 'Review of a fine',
    ];
    /** Kinds whose effect costs money, and so may be reduced on appeal. */
    public const MONEY = ['ladder_fine', 'fine_review'];
    public const STATUSES = ['proposed' => 'Waiting for a decision', 'confirmed' => 'Confirmed', 'rejected' => 'Rejected', 'withdrawn' => 'Withdrawn'];
    public const APPEAL_OUTCOMES = ['upheld' => 'Upheld', 'overturned' => 'Overturned', 'reduced' => 'Reduced'];

    public const NOTICE_DAYS_MIN = 1;    // Art. XVII §6: notice is not optional
    public const APPEAL_DAYS_MIN = 7;
    public const DECIDE_DAYS = 3;        // after the notice, before an undecided case is escalated
    public const EVIDENCE_MIN = 30;
    public const GROUNDS_MIN = 20;

    private static bool $ready = false;
    /** Tests move the clock. */
    public static ?int $nowForTests = null;

    public static function ensure(): void
    {
        if (self::$ready) return;
        self::$ready = true;
        $db = Database::pdo();
        Database::execSchema($db, "CREATE TABLE IF NOT EXISTS av_sanctions (
            id            INTEGER PRIMARY KEY AUTOINCREMENT,
            kind          VARCHAR(20) NOT NULL,
            subject_id    INTEGER NOT NULL,
            proposed_by   INTEGER NOT NULL DEFAULT 0,
            source        VARCHAR(80) NOT NULL DEFAULT '',
            excluded      VARCHAR(200) NOT NULL DEFAULT '',
            payload       TEXT,
            evidence      TEXT NOT NULL,
            interim       INTEGER NOT NULL DEFAULT 0,
            status        VARCHAR(12) NOT NULL DEFAULT 'proposed',
            notice_until  VARCHAR(32) NOT NULL DEFAULT '',
            answer        VARCHAR(12) NOT NULL DEFAULT '',
            answer_note   TEXT,
            answered_at   VARCHAR(32) NOT NULL DEFAULT '',
            decided_by    INTEGER NOT NULL DEFAULT 0,
            decided_at    VARCHAR(32) NOT NULL DEFAULT '',
            decision_note TEXT,
            effect        VARCHAR(120) NOT NULL DEFAULT '',
            escalated_at  VARCHAR(32) NOT NULL DEFAULT '',
            appeal_status VARCHAR(12) NOT NULL DEFAULT '',
            appeal_grounds TEXT,
            appealed_at   VARCHAR(32) NOT NULL DEFAULT '',
            heard_by      INTEGER NOT NULL DEFAULT 0,
            heard_at      VARCHAR(32) NOT NULL DEFAULT '',
            hearing_note  TEXT,
            created_at    VARCHAR(32) NOT NULL DEFAULT ''
        )");
        Database::ensureIndex($db, 'idx_sanction_subject', 'av_sanctions', 'subject_id, status');
        Database::ensureIndex($db, 'idx_sanction_status', 'av_sanctions', 'status, created_at');
        Database::ensureIndex($db, 'idx_sanction_source', 'av_sanctions', 'source');
        /* A suspended account cannot sign in, so the case reaches them by a
           link instead (case.php). Only the hash of its token is kept. */
        if (!Database::columnExists('av_sanctions', 'link_hash')) {
            try { $db->exec("ALTER TABLE av_sanctions ADD COLUMN link_hash VARCHAR(64) NOT NULL DEFAULT ''"); }
            catch (Throwable $e) { if (!Database::isBenignSchemaError($e)) throw $e; }
        }
    }

    /**
     * A link to one case that works without signing in: for a member whose
     * account is suspended, who could otherwise neither answer the case that
     * suspended them nor appeal it (Art. XVII §6). Each new link replaces the
     * last. It reads and answers that one case and nothing else.
     */
    public static function caseLink(int $id): string
    {
        self::ensure();
        [$url, $hash] = self::freshLink($id);
        self::keepLink($id, $hash);
        return $url;
    }

    /** A new link and the hash that makes it work, not yet stored. */
    private static function freshLink(int $id): array
    {
        $token = bin2hex(random_bytes(20));
        return ['/case.php?c=' . $id . '&t=' . $token, hash('sha256', $token)];
    }

    /** Make a link the live one; the one before stops working. */
    private static function keepLink(int $id, string $hash): void
    {
        self::ensure();
        Database::pdo()->prepare('UPDATE av_sanctions SET link_hash = ? WHERE id = ?')->execute([$hash, $id]);
    }

    /** The case a link opens, while there is still something to do on it; else null. */
    public static function byLink(int $id, string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{40}$/', $token)) return null;
        $c = self::get($id);
        if (!$c || (string) ($c['link_hash'] ?? '') === '' || !hash_equals((string) $c['link_hash'], hash('sha256', $token))) return null;
        $live = $c['status'] === 'proposed' || self::appealOpenUntil($c) !== '' || (string) $c['appeal_status'] === 'open';
        return $live ? $c : null;
    }

    /** Whether the member can sign in to answer on their portal. */
    private static function canSignIn(int $uid): bool
    {
        try {
            $st = Database::pdo()->prepare('SELECT status FROM lms_users WHERE id = ?');
            $st->execute([$uid]);
            return (string) $st->fetchColumn() === 'active';
        } catch (Throwable $e) { return true; }
    }

    private static function t(): int { return self::$nowForTests ?? time(); }
    private static function now(): string { return gmdate('Y-m-d H:i:s', self::t()); }
    public static function noticeDays(): int { return max(self::NOTICE_DAYS_MIN, AvRules::int('quest.notice_days')); }
    public static function appealDays(): int { return max(self::APPEAL_DAYS_MIN, AvRules::int('quest.appeal_days')); }

    /* ── Reading ──────────────────────────────────────────────────────── */

    public static function get(int $id): ?array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT * FROM av_sanctions WHERE id = ?');
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) return null;
        $r['payload'] = json_decode((string) ($r['payload'] ?? ''), true) ?: [];
        return $r;
    }

    /** The open case raised from a source, if any (a source is raised once while open). */
    public static function bySource(string $source): ?array
    {
        self::ensure();
        $st = Database::pdo()->prepare("SELECT id FROM av_sanctions WHERE source = ? ORDER BY id DESC LIMIT 1");
        $st->execute([$source]);
        $id = (int) $st->fetchColumn();
        return $id > 0 ? self::get($id) : null;
    }

    /** @return array<int,array> for the desk: 'proposed', 'appeals', 'decided' or 'all' */
    public static function queue(string $which = 'proposed', int $limit = 200): array
    {
        self::ensure();
        $where = match ($which) {
            'proposed' => "s.status = 'proposed'",
            'appeals'  => "s.appeal_status = 'open'",
            'decided'  => "s.status IN ('confirmed','rejected','withdrawn')",
            default    => '1=1',
        };
        $sql = "SELECT s.*, u.name AS subject_name, p.name AS proposer_name, d.name AS decider_name
                FROM av_sanctions s
                LEFT JOIN lms_users u ON u.id = s.subject_id
                LEFT JOIN lms_users p ON p.id = s.proposed_by
                LEFT JOIN lms_users d ON d.id = s.decided_by
                WHERE {$where} ORDER BY s.id " . ($which === 'decided' ? 'DESC' : 'ASC') . ' LIMIT ' . max(1, min(1000, $limit));
        $rows = Database::pdo()->query($sql)->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($rows as &$r) $r['payload'] = json_decode((string) ($r['payload'] ?? ''), true) ?: [];
        return $rows;
    }

    /** One member's cases, newest first. */
    public static function forMember(int $memberId): array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT * FROM av_sanctions WHERE subject_id = ? ORDER BY id DESC LIMIT 100');
        $st->execute([$memberId]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($rows as &$r) $r['payload'] = json_decode((string) ($r['payload'] ?? ''), true) ?: [];
        return $rows;
    }

    public static function hasOpenAppeal(int $memberId): bool
    {
        self::ensure();
        /* A fine review holds only the fine under review (underReview), never every consequence. */
        $st = Database::pdo()->prepare("SELECT 1 FROM av_sanctions WHERE subject_id = ? AND appeal_status = 'open' AND kind <> 'fine_review'");
        $st->execute([$memberId]);
        return (bool) $st->fetchColumn();
    }

    /** Naira of this member's fines that are waiting for their review to be heard: nothing is enforced on them until then. */
    /** The charges of this member's fines whose review is waiting to be heard. @return int[] */
    public static function reviewedCharges(int $memberId): array
    {
        if ($memberId <= 0) return [];
        self::ensure();
        $st = Database::pdo()->prepare("SELECT payload FROM av_sanctions WHERE subject_id = ? AND kind = 'fine_review' AND appeal_status = 'open'");
        $st->execute([$memberId]);
        $ids = [];
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $p) { $id = (int) ((json_decode((string) $p, true) ?: [])['charge_id'] ?? 0); if ($id > 0) $ids[] = $id; }
        return $ids;
    }

    public static function underReview(int $memberId): int
    {
        if ($memberId <= 0) return 0;
        self::ensure();
        $st = Database::pdo()->prepare("SELECT payload FROM av_sanctions WHERE subject_id = ? AND kind = 'fine_review' AND appeal_status = 'open'");
        $st->execute([$memberId]);
        $n = 0;
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $p) $n += max(0, (int) ((json_decode((string) $p, true) ?: [])['amount'] ?? 0));
        return $n;
    }

    /**
     * What this member's fines come to that can still be asked to be reviewed
     * and have not been: inside the review window, not decided in a case. Not
     * to be taken from pay yet — taking it first would make the review moot.
     */
    public static function stillReviewable(int $memberId): int
    {
        if ($memberId <= 0 || !class_exists('NgvLedger')) return 0;
        self::ensure();
        $cut = self::t() - self::appealDays() * 86400;
        $n = 0;
        foreach (NgvLedger::charges($memberId) as $ch) {
            if ((string) $ch['kind'] !== 'fine') continue;   // the fines line is what pay settles
            $at = strtotime(str_replace('T', ' ', substr((string) ($ch['created_at'] ?? ''), 0, 19)) . ' UTC');
            if ($at === false || $at < $cut) continue;
            if (self::bySource('charge:' . (int) $ch['id']) || self::caseFine((int) $ch['id'])) continue;
            $n += (int) $ch['amount'];
        }
        return $n;
    }

    public static function noticeOver(array $c): bool
    {
        return (string) $c['answer'] !== '' || ((string) $c['notice_until'] !== '' && strtotime((string) $c['notice_until'] . ' UTC') <= self::t());
    }

    /** The last day an appeal may be lodged, or '' when none may. */
    public static function appealOpenUntil(array $c): string
    {
        if ((string) $c['status'] !== 'confirmed' || (string) $c['appeal_status'] !== '' || (string) $c['decided_at'] === '') return '';
        $until = strtotime((string) $c['decided_at'] . ' UTC +' . self::appealDays() . ' days');
        return $until !== false && $until > self::t() ? gmdate('Y-m-d', $until) : '';
    }

    public static function label(array $c): string
    {
        $p = $c['payload'] ?? [];
        $what = self::KINDS[(string) $c['kind']] ?? (string) $c['kind'];
        if (in_array((string) $c['kind'], self::MONEY, true) && !empty($p['amount'])) $what .= ' of ₦' . number_format((int) $p['amount']);
        if ((string) $c['kind'] === 'demotion' && !empty($p['to'])) $what .= ' (to ' . (class_exists('Levels') ? Levels::labelOf((string) $p['to']) : (string) $p['to']) . ')';
        return $what;
    }

    /* ── Who ──────────────────────────────────────────────────────────── */

    public static function canDecide(?array $by): bool { return class_exists('Conduct') && Conduct::canDecide($by); }

    /**
     * Why this person may not decide or hear this case, or '' when they may. The only Super
     * Admin has nobody else to hand it to, so nothing bars them (ADR 0153); deciding records
     * that they did it alone (see decide() and hear()).
     */
    public static function conflict(array $c, int $uid, bool $hearing = false): string
    {
        return AdminRoles::solo($uid) ? '' : self::conflictOf($c, $uid, $hearing);
    }

    private static function conflictOf(array $c, int $uid, bool $hearing): string
    {
        if ($uid === (int) $c['subject_id']) return 'This is about you, so somebody else must decide it.';
        if ($uid === (int) $c['proposed_by']) return 'You proposed this, so somebody else must decide it.';
        if (in_array($uid, self::excludedIds($c), true)) return 'You had a part in what raised this, so somebody else must decide it.';
        if ($hearing && $uid === (int) $c['decided_by']) return 'You decided this case, so somebody else hears the appeal.';
        return '';
    }

    private static function excludedIds(array $c): array
    {
        return array_values(array_filter(array_map('intval', explode(',', (string) $c['excluded']))));
    }

    /* ── The life of a case ───────────────────────────────────────────── */

    /**
     * Ask for a sanction. $by may be staff (an NGV admin, a committee member);
     * deciding is the committee's. Raised once per source while it is open.
     *
     * @param array $opt payload, source, excluded (int[]), interim (bool)
     */
    public static function propose(string $kind, int $subjectId, string $evidence, int $by, array $opt = []): array
    {
        self::ensure();
        if (!isset(self::KINDS[$kind]) || $kind === 'fine_review') return ['ok' => false, 'error' => 'Unknown kind of sanction.'];
        if ($subjectId <= 0) return ['ok' => false, 'error' => 'No such member.'];
        if ($by > 0 && $by === $subjectId && !AdminRoles::alone($by, 'quest', 'Raised a ' . $kind . ' case about themselves', 'member#' . $subjectId)) return ['ok' => false, 'code' => 'own_record', 'error' => 'This is about you, so somebody else must raise it.'];
        $evidence = trim($evidence);
        if (mb_strlen($evidence) < self::EVIDENCE_MIN) return ['ok' => false, 'error' => 'Write what was seen — what, when, and how it is known (at least ' . self::EVIDENCE_MIN . ' characters).'];
        $source = (string) ($opt['source'] ?? '');
        if ($source !== '' && ($was = self::bySource($source)) && $was['status'] === 'proposed') {
            return ['ok' => true, 'id' => (int) $was['id'], 'already' => true];
        }
        $excluded = implode(',', array_unique(array_filter(array_map('intval', (array) ($opt['excluded'] ?? [])))));
        $interim = !empty($opt['interim']) ? 1 : 0;
        $notice = gmdate('Y-m-d H:i:s', self::t() + self::noticeDays() * 86400);
        Database::pdo()->prepare('INSERT INTO av_sanctions (kind, subject_id, proposed_by, source, excluded, payload, evidence, interim, status, notice_until, created_at)
                                  VALUES (?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$kind, $subjectId, max(0, $by), mb_substr($source, 0, 80), $excluded, json_encode((array) ($opt['payload'] ?? [])),
                       mb_substr($evidence, 0, 8000), $interim, 'proposed', $notice, self::now()]);
        $id = (int) Database::pdo()->lastInsertId();
        /* Somebody who reported a safeguarding concern in the last 90 days: the
           lead checks this is not retaliation before it is decided. The desk
           is told only that the lead has been asked (lib/Safeguarding.php). */
        if (class_exists('Safeguarding') && Safeguarding::protectedUntil($subjectId) !== '') {
            $pl = (array) ($opt['payload'] ?? []); $pl['retaliation_check'] = 1;
            Database::pdo()->prepare('UPDATE av_sanctions SET payload = ? WHERE id = ?')->execute([json_encode($pl), $id]);
            Safeguarding::flagRetaliation($subjectId, $id, self::KINDS[$kind], max(0, $by));
        }
        $c = self::get($id);
        self::audit('propose', $c, $evidence, $by);
        self::tell($c, 'Something has been raised about you: ' . self::label($c),
            'Read what was seen and answer it by ' . substr($notice, 0, 10) . '. You can accept it or give your side; nobody may confirm it before you answer or that day passes. '
            . ($interim ? 'It takes effect now while it is decided, and is undone if it is not confirmed.' : 'Nothing happens to you unless somebody else confirms it.'));
        if (class_exists('Notifications')) self::tellDeciders($c);
        return ['ok' => true, 'id' => $id];
    }

    /** The member answers: accept, or contest with their side. */
    public static function respond(int $uid, int $id, string $answer, string $note): array
    {
        $c = self::get($id);
        if (!$c || (int) $c['subject_id'] !== $uid) return ['ok' => false, 'error' => 'That is not yours to answer.'];
        if ($c['status'] !== 'proposed') return ['ok' => false, 'error' => 'This has already been decided.'];
        if ((string) $c['answer'] !== '') return ['ok' => false, 'error' => 'You have already answered.'];
        if (!in_array($answer, ['accepted', 'contested'], true)) return ['ok' => false, 'error' => 'Accept it, or give your side.'];
        $note = trim($note);
        if ($answer === 'contested' && mb_strlen($note) < 10) return ['ok' => false, 'error' => 'Give your side — what happened, as you see it.'];
        $st = Database::pdo()->prepare("UPDATE av_sanctions SET answer = ?, answer_note = ?, answered_at = ? WHERE id = ? AND answer = '' AND status = 'proposed'");
        $st->execute([$answer, mb_substr($note, 0, 4000), self::now(), $id]);
        if ($st->rowCount() !== 1) return ['ok' => false, 'error' => 'This has already been answered or decided.'];
        self::audit('respond', $c, $answer, $uid);
        return ['ok' => true];
    }

    /** The proposer takes it back before it is decided. An interim effect is undone. */
    public static function withdraw(int $id, int $by, string $why): array
    {
        $c = self::get($id);
        if (!$c) return ['ok' => false, 'error' => 'No such case.'];
        if ((int) $c['proposed_by'] !== $by) return ['ok' => false, 'error' => 'Only whoever raised it can withdraw it.'];
        if (mb_strlen(trim($why)) < 5) return ['ok' => false, 'error' => 'Say why it is withdrawn.'];
        return self::close($c, 'withdrawn', trim($why), $by);
    }

    /** The source behind a case is gone (a deduction overturned, a register corrected): close it. */
    public static function cancelFromSource(string $source, string $why): void
    {
        $c = self::bySource($source);
        if (!$c) return;
        if ($c['status'] === 'proposed') { self::close($c, 'withdrawn', $why, 0); return; }
        if ($c['status'] === 'confirmed' && !in_array((string) $c['appeal_status'], ['overturned'], true)) {
            self::undo($c, 0);
            Database::pdo()->prepare("UPDATE av_sanctions SET appeal_status = 'overturned', heard_at = ?, hearing_note = ? WHERE id = ?")
                ->execute([self::now(), mb_substr($why, 0, 2000), (int) $c['id']]);
            self::audit('cancelled', $c, $why, 0);
            self::tell($c, 'A decision about you has been cancelled: ' . self::label($c), $why);
        }
    }

    private static function close(array $c, string $status, string $why, int $by): array
    {
        $st = Database::pdo()->prepare("UPDATE av_sanctions SET status = ?, decided_by = ?, decided_at = ?, decision_note = ? WHERE id = ? AND status = 'proposed'");
        $st->execute([$status, max(0, $by), self::now(), mb_substr($why, 0, 4000), (int) $c['id']]);
        if ($st->rowCount() !== 1) return ['ok' => false, 'error' => 'This has already been decided.'];
        if ((int) $c['interim'] === 1) self::undo($c, $by);
        self::audit($status, $c, $why, $by);
        self::tell($c, ($status === 'rejected' ? 'Not confirmed: ' : 'Withdrawn: ') . self::label($c), $why . ((int) $c['interim'] === 1 ? ' What took effect while it was decided has been undone.' : ''));
        return ['ok' => true];
    }

    /** Confirm or reject. */
    public static function decide(int $id, array $by, string $how, string $note): array
    {
        $c = self::get($id);
        if (!$c) return ['ok' => false, 'error' => 'No such case.'];
        if (!self::canDecide($by)) return ['ok' => false, 'error' => 'Only the compliance committee or a superadmin decides these.'];
        $uid = (int) $by['id'];
        if (($no = self::conflictOf($c, $uid, false)) && !AdminRoles::alone($uid, 'quest', 'Decided a sanction case despite: ' . $no, 'case#' . $id)) return ['ok' => false, 'code' => 'conflict', 'error' => $no];
        if ($c['status'] !== 'proposed') return ['ok' => false, 'error' => 'This has already been decided.'];
        $note = trim($note);
        if ($how === 'reject') {
            if (mb_strlen($note) < 5) return ['ok' => false, 'error' => 'Say why it is not confirmed — the member reads it.'];
            return self::close($c, 'rejected', $note, $uid);
        }
        if ($how !== 'confirm') return ['ok' => false, 'error' => 'Confirm it or reject it.'];
        if (!self::noticeOver($c)) return ['ok' => false, 'code' => 'notice', 'error' => 'The member has until ' . substr((string) $c['notice_until'], 0, 10) . ' to answer. It may be rejected now, but not confirmed.'];
        if ($hold = self::heldBy($c)) return ['ok' => false, 'code' => 'held', 'error' => $hold];
        /* Claim it, then apply; release the claim if the effect cannot be. */
        $pdo = Database::pdo();
        $st = $pdo->prepare("UPDATE av_sanctions SET status = 'confirmed', decided_by = ?, decided_at = ?, decision_note = ? WHERE id = ? AND status = 'proposed'");
        $st->execute([$uid, self::now(), mb_substr($note, 0, 4000), $id]);
        if ($st->rowCount() !== 1) return ['ok' => false, 'error' => 'Somebody else decided this a moment ago.'];
        $c['decided_by'] = $uid;
        $r = (int) $c['interim'] === 1 ? ['ok' => true, 'effect' => (string) $c['effect']] : self::apply($c, $uid);
        if (empty($r['ok'])) {
            $pdo->prepare("UPDATE av_sanctions SET status = 'proposed', decided_by = 0, decided_at = '', decision_note = NULL WHERE id = ?")->execute([$id]);
            return ['ok' => false, 'error' => (string) ($r['error'] ?? 'It could not be applied.')];
        }
        $pdo->prepare('UPDATE av_sanctions SET effect = ? WHERE id = ?')->execute([mb_substr((string) ($r['effect'] ?? ''), 0, 120), $id]);
        self::audit('confirm', $c, $note, $uid);
        $c = self::get($id);
        self::tell($c, 'Confirmed: ' . self::label($c),
            ($note !== '' ? $note . ' ' : '') . 'You may appeal once, until ' . self::appealOpenUntil($c) . ', to somebody who had no part in it.');
        return ['ok' => true, 'effect' => (string) ($r['effect'] ?? '')];
    }

    /** Something that must be settled first (a demotion waits on the deduction behind it). */
    private static function heldBy(array $c): string
    {
        $src = (string) ($c['payload']['upstream'] ?? '');
        if (str_starts_with($src, 'deduction:') && class_exists('Conduct')) {
            $case = Conduct::find((int) substr($src, 10));
            if ($case) {
                $ap = Conduct::appealOf((int) $case['id']);
                if ($ap && (string) $ap['status'] === 'open') return 'The deduction behind this is under appeal. It waits for the hearing.';
                if (!$ap && Conduct::appealOpenUntil($case) !== '') return 'The member may still appeal the deduction behind this, until ' . Conduct::appealOpenUntil($case) . '. It waits until then.';
            }
        }
        return '';
    }

    /** The member appeals a confirmed case: once, in time, on grounds. */
    public static function appeal(int $uid, int $id, string $grounds): array
    {
        $c = self::get($id);
        if (!$c || (int) $c['subject_id'] !== $uid) return ['ok' => false, 'error' => 'That is not yours to appeal.'];
        if (self::appealOpenUntil($c) === '') return ['ok' => false, 'error' => 'This can no longer be appealed.'];
        $grounds = trim($grounds);
        if (mb_strlen($grounds) < self::GROUNDS_MIN) return ['ok' => false, 'error' => 'Write your grounds — why the decision was wrong.'];
        $st = Database::pdo()->prepare("UPDATE av_sanctions SET appeal_status = 'open', appeal_grounds = ?, appealed_at = ? WHERE id = ? AND appeal_status = ''");
        $st->execute([mb_substr($grounds, 0, 4000), self::now(), $id]);
        if ($st->rowCount() !== 1) return ['ok' => false, 'error' => 'You have already appealed.'];
        self::audit('appeal', $c, $grounds, $uid);
        return ['ok' => true];
    }

    /**
     * A member asks for a fine the gate or the desk posted to be reviewed. It is
     * that fine's appeal: heard by somebody who did not post it.
     */
    public static function review(int $uid, int $chargeId, string $grounds): array
    {
        self::ensure();
        $f = null;
        if (class_exists('NgvDb') && $chargeId > 0) {
            /* A fine, or an adjustment staff posted by hand: both add to what they owe on somebody's say-so. */
            $st = NgvDb::pdo()->prepare("SELECT * FROM ngv_charges WHERE id = ? AND (kind = 'fine' OR (kind = 'adjustment' AND source = 'staff'))");
            $st->execute([$chargeId]);
            $f = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        }
        if (!$f) return ['ok' => false, 'error' => 'No such fine.'];
        if ((int) $f['member_id'] !== $uid) return ['ok' => false, 'error' => 'That is not your fine.'];
        if ((int) ($f['voided'] ?? 0) === 1) return ['ok' => false, 'error' => 'That fine has been voided already.'];
        if (self::bySource('charge:' . $chargeId)) return ['ok' => false, 'error' => 'You have already asked for this fine to be reviewed.'];
        /* A fine that came out of a case was already open to appeal there: one appeal, not two. */
        if (self::caseFine($chargeId)) return ['ok' => false, 'error' => 'This fine was decided in a case. Appeal it there.'];
        $at = strtotime(str_replace('T', ' ', substr((string) ($f['created_at'] ?? ''), 0, 19)) . ' UTC');
        if ($at !== false && $at + self::appealDays() * 86400 < self::t()) {
            return ['ok' => false, 'error' => 'A fine can be reviewed for ' . self::appealDays() . ' days after it is posted. That time has passed.'];
        }
        $grounds = trim($grounds);
        if (mb_strlen($grounds) < self::GROUNDS_MIN) return ['ok' => false, 'error' => 'Write why the fine is wrong.'];
        $by = (int) ($f['created_by'] ?? 0);
        Database::pdo()->prepare('INSERT INTO av_sanctions (kind, subject_id, proposed_by, source, excluded, payload, evidence, status, decided_at, effect,
                                  appeal_status, appeal_grounds, appealed_at, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute(['fine_review', $uid, $by, 'charge:' . $chargeId, (string) $by,
                       json_encode(['charge_id' => $chargeId, 'amount' => (int) $f['amount'], 'line' => (string) $f['kind']]),
                       mb_substr(trim((string) ($f['note'] ?? '') ?: (string) ($f['reason'] ?? 'Fine')), 0, 8000),
                       'confirmed', (string) ($f['created_at'] ?? self::now()), 'ngv_charge:' . $chargeId,
                       'open', mb_substr($grounds, 0, 4000), self::now(), self::now()]);
        $mine = (int) Database::pdo()->lastInsertId();
        /* Two requests at once both pass the check above; the first one stands. */
        $st = Database::pdo()->prepare("SELECT MIN(id) FROM av_sanctions WHERE kind = 'fine_review' AND source = ?");
        $st->execute(['charge:' . $chargeId]);
        if ((int) $st->fetchColumn() !== $mine) {
            Database::pdo()->prepare('DELETE FROM av_sanctions WHERE id = ?')->execute([$mine]);
            return ['ok' => false, 'error' => 'You have already asked for this fine to be reviewed.'];
        }
        $c = self::get($mine);
        self::audit('review', $c, $grounds, $uid);
        /* Until now a review sat on the Quest desk until Monday's digest. Tell the deciders now,
           and the NGV mailboxes (StaffContacts), so a vanguard who asked hears back in days, not weeks. */
        self::tellDeciders($c);
        self::mailReview($c, 'asks for a fine to be reviewed', $grounds);
        return ['ok' => true, 'id' => (int) $c['id']];
    }

    /** Whether a fine was issued by a sanction or a Quest conduct case, or reissued after a review: each already had its appeal. */
    public static function caseFine(int $chargeId): bool
    {
        $effect = 'ngv_charge:' . $chargeId;
        $st = Database::pdo()->prepare("SELECT 1 FROM av_sanctions WHERE effect = ? OR effect LIKE ?");
        $st->execute([$effect, '% ' . $effect]);
        if ($st->fetchColumn()) return true;
        if (!class_exists('Conduct')) return false;
        try {
            Conduct::ensure();
            $st = Database::pdo()->prepare('SELECT 1 FROM conduct_cases WHERE outcome = ? OR outcome LIKE ?');
            $st->execute([$effect, '% ' . $effect]);
            if ($st->fetchColumn()) return true;
            $st = Database::pdo()->prepare('SELECT 1 FROM conduct_appeals WHERE outcome LIKE ?');
            $st->execute(['% ' . $effect]);
            return (bool) $st->fetchColumn();
        } catch (Throwable $e) {
            return false;
        }
    }

    /** Hear an appeal: uphold, overturn (undo) or reduce (a fine). */
    public static function hear(int $id, array $by, string $outcome, string $note, int $reducedTo = 0): array
    {
        $c = self::get($id);
        if (!$c) return ['ok' => false, 'error' => 'No such case.'];
        if (!self::canDecide($by)) return ['ok' => false, 'error' => 'Only the compliance committee or a superadmin hears appeals.'];
        $uid = (int) $by['id'];
        if (($no = self::conflictOf($c, $uid, true)) && !AdminRoles::alone($uid, 'quest', 'Heard a sanction appeal despite: ' . $no, 'case#' . $id)) return ['ok' => false, 'code' => 'conflict', 'error' => $no];
        if ((string) $c['appeal_status'] !== 'open') return ['ok' => false, 'error' => 'There is no open appeal on this.'];
        if (!isset(self::APPEAL_OUTCOMES[$outcome])) return ['ok' => false, 'error' => 'Uphold, overturn or reduce.'];
        $note = trim($note);
        if (mb_strlen($note) < 5) return ['ok' => false, 'error' => 'Give the reason — the member reads it.'];
        $was = (int) ($c['payload']['amount'] ?? 0);
        if ($outcome === 'reduced' && (string) ($c['payload']['line'] ?? '') === 'adjustment') {
            return ['ok' => false, 'error' => 'An adjustment is upheld or cancelled; post a new one if a smaller figure is right.'];
        }
        if ($outcome === 'reduced' && (!in_array((string) $c['kind'], self::MONEY, true) || $reducedTo <= 0 || $reducedTo >= $was)) {
            return ['ok' => false, 'error' => 'Only a fine can be reduced, and only to less than it was.'];
        }
        $st = Database::pdo()->prepare("UPDATE av_sanctions SET appeal_status = ?, heard_by = ?, heard_at = ?, hearing_note = ? WHERE id = ? AND appeal_status = 'open'");
        $st->execute([$outcome, $uid, self::now(), mb_substr($note, 0, 4000), $id]);
        if ($st->rowCount() !== 1) return ['ok' => false, 'error' => 'Somebody else heard this a moment ago.'];
        if ($outcome === 'overturned') self::undo($c, $uid);
        if ($outcome === 'reduced') {
            self::undo($c, $uid);
            $c['payload']['amount'] = $reducedTo;
            $r = self::postFine($c, $reducedTo, 'Reduced on appeal from ₦' . number_format($was) . ': ' . $note, $uid);
            Database::pdo()->prepare('UPDATE av_sanctions SET payload = ?, effect = ? WHERE id = ?')
                ->execute([json_encode($c['payload']), (string) ($r['effect'] ?? ''), $id]);
        }
        self::audit('appeal_' . $outcome, $c, $note, $uid);
        $verdict = ['upheld' => 'Your appeal was not successful', 'overturned' => 'Your appeal succeeded — it is cancelled', 'reduced' => 'Your appeal reduced it to ₦' . number_format($reducedTo)][$outcome];
        self::tell($c, $verdict . ': ' . self::label($c), $note);
        return ['ok' => true];
    }

    /** Escalate cases nobody has decided. Once a day from tasks/cron.php. */
    /** Days a fine review may wait before it is escalated to the NGV mailboxes (AV_NGV_REVIEW_ESCALATE_DAYS, default 3). */
    public static function reviewEscalateDays(): int
    {
        $d = (int) (Config::get('AV_NGV_REVIEW_ESCALATE_DAYS', '') ?: 3);
        return max(1, min(30, $d));
    }

    private static function mailReview(?array $c, string $what, string $grounds = ''): void
    {
        if (!$c || !class_exists('StaffContacts')) return;
        $who = 'Member #' . (int) $c['subject_id'];
        try { $st = Database::pdo()->prepare('SELECT name FROM lms_users WHERE id = ?'); $st->execute([(int) $c['subject_id']]); $who = (string) ($st->fetchColumn() ?: $who); } catch (Throwable $e) {}
        $amt = (int) ((($c['payload'] ?? [])['amount'] ?? 0));
        $esc = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $paras = [$esc($who . ' ' . $what . ($amt > 0 ? ' (₦' . number_format($amt) . ').' : '.'))];
        if ($grounds !== '') $paras[] = '<span style="display:block;border-left:3px solid #F3B416;padding:6px 12px;white-space:pre-line">' . $esc(mb_substr($grounds, 0, 1500)) . '</span>';
        $paras[] = $esc('It is decided on the Quest desk. While it is open, the fine is not collected and the gate does not block them for it.');
        StaffContacts::mailNgv('NGV fine review: ' . $who, $paras, '/coi/compliance/?s=sanctions#sanctions', 'Open the Quest desk');
    }

    /** Fine reviews nobody has decided after reviewEscalateDays(): mailed once to the NGV mailboxes and the deciders' bells. */
    public static function sweepReviews(): array
    {
        self::ensure();
        $days = self::reviewEscalateDays();
        $cut = gmdate('Y-m-d H:i:s', self::t() - $days * 86400);
        $st = Database::pdo()->prepare("SELECT id FROM av_sanctions WHERE kind = 'fine_review' AND appeal_status = 'open' AND escalated_at = '' AND appealed_at <> '' AND appealed_at <= ?");
        $st->execute([$cut]);
        $n = 0;
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $c = self::get((int) $id);
            if (!$c) continue;
            Database::pdo()->prepare('UPDATE av_sanctions SET escalated_at = ? WHERE id = ?')->execute([self::now(), (int) $id]);
            self::tellDeciders($c);
            self::mailReview($c, 'is still waiting, ' . $days . ' days on, for a fine review to be decided', (string) ($c['appeal_grounds'] ?? ''));
            self::audit('escalated', $c, 'Fine review undecided ' . $days . ' days', 0);
            $n++;
        }
        return ['reviews_escalated' => $n];
    }

    public static function sweep(): array
    {
        self::ensure();
        $cut = gmdate('Y-m-d H:i:s', self::t() - self::DECIDE_DAYS * 86400);
        $st = Database::pdo()->prepare("SELECT id FROM av_sanctions WHERE status = 'proposed' AND escalated_at = '' AND notice_until <> '' AND notice_until <= ?");
        $st->execute([$cut]);
        $n = 0;
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $c = self::get((int) $id);
            Database::pdo()->prepare('UPDATE av_sanctions SET escalated_at = ? WHERE id = ?')->execute([self::now(), (int) $id]);
            foreach (self::superadmins() as $sa) {
                if ($sa === (int) $c['subject_id']) continue;
                if (class_exists('Notifications')) {
                    try { Notifications::push($sa, 'info', 'Undecided for ' . self::DECIDE_DAYS . ' days: ' . self::label($c), 'Nobody has decided it. It stays open until somebody does.', '/coi/compliance/?s=sanctions#sanctions', 'sanction-esc:' . (int) $id); }
                    catch (Throwable $e) { /* best effort */ }
                }
            }
            self::audit('escalated', $c, 'Undecided ' . self::DECIDE_DAYS . ' days after the notice ended', 0);
            $n++;
        }
        return ['escalated' => $n];
    }

    /* ── Effects ──────────────────────────────────────────────────────── */

    /** @return array{ok:bool, effect?:string, error?:string} */
    private static function apply(array $c, int $by): array
    {
        $m = (int) $c['subject_id']; $p = $c['payload'];
        $actor = 'user#' . $by;
        switch ((string) $c['kind']) {
            case 'demotion':
                $from = (string) ($p['from'] ?? ''); $to = (string) ($p['to'] ?? '');
                if (!class_exists('Levels') || Levels::of($m) !== $from) return ['ok' => false, 'error' => 'Their level has changed since this was raised. Reject it and raise it again if it still stands.'];
                if (!Levels::set($m, $to, $actor)) return ['ok' => false, 'error' => 'The level could not be changed.'];
                self::suggestionDone($p, 'accepted', 'level:' . $from . '>' . $to);
                return ['ok' => true, 'effect' => 'level:' . $from . '>' . $to];
            case 'suspension':
                $week = (string) ($p['week'] ?? '') ?: gmdate('o\WW', self::t());
                self::suggestionDone($p, 'accepted', 'suspended:' . $week, $week);
                /* It bites at the gate (GateAttendance::whyNot); a pass issued
                   before is checked without asking us, so it is withdrawn. */
                if (class_exists('GatePass')) { try { GatePass::revoke($m); } catch (Throwable $e) { error_log('[sanctions] revoke pass #' . $m . ': ' . $e->getMessage()); } }
                return ['ok' => true, 'effect' => 'suspended:' . $week];
            case 'ladder_fine':
                $r = self::postFine($c, (int) ($p['amount'] ?? 0), 'Quest: ' . mb_substr((string) $c['evidence'], 0, 200), $by);
                if (!empty($r['ok'])) self::suggestionDone($p, 'accepted', (string) $r['effect']);
                return $r;
            case 'finding':
                return ['ok' => true, 'effect' => 'finding:' . (int) ($p['finding_id'] ?? 0)];
            case 'withdrawal':
                if (!class_exists('NgvMember') || !NgvMember::participant($m)) return ['ok' => false, 'error' => 'They are not an NGV participant.'];
                $was = (string) (NgvMember::participant($m)['status'] ?? 'active');
                NgvMember::setAdmin($m, ['status' => 'withdrawn']);
                return ['ok' => true, 'effect' => 'ngv_status:' . $was . '>withdrawn'];
            case 'probation':
                $r = GateAttendance::setProbation($m, (string) ($p['until'] ?? ''), mb_substr((string) $c['evidence'], 0, 280), $by);
                return empty($r['ok']) ? $r : ['ok' => true, 'effect' => 'probation'];
            case 'cert_revocation':
                $cert = (int) ($p['cert_id'] ?? 0);
                if (!class_exists('NgvMember') || $cert <= 0) return ['ok' => false, 'error' => 'No such certificate.'];
                /* The reason the public link shows is the one given, not the case's wording. */
                $r = NgvMember::applyRevocation($cert, (string) ($p['reason'] ?? $c['evidence']), $by);
                return empty($r['ok']) ? $r : ['ok' => true, 'effect' => 'cert:' . $cert];
        }
        return ['ok' => false, 'error' => 'Nothing to apply for this kind.'];
    }

    private static function postFine(array $c, int $amount, string $note, int $by): array
    {
        $m = (int) $c['subject_id'];
        if (!class_exists('NgvFines') || !class_exists('Conduct') || !Conduct::fineable($m)) return ['ok' => false, 'error' => 'They have no NGV account to owe a fine on.'];
        $r = NgvFines::issue($m, 'other', $amount, $note, gmdate('Y-m-d', self::t()), true, $by);
        if (empty($r['ok'])) return ['ok' => false, 'error' => 'The fine could not be posted: ' . ($r['error'] ?? 'unknown')];
        return ['ok' => true, 'effect' => 'ngv_charge:' . (int) ($r['entryId'] ?? 0)];
    }

    /** Undo what a case did: overturned, rejected after an interim measure, or cancelled. */
    private static function undo(array $c, int $by): void
    {
        $m = (int) $c['subject_id']; $p = $c['payload']; $eff = (string) $c['effect'];
        $why = 'Case #' . (int) $c['id'] . ' undone';
        try {
            switch ((string) $c['kind']) {
                case 'demotion':
                    if (preg_match('/^level:([^>]+)>(.+)$/', $eff, $mm) && Levels::of($m) === $mm[2]) Levels::set($m, $mm[1], 'user#' . $by);
                    self::suggestionDone($p, 'overturned', $eff);
                    break;
                case 'suspension':
                    self::suggestionDone($p, 'overturned', $eff);
                    break;
                case 'ladder_fine': case 'fine_review':
                    if (preg_match('/^ngv_charge:(\d+)$/', $eff, $mm) && (int) $mm[1] > 0) {
                        if ((string) ($p['line'] ?? '') === 'adjustment') NgvLedger::void('charge', (int) $mm[1], $why, $by);
                        else NgvFines::voidOne((int) $mm[1], $why, $by);
                    }
                    break;
                case 'finding':
                    if (class_exists('QuestRecord')) QuestRecord::closeFinding((int) ($p['finding_id'] ?? 0), 'dismissed', $why, $by);
                    break;
                case 'withdrawal':
                    if (preg_match('/^ngv_status:([a-z]+)>withdrawn$/', $eff, $mm)) NgvMember::setAdmin($m, ['status' => $mm[1]]);
                    break;
                case 'probation':
                    GateAttendance::liftProbation($m, $by);
                    break;
                case 'cert_revocation':
                    if (preg_match('/^cert:(\d+)$/', $eff, $mm)) NgvMember::restoreCertification((int) $mm[1]);
                    break;
                case 'account_suspension':
                    /* Not while another suspension of the account still stands: undoing an
                       old case must not lift a newer one. */
                    $st = Database::pdo()->prepare("SELECT 1 FROM av_sanctions WHERE kind = 'account_suspension' AND subject_id = ? AND id <> ?
                                                    AND status IN ('proposed', 'confirmed') AND appeal_status <> 'overturned'");
                    $st->execute([$m, (int) $c['id']]);
                    if (!$st->fetchColumn()) {
                        $re = Database::pdo()->prepare("UPDATE lms_users SET status = 'active' WHERE id = ? AND status = 'suspended'");
                        $re->execute([$m]);
                        /* Back on the NGV programme too (NgvClock forgives the time: the case fell). */
                        if ($re->rowCount() > 0 && class_exists('NgvMember') && class_exists('NgvProgrammeFee')) {
                            $np = NgvMember::participant($m);
                            if ($np && in_array((string) $np['status'], ['active', 'paused'], true)) NgvProgrammeFee::logStatus($m, (string) $np['status']);
                        }
                    }
                    break;
            }
        } catch (Throwable $e) {
            error_log('[sanctions] undo #' . (int) $c['id'] . ': ' . $e->getMessage());
        }
    }

    private static function suggestionDone(array $p, string $status, string $outcome, string $week = ''): void
    {
        $sid = (int) ($p['suggestion_id'] ?? 0);
        if ($sid <= 0 || !class_exists('QuestLadder')) return;
        QuestLadder::ensure();
        $sql = 'UPDATE quest_suggestions SET status = ?, outcome = ?' . ($week !== '' ? ', month = ?' : '') . ' WHERE id = ?';
        Database::pdo()->prepare($sql)->execute($week !== '' ? [$status, $outcome, $week, $sid] : [$status, $outcome, $sid]);
    }

    /* ── Telling people ───────────────────────────────────────────────── */

    private static function tell(array $c, string $title, string $body): void
    {
        $m = (int) $c['subject_id'];
        if (class_exists('Notifications')) {
            try { Notifications::push($m, 'info', $title, mb_substr($body, 0, 590), '/portal/#bills', 'sanction:' . (int) $c['id'] . ':' . md5($title)); }
            catch (Throwable $e) { /* best effort */ }
        }
        if (class_exists('Mailer')) {
            try {
                $st = Database::pdo()->prepare('SELECT name, email FROM lms_users WHERE id = ?');
                $st->execute([$m]);
                $u = $st->fetch(PDO::FETCH_ASSOC);
                if ($u) {
                    $h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
                    /* Suspended: the portal is closed to them, so the notice carries
                       a link to this case that works without signing in. */
                    $fresh = self::get((int) $c['id']) ?? $c;
                    $where = '<p>Read it and answer on your portal, under Bills &amp; appeals.</p>';
                    $linkHash = '';
                    if (!self::canSignIn($m) && ($fresh['status'] === 'proposed' || self::appealOpenUntil($fresh) !== '')) {
                        /* The new link replaces the old one only once this mail has gone:
                           if it fails, the link they already hold must still work. */
                        [$path, $linkHash] = self::freshLink((int) $c['id']);
                        $url = (defined('SITE_URL') ? rtrim((string) SITE_URL, '/') : '') . $path;
                        $where = '<p>Your account is suspended, so you cannot sign in. Read it and answer here instead: <a href="' . $h($url) . '">' . $h($url) . '</a>. '
                               . 'This link is for you alone and replaces any earlier one.</p>';
                    }
                    $html = '<p>Hello ' . $h((string) $u['name']) . ',</p><p><b>' . $h($title) . '</b></p><p>' . $h($body) . '</p>'
                          . '<p>What was seen: ' . $h(mb_substr((string) $c['evidence'], 0, 600)) . '</p>'
                          . $where;
                    if (filter_var((string) $u['email'], FILTER_VALIDATE_EMAIL) && Mailer::send((string) $u['email'], $title, $html) && $linkHash !== '') {
                        self::keepLink((int) $c['id'], $linkHash);
                    }
                    /* A child's parent is told too, whether or not the child has an address,
                       and a support person the member chose. Their copy says what it is and
                       what happens next, never what was seen: that can name other people
                       (a victim, a witness, the staff member who acted). */
                    $copy = '<p><b>' . $h($title) . '</b></p><p>' . $h($body) . '</p>'
                          . '<p>The details are in ' . $h(self::firstName((string) $u['name'])) . '’s portal, under Bills &amp; appeals. Ask them to show you.</p>';
                    if (class_exists('Guardians')) Guardians::copy($m, $title, $copy);
                    if (class_exists('SupportPerson')) SupportPerson::copy($m, $title, $copy);
                }
            } catch (Throwable $e) { error_log('[sanctions] mail: ' . $e->getMessage()); }
        }
    }


    private static function firstName(string $name): string { return trim(explode(' ', trim($name))[0]) ?: 'the member'; }

    private static function tellDeciders(array $c): void
    {
        $ids = [];
        try { $ids = array_map('intval', Database::pdo()->query('SELECT user_id FROM compliance_members')->fetchAll(PDO::FETCH_COLUMN)); } catch (Throwable $e) {}
        foreach (array_unique(array_merge($ids, self::superadmins())) as $id) {
            if ($id === (int) $c['subject_id'] || $id === (int) $c['proposed_by']) continue;
            try { Notifications::push($id, 'info', 'To decide: ' . self::label($c), mb_substr((string) $c['evidence'], 0, 300), '/coi/compliance/?s=sanctions#sanctions', 'sanction-new:' . (int) $c['id']); }
            catch (Throwable $e) { /* best effort */ }
        }
    }

    private static function superadmins(): array
    {
        try { return array_map('intval', (class_exists('StaffContacts') ? StaffContacts::superadminIds() : [])); }
        catch (Throwable $e) { return []; }
    }

    private static function audit(string $action, ?array $c, string $detail, int $by): void
    {
        if (!$c || !class_exists('AdminAudit')) return;
        try { AdminAudit::log('sanctions', $action, 'member#' . (int) $c['subject_id'], '#' . (int) $c['id'] . ' ' . (string) $c['kind'] . ': ' . mb_substr($detail, 0, 300), null, 'user#' . $by); }
        catch (Throwable $e) { /* best effort */ }
    }

    /**
     * An account suspended at once, for safety, decided afterwards. Called by
     * the member desk when it suspends; the case stands or falls on its own.
     */
    public static function interimSuspension(int $memberId, string $evidence, int $by): array
    {
        $r = self::propose('account_suspension', $memberId, $evidence, $by, ['interim' => true, 'source' => 'account:' . $memberId . ':' . gmdate('YmdHis', self::t())]);
        if (!empty($r['ok']) && empty($r['already'])) Database::pdo()->prepare("UPDATE av_sanctions SET effect = 'account:suspended' WHERE id = ?")->execute([(int) $r['id']]);
        return $r;
    }
}
