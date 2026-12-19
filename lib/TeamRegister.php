<?php
/**
 * lib/TeamRegister.php — the Leadership & Personnel Register (leadership,
 * 2026-12-09), put on the People page once.
 *
 * Each row: name, the role as the register words it, and where the person sits
 * (AV_TEAM_STRUCTURE body + office). Rows are curated (synced = 0, active = 1),
 * so they are public, as every hand-curated row is (av_team_listable()).
 *
 * ── THE RIGHT PERSON, THE RIGHT ACCOUNT ─────────────────────────────────────
 * An existing row is updated, never duplicated. A row is the same person when:
 *   1. its email is the account this register names (ACCOUNTS below: the six
 *      people the founding-members seed, lib/MemberSeed.php, already put on
 *      the system with their sign-in addresses); or
 *   2. its name has the same words in any order ("Muhammed Ohunene" is
 *      "Ohunene Muhammed"), ignoring the titles Van., Dr., Mr., Mrs., Miss.
 * Only the place, role and tier are written; a photo, bio or socials stay.
 *
 * A person with no row gets one. Their email is set when ACCOUNTS names it, or
 * when exactly ONE account carries the same name words (two words or more); two
 * or more matching accounts are left unlinked (reported, never guessed).
 *
 * Runs once on the first web request (claimed in app_meta), like MemberSeed;
 * an admin can re-run it (`team_register` in admin/api.php). Idempotent.
 */
declare(strict_types=1);

final class TeamRegister
{
    public const META = 'seed_team_register_v1';
    /** Later additions run once on their own, so a site already seeded gets them without re-running the register. */
    public const META_TRUSTEES = 'seed_team_register_trustees_v1';

    /** Registered Trustees added after the first register (same shape as PEOPLE). None now:
     *  the two seeded on 15 Dec 2026 were taken back off (see REMOVED). */
    public const TRUSTEES = [];

    /** Seeded rows withdrawn at the organisation's request: taken off once, then never seeded again.
     *  Only the seeded row goes (that name, trustees, trustee); anyone else of a similar name stays. */
    public const META_REMOVED = 'unseed_team_register_trustees_v1';
    public const REMOVED = ['Pastor Yemisi Israel', 'Dr. Yemi'];

    /** Register name (normalised words) => the account it belongs to. */
    public const ACCOUNTS = [
        'babatunde adeola'      => 'boja@afrovanguard.org.ng',
        'anuoluwapo ogunbanjo'  => 'anu@afrovanguard.org.ng',
        'ujagbe onofua'         => 'ujagbe@afrovanguard.org.ng',
        'muhammed ohunene'      => 'ohunene@afrovanguard.org.ng',   // MemberSeed: "Ohunene Muhammed"
        'eleyinmi oluwaseun'    => 'seun@afrovanguard.org.ng',      // MemberSeed: "Josiah Eleyinmi"
        'godwin imaobong'       => 'imabong@afrovanguard.org.ng',   // MemberSeed: "Divine-Joy Godwin"
    ];

    /** [name, role as worded, body, office, tier] — in the register's order. */
    public const PEOPLE = [
        // 1. Executive leadership
        ['Babatunde Adeola', 'Chief Servant', 'executive', 'president', 'management'],
        ['Anuoluwapo Ogunbanjo', 'Chief Financial Officer (CFO)', 'executive', 'cfo', 'management'],
        ['Ujagbe Onofua', 'Chief Operating Officer (COO)', 'executive', 'coo', 'management'],
        // 2. Board of Directors
        ['Modinat Tijani', 'Board Director', 'board', 'director', 'director'],
        // 3. Compliance & systems administration (the Executive's office; no Chief Officer title)
        ['Muhammed Ohunene', 'Compliance Officer', 'executive', '', 'management'],
        ['Eleyinmi Oluwaseun', 'Systems Lead', 'executive', '', 'management'],
        ['Godwin Imaobong', 'Finance Administrator', 'executive', '', 'management'],
        // 4. Street-to-Stardom
        ['Adetayo Adeyemo', 'Patron, Street-to-Stardom', 'sts', 'patron', 'patron'],
        ['Esther Nkechukwuyerem Sodade', 'Project Director', 'sts', 'project-director', 'director'],
        ['Olajumoke Valentina Olaosebikan', 'Deputy Director', 'sts', 'deputy-director', 'director'],
        ['Omolola Adefuye', 'Volunteer Coordinator', 'sts', 'volunteer-coordinator', 'volunteer'],
        ['Gbemisola Jaiyesimi', 'Communications Manager', 'sts', 'communications', 'volunteer'],
        ['Rhodar Ojo', 'Financial Officer', 'sts', 'finance', 'volunteer'],
        ['Famous Falade', 'Communications Officer', 'sts', 'communications', 'volunteer'],
        ['Simeon', 'Programme Officer', 'sts', 'officer', 'volunteer'],
        ['Agu Jachike', 'Programme Officer', 'sts', 'officer', 'volunteer'],
        ['Adenike Faith', 'Volunteer Coordinator', 'sts', 'volunteer-coordinator', 'volunteer'],
        ['Jennifer Arinze', 'Safeguarding Personnel', 'sts', 'safeguarding', 'volunteer'],
        ['Temitope Adebayo', 'Volunteer', 'sts', 'volunteer', 'volunteer'],
        ['Esther Oluwasanmi', 'Volunteer', 'sts', 'volunteer', 'volunteer'],
        ['Egbe Victoria', 'Volunteer', 'sts', 'volunteer', 'volunteer'],
        ['Bushrah Olasode', 'Volunteer', 'sts', 'volunteer', 'volunteer'],
        ['Joseph', 'Volunteer', 'sts', 'volunteer', 'volunteer'],
        ['Kehinde', 'Volunteer', 'sts', 'volunteer', 'volunteer'],
        ['Christiana', 'Volunteer', 'sts', 'volunteer', 'volunteer'],
        ['Talabi Oluwaseyi', 'Volunteer', 'sts', 'volunteer', 'volunteer'],
        ['Chidozie Bright', 'Relationship Officer', 'sts', 'relationship', 'volunteer'],
        // 5. Africa GATES
        ['Ife Salako', 'Patron, Africa GATES', 'gates', 'patron', 'patron'],
        ['Olufunmilayo Agbeniyi', 'Project Director', 'gates', 'project-director', 'director'],
        ['Chidozie Benedict Offor', 'Finance Officer', 'gates', 'finance', 'volunteer'],
        ['Cassandra Nkwoporo', 'Volunteer Coordinator', 'gates', 'volunteer-coordinator', 'volunteer'],
        ['Uduak Effiong', 'Project Administrator', 'gates', 'administrator', 'volunteer'],
        ['Blessing Willie', 'Communications', 'gates', 'communications', 'volunteer'],
        ['Kogbe Benjamin Vioh', 'Communications', 'gates', 'communications', 'volunteer'],
        ['Lawal Motunrayo Adeola', 'Programme Officer', 'gates', 'officer', 'volunteer'],
        ['Moshood Maryam', 'Volunteer', 'gates', 'volunteer', 'volunteer'],
        ['Olowogaba Yetunde', 'Volunteer', 'gates', 'volunteer', 'volunteer'],
        ['Oludipe Olamiposi', 'Safeguarding Officer', 'gates', 'safeguarding', 'volunteer'],
        ['Victory Monjolajesu Thomas', 'Volunteer', 'gates', 'volunteer', 'volunteer'],
        // 6. Next Generation Genius Club (runs at the CACENTREs; NGG is not a body of its own)
        ['Arit Olukoya', 'Club Mentor, Next Generation Genius Club', 'cacentre', 'mentor', 'volunteer'],
        ['Ayoade Nasrat Olusola', 'Club Mentor, Next Generation Genius Club', 'cacentre', 'mentor', 'volunteer'],
        ['Adejoke Bidemi Adeshina', 'Club Mentor, Next Generation Genius Club', 'cacentre', 'mentor', 'volunteer'],
        ['Glory Adetutu Oluwaseesin', 'Club Mentor, Next Generation Genius Club', 'cacentre', 'mentor', 'volunteer'],
        ['Basirat Iyabode Awolaja', 'Centre Coordinator, CACENTRE Egbeda', 'cacentre', 'coordinator', 'volunteer'],
        ['Solomon Afuwape', 'Disciplinary Officer, Next Generation Genius Club', 'cacentre', 'discipline', 'volunteer'],
        ['Olaniyi Serah Bunmi', 'Club Instructor, Next Generation Genius Club', 'cacentre', 'instructor', 'volunteer'],
        // 7. Afrovanguard Academy
        ['Dr. Adetunji Adesesan', 'Patron, Afrovanguard Academy', 'academy', 'patron', 'patron'],
        ['Emmanuel Onuche', 'Afrovanguard Academy', 'academy', '', 'volunteer'],
        ['Dann Nathan Unuabona', 'Afrovanguard Academy', 'academy', '', 'volunteer'],
        // 8. Techome
        ['Emmanuel Ojo', 'Patron, Techome', 'techome', 'patron', 'patron'],
    ];

    /** Lower-case words, titles dropped, sorted: the same person in any word order. */
    public static function key(string $name): string
    {
        $w = preg_split('/[^a-z0-9]+/', strtolower($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $w = array_values(array_diff($w, ['van', 'dr', 'mr', 'mrs', 'miss', 'ms', 'prof', 'chief', 'pastor', 'rev']));
        sort($w);
        return implode(' ', $w);
    }

    public static function boot(): void
    {
        self::bootOne(self::META, self::PEOPLE, 0);
        self::bootOne(self::META_TRUSTEES, self::TRUSTEES, 1000);
        self::unseed();
    }

    /** Takes the withdrawn seeded rows off the People page, once. @return int rows removed */
    public static function unseed(): int
    {
        try {
            if (str_starts_with((string) (Database::metaGet(self::META_REMOVED) ?? ''), 'done')) return 0;
            $pdo = Database::pdo();
            av_team_ensure($pdo);
            $in = implode(',', array_fill(0, count(self::REMOVED), '?'));
            $st = $pdo->prepare("DELETE FROM team WHERE body = 'trustees' AND office = 'trustee' AND name IN ($in)");
            $st->execute(self::REMOVED);
            $n = $st->rowCount();
            Database::metaSet(self::META_REMOVED, 'done ' . gmdate('c') . ' · ' . $n . ' removed');
            return $n;
        } catch (Throwable $e) {
            error_log('[team-register] unseed: ' . $e->getMessage());
            return 0;
        }
    }

    private static function bootOne(string $meta, array $people, int $base): void
    {
        try {
            $state = (string) (Database::metaGet($meta) ?? '');
            if (str_starts_with($state, 'done') || str_starts_with($state, 'claimed') || substr_count($state, 'failed') >= 3) return;
            Database::metaSet($meta, 'claimed ' . gmdate('c'));
            $r = self::run('seed', $people, $base);
            Database::metaSet($meta, 'done ' . gmdate('c') . ' · ' . $r['added'] . ' added, ' . $r['updated'] . ' updated, ' . $r['linked'] . ' linked');
        } catch (Throwable $e) {
            error_log('[team-register] ' . $e->getMessage());
            try { Database::metaSet($meta, trim($state . ' failed')); } catch (Throwable $e2) {}
        }
    }

    /** @return array{ok:bool, added:int, updated:int, linked:int, unlinked:list<string>, ambiguous:list<string>} */
    public static function run(string $actor = 'seed', ?array $people = null, int $base = 0): array
    {
        $people ??= array_merge(self::PEOPLE, self::TRUSTEES);
        $pdo = Database::pdo();
        av_team_ensure($pdo);
        $rows = $pdo->query('SELECT id, name, email FROM team')->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $byEmail = []; $byName = [];
        foreach ($rows as $r) {
            if (trim((string) $r['email']) !== '') $byEmail[strtolower(trim((string) $r['email']))] = (int) $r['id'];
            $byName[self::key((string) $r['name'])][] = (int) $r['id'];
        }
        $accounts = [];
        foreach ($pdo->query("SELECT name, email FROM lms_users WHERE status = 'active'")->fetchAll(PDO::FETCH_ASSOC) ?: [] as $u) {
            $accounts[self::key((string) $u['name'])][] = strtolower(trim((string) $u['email']));
        }
        $out = ['ok' => true, 'added' => 0, 'updated' => 0, 'linked' => 0, 'unlinked' => [], 'ambiguous' => []];
        $pos = $base;
        foreach ($people as [$name, $role, $body, $office, $tier]) {
            $pos += 10;
            $k = self::key($name);
            $email = self::ACCOUNTS[$k] ?? '';
            // By name only with two words or more: a lone "Joseph" is not enough to pick an account.
            $multi = str_contains($k, ' ');
            if ($email === '' && $multi && count($accounts[$k] ?? []) === 1) $email = $accounts[$k][0];
            elseif ($email === '' && $multi && count($accounts[$k] ?? []) > 1) $out['ambiguous'][] = $name;

            $id = ($email !== '' ? ($byEmail[$email] ?? 0) : 0) ?: (count($byName[$k] ?? []) === 1 ? $byName[$k][0] : 0);
            $display = (string) preg_replace('/^\s*Van\.\s*/i', '', $name);
            if ($id > 0) {
                $set = 'name = ?, role = ?, body = ?, office = ?, tier = ?, synced = 0, active = 1, position = ?';
                $args = [$display, $role, $body, $office, $tier, $pos];
                if ($email !== '') { $set .= ', email = ?'; $args[] = $email; }
                $args[] = $id;
                $pdo->prepare("UPDATE team SET $set WHERE id = ?")->execute($args);
                $out['updated']++;
            } else {
                $pdo->prepare('INSERT INTO team (name, role, tier, body, office, email, grp, synced, active, position, created_at) VALUES (?,?,?,?,?,?,?,0,1,?,?)')
                    ->execute([$display, $role, $tier, $body, $office, $email, av_team_body_label($body), $pos, gmdate('Y-m-d H:i:s')]);
                $id = (int) $pdo->lastInsertId();
                $byName[$k] = [$id];
                $out['added']++;
            }
            if ($email !== '') { $byEmail[$email] = $id; $out['linked']++; } else $out['unlinked'][] = $name;
        }
        if (function_exists('av_team_changed')) av_team_changed();
        if (class_exists('AdminAudit')) {
            try { AdminAudit::log('members', 'team_register', '', $out['added'] . ' added, ' . $out['updated'] . ' updated, ' . $out['linked'] . ' linked to accounts', null, $actor); } catch (Throwable $e) {}
        }
        return $out;
    }
}
