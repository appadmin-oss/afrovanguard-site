<?php
/**
 * lib/QuestDesk.php — the read model behind the Quest desk at
 * /coi/compliance/.
 *
 * ONE REGISTRY OF SECTIONS. The sidebar, the hash routes and who may see what
 * are all derived from SECTIONS, never from a second list — the same rule as
 * NGG's Control Room, for the same reason: parallel lists drift until a link
 * works and its page does not.
 *
 * Everything a section lists is assembled in grouped queries. A roster that
 * asked the database once per member was the defect NGG's handoff names
 * first; this desk does not repeat it.
 */
declare(strict_types=1);

final class QuestDesk
{
    /**
     * id => [group, label, title, who]. `who`: 'decide' — the compliance
     * committee and superadmins; 'edit' — superadmins only (prices and rules
     * are policy). A section a person cannot use is not in their sidebar.
     */
    public const SECTIONS = [
        'overview'    => ['Desk',     'Overview',          'The Vanguard Quest',             'decide'],
        'cases'       => ['Desk',     'Cases',             'Waiting for a decision',         'decide'],
        'appeals'     => ['Desk',     'Appeals',           'Heard by somebody new',          'decide'],
        'sanctions'   => ['Desk',     'Sanctions',         'Fines, withdrawals, findings and more', 'decide'],
        'suggestions' => ['Desk',     'Suggestions',       'What the manual calls for',      'decide'],
        'promotions'  => ['Desk',     'Promotions',        'Ready for the next level',       'decide'],
        'members'     => ['Register', 'Members',           'Everybody in the Quest',         'decide'],
        'money'       => ['Register', 'Money',             'Points against fines',           'decide'],
        'catalogue'   => ['Policy',   'Catalogue',         'Awards, deductions and fines',   'decide'],
        'rules'       => ['Policy',   'Rules',             'Every rule, switchable',         'edit'],
        'advisor'     => ['Policy',   'AI advisor',        'Optimise · strategise · rethink', 'edit'],
        'people'      => ['Setup',    'Committee & kinds', 'Who decides, and which mentors',  'decide'],
    ];

    /** @return array<string,array> the sections this person may open, in order */
    public static function sectionsFor(array $user): array
    {
        $edit = QuestRules::canEdit($user);
        $out = [];
        foreach (self::SECTIONS as $id => [$group, $label, $title, $who]) {
            if ($who === 'edit' && !$edit) continue;
            $out[$id] = ['group' => $group, 'label' => $label, 'title' => $title];
        }
        return $out;
    }

    /** The figures on the Overview, and the badges in the sidebar. */
    public static function overview(): array
    {
        $db = Database::pdo();
        $month = gmdate('Y-m');
        $one = static function (string $sql, array $a = []) use ($db): int {
            try { $st = $db->prepare($sql); $st->execute($a); return (int) $st->fetchColumn(); }
            catch (Throwable $e) { return 0; }
        };
        Conduct::ensure(); QuestPoints::ensure(); QuestLadder::ensure(); QuestRecord::ensure(); Sanctions::ensure();
        return [
            'waiting'      => $one("SELECT COUNT(*) FROM conduct_cases WHERE status = 'proposed'"),
            'suggestions'  => $one("SELECT COUNT(*) FROM quest_suggestions WHERE status = 'open'"),
            'appeals'      => $one("SELECT COUNT(*) FROM conduct_appeals WHERE status = 'open'"),
            'sanctions'    => class_exists('Sanctions') ? $one("SELECT COUNT(*) FROM av_sanctions WHERE status = 'proposed' OR appeal_status = 'open'") : 0,
            'awarded'      => $one('SELECT COALESCE(SUM(points), 0) FROM quest_points WHERE points > 0 AND day LIKE ?', [$month . '-%']),
            'deducted'     => -$one('SELECT COALESCE(SUM(points), 0) FROM quest_points WHERE points < 0 AND day LIKE ?', [$month . '-%']),
            'members_pts'  => $one('SELECT COUNT(DISTINCT member_id) FROM quest_points'),
            'findings'     => $one("SELECT COUNT(*) FROM quest_findings WHERE status = 'open'"),
            'decided_30'   => $one("SELECT COUNT(*) FROM conduct_cases WHERE status IN ('approved','rejected') AND decided_at >= ?", [gmdate('Y-m-d H:i:s', time() - 30 * 86400)]),
            'drift'        => QuestRules::drift(),
            'money_on'     => AvRules::bool('quest.money_enabled'),
            'money_ready'  => QuestMoney::ready(),
            'pool'         => QuestMoney::poolTotal(),
            'month'        => $month,
        ];
    }

    /**
     * The register: everybody with an account, with their standing in the
     * Quest. Six grouped queries for any number of members.
     *
     * @return array<int,array>
     */
    public static function roster(string $q = '', int $limit = 400): array
    {
        $db = Database::pdo();
        Levels::ensure(); QuestPoints::ensure(); QuestRecord::ensure(); QuestMoney::ensure(); Mentorship::ensure();
        $q = trim($q);
        $where = "COALESCE(u.status, 'active') = 'active'";
        $args = [];
        if ($q !== '') { $where .= ' AND (LOWER(u.name) LIKE ? OR LOWER(u.email) LIKE ?)'; $like = '%' . mb_strtolower($q) . '%'; $args = [$like, $like]; }
        try {
            $st = $db->prepare("SELECT u.id, u.name, u.email, u.level FROM lms_users u WHERE $where ORDER BY u.name LIMIT " . max(1, min(2000, $limit)));
            $st->execute($args);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) { return []; }
        if (!$rows) return [];
        $ids = array_map(static fn($r) => (int) $r['id'], $rows);
        $in = implode(',', $ids);
        $map = static function (string $sql) use ($db): array {
            $out = [];
            try { foreach ($db->query($sql) ?: [] as $r) $out[(int) $r['k']] = $r['v']; } catch (Throwable $e) { /* none */ }
            return $out;
        };
        $points  = $map("SELECT member_id AS k, SUM(points) AS v FROM quest_points WHERE member_id IN ($in) GROUP BY member_id");
        $month   = $map("SELECT member_id AS k, SUM(points) AS v FROM quest_points WHERE points > 0 AND day LIKE '" . gmdate('Y-m') . "-%' AND member_id IN ($in) GROUP BY member_id");
        $journey = $map("SELECT member_id AS k, level AS v FROM quest_journey WHERE member_id IN ($in)");
        $finds   = $map("SELECT member_id AS k, COUNT(*) AS v FROM quest_findings WHERE status = 'open' AND member_id IN ($in) GROUP BY member_id");
        $bracket = $map("SELECT m.member_id AS k, b.label AS v FROM quest_member_brackets m JOIN quest_income_brackets b ON b.id = m.bracket_id WHERE m.member_id IN ($in)");
        $cut = gmdate('Y-m-d H:i:s', time() - max(1, AvRules::int('mentorship.active_mentee_requires_days')) * 86400);
        $mentees = $map("SELECT m.mentor_id AS k, COUNT(DISTINCT m.mentee_id) AS v FROM mentorships m JOIN mentor_sessions s ON s.mentorship_id = m.id
                         WHERE m.status = 'active' AND m.kind = 'vquest' AND s.attendance = 'attended' AND s.scheduled_at >= '$cut' AND m.mentor_id IN ($in)
                         GROUP BY m.mentor_id");
        $journeyNames = [];
        foreach (Quest::journey() as $j) $journeyNames[(string) $j['id']] = (string) $j['name'];
        $order = Levels::order(); $base = Levels::base();
        $out = [];
        foreach ($rows as $r) {
            $id = (int) $r['id'];
            $lvl = in_array((string) $r['level'], $order, true) ? (string) $r['level'] : $base;
            $pts = (int) ($points[$id] ?? 0);
            $men = (int) ($mentees[$id] ?? 0);
            $out[] = [
                'id' => $id, 'name' => (string) $r['name'], 'email' => (string) $r['email'],
                'level' => $lvl, 'level_label' => Levels::labelOf($lvl),
                'qualifies' => Quest::rankFor($pts, $men),
                'journey' => $journeyNames[(string) ($journey[$id] ?? '')] ?? 'Visitor',
                'journey_id' => isset($journey[$id], $journeyNames[(string) $journey[$id]]) ? (string) $journey[$id] : QuestRecord::JOURNEY_DEFAULT,
                'points' => $pts, 'month' => (int) ($month[$id] ?? 0), 'mentees' => $men,
                'findings' => (int) ($finds[$id] ?? 0), 'bracket' => (string) ($bracket[$id] ?? ''),
            ];
        }
        return $out;
    }

    /** The rows of the "Vanguard Quest" rule group, as AvRules describes them. */
    public static function rules(): array
    {
        return AvRules::describe()['groups']['Vanguard Quest'] ?? [];
    }

    /** @return string[] the keys the Rules section may save — that group, and only that group */
    public static function ruleKeys(): array
    {
        return array_map(static fn($r) => (string) $r['key'], self::rules());
    }

    public static function ruleDef(string $key): ?array
    {
        foreach (self::rules() as $r) if ($r['key'] === $key) return $r;
        return null;
    }

    /* ── Promotion: a recommendation, then an independent assessment ──────
       Constitution Art. V §3: promotion needs documented evidence and an
       independent assessment. One committee member recommends, writing the
       evidence; a different one assesses and promotes, or declines. Nobody
       acts on their own; an open integrity finding stops both. */

    public const EVIDENCE_MIN = 30;
    public const ASSESSMENT_MIN = 20;

    public static function ensurePromotions(): void
    {
        static $done = false;
        if ($done) return;
        $done = true;
        Database::execSchema(Database::pdo(), "CREATE TABLE IF NOT EXISTS quest_promotion_recs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            member_id INTEGER NOT NULL,
            from_level VARCHAR(8) NOT NULL DEFAULT '',
            to_level VARCHAR(8) NOT NULL DEFAULT '',
            recommended_by INTEGER NOT NULL DEFAULT 0,
            evidence TEXT NOT NULL,
            status VARCHAR(12) NOT NULL DEFAULT 'pending',
            assessed_by INTEGER NOT NULL DEFAULT 0,
            assessment TEXT,
            decided_at VARCHAR(32) NOT NULL DEFAULT '',
            created_at VARCHAR(32) NOT NULL DEFAULT ''
        )");
        Database::ensureIndex(Database::pdo(), 'idx_qpr_member', 'quest_promotion_recs', 'member_id, status');
        /* A declined member may ask for a review (Constitution Art. V §4). */
        foreach (['review_status' => "VARCHAR(12) NOT NULL DEFAULT ''", 'review_grounds' => 'TEXT', 'review_asked_at' => "VARCHAR(32) NOT NULL DEFAULT ''",
                  'reviewed_by' => 'INTEGER NOT NULL DEFAULT 0', 'review_note' => 'TEXT', 'reviewed_at' => "VARCHAR(32) NOT NULL DEFAULT ''"] as $col => $def) {
            if (Database::columnExists('quest_promotion_recs', $col)) continue;
            try { Database::pdo()->exec("ALTER TABLE quest_promotion_recs ADD COLUMN $col $def"); }
            catch (Throwable $e) { if (!Database::isBenignSchemaError($e)) throw $e; }
        }
    }

    /** The recommendation waiting for an assessment, if any. */
    public static function pendingPromotion(int $memberId): ?array
    {
        self::ensurePromotions();
        $st = Database::pdo()->prepare("SELECT * FROM quest_promotion_recs WHERE member_id = ? AND status = 'pending' ORDER BY id DESC LIMIT 1");
        $st->execute([$memberId]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private static function promotionGate(int $memberId, string $to, array $by): ?string
    {
        if (!Conduct::canDecide($by)) return 'Only the compliance committee or a superadmin acts on a promotion.';
        if ($memberId <= 0) return 'No such member.';
        if ((int) $by['id'] === $memberId && !AdminRoles::alone($memberId, 'quest', 'Acted on their own promotion to ' . $to, 'member#' . $memberId)) return 'This is about you, so somebody else must decide it.';
        $next = Levels::nextOf(Levels::of($memberId));
        if ($next === null || $to !== $next) return 'A promotion is one level at a time, to the next one.';
        if (class_exists('QuestRecord') && !QuestRecord::holdsIntegrity($memberId)) return 'An integrity finding is open. It must be settled before any promotion.';
        return null;
    }

    /** Recommend somebody for their next level, with the evidence for it. */
    public static function recommend(int $memberId, string $to, array $by, string $evidence): array
    {
        if ($no = self::promotionGate($memberId, $to, $by)) return ['ok' => false, 'error' => $no];
        $evidence = trim($evidence);
        if (mb_strlen($evidence) < self::EVIDENCE_MIN) return ['ok' => false, 'error' => 'Write the evidence: the value assessment, the behaviour score, the projects (at least ' . self::EVIDENCE_MIN . ' characters).'];
        if (self::pendingPromotion($memberId)) return ['ok' => false, 'error' => 'There is already a recommendation waiting for an assessment.'];
        Database::pdo()->prepare('INSERT INTO quest_promotion_recs (member_id, from_level, to_level, recommended_by, evidence, status, created_at) VALUES (?,?,?,?,?,?,?)')
            ->execute([$memberId, Levels::of($memberId), $to, (int) $by['id'], mb_substr($evidence, 0, 4000), 'pending', gmdate('Y-m-d H:i:s')]);
        // Read the id before the audit log writes a row of its own.
        $id = (int) Database::pdo()->lastInsertId();
        if (class_exists('AdminAudit')) {
            try { AdminAudit::log('quest', 'promote_recommend', 'member#' . $memberId, 'to ' . $to, null, 'user#' . (int) $by['id']); } catch (Throwable $e) {}
        }
        return ['ok' => true, 'id' => $id];
    }

    /**
     * The independent assessment: promote on a recommendation somebody else
     * made, writing what was assessed. $assessment is required.
     */
    public static function promote(int $memberId, string $to, array $by, string $assessment = ''): array
    {
        if ($no = self::promotionGate($memberId, $to, $by)) return ['ok' => false, 'error' => $no];
        $rec = self::pendingPromotion($memberId);
        if (!$rec || (string) $rec['to_level'] !== $to) return ['ok' => false, 'code' => 'no_recommendation', 'error' => 'A promotion needs a recommendation with its evidence first.'];
        if ((int) $rec['recommended_by'] === (int) $by['id'] && !AdminRoles::alone((int) $by['id'], 'quest', 'Assessed a promotion they recommended, to ' . $to, 'member#' . $memberId)) return ['ok' => false, 'code' => 'same_person', 'error' => 'You recommended this, so somebody else must assess it.'];
        $assessment = trim($assessment);
        if (mb_strlen($assessment) < self::ASSESSMENT_MIN) return ['ok' => false, 'error' => 'Write your assessment: what you checked, and what you found.'];
        /* COI Phase 7 (ADR 0019): the Academy courses named for the level are finished first. */
        if (class_exists('LeadershipPath') && ($gap = LeadershipPath::trainingGap($memberId, $to))) {
            return ['ok' => false, 'code' => 'training', 'error' => 'Required training is not finished yet: ' . implode(', ', $gap) . '.'];
        }
        $st = Database::pdo()->prepare("UPDATE quest_promotion_recs SET status = 'confirmed', assessed_by = ?, assessment = ?, decided_at = ? WHERE id = ? AND status = 'pending'");
        $st->execute([(int) $by['id'], mb_substr($assessment, 0, 4000), gmdate('Y-m-d H:i:s'), (int) $rec['id']]);
        if ($st->rowCount() !== 1) return ['ok' => false, 'error' => 'Somebody else decided this a moment ago.'];
        if (!Levels::set($memberId, $to, (string) ($by['email'] ?? ('user#' . (int) $by['id'])))) {
            Database::pdo()->prepare("UPDATE quest_promotion_recs SET status = 'pending', assessed_by = 0, assessment = NULL, decided_at = '' WHERE id = ?")->execute([(int) $rec['id']]);
            return ['ok' => false, 'error' => 'The level could not be changed.'];
        }
        if (class_exists('LeadershipPath')) LeadershipPath::onDecision((int) $rec['id'], true, mb_substr($assessment, 0, 400));
        if (class_exists('Notifications')) {
            try { Notifications::push($memberId, 'award', 'You have been promoted to ' . Levels::labelOf($to), 'Recommended and independently assessed by the compliance committee.', '/portal/#quest', 'level:' . $to); }
            catch (Throwable $e) { /* best-effort */ }
        }
        if (class_exists('AdminAudit')) {
            try { AdminAudit::log('quest', 'promote', 'member#' . $memberId, 'to ' . $to . ' (recommended by user#' . (int) $rec['recommended_by'] . ')', null, 'user#' . (int) $by['id']); } catch (Throwable $e) { /* best-effort */ }
        }
        return ['ok' => true, 'level' => $to];
    }

    /** The assessor declines the recommendation, saying why. */
    public static function declinePromotion(int $memberId, array $by, string $note): array
    {
        if (!Conduct::canDecide($by)) return ['ok' => false, 'error' => 'Only the compliance committee or a superadmin acts on a promotion.'];
        $rec = self::pendingPromotion($memberId);
        if (!$rec) return ['ok' => false, 'error' => 'There is no recommendation waiting.'];
        if ((int) $by['id'] === $memberId && !AdminRoles::alone($memberId, 'quest', 'Declined their own promotion', 'member#' . $memberId)) return ['ok' => false, 'error' => 'This is about you, so somebody else must decide it.'];
        if ((int) $rec['recommended_by'] === (int) $by['id'] && !AdminRoles::alone((int) $by['id'], 'quest', 'Declined a promotion they recommended', 'member#' . $memberId)) return ['ok' => false, 'error' => 'You recommended this, so somebody else must assess it.'];
        if (mb_strlen(trim($note)) < 5) return ['ok' => false, 'error' => 'Say why it is declined.'];
        $st = Database::pdo()->prepare("UPDATE quest_promotion_recs SET status = 'declined', assessed_by = ?, assessment = ?, decided_at = ? WHERE id = ? AND status = 'pending'");
        $st->execute([(int) $by['id'], mb_substr(trim($note), 0, 4000), gmdate('Y-m-d H:i:s'), (int) $rec['id']]);
        if ($st->rowCount() !== 1) return ['ok' => false, 'error' => 'This has already been decided.'];
        if (class_exists('AdminAudit')) {
            try { AdminAudit::log('quest', 'promote_decline', 'member#' . $memberId, mb_substr(trim($note), 0, 200), null, 'user#' . (int) $by['id']); } catch (Throwable $e) {}
        }
        if (class_exists('LeadershipPath')) LeadershipPath::onDecision((int) $rec['id'], false, mb_substr(trim($note), 0, 400));
        /* Art. V §4: a member denied promotion may ask for a review. They are
           told it was declined, why, and until when they may ask. */
        $rec = self::promotionRec((int) $rec['id']);
        self::tellPromotion($memberId, 'Not promoted to ' . Levels::labelOf((string) $rec['to_level']) . ' this time',
            'The committee’s assessment: ' . trim($note) . ' If you think it is wrong, you may ask for a review until ' . self::reviewOpenUntil($rec)
            . ', from your portal under Bills & appeals. Somebody who had no part in the decision hears it.');
        return ['ok' => true];
    }

    public static function promotionRec(int $id): ?array
    {
        self::ensurePromotions();
        $st = Database::pdo()->prepare('SELECT * FROM quest_promotion_recs WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** The last day a review of a declined promotion may be asked, or ''. */
    public static function reviewOpenUntil(array $rec): string
    {
        if ((string) $rec['status'] !== 'declined' || (string) ($rec['review_status'] ?? '') !== '' || (string) $rec['decided_at'] === '') return '';
        $until = strtotime((string) $rec['decided_at'] . ' UTC +' . Sanctions::appealDays() . ' days');
        $now = Sanctions::$nowForTests ?? time();
        return $until !== false && $until > $now ? gmdate('Y-m-d', $until) : '';
    }

    /** A member's declined promotions, newest first (their portal). */
    public static function declinedFor(int $memberId): array
    {
        self::ensurePromotions();
        $st = Database::pdo()->prepare("SELECT * FROM quest_promotion_recs WHERE member_id = ? AND (status = 'declined' OR review_status <> '') ORDER BY id DESC LIMIT 20");
        $st->execute([$memberId]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** Reviews waiting to be heard (the Promotions desk). */
    public static function reviewsOpen(): array
    {
        self::ensurePromotions();
        return Database::pdo()->query("SELECT r.*, u.name FROM quest_promotion_recs r LEFT JOIN lms_users u ON u.id = r.member_id
                                       WHERE r.review_status = 'open' ORDER BY r.review_asked_at")->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** The member asks for a declined promotion to be reviewed: once, in time, on grounds. */
    public static function askPromotionReview(int $uid, int $recId, string $grounds): array
    {
        $rec = self::promotionRec($recId);
        if (!$rec || (int) $rec['member_id'] !== $uid) return ['ok' => false, 'error' => 'That is not yours to ask about.'];
        if (self::reviewOpenUntil($rec) === '') return ['ok' => false, 'error' => 'A review of this can no longer be asked.'];
        $grounds = trim($grounds);
        if (mb_strlen($grounds) < Sanctions::GROUNDS_MIN) return ['ok' => false, 'error' => 'Write your grounds — why the decision was wrong.'];
        $st = Database::pdo()->prepare("UPDATE quest_promotion_recs SET review_status = 'open', review_grounds = ?, review_asked_at = ? WHERE id = ? AND review_status = ''");
        $st->execute([mb_substr($grounds, 0, 4000), gmdate('Y-m-d H:i:s'), $recId]);
        if ($st->rowCount() !== 1) return ['ok' => false, 'error' => 'You have already asked for a review.'];
        if (class_exists('AdminAudit')) {
            try { AdminAudit::log('quest', 'promote_review_asked', 'member#' . $uid, mb_substr($grounds, 0, 200), null, 'user#' . $uid); } catch (Throwable $e) {}
        }
        if (class_exists('Notifications')) {
            $ids = [];
            try { $ids = array_map('intval', Database::pdo()->query('SELECT user_id FROM compliance_members')->fetchAll(PDO::FETCH_COLUMN)); } catch (Throwable $e) {}
            foreach ($ids as $id) {
                if (in_array($id, [$uid, (int) $rec['recommended_by'], (int) $rec['assessed_by']], true)) continue;
                try { Notifications::push($id, 'info', 'To review: a declined promotion', mb_substr($grounds, 0, 300), '/coi/compliance/?s=promotions#promotions', 'promo-review:' . $recId); } catch (Throwable $e) {}
            }
        }
        return ['ok' => true];
    }

    /**
     * The review, by somebody who had no part in it: not the member, the
     * recommender or the assessor. It stands (upheld), or the member is
     * promoted after all.
     */
    public static function hearPromotionReview(int $recId, array $by, string $outcome, string $note): array
    {
        if (!Conduct::canDecide($by)) return ['ok' => false, 'error' => 'Only the compliance committee or a superadmin hears a review.'];
        $rec = self::promotionRec($recId);
        if (!$rec || (string) ($rec['review_status'] ?? '') !== 'open') return ['ok' => false, 'error' => 'There is no review waiting.'];
        $uid = (int) $by['id']; $m = (int) $rec['member_id'];
        if ($uid === $m && !AdminRoles::alone($uid, 'quest', 'Heard the review of their own promotion', 'member#' . $m)) return ['ok' => false, 'error' => 'This is about you, so somebody else must hear it.'];
        if (($uid === (int) $rec['recommended_by'] || $uid === (int) $rec['assessed_by']) && !AdminRoles::alone($uid, 'quest', 'Heard the review of a promotion they had a part in', 'member#' . $m)) return ['ok' => false, 'error' => 'You had a part in this decision, so somebody else must hear the review.'];
        if (!in_array($outcome, ['upheld', 'promoted'], true)) return ['ok' => false, 'error' => 'Uphold the decision, or promote.'];
        $note = trim($note);
        if (mb_strlen($note) < self::ASSESSMENT_MIN) return ['ok' => false, 'error' => 'Write what you checked and what you found.'];
        if ($outcome === 'promoted') {
            if (Levels::of($m) !== (string) $rec['from_level']) return ['ok' => false, 'error' => 'Their level has changed since; there is nothing to promote.'];
            if (class_exists('QuestRecord') && !QuestRecord::holdsIntegrity($m)) return ['ok' => false, 'error' => 'An integrity finding is open. It must be settled before any promotion.'];
            if (class_exists('LeadershipPath') && ($gap = LeadershipPath::trainingGap($m, (string) $rec['to_level']))) {
                return ['ok' => false, 'code' => 'training', 'error' => 'Required training is not finished yet: ' . implode(', ', $gap) . '.'];
            }
        }
        $st = Database::pdo()->prepare("UPDATE quest_promotion_recs SET review_status = ?, reviewed_by = ?, review_note = ?, reviewed_at = ?" . ($outcome === 'promoted' ? ", status = 'confirmed'" : '') . " WHERE id = ? AND review_status = 'open'");
        $st->execute([$outcome, $uid, mb_substr($note, 0, 4000), gmdate('Y-m-d H:i:s'), $recId]);
        if ($st->rowCount() !== 1) return ['ok' => false, 'error' => 'This review has already been heard.'];
        if ($outcome === 'promoted') {
            if (!Levels::set($m, (string) $rec['to_level'], 'user#' . $uid)) {
                /* The level did not move: put the review back as it was, so it can be heard again. */
                Database::pdo()->prepare("UPDATE quest_promotion_recs SET review_status = 'open', reviewed_by = 0, review_note = NULL, reviewed_at = '', status = 'declined' WHERE id = ?")->execute([$recId]);
                return ['ok' => false, 'error' => 'The level could not be changed. Nothing was saved; try again.'];
            }
            if (class_exists('LeadershipPath')) LeadershipPath::onDecision($recId, true, mb_substr($note, 0, 400));
            /* A newer recommendation made while the review waited is now spent: it would
               otherwise sit on the desk asking to promote someone already promoted. */
            Database::pdo()->prepare("UPDATE quest_promotion_recs SET status = 'superseded', decided_at = ? WHERE member_id = ? AND status = 'pending' AND id <> ?")
                ->execute([gmdate('Y-m-d H:i:s'), $m, $recId]);
        }
        if (class_exists('AdminAudit')) {
            try { AdminAudit::log('quest', 'promote_review_' . $outcome, 'member#' . $m, mb_substr($note, 0, 200), null, 'user#' . $uid); } catch (Throwable $e) {}
        }
        self::tellPromotion($m, $outcome === 'promoted' ? 'Review: you have been promoted to ' . Levels::labelOf((string) $rec['to_level']) : 'Review: the decision on your promotion stands',
            $note);
        return ['ok' => true];
    }

    private static function tellPromotion(int $memberId, string $title, string $body): void
    {
        if (class_exists('Notifications')) {
            try { Notifications::push($memberId, 'info', $title, mb_substr($body, 0, 590), '/portal/#bills', 'promo:' . md5($title . $body)); } catch (Throwable $e) {}
        }
        if (!class_exists('Mailer')) return;
        try {
            $st = Database::pdo()->prepare('SELECT name, email FROM lms_users WHERE id = ?');
            $st->execute([$memberId]);
            $u = $st->fetch(PDO::FETCH_ASSOC);
            if (!$u || !filter_var((string) $u['email'], FILTER_VALIDATE_EMAIL)) return;
            $h = static fn(string $x): string => htmlspecialchars($x, ENT_QUOTES, 'UTF-8');
            Mailer::send((string) $u['email'], $title, '<p>Hello ' . $h((string) $u['name']) . ',</p><p><b>' . $h($title) . '</b></p><p>' . $h($body) . '</p>');
        } catch (Throwable $e) { error_log('[quest] promotion mail: ' . $e->getMessage()); }
    }

    /** "₦12,000" */
    public static function naira(?int $n): string
    {
        return $n === null ? 'priced each time' : '₦' . number_format($n);
    }
}
