<?php
/**
 * lib/InfluenceJournal.php — COI Phase 4: territories and the Influence Journal (ADR 0016).
 *
 * Territories are the ten places a Vanguard's influence reaches. A member
 * picks the ones that apply to them; a commitment and a journal entry can each
 * carry one. Nothing is scored, here or anywhere, for a territory a member did
 * not pick.
 *
 * The journal has three kinds of entry, chosen when writing and changeable by
 * the author only:
 *   private   — the author alone. Never returned to anyone else, staff included.
 *   lead      — the author and the Circle Lead they had when they chose it,
 *               while they are still in that Lead's circle.
 *   shareable — as `lead`, and staff may use it as an impact story. Needs the
 *               author's consent for that entry; changing the kind withdraws it.
 *
 * Kept apart from the Vanguard Diary (lib/DiaryJournal.php): the Diary is a
 * publishing pipeline into the public site; nothing here is ever published.
 */
declare(strict_types=1);

final class InfluenceJournal
{
    public const TERRITORIES = [
        'self'        => 'Self',
        'family'      => 'Family',
        'friends'     => 'Friends',
        'school'      => 'School',
        'workplace'   => 'Workplace',
        'career'      => 'Career',
        'business'    => 'Business',
        'environment' => 'Environment',
        'community'   => 'Community',
        'africa'      => 'Africa',
    ];
    public const KINDS = ['private', 'lead', 'shareable'];
    public const KIND_LABELS = ['private' => 'Only me', 'lead' => 'Me and my Circle Lead', 'shareable' => 'Shareable story'];
    public const MIN_BODY = 10;
    public const MAX_BODY = 5000;

    private static bool $ready = false;

    public static function ensure(): void
    {
        if (self::$ready) return; self::$ready = true;
        Commitments::ensure();
        Circles::ensure();
        $pdo = Database::pdo();
        Database::execSchema($pdo, "CREATE TABLE IF NOT EXISTS member_territories (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL DEFAULT 0,
            territory VARCHAR(16) NOT NULL DEFAULT '',
            created_at VARCHAR(32) NOT NULL DEFAULT ''
        )");
        Database::execSchema($pdo, "CREATE TABLE IF NOT EXISTS influence_journal (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            author_id INTEGER NOT NULL DEFAULT 0,
            kind VARCHAR(12) NOT NULL DEFAULT 'private',
            lead_id INTEGER NOT NULL DEFAULT 0,
            territory VARCHAR(16) NOT NULL DEFAULT '',
            commitment_id INTEGER NOT NULL DEFAULT 0,
            body TEXT NOT NULL,
            consent_at VARCHAR(32) NOT NULL DEFAULT '',
            created_at VARCHAR(32) NOT NULL DEFAULT '',
            updated_at VARCHAR(32) NOT NULL DEFAULT ''
        )");
        foreach (['CREATE UNIQUE INDEX IF NOT EXISTS ux_member_territory ON member_territories(user_id, territory)',
                  'CREATE INDEX IF NOT EXISTS ix_ijournal_author ON influence_journal(author_id, created_at)',
                  'CREATE INDEX IF NOT EXISTS ix_ijournal_lead ON influence_journal(lead_id, kind)'] as $ix) {
            try { Database::execSchema($pdo, $ix); } catch (Throwable $e) {}
        }
        try {
            if (!Database::columnExists('commitments', 'territory')) $pdo->exec("ALTER TABLE commitments ADD COLUMN territory VARCHAR(16) NOT NULL DEFAULT ''");
        } catch (Throwable $e) { /* already there */ }
    }

    private static function now(): string { return gmdate('Y-m-d H:i:s'); }

    public static function label(string $t): string { return self::TERRITORIES[$t] ?? ''; }

    /* ── territories ───────────────────────────────────────────── */

    /** The territories this member picked, in the framework's order. */
    public static function territoriesOf(int $uid): array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT territory FROM member_territories WHERE user_id = ?');
        $st->execute([$uid]);
        $mine = array_flip(array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN) ?: []));
        return array_values(array_filter(array_keys(self::TERRITORIES), fn ($k) => isset($mine[$k])));
    }

    /** Replace the member's territories. Unknown keys are refused, not dropped. */
    public static function setTerritories(int $uid, array $keys): array
    {
        self::ensure();
        if ($uid <= 0) return ['ok' => false, 'error' => 'Sign in first.'];
        $keys = array_values(array_unique(array_map(fn ($k) => strtolower(trim((string) $k)), $keys)));
        foreach ($keys as $k) if (!isset(self::TERRITORIES[$k])) return ['ok' => false, 'error' => 'That is not one of the ten territories.'];
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            $pdo->prepare('DELETE FROM member_territories WHERE user_id = ?')->execute([$uid]);
            $ins = $pdo->prepare('INSERT INTO member_territories (user_id, territory, created_at) VALUES (?,?,?)');
            foreach ($keys as $k) $ins->execute([$uid, $k, self::now()]);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            error_log('[journal] territories: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Could not save your territories. Try again.'];
        }
        return ['ok' => true, 'territories' => self::territoriesOf($uid)];
    }

    /** Null when $t may be used for $uid's records, else why not. '' (none) is always allowed. */
    /** Why $t cannot be used on $uid's commitments or entries, or null. */
    public static function territoryError(int $uid, string $t): ?string
    {
        self::ensure();
        return self::whyNotTerritory($uid, strtolower(trim($t)));
    }

    private static function whyNotTerritory(int $uid, string $t): ?string
    {
        if ($t === '') return null;
        if (!isset(self::TERRITORIES[$t])) return 'That is not one of the ten territories.';
        $mine = self::territoriesOf($uid);
        if ($mine && !in_array($t, $mine, true)) return 'Add ' . self::TERRITORIES[$t] . ' to your territories first.';
        return null;
    }

    /** Tag a commitment with a territory. The member, or whoever may manage it (their Lead for a circle commitment). */
    public static function tagCommitment(int $actorId, int $commitmentId, string $territory): array
    {
        self::ensure();
        $c = Commitments::get($commitmentId);
        if (!$c) return ['ok' => false, 'error' => 'That commitment was not found.'];
        $owner = (int) $c['member_id'];
        if ($actorId !== $owner && !Commitments::canManage($actorId, $c)) return ['ok' => false, 'error' => 'Only the member or the person who answers for this commitment can tag it.'];
        $territory = strtolower(trim($territory));
        if (($why = self::whyNotTerritory($owner, $territory)) !== null) return ['ok' => false, 'error' => $why];
        Database::pdo()->prepare('UPDATE commitments SET territory = ?, updated_at = ? WHERE id = ?')->execute([$territory, self::now(), $commitmentId]);
        return ['ok' => true, 'territory' => $territory];
    }

    /* ── the journal ───────────────────────────────────────────── */

    /** The Lead of the circle the member is active in, or 0. */
    public static function leadOf(int $uid): int
    {
        $p = Circles::placeOf($uid);
        if (!$p || $p['status'] !== 'active') return 0;
        $c = Circles::get((int) $p['circle_id']);
        return $c && $c['status'] === 'open' ? (int) $c['lead_id'] : 0;
    }

    /** Validate the parts of an entry. Returns [error|null, normalised fields]. */
    private static function check(int $uid, array $in): array
    {
        $kind = (string) ($in['kind'] ?? 'private');
        if (!in_array($kind, self::KINDS, true)) return ['Choose who can see this entry.', []];
        $body = trim(str_replace("\r\n", "\n", (string) ($in['body'] ?? '')));
        $len = mb_strlen($body);
        if ($len < self::MIN_BODY) return ['Write a little more: at least ' . self::MIN_BODY . ' characters.', []];
        if ($len > self::MAX_BODY) return ['That entry is too long. Keep it under ' . self::MAX_BODY . ' characters.', []];
        $territory = strtolower(trim((string) ($in['territory'] ?? '')));
        if (($why = self::whyNotTerritory($uid, $territory)) !== null) return [$why, []];
        $cid = (int) ($in['commitment_id'] ?? 0);
        if ($cid > 0) {
            $c = Commitments::get($cid);
            if (!$c || (int) $c['member_id'] !== $uid) return ['You can only link an entry to your own commitment.', []];
        }
        $lead = 0;
        if ($kind !== 'private') {
            $lead = self::leadOf($uid);
            if ($lead <= 0) return [Circles::led($uid)
                ? 'You lead your circle but sit in no circle led by another Lead yet, so there is nobody above you to share this with. Keep it to yourself for now.'
                : 'You are not in a circle, so there is no Lead to share this with. Keep it to yourself for now.', []];
        }
        if ($kind === 'shareable' && empty($in['consent'])) return ['Tick the box to agree before marking this a shareable story.', []];
        return [null, ['kind' => $kind, 'body' => $body, 'territory' => $territory, 'commitment_id' => max(0, $cid), 'lead_id' => $lead]];
    }

    public static function write(int $uid, array $in): array
    {
        self::ensure();
        if ($uid <= 0) return ['ok' => false, 'error' => 'Sign in first.'];
        [$err, $f] = self::check($uid, $in);
        if ($err !== null) return ['ok' => false, 'error' => $err];
        $now = self::now();
        Database::pdo()->prepare('INSERT INTO influence_journal (author_id, kind, lead_id, territory, commitment_id, body, consent_at, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?)')
            ->execute([$uid, $f['kind'], $f['lead_id'], $f['territory'], $f['commitment_id'], $f['body'], $f['kind'] === 'shareable' ? $now : '', $now, $now]);
        return ['ok' => true, 'id' => (int) Database::pdo()->lastInsertId(), 'kind' => $f['kind']];
    }

    /** The author's own entry, or null. */
    private static function own(int $uid, int $id): ?array
    {
        $st = Database::pdo()->prepare('SELECT * FROM influence_journal WHERE id = ? AND author_id = ?');
        $st->execute([$id, $uid]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * Edit an entry. Author only. Leaving `shareable` withdraws consent; moving
     * to it needs consent again. Moving to `lead` or `shareable` names the Lead
     * the member has now.
     */
    public static function update(int $uid, int $id, array $in): array
    {
        self::ensure();
        $row = self::own($uid, $id);
        if (!$row) return ['ok' => false, 'error' => 'That entry was not found.'];
        $merged = ['kind' => $in['kind'] ?? $row['kind'], 'body' => $in['body'] ?? $row['body'],
                   'territory' => $in['territory'] ?? $row['territory'], 'commitment_id' => $in['commitment_id'] ?? $row['commitment_id'],
                   'consent' => $in['consent'] ?? ($row['kind'] === 'shareable' && ($in['kind'] ?? 'shareable') === 'shareable')];
        // Keeping the same kind keeps the Lead it was written for; the check only needs one to exist when it changes.
        $sameShared = $merged['kind'] === $row['kind'] && $row['kind'] !== 'private';
        if ($sameShared) {
            $merged2 = $merged; $merged2['kind'] = 'private';
            [$err, $f] = self::check($uid, $merged2);
            if ($err === null) { $f['kind'] = $row['kind']; $f['lead_id'] = (int) $row['lead_id']; }
        } else {
            [$err, $f] = self::check($uid, $merged);
        }
        if ($err !== null) return ['ok' => false, 'error' => $err];
        $consent = $f['kind'] === 'shareable' ? ($row['kind'] === 'shareable' && $row['consent_at'] !== '' ? $row['consent_at'] : self::now()) : '';
        Database::pdo()->prepare('UPDATE influence_journal SET kind = ?, lead_id = ?, territory = ?, commitment_id = ?, body = ?, consent_at = ?, updated_at = ? WHERE id = ? AND author_id = ?')
            ->execute([$f['kind'], $f['lead_id'], $f['territory'], $f['commitment_id'], $f['body'], $consent, self::now(), $id, $uid]);
        return ['ok' => true, 'id' => $id, 'kind' => $f['kind']];
    }

    /** Delete an entry for good. Author only. */
    public static function delete(int $uid, int $id): array
    {
        self::ensure();
        if (!self::own($uid, $id)) return ['ok' => false, 'error' => 'That entry was not found.'];
        Database::pdo()->prepare('DELETE FROM influence_journal WHERE id = ? AND author_id = ?')->execute([$id, $uid]);
        return ['ok' => true];
    }

    private static function shape(array $r): array
    {
        return ['id' => (int) $r['id'], 'kind' => (string) $r['kind'], 'kind_label' => self::KIND_LABELS[$r['kind']] ?? '',
                'territory' => (string) $r['territory'], 'territory_label' => self::label((string) $r['territory']),
                'commitment_id' => (int) $r['commitment_id'], 'commitment' => (string) ($r['commitment_title'] ?? ''),
                'body' => (string) $r['body'], 'created_at' => (string) $r['created_at'], 'updated_at' => (string) $r['updated_at']];
    }

    /** All of the author's entries, newest first, optionally one territory. */
    public static function mine(int $uid, string $territory = '', int $limit = 100): array
    {
        self::ensure();
        $sql = 'SELECT j.*, c.title AS commitment_title FROM influence_journal j LEFT JOIN commitments c ON c.id = j.commitment_id WHERE j.author_id = ?';
        $args = [$uid];
        if ($territory !== '' && isset(self::TERRITORIES[$territory])) { $sql .= ' AND j.territory = ?'; $args[] = $territory; }
        $st = Database::pdo()->prepare($sql . ' ORDER BY j.created_at DESC, j.id DESC LIMIT ' . max(1, min(500, $limit)));
        $st->execute($args);
        return array_map([self::class, 'shape'], $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /**
     * What a Lead may read of one member's journal: entries the member chose to
     * share with this Lead, while the member is still in this Lead's circle.
     * Null when the reader is not that member's Lead now.
     */
    public static function forLead(int $leadId, int $memberId): ?array
    {
        self::ensure();
        if ($leadId <= 0 || $memberId === $leadId || self::leadOf($memberId) !== $leadId) return null;
        $st = Database::pdo()->prepare("SELECT j.*, c.title AS commitment_title FROM influence_journal j LEFT JOIN commitments c ON c.id = j.commitment_id
            WHERE j.author_id = ? AND j.lead_id = ? AND j.kind IN ('lead','shareable') ORDER BY j.created_at DESC, j.id DESC LIMIT 200");
        $st->execute([$memberId, $leadId]);
        return array_map([self::class, 'shape'], $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /** How many entries each member of the Lead's circles shared with them. */
    public static function sharedCounts(int $leadId): array
    {
        self::ensure();
        $st = Database::pdo()->prepare("SELECT author_id, COUNT(*) FROM influence_journal WHERE lead_id = ? AND kind IN ('lead','shareable') GROUP BY author_id");
        $st->execute([$leadId]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_NUM) ?: [] as [$a, $n]) if (self::leadOf((int) $a) === $leadId) $out[(int) $a] = (int) $n;
        return $out;
    }

    /** Shareable stories with consent, for staff (impact stories). Never private or lead-only entries. */
    public static function stories(int $limit = 100): array
    {
        self::ensure();
        $st = Database::pdo()->prepare("SELECT j.*, u.name AS author_name FROM influence_journal j JOIN lms_users u ON u.id = j.author_id
            WHERE j.kind = 'shareable' AND j.consent_at <> '' ORDER BY j.consent_at DESC, j.id DESC LIMIT " . max(1, min(500, $limit)));
        $st->execute();
        return array_map(function ($r) {
            $s = self::shape($r);
            unset($s['commitment_id'], $s['commitment']);
            $s['author'] = (string) $r['author_name'];
            $s['consent_at'] = (string) $r['consent_at'];
            return $s;
        }, $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /** Per territory the member picked: commitments (open/kept/missed) and journal entries. For the report (Phase 5). */
    public static function summary(int $uid): array
    {
        self::ensure();
        $pdo = Database::pdo();
        $out = [];
        foreach (self::territoriesOf($uid) as $t) $out[$t] = ['label' => self::TERRITORIES[$t], 'open' => 0, 'done' => 0, 'missed' => 0, 'entries' => 0];
        $st = $pdo->prepare("SELECT territory, status, COUNT(*) FROM commitments WHERE member_id = ? AND territory <> '' GROUP BY territory, status");
        $st->execute([$uid]);
        foreach ($st->fetchAll(PDO::FETCH_NUM) ?: [] as [$t, $s, $n]) {
            if (!isset($out[$t])) continue;
            $k = $s === 'done' ? 'done' : ($s === 'missed' ? 'missed' : ($s === 'open' ? 'open' : null));
            if ($k) $out[$t][$k] += (int) $n;
        }
        $st = $pdo->prepare("SELECT territory, COUNT(*) FROM influence_journal WHERE author_id = ? AND territory <> '' GROUP BY territory");
        $st->execute([$uid]);
        foreach ($st->fetchAll(PDO::FETCH_NUM) ?: [] as [$t, $n]) if (isset($out[$t])) $out[$t]['entries'] = (int) $n;
        return $out;
    }
}
