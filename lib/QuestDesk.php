<?php
/**
 * lib/QuestDesk.php — the read model behind the Quest desk at
 * /mentorship/compliance/.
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
        if ((int) $by['id'] === $memberId) return 'This is about you, so somebody else must decide it.';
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
        if (class_exists('AdminAudit')) {
            try { AdminAudit::log('quest', 'promote_recommend', 'member#' . $memberId, 'to ' . $to, null, 'user#' . (int) $by['id']); } catch (Throwable $e) {}
        }
        return ['ok' => true, 'id' => (int) Database::pdo()->lastInsertId()];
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
        if ((int) $rec['recommended_by'] === (int) $by['id']) return ['ok' => false, 'code' => 'same_person', 'error' => 'You recommended this, so somebody else must assess it.'];
        $assessment = trim($assessment);
        if (mb_strlen($assessment) < self::ASSESSMENT_MIN) return ['ok' => false, 'error' => 'Write your assessment: what you checked, and what you found.'];
        $st = Database::pdo()->prepare("UPDATE quest_promotion_recs SET status = 'confirmed', assessed_by = ?, assessment = ?, decided_at = ? WHERE id = ? AND status = 'pending'");
        $st->execute([(int) $by['id'], mb_substr($assessment, 0, 4000), gmdate('Y-m-d H:i:s'), (int) $rec['id']]);
        if ($st->rowCount() !== 1) return ['ok' => false, 'error' => 'Somebody else decided this a moment ago.'];
        if (!Levels::set($memberId, $to, (string) ($by['email'] ?? ('user#' . (int) $by['id'])))) {
            Database::pdo()->prepare("UPDATE quest_promotion_recs SET status = 'pending', assessed_by = 0, assessment = NULL, decided_at = '' WHERE id = ?")->execute([(int) $rec['id']]);
            return ['ok' => false, 'error' => 'The level could not be changed.'];
        }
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
        if ((int) $by['id'] === $memberId) return ['ok' => false, 'error' => 'This is about you, so somebody else must decide it.'];
        if ((int) $rec['recommended_by'] === (int) $by['id']) return ['ok' => false, 'error' => 'You recommended this, so somebody else must assess it.'];
        if (mb_strlen(trim($note)) < 5) return ['ok' => false, 'error' => 'Say why it is declined.'];
        Database::pdo()->prepare("UPDATE quest_promotion_recs SET status = 'declined', assessed_by = ?, assessment = ?, decided_at = ? WHERE id = ? AND status = 'pending'")
            ->execute([(int) $by['id'], mb_substr(trim($note), 0, 4000), gmdate('Y-m-d H:i:s'), (int) $rec['id']]);
        if (class_exists('AdminAudit')) {
            try { AdminAudit::log('quest', 'promote_decline', 'member#' . $memberId, mb_substr(trim($note), 0, 200), null, 'user#' . (int) $by['id']); } catch (Throwable $e) {}
        }
        return ['ok' => true];
    }

    /** "₦12,000" */
    public static function naira(?int $n): string
    {
        return $n === null ? 'priced each time' : '₦' . number_format($n);
    }
}
