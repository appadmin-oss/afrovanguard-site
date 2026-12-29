<?php
/**
 * lib/LeadershipPath.php — the Circle of Influence promotion path (COI Phase 7, ADR 0019).
 *
 * The framework's eight stages, each read from records, never typed in:
 *   1 Formation      an active place in a circle, sessions attended
 *   2 Evaluation     final Influence Reports, the latest recommendation
 *   3 Nomination     the member's own Circle Lead nominates them
 *   4 Assessment     an independent reviewer, outside the member's circle chain
 *   5 Training       the Academy courses named for the next level, finished
 *   6 Certification  the committee's existing two-person decision (QuestDesk)
 *   7 Deployment     a new circle of their own, filled from unplaced members
 *   8 Development    a place in a circle led from a level above them
 *
 * Nothing here promotes anybody. A nomination that the reviewer supports is put
 * to the committee as a QuestDesk recommendation, and a different committee member
 * assesses it (Constitution Art. V §3). Required training is checked again at the
 * moment the level changes (QuestDesk::promote calls trainingGap()).
 *
 * The framework's numbers (85% attendance, 80% commitments, two quarters) are
 * shown as a guide beside the facts. They are recommendations, not gates
 * (framework §10: "numerical targets alone must not guarantee promotion").
 */
declare(strict_types=1);

final class LeadershipPath
{
    public const STAGES = [
        'formation'     => 'Formation',
        'evaluation'    => 'Evaluation',
        'nomination'    => 'Nomination',
        'assessment'    => 'Leadership assessment',
        'training'      => 'Leadership training',
        'certification' => 'Certification and promotion',
        'deployment'    => 'Deployment',
        'development'   => 'Continuous development',
    ];
    /** Guides from the framework (§10), shown beside the facts; never a gate. */
    public const GUIDE = ['reports' => 2, 'attendance_pct' => 85, 'commitments_pct' => 80];
    public const STATEMENT_MIN = 40;
    public const REVIEW_MIN = 40;
    public const MAX_TEXT = 4000;
    public const VERDICTS = ['support' => 'Supports the nomination', 'not_yet' => 'Not yet'];
    private const TRAINING_KEY = 'leadership_training';

    private static bool $ready = false;

    public static function ensure(): void
    {
        if (self::$ready) return; self::$ready = true;
        InfluenceReports::ensure();
        $pdo = Database::pdo();
        Database::execSchema($pdo, "CREATE TABLE IF NOT EXISTS circle_nominations (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            member_id INTEGER NOT NULL DEFAULT 0,
            lead_id INTEGER NOT NULL DEFAULT 0,
            circle_id INTEGER NOT NULL DEFAULT 0,
            from_level VARCHAR(8) NOT NULL DEFAULT '',
            to_level VARCHAR(8) NOT NULL DEFAULT '',
            report_id INTEGER NOT NULL DEFAULT 0,
            statement TEXT,
            status VARCHAR(12) NOT NULL DEFAULT 'open',
            reviewer_id INTEGER NOT NULL DEFAULT 0,
            assigned_by VARCHAR(191) NOT NULL DEFAULT '',
            verdict VARCHAR(10) NOT NULL DEFAULT '',
            review_note TEXT,
            reviewed_at VARCHAR(32) NOT NULL DEFAULT '',
            rec_id INTEGER NOT NULL DEFAULT 0,
            deployed_circle_id INTEGER NOT NULL DEFAULT 0,
            closed_note VARCHAR(400) NOT NULL DEFAULT '',
            created_at VARCHAR(32) NOT NULL DEFAULT '',
            updated_at VARCHAR(32) NOT NULL DEFAULT ''
        )");
        foreach (['CREATE INDEX IF NOT EXISTS ix_cnom_member ON circle_nominations(member_id, status)',
                  'CREATE INDEX IF NOT EXISTS ix_cnom_reviewer ON circle_nominations(reviewer_id, status)'] as $ix) {
            try { Database::execSchema($pdo, $ix); } catch (Throwable $e) {}
        }
    }

    private static function now(): string { return gmdate('Y-m-d H:i:s'); }

    private static function rank(string $level): int
    {
        $i = array_search($level, Levels::order(), true);
        return $i === false ? -1 : (int) $i;
    }

    /* ── training required per level ─────────────────────────────── */

    /** level => [course_id, …] */
    public static function trainingMap(): array
    {
        $raw = Database::metaGet(self::TRAINING_KEY);
        $m = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
        $out = [];
        foreach (is_array($m) ? $m : [] as $lv => $ids) {
            if (self::rank((string) $lv) < 0 || !is_array($ids)) continue;
            $out[(string) $lv] = array_values(array_unique(array_filter(array_map('intval', $ids), static fn($i) => $i > 0)));
        }
        return $out;
    }

    /** Set the courses a member must finish before taking $level. Committee or superadmin only. */
    public static function setTraining(array $by, string $level, array $courseIds): array
    {
        if (!Conduct::canDecide($by)) return ['ok' => false, 'error' => 'Only the compliance committee or a superadmin sets required training.'];
        if (self::rank($level) <= 0) return ['ok' => false, 'error' => 'Choose a level above the first.'];
        $ids = array_values(array_unique(array_filter(array_map('intval', $courseIds), static fn($i) => $i > 0)));
        if ($ids) {
            $in = implode(',', array_fill(0, count($ids), '?'));
            $st = Database::pdo()->prepare("SELECT id FROM courses WHERE id IN ($in)"); $st->execute($ids);
            $found = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN) ?: []);
            if (count($found) !== count($ids)) return ['ok' => false, 'error' => 'One of those courses does not exist.'];
        }
        $m = self::trainingMap();
        if ($ids) $m[$level] = $ids; else unset($m[$level]);
        Database::metaSet(self::TRAINING_KEY, json_encode($m));
        if (class_exists('AdminAudit')) {
            try { AdminAudit::log('quest', 'training_set', 'level:' . $level, 'Courses ' . ($ids ? implode(',', $ids) : 'none'), null, 'user#' . (int) ($by['id'] ?? 0)); } catch (Throwable $e) {}
        }
        return ['ok' => true, 'courses' => $ids];
    }

    /** Required courses for $level, each with whether $uid holds its certificate. */
    public static function training(int $uid, string $level): array
    {
        $ids = self::trainingMap()[$level] ?? [];
        if (!$ids) return [];
        $in = implode(',', array_fill(0, count($ids), '?'));
        $titles = []; $held = [];
        try {
            $st = Database::pdo()->prepare("SELECT id, title, slug FROM courses WHERE id IN ($in)"); $st->execute($ids);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $c) $titles[(int) $c['id']] = ['title' => (string) $c['title'], 'slug' => (string) $c['slug']];
            $st = Database::pdo()->prepare("SELECT course_id, issued_at FROM certificates WHERE user_id = ? AND course_id IN ($in)");
            $st->execute(array_merge([$uid], $ids));
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $c) $held[(int) $c['course_id']] = substr((string) $c['issued_at'], 0, 10);
        } catch (Throwable $e) { /* no Academy tables on this install */ }
        $out = [];
        foreach ($ids as $id) {
            $out[] = ['id' => $id, 'title' => $titles[$id]['title'] ?? ('Course #' . $id), 'slug' => $titles[$id]['slug'] ?? '',
                      'done' => isset($held[$id]), 'on' => $held[$id] ?? ''];
        }
        return $out;
    }

    /** Titles of the required courses $uid has not finished for $level; [] when none are missing. */
    public static function trainingGap(int $uid, string $level): array
    {
        return array_values(array_map(static fn($c) => $c['title'], array_filter(self::training($uid, $level), static fn($c) => !$c['done'])));
    }

    /* ── facts ───────────────────────────────────────────────────── */

    /** Attendance, commitments and reports across $uid's whole time in circles. */
    public static function facts(int $uid): array
    {
        self::ensure();
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT s.attendance, COUNT(*) FROM mentor_sessions s JOIN mentorships m ON m.id = s.mentorship_id
            WHERE m.mentee_id = ? AND s.circle_session_id > 0 AND s.attendance IN ('attended','missed') GROUP BY s.attendance");
        $st->execute([$uid]);
        $att = ['attended' => 0, 'missed' => 0];
        foreach ($st->fetchAll(PDO::FETCH_NUM) ?: [] as [$k, $n]) $att[$k] = (int) $n;
        $st = $pdo->prepare("SELECT status, COUNT(*) FROM commitments WHERE member_id = ? AND status IN ('done','missed') GROUP BY status");
        $st->execute([$uid]);
        $cm = ['done' => 0, 'missed' => 0];
        foreach ($st->fetchAll(PDO::FETCH_NUM) ?: [] as [$k, $n]) $cm[$k] = (int) $n;
        $st = $pdo->prepare("SELECT id, session_label, recommendation, lead_id FROM influence_reports WHERE member_id = ? AND status = 'final' ORDER BY period_to DESC, id DESC");
        $st->execute([$uid]);
        $reports = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $pct = static fn(int $a, int $b) => ($a + $b) > 0 ? (int) round(100 * $a / ($a + $b)) : null;
        $place = Circles::placeOf($uid);
        $since = '';
        if ($place && $place['status'] === 'active') $since = substr((string) ($place['joined_at'] !== '' ? $place['joined_at'] : $place['created_at']), 0, 10);
        return [
            'in_circle' => $place && $place['status'] === 'active', 'circle_id' => $place ? (int) $place['circle_id'] : 0, 'since' => $since,
            'attended' => $att['attended'], 'missed' => $att['missed'], 'attendance_pct' => $pct($att['attended'], $att['missed']),
            'kept' => $cm['done'], 'not_kept' => $cm['missed'], 'commitments_pct' => $pct($cm['done'], $cm['missed']),
            'reports' => count($reports), 'latest_report' => $reports[0] ?? null,
        ];
    }

    /* ── the member's journey ────────────────────────────────────── */

    /** The eight stages for $uid, each done | current | ahead, with what the records show. */
    public static function journey(int $uid): array
    {
        self::ensure();
        $level = Levels::of($uid);
        $next = Levels::nextOf($level);
        $f = self::facts($uid);
        $nom = self::latestFor($uid);
        $live = $nom && in_array($nom['status'], ['open', 'reviewed', 'forwarded'], true) ? $nom : null;
        $promoted = $nom && in_array($nom['status'], ['promoted', 'deployed'], true) ? $nom : null;
        $leadsOpen = Circles::led($uid); // open circles only
        $trainLevel = $live ? (string) $live['to_level'] : (string) ($next ?? '');
        $train = $trainLevel !== '' ? self::training($uid, $trainLevel) : [];
        $lr = $f['latest_report'];

        $s = [];
        $s['formation'] = [
            // A promoted Lead has left the circle that formed them (Circles::endOutgrownPlace); it still counts.
            'done' => ($f['in_circle'] && ($f['attended'] > 0 || $f['reports'] > 0)) || (bool) $promoted,
            'shows' => $promoted && !$f['in_circle'] ? 'Formed in a circle: ' . $f['attended'] . ' session' . ($f['attended'] === 1 ? '' : 's') . ' attended, ' . $f['reports'] . ' final report' . ($f['reports'] === 1 ? '' : 's') . '.'
                : ($f['in_circle']
                ? ($f['since'] !== '' ? 'In a circle since ' . $f['since'] . '. ' : 'In a circle. ') . $f['attended'] . ' session' . ($f['attended'] === 1 ? '' : 's') . ' attended'
                  . ($f['attendance_pct'] !== null ? ' (' . $f['attendance_pct'] . '%; the guide is ' . self::GUIDE['attendance_pct'] . '%)' : '') . '.'
                : ($leadsOpen ? 'You lead ' . $leadsOpen[0]['name'] . '. This step counts the sessions you attend as a member of a circle led by another Lead.' : 'Not in a circle yet. Find one on this page.')),
        ];
        $s['evaluation'] = [
            'done' => $f['reports'] > 0 && $lr && $lr['recommendation'] === 'ready',
            'shows' => $f['reports'] === 0 ? 'No final Influence Report yet.'
                : $f['reports'] . ' final Influence Report' . ($f['reports'] === 1 ? '' : 's') . ' (the guide is ' . self::GUIDE['reports'] . '). Latest: '
                  . (InfluenceReports::RECOMMENDATIONS[(string) ($lr['recommendation'] ?? '')] ?? 'no recommendation') . '.'
                  . ($f['commitments_pct'] !== null ? ' Commitments kept: ' . $f['commitments_pct'] . '% (the guide is ' . self::GUIDE['commitments_pct'] . '%).' : ''),
        ];
        $s['nomination'] = [
            'done' => (bool) ($live || $promoted),
            'shows' => $live || $promoted ? 'Nominated by your Circle Lead for ' . Levels::labelOf((string) ($live ?: $promoted)['to_level']) . ' on ' . substr((string) ($live ?: $promoted)['created_at'], 0, 10) . '.'
                : 'Your Circle Lead nominates you once a report says you are ready.',
        ];
        $reviewed = ($live && in_array($live['status'], ['reviewed', 'forwarded'], true) && $live['verdict'] === 'support') || $promoted;
        $s['assessment'] = [
            'done' => (bool) $reviewed,
            'shows' => $reviewed ? 'An independent reviewer supported the nomination.'
                : ($live && $live['reviewer_id'] > 0 ? 'An independent reviewer is assessing it.' : ($live ? 'Waiting for the committee to name an independent reviewer.' : 'Someone outside your circle assesses you in practice.')),
        ];
        $missing = array_values(array_filter($train, static fn($c) => !$c['done']));
        $s['training'] = [
            'done' => (bool) $promoted || ($trainLevel !== '' && !$missing && ($live !== null)),
            'shows' => $trainLevel === '' ? 'You are at the top level.'
                : (!$train ? 'No courses are required for ' . Levels::labelOf($trainLevel) . ' yet.'
                    : count($train) - count($missing) . ' of ' . count($train) . ' required course' . (count($train) === 1 ? '' : 's') . ' finished for ' . Levels::labelOf($trainLevel) . '.'),
            'courses' => $train,
        ];
        $s['certification'] = [
            'done' => (bool) $promoted,
            'shows' => $promoted ? 'Promoted to ' . Levels::labelOf((string) $promoted['to_level']) . '.'
                : ($live && $live['status'] === 'forwarded' ? 'With the committee: one member recommends, a different one decides.' : 'The committee decides, two people, never one.'),
        ];
        $s['deployment'] = [
            'done' => (bool) $leadsOpen,
            'shows' => $leadsOpen ? 'You lead ' . $leadsOpen[0]['name'] . '.' : ($promoted ? 'Staff open your new circle and fill it from members waiting for one.' : 'A newly promoted Lead is given a circle of their own.'),
        ];
        $upper = false;
        if ($f['in_circle']) { $c = Circles::get($f['circle_id']); $upper = $c && (int) $c['lead_id'] !== $uid; }
        $s['development'] = [
            'done' => (bool) $leadsOpen && $upper,
            'shows' => $leadsOpen ? ($upper ? 'You also sit in a circle led by another Lead.' : 'You need a place in a circle led by another Lead; staff arrange it.')
                : 'Leads keep growing in a higher circle, with further training.',
        ];
        // The current stage is the first one not done; everything after it is ahead.
        $out = []; $seen = false; $n = 0;
        foreach (self::STAGES as $k => $label) {
            $n++;
            // In order: a stage counts as done only when every stage before it is.
            $state = $seen ? 'ahead' : ($s[$k]['done'] ? 'done' : 'current');
            if (!$s[$k]['done']) $seen = true;
            $out[] = ['key' => $k, 'n' => $n, 'label' => $label, 'state' => $state] + $s[$k];
        }
        return ['level' => $level, 'level_label' => Levels::labelOf($level), 'next' => $next, 'next_label' => $next ? Levels::labelOf($next) : '',
                'stages' => $out, 'facts' => $f, 'nomination' => $live ? self::publicView($live) : null];
    }

    /* ── nomination by the Lead ─────────────────────────────────── */

    private static function get(int $id): ?array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT * FROM circle_nominations WHERE id = ?'); $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public static function latestFor(int $memberId): ?array
    {
        self::ensure();
        $st = Database::pdo()->prepare("SELECT * FROM circle_nominations WHERE member_id = ? AND status <> 'withdrawn' ORDER BY id DESC LIMIT 1");
        $st->execute([$memberId]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private static function openFor(int $memberId): ?array
    {
        $st = Database::pdo()->prepare("SELECT * FROM circle_nominations WHERE member_id = ? AND status IN ('open','reviewed','forwarded') ORDER BY id DESC LIMIT 1");
        $st->execute([$memberId]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** What the member and their Lead may see: never the reviewer's name or note. */
    private static function publicView(array $n): array
    {
        return ['id' => (int) $n['id'], 'to_level' => (string) $n['to_level'], 'to_label' => Levels::labelOf((string) $n['to_level']),
                'status' => (string) $n['status'], 'has_reviewer' => (int) $n['reviewer_id'] > 0, 'created_at' => substr((string) $n['created_at'], 0, 10)];
    }

    /** Why $leadId may not nominate $memberId now, or null. */
    public static function whyCannotNominate(int $leadId, int $memberId): ?string
    {
        self::ensure();
        if ($leadId === $memberId) return 'You cannot nominate yourself.';
        $place = Circles::placeOf($memberId);
        $c = $place && $place['status'] === 'active' ? Circles::get((int) $place['circle_id']) : null;
        if (!$c || (int) $c['lead_id'] !== $leadId) return 'Only the member\'s own Circle Lead nominates them.';
        $next = Levels::nextOf(Levels::of($memberId));
        if ($next === null) return 'They are already at the top level.';
        if (self::openFor($memberId)) return 'They already have a nomination in progress.';
        $st = Database::pdo()->prepare("SELECT * FROM influence_reports WHERE member_id = ? AND status = 'final' ORDER BY period_to DESC, id DESC LIMIT 1");
        $st->execute([$memberId]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r || (string) $r['recommendation'] !== 'ready') return 'Their latest final Influence Report must say they are ready for the next level.';
        if (class_exists('QuestRecord') && !QuestRecord::holdsIntegrity($memberId)) return 'An integrity finding is open. It must be settled first.';
        return null;
    }

    public static function nominate(int $leadId, int $memberId, string $statement): array
    {
        if ($why = self::whyCannotNominate($leadId, $memberId)) return ['ok' => false, 'error' => $why];
        $statement = trim($statement);
        if (mb_strlen($statement) < self::STATEMENT_MIN) return ['ok' => false, 'error' => 'Say why they are ready: what you have seen them do, for each value (at least ' . self::STATEMENT_MIN . ' characters).'];
        $place = Circles::placeOf($memberId);
        $st = Database::pdo()->prepare("SELECT id FROM influence_reports WHERE member_id = ? AND status = 'final' ORDER BY period_to DESC, id DESC LIMIT 1");
        $st->execute([$memberId]);
        $from = Levels::of($memberId);
        $now = self::now();
        Database::pdo()->prepare('INSERT INTO circle_nominations (member_id, lead_id, circle_id, from_level, to_level, report_id, statement, status, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?)')
            ->execute([$memberId, $leadId, (int) $place['circle_id'], $from, (string) Levels::nextOf($from), (int) $st->fetchColumn(), mb_substr($statement, 0, self::MAX_TEXT), 'open', $now, $now]);
        $id = (int) Database::pdo()->lastInsertId();
        self::notify($memberId, 'Your Circle Lead has nominated you', 'Your Circle Lead has nominated you for ' . Levels::labelOf((string) Levels::nextOf($from))
            . '. An independent reviewer assesses you next, then the committee decides. You can follow it under "My leadership journey".');
        self::audit('nominate', $memberId, 'to ' . Levels::nextOf($from) . ' by user#' . $leadId);
        return ['ok' => true, 'id' => $id];
    }

    /** The Lead withdraws their own nomination before it reaches the committee. */
    public static function withdraw(int $leadId, int $id, string $note = ''): array
    {
        $n = self::get($id);
        if (!$n || (int) $n['lead_id'] !== $leadId) return ['ok' => false, 'error' => 'That is not your nomination.'];
        if (!in_array($n['status'], ['open', 'reviewed'], true)) return ['ok' => false, 'error' => 'It is with the committee now, so it cannot be withdrawn here.'];
        Database::pdo()->prepare("UPDATE circle_nominations SET status = 'withdrawn', closed_note = ?, updated_at = ? WHERE id = ?")->execute([mb_substr(trim($note), 0, 400), self::now(), $id]);
        self::audit('nominate_withdraw', (int) $n['member_id'], 'by the Lead');
        return ['ok' => true];
    }

    /** Nominations $leadId made that are still moving, for their circle page. */
    public static function byLead(int $leadId): array
    {
        self::ensure();
        $st = Database::pdo()->prepare("SELECT * FROM circle_nominations WHERE lead_id = ? AND status IN ('open','reviewed','forwarded') ORDER BY id DESC");
        $st->execute([$leadId]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $n) $out[(int) $n['member_id']] = self::publicView($n);
        return $out;
    }

    /* ── the independent reviewer ────────────────────────────────── */

    /**
     * Everyone in the member's circle chain: the member, their circle's members,
     * the nominating Lead, and every Lead above that Lead, up the circles.
     */
    public static function chainOf(array $n): array
    {
        $ids = [(int) $n['member_id'] => true, (int) $n['lead_id'] => true];
        $c = Circles::get((int) $n['circle_id']);
        if ($c) {
            $ids[(int) $c['lead_id']] = true;
            foreach (Circles::members((int) $c['id'], true) as $m) $ids[(int) ($m['user_id'] ?? $m['id'] ?? 0)] = true;
        }
        $who = (int) $n['lead_id'];
        for ($i = 0; $i < 12; $i++) {
            $p = Circles::placeOf($who);
            $up = $p && $p['status'] === 'active' ? Circles::get((int) $p['circle_id']) : null;
            if (!$up || isset($ids[(int) $up['lead_id']])) break;
            $ids[(int) $up['lead_id']] = true;
            $who = (int) $up['lead_id'];
        }
        unset($ids[0]);
        return array_keys($ids);
    }

    /** Why $reviewerId may not review nomination $n, or null. */
    public static function whyNotReviewer(array $n, int $reviewerId): ?string
    {
        if ($reviewerId <= 0) return 'Choose a reviewer.';
        $st = Database::pdo()->prepare("SELECT id, status FROM lms_users WHERE id = ?"); $st->execute([$reviewerId]);
        $u = $st->fetch(PDO::FETCH_ASSOC);
        if (!$u || (string) ($u['status'] ?? 'active') !== 'active') return 'No such active member.';
        if (in_array($reviewerId, self::chainOf($n), true)) return 'The reviewer must be outside the member\'s circle chain: not the member, their circle, their Lead or any Lead above.';
        if (self::rank(Levels::of($reviewerId)) < self::rank((string) $n['to_level'])) return 'The reviewer must already hold ' . Levels::labelOf((string) $n['to_level']) . ' or higher.';
        return null;
    }

    /** People who could review: active, at the level nominated for or higher, outside the chain. */
    public static function reviewerCandidates(int $id, int $limit = 40): array
    {
        $n = self::get($id);
        if (!$n) return [];
        $chain = array_flip(self::chainOf($n));
        $min = self::rank((string) $n['to_level']);
        $out = [];
        foreach (Database::pdo()->query("SELECT id, name FROM lms_users WHERE COALESCE(status,'active') = 'active' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC) ?: [] as $u) {
            $uid = (int) $u['id'];
            if (isset($chain[$uid])) continue;
            $lv = Levels::of($uid);
            if (self::rank($lv) < $min) continue;
            $out[] = ['id' => $uid, 'name' => (string) $u['name'], 'level' => $lv];
            if (count($out) >= $limit) break;
        }
        return $out;
    }

    public static function assignReviewer(array $by, int $id, int $reviewerId): array
    {
        if (!Conduct::canDecide($by)) return ['ok' => false, 'error' => 'Only the compliance committee or a superadmin names a reviewer.'];
        $n = self::get($id);
        if (!$n || $n['status'] !== 'open') return ['ok' => false, 'error' => 'That nomination is not waiting for a reviewer.'];
        if ((int) $by['id'] === (int) $n['member_id'] && !AdminRoles::alone((int) $by['id'], 'quest', 'Named the reviewer of their own nomination', 'nomination:' . $id)) return ['ok' => false, 'error' => 'This is about you, so somebody else must act on it.'];
        if ($why = self::whyNotReviewer($n, $reviewerId)) return ['ok' => false, 'error' => $why];
        Database::pdo()->prepare('UPDATE circle_nominations SET reviewer_id = ?, assigned_by = ?, updated_at = ? WHERE id = ?')
            ->execute([$reviewerId, (string) ($by['email'] ?? ('user#' . (int) $by['id'])), self::now(), $id]);
        self::notify($reviewerId, 'You have been asked to review a nomination', 'The committee has asked you to assess a member nominated for '
            . Levels::labelOf((string) $n['to_level']) . '. You are outside their circle, so your view is independent. Open your mentorship page to review it.');
        self::audit('nominate_reviewer', (int) $n['member_id'], 'reviewer user#' . $reviewerId);
        return ['ok' => true];
    }

    /** Nominations waiting for $uid's review, with what the reviewer needs to see. */
    public static function forReviewer(int $uid): array
    {
        self::ensure();
        $st = Database::pdo()->prepare("SELECT * FROM circle_nominations WHERE reviewer_id = ? AND status = 'open' ORDER BY id");
        $st->execute([$uid]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $n) $out[] = self::dossier($n);
        return $out;
    }

    /** The full picture of a nomination: for the reviewer and the committee only. */
    private static function dossier(array $n): array
    {
        $names = self::names([(int) $n['member_id'], (int) $n['lead_id'], (int) $n['reviewer_id']]);
        $f = self::facts((int) $n['member_id']);
        $c = Circles::get((int) $n['circle_id']);
        return ['id' => (int) $n['id'], 'member_id' => (int) $n['member_id'], 'member' => $names[(int) $n['member_id']] ?? '',
                'lead_id' => (int) $n['lead_id'], 'lead' => $names[(int) $n['lead_id']] ?? '', 'circle' => $c ? (string) $c['name'] : '',
                'from_level' => (string) $n['from_level'], 'to_level' => (string) $n['to_level'], 'to_label' => Levels::labelOf((string) $n['to_level']),
                'statement' => (string) $n['statement'], 'status' => (string) $n['status'], 'created_at' => substr((string) $n['created_at'], 0, 10),
                'reviewer_id' => (int) $n['reviewer_id'], 'reviewer' => $names[(int) $n['reviewer_id']] ?? '', 'verdict' => (string) $n['verdict'],
                'review_note' => (string) ($n['review_note'] ?? ''), 'rec_id' => (int) $n['rec_id'], 'deployed_circle_id' => (int) $n['deployed_circle_id'],
                'facts' => $f, 'training' => self::training((int) $n['member_id'], (string) $n['to_level']), 'guide' => self::GUIDE];
    }

    public static function review(int $reviewerId, int $id, string $verdict, string $note): array
    {
        $n = self::get($id);
        if (!$n || (int) $n['reviewer_id'] !== $reviewerId) return ['ok' => false, 'error' => 'You are not the reviewer of that nomination.'];
        if ($n['status'] !== 'open') return ['ok' => false, 'error' => 'It has already been reviewed.'];
        // Belt and braces: the chain may have changed since the reviewer was named.
        if ($why = self::whyNotReviewer($n, $reviewerId)) return ['ok' => false, 'error' => $why];
        if (!isset(self::VERDICTS[$verdict])) return ['ok' => false, 'error' => 'Support the nomination, or say not yet.'];
        $note = trim($note);
        if (mb_strlen($note) < self::REVIEW_MIN) return ['ok' => false, 'error' => 'Write what you assessed in practice, and what you found (at least ' . self::REVIEW_MIN . ' characters).'];
        $status = $verdict === 'support' ? 'reviewed' : 'declined';
        $st = Database::pdo()->prepare("UPDATE circle_nominations SET verdict = ?, review_note = ?, reviewed_at = ?, status = ?, updated_at = ? WHERE id = ? AND status = 'open'");
        $st->execute([$verdict, mb_substr($note, 0, self::MAX_TEXT), self::now(), $status, self::now(), $id]);
        if ($st->rowCount() !== 1) return ['ok' => false, 'error' => 'It has already been reviewed.'];
        if ($verdict === 'not_yet') {
            self::notify((int) $n['member_id'], 'Your nomination: not yet', 'An independent reviewer found you are not ready for '
                . Levels::labelOf((string) $n['to_level']) . ' yet. Your Circle Lead will talk it through with you and may nominate you again after your next report.');
            self::notify((int) $n['lead_id'], 'Your nomination: not yet', 'The independent reviewer did not support the nomination this time. Staff can share what they found with you.');
        }
        self::audit('nominate_review', (int) $n['member_id'], $verdict);
        return ['ok' => true, 'status' => $status];
    }

    /* ── to the committee ───────────────────────────────────────── */

    /**
     * Put a supported nomination to the committee as a QuestDesk recommendation, with
     * its evidence. A different committee member then assesses it (Art. V §3).
     */
    public static function forward(array $by, int $id): array
    {
        $n = self::get($id);
        if (!$n || $n['status'] !== 'reviewed' || $n['verdict'] !== 'support') return ['ok' => false, 'error' => 'Only a nomination the independent reviewer supported goes to the committee.'];
        if (in_array((int) $by['id'], [(int) $n['member_id'], (int) $n['lead_id'], (int) $n['reviewer_id']], true)) return ['ok' => false, 'error' => 'You had a part in this nomination, so somebody else puts it to the committee.'];
        if (Levels::of((int) $n['member_id']) !== (string) $n['from_level']) return ['ok' => false, 'error' => 'Their level has changed since they were nominated.'];
        $f = self::facts((int) $n['member_id']);
        $names = self::names([(int) $n['lead_id'], (int) $n['reviewer_id']]);
        $evidence = 'Circle of Influence nomination #' . (int) $n['id'] . '. Lead (' . ($names[(int) $n['lead_id']] ?? '') . '): ' . trim((string) $n['statement'])
            . ' | Independent reviewer (' . ($names[(int) $n['reviewer_id']] ?? '') . '): ' . trim((string) $n['review_note'])
            . ' | Records: ' . $f['reports'] . ' final report(s); attendance ' . ($f['attendance_pct'] ?? '—') . '%; commitments kept ' . ($f['commitments_pct'] ?? '—') . '%.';
        $r = QuestDesk::recommend((int) $n['member_id'], (string) $n['to_level'], $by, $evidence);
        if (empty($r['ok'])) return $r;
        Database::pdo()->prepare("UPDATE circle_nominations SET status = 'forwarded', rec_id = ?, updated_at = ? WHERE id = ?")->execute([(int) $r['id'], self::now(), $id]);
        self::audit('nominate_forward', (int) $n['member_id'], 'recommendation #' . (int) $r['id']);
        return ['ok' => true, 'rec_id' => (int) $r['id']];
    }

    /**
     * Called by QuestDesk when the committee decides recommendation $recId: on a
     * promote, on a decline, and when a review of a decline promotes after all.
     */
    public static function onDecision(int $recId, bool $promoted, string $note = ''): void
    {
        try {
            self::ensure();
            $st = Database::pdo()->prepare("SELECT * FROM circle_nominations WHERE rec_id = ? AND status IN ('forwarded','declined') ORDER BY id DESC LIMIT 1");
            $st->execute([$recId]);
            $n = $st->fetch(PDO::FETCH_ASSOC);
            if (!$n || $recId <= 0) return;
            Database::pdo()->prepare('UPDATE circle_nominations SET status = ?, closed_note = ?, updated_at = ? WHERE id = ?')
                ->execute([$promoted ? 'promoted' : 'declined', mb_substr($note, 0, 400), self::now(), (int) $n['id']]);
            if ($promoted) self::notify((int) $n['lead_id'], 'Someone you nominated was promoted', 'The committee promoted the member you nominated to '
                . Levels::labelOf((string) $n['to_level']) . '. Thank you for raising them.');
        } catch (Throwable $e) { error_log('[leadership] onDecision: ' . $e->getMessage()); }
    }

    /* ── deployment ─────────────────────────────────────────────── */

    /**
     * Open a circle for a newly promoted Lead and fill it from members waiting
     * for one at the level below, oldest account first. Leads never recruit
     * their own members (ADR 0013).
     */
    public static function deploy(array $by, int $id, string $name): array
    {
        if (!Conduct::canDecide($by)) return ['ok' => false, 'error' => 'Only the compliance committee or a superadmin deploys a new Lead.'];
        $n = self::get($id);
        if (!$n || $n['status'] !== 'promoted') return ['ok' => false, 'error' => 'Only a promoted nominee is deployed.'];
        $lead = (int) $n['member_id'];
        $gap = Circles::leadGap();
        $order = Levels::order();
        $lr = self::rank(Levels::of($lead));
        $level = $order[$lr - max(1, $gap)] ?? null;
        if ($level === null) return ['ok' => false, 'error' => 'There is no level below theirs for a circle to serve.'];
        $o = Circles::open($lead, ['name' => $name !== '' ? $name : 'New circle', 'level' => $level]);
        if (empty($o['ok'])) return $o;
        // Their old circle is for the level they have left. The place ends; the board then
        // flags them until staff give them a place in a circle led from above.
        Circles::endOutgrownPlace($lead, 'Promoted to ' . Levels::labelOf(Levels::of($lead)) . ' and deployed as a Circle Lead.');
        $cid = (int) $o['id'];
        $c = Circles::get($cid);
        $placed = [];
        foreach (Circles::unplaced((string) ($c['segment'] ?? 'org'), 500) as $u) {
            if (count($placed) >= Circles::size()) break;
            if ($u['level'] !== $level || $u['id'] === $lead) continue;
            $p = Circles::staffPlace($u['id'], $cid, (string) ($by['email'] ?? 'committee'));
            if (!empty($p['ok'])) $placed[] = $u['id'];
        }
        Database::pdo()->prepare("UPDATE circle_nominations SET status = 'deployed', deployed_circle_id = ?, updated_at = ? WHERE id = ?")->execute([$cid, self::now(), $id]);
        self::notify($lead, 'Your circle is open', 'Your new circle is open with ' . count($placed) . ' member' . (count($placed) === 1 ? '' : 's')
            . '. Schedule your first Influence Session from your mentorship page.');
        self::audit('deploy', $lead, 'circle #' . $cid . ', ' . count($placed) . ' placed');
        return ['ok' => true, 'circle_id' => $cid, 'placed' => $placed];
    }

    /* ── the committee's board ──────────────────────────────────── */

    /** Every nomination still moving, plus promoted ones waiting to be deployed. */
    public static function board(): array
    {
        self::ensure();
        $rows = Database::pdo()->query("SELECT * FROM circle_nominations WHERE status IN ('open','reviewed','forwarded','promoted') ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        return array_map(static fn($n) => self::dossier($n), $rows);
    }

    /* ── helpers ────────────────────────────────────────────────── */

    private static function names(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) return [];
        $in = implode(',', array_fill(0, count($ids), '?'));
        $st = Database::pdo()->prepare("SELECT id, name FROM lms_users WHERE id IN ($in)"); $st->execute($ids);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) $out[(int) $r['id']] = (string) $r['name'];
        return $out;
    }

    private static function audit(string $action, int $memberId, string $detail): void
    {
        if (!class_exists('AdminAudit')) return;
        try { AdminAudit::log('mentorship', $action, 'member#' . $memberId, $detail); } catch (Throwable $e) {}
    }

    private static function notify(int $userId, string $subject, string $line): void
    {
        if (class_exists('Notifications')) {
            try { Notifications::push($userId, 'info', $subject, mb_substr($line, 0, 590), '/coi/#journey', 'lpath:' . md5($subject . $line)); } catch (Throwable $e) {}
        }
        if (!class_exists('Mailer')) return;
        try {
            $st = Database::pdo()->prepare('SELECT name, email FROM lms_users WHERE id = ?'); $st->execute([$userId]);
            $u = $st->fetch(PDO::FETCH_ASSOC);
            if (!$u || !filter_var((string) $u['email'], FILTER_VALIDATE_EMAIL)) return;
            $site = defined('SITE_URL') ? rtrim((string) SITE_URL, '/') : 'https://afrovanguard.org.ng';
            $html = Mailer::shell('Circle of Influence', ['Hi ' . htmlspecialchars((string) $u['name'], ENT_QUOTES, 'UTF-8') . ',', htmlspecialchars($line, ENT_QUOTES, 'UTF-8')],
                ['text' => 'Open your mentorship page', 'url' => $site . '/coi/#journey']);
            Mailer::send((string) $u['email'], $subject, $html);
        } catch (Throwable $e) { error_log('[leadership] notify: ' . $e->getMessage()); }
    }
}
